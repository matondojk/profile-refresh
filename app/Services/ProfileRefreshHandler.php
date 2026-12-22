<?php

namespace App\Services;

use App\Models\Profile;
use Illuminate\Support\Facades\DB;

class ProfileRefreshHandler
{
    public const STATUS_UPDATED = 'updated';

    public const STATUS_IGNORED_STALE = 'ignored_stale';

    public const STATUS_RETRYABLE_ERROR = 'retryable_error';

    public const STATUS_PERMANENT_ERROR = 'permanent_error';

    /**
     * Process an upstream profile response without corrupting valid stored data.
     *
     * @param  array<string, mixed>|null  $payload
     * @return array{status: string, reason: string}
     */
    public function handle(
        Profile $profile,
        int $statusCode,
        ?array $payload,
        ?string $errorMessage = null,
    ): array {
        return DB::transaction(function () use ($profile, $statusCode, $payload, $errorMessage): array {
            $lockedProfile = Profile::query()
                ->whereKey($profile->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $now = now();

            if ($this->isRetryableStatus($statusCode)) {
                $errorCode = $statusCode === 0 ? 'TIMEOUT' : "HTTP_{$statusCode}";
                $reason = $errorMessage ?? ($statusCode === 0
                    ? 'Upstream request timed out.'
                    : "Upstream returned HTTP {$statusCode}.");

                $lockedProfile->update([
                    'last_attempted_at' => $now,
                    'last_error_code' => $errorCode,
                    'last_error' => $reason,
                ]);

                $profile->setRawAttributes($lockedProfile->getAttributes(), true);

                return [
                    'status' => self::STATUS_RETRYABLE_ERROR,
                    'reason' => $reason,
                ];
            }

            if ($statusCode >= 400) {
                $errorCode = "HTTP_{$statusCode}";
                $reason = $errorMessage ?? "Upstream returned HTTP {$statusCode}.";

                $lockedProfile->update([
                    'last_attempted_at' => $now,
                    'last_error_code' => $errorCode,
                    'last_error' => $reason,
                ]);

                $profile->setRawAttributes($lockedProfile->getAttributes(), true);

                return [
                    'status' => self::STATUS_PERMANENT_ERROR,
                    'reason' => $reason,
                ];
            }

            if ($payload === null || $payload === []) {
                $reason = $errorMessage ?? 'Upstream payload is empty.';

                $lockedProfile->update([
                    'last_attempted_at' => $now,
                    'last_error_code' => 'INVALID_PAYLOAD',
                    'last_error' => $reason,
                ]);

                $profile->setRawAttributes($lockedProfile->getAttributes(), true);

                return [
                    'status' => self::STATUS_PERMANENT_ERROR,
                    'reason' => $reason,
                ];
            }

            $likesResult = $this->extractAndValidateLikes($payload);

            if ($likesResult['valid'] === false) {
                $reason = $errorMessage ?? $likesResult['reason'];

                $lockedProfile->update([
                    'last_attempted_at' => $now,
                    'last_error_code' => 'INVALID_PAYLOAD',
                    'last_error' => $reason,
                ]);

                $profile->setRawAttributes($lockedProfile->getAttributes(), true);

                return [
                    'status' => self::STATUS_PERMANENT_ERROR,
                    'reason' => $reason,
                ];
            }

            $incomingRevision = $this->extractRevision($payload);

            if (
                $incomingRevision !== null
                && $lockedProfile->revision > 0
                && $incomingRevision <= $lockedProfile->revision
            ) {
                $reason = "Ignored stale revision {$incomingRevision} (current revision: {$lockedProfile->revision}).";

                $lockedProfile->update([
                    'last_attempted_at' => $now,
                ]);

                $profile->setRawAttributes($lockedProfile->getAttributes(), true);

                return [
                    'status' => self::STATUS_IGNORED_STALE,
                    'reason' => $reason,
                ];
            }

            $likes = $likesResult['value'];

            $lockedProfile->update([
                'likes' => $likes,
                'revision' => $incomingRevision ?? $lockedProfile->revision,
                'name' => $payload['name'] ?? $lockedProfile->name,
                'about' => $payload['about'] ?? $lockedProfile->about,
                'avatar' => $payload['avatar'] ?? $lockedProfile->avatar,
                'external_id' => $payload['id'] ?? $payload['external_id'] ?? $lockedProfile->external_id,
                'raw_payload' => $payload,
                'last_attempted_at' => $now,
                'last_refreshed_at' => $now,
                'next_refresh_at' => $lockedProfile->calculateNextRefreshAt($likes),
                'refresh_pending' => false,
                'last_error' => null,
                'last_error_code' => null,
            ]);

            $profile->setRawAttributes($lockedProfile->getAttributes(), true);

            return [
                'status' => self::STATUS_UPDATED,
                'reason' => 'Profile updated successfully.',
            ];
        });
    }

    /**
     * Determine whether an HTTP status code represents a retryable failure.
     */
    private function isRetryableStatus(int $statusCode): bool
    {
        return $statusCode === 0
            || $statusCode === 408
            || $statusCode === 429
            || $statusCode >= 500;
    }

    /**
     * Extract and strictly validate the likes count from supported payload shapes.
     *
     * @param  array<string, mixed>  $payload
     * @return array{valid: true, value: int}|array{valid: false, reason: string}
     */
    private function extractAndValidateLikes(array $payload): array
    {
        if (array_key_exists('likes', $payload)) {
            $rawLikes = $payload['likes'];
        } elseif (isset($payload['profile']) && is_array($payload['profile']) && array_key_exists('likes', $payload['profile'])) {
            $rawLikes = $payload['profile']['likes'];
        } elseif (array_key_exists('favoritedCount', $payload)) {
            $rawLikes = $payload['favoritedCount'];
        } else {
            return [
                'valid' => false,
                'reason' => 'Likes field is missing from payload.',
            ];
        }

        if ($rawLikes === null) {
            return [
                'valid' => false,
                'reason' => 'Likes field is null.',
            ];
        }

        if (is_bool($rawLikes)) {
            return [
                'valid' => false,
                'reason' => 'Likes field must not be a boolean.',
            ];
        }

        if (is_int($rawLikes)) {
            if ($rawLikes < 0) {
                return [
                    'valid' => false,
                    'reason' => 'Likes field must not be negative.',
                ];
            }

            return [
                'valid' => true,
                'value' => $rawLikes,
            ];
        }

        if (is_string($rawLikes) && preg_match('/^\d+$/', $rawLikes) === 1) {
            return [
                'valid' => true,
                'value' => (int) $rawLikes,
            ];
        }

        return [
            'valid' => false,
            'reason' => 'Likes field must be a non-negative integer.',
        ];
    }

    /**
     * Extract an integer revision from the payload when present and valid.
     *
     * @param  array<string, mixed>  $payload
     */
    private function extractRevision(array $payload): ?int
    {
        if (! array_key_exists('revision', $payload) || $payload['revision'] === null) {
            return null;
        }

        $revision = $payload['revision'];

        if (is_int($revision) && $revision >= 0) {
            return $revision;
        }

        if (is_string($revision) && preg_match('/^\d+$/', $revision) === 1) {
            return (int) $revision;
        }

        return null;
    }
}
