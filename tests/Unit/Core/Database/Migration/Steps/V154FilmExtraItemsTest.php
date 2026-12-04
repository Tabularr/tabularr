<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\Steps\V154FilmExtraItems;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V154 rebuilds `media_items` with the `extra` kind and `extra_key`, keeping every id, every
 * link to an item and the AUTOINCREMENT high-water mark.
 *
 * Applying twice changes nothing, and a failing statement leaves the v153 database as it was.
 */
final class V154FilmExtraItemsTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(<<<'SQL'
            CREATE TABLE media_titles (id INTEGER PRIMARY KEY AUTOINCREMENT, title_path TEXT NOT NULL);
            CREATE TABLE library_file_generations (library_id INTEGER PRIMARY KEY, generation INTEGER NOT NULL DEFAULT 0);
            CREATE TABLE media_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                part_number INTEGER NOT NULL DEFAULT 1 CHECK (part_number > 0),
                kind TEXT NOT NULL DEFAULT 'title' CHECK (kind IN ('title', 'entry', 'dedicated')),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                processing_enabled INTEGER NOT NULL DEFAULT 1,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                UNIQUE (id, media_title_id)
            );
            CREATE INDEX idx_media_items_lookup ON media_items(media_title_id, part_number);
            CREATE TABLE media_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_item_id INTEGER,
                library_id INTEGER,
                FOREIGN KEY(media_item_id) REFERENCES media_items(id)
            );
            INSERT INTO media_titles (title_path) VALUES ('/media/Movies/Metropolis (1927)');
            INSERT INTO media_items (media_title_id, part_number, kind, created_at, updated_at) VALUES
                (1, 1, 'title', '2026-10-01', '2026-10-01'),
                (1, 2, 'title', '2026-10-01', '2026-10-01'),
                (1, 1, 'dedicated', '2026-10-01', '2026-10-01');
            DELETE FROM media_items WHERE id = 3;
            INSERT INTO media_files (media_item_id, library_id) VALUES (1, 4), (2, 4);
            PRAGMA foreign_keys = ON;
            SQL);
    }

    public function testItTargetsOneHundredFiftyFour(): void
    {
        self::assertSame(154, (new V154FilmExtraItems())->targetVersion());
    }

    public function testEveryItemKeepsItsIdAndItsFiles(): void
    {
        $this->apply();
        $this->apply();

        self::assertSame([[1, 1, 'title', ''], [2, 2, 'title', '']], $this->items());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM pragma_foreign_key_check'));
        self::assertSame(1, $this->db->querySingle('PRAGMA foreign_keys'));
    }

    public function testTheSequencePassesTheDeletedItem(): void
    {
        $this->apply();

        $this->db->exec("INSERT INTO media_items (media_title_id, kind, extra_key, created_at, updated_at) VALUES (1, 'extra', 'metropolis (1927)-trailer', 'now', 'now')");

        self::assertSame(4, $this->db->lastInsertRowID());
    }

    public function testAnExtraNeedsItsKeyAndTheKeyIsUniqueInItsTitle(): void
    {
        $this->apply();

        self::assertFalse($this->inserts('extra', null), 'An extra needs its key.');
        self::assertFalse($this->inserts('title', 'trailers/teaser'), 'Only an extra carries a key.');
        self::assertTrue($this->inserts('extra', 'trailers/teaser'));
        self::assertFalse($this->inserts('extra', 'trailers/teaser'), 'A key is unique in its title.');
    }

    /** Whether one item of $kind with $extraKey is accepted under title 1. */
    private function inserts(string $kind, ?string $extraKey): bool
    {
        $statement = $this->db->prepare('INSERT INTO media_items (media_title_id, kind, extra_key, created_at, updated_at) VALUES (1, :kind, :extra_key, :now, :now)');
        self::assertNotFalse($statement);
        $statement->bindValue(':kind', $kind, SQLITE3_TEXT);
        $statement->bindValue(':extra_key', $extraKey, $extraKey === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $statement->bindValue(':now', 'now', SQLITE3_TEXT);
        $executed = @$statement->execute();
        $statement->close();

        return $executed !== false;
    }

    /** The rebuilt table keeps the trigger that advances a library's file generation on a delete. */
    public function testTheDeleteTriggerIsBack(): void
    {
        $this->apply();

        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name = 'media_items_generation_deleted'"));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_media_items_lookup'"));
    }

    /** Re-read Names moves the extras and renumbers the parts, so movie libraries owe it twice. */
    public function testMovieLibrariesOweReReadNames(): void
    {
        $refreshes = (new V154FilmExtraItems())->owedRefreshes();

        self::assertSame(['film_extra_items', 'film_part_numbers'], array_map(static fn(OwedRefresh $refresh): string => $refresh->key, $refreshes));
        foreach ($refreshes as $refresh) {
            self::assertSame(OwedRefresh::REREAD_NAMES, $refresh->preset);
            self::assertSame([MediaKind::Movie], $refresh->mediaKinds);
        }
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->db->failNext('exec', 'ALTER TABLE media_items_v154');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run154();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        self::assertSame(1, $this->db->querySingle('PRAGMA foreign_keys'));
    }

    private function apply(): void
    {
        $result = $this->run154();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run154(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V154FilmExtraItems())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @return list<array{int, int, string, string}> */
    private function items(): array
    {
        $result = $this->db->query('SELECT mi.id, mf.id, mi.kind, COALESCE(mi.extra_key, \'\') FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id ORDER BY mi.id');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = [Cast::toInt($row[0]), Cast::toInt($row[1]), Cast::toString($row[2]), Cast::toString($row[3])];
        }

        return $rows;
    }
}
