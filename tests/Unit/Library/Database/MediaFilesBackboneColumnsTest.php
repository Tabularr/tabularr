<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Database;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The fence around `media_files`: it must keep EXACTLY these columns.
 *
 * `media_files` is the append-only backbone of the app. No row is ever hard
 * deleted, and renames/replacements insert NEW rows rather than updating one, so
 * the table only ever grows (~137k live rows in production and climbing). Every
 * column is therefore paid for on every row, forever, which is why the
 * standing project rule is: no new columns on this table.
 *
 * A rule that lives only in a comment dies the first time someone is in a hurry,
 * so it lives here too. If this test fails, the fix is almost never to edit the
 * expected list:
 *
 *  - a fact true of a subset of rows goes in its own side table keyed by `media_file_id`
 *    (see `media_file_trash_entries`, evicted from this table by V41EvictTrashedPathToSideTable);
 *  - "what happened to this file" goes in `media_file_events`, which already carries the
 *    durable change log (self-write custody is built entirely from it, with zero
 *    schema change. Copy that pattern);
 *  - regenerable or derived data goes in the mediainfo_* tables or a cache.
 */
final class MediaFilesBackboneColumnsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The canonical shape. Adding to this list is a decision to make the backbone
     * wider for every row that will ever exist. See the class docblock first.
     */
    private const array CANONICAL_COLUMNS = [
        'id',
        'media_item_id',
        'library_id',
        'file_path',
        'filename',
        'file_extension',
        'file_size',
        'edge_hash',
        'file_mtime',
        'deleted_at',
        'deleted_reason',
        'created_at',
    ];

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('backbone');
    }

    public function testMediaFilesKeepsExactlyItsCanonicalColumns(): void
    {
        $db = $this->freshDb();

        $actual = $this->columnsOf($db, 'media_files');

        // `directory` is a generated (virtual) column used for folder grouping. It
        // costs no per-row storage, so it is not part of the width question.
        $actual = array_values(array_filter($actual, static fn(string $c): bool => $c !== 'directory'));

        $added = array_diff($actual, self::CANONICAL_COLUMNS);
        self::assertSame(
            [],
            array_values($added),
            "media_files gained column(s): " . implode(', ', $added) . ".\n"
            . "This table is the append-only backbone — it must stay slim (owner rule).\n"
            . "Put a subset fact in a side table keyed by media_file_id (see media_file_trash_entries),\n"
            . "or a provenance fact in media_file_events. Do not widen this list to go green.",
        );

        $removed = array_diff(self::CANONICAL_COLUMNS, $actual);
        self::assertSame(
            [],
            array_values($removed),
            'media_files lost column(s): ' . implode(', ', $removed) . '.',
        );
    }

    /**
     * The eviction actually happened: the trash location is a side-table row, not a
     * column, on a database built fresh from the current schema.
     *
     * The side table carries `deleted_at` and `deleted_reason` so a ledger row can outlive
     * the copy it points at. Those went here, on the sparse side table, precisely because
     * the same rule that evicted `trashed_path` forbids them on `media_files`.
     */
    public function testTheTrashLocationLivesInItsOwnSideTable(): void
    {
        $db = $this->freshDb();

        self::assertNotContains('trashed_path', $this->columnsOf($db, 'media_files'));
        self::assertSame(
            ['media_file_id', 'trashed_path', 'deleted_at', 'deleted_reason', 'source_path', 'filename', 'file_size', 'trashed_at', 'trashed_reason', 'library_root', 'task_key', 'trash_volume'],
            $this->columnsOf($db, 'media_file_trash_entries'),
        );
    }

    /** @return list<string> */
    private function columnsOf(SqliteConnection $db, string $table): array
    {
        $result = $db->query("PRAGMA table_info({$table})");
        self::assertNotFalse($result);

        $columns = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $columns[] = RowCast::string($row['name'] ?? null);
        }
        $result->finalize();

        return $columns;
    }

    private function freshDb(): SqliteConnection
    {
        $db = $this->createMainDatabase()->getDb();

        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->createMainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();

        return $db;
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
