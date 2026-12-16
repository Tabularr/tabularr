<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Events\EventBuffer;
use App\Core\Exceptions\CommandException;
use App\Core\Exceptions\DatabaseException;
use App\Core\Net\AddressRedactor;

/**
 * Assembles a {@see Logger}.
 *
 * It resolves the three configurable verbosity thresholds, taking the console from CLI
 * flags, the persisted channel from `minimum_log_level` and the capture channel from
 * `task_log_level`, while the events floor is fixed inside the Logger. It also resolves the
 * process identity of source tag and pid, the display clock, and the sinks: the console, the
 * per-script file log, the shared app.log with its source-tag prefix, the task-log capture,
 * the event buffer and the live file. It then registers the per-exception-class detail sinks.
 *
 * It is a `*Factory`, so it may `new` its products. Filesystem work is lazy inside the
 * sinks, and constructing the Logger does no I/O.
 *
 * It also owns the one post-boot change of destination the stack permits. The per-script log
 * goes through {@see ProcessLogRouter}, and {@see beginTaskLogScope()} points that router at
 * a task-named file for the duration of one job. Building the sink lives here because
 * assembling sinks is this class's job, and `*Factory` is what `NoNewOfInjectableClassRule`
 * allows to `new` one. Deciding when to redirect belongs to the task worker.
 */
final class LoggerFactory
{
    public function __construct(
        private readonly \App\Core\Utils\MonotonicClock $monotonicClock,
        private readonly Config $config,
        private readonly RunOptions $runOptions,
        private readonly TaskLogCapture $taskLogCapture,
        private readonly ProcessLogRouter $processLogRouter,
        private readonly EventBuffer $eventBuffer,
        private readonly LiveLogSink $liveLogSink,
        private readonly AddressRedactor $addressRedactor,
        private readonly RequestLogContext $requestLogContext,
        private readonly JobChildLog $jobChildLog = new JobChildLog(),
    ) {}

    public function create(): Logger
    {
        $console = new ConsoleSink($this->runOptions);
        // The per-script log is reached through the router rather than wired straight into
        // the Logger, because the task worker boots before it knows which task it will run
        // and the router lets that process file a job's output under the job's own name.
        // Every other process keeps its boot-time file for its whole life.
        $this->processLogRouter->useBaseSink(
            new FileLogSink($this->monotonicClock, $this->config, $this->runOptions, $this->config->getLogFile()),
            $this->config->logsToTaskLog(),
        );
        // app.log is the source-tagged cross-component overview. It rides the persisted
        // channel like the script log, with no floor of its own, so `minimum_log_level =
        // debug` shows debug here too. A line a task log holds reaches it only at warning
        // and above, as AppLogSink says. See docs/LOGGING.md "Files".
        $appLog = new AppLogSink(
            new FileLogSink($this->monotonicClock, $this->config, $this->runOptions, $this->config->getMainLogFile(), true),
            $this->processLogRouter,
        );

        $pid = getmypid();

        // One clock, shared with the capture sink. A job-log line stamped from a second
        // LogClock could differ from the lines around it by a timezone setting read a moment
        // later, in a file whose value is that its lines are in order.
        $clock = new LogClock($this->config);
        $this->taskLogCapture->useClock($clock);
        // A process started with `TASK_JOB_ID` already set is a child of that job, such as a
        // scan lane or Read Missing MediaInfo's child, and keeps its lines for the job's own process to save.
        // It is read here, at boot, because a worker sets its own job's id later.
        $this->taskLogCapture->useChildLog($this->jobChildLog, (int) getenv('TASK_JOB_ID'));

        $logger = new Logger(
            $this->resolveConsoleThreshold(),
            $this->resolvePersistedThreshold(),
            $clock,
            $this->config->getScriptName(),
            $pid === false ? 0 : $pid,
            $console,
            [$this->processLogRouter, $appLog],
            // The shared capture singleton is the capture channel. A record that clears
            // the Logger's capture gate lands in its buffers by fan-out, and the batch
            // pipeline drives its per-file scopes through BatchContext rather than through
            // the Logger.
            $this->taskLogCapture,
            $this->resolveCaptureThreshold(),
            $this->eventBuffer,
            static fn(): int => max(0, (int) getenv('TASK_JOB_ID')),
            // The live file a viewer follows. It follows the capture threshold, so it holds
            // what the saved log will, plus debug while a viewer asks for detail.
            $this->liveLogSink,
            $this->addressRedactor,
            $this->requestLogContext->requestId(...),
        );

        $logDir = $this->config->getLogDir();
        $logger->registerExceptionLog(
            DatabaseException::class,
            new FileLogSink($this->monotonicClock, $this->config, $this->runOptions, $logDir . '/' . LogPaths::DATABASE_ERRORS_LOG),
        );
        $logger->registerExceptionLog(
            CommandException::class,
            new FileLogSink($this->monotonicClock, $this->config, $this->runOptions, $logDir . '/' . LogPaths::COMMAND_ERRORS_LOG),
        );

        return $logger;
    }

