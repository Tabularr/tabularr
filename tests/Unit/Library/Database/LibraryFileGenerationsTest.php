<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Database;

use App\Core\Utils\RowCast;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Pins the triggers behind `library_file_generations`. A folder count is served only while
 * the generations it was stamped with stand, so a write that can change a count and does not
 * advance one serves a stale count until something unrelated advances it. A new file fires no
 * trigger and raises the `media_files` sequence instead, which the stamp also reads.
 *
 * {@see testEveryMediaFilesColumnIsWatchedOrNamedAsUncounted()} is the guard for later code:
 * a new media_files column fails it until someone decides whether a count reads it.
 */
final class LibraryFileGenerationsTest extends LibraryMutationDatabaseTest
{
    /** The columns an unfiltered count reads, which the update trigger watches. */
    private const array WATCHED = ['media_item_id', 'library_id', 'file_path', 'filename', 'deleted_at'];

    /** Columns no count reads. `directory` is generated from file_path and filename. */
    private const array UNCOUNTED = [
        'id', 'file_extension', 'file_size', 'edge_hash', 'file_mtime', 'deleted_reason', 'created_at', 'directory',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // The identity chain's foreign keys are not what these tests measure.
        $this->exec('PRAGMA foreign_keys = OFF');
        $this->exec("INSERT INTO libraries (id, name) VALUES (1, 'TV'), (2, 'Movies')");
    }

    public function testEveryMediaFilesColumnIsWatchedOrNamedAsUncounted(): void
    {
        $columns = array_map(static fn(array $row): string => RowCast::string($row['name'] ?? null), $this->rows("SELECT name FROM pragma_table_xinfo('media_files')"));
        $named = [...self::WATCHED, ...self::UNCOUNTED];
        sort($columns);
        sort($named);

        self::assertSame($named, $columns);
    }

    /** An insert raises the sequence the stamp reads, even with an id given by hand. */
    public function testAnInsertRaisesTheSequenceAndNoGeneration(): void
    {
        $this->insertFile(1, 1, '/tv/Show/Season 01/a.mkv');
        self::assertSame(1, $this->sequence());

        $this->insertFile(40, 1, '/tv/Show/Season 01/b.mkv');
        self::assertSame(40, $this->sequence());

        self::assertSame([], $this->generations());
    }

    public function testAFileOutsideEveryLibraryAdvancesRowZero(): void
    {
        $this->insertFile(1, null, '/elsewhere/a.mkv');

        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE id = 1");

        self::assertSame([0 => 2], $this->generations(), 'The old and the new library are both row 0.');
    }

    /** @return iterable<string, array{string}> */
    public static function watchedChanges(): iterable
    {
        yield 'item' => ['media_item_id = 99'];
        yield 'path' => ["file_path = '/tv/Show/Season 02/a.mkv'"];
        yield 'filename' => ["filename = 'b.mkv'"];
        yield 'soft delete' => ["deleted_at = '2026-10-21 00:00:00'"];
    }

    #[DataProvider('watchedChanges')]
    public function testAWatchedChangeAdvancesTheLibrary(string $set): void
    {
        $this->insertFile(1, 1, '/tv/Show/Season 01/a.mkv');
        $before = $this->generations()[1] ?? 0;

        $this->exec('UPDATE media_files SET ' . $set . ' WHERE id = 1');

        self::assertGreaterThan($before, $this->generations()[1]);
    }

    public function testMovingLibraryAdvancesBothLibraries(): void
    {
        $this->insertFile(1, 1, '/media/a.mkv');

        $this->exec('UPDATE media_files SET library_id = 2 WHERE id = 1');

        self::assertSame([1 => 1, 2 => 1], $this->generations());
    }

    /** @return iterable<string, array{string}> */
    public static function uncountedChanges(): iterable
    {
        yield 'size and mtime' => ['file_size = 2048, file_mtime = 2'];
        yield 'edge hash' => ["edge_hash = X'00'"];
        yield 'reason' => ["deleted_reason = 'moved'"];
        yield 'same path' => ["file_path = '/tv/Show/Season 01/a.mkv'"];
    }

    #[DataProvider('uncountedChanges')]
    public function testAChangeNoCountReadsLeavesTheGenerations(string $set): void
    {
        $this->insertFile(1, 1, '/tv/Show/Season 01/a.mkv');

        $this->exec('UPDATE media_files SET ' . $set . ' WHERE id = 1');

        self::assertSame([], $this->generations());
    }

    public function testADeleteAdvancesTheLibrary(): void
    {
        $this->insertFile(1, 1, '/tv/a.mkv');

        $this->exec('DELETE FROM media_files WHERE id = 1');

        self::assertSame([1 => 1], $this->generations());
    }

    /** The media type scope reads the primary entry link, so linking or unlinking it advances. */
    public function testThePrimaryEntryLinkAdvancesTheLibrariesOfItsLiveFiles(): void
    {
        $this->insertFile(1, 1, '/tv/Show/a.mkv', 7);
        $this->insertFile(2, 2, '/movies/gone.mkv', 7, '2026-10-21 00:00:00');

        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (5, 7, 1, 1, 'now')");
        self::assertSame([1 => 1], $this->generations(), 'The deleted file in library 2 is in no count.');

        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (6, 7, 1, 2, 'now')");
        self::assertSame([1 => 1], $this->generations(), 'A second entry is not the primary link.');

        $this->exec('DELETE FROM media_entry_items WHERE media_entry_id = 5');
        self::assertSame([1 => 2], $this->generations());
    }

    public function testDeletingAnItemAdvancesTheLibrariesOfItsLiveFiles(): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (7, 1, 'now', 'now')");
        $this->insertFile(1, 1, '/tv/Show/a.mkv', 7);

        $this->exec('DELETE FROM media_items WHERE id = 7');

        self::assertSame([1 => 1], $this->generations());
    }

    /** A rolled-back write leaves no generation behind, because the trigger rolls back with it. */
    public function testARolledBackWriteLeavesTheGenerations(): void
    {
        $this->insertFile(1, 1, '/tv/a.mkv');

        $this->exec('BEGIN');
        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE id = 1");
        $this->exec('ROLLBACK');

        self::assertSame([], $this->generations());
    }

    private function insertFile(int $id, ?int $libraryId, string $path, int $itemId = 1, ?string $deletedAt = null): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, deleted_at, created_at)
             VALUES (:id, :item, :library, :path, :name, :ext, 1024, 1, :deleted, :created)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $stmt->bindValue(':library', $libraryId, $libraryId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':name', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':ext', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $stmt->bindValue(':deleted', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':created', '2026-10-21 00:00:00', SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute(), $this->db->lastErrorMsg());
        $stmt->close();
    }

    private function sequence(): int
    {
        return RowCast::int($this->rows("SELECT seq FROM sqlite_sequence WHERE name = 'media_files'")[0]['seq'] ?? null);
    }

    /** @return array<int, int> */
    private function generations(): array
    {
        $generations = [];
        foreach ($this->rows('SELECT library_id, generation FROM library_file_generations ORDER BY library_id') as $row) {
            $generations[RowCast::int($row['library_id'] ?? null)] = RowCast::int($row['generation'] ?? null);
        }

        return $generations;
    }
}
