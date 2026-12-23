<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Models\FileStop;
use App\Core\Models\LogLevel;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStop;
use App\Core\Process\CommandDeadline;
use App\Core\Process\CommandLine;
use App\Core\Process\ConcurrentCommands;
use App\Core\Process\PhpCliCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Runs real programs side by side, with and without a time limit over them. */
final class ConcurrentCommandsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{WorkStop, LogLevel}> */
    public static function stops(): iterable
    {
        yield 'the limit per run' => [RunStop::TimeLimit, LogLevel::Info];
        yield 'the limit per file' => [FileStop::TimeLimit, LogLevel::Error];
    }

    /**
     * A time limit that passes ends every program that runs, starts none of the others, and gives the
     * failure the limit as its reason, as {@see \App\Core\Process\CommandRunner} does for one program.
     */
    #[DataProvider('stops')]
    public function testATimeLimitEndsEveryProgramAndStartsNoOther(WorkStop $stop, LogLevel $level): void
    {
        $folder = $this->createTemporaryDirectory('side-by-side');
        $runs = [];
        foreach ([0, 1, 2] as $number) {
            $code = 'file_put_contents(' . var_export($folder . '/started' . $number, true) . ', "1");'
                . ' for ($i = 0; $i < 300 && !is_file(' . var_export($folder . '/end', true) . '); $i++) { usleep(50000); }'
                . ' file_put_contents(' . var_export($folder . '/finished' . $number, true) . ', "1");';
            $runs[] = ['command' => self::php($code), 'output' => $folder . '/out' . $number];
        }
        $deadline = self::createStub(CommandDeadline::class);
        $deadline->method('secondsLeft')->willReturnCallback(static fn(): float => is_file($folder . '/started0') && is_file($folder . '/started1') ? 0.0 : 60.0);
        $deadline->method('nextStop')->willReturn($stop);

        try {
            $ran = (new ConcurrentCommands($deadline))->run($runs, 2);

            self::assertTrue($ran->isCommandFailure());
            self::assertSame($stop, $ran->getFailureReason());
            self::assertSame($level, $ran->getLogLevel());
            self::assertFileDoesNotExist($folder . '/started2');
            usleep(300_000);
            self::assertFileDoesNotExist($folder . '/finished0');
            self::assertFileDoesNotExist($folder . '/finished1');
        } finally {
            touch($folder . '/end');
            usleep(300_000);
        }
    }

    public function testALimitThatHasPassedStartsNothing(): void
    {
        $folder = $this->createTemporaryDirectory('side-by-side-late');
        $deadline = self::createStub(CommandDeadline::class);
        $deadline->method('secondsLeft')->willReturn(0.0);
        $deadline->method('nextStop')->willReturn(RunStop::TimeLimit);

        $ran = (new ConcurrentCommands($deadline))->run([['command' => self::php('touch(' . var_export($folder . '/started', true) . ');'), 'output' => $folder . '/out']], 2);

        self::assertTrue($ran->isFailure());
        self::assertSame(RunStop::TimeLimit, $ran->getFailureReason());
        self::assertFileDoesNotExist($folder . '/started');
    }

    /** Every program ends by itself without a limit, and each exit code stands in its program's place. */
    public function testWithoutALimitEachProgramsExitCodeStandsInItsPlace(): void
    {
        $folder = $this->createTemporaryDirectory('side-by-side-codes');
        $runs = array_map(static fn(int $code): array => ['command' => self::php('usleep(' . (3 - $code) * 50_000 . '); exit(' . $code . ');'), 'output' => $folder . '/out' . $code], [0, 1, 2]);

        $ran = (new ConcurrentCommands(new NoCommandDeadline()))->run($runs, 2);

        self::assertTrue($ran->isSuccess());
        self::assertSame([0, 1, 2], $ran->getValue());
    }

    private static function php(string $code): CommandLine
    {
        return CommandLine::fromPrefix(PhpCliCommand::prefix())->with('-r', $code);
    }
}
