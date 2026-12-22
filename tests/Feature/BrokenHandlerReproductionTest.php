<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Services\BrokenProfileRefreshHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrokenHandlerReproductionTest extends TestCase
{
    use RefreshDatabase;

    private BrokenProfileRefreshHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->handler = new BrokenProfileRefreshHandler;
    }

    public function test_new_payload_format_should_update_likes_instead_of_zeroing(): void
    {
        $profile = Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
        ]);

        $payload = $this->loadFixture('new_format_rev11.json');

        $this->handler->handle($profile, 200, $payload);
        $profile->refresh();

        $this->assertSame(121000, $profile->likes);
    }

    public function test_http_500_with_empty_body_should_preserve_likes_and_last_refreshed_at(): void
    {
        $initialRefreshedAt = now()->subDay()->startOfSecond();

        $profile = Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
            'last_refreshed_at' => $initialRefreshedAt,
        ]);

        $this->handler->handle($profile, 500, null);
        $profile->refresh();

        $this->assertSame(120000, $profile->likes);
        $this->assertTrue($initialRefreshedAt->equalTo($profile->last_refreshed_at));
    }

    public function test_older_revision_should_not_overwrite_newer_likes(): void
    {
        $profile = Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 121000,
            'revision' => 11,
        ]);

        $payload = $this->loadFixture('old_format_rev10.json');

        $this->handler->handle($profile, 200, $payload);
        $profile->refresh();

        $this->assertSame(121000, $profile->likes);
    }

    /**
     * Load a JSON fixture from tests/Fixtures/upstream.
     *
     * @return array<string, mixed>
     */
    private function loadFixture(string $filename): array
    {
        $contents = file_get_contents(base_path("tests/Fixtures/upstream/{$filename}"));

        return json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    }
}
