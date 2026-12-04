<?php

declare(strict_types=1);

namespace Tests\Support\Logging;

use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Logging\BatchLogPresenter;
use Tests\Support\RunOptionsFactory;

/**
 * A real {@see BatchLogPresenter} for a test that only has to hand one to a collaborator.
 *
 * The presenter is final, so it cannot be doubled, and it holds the concrete
 * {@see Logger}. This builds one at the Silent threshold with no file sinks, so the code
 * under test prints nothing. A test that asserts on the emitted lines builds its own
 * presenter over a {@see CollectingLogSink} instead.
 */
trait ProvidesBatchLogPresenter
{
    private function silentBatchLogPresenter(?ProcessState $processState = null): BatchLogPresenter
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);

        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );

        return new BatchLogPresenter($logger, $processState ?? self::createStub(ProcessState::class));
    }
}
