<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Services\FfprobeFallbackProber;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordingWorkProgress;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

final class MediaInfoServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testGetMediaInfoWithInMemoryFallbackUsesTrackedLookupWhenMediaFileExists(): void
    {
        $filePath = '/tracked/file.mkv';
        $taskRunFile = self::createConfiguredStub(TaskRunFile::class, [
            'getRealPath' => $filePath,
        ]);

        $repository = $this->createMock(MediaInfoRepository::class);
        $repository->expects($this->once())
            ->method('findLiveMediaFileByPath')
            ->with($filePath)
            ->willReturn([
                'id'         => 123,
                'file_path'  => $filePath,
                'file_size'  => 456,
                'file_mtime' => 789,
            ]);

        $mediainfoRecord = new MediaInfoRecord();

        $service = $this->getMockBuilder(MediaInfoService::class)
            ->setConstructorArgs([new \App\Core\Utils\SystemMonotonicClock(),
                self::createStub(Config::class),
                self::createStub(LoggerInterface::class),
                self::createStub(ResultHandler::class),
                $repository,
                self::createStub(MediaInfoJsonParser::class),
                self::createStub(CommandRunner::class),
                $this->makeWorkerPool(),
                ToolPaths::offPath(),
                self::createStub(FfprobeFallbackProber::class),
                self::createStub(ScanExclusionPolicyFactory::class),
                new \App\Core\Files\PathAnswerWait(new \App\Core\Files\InProcessPathAnswerProbe(), self::createStub(LoggerInterface::class)),
                new \Tests\Support\Files\FixedHeldFileProbe(),
                new \Tests\Support\Realtime\RecordingMercurePublisher(),
                \Tests\Support\MediaInfo\StatisticsWriterReaders::off(self::createStub(CommandRunner::class)),
            ])
            ->onlyMethods(['getMediaInfo', 'getMediaInfoForPathInMemory'])
            ->getMock();

        $service->expects($this->once())
            ->method('getMediaInfo')
            ->with($taskRunFile)
            ->willReturn(Result::successWithObject($mediainfoRecord));

        $service->expects($this->never())
            ->method('getMediaInfoForPathInMemory');

        $result = $service->getMediaInfoWithInMemoryFallback($taskRunFile);

        $this->assertTrue($result->isSuccess());
        $this->assertSame($mediainfoRecord, $result->getValue());
    }

    public function testGetMediaInfoWithInMemoryFallbackUsesInMemoryLookupWhenMediaFileIsUntracked(): void
    {
        $filePath = '/untracked/file.mkv';
        $taskRunFile = self::createConfiguredStub(TaskRunFile::class, [
            'getRealPath' => $filePath,
        ]);

        $repository = $this->createMock(MediaInfoRepository::class);
        $repository->expects($this->once())
            ->method('findLiveMediaFileByPath')
            ->with($filePath)
            ->willReturn(null);

        $mediainfoRecord = new MediaInfoRecord();

        $service = $this->getMockBuilder(MediaInfoService::class)
            ->setConstructorArgs([new \App\Core\Utils\SystemMonotonicClock(),
                self::createStub(Config::class),
                self::createStub(LoggerInterface::class),
                self::createStub(ResultHandler::class),
                $repository,
                self::createStub(MediaInfoJsonParser::class),
                self::createStub(CommandRunner::class),
                $this->makeWorkerPool(),
                ToolPaths::offPath(),
                self::createStub(FfprobeFallbackProber::class),
                self::createStub(ScanExclusionPolicyFactory::class),
                new \App\Core\Files\PathAnswerWait(new \App\Core\Files\InProcessPathAnswerProbe(), self::createStub(LoggerInterface::class)),
                new \Tests\Support\Files\FixedHeldFileProbe(),
                new \Tests\Support\Realtime\RecordingMercurePublisher(),
                \Tests\Support\MediaInfo\StatisticsWriterReaders::off(self::createStub(CommandRunner::class)),
            ])
            ->onlyMethods(['getMediaInfo', 'getMediaInfoForPathInMemory'])
            ->getMock();

        $service->expects($this->never())
            ->method('getMediaInfo');

        $service->expects($this->once())
            ->method('getMediaInfoForPathInMemory')
            ->with($filePath)
            ->willReturn(Result::successWithObject($mediainfoRecord));

        $result = $service->getMediaInfoWithInMemoryFallback($taskRunFile);

        $this->assertTrue($result->isSuccess());
        $this->assertSame($mediainfoRecord, $result->getValue());
    }

    // Chunked population feed

    // The id list is cheap; the ROWS are not. getLiveMediaFilesByIds() hydrates one
    // associative row per id at ~600 bytes each, so a post-purge rescan, which queues every
    // file in the library. Used to materialise the whole library's worth of candidate rows
    // before the first file was read. The fix is to fetch and release them a chunk at a time.

    public function testPopulationFetchesCandidateRowsInChunksInsteadOfAllAtOnce(): void
    {
        $chunkSize = \App\Config\SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE;
        $ids = range(1, $chunkSize + 5);

        $repository = $this->createMock(MediaInfoRepository::class);
        $batchSizes = [];
        $repository->expects($this->exactly(2))
            ->method('getLiveMediaFilesByIds')
            ->willReturnCallback(static function (array $batch) use (&$batchSizes): array {
                $batchSizes[] = count($batch);
                return [];
            });

        $this->populateService($repository)->populateForMediaFileIds($ids);

        $this->assertSame([$chunkSize, 5], $batchSizes, 'rows must arrive one bounded chunk at a time');
    }

    /**
     *  An empty chunk is not the end of the run. Rows vanish between the id query and the
     * fetch, a delete, a move, a sibling scan, and a chunk in which every file did comes
     * back `[]`. Treating that as "no more work" silently skips every LATER chunk, which
     * on a library-sized run is nearly all of it.
     */
    public function testAChunkWhoseRowsAllVanishedDoesNotEndTheRun(): void
    {
        $chunkSize = \App\Config\SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE;
        $ids = range(1, ($chunkSize * 2) + 3);

        $repository = $this->createMock(MediaInfoRepository::class);
        $batchSizes = [];
        $repository->expects($this->exactly(3))
            ->method('getLiveMediaFilesByIds')
            ->willReturnCallback(static function (array $batch) use (&$batchSizes): array {
                $batchSizes[] = count($batch);
                // Every chunk answers empty. The strongest form of the case, and the one
                // that must still walk the whole id list.
                return [];
            });

        $this->populateService($repository)->populateForMediaFileIds($ids);

        $this->assertSame([$chunkSize, $chunkSize, 3], $batchSizes, 'every chunk must still be asked for');
    }

    public function testPopulationDedupesIdsAcrossChunkBoundaries(): void
    {
        // getLiveMediaFilesByIds() de-duplicates only what it is handed, so a repeated id
        // landing in two different chunks would be populated twice. The dedupe has to happen
        // before the split, not inside it.
        $repository = self::createStub(MediaInfoRepository::class);
        $seen = [];
        $repository->method('getLiveMediaFilesByIds')
            ->willReturnCallback(static function (array $batch) use (&$seen): array {
                foreach ($batch as $id) {
                    $seen[] = $id;
                }
                return [];
            });

        $this->populateService($repository)->populateForMediaFileIds([5, 9, 5, 9, 5]);

        $this->assertSame([5, 9], $seen);
    }

    public function testPopulationSumsStatsAcrossChunks(): void
    {
        // Returning only the LAST chunk's counters is the obvious way to get chunking wrong,
        // and it would under-report a whole library's populate run without failing anything.
        $chunkSize = \App\Config\SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE;
        $ids = range(1, $chunkSize + 2);

        $realFile = $this->createTemporaryFile('mis', 'mis.tmp');
        self::assertNotSame('', $realFile);
        file_put_contents($realFile, 'x');
        $size = (int) filesize($realFile);
        $mtime = (int) filemtime($realFile);

        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('getLiveMediaFilesByIds')
            ->willReturnCallback(static function (array $batch) use ($realFile, $size, $mtime): array {
                $rows = [];
                foreach ($batch as $id) {
                    $rows[] = [
                        'id'         => \App\Core\Utils\Cast::toInt($id),
                        'file_path'  => $realFile,
                        'file_size'  => $size,
                        'file_mtime' => $mtime,
                    ];
                }
                return $rows;
            });
        // Cached stats match the file on disk, so every row takes the quiet "already fresh"
        // path: counted as processed + skipped, with no mediainfo run.
        $repository->method('findGeneralByMediaFileId')->willReturnCallback(
            static fn(int $mediaFileId): Result => Result::successWithObject(
                new \App\MediaInfo\Models\MediaInfoGeneral(
                    mediaFileId: $mediaFileId,
                    sourceMtime: $mtime,
                    sourceSize : $size,
                ),
            ),
        );

        $stats = $this->populateService($repository)->populateForMediaFileIds($ids);

        @unlink($realFile);

        self::assertSame(count($ids), $stats['processed'], 'every chunk must contribute to the totals');
        self::assertSame(count($ids), $stats['skipped']);
    }

    // The library / force-refresh path uses the same bounded loop

    // populateForLibrary*() used to fetch its whole scope as ROWS (~79 MB at 137k) and
    // hand every one of them to a SINGLE worker-pool run, whose output file then grew
    // large enough to OOM the drain. It now sizes the run from ids and hydrates one
    // chunk at a time, exactly like the scan's by-id gap-fill.

    public function testLibraryPopulationSizesFromIdsAndHydratesInChunks(): void
    {
        $chunkSize = \App\Config\SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE;
        $ids = range(1, $chunkSize + 7);

        $repository = $this->createMock(MediaInfoRepository::class);
        // The whole point of the change: the scope is read as ids, never as rows.
        $repository->expects($this->once())
            ->method('getLiveMediaFileIdsInScope')
            ->with(['/lib'])
            ->willReturn($ids);
        $repository->expects($this->never())->method('getLiveMediaFiles');

        $batchSizes = [];
        $repository->expects($this->exactly(2))
            ->method('getLiveMediaFilesByIds')
            ->willReturnCallback(static function (array $batch) use (&$batchSizes): array {
                $batchSizes[] = count($batch);
                return [];
            });

        $this->populateService($repository)->populateForLibrary(['/lib']);

        $this->assertSame([$chunkSize, 7], $batchSizes, 'rows must arrive one bounded chunk at a time');
    }

    public function testLibraryPopulationProgressCountsTheWholeRunNotTheChunk(): void
    {
        // Each chunk only knows its own size, so an un-rebased hook would restart the
        // caller's progress bar at zero on every chunk boundary.
        $chunkSize = \App\Config\SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE;
        $ids = range(1, $chunkSize + 3);

        $realFile = $this->makeFreshFile();
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('getLiveMediaFileIdsInScope')->willReturn($ids);
        $repository->method('getLiveMediaFilesByIds')
            ->willReturnCallback(fn(array $batch): array => $this->rowsFor($batch, $realFile));
        $repository->method('findGeneralByMediaFileId')
            ->willReturnCallback(fn(int $id): Result => $this->freshGeneralFor($id, $realFile));

        $progress = new RecordingWorkProgress();
        $this->populateService($repository)->populateForLibraryForceRefresh(['/lib'], $progress);
        $seen = $progress->counts;

        self::assertNotSame([], $seen);
        foreach ($seen as [$processed, $total]) {
            self::assertSame(count($ids), $total, 'the denominator is the whole run');
        }
        $processedValues = array_column($seen, 0);
        self::assertSame($processedValues, array_values(array_unique($processedValues)), 'progress must not repeat');
        $sorted = $processedValues;
        sort($sorted);
        self::assertSame($sorted, $processedValues, 'progress must never move backwards across a chunk boundary');
        self::assertSame(count($ids), end($processedValues));
    }

    public function testLibraryForceRefreshRegeneratesEvenWhenCachedStatsMatch(): void
    {
        // The force flag has to survive the chunk loop: with it set, a file whose cached
        // size/mtime still match must be re-extracted rather than skipped.
        $realFile = $this->makeFreshFile();
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('getLiveMediaFileIdsInScope')->willReturn([1, 2]);
        $repository->method('getLiveMediaFilesByIds')
            ->willReturnCallback(fn(array $batch): array => $this->rowsFor($batch, $realFile));
        $repository->method('findGeneralByMediaFileId')
            ->willReturnCallback(fn(int $id): Result => $this->freshGeneralFor($id, $realFile));

        $forced = $this->populateService($repository)->populateForLibraryForceRefresh(['/lib']);
        $plain = $this->populateService($repository)->populateForLibrary(['/lib']);

        // Whether extraction was ATTEMPTED is the discriminator, not 'skipped', that
        // counter means "not refreshed", which a failed extraction also increments.
        // Under force both files reach the (stubbed, failing) extractor; on the plain
        // path the matching cached stats short-circuit before it.
        self::assertSame(2, $forced['failed'], 'force must ignore the freshness check and re-extract');
        self::assertSame(0, $plain['failed'], 'the plain path must not re-extract a fresh file');
        self::assertSame(2, $plain['skipped'], 'the plain path still skips fresh files');
    }

    /** A real file so the freshness check can stat it. */
    private function makeFreshFile(): string
    {
        $path = $this->createTemporaryFile('mis', 'mis.tmp');
        file_put_contents($path, 'x');

        return $path;
    }

    /**
     * @param array<array-key, mixed> $batch
     * @return array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}>
     */
    private function rowsFor(array $batch, string $path): array
    {
        $rows = [];
        foreach ($batch as $id) {
            $rows[] = [
                'id'         => \App\Core\Utils\Cast::toInt($id),
                'file_path'  => $path,
                'file_size'  => (int) filesize($path),
                'file_mtime' => (int) filemtime($path),
            ];
        }

        return $rows;
    }

    /** @return Result<\App\MediaInfo\Models\MediaInfoGeneral|null> */
    /**
     * A cached row that is fresh AND usable.
     *
     *  `format`/`duration`/`audioCount` are load-bearing, not decoration. Matching
     * stats alone no longer mean "fresh": a row that describes NOTHING is treated as
     * stale however well its size and mtime match, because that is exactly what a failed
     * mediainfo probe leaves behind (see
     * {@see \App\MediaInfo\Services\MediaInfoService::isCacheFresh()}. 365 files on the
     * reference library sat permanently undescribed behind the old test). Without these
     * fields this fixture describes a failed probe, and the plain path would rightly
     * re-extract it.
     *
     * @return Result<\App\MediaInfo\Models\MediaInfoGeneral>
     */
    private function freshGeneralFor(int $mediaFileId, string $path): Result
    {
        return Result::successWithObject(new \App\MediaInfo\Models\MediaInfoGeneral(
            mediaFileId: $mediaFileId,
            sourceMtime: (int) filemtime($path),
            sourceSize : (int) filesize($path),
            audioCount : 1,
            format     : 'Matroska',
            duration   : 120.0,
        ));
    }

    private function populateService(MediaInfoRepository $repository): MediaInfoService
    {
        $config = self::createStub(Config::class);
        // One worker keeps population on the serial path, so these tests exercise the
        // chunking rather than the worker pool.
        $config->method('getMediaInfoWorkers')->willReturn(1);

        // The force path really does try to extract, and Result is final so PHPUnit
        // cannot fabricate a return value for it. Stub a real failure. These tests are
        // about which files are fed through the loop and how progress is reported, not
        // about extraction succeeding.
        $commandRunner = self::createStub(CommandRunner::class);
        $commandRunner->method('runWithTimeout')
            ->willReturn(Result::commandFailure('mediainfo not run in unit tests')->withCategory('test'));

        return new MediaInfoService(
            new \App\Core\Utils\SystemMonotonicClock(),
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $repository,
            self::createStub(MediaInfoJsonParser::class),
            $commandRunner,
            $this->makeWorkerPool(),
            ToolPaths::offPath(),
            self::createStub(FfprobeFallbackProber::class),
            self::createStub(ScanExclusionPolicyFactory::class),
            new \App\Core\Files\PathAnswerWait(new \App\Core\Files\InProcessPathAnswerProbe(), self::createStub(\App\Core\Logging\LoggerInterface::class)),
            new \Tests\Support\Files\FixedHeldFileProbe(),
            new \Tests\Support\Realtime\RecordingMercurePublisher(),
            \Tests\Support\MediaInfo\StatisticsWriterReaders::off(self::createStub(\App\Core\Process\CommandRunner::class)),
        );
    }

    private function makeWorkerPool(): \App\MediaInfo\Worker\MediaInfoReadPool
    {
        return \Tests\Support\MediaInfo\MediaInfoReadPoolFactory::reading(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
        );
    }
}
