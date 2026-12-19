<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\NameMark;
use App\Core\Logging\ConsoleOutput;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use App\Core\Process\ProcessEnvironment;
use App\Core\Process\ToolOutputExcerpt;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\MediaInfo\Services\MediaInfoCheckProgress;
use App\MediaInfo\Services\MediaInfoSyncRunner;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;

class MediaInfoSyncSystemTask implements ExecutableTask
{
    public function __construct(private readonly CommandRunner $commands) {}

    /** @return Result<null> */
    #[\Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */

    #[\Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $config = $context->getConfig();
        $reporter->emit('running', 10, 'Starting system task: MediaInfo sync.', null, 'info');

        // The child's lines become this run's progress and closing line, so it writes them
        // plain, without the `[INFO]` tag a person at a terminal reads.
        $command = CommandLine::fromPrefix(PhpCliCommand::prefix())
            ->with(dirname(__DIR__, 3) . '/bin/mediainfo-sync.php')
            ->with('--formatting=false');
        $configPaths = !empty($config['target_paths']) && is_array($config['target_paths'])
            ? array_values(array_filter(array_map(static fn(mixed $p): string => trim(Cast::toString($p)), $config['target_paths']), static fn(string $p): bool => $p !== ''))
            : $context->getTargetPaths();
        $targetPath = $configPaths[0] ?? '';
        foreach ($configPaths as $dirPath) {
            // `--dir=<path>` is one argument. As a shell string the whole token was
            // escapeshellarg'd together, which is what made a library directory containing
            // `%` or `!` unaddressable on Windows.
            $command = $command->with('--dir=' . $dirPath);
        }

