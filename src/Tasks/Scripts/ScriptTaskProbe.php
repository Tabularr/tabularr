<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Config\SettingsRegistry;
use App\Core\DataFolder\HandFilledFolder;
use App\Core\Logging\ConsoleOutput;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use App\Core\Process\ProcessEnvironment;
use App\Core\Utils\MonotonicClock;

/**
 * Probes one script task file in a child process of its own and reads back its answer.
 *
 * The child is `bin/script-task-probe.php <file name>`, which prints {@see STARTED} once the app
 * has started in it and the answer as its last line of output. After that mark, a child that ends
 * without an answer, exits nonzero or runs past
 * {@see SettingsRegistry::SCRIPT_TASK_PROBE_TIMEOUT_SECONDS} is the file's error, with PHP's own
 * error line when the output holds one and the tail of what it printed otherwise. One broken file
 * then costs only its own answer. A child that never prints the mark has not read the file, so it
 * says nothing about the file and the check fails without an answer.
 */
class ScriptTaskProbe
{
    /** The child that checks one file. */
    public const string SCRIPT = __DIR__ . '/../../../bin/script-task-probe.php';

    /** The next step for a file the app's account cannot read, after the read failure. */
    public const string UNREADABLE = 'Give the account Tabularr runs as permission to read it.';

    /** The line the child prints once the app has started in it, before it looks at the file. */
    public const string STARTED = '[script-task-probe started]';

    /** How much of a failed child's output an error carries, in characters. */
    private const int TAIL_LENGTH = 1500;

    /**
     * @param string $script The child to run, {@see SCRIPT} outside a test.
     * @param int $timeoutSeconds How long the child may run once started before the file is answered as not loading.
     * @param int $startSeconds How long the app may take to start in the child.
     */
    public function __construct(
        private readonly CommandRunner $commandRunner,
        private readonly LoggerInterface $logger,
        private readonly MonotonicClock $clock,
        private readonly string $script = self::SCRIPT,
        private readonly int $timeoutSeconds = SettingsRegistry::SCRIPT_TASK_PROBE_TIMEOUT_SECONDS,
        private readonly int $startSeconds = SettingsRegistry::SCRIPT_TASK_PROBE_START_SECONDS,
    ) {}

    /**
     * The answer for the file named $fileName in $folder, or a failure when the app could not
     * start in the child, which leaves the file without an answer of this check.
     *
     * @return Result<ScriptTaskProbeAnswer>
     */
    public function probe(HandFilledFolder $folder, string $fileName): Result
    {
        $fingerprint = $folder->fingerprint($fileName);
        if ($fingerprint->isFailure()) {
            return self::answered(ScriptTaskProbeAnswer::refused($fileName, null, $fingerprint->getMessage() . ' ' . self::UNREADABLE));
        }
        $sha256 = $fingerprint->getValue();

        $command = CommandLine::fromPrefix(PhpCliCommand::prefix())->with($this->script, $fileName);
        // The child's stdout carries its answer, which it writes itself, and PHP's own error
        // line, which PHP writes. Its console stays off so log lines never sit beside them.
        $environment = ProcessEnvironment::forChild([ConsoleOutput::ENV_VAR => '1']);
        if ($environment->isFailure()) {
            return self::unchecked($fileName, $environment->getMessage());
        }

        $watch = new ScriptTaskProbeWatch($this->timeoutSeconds);
        $run = $this->commandRunner->runWatched(
            $command,
            $this->startSeconds + $this->timeoutSeconds,
            function (string $stdout) use ($watch): void {
                $watch->printed($stdout, $this->clock->now());
            },
            fn(): bool => $watch->runsPastItsTime($this->clock->now()),
            $environment->getValue(),
        );
        $stdout = $this->commandRunner->stdout();
        $output = str_replace(self::STARTED, '', $this->commandRunner->output());
        $timedOut = $this->commandRunner->timedOut();
        $exitCode = $this->commandRunner->returnCode();
        $this->commandRunner->clearOutput();

        $answer = $run->isSuccess() ? $this->lastAnswer($stdout) : null;
        if ($answer !== null && $answer->fileName === $fileName) {
            $this->logger->debug('Probed ' . LogText::name($fileName) . ': ' . ($answer->error ?? 'accepted') . '.', LogCategory::forClass(self::class));
            return self::answered($answer);
        }

        if (!$watch->hasStarted()) {
            $reason = match (true) {
                $timedOut => 'Tabularr did not start within ' . ($this->startSeconds + $this->timeoutSeconds) . ' s.',
                $run->isFailure() => $run->getMessage(),
                default => 'Tabularr ended before it read the file.',
            };

            return self::unchecked($fileName, $reason);
        }

        $reason = match (true) {
            $watch->ranPastItsTime() || $timedOut => 'did not answer within ' . $this->timeoutSeconds . ' s',
            $exitCode !== 0 => 'stopped the check with exit code ' . $exitCode,
            default => 'ended the check without an answer',
        };
        $detail = self::phpError($output) ?? $this->tail($output);
        $error = $fileName . ' ' . $reason . '.' . ($detail === '' ? '' : "\n" . $detail);
        $this->logger->warning('Probed ' . LogText::name($fileName) . ': ' . $error, LogCategory::forClass(self::class));

        return self::answered(ScriptTaskProbeAnswer::refused($fileName, $sha256, $error));
    }

    /** @return Result<ScriptTaskProbeAnswer> */
    private static function answered(ScriptTaskProbeAnswer $answer): Result
    {
        return Result::successWithObject($answer, 'Checked ' . LogText::name($answer->fileName) . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<ScriptTaskProbeAnswer> */
    private static function unchecked(string $fileName, string $reason): Result
    {
        /** @var Result<ScriptTaskProbeAnswer> $failure */
        $failure = Result::commandFailure('Could not check ' . LogText::name($fileName) . ': ' . $reason)
            ->withCategory(LogCategory::forClass(self::class));

        return $failure;
    }

    /**
     * PHP's own line for the error that ended the child, such as "Fatal error: Declaration of …
     * on line 31", or null when the output holds none. The child prints that line more than once,
     * each copy followed by the probe's own stack trace, which says nothing about the script.
     */
    public static function phpError(string $output): ?string
    {
        if (preg_match('/^(?:PHP )?((?:Fatal|Parse) error):\s+(\S.*?)\s*$/m', $output, $match) !== 1) {
            return null;
        }

        return $match[1] . ': ' . $match[2];
    }

    /** The end of the child's output, cut at a line break so no line starts midway. */
    private function tail(string $output): string
    {
        $output = trim($output);
        if (mb_strlen($output) <= self::TAIL_LENGTH) {
            return $output;
        }
        $tail = mb_substr($output, -self::TAIL_LENGTH);
        $break = strpos($tail, "
");

        return trim($break === false ? $tail : substr($tail, $break + 1));
    }

    /**
     * The last line of the child's output that is an answer. The child's log lines share its
     * output, and a shutdown hook may log after the answer.
     */
    private function lastAnswer(string $stdout): ?ScriptTaskProbeAnswer
    {
        $lines = preg_split('/\R/', $stdout) ?: [];
        foreach (array_reverse($lines) as $line) {
            if (str_starts_with($line, '{')) {
                $answer = ScriptTaskProbeAnswer::fromJson($line);
                if ($answer !== null) {
                    return $answer;
                }
            }
        }

        return null;
    }
}
