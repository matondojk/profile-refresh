<?php

namespace App\Console\Commands;

use App\Models\Profile;
use App\Services\Fetchers\OnlyFansProfileFetcher;
use App\Services\ProfileRefreshHandler;
use Illuminate\Console\Command;

class FetchRealProfileCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'profiles:fetch-real {username=madison420ivy}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetch a single profile from the real OnlyFans API and persist it safely.';

    /**
     * Execute the console command.
     */
    public function handle(OnlyFansProfileFetcher $fetcher, ProfileRefreshHandler $handler): int
    {
        $username = (string) $this->argument('username');

        $profile = Profile::query()->firstOrCreate(
            ['username' => $username],
            ['account_id' => 'real'],
        );

        $fetchResult = $fetcher->fetch($profile);
        $result = $handler->handle(
            $profile,
            $fetchResult->statusCode,
            $fetchResult->payload,
            $fetchResult->error,
        );

        $profile->refresh();

        $peakMemoryMb = round(memory_get_peak_usage(true) / 1024 / 1024, 2);

        $this->table(
            ['Field', 'Value'],
            [
                ['username', $profile->username],
                ['http_status', $fetchResult->statusCode],
                ['result_status', $result['status']],
                ['reason', $result['reason']],
                ['likes', $profile->likes ?? 'null'],
                ['revision', $profile->revision],
                ['last_refreshed_at', $profile->last_refreshed_at?->toIso8601String() ?? 'null'],
                ['last_error_code', $profile->last_error_code ?? 'null'],
                ['peak_memory_mb', "{$peakMemoryMb} MB"],
            ],
        );

        return self::SUCCESS;
    }
}
