<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Processors\BatchItemProcessor;
use App\Tasks\Execution\Models\TaskRunSummary;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\RunOptionsFactory;

/**
 * Characterization tests that lock in the current identity-preservation
 * behavior of the batch per-item processing so the decomposition can prove it
 * is behavior-preserving.
 *
 * The per-item lifecycle (the runHistoryIds map and emitFileUpdated) lives in
 * {@see BatchItemProcessor}; these tests observe the per-file signal by
 * injecting a spy listener. No global state required.
 *
 * `emitFileUpdated()` is private and its only public caller, `processBatchPaths()`,
 * needs an 18-collaborator graph (several members `final` and unmockable) plus real
 * files on disk. So it is invoked directly here. But every assertion is on the
 * behavior it forwards to the injected {@see BatchProgressListener} spy, not on
 * private state. The "does the map freeze the original id?" property these tests
 * exist for is proved end-to-end by
 * {@see testEmitFileUpdatedUsesOriginalMediaFileIdOverMutatedOne} (original id wins
 * over the mutated getMediaFileId()). Two earlier tests that only reflectively
 * `setValue()`'d the runHistoryIds map and asserted it round-tripped the value the
 * test itself planted were removed 2026-07-17: they exercised no production code.
 */
final class BatchProcessorCharacterizationTest extends TestCase
{
    // emitFileUpdated. Original-id forwarding


    /**
 * emitFileUpdated must forward the explicit originalMediaFileId to the
 * listener, not falling back to getMediaFileId() on the (possibly mutated)
 * TaskRunFile.
 *
 * This is the critical path that prevents Mercure row-target mismatch
 * when a conversion replaces the file. The Mercure event must carry
 * the original media_file_id so the task.job_files seed row is matched.
 */
    public function testEmitFileUpdatedUsesOriginalMediaFileIdOverMutatedOne(): void
    {
        $item = self::createStub(TaskRunFile::class);
        // After conversion, getMediaFileId() returns the NEW id (200).
        $item->method('getMediaFileId')->willReturn(200);

        $originalMediaFileId = 100;

        $spy = $this->createSpyListener();
        $method = new ReflectionMethod(BatchItemProcessor::class, 'emitFileUpdated');
        $method->invoke($this->createItemProcessorDummy($spy), $item, 5, 'success', $originalMediaFileId);

        $this->assertSame('success', $spy->status);
        // The critical assertion: the listener received the ORIGINAL id (100),
        // not the mutated getMediaFileId() (200).
        $this->assertSame(
            100,
            $spy->mediaFileId,
            'emitFileUpdated must forward originalMediaFileId (100), not mutated getMediaFileId() (200)',
        );
    }

    /**
 * When no explicit originalMediaFileId is provided (non-conversion
 * tasks), emitFileUpdated falls back to getMediaFileId() on the item.
 */
    public function testEmitFileUpdatedFallsBackToGetMediaFileIdWhenNoOriginalProvided(): void
    {
        $item = self::createStub(TaskRunFile::class);
        $item->method('getMediaFileId')->willReturn(77);

        $spy = $this->createSpyListener();
        $method = new ReflectionMethod(BatchItemProcessor::class, 'emitFileUpdated');
        // No originalMediaFileId passed (default null).
        $method->invoke($this->createItemProcessorDummy($spy), $item, 1, 'skipped');

        $this->assertSame(
            77,
            $spy->mediaFileId,
            'emitFileUpdated must fall back to getMediaFileId() when no original is provided',
        );
    }

    /**
 * emitFileUpdated must fire even when historyId is false. The event does
 * not depend on a history row.
 */
    public function testEmitFileUpdatedFiresEvenWhenHistoryIdIsFalse(): void
    {
        $item = self::createStub(TaskRunFile::class);
        $item->method('getMediaFileId')->willReturn(42);

        $spy = $this->createSpyListener();
        $method = new ReflectionMethod(BatchItemProcessor::class, 'emitFileUpdated');
        $method->invoke($this->createItemProcessorDummy($spy), $item, false, 'success', 42);

        $this->assertTrue(
            $spy->called,
            'emitFileUpdated must fire the listener even when historyId is false',
        );
    }


    // Helpers


    private function createSpyListener(): SpyBatchProgressListener
    {
        return new SpyBatchProgressListener();
    }

    /**
 * Create a BatchItemProcessor instance with just the properties the methods
 * under test touch: the logger (best-effort debug logging) and the
 * progress listener (the per-file signal sink). The constructor is bypassed
 * via reflection because those methods are self-contained.
 */
    private function createItemProcessorDummy(?SpyBatchProgressListener $listener = null): BatchItemProcessor
    {
        $reflection = new \ReflectionClass(BatchItemProcessor::class);

        /** @var BatchItemProcessor $instance */
        $instance = $reflection->newInstanceWithoutConstructor();

        $loggerProp = new ReflectionProperty(BatchItemProcessor::class, 'logger');
        $loggerProp->setValue($instance, $this->makeSilentLogger());

        $listenerProp = new ReflectionProperty(BatchItemProcessor::class, 'progressListener');
        $listenerProp->setValue($instance, $listener ?? $this->createSpyListener());

        return $instance;
    }

    /**
 * A real, silent Logger. BatchItemProcessor holds the concrete (now final)
 * class for its progress-counter/console control surface, and a Silent
 * threshold discards every line, so it is an inert collaborator here.
 */
    private function makeSilentLogger(): Logger
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);

        return new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );
    }
}

/**
 * A BatchProgressListener spy that records the last onFileStatusChanged call.
 * Named (not anonymous) so its public observation fields are visible to
 * static analysis.
 */
final class SpyBatchProgressListener implements BatchProgressListener
{
    public bool $called = false;
    public ?string $status = null;
    public ?int $mediaFileId = null;

    public function onFilesDiscovered(array $files, int $total, int $scopeFileCount): void {}

    public function listedFileId(string $path): int
    {
        return 0;
    }

    public function listNotWritten(): string
    {
        return '';
    }

    public function onListingStarted(): void {}

    public function onFilesListedInTable(\App\Tasks\Batch\Models\ListedFilesTable $table, int $afterSeq, int $lastSeq): void {}

    public function onListComplete(int $total, int $scopeFileCount, int $listed): void {}

    public function useListedIds(array $ids): void {}

    public function onRunPreparing(string $line): void {}

    public function onFileProgress(string $filePath, int $current, int $total): void {}

    public function onResultCounts(TaskRunSummary $counts): void {}

    public function onItemStarted(int $mediaFileId, string $path): void {}

    public function onFileReadStarted(): void {}

    public function onFileTransferProgress(string $filePath, int $bytesDone, int $bytesTotal, string $label): void {}

    public function onBytesReceived(string $filePath, int $fileBytes, int $fileSize, int $runBytes, int $runSize): void {}

    public function onFileStatusChanged(string $status, int $mediaFileId, string $lane = 'unchanged', string $reason = ''): void
    {
        $this->called = true;
        $this->status = $status;
        $this->mediaFileId = $mediaFileId;
    }

    public function onFileStatusBatch(string $status, array $mediaFileIds, string $lane = 'unchanged', array $reasons = []): void {}
}
