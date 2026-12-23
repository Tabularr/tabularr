<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Platform\HostPlatform;
use App\Core\ScriptTaskApi;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\DriveLetterResolver;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\TempPathProvider;

/**
 * Runs an external command to completion and hands back its exit code and combined output.
 *
 * It takes a {@see CommandLine}, an argv list, and passes it to `proc_open()` unrendered.
 * The array form bypasses `cmd.exe` on Windows, so a command line that never meets
 * `cmd.exe` never has to be defended against `%` and `!` expansion, which is what
 * `escapeshellarg()` was destroying media filenames to achieve. {@see CommandLine} has the
 * measurements.
 *
 * With no shell in the loop, shell syntax is not syntax. `2>&1`, `2>NUL`, `|`, `&&` and
 * `$(…)` are ordinary characters and reach the program as literal arguments. Nothing here
 * needs them, because stdout and stderr are already merged into {@see output()}, but a
 * command carried over from the string era must have them removed rather than translated.
 *
 * A media tool's arguments are spawned as {@see CommandLine::spawnArgv()} spells them, so a
 * path past MAX_PATH reaches the tool in the one spelling it opens there, while the log and
 * the caller keep the stored spelling.
 *
 * On POSIX the tool starts with the descriptors it inherited past 2 closed, as
 * {@see posixSpawnArgv()} says.
 */
#[ScriptTaskApi('Runs ffmpeg, mkvmerge, or any tool, under the task\'s deadline.')]
class CommandRunner
{
    /**
     * `bypass_shell` is redundant with the argv form, because PHP already skips `cmd.exe`
     * when `proc_open()` is handed an array. It is passed anyway, since every command built
     * for this class depends on no shell being involved and a reader should not have to
     * know which implementation detail guarantees it. POSIX ignores it.
     */
    private const array PROC_OPTIONS = ['bypass_shell' => true];

    /** The longest a supervised command's loop waits between looks at the child. */
    private const int POLL_MICROSECONDS = 100000;

    /**
     * The first wait, which doubles up to {@see self::POLL_MICROSECONDS}. A tool that ends in
     * a few milliseconds, such as `mkvmerge -J`, is then seen ending within about its own run
     * time rather than a full wait later.
     */
    private const int FIRST_POLL_MICROSECONDS = 1000;

    /** How long a terminated child's redirect files are waited for before they are left to the OS. */
    private const float REDIRECT_RELEASE_SECONDS = 2.0;

    /** How often that wait lists the temp directory. */
    private const int REDIRECT_RELEASE_POLL_MICROSECONDS = 10000;

    private int $returnCode = 1;
    private string $output = '';
    private string $stdout = '';
    private string $stderr = '';

    /** How many bytes the last command wrote to stdout, kept or not. */
    private int $stdoutBytes = 0;
    private string $command = '';
    private ?ExternalTool $tool = null;
    private string $program = '';
    private bool $timedOut = false;
    private bool $outputLimitReached = false;

    /** The signal that ended the last command with a time limit, off Windows. */
    private ?int $signal = null;

    /** Whether the last command stopped short of a process, as {@see programRan()} reads it. */
    private bool $neverSpawned = false;

    /**
     * The exit code the shell reports for a command that was not found, and what this
     * class reports for a command it declined to attempt. The two stay indistinguishable to
     * a caller, because the pre-flight below changes the message and not the outcome.
     */
    private const int EXIT_COMMAND_NOT_FOUND = 127;

    /** The exit code reported for a command the deadline refused to start, as for one it killed. */
    private const int EXIT_NOT_STARTED = -1;

    /** The exit code MKVToolNix reports for a run that completed with warnings. */
    private const int MKVTOOLNIX_WARNINGS = 1;

    /** The exit code a POSIX system reports for a program it found and could not execute. */
    private const int EXIT_NOT_EXECUTABLE = 126;

    /** The highest exit code a program chooses off Windows, where a signal reads past it. */
    private const int EXIT_HIGHEST_OWN = 255;

