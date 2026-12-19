<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\Exceptions\AbstractException;
use App\Core\Models\LogLevel;
use App\Core\Net\AddressRedactor;
use App\Core\Utils\NameMark;

/**
 * The application logger.
 *
 * It routes each message through five independently gated channels, stamps every surviving
 * line into an immutable {@see LogRecord}, and dispatches it to that channel's sinks. It
 * performs no I/O itself and never throws, under locked decision 1, and a broken sink
 * degrades in place.
 *
 * Every threshold is owned here rather than pushed into the sinks, so a runtime change from
 * the web settings page propagates atomically:
 *
 *  - the console channel, {@see ConsoleSink}, gates on `consoleThreshold`, fixed at
 *    construction from the `--log-reasoning`, `--debug` and `--silent` CLI flags, with
 *    `minimum_log_level` playing no part;
 *  - the files channel, the script log and app.log, gates on `persistedThreshold` from
 *    `minimum_log_level`, with CLI flags playing no part. The web save path updates it at
 *    runtime;
 *  - the task-capture channel, {@see TaskLogCapture}, gates on `captureThreshold` from
 *    `task_log_level`, independently of the other two, so `minimum_log_level = debug` fills
 *    the files without bloating runtime.db and lowering `task_log_level` records debug into
 *    the task history without touching the files. It is mutable at runtime like the
 *    persisted threshold;
 *  - the events channel, {@see \App\Core\Events\EventBuffer}, gates on the fixed
 *    {@see self::EVENT_THRESHOLD}. It is neither configurable nor mutable, because
 *    {@see \App\Core\Events\EventRecorder} curates the events feed and this channel only
 *    captures what went wrong;
 *  - the live channel, {@see LiveLogSink}, gates on `captureThreshold` like the capture, so
 *    a viewer following a run sees what the saved log will hold. While a viewer asks for
 *    detail it admits debug as well, and that lowers no other channel.
 *
 * Every line passes through {@see LogText} and {@see AddressRedactor} before any channel sees
 * it, so no sink writes a control character, a forged line, a public address, a user's own host
 * name or a home folder name.
 *
 * Domain presentation lives in {@see \App\Tasks\Logging\BatchLogPresenter}. Logger keeps two
 * domain-neutral primitives, a pending preamble of lines emitted once before the next record
 * and a line prefix, so it imports nothing from the MediaProcessing or Tasks layers.
 */
final class Logger implements LoggerInterface
{
    /**
     * The events channel's floor.
     *
     * It is fixed, because a log line is not an event and nothing below a fault belongs in
     * `runtime.events` however the log thresholds are set.
     */
    private const LogThreshold EVENT_THRESHOLD = LogThreshold::Warning;

    private LogThreshold $persistedThreshold;
    private LogThreshold $captureThreshold;
    /**
     * The minimum {@see LogThreshold::rank()} any channel admits.
     *
     * A message whose {@see LogThreshold::levelRank()} is below it passes no channel, so
     * {@see log()} returns after one integer compare rather than running all four gates. It
     * is recomputed on construction and whenever a stored threshold changes at runtime,
     * through {@see setPersistedThresholdByName()} and {@see setCaptureThresholdByName()}.
     * The console and event thresholds are fixed, so there is no other invalidation.
     */
    private int $fastGateRank;
    private readonly LogClock $clock;
    private readonly string $sourceTag;
    private readonly int $pid;
    private readonly ConsoleSink $console;
    /** @var list<LogSink> The durable file sinks, the script log and app.log, gated on the persisted threshold. */
    private readonly array $fileSinks;
    /** The task-log capture sink, gated on the capture threshold, or null when not wired. */
    private readonly ?LogSink $captureSink;
    /** The events channel sink, gated on {@see EVENT_THRESHOLD}, or null when not wired. */
    private readonly ?LogSink $eventSink;
    /** The live channel sink, gated on the capture threshold or on detail, or null when not wired. */
    private readonly ?LiveLogSink $liveSink;

    /** @var array<string, FileLogSink> The per-exception-class detail sinks. */
    private array $exceptionSinks = [];

