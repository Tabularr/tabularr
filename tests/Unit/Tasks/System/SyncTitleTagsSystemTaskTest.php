<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagSnapshot;
use App\Library\TitleTags\Remote\TitleTagRemoteRefresher;
use App\Library\TitleTags\TitleTagInboundSync;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleMatcher;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\Repositories\MediaServerTagRepository;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Web\PresetPreview\ShippedExtensionGroups;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Connections\ConnectionReaches;
use Tests\Support\RecordingRemoteTagGateway;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\SystemTaskLines;
use Tests\Support\TagSyncFixture;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\TitleTagStackFactory;

/**
 * The whole cycle in one order: rules, drain, read and sync each connection, pull, compare,
 * drain.
 *
 * The order carries the design. The pull runs before the comparison because a tag the
 * remote gained is a pull, and a comparison that saw it first would delete it there.
 * The read runs before both because each compares against the copy it writes. A run scoped
 * to one connection reads, pulls and compares that connection alone, and a second Sonarr
 * whose tag ids match the first's fails a run that reaches the wrong instance.
 */
final class SyncTitleTagsSystemTaskTest extends TestCase
{
    /** @var list<string> The types of the usable connections, which decide whether the run asks any app. */
    private array $usableTypes = ['sonarr'];

    private const string NOW = '2026-01-01 00:00:00';

    private const int EXTRA_TITLES = 12;

    private SqliteConnection $db;

    private RecordingRemoteTagGateway $gateway;

    private TagSyncFixture $sync;

    private SyncTitleTagsSystemTask $task;
    private \Tests\Support\Clock\SettableMonotonicClock $clock;
    private \App\Tasks\Execution\TaskDeadline $deadline;

    /** @var list<string> */
    private array $calls = [];

    /** @var Result<never>|null */
    private ?Result $inboundFailure = null;

    /** @var list<array<array-key, mixed>|null> the connection scope of each pull */
    private array $pulledConnections = [];

    /** The assignments the stubbed pull reports as added. */
    private int $pulledAssignments = 0;

    /** @var list<array{string, array<string, mixed>}> topic and payload of each publish */
    private array $published = [];

