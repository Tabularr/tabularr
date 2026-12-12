<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use App\Core\Process\ExternalTool;
use App\Core\Process\ManagedToolLocations;

/**
 * A {@see ManagedToolLocations} answering from a fixed path per tool and counting the questions,
 * so a test can see how often the programs Tabularr installed are looked at.
 */
final class CountingManagedToolLocations implements ManagedToolLocations
{
    /** How many times a tool's path was asked for. */
    public int $asked = 0;

    /** @param array<string, string> $paths absolute path per {@see ExternalTool} case value */
    public function __construct(private readonly array $paths) {}

    public function pathFor(ExternalTool $tool): ?string
    {
        $this->asked++;

        return $this->paths[$tool->value] ?? null;
    }
}
