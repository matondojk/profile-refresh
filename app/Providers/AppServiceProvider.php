<?php

namespace App\Providers;

use App\Services\Fetchers\OnlyFansProfileFetcher;
use App\Services\Fetchers\ProfileFetcherInterface;
use App\Services\Fetchers\SimulatedUpstreamFetcher;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ProfileFetcherInterface::class, function ($app): ProfileFetcherInterface {
            return config('services.onlyfans.fetcher') === 'real'
                ? $app->make(OnlyFansProfileFetcher::class)
                : $app->make(SimulatedUpstreamFetcher::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