        // The worker runs with its console silenced, as every detached process does, and the
        // child would inherit that and write nothing to the pipe this run reads its lines from.
        $environment = ProcessEnvironment::forChild([ConsoleOutput::ENV_VAR => '0']);
        if ($environment->isFailure()) {
            $reporter->emit('failed', 0, FailedRunLine::of('Reading MediaInfo', 'it read no file', 'Read Missing MediaInfo', $environment), null, 'error');
            return Result::runtimeFailure('MediaInfo sync could not start: ' . ReaderMessage::of($environment))->withCause($environment)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $currentFile = $targetPath !== '' ? $targetPath : null;
        $rawOutput = '';
        // Each stream's text after its last line break, which the next chunk completes. A
        // pipe or a redirect file can hand over half a line, and half a summary must not
        // become the run's closing line.
        $partial = ['', ''];
        // The last line of each stream, which close the run: the summary on stdout, else
        // the last of PHP's own lines on stderr.
        $lastLines = ['', ''];
        $checked = null;

        // CommandRunner reads both streams while the sync runs. Reading them in turn
        // deadlocks against a child that fills stderr first, and on Windows a pipe cannot
        // be made non-blocking, so a read there waits for the child to close its stream.
        $result = $this->commands->runWatched(
            $command,
            null,
            function (string $stdout, string $stderr) use ($reporter, $currentFile, &$rawOutput, &$partial, &$lastLines, &$checked): void {
                $rawOutput .= $stdout . $stderr;
                $this->report($reporter, self::completeLines($partial[0], $stdout), 'info', $currentFile, $lastLines[0], $checked);
                $this->report($reporter, self::completeLines($partial[1], $stderr), 'warning', $currentFile, $lastLines[1], $checked);
            },
            static fn(): bool => $reporter->isCancelRequested(),
            $environment->getValue(),
        );
        // A child that ends without a final line break leaves its last line here.
        $this->report($reporter, [$partial[0]], 'info', $currentFile, $lastLines[0], $checked);
        $this->report($reporter, [$partial[1]], 'warning', $currentFile, $lastLines[1], $checked);
        $exitCode = $this->commands->returnCode();
        $timedOut = $this->commands->timedOut();
        $failureOutput = $rawOutput !== '' ? $rawOutput : $this->commands->output();
        $this->commands->clearOutput();

        // By status rather than isNoOp(), whose type assertion would leave the failure
        // check below looking unreachable to static analysis.
        if ($result->getStatus() === ResultStatus::NoOp) {
            $canceled = $checked === null
                ? 'MediaInfo sync canceled by user.'
                : sprintf('MediaInfo sync canceled by user after checking %s.', MediaInfoCheckProgress::checkedOf($checked[0], $checked[1]));
            $reporter->emit('canceled', 100, $canceled, $currentFile, 'info', ['raw_output' => $rawOutput]);
            return Result::noOp('Canceled by user.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class))->withCause($result);
        }

        if ($timedOut) {
            $reporter->emit('failed', 0, 'MediaInfo sync stopped at the run time limit.', $currentFile, 'error');
            return Result::runtimeFailure('MediaInfo sync stopped at the run time limit.')->withCategory(LogCategory::forClass(self::class))->withCause($result);
        }

        if ($result->isFailure()) {
            $reporter->emit('failed', 0, FailedRunLine::of('Reading MediaInfo', 'it stopped before it finished', 'Read Missing MediaInfo', $result), null, 'error', ['raw_output' => $failureOutput]);
            return Result::commandFailure(ToolOutputExcerpt::failureMessage('MediaInfo sync', $exitCode, $failureOutput))
                ->withCategory(LogCategory::forClass(self::class))
                ->withCause($result);
        }

        // This emit is non-terminal, so it does not race the worker's single closing event.
        // It exists only to push the subprocess's captured output one last time.
        $message = $lastLines[0] !== '' ? $lastLines[0] : ($lastLines[1] !== '' ? $lastLines[1] : NameMark::fromStars('*Read Missing MediaInfo* finished.'));
        $reporter->emit('running', 99, $message, null, 'info', ['raw_output' => $rawOutput]);
        $outcome = self::outcome($message);

        return Result::successWithObject($outcome, $outcome->terminalMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The run's outcome from the sync's closing line: the files whose MediaInfo it read of those it
     * looked at, which the results bar shows, and in the line under the task's name only the files
     * that went away before they were reached. A closing line the sync did not write in its own
     * words, such as PHP's last warning, stays the line whole with no count.
     */
    public static function outcome(string $closingLine): SystemTaskOutcome
    {
        $counts = MediaInfoSyncRunner::closingCounts($closingLine);
        if ($counts === null) {
            return new SystemTaskOutcome($closingLine);
        }
        $gone = match (true) {
            $counts['gone'] === 1 => 'One was replaced or removed before Tabularr reached it.',
            $counts['gone'] > 1   => CountFormatter::format($counts['gone']) . ' were replaced or removed before Tabularr reached them.',
            default               => '',
        };

        return new SystemTaskOutcome($gone, withErrors: $counts['failed'] > 0, count: new SystemTaskCount($counts['refreshed'], $counts['processed'], 'file', 'files', 'read', $counts['failed']));
    }

    /**
     * The whole lines `$chunk` completes, with `$partial` before it, and what follows the
     * last line break left in `$partial`.
     *
     * @return list<string>
     */
    private static function completeLines(string &$partial, string $chunk): array
    {
        if ($chunk === '') {
            return [];
        }
        $lines = preg_split('/\r\n|\n|\r/', $partial . $chunk) ?: [];
        $partial = (string) array_pop($lines);

        return $lines;
    }

    /**
     * Moves the bar by the last "Checked" line among `$lines`, and shows the last line that
     * holds text as the run's progress. A chunk of blank lines shows nothing.
     *
     * @param list<string> $lines
     * @param array{0: int, 1: int}|null $checked The last checked and total counts the child named.
     */
    private function report(TaskProgressReporter $reporter, array $lines, string $level, ?string $currentFile, string &$lastLine, ?array &$checked): void
    {
        $shown = '';
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $checked = MediaInfoCheckProgress::counts($line) ?? $checked;
            $shown = $line;
        }
        if ($shown === '') {
            return;
        }
        $lastLine = $shown;
        if ($checked !== null) {
            $reporter->systemCount($checked[0], $checked[1]);
        }
        $percent = $checked === null ? MediaInfoTaskProgress::FIRST_PERCENT : MediaInfoTaskProgress::percent($checked[0], $checked[1]);
        $reporter->emit('running', $percent, $shown, $currentFile, $level);
    }
}
