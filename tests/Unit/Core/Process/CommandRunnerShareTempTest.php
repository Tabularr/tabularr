<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\WriteProbeResult;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * Pins that a command runs while `is_writable()` answers no for its scratch folder, as PHP on
 * Windows answers for a Temp Directory on an SMB share that takes writes.
 *
 * Windows only, because only the Windows arm writes its output to files there.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommandRunnerShareTempTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;

    protected function setUp(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('The POSIX arm uses pipes and never opens a redirect file.');
        }
        require_once dirname(__DIR__, 3) . '/Support/Files/IsWritableSaysNo.php';
        $this->tempRoot = $this->createTemporaryDirectory('command-runner-share') . '/share';
    }

    /** Both arms, run() and runWithTimeout(), start the command in a folder that takes writes. */
    public function testACommandRunsWhenIsWritableWronglySaysNo(): void
    {
        $runner = $this->runner($this->tempRoot);
        mkdir($this->tempRoot . '/scratch-share', 0777, true);
        self::assertFalse(\App\Core\Process\is_writable($this->tempRoot . '/scratch-share'), 'the arrange step answers as the share does');

        self::assertTrue($runner->runWithTimeout($this->php('echo "ran";'), 30)->isSuccess(), $runner->output());
        self::assertStringContainsString('ran', $runner->output());
        self::assertTrue($runner->run($this->php('echo "ran again";'))->isSuccess(), $runner->output());
        self::assertSame([], glob($this->tempRoot . '/scratch-share/command-*') ?: [], 'no redirect file is left');
    }

    /** A folder that refuses the write is still named as the cause, through the probe that tried it. */
    public function testAFolderThatRefusesTheWriteIsStillNamed(): void
    {
        file_put_contents($this->tempRoot . '-file', 'a file where the root belongs');
        $runner = $this->runner($this->tempRoot . '-file');

        $result = $runner->runWithTimeout($this->php('exit(0);'), 30);

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('temp_dir', $runner->output());
        self::assertStringNotContainsString('Failed to start', $runner->output());
    }

    /**
     * A command refused for its scratch folder never ran, so no caller reads its exit code as
     * the program's answer about a file. Check Video Truncation read the missing frame of such
     * a run as a file that is likely truncated.
     */
    public function testACommandRefusedForItsFolderDidNotRun(): void
    {
        file_put_contents($this->tempRoot . '-file', 'a file where the root belongs');
        $uncreatable = $this->runner($this->tempRoot . '-file');
        $refusing = $this->runner($this->tempRoot, new class extends DirectoryWriteProbe {
            public function probe(string $directory, bool $requireOwnership = false): WriteProbeResult
            {
                return WriteProbeResult::notWritable('refused', 0);
            }
        });
        $missing = CommandLine::fromPrefix([$this->tempRoot . '/no-such-tool.exe']);

        foreach ([[$uncreatable, $this->php('exit(0);')], [$refusing, $missing]] as [$runner, $command]) {
            self::assertTrue($runner->runWithTimeout($command, 30)->isCommandFailure());
            self::assertStringContainsString('temp_dir', $runner->output());
            self::assertFalse($runner->programRan(), 'runWithTimeout: ' . $runner->output());
            self::assertTrue($runner->run($command)->isCommandFailure());
            self::assertStringContainsString('temp_dir', $runner->output());
            self::assertFalse($runner->programRan(), 'run: ' . $runner->output());
        }
    }

    private function runner(string $root, DirectoryWriteProbe $probe = new DirectoryWriteProbe()): CommandRunner
    {
        return new CommandRunner(
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(LoggerInterface::class),
            ToolAvailabilityFactory::configured(),
            TempPathProviderFactory::under($root, 'share'),
            new \Tests\Support\Process\NoCommandDeadline(),
            $probe,
        );
    }

    private function php(string $code): CommandLine
    {
        return CommandLine::fromPrefix(PhpCliCommand::prefix())->with('-r', $code);
    }
}
