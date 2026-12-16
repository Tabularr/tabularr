<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PerfTrace;

/**
 * Appends log lines to one file through a persistent handle.
 *
 * One class serves three roles: the per-script log, the shared app.log with its source-tag
 * prefix, and the per-exception-class detail files. The sink applies no level gate of its
 * own. {@see Logger} owns channel gating, and a file sink emits only when the Logger's
 * persisted-channel gate admits the record, so a runtime threshold change from the web
 * settings page propagates without touching the sinks.
 *
 * Lines are written without ANSI color, through {@see DisplayUtils::stripColor()}, because
 * color belongs to stdout and in a file it breaks grep.
 *
 * It never throws, under locked decision 1. A failed open or write closes the handle and
 * retries once on the next write, and a second consecutive failure suspends the sink for
 * {@see SettingsRegistry::LOG_SINK_RETRY_COOLDOWN_SECONDS} and emits one stderr note. The
 * suspension is a cooldown rather than a latch, as {@see handleFailure()} says. Directory
 * creation is lazy, here rather than in a throwing constructor. File logging is gated on
 * {@see RunOptions::logsToFile()}, and there is no dry-run suppression, under locked decision 6.
 *
 * The file rotates when the next line would take it past `logging.max_log_file_mb`, or when
 * its first line is {@see SettingsRegistry::LOG_ROTATION_AGE_DAYS} old. The age test is what
 * lets `logging.retention_days` reach a log that grows slowly, because only an archive
 * expires. The size test waits until this process has loaded its database settings, as
 * {@see maxBytes()} says.
 *
 * The open handle is periodically checked against the path it came from, because an external
 * rotator can move the file out from under it. See {@see handleIsDetached()}.
 */
final class FileLogSink implements LogSink
{
    /** @var resource|null */
    private $handle = null;
    private bool $disabled = false;
    private int $consecutiveFailures = 0;
    /** The monotonic time the suspension expires. It is meaningful only while {@see $disabled}. */
    private float $retryAt = 0.0;
    /** True once the suspension note has gone to stderr, which happens once per process. */
    private bool $failureNoticed = false;

    /**
     * The tracked file size, so the rotation check does not stat the file per line.
     *
     * -1 means unknown, after a fresh open, a rotation or a failure, and the next write
     * performs a real stat. {@see $bytesSinceStat} forces a periodic re-stat every
     * {@see SettingsRegistry::LOG_SINK_SIZE_RECHECK_BYTES}, so an append by another process
     * to a shared file such as app.log is observed and the rotation overshoot stays bounded.
     */
    private int $approxSize = -1;
    private int $bytesSinceStat = 0;
    /** The monotonic time of the last real stat, which {@see SettingsRegistry::LOG_SINK_RECHECK_SECONDS} bounds. */
    private float $statAt = 0.0;