    /** @var list<string>|null The preamble consumed by the first record that passes the console gate. */
    private ?array $pendingConsolePreamble = null;
    /** @var list<string>|null The preamble consumed by the first record that passes the files gate. */
    private ?array $pendingFilePreamble = null;
    /** @var list<string>|null The preamble consumed by the first record that passes the capture gate. */
    private ?array $pendingCapturePreamble = null;
    /** @var list<string>|null The preamble consumed by the first record that passes the live gate. */
    private ?array $pendingLivePreamble = null;
    /** @var list<string> The lines of the preamble last set, which every copy holds. */
    private array $preambleLines = [];
    /** @var list<LogRecord>|null The preamble's records, built by the first channel to release it. */
    private ?array $preambleRecords = null;
    /** Prepended to every message line while set, which is the batch body indent. */
    private string $linePrefix = '';
    private int $recordSequence = 0;

    /**
     * @param list<LogSink> $fileSinks The script log and app.log, gated on the persisted
     *        threshold.
     * @param LogThreshold $captureThreshold The task-capture gate, from `task_log_level`.
     *        The Info default matches the registered setting default, so a construction site
     *        with no capture concern need not pass it. {@see LoggerFactory} resolves it
     *        explicitly from Config.
     * @param (\Closure(): int)|null $jobIdProvider Reads the current job at each record boundary.
     * @param LiveLogSink|null $liveSink The live channel, which follows the capture threshold.
     * @param AddressRedactor $addressRedactor Rewrites each line before any channel sees it.
     * @param (\Closure(): string)|null $requestIdProvider Reads the current web request's id at each record boundary.
     */
    public function __construct(
        private readonly LogThreshold $consoleThreshold,
        LogThreshold $persistedThreshold,
        LogClock $clock,
        string $sourceTag,
        int $pid,
        ConsoleSink $console,
        array $fileSinks = [],
        ?LogSink $captureSink = null,
        LogThreshold $captureThreshold = LogThreshold::Info,
        ?LogSink $eventSink = null,
        private readonly ?\Closure $jobIdProvider = null,
        ?LiveLogSink $liveSink = null,
        private readonly AddressRedactor $addressRedactor = new AddressRedactor(),
        private readonly ?\Closure $requestIdProvider = null,
    ) {
        $this->persistedThreshold = $persistedThreshold;
        $this->captureThreshold = $captureThreshold;
        $this->clock = $clock;
        $this->sourceTag = $sourceTag;
        $this->pid = $pid;
        $this->console = $console;
        $this->fileSinks = array_values($fileSinks);
        $this->captureSink = $captureSink;
        $this->eventSink = $eventSink;
        $this->liveSink = $liveSink;
        $this->recomputeFastGate();
    }

    /**
     * Recomputes {@see $fastGateRank}.
     *
     * It runs after every change to a stored threshold. The gate is derived from the
     * console, persisted, capture and live wiring, and a stale value would drop admissible
     * lines. Detail is not part of it, because it comes and goes with a viewer, so
     * {@see log()} asks the live sink below the gate instead.
     */
    private function recomputeFastGate(): void
    {
        $min = min($this->consoleThreshold->rank(), $this->persistedThreshold->rank());
        if ($this->captureSink !== null || $this->liveSink !== null) {
            $min = min($min, $this->captureThreshold->rank());
        }
        if ($this->eventSink !== null) {
            $min = min($min, self::EVENT_THRESHOLD->rank());
        }
        $this->fastGateRank = $min;
    }

    /** Registers a per-exception-class detail sink, which {@see logThrowable()} uses. */
    public function registerExceptionLog(string $exceptionClass, FileLogSink $sink): void
    {
        $this->exceptionSinks[$exceptionClass] = $sink;
    }

