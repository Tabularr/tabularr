<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\MediaMutationKind;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see MediaMutationFact}. The eight named factories the reconciler records for a
 * persisted media mutation, each of which the row-mutation layer maps to a browser RowAction.
 *
 * Pinned per factory: the {@see MediaMutationKind} it stamps, whether it carries a source id
 * (the soft-deleted predecessor) or null (a pure add), and whether it produces new ids or an
 * empty list (a pure removal). A kind/id swap here silently mislabels a browser row update.
 */
final class MediaMutationFactTest extends TestCase
{
    public function testContentReplacedKeepsSourceAndOneNewId(): void
    {
        $fact = MediaMutationFact::contentReplaced(10, 20);

        self::assertSame(MediaMutationKind::ContentReplaced, $fact->kind);
        self::assertSame(10, $fact->sourceMediaFileId);
        self::assertSame([20], $fact->newMediaFileIds);
    }

    public function testRenamedCarriesSourceAndNewId(): void
    {
        $fact = MediaMutationFact::renamed(10, 20);

        self::assertSame(MediaMutationKind::Renamed, $fact->kind);
        self::assertSame(10, $fact->sourceMediaFileId);
        self::assertSame([20], $fact->newMediaFileIds);
    }

    public function testMovedCarriesSourceAndNewId(): void
    {
        $fact = MediaMutationFact::moved(10, 20);

        self::assertSame(MediaMutationKind::Moved, $fact->kind);
        self::assertSame(10, $fact->sourceMediaFileId);
        self::assertSame([20], $fact->newMediaFileIds);
    }

    /** A new path in the same folder is a rename, and a new folder a move. */
    public function testRelocatedIsARenameInItsFolderAndAMoveOutOfIt(): void
    {
        $renamed = MediaMutationFact::relocated(10, 20, '/media/tv/Show/A [x].mkv', '/media/tv/Show/A.mkv');
        $moved = MediaMutationFact::relocated(10, 20, '/media/tv/Show/A.mkv', '/media/tv/Show/Season 01/B.mkv');

        self::assertSame(
            [MediaMutationKind::Renamed, 10, [20], MediaMutationKind::Moved, 10, [20]],
            [$renamed->kind, $renamed->sourceMediaFileId, $renamed->newMediaFileIds, $moved->kind, $moved->sourceMediaFileId, $moved->newMediaFileIds],
        );
    }

    /** A rename in its folder empties no folder, so it names none. */
    public function testOnlyAFileThatLeftItsFolderNamesFolders(): void
    {
        $folders = static fn(MediaMutationFact $fact): array => [$fact->leftFolder, $fact->newFolder];

        self::assertSame([null, null], $folders(MediaMutationFact::relocated(10, 20, '/m/Show/A.mkv', '/m/Show/B.mkv')));
        self::assertSame(['/m/Show', '/m/Show/Season 01'], $folders(MediaMutationFact::relocated(10, 20, '/m/Show/A.mkv', '/m/Show/Season 01/A.mkv')));
        self::assertSame(['C:/m/Show', null], $folders(MediaMutationFact::movedOutOfEveryLibrary(10, 'C:\\m\\Show\\A.mkv')));
        self::assertSame(['/m/Show', null], $folders(MediaMutationFact::trashed(10, '/m/Show/A.mkv')));
        self::assertSame(['/m/Show', null], $folders(MediaMutationFact::auxConsumed(10, '/m/Show/A.srt')));
    }

    public function testAMoveOutOfEveryLibraryHasNoSuccessor(): void
    {
        $fact = MediaMutationFact::movedOutOfEveryLibrary(10, '/m/Show/A.mkv');

        self::assertSame([MediaMutationKind::Moved, 10, []], [$fact->kind, $fact->sourceMediaFileId, $fact->newMediaFileIds]);
    }

    public function testTrashedIsAPureRemovalWithNoSuccessor(): void
    {
        $fact = MediaMutationFact::trashed(10);

        self::assertSame(MediaMutationKind::Trashed, $fact->kind);
        self::assertSame(10, $fact->sourceMediaFileId);
        self::assertSame([], $fact->newMediaFileIds);
    }

    public function testAuxConsumedIsAPureRemovalWithNoSuccessor(): void
    {
        $fact = MediaMutationFact::auxConsumed(10);

        self::assertSame(MediaMutationKind::AuxConsumed, $fact->kind);
        self::assertSame(10, $fact->sourceMediaFileId);
        self::assertSame([], $fact->newMediaFileIds);
    }

    public function testSidecarAddedIsAPureAddWithNoPredecessor(): void
    {
        $fact = MediaMutationFact::sidecarAdded(20);

        self::assertSame(MediaMutationKind::SidecarAdded, $fact->kind);
        self::assertNull($fact->sourceMediaFileId);
        self::assertSame([20], $fact->newMediaFileIds);
    }

    public function testIndependentAddedIsAPureAddWithNoPredecessor(): void
    {
        $fact = MediaMutationFact::independentAdded(20);

        self::assertSame(MediaMutationKind::IndependentAdded, $fact->kind);
        self::assertNull($fact->sourceMediaFileId);
        self::assertSame([20], $fact->newMediaFileIds);
    }

    public function testSplitIntoIndependentKeepsSourceAndAllNewIdsReindexed(): void
    {
        // A non-zero-based key set must come back as a clean 0-based list (array_values).
        $fact = MediaMutationFact::splitIntoIndependent(10, [3 => 21, 7 => 22, 9 => 23]);

        self::assertSame(MediaMutationKind::SplitIntoIndependent, $fact->kind);
        self::assertSame(10, $fact->sourceMediaFileId);
        self::assertSame([21, 22, 23], $fact->newMediaFileIds);
    }
}
