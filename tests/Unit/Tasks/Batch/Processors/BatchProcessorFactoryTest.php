<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\BatchFileDiscoverer;
use App\Tasks\Batch\Processors\BatchItemProcessorFactory;
use App\Tasks\Batch\Processors\BatchProcessor;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Processors\BatchRunReporter;
use App\Tasks\Batch\Processors\GroupCompletionTrackerFactory;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\ProvidesBatchLogPresenter;

final class BatchProcessorFactoryTest extends TestCase
{
    use ProvidesBatchLogPresenter;

    private function makeFactory(): BatchProcessorFactory
    {
        return new BatchProcessorFactory(
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(RunOptions::class),
            self::createStub(LoggerInterface::class),
            self::createStub(BatchFileDiscoverer::class),
            self::createStub(ProcessState::class),
            self::createStub(BatchRunReporter::class),
            self::createStub(GroupCompletionTrackerFactory::class),
            self::createStub(BatchItemProcessorFactory::class),
            new \App\Core\Process\RuntimeProcessContext(),
            $this->silentBatchLogPresenter(),
            new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            self::createStub(\App\MediaServer\Notify\LibraryChangeBroadcaster::class),
            self::createStub(\App\Tasks\Batch\Processors\StoppedSidecarMoves::class),
        );
    }

    public function testCreateReturnsBatchProcessor(): void
    {
        $factory = $this->makeFactory();

        $processor = self::createStub(ProcessorInterface::class);

        $result = $factory->create($processor);

        $this->assertInstanceOf(BatchProcessor::class, $result);
    }

    public function testCreatePassesThroughDifferentProcessorImplementations(): void
    {
        $factory = $this->makeFactory();

        $processor1 = self::createStub(ProcessorInterface::class);
        $processor2 = self::createStub(ProcessorInterface::class);

        $bp1 = $factory->create($processor1);
        $bp2 = $factory->create($processor2);

        $this->assertInstanceOf(BatchProcessor::class, $bp1);
        $this->assertInstanceOf(BatchProcessor::class, $bp2);
        $this->assertNotSame($bp1, $bp2);
    }
}
