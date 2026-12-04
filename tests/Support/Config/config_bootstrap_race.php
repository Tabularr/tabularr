<?php

declare(strict_types=1);

namespace Tests\Support\Config;

/** Controls the winning bootstrap and the clock in isolated config-loading tests. */
final class ConfigBootstrapRace
{
    public static bool $deferWrite = false;
    public static ?string $pendingPath = null;
    public static int $elapsedMicroseconds = 0;

    /** @var list<int> */
    public static array $waits = [];
}

namespace App\Config\Loading;

use Tests\Support\Config\ConfigBootstrapRace;

/**
 * Simulates another bootstrap winning exclusive creation in an isolated test.
 * @return resource|false
 */
function fopen(string $path, string $mode): mixed
{
    if ($mode === 'x') {
        \file_put_contents($path, ConfigBootstrapRace::$deferWrite ? '' : '{"winner":"keep"}');
        if (ConfigBootstrapRace::$deferWrite) {
            ConfigBootstrapRace::$pendingPath = $path;
        }

        return false;
    }

    return \fopen($path, $mode);
}

/** Advances the test clock and fills the reserved document on the first wait. */
function usleep(int $microseconds): void
{
    ConfigBootstrapRace::$waits[] = $microseconds;
    ConfigBootstrapRace::$elapsedMicroseconds += $microseconds;
    if (ConfigBootstrapRace::$pendingPath !== null) {
        \file_put_contents(ConfigBootstrapRace::$pendingPath, '{"winner":"keep"}');
        ConfigBootstrapRace::$pendingPath = null;
    }
}

/** Returns the elapsed test time in nanoseconds. */
function hrtime(bool $asNumber): int
{
    return ConfigBootstrapRace::$elapsedMicroseconds * 1_000;
}
