<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\ChangedRows;
use App\Library\TitleTags\Sync\TagSyncTrigger;
use App\Library\TitleTags\TitleTagInboundSync;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\ChangedRowsAnnouncer;
use App\Tasks\System\EpisodeMismatchNotifier;
use App\Tasks\System\MediaServerSyncSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Connections\ConnectionReaches;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

/**
 * The media server Sync task bridges the task engine to {@see MediaServerSync} for the type its
 * task id names.
 *
 * The task decides three outcomes: a thrown sync becomes a terminal `failed` emit and a runtime
 * failure, no enabled connection is a success carrying a {@see SystemTaskOutcome}, and a
 * populated result is an outcome whose sentence carries the real counters. The success paths
 * assert the returned outcome, because the worker publishes the run's single terminal event.
 */
final class MediaServerSyncSystemTaskTest extends TestCase
{
    /** @var list<Connection> the enabled connections the registry lists */
    private array $connections = [];

    /** @var array<string, ConnectionOutage> the outages the connection monitor holds */
    private array $outages = [];

    private ?EpisodeMismatchNotifier $mismatch = null;

    /** @var list<array{int, list<int>}> the jobs and titles announced */
    private array $announced = [];

    /** @var list<array{status: string, percent: int, message: string}> */
    private array $emitted = [];

    /** @return iterable<string, array{string, array<string, mixed>, bool, bool, string}> */
    public static function syncOptions(): iterable
    {
        yield 'plex defaults' => ['plex', [], false, false, 'Starting Plex metadata sync.'];
        yield 'plex both options' => ['plex', ['check_files' => 1, 'enrich_leaves' => 1], true, true, 'Starting Plex metadata sync (with file checks + per-episode detail).'];
        yield 'plex enrichment only' => ['plex', ['enrich_leaves' => true], false, true, 'Starting Plex metadata sync (with per-episode detail).'];
        yield 'plex file checks only' => ['plex', ['check_files' => true], true, false, 'Starting Plex metadata sync (with file checks).'];
        yield 'jellyfin' => ['jellyfin', [], false, false, 'Starting Jellyfin metadata sync.'];
        yield 'emby' => ['emby', [], false, false, 'Starting Emby metadata sync.'];
        yield 'emby ignores options it does not declare' => ['emby', ['check_files' => true, 'enrich_leaves' => true], false, false, 'Starting Emby metadata sync.'];
    }

    /**
     * The options a type declares reach the request and the opening progress line. A type that
     * declares none sends the default request, which is what a Jellyfin or Emby sync sent before.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('syncOptions')]
    public function testOptionsReachTheServiceAndOpeningProgress(string $type, array $options, bool $check, bool $enrich, string $message): void
    {
        $service = $this->createMock(MediaServerSync::class);
        $service->expects(self::once())->method('syncAll')
            ->with(MediaServerService::from($type), new MediaServerSyncRequest(checkFiles: $check, enrichLeaves: $enrich))
            ->willReturn([]);
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects(self::once())->method('emit')->with('running', 5, $message, null, 'info');

        $result = $this->task($service)->execute($this->context($type, $options), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertFalse($outcome->notable());
    }

    /** Each registered Sync task carries the type it drives, from the real registry. */
    public function testEachRegisteredSyncTaskCarriesTheTypeItDrives(): void
    {
        $types = [];
        foreach ((new TaskRegistry())->all() as $key => $definition) {
            if ($definition->getClassName() === MediaServerSyncSystemTask::class) {
                $types[$key] = $definition->getMediaServerType();
            }
        }

        self::assertSame([TaskKeys::sync('plex') => 'plex', TaskKeys::sync('jellyfin') => 'jellyfin', TaskKeys::sync('emby') => 'emby'], $types);
    }

    /** @return iterable<string, array{string}> */
    public static function shippedTypes(): iterable
    {
        yield 'plex' => ['plex'];
        yield 'jellyfin' => ['jellyfin'];
        yield 'emby' => ['emby'];
    }

    #[DataProvider('shippedTypes')]
    public function testFileAndUnmatchedCountsAccumulateAcrossServers(string $type): void
    {
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn([
            'one' => $this->stats(files: 1, unmatched: 1),
            'two' => $this->stats(files: 2, unmatched: 2),
        ]);

        $outcome = $this->outcomeOf($this->task($service)->execute($this->context($type), $this->reporter()));
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

        self::assertSame(MediaServerService::from($type)->label() . ' lists 3 videos that match no file in the library. 3 files updated.', $outcome->terminalMessage());
        self::assertTrue($outcome->notable());
    }