    /**
     * @param int|null $retryCooldownSeconds How long a suspended sink waits before trying
     *        the file again. Null takes
     *        {@see SettingsRegistry::LOG_SINK_RETRY_COOLDOWN_SECONDS}. It is a knob rather
     *        than a setting: nothing in the app overrides it, and a caller that needs the
     *        backoff to be immediate has somewhere to say so.
     * @param (\Closure(string): void)|null $stderrSink Where the one-time suspension note
     * goes. Null takes {@see defaultStderrSink()}. It is the same kind of knob, for the
     * reason {@see \App\Core\Logging\BootError} has one: a test that drives this sink into
     * suspension otherwise puts those bytes on the runner's real STDERR, and Infection reads
     * a non-empty STDERR as a failing suite and refuses the whole directory while PHPUnit
     * prints `OK`. See docs/TESTING.md "Mutation testing traps", trap 8. It is per-instance
     * rather than a process-wide static, because this sink is an ordinary injected object and
     * a leaked static would silence the notice for every later test.
     */
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly Config $config,
        private readonly RunOptions $runOptions,
        private readonly string $filePath,
        private readonly bool $withSourceTag = false,
        private readonly ?int $retryCooldownSeconds = null,
        private readonly ?\Closure $stderrSink = null,
    ) {}

    /**
     * The real sink, which is stderr under the CLI SAPI, guarded because the constant is
     * undefined under some SAPIs and a web request has no console to warn.
     *
     * It is public so a test can assert that the default is this rather than a swallowing
     * stub. The suspension note is the only signal that logging has gone quiet.
     *
     * The write raises nothing. A task worker's stderr is a file under the data root, so on
     * a full disk the note about the full disk would otherwise end the worker through the
     * CLI error handler.
     *
     * @return \Closure(string): void
     */
    public static function defaultStderrSink(): \Closure
    {
        return static function (string $text): void {
            if (PHP_SAPI === 'cli' && defined('STDERR')) {
                @fwrite(STDERR, $text);
            }
        };
    }

    public function write(LogRecord $record): void
    {
        if ($this->disabled) {
            if ($this->monotonicClock->now() < $this->retryAt) {
                return;
            }
            // The cooldown is served, so the file gets another attempt. A target that is
            // still broken fails and re-arms the cooldown, and one that has come back,
            // after the disk freed or the directory was recreated, resumes on its own.
            $this->disabled = false;
            $this->consecutiveFailures = 0;
        }

        if (!$this->runOptions->logsToFile()) {
            return;
        }

        // ANSI color is stripped here rather than at the 108 call sites that emit it,
        // because a file is read with grep and tail, where escape bytes break searches.
        // {@see ConsoleSink} renders from $record->message and keeps its color.
        $rendered = $this->withSourceTag ? $record->toMainLogLine() : $record->toLine();
        $line = DisplayUtils::stripColor($rendered) . PHP_EOL;

        $perfMark = PerfTrace::mark();
        if ($this->writeLine($line)) {
            PerfTrace::add('log_file_write', $perfMark);
            $this->consecutiveFailures = 0;
            return;
        }
        PerfTrace::add('log_file_write', $perfMark);
        $this->handleFailure();
    }

    /**
     * Releases the open handle. The sink stays usable, and a later write reopens the file.
     *
     * It exists for {@see ProcessLogRouter}, which builds one of these per task job on a
     * worker that drains jobs for hours. Waiting for refcounting to free the object would
     * leave the timing of a descriptor release to chance, and on Windows an open handle is
     * what makes a later rotation's rename fail.
     */
    public function close(): void
    {
        if (is_resource($this->handle)) {
            @fclose($this->handle);
        }
        $this->handle = null;
        // The next write re-stats, because this sink can be reopened long after the file
        // it tracked was rotated or appended to by someone else.
        $this->approxSize = -1;
        $this->bytesSinceStat = 0;
    }

    private function writeLine(string $line): bool
    {
        // Rotation runs first, and may close the handle, then the current file is opened
        // once.
        if (!$this->rotateIfExceeded(strlen($line))) {
            return false; // The rename failed, which counts as a write failure.
        }
        if (!$this->ensureOpen()) {
            return false;
        }

        $handle = $this->handle;
        // Nothing between the lock and its release may raise a diagnostic. A write that
        // fails, on a full disk say, raises a notice, the CLI error handler hands it to
        // BootError, and BootError appends to this same file through a second handle that
        // waits on this one's lock forever. Every process that logs then waits behind it.
        if (!is_resource($handle) || !@flock($handle, LOCK_EX)) {
            return false;
        }
        $bytes = @fwrite($handle, $line);
        if ($bytes !== false && $bytes < strlen($line)) {
            // A write that filled the disk kept part of the line, and the next line would
            // join it. The part is cut off again, under the same lock, so the file still
            // ends on a whole line and the line counts as lost.
            LogFileAppend::cutShortWrite($handle, $bytes);
            $bytes = false;
        }
        @flock($handle, LOCK_UN);
        if ($bytes !== false) {
            $this->approxSize += $bytes;
            $this->bytesSinceStat += $bytes;
        }
        return $bytes !== false;
    }

    private function ensureOpen(): bool
    {
        if (is_resource($this->handle)) {
            return true;
        }

        $dir = dirname($this->filePath);
        if ($dir !== '' && !is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        // Close-on-exec, so no child this process starts inherits the handle. A lock lives
        // as long as any process holds the handle it was taken through.
        $handle = @fopen($this->filePath, LogPaths::APPEND_MODE);
        if ($handle === false) {
            return false;
        }
        $this->handle = $handle;
        return true;
    }

    /**
     * The periodic filesystem sync, and the rotation it may trigger.
     *
     * Two jobs share one recheck, because both need the same fresh view of the file:
     *
     *  - reattachment drops a handle that no longer refers to `$filePath`, so the open
     *    below re-creates it, through {@see handleIsDetached()};
     *  - rotation moves the file to a timestamped archive, named by {@see LogArchive}, when
     *    the next line would push it past the configured cap, or when its first line is
     *    {@see SettingsRegistry::LOG_ROTATION_AGE_DAYS} old.
     *
     * It returns false only when the rename fails, so the caller can apply the failure rule.
     *
     * The archive just made stays plain. Every other process appending to this log goes on
     * writing into it until its own recheck, and gzipping it now would delete those lines
     * with the plain file. A rotation instead compresses this log's archives that have
     * settled, so this process pays the gzip cost once per rotation rather than per write.
     * A failed compression is not a write failure: the plain archive stays and the
     * maintenance task's sweep compresses it later.
     */
    private function rotateIfExceeded(int $incoming): bool
    {
        $maxBytes = $this->maxBytes();
        $now = $this->monotonicClock->now();

        // The fast path skips the stat while the size is known, neither periodic recheck is
        // due, and the tracked size does not break the cap. A projected cap crossing falls
        // through to a real stat first, so a stale in-memory figure alone never triggers a
        // rotation. The age test runs only on the real stat, which the time recheck brings
        // round at least once a minute. With the cap off, at `max_log_file_mb <= 0`, the
        // rechecks stay, because they are also the only thing that spots an external
        // rotation.
        if ($this->approxSize >= 0
            && $this->bytesSinceStat < SettingsRegistry::LOG_SINK_SIZE_RECHECK_BYTES
            && $now - $this->statAt < SettingsRegistry::LOG_SINK_RECHECK_SECONDS
            && !self::exceedsCap($maxBytes, $this->approxSize + $incoming)
        ) {
            return true;
        }

        clearstatcache(true, $this->filePath);
        $size = $this->sizeOnDisk();

        $handle = $this->handle;
        if (is_resource($handle) && $this->handleIsDetached($handle)) {
            @fclose($handle);
            $this->handle = null;
            // The handle no longer refers to this path, so the tracked size describes the
            // wrong file and the size below is re-stated from the name.
            clearstatcache(true, $this->filePath);
            $size = $this->sizeOnDisk();
        }
        // A size that cannot be read decides no rotation, and the next write asks again.
        if ($size === null) {
            return true;
        }

        $this->approxSize = $size;
        $this->bytesSinceStat = 0;
        $this->statAt = $now;
        if (!self::exceedsCap($maxBytes, $size + $incoming) && !$this->firstLineExpired($size, time())) {
            return true;
        }

        if (is_resource($this->handle)) {
            @fclose($this->handle);
        }
        $this->handle = null;
        $this->approxSize = -1; // The post-rotation file starts fresh, so the next write re-stats.

        $archive = LogArchive::rotationTarget($this->filePath, time());
        if ($archive === null) {
            return false;
        }

        if (@rename($this->filePath, $archive) === false) {
            // A sibling worker sharing this file, such as app.log, may have rotated it a
            // moment ago, leaving no source. That is a completed rotation rather than a
            // write failure, and it does not count towards the suspension.
            clearstatcache(true, $this->filePath);
            return !is_file($this->filePath);
        }

        LogArchive::compressSettled($this->filePath, time());

        return true;
    }

    /**
     * True when `$handle` no longer refers to the file `$filePath` names.
     *
     * An external rotator, whether logrotate, a deploy script or an operator with `mv`,
     * renames or replaces the log without telling the process holding it open. The handle
     * survives that, because POSIX binds it to the inode rather than the name, so every
     * later append lands in a file nothing reads while the freshly created log sits at zero
     * bytes. Under FrankenPHP worker mode the process lives for days, so the log stays dark
     * until the next deploy. A rotation performed by this class is unaffected, because it
     * closes the handle before renaming.
     *
     * Identity is the device and inode pair, which a rename cannot change, so a mismatch
     * proves the name points elsewhere. Windows reports 0 for both and falls back to size,
     * which cannot shrink under an append-only handle. The fallback is needed, because PHP
     * opens the file shared enough that a rename underneath it succeeds there too. The two
     * stats are ordered handle first, so a sibling appending between them can only inflate
     * the name's size, which suppresses a false positive rather than manufacturing one.
     *
     * @param resource $handle
     */
    private function handleIsDetached($handle): bool
    {
        $open = @fstat($handle);
        if (!is_array($open)) {
            // The handle cannot be identified, and reopening cannot lose lines.
            return true;
        }

        clearstatcache(true, $this->filePath);
        $named = @stat($this->filePath);
        if (!is_array($named)) {
            // The name is gone, rotated away with no replacement created. Nothing reads
            // the open handle, so ensureOpen() creates the file afresh.
            return true;
        }

        $openInode = (int) ($open['ino'] ?? 0);
        $namedInode = (int) ($named['ino'] ?? 0);
        if ($openInode !== 0 || $namedInode !== 0) {
            return $openInode !== $namedInode
                || (int) ($open['dev'] ?? 0) !== (int) ($named['dev'] ?? 0);
        }

        return (int) ($named['size'] ?? 0) < (int) ($open['size'] ?? 0);
    }

    /**
     * The size cap in bytes, or 0 for none. It is 0 until this process has loaded its database
     * settings, because before that the setting reads as its registry default. A process's
     * first lines are written before the load, and a cap taken from the default would rotate
     * a log the user sized larger each time a process starts. No line is held back meanwhile.
     */
    private function maxBytes(): int
    {
        if (!$this->config->hasDatabaseSettings()) {
            return 0;
        }
        $maxMb = $this->config->settingInt('logging.max_log_file_mb');
        return $maxMb > 0 ? $maxMb * 1024 * 1024 : 0;
    }

    /** True when `$size` bytes break a cap of `$maxBytes`, where zero or less means no cap. */
    private static function exceedsCap(int $maxBytes, int $size): bool
    {
        return $maxBytes > 0 && $size > $maxBytes;
    }

    /**
     * True when the file's first line is old enough that the file rotates by age. A file
     * whose first line carries no timestamp of ours is retired by the size cap alone.
     */
    private function firstLineExpired(int $size, int $now): bool
    {
        $firstLineAt = $size > 0 ? LogClock::firstLineTime($this->filePath) : null;

        return $firstLineAt !== null
            && $now - $firstLineAt >= SettingsRegistry::LOG_ROTATION_AGE_DAYS * 86400;
    }

    private function handleFailure(): void
    {
        // Any handle is closed so the next write retries a fresh open, and the tracked size
        // is dropped, because whatever failed may have left the file in any state.
        if (is_resource($this->handle)) {
            @fclose($this->handle);
        }
        $this->handle = null;
        $this->approxSize = -1;

        $this->consecutiveFailures++;
        if ($this->consecutiveFailures < 2) {
            return;
        }

        // The sink backs off rather than latching. A permanent flag under FrankenPHP worker
        // mode lasts until the next deploy, so a target unwritable for a moment takes its
        // log down for days. A cooldown bounds the retry rate, at one failed open per window
        // for a broken target, and lets logging resume by itself.
        $this->disabled = true;
        $this->retryAt = $this->monotonicClock->now()
            + ($this->retryCooldownSeconds ?? SettingsRegistry::LOG_SINK_RETRY_COOLDOWN_SECONDS);

        // Once per process. The cooldown re-arms indefinitely, and a line a minute would
        // drown the console someone is reading to diagnose it.
        if (!$this->failureNoticed) {
            $this->failureNoticed = true;
            ($this->stderrSink ?? self::defaultStderrSink())(
                'Logger: file logging suspended after repeated write failures to ' . $this->filePath . PHP_EOL
            );
        }
    }

    /** The log's size, 0 when it is not there, and null when it cannot be read. */
    private function sizeOnDisk(): ?int
    {
        if (!is_file($this->filePath)) {
            return 0;
        }
        // A sibling worker can rotate the file away between the two calls.
        $size = @filesize($this->filePath);

        return $size === false ? null : $size;
    }
}
