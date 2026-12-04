<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use Closure;

/**
 * The requests one connection's client builds for a batch of changes. Each closure sends one
 * request and logs its own result.
 *
 * `now` is sent in order, and a key that is a string names the request. Each request of `atRunEnd`
 * is sent once, after the last file of the run, however many batches named its key.
 * `serverAnswered` is false when the server did not answer what the requests are made from.
 */
final readonly class MediaServerRequests
{
    /**
     * @param array<array-key, Closure(): void> $now
     * @param array<string, Closure(): void> $atRunEnd
     */
    public function __construct(
        public array $now,
        public array $atRunEnd = [],
        public bool $serverAnswered = true,
    ) {}
}