    /** @return iterable<string, array{int}> */
    public static function stopPoints(): iterable
    {
        yield 'after rules' => [5];
        yield 'after queued pushes' => [20];
        yield 'after remote reads' => [40];
        yield 'after inbound mappings' => [60];
        yield 'after outbound comparison' => [75];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stopPoints')]
    public function testStopsBeforeTheNextTagStage(int $boundary): void
    {
        $this->deadline->beginSystemRun(5);
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent) use ($boundary): void {
            if ($percent === $boundary) {
                $this->clock->advance(6);
            }
        });
        $result = $this->task->execute(new TaskExecutionContext(1, TaskKeys::of(SyncTitleTagsSystemTask::class), [], [], null), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isFailure());
        self::assertSame('Stopped after 5 seconds, the time limit per run.', $result->getMessage());
        if ($boundary < 60) {
            self::assertNotContains('readTags', $this->calls);
        } else {
            self::assertContains('readTags', $this->calls);
        }
    }

    /** @var array<string, ConnectionOutage> the connections the connection monitor holds unavailable, by id */
    private array $outages = [];

    protected function setUp(): void
    {
        $this->clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $this->deadline = new \App\Tasks\Execution\TaskDeadline($this->clock);
        $this->db = new SqliteConnection(':memory:');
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

        $this->seed();

        // The snapshot reports the tag on the title step 2 pushed it to, so the refresh
        // records what just happened rather than undoing it.
        $this->gateway = new RecordingRemoteTagGateway(new RemoteTagSnapshot(
            [new RemoteTagIdentity('208', 'anime')],
            ['208' => ['102']],
            true,
        ));
        $this->gateway->calls = &$this->calls;
        // Sonarr answers each write with the series' tags after it, which confirms the send.
        $this->gateway->holdsByItem = ['101' => [], '102' => ['208']];

        $transaction = new MediaWriteTransaction($mainDatabase, $logger, $factory);
        $stack = new TitleTagStackFactory($mainDatabase, $logger, $factory, $transaction, $this->gateway, StubConnectionRegistry::of([
            StubConnectionRegistry::connection('sonarr'),
            new Connection(id: 'sonarr-4k', name: 'Sonarr 4K', type: 'sonarr', enabled: true, address: 'localhost', port: 1, ssl: false, baseUrl: '', apiKey: 'test', webUrl: ''),
        ]));
        $registry = $stack->registry;
        $connections = $stack->resolver;
        $mirror = $stack->mirror;
        $resultHandler = new ResultHandler($logger);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(
            static fn(string $ns, string $key, callable $loader): mixed => $loader(),
        );
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $this->sync = TagSyncFixture::create($mainDatabase, $logger, $factory, $transaction, $config);

        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishEvent')->willReturnCallback(
            function (string $topic, MercureEvent $event): Result {
                $this->published[] = [$topic, $event->toArray()];

                return Result::success('Published.');
            },
        );

        $inboundSync = self::createStub(TitleTagInboundSync::class);
        $inboundSync->method('readTags')->willReturnCallback(
            function (?array $titleIds = null, ?array $mappingIds = null, ?array $connectionIds = null, bool $fresh = false): Result {
                $this->calls[] = 'readTags';
                $this->pulledConnections[] = $connectionIds;

                return $this->inboundFailure ?? Result::successWithArray(['mappings' => 0, 'added' => $this->pulledAssignments, 'removed' => 0], 'Pulled.');
            },
        );

        // Only a rule's run reaches the matcher, and the one test with a queued rule needs it to fail.
        $matcher = self::createStub(TitleTagRuleMatcher::class);
        $matcher->method('match')->willReturn(Result::invalidArgumentFailure('Choose any-file, every-file, or no-file matching.'));
        $reach = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), $this->outages);
        $this->task = new SyncTitleTagsSystemTask(
            new TitleTagRuleService(
                new TitleTagRuleRepository($mainDatabase, $logger, $factory, resultHandler: new \App\Core\Utils\ResultHandler($logger), ),
                new TitleTagRepository($mainDatabase, $logger, $factory),
                $matcher,
                $transaction,
                $stack->changes,
                new ShippedExtensionGroups(),
            ),
            $inboundSync,
            $stack->sender,
            $this->sync->runner(new TitleTagRemoteRefresher(
                $mainDatabase,
                $logger,
                $factory,
                $registry,
                $connections,
                $mirror,
                new MediaManagerSatelliteRepository(
                    $mainDatabase,
                    $logger,
                    $factory,
                    $cache,
                    new MediaIdentityRepository($mainDatabase, $logger, $factory),
                    resultHandler: new \App\Core\Utils\ResultHandler($logger),
                ),
                new MediaServerTagRepository($mainDatabase, $factory, $logger),
                $transaction,
                new \Tests\Support\StubMediaServerPause(),
                $stack->reads,
            ), $reach),
            $stack->sends,
            $stack->status,
            $mercurePublisher,
            $resultHandler,
            deadline: $this->deadline,
            reach: $reach,
            providerAvailability: \Tests\Support\StubConnectionRegistry::ofCallback(fn(): array => array_map(
                static fn(string $type): \App\Connections\Registry\Connection => \Tests\Support\StubConnectionRegistry::connection($type),
                $this->usableTypes,
            ))->providers(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheRunDrainsRefreshesPullsComparesAndDrainsAgainInThatOrder(): void
    {
        // One row already queued for title 11, so step 2 has something to send before
        // the refresh reads. Title 10 carries the tag locally and the remote does not,
        // so step 5's comparison queues the add the last drain sends.
        $this->queue(11, 'add');

        $executed = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        // The first drain sends title 11's old add, and Sonarr's answer is a read that finds the
        // tag on where it is off here, so the same drain sends the removal. The refresh's snapshot
        // still lists title 11, which a push-only link answers by sending the removal again, and the
        // last drain sends it with title 10's add, removals first.
        self::assertSame(
            ['apply', 'apply', 'readSnapshot', 'readTags', 'apply', 'apply'],
            $this->calls,
        );
        self::assertSame(
            [['add', [11]], ['remove', [11]], ['remove', [11]], ['add', [10]]],
            array_map(static fn(array $applied): array => [$applied['operation'], $applied['title_ids']], $this->gateway->applied),
        );
        self::assertSame([], $this->owedPushRows());
        // An unscoped run pulls every connection's links.
        self::assertSame([null], $this->pulledConnections);
    }

    public function testTheComparisonRunsAfterThePullSoAPulledTagIsNotDeletedRemotely(): void
    {
        // The pull's own assignment is what stops the comparison reading "the remote has
        // it and nothing here asks for it". Recorded in the lab: the first run against a
        // tag added in Sonarr by hand deleted it from Sonarr instead of importing it.
        $pullIndex = array_search('readTags', $this->callsAfterRun(), true);
        $applyIndexes = array_keys($this->callsAfterRun(), 'apply', true);

        self::assertIsInt($pullIndex);
        self::assertNotSame([], $applyIndexes);
        self::assertGreaterThan($pullIndex, $applyIndexes[count($applyIndexes) - 1]);
    }

    public function testADryRunReadsTheApplicationsAndWritesNothing(): void
    {
        $this->queue(11, 'add');

        $executed = $this->task->execute($this->context(dryRun: true), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        // The refresh still runs: the satellite column is the app's cache of the remote,
        // and a preview compared against a stale copy reports the wrong difference.
        self::assertSame(['readSnapshot'], $this->calls);
        self::assertSame([], $this->gateway->applied);
        // The queued row is untouched and the comparison wrote none of its own. The connection is
        // off, so its run is the read alone, and the dry run records that read and nothing else.
        self::assertSame([[11, 'add']], $this->owedPushRows());
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM tag_sync_connections WHERE sync_kind = 'off' AND last_run_at IS NOT NULL"));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM tag_sync_connections WHERE sync_kind <> 'off'"));
    }

    public function testARunThatSentTagChangesRefreshesTheCatalog(): void
    {
        $executed = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertSame(
            [[MercureTopics::titleTags(), TitleTagsChangedEvent::forCatalog()->toArray()]],
            $this->published,
        );
    }

    /** The run sends queued tag changes twice, before and after the comparison, and its summary counts both in one sentence. */
    public function testTheSummaryCountsTheSentTagChangesInOneSentence(): void
    {
        $this->remoteMatchesTheLocalTags();

        $executed = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertSame(1, substr_count($executed->getMessage(), 'waiting after a failure'), $executed->getMessage());
    }

    /**
     * The summary counts the sends that wait after a failure once both drains are done, whichever
     * drain they failed in, as the sends of each link report them.
     */
    public function testTheSummaryCountsASendThatFailedInTheFirstDrain(): void
    {
        $this->gateway->failApplyOnConnectionIds = [1];

        $executed = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        $failed = (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IN ('waiting', 'sent') AND COALESCE(last_error, '') <> ''");
        self::assertGreaterThan(0, $failed);
        self::assertStringContainsString(sprintf('%d waiting after a failure', $failed), $executed->getMessage());
    }

    public function testARunThatChangedNothingLeavesTheOpenTablesAlone(): void
    {
        $this->remoteMatchesTheLocalTags();

        $executed = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertSame([[], []], [$this->gateway->applied, $this->published]);
    }

    public function testAPulledAssignmentRefreshesTheCatalog(): void
    {
        $this->remoteMatchesTheLocalTags();
        $this->pulledAssignments = 1;

        self::assertTrue($this->task->execute($this->context(), $this->reporter())->isSuccess());

        self::assertSame([MercureTopics::titleTags()], array_column($this->published, 0));
    }

    public function testADryRunNeverRefreshesTheCatalog(): void
    {
        $this->queue(11, 'add');
        $this->pulledAssignments = 1;

        self::assertTrue($this->task->execute($this->context(dryRun: true), $this->reporter())->isSuccess());

        self::assertSame([], $this->published);
    }

    public function testADryRunSaysWhatItCovers(): void
    {
        $executed = $this->task->execute($this->context(dryRun: true), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertStringStartsWith('Dry run.', $executed->getMessage());
        self::assertStringContainsString('The preview covers the sync plans', $executed->getMessage());
    }

    public function testRefreshRemoteOffSkipsTheRemoteReadEntirely(): void
    {
        $executed = $this->task->execute($this->context(refreshRemote: false), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertNotContains('readSnapshot', $this->calls);
    }

    public function testARunLeavesNothingQueuedWhenEveryPushLands(): void
    {
        // The batching itself is proved on the drainer, where the batch size is a
        // parameter. What the task owes is that a run ends with no owed push.
        // From 200, so no title's item id is one the seed gave titles 10 and 11.
        for ($titleId = 200; $titleId < 200 + self::EXTRA_TITLES; $titleId++) {
            $this->seedTitle($titleId);
            $this->queue($titleId, 'add');
        }

        self::assertTrue($this->task->execute($this->context(), $this->reporter())->isSuccess());

        self::assertSame([], $this->owedPushRows());
    }

    public function testAnAutomaticConnectionImportsItsNewTagAndRecordsTheRun(): void
    {
        self::assertTrue($this->sync->settings->save(1, ['mode' => 'automatic'])->isSuccess());
        $this->gateway->snapshotsByConnection[1] = new RemoteTagSnapshot(
            [new RemoteTagIdentity('208', 'anime'), new RemoteTagIdentity('209', 'kids')],
            ['208' => ['102'], '209' => ['101']],
            true,
        );
        $this->gateway->holdsByItem = ['101' => ['209'], '102' => ['208']];

        $executed = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertStringContainsString('Sonarr: 1 created, 1 assignment pulled.', $executed->getMessage());
        self::assertSame(
            [[1, '209', 'kids', 'inbound', 'kids']],
            $this->rows("SELECT m.connection_id, m.remote_key, m.remote_name, m.direction, t.label
                           FROM tag_mappings m JOIN tags t ON t.id = m.tag_id WHERE m.remote_key = '209'"),
        );
        self::assertSame(
            [[10, 'kids']],
            $this->rows("SELECT mtt.media_title_id, t.label FROM media_title_tags mtt JOIN tags t ON t.id = mtt.tag_id
                          WHERE mtt.source_kind = 'connection'"),
        );
        $settings = $this->sync->settings->settingsFor(1);
        self::assertTrue($settings->isSuccess(), $settings->getMessage());
        self::assertNotNull($settings->getValue()->lastRunAt);
        self::assertNull($settings->getValue()->lastError);
        $summary = $executed->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $summary);
        self::assertSame('completed', $summary->terminalStatus());
        self::assertStringContainsString('Sonarr: 1 created', $summary->terminalMessage());
    }

    public function testADryRunPlansAnAutomaticConnectionWithoutLinkingAnything(): void
    {
        self::assertTrue($this->sync->settings->save(1, ['mode' => 'automatic'])->isSuccess());
        $this->gateway->snapshotsByConnection[1] = new RemoteTagSnapshot(
            [new RemoteTagIdentity('208', 'anime'), new RemoteTagIdentity('209', 'kids')],
            ['208' => ['102'], '209' => ['101']],
            true,
        );
        $this->gateway->holdsByItem = ['101' => ['209'], '102' => ['208']];

        $executed = $this->task->execute($this->context(dryRun: true), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertStringContainsString('Sonarr: 1 created.', $executed->getMessage());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM tag_mappings'));
        self::assertNull($this->db->querySingle('SELECT last_run_at FROM tag_sync_connections WHERE connection_id = 1'));
    }

    public function testAConnectionThatCannotBeReadRecordsWhyAndTheRunGoesOn(): void
    {
        $this->gateway->failSnapshot = true;

        $executed = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertStringContainsString('Sonarr stopped: The remote could not be read.', $executed->getMessage());
        self::assertSame(
            [['The remote could not be read.']],
            $this->rows('SELECT last_error FROM tag_sync_connections WHERE connection_id = 1'),
        );
        $summary = $executed->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $summary);
        self::assertSame('completed_with_errors', $summary->terminalStatus());
        self::assertStringContainsString('Sonarr stopped: The remote could not be read.', $summary->terminalMessage());
        // The pull still runs over the last copy, which a failed read left as it was.
        self::assertContains('readTags', $this->calls);
    }

    /**
     * Two connections that do not answer are named together first, with why, rather than one
     * "stopped" paragraph each that the Tasks row cuts before the second.
     */
    public function testConnectionsThatDoNotAnswerAreNamedTogetherFirst(): void
    {
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'sonarr-4k', 'Sonarr 4K', 'sonarr')");
        $this->gateway->failSnapshotOnConnectionIds = [1, 2];
        $this->gateway->snapshotFailure = ConnectionFailure::Refused;

        $result = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            [
                'completed_with_errors',
                'Sonarr and Sonarr 4K did not answer, so their tags were not synced. Nothing is accepting connections at localhost:1. 1 tag change sent.',
            ],
            [$outcome->terminalStatus(), $outcome->terminalMessage()],
        );
        self::assertSame(
            [['Sonarr did not answer at localhost:1; nothing is accepting connections there.']],
            $this->rows('SELECT last_error FROM tag_sync_connections WHERE connection_id = 1'),
        );
    }

    /** A connection the connection monitor holds unavailable is not read, and the message says since when and why. */
    public function testAConnectionTheMonitorHoldsUnavailableIsNotRead(): void
    {
        $this->outages = ['sonarr' => new ConnectionOutage('2026-12-09 15:14:00', 'Sonarr did not answer at localhost:1; nothing is accepting connections there.')];
        $this->setUp();

        $result = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame([], $this->gateway->reads);
        self::assertStringStartsWith(
            UnbrokenTimes::in('Sonarr was left out, so its tags were not synced, because it has been unavailable since 2026-12-09 15:14:00. ')
            . 'Sonarr did not answer at localhost:1; nothing is accepting connections there.',
            $outcome->terminalMessage(),
        );
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
    }

    public function testARunScopedToOneConnectionReadsPullsAndComparesThatConnectionAlone(): void
    {
        // A second Sonarr whose tag 208 is another tag, linked to the same local tag. Title 10
        // owes connection 1 an add, which a run scoped to connection 2 must not send.
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (2, 'sonarr-4k', 'Sonarr 4K', 'sonarr', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
             VALUES (2, 'inbound', 2, '208', 'uhd', 1, 1, '{$now}', '{$now}')",
        ));
        $this->gateway->snapshotsByConnection[2] = new RemoteTagSnapshot([new RemoteTagIdentity('208', 'uhd')], ['208' => []], true);

        $executed = $this->task->execute($this->context(connectionIds: ['2']), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertSame([2], $this->gateway->reads);
        self::assertSame([[2]], $this->pulledConnections);
        self::assertSame([], $this->gateway->applied);
        self::assertSame([], $this->owedPushRows());
        self::assertSame([['2:208 uhd']], $this->rows("SELECT connection_id || ':' || remote_tag_id || ' ' || name FROM mediamanager_tags"));
        self::assertSame([[2]], $this->rows('SELECT connection_id FROM tag_sync_connections WHERE last_run_at IS NOT NULL'));
    }

    /**
     * With only TMDB and TheTVDB, the run applies the Auto Tagging rules and asks no app: the
     * steps that would are skipped with what they need, and the run's closing line speaks of the
     * rules alone, because it is on the Task Dashboard every day of an install that has no app.
     */
    public function testWithNoMediaManagerOrServerTheRunAppliesTheRulesAlone(): void
    {
        $this->usableTypes = ['tmdb', 'tvdb'];

        $executed = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertSame([], $this->gateway->reads);
        self::assertStringNotContainsString('tag mapping', $executed->getMessage());
        $summary = $executed->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $summary);
        self::assertSame(NameMark::fromStars('No *Auto Tagging* rule changed a title.'), $summary->terminalMessage());
    }

    /** A disabled connection still leaves the global queued push visible in the result. */
    public function testARunScopedToADisabledConnectionSaysWhyNothingSynced(): void
    {
        self::assertTrue($this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 1'));

        $executed = $this->task->execute($this->context(connectionIds: ['1']), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertSame([], $this->gateway->reads);
        $summary = $executed->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $summary);
        self::assertSame('No tags were synced, because the chosen connection is turned off or deleted.', $summary->terminalMessage());
    }

    public function testARunThatSyncedAConnectionNamesItInTheClosingSentence(): void
    {
        $executed = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        $summary = $executed->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $summary);
        self::assertStringStartsWith('Sonarr: read.', $summary->terminalMessage());
        self::assertStringContainsString('2 tag changes sent.', $summary->terminalMessage());
    }

    public function testTheMonitorReceivesTheCompletedSyncStages(): void
    {
        /** @var (callable(): StageSnapshot)|null $provider */
        $provider = null;
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')->willReturnCallback(
            static function (callable $snapshot) use (&$provider): void {
                $provider = $snapshot;
            },
        );

        $executed = $this->task->execute($this->context(), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertNotNull($provider);
        $snapshot = $provider();
        self::assertInstanceOf(StageSnapshot::class, $snapshot);
        self::assertCount(6, $snapshot->stages);
        self::assertSame(
            array_fill(0, 6, StageState::Done),
            array_map(static fn(Stage $stage): StageState => $stage->state, $snapshot->stages),
        );
        self::assertSame('Sonarr', $snapshot->stages[2]->note);
    }

    /**
     * A send step whose sends failed ends with errors and counts the sends that held, because a
     * check mark says every part of the work was done. Every send is refused here: the first drain
     * sends title 11's queued change, and the second title 10's, which the comparison owed, and
     * each refusal waits for its retry.
     */
    public function testASendStepWhoseSendsFailedEndsWithErrors(): void
    {
        $this->queue(11, 'add');
        $this->gateway->refuseTitleIds = [10, 11];

        $stages = $this->stagesAfter($this->context(refreshRemote: false));

        self::assertSame(StageState::Partial, $stages[1]->state);
        self::assertSame([0, 1], [$stages[1]->done, $stages[1]->total]);
        self::assertSame(StageState::Partial, $stages[5]->state);
        self::assertSame([0, 1], [$stages[5]->done, $stages[5]->total]);
    }

    /** The send steps of a run whose sends all held keep their check marks and show no count. */
    public function testSendStepsWhoseSendsHeldEndDone(): void
    {
        $stages = $this->stagesAfter($this->context(refreshRemote: false));

        self::assertSame([StageState::Done, StageState::Done], [$stages[1]->state, $stages[5]->state]);
        self::assertSame([null, null], [$stages[1]->total, $stages[5]->total]);
    }

    /**
     * A held link's pushes wait for a person rather than fail, so the run ends without errors and
     * the send step keeps its check mark.
     */
    public function testAHeldLinksWaitingPushesLeaveTheSendStepDone(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '300', 'other')"));
        $this->queue(11, 'add');

        $stages = $this->stagesAfter($this->context(refreshRemote: false));

        self::assertSame(StageState::Done, $stages[5]->state);
    }

    /** Read connected tags ends with errors when a connection's sync stopped, and counts the connections it read. */
    public function testTheReadStepEndsWithErrorsWhenAConnectionStopped(): void
    {
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'sonarr-4k', 'Sonarr 4K', 'sonarr')");
        $this->db->exec("INSERT INTO tag_mappings (direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
            VALUES ('inbound', 2, '208', 'anime', 1, '2026-01-01', '2026-01-01')");
        $this->gateway->failSnapshotOnConnectionIds = [2];

        $stages = $this->stagesAfter($this->context());

        self::assertSame(StageState::Partial, $stages[2]->state);
        self::assertSame([1, 2], [$stages[2]->done, $stages[2]->total]);
        self::assertSame('Sonarr, Sonarr 4K', $stages[2]->note);
    }

    /**
     * Record connected tags ends with errors when the first read of a media server since the update
     * failed and waits for the next run, because a check mark says every connection's tags were
     * recorded. Plex is linked here, but no Plex connection can be reached, so its read waits.
     */
    public function testTheRecordStepEndsWithErrorsWhenAServersFirstReadWaits(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex', 'Plex', 'plex')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
            VALUES ('bidirectional', 2, 'Kids', 'Kids', 1, '2026-01-01', '2026-01-01')"));
        self::assertTrue($this->db->exec('INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at) VALUES (2, 10, \'rk-10\', NULL)'));

        $stages = $this->stagesAfter($this->context(refreshRemote: false));

        self::assertSame('inbound', $stages[3]->key);
        self::assertSame(StageState::Partial, $stages[3]->state);
    }

    /** Record connected tags keeps its check mark when every server's first read since the update was read. */
    public function testTheRecordStepIsDoneWhenNothingWaits(): void
    {
        $stages = $this->stagesAfter($this->context(refreshRemote: false));

        self::assertSame(StageState::Done, $stages[3]->state);
    }

    /** Auto Tagging ends with errors when a rule was not applied, and counts the rules that were. */
    public function testTheRulesStepEndsWithErrorsWhenARuleWasNotApplied(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO tag_definitions (id, kind, name, name_normalized, enabled, config_json, created_at, updated_at)
            VALUES (90, 'rule', 'Broken', 'broken', 1, '{\"assignment_mode\":\"add-only\",\"file_match_mode\":\"none-of-these\",\"file_extensions\":\"\",\"conditions\":[]}', '" . self::NOW . "', '" . self::NOW . "')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_definition_titles (definition_id, media_title_id, kind, dedupe_key, created_at) VALUES (90, NULL, 'queued', 'queued:90:full', '" . self::NOW . "')"));

        $stages = $this->stagesAfter($this->context(refreshRemote: false));

        self::assertSame(StageState::Partial, $stages[0]->state);
        self::assertSame([0, 1], [$stages[0]->done, $stages[0]->total]);
    }

    /** @return list<Stage> The stages the monitor reads once the run ended. */
    private function stagesAfter(TaskExecutionContext $context): array
    {
        /** @var (callable(): StageSnapshot)|null $provider */
        $provider = null;
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')->willReturnCallback(
            static function (callable $snapshot) use (&$provider): void {
                $provider = $snapshot;
            },
        );

        $executed = $this->task->execute($context, $reporter);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertNotNull($provider);
        $snapshot = $provider();
        self::assertInstanceOf(StageSnapshot::class, $snapshot);

        return $snapshot->stages;
    }

    public function testTheMonitorMarksPreviewOnlyStagesSkipped(): void
    {
        /** @var (callable(): StageSnapshot)|null $provider */
        $provider = null;
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')->willReturnCallback(
            static function (callable $snapshot) use (&$provider): void {
                $provider = $snapshot;
            },
        );

        $executed = $this->task->execute($this->context(dryRun: true), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($executed);

        self::assertTrue($executed->isSuccess(), $executed->getMessage());
        self::assertNotNull($provider);
        $snapshot = $provider();
        self::assertInstanceOf(StageSnapshot::class, $snapshot);
        self::assertSame(
            [StageState::Skipped, StageState::Skipped, StageState::Done, StageState::Skipped, StageState::Skipped, StageState::Skipped],
            array_map(static fn(Stage $stage): StageState => $stage->state, $snapshot->stages),
        );
        $outcome = $executed->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('Title tag sync preview completed for Sonarr.', $outcome->terminalMessage());
    }

    /** The monitor receives completion status and the closing sentence after a successful run. */
    public function testSuccessfulRunSuppliesTheMonitorOutcome(): void
    {
        $result = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            ['completed', true, 'Sonarr: read. 2 tag changes sent.'],
            [$outcome->terminalStatus(), $outcome->notable(), $outcome->terminalMessage()],
        );
    }

    /** A failed read beside a successful connection remains a completed run with errors. */
    public function testPartialRunSuppliesBothConnectionResultsToTheMonitor(): void
    {
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'sonarr-4k', 'Sonarr 4K', 'sonarr')");
        $this->db->exec("INSERT INTO tag_mappings (direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
            VALUES ('inbound', 2, '208', 'anime', 1, '2026-01-01', '2026-01-01')");
        $this->gateway->failSnapshotOnConnectionIds = [2];
        $result = $this->task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            ['completed_with_errors', true, 'Sonarr: read. Sonarr 4K stopped: The remote could not be read. 2 tag changes sent.'],
            [$outcome->terminalStatus(), $outcome->notable(), $outcome->terminalMessage()],
        );
        self::assertSame([1, 2], $this->gateway->reads);
    }

    /** Refusals during both sends remain queued and appear together in the monitor. */
    public function testRefusedPushesAppearAsErrorsInMonitor(): void
    {
        $this->queue(11, 'add');
        $this->gateway->refuseTitleIds = [10, 11];
        $result = $this->task->execute($this->context(refreshRemote: false), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotEmpty($this->owedPushRows());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
        self::assertTrue($outcome->notable());
        // Title 11's old add is let go of once the comparison finds its tag off here, so only title 10's waits.
        self::assertStringContainsString('1 push of title tags is still queued because a connected application refused it.', $outcome->terminalMessage());
    }

    /**
     * A held link sends nothing until a person looks at it in the tag editor, so its queued
     * pushes wait rather than fail, and the run ends without errors and says how many wait and why.
     */
    public function testAHeldLinksPushesWaitAndTheRunEndsWithoutErrors(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '300', 'other')"));
        $this->queue(11, 'add');

        $result = $this->task->execute($this->context(refreshRemote: false), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[11, 'add']], $this->owedPushRows());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('completed', $outcome->terminalStatus());
        self::assertTrue($outcome->notable());
        self::assertSame(
            'The Anime link to Sonarr stopped sending and pulling, because Sonarr no longer has tag 208 “anime”. '
            . 'Link another connection tag in the tag editor, or unlink it there. 1 push of title tags of this link waits until you do.',
            $outcome->terminalMessage(),
        );
    }

    /**
     * A push the app refused before its link was held waits out its retry delay, so the drain
     * does not reach it and it still carries the refusal. The closing line says why the link is
     * held rather than quote that refusal, as the lab's Sonarr showed.
     */
    public function testAPushRefusedBeforeTheHoldWaitsWithTheHeldReason(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '300', 'other')"));
        $this->queue(11, 'add');
        self::assertTrue($this->db->exec(
            "UPDATE tag_mapping_titles SET attempts = 1, available_at = datetime('now', '+5 minutes'),
                    last_error = 'Tag 208 no longer exists on Sonarr. Point the mapping at a tag that does.'",
        ));

        $result = $this->task->execute($this->context(refreshRemote: false), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('completed', $outcome->terminalStatus());
        self::assertSame(
            'The Anime link to Sonarr stopped sending and pulling, because Sonarr no longer has tag 208 “anime”. '
            . 'Link another connection tag in the tag editor, or unlink it there. 1 push of title tags of this link waits until you do.',
            $outcome->terminalMessage(),
        );
    }

    /** A queued refusal remains visible when the final send succeeds. */
    public function testAQueuedPushRefusalRemainsAnErrorAfterTheFinalSendSucceeds(): void
    {
        $this->queue(10, 'add');
        $this->gateway->refuseTitleIds = [10];

        $result = $this->task->execute($this->context(refreshRemote: false), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[10, 'add']], $this->owedPushRows());
        self::assertSame([[1, 1]], $this->rows('SELECT attempts, available_at > CURRENT_TIMESTAMP FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
        self::assertTrue($outcome->notable());
        self::assertSame(
            '1 push of title tags is still queued because a connected application refused it.',
            $outcome->terminalMessage(),
        );
    }

    /** Exhausted refusals remain errors while untouched deferred pushes remain ordinary queue work. */
    public function testTheClosingCountIncludesOnlyQueuedRowsWithErrors(): void
    {
        $this->queue(10, 'add');
        self::assertTrue($this->db->exec("UPDATE tag_mapping_titles SET attempts = 5, last_error = 'previous refusal', available_at = '2999-01-01'"));
        $this->seedTitle(100);
        self::assertTrue($this->db->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (100, 1, 'person', '', '" . self::NOW . "')"));
        $this->queue(100, 'add');
        // A wait within the longest a push sets: one farther ahead was set while the clock ran ahead, and is due.
        self::assertTrue($this->db->exec("UPDATE tag_mapping_titles SET available_at = datetime('now', '+10 minutes') WHERE media_title_id = 100"));

        $result = $this->task->execute($this->context(refreshRemote: false, connectionIds: ['1']), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[10, 'add'], [100, 'add']], $this->owedPushRows());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
        self::assertStringContainsString('1 push of title tags is still queued because a connected application refused it.', $outcome->terminalMessage());
    }

    /** A missing owed push status refuses the run instead of reporting an empty error count. */
    public function testARefusedClosingStatusReadReturnsADatabaseFailure(): void
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent): void {
            if ($percent === 85) {
                self::assertTrue($this->db->exec('DROP TABLE tag_mapping_titles'));
            }
        });

        $result = $this->task->execute($this->context(refreshRemote: false), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isDatabaseFailure());
        self::assertStringContainsString('no such table: tag_mapping_titles', $result->getMessage());
    }

    /**
     * Final refusals remain visible beside successful sends and without a connection sync.
     * @param list<int> $refusedIds
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('finalPushRefusals')]
    public function testFinalPushRefusalsNameTheirCountInTheClosingSentence(array $refusedIds, int $count, bool $refreshRemote): void
    {
        $this->seedTitle(100);
        $this->queue(100, 'add');
        $this->gateway->refuseTitleIds = $refusedIds;
        $result = $this->task->execute($this->context(refreshRemote: $refreshRemote), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
        self::assertTrue($outcome->notable());
        self::assertCount($count, $this->owedPushRows());
        self::assertStringContainsString(
            $count . ' ' . ($count === 1 ? 'push of title tags is' : 'pushes of title tags are')
            . ' still queued because a connected application refused ' . ($count === 1 ? 'it' : 'them') . '.',
            $outcome->terminalMessage(),
        );
        self::assertMatchesRegularExpression('/ \d+ tag changes? sent\.$/', $outcome->terminalMessage());
    }

    /** @return iterable<string, array{list<int>, int, bool}> */
    public static function finalPushRefusals(): iterable
    {
        yield 'one refused final push' => [[10], 1, true];
        yield 'two refused final pushes' => [[10, 11], 2, true];
        yield 'remote refresh disabled' => [[10], 1, false];
    }

    /** A refusal outside the chosen connections does not change the scoped closing sentence. */
    public function testFinalRefusalOutsideTheScopeDoesNotCountAsAScopedError(): void
    {
        $this->gateway->refuseTitleIds = [10];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent): void {
            if ($percent === 85) {
                $this->queue(10, 'add');
            }
        });
        $result = $this->task->execute($this->context(connectionIds: ['999']), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('completed', $outcome->terminalStatus());
        self::assertFalse($outcome->notable());
        self::assertSame([[10, 'add']], $this->owedPushRows());
        self::assertSame(
            'No tags were synced, because the chosen connection is turned off or deleted.',
            $outcome->terminalMessage(),
        );
    }

    /** A preview leaves queued pushes untouched and reports no refusal it did not attempt. */
    public function testPreviewDoesNotCountQueuedPushesAsRefusals(): void
    {
        $this->queue(11, 'add');
        self::assertTrue($this->db->exec("UPDATE tag_mapping_titles SET attempts = 1, last_error = 'previous refusal', available_at = '2999-01-01'"));
        $this->gateway->refuseTitleIds = [10, 11];
        $result = $this->task->execute($this->context(dryRun: true), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('completed', $outcome->terminalStatus());
        self::assertStringNotContainsString('queued after a refusal', $outcome->terminalMessage());
        self::assertSame([[11, 'add']], $this->owedPushRows());
        self::assertSame([], $this->gateway->applied);
    }

    /** An inbound failure stops before comparison and leaves the monitor at the failing stage. */
    public function testFatalInboundFailureLeavesLaterMonitorStagesPending(): void
    {
        $this->inboundFailure = Result::databaseFailure('Inbound storage failed.');
        /** @var (callable(): StageSnapshot)|null $provider */
        $provider = null;
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')->willReturnCallback(
            static function (callable $snapshot) use (&$provider): void {
                $provider = $snapshot;
            },
        );
        $result = $this->task->execute($this->context(), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertSame($this->inboundFailure, $result);
        self::assertNotNull($provider);
        $snapshot = $provider();
        self::assertInstanceOf(StageSnapshot::class, $snapshot);
        self::assertSame(
            [StageState::Done, StageState::Done, StageState::Done, StageState::Active, StageState::Pending, StageState::Pending],
            array_map(static fn(Stage $stage): StageState => $stage->state, $snapshot->stages),
        );
        self::assertSame([], $this->gateway->applied);
    }

    /** The remote holds tag 208 on title 10 alone, as the local tags do, so no push is owed. */
    private function remoteMatchesTheLocalTags(): void
    {
        $this->gateway->snapshotsByConnection[1] = new RemoteTagSnapshot(
            [new RemoteTagIdentity('208', 'anime')],
            ['208' => ['101']],
            true,
        );
    }

    /** @return list<string> */
    private function callsAfterRun(): array
    {
        if ($this->calls === []) {
            $executed = $this->task->execute($this->context(), $this->reporter());
            SystemTaskLines::assertLeavesTheCountToTheBar($executed);
            self::assertTrue($executed->isSuccess(), $executed->getMessage());
        }

        return $this->calls;
    }

    /** @param list<string> $connectionIds */
    private function context(bool $dryRun = false, bool $refreshRemote = true, array $connectionIds = []): TaskExecutionContext
    {
        return new TaskExecutionContext(
            1,
            TaskKeys::of(SyncTitleTagsSystemTask::class),
            ['dry_run' => $dryRun, 'refresh_remote' => $refreshRemote, 'connection_ids' => $connectionIds],
            [],
            null,
        );
    }

    private function reporter(): TaskProgressReporter
    {
        return self::createStub(TaskProgressReporter::class);
    }

    private function queue(int $mediaTitleId, string $operation): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO tag_mapping_titles
                (mapping_id, media_title_id, confirmed, send_operation, send_state, attempts, last_error, available_at)
             VALUES (1, %d, %d, '%s', 'waiting', 0, NULL, '%s')
             ON CONFLICT (mapping_id, media_title_id) DO UPDATE SET send_operation = excluded.send_operation, send_state = 'waiting'",
            $mediaTitleId,
            $operation === 'add' ? 0 : 1,
            $operation,
            $now,
        )));
    }

    /** @return list<array{0: int, 1: string}> title id, operation */
    private function owedPushRows(): array
    {
        $result = $this->db->query(
            'SELECT media_title_id, send_operation FROM tag_mapping_titles WHERE send_state IS NOT NULL ORDER BY media_title_id',
        );
        self::assertNotFalse($result);

        $out = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $out[] = [Cast::toInt($row['media_title_id'] ?? null), Cast::toString($row['send_operation'] ?? '')];
        }

        return $out;
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $rows[] = $row;
        }
        $result->finalize();

        return $rows;
    }

    private function seedTitle(int $titleId): void
    {
        $now = self::NOW;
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
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, tags_json, created_at, updated_at, service)
             VALUES (%d, 1, %d, '[]', '%s', '%s', 'sonarr')",
            $titleId,
            $titleId,
            $now,
            $now,
        )));
        // Sonarr has read the title since the update, so a change of its tags is compared and sent.
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at) VALUES (1, %d, '%d', '%s')",
            $titleId,
            $titleId,
            $now,
        )));
    }

    /**
     * One Sonarr connection, one outbound mapping onto tag 208, and two titles.
     *
     * Title 10 carries the local tag by hand and the remote does not, which is the add
     * the comparison owes. Title 11 carries neither.
     */
    private function seed(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (1, 'anime', 'Anime', 'anime', '', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (1, 'sonarr', 'Sonarr', 'sonarr', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}')",
        ));
        $this->seedTitle(10);
        $this->seedTitle(11);
        self::assertTrue($this->db->exec(
            "UPDATE mediamanager_titles SET remote_id = 101 WHERE media_title_id = 10",
        ));
        self::assertTrue($this->db->exec(
            "UPDATE mediamanager_titles SET remote_id = 102 WHERE media_title_id = 11",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (10, 1, 'person', '', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
             VALUES (1, 'outbound', 1, '208', 'anime', 1, 1, '{$now}', '{$now}')",
        ));
    }
}
