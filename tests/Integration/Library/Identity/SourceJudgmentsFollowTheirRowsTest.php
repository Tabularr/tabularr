<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\Identity\TitleHandoverRepository;
use App\Library\Identity\TitleMergeRepository;
use App\MetadataProvider\Support\TitleIdConflicts;
use Tests\Support\Library\EpisodeLibraryTest;

/**
 * Tabularr's judgments of its sources live in tables of their own: whether a media server row
 * repeats an NFO file Tabularr wrote, keyed by the server row, and whether a source names other IDs
 * than the title's other sources, keyed by the title and the source's connection. Each judgment
 * follows its row when a title merge moves the row, goes when the row goes, is copied with a
 * provider record that Split Apart copies, and goes with a purged title, so no title reads a
 * judgment of a row it does not hold.
 */
final class SourceJudgmentsFollowTheirRowsTest extends EpisodeLibraryTest
{
    private const int PLEX = 7;

    private const int JELLYFIN = 8;

    private const int TMDB = 5;

    private const int TVDB = 6;

    public function testAMergeMovesAServerRowWithItsMarkAndTakesTheMarkOfARowItDeletes(): void
    {
        [$merged, $kept] = $this->twoTitles();
        $moved = $this->serverRow($merged, self::PLEX, true);
        $dropped = $this->serverRow($merged, self::JELLYFIN, true);
        $keptRow = $this->serverRow($kept, self::JELLYFIN, false);

        $result = $this->merges()->moveSourceRows($merged, $kept);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($kept, $this->number("SELECT media_title_id FROM mediaserver_titles WHERE id = {$moved}"));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM mediaserver_title_nfo_echoes WHERE server_row_id = {$moved}"), 'The moved row keeps its mark.');
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM mediaserver_title_nfo_echoes WHERE server_row_id = {$dropped}"), 'The deleted row takes its mark.');
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM mediaserver_title_nfo_echoes WHERE server_row_id = {$keptRow}"), 'The kept title\'s own row keeps no mark.');
    }

    public function testACopiedProviderRecordTakesItsConflictAndAHeldOneKeepsItsOwn(): void
    {
        [$from, $to] = $this->twoTitles();
        $this->providerRow($from, self::TMDB, true);
        $this->providerRow($from, self::TVDB, true);
        $this->providerRow($to, self::TVDB, false);
        $this->conflict($from, TitleIdConflicts::NFO_FILE);

        $result = $this->handover()->carryProviderRecords($from, $to, '2026-12-22 00:00:00');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([self::TMDB], $this->conflictsOf($to), 'Only the copied record brings its conflict; the NFO file is judged again by the merge.');
    }

