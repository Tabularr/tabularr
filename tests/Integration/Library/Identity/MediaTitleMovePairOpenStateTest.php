<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Core\Utils\RowCast;
use App\Library\Identity\MediaTitleMovePairRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Library/Identity/MediaTitleMovePairRepository.php
 *
 * The count of moved titles reads the stored `open` state of each pair through its index, and the
 * state follows the files: a scan marks the pairs of the titles it changed, Keep Both closes a pair,
 * and the open pairs read from the files set every other pair, so a write a scan did not make, such
 * as a file restored to the old title, is caught up. A pair whose state is right is not written.
 */
final class MediaTitleMovePairOpenStateTest extends LibraryMutationDatabaseTest
{
    private MediaTitleMovePairRepository $pairs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pairs = new MediaTitleMovePairRepository($this->main, $this->logger, $this->factory);
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
                     (1, 'A', '/m/old/A', 'movie', 'now', 'now'), (2, 'A', '/m/new/A', 'movie', 'now', 'now'),
                     (3, 'B', '/m/old/B', 'series', 'now', 'now'), (4, 'B', '/m/new/B', 'series', 'now', 'now')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'title', 'now', 'now'), (2, 2, 'title', 'now', 'now'), (3, 3, 'title', 'now', 'now'), (4, 4, 'title', 'now', 'now')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason) VALUES
                     (1, 1, '/m/old/A/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now', 'now', 'missing'),
                     (2, 2, '/m/new/A/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now', NULL, NULL),
                     (3, 3, '/m/old/B/b.mkv', 'b.mkv', 'mkv', 1, 1, 'now', 'now', 'moved'),
                     (4, 4, '/m/new/B/b.mkv', 'b.mkv', 'mkv', 1, 1, 'now', NULL, NULL)");
    }

    public function testARecordedPairIsMarkedAndTheCountReadsTheStoredState(): void
    {
        self::assertSame(2, self::assertSucceeded($this->pairs->record([[1, 2], [3, 4]], 'now')));
        self::assertSame(2, self::assertSucceeded($this->pairs->countOpen()));
        self::assertSame(1, self::assertSucceeded($this->pairs->countOpen(['series'])));

        // A write that is no scan leaves the stored state as it was, which the count reads.
        $this->exec('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = 1');
        self::assertSame(2, self::assertSucceeded($this->pairs->countOpen()));
        self::assertTrue(self::assertSucceeded($this->pairs->findOpen(1)) === null, 'Keep as One still reads the files.');
    }

    public function testTheOpenPairsReadFromTheFilesSetTheStoredState(): void
    {
        self::assertSucceeded($this->pairs->record([[1, 2], [3, 4]], 'now'));
        $this->exec('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = 1');

        $open = self::assertSucceeded($this->pairs->openPairIds());
        self::assertSame([2], $open);
        self::assertSame(1, self::assertSucceeded($this->pairs->markOpen($open)));
        self::assertSame(0, self::assertSucceeded($this->pairs->markOpen($open)), 'A pair whose state is right is not written.');
        self::assertSame(1, self::assertSucceeded($this->pairs->countOpen()));
    }

    public function testAScanMarksThePairsOfTheTitlesItChanged(): void
    {
        self::assertSucceeded($this->pairs->record([[1, 2], [3, 4]], 'now'));
        $this->exec('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id IN (1, 3)');

        self::assertSame(1, self::assertSucceeded($this->pairs->markOpenOf([1])));
        self::assertSame(['1:0', '2:1'], $this->states(), 'Only the pair of the changed title moved.');
        self::assertSame(0, self::assertSucceeded($this->pairs->markOpenOf([1, 2])));
    }

    public function testKeepBothClosesThePair(): void
    {
        self::assertSucceeded($this->pairs->record([[1, 2]], 'now'));
        self::assertSame(1, self::assertSucceeded($this->pairs->keepApart(1, 'now')));
        self::assertSame(['1:0'], $this->states());
        self::assertSame(0, self::assertSucceeded($this->pairs->countOpen()));
    }

    /** @return list<string> */
    private function states(): array
    {
        return array_map(static fn(array $row): string => RowCast::string($row['state'] ?? null), $this->rows("SELECT id || ':' || open AS state FROM media_title_move_pairs ORDER BY id"));
    }
}
