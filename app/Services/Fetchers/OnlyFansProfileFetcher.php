<?php

namespace App\Services\Fetchers;

use App\Models\Profile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class OnlyFansProfileFetcher implements ProfileFetcherInterface
{
    /**
     * Fetch a profile directly from the upstream OnlyFans endpoint without logging secrets.
     */
    public function fetch(Profile $profile): FetchResult
    {
        try {
            $response = Http::timeout(10)
                ->withHeaders($this->buildHeaders())
                ->get("https://onlyfans.com/api2/v2/users/{$profile->username}");
        } catch (ConnectionException) {
            return new FetchResult(
                statusCode: 0,
                payload: null,
                error: 'Upstream connection timed out or failed.',
            );
        }

        $decoded = $response->json();
        $payload = is_array($decoded) ? $decoded : null;
        $statusCode = $response->status();

        return new FetchResult(
            statusCode: $statusCode,
            payload: $payload,
            error: $response->failed() ? "Upstream returned HTTP {$statusCode}." : null,
        );
    }

    /**
     * Build request headers from environment-backed configuration.
     *
     * @return array<string, string>
     */
    private function buildHeaders(): array
    {
        $headers = [
            'Accept' => 'application/json, text/plain, */*',
            'User-Agent' => config('services.onlyfans.user_agent'),
            'Cookie' => config('services.onlyfans.cookie'),
            'x-bc' => config('services.onlyfans.x_bc'),
            'app-token' => config('services.onlyfans.app_token'),
            'sign' => config('services.onlyfans.sign'),
            'time' => config('services.onlyfans.time'),
            'user-id' => config('services.onlyfans.user_id'),
        ];

        return array_filter(
            $headers,
            fn (mixed $value): bool => is_string($value) && $value !== '',
        );
    }
}
