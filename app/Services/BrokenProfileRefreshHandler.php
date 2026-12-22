<?php

namespace App\Services;

use App\Models\Profile;

class BrokenProfileRefreshHandler
{
    /**
     * Intentionally broken refresh handler that reproduces silent data corruption.
     *
     * @param  array<string, mixed>|null  $payload
     */
    public function handle(Profile $profile, int $statusCode, ?array $payload): Profile
    {
        $likes = $payload['likes'] ?? 0;

        $profile->update([
            'likes' => $likes,
            'last_attempted_at' => now(),
            'last_refreshed_at' => now(),
            'last_error' => null,
        ]);

        return $profile;
    }
}
