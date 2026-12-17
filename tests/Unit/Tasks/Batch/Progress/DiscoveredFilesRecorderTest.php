<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Progress;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\TestCase;

final class DiscoveredFilesRecorderTest extends TestCase
{
    public function testTheFirstJobSeedsMissingIdsAsPathsAndClampsCounts(): void
    {
        $repo = $this->createMock(TaskJobRepository::class);
        $repo->expects($this->once())->method('getMediaFileRowsByPaths')->with(['/a.mkv'])
            ->willReturn(Result::successWithArray(['/a.mkv' => []]));
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->once())->method('updateDiscoveryCounts')->with(1, 1, 1)
            ->willReturn(Result::success());
        $lifecycle->expects($this->once())->method('seedJobFiles')->with(1, [['mediaFileId' => 0, 'path' => '/a.mkv']])
            ->willReturn(Result::successWithInt(1));
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->never())->method('publishFilesDiscovered');
        $recorder = new DiscoveredFilesRecorder($repo, $lifecycle, $publisher, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));
        $seen = [];

        self::assertSame(1, $recorder->record(1, ['/a.mkv'], $seen, 0, 0)->getValue());
        self::assertSame(['/a.mkv' => 0], $seen, 'A file the library does not know has no ID.');
    }

    /** Resolved and unresolved paths are listed together in path order, which is the monitor's order. */
    public function testRecordSeedsResolvedAndUnresolvedThenPublishes(): void
    {
        $repo = $this->createMock(TaskJobRepository::class);
        $repo->expects($this->atLeastOnce())->method('getMediaFileRowsByPaths')
            ->with(['/a.mkv', '/b.mkv', '/c.mkv'])
            ->willReturn(Result::successWithArray(['/a.mkv' => ['id' => 10], '/c.mkv' => ['id' => 30]]));

        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->once())->method('updateDiscoveryCounts')
            ->with(5, 4, 3)
            ->willReturn(Result::successWithInt(1, 'ok'));
        $lifecycle->expects($this->once())->method('seedJobFiles')
            ->with(5, [['mediaFileId' => 10, 'path' => '/a.mkv'], ['mediaFileId' => 0, 'path' => '/b.mkv'], ['mediaFileId' => 30, 'path' => '/c.mkv']])
            ->willReturn(Result::successWithInt(3, 'ok'));

        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->once())->method('publishFilesDiscovered')
            ->with(5, [10, 30])
            ->willReturn(Result::success('ok'));

        $recorder = new DiscoveredFilesRecorder($repo, $lifecycle, $publisher, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));

        $seen = [];
        $fresh = $recorder->record(5, ['/a.mkv', '/b.mkv', '/c.mkv'], $seen, 4, 2)->getValue();

        $this->assertSame(3, $fresh);
        $this->assertArrayHasKey('/a.mkv', $seen);
        $this->assertArrayHasKey('/b.mkv', $seen);
    }

    public function testRecordDedupsAlreadySeenPaths(): void
    {
        $repo = $this->createMock(TaskJobRepository::class);
        // Only the not-yet-seen path is queried.
        $repo->expects($this->atLeastOnce())->method('getMediaFileRowsByPaths')
            ->with(['/b.mkv'])
            ->willReturn(Result::successWithArray(['/b.mkv' => ['id' => 20]]));

        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateDiscoveryCounts')->willReturn(Result::successWithInt(1, 'ok'));
        $lifecycle->expects($this->once())->method('seedJobFiles')->with(5, [['mediaFileId' => 20, 'path' => '/b.mkv']])->willReturn(Result::successWithInt(1, 'ok'));

        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->once())->method('publishFilesDiscovered')->with(5, [20])->willReturn(Result::success('ok'));

        $recorder = new DiscoveredFilesRecorder($repo, $lifecycle, $publisher, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));

        $seen = ['/a.mkv' => 10];
        $fresh = $recorder->record(5, ['/a.mkv', '/b.mkv'], $seen, 2, 2)->getValue();

        $this->assertSame(1, $fresh);
    }

    public function testRecordReturnsZeroWhenNothingFresh(): void
    {
        $repo = $this->createMock(TaskJobRepository::class);
        $repo->expects($this->never())->method('getMediaFileRowsByPaths');
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateDiscoveryCounts')->willReturn(Result::successWithInt(1, 'ok'));
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->never())->method('publishFilesDiscovered');

        $recorder = new DiscoveredFilesRecorder($repo, $lifecycle, $publisher, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));

        $seen = ['/a.mkv' => 10];
        $this->assertSame(0, $recorder->record(5, ['/a.mkv'], $seen, 1, 1)->getValue());
    }

    public function testRecordGuardsEmptyFilesAndInvalidJob(): void
    {
        $repo = $this->createMock(TaskJobRepository::class);
        $repo->expects($this->never())->method('getMediaFileRowsByPaths');
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->once())->method('updateDiscoveryCounts')
            ->with(5, 12, 0)
            ->willReturn(Result::successWithInt(1, 'ok'));
        $recorder = new DiscoveredFilesRecorder($repo, $lifecycle, self::createStub(MercurePublisher::class), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));

        $seen = [];
        $this->assertSame(0, $recorder->record(5, [], $seen, 12, 0)->getValue());
        $this->assertSame(0, $recorder->record(0, ['/a.mkv'], $seen, 1, 1)->getValue());
    }

    /**
     * A list that throws while it is written is given back as a failure, so the run stops before
     * its first file rather than changing files with no record of what it changed.
     */
    public function testAListThatThrowsIsGivenBackAsAFailure(): void
    {
        $repo = self::createStub(TaskJobRepository::class);
        $repo->method('getMediaFileRowsByPaths')->willThrowException(new \RuntimeException('db down'));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateDiscoveryCounts')->willReturn(Result::successWithInt(1, 'ok'));

        $recorder = new DiscoveredFilesRecorder($repo, $lifecycle, self::createStub(MercurePublisher::class), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));

        $seen = [];
        $listed = $recorder->record(5, ['/a.mkv'], $seen, 1, 1);

        self::assertTrue($listed->isDatabaseFailure());
        self::assertStringContainsString('db down', $listed->getMessage());
    }

    /**
     * A chunk the database refuses to list, as a full runtime database refuses it, is given back
     * as that failure, and no later chunk is written or announced.
     */
    public function testAChunkThatCannotBeListedStopsTheListing(): void
    {
        $paths = [];
        for ($i = 0; $i < SettingsRegistry::TASK_DISCOVERY_SEED_CHUNK_PATHS + 3; $i++) {
            $paths[] = sprintf('/lib/f%06d.mkv', $i);
        }
        $repo = self::createStub(TaskJobRepository::class);
        $repo->method('getMediaFileRowsByPaths')->willReturn(Result::successWithArray([]));
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateDiscoveryCounts')->willReturn(Result::successWithInt(1, 'ok'));
        $lifecycle->expects($this->once())->method('seedJobFiles')->willReturn(Result::databaseFailure('database or disk is full'));
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->never())->method('publishFilesDiscovered');

        $recorder = new DiscoveredFilesRecorder($repo, $lifecycle, $publisher, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));

        $seen = [];
        $listed = $recorder->record(5, $paths, $seen, count($paths), count($paths));

        self::assertTrue($listed->isDatabaseFailure());
        self::assertSame('database or disk is full', $listed->getMessage());
    }

    /**
 * The whole run's paths must never be resolved in one call. Holding every
 * discovered path's media_files row at once measured about +114 MB on a 138,000-file
 * library. The largest single allocation in a batch run. The assertion that
 * matters is the SIZE of each call, not the number of them: a version that
 * chunked the inserts but still resolved the whole set would pass a count-only
 * test and keep the entire map in memory.
 */
    public function testResolvesInChunksSoTheWholeRunIsNeverHeldAtOnce(): void
    {
        $chunkSize = SettingsRegistry::TASK_DISCOVERY_SEED_CHUNK_PATHS;
        $paths = [];
        for ($i = 0; $i < $chunkSize * 2 + 7; $i++) {
            $paths[] = sprintf('/lib/f%06d.mkv', $i);
        }

        $seenChunkSizes = [];
        $repo = self::createStub(TaskJobRepository::class);
        $repo->method('getMediaFileRowsByPaths')->willReturnCallback(
            static function (array $chunk) use (&$seenChunkSizes): Result {
                $seenChunkSizes[] = count($chunk);
                $rows = [];
                foreach ($chunk as $index => $path) {
                    if (!is_string($path)) {
                        continue;
                    }
                    $rows[$path] = ['id' => $index + 1];
                }
                return Result::successWithArray($rows);
            },
        );

        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateDiscoveryCounts')->willReturn(Result::successWithInt(1, 'ok'));
        $lifecycle->method('seedJobFiles')->willReturn(Result::successWithInt(1, 'ok'));
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishFilesDiscovered')->willReturn(Result::success('ok'));

        $recorder = new DiscoveredFilesRecorder(
            $repo,
            $lifecycle,
            $publisher,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );

        $seen = [];
        $fresh = $recorder->record(5, $paths, $seen, count($paths), count($paths))->getValue();

        // Read the recorded sizes once. `$seenChunkSizes` is captured by reference by the
        // resolver closure above, so every assertion below would otherwise be reading a
        // variable that is still writable -- which is also why the non-empty check could
        // not narrow it for `max()`.
        $chunkSizes = $seenChunkSizes;

        self::assertSame(count($paths), $fresh, 'every fresh path must still be counted');

        // A `fail()` rather than `assertNotEmpty()`: this has to establish non-emptiness
        // for the `max()` below, and only the early return narrows the type.
        if ($chunkSizes === []) {
            self::fail('the resolver was never called, so there is no chunk size to check');
        }

        self::assertLessThanOrEqual(
            $chunkSize,
            max($chunkSizes),
            'no single resolve may cover more than one chunk of paths',
        );
        self::assertSame(count($paths), array_sum($chunkSizes), 'every path must still be resolved exactly once');
    }

    /**
 * Every id still reaches the run's file list. Chunking changes how many INSERT calls
 * happen, never which files the monitor ends up showing.
 */
    public function testEveryResolvedIdIsStillSeededAcrossChunks(): void
    {
        $chunkSize = SettingsRegistry::TASK_DISCOVERY_SEED_CHUNK_PATHS;
        $paths = [];
        for ($i = 0; $i < $chunkSize + 3; $i++) {
            $paths[] = sprintf('/lib/f%06d.mkv', $i);
        }

        $repo = self::createStub(TaskJobRepository::class);
        $repo->method('getMediaFileRowsByPaths')->willReturnCallback(
            static function (array $chunk): Result {
                $rows = [];
                foreach ($chunk as $path) {
                    if (!is_string($path)) {
                        continue;
                    }
                    // '/lib/f000123.mkv' -> 124: a stable id derived from the path.
                    $rows[$path] = ['id' => (int) substr($path, 6, 6) + 1];
                }
                return Result::successWithArray($rows);
            },
        );

        $seededIds = [];
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateDiscoveryCounts')->willReturn(Result::successWithInt(1, 'ok'));
        $lifecycle->method('seedJobFiles')->willReturnCallback(
            static function (int $jobId, array $files) use (&$seededIds): Result {
                array_push($seededIds, ...array_column($files, 'mediaFileId'));
                return Result::successWithInt(1, 'ok');
            },
        );
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishFilesDiscovered')->willReturn(Result::success('ok'));

        $recorder = new DiscoveredFilesRecorder(
            $repo,
            $lifecycle,
            $publisher,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );

        $seen = [];
        self::assertTrue($recorder->record(5, $paths, $seen, count($paths), count($paths))->isSuccess());

        self::assertCount(count($paths), $seededIds);
        self::assertSame(range(1, count($paths)), $seededIds, 'ids must arrive complete and in discovery order');
    }
}