    /** A server that was read only in part is not judged by it. */
    public function testOnlyTheServersReadWholeAreNamedToTheGuard(): void
    {
        $failed = $this->stats();
        $failed->incrementPagesFailed();
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn(['one' => $this->stats(), 'two' => $failed]);
        $mismatch = $this->createMock(EpisodeMismatchNotifier::class);
        $mismatch->expects(self::once())->method('notify')->with(['one'], self::matchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/'));
        $this->mismatch = $mismatch;

        self::assertTrue($this->task($service)->execute($this->context('plex'), $this->reporter())->isSuccess());
    }

    #[DataProvider('shippedTypes')]
    public function testAThrownSyncBecomesAFailedEmitAndRuntimeFailure(string $type): void
    {
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willThrowException(new RuntimeException('API 500'));

        $result = $this->task($service)->execute($this->context($type), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isRuntimeFailure());
        self::assertStringContainsString('API 500', $result->getMessage());
        self::assertSame(
            ['status' => 'failed', 'percent' => 0, 'message' => 'The ' . MediaServerService::from($type)->label() . " sync failed, so it stopped before it finished. The run's " . NameMark::of('Run Info') . ' says why.'],
            $this->emitted[count($this->emitted) - 1],
        );
    }

    /** No enabled connection is a completed run, so an unconfigured server never fails a schedule. */
    #[DataProvider('shippedTypes')]
    public function testNoEnabledConnectionsIsACompletedSuccessNotAnError(string $type): void
    {
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn([]);

        $outcome = $this->outcomeOf($this->task($service)->execute($this->context($type), $this->reporter()));
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

        self::assertSame('completed', $outcome->terminalStatus());
        self::assertSame('No ' . MediaServerService::from($type)->label() . ' connection is enabled, so nothing was read.', $outcome->terminalMessage());
        self::assertFalse($outcome->notable());
        self::assertSame(['running'], array_column($this->emitted, 'status'), 'the run\'s terminal event belongs to the worker');
    }

    /** The closing line is a sentence, and the per-connection breakdown stays in the log. */
    public function testPopulatedStatsProduceACompletedSummaryLine(): void
    {
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn(['home-server' => $this->stats(titles: 2, groups: 1, files: 3, swept: 4)]);

        $outcome = $this->outcomeOf($this->task($service)->execute($this->context('plex'), $this->reporter()));
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

        self::assertSame('The sync also brought 3 files up to date. 2 titles updated.', $outcome->terminalMessage());
        self::assertTrue($outcome->notable());
    }

    public function testACompletedJellyfinSyncReportsItsCounts(): void
    {
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn([
            'jf-main' => $this->stats(titles: 12, groups: 3, members: 40, files: 41, unmatched: 2, swept: 5),
        ]);

        $outcome = $this->outcomeOf($this->task($service)->execute($this->context('jellyfin'), $this->reporter()));
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

        self::assertSame('completed', $outcome->terminalStatus());
        self::assertSame('The sync also brought 41 files up to date. Jellyfin lists 2 videos that match no file in the library. 12 titles updated.', $outcome->terminalMessage());
    }

    public function testSeveralConnectionsAreReportedAsOneTotal(): void
    {
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn(['jf-a' => $this->stats(titles: 1), 'jf-b' => $this->stats(titles: 2)]);

        $outcome = $this->outcomeOf($this->task($service)->execute($this->context('jellyfin'), $this->reporter()));
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

        self::assertSame('3 titles updated.', $outcome->terminalMessage());
    }

    #[DataProvider('shippedTypes')]
    public function testASyncThatChangedNothingIsNotNotable(string $type): void
    {
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn(['home-server' => new MediaServerSyncStats()]);

        $outcome = $this->outcomeOf($this->task($service)->execute($this->context($type), $this->reporter()));
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

        self::assertSame('No changes needed.', $outcome->terminalMessage());
        self::assertFalse($outcome->notable());
    }

    /** A paused server says why it was not read, and the run ends with errors rather than "nothing had changed". */
    #[DataProvider('shippedTypes')]
    public function testAPausedServerSaysWhyItWasNotRead(string $type): void
    {
        $paused = new MediaServerSyncStats();
        $paused->pause('Home answers as another server.');
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn(['home' => $paused]);

        $outcome = $this->outcomeOf($this->task($service)->execute($this->context($type), $this->reporter()));
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

        self::assertSame(MediaServerService::from($type)->label() . ' sync read nothing. Home answers as another server.', $outcome->terminalMessage());
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
    }

    /** Unreadable servers make the outcome notable and keep the updates of the servers that answered. */
    #[DataProvider('shippedTypes')]
    public function testUnreadableServersCompleteWithErrorsAndPreserveSuccessfulWork(string $type): void
    {
        foreach ([0, 2] as $titles) {
            $failed = new MediaServerSyncStats();
            $failed->incrementPagesFailed();
            $failed->incrementPagesFailed();
            $service = self::createStub(MediaServerSync::class);
            $service->method('syncAll')->willReturn(['home' => $this->stats(titles: $titles), 'remote' => $failed]);
            $this->emitted = [];

            $outcome = $this->outcomeOf($this->task($service)->execute($this->context($type), $this->reporter()));
            SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

            self::assertSame('completed_with_errors', $outcome->terminalStatus());
            self::assertTrue($outcome->notable());
            self::assertSame(
                '1 server could not be read completely.' . ($titles === 0 ? '' : ' 2 titles updated.'),
                $outcome->terminalMessage(),
            );
            self::assertSame(['running'], array_column($this->emitted, 'status'));
        }
    }

    /**
     * A server that did not answer and one the connection monitor holds unavailable are named
     * first, with why, and are not counted again as servers read in part.
     */
    public function testServersThatWereNotReadAreNamedFirst(): void
    {
        $this->connections = [
            new Connection('home', 'Home Plex', 'plex', true, '127.0.0.1', 32401, false, '', 'token', ''),
            new Connection('remote', 'Remote Plex', 'plex', true, '127.0.0.1', 32402, false, '', 'token', ''),
            new Connection('third', 'Third Plex', 'plex', true, '127.0.0.1', 32403, false, '', 'token', ''),
        ];
        $refused = new MediaServerSyncStats();
        $refused->failedRead(Result::dependencyFailure('Failed to connect.')->withFailureReason(ConnectionFailure::Refused));
        $heldOut = new MediaServerSyncStats();
        $heldOut->leaveOut(new ConnectionOutage('2026-12-09 08:00:00', 'Nothing is accepting connections at 127.0.0.1:32402.'));
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn(['home' => $refused, 'remote' => $heldOut, 'third' => $this->stats(titles: 2)]);

        $outcome = $this->outcomeOf($this->task($service)->execute($this->context('plex'), $this->reporter()));
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

        self::assertSame('completed_with_errors', $outcome->terminalStatus());
        self::assertStringStartsWith(
            'Home Plex and Remote Plex could not be read, so nothing was read from them. Nothing is accepting connections at 127.0.0.1:32401.'
            . ' Remote Plex was left out because it has been unavailable since ',
            $outcome->terminalMessage(),
        );
        self::assertStringEndsWith('2 titles updated.', $outcome->terminalMessage());
        self::assertStringNotContainsString('could not be read completely', $outcome->terminalMessage());
    }

    /**
     * Each connection records a fresh read of the titles whose tags its sync read, as a set,
     * rather than a request to walk the catalog, which is docs/LIBRARY_SCAN_CONTRACT.md's rule on
     * the sync path. A title the sync wrote without its labels, as a Plex section listing writes
     * one whose metadata batch failed, is no read of its tags.
     */
    #[DataProvider('shippedTypes')]
    public function testEachConnectionRecordsAReadOfTheTitlesWhoseTagsItsSyncRead(string $type): void
    {
        $first = $this->stats(titles: 1);
        foreach ([41, 42] as $id) {
            $first->recordTouchedTitle($id);
            $first->recordTagsRead($id);
        }
        $first->recordTouchedTitle(44);
        $second = $this->stats(titles: 1);
        foreach ([42, 43] as $id) {
            $second->recordTouchedTitle($id);
            $second->recordTagsRead($id);
        }
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn(['7' => $first, '9' => $second]);

        $captured = [];
        $sync = $this->createMock(TitleTagInboundSync::class);
        $sync->expects(self::exactly(2))->method('readTags')->willReturnCallback(
            static function (?array $ids, ?array $mappingIds, ?array $connectionIds, bool $fresh) use (&$captured): Result {
                $captured[] = [$ids, $mappingIds, $connectionIds, $fresh];

                return Result::successWithArray(['mappings' => 0, 'added' => 0, 'removed' => 0], 'ok');
            },
        );

        self::assertTrue($this->task($service, inbound: $sync)->execute($this->context($type), $this->reporter())->isSuccess());

        self::assertSame([[[41, 42], null, [7], true], [[42, 43], null, [9], true]], $captured);
    }

    /** A sync that read no title's tags records no read. */
    public function testASyncThatReadNoTitlesTagsRecordsNoRead(): void
    {
        $stats = new MediaServerSyncStats();
        $stats->recordTouchedTitle(5);
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn(['7' => $stats]);
        $sync = $this->createMock(TitleTagInboundSync::class);
        $sync->expects(self::never())->method('readTags');

        self::assertTrue($this->task($service, inbound: $sync)->execute($this->context('jellyfin'), $this->reporter())->isSuccess());
    }

    /** A finished sync starts the tag sync of its own type's connections, and only of its type. */
    #[DataProvider('shippedTypes')]
    public function testAFinishedSyncStartsTheTagSyncOfItsOwnType(string $type): void
    {
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn(['home' => new MediaServerSyncStats()]);
        $trigger = $this->createMock(TagSyncTrigger::class);
        $trigger->expects(self::once())->method('afterAppSync')->with([$type])
            ->willReturn(Result::successWithArray([4], 'Queued.'));

        self::assertTrue($this->task($service, $trigger)->execute($this->context($type), $this->reporter())->isSuccess());
    }

    public function testASyncWithNoConnectionStartsNoTagSync(): void
    {
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn([]);
        $trigger = $this->createMock(TagSyncTrigger::class);
        $trigger->expects(self::never())->method('afterAppSync');

        self::assertTrue($this->task($service, $trigger)->execute($this->context('plex'), $this->reporter())->isSuccess());
    }

    /** Open pages read the changed rows again, whichever connection changed them. */
    public function testTheRowsEachConnectionChangedAreAnnouncedInTheNameOfTheRun(): void
    {
        $one = $this->stats(titles: 1);
        $one->changedRows()->title(31);
        $two = $this->stats(titles: 1);
        $two->changedRows()->title(44);
        $service = self::createStub(MediaServerSync::class);
        $service->method('syncAll')->willReturn(['one' => $one, 'two' => $two]);

        self::assertTrue($this->task($service)->execute($this->context('plex'), $this->reporter())->isSuccess());
        self::assertSame([[7, [31, 44]]], $this->announced);
    }

    /** A task id that names no media server is refused before anything is synced. */
    public function testATaskKeyThatNamesNoMediaServerIsRefused(): void
    {
        $service = $this->createMock(MediaServerSync::class);
        $service->expects(self::never())->method('syncAll');
        $task = $this->task($service);
        $context = new TaskExecutionContext(7, 'system-sonarr-sync', [], [], null);

        self::assertTrue($task->validate($context)->isFailure());
        self::assertTrue($task->execute($context, $this->reporter())->isFailure());
        self::assertSame([], $this->emitted);
    }

    #[DataProvider('shippedTypes')]
    public function testValidateAcceptsEachMediaServersTaskKey(string $type): void
    {
        self::assertTrue($this->task(self::createStub(MediaServerSync::class))->validate($this->context($type))->isSuccess());
    }

    private function task(MediaServerSync $service, ?TagSyncTrigger $trigger = null, ?TitleTagInboundSync $inbound = null): MediaServerSyncSystemTask
    {
        if ($trigger === null) {
            $trigger = self::createStub(TagSyncTrigger::class);
            $trigger->method('afterAppSync')->willReturn(Result::successWithArray([], 'Nothing to queue.'));
        }
        $logger = self::createStub(LoggerInterface::class);
        $announcer = self::createStub(ChangedRowsAnnouncer::class);
        $announcer->method('announce')->willReturnCallback(function (int $jobId, ChangedRows $changes): void {
            $this->announced[] = [$jobId, $changes->titleIds()];
        });

        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn($this->connections);

        return new MediaServerSyncSystemTask(
            $service,
            $logger,
            $trigger,
            new ResultHandler($logger),
            new TaskRegistry(),
            $this->mismatch ?? self::createStub(EpisodeMismatchNotifier::class),
            $announcer,
            $registry,
            ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), $this->outages),
            $inbound,
        );
    }

    /** @param array<string, mixed> $options */
    private function context(string $type, array $options = []): TaskExecutionContext
    {
        return new TaskExecutionContext(7, TaskKeys::sync($type), $options, [], null);
    }

    private function reporter(): TaskProgressReporter&Stub
    {
        $this->emitted = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(
            function (string $status, int $percent, string $message): void {
                $this->emitted[] = ['status' => $status, 'percent' => $percent, 'message' => $message];
            },
        );

        return $reporter;
    }

    /** @param Result<mixed> $result */
    private function outcomeOf(Result $result): SystemTaskOutcome
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);

        return $outcome;
    }

    private function stats(int $titles = 0, int $groups = 0, int $members = 0, int $files = 0, int $unmatched = 0, int $swept = 0): MediaServerSyncStats
    {
        $stats = new MediaServerSyncStats();
        for ($i = 0; $i < $titles; $i++) {
            $stats->incrementTitles();
        }
        for ($i = 0; $i < $groups; $i++) {
            $stats->incrementGroups();
        }
        for ($i = 0; $i < $members; $i++) {
            $stats->incrementMembers();
        }
        for ($i = 0; $i < $files; $i++) {
            $stats->incrementFiles();
        }
        for ($i = 0; $i < $unmatched; $i++) {
            $stats->incrementUnmatchedFiles();
        }
        $stats->setSwept($swept);

        return $stats;
    }
}
