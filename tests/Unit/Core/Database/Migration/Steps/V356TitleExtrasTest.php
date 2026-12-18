<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V356TitleExtras;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\BeforeSideFileLines;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V356TitleExtras.php
 *
 * Each film extra becomes a row of `media_title_extras`, every line of it links that row, two copies
 * of one extra become two lines of the one extra, the key's index stays with the same columns but is
 * no longer unique, and a second run changes nothing.
 */
final class V356TitleExtrasTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string THEN = '2026-12-01 10:00:00';

    private const string LATER = '2026-12-05 10:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('title-extras');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        BeforeSideFileLines::main($this->db);
        $this->asBeforeTheStep();
        foreach ([1 => 'Film (2001)', 2 => 'Other (2002)'] as $id => $name) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, '{$name}', '/movies/{$name}', 'movie', '" . self::THEN . "', '" . self::THEN . "')");
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTwoCopiesOfOneExtraBecomeTwoLinesOfTheOneExtra(): void
    {
        $this->extraItem(20, 1, 'film (2001)-trailer');
        $this->file(200, 20, '/movies/Film (2001)/Film (2001)-trailer.mkv', 'e1', 300);
        $this->file(201, 20, '/movies/Film (2001)/Film (2001)-trailer.mp4', 'e2', 301, self::LATER);
        $this->file(202, 20, '/movies/Film (2001)/Film (2001)-trailer.en.srt', '51', 3);

        self::assertTrue($this->apply());

        $items = $this->itemsOf([200, 201, 202]);
        self::assertNotSame($items[200], $items[201], 'Each copy has a line of its own.');
        self::assertSame(20, $items[201], 'The newest live copy keeps the item.');
        self::assertContains($items[202], [$items[200], $items[201]], 'The subtitle stays on the line of a copy it names.');
        self::assertSame([[1, 'film (2001)-trailer']], $this->rows('SELECT media_title_id, extra_key FROM media_title_extras'));
        $extra = RowCast::int($this->db->querySingle('SELECT id FROM media_title_extras'));
        self::assertSame(
            [[$items[200], 'extra', 'film (2001)-trailer', $extra], [20, 'extra', 'film (2001)-trailer', $extra]],
            $this->rows('SELECT id, kind, extra_key, media_title_extra_id FROM media_items WHERE id IN (' . $items[200] . ', 20) ORDER BY id = 20, id'),
        );
    }

    public function testEachExtraOfEachTitleIsOneIdentityAndOtherItemsLinkNone(): void
    {
        $this->extraItem(20, 1, 'trailers/teaser');
        $this->extraItem(21, 1, 'featurettes/making of');
        $this->extraItem(22, 2, 'trailers/teaser');
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (30, 1, 'title', '" . self::THEN . "', '" . self::THEN . "')");
        $this->file(200, 20, '/movies/Film (2001)/Trailers/Teaser.mkv', 'a1', 1);
        $this->file(210, 21, '/movies/Film (2001)/Featurettes/Making Of.mkv', 'a2', 2);
        $this->file(220, 22, '/movies/Other (2002)/Trailers/Teaser.mkv', 'a3', 3);
        $this->file(300, 30, '/movies/Film (2001)/Film (2001).mkv', 'a4', 4);

        self::assertTrue($this->apply());

        self::assertSame(
            [[1, 'featurettes/making of'], [1, 'trailers/teaser'], [2, 'trailers/teaser']],
            $this->rows('SELECT media_title_id, extra_key FROM media_title_extras ORDER BY media_title_id, extra_key'),
        );
        self::assertSame(
            [[20, 1, 'trailers/teaser'], [21, 1, 'featurettes/making of'], [22, 2, 'trailers/teaser']],
            $this->rows('SELECT mi.id, e.media_title_id, e.extra_key FROM media_items mi JOIN media_title_extras e ON e.id = mi.media_title_extra_id ORDER BY mi.id'),
        );
        self::assertNull($this->db->querySingle('SELECT media_title_extra_id FROM media_items WHERE id = 30'));
        self::assertSame(200, RowCast::int($this->db->querySingle('SELECT id FROM media_files WHERE media_item_id = 20')));
    }

    public function testTheKeyIndexKeepsItsColumnsAndIsNoLongerUnique(): void
    {
        self::assertSame(1, $this->keyIndexIsUnique());

        self::assertTrue($this->apply());

        self::assertSame(0, $this->keyIndexIsUnique());
        self::assertSame(['media_title_id', 'extra_key'], array_map(static fn(array $row): string => (string) $row[0], $this->rows("SELECT name FROM pragma_index_info('idx_media_items_extra_key') ORDER BY seqno")));
        self::assertStringContainsString("WHERE kind = 'extra'", RowCast::string($this->db->querySingle("SELECT sql FROM sqlite_master WHERE name = 'idx_media_items_extra_key'")));
        self::assertSame(1, $this->uniqueExtraIndex(), 'The unique key is the extra\'s, on media_title_extras.');
    }

    public function testASecondRunChangesNothingAndTheTriggerOfTheNewSubtitlesIsBack(): void
    {
        $this->extraItem(20, 1, 'film (2001)-trailer');
        $this->file(200, 20, '/movies/Film (2001)/Film (2001)-trailer.mkv', 'e1', 300);
        $this->file(201, 20, '/movies/Film (2001)/Film (2001)-trailer.mp4', 'e2', 301);
        self::assertTrue($this->apply());
        $items = $this->itemsOf([200, 201]);
        $counts = [$this->rowCount('media_items'), $this->rowCount('media_title_extras')];

        self::assertTrue($this->apply());

        self::assertSame($items, $this->itemsOf([200, 201]));
        self::assertSame($counts, [$this->rowCount('media_items'), $this->rowCount('media_title_extras')]);
        self::assertSame(1, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name = 'media_new_subtitles_follow_file'")));
    }

    /**
     * The shape the step meets as far as SQLite lets a test make it: the key's index unique and no
     * extra in `media_title_extras`. The link column and the table stay, because SQLite cannot drop
     * a column that names another table, nor insert a line while the table it names is gone, and
     * SchemaConvergenceTest's walk from the floor runs the step where both are missing.
     */
    private function asBeforeTheStep(): void
    {
        $this->exec('DROP INDEX idx_media_items_extra_key');
        $this->exec("CREATE UNIQUE INDEX idx_media_items_extra_key ON media_items(media_title_id, extra_key) WHERE kind = 'extra'");
    }

    private function apply(): bool
    {
        $step = new V356TitleExtras();
        self::assertSame(356, $step->targetVersion());

        return $step->apply($this->db, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class))->isSuccess();
    }

    private function extraItem(int $id, int $title, string $key): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, extra_key, created_at, updated_at) VALUES ({$id}, {$title}, 'extra', '{$key}', '" . self::THEN . "', '" . self::THEN . "')");
    }

    private function file(int $id, int $item, string $path, string $hash, int $size, string $created = self::THEN): void
    {
        $name = basename($path);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
            VALUES ({$id}, {$item}, '{$path}', '{$name}', '{$extension}', {$size}, 1, X'{$hash}', '{$created}')");
    }

    private function keyIndexIsUnique(): int
    {
        return RowCast::int($this->db->querySingle("SELECT \"unique\" FROM pragma_index_list('media_items') WHERE name = 'idx_media_items_extra_key'"));
    }

    private function uniqueExtraIndex(): int
    {
        return RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM pragma_index_list('media_title_extras') WHERE \"unique\" = 1 AND name = 'idx_media_title_extras_key'"));
    }

    private function rowCount(string $table): int
    {
        return RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM ' . $table));
    }

    /**
     * @param list<int> $files
     * @return array<int, int>
     */
    private function itemsOf(array $files): array
    {
        $items = [];
        foreach ($files as $file) {
            $items[$file] = RowCast::int($this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $file));
        }

        return $items;
    }

    /** @return list<list<int|string|null>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_map(static fn(mixed $value): int|string|null => is_int($value) || $value === null ? $value : RowCast::string($value), $row);
        }

        return $rows;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' ' . $this->db->lastErrorMsg());
    }
}
