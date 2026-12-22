<?php

namespace App\Services\Fetchers;

use App\Models\Profile;
use Illuminate\Support\Facades\Cache;

class SimulatedUpstreamFetcher implements ProfileFetcherInterface
{
    public const ACCOUNT_NOISY = 'account-noisy';

    public const ACCOUNT_HEALTHY = 'account-healthy';

    private const NOISY_ATTEMPTS_KEY = 'simulated_upstream:noisy_attempts';

    private const NOISY_FAIL_COUNT_KEY = 'simulated_upstream:noisy_fail_count';

    private const REVISION_PREFIX = 'simulated_upstream:revision:';

    public function __construct(
        private ?int $noisyFailCount = null,
    ) {}

    /**
     * Deterministically simulate upstream responses for noisy and healthy accounts.
     */
    public function fetch(Profile $profile): FetchResult
    {
        if ($profile->account_id === self::ACCOUNT_NOISY) {
            $attempt = $this->incrementKey(self::NOISY_ATTEMPTS_KEY);
            $failLimit = $this->resolveNoisyFailCount();

            if ($attempt <= $failLimit) {
                return new FetchResult(
                    statusCode: 429,
                    payload: null,
                    error: "Simulated rate limit (attempt {$attempt} of {$failLimit}).",
                );
            }
        }

        $nextRevision = $this->nextRevisionFor($profile);
        $likes = $profile->account_id === self::ACCOUNT_NOISY
            ? 121000
            : max(0, (int) ($profile->likes ?? 120000)) + 1000;

        return new FetchResult(
            statusCode: 200,
            payload: [
                'username' => $profile->username,
                'name' => $profile->name ?? $profile->username,
                'profile' => [
                    'likes' => $likes,
                ],
                'revision' => $nextRevision,
            ],
        );
    }

    /**
     * Reset deterministic counters for repeatable simulations and tests.
     *
     * @param  list<string>  $usernames
     */
    public static function reset(int $noisyFailCount = 15, array $usernames = []): void
    {
        Cache::forget(self::NOISY_ATTEMPTS_KEY);
        Cache::put(self::NOISY_FAIL_COUNT_KEY, $noisyFailCount, now()->addHours(2));

        foreach ($usernames as $username) {
            Cache::forget(self::REVISION_PREFIX.$username);
        }
    }

    /**
     * Get the current noisy account attempt counter.
     */
    public static function noisyAttempts(): int
    {
        return (int) Cache::get(self::NOISY_ATTEMPTS_KEY, 0);
    }

    /**
     * Resolve the configured number of initial HTTP 429 responses for the noisy account.
     */
    private function resolveNoisyFailCount(): int
    {
        if ($this->noisyFailCount !== null) {
            return $this->noisyFailCount;
        }

        return (int) Cache::get(
            self::NOISY_FAIL_COUNT_KEY,
            config('services.onlyfans.noisy_fail_count', 15),
        );
    }

    /**
     * Compute and persist the next increasing revision number for a profile.
     */
    private function nextRevisionFor(Profile $profile): int
    {
        $key = self::REVISION_PREFIX.$profile->username;

        if (! Cache::has($key)) {
            $baseRevision = max(10, (int) $profile->revision);
            Cache::add($key, $baseRevision, now()->addHours(2));
        }

        return $this->incrementKey($key);
    }

    /**
     * Atomically initialize and increment a cache counter.
     */
    private function incrementKey(string $key): int
    {
        Cache::add($key, 0, now()->addHours(2));

        return (int) Cache::increment($key);
    }
}
