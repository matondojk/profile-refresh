<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Services\BrokenProfileRefreshHandler;
use App\Services\Fetchers\ProfileFetcherInterface;
use App\Services\ProfileRefreshHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

class RefreshProfileJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public int $tries = 5;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public int $profileId,
        public string $accountId,
        public bool $useBrokenHandler = false,
        public ?float $enqueuedAt = null,
    ) {
        $this->enqueuedAt ??= microtime(true);
    }

    /**
     * Get the middleware the job should pass through.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("profile-refresh:{$this->profileId}"))
                ->expireAfter(60)
                ->releaseAfter(5),
        ];
    }

    /**
     * Execute the job with per-account Redis concurrency isolation.
     */
    public function handle(
        ProfileFetcherInterface $fetcher,
        ProfileRefreshHandler $handler,
        BrokenProfileRefreshHandler $brokenHandler,
    ): void {
        Redis::funnel("account-concurrency:{$this->accountId}")
            ->limit(1)
            ->then(
                fn () => $this->executeRefresh($fetcher, $handler, $brokenHandler),
                fn () => $this->release(2),
            );
    }

    /**
     * Run a single refresh attempt and return the outcome metadata.
     *
     * @return array{status: string, reason: string, status_code: int, release_delay: int|null, wait_ms: float}
     */
    public function executeRefresh(
        ProfileFetcherInterface $fetcher,
        ProfileRefreshHandler $handler,
        BrokenProfileRefreshHandler $brokenHandler,
        ?int $attemptOverride = null,
    ): array {
        $waitMs = round((microtime(true) - ($this->enqueuedAt ?? microtime(true))) * 1000, 2);
        $attempt = $attemptOverride ?? max(1, $this->attempts());

        $profile = Profile::query()->find($this->profileId);

        if ($profile === null) {
            Log::warning('profile_refresh.missing_profile', [
                'account_id' => $this->accountId,
                'profile_id' => $this->profileId,
                'job_id' => $this->job?->getJobId(),
                'attempt' => $attempt,
                'mode' => $this->useBrokenHandler ? 'broken' : 'safe',
            ]);

            return [
                'status' => ProfileRefreshHandler::STATUS_PERMANENT_ERROR,
                'reason' => 'Profile not found.',
                'status_code' => 0,
                'release_delay' => null,
                'wait_ms' => $waitMs,
            ];
        }

        Log::info('profile_refresh.attempt', [
            'account_id' => $this->accountId,
            'profile_id' => $this->profileId,
            'username' => $profile->username,
            'job_id' => $this->job?->getJobId(),
            'attempt' => $attempt,
            'mode' => $this->useBrokenHandler ? 'broken' : 'safe',
            'queue_wait_ms' => $waitMs,
        ]);

        $fetchResult = $fetcher->fetch($profile);

        if ($this->useBrokenHandler) {
            $brokenHandler->handle($profile, $fetchResult->statusCode, $fetchResult->payload);
            $profile->update(['refresh_pending' => false]);

            return [
                'status' => 'broken_applied',
                'reason' => 'Handled by BrokenProfileRefreshHandler.',
                'status_code' => $fetchResult->statusCode,
                'release_delay' => null,
                'wait_ms' => $waitMs,
            ];
        }

        $result = $handler->handle(
            $profile,
            $fetchResult->statusCode,
            $fetchResult->payload,
            $fetchResult->error,
        );

        if ($result['status'] === ProfileRefreshHandler::STATUS_RETRYABLE_ERROR) {
            $delay = $fetchResult->statusCode === 429
                ? (int) (pow(2, $attempt) + random_int(1, 5))
                : 2 * $attempt;

            $this->release($delay);

            return [
                'status' => $result['status'],
                'reason' => $result['reason'],
                'status_code' => $fetchResult->statusCode,
                'release_delay' => $delay,
                'wait_ms' => $waitMs,
            ];
        }

        $profile->update(['refresh_pending' => false]);

        return [
            'status' => $result['status'],
            'reason' => $result['reason'],
            'status_code' => $fetchResult->statusCode,
            'release_delay' => null,
            'wait_ms' => $waitMs,
        ];
    }

    /**
     * Handle permanent job failure without corrupting valid profile data.
     */
    public function failed(?Throwable $exception): void
    {
        $profile = Profile::query()->find($this->profileId);

        if ($profile === null) {
            return;
        }

        $profile->update([
            'refresh_pending' => false,
            'last_attempted_at' => now(),
            'last_error_code' => 'JOB_FAILED',
            'last_error' => $exception?->getMessage() ?? 'RefreshProfileJob failed permanently.',
        ]);
    }
}
