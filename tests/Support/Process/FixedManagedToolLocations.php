<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use App\Core\Process\ExternalTool;
use App\Core\Process\ManagedToolLocations;

/**
 * A {@see ManagedToolLocations} answering from a fixed path per tool.
 *
 * It is named rather than anonymous because its constructor types live in a docblock, and
 * PHPStan reads an anonymous class's docblocks as empty when its path-hash lookup misses.
 */
final class FixedManagedToolLocations implements ManagedToolLocations
{
    /** @param array<string, string> $paths absolute path per {@see ExternalTool} case value */
    public function __construct(private readonly array $paths) {}

    public function pathFor(ExternalTool $tool): ?string
    {
        return $this->paths[$tool->value] ?? null;
    }
}
