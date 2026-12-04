<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use Closure;

/** One request a run still owes a server, for which `server` is what the gap between requests is held against. */
final readonly class OwedRequest
{
    /** @param Closure(): void $send */
    public function __construct(
        public string $server,
        public string $connectionId,
        public string $key,
        public Closure $send,
    ) {}
}
