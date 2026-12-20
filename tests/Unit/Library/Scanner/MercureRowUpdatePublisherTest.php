<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\MercureRowUpdatePublisher;
use App\Library\Scanner\RowUpdatePublisher;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\RowMutation\RowMutationEvent;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Covers {@see MercureRowUpdatePublisher}, the scan-time RowUpdatePublisher that keeps the
 * Mercure curl-call rate bounded.
 *
 * Badges go through {@see MercurePublisher::publishRowBadge()} and row mutations through
 * {@see MercurePublisher::publishRowMutation()}, which own the media-rows topic and its
 * presence gate. The stub records which of the two each event took.
 */
final class MercureRowUpdatePublisherTest extends TestCase
{
    private const string SCAN_JOB_ID = 'job1';

    private MercurePublisher&Stub $publisher;
    /** @var list<array{via: string, event: array<array-key, mixed>}> */
    private array $published = [];

    protected function setUp(): void
    {
        $this->publisher = $this->recordingPublisher(static fn(): Result => Result::success('published', LogLevel::Debug));
    }

    /** @param \Closure(): Result<null> $answer builds a fresh Result per call, since a Result logs once */
    private function recordingPublisher(\Closure $answer): MercurePublisher&Stub
    {
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishRowBadge')->willReturnCallback(
            function (MercureEvent $event) use ($answer): Result {
                $this->published[] = ['via' => 'badge', 'event' => $event->toArray()];
                return $answer();
            },
        );
        $publisher->method('publishRowMutation')->willReturnCallback(
            function (RowMutationEvent $event) use ($answer): Result {
                $this->published[] = ['via' => 'row', 'event' => $event->toArray()];
                return $answer();
            },
        );

