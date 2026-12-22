<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Console\Command;

class ScheduleDueProfilesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'profiles:schedule-due';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Atomically claim due profiles and dispatch RefreshProfileJob without duplicating pending work.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $scheduled = 0;

        Profile::query()
            ->where('refresh_pending', false)
            ->where(function ($query): void {
                $query->whereNull('next_refresh_at')
                    ->orWhere('next_refresh_at', '<=', now());
            })
            ->orderBy('id')
            ->chunkById(100, function ($profiles) use (&$scheduled): void {
                foreach ($profiles as $profile) {
                    $claimed = Profile::query()
                        ->whereKey($profile->id)
                        ->where('refresh_pending', false)
                        ->update(['refresh_pending' => true]);

                    if ($claimed === 1) {
                        RefreshProfileJob::dispatch($profile->id, $profile->account_id);
                        $scheduled++;
                    }
                }
            });

        $this->info("Scheduled {$scheduled} due profile(s).");

        return self::SUCCESS;
    }
}
