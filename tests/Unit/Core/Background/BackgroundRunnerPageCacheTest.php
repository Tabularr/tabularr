<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Background;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The background runner holds its library page cache to {@see SettingsRegistry::BACKGROUND_RUNNER_CACHE_MB}.
 *
 * Its duties read a few rows a tick, and the episode order groups duty reads a batch of series at
 * a time, so none of them needs the cache the folder view is sized for. A cache SQLite fills stays
 * filled for the life of the process, and a runner on a large library filled a 64 MB cache within
 * seconds of its first episode order groups pass and held it until it ended.
 */
final class BackgroundRunnerPageCacheTest extends TestCase
{
    private const string SCRIPT = __DIR__ . '/../../../../bin/background-runner.php';

    public function testTheRunnerHoldsItsCacheBeforeItsStartUpWork(): void
    {
        $source = (string) file_get_contents(self::SCRIPT);

        $hold = strpos($source, '->holdPageCacheTo(SettingsRegistry::BACKGROUND_RUNNER_CACHE_MB)');
        self::assertNotFalse($hold, 'bin/background-runner.php must hold its library page cache.');

        // The start-up work reads the library, the file name index rebuild above all, so the
        // ceiling is lowered before the first of it rather than after the cache has filled.
        $firstWork = strpos($source, '$builtInPresets->sync()');
        self::assertNotFalse($firstWork);
        self::assertLessThan($firstWork, $hold);
    }

    public function testTheHeldCacheIsBelowTheSmallestAutomaticCeiling(): void
    {
        self::assertLessThan(SettingsRegistry::LIBRARY_CACHE_AUTO_MIN_MB, SettingsRegistry::BACKGROUND_RUNNER_CACHE_MB);
    }

    /** The runner asks the container for the port, so the library connection has to answer it. */
    public function testTheContainerBindsThePortToTheLibraryConnection(): void
    {
        $definitions = (string) file_get_contents(__DIR__ . '/../../../../src/Kernel/Definitions/CoreDefinitions.php');

        self::assertMatchesRegularExpression('/PageCacheCeiling::class\s*=>\s*\\\\DI\\\\get\(MainDatabase::class\)/', $definitions);
    }
}
