<?php

namespace Database\Factories;

use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Profile>
 */
class ProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $externalId = fake()->unique()->numberBetween(100_000, 999_999_999);
        $username = fake()->unique()->userName();
        $name = fake()->name();
        $about = fake()->sentence();
        $avatar = fake()->imageUrl();
        $likes = fake()->numberBetween(0, 500_000);
        $revision = fake()->numberBetween(1, 10);

        return [
            'account_id' => 'account_'.fake()->numberBetween(1, 5),
            'username' => $username,
            'external_id' => $externalId,
            'name' => $name,
            'about' => $about,
            'avatar' => $avatar,
            'likes' => $likes,
            'revision' => $revision,
            'raw_payload' => [
                'id' => $externalId,
                'username' => $username,
                'name' => $name,
                'about' => $about,
                'avatar' => $avatar,
                'favoritedCount' => $likes,
                'revision' => $revision,
            ],
            'last_attempted_at' => now(),
            'last_refreshed_at' => now(),
            'next_refresh_at' => Profile::calculateNextRefreshAt($likes),
            'refresh_pending' => false,
            'last_error' => null,
            'last_error_code' => null,
        ];
    }
}
