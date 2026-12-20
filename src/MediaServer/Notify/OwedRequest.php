<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Core\Models\Result;
use Closure;

/**
 * One request a run still owes a server, for which `server` is what the gap between requests is held
 * against. `waitsForListing` is true for a request that waits for the server to list a moved title at
 * its new folder before it is sent.
 */
final readonly class OwedRequest
{
    /** @param Closure(): (Result<mixed>|null) $send */
    public function __construct(
        public string $server,
        public string $connectionId,
        public string $key,
        public Closure $send,
        public bool $waitsForListing = false,
    ) {}
}