    /**
     * Routes this process's log lines to `<log dir>/<handle>.log` until the returned scope
     * is closed. {@see ProcessLogRouter} says why a job's own log file would otherwise hold
     * none of its output.
     *
     * Two cases hand back an already-closed {@see ProcessLogScope::inactive()} token rather
     * than redirecting, so a caller can always `close()` in a `finally`:
     *
     *  - a handle that sanitizes away to nothing, leaving no file to name;
     *  - a handle whose file is already this process's log. A scan's lane children resolve
     *    `<handle>.log` at boot from TASK_HANDLE, and opening the same path a second time in
     *    one process would double every line and race two handles through rotation.
     *
     * A run whose Write to Log File option is off passes `$writesLogFile` as false. Then no log
     * file takes a line of it until the scope closes, and the saved task log, the live log, and the
     * Events page take them as they always do.
     *
     * @param string $handle The task's handle, such as `library-scan`.
     */
    public function beginTaskLogScope(string $handle, bool $writesLogFile = true): ProcessLogScope
    {
        $endChoice = $this->runOptions->decideRunLogFile($writesLogFile);
        $redirection = $this->redirectToTaskLog($handle);
        if ($writesLogFile && !$redirection->isActive()) {
            $endChoice();

            return $redirection;
        }

        return new ProcessLogScope(static function () use ($redirection, $endChoice): void {
            $redirection->close();
            $endChoice();
        });
    }

    private function redirectToTaskLog(string $handle): ProcessLogScope
    {
        $name = LogPaths::taskLogName($handle);
        if ($name === '') {
            return ProcessLogScope::inactive();
        }

        $path = LogPaths::taskLogFile($this->config->getLogDir(), $handle);
        if ($path === $this->config->getLogFile()) {
            return ProcessLogScope::inactive();
        }

        return $this->processLogRouter->redirectTo(new FileLogSink($this->monotonicClock, $this->config, $this->runOptions, $path));
    }

    /**
     * The files channel, which defaults to `info` and takes the configured
     * `minimum_log_level`.
     *
     * CLI flags do not apply here, because the console is the ergonomic surface and this is
     * the durable record. `minimum_log_level` is a config.json-owned key, read off Config,
     * which ConfigSettingsHydrator refreshes per request, rather than through an app_settings
     * overlay.
     */
    private function resolvePersistedThreshold(): LogThreshold
    {
        return LogThreshold::tryFromName($this->config->getMinimumLogLevel()) ?? LogThreshold::Info;
    }

    /**
     * The task-capture channel, which defaults to `info` and takes the configured
     * `task_log_level`.
     *
     * It is independent of both other channels, so `minimum_log_level = debug` does not
     * bloat runtime.db and a CLI flag never touches the stored task history. It has the same
     * config.json ownership as the persisted channel.
     */
    private function resolveCaptureThreshold(): LogThreshold
    {
        return LogThreshold::tryFromName($this->config->getTaskLogLevel()) ?? LogThreshold::Info;
    }

    /**
     * The console channel, which defaults to `info` and takes CLI flags alone.
     *
     * Verbose is applied before debug, so debug wins when both are set, and silent wins over
     * both. `minimum_log_level` plays no role, so keeping it at debug for the files does not
     * fill every manual terminal run.
     */
    private function resolveConsoleThreshold(): LogThreshold
    {
        $threshold = LogThreshold::Info;

        if ($this->runOptions->isLogReasoning()) {
            $threshold = LogThreshold::Verbose;
        }
        if ($this->runOptions->isDebug()) {
            $threshold = LogThreshold::Debug;
        }
        if ($this->runOptions->isSilent()) {
            $threshold = LogThreshold::Silent;
        }

        return $threshold;
    }
}