    /**
     * Close every log file this logger holds open.
     *
     * Nothing in the app calls it. A worker's log is open for the life of the process, and a
     * CLI script's is closed when the process ends, so there was never a moment to call one.
     * A caller that outlives its own logger and then has to read or remove the files it
     * wrote needs the handles released first, because on Windows an open handle refuses the
     * unlink.
     *
     * A sink reopens on the next write, so this releases the files rather than ending the
     * log.
     */
    public function closeFileSinks(): void
    {
        foreach ($this->fileSinks as $sink) {
            if ($sink instanceof FileLogSink || $sink instanceof AppLogSink) {
                $sink->close();
            }
            // The per-script log reaches this logger through the router rather than as a
            // sink of its own, so a check for FileLogSink alone leaves that file open.
            if ($sink instanceof ProcessLogRouter) {
                $sink->close();
            }
        }
        foreach ($this->exceptionSinks as $sink) {
            $sink->close();
        }
    }

    /**
     * Logs a Throwable.
     *
     * The main log line is one locatable line carrying the message and `file:line`, and the
     * stack trace is not appended to it. The trace is kept in the exception class's
     * registered detail file, in full, or at debug level when no file is registered, so it
     * is never dropped. See locked decision 9.
     */
    public function logThrowable(\Throwable $e, bool $logToMain = true): void
    {
        $exceptionClass = get_class($e);

        $logLevel = LogLevel::Error;
        $context = [];
        if ($e instanceof AbstractException) {
            $logLevel = LogLevel::tryFrom(strtolower($e->getLogLevel())) ?? LogLevel::Error;
            $context = $e->getContext();
        }

        $message = $e->getMessage();
        if ($context !== []) {
            // Malformed UTF-8 and a partial encode are tolerated rather than dropping the
            // line, and an unencodable context is left off entirely.
            $encoded = json_encode($context, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($encoded !== false) {
                $message .= ' ' . $encoded;
            }
        }

        $located = $message . ' :: ' . $e->getFile() . ':' . $e->getLine();
        $subtype = (new \ReflectionClass($e))->getShortName();

        if ($logToMain) {
            $this->log($logLevel, $located, null, null, $subtype);
        }

        $sink = $this->exceptionSinks[$exceptionClass] ?? null;
        if ($sink !== null) {
            $detail = $this->addressRedactor->redact(implode(PHP_EOL, LogText::lines($located . "\n" . $e->getTraceAsString())));
            $sink->write(new LogRecord($logLevel, $detail, $this->clock->nowFormatted(), $this->sourceTag, $this->pid, null, null, $subtype));
            return;
        }

        // With no per-class detail file, the trace goes to debug so it is not lost.
        $this->log(LogLevel::Debug, $e->getTraceAsString(), null, null, $subtype);
    }

    /**
     * The raw CLI stdout channel, for command output and `--list`.
     *
     * It bypasses every threshold, silent included, goes only to the console, and is never
     * captured to a task buffer or a file, under locked decision 5. Anything that belongs in
     * the stored task log is logged at info or above.
     *
     * @param string|string[] $message
     */
    public function echo(string|array $message): void
    {
        // The command line shows no markup, so a name a text marks is written as its words alone.
        foreach (explode("\n", NameMark::plain(is_string($message) ? $message : implode("\n", $message))) as $line) {
            $this->console->writeRaw($line);
        }
    }

    /** @param string|string[] $message */
    public function debug(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->log(LogLevel::Debug, $message, $category, $origin);
    }

    /** @param string|string[] $message */
    public function verbose(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->log(LogLevel::Verbose, $message, $category, $origin);
    }

    /** @param string|string[] $message */
    public function info(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->log(LogLevel::Info, $message, $category, $origin);
    }

    /** @param string|string[] $message */
    public function notice(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->log(LogLevel::Notice, $message, $category, $origin);
    }

    /** @param string|string[] $message */
    public function warning(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->log(LogLevel::Warning, $message, $category, $origin);
    }

    /** @param string|string[] $message */
    public function error(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->log(LogLevel::Error, $message, $category, $origin);
    }

    /**
     * @param string|string[] $messages
     */
    public function log(LogLevel $level, string|array $messages, ?string $category = null, ?string $origin = null, ?string $subtype = null, ?EventChain $chain = null): void
    {
        // Ahead of every gate, because a line no channel writes still shows that the run works.
        $this->liveSink?->markActive();

        // The fast gate. Below the minimum rank any channel admits, nothing downstream can
        // accept the line, so one integer compare replaces the gate checks in the common
        // suppressed-debug case. A viewer asking for detail is the one exception, and the
        // live sink answers that from a cached look at its watch file.
        if (LogThreshold::levelRank($level) < $this->fastGateRank
            && ($this->liveSink === null || !$this->liveSink->detailActive())
        ) {
            return;
        }

        // Five independent channel gates. The call returns only when all five deny.
        $consoleAllows = $this->consoleThreshold->allows($level);
        $persistAllows = $this->persistedThreshold->allows($level);
        $captureAllows = $this->captureSink !== null && $this->captureThreshold->allows($level);
        $eventAllows = $this->eventSink !== null && self::EVENT_THRESHOLD->allows($level);
        $liveAllows = $this->liveSink !== null
            && ($this->captureThreshold->allows($level) || $this->liveSink->detailActive());
        if (!$consoleAllows && !$persistAllows && !$captureAllows && !$eventAllows && !$liveAllows) {
            return;
        }

        $messages = array_map($this->addressRedactor->redact(...), $this->splitLines($messages));

        // The line prefix, which is the batch body indent, is applied once to the message
        // lines before channel fan-out and only when the console is formatting. File lines
        // carry the indent too.
        if ($this->linePrefix !== '' && $this->console->isFormatting()) {
            foreach ($messages as $key => $message) {
                $messages[$key] = $this->linePrefix . $message;
            }
        }

        // Console-side presentation happens only when the console will emit, so a file-only
        // record does not clear an open progress counter or emit a blank line.
        $consolePreamble = [];
        if ($consoleAllows) {
            $this->console->clearProgress();
            if ($this->pendingConsolePreamble !== null) {
                $this->console->blankLine();
                $consolePreamble = $this->pendingConsolePreamble;
                $this->pendingConsolePreamble = null;
            }
        }

        // One timestamp for the whole call, so every line and sink agrees.
        $timestamp = $this->clock->nowFormatted();

        // A preamble is written at info with no category on every channel, whatever the
        // level of the record that releases it, so a header never reads as a warning or as
        // the releasing component's line. The events channel never receives it.
        if ($consoleAllows) {
            foreach ($consolePreamble as $message) {
                $this->console->write(new LogRecord(LogLevel::Info, $message, $timestamp, $this->sourceTag, $this->pid));
            }
            foreach ($messages as $message) {
                $this->console->write(new LogRecord($level, $message, $timestamp, $this->sourceTag, $this->pid, $category, $origin, $subtype));
            }
        }

        $this->releasePreamble($timestamp, $persistAllows, $captureAllows, $liveAllows);

        if ($persistAllows || $captureAllows || $eventAllows || $liveAllows) {
            // One call is one Events row. The lines a newline split, such as a file name
            // holding one, would otherwise each be a row, one of them reading `Break.mkv"`.
            $eventPerLine = $eventAllows && count($messages) === 1;
            foreach ($messages as $message) {
                $this->emit($level, $message, $timestamp, $persistAllows, $captureAllows, $eventPerLine, $liveAllows, $category, $origin, $subtype, $chain);
            }
            if ($eventAllows && !$eventPerLine && $messages !== []) {
                $this->dispatch(
                    new LogRecord($level, LogText::joined($messages), $timestamp, $this->sourceTag, $this->pid, $category, $origin, $subtype, eventChain: $chain),
                    false,
                    false,
                    true,
                    false,
                );
            }
        }

        // Every sink has the call's lines and no file lock is held, so the events channel may
        // land them now. Its own lines then follow this call's rather than splitting them.
        if ($eventAllows && $this->eventSink instanceof AfterLogCallSink) {
            $this->eventSink->afterLogCall();
        }
    }

    /**
     * Writes a debug line only a viewer watching this run with detail on receives, such as
     * a tool's progress. The files, the capture and the console never see it, and with no
     * viewer asking it costs one cached check.
     */
    public function detail(string $message, ?string $category = null): void
    {
        if ($this->liveSink === null || !$this->liveSink->detailActive()) {
            return;
        }
        $timestamp = $this->clock->nowFormatted();
        $this->releasePreamble($timestamp, false, false, true);
        foreach ($this->splitLines($message) as $line) {
            $this->emit(LogLevel::Debug, $this->addressRedactor->redact($line), $timestamp, false, false, false, true, $category, null, null);
        }
    }

    /**
     * Each durable channel releases its own preamble copy with the first record it admits.
     *
     * Invariant: one preamble is one set of records, whichever channel releases it first
     * and however late the others follow. The copies are set and cleared together, so they
     * hold the same lines, and a channel that releases after another sends the records the
     * first one built. The live file then holds the header a debug line released under the
     * identity the saved log gives it, so the viewer sees it once.
     */
    private function releasePreamble(string $timestamp, bool $persistAllows, bool $captureAllows, bool $liveAllows): void
    {
        $toFiles = $persistAllows && $this->takeFilePreamble() !== [];
        $toCapture = $captureAllows && $this->takeCapturePreamble() !== [];
        $toLive = $liveAllows && $this->takeLivePreamble() !== [];
        if (!$toFiles && !$toCapture && !$toLive) {
            return;
        }
        $this->preambleRecords ??= array_map(
            fn(string $message): LogRecord => $this->record(LogLevel::Info, $message, $timestamp, null, null, null),
            $this->preambleLines,
        );
        foreach ($this->preambleRecords as $record) {
            $this->dispatch($record, $toFiles, $toCapture, false, $toLive);
        }
    }

    /** @return list<string> */
    private function takeFilePreamble(): array
    {
        $lines = $this->pendingFilePreamble ?? [];
        $this->pendingFilePreamble = null;
        return $lines;
    }

    /** @return list<string> */
    private function takeCapturePreamble(): array
    {
        $lines = $this->pendingCapturePreamble ?? [];
        $this->pendingCapturePreamble = null;
        return $lines;
    }

    /** @return list<string> */
    private function takeLivePreamble(): array
    {
        $lines = $this->pendingLivePreamble ?? [];
        $this->pendingLivePreamble = null;
        return $lines;
    }

    /**
     * Builds a record for one durable message line and fans it to each channel whose gate
     * allows it: the file sinks, the capture, the events and the live file.
     *
     * {@see log()} writes the console separately, because its preamble copy and its
     * progress-clear are gated independently.
     */
    private function emit(
        LogLevel $level,
        string $message,
        string $timestamp,
        bool $persistAllows,
        bool $captureAllows,
        bool $eventAllows,
        bool $liveAllows,
        ?string $category,
        ?string $origin,
        ?string $subtype,
        ?EventChain $chain = null,
    ): void {
        $this->dispatch(
            $this->record($level, $message, $timestamp, $category, $origin, $subtype, $chain),
            $persistAllows,
            $captureAllows,
            $eventAllows,
            $liveAllows,
        );
    }

    /** Stamps one durable message line with this process's identity and the next sequence. */
    private function record(LogLevel $level, string $message, string $timestamp, ?string $category, ?string $origin, ?string $subtype, ?EventChain $chain = null): LogRecord
    {
        return new LogRecord(
            $level,
            $message,
            $timestamp,
            $this->sourceTag,
            $this->pid,
            $category,
            $origin,
            $subtype,
            jobId: $this->jobIdProvider !== null ? ($this->jobIdProvider)() : 0,
            sequence: ++$this->recordSequence,
            requestId: $this->requestIdProvider !== null ? ($this->requestIdProvider)() : '',
            eventChain: $chain,
        );
    }

    private function dispatch(LogRecord $record, bool $persistAllows, bool $captureAllows, bool $eventAllows, bool $liveAllows): void
    {
        if ($persistAllows) {
            foreach ($this->fileSinks as $sink) {
                $sink->write($record);
            }
        }

        if ($captureAllows && $this->captureSink !== null) {
            $this->captureSink->write($record);
        }

        if ($eventAllows && $this->eventSink !== null) {
            $this->eventSink->write($record);
        }

        if ($liveAllows && $this->liveSink !== null) {
            $this->liveSink->write($record);
        }
    }

    /**
     * Normalizes a message into the lines {@see LogText} makes of it.
     *
     * @param string|string[] $message
     * @return list<string>
     */
    private function splitLines(string|array $message): array
    {
        if (is_string($message)) {
            return LogText::lines($message);
        }

        return array_merge(...array_map(LogText::lines(...), array_values($message)));
    }

    // Domain-neutral presentation primitives, driven by BatchLogPresenter.

    /**
     * Queues lines to be emitted once, immediately before the next record a channel admits.
     *
     * The console, the files, the task capture and the live file each keep their own copy,
     * because they gate separately. With the files at debug and the capture at info, one
     * shared copy is consumed by a debug line into the files alone, and the task history
     * never names the file. A channel that admits nothing before the next replacement never
     * writes the lines, so a file that logs nothing at a channel's threshold leaves no
     * header there.
     *
     * @param list<string> $lines
     */
    public function setPendingPreamble(array $lines): void
    {
        $normalized = $lines === [] ? null : array_map($this->addressRedactor->redact(...), $this->splitLines($lines));
        $this->pendingConsolePreamble = $normalized;
        $this->pendingFilePreamble = $normalized;
        $this->pendingCapturePreamble = $normalized;
        $this->pendingLivePreamble = $normalized;
        $this->preambleLines = $normalized ?? [];
        $this->preambleRecords = null;
    }

    public function clearPendingPreamble(): void
    {
        $this->pendingConsolePreamble = null;
        $this->pendingFilePreamble = null;
        $this->pendingCapturePreamble = null;
        $this->pendingLivePreamble = null;
        $this->preambleLines = [];
        $this->preambleRecords = null;
    }

    /** The prefix prepended to every message line while set. An empty string clears it. */
    public function setLinePrefix(string $prefix): void
    {
        $this->linePrefix = $prefix;
    }

    // The console and progress facade. The state lives in ConsoleSink.

    public function closeProgress(bool $force = false): void
    {
        $this->console->clearProgress($force);
    }

    /**
     * Writes a live in-place progress counter, such as "File: 3/57".
     *
     * It delegates to the console sink, which owns the progress-open state and clears the
     * counter before the next full log line.
     */
    public function writeProgressCounter(string $message): void
    {
        $this->console->progress($message);
    }

    public function setDirectOutputEnabled(bool $value): void
    {
        $this->console->setEnabled($value);
    }

    // Thresholds.

    /**
     * Resolves a threshold name, case-insensitively, and applies it to the persisted files
     * channel.
     *
     * It returns false for an unknown name and leaves the current threshold unchanged. The
     * console threshold is fixed at construction from CLI flags and has no setter.
     */
    public function setPersistedThresholdByName(string $name): bool
    {
        $resolved = LogThreshold::tryFromName($name);
        if ($resolved === null) {
            return false;
        }

        $this->persistedThreshold = $resolved;
        $this->recomputeFastGate();
        return true;
    }

    /**
     * The contract of {@see setPersistedThresholdByName()}, for the task-capture channel and
     * its `task_log_level`.
     *
     * The web save path and the per-request refresh call it, so a settings change reaches
     * the long-lived worker-mode Logger.
     */
    public function setCaptureThresholdByName(string $name): bool
    {
        $resolved = LogThreshold::tryFromName($name);
        if ($resolved === null) {
            return false;
        }

        $this->captureThreshold = $resolved;
        $this->recomputeFastGate();
        return true;
    }

    public function getPersistedThreshold(): LogThreshold
    {
        return $this->persistedThreshold;
    }

    public function getCaptureThreshold(): LogThreshold
    {
        return $this->captureThreshold;
    }

    public function getConsoleThreshold(): LogThreshold
    {
        return $this->consoleThreshold;
    }
}