        return $publisher;
    }

    private function publisherService(int $threshold = 5000, ?SpyLogger $logger = null): MercureRowUpdatePublisher
    {
        // A large batch interval means the time-based maybeFlush() never fires mid-test,
        // so batched events stay queued until flush() is called explicitly.
        return new MercureRowUpdatePublisher(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->publisher,
            $logger ?? self::createStub(LoggerInterface::class),
            $logger === null ? self::createStub(ResultHandler::class) : new ResultHandler($logger),
            self::SCAN_JOB_ID,
            3600,
            $threshold,
        );
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function eventsOfType(string $eventType): array
    {
        return array_values(array_map(
            static fn(array $entry): array => $entry['event'],
            array_filter($this->published, static fn(array $entry): bool => ($entry['event']['event_type'] ?? null) === $eventType),
        ));
    }

    /** The row of a file the scan read says what the scan did, and a file it has no result for says nothing. */
    public function testAStatusSaysWhatTheScanDid(): void
    {
        $service = $this->publisherService();
        $service->queueStatus(1, RowUpdatePublisher::STATUS_COMPLETED);
        $service->queueStatus(2, RowUpdatePublisher::STATUS_FAILED);
        $service->queueStatus(3, RowUpdatePublisher::STATUS_NO_RESULT);
        $service->flush();

        self::assertSame(
            ['completed' => 'Read MediaInfo', 'failed' => 'MediaInfo could not be read', 'idle' => ''],
            array_column($this->eventsOfType('file.status'), 'reason', 'lane'),
        );
    }

    // row.mutation

    public function testRowMutationsCarryTheScanJobIdThroughTheGatedRowPublisher(): void
    {
        $service = $this->publisherService();
        $service->publishFileUpdated(7);
        $service->publishFileInserted(8);
        $service->publishFileRemoved(9);

        self::assertSame(
            [['row', 'replace', 7, self::SCAN_JOB_ID], ['row', 'insert', 8, self::SCAN_JOB_ID], ['row', 'remove', 9, self::SCAN_JOB_ID]],
            array_map(
                static fn(array $entry): array => [$entry['via'], $entry['event']['action'], $entry['event']['media_file_id'], $entry['event']['scan_job_id']],
                $this->published,
            ),
        );
    }

    /** An open table lets the row of a folder go with the last of its files. */
    public function testARemovalNamesTheFolderTheFileIsGoneFromAndNoTaskRun(): void
    {
        $this->publisherService()->publishFileRemoved(9, '/m/Show');

        self::assertSame(['/m/Show', null], [$this->published[0]['event']['left_folder'], $this->published[0]['event']['task_job_id']]);
    }

    public function testARefusedRowMutationIsLogged(): void
    {
        $this->publisher = $this->recordingPublisher(static fn(): Result => Result::runtimeFailure('Hub rejected event with HTTP 403', LogLevel::Warning));
        $logger = new SpyLogger();
        $this->publisherService(logger: $logger)->publishFileInserted(8);

        self::assertSame(['Hub rejected event with HTTP 403'], $logger->messagesAt(LogLevel::Warning));
    }

    public function testSuppressedRowMutationsAreCountedIntoOneLinePerFlush(): void
    {
        $this->publisher = $this->recordingPublisher(static fn(): Result => Result::noOp('Suppressed row mutation (no Media Table).', LogLevel::Debug));
        $logger = new SpyLogger();
        $service = $this->publisherService(logger: $logger);
        for ($id = 1; $id <= 500; $id++) {
            $service->publishFileInserted($id);
        }
        $service->publishFileRemoved(501);
        self::assertSame([], $logger->messagesAt(LogLevel::Debug));

        $service->flush();
        $service->flush();

        self::assertSame([NameMark::fromStars('Suppressed 501 row mutation(s) (no *Media Table*).')], $logger->messagesAt(LogLevel::Debug));
    }

    /** Media info publishes a scanning badge per file, so a first scan suppresses one per file. */
    public function testSuppressedScanningBadgesAreCountedIntoOneLinePerFlush(): void
    {
        $this->publisher = $this->recordingPublisher(static fn(): Result => Result::noOp('Suppressed (no active subscriber): /media/rows', LogLevel::Debug));
        $logger = new SpyLogger();
        $service = $this->publisherService(logger: $logger);
        for ($id = 1; $id <= 300; $id++) {
            $service->publishFileScanning($id);
        }
        $service->publishFileInserted(301);
        self::assertSame([], $logger->messagesAt(LogLevel::Debug));

        $service->flush();
        $service->flush();

        self::assertSame([
            NameMark::fromStars('Suppressed 1 row mutation(s) (no *Media Table*).'),
            NameMark::fromStars('Suppressed 300 scanning badge(s) (no *Media Table*).'),
        ], $logger->messagesAt(LogLevel::Debug));
    }

    public function testInvalidRowIdsProduceNoPublishOrThresholdWork(): void
    {
        $service = $this->publisherService(threshold: 1);
        $service->publishFileUpdated(0);
        $service->publishFileInserted(-1);
        $service->publishFileRemoved(0);
        $service->publishFileUpdated(7);
        $service->flush();

        self::assertSame([['row', 7]], array_map(
            static fn(array $entry): array => [$entry['via'], $entry['event']['media_file_id']],
            $this->published,
        ));
    }

    public function testStatusBatchBoundaryDeduplicatesBeforeChunkingAndDrainsOnce(): void
    {
        $service = $this->publisherService();
        foreach (range(1, 5001) as $id) {
            $service->queueStatus($id, 'unchanged');
        }
        $service->queueStatus(1, 'unchanged');
        $service->flush();
        $service->flush();

        self::assertSame([range(1, 5000), [5001]], array_column($this->eventsOfType(MercureEvents::FILE_STATUS), 'file_ids'));
    }

    public function testAnElapsedIntervalFlushesAllStatusesAndStartsANewBatch(): void
    {
        $service = $this->publisherService();
        $service->queueStatus(1, 'renamed');
        $lastFlush = new \ReflectionProperty($service, 'lastFlushAt');
        $lastFlush->setValue($service, (hrtime(true) / 1_000_000_000) - 3601);
        $service->queueStatus(2, 'missing');
        $service->queueStatus(3, 'renamed');
        $beforeFinalFlush = array_column($this->eventsOfType(MercureEvents::FILE_STATUS), 'file_ids');
        $service->flush();

        self::assertSame([[[1], [2]], [[1], [2], [3]]], [$beforeFinalFlush,
            array_column($this->eventsOfType(MercureEvents::FILE_STATUS), 'file_ids')]);
    }

    /** A queued status flushes once the monotonic batch interval expires. */
    public function testStatusBatchFlushesAtTheMonotonicBoundary(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $service = new MercureRowUpdatePublisher(
            $clock,
            $this->publisher,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::SCAN_JOB_ID,
            batchIntervalSeconds: 10,
        );
        $service->queueStatus(1, 'renamed');
        $clock->advance(9.75);
        $service->queueStatus(2, 'renamed');
        self::assertSame([], $this->eventsOfType(MercureEvents::FILE_STATUS));
        $clock->advance(0.25);
        $service->queueStatus(3, 'renamed');
        self::assertSame([[1, 2, 3]], array_column($this->eventsOfType(MercureEvents::FILE_STATUS), 'file_ids'));
    }

    public function testARefusedPublishIsLoggedAndDoesNotReplayTheBatch(): void
    {
        $this->publisher = $this->recordingPublisher(static fn(): Result => Result::runtimeFailure('Hub rejected event with HTTP 403', LogLevel::Warning));
        $logger = new SpyLogger();
        $service = $this->publisherService(logger: $logger);
        $service->publishFileScanning(7);
        $service->queueStatus(8, 'missing');
        $service->flush();
        $service->flush();

        self::assertSame([[MercureEvents::FILE_SCANNING, MercureEvents::FILE_STATUS],
            array_fill(0, 2, 'Hub rejected event with HTTP 403')], [array_column(array_column($this->published, 'event'), 'event_type'),
                $logger->messagesAt(LogLevel::Warning)]);
    }

    public function testTheFinalDrainLogsAnUnexpectedPublisherFailure(): void
    {
        $this->publisher = self::createStub(MercurePublisher::class);
        $this->publisher->method('publishRowBadge')->willThrowException(new \RuntimeException('publish refused'));
        $logger = new SpyLogger();
        $service = $this->publisherService(logger: $logger);
        $service->queueStatus(7, 'missing');
        unset($service);

        self::assertSame(['Final flush failed: publish refused'], $logger->messagesAt(LogLevel::Warning));
    }

    public function testFileScanningPublishesImmediatelyAsARowBadge(): void
    {
        $this->publisherService()->publishFileScanning(7);

        $scanning = $this->eventsOfType(MercureEvents::FILE_SCANNING);
        self::assertCount(1, $scanning);
        self::assertSame(7, $scanning[0]['media_file_id']);
        self::assertSame('badge', $this->published[0]['via']);
    }

    public function testFileScanningIgnoresNonPositiveIds(): void
    {
        $this->publisherService()->publishFileScanning(0);

        self::assertSame([], $this->published);
    }

    // queueStatus + flush

    public function testQueuedStatusesAreDeduplicatedAndFlushedAsOneEvent(): void
    {
        $service = $this->publisherService();
        $service->queueStatus(1, 'renamed');
        $service->queueStatus(1, 'renamed');   // duplicate id
        $service->queueStatus(2, 'renamed');

        self::assertSame([], $this->published, 'Nothing is sent until flush.');

        $service->flush();

        $status = $this->eventsOfType(MercureEvents::FILE_STATUS);
        self::assertCount(1, $status);
        self::assertSame('renamed', $status[0]['status']);
        self::assertSame([1, 2], $status[0]['file_ids']);
    }

    public function testQueueStatusTrimsTheStatusLabel(): void
    {
        $service = $this->publisherService();
        $service->queueStatus(1, '  renamed  ');
        $service->flush();

        $status = $this->eventsOfType(MercureEvents::FILE_STATUS);
        self::assertCount(1, $status);
        self::assertSame('renamed', $status[0]['status']);
    }

    public function testQueueStatusIgnoresNonPositiveIdsAndBlankStatuses(): void
    {
        $service = $this->publisherService();
        $service->queueStatus(0, 'renamed');   // bad id
        $service->queueStatus(5, '   ');        // blank-after-trim status
        $service->flush();

        self::assertSame([], $this->published);
    }

    public function testFlushWithNothingQueuedPublishesNothing(): void
    {
        $this->publisherService()->flush();

        self::assertSame([], $this->published);
    }

    // the per-file-update threshold

    public function testUpToTheThresholdEachUpdatedFileIsItsOwnReplace(): void
    {
        $service = $this->publisherService(threshold: 2);
        $service->publishFileUpdated(10);
        $service->publishFileUpdated(11);
        $service->flush();

        self::assertSame([['replace', 10, []], ['replace', 11, []]], $this->rowMutations());
        self::assertSame([], $this->eventsOfType(MercureEvents::FILE_STATUS));
    }

    /** A bulk refresh brings rows up to date and gives no row a status, because the scan did not work on them. */
    public function testPastTheThresholdUpdatedFilesAreOneBulkReplaceAndNoStatus(): void
    {
        $service = $this->publisherService(threshold: 1);
        foreach ([10, 11, 12, 11] as $fileId) {
            $service->publishFileUpdated($fileId);
        }
        self::assertSame([['replace', 10, []]], $this->rowMutations());

        $service->flush();
        $service->flush();

        self::assertSame([['replace', 10, []], ['replace_many', 0, [11, 12]]], $this->rowMutations());
        self::assertSame([], $this->eventsOfType(MercureEvents::FILE_STATUS));
        self::assertCount(2, $this->published);
    }

    /**
     * A first scan adds every file, so past the threshold the added files go out in batches
     * too, and the scan does not wait for one live update per file.
     */
    public function testPastTheThresholdAddedFilesAreOneBulkInsert(): void
    {
        $service = $this->publisherService(threshold: 2);
        foreach ([10, 11, 12, 13] as $fileId) {
            $service->publishFileInserted($fileId);
        }
        self::assertSame([['insert', 10, []], ['insert', 11, []]], $this->rowMutations());

        $service->flush();
        $service->flush();

        self::assertSame([['insert', 10, []], ['insert', 11, []], ['insert_many', 0, [12, 13]]], $this->rowMutations());
    }

    /**
     * A walk hands over the files it added together. They go out as one batch and at once,
     * whatever the threshold says, because the first 5,000 sent one by one kept a scan of
     * 60,000 files waiting 50 seconds, and the page reads the table once either way.
     */
    public function testAddedFilesHandedOverTogetherAreOneBatchAtOnce(): void
    {
        $service = $this->publisherService(threshold: 5000);

        $service->publishFilesInserted([10, 11, 12, 0, 11]);

        self::assertSame([['insert_many', 0, [10, 11, 12]]], $this->rowMutations());
    }

    /** One added file handed over is its own insert, and files handed over together count toward the threshold. */
    public function testOneAddedFileHandedOverIsItsOwnInsert(): void
    {
        $service = $this->publisherService(threshold: 3);

        $service->publishFilesInserted([10]);
        $service->publishFilesInserted([]);
        $service->publishFilesInserted([11, 12]);
        $service->publishFileInserted(13);
        $service->flush();

        self::assertSame([['insert', 10, []], ['insert_many', 0, [11, 12]], ['insert_many', 0, [13]]], $this->rowMutations());
    }

    /** Added and updated files count toward one threshold, and each kind keeps its own batch. */
    public function testAddedAndUpdatedFilesShareTheThreshold(): void
    {
        $service = $this->publisherService(threshold: 1);
        $service->publishFileInserted(10);
        $service->publishFileUpdated(11);
        $service->publishFileInserted(12);
        $service->flush();

        self::assertSame([['insert', 10, []], ['replace_many', 0, [11]], ['insert_many', 0, [12]]], $this->rowMutations());
    }

    public function testABulkReplaceIsSplitAtTheMostIdsOneEventCarries(): void
    {
        $service = $this->publisherService(threshold: 1);
        foreach (range(1, 5002) as $fileId) {
            $service->publishFileUpdated($fileId);
        }
        $service->flush();

        $bulk = array_values(array_filter($this->rowMutations(), static fn(array $event): bool => $event[0] === 'replace_many'));
        self::assertSame([5000, 1], array_map(static fn(array $event): int => count($event[2]), $bulk));
    }

    /**
     * A batch goes out as soon as it fills one event, before the interval ends, because a merge
     * of a whole library announces hundreds of thousands of files within one interval, and held
     * until it ends they would all be in memory at once.
     */
    public function testABatchThatFillsOneEventGoesOutBeforeTheIntervalEnds(): void
    {
        $service = $this->publisherService(threshold: 1);
        foreach (range(1, 5001) as $fileId) {
            $service->publishFileUpdated($fileId);
        }
        foreach (range(10001, 15000) as $fileId) {
            $service->publishFileInserted($fileId);
        }

        $sizes = array_map(static fn(array $event): string => Cast::toString($event[0]) . ' ' . count($event[2]), array_slice($this->rowMutations(), 1));
        self::assertSame(['replace_many 5000', 'insert_many 5000'], $sizes);
    }

    /** A scan's status names the scan, and not as a task's job, which an open monitor refreshes for. */
    public function testAStatusNamesTheScanItBelongsTo(): void
    {
        $service = $this->publisherService();
        $service->queueStatus(7, RowUpdatePublisher::STATUS_FAILED);
        $service->flush();

        $status = $this->eventsOfType(MercureEvents::FILE_STATUS);
        self::assertCount(1, $status);
        self::assertSame(['failed', 'failed', [7]], [$status[0]['status'], $status[0]['lane'], $status[0]['file_ids']]);
        self::assertSame($service->scanJobId(), $status[0]['scan_job_id']);
        self::assertArrayNotHasKey('task_job_id', $status[0]);
    }

    /** @return list<array{mixed, mixed, array<int>}> action, media_file_id and media_file_ids of each row mutation */
    private function rowMutations(): array
    {
        return array_map(
            static fn(array $event): array => [$event['action'], $event['media_file_id'], Cast::toPositiveIntList($event['media_file_ids'])],
            $this->eventsOfType(MercureEvents::ROW_MUTATION),
        );
    }
}
