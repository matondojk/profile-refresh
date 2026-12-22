<?php

namespace App\Services\Fetchers;

final readonly class FetchResult
{
    /**
     * @param  array<string, mixed>|null  $payload
     */
    public function __construct(
        public int $statusCode,
        public ?array $payload,
        public ?string $error = null,
    ) {}
}
