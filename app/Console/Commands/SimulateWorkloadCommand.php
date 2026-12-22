<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\BrokenProfileRefreshHandler;
use App\Services\Fetchers\SimulatedUpstreamFetcher;
use App\Services\ProfileRefreshHandler;
use Illuminate\Console\Command;

class SimulateWorkloadCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'profiles:simulate-workload {--broken : Run with BrokenProfileRefreshHandler} {--async : Dispatch jobs to the configured queue without waiting}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Simulate a mixed workload with noisy (429) and healthy accounts and report queue/retry metrics.';

    /**
     * Execute the console command.
     */
    public function handle(
        SimulatedUpstreamFetcher $fetcher,
        ProfileRefreshHandler $handler,
        BrokenProfileRefreshHandler $brokenHandler,
    ): int {
        $useBroken = (bool) $this->option('broken');
        $async = (bool) $this->option('async');

        $profiles = $this->seedSimulationProfiles();
        $usernames = array_map(fn (Profile $profile): string => $profile->username, $profiles);

        SimulatedUpstreamFetcher::reset(15, $usernames);

        if ($async) {
            foreach ($profiles as $profile) {
                RefreshProfileJob::dispatch($profile->id, $profile->account_id, $useBroken);
            }

            $mode = $useBroken ? 'broken' : 'safe';
            $this->info('Dispatched '.count($profiles)." simulated job(s) in [{$mode}] mode.");

            return self::SUCCESS;
        }

        $queue = [];
        $enqueuedAt = microtime(true);

        foreach ($profiles as $profile) {
            $queue[] = [
                'job' => new RefreshProfileJob($profile->id, $profile->account_id, $useBroken, $enqueuedAt),
                'attempt' => 1,
                'simulated_wait_s' => 0.0,
            ];
        }

        $metrics = [
            SimulatedUpstreamFetcher::ACCOUNT_NOISY => ['attempts' => 0, 'successes' => 0, 'corrupted' => 0, 'max_wait_s' => 0.0],
            SimulatedUpstreamFetcher::ACCOUNT_HEALTHY => ['attempts' => 0, 'successes' => 0, 'corrupted' => 0, 'max_wait_s' => 0.0],
        ];

        while ($queue !== []) {
            $entry = array_shift($queue);
            /** @var RefreshProfileJob $job */
            $job = $entry['job'];
            $attempt = $entry['attempt'];
            $accountId = $job->accountId;

            $outcome = $job->executeRefresh($fetcher, $handler, $brokenHandler, $attempt);

            $metrics[$accountId]['attempts']++;
            $totalWaitS = $entry['simulated_wait_s'] + ($outcome['wait_ms'] / 1000);
            $metrics[$accountId]['max_wait_s'] = max($metrics[$accountId]['max_wait_s'], $totalWaitS);

            if ($outcome['status'] === ProfileRefreshHandler::STATUS_RETRYABLE_ERROR) {
                if ($attempt < $job->tries) {
                    $queue[] = [
                        'job' => $job,
                        'attempt' => $attempt + 1,
                        'simulated_wait_s' => $totalWaitS + (float) ($outcome['release_delay'] ?? 0),
                    ];
                }

                continue;
            }

            $profile = Profile::query()->find($job->profileId);

            if ($profile !== null && $profile->likes === 0) {
                $metrics[$accountId]['corrupted']++;
            } elseif ($outcome['status'] === ProfileRefreshHandler::STATUS_UPDATED || $outcome['status'] === 'broken_applied') {
                $metrics[$accountId]['successes']++;
            }
        }

        $totalAttempts = $metrics[SimulatedUpstreamFetcher::ACCOUNT_NOISY]['attempts']
            + $metrics[SimulatedUpstreamFetcher::ACCOUNT_HEALTHY]['attempts'];
        $totalSuccesses = $metrics[SimulatedUpstreamFetcher::ACCOUNT_NOISY]['successes']
            + $metrics[SimulatedUpstreamFetcher::ACCOUNT_HEALTHY]['successes'];
        $totalCorrupted = $metrics[SimulatedUpstreamFetcher::ACCOUNT_NOISY]['corrupted']
            + $metrics[SimulatedUpstreamFetcher::ACCOUNT_HEALTHY]['corrupted'];
        $maxWaitS = max(
            $metrics[SimulatedUpstreamFetcher::ACCOUNT_NOISY]['max_wait_s'],
            $metrics[SimulatedUpstreamFetcher::ACCOUNT_HEALTHY]['max_wait_s'],
        );

        $mode = $useBroken ? 'BROKEN' : 'SAFE';
        $this->info("Workload simulation summary ({$mode} mode):");

        $rows = [];

        foreach ($metrics as $accountId => $data) {
            $ratio = $data['successes'] > 0
                ? number_format($data['attempts'] / $data['successes'], 2)
                : 'N/A';

            $rows[] = [
                $accountId,
                $data['successes'],
                $data['attempts'],
                $ratio,
                $data['corrupted'],
                number_format($data['max_wait_s'], 2).'s',
            ];
        }

        $totalRatio = $totalSuccesses > 0
            ? number_format($totalAttempts / $totalSuccesses, 2)
            : 'N/A';

        $rows[] = [
            'TOTAL',
            $totalSuccesses,
            $totalAttempts,
            $totalRatio,
            $totalCorrupted,
            number_format($maxWaitS, 2).'s',
        ];

        $this->table(
            ['Account', 'Real Successes', 'Total Attempts', 'Attempts/Success', 'Corrupted (likes=0)', 'Max Queue Wait'],
            $rows,
        );

        return self::SUCCESS;
    }

    /**
     * Create or reset test profiles for both simulated accounts.
     *
     * @return list<Profile>
     */
    private function seedSimulationProfiles(): array
    {
        $profiles = [];
        $initialRefreshedAt = now()->subDay()->startOfSecond();

        for ($i = 1; $i <= 10; $i++) {
            $profiles[] = Profile::query()->updateOrCreate(
                ['username' => "noisy_profile_{$i}"],
                [
                    'account_id' => SimulatedUpstreamFetcher::ACCOUNT_NOISY,
                    'name' => "Noisy Profile {$i}",
                    'likes' => 120000,
                    'revision' => 10,
                    'last_attempted_at' => $initialRefreshedAt,
                    'last_refreshed_at' => $initialRefreshedAt,
                    'next_refresh_at' => now()->subMinute(),
                    'refresh_pending' => true,
                    'last_error' => null,
                    'last_error_code' => null,
                ],
            );
        }

        for ($i = 1; $i <= 5; $i++) {
            $profiles[] = Profile::query()->updateOrCreate(
                ['username' => "healthy_profile_{$i}"],
                [
                    'account_id' => SimulatedUpstreamFetcher::ACCOUNT_HEALTHY,
                    'name' => "Healthy Profile {$i}",
                    'likes' => 120000,
                    'revision' => 10,
                    'last_attempted_at' => $initialRefreshedAt,
                    'last_refreshed_at' => $initialRefreshedAt,
                    'next_refresh_at' => now()->subMinute(),
                    'refresh_pending' => true,
                    'last_error' => null,
                    'last_error_code' => null,
                ],
            );
        }

        return $profiles;
    }
}
