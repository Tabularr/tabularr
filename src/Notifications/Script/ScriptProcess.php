<?php

declare(strict_types=1);

namespace App\Notifications\Script;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\PosixStop;
use App\Core\Process\ProcessEnvironment;
use App\Core\Process\ToolDataOutput;
use App\Core\Process\ToolOutputExcerpt;
use App\Core\Process\WindowsProcessTree;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\TempPathProvider;
use App\Core\Utils\VisibleText;
use App\Notifications\NotificationProcessRun;

/**
 * Runs one script to its end or its time limit, with files rather than pipes for every stream.
 *
 * Standard input is a file holding the envelope, and standard output and standard error are
 * files read back once the script is gone, so a script that writes much or reads nothing can
 * never block the sender on a full pipe, which a Windows pipe does at 4 KB. Only the tail of
 * each stream is read. Past its limit Windows ends the script's whole process tree, because a
 * `.cmd` runs inside the cmd.exe that started it, and POSIX ends the script alone, as
 * {@see \App\Core\Process\CommandRunner} does.
 */
final class ScriptProcess
{
    /** How much of the end of each stream is read back for the log, in bytes. */
    private const int TAIL_BYTES = 8192;

    /** The first wait between looks at the script, which doubles up to {@see POLL_MICROSECONDS}. */
    private const int FIRST_POLL_MICROSECONDS = 1000;

    /** The longest wait between looks at the script. */
    private const int POLL_MICROSECONDS = 100000;

    /** How long a deleted stream file is retried while Windows still holds it after a kill. */
    private const float RELEASE_SECONDS = 2.0;

    private readonly HostPlatform $platform;

    public function __construct(
        private readonly MonotonicClock $clock,
        private readonly TempPathProvider $tempPaths,
        private readonly LoggerInterface $logger,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * Runs `$command` from `$workingDirectory` with `$input` on standard input and
     * `$variables` added to the environment. `$label` names the script in the result.
     *
     * A failure is a run that could not be set up, such as an unwritable temp folder. A
     * script that would not start, exited nonzero or ran out of time is a run with an error.
     *
     * @param array<string, string> $variables
     * @return Result<NotificationProcessRun>
     */
    public function run(CommandLine $command, string $label, string $workingDirectory, string $input, array $variables, int $timeLimitSeconds): Result
    {
        $environment = ProcessEnvironment::forChild($variables);
        if ($environment->isFailure()) {
            return $environment;
        }

        try {
            $prefix = $this->tempPaths->getProcessTempDir() . '/notification-script-' . bin2hex(random_bytes(8));
        } catch (\Throwable $error) {
            return Result::fileSystemFailure('The temp folder a script needs could not be created: ' . $error->getMessage(), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $paths = ['in' => $prefix . '.in', 'out' => $prefix . '.out', 'err' => $prefix . '.err'];
        if (@file_put_contents($paths['in'], $input) === false) {
            return Result::fileSystemFailure('The event could not be written for ' . LogText::name($label) . ' to read.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        try {
            return Result::successWithObject(
                $this->supervise($command, $label, $workingDirectory, $paths, $environment->getValue(), $timeLimitSeconds),
                'Ran ' . LogText::name($label) . '.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        } finally {
            foreach ($paths as $path) {
                $this->discard($path);
            }
        }
    }

    /**
     * @param array{in: string, out: string, err: string} $paths
     * @param array<string, string> $environment
     */
    private function supervise(CommandLine $command, string $label, string $workingDirectory, array $paths, array $environment, int $timeLimitSeconds): NotificationProcessRun
    {
        $started = $this->clock->now();
        error_clear_last();
        $process = @proc_open(
            $command->argv(),
            [0 => ['file', $paths['in'], 'r'], 1 => ['file', $paths['out'], 'w'], 2 => ['file', $paths['err'], 'w']],
            $pipes,
            $workingDirectory,
            $environment,
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            $reason = (string) preg_replace('/^proc_open\(\): /', '', error_get_last()['message'] ?? 'the system refused it');

            return new NotificationProcessRun(null, $label . ' could not start: ' . rtrim($reason, '.') . '.', $this->elapsedMs($started));
        }

        $exitCode = null;
        $pause = self::FIRST_POLL_MICROSECONDS;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exitCode = (int) $status['exitcode'];
                break;
            }
            if ($this->clock->now() - $started >= $timeLimitSeconds) {
                $this->terminate($process, (int) $status['pid']);
                break;
            }
            usleep($pause);
            $pause = min($pause * 2, self::POLL_MICROSECONDS);
        }
        proc_close($process);
        $durationMs = $this->elapsedMs($started);
        $output = trim(self::tail($paths['out']) . "\n" . self::tail($paths['err']));

        if ($exitCode === null) {
            $lines = ToolOutputExcerpt::lines($output);
            $message = $label . ' ran past its time limit of ' . $timeLimitSeconds . ' s and was ended.';

            return new NotificationProcessRun(null, $lines === [] ? $message : $message . ' ' . implode("\n", $lines), $durationMs);
        }
        if ($exitCode !== 0) {
            return new NotificationProcessRun($exitCode, ToolOutputExcerpt::failureMessage($label, $exitCode, $output), $durationMs);
        }

        return new NotificationProcessRun(0, '', $durationMs);
    }

    /**
     * Ends a script past its limit: its whole tree on Windows, and the script alone with
     * SIGTERM and then SIGKILL on POSIX.
     *
     * @param resource $process
     */
    private function terminate($process, int $pid): void
    {
        if ($this->platform->isWindows()) {
            if (WindowsProcessTree::terminate($pid)) {
                return;
            }
            $this->logger->debug('The tree of script process ' . $pid . ' did not end; ending the script alone.', LogCategory::forClass(self::class));
            proc_terminate($process);

            return;
        }

        PosixStop::end(
            static fn(int $signal): bool => proc_terminate($process, $signal),
            static fn(): bool => proc_get_status($process)['running'],
            $this->clock,
        );
    }

    /**
     * The last {@see TAIL_BYTES} of a stream file as valid UTF-8, or '' when it cannot be read or
     * holds data, such as a picture, which no notification's message quotes.
     */
    private static function tail(string $path): string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return '';
        }
        $size = (int) (@filesize($path) ?: 0);
        if ($size > self::TAIL_BYTES) {
            fseek($handle, $size - self::TAIL_BYTES);
        }
        $tail = (string) @stream_get_contents($handle);
        fclose($handle);

        // A cut through a character, or a script's own bytes, would break the JSON the log is.
        return VisibleText::validUtf8(ToolDataOutput::text($tail) ?? '');
    }

    /** Deletes a stream file, waiting a moment for a tree Windows is still ending. */
    private function discard(string $path): void
    {
        $deadline = $this->clock->now() + self::RELEASE_SECONDS;
        while (is_file($path) && !@unlink($path) && $this->clock->now() < $deadline) {
            usleep(20000);
        }
    }

    private function elapsedMs(float $started): int
    {
        return (int) round(($this->clock->now() - $started) * 1000);
    }
}
