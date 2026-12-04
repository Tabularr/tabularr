<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Models;

use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use PHPUnit\Framework\TestCase;

final class BatchContextTest extends TestCase
{
    public function testGetTaskRunFilesReturnsProvidedItems(): void
    {
        $item1 = self::createStub(TaskRunFile::class);
        $item2 = self::createStub(TaskRunFile::class);
        $items = [$item1, $item2];

        $context = new BatchContext($items);
        $this->assertSame($items, $context->getTaskRunFiles());
    }

    public function testSetTaskRunFilesReplacesItems(): void
    {
        $item1 = self::createStub(TaskRunFile::class);
        $item2 = self::createStub(TaskRunFile::class);

        $context = new BatchContext([$item1]);
        $context->setTaskRunFiles([$item2]);

        $this->assertSame([$item2], $context->getTaskRunFiles());
    }

    public function testGetBatchDataDefaultsToEmptyArray(): void
    {
        $context = new BatchContext([]);
        $this->assertSame([], $context->getBatchData());
    }

    public function testGetBatchDataReturnsDefaults(): void
    {
        $context = new BatchContext([], ['key' => 'value']);
        $this->assertSame(['key' => 'value'], $context->getBatchData());
    }

    public function testSetBatchDataReplacesAllData(): void
    {
        $context = new BatchContext([], ['old' => true]);
        $context->setBatchData(['new' => 42]);

        $this->assertSame(['new' => 42], $context->getBatchData());
    }

    public function testMergeBatchDataMergesIntoExisting(): void
    {
        $context = new BatchContext([], ['a' => 1]);
        $context->mergeBatchData(['b' => 2]);

        $this->assertSame(['a' => 1, 'b' => 2], $context->getBatchData());
    }

    public function testGetBatchDataValueReturnsValueForKey(): void
    {
        $context = new BatchContext([], ['x' => 'found']);

        $this->assertSame('found', $context->getBatchDataValue('x'));
    }

    public function testGetBatchDataValueReturnsDefaultWhenKeyNotFound(): void
    {
        $context = new BatchContext([], []);

        $this->assertNull($context->getBatchDataValue('missing'));
        $this->assertSame(99, $context->getBatchDataValue('missing', 99));
    }

    public function testSetBatchDataValueSetsSingleKey(): void
    {
        $context = new BatchContext([], []);
        $context->setBatchDataValue('status', 'active');

        $this->assertSame('active', $context->getBatchDataValue('status'));
    }

    public function testShouldContinueBatchDefaultsToTrue(): void
    {
        $context = new BatchContext([]);
        $this->assertTrue($context->shouldContinueBatch());
    }

    public function testSetContinueBatchChangesState(): void
    {
        $context = new BatchContext([]);
        $context->setContinueBatch(false);
        $this->assertFalse($context->shouldContinueBatch());

        $context->setContinueBatch(true);
        $this->assertTrue($context->shouldContinueBatch());
    }

    public function testStopBatchSetsContinueToFalse(): void
    {
        $context = new BatchContext([]);
        $context->stopBatch();
        $this->assertFalse($context->shouldContinueBatch());
    }
}
