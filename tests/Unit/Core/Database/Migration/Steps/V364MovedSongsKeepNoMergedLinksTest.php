<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V364MovedSongsKeepNoMergedLinks;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V364MovedSongsKeepNoMergedLinks.php
 *
 * The links a song of another release and its lyrics left on the album's own track when V360 or a scan
 * gave the song its release's track go from the link history, while a link the song left before its
 * release had a disc and every link of another title stay, and a second run changes nothing.
 */
final class V364MovedSongsKeepNoMergedLinksTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string BEFORE = '2026-11-01 10:00:00';
    private const string MOVED = '2026-12-06 10:00:00';
    private const string DELUXE = 'b2e4a3aa-0570-42f8-996c-f1e473319904';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('moved-songs'));
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
            (1, 'Album', '/music/Band/Album', 'album', '" . self::BEFORE . "', '" . self::BEFORE . "'),
            (2, 'Show', '/tv/Show', 'series', '" . self::BEFORE . "', '" . self::BEFORE . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, edition, created_at, updated_at) VALUES
            (5, 1, 1, '', '" . self::BEFORE . "', '" . self::BEFORE . "'),
            (6, 1, 1, '" . self::DELUXE . "', '" . self::MOVED . "', '" . self::MOVED . "'),
            (7, 2, 1, '', '" . self::BEFORE . "', '" . self::BEFORE . "')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES
            (50, 5, 1, 1, '" . self::BEFORE . "', '" . self::BEFORE . "'), (52, 5, 1, 3, '" . self::BEFORE . "', '" . self::BEFORE . "'),
            (60, 6, 1, 1, '" . self::MOVED . "', '" . self::MOVED . "'),
            (70, 7, 2, 1, '" . self::BEFORE . "', '" . self::BEFORE . "'), (71, 7, 2, 2, '" . self::BEFORE . "', '" . self::BEFORE . "')");
        foreach ([[10, 'media', 'NULL'], [20, 'media', 'NULL'], [21, 'companion', '20'], [30, 'media', 'NULL']] as [$id, $kind, $video]) {
            $title = $id === 30 ? 2 : 1;
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, video_item_id, created_at, updated_at) VALUES ({$id}, {$title}, '{$kind}', {$video}, '" . self::BEFORE . "', '" . self::BEFORE . "')");
        }
        // The album's own song keeps track 1, and the deluxe song moved to the deluxe track 1, where its
        // lyrics follow it by the side files' trigger.
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES
            (50, 10, 1, 1, '" . self::BEFORE . "'), (60, 20, 1, 1, '" . self::MOVED . "'), (71, 30, 2, 1, '" . self::BEFORE . "')");
        $this->exec("INSERT INTO media_entry_item_spans (id, media_entry_id, media_item_id, position, started_at, ended_at) VALUES
            (1, 52, 20, 1, '2026-10-01 10:00:00', '" . self::BEFORE . "'),
            (2, 50, 20, 1, '" . self::BEFORE . "', '" . self::MOVED . "'),
            (3, 50, 21, 1, '" . self::BEFORE . "', '" . self::MOVED . "'),
            (4, 70, 30, 1, '2026-10-01 10:00:00', '" . self::MOVED . "')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheMergedTrackLeavesTheMovedSongsHistoryAndEveryOtherLinkStays(): void
    {
        self::assertTrue($this->apply());

        self::assertSame([[1, 52, 20], [4, 70, 30]], $this->rows('SELECT id, media_entry_id, media_item_id FROM media_entry_item_spans ORDER BY id'));

        self::assertTrue($this->apply());
        self::assertSame([[1, 52, 20], [4, 70, 30]], $this->rows('SELECT id, media_entry_id, media_item_id FROM media_entry_item_spans ORDER BY id'), 'a second run changes nothing');
    }

    private function apply(): bool
    {
        $step = new V364MovedSongsKeepNoMergedLinks();
        self::assertSame(364, $step->targetVersion());

        return $step->apply($this->db, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class))->isSuccess();
    }

    /** @return list<list<int|string|null>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            /** @var list<int|string|null> $row */
            $rows[] = $row;
        }

        return $rows;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' ' . $this->db->lastErrorMsg());
    }
}
