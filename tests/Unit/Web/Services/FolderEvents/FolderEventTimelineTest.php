<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\FolderEvents;

use App\Web\Services\FolderEvents\FolderEvent;
use App\Web\Services\FolderEvents\FolderEventTimeline;
use App\Web\Services\FolderEvents\FolderFile;
use App\Web\Services\FolderEvents\FolderFileChange;
use PHPUnit\Framework\TestCase;

/** What a title's rows and change log say happened, one event per file and change. */
final class FolderEventTimelineTest extends TestCase
{
    private const int T = 1_790_000_000;

    private static function file(int $id, string $path, int $found, ?int $ended = null, string $reason = '', ?string $hash = null, int $item = 1, int $size = 100): FolderFile
    {
        $name = basename($path);

        return new FolderFile($id, $item, $path, $name, strtolower(pathinfo($name, PATHINFO_EXTENSION)), $size, $hash, gmdate('Y-m-d H:i:s', $found), $found, $ended, $reason);
    }

    /**
     * @param list<FolderFile> $files
     * @param list<FolderFileChange> $changes
     * @param list<FolderFile> $others
     * @return list<string> `kind old>new@seconds` in time order
     */
    private static function read(array $files, array $changes = [], array $others = []): array
    {
        $events = FolderEventTimeline::events($files, $others, $changes);
        usort($events, static fn(FolderEvent $a, FolderEvent $b): int => [$a->at, $a->fileId()] <=> [$b->at, $b->fileId()]);

        return array_map(
            static fn(FolderEvent $event): string => $event->kind->value . ' ' . ($event->old->id ?? '') . '>' . ($event->new->id ?? '') . '@' . ($event->at - self::T),
            $events,
        );
    }

    public function testAFileWithNoPastIsFound(): void
    {
        self::assertSame(['found >1@0'], self::read([self::file(1, '/t/a.mkv', self::T)]));
    }

    /** A scan's rename is one event, not a removal and an arrival. */
    public function testAScansRenameIsOneEvent(): void
    {
        self::assertSame(['found >1@0', 'renamed 1>2@500'], self::read([
            self::file(1, '/t/a.mkv', self::T, self::T + 500, 'renamed', 'h'),
            self::file(2, '/t/b.mkv', self::T + 500, hash: 'h'),
        ]));
    }

    public function testAScansMoveNamesBothFolders(): void
    {
        self::assertSame(['found >1@0', 'moved 1>2@500'], self::read([
            self::file(1, '/t/S1/a.mkv', self::T, self::T + 500, 'moved', 'h'),
            self::file(2, '/t/S2/a.mkv', self::T + 500, hash: 'h'),
        ]));
    }

    /** The same bytes at another size are another file, so nothing says where the first one went. */
    public function testAMoveWithNoMatchHasNoDestination(): void
    {
        self::assertSame(['found >1@0', 'moved 1>@500', 'found >2@500'], self::read([
            self::file(1, '/t/S1/a.mkv', self::T, self::T + 500, 'moved', 'h'),
            self::file(2, '/t/S2/b.mkv', self::T + 500, hash: 'h', item: 2, size: 7),
        ]));
    }

    public function testAFileMovedToAnotherTitleNamesItsRowThere(): void
    {
        self::assertSame(['found >1@0', 'moved 1>9@500'], self::read(
            [self::file(1, '/t/a.mkv', self::T, self::T + 500, 'moved', 'h')],
            others: [self::file(9, '/u/a.mkv', self::T + 500, hash: 'h', item: 5)],
        ));
    }

    public function testAFileMovedFromAnotherTitleIsNotFound(): void
    {
        self::assertSame(['moved 9>10@500'], self::read(
            [self::file(10, '/t/a.mkv', self::T + 500, hash: 'h')],
            others: [self::file(9, '/u/a.mkv', self::T, self::T + 500, 'moved', 'h', 5)],
        ));
    }

    /** A removal at another second is another event, so it says nothing about this file. */
    public function testAMoveElsewhereAtAnotherTimeIsNotThisFiles(): void
    {
        self::assertSame(['found >10@500'], self::read(
            [self::file(10, '/t/a.mkv', self::T + 500, hash: 'h')],
            others: [self::file(9, '/u/a.mkv', self::T, self::T + 499, 'moved', 'h', 5)],
        ));
    }

    public function testAMissingFileWithALaterVersionWasReplaced(): void
    {
        self::assertSame(['found >1@0', 'replaced 1>2@503'], self::read([
            self::file(1, '/t/Show - S01E01 [720p].mkv', self::T, self::T + 500, 'missing'),
            self::file(2, '/t/Show - S01E01 [1080p].mkv', self::T + 503),
        ]));
    }

