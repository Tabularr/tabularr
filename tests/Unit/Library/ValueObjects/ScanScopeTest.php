<?php

declare(strict_types=1);

namespace Tests\Unit\Library\ValueObjects;

use App\Library\ValueObjects\ScanScope;
use App\Library\ValueObjects\UnreachableDirectory;
use PHPUnit\Framework\TestCase;

/** Scan coverage and root availability describe separate facts. */
final class ScanScopeTest extends TestCase
{
    public function testAnUnscopedAllLibraryScanIsAvailableWithoutExplicitDirectories(): void
    {
        $scope = new ScanScope([], [], [], coversEveryLibrary: true);

        self::assertTrue($scope->coversEveryLibrary);
        self::assertFalse($scope->isFullyUnavailable());
        self::assertFalse($scope->isNarrowed());
    }

    public function testARefusedRootDoesNotBecomeAnUnscopedAllLibraryScan(): void
    {
        $scope = new ScanScope([], [], [new UnreachableDirectory('/offline', 'Storage is unavailable.')]);

        self::assertFalse($scope->coversEveryLibrary);
        self::assertTrue($scope->isFullyUnavailable());
        self::assertTrue($scope->isNarrowed());
    }

    /** A directory entry resolved to a file is walked from the scope, not from the run's options. */
    public function testADirectoryEntryThatBecameAFileNarrowsTheScope(): void
    {
        $scope = new ScanScope([], ['/lib/Films/Loose (2001).mkv'], directoriesBecameFiles: true);

        self::assertFalse($scope->isFullyUnavailable());
        self::assertTrue($scope->isNarrowed());
    }
}
