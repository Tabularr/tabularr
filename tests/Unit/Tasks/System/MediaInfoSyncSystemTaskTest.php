<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\ConsoleOutput;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Models\ResultSubtype;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\NameMark;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\MediaInfoSyncSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

/**
 * Pins the sync command, streamed progress, and task outcomes without spawning a process.
 * @phpstan-type RunInput array{chunks?: list<array{string, string}>, timedOut?: bool, exitCode?: int, fallback?: string, cancel?: bool, config?: array<string, mixed>, targets?: list<string>}
 * @phpstan-type RunFixture array{result: Result<TaskOutcome|null>, emits: list<array{string, int, string, ?string, string, array<string, mixed>}>, argv: list<string>, timeout: ?int, stops: list<bool>, cleared: bool}
 */
final class MediaInfoSyncSystemTaskTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    /** @var list<array{string, int, string, ?string, string, array<string, mixed>}> */
    private array $emits = [];
    /** @var list<string> */
    private array $argv = [];
    private ?int $timeout = -1;
    /** @var list<bool> */
    private array $stops = [];
    private bool $cleared = false;
    /** @var array<string, string>|null */
    private ?array $environment = null;
    /** @var Result<null> */
    private Result $child;
    /** @var list<array{string, string}> */
    private array $chunks = [];

    public function testValidationAcceptsTheContext(): void
    {
        $task = new MediaInfoSyncSystemTask(self::createStub(CommandRunner::class));
        $result = $task->validate(new TaskExecutionContext(7, TaskKeys::of(MediaInfoSyncSystemTask::class), [], [], null));

        self::assertSame(
            [ResultStatus::Success, 'Input validated.', LogLevel::Debug, 'MediaInfoSyncSystemTask'],
            [$result->getStatus(), $result->getMessage(), $result->getLogLevel(), $result->getCategory()],
        );
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>, list<string>}> */
    public static function pathOptions(): iterable
    {
        yield 'configured paths override context paths' => [
            ['target_paths' => [' C:/Movies 100%! ', '', null, 'C:/Series & shows']],
            ['C:/ignored'],
            ['C:/Movies 100%!', 'C:/Series & shows'],
        ];
        yield 'missing option uses context paths' => [[], ['C:/context one', 'C:/context two'], ['C:/context one', 'C:/context two']];
        yield 'empty option uses context paths' => [['target_paths' => []], ['C:/context'], ['C:/context']];
        yield 'nonarray option uses context paths' => [['target_paths' => 'C:/ignored'], ['C:/context'], ['C:/context']];
        yield 'no targets adds no directory flag' => [[], [], []];
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $targets
     * @param list<string> $expectedPaths
     */
    #[DataProvider('pathOptions')]
    public function testTheCommandPreservesEachSelectedDirectoryAsOneArgument(array $config, array $targets, array $expectedPaths): void
    {
        $run = $this->runTask(Result::success(), ['config' => $config, 'targets' => $targets]);
        $expected = [...PhpCliCommand::prefix(), dirname(__DIR__, 4) . '/bin/mediainfo-sync.php', '--formatting=false'];
        foreach ($expectedPaths as $path) {
            $expected[] = '--dir=' . $path;
        }

        self::assertSame([$expected, null], [$run['argv'], $run['timeout']]);
    }

    public function testFilteredConfiguredPathsUseTheFirstRemainingDirectoryForProgress(): void
    {
        $run = $this->runTask(Result::success(), [
            'config' => ['target_paths' => ['blank' => '', 7 => ' C:/selected ', 21 => 'C:/second']],
            'targets' => ['C:/ignored'],
            'chunks' => [['selected', '']],
        ]);

        self::assertSame(['running', 20, 'selected', 'C:/selected', 'info', []], $run['emits'][1]);
    }

    public function testSuccessWithoutOutputReturnsTheFallbackOutcomeAndClearsCapturedOutput(): void
    {
        $child = Result::success();
        $run = $this->runTask($child);

        self::assertSame(
            [ResultStatus::Success, null, NameMark::fromStars('*Read Missing MediaInfo* finished.'), 'MediaInfoSyncSystemTask', false, [SystemTaskOutcome::class, NameMark::fromStars('*Read Missing MediaInfo* finished.')]],
            $this->outcome($run['result'], $child),
        );
        self::assertSame([
            ['running', 10, 'Starting system task: MediaInfo sync.', null, 'info', []],
            ['running', 99, NameMark::fromStars('*Read Missing MediaInfo* finished.'), null, 'info', ['raw_output' => '']],
        ], $run['emits']);
        self::assertTrue($run['cleared']);
    }

    public function testProgressUsesTheLastNonblankLineOfEachStreamAndPreservesRawBytes(): void
    {
        $child = Result::success();
        $chunks = [["first\r\n latest stdout \r\n", "warning one\r latest warning \r"], ['', ''], [" \r\n ", ''], ["finished\n", '']];
        $run = $this->runTask($child, ['chunks' => $chunks, 'targets' => ['C:/library']]);

        self::assertSame([
            ['running', 10, 'Starting system task: MediaInfo sync.', null, 'info', []],
            ['running', 20, 'latest stdout', 'C:/library', 'info', []],
            ['running', 20, 'latest warning', 'C:/library', 'warning', []],
            ['running', 20, 'finished', 'C:/library', 'info', []],
            ['running', 99, 'finished', null, 'info', ['raw_output' => implode('', array_map(static fn(array $chunk): string => $chunk[0] . $chunk[1], $chunks))]],
        ], $run['emits']);
        self::assertSame(
            [ResultStatus::Success, null, 'finished', 'MediaInfoSyncSystemTask', false, [SystemTaskOutcome::class, 'finished']],
            $this->outcome($run['result'], $child),
        );
    }

    /**
     * The run closes on the child's last stdout line, which is its summary, and only a child
     * that wrote nothing to stdout closes on its last stderr line. A blank line closes on
     * nothing.
     */
    public function testTheRunClosesOnTheLastStdoutLineElseTheLastStderrLine(): void
    {
        $stderrOnly = $this->runTask(Result::success(), ['chunks' => [['', "warning\n"], ['', '']]]);
        $summary = $this->runTask(Result::success(), ['chunks' => [["done\n", ''], ['', "PHP Deprecated: late\n \r\n "]]]);

        self::assertSame([
            ['running', 99, 'warning', null, 'info', ['raw_output' => "warning\n"]],
            ['running', 99, 'done', null, 'info', ['raw_output' => "done\nPHP Deprecated: late\n \r\n "]],
        ], [end($stderrOnly['emits']), end($summary['emits'])]);
    }

    /**
     * A chunk can end partway through a line. The half is held until the rest arrives, so
     * the bar never reads half a count and the run never closes on half its summary.
     */
    public function testALineSplitAcrossChunksIsReadWhole(): void
    {
        $run = $this->runTask(Result::success(), ['chunks' => [
            ['Checked 1,0', ''],
            ["00 of 10,000 files.\nMediaInfo sync comp", ''],
            ["lete: processed 10,000 files.\n", ''],
        ]]);

        self::assertSame([
            ['running', 10, 'Starting system task: MediaInfo sync.', null, 'info', []],
            ['running', 27, 'Checked 1,000 of 10,000 files.', null, 'info', []],
            ['running', 27, 'MediaInfo sync complete: processed 10,000 files.', null, 'info', []],
            ['running', 99, 'MediaInfo sync complete: processed 10,000 files.', null, 'info', ['raw_output' => "Checked 1,000 of 10,000 files.\nMediaInfo sync complete: processed 10,000 files.\n"]],
        ], $run['emits']);
    }

    /** A child that ends without a line break still has its last line read. */
    public function testALastLineWithoutABreakClosesTheRun(): void
    {
        $run = $this->runTask(Result::success(), ['chunks' => [["Checked 2 of 4 files.\nMediaInfo sync complete: processed 4 files.", '']]]);

        self::assertSame([
            ['running', 57, 'Checked 2 of 4 files.', null, 'info', []],
            ['running', 57, 'MediaInfo sync complete: processed 4 files.', null, 'info', []],
            ['running', 99, 'MediaInfo sync complete: processed 4 files.', null, 'info', ['raw_output' => "Checked 2 of 4 files.\nMediaInfo sync complete: processed 4 files."]],
        ], array_slice($run['emits'], 1));
    }

    /**
     * The bar moves by the child's "Checked" lines alone, and every other line keeps it where
     * the last one put it, so a long sync neither stands still nor cycles.
     */
    public function testProgressFollowsTheChildsCheckedLines(): void
    {
        $run = $this->runTask(Result::success(), ['chunks' => [
            ["Checked 1,000 of 10,000 files.\n", ''],
            ['', "a warning\n"],
            ["Checked 5,000 of 10,000 files.\nanother line\n", ''],
            ["Checked 10,000 of 10,000 files.\n", ''],
        ]]);

        self::assertSame([
            ['running', 27, 'Checked 1,000 of 10,000 files.', null, 'info', []],
            ['running', 27, 'a warning', null, 'warning', []],
            ['running', 57, 'another line', null, 'info', []],
            ['running', 95, 'Checked 10,000 of 10,000 files.', null, 'info', []],
        ], array_slice($run['emits'], 1, 4));
    }

    /**
     * The worker runs with its console silenced, and a child that inherited that wrote no line
     * to the pipe, so the run showed no progress and closed on its fallback line. The child is
     * given its console back, and keeps the rest of the worker's environment.
     */
    public function testTheChildWritesToItsConsoleUnderASilencedWorker(): void
    {
        $previous = getenv(ConsoleOutput::ENV_VAR);
        putenv(ConsoleOutput::ENV_VAR . '=1');
        putenv('MEDIAINFO_SYNC_TEST_MARK=kept');
        try {
            $this->runTask(Result::success());
        } finally {
            putenv($previous === false ? ConsoleOutput::ENV_VAR : ConsoleOutput::ENV_VAR . '=' . $previous);
            putenv('MEDIAINFO_SYNC_TEST_MARK');
        }

        self::assertSame(
            ['0', 'kept'],
            [$this->environment[ConsoleOutput::ENV_VAR] ?? null, $this->environment['MEDIAINFO_SYNC_TEST_MARK'] ?? null],
        );
    }

    /** @return iterable<string, array{list<array{string, string}>, string, string}> */
    public static function failedOutput(): iterable
    {
        yield 'streamed output wins' => [[["out\n", "err\n"]], "out\nerr\n", "MediaInfo sync failed with exit code 17: err\nout"];
        yield 'runner output fills an empty stream' => [[], 'runner failure', 'MediaInfo sync failed with exit code 17: runner failure'];
    }

    /** @param list<array{string, string}> $chunks */
    #[DataProvider('failedOutput')]
    public function testANonzeroExitReturnsACommandFailureWithItsOutput(array $chunks, string $expectedOutput, string $expectedMessage): void
    {
        $child = Result::commandFailure('Child failed.');
        $run = $this->runTask($child, ['chunks' => $chunks, 'exitCode' => 17, 'fallback' => 'runner failure']);

        self::assertSame(
            [ResultStatus::Failure, ResultSubtype::CommandFailure, $expectedMessage, 'MediaInfoSyncSystemTask', true, null],
            $this->outcome($run['result'], $child),
        );
        self::assertSame(
            ['failed', 0, NameMark::fromStars('Reading MediaInfo failed, so it stopped before it finished. The run\'s *Run Info* says why.'), null, 'error', ['raw_output' => $expectedOutput]],
            end($run['emits']),
        );
    }

    public function testATimeoutReturnsARuntimeFailureBeforeTheCommandFailureBranch(): void
    {
        $child = Result::commandFailure('Deadline reached.');
        $run = $this->runTask($child, ['timedOut' => true, 'exitCode' => 9, 'targets' => ['C:/library']]);

        self::assertSame(
            [ResultStatus::Failure, ResultSubtype::RuntimeFailure, 'MediaInfo sync stopped at the run time limit.', 'MediaInfoSyncSystemTask', true, null],
            $this->outcome($run['result'], $child),
        );
        self::assertSame(
            ['failed', 0, 'MediaInfo sync stopped at the run time limit.', 'C:/library', 'error', []],
            end($run['emits']),
        );
    }

    public function testCancellationUsesTheLiveReporterAndTakesPrecedenceOverTimeout(): void
    {
        $child = Result::noOp('Runner canceled.');
        $run = $this->runTask($child, ['chunks' => [["partial\n", '']], 'timedOut' => true, 'cancel' => true, 'targets' => ['C:/library']]);

        self::assertSame([false, true], $run['stops']);
        self::assertSame(\App\Core\Models\LogLevel::Info, $run['result']->getLogLevel());
        self::assertSame(
            [ResultStatus::NoOp, null, 'Canceled by user.', 'MediaInfoSyncSystemTask', true, null],
            $this->outcome($run['result'], $child),
        );
        self::assertSame(
            ['canceled', 100, 'MediaInfo sync canceled by user.', 'C:/library', 'info', ['raw_output' => "partial\n"]],
            end($run['emits']),
        );
    }

    /** A sync stopped partway says how many files it had checked of how many. */
    public function testACanceledRunSaysHowFarItGot(): void
    {
        $run = $this->runTask(Result::noOp('Runner canceled.'), ['chunks' => [["Checked 5,000 of 10,000 files.\n", '']], 'cancel' => true]);

        self::assertSame(
            ['canceled', 100, 'MediaInfo sync canceled by user after checking 5,000 of 10,000 files.', null, 'info', ['raw_output' => "Checked 5,000 of 10,000 files.\n"]],
            end($run['emits']),
        );
    }

    /**
     * @param Result<TaskOutcome|null> $result
     * @param Result<null> $child
     * @return array{ResultStatus, ?ResultSubtype, string, ?string, bool, ?array{class-string<SystemTaskOutcome>, string}}
     */
    private function outcome(Result $result, Result $child): array
    {
        $value = $result->isSuccess() ? $result->getValue() : null;

        return [$result->getStatus(), $result->getSubtype(), $result->getMessage(), $result->getCategory(), $result->getCause() === $child,
            $value instanceof SystemTaskOutcome ? [SystemTaskOutcome::class, $value->terminalMessage()] : null];
    }

    /**
     * @param Result<null> $child
     * @param RunInput $input
     * @return RunFixture
     */
    private function runTask(Result $child, array $input = []): array
    {
        $chunks = $input['chunks'] ?? [];
        $timedOut = $input['timedOut'] ?? false;
        $exitCode = $input['exitCode'] ?? 0;
        $fallback = $input['fallback'] ?? '';
        $cancel = $input['cancel'] ?? false;
        $config = $input['config'] ?? [];
        $targets = $input['targets'] ?? [];
        $this->emits = [];
        $this->argv = [];
        $this->timeout = -1;
        $this->stops = [];
        $this->cleared = false;
        $this->child = $child;
        $this->chunks = $chunks;
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturn(false, $cancel);
        $reporter->method('emit')->willReturnCallback($this->recordProgress(...));
        $runner = self::createStub(CommandRunner::class);
        $runner->method('returnCode')->willReturn($exitCode);
        $runner->method('timedOut')->willReturn($timedOut);
        $runner->method('output')->willReturn($fallback);
        $runner->method('clearOutput')->willReturnCallback(function (): void {
            $this->cleared = true;
        });
        $runner->method('runWatched')->willReturnCallback($this->watch(...));
        $context = new TaskExecutionContext(7, TaskKeys::of(MediaInfoSyncSystemTask::class), $config, $targets, null);

        $result = (new MediaInfoSyncSystemTask($runner))->execute($context, $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        return ['result' => $result,
            'emits' => $this->emits, 'argv' => $this->argv, 'timeout' => $this->timeout, 'stops' => $this->stops, 'cleared' => $this->cleared];
    }

    /** @param array<string, mixed> $extra */
    private function recordProgress(string $status, int $percent, string $message, ?string $currentFile = null, string $logLevel = 'info', array $extra = []): void
    {
        $this->emits[] = [$status, $percent, $message, $currentFile, $logLevel, $extra];
    }

    /**
     * @param \Closure(string, string): void $onOutput
     * @param \Closure(): bool $shouldStop
     * @param array<string, string>|null $environment
     * @return Result<null>
     */
    private function watch(CommandLine $command, ?int $timeoutSeconds, \Closure $onOutput, \Closure $shouldStop, ?array $environment = null): Result
    {
        $this->environment = $environment;
        $this->argv = $command->argv();
        $this->timeout = $timeoutSeconds;
        $this->stops = [$shouldStop(), $shouldStop()];
        foreach ($this->chunks as [$stdout, $stderr]) {
            $onOutput($stdout, $stderr);
        }

        return $this->child;
    }
}
