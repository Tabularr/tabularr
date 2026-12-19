<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Merge;

use App\Core\Utils\RowCast;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Library\Merge\MetadataMergeService;
use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerAnotherWorkRepository;
use App\MediaServer\Repositories\MediaServerEntryRepository;
use App\MediaServer\Repositories\MediaServerVolumeRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;
use Tests\Support\OwedWorkViews;

/**
 * A title forgets what a media server item gave it once a merge finds that item matched another
 * work, as it does when that item's data goes, so the order its sources arrived in decides nothing.
 */
final class AnotherWorkMergeTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    private const string NOW = '2026-11-25 00:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTheApp('another-work');
        $db = $this->appDb();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (4, 'plex-4', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title_path, kind, title, title_normalized, created_at, updated_at) VALUES (1, '/tv/Dark', 'series', 'Dark', 'dark', '" . self::NOW . "', '" . self::NOW . "')");
        // Plex matched the folder to another show, and is the only source at first.
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, title, year, tvdb_id, tmdb_id, imdb_id, studio, created_at, updated_at)
                   VALUES (1, 4, 'plex', '77', 'Dark Matter', 2015, 100, 300, 'tt0000300', 'Syfy', '" . self::NOW . "', '" . self::NOW . "')");
        OwedWorkViews::create($db);
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    public function testATitleForgetsTheIdsOfAServerItemAMergeSetsAside(): void
    {
        $merge = $this->service(MetadataMergeService::class);
        self::assertTrue($merge->mergeTitles([1])->isSuccess());
        self::assertSame(['tmdb_id' => 300, 'imdb_id' => 'tt0000300', 'release_year' => 2015], $this->ids());

        // Sonarr then names the folder's show, and only its TheTVDB id.
        $this->sonarrNamesTheShow();
        self::assertTrue($merge->mergeTitles([1])->isSuccess());

        self::assertSame(1, (int) $this->appDb()->querySingle('SELECT matched_another_work FROM mediaserver_titles WHERE media_title_id = 1'));
        self::assertSame(
            ['tmdb_id' => null, 'imdb_id' => null, 'release_year' => 2017],
            $this->ids(),
            'The TMDB and IMDb ids were the other show\'s, and stay no longer than that show\'s item feeds the title.',
        );
        $ordered = $this->snapshot();
        self::assertSame($this->oneWholeMerge(), $ordered, 'Both orders end where one merge of the same sources does.');
    }

    public function testAJudgeThatSetsAnItemAsideOwesTheMergeInItsOwnWrite(): void
    {
        $merge = $this->service(MetadataMergeService::class);
        self::assertTrue($merge->mergeTitles([1])->isSuccess());
        $this->sonarrNamesTheShow();

        // The judge runs, and the process stops before its merge writes anything.
        self::assertTrue($this->service(MediaServerAnotherWorkRepository::class)->judgeTitles([1])->isSuccess());
        self::assertSame(1, (int) $this->appDb()->querySingle('SELECT data_went FROM owed_title_merges WHERE media_title_id = 1'), 'The debt is written with the verdict.');

        $this->bootTheApp(null);
        self::assertTrue($this->service(MediaTitleOwedMerges::class)->repay()->isSuccess());
        self::assertSame(['tmdb_id' => null, 'imdb_id' => null, 'release_year' => 2017], $this->ids());
        self::assertSame(0, (int) $this->appDb()->querySingle('SELECT COUNT(*) FROM owed_title_merges'));
    }

    /**
     * A walk that lists the seasons and episodes of an item the judge set aside writes none of
     * them, because the judge would delete them again after the walk, and a library whose items
     * did not change would take those rows on every walk. An item of the same work still gets its rows.
     */
    public function testAWalkWritesNoSeasonOrEpisodeOfAnItemSetAside(): void
    {
        $db = $this->appDb();
        $db->exec("INSERT INTO media_titles (id, title_path, kind, title, title_normalized, created_at, updated_at) VALUES (2, '/tv/Lost', 'series', 'Lost', 'lost', '" . self::NOW . "', '" . self::NOW . "')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, title, created_at, updated_at) VALUES (2, 4, 'plex', '88', 'Lost', '" . self::NOW . "', '" . self::NOW . "')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, '" . self::NOW . "', '" . self::NOW . "'), (20, 2, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (11, 10, 1, 1, '" . self::NOW . "', '" . self::NOW . "'), (21, 20, 2, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->sonarrNamesTheShow();
        self::assertTrue($this->service(MediaServerAnotherWorkRepository::class)->judgeTitles([1, 2])->isSuccess());
        self::assertSame(1, (int) $db->querySingle('SELECT matched_another_work FROM mediaserver_titles WHERE media_title_id = 1'));

        $entries = $this->service(MediaServerEntryRepository::class);
        $volumes = $this->service(MediaServerVolumeRepository::class);
        foreach ([[1, 10, 11, '77'], [2, 20, 21, '88']] as [$titleId, $volumeId, $entryId, $show]) {
            self::assertTrue($volumes->upsertVolume(4, MediaServerService::from('plex'), $volumeId, ['remote_id' => $show . '-s1', 'volume_number' => 1, 'title' => 'Season 1'], self::NOW)->isSuccess());
            self::assertTrue($entries->upsertEntry(4, MediaServerService::from('plex'), $entryId, ['remote_id' => $show . '-e1', 'group_number' => 1, 'member_number' => 1, 'title' => 'Pilot'], self::NOW)->isSuccess());
        }

        self::assertSame(
            [[21, '88-e1']],
            $this->rows('SELECT media_entry_id, remote_id FROM mediaserver_entries ORDER BY id'),
            'Only the episode of the item of the same work is written.',
        );
        self::assertSame([[20, '88-s1']], $this->rows('SELECT media_volume_id, remote_id FROM mediaserver_volumes ORDER BY id'));
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->appDb()->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();

        return $rows;
    }

    private function sonarrNamesTheShow(): void
    {
        $this->appDb()->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, title, year, tvdb_id, remote_updated_at, created_at, updated_at)
                              VALUES (1, 1, 'sonarr', '5', 'Dark', 2017, 200, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** @return array{tmdb_id: ?int, imdb_id: ?string, release_year: ?int} */
    private function ids(): array
    {
        $row = $this->appDb()->querySingle('SELECT tmdb_id, imdb_id, release_year FROM media_titles WHERE id = 1', true);
        self::assertIsArray($row);

        return [
            'tmdb_id' => RowCast::nullableInt($row['tmdb_id'] ?? null),
            'imdb_id' => RowCast::nullableString($row['imdb_id'] ?? null),
            'release_year' => RowCast::nullableInt($row['release_year'] ?? null),
        ];
    }

    /** @return array<array-key, mixed> */
    private function snapshot(): array
    {
        $row = $this->appDb()->querySingle('SELECT mt.title, mt.release_year, mt.tvdb_id, mt.tmdb_id, mt.imdb_id, d.studio FROM media_titles mt LEFT JOIN media_title_details d ON d.media_title_id = mt.id WHERE mt.id = 1', true);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * The values one merge gives the same title with both sources in place from the start.
     *
     * @return array<array-key, mixed>
     */
    private function oneWholeMerge(): array
    {
        $this->setUp();
        $this->sonarrNamesTheShow();
        self::assertTrue($this->service(MetadataMergeService::class)->mergeAll()->isSuccess());

        return $this->snapshot();
    }
}
