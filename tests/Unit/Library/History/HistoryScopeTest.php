<?php

declare(strict_types=1);

namespace Tests\Unit\Library\History;

use App\Library\History\HistoryScope;
use PHPUnit\Framework\TestCase;

/** A task run's targets become one history scope, the same for every task that reads it. */
final class HistoryScopeTest extends TestCase
{
    public function testARunOverEveryLibraryIgnoresTheTargetsItWasHanded(): void
    {
        self::assertEquals(HistoryScope::everyLibrary(), HistoryScope::forTargets(true, ['/movies'], ['/movies/A.mkv'], true));
    }

    public function testEachFileTargetAlsoCoversAFolderOfThatName(): void
    {
        $scope = HistoryScope::forTargets(false, ['/movies/Kept'], ['/movies/Gone'], true);

        self::assertSame([], $scope->libraryIds);
        self::assertSame(['/movies/Kept', '/movies/Gone'], $scope->directories, 'Run Task sends a folder gone from disk as a file.');
        self::assertSame(['/movies/Gone'], $scope->files);
        self::assertTrue($scope->removedLibraries);
        self::assertFalse(HistoryScope::forTargets(false, ['/movies'], [])->removedLibraries);
    }
}
