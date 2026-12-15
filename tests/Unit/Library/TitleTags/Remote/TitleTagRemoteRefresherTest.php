<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Connections\Registry\Connection;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\Cast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\TitleTags\Remote\HeldTagLink;
use App\Library\TitleTags\Remote\RemoteAutoTagRule;
use App\Library\TitleTags\Remote\RemoteTagConnectionResolver;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagSnapshot;
use App\Library\TitleTags\Remote\TitleTagRemoteRefresher;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\Repositories\MediaServerTagRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingRemoteTagGateway;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\TitleTagStackFactory;

/**
 * The read side: what a snapshot does to the local copy of a remote tag column.
 *
 * A Servarr snapshot is complete, so the whole `tags` column is rewritten and a tag
 * removed remotely disappears locally. A Plex snapshot is the catalog alone, and the label
 * column stays the Plex sync's. Either way the catalog is rewritten, pruned and recounted,
 * for a connection no link names as well. Two Sonarr instances use tag id 5 for different
 * tags, so a read of the wrong instance fails here.
 */
final class TitleTagRemoteRefresherTest extends TestCase
{
    /** Membership ordering does not rewrite an unchanged satellite column. */
    public function testSnapshotMembershipOrderDoesNotCauseAWrite(): void
    {
        $gateway = new RecordingRemoteTagGateway(new RemoteTagSnapshot(
            [new RemoteTagIdentity('208', 'Anime'), new RemoteTagIdentity('33', 'Other')],
            ['208' => ['101'], '33' => ['101']],
            true,
        ));
        $result = $this->refresher($gateway, 'sonarr')->refreshConnection(1);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['tags' => 2, 'rows' => 0], $result->getValue());
        self::assertSame('[33,208]', $this->servarrTags(10));
    }

    /** A paused connection's tags are not read, and nothing stored changes. */
    public function testAPausedConnectionIsNotRead(): void
    {
        $gateway = new RecordingRemoteTagGateway(new RemoteTagSnapshot([], [], true));
        $before = $this->servarrTags(10);

        $result = $this->refresherFor($gateway, StubConnectionRegistry::withTypes('sonarr'), 'Plex answers as another server.')->refreshConnection(1);

        self::assertTrue($result->isFailure());
        self::assertSame('Plex answers as another server.', $result->getMessage());
        self::assertSame([], $gateway->reads);
        self::assertSame($before, $this->servarrTags(10));
    }

    private const string NOW = '2026-01-01 00:00:00';

    private SqliteConnection $db;

    private MainDatabase $mainDatabase;

    private LoggerInterface $logger;

    private SqliteRunnerFactory $factory;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $this->mainDatabase = $mainDatabase;
        $this->logger = self::createStub(LoggerInterface::class);
        $this->factory = new SqliteRunnerFactory();
        (new CurrentSchema(
            $mainDatabase,
            new SchemaDdlOperations($mainDatabase, $this->logger),
        ))->create();

        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAServarrRefreshRewritesTheWholeColumnFromTheSnapshot(): void
    {
        // Tag 208 keeps title 101 and gains title 102. Tag 33, which the snapshot no
        // longer reports at all, disappears from the column rather than lingering.
        $gateway = new RecordingRemoteTagGateway(new RemoteTagSnapshot(
            [new RemoteTagIdentity('208', 'anime')],
            ['208' => ['101', '102']],
            true,
        ));

        $refreshed = $this->refresher($gateway, 'sonarr')->refreshConnection(1);

        self::assertTrue($refreshed->isSuccess(), $refreshed->getMessage());
        self::assertSame(['tags' => 1, 'rows' => 2], $refreshed->getValue());
        self::assertSame('[208]', $this->servarrTags(10));
        self::assertSame('[208]', $this->servarrTags(11));
    }

    /**
     * A Sonarr, Radarr, or Lidarr that answers with no tags at all once is as likely an app that
     * was not ready, so nothing is held, but the second such answer in a row holds each link to
     * one of its tag numbers with one warning, and an answer with tags ends the row.
     */
    public function testAnAppThatAnswersWithNoTagsTwiceInARowHoldsItsNumberedLinks(): void
    {
        $spy = new SpyLogger();
        $this->logger = $spy;
        // The held test compares names with UNICODE_LOWER, which the factory registers.
        (new SqliteConnectionFactory())->configure($this->db, $spy);
        $empty = new RecordingRemoteTagGateway(new RemoteTagSnapshot([], [], true));

        self::assertTrue($this->refresher($empty, 'sonarr')->refreshConnection(1)->isSuccess());
        self::assertSame([], $this->heldLinks(), 'One empty answer holds nothing.');

        self::assertTrue($this->refresher($empty, 'sonarr')->refreshConnection(1)->isSuccess());
        self::assertSame([1 => true], $this->heldLinks(), 'The second empty answer holds the link to tag 208.');
        $warnings = $spy->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('because Sonarr answered two tag refreshes in a row with no tags at all, so it no longer has tag 208 “anime”', $warnings[0]);

        self::assertTrue($this->refresher($empty, 'sonarr')->refreshConnection(1)->isSuccess());
        self::assertCount(1, $spy->messagesAt(LogLevel::Warning), 'A third empty answer warns no more.');

        $back = new RecordingRemoteTagGateway(new RemoteTagSnapshot([new RemoteTagIdentity('208', 'anime')], ['208' => ['101']], true));
        self::assertTrue($this->refresher($back, 'sonarr')->refreshConnection(1)->isSuccess());
        self::assertSame([], $this->heldLinks(), 'An answer with tags ends the row and the hold.');
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM mediamanager_empty_tag_catalogs'));
    }

    /**
     * Each held link by mapping id, with whether it is held because its app has no tags at all.
     *
     * @return array<int, bool>
     */
    private function heldLinks(): array
    {
        $result = $this->db->query('SELECT m.id, ' . HeldTagLink::columnsSql('m') . ' FROM tag_mappings m WHERE ' . HeldTagLink::isHeldSql('m') . ' ORDER BY m.id');
        self::assertNotFalse($result);
        $held = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $held[Cast::toInt($row['id'] ?? null)] = (bool) ($row['app_empty'] ?? false);
        }
        $result->finalize();

        return $held;
    }

    public function testAServarrTitleTheSnapshotNamesForNoTagIsEmptied(): void
    {
        $gateway = new RecordingRemoteTagGateway(new RemoteTagSnapshot(
            [new RemoteTagIdentity('208', 'anime')],
            ['208' => []],
            true,
        ));

        self::assertTrue($this->refresher($gateway, 'sonarr')->refreshConnection(1)->isSuccess());

        self::assertSame('[]', $this->servarrTags(10));
        self::assertSame('[]', $this->servarrTags(11));
    }

    public function testAServarrRefreshThatFindsNothingNewWritesNoRow(): void
    {
        $gateway = new RecordingRemoteTagGateway(new RemoteTagSnapshot(
            [new RemoteTagIdentity('33', 'other'), new RemoteTagIdentity('208', 'anime')],
            ['33' => ['101'], '208' => ['101']],
            true,
        ));

        $refreshed = $this->refresher($gateway, 'sonarr')->refreshConnection(1);

        self::assertTrue($refreshed->isSuccess(), $refreshed->getMessage());
        // Title 10 already reads [33,208] and title 11 already reads []. Only rows whose
        // value actually changes are written.
        self::assertSame(0, $refreshed->getValue()['rows']);
    }

    public function testAServarrRefreshPrunesOnlyTheReadConnectionsCatalog(): void
    {
        $now = self::NOW;
        // A second Sonarr instance the refresh does not read. Its tag 999 names something
        // else there and must survive the first instance's prune.
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (2, 'sonarr-4k', 'Sonarr 4K', 'sonarr', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name)
             VALUES (1, 'sonarr', '208', 'anime'), (1, 'sonarr', '999', 'gone'), (2, 'sonarr', '999', 'kept')",
        ));
        $gateway = new RecordingRemoteTagGateway(new RemoteTagSnapshot(
            [new RemoteTagIdentity('208', 'anime')],
            ['208' => ['101']],
            true,
        ));

        self::assertTrue($this->refresher($gateway, 'sonarr')->refreshConnection(1)->isSuccess());

        $remaining = [];
        $result = $this->db->query('SELECT connection_id, remote_tag_id FROM mediamanager_tags ORDER BY connection_id, remote_tag_id');
        self::assertNotFalse($result);
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $remaining[] = Cast::toString($row['connection_id'] ?? null) . ':' . Cast::toString($row['remote_tag_id'] ?? null);
        }
        $result->finalize();
        self::assertSame(['1:208', '2:999'], $remaining);
    }

    public function testAPlexRefreshReadsTheCatalogAndLeavesTheLabelColumnToThePlexSync(): void
    {
        // The snapshot carries no membership, so title 20 keeps Sci-Fi and title 21 does not
        // gain it. The counts come from the column the Plex sync wrote.
        $gateway = new RecordingRemoteTagGateway(new RemoteTagSnapshot(
            [new RemoteTagIdentity('Sci-Fi', 'Sci-Fi', '77'), new RemoteTagIdentity('Kids', 'Kids', '78')],
            [],
            false,
        ));

        $refreshed = $this->refresher($gateway, 'plex')->refreshConnection(4);

        self::assertTrue($refreshed->isSuccess(), $refreshed->getMessage());
        self::assertSame(['tags' => 2, 'rows' => 0], $refreshed->getValue());
        self::assertSame(['Kids', 'Sci-Fi'], $this->labels(20));
        self::assertSame(['Kids'], $this->labels(21));
        self::assertSame(['4:77 Sci-Fi=1', '4:78 Kids=2'], $this->catalog('mediaserver_labels', 4));
    }

    public function testAConnectionThatCannotBeReadFailsAndTheColumnIsLeftAlone(): void
    {
        $gateway = new RecordingRemoteTagGateway();
        $gateway->failSnapshot = true;

        $refreshed = $this->refresher($gateway, 'sonarr')->refreshConnection(1);

        self::assertTrue($refreshed->isFailure());
        // A stale copy delays a change. Overwriting it from a snapshot that was never
        // taken would remove one.
        self::assertSame('[33,208]', $this->servarrTags(10));
    }

    public function testACatalogThatCannotBeWrittenIsNotPruned(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count)
             VALUES (1, 'sonarr', '999', 'kept', 3)",
        ));
        self::assertTrue($this->db->exec(
            "CREATE TRIGGER refuse_catalog BEFORE INSERT ON mediamanager_tags
             BEGIN SELECT RAISE(ABORT, 'catalog refused'); END",
        ));
        $gateway = new RecordingRemoteTagGateway(new RemoteTagSnapshot(
            [new RemoteTagIdentity('208', 'anime')],
            ['208' => ['101', '102']],
            true,
        ));

        $refreshed = $this->refresher($gateway, 'sonarr')->refreshConnection(1);

        self::assertTrue($refreshed->isFailure());
        self::assertStringContainsString('anime', $refreshed->getMessage());
        self::assertSame(['1:999 kept=3'], $this->catalog('mediamanager_tags', 1));
        self::assertSame('[33,208]', $this->servarrTags(10));
    }

    public function testAConnectionNoMappingNamesFillsItsCatalogWithCounts(): void
    {
        $this->addSonarr4k();
        $gateway = new RecordingRemoteTagGateway();
        $gateway->snapshotsByConnection[2] = new RemoteTagSnapshot(
            [new RemoteTagIdentity('5', 'uhd'), new RemoteTagIdentity('6', 'unused')],
            ['5' => ['201'], '6' => []],
            true,
        );

        $refreshed = $this->refresherFor($gateway, $this->twoSonarrs())->refreshConnection(2);

        self::assertTrue($refreshed->isSuccess(), $refreshed->getMessage());
        self::assertSame(['tags' => 2, 'rows' => 0], $refreshed->getValue());
        self::assertSame([2], $gateway->reads);
        self::assertSame(['2:5 uhd=1', '2:6 unused=0'], $this->catalog('mediamanager_tags', 2));
        // A catalog read assigns nothing here.
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_title_tags'));
    }

    public function testTwoInstancesWhoseTagIdsCollideEachFillTheirOwnCatalog(): void
    {
        // Tag id 5 is "anime" on the first Sonarr and "uhd" on the second. Each count and
        // each column must come from its own instance's answer.
        $this->addSonarr4k();
        $gateway = new RecordingRemoteTagGateway();
        $gateway->snapshotsByConnection[1] = new RemoteTagSnapshot(
            [new RemoteTagIdentity('5', 'anime')],
            ['5' => ['101', '102']],
            true,
        );
        $gateway->snapshotsByConnection[2] = new RemoteTagSnapshot(
            [new RemoteTagIdentity('5', 'uhd')],
            ['5' => []],
            true,
        );
        $refresher = $this->refresherFor($gateway, $this->twoSonarrs());

        self::assertTrue($refresher->refreshConnection(1)->isSuccess());
        self::assertTrue($refresher->refreshConnection(2)->isSuccess());

        self::assertSame(['1:5 anime=2'], $this->catalog('mediamanager_tags', 1));
        self::assertSame(['2:5 uhd=0'], $this->catalog('mediamanager_tags', 2));
        self::assertSame('[5]', $this->servarrTags(10));
        self::assertSame('[5]', $this->servarrTags(11));
        self::assertSame('[]', $this->servarrTags(12));
        self::assertSame([1, 2], $gateway->reads);
    }

    public function testTheLinkedConnectionsAreThoseAnEnabledLinkNames(): void
    {
        $this->addSonarr4k();
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
             VALUES (3, 'inbound', 2, '5', 'uhd', 1, 0, '{$now}', '{$now}')",
        ));

        $linked = $this->refresherFor(new RecordingRemoteTagGateway(), $this->twoSonarrs())->linkedConnectionIds();

        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        self::assertSame([1, 4], $linked->getValue());
    }

    public function testAPlexConnectionNoMappingNamesFillsItsCatalogAndMovesNoLabel(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (6, 'plex-music', 'Plex Music', 'plex', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, labels_json, created_at, updated_at)
             VALUES (20, 6, 'plex', 'rk-60', '[\"jazz\"]', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name)
             VALUES (6, 'plex', '79', 'Deleted in Plex'), (4, 'plex', '79', 'Other server')",
        ));
        $gateway = new RecordingRemoteTagGateway();
        $gateway->snapshotsByConnection[6] = new RemoteTagSnapshot(
            [new RemoteTagIdentity('Jazz', 'Jazz', '77'), new RemoteTagIdentity('Rock', 'Rock', '78')],
            [],
            false,
        );
        $registry = StubConnectionRegistry::of([
            StubConnectionRegistry::connection('plex'),
            new Connection(id: 'plex-music', name: 'Plex Music', type: 'plex', enabled: true, address: 'localhost', port: 1, ssl: false, baseUrl: '', apiKey: 'test', webUrl: ''),
        ]);

        $refreshed = $this->refresherFor($gateway, $registry)->refreshConnection(6);

        self::assertTrue($refreshed->isSuccess(), $refreshed->getMessage());
        self::assertSame(['tags' => 2, 'rows' => 0], $refreshed->getValue());
        // The label the server no longer lists is dropped, and the other server's row with
        // the same id is not.
        self::assertSame(['6:77 Jazz=1', '6:78 Rock=0'], $this->catalog('mediaserver_labels', 6));
        self::assertSame(['4:79 Other server=0'], $this->catalog('mediaserver_labels', 4));
        self::assertSame(['jazz'], $this->labelsOn(6, 'rk-60'));
    }

    public function testAConnectionWithNoTagSurfaceIsRefusedWithoutARequest(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (7, 'jellyfin', 'Jellyfin', 'jellyfin', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}')",
        ));
        $gateway = new RecordingRemoteTagGateway();
        $refresher = $this->refresherFor($gateway, StubConnectionRegistry::withTypes('jellyfin', 'sonarr'));

        $jellyfin = $refresher->refreshConnection(7);
        $missing = $refresher->refreshConnection(99);

        self::assertTrue($jellyfin->isFailure());
        self::assertSame('Jellyfin has no tags Tabularr syncs.', $jellyfin->getMessage());
        self::assertTrue($missing->isFailure());
        self::assertSame([], $gateway->reads);
    }

    public function testAFailedReadLeavesTheCatalogAsItWas(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count)
             VALUES (1, 'sonarr', '208', 'anime', 4)",
        ));
        $gateway = new RecordingRemoteTagGateway();
        $gateway->failSnapshot = true;

        $refreshed = $this->refresher($gateway, 'sonarr')->refreshConnection(1);

        self::assertTrue($refreshed->isFailure());
        self::assertSame(['1:208 anime=4'], $this->catalog('mediamanager_tags', 1));
    }

    public function testAServarrRefreshStoresEachTagsRolesAndTheRules(): void
    {
        // Tag 33 drives nothing, so it is stored with no roles rather than left as it was.
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, roles_json)
             VALUES (1, 'sonarr', '33', 'other', '{\"indexer\":[4]}')",
        ));
        $gateway = new RecordingRemoteTagGateway($this->describedSnapshot(
            ['208' => ['release_profile' => [['id' => 1, 'name' => 'No x265'], ['id' => 2, 'name' => '']], 'indexer' => [['id' => 1, 'name' => 'Indexer']]]],
            [new RemoteAutoTagRule(1, 'NOT X265', true, [208]), new RemoteAutoTagRule(2, 'Kids', false, [33, 208])],
        ));

        $refreshed = $this->refresher($gateway, 'sonarr')->refreshConnection(1);

        self::assertTrue($refreshed->isSuccess(), $refreshed->getMessage());
        self::assertSame(['33' => '{}', '208' => '{"release_profile":[{"id":1,"name":"No x265"},{"id":2,"name":""}],"indexer":[{"id":1,"name":"Indexer"}]}'], $this->roles(1));
        self::assertSame(['1:1 NOT X265 1 [208]', '1:2 Kids 0 [33,208]'], $this->rules());
    }

    public function testARefreshThatFindsTheSameRolesAndRulesWritesNeither(): void
    {
        $snapshot = $this->describedSnapshot(['208' => ['indexer' => [['id' => 1, 'name' => 'Indexer']]]], [new RemoteAutoTagRule(1, 'NOT X265', true, [208])]);
        $refresher = $this->refresher(new RecordingRemoteTagGateway($snapshot), 'sonarr');
        self::assertTrue($refresher->refreshConnection(1)->isSuccess());
        $this->countWrites();

        self::assertTrue($refresher->refreshConnection(1)->isSuccess());

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM described_writes'));
    }

    public function testARenamedSettingUpdatesItsStoredNameOnTheNextRefresh(): void
    {
        $gateway = new RecordingRemoteTagGateway($this->describedSnapshot(['208' => ['indexer' => [['id' => 1, 'name' => 'Old name']]]], []));
        $refresher = $this->refresher($gateway, 'sonarr');
        self::assertTrue($refresher->refreshConnection(1)->isSuccess());
        $this->countWrites();
        $gateway->snapshotsByConnection[1] = $this->describedSnapshot(['208' => ['indexer' => [['id' => 1, 'name' => 'New name']]]], []);

        self::assertTrue($refresher->refreshConnection(1)->isSuccess());

        self::assertSame(['33' => '{}', '208' => '{"indexer":[{"id":1,"name":"New name"}]}'], $this->roles(1));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM described_writes'));
    }

    public function testARefreshReplacesChangedRulesAndDropsTheOnesTheAppDeleted(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
             VALUES (1, 1, 'Old name', 0, '[33]'), (1, 2, 'Deleted', 1, '[208]')",
        ));
        $gateway = new RecordingRemoteTagGateway($this->describedSnapshot(
            [],
            [new RemoteAutoTagRule(1, 'NOT X265', true, [208]), new RemoteAutoTagRule(3, 'New', false, [])],
        ));

        self::assertTrue($this->refresher($gateway, 'sonarr')->refreshConnection(1)->isSuccess());

        self::assertSame(['1:1 NOT X265 1 [208]', '1:3 New 0 []'], $this->rules());
    }

    public function testAnAppWithNoRulesStoresNone(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
             VALUES (1, 1, 'Gone', 1, '[208]')",
        ));
        $gateway = new RecordingRemoteTagGateway($this->describedSnapshot([], []));

        self::assertTrue($this->refresher($gateway, 'sonarr')->refreshConnection(1)->isSuccess());

        self::assertSame([], $this->rules());
    }

    public function testASnapshotThatDidNotReadTheRulesKeepsTheStoredOnes(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
             VALUES (1, 1, 'NOT X265', 1, '[208]')",
        ));
        $gateway = new RecordingRemoteTagGateway($this->describedSnapshot(['208' => ['indexer' => [['id' => 1, 'name' => 'Indexer']]]], null));

        self::assertTrue($this->refresher($gateway, 'sonarr')->refreshConnection(1)->isSuccess());

        self::assertSame(['1:1 NOT X265 1 [208]'], $this->rules());
        self::assertSame(['33' => '{}', '208' => '{"indexer":[{"id":1,"name":"Indexer"}]}'], $this->roles(1));
    }

    public function testARulesWriteThatFailsRollsTheCatalogBack(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count)
             VALUES (1, 'sonarr', '999', 'kept', 3)",
        ));
        self::assertTrue($this->db->exec(
            "CREATE TRIGGER refuse_rules BEFORE INSERT ON mediamanager_auto_tag_rules
             BEGIN SELECT RAISE(ABORT, 'rules refused'); END",
        ));
        $gateway = new RecordingRemoteTagGateway($this->describedSnapshot([], [new RemoteAutoTagRule(1, 'NOT X265', true, [208])]));

        $refreshed = $this->refresher($gateway, 'sonarr')->refreshConnection(1);

        self::assertTrue($refreshed->isFailure());
        self::assertStringContainsString('NOT X265', $refreshed->getMessage());
        self::assertSame(['1:999 kept=3'], $this->catalog('mediamanager_tags', 1));
        self::assertSame('[33,208]', $this->servarrTags(10));
    }

    /**
     * The seeded Sonarr's tags 33 and 208, with title 10 carrying both, and the given roles and rules.
     *
     * @param array<array-key, array<string, list<array{id: int, name: string}>>> $roles
     * @param list<RemoteAutoTagRule>|null $rules
     */
    private function describedSnapshot(array $roles, ?array $rules): RemoteTagSnapshot
    {
        return new RemoteTagSnapshot(
            [new RemoteTagIdentity('33', 'other'), new RemoteTagIdentity('208', 'anime')],
            ['33' => ['101'], '208' => ['101']],
            true,
            $roles,
            $rules,
        );
    }

    /** Records every later change to a tag's roles and to a stored rule in `described_writes`. */
    private function countWrites(): void
    {
        self::assertTrue($this->db->exec(<<<'SQL'
CREATE TABLE described_writes (what TEXT NOT NULL);
CREATE TRIGGER roles_written AFTER UPDATE OF roles_json ON mediamanager_tags BEGIN INSERT INTO described_writes VALUES ('roles'); END;
CREATE TRIGGER rule_inserted AFTER INSERT ON mediamanager_auto_tag_rules BEGIN INSERT INTO described_writes VALUES ('insert'); END;
CREATE TRIGGER rule_updated AFTER UPDATE ON mediamanager_auto_tag_rules BEGIN INSERT INTO described_writes VALUES ('update'); END;
CREATE TRIGGER rule_deleted AFTER DELETE ON mediamanager_auto_tag_rules BEGIN INSERT INTO described_writes VALUES ('delete'); END;
SQL));
    }

    /** @return array<string, string> remote tag id to stored roles, for one connection */
    private function roles(int $connectionId): array
    {
        $result = $this->db->query('SELECT remote_tag_id, roles_json FROM mediamanager_tags WHERE connection_id = ' . $connectionId . ' ORDER BY CAST(remote_tag_id AS INTEGER)');
        self::assertNotFalse($result);
        $roles = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $roles[Cast::toString($row['remote_tag_id'] ?? null)] = Cast::toString($row['roles_json'] ?? null);
        }
        $result->finalize();

        return $roles;
    }

    /** @return list<string> every stored rule as "connection:rule name flag tags" */
    private function rules(): array
    {
        $result = $this->db->query(
            "SELECT connection_id || ':' || remote_rule_id || ' ' || name || ' ' || remove_automatically || ' ' || tag_ids_json AS row
               FROM mediamanager_auto_tag_rules ORDER BY connection_id, remote_rule_id",
        );
        self::assertNotFalse($result);
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = Cast::toString($row['row'] ?? null);
        }
        $result->finalize();

        return $rows;
    }

    /** A refresher whose registry serves one gateway and one connection of `$provider`. */
    private function refresher(RecordingRemoteTagGateway $gateway, string $provider): TitleTagRemoteRefresher
    {
        return $this->refresherFor($gateway, StubConnectionRegistry::withTypes($provider));
    }

    /** A refresher over real catalog writers, reading the connections `$registry` holds. */
    private function refresherFor(RecordingRemoteTagGateway $gateway, StubConnectionRegistry $registry, string $paused = ''): TitleTagRemoteRefresher
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(
            static fn(string $ns, string $key, callable $loader): mixed => $loader(),
        );

        return new TitleTagRemoteRefresher(
            $this->mainDatabase,
            $this->logger,
            $this->factory,
            RemoteTagPushFixture::registry($gateway),
            new RemoteTagConnectionResolver(
                $this->mainDatabase,
                $this->logger,
                $this->factory,
                $registry,
            ),
            new TitleTagSatelliteMirror($this->mainDatabase, $this->logger, $this->factory),
            new MediaManagerSatelliteRepository(
                $this->mainDatabase,
                $this->logger,
                $this->factory,
                $cache,
                new MediaIdentityRepository($this->mainDatabase, $this->logger, $this->factory),
                resultHandler: new \App\Core\Utils\ResultHandler($this->logger),
            ),
            new MediaServerTagRepository($this->mainDatabase, $this->factory, $this->logger),
            new MediaWriteTransaction($this->mainDatabase, $this->logger, $this->factory),
            new \Tests\Support\StubMediaServerPause($paused),
            TitleTagStackFactory::over($this->mainDatabase, $this->logger, $this->factory)->reads,
        );
    }

    /** The first Sonarr and a second one, "Sonarr 4K", in the config the resolver reads. */
    private function twoSonarrs(): StubConnectionRegistry
    {
        return StubConnectionRegistry::of([
            StubConnectionRegistry::connection('sonarr'),
            new Connection(id: 'sonarr-4k', name: 'Sonarr 4K', type: 'sonarr', enabled: true, address: 'localhost', port: 1, ssl: false, baseUrl: '', apiKey: 'test', webUrl: ''),
        ]);
    }

    /** Connection 2, a second Sonarr with no mapping, whose one title 12 carries its tag 5. */
    private function addSonarr4k(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (2, 'sonarr-4k', 'Sonarr 4K', 'sonarr', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
             VALUES (12, 'Title 12', 'title 12', '/media/title-12', 'series', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, tags_json, created_at, updated_at, service)
             VALUES (12, 2, 201, '[5]', '{$now}', '{$now}', 'sonarr')",
        ));
    }

    /**
     * One connection's catalog rows as "connection:id name=count".
     *
     * @return list<string>
     */
    private function catalog(string $table, int $connectionId): array
    {
        $result = $this->db->query(sprintf(
            "SELECT connection_id || ':' || remote_tag_id || ' ' || name || '=' || title_count AS row
               FROM %s WHERE connection_id = %d ORDER BY remote_tag_id",
            $table === 'mediaserver_labels' ? 'mediaserver_labels' : 'mediamanager_tags',
            $connectionId,
        ));
        self::assertNotFalse($result);
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = Cast::toString($row['row'] ?? null);
        }
        $result->finalize();

        return $rows;
    }

    /** @return list<string> */
    private function labelsOn(int $connectionId, string $remoteId): array
    {
        $value = $this->db->querySingle(sprintf(
            "SELECT labels_json FROM mediaserver_titles WHERE connection_id = %d AND remote_id = '%s'",
            $connectionId,
            $remoteId,
        ));
        /** @var list<string> $labels */
        $labels = json_decode(Cast::toString($value), true);

        return $labels;
    }

    private function servarrTags(int $mediaTitleId): string
    {
        $result = $this->db->query(
            'SELECT tags_json FROM mediamanager_titles WHERE media_title_id = ' . $mediaTitleId,
        );
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertNotFalse($row);

        return Cast::toString($row['tags_json'] ?? '');
    }

    /** @return list<string> */
    private function labels(int $mediaTitleId): array
    {
        $result = $this->db->query(
            'SELECT labels_json FROM mediaserver_titles WHERE media_title_id = ' . $mediaTitleId,
        );
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertNotFalse($row);
        /** @var list<string> $labels */
        $labels = json_decode(Cast::toString($row['labels_json'] ?? '[]'), true);
        sort($labels);

        return $labels;
    }

    /**
     * One Sonarr and one Plex connection, each carrying one enabled mapping.
     *
     * The Sonarr rows read `[33,208]` and `[]`. The Plex rows both carry the unmapped
     * label "Kids", and only title 20 carries the mapped "Sci-Fi".
     */
    private function seed(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (1, 'sci-fi', 'Sci-Fi', 'sci-fi', '', '{$now}', '{$now}')",
        ));
        // config_key matches StubConnectionRegistry's connection id for the type.
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (1, 'sonarr', 'Sonarr', 'sonarr', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}'),
                    (4, 'plex', 'Plex', 'plex', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}')",
        ));
        foreach ([10, 11, 20, 21] as $titleId) {
            self::assertTrue($this->db->exec(sprintf(
                "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                 VALUES (%d, 'Title %d', 'title %d', '/media/title-%d', 'series', '%s', '%s')",
                $titleId,
                $titleId,
                $titleId,
                $titleId,
                $now,
                $now,
            )));
        }
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, tags_json, created_at, updated_at, service)
             VALUES (10, 1, 101, '[33,208]', '{$now}', '{$now}', 'sonarr'),
                    (11, 1, 102, '[]', '{$now}', '{$now}', 'sonarr')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, labels_json, created_at, updated_at)
             VALUES (20, 4, 'plex', 'rk-20', '[\"Kids\",\"Sci-Fi\"]', '{$now}', '{$now}'),
                    (21, 4, 'plex', 'rk-21', '[\"Kids\"]', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
             VALUES (1, 'bidirectional', 1, '208', 'anime', 1, 1, '{$now}', '{$now}'),
                    (2, 'bidirectional', 4, 'Sci-Fi', 'Sci-Fi', 1, 1, '{$now}', '{$now}')",
        ));
    }
}