    /** The import of an upgrade is often found before the scan that misses the old file. */
    public function testAReplacementFoundBeforeTheRemovalPairs(): void
    {
        self::assertSame(['found >1@0', 'replaced 1>2@500'], self::read([
            self::file(1, '/t/a.mkv', self::T, self::T + 500, 'missing'),
            self::file(2, '/t/b.mkv', self::T + 400),
        ]));
    }

    public function testAFileFoundOutsideTheWindowDidNotReplaceIt(): void
    {
        self::assertSame(['found >1@0', 'missing 1>@500', 'found >2@86901'], self::read([
            self::file(1, '/t/a.mkv', self::T, self::T + 500, 'missing'),
            self::file(2, '/t/b.mkv', self::T + 86_901),
        ]));
    }

    public function testASubtitleDoesNotReplaceAVideoOrAnotherLanguage(): void
    {
        self::assertSame(['found >1@0', 'missing 1>@500', 'found >2@500', 'found >3@500'], self::read([
            self::file(1, '/t/a.en.srt', self::T, self::T + 500, 'missing'),
            self::file(2, '/t/a.ja.srt', self::T + 500),
            self::file(3, '/t/a.mkv', self::T + 500),
        ]));
    }

    /** A line holds the versions of one file, so a file is replaced by the next file of its own line, not by another episode's. */
    public function testAFileIsReplacedOnItsOwnLineOnly(): void
    {
        self::assertSame(['found >1@0', 'found >2@500', 'replaced 1>3@500'], self::read([
            self::file(1, '/t/S01E01 [720p].mkv', self::T, self::T + 500, 'missing', item: 1),
            self::file(2, '/t/S01E02 [1080p].mkv', self::T + 500, item: 2),
            self::file(3, '/t/S01E01 [1080p].mkv', self::T + 500, item: 1),
        ]));
    }

    /** A movie's video is replaced by the next video of its line, whatever the release is called, and a video of another line is no replacement. */
    public function testAMoviesVideoIsReplacedByItsNextVideo(): void
    {
        self::assertSame(['found >1@0', 'replaced 1>2@500'], self::read([
            self::file(1, '/t/Movie [a] -X.mkv', self::T, self::T + 500, 'missing'),
            self::file(2, '/t/Movie [b] -Y.mkv', self::T + 500),
        ]));
        self::assertSame(['found >1@0', 'missing 1>@500', 'found >2@500'], self::read([
            self::file(1, '/t/Movie [a] -X.mkv', self::T, self::T + 500, 'missing'),
            self::file(2, '/t/Movie [b] -Y.mkv', self::T + 500, item: 2),
        ]));
    }

    /** Two files cannot both be replaced by one, so the second is missing. */
    public function testOneFileReplacesOneFile(): void
    {
        self::assertSame(['found >1@0', 'found >2@0', 'missing 2>@500', 'replaced 1>3@500'], self::read([
            self::file(1, '/t/a.mkv', self::T, self::T + 500, 'missing'),
            self::file(2, '/t/b.mkv', self::T, self::T + 500, 'missing'),
            self::file(3, '/t/c.mkv', self::T + 500),
        ]));
    }

    public function testAMissingFileWithTheSameContentUnderANewNameWasRenamed(): void
    {
        self::assertSame(['found >1@0', 'renamed 1>2@500'], self::read([
            self::file(1, '/t/a.mkv', self::T, self::T + 500, 'missing', 'h'),
            self::file(2, '/t/b.mkv', self::T + 502, hash: 'h'),
        ]));
    }

    public function testAFileChangedAtItsOwnPath(): void
    {
        foreach (['changed', 'moved'] as $reason) {
            self::assertSame(['found >1@0', 'changed 1>2@500'], self::read([
                self::file(1, '/t/a.mkv', self::T, self::T + 500, $reason, 'h'),
                self::file(2, '/t/a.mkv', self::T + 500, hash: 'i'),
            ]), $reason);
        }
    }

    public function testAFileBackAtAPathThatHadGoneMissingCameBack(): void
    {
        self::assertSame(['found >1@0', 'missing 1>@500', 'returned >2@200000'], self::read([
            self::file(1, '/t/a.mkv', self::T, self::T + 500, 'missing'),
            self::file(2, '/t/a.mkv', self::T + 200_000),
        ]));
    }