    /**
     * The top four bits of an NTSTATUS error, which is how Windows reports a program it ended
     * for a crash or a stop, such as 0xC0000005 for an access violation and 0xC000013A for
     * Ctrl+C. Any other code on Windows, a negative one included, is the program's own, so
     * FFmpeg's -22 for a probe that found no frame is a verdict there as 234 is on Linux.
     */
    private const int WINDOWS_ERROR_STATUS = 0xC0000000;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly LoggerInterface $logger,
        private readonly ToolAvailability $toolAvailability,
        private readonly TempPathProvider $tempPaths,
        private readonly CommandDeadline $deadline,
        private readonly DirectoryWriteProbe $writeProbe = new DirectoryWriteProbe(),
        private readonly WindowsPriority $windowsPriority = new WindowsPriority(),
    ) {}

    /**
     * Releases the stored output string to free memory, once the caller is done reading
     * output() after a run().
     */
    public function clearOutput(): void
    {
        $this->forgetOutput();
        $this->command = '';
        $this->tool = null;
        $this->program = '';
        $this->timedOut = false;
        $this->outputLimitReached = false;
        $this->signal = null;
        $this->neverSpawned = false;
    }

    private function forgetOutput(): void
    {
        $this->output = '';
        $this->stdout = '';
        $this->stderr = '';
        $this->stdoutBytes = 0;
    }

    /**
     * Execute a command and store return code/output on this instance.
     *
     * A command that writes more than {@see SettingsRegistry::TOOL_OUTPUT_MAX_BYTES} to stdout is
     * ended and answers a failure, because the output is held in memory. Of stderr the last
     * {@see SettingsRegistry::TOOL_STDERR_KEEP_BYTES} are kept, and a flood of it ends a command
     * only on Windows, where it fills a file.
     *
     * While {@see StopHold} holds a stop back, a stop that comes ends the command, which then answers
     * the no-op of {@see runWatched()}, so the work that started it can put its file right.
     *
     * @param array<string, string>|null $environment
     * @param bool $logDebug Whether to log the command and its output at debug level.
     * @param ?int $timeoutSeconds How long the command may run, or null for as long as the active deadline allows.
     * @param int $maxOutputBytes The stdout past which a command with a time limit is ended.
     * @return Result<null>
     */
    public function run(
        CommandLine $command,
        ?array $environment = null,
        bool $logDebug = true,
        ?int $timeoutSeconds = null,
        int $maxOutputBytes = SettingsRegistry::TOOL_OUTPUT_MAX_BYTES,
    ): Result {
        // A deadline needs the polling loop, and so does an ffmpeg or mkvmerge in a job,
        // whose progress a viewer asking for detail is shown while it runs.
        $progress = ToolProgressDetail::forCommand($command, $this->logger);
        $shouldStop = StopHold::isHolding() ? StopHold::stopAsked(...) : null;
        if ($timeoutSeconds !== null || $this->deadline->secondsLeft() !== null || $progress !== null || $shouldStop !== null) {
            return $this->runUnderDeadline($command, $timeoutSeconds, $progress !== null ? $progress(...) : null, $shouldStop, $environment, $maxOutputBytes, $logDebug);
        }

        // Release any output retained from a previous run before starting a new one.
        $this->forgetOutput();
        $this->timedOut = false;
        $this->outputLimitReached = false;
        $this->signal = null;
        $this->neverSpawned = false;
        $this->command = $command->render();
        $this->tool = $command->tool();
        $this->program = $command->program();
        if (trim($command->program()) === '') {
            $this->returnCode = 1;
            $this->neverSpawned = true;
            return Result::commandFailure('Command cannot be empty.');
        }

        if ($logDebug) {
            $this->logger->debug('Starting command: ' . CommandRedactor::redact($this->command), origin: __METHOD__);
        }

        $missingTool = $this->unavailableToolMessage();
        if ($missingTool !== null) {
            return $this->refuseMissingTool($missingTool);
        }

        $unspawnable = $this->unspawnableEnvironmentMessage($environment);
        if ($unspawnable !== null) {
            return $this->refuseUnspawnableEnvironment($unspawnable);
        }

        [$returnCode, $output, $stdout] = $this->executeCommand($command, $environment);

        $this->returnCode = $returnCode;
        $this->output = $output;
        $this->stdout = $stdout;

        if ($logDebug) {
            $this->logOutput($command, $this->ending(false, false));
        }

        return $this->outputLimitFailure() ?? $this->unstartedByTheShell($command) ?? $this->completedCommandResult($command);
    }

    /**
     * The failure for a command ended because it wrote too much, or null for any other.
     *
     * @return Result<null>|null
     */
    private function outputLimitFailure(): ?Result
    {
        return $this->outputLimitReached
            ? Result::commandFailure(LogText::name($this->toolLabel()) . ' wrote more output than it may, so it was ended.')
            : null;
    }

    /**
     * The spawn failure a POSIX shell reported as its own exit 126 or 127, or null when the
     * program ran and chose that code itself.
     *
     * {@see posixSpawnArgv()} starts every program through a shell, so a missing or
     * unexecutable program never fails `proc_open()`. The shell writes its own line instead,
     * worded differently by bash and dash, and exits. The program is checked only after such
     * an exit, so a check that answers wrongly can never refuse a program that runs.
     *
     * @return Result<null>|null
     */
    private function unstartedByTheShell(CommandLine $command): ?Result
    {
        if (($this->returnCode !== self::EXIT_COMMAND_NOT_FOUND && $this->returnCode !== self::EXIT_NOT_EXECUTABLE)
            || HostPlatform::current()->isWindows()) {
            return null;
        }
        $reason = (new ExecutableSearch())->whyNotExecutable($command->program());
        if ($reason === null) {
            return null;
        }

        $this->returnCode = 1;
        $this->output = $this->spawnFailureMessage($command, $reason);
        $this->stdout = '';
        $this->stderr = '';

        return Result::commandFailure($this->output);
    }

    /**
     * The outcome of a command that ran to its end.
     *
     * A failure carries the tool's own diagnostic lines, because a caller's log line and a
     * task monitor row are often the only place anyone reads it. MKVToolNix exits with 1
     * when it finished with warnings and wrote its output, so that counts as success and its
     * warnings are logged. mkvmerge's invalid-UTF-8 warning is the exception and fails.
     *
     * @return Result<null>
     */
    private function completedCommandResult(CommandLine $command): Result
    {
        $invalidUtf8 = 'This text subtitle track contains invalid 8-bit characters outside valid multi-byte UTF-8 sequences.';
        if ($this->invokedTool() === ExternalTool::MkvMerge && str_contains($this->output, $invalidUtf8)) {
            return Result::commandFailure($invalidUtf8);
        }

        if ($this->returnCode === self::MKVTOOLNIX_WARNINGS && $this->invokedTool()?->isMkvToolNix() === true) {
            $warnings = ToolOutputExcerpt::lines($this->quotableOutput($command));
            $this->logger->notice(
                LogText::name($this->toolLabel()) . ' finished with warnings' . ($warnings === [] ? '.' : ': ' . implode("\n", $warnings)),
                LogCategory::forClass(self::class),
            );

            return Result::success();
        }

        if ($this->returnCode !== 0) {
            return Result::commandFailure(ToolOutputExcerpt::failureMessage($this->toolLabel(), $this->returnCode, $this->quotableOutput($command)));
        }

        return Result::success();
    }

    /**
     * The name a message gives the last command's program: the tool's name, else the
     * program's file name without a Windows executable extension.
     */
    private function toolLabel(): string
    {
        if ($this->tool !== null) {
            return $this->tool->value;
        }
        $name = (string) preg_replace('/\.(exe|cmd|bat)$/i', '', basename(str_replace('\\', '/', trim($this->program, '"\''))));

        return $name !== '' ? $name : 'Command';
    }

    /**
     * Executes a command with a wall-clock timeout.
     *
     * Unlike run(), which waits for the child however long it takes, this polls the process
     * and terminates it when the deadline passes. Use it for a command that can hang, such
     * as mediainfo on a broken file or an unresponsive network mount.
     *
     * Both platforms honor the deadline and cannot honor it the same way, because how a
     * child can be supervised follows from how its output can be read:
     *
     * - POSIX uses {@see executeWithTimeoutOverPipes()}. Both pipes are non-blocking and
     *   one loop reads them, accumulates the chunks and watches the clock.
     * - Windows uses {@see executeOverRedirectFiles()}, because
     *   `stream_set_blocking($pipe, false)` fails on a `proc_open()` pipe there: it returns
     *   `false` and `stream_get_meta_data()['blocked']` stays `true`, measured on PHP 8.5.7
     *   on 2026-09-02 and asserted in both directions by the canary in
     *   {@see \Tests\Unit\Core\Process\CommandRunnerStreamsTest}. A read inside the loop
     *   parks for the child's whole lifetime, so a 30-second child on a 1-second deadline
     *   returned success after 30.08 s. The child is therefore handed files instead of
     *   pipes: a file descriptor never blocks the parent, the loop polls only
     *   `proc_get_status()` and the clock, and both streams are read back once the child is
     *   gone. The same child on the same deadline is then killed and reported as a timeout
     *   after 1.26 s.
     *
     * The two branches return the same `[exitCode, output, timedOut, stopped]` values and
     * the code below this line cannot tell them apart. They are not unified on the file-backed form,
     * because that would make the Linux deployment, where the media and the mounts and the
     * hangs are, depend on a writable `temp_dir` and a disk round-trip per command to buy
     * behavior its pipes already give it.
     *
     * Windows ends the child's whole process tree, because the child there may be a
     * Chocolatey shim or a `.cmd` wrapper whose real tool is its grandchild. POSIX ends the
     * child alone, so `bin/mediainfo-sync.php`, run through {@see runWatched()}, leaves the
     * probe it is waiting on running after a stop or a deadline.
     *
     * A command that writes more than `$maxOutputBytes` to stdout is ended, as {@see run()} ends
     * one past {@see SettingsRegistry::TOOL_OUTPUT_MAX_BYTES}.
     *
     * @param array<string, string>|null $environment
     * @return Result<null>
     */
    public function runWithTimeout(
        CommandLine $command,
        int $timeoutSeconds,
        ?array $environment = null,
        int $maxOutputBytes = SettingsRegistry::TOOL_OUTPUT_MAX_BYTES,
    ): Result {
        return $this->runUnderDeadline($command, $timeoutSeconds, null, null, $environment, $maxOutputBytes);
    }

    /**
     * Executes a command with a wall-clock timeout and hands over its output while it runs.
     *
     * It is {@see runWithTimeout()} with two callbacks asked on every poll. `$onOutput`
     * receives what the child wrote to stdout and to stderr since the previous call, and is
     * called only when one of them is non-empty. `$shouldStop` answers whether to end the
     * child now, and a true answer terminates it the way the deadline does.
     *
     * A stopped command answers a no-op rather than a failure, because its caller asked for
     * the stop. A command that ran out of time answers a failure and sets {@see timedOut()}.
     * {@see output()} holds the last bytes of each stream afterwards. What the command writes to
     * stdout has no limit, because `$onOutput` takes it as it comes.
     *
     * @param \Closure(string, string): void $onOutput stdout and stderr since the last call
     * @param \Closure(): bool $shouldStop
     * @param array<string, string>|null $environment
     * @param ProcessPriority $priority How much of the machine the command may take, so a long read
     *     in the background can give way to playback.
     * @return Result<null>
     */
    public function runWatched(
        CommandLine $command,
        ?int $timeoutSeconds,
        \Closure $onOutput,
        \Closure $shouldStop,
        ?array $environment = null,
        ProcessPriority $priority = ProcessPriority::Normal,
    ): Result {
        return $this->runUnderDeadline($command, $timeoutSeconds, $onOutput, $shouldStop, $environment, null, priority: $priority);
    }

    /**
     * The body of both deadline entry points. A null watcher pair is `runWithTimeout()`.
     *
     * @param (\Closure(string, string): void)|null $onOutput
     * @param (\Closure(): bool)|null $shouldStop
     * @param array<string, string>|null $environment
     * @param ?int $maxOutputBytes The stdout past which the command is ended, or null for none.
     * @param bool $logDebug Whether to log the command and its output, as `run()` passes it.
     * @return Result<null>
     */
    private function runUnderDeadline(
        CommandLine $command,
        ?int $timeoutSeconds,
        ?\Closure $onOutput,
        ?\Closure $shouldStop,
        ?array $environment,
        ?int $maxOutputBytes,
        bool $logDebug = true,
        ProcessPriority $priority = ProcessPriority::Normal,
    ): Result {
        $secondsLeft = $this->deadline->secondsLeft();
        if ($secondsLeft !== null && $secondsLeft <= 0.0) {
            $this->clearOutput();
            $this->command = $command->render();
            $this->returnCode = self::EXIT_NOT_STARTED;
            $this->timedOut = true;
            $this->output = 'Not started because the time limit has passed.';
            $this->logger->debug($this->output, LogCategory::forClass(self::class));
            return WorkStops::mark(Result::commandFailure($this->output), $this->deadline->nextStop());
        }
        // A command its own timeout ends failed for a cause of its own, so only the deadline names a stop.
        $stop = null;
        if ($secondsLeft !== null) {
            $deadlineSeconds = (int) ceil($secondsLeft);
            if ($timeoutSeconds === null || $deadlineSeconds <= $timeoutSeconds) {
                $timeoutSeconds = $deadlineSeconds;
                $stop = $this->deadline->nextStop();
            }
        }

        $this->forgetOutput();
        $this->timedOut = false;
        $this->outputLimitReached = false;
        $this->signal = null;
        $this->neverSpawned = false;
        $this->command = $command->render();
        $this->tool = $command->tool();
        $this->program = $command->program();
        if (trim($command->program()) === '') {
            $this->returnCode = 1;
            $this->neverSpawned = true;
            return Result::commandFailure('Command cannot be empty.');
        }

        if ($logDebug) {
            $this->logger->debug(
                'Starting command (timeout ' . ($timeoutSeconds === null ? 'none' : $timeoutSeconds . 's') . '): '
                . CommandRedactor::redact($this->command),
                origin: __METHOD__,
            );
        }

        $missingTool = $this->unavailableToolMessage();
        if ($missingTool !== null) {
            return $this->refuseMissingTool($missingTool);
        }

        $unspawnable = $this->unspawnableEnvironmentMessage($environment);
        if ($unspawnable !== null) {
            return $this->refuseUnspawnableEnvironment($unspawnable);
        }

        [$returnCode, $output, $timedOut, $stopped, $stdout] = $this->executeCommandWithTimeout(
            $command,
            $timeoutSeconds,
            $environment,
            $onOutput,
            $shouldStop,
            $maxOutputBytes,
            $priority,
        );

        $this->returnCode = $returnCode;
        $this->output = $output;
        $this->stdout = $stdout;
        $this->timedOut = $timedOut;

        if ($logDebug) {
            $this->logOutput($command, $this->ending($timedOut, $stopped));
        }

        if ($timedOut) {
            $lines = ToolOutputExcerpt::lines($this->quotableOutput($command));

            return WorkStops::mark(Result::commandFailure(
                'Command timed out after ' . $timeoutSeconds . 's: ' . CommandRedactor::redact($this->command)
                . ($lines === [] ? '' : "\n" . implode("\n", $lines)),
            ), $stop);
        }

        if ($stopped) {
            $this->logger->debug('Stopped command: ' . CommandRedactor::redact($this->command));
            return Result::noOp('The command was stopped by its caller.', LogLevel::Info);
        }

        return $this->outputLimitFailure() ?? $this->unstartedByTheShell($command) ?? $this->completedCommandResult($command);
    }

    /**
     * Which of our external tools the current command invokes, if any.
     *
     * The answer is read off the argv program rather than re-parsed out of the rendered
     * string. The program is already an isolated token, so there is nothing to tokenize and
     * nothing to get wrong on a path with a space in it.
     *
     * A `str_starts_with($command, '<name>')` test holds only while every command begins
     * with a bare binary name. Once `tools.*_path` names an absolute path the test is
     * false, the mediainfo guard below stops suppressing a multi-megabyte JSON blob per
     * file, and the mkvmerge guard stops turning an invalid-UTF-8 warning into a failure.
     */
    private function invokedTool(): ?ExternalTool
    {
        return $this->tool;
    }

    /**
     * Why this command cannot even be attempted, or null when it can.
     *
     * Every task, processor and worker that shells out to ffmpeg, mkvmerge or mediainfo
     * passes through this class, so asking here once, against a cached answer, covers all
     * of them without a guard at each call site.
     *
     * A command that is not one of this app's tools is left alone. {@see invokedTool()}
     * returns null for it and nothing is checked, so this never refuses a command it does
     * not understand.
     */
    private function unavailableToolMessage(): ?string
    {
        $tool = $this->invokedTool();
        if ($tool === null || $this->toolAvailability->isAvailable($tool)) {
            return null;
        }

        return $this->toolAvailability->unavailableMessage($tool);
    }

    /**
     * Report a command that was never spawned, in the shape a caller already handles.
     *
     * Exit code 127 rather than a distinct sentinel. Callers branch on
     * `Result::isFailure()` and read the message, and further up the stack a missing binary
     * is the same outcome whether the shell discovered it or this class did. Only the
     * message differs. The failure reason is the tool, so a batch task can skip the file
     * that needed it rather than count it as an error.
     *
     * @return Result<null>
     */
    private function refuseMissingTool(string $message): Result
    {
        $this->returnCode = self::EXIT_COMMAND_NOT_FOUND;
        $this->output = $message;
        $this->logger->warning($message, LogCategory::forClass(self::class));
        $tool = $this->invokedTool();

        return $tool === null ? Result::commandFailure($message) : Result::commandFailure($message)->withFailureReason($tool);
    }

    /**
     * Why `$environment` cannot reach `proc_open()` on this platform, or null when it can.
     *
     * A null environment inherits this process's own block, which PHP passes without
     * copying, so only an explicit array is checked. {@see ProcessEnvironment::spawnableOn()}
     * has the two ways PHP on Windows fails an oversized one.
     *
     * @param array<string, string>|null $environment
     */
    private function unspawnableEnvironmentMessage(?array $environment): ?string
    {
        if ($environment === null) {
            return null;
        }

        $spawnable = ProcessEnvironment::spawnable($environment);

        return $spawnable->isFailure() ? $spawnable->getMessage() : null;
    }

    /**
     * Report a command whose environment was refused before the spawn.
     *
     * @return Result<null>
     */
    private function refuseUnspawnableEnvironment(string $message): Result
    {
        $this->returnCode = 1;
        $this->neverSpawned = true;
        $this->output = $message;
        $this->logger->warning($message, LogCategory::forClass(self::class));

        return Result::commandFailure($message);
    }

    /**
     * Logs what a command wrote, at debug level. Output that {@see ToolDataOutput} calls data is
     * left out, because it helps nobody find a fault and pushes the lines that do out of the log.
     * The log says how many bytes there were and how the command ended, and keeps its stderr, and
     * text in UTF-16 is logged as the words a person reads.
     */
    private function logOutput(CommandLine $command, string $ending): void
    {
        $isData = !$this->neverSpawned && (ToolDataOutput::isDescription($command) || $this->wroteContent($command));
        if ($isData) {
            $this->logger->debug(
                LogText::name($this->tool?->label() ?? $this->toolLabel()) . ' ' . $ending . ' after it wrote '
                . $this->stdoutBytes . ' bytes of data to its output, which the log leaves out.',
            );
        }
        $text = $isData ? (ToolDataOutput::text($this->stderr) ?? '') : $this->quotableOutput($command);
        if (!$isData || $text !== '') {
            $this->logger->debug('');
            $this->logger->debug('INFO OUTPUT:');
            $this->logger->debug($text);
        }

        $this->logger->debug('');
    }

    /** How the last command that could be ended early ended, for {@see logOutput()}. */
    private function ending(bool $timedOut, bool $stopped): string
    {
        return match (true) {
            $timedOut => 'was ended at its time limit',
            $stopped => 'was stopped by its caller',
            $this->outputLimitReached => 'was ended for writing too much',
            $this->signal !== null => 'was ended by signal ' . $this->signal,
            default => 'ended with exit code ' . $this->returnCode,
        };
    }

    /** What a message may quote of the last command's output, which is never a file's own content. */
    private function quotableOutput(CommandLine $command): string
    {
        if ($this->neverSpawned) {
            return $this->output;
        }
        $said = ToolDataOutput::text($this->stderr) ?? '';
        if ($this->wroteContent($command)) {
            return $said;
        }
        if ($this->outputLimitReached) {
            return ToolDataOutput::text($this->output) ?? $said;
        }
        $printed = ToolDataOutput::text($this->stdout) ?? '';

        // Where both are text as they came, the two are quoted as they were captured together.
        return $printed === $this->stdout && $said === $this->stderr ? $this->output : trim($printed . "\n" . $said);
    }

    /** A command ended for writing too much keeps the start of its stdout in {@see output()} alone. */
    private function wroteContent(CommandLine $command): bool
    {
        return ToolDataOutput::isContent($command, $this->outputLimitReached ? $this->output : $this->stdout);
    }

    /**
     * Why the process never started, in the caller's terms.
     *
     * `proc_open()` reports a refusal by the OS as a warning, most often that the system
     * cannot find the file specified, and a warning is not a value. With `display_errors`
     * on it is written straight to the response, so a missing binary shows as a raw PHP
     * warning naming this file and a line number in the middle of the page. Both call sites
     * suppress it and clear the last error first, so the text can be read back here and
     * folded into the failure {@see Result}, which is what the rest of this app knows how
     * to show.
     *
     * The message names the program rather than the command. A spawn failure is always
     * about the program token, since the arguments were never looked at, and the full
     * command line can be long enough to bury it.
     */
    private function spawnFailureMessage(CommandLine $command, ?string $reason = null): string
    {
        $this->neverSpawned = true;
        $message = 'Failed to start ' . $command->program() . '.';
        $lastError = $reason === null ? error_get_last() : ['message' => $reason];
        if ($lastError !== null && $lastError['message'] !== '') {
            // The PHP prefix ("proc_open(): ") is noise to whoever reads this in a task
            // outcome. What follows it is the OS's own diagnosis and is worth keeping.
            $detail = trim((string) preg_replace('/^\w+\(\):\s*/', '', $lastError['message']));
            if ($detail !== '') {
                $message .= ' ' . $detail;
            }
        }

        $this->logger->warning($message, LogCategory::forClass(self::class));

        return $message;
    }

    /**
     * Execute a command to completion, by whichever means this platform has.
     *
     * Both streams are read while the child runs, never one after the other. A child
     * blocks on a write once a pipe's buffer is full, so reading stdout to EOF before
     * touching stderr deadlocks against any child that fills stderr first. FFmpeg writes
     * its banner, stream table and a progress line about twice a second there and nothing
     * to stdout. A 6-second remux filled the 4 KB Windows pipe and never returned.
     *
     * POSIX selects over both pipes. Windows cannot, for the reason {@see runWithTimeout()}
     * gives, and redirects both streams to files instead, where a write never waits on the
     * parent.
     *
     * @param array<string, string>|null $environment
     * @return array{0:int, 1:string, 2:string}  [returnCode, output, stdout]
     */
    private function executeCommand(CommandLine $command, ?array $environment = null): array
    {
        if (HostPlatform::current()->isWindows()) {
            [$returnCode, $output, , , $stdout] = $this->executeOverRedirectFiles($command, null, $environment, null, null, SettingsRegistry::TOOL_OUTPUT_MAX_BYTES);

            return [$returnCode, $output, $stdout];
        }

        return $this->executeOverSelectedPipes($command, $environment);
    }

    /**
     * The argv a POSIX host starts for `$command`: the tool under a shell that first closes
     * every descriptor it inherited past 2, as {@see ProcessUtils::argvWithFdCleanup()} does.
     *
     * Without it a tool keeps every file this process had open without close-on-exec, the
     * app's logs and a film another thread serves among them, for as long as it runs. The
     * shell `exec`s the tool, so the pid is the tool's and a terminate reaches the tool. A media
     * tool starts as {@see ProcessUtils::mediaToolArgv()} says.
     *
     * @return non-empty-list<string>
     */
    private static function posixSpawnArgv(CommandLine $command, ProcessPriority $priority = ProcessPriority::Normal): array
    {
        $argv = $command->spawnArgv(false);

        $tool = $command->tool();
        $words = $priority->shellWords(HostPlatform::current());

        return $tool === null
            ? ProcessUtils::argvWithFdCleanup($argv, $words)
            : ProcessUtils::mediaToolArgv($argv, $tool === ExternalTool::MediaInfo ? MediaToolMemory::limitBytes() : null, $words);
    }

    /**
     * The POSIX arm of {@see executeCommand()}: both pipes non-blocking, read in whichever
     * order they become readable until both reach EOF.
     *
     * `stream_select()` waits with no timeout, because `run()` has no deadline and the
     * child ending closes both pipes. A signal interrupts the wait and makes it answer
     * false, so a false answer is retried rather than read as the end of the output.
     *
     * @param array<string, string>|null $environment
     * @return array{0:int, 1:string, 2:string}  [returnCode, output, stdout]
     */
    private function executeOverSelectedPipes(CommandLine $command, ?array $environment): array
    {
        $environment = $this->resolveEnvironment($environment);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        // Suppressed, then re-read from error_get_last() by spawnFailureMessage(). A spawn
        // refusal arrives as a PHP warning, and a warning printed into the response is not
        // a Result.
        error_clear_last();
        $process = @proc_open(self::posixSpawnArgv($command), $descriptors, $pipes, null, $environment, self::PROC_OPTIONS);
        if (!is_resource($process)) {
            return [1, $this->spawnFailureMessage($command), ''];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $buffers = [1 => '', 2 => ''];
        $open = [1 => $pipes[1], 2 => $pipes[2]];

        while ($open !== []) {
            $readable = array_values($open);
            $write = null;
            $except = null;
            if (@stream_select($readable, $write, $except, null) === false) {
                usleep(10000);
                continue;
            }

            foreach ($open as $index => $pipe) {
                if (!in_array($pipe, $readable, true)) {
                    continue;
                }

                $chunk = fread($pipe, 65536);
                if ($chunk === false || ($chunk === '' && feof($pipe))) {
                    unset($open[$index]);
                    continue;
                }

                $buffers[$index] .= $chunk;
            }

            $buffers[2] = self::lastBytes($buffers[2]);
            $this->stdoutBytes = strlen($buffers[1]);
            if (strlen($buffers[1]) > SettingsRegistry::TOOL_OUTPUT_MAX_BYTES) {
                $this->outputLimitReached = true;
                $this->terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->stderr = trim($buffers[2]);

                return [-1, self::excerptPastTheLimit($buffers[1], $buffers[2]), ''];
            }
        }

        fclose($pipes[1]);
        fclose($pipes[2]);

        $returnCode = proc_close($process);
        $this->stderr = trim($buffers[2]);

        return [$returnCode, trim($buffers[1] . $buffers[2]), trim($buffers[1])];
    }

    /**
     * Execute a command with a wall-clock timeout, by whichever means this platform has.
     *
     * The choice is made here and nowhere else; {@see runWithTimeout()}'s docblock has the
     * measurements behind it. Both arms answer the same four values, and both ask the
     * optional watchers of {@see runWatched()} on every poll.
     *
     * @param ?int $timeoutSeconds
     * @param array<string, string>|null $environment
     * @param (\Closure(string, string): void)|null $onOutput
     * @param (\Closure(): bool)|null $shouldStop
     * @param ?int $maxOutputBytes
     * @return array{0:int, 1:string, 2:bool, 3:bool, 4:string}  [returnCode, output, timedOut, stopped, stdout]
     */
    private function executeCommandWithTimeout(
        CommandLine $command,
        ?int $timeoutSeconds,
        ?array $environment,
        ?\Closure $onOutput,
        ?\Closure $shouldStop,
        ?int $maxOutputBytes,
        ProcessPriority $priority = ProcessPriority::Normal,
    ): array {
        if (HostPlatform::current()->isWindows()) {
            return $this->executeOverRedirectFiles($command, $timeoutSeconds, $environment, $onOutput, $shouldStop, $maxOutputBytes, $priority);
        }

        return $this->executeWithTimeoutOverPipes($command, $timeoutSeconds, $environment, $onOutput, $shouldStop, $maxOutputBytes, $priority);
    }

    /**
     * The POSIX arm: two non-blocking pipes, read and accumulated by the same loop that
     * watches the clock.
     *
     * @param ?int $timeoutSeconds
     * @param array<string, string>|null $environment
     * @param (\Closure(string, string): void)|null $onOutput
     * @param (\Closure(): bool)|null $shouldStop
     * @param ?int $maxOutputBytes
     * @return array{0:int, 1:string, 2:bool, 3:bool, 4:string}  [returnCode, output, timedOut, stopped, stdout]
     */
    private function executeWithTimeoutOverPipes(
        CommandLine $command,
        ?int $timeoutSeconds,
        ?array $environment,
        ?\Closure $onOutput,
        ?\Closure $shouldStop,
        ?int $maxOutputBytes,
        ProcessPriority $priority = ProcessPriority::Normal,
    ): array {
        $environment = $this->resolveEnvironment($environment);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        // Suppressed, then re-read from error_get_last() by spawnFailureMessage(). A spawn
        // refusal arrives as a PHP warning, and a warning printed into the response is not
        // a Result.
        error_clear_last();
        $process = @proc_open(self::posixSpawnArgv($command, $priority), $descriptors, $pipes, null, $environment, self::PROC_OPTIONS);
        if (!is_resource($process)) {
            return [1, $this->spawnFailureMessage($command), false, false, ''];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $startedAt = $this->monotonicClock->now();
        $timedOut = false;
        $stopped = false;
        $capturedExitCode = -1;
        $pause = self::FIRST_POLL_MICROSECONDS;

        while (true) {
            $stdoutChunk = self::readAvailable($pipes[1]);
            $stderrChunk = self::readAvailable($pipes[2]);
            $this->stdoutBytes += strlen($stdoutChunk);
            $stdout = $maxOutputBytes === null ? self::lastBytes($stdout . $stdoutChunk) : $stdout . $stdoutChunk;
            $stderr = self::lastBytes($stderr . $stderrChunk);
            $this->deliverOutput($onOutput, $stdoutChunk, $stderrChunk);

            if ($maxOutputBytes !== null && strlen($stdout) > $maxOutputBytes) {
                $this->outputLimitReached = true;
                $this->terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->stderr = trim($stderr);

                return [-1, self::excerptPastTheLimit($stdout, $stderr), false, false, ''];
            }

            // The clock is read before the program is looked at, so a program that ended by itself in
            // the moment its limit passed keeps how it ended.
            $limitPassed = $timeoutSeconds !== null && ($this->monotonicClock->now() - $startedAt) >= $timeoutSeconds;
            $status = proc_get_status($process);
            if (!$status['running']) {
                $capturedExitCode = (int) $status['exitcode'];
                $this->signal = $status['signaled'] ? $status['termsig'] : null;
                break;
            }

            if ($limitPassed) {
                $timedOut = true;
                $this->terminate($process);
                break;
            }

            if ($shouldStop !== null && $shouldStop()) {
                $stopped = true;
                $this->terminate($process);
                break;
            }

            usleep($pause);
            $pause = min($pause * 2, self::POLL_MICROSECONDS);
        }

        // Drain any trailing output, which the pipe's own buffer bounds once its writer is gone.
        $stdoutChunk = self::readAvailable($pipes[1]);
        $stderrChunk = self::readAvailable($pipes[2]);
        $this->stdoutBytes += strlen($stdoutChunk);
        $stdout .= $stdoutChunk;
        $stderr .= $stderrChunk;
        $this->stderr = trim($stderr);
        $this->deliverOutput($onOutput, $stdoutChunk, $stderrChunk);

        fclose($pipes[1]);
        fclose($pipes[2]);

        // Terminated path: skip proc_close.
        if ($timedOut || $stopped) {
            $output = trim($stdout . $stderr);
            return [-1, $output, $timedOut, $stopped, trim($stdout)];
        }

        // Normal path: reap and build the result.
        $closedExitCode = proc_close($process);
        $exitCode = $capturedExitCode >= 0 ? $capturedExitCode : $closedExitCode;

        $output = trim($stdout . $stderr);

        return [$exitCode, $output, false, false, trim($stdout)];
    }

    /**
     * The Windows arm of both entry points: the child writes to two files, so the parent
     * never reads a pipe and the loop is free to look at the clock.
     *
     * This is the only shape a deadline can take on a platform where a `proc_open()` pipe
     * cannot be made non-blocking, because a read is what parks and there is no read in the
     * loop. `proc_get_status()` is a poll, and both files are opened by name after the
     * child has stopped, which is also why the two streams stay separable without either of
     * them being drained on a schedule.
     *
     * Each file is also held open for reading from just after the spawn. The handle answers how
     * large the file is now, and a watched run reads through it what the file gained. A read of
     * a regular file answers what is there and never waits for the writer. A file whose handle
     * did not open is handed over once the child is gone.
     *
     * The files live under {@see TempPathProvider::getProcessTempDir()}, the app's own temp
     * authority, already scoped by process token, rather than `sys_get_temp_dir()`. An
     * operator who pointed `temp_dir` at a scratch volume gets this traffic there too, and
     * two workers running the same tool cannot collide.
     *
     * Measured on PHP 8.5.7 on 2026-09-02, and the reason each line below has its shape: a
     * silent 30-second spinner on a 1-second deadline returns after 1.26 s; the two files
     * can be read and unlinked without `proc_close()`, so the timeout path can skip the
     * call that would block if the kill had not landed; and a spawn refusal still creates
     * both files before failing, which is why they are removed on that path too.
     *
     * The directory matters here and nowhere else, so it is checked here and nowhere else, and
     * only once a spawn is refused, by a write of {@see DirectoryWriteProbe}.
     * {@see unusableTempDirMessage()} has the two ways it fails.
     *
     * @param ?int $timeoutSeconds null for no deadline
     * @param array<string, string>|null $environment
     * @param (\Closure(string, string): void)|null $onOutput
     * @param (\Closure(): bool)|null $shouldStop
     * @param ?int $maxOutputBytes
     * @return array{0:int, 1:string, 2:bool, 3:bool, 4:string}  [returnCode, output, timedOut, stopped, stdout]
     */
    private function executeOverRedirectFiles(
        CommandLine $command,
        ?int $timeoutSeconds,
        ?array $environment,
        ?\Closure $onOutput,
        ?\Closure $shouldStop,
        ?int $maxOutputBytes,
        ProcessPriority $priority = ProcessPriority::Normal,
    ): array {
        $environment = $this->resolveEnvironment($environment);

        // Suppressed for the reason spawnFailureMessage()'s docblock gives about
        // proc_open(): the failure below reports itself as a Result, and `mkdir()`
        // announcing the same fault as a PHP warning is what lands in the response.
        try {
            $tempDir = @$this->tempPaths->getProcessTempDir();
        } catch (\Throwable $error) {
            $message = $this->unusableTempDirMessage($command, null, $error->getMessage());
            $this->logger->warning($message, LogCategory::forClass(self::class));

            return [1, $message, false, false, ''];
        }

        $prefix = $tempDir . '/command-' . bin2hex(random_bytes(8));
        $outPath = $prefix . '.out';
        $errPath = $prefix . '.err';

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $outPath, 'w'],
            2 => ['file', $errPath, 'w'],
        ];

        // Suppressed, then re-read from error_get_last() by spawnFailureMessage(). A spawn
        // refusal arrives as a PHP warning, and a warning printed into the response is not
        // a Result.
        error_clear_last();
        $process = @proc_open($command->spawnArgv(), $descriptors, $pipes, null, $environment, self::PROC_OPTIONS);
        if (!is_resource($process)) {
            $refusal = error_get_last()['message'] ?? '';
            $this->discardRedirectFile($outPath);
            $this->discardRedirectFile($errPath);
            // The folder is asked only once the spawn is refused, and by a write, because
            // is_writable() answers no for a folder on a share that takes writes.
            if (!$this->writeProbe->probe($tempDir)->isWritable()) {
                $message = $this->unusableTempDirMessage($command, $tempDir, null);
                $this->logger->warning($message, LogCategory::forClass(self::class));

                return [1, $message, false, false, ''];
            }

            return [1, $this->spawnFailureMessage($command, $refusal), false, false, ''];
        }
        if ($priority === ProcessPriority::Low) {
            $this->windowsPriority->lower((int) proc_get_status($process)['pid']);
        }

        fclose($pipes[0]);

        $readers = [1 => @fopen($outPath, 'rb'), 2 => @fopen($errPath, 'rb')];
        $delivered = [1 => 0, 2 => 0];
        $startedAt = $this->monotonicClock->now();
        $timedOut = false;
        $stopped = false;
        $capturedExitCode = -1;
        $pause = self::FIRST_POLL_MICROSECONDS;

        while (true) {
            $this->deliverAppended($onOutput, $readers, $delivered);

            if ($this->pastOutputLimit($readers, $maxOutputBytes)) {
                $this->outputLimitReached = true;
                $this->terminateTree($process);
                break;
            }

            // The clock is read before the program is looked at, so a program that ended by itself in
            // the moment its limit passed keeps how it ended.
            $limitPassed = $timeoutSeconds !== null && ($this->monotonicClock->now() - $startedAt) >= $timeoutSeconds;
            $status = proc_get_status($process);
            if (!$status['running']) {
                $capturedExitCode = (int) $status['exitcode'];
                $this->signal = $status['signaled'] ? $status['termsig'] : null;
                break;
            }

            if ($limitPassed) {
                $timedOut = true;
                $this->terminateTree($process);
                break;
            }

            if ($shouldStop !== null && $shouldStop()) {
                $stopped = true;
                $this->terminateTree($process);
                break;
            }

            usleep($pause);
            $pause = min($pause * 2, self::POLL_MICROSECONDS);
        }

        // Reaped before the drain, because proc_close() returns only once Windows has closed
        // the child's handles and proc_get_status() reports the exit before that. A
        // terminated child is not reaped, because a kill that has not landed blocks it.
        $terminated = $timedOut || $stopped || $this->outputLimitReached;
        $closedExitCode = $terminated ? -1 : proc_close($process);

        // A command that wrote its output and exited between two looks is measured here.
        if (!$terminated && $this->pastOutputLimit($readers, $maxOutputBytes)) {
            $this->outputLimitReached = true;
            $terminated = true;
        }
        $this->deliverAppended($onOutput, $readers, $delivered);
        $this->stdoutBytes = self::openSize($readers[1]);

        // Closed before the drain, because on Windows an unlink loses to an open handle.
        $opened = [];
        foreach ($readers as $index => $reader) {
            $opened[$index] = is_resource($reader);
            if (is_resource($reader)) {
                fclose($reader);
            }
        }

        $keepStdout = $maxOutputBytes !== null && !$this->outputLimitReached ? null : SettingsRegistry::TOOL_STDERR_KEEP_BYTES;
        $stdout = $this->drainRedirectFile($outPath, $keepStdout);
        $stderr = $this->drainRedirectFile($errPath, SettingsRegistry::TOOL_STDERR_KEEP_BYTES);
        $this->stdoutBytes = max($this->stdoutBytes, strlen($stdout));
        $this->stderr = trim($stderr);
        $this->deliverOutput($onOutput, $opened[1] ? '' : $stdout, $opened[2] ? '' : $stderr);
        if ($this->outputLimitReached) {
            $this->awaitRedirectRelease($outPath, $errPath);

            return [-1, self::excerptPastTheLimit($stdout, $stderr), false, false, ''];
        }
        $output = trim($stdout . $stderr);

        if ($terminated) {
            $this->awaitRedirectRelease($outPath, $errPath);

            return [-1, $output, $timedOut, $stopped, trim($stdout)];
        }

        $exitCode = $capturedExitCode >= 0 ? $capturedExitCode : $closedExitCode;

        return [$exitCode, $output, false, false, trim($stdout)];
    }

    /**
     * End a supervised POSIX child, and end it harder if it outlives the request.
     *
     * The retry is for a child that handles or ignores SIGTERM.
     *
     * @param resource $process
     */
    private function terminate($process): void
    {
        PosixStop::end(
            static fn(int $signal): bool => proc_terminate($process, $signal),
            static fn(): bool => proc_get_status($process)['running'],
            $this->monotonicClock,
        );
    }

    /**
     * End a supervised Windows child and every process it started.
     *
     * `proc_terminate()` is `TerminateProcess()` on the child alone, so the program behind a
     * Chocolatey shim or a `.cmd` wrapper runs on and keeps the media file and both
     * redirect files open. {@see WindowsProcessTree} finds the tree by parent pid, so it runs
     * while the child is alive, and the handle `proc_open()` holds keeps that pid from being
     * reused. `proc_terminate()` follows only when the tree did not end.
     *
     * @param resource $process
     */
    private function terminateTree($process): void
    {
        $pid = (int) proc_get_status($process)['pid'];
        if (WindowsProcessTree::terminate($pid)) {
            return;
        }

        $this->logger->debug(
            'The tree of process ' . $pid . ' did not end; ending the child alone.',
            LogCategory::forClass(self::class),
        );
        proc_terminate($process);
    }

    /**
     * What a non-blocking pipe holds now, up to a bound, so a command that writes faster than it
     * is read cannot keep the loop from its deadline.
     *
     * @param resource $pipe
     */
    private static function readAvailable($pipe): string
    {
        $read = '';
        while (strlen($read) < SettingsRegistry::TOOL_STDERR_KEEP_BYTES) {
            $chunk = fread($pipe, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $read .= $chunk;
        }

        return $read;
    }

    /** The end of a stream kept only for its end, cut once it has grown to twice what is kept. */
    private static function lastBytes(string $bytes): string
    {
        return strlen($bytes) > 2 * SettingsRegistry::TOOL_STDERR_KEEP_BYTES
            ? substr($bytes, -SettingsRegistry::TOOL_STDERR_KEEP_BYTES)
            : $bytes;
    }

    /** What is kept of a command that wrote too much: the start of its output and the end of its stderr. */
    private static function excerptPastTheLimit(string $stdout, string $stderr): string
    {
        return trim(substr($stdout, 0, 4096) . "\n" . substr($stderr, -4096));
    }

    /**
     * Whether a Windows child's redirect files have grown past what it may write.
     *
     * @param array<int, resource|false> $readers
     */
    private function pastOutputLimit(array $readers, ?int $maxOutputBytes): bool
    {
        return ($maxOutputBytes !== null && self::openSize($readers[1] ?? false) > $maxOutputBytes)
            || self::openSize($readers[2] ?? false) > SettingsRegistry::TOOL_STDERR_FILE_MAX_BYTES;
    }

    /**
     * The size of a file another process is writing, 0 when it is not open. Asked of a handle,
     * because Windows updates the size its name answers only when the writer closes it.
     *
     * @param resource|false $reader
     */
    private static function openSize($reader): int
    {
        $stat = is_resource($reader) ? fstat($reader) : false;

        return $stat === false ? 0 : $stat['size'];
    }

    /**
     * Hand a watched run's new output to its watcher, when there is a watcher and news.
     *
     * @param (\Closure(string, string): void)|null $onOutput
     */
    private function deliverOutput(?\Closure $onOutput, string $stdout, string $stderr): void
    {
        if ($onOutput !== null && ($stdout !== '' || $stderr !== '')) {
            $onOutput($stdout, $stderr);
        }
    }

    /**
     * Read what each redirect file gained since the last look and hand it over.
     *
     * A handle that did not open reads as nothing, and its stream reaches the watcher from
     * the final drain instead. `$delivered` counts the bytes already handed over, which is
     * where that drain resumes.
     *
     * @param (\Closure(string, string): void)|null $onOutput
     * @param array<int, resource|false> $readers
     * @param array{1:int, 2:int} $delivered
     */
    private function deliverAppended(?\Closure $onOutput, array $readers, array &$delivered): void
    {
        if ($onOutput === null) {
            return;
        }
        $chunks = [1 => '', 2 => ''];
        foreach ($readers as $index => $reader) {
            if (!is_resource($reader) || ($index !== 1 && $index !== 2)) {
                continue;
            }

            while (($chunk = @fread($reader, 65536)) !== false && $chunk !== '') {
                $chunks[$index] .= $chunk;
            }
            $delivered[$index] += strlen($chunks[$index]);
        }

        $this->deliverOutput($onOutput, $chunks[1], $chunks[2]);
    }

    /**
     * Why this arm cannot use the temp directory it needs.
     *
     * Both causes are answered before the spawn, because of what each of them does when it
     * is not. A directory that cannot be created never reaches `proc_open()` at all:
     * `DirectoryMaker` throws, and a `RuntimeException` leaves `runWithTimeout()` past
     * every `Result` this class returns. A directory that exists and cannot be written does
     * reach it, and `proc_open()` refuses a `['file', ...]` descriptor the way it refuses a
     * program that is not installed, so {@see spawnFailureMessage()} reports the tool as
     * unspawnable and sends an operator to check a binary that is fine.
     *
     * Only the Windows arm needs a directory, for `run()` and `runWithTimeout()` alike. The
     * POSIX arms read pipes and never touch the disk, so no `temp_dir` can break them. That
     * asymmetry is why the message names the setting: the same command runs on the
     * deployment platform without one.
     *
     * The method builds the text and records that no process started, as
     * {@see spawnFailureMessage()} does, so {@see programRan()} never reads its exit code as a
     * tool's. Both call sites log it, so the catch that turns a thrown `RuntimeException` into a
     * value does the logging where the rule about swallowed exceptions can see it.
     *
     * @param ?string $directory the path, when there was one; null when it could not be made
     * @param ?string $reason    what the creation failed with, which carries the path itself
     */
    private function unusableTempDirMessage(CommandLine $command, ?string $directory, ?string $reason): string
    {
        $this->neverSpawned = true;
        $fault = $directory !== null
            ? 'its output folder ' . $directory . ' is not writable.'
            : 'its output folder could not be created. ' . $reason;

        return 'Cannot run ' . $command->program() . ': ' . $fault
            . ' On this platform a command writes its output to files there rather than to pipes,'
            . ' so `temp_dir` must name a writable path.';
    }

    /**
     * Read one of the redirect files, or its last `$lastBytes`, and remove it.
     *
     * An unreadable file is reported as empty rather than as a failure. The file is this
     * class's own scratch space and the child's output is a diagnostic rather than the
     * outcome, so a command that ran stays a command that ran.
     */
    private function drainRedirectFile(string $path, ?int $lastBytes): string
    {
        clearstatcache(true, $path);
        $from = $lastBytes === null ? 0 : max(0, (int) @filesize($path) - $lastBytes);
        $contents = @file_get_contents($path, false, null, $from);
        $this->discardRedirectFile($path);

        return $contents === false ? '' : $contents;
    }

    /**
     * Remove a redirect file, tolerating a failure to.
     *
     * On Windows an unlink of a file another process holds open succeeds, and the name
     * stays listed until the last handle closes. {@see awaitRedirectRelease()} waits for
     * that after a kill. A stray file in the per-process temp directory is the smaller
     * outcome, and failing the command over it would be the larger.
     */
    private function discardRedirectFile(string $path): void
    {
        @unlink($path);
    }

    /**
     * Wait until a terminated child's two redirect files have left the temp directory.
     *
     * `proc_get_status()` reports a terminated child gone before Windows has closed its
     * handles, and an unlinked file stays listed until then. Measured on PHP 8.5.7 on
     * 2026-09-25: 306 ms under a 16-process test suite. A process that left the child's tree
     * before the kill holds them for its whole lifetime.
     * The wait is a directory listing, because `file_exists()` answers false for such a
     * name. It gives up after {@see REDIRECT_RELEASE_SECONDS}, and the OS removes a name
     * it leaves once the last holder closes it.
     */
    private function awaitRedirectRelease(string $outPath, string $errPath): void
    {
        $directory = dirname($outPath);
        $names = [basename($outPath), basename($errPath)];
        $giveUpAt = $this->monotonicClock->now() + self::REDIRECT_RELEASE_SECONDS;

        while (true) {
            $listed = @FolderListing::scan($directory);
            $remaining = $listed === false ? [] : array_intersect($names, $listed);
            if ($remaining === []) {
                return;
            }

            if ($this->monotonicClock->now() >= $giveUpAt) {
                $this->logger->debug(
                    'Redirect files still held after ' . self::REDIRECT_RELEASE_SECONDS . 's: ' . implode(', ', $remaining),
                    LogCategory::forClass(self::class),
                );

                return;
            }

            // A holder that shares no delete access refuses the first unlink outright.
            foreach ($remaining as $name) {
                $this->discardRedirectFile($directory . '/' . $name);
            }
            usleep(self::REDIRECT_RELEASE_POLL_MICROSECONDS);
        }
    }

    /**
     * Applies UTF-8 locale defaults for child processes on non-Windows systems.
     *
     * It reads the real platform and the real process environment. The rule itself is
     * {@see localeEnvironment()}, which takes both as arguments.
     *
     * @param array<string, string>|null $environment
     * @return array<string, string>|null
     */
    private function resolveEnvironment(?array $environment): ?array
    {
        return $environment === null ? self::inheritedEnvironment() : self::localeEnvironment(
            $environment,
            static fn(): array => getenv(),
            HostPlatform::current()->isWindows(),
        );
    }

    /**
     * The environment a media tool started past this runner gets: this process's own, with the
     * UTF-8 locale {@see localeEnvironment()} fills in, or null on Windows, where the tool
     * inherits it as it is.
     *
     * {@see \App\MediaInfo\Worker\MediaInfoRead} and {@see \App\Web\Http\ToolStream} start
     * their tools with `proc_open()` themselves and pass this, because a tool that inherits
     * the POSIX locale reads nothing from a file whose path holds a character outside ASCII.
     * Measured in the Docker image on 2026-12-02, which set no locale: mediainfo read 3 tracks
     * from `plain.mkv` and none from `Séries.mkv` or `★ Star.mkv`.
     *
     * @return array<string, string>|null
     */
    public static function inheritedEnvironment(): ?array
    {
        // `getenv()` with no argument answers an array or nothing at all, and has no
        // failure return. The rule still handles a null inherit, because a caller that
        // cannot read an environment is a real state and this process is never it.
        return self::localeEnvironment(null, static fn(): array => getenv(), HostPlatform::current()->isWindows());
    }

    /**
     * The rule, over a supplied process environment and platform.
     *
     * It is separate from {@see resolveEnvironment()} because the branch that does the work
     * is one a Windows development box can never enter. On Windows this method returns its
     * argument untouched at the first line, so every test run there exercises the no-op.
     * The UTF-8 defaults below run only on the Linux deployment, where a child process
     * inheriting a `POSIX` or `C` locale mangles every non-ASCII filename it is handed.
     * mkvmerge and ffmpeg both take the path as a byte string and hand it back in error
     * text, so the symptom is a task that fails on the files whose names are the reason
     * this app exists. The platform is an argument here so a test can pin both answers, per
     * CODING_STANDARDS § "Never let the development machine decide what a test covers".
     * {@see PathReachability::describe()} and {@see DriveLetterResolver::describe()} have
     * the same shape for the same reason.
     *
     * Both keys are tested with `empty()` rather than `isset()`, because an inherited
     * `LC_ALL=`, which a systemd unit with a bare `Environment=LC_ALL` produces, is set and
     * is not a locale.
     *
     * @param array<string, string>|null $environment The caller's explicit environment, or
     *        null to inherit this process's.
     * @param \Closure(): (array<string, string>|null) $inherit What this process's own
     *        environment is, or null when it could not be read. A closure so it is asked
     *        only when it is needed: an explicit environment never inherits, and the
     *        Windows arm returns before anything is read at all.
     * @param bool $windowsHost Whether this process runs on Windows.
     * @return array<string, string>|null
     */
    public static function localeEnvironment(?array $environment, \Closure $inherit, bool $windowsHost): ?array
    {
        if ($windowsHost) {
            return $environment;
        }

        $resolved = $environment ?? $inherit();
        if ($resolved === null) {
            return null;
        }

        if (empty($resolved['LC_ALL'])) {
            $resolved['LC_ALL'] = 'C.UTF-8';
        }

        if (empty($resolved['LANG'])) {
            $resolved['LANG'] = 'C.UTF-8';
        }

        return $resolved;
    }


    /** Whether the last deadline run ended because its deadline passed. */
    public function timedOut(): bool
    {
        return $this->timedOut;
    }

    /** Whether the last command, run with a time limit, ended by a fault of its own. */
    public function crashed(): bool
    {
        return !$this->timedOut && !$this->outputLimitReached
            && ToolCrash::is($this->signal, $this->returnCode, HostPlatform::current()->isWindows());
    }

    /** Whether the last command was ended because it wrote too much. */
    public function outputLimitReached(): bool
    {
        return $this->outputLimitReached;
    }

    public function returnCode(): int
    {
        return $this->returnCode;
    }

    /**
     * Whether the last command's own program ran and chose its exit code.
     *
     * False for a command refused or never spawned, a program the system could not execute,
     * a program this runner stopped, which reads as -1, and a program stopped from outside.
     * Off Windows, that last one reads below 0 or past 255. On Windows it reads as an NTSTATUS
     * error, because a program there chooses any 32-bit code, and FFmpeg chooses negative ones.
     */
    public function programRan(): bool
    {
        if ($this->neverSpawned
            || $this->returnCode === self::EXIT_NOT_STARTED
            || $this->returnCode === self::EXIT_NOT_EXECUTABLE
            || $this->returnCode === self::EXIT_COMMAND_NOT_FOUND) {
            return false;
        }
        if (HostPlatform::current()->isWindows()) {
            return ($this->returnCode & 0xF0000000) !== self::WINDOWS_ERROR_STATUS;
        }

        return $this->returnCode >= 0 && $this->returnCode <= self::EXIT_HIGHEST_OWN;
    }

    /** The last run's stdout and stderr, merged in that order. */
    public function output(): string
    {
        return $this->output;
    }

    /**
     * The last run's stdout alone. A tool that prints JSON to stdout can also warn on
     * stderr while exiting 0, so a JSON reader decodes this rather than {@see output()}.
     */
    public function stdout(): string
    {
        return $this->stdout;
    }

    /** The last run's stderr alone, for a message about a command whose stdout is a file's content. */
    public function stderr(): string
    {
        return $this->stderr;
    }

    public function command(): string
    {
        return $this->command;
    }

}
