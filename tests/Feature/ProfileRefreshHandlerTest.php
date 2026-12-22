<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Services\ProfileRefreshHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileRefreshHandlerTest extends TestCase
{
    use RefreshDatabase;

    private ProfileRefreshHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->handler = new ProfileRefreshHandler;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_old_format_payload_updates_profile_normally(): void
    {
        $now = Carbon::parse('2026-12-22 12:00:00');
        Carbon::setTestNow($now);

        $profile = Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 50000,
            'revision' => 0,
            'refresh_pending' => true,
            'last_error' => 'Previous failure',
            'last_error_code' => 'HTTP_500',
        ]);

        $payload = $this->loadFixture('old_format_rev10.json');

        $result = $this->handler->handle($profile, 200, $payload);
        $profile->refresh();

        $this->assertSame(ProfileRefreshHandler::STATUS_UPDATED, $result['status']);
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertEquals($payload, $profile->raw_payload);
        $this->assertTrue($now->equalTo($profile->last_attempted_at));
        $this->assertTrue($now->equalTo($profile->last_refreshed_at));
        $this->assertFalse($profile->refresh_pending);
        $this->assertNull($profile->last_error);
        $this->assertNull($profile->last_error_code);
    }

    public function test_new_format_payload_updates_likes_and_revision(): void
    {
        $profile = Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
        ]);

        $payload = $this->loadFixture('new_format_rev11.json');

        $result = $this->handler->handle($profile, 200, $payload);
        $profile->refresh();

        $this->assertSame(ProfileRefreshHandler::STATUS_UPDATED, $result['status']);
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
    }

    public function test_missing_likes_preserves_valid_data_and_records_error(): void
    {
        $initialRefreshedAt = Carbon::parse('2026-12-21 10:00:00');
        $attemptAt = Carbon::parse('2026-12-22 12:00:00');
        Carbon::setTestNow($attemptAt);

        $profile = Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
            'last_refreshed_at' => $initialRefreshedAt,
            'last_error' => null,
            'last_error_code' => null,
        ]);

        $payload = $this->loadFixture('missing_likes_rev12.json');

        $result = $this->handler->handle($profile, 200, $payload);
        $profile->refresh();

        $this->assertSame(ProfileRefreshHandler::STATUS_PERMANENT_ERROR, $result['status']);
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertTrue($initialRefreshedAt->equalTo($profile->last_refreshed_at));
        $this->assertTrue($attemptAt->equalTo($profile->last_attempted_at));
        $this->assertSame('INVALID_PAYLOAD', $profile->last_error_code);
        $this->assertNotNull($profile->last_error);
    }

    public function test_explicit_zero_likes_is_accepted_and_updates_profile(): void
    {
        $now = Carbon::parse('2026-12-22 12:00:00');
        Carbon::setTestNow($now);

        $profile = Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
        ]);

        $payload = $this->loadFixture('zero_likes_rev13.json');

        $result = $this->handler->handle($profile, 200, $payload);
        $profile->refresh();

        $this->assertSame(ProfileRefreshHandler::STATUS_UPDATED, $result['status']);
        $this->assertSame(0, $profile->likes);
        $this->assertSame(13, $profile->revision);
        $this->assertTrue($now->copy()->addHours(72)->equalTo($profile->next_refresh_at));
    }

    #[DataProvider('invalidLikesProvider')]
    public function test_invalid_likes_values_are_rejected_without_corrupting_data(mixed $invalidLikes): void
    {
        $initialRefreshedAt = Carbon::parse('2026-12-21 10:00:00');
        $attemptAt = Carbon::parse('2026-12-22 12:00:00');
        Carbon::setTestNow($attemptAt);

        $profile = Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
            'last_refreshed_at' => $initialRefreshedAt,
        ]);

        $result = $this->handler->handle($profile, 200, [
            'username' => 'madison420ivy',
            'likes' => $invalidLikes,
            'revision' => 11,
        ]);
        $profile->refresh();

        $this->assertSame(ProfileRefreshHandler::STATUS_PERMANENT_ERROR, $result['status']);
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertTrue($initialRefreshedAt->equalTo($profile->last_refreshed_at));
        $this->assertTrue($attemptAt->equalTo($profile->last_attempted_at));
        $this->assertSame('INVALID_PAYLOAD', $profile->last_error_code);
        $this->assertNotNull($profile->last_error);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidLikesProvider(): array
    {
        return [
            'negative integer' => [-5],
            'non-numeric string' => ['abc'],
            'null value' => [null],
            'boolean false' => [false],
            'boolean true' => [true],
            'negative string' => ['-5'],
        ];
    }

    #[DataProvider('retryableHttpStatusProvider')]
    public function test_retryable_http_errors_preserve_valid_data(int $statusCode, ?array $payload, string $expectedCode): void
    {
        $initialRefreshedAt = Carbon::parse('2026-12-21 10:00:00');
        $attemptAt = Carbon::parse('2026-12-22 12:00:00');
        Carbon::setTestNow($attemptAt);

        $profile = Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
            'last_refreshed_at' => $initialRefreshedAt,
        ]);

        $result = $this->handler->handle($profile, $statusCode, $payload);
        $profile->refresh();

        $this->assertSame(ProfileRefreshHandler::STATUS_RETRYABLE_ERROR, $result['status']);
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertTrue($initialRefreshedAt->equalTo($profile->last_refreshed_at));
        $this->assertTrue($attemptAt->equalTo($profile->last_attempted_at));
        $this->assertSame($expectedCode, $profile->last_error_code);
        $this->assertNotNull($profile->last_error);
    }

    /**
     * @return array<string, array{0: int, 1: array<string, mixed>|null, 2: string}>
     */
    public static function retryableHttpStatusProvider(): array
    {
        return [
            'http 500 with empty body' => [500, null, 'HTTP_500'],
            'http 429 rate limited' => [429, ['error' => 'Too Many Requests'], 'HTTP_429'],
            'timeout' => [0, null, 'TIMEOUT'],
        ];
    }

    public function test_older_revision_does_not_overwrite_newer_data(): void
    {
        $initialRefreshedAt = Carbon::parse('2026-12-21 10:00:00');
        $attemptAt = Carbon::parse('2026-12-22 12:00:00');
        Carbon::setTestNow($attemptAt);

        $profile = Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 121000,
            'revision' => 11,
            'last_refreshed_at' => $initialRefreshedAt,
        ]);

        $payload = $this->loadFixture('old_format_rev10.json');

        $result = $this->handler->handle($profile, 200, $payload);
        $profile->refresh();

        $this->assertSame(ProfileRefreshHandler::STATUS_IGNORED_STALE, $result['status']);
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertTrue($initialRefreshedAt->equalTo($profile->last_refreshed_at));
        $this->assertTrue($attemptAt->equalTo($profile->last_attempted_at));
    }

    public function test_duplicate_execution_and_insert_for_same_username_do_not_create_duplicate_profiles(): void
    {
        $profile = Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
        ]);

        $payload = $this->loadFixture('new_format_rev11.json');

        $firstResult = $this->handler->handle($profile, 200, $payload);
        $secondResult = $this->handler->handle($profile, 200, $payload);

        $this->assertSame(ProfileRefreshHandler::STATUS_UPDATED, $firstResult['status']);
        $this->assertSame(ProfileRefreshHandler::STATUS_IGNORED_STALE, $secondResult['status']);
        $this->assertSame(1, Profile::query()->where('username', 'madison420ivy')->count());

        $this->expectException(QueryException::class);

        Profile::factory()->create([
            'username' => 'madison420ivy',
        ]);
    }

    #[DataProvider('nextRefreshScheduleProvider')]
    public function test_next_refresh_at_follows_likes_threshold(int $likes, int $expectedHours): void
    {
        $now = Carbon::parse('2026-12-22 12:00:00');
        Carbon::setTestNow($now);

        $profile = Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 10,
            'revision' => 0,
        ]);

        $result = $this->handler->handle($profile, 200, [
            'username' => 'madison420ivy',
            'favoritedCount' => $likes,
            'revision' => 1,
        ]);
        $profile->refresh();

        $this->assertSame(ProfileRefreshHandler::STATUS_UPDATED, $result['status']);
        $this->assertSame($likes, $profile->likes);
        $this->assertTrue($now->copy()->addHours($expectedHours)->equalTo($profile->next_refresh_at));
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function nextRefreshScheduleProvider(): array
    {
        return [
            '100001 likes schedules for 24h' => [100001, 24],
            '100000 likes schedules for 72h' => [100000, 72],
            '50000 likes schedules for 72h' => [50000, 72],
        ];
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