    public function testRowsThatEndedOnTheirOwn(): void
    {
        self::assertSame(
            ['trashed 1>@1', 'trashed 2>@2', 'consumed 3>@3', 'removed 4>@4', 'removed 5>@5'],
            array_values(array_filter(self::read([
                self::file(1, '/t/1.mkv', self::T, self::T + 1, 'trashed'),
                self::file(2, '/t/2.mkv', self::T, self::T + 2, 'folder_trashed'),
                self::file(3, '/t/3.mkv', self::T, self::T + 3, 'consumed'),
                self::file(4, '/t/4.mkv', self::T, self::T + 4, 'library_deleted'),
                self::file(5, '/t/5.mkv', self::T, self::T + 5, 'rolled_back'),
                // A second row for one live path is the database's, not the file's.
                self::file(6, '/t/6.mkv', self::T, self::T + 6, 'duplicate_live_path'),
            ]), static fn(string $line): bool => !str_starts_with($line, 'found'))),
        );
    }

    public function testATasksChangeHoldsBothRowsOnce(): void
    {
        self::assertSame(['found >1@0', 'task 1>2@501'], self::read(
            [self::file(1, '/t/a.mkv', self::T, self::T + 500, 'processed'), self::file(2, '/t/b.mkv', self::T + 500)],
            [new FolderFileChange(1, 2, 7, 'k', 'evaluated', 'Removed 1 track', self::T + 501)],
        ));
    }

    public function testATasksRenameAndMoveReadAsThem(): void
    {
        foreach (['renamed', 'moved'] as $reason) {
            self::assertSame(['found >1@0', $reason . ' 1>2@500'], self::read(
                [self::file(1, '/t/a.mkv', self::T, self::T + 500, $reason), self::file(2, '/t/b.mkv', self::T + 500)],
                [new FolderFileChange(1, 2, 7, 'k', 'evaluated', '', self::T + 500)],
            ), $reason);
        }
    }

    /** A run that tagged a file also says it evaluated it, and the tags alone are shown. */
    public function testTagsStandForTheRunThatAddedThem(): void
    {
        self::assertSame(['found >1@0', 'tagged 1>@5', 'tagged 1>@5'], self::read(
            [self::file(1, '/t/a.mkv', self::T)],
            [
                new FolderFileChange(1, null, 7, 'k', 'evaluated', 'Added 2 tags', self::T + 5),
                new FolderFileChange(1, null, 7, 'k', 'media_manager_tag_added', 'amzn', self::T + 5),
                new FolderFileChange(1, null, 7, 'k', 'media_manager_tag_added', 'flux', self::T + 5),
            ],
        ));
    }

    public function testATaskThatTrashedAFileIsOneEvent(): void
    {
        self::assertSame(['found >1@0', 'trashed 1>@501'], self::read(
            [self::file(1, '/t/a.mkv', self::T, self::T + 500, 'trashed')],
            [new FolderFileChange(1, null, 7, 'k', 'evaluated', 'Moved to the trash', self::T + 501)],
        ));
    }

    /** A change long before the trash is the change, and the trash is its own event. */
    public function testAnEarlierChangeInPlaceIsNotTheTrash(): void
    {
        self::assertSame(['found >1@0', 'task 1>@100', 'trashed 1>@500'], self::read(
            [self::file(1, '/t/a.mkv', self::T, self::T + 500, 'trashed')],
            [new FolderFileChange(1, null, 7, 'k', 'evaluated', '', self::T + 100)],
        ));
    }

    public function testARestoreNamesTheRestoredRow(): void
    {
        // The log points from the row set aside to the row put back, which is live again.
        self::assertSame(['found >1@0', 'task 1>2@100', 'restored 2>1@500'], self::read(
            [self::file(1, '/t/a.mkv', self::T), self::file(2, '/t/b.mkv', self::T + 100, self::T + 500, 'rolled_back')],
            [
                new FolderFileChange(1, 2, 7, 'k', 'evaluated', '', self::T + 100),
                new FolderFileChange(2, 1, null, '', 'restored', '', self::T + 500),
            ],
        ));
        self::assertSame(['found >1@0', 'restored >1@500'], self::read(
            [self::file(1, '/t/a.mkv', self::T)],
            [new FolderFileChange(1, null, null, '', 'restored', '', self::T + 500)],
        ));
    }

    public function testAChangeOfAFileNoLongerRecordedIsLeftOut(): void
    {
        self::assertSame(['found >1@0'], self::read([self::file(1, '/t/a.mkv', self::T)], [new FolderFileChange(99, 98, 7, 'k', 'evaluated', '', self::T + 1)]));
    }
}
