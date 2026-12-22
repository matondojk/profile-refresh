<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\BrokenProfileRefreshHandler;
use App\Services\Fetchers\FetchResult;
use App\Services\Fetchers\ProfileFetcherInterface;
use App\Services\Fetchers\SimulatedUpstreamFetcher;
use App\Services\ProfileRefreshHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;
use Throwable;

class QueueAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_healthy_account_succeeds_while_noisy_account_receives_429_and_accounts_are_isolated(): void
    {
        $initialRefreshedAt = Carbon::parse('2026-12-21 10:00:00');
        $attemptAt = Carbon::parse('2026-12-22 12:00:00');
        Carbon::setTestNow($attemptAt);

        $noisyProfile = Profile::factory()->create([
            'account_id' => SimulatedUpstreamFetcher::ACCOUNT_NOISY,
            'username' => 'noisy_user',
            'likes' => 120000,
            'revision' => 10,
            'last_refreshed_at' => $initialRefreshedAt,
            'refresh_pending' => true,
        ]);

        $healthyProfile = Profile::factory()->create([
            'account_id' => SimulatedUpstreamFetcher::ACCOUNT_HEALTHY,
            'username' => 'healthy_user',
            'likes' => 120000,
            'revision' => 10,
            'last_refreshed_at' => $initialRefreshedAt,
            'refresh_pending' => true,
        ]);

        SimulatedUpstreamFetcher::reset(15, [$noisyProfile->username, $healthyProfile->username]);

        $fetcher = app(SimulatedUpstreamFetcher::class);
        $handler = app(ProfileRefreshHandler::class);
        $brokenHandler = app(BrokenProfileRefreshHandler::class);

        $noisyJob = new RefreshProfileJob($noisyProfile->id, $noisyProfile->account_id);
        $noisyOutcome = $noisyJob->executeRefresh($fetcher, $handler, $brokenHandler, 1);

        $healthyJob = new RefreshProfileJob($healthyProfile->id, $healthyProfile->account_id);
        $healthyJob->handle($fetcher, $handler, $brokenHandler);

        $noisyProfile->refresh();
        $healthyProfile->refresh();

        $this->assertSame(ProfileRefreshHandler::STATUS_RETRYABLE_ERROR, $noisyOutcome['status']);
        $this->assertSame(429, $noisyOutcome['status_code']);
        $this->assertNotNull($noisyOutcome['release_delay']);
        $this->assertSame(120000, $noisyProfile->likes);
        $this->assertSame(10, $noisyProfile->revision);
        $this->assertSame('HTTP_429', $noisyProfile->last_error_code);
        $this->assertTrue($initialRefreshedAt->equalTo($noisyProfile->last_refreshed_at));

        $this->assertSame(121000, $healthyProfile->likes);
        $this->assertSame(11, $healthyProfile->revision);
        $this->assertFalse($healthyProfile->refresh_pending);
        $this->assertNull($healthyProfile->last_error_code);
        $this->assertTrue($attemptAt->equalTo($healthyProfile->last_refreshed_at));

        $noisyLockKey = 'account-concurrency:'.SimulatedUpstreamFetcher::ACCOUNT_NOISY;
        $healthyAccountRanWhileNoisyLocked = false;

        Redis::funnel($noisyLockKey)->limit(1)->then(function () use ($healthyProfile, $fetcher, $handler, $brokenHandler, &$healthyAccountRanWhileNoisyLocked): void {
            $secondHealthyJob = new RefreshProfileJob($healthyProfile->id, $healthyProfile->account_id);
            $secondHealthyJob->handle($fetcher, $handler, $brokenHandler);
            $healthyAccountRanWhileNoisyLocked = true;
        });

        $healthyProfile->refresh();

        $this->assertTrue($healthyAccountRanWhileNoisyLocked);
        $this->assertSame(12, $healthyProfile->revision);
    }

    public function test_job_replay_after_database_write_preserves_integrity_without_duplicates_or_regression(): void
    {
        $firstRunAt = Carbon::parse('2026-12-22 12:00:00');
        Carbon::setTestNow($firstRunAt);

        $profile = Profile::factory()->create([
            'account_id' => SimulatedUpstreamFetcher::ACCOUNT_HEALTHY,
            'username' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
            'refresh_pending' => true,
        ]);

        $payload = json_decode(
            file_get_contents(base_path('tests/Fixtures/upstream/new_format_rev11.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $staticFetcher = new class($payload) implements ProfileFetcherInterface
        {
            /**
             * @param  array<string, mixed>  $payload
             */
            public function __construct(private array $payload) {}

            public function fetch(Profile $profile): FetchResult
            {
                return new FetchResult(200, $this->payload);
            }
        };

        $handler = app(ProfileRefreshHandler::class);
        $brokenHandler = app(BrokenProfileRefreshHandler::class);

        $job = new RefreshProfileJob($profile->id, $profile->account_id);
        $job->handle($staticFetcher, $handler, $brokenHandler);

        $profile->refresh();
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertFalse($profile->refresh_pending);
        $this->assertTrue($firstRunAt->equalTo($profile->last_refreshed_at));

        $replayAt = Carbon::parse('2026-12-22 12:05:00');
        Carbon::setTestNow($replayAt);

        $replayOutcome = $job->executeRefresh($staticFetcher, $handler, $brokenHandler, 2);

        $profile->refresh();
        $this->assertSame(ProfileRefreshHandler::STATUS_IGNORED_STALE, $replayOutcome['status']);
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertFalse($profile->refresh_pending);
        $this->assertTrue($firstRunAt->equalTo($profile->last_refreshed_at));
        $this->assertTrue($replayAt->equalTo($profile->last_attempted_at));
        $this->assertSame(1, Profile::query()->where('username', 'madison420ivy')->count());
    }

    public function test_schedule_due_command_skips_profiles_already_pending_or_not_due(): void
    {
        Queue::fake();

        $dueProfile = Profile::factory()->create([
            'refresh_pending' => false,
            'next_refresh_at' => now()->subMinute(),
        ]);

        $neverScheduledProfile = Profile::factory()->create([
            'refresh_pending' => false,
            'next_refresh_at' => null,
        ]);

        $alreadyPendingProfile = Profile::factory()->create([
            'refresh_pending' => true,
            'next_refresh_at' => now()->subMinute(),
        ]);

        $futureProfile = Profile::factory()->create([
            'refresh_pending' => false,
            'next_refresh_at' => now()->addHours(10),
        ]);

        $this->artisan('profiles:schedule-due')->assertSuccessful();

        Queue::assertPushed(RefreshProfileJob::class, 2);
        Queue::assertPushed(RefreshProfileJob::class, fn (RefreshProfileJob $job): bool => $job->profileId === $dueProfile->id);
        Queue::assertPushed(RefreshProfileJob::class, fn (RefreshProfileJob $job): bool => $job->profileId === $neverScheduledProfile->id);

        $this->assertTrue($dueProfile->fresh()->refresh_pending);
        $this->assertTrue($neverScheduledProfile->fresh()->refresh_pending);
        $this->assertTrue($alreadyPendingProfile->fresh()->refresh_pending);
        $this->assertFalse($futureProfile->fresh()->refresh_pending);

        $this->artisan('profiles:schedule-due')->assertSuccessful();

        Queue::assertPushed(RefreshProfileJob::class, 2);
    }

    public function test_failed_callback_clears_refresh_pending_without_corrupting_valid_data(): void
    {
        $initialRefreshedAt = Carbon::parse('2026-12-21 10:00:00');

        $profile = Profile::factory()->create([
            'likes' => 120000,
            'revision' => 10,
            'last_refreshed_at' => $initialRefreshedAt,
            'refresh_pending' => true,
        ]);

        $job = new RefreshProfileJob($profile->id, $profile->account_id);
        $job->failed(new class('Worker exceeded retries.') extends \RuntimeException implements Throwable {});

        $profile->refresh();

        $this->assertFalse($profile->refresh_pending);
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertTrue($initialRefreshedAt->equalTo($profile->last_refreshed_at));
        $this->assertSame('JOB_FAILED', $profile->last_error_code);
        $this->assertSame('Worker exceeded retries.', $profile->last_error);
    }
}