    public function testADeletedProviderRowAndAPurgedTitleTakeTheirJudgments(): void
    {
        [$first, $second] = $this->twoTitles();
        $this->providerRow($first, self::TMDB, true);
        $this->providerRow($first, self::TVDB, true);
        $this->conflict($first, TitleIdConflicts::NFO_FILE);
        $echo = $this->serverRow($first, self::PLEX, true);

        self::assertTrue($this->db()->exec('DELETE FROM metadataprovider_titles WHERE media_title_id = ' . $first . ' AND connection_id = ' . self::TVDB));
        self::assertSame([TitleIdConflicts::NFO_FILE, self::TMDB], $this->conflictsOf($first), 'A deleted provider row takes its own conflict and no other.');

        $empty = $this->emptyTitle();
        $this->providerRow($empty, self::TMDB, true);
        $this->conflict($empty, TitleIdConflicts::NFO_FILE);
        $emptyEcho = $this->serverRow($empty, self::PLEX, true);
        $purged = $this->purge()->deleteOrphanedMediaTitles([$empty]);

        self::assertTrue($purged->isSuccess(), $purged->getMessage());
        self::assertSame([], $this->conflictsOf($empty));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM mediaserver_title_nfo_echoes WHERE server_row_id = {$emptyEcho}"));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM mediaserver_title_nfo_echoes WHERE server_row_id = {$echo}"), 'Another title keeps its marks.');
        self::assertGreaterThan(0, $second);
    }

    /**
     * The application's connection to its database enforces foreign keys, which the shared test
     * library's connection does not, and the marks of the server rows go with their rows by them.
     */
    protected function setUp(): void
    {
        parent::setUp();
        self::assertTrue($this->db()->exec('PRAGMA foreign_keys = ON'));
        foreach ([self::TMDB => 'tmdb', self::TVDB => 'tvdb', self::PLEX => 'plex', self::JELLYFIN => 'jellyfin'] as $id => $type) {
            $made = $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES ({$id}, '{$type}-1', '{$type}', '{$type}')");
            self::assertTrue($made, $this->db()->lastErrorMsg());
        }
    }

    /** @return array{int, int} */
    private function twoTitles(): array
    {
        $this->season();
        $this->write($this->season . '/Goedam - S01E01.mkv', 'the bytes of the first episode');
        $this->write($this->series . '/Hellbound (2021)/Season 01/Hellbound - S01E01.mkv', 'the bytes of another series');
        $this->scan();

        return [
            $this->number("SELECT id FROM media_titles WHERE title_path LIKE '%Goedam (2020)'"),
            $this->number("SELECT id FROM media_titles WHERE title_path LIKE '%Hellbound (2021)'"),
        ];
    }

    private function emptyTitle(): int
    {
        self::assertTrue($this->db()->exec("INSERT INTO media_titles (title_path, created_at, updated_at) VALUES ('/gone/Gone (1999)', '2026-12-22', '2026-12-22')"));

        return $this->number('SELECT MAX(id) FROM media_titles');
    }

    private function serverRow(int $title, int $connection, bool $echoes): int
    {
        self::assertTrue($this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, created_at, updated_at) VALUES ({$title}, {$connection}, 'plex', '2026-12-22', '2026-12-22')"));
        $id = $this->number('SELECT MAX(id) FROM mediaserver_titles');
        if ($echoes) {
            self::assertTrue($this->db()->exec("INSERT INTO mediaserver_title_nfo_echoes (server_row_id) VALUES ({$id})"));
        }

        return $id;
    }

    private function providerRow(int $title, int $connection, bool $conflicts): void
    {
        $ok = $this->db()->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at, fetched_at) VALUES ({$title}, {$connection}, 'tmdb', '{$connection}0{$title}', 'source_id', '2026-12-22', '2026-12-22', '2026-12-22')");
        self::assertTrue($ok, $this->db()->lastErrorMsg());
        if ($conflicts) {
            $this->conflict($title, $connection);
        }
    }

    private function conflict(int $title, int $connection): void
    {
        self::assertTrue($this->db()->exec("INSERT INTO media_title_id_conflicts (media_title_id, connection_id) VALUES ({$title}, {$connection})"));
    }

    /** @return list<int> */
    private function conflictsOf(int $title): array
    {
        return array_map(static fn(array $row): int => RowCast::int($row['connection_id'] ?? null), $this->rows("SELECT connection_id FROM media_title_id_conflicts WHERE media_title_id = {$title} ORDER BY connection_id"));
    }

    private function merges(): TitleMergeRepository
    {
        $merges = $this->container()->get(TitleMergeRepository::class);
        self::assertInstanceOf(TitleMergeRepository::class, $merges);

        return $merges;
    }

    private function handover(): TitleHandoverRepository
    {
        $handover = $this->container()->get(TitleHandoverRepository::class);
        self::assertInstanceOf(TitleHandoverRepository::class, $handover);

        return $handover;
    }

    private function purge(): MediaIdentityPurgeRepository
    {
        $purge = $this->container()->get(MediaIdentityPurgeRepository::class);
        self::assertInstanceOf(MediaIdentityPurgeRepository::class, $purge);

        return $purge;
    }
}
