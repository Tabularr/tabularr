<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\Identity\PeopleRepository;
use App\MediaServer\Repositories\MediaServerAnotherWorkRepository;
use App\MetadataProvider\MetadataProviderIdChanges;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * A media server item matched another work when its TMDB or TheTVDB id disagrees with every
 * reference that holds that kind and no id of it agrees, and it then loses its season and
 * episode rows, its cast and the people only that cast named.
 */
final class MediaServerAnotherWorkRepositoryTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private const string NOW = '2026-11-17 12:00:00';

    /** @var list<list<int>> The title lists the repository owed a fetch with credits. */
    private array $castLost = [];

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $db = $this->db();
        foreach ([[1, 'sonarr'], [4, 'plex'], [5, 'plex'], [7, 'jellyfin'], [9, 'thetvdb'], [10, 'themoviedb']] as [$id, $type]) {
            $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES ({$id}, '{$type}-{$id}', '{$type} {$id}', '{$type}')");
        }
        $this->seedTitleChain(10, '/lib/Clannad After Story', '/lib/Clannad After Story/e01.mkv');
    }

    /**
     * @return iterable<string, array{0: array{tmdb: ?int, tvdb: ?int, imdb?: string}, 1: list<array{0: string, 1: ?int, 2: ?int, 3?: string, 4?: string, 5?: string, imdb?: string}>, 2: bool}>
     */
    public static function judgments(): iterable
    {
        yield 'the manager holds another TMDB id' => [['tmdb' => 16516, 'tvdb' => null], [['manager', 1401154, null]], true];
        yield 'the manager agrees' => [['tmdb' => 1401154, 'tvdb' => null], [['manager', 1401154, null]], false];
        yield 'one kind agrees, so the item stays' => [['tmdb' => 312266, 'tvdb' => 468399], [['manager', 312266, 483755]], false];
        yield 'both kinds disagree' => [['tmdb' => 21738, 'tvdb' => 393352], [['manager', 21736, 80789]], true];
        yield 'the provider agrees where the manager does not' => [['tmdb' => 1401154, 'tvdb' => null], [['manager', 53662, null], ['provider', 1401154, null, 'source_id', 'servarr']], false];
        yield 'no reference holds the kind' => [['tmdb' => 16516, 'tvdb' => null], [['manager', null, 80789]], false];
        yield 'the item holds no compared id' => [['tmdb' => null, 'tvdb' => null], [['manager', 1401154, 80789]], false];
        yield 'a provider fetched by this server id repeats the server' => [['tmdb' => 16516, 'tvdb' => null], [['provider', 1401154, null, 'source_id', 'plex']], false];
        yield 'an unconfirmed search is no reference' => [['tmdb' => 16516, 'tvdb' => null], [['provider', 1401154, null, 'search', '']], false];
        yield 'a provider fetched by an NFO file id takes nothing from a server' => [['tmdb' => 16516, 'tvdb' => null], [['provider', 1401154, null, 'source_id', 'nfo']], false];
        yield 'a provider fetched by another source counts' => [['tmdb' => 16516, 'tvdb' => null], [['provider', 1401154, null, 'source_id', 'jellyfin']], true];
        // 24: Redemption (2008). Plex holds a second TMDB entry, and both name the one IMDb id.
        yield 'an IMDb id that agrees keeps the item' => [['tmdb' => 1710116, 'tvdb' => null, 'imdb' => 'tt0813980'], [['manager', 13989, null, 'imdb' => 'tt0813980']], false];
        yield 'a provider IMDb id that agrees keeps the item' => [['tmdb' => 1710116, 'tvdb' => null, 'imdb' => 'tt0813980'], [['manager', 13989, null], ['provider', 13989, null, 'source_id', 'servarr', 'tt0813980']], false];
        yield 'an IMDb id that differs flags nothing by itself' => [['tmdb' => null, 'tvdb' => null, 'imdb' => 'tt0479884'], [['manager', 26466, null, 'imdb' => 'tt5072406']], false];
        yield 'an IMDb id that differs leaves a TMDB id that disagrees flagged' => [['tmdb' => 26466, 'tvdb' => null, 'imdb' => 'tt0479884'], [['manager', 529485, null, 'imdb' => 'tt5072406']], true];
        yield 'an empty IMDb id agrees with nothing' => [['tmdb' => 26466, 'tvdb' => null, 'imdb' => ''], [['manager', 529485, null, 'imdb' => '']], true];
    }

    /**
     * @param array{tmdb: ?int, tvdb: ?int, imdb?: string} $item
     * @param list<array{0: string, 1: ?int, 2: ?int, 3?: string, 4?: string, 5?: string, imdb?: string}> $references
     */
    #[DataProvider('judgments')]
    public function testAnItemMatchedAnotherWorkWhenEveryComparedIdDisagrees(array $item, array $references, bool $expected): void
    {
        foreach ($references as $reference) {
            $this->seedReference(10, ...$reference);
        }
        $this->seedItem(10, 4, '500', '6', $item['tmdb'], $item['tvdb'], $item['imdb'] ?? null);

        $judged = $this->repository()->judgeItem(4, '500');

        self::assertTrue($judged->isSuccess());
        self::assertSame($expected, $judged->getValue());
        self::assertSame($expected ? '1' : '0', $this->scalar("SELECT matched_another_work FROM mediaserver_titles WHERE remote_id = '500'"));
    }

    public function testJudgingTitlesFollowsAChangedReferenceBothWays(): void
    {
        $this->seedReference(10, 'manager', 1401154, null);
        $this->seedItem(10, 4, '500', '6', 16516, null);
        $repository = $this->repository();

        self::assertSame(1, $repository->judgeTitles([10])->getValue());
        self::assertSame(0, $repository->judgeTitles([10])->getValue(), 'A settled title writes nothing.');

        $this->db()->exec('UPDATE mediamanager_titles SET tmdb_id = 16516');
        self::assertSame(1, $repository->judgeTitles([10])->getValue());
        self::assertSame('0', $this->scalar("SELECT matched_another_work FROM mediaserver_titles WHERE remote_id = '500'"));
    }

    /**
     * An item judged the same work again lost its seasons and episodes to the earlier verdict, so
     * its library is marked as not seen in full and the next plain sync walks it. The stamps the
     * follow-up reads compare stay, and another library is left alone.
     */
    public function testAnItemJudgedTheSameWorkAgainOwesItsLibraryAWalk(): void
    {
        $this->seedReference(10, 'manager', 1401154, null);
        $this->seedItem(10, 4, '500', '6', 16516, null);
        $now = self::NOW;
        foreach (['6', '7'] as $library) {
            self::assertTrue($this->db()->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, remote_updated_at, remote_scanned_at, remote_content_changed_at, last_walked_at, remote_saved_watermark, walked_entry_total, created_at, updated_at)
                VALUES (4, 'plex', '{$library}', 11, 12, 13, '{$now}', 14, 15, '{$now}', '{$now}')"), $this->db()->lastErrorMsg());
        }
        $repository = $this->repository();
        self::assertSame(1, $repository->judgeTitles([10])->getValue());
        self::assertSame('0', $this->scalar("SELECT COUNT(*) FROM mediaserver_libraries WHERE last_walked_at = ''"), 'Setting an item aside owes no walk.');

        $this->db()->exec('UPDATE mediamanager_titles SET tmdb_id = 16516');
        self::assertSame(1, $repository->judgeTitles([10])->getValue());

        self::assertSame('6|11|12|13|||', $this->scalar("SELECT group_concat(remote_library_id || '|' || remote_updated_at || '|' || remote_scanned_at || '|' || remote_content_changed_at || '|' || last_walked_at || '|' || COALESCE(remote_saved_watermark, '') || '|' || COALESCE(walked_entry_total, '')) FROM mediaserver_libraries WHERE last_walked_at = ''"));
        self::assertSame($now, $this->scalar("SELECT last_walked_at FROM mediaserver_libraries WHERE remote_library_id = '7'"));
    }

    public function testJudgingTitlesDeletesOnlyTheWrongItemsSeasonAndEpisodeRows(): void
    {
        $this->seedReference(10, 'manager', null, 410031);
        // Jellyfin matched Fairy Tail (2009), and Plex holds the title in two sections, of
        // which only section 6 is wrong.
        $this->seedItem(10, 7, 'jf', 'lib-a', null, 114801);
        $this->seedItem(10, 4, '600', '6', null, 114801);
        $this->seedItem(10, 4, '601', '5', null, 410031);
        foreach ([[7, 'jf', 'lib-a'], [4, '600', '6'], [4, '601', '5']] as [$connection, $remote, $library]) {
            $this->seedSubRows(10, $connection, $remote, $library);
        }

        self::assertTrue($this->repository()->judgeTitles([10])->isSuccess());

        foreach (['mediaserver_entries', 'mediaserver_volumes'] as $table) {
            self::assertSame('0', $this->scalar("SELECT COUNT(*) FROM {$table} WHERE connection_id = 7"), $table);
            self::assertSame('5', $this->scalar("SELECT group_concat(remote_library_id) FROM {$table} WHERE connection_id = 4"), $table);
        }
        self::assertSame('600,jf', $this->scalar('SELECT group_concat(remote_id) FROM (SELECT remote_id FROM mediaserver_titles WHERE matched_another_work = 1 ORDER BY remote_id)'));
    }

    /**
     * A first scan's Plex lane can write a title's cast before the media manager lane and the
     * metadata providers write the ids that show the item matched another work, so the sync
     * judged the item alone and kept its cast. The merge judges again and clears that cast as
     * the sync would have, and keeps a provider's credits, a tag's credits, and the cast of a
     * title another Plex item still feeds.
     */
    public function testJudgingTitlesClearsThePlexCastOfATitleNoPlexItemFeeds(): void
    {
        $this->seedTitleChain(11, '/lib/Fairy Tail', '/lib/Fairy Tail/e01.mkv');
        $this->seedReference(10, 'manager', 1401154, null);
        $this->seedReference(11, 'manager', 1401154, null);
        $this->seedItem(10, 4, '500', '6', 16516, null);
        $this->seedItem(11, 4, '700', '6', 16516, null);
        $this->seedItem(11, 5, '701', '6', 1401154, null);
        $now = self::NOW;
        $this->db()->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Other Work Actor', '{$now}', '{$now}'), (2, 'Provider Actor', '{$now}', '{$now}'), (3, 'Tagged Performer', '{$now}', '{$now}')");
        $this->db()->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, provider_connection_id, created_at, updated_at) VALUES
            (10, 1, 'actor', 0, NULL, '{$now}', '{$now}'), (10, 1, 'director', 0, NULL, '{$now}', '{$now}'), (10, 2, 'actor', 1, 10, '{$now}', '{$now}'),
            (10, 3, 'performer', 0, NULL, '{$now}', '{$now}'), (11, 1, 'actor', 0, NULL, '{$now}', '{$now}')");

        $this->db()->exec("INSERT INTO people (id, name, mediaserver_person_key, created_at, updated_at) VALUES (4, 'Only Here', '881', '{$now}', '{$now}')");
        $this->db()->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, provider_connection_id, created_at, updated_at) VALUES (10, 4, 'writer', 0, NULL, '{$now}', '{$now}')");

        self::assertSame(2, $this->repository()->judgeTitles([10, 11])->getValue());

        self::assertSame('2:actor,3:performer', $this->scalar("SELECT group_concat(person_id || ':' || role_kind) FROM (SELECT person_id, role_kind FROM media_title_people WHERE media_title_id = 10 ORDER BY person_id)"));
        self::assertSame('1', $this->scalar('SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 11'));
        self::assertSame('1,2,3', $this->scalar('SELECT group_concat(id) FROM (SELECT id FROM people ORDER BY id)'), 'The person only the cleared cast named goes, and one another title credits stays.');
    }

    /**
     * A title Plex and Jellyfin both hold keeps the cast Plex wrote when every Jellyfin item of
     * it matched another work, because the clear takes only the credits of the server whose
     * items all matched another work.
     */
    public function testJudgingTitlesClearsOnlyTheCastOfTheServerWhoseItemsMatchedAnotherWork(): void
    {
        $this->seedReference(10, 'manager', 1401154, null);
        $this->seedItem(10, 4, '500', '6', 1401154, null);
        $this->seedItem(10, 7, 'jf', 'lib-a', 16516, null);
        $now = self::NOW;
        $this->db()->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Plex Actor', '{$now}', '{$now}'), (2, 'Jellyfin Actor', '{$now}', '{$now}')");
        $this->db()->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, provider_connection_id, server_connection_id, created_at, updated_at) VALUES
            (10, 1, 'actor', 0, NULL, 4, '{$now}', '{$now}'), (10, 2, 'actor', 1, NULL, 7, '{$now}', '{$now}')");

        self::assertSame(1, $this->repository()->judgeTitles([10])->getValue());

        self::assertSame('1', $this->scalar('SELECT group_concat(person_id) FROM media_title_people WHERE media_title_id = 10'), 'Plex still feeds the title, so its cast stays.');
        self::assertSame('1', $this->scalar('SELECT group_concat(id) FROM people'), 'The person only the cleared cast named goes.');
    }

    /**
     * An item of a server that writes cast newly judged another work owes its title a fetch
     * with credits, from the sync's judgment of one item and from the merge's of its titles.
     * Plex and Jellyfin both write cast, and an item already judged owes nothing again.
     */
    public function testAnItemNewlySetAsideOwesItsTitleAFetchWithCredits(): void
    {
        $this->seedTitleChain(11, '/lib/24 Redemption', '/lib/24 Redemption/movie.mkv');
        $this->seedTitleChain(12, '/lib/Shogun', '/lib/Shogun/e01.mkv');
        foreach ([10 => 1401154, 11 => 13989, 12 => 772733] as $titleId => $tmdb) {
            $this->seedReference($titleId, 'manager', $tmdb, null);
        }
        $this->seedItem(10, 4, '500', '6', 16516, null);
        $this->seedItem(11, 7, 'jf', 'lib-a', 1741608, null);
        $this->seedItem(12, 4, '600', '6', 1699150, null);
        $repository = $this->repository();

        self::assertTrue($repository->judgeItem(4, '500')->getValue());
        self::assertSame(2, $repository->judgeTitles([10, 11, 12])->getValue());
        self::assertSame(0, $repository->judgeTitles([10, 11, 12])->getValue());

        self::assertSame([[10], [11, 12], []], $this->castLost);
    }

    private function repository(): MediaServerAnotherWorkRepository
    {
        $logger = self::createStub(LoggerInterface::class);
        $providerFetches = self::createStub(MetadataProviderIdChanges::class);
        $providerFetches->method('castLost')->willReturnCallback(function (array $titleIds): void {
            $this->castLost[] = array_values(array_map(RowCast::int(...), $titleIds));
        });

        return new MediaServerAnotherWorkRepository(
            $this->mainDatabase(),
            new SqliteRunnerFactory(),
            $logger,
            new PeopleRepository($this->mainDatabase(), new SqliteRunnerFactory(), $logger),
            $providerFetches,
            new \App\Library\Merge\MediaTitleOwedMergeRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($this->mainDatabase(), $logger, new SqliteRunnerFactory())),
        );
    }

    private function seedItem(int $titleId, int $connectionId, string $remoteId, string $library, ?int $tmdb, ?int $tvdb, ?string $imdb = null): void
    {
        $service = $connectionId === 7 ? 'jellyfin' : 'plex';
        $statement = $this->db()->prepare(
            'INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, tmdb_id, tvdb_id, imdb_id, created_at, updated_at)
             VALUES (:title, :connection, :service, :library, :type, :remote, :tmdb, :tvdb, :imdb, :now, :now)',
        );
        self::assertNotFalse($statement);
        $statement->bindValue(':title', $titleId, SQLITE3_INTEGER);
        $statement->bindValue(':connection', $connectionId, SQLITE3_INTEGER);
        $statement->bindValue(':service', $service, SQLITE3_TEXT);
        $statement->bindValue(':library', $library, SQLITE3_TEXT);
        $statement->bindValue(':type', 'series', SQLITE3_TEXT);
        $statement->bindValue(':remote', $remoteId, SQLITE3_TEXT);
        $statement->bindValue(':tmdb', $tmdb, $tmdb === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $statement->bindValue(':tvdb', $tvdb, $tvdb === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $statement->bindValue(':imdb', $imdb, $imdb === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $statement->bindValue(':now', self::NOW, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
    }

    private function seedReference(int $titleId, string $kind, ?int $tmdb, ?int $tvdb, string $matchKind = 'source_id', string $source = 'servarr', ?string $imdb = null): void
    {
        $sql = $kind === 'manager'
            ? "INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tmdb_id, tvdb_id, imdb_id, created_at, updated_at)
               VALUES (:title, 1, 'sonarr', '1', :tmdb, :tvdb, :imdb, :now, :now)"
            : "INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_source, tmdb_id, tvdb_id, imdb_id, created_at, updated_at)
               VALUES (:title, 10, 'themoviedb', '1', :kind, NULLIF(:source, ''), :tmdb, :tvdb, :imdb, :now, :now)";
        $statement = $this->db()->prepare($sql);
        self::assertNotFalse($statement);
        $statement->bindValue(':title', $titleId, SQLITE3_INTEGER);
        $statement->bindValue(':tmdb', $tmdb, $tmdb === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $statement->bindValue(':tvdb', $tvdb, $tvdb === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $statement->bindValue(':imdb', $imdb, $imdb === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $statement->bindValue(':now', self::NOW, SQLITE3_TEXT);
        if ($kind !== 'manager') {
            $statement->bindValue(':kind', $matchKind, SQLITE3_TEXT);
            $statement->bindValue(':source', $source, SQLITE3_TEXT);
        }
        self::assertNotFalse($statement->execute());
    }

    private function seedSubRows(int $titleId, int $connectionId, string $remoteId, string $library): void
    {
        $service = $connectionId === 7 ? 'jellyfin' : 'plex';
        $now = self::NOW;
        $this->db()->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at)
            VALUES ((SELECT id FROM media_volumes WHERE media_title_id = {$titleId}), {$connectionId}, '{$service}', '{$library}', 'v{$remoteId}', '{$now}', '{$now}')");
        $this->db()->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at)
            VALUES ((SELECT id FROM media_entries WHERE media_title_id = {$titleId}), {$connectionId}, '{$service}', '{$library}', 'e{$remoteId}', '{$now}', '{$now}')");
    }
}
