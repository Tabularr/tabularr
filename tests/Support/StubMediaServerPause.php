<?php

declare(strict_types=1);

namespace Tests\Support;

use App\MediaServer\MediaServerPause;
use Closure;

/** A pause that answers the same reason for every connection, '' by default, or what a closure says now. */
final class StubMediaServerPause extends MediaServerPause
{
    /** @param string|(Closure(): string) $why */
    public function __construct(private readonly string|Closure $why = '') {}

    public function reason(int $connectionId, string $name): string
    {
        return is_string($this->why) ? $this->why : ($this->why)();
    }

    public function reasonForKey(string $configKey, string $name): string
    {
        return is_string($this->why) ? $this->why : ($this->why)();
    }
}
