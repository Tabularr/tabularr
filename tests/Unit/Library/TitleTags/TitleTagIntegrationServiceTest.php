<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\Cast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\State\TitleTagSends;
use App\Library\TitleTags\TitleTagIntegrationService;
use PHPUnit\Framework\TestCase;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\TitleTagStack;

/**
 * Inbound mapping matching, remote tag import and link keys.
 *
 * The load-bearing fact these pin down: `mediamanager_titles.tags_json` stores Servarr's
 * numeric tag ids, not labels. A mapping keyed on the label matched nothing and
 * reported success, because "no title carries this tag" is a legitimate answer,
 * which is why the failure went unnoticed. The two media-server providers added
 * alongside Plex share one table and must be told apart by `service`.
 */
final class TitleTagIntegrationServiceTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private SqliteConnection $db;

    private TitleTagStack $stack;
    private TitleTagIntegrationService $service;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema(
            $mainDatabase,
            new SchemaDdlOperations($mainDatabase, $logger),
        ))->create();

        $transaction = new MediaWriteTransaction($mainDatabase, $logger, $factory);
        $this->stack = new TitleTagStack($mainDatabase, $logger, $factory, $transaction);
        $this->service = new TitleTagIntegrationService(
            $mainDatabase,
            $logger,
            $factory,
            $transaction,
            $this->stack->sends,
            RemoteTagPushFixture::registry(),
        );

        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testServarrMappingMatchesOnTheNumericTagIdTheSatelliteStores(): void
    {
        $saved = $this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        $sync = $this->read();
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame(1, $sync->getValue()['added']);
        self::assertSame([10], $this->assignedTitleIds());
        self::assertSame(LogLevel::Info, $sync->getLogLevel());
        self::assertSame('Read 1 link(s): 1 tag(s) added and 0 removed in a connection.', $sync->getMessage());

        $unchanged = $this->read();
        self::assertTrue($unchanged->isSuccess(), $unchanged->getMessage());
        self::assertSame(LogLevel::Debug, $unchanged->getLogLevel());
        self::assertSame('Read 1 link(s): 0 tag(s) added and 0 removed in a connection.', $unchanged->getMessage());
    }

    /**
     * The mapping a user actually writes by hand. The id is invisible in every
     * Servarr UI, so the label is the obvious thing to type, and before the
     * `mediamanager_tags` fallback it matched nothing, silently.
     */
    public function testServarrMappingAlsoMatchesWhenKeyedOnTheLabel(): void
    {
        $saved = $this->service->saveMapping(null, 'sonarr', 'inbound', 1, 'DONT-Encode', 1, true);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        $sync = $this->read();
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame([10], $this->assignedTitleIds());
    }

    /** Jellyfin and Emby tags are scraped keywords, so neither is a tag provider. */
    public function testJellyfinAndEmbyAreNotTagProviders(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'jellyfin', 'inbound', 7, 'Anime', 1, true)->isFailure());
        self::assertTrue($this->service->saveMapping(null, 'emby', 'inbound', 8, 'Anime', 1, true)->isFailure());

        // A Plex mapping on the same text reads only Plex rows. Titles 12 and 13 carry
        // "Anime" on Jellyfin and Emby.
        $saved = $this->service->saveMapping(null, 'plex', 'inbound', 4, 'Anime', 1, true);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($this->read()->isSuccess());
        self::assertSame([], $this->assignedTitleIds());
    }

    public function testLidarrConnectionsAreOfferedToMappings(): void
    {
        $connections = $this->service->listConnections();
        self::assertTrue($connections->isSuccess(), $connections->getMessage());

        $types = array_column($connections->getValue(), 'type');
        sort($types);
        // Everything a provider can read, and nothing else. Tdarr, Jellyfin and Emby are
        // not tag sources.
        self::assertSame(['lidarr', 'plex', 'radarr', 'sonarr'], $types);
    }

    public function testRemoteTagOptionsCarryTheKeyTheSatelliteActuallyStores(): void
    {
        $options = $this->service->listRemoteTagOptions();
        self::assertTrue($options->isSuccess(), $options->getMessage());

        $byLabel = [];
        foreach ($options->getValue() as $row) {
            $byLabel[Cast::toString($row['remote_name'] ?? null)] = $row;
        }

        // Servarr. The id; media server  to  the label text.
        self::assertSame('208', Cast::toString($byLabel['dont-encode']['remote_key'] ?? null));
        // The instance kind IS the provider: a Sonarr tag belongs to the `sonarr`
        // picker, not to a pooled `servarr` one offering all three catalogs.
        self::assertSame('sonarr', Cast::toString($byLabel['dont-encode']['provider'] ?? null));
        self::assertSame('radarr', Cast::toString($byLabel['kids']['provider'] ?? null));
        self::assertSame('Anime', Cast::toString($byLabel['Anime']['remote_key'] ?? null));
        self::assertSame('jellyfin', Cast::toString($byLabel['Anime']['provider'] ?? null));
    }

    /**
     * The reason the pooled `servarr` provider had to go. Sonarr's #208 and
     * Radarr's #208 are unrelated tags; an unscoped mapping matched both, and
     * nothing about the result said so.
     */
    public function testSonarrAndRadarrMappingsDoNotMatchEachOthersTagIds(): void
    {
        $saved = $this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        $sync = $this->read();
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame([10], $this->assignedTitleIds());
    }

    public function testRadarrMappingMatchesOnlyItsOwnInstance(): void
    {
        $saved = $this->service->saveMapping(null, 'radarr', 'inbound', 2, '208', 1, true);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        $sync = $this->read();
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame([14], $this->assignedTitleIds());
    }

    /**
     * A Radarr mapping keyed on a *label* must resolve that label through Radarr's
     * own tag list. Unscoped, "kids" would have found whatever id any instance
     * happened to give the name.
     */
    public function testAServarrLabelResolvesWithinItsOwnInstanceOnly(): void
    {
        $saved = $this->service->saveMapping(null, 'sonarr', 'inbound', 1, 'kids', 1, true);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        $sync = $this->read();
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        // "kids" is a Radarr tag. A Sonarr mapping for it matches nothing. Not
        // Radarr's title 14, and not Sonarr's title 10 which merely shares the id.
        self::assertSame([], $this->assignedTitleIds());
    }

    public function testStaleAssignmentIsRemovedWhenTheScopedRowDropsTheTag(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->read()->isSuccess());
        self::assertSame([10], $this->assignedTitleIds());

        // Sonarr dropped the tag from the series; the next sync must notice.
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33]' WHERE media_title_id = 10"));

        $sync = $this->read();
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame(1, $sync->getValue()['removed']);
        self::assertSame([], $this->assignedTitleIds());
    }

    /**
     * A link whose tag id Sonarr now names otherwise pulls nothing either way. The assignments it
     * pulled stay, and none are added from the tag that took the id.
     */
    public function testALinkWhoseAppNameChangedPullsNothing(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->read()->isSuccess());
        self::assertTrue($this->db->exec("UPDATE mediamanager_tags SET name = 'decoy' WHERE connection_id = 1 AND remote_tag_id = '208'"));
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33]' WHERE media_title_id = 10"));
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33,208]' WHERE media_title_id = 11"));

        $sync = $this->read();

        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame([['mappings' => 0, 'added' => 0, 'removed' => 0], [10]], [$sync->getValue(), $this->assignedTitleIds()]);
    }

    /**
     * A link whose tag number left a catalog that still lists other tags pulls nothing, so the
     * titles it pulled keep the tag, and its remote clear is refused, because no tag there has
     * that number to clear.
     */
    public function testALinkWhoseTagNumberLeftTheCatalogPullsNothingAndClearsNothing(): void
    {
        $saved = $this->service->saveMapping(null, 'sonarr', 'bidirectional', 1, '208', 1, true);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($this->read()->isSuccess());
        self::assertTrue($this->db->exec("DELETE FROM mediamanager_tags WHERE connection_id = 1 AND remote_tag_id = '208'"));
        self::assertTrue($this->db->exec("INSERT OR IGNORE INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '300', 'other')"));
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33]' WHERE media_title_id = 10"));

        $sync = $this->read();
        $cleared = $this->clear($saved->getValue());

        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame([['mappings' => 0, 'added' => 0, 'removed' => 0], [10]], [$sync->getValue(), $this->assignedTitleIds()]);
        self::assertTrue($cleared->isFailure());
        self::assertStringContainsString('no longer has tag 208', $cleared->getMessage());
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    /**
     * A pull reads its links before it waits for the write lock, and a tag refresh holding that
     * lock can commit another app's tag under the link's id in the meantime. The pull then finds
     * the link held and takes nothing from the other tag.
     */
    public function testALinkHeldWhileThePullWaitsForTheLockPullsNothing(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->read()->isSuccess());
        $db = $this->db;
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $refreshFirst = new class ($mainDatabase, $logger, $factory, $db) extends MediaWriteTransaction {
            public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $factory, private readonly SqliteConnection $db)
            {
                parent::__construct($mainDatabase, $logger, $factory);
            }

            #[\Override]
            public function run(callable $operation): mixed
            {
                // What a tag refresh commits while the pull waits: the other app's name for 208
                // and its titles.
                $this->db->exec("UPDATE mediamanager_tags SET name = 'decoy' WHERE connection_id = 1 AND remote_tag_id = '208'");
                $this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33]' WHERE media_title_id = 10");
                $this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33,208]' WHERE media_title_id = 11");

                return parent::run($operation);
            }
        };
        $sync = (new TitleTagStack($mainDatabase, $logger, $factory, $refreshFirst))->reads->readTags(null, null, null, true);

        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame([0, 0, [10]], [$sync->getValue()['added'], $sync->getValue()['removed'], $this->assignedTitleIds()]);
    }

    /**
     * One tag refresh that reads Sonarr with no tags at all may have read an app that was not
     * ready, so the pull takes it as unread and a title keeps the tag it had only from Sonarr.
     */
    public function testOneEmptyTagAnswerIsNotPulled(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->read()->isSuccess());
        $this->answerWithNoTags(1);

        $sync = $this->read();

        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame([0, [10]], [$sync->getValue()['removed'], $this->assignedTitleIds()]);
    }

    /**
     * A second refresh in a row that reads Sonarr with no tags at all is Sonarr's answer, so the
     * pull takes the tag off the titles that had it only from Sonarr, although the link is held
     * from that answer on and sends nothing.
     */
    public function testASecondEmptyTagAnswerInARowRemovesThePulledTag(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->read()->isSuccess());
        $this->answerWithNoTags(2);

        $sync = $this->read();

        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame([1, []], [$sync->getValue()['removed'], $this->assignedTitleIds()]);
    }

    /** What a tag refresh writes when Sonarr answers with no tags, after `$answers` such answers in a row. */
    private function answerWithNoTags(int $answers): void
    {
        self::assertTrue($this->db->exec('DELETE FROM mediamanager_tags WHERE connection_id = 1'));
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[]' WHERE connection_id = 1"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_empty_tag_catalogs (connection_id, answers, answered_at) VALUES (1, {$answers}, '2026-11-30 00:00:00')"));
    }

    /** A link made before names were kept has no name to compare, so it pulls as before. */
    public function testALinkWithNoKeptNamePullsAsBefore(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->db->exec("UPDATE tag_mappings SET remote_name = ''"));
        self::assertTrue($this->db->exec("UPDATE mediamanager_tags SET name = 'decoy' WHERE connection_id = 1 AND remote_tag_id = '208'"));

        self::assertTrue($this->read()->isSuccess());

        self::assertSame([10], $this->assignedTitleIds());
    }

    /** A held link queues no push, because the titles the other tag holds say nothing about this one. */
    public function testALinkWhoseAppNameChangedQueuesNoPush(): void
    {
        $saved = $this->service->saveMapping(null, 'sonarr', 'outbound', 1, '208', 1, true);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($this->db->exec("UPDATE mediamanager_tags SET name = 'decoy' WHERE connection_id = 1 AND remote_tag_id = '208'"));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (11, 1, 'person', '', '2026-01-01 00:00:00')",
        ));

        $this->itemsRead();
        self::assertSucceeded($this->stack->sends->owe([[10, 1], [11, 1]]));

        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    /** Clearing a held link from the app would strip the other tag, so it is refused by name. */
    public function testTheRemoteClearOfAHeldLinkIsRefused(): void
    {
        $saved = $this->service->saveMapping(null, 'sonarr', 'outbound', 1, '208', 1, true);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($this->db->exec("UPDATE mediamanager_tags SET name = 'decoy' WHERE connection_id = 1 AND remote_tag_id = '208'"));

        $queued = $this->clear($saved->getValue());

        self::assertTrue($queued->isFailure());
        self::assertStringContainsString('“decoy”', $queued->getMessage());
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    /**
     * The stale-removal guard reads: only a satellite row INSIDE the mapping's
     * own scope makes a title a definitive non-match. Title 12 has a Jellyfin
     * row and nothing else, that row says nothing about Plex labels, so a Plex
     * mapping's existing assignment must survive the sync, not be purged the
     * moment the Plex connection (and its rows) are gone.
     */
    public function testAbsenceOutsideTheMappingsScopeIsNotEvidence(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'plex', 'inbound', 4, 'Anime', 1, true)->isSuccess());
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (12, 1, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 1), ''), '2026-01-01 00:00:00')",
        ));

        $sync = $this->read();
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame(0, $sync->getValue()['removed']);
        self::assertSame([12], $this->assignedTitleIds());
    }

    /**
     * Same guard, Servarr flavor (the scope predicate is a connection-type join
     * there, not a service column). Title 14 only Radarr tracks; Sonarr has no
     * row for it, so a sonarr mapping has no evidence about it either way.
     */
    public function testASonarrMappingDoesNotTreatARadarrOnlyTitleAsAScopedNonMatch(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (14, 1, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 1), ''), '2026-01-01 00:00:00')",
        ));

        $sync = $this->read();
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame([10, 14], $this->assignedTitleIds());
    }

    // Scoped post-sync reconcile

    // A metadata sync hands the sweep the titles it actually wrote a satellite row
    // against. Everything below is the difference between that and the full sweep;
    // the full sweep's own behavior is pinned by the tests above, which pass no scope.

    /** A scope of titles the sync did not touch leaves an out-of-scope match alone. */
    public function testAScopedSyncOnlyReachesTheTitlesItWasGiven(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());

        // Title 10 is the match; title 11 carries an unrelated tag. Scoping to 11 must
        // not pull 10 in, even though a full sweep would.
        $scoped = $this->read([11]);
        self::assertTrue($scoped->isSuccess(), $scoped->getMessage());
        self::assertSame(0, $scoped->getValue()['added']);
        self::assertSame([], $this->assignedTitleIds());

        $inScope = $this->read([10]);
        self::assertTrue($inScope->isSuccess(), $inScope->getMessage());
        self::assertSame(['mappings' => 1, 'added' => 1, 'removed' => 0], $inScope->getValue());
        self::assertSame([10], $this->assignedTitleIds());
    }

    /**
     * A scope that resolves to no usable id is the empty scope, not a full sweep. The
     * ids come from a sync's own counters, and an unresolved title arrives as 0. Reading
     * that as "reconcile everything" would put the whole-catalog walk back on the routine
     * path through the one input nobody inspects.
     */
    public function testAScopeOfUnusableIdsIsTheEmptyScopeNotAFullSweep(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());

        $sync = $this->read([0, -3]);
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame(['mappings' => 0, 'added' => 0, 'removed' => 0], $sync->getValue());
        self::assertSame([], $this->assignedTitleIds());
    }

    /**
     * The whole point of the scope: a sync that changed nothing costs nothing. An empty
     * list is "no title moved", which is a different statement from `null`'s "reconcile
     * everything". Conflating them is how a routine sync ends up walking the catalog.
     */
    public function testAnEmptyScopeReconcilesNothingAtAll(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());

        $sync = $this->read([]);
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame(['mappings' => 0, 'added' => 0, 'removed' => 0], $sync->getValue());
        self::assertSame([], $this->assignedTitleIds());
    }

    /** Stale removal is scoped the same way. It may not reach outside the sync's set. */
    public function testAScopedSyncRemovesStaleAssignmentsOnlyInsideItsScope(): void
    {
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33,208]' WHERE media_title_id = 11"));
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->read()->isSuccess());
        self::assertSame([10, 11], $this->assignedTitleIds());

        // Sonarr drops the tag from both; only title 10 is reported as touched.
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33]' WHERE media_title_id IN (10, 11)"));

        $sync = $this->read([10]);
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame(1, $sync->getValue()['removed']);
        // Title 11 keeps its assignment until a sync reports it, or the full sweep runs.
        self::assertSame([11], $this->assignedTitleIds());

        self::assertTrue($this->read()->isSuccess());
        self::assertSame([], $this->assignedTitleIds());
    }

    /**
     * A full-library sync hands over tens of thousands of ids. They are bound, so the
     * scope has to be chunked or the statement blows SQLite's variable ceiling, and
     * every chunk needs its own placeholder names, or chunk two rebinds chunk one.
     */
    public function testALargeScopeIsChunkedAndEveryChunkStillCarriesTheScope(): void
    {
        // Title 12 matches nothing here (it is a Jellyfin title) and is deliberately left
        // OUT of the scope: a chunk that lost its scope predicate would sweep it in, which
        // is the failure mode a "does it still add title 10" assertion cannot see.
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());

        // Well past TITLE_TAG_SELECTION_CHUNK_SIZE, with the one real match in the last
        // chunk so a dropped chunk shows up as a missing assignment.
        $scope = range(1000, 2600);
        $scope[] = 10;

        $sync = $this->read($scope);
        self::assertTrue($sync->isSuccess(), $sync->getMessage());
        self::assertSame(1, $sync->getValue()['added']);
        self::assertSame([10], $this->assignedTitleIds());
    }

    /**
     * The counters are summed ACROSS chunks. Each chunk runs its own insert and delete,
     * so a `=` where the loop needs `+=` reports only the last chunk's work, with one
     * match, or with every match inside one chunk, that reads exactly like the truth.
     * Titles 10 and 11 are placed either side of a chunk boundary on purpose.
     */
    public function testCountsAreSummedAcrossChunksRatherThanOverwritten(): void
    {
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33,208]' WHERE media_title_id = 11"));
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());

        // Chunk size is 500: title 10 leads the first chunk, title 11 the second.
        $scope = array_merge([10], range(1000, 1498), [11], range(2000, 2100));

        $added = $this->read($scope);
        self::assertTrue($added->isSuccess(), $added->getMessage());
        self::assertSame(2, $added->getValue()['added'], 'only one chunk\'s inserts were counted');
        self::assertSame([10, 11], $this->assignedTitleIds());

        // And the same for removals: Sonarr drops the tag from both.
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33]' WHERE media_title_id IN (10, 11)"));

        $removed = $this->read($scope);
        self::assertTrue($removed->isSuccess(), $removed->getMessage());
        self::assertSame(2, $removed->getValue()['removed'], 'only one chunk\'s deletes were counted');
        self::assertSame([], $this->assignedTitleIds());
    }

    public function testSaveMappingRejectsAConnectionTheProviderCannotRead(): void
    {
        // Connection 2 is Radarr; a sonarr mapping scoped to it would not fail,
        // it would just sync zero titles forever.
        $saved = $this->service->saveMapping(null, 'sonarr', 'inbound', 2, '208', 1, true);
        self::assertTrue($saved->isFailure());
        self::assertStringContainsString('radarr connection', $saved->getMessage());

        self::assertTrue(
            $this->service->saveMapping(null, 'sonarr', 'inbound', 999, '208', 1, true)->isFailure(),
            'a connection id that does not exist must be rejected',
        );
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM tag_mappings'));
    }

    /**
     * A push only reaches (mapping, title) pairs the mapping's own instance
     * tracks: a title Sonarr does not know cannot receive a tag pushed to Sonarr.
     * Titles 10 (Sonarr) and 14 (Radarr) both carry the local tag and both carry
     * remote id 208, so the sonarr mapping queues only title 10 and the radarr one
     * only title 14, never each other's.
     */
    public function testAPushIsScopedToTheMappingsOwnInstance(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'outbound', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->service->saveMapping(null, 'radarr', 'outbound', 2, '208', 1, true)->isSuccess());
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (10, 1, 'person', '', '2026-01-01 00:00:00'),
                    (14, 1, 'person', '', '2026-01-01 00:00:00')",
        ));
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33]' WHERE media_title_id IN (10, 14)"));

        $this->itemsRead();
        $queued = $this->stack->sends->owe([[10, 1], [14, 1]]);
        self::assertTrue($queued->isSuccess(), $queued->getMessage());

        self::assertSame([1 => [10], 2 => [14]], $this->queuedAdds());
    }

    /** Deleting a link that still owes a send succeeds and forgets what the link confirmed and owes. */
    public function testDeletingAMappingForgetsItsOwnSends(): void
    {
        $saved = $this->service->saveMapping(null, 'sonarr', 'outbound', 1, '208', 1, true);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $mappingId = $saved->getValue();
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at)
             VALUES ({$mappingId}, 10, 0, 'add', 'waiting', '2026-01-01 00:00:00')",
        ));

        $deleted = $this->service->deleteMapping($mappingId);

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_mappings WHERE id = ' . $mappingId));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    /**
     * The remote clear queues one removal per title the remote actually holds the tag
     * on, not one per title the mapping reaches.
     *
     * A provider-wide Servarr mapping reaches every Servarr title, 66,000 of them on
     * the measured library. Queueing a removal for each would send the first batch and
     * throw the rest away when the mapping went.
     */
    public function testTheRemoteClearOnlyQueuesTitlesThatCarryTheRemoteTag(): void
    {
        $saved = $this->service->saveMapping(null, 'sonarr', 'outbound', 1, '208', 1, true);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $mappingId = $saved->getValue();

        $queued = $this->clear($mappingId);

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        // Title 10 carries Sonarr tag 208; title 11 carries an unrelated one.
        self::assertSame(1, $queued->getValue());
        self::assertSame(
            [10],
            $this->queuedRemovals(),
        );
    }

    /**
     * The titles a remote clear queued, in id order.
     *
     * @return list<int>
     */
    private function queuedRemovals(): array
    {
        $rows = $this->db->query(
            "SELECT media_title_id FROM tag_mapping_titles WHERE send_state IS NOT NULL AND send_operation = 'remove' ORDER BY media_title_id",
        );
        self::assertNotFalse($rows);

        $out = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $out[] = Cast::toInt($row['media_title_id'] ?? null);
        }

        return $out;
    }

    /**
     * The rows an outbound push is queued for, as mapping id to title ids.
     *
     * @return array<int, list<int>>
     */
    private function queuedAdds(): array
    {
        $rows = $this->db->query(
            "SELECT mapping_id, media_title_id FROM tag_mapping_titles
              WHERE send_state IS NOT NULL AND send_operation = 'add' ORDER BY mapping_id, media_title_id",
        );
        self::assertNotFalse($rows);

        $out = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $out[Cast::toInt($row['mapping_id'] ?? null)][] = Cast::toInt($row['media_title_id'] ?? null);
        }

        return $out;
    }

    public function testTheEditorIsOfferedOneProviderPerInstanceKind(): void
    {
        self::assertSame(
            ['radarr', 'sonarr', 'lidarr', 'plex'],
            $this->service->providers(),
        );
        self::assertSame(['sonarr'], $this->service->connectionTypesFor('sonarr'));
    }

    public function testASecondMappingForTheSameRemoteTagOnOneConnectionIsRefusedByName(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());

        $second = $this->service->saveMapping(null, 'sonarr', 'outbound', 1, '208', 1, true);

        self::assertTrue($second->isFailure());
        self::assertStringContainsString('already has a mapping on that connection', $second->getMessage());
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM tag_mappings'));
    }

    /** A Servarr tag typed by name is stored by its catalog id, so its id cannot take a second mapping. */
    public function testATagTypedByNameIsStoredByItsIdAndHoldsOneMapping(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, 'DONT-Encode', 1, true)->isSuccess());

        $second = $this->service->saveMapping(null, 'sonarr', 'outbound', 1, '208', 1, true);

        self::assertTrue($second->isFailure());
        self::assertStringContainsString('already has a mapping on that connection', $second->getMessage());
        self::assertSame(['208'], $this->column('SELECT remote_key FROM tag_mappings'));
        self::assertSame(['dont-encode'], $this->column('SELECT remote_name FROM tag_mappings'));
    }

    /** A Plex label given by its numeric id is stored by its name, the key Plex matches on. */
    public function testALabelGivenByItsIdIsStoredByItsName(): void
    {
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name)
             VALUES (4, 'plex', '26271', 'Netflix Originals')",
        ));

        self::assertTrue($this->service->saveMapping(null, 'plex', 'inbound', 4, '26271', 1, true)->isSuccess());
        $second = $this->service->saveMapping(null, 'plex', 'inbound', 4, 'netflix originals', 1, true);

        self::assertTrue($second->isFailure());
        self::assertSame(['Netflix Originals'], $this->column('SELECT remote_key FROM tag_mappings'));
    }

    public function testAKeyTheCatalogHasNotIndexedIsStoredAsGiven(): void
    {
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, 'not-yet-synced', 1, true)->isSuccess());

        self::assertSame(['not-yet-synced'], $this->column('SELECT remote_key FROM tag_mappings'));
    }

    public function testAMappingMustNameItsConnection(): void
    {
        $saved = $this->service->saveMapping(null, 'sonarr', 'inbound', 0, '208', 1, true);

        self::assertTrue($saved->isFailure());
        self::assertSame('Choose the connection this tag belongs to.', $saved->getMessage());
    }

    /**
     * Tag id 208 exists on two Sonarr instances and names a different tag on each. Each
     * mapping pulls and clears only its own instance's titles, and the save stores each
     * instance's own name for the tag.
     */
    public function testTwoSonarrInstancesWithCollidingTagIdsEachReachOnlyTheirOwnTitles(): void
    {
        $this->addConnection(9, 'sonarr');
        $now = '2026-01-01 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, tags_json, created_at, updated_at, service, remote_id)
             VALUES (12, 9, '[208]', '{$now}', '{$now}', 'sonarr', '912')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (remote_tag_id, service, name, connection_id) VALUES ('208', 'sonarr', 'kids-tv', 9)",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (2, 'kids-tv', 'Kids TV', 'kids tv', '', '{$now}', '{$now}')",
        ));

        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'bidirectional', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'bidirectional', 9, '208', 2, true)->isSuccess());
        self::assertTrue($this->read()->isSuccess());

        self::assertSame(
            ['10:1', '12:2'],
            $this->column("SELECT media_title_id || ':' || tag_id FROM media_title_tags ORDER BY media_title_id"),
        );
        self::assertSame(
            ['1:dont-encode', '9:kids-tv'],
            $this->column("SELECT connection_id || ':' || remote_name FROM tag_mappings ORDER BY connection_id"),
        );

        $firstInstance = $this->scalar('SELECT id FROM tag_mappings WHERE connection_id = 1');
        self::assertTrue($this->clear($firstInstance)->isSuccess());
        self::assertSame(['10'], $this->column('SELECT media_title_id FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    /** A pull scoped to one instance leaves the other instance's links as they were. */
    public function testAPullScopedToAConnectionReachesOnlyItsLinks(): void
    {
        $this->addConnection(9, 'sonarr');
        $now = '2026-01-01 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, tags_json, created_at, updated_at, service, remote_id)
             VALUES (12, 9, '[208]', '{$now}', '{$now}', 'sonarr', '912')",
        ));
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 9, '208', 1, true)->isSuccess());

        $scoped = $this->read(null, null, [9]);

        self::assertTrue($scoped->isSuccess(), $scoped->getMessage());
        self::assertSame(['mappings' => 1, 'added' => 1, 'removed' => 0], $scoped->getValue());
        self::assertSame(['12'], $this->column('SELECT media_title_id FROM media_title_tags'));
    }

    /**
     * Every link on a connection is matched in one pass over its rows. Each title gets
     * exactly its own links' tags, and a title that lost one loses that one alone.
     */
    public function testManyLinksOnOneConnectionArePulledTogether(): void
    {
        $now = '2026-01-01 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (2, 'kids', 'Kids', 'kids', '', '{$now}', '{$now}'), (3, 'hd', 'HD', 'hd', '', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[208,209]' WHERE media_title_id = 10 AND connection_id = 1"));
        // Each link's tag is in the catalog, because a number a catalog lacks holds its link.
        self::assertTrue($this->db->exec("INSERT OR IGNORE INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '209', 'kids'), (1, 'sonarr', '210', 'hd')"));
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '208', 1, true)->isSuccess());
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '209', 2, true)->isSuccess());
        self::assertTrue($this->service->saveMapping(null, 'sonarr', 'inbound', 1, '210', 3, true)->isSuccess());

        $first = $this->read();
        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertSame(['mappings' => 3, 'added' => 2, 'removed' => 0], $first->getValue());

        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[209]' WHERE media_title_id = 10 AND connection_id = 1"));
        $second = $this->read();
        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame(['mappings' => 3, 'added' => 0, 'removed' => 1], $second->getValue());
        self::assertSame(['10:2'], $this->column("SELECT media_title_id || ':' || tag_id FROM media_title_tags WHERE source_kind = 'connection'"));
    }

    // Same name in two applications

    // The sweep is scoped to what the import created

    // The mapping editor's create shortcut is atomic

    /** @return list<int> */
    private function assignedTitleIds(): array
    {
        $ids = [];
        $result = $this->db->query(
            "SELECT media_title_id FROM media_title_tags WHERE source_kind = 'connection' ORDER BY media_title_id",
        );
        self::assertNotFalse($result);
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $ids[] = Cast::toInt($row['media_title_id'] ?? null);
        }

        return $ids;
    }

    private function scalar(string $sql): int
    {
        return Cast::toInt($this->db->querySingle($sql));
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $out = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $out[] = Cast::toString($row[0] ?? null);
        }
        $result->finalize();

        return $out;
    }

    private function addConnection(int $id, string $type): void
    {
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, created_at, updated_at)
             VALUES (%d, '%s-%d', '%s %d', '%s', 1, NULL, '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
            $id,
            $type,
            $id,
            ucfirst($type),
            $id,
            $type,
        )));
    }

    private function seed(): void
    {
        $now = '2026-01-01 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (1, 'dont-encode', 'dont-encode', 'dont-encode', '', '{$now}', '{$now}')",
        ));

        foreach ([[1, 'sonarr'], [2, 'radarr'], [5, 'lidarr'], [4, 'plex'], [7, 'jellyfin'], [8, 'emby'],
            [3, 'tdarr']] as [$id, $type]) {
            self::assertTrue($this->db->exec(sprintf(
                "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, created_at, updated_at)
                 VALUES (%d, '%s-%d', '%s', '%s', 1, NULL, '%s', '%s')",
                $id,
                $type,
                $id,
                ucfirst($type),
                $type,
                $now,
                $now,
            )));
        }

        foreach ([10, 11, 12, 13] as $titleId) {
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

        // Title 10 carries Sonarr tag 208; title 11 carries an unrelated one.
        // Title 14 is a Radarr title carrying the *same number* under a totally
        // different name. The collision the per-instance provider exists for.
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
             VALUES (14, 'Title 14', 'title 14', '/media/title-14', 'movie', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, tags_json, created_at, updated_at, service, remote_id)
             VALUES (10, 1, '[33,208]', '{$now}', '{$now}', (SELECT type FROM connections WHERE id = 1), '110'),
                    (11, 1, '[33]', '{$now}', '{$now}', (SELECT type FROM connections WHERE id = 1), '111'),
                    (14, 2, '[208]', '{$now}', '{$now}', (SELECT type FROM connections WHERE id = 2), '214')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (remote_tag_id, service, name, connection_id)
             VALUES (208, 'sonarr', 'dont-encode', (SELECT id FROM connections WHERE type = 'sonarr' ORDER BY id LIMIT 1)), (33, 'sonarr', 'other', (SELECT id FROM connections WHERE type = 'sonarr' ORDER BY id LIMIT 1)),
                    (208, 'radarr', 'kids', (SELECT id FROM connections WHERE type = 'radarr' ORDER BY id LIMIT 1))",
        ));

        // The same label text on two different media servers.
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, labels_json,
                                             created_at, updated_at)
             VALUES (12, 7, 'jellyfin', 'jf-12', '[\"Anime\"]', '{$now}', '{$now}'),
                    (13, 8, 'emby', 'em-13', '[\"Anime\"]', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name)
             VALUES (7, 'jellyfin', '4001', 'Anime')",
        ));
    }

    /**
     * A fresh read of every connection with links, or of the titles named, as a sync makes it.
     *
     * @param list<int>|null $titleIds
     * @param list<int>|null $mappingIds
     * @param list<int>|null $connectionIds
     * @return \App\Core\Models\Result<array{mappings: int, added: int, removed: int}>
     */
    private function read(?array $titleIds = null, ?array $mappingIds = null, ?array $connectionIds = null): \App\Core\Models\Result
    {
        return $this->stack->reads->readTags($titleIds, $mappingIds, $connectionIds, true);
    }

    /**
     * Unlink and Clear's removals of one link, which the test's empty registry of connections
     * leaves waiting.
     *
     * @return \App\Core\Models\Result<int>
     */
    private function clear(int $mappingId): \App\Core\Models\Result
    {
        return $this->stack->remoteClear->clear([$mappingId]);
    }

    /** Marks every item of every connection read since the update, so the comparison sends to it. */
    private function itemsRead(): void
    {
        self::assertTrue($this->db->exec("INSERT OR IGNORE INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at)
            SELECT connection_id, media_title_id, remote_id, '2026-01-01' FROM mediamanager_titles WHERE remote_id IS NOT NULL"));
    }
}
