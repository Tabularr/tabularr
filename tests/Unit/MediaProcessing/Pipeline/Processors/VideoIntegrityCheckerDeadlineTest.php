<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\IntegrityCheckOptions;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\VideoIntegrityChecker;
use App\Tasks\Execution\TaskDeadline;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\ClockHeldUntilFile;
use Tests\Support\Process\StderrFlood;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/** Exercises integrity decoding with the same deadline used by every file command. */
final class VideoIntegrityCheckerDeadlineTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The file deadline and the runner read one clock that holds still until the decoder has
     * started, so the one-second limit runs on the decoder rather than on this worker or the
     * decoder's start. A `.cmd` wrapper's PHP grandchild measured up to 2.1 s to its first
     * line beside four parallel suites, and this worker stalled past 1 s before the spawn.
     */
    public function testIntegrityStopsAtTheFileDeadlineAsAnOperationalFailure(): void
    {
        $directory = $this->createTemporaryDirectory('integrity-deadline');
        $script = $directory . '/slow.php';
        $startedFile = $directory . '/started';
        file_put_contents($script, '<?php file_put_contents(__DIR__ . "/started", (string) (hrtime(true) / 1e9)); sleep(20);');
        $executable = StderrFlood::asExecutable($directory, $script);
        $logger = self::createStub(LoggerInterface::class);
        $clock = new ClockHeldUntilFile($startedFile);
        $deadline = new TaskDeadline($clock);
        $deadline->beginBatchRun(0, 1);
        $deadline->beginFile();
        $runner = new CommandRunner($clock, $logger, ToolAvailabilityFactory::configured(['ffmpeg' => $executable]), TempPathProviderFactory::under($directory), $deadline);
        $checker = new VideoIntegrityChecker(
            $logger,
            new ResultHandler($logger),
            $runner,
            ToolPaths::configured(['ffmpeg' => $executable]),
            TempPathProviderFactory::under($directory),
        );
        // On Windows the fixture is a `.cmd` wrapper, so the decoder is the runner's
        // grandchild and holds this directory open unless the deadline ends it too.
        $result = $checker->check(new TaskRunFile($directory . '/movie.mkv'), new IntegrityCheckOptions());
        $returnedAt = hrtime(true) / 1e9;
        self::assertFileExists($startedFile);
        self::assertTrue($result->isRuntimeFailure());
        self::assertTrue($runner->timedOut());
        self::assertLessThan(5.0, $returnedAt - (float) file_get_contents($startedFile), 'the decoder outlived its deadline');
    }
}
