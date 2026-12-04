<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Process\ExternalTool;
use App\Core\Process\ManagedToolLocations;
use Tests\Support\Process\FixedManagedToolLocations;

/**
 * {@see ManagedToolLocations} fixtures for tests that are not about managed installs.
 *
 * Most {@see \App\Core\Process\ToolLocator} cases are about `PATH`, configured paths and
 * quoting. They need the managed-tools probe to be absent rather than mocked, so that what they
 * assert is unambiguously about the mechanism under test.
 */
final class ManagedTools
{
    /** Nothing has been installed by the app, which is the state of every ordinary install. */
    public static function none(): ManagedToolLocations
    {
        return new class implements ManagedToolLocations {
            public function pathFor(ExternalTool $tool): ?string
            {
                return null;
            }
        };
    }

    /**
     * A managed copy at an explicit path, for the cases that are about precedence.
     *
     * @param array<string, string> $paths absolute path per {@see ExternalTool} case value
     */
    public static function at(array $paths): ManagedToolLocations
    {
        return new FixedManagedToolLocations($paths);
    }
}
