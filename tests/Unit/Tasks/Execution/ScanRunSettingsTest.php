<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\ScanRunSettings;
use PHPUnit\Framework\TestCase;

final class ScanRunSettingsTest extends TestCase
{
    public function testDuplicateRootsAndLibraryOrderingDoNotNarrowTheScope(): void
    {
        self::assertSame('All libraries', ScanRunSettings::scope(
            ['target_paths' => [4 => '/media/movies/', 8 => '/media/tv', 10 => '/media/tv/']],
            [],
            [3 => '/media/tv/', 6 => '/media/movies', 9 => '/media/movies/'],
        ));
        self::assertSame('Selected paths', ScanRunSettings::scope(['target_paths' => []], ['/media/tv'], []));
    }

    public function testExplicitRootsCoverAllLibrariesEvenWhenRunAllIsFalse(): void
    {
        self::assertSame('All libraries', ScanRunSettings::scope(['run_all' => false], ['/media/tv/', '/media/movies'], ['/media/movies/', '/media/tv']));
    }

    public function testExplicitSubsetOverridesRunAllAndLibraryIds(): void
    {
        self::assertSame('Selected paths', ScanRunSettings::scope(['run_all' => true, 'library_ids' => [2], 'target_paths' => ['/media/tv']], ['/media/movies'], ['/media/movies', '/media/tv']));
    }

    public function testLibrarySelectorAppliesOnlyWithoutExplicitPaths(): void
    {
        self::assertSame('All libraries', ScanRunSettings::scope(['run_all' => true], [], []));
        self::assertSame('Selected libraries', ScanRunSettings::scope(['library_ids' => [2]], [], []));
    }
}
