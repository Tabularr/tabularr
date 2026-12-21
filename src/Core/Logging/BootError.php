<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Net\AddressRedactor;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;

/**
 * The dependency-free panic logger for bootstrap and container-resolution failures.
 *
 * A broken DI container, from bad definitions or missing config, leaves no Logger, no Config
 * and no Result to reach for. This class handles an uncaught boot-time error by reading
 * config.json directly, computing target paths through LogPaths, and writing a formatted
 * error line to the same files the real Logger uses, plus stderr for detached workers.
 *
 * Every step is wrapped so capture() never throws, even when config.json is missing or the
 * log directory is unwritable. The last resort is {@see fallbackLogPath()}.
 *
 * The class may reference only LogPaths, SystemTimezone, AppDataRoot, SettingsRegistry,
 * native PHP functions and \Throwable, and nothing from the DI container.
 * {@see SettingsRegistry} qualifies on the same terms as LogPaths, as a static catalog with no
 * constructor and no DI registration.
 */
final class BootError
{
    /**
     * A config path for testing. When it is null the active config.json resolves through
     * {@see AppDataRoot::configJsonPath()}. Only a test sets it.
     */
    private static ?string $customConfigPath = null;

    /**
     * Overrides the config.json path BootError reads from, and resets to the default when
     * called with null.
     *
     * It is for a test that points BootError at a fixture config so the real config.json is
     * never touched.
     */
    public static function setConfigPath(?string $path): void
    {
        self::$customConfigPath = $path;
    }

    /**
     * Where every line goes on top of the log files, which is stderr, because a detached
     * worker's stderr redirect is its log. Null means {@see defaultStderrSink()}.
     *
     * It is replaceable for a testing reason rather than a production one. A unit test whose
     * subject reports through this class puts those bytes on the real STDERR, and Infection
     * reads a non-empty STDERR as a failing suite and refuses the whole directory even while
     * PHPUnit prints `OK`. See docs/TESTING.md "Mutation testing traps", trap 8. That is what kept
     * `src/Config/Loading/DirectoryValidator` unmutatable. Nothing in production sets it.
     *
     * @var (\Closure(string): void)|null
     */
    private static ?\Closure $stderrSink = null;

    /**
     * Redirects the stderr half of every write, and restores it when called with null.
     *
     * Only a test sets it, and a test resets it in `tearDown()`. It is process-wide static
     * state, and a leaked sink silences boot errors for every test after it.
     *
     * @param (\Closure(string): void)|null $sink null restores {@see defaultStderrSink()}
     */
    public static function setStderrSink(?\Closure $sink): void
    {
        self::$stderrSink = $sink;
    }

    /**
     * The real sink, which is stderr.
     *
     * Only the CLI defines the STDERR constant. FrankenPHP and the built-in server write
     * through php://stderr, which is the same descriptor, so under systemd the banner and a
     * boot error reach the journal and in a container they reach its log.
     *
     * It is public so a test can assert that the default is this rather than a swallowing
     * stub. A seam whose default is wrong takes production's only pre-DI output channel with
     * it.
     *
     * @return \Closure(string): void
     */
    public static function defaultStderrSink(): \Closure
    {
        return static function (string $text): void {
            if (defined('STDERR')) {
                @fwrite(STDERR, $text);

                return;
            }
            $stream = @fopen('php://stderr', 'wb');
            if ($stream !== false) {
                @fwrite($stream, $text);
                fclose($stream);
            }
        };
    }

    /**
     * Writes one already-formatted block to stderr, through the seam.
     */
    private static function writeToStderr(string $text): void
    {
        (self::$stderrSink ?? self::defaultStderrSink())($text);
    }

    /**
     * Formats a captured boot-time error and writes it to every available target.
     *
     * The targets are the shared main log, app.log resolved through LogPaths and
     * config.json, the per-process log named `{scriptName}.log`, and stderr, so a detached
     * worker's redirect log captures it too. An unusable config.json or log directory sends
     * the line to {@see fallbackLogPath()} instead of both primary targets.
     *
     * @param \Throwable $e The error or exception to log
     * @param string $scriptName Short script name without extension, such as "task-worker"
     */
    public static function capture(\Throwable $e, string $scriptName): void
    {
        self::keepingLastError(static fn() => self::writeCapture($e, $scriptName));
    }

    /**
     * Runs `$work` with every PHP diagnostic it raises taken by a handler that keeps nothing, so
     * error_get_last() still names what it named before. The shutdown function that captures a
     * fatal error runs before a task worker's guard, which reads that error to say why the run
     * failed, and a log file that refuses a write raises a warning of its own.
     */
    private static function keepingLastError(\Closure $work): void
    {
        set_error_handler(static fn(): bool => true);
        try {
            $work();
        } finally {
            restore_error_handler();
        }
    }

    private static function writeCapture(\Throwable $e, string $scriptName): void
    {
        try {
            $mainLog = null;
            $processLog = null;

            self::resolveLogTargets($scriptName, $mainLog, $processLog);
            // resolveLogTargets is best-effort, and a failure here falls back to
            // fallbackLogPath(). BootError is the floor, with no lower layer to log to.
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            $mainLog = null;
            $processLog = null;
        }

        $line = NameMark::plain(self::formatLine($e, $scriptName));

        // Best-effort writes, each wrapped so one failure does not stop the next.
        $written = $mainLog !== null && self::writeQuietly($mainLog, $line);
        if ($processLog !== null && $processLog !== $mainLog) {
            $written = self::writeQuietly($processLog, $line) || $written;
        }

        // A failed resolution or a folder that took neither write still lands somewhere.
        if (!$written) {
            $fallbackPath = self::fallbackLogPath();
            $fallbackDir = dirname($fallbackPath);
            if (@mkdir($fallbackDir, 0755, true) || is_dir($fallbackDir)) {
                self::writeQuietly($fallbackPath, $line);
            }
        }

        // Every line also goes to stderr, for a detached worker's redirect log.
        self::writeToStderr($line);
    }

    /**
     * The main log {@see capture()} writes to, or the fallback file when config.json or the
     * log directory cannot be used. An error page names it so the reader knows where to look.
     */
    public static function mainLogPath(string $scriptName): string
    {
        $mainLog = null;
        $processLog = null;
        try {
            self::resolveLogTargets($scriptName, $mainLog, $processLog);
            // The fallback path below is the answer when resolution fails.
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            $mainLog = null;
        }

        return $mainLog ?? self::fallbackLogPath();
    }

    // Internal helpers.

    /**
     * Resolves the two primary log targets from config.json.
     *
     * @param string $scriptName
     * @param string|null &$mainLog Set to the resolved main log path, or null on failure
     * @param string|null &$processLog Set to the resolved process log path, or null on failure
     */
    private static function resolveLogTargets(string $scriptName, ?string &$mainLog, ?string &$processLog): void
    {
        $configPath = self::$customConfigPath ?? AppDataRoot::configJsonPath();

        $jsonContent = @file_get_contents($configPath);
        if ($jsonContent === false || $jsonContent === '') {
            return;
        }

        $data = Json::decodeValue(Json::withoutBom($jsonContent), $jsonError);
        if (!is_array($data)) {
            return;
        }

        /** @var array<string, mixed>|null $globalConfig */
        $globalConfig = $data['global_config'] ?? null;
        if (!is_array($globalConfig)) {
            return;
        }

        // Both values go in raw, and this class narrows nothing. LogPaths owns how a
        // hand-edited JSON value becomes a path segment, so a boot error and a normal log
        // line cannot disagree about which file is the main one.
        $logDir = LogPaths::configuredValue($globalConfig['log_dir'] ?? '');
        if ($logDir === '') {
            // An empty log_dir means `{root}/logs`, the same fallback Config::getLogDir()
            // uses, so a boot error lands in the file the real Logger will use.
            $logDir = AppDataRoot::resolve() . '/' . AppDataRoot::LOGS_FOLDER;
        }

        $mainLog = LogPaths::mainLogFile($logDir, $globalConfig['main_log_filename'] ?? '');
        $processLog = LogPaths::processLogFile($logDir, $scriptName);

        // Whether the folder takes the line is decided by the write itself, because
        // is_writable() answers no for a log folder on a Windows share that takes writes, and
        // a probe would clear the fatal error a shutdown handler reads after this one.
        if (!is_dir($logDir)) {
            $mainLog = null;
            $processLog = null;
        }
    }

    /**
     * Builds the formatted log line in Logger's main-log format.
     *
     * The shape is `[ERROR] Y-m-d H:i:s.v P [scriptName]: [BOOT-ERROR] message :: file:line`
     * followed by the stack trace.
     */
    private static function formatLine(\Throwable $e, string $scriptName): string
    {
        $timestamp = self::nowFormatted();
        $header = sprintf(
            '[ERROR] %s [%s]: [BOOT-ERROR] %s :: %s:%d',
            $timestamp,
            $scriptName,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
        );

        $trace = $e->getTraceAsString();

        // No connection names are available before the container exists, so a connection's
        // public host reads as `[host]` here.
        return AddressRedactor::redactWith(implode("\n", LogText::lines($header . "\n" . $trace))) . "\n";
    }

    /**
     * Formats a plain message and writes it to every available target.
     *
     * It is {@see capture()} with a raw string instead of a Throwable, for pre-DI logging
     * inside Config, Bootstrap and any other code that runs before the real Logger exists.
     *
     * @param string $message The message, with no trailing newline
     * @param string $scriptName Short script name without extension, such as "task-worker"
     * @param string $level Log level label, "ERROR" by default
     */
    public static function log(string $message, string $scriptName, string $level = 'ERROR'): void
    {
        self::logBlock([$message], $scriptName, $level);
    }

    /**
     * Formats several messages and writes them as one indivisible block.
     *
     * The targets and formatting match {@see log()}, and every message gets its own fully
     * prefixed line so the block stays greppable, but the whole block is a single append per
     * target under one `LOCK_EX`.
     *
     * That is why it exists rather than a loop over {@see log()}. The caller is the startup
     * banner, every FrankenPHP worker thread in the pool logs into the same file at the same
     * moment, and a per-line append lets another thread's line land in the middle of a box
     * whose value is being readable at a glance.
     *
     * @param list<string> $messages The messages, one per line, with no trailing newlines
     * @param string $scriptName Short script name without extension, such as "task-worker"
     * @param string $level Log level label, "ERROR" by default
     * @param list<string>|null $stderrMessages What goes to stderr instead, or null for the same.
     *        A container's stderr is the log its user reads, so a long block is short there.
     */
    public static function logBlock(array $messages, string $scriptName, string $level = 'ERROR', ?array $stderrMessages = null): void
    {
        if ($messages === []) {
            return;
        }
        self::keepingLastError(static fn() => self::writeBlock($messages, $scriptName, $level, $stderrMessages));
    }

    /**
     * @param list<string> $messages
     * @param list<string>|null $stderrMessages
     */
    private static function writeBlock(array $messages, string $scriptName, string $level, ?array $stderrMessages): void
    {
        // A log is plain text a person reads and sends, so a name a message marks is written as its words.
        $messages = array_map(NameMark::plain(...), $messages);
        $stderrMessages = $stderrMessages === null ? null : array_map(NameMark::plain(...), $stderrMessages);
        try {
            $mainLog = null;
            $processLog = null;

            self::resolveLogTargets($scriptName, $mainLog, $processLog);
            // resolveLogTargets is best-effort, and a failure here falls back to
            // fallbackLogPath(). BootError is the floor, with no lower layer to log to.
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            $mainLog = null;
            $processLog = null;
        }

        $block = self::formatBlock($messages, $scriptName, $level);

        $written = $mainLog !== null && self::writeQuietly($mainLog, $block);
        if ($processLog !== null && $processLog !== $mainLog) {
            $written = self::writeQuietly($processLog, $block) || $written;
        }

        // The fallback file is for faults only. A caller may use this class for
        // informational breadcrumbs because it runs pre-DI, as bin/migrate.php does, and on
        // a data root with no config.json yet the normal targets are unresolvable, so those
        // breadcrumbs would land in boot-error.log. BootErrorHealthCheck reports that file's
        // presence as an error, so a new install would show a red badge over a line
        // announcing a schema migration. An informational line still reaches stderr below,
        // which a detached runner redirects to its own log, and anything at warning or worse
        // still lands in the fallback.
        if (!$written && self::levelWarrantsFallback($level)) {
            $fallbackPath = self::fallbackLogPath();
            $fallbackDir = dirname($fallbackPath);
            if (@mkdir($fallbackDir, 0755, true) || is_dir($fallbackDir)) {
                self::writeQuietly($fallbackPath, $block);
            }
        }

        $stderrBlock = $stderrMessages === null ? $block : self::formatBlock($stderrMessages, $scriptName, $level);
        if ($stderrBlock !== '') {
            self::writeToStderr($stderrBlock);
        }
    }

    /**
     * @param list<string> $messages
     */
    private static function formatBlock(array $messages, string $scriptName, string $level): string
    {
        $block = '';
        foreach ($messages as $message) {
            $block .= self::formatMessageLine($message, $scriptName, $level);
        }

        return $block;
    }

    /**
     * Whether a line at this level belongs in the last-resort boot-error.log.
     *
     * It is a deny-list rather than an allow-list, so an unrecognized level string is
     * over-reported into the fallback rather than dropped. This class is the floor, and the
     * floor does not lose faults to a mistyped level name.
     */
    private static function levelWarrantsFallback(string $level): bool
    {
        return !in_array(strtoupper(trim($level)), ['INFO', 'DEBUG', 'VERBOSE'], true);
    }

    /**
     * Builds a formatted log line for a plain message.
     *
     * The shape is `[LEVEL] Y-m-d H:i:s.v P [scriptName]: message`.
     */
    private static function formatMessageLine(string $message, string $scriptName, string $level): string
    {
        $timestamp = self::nowFormatted();
        return sprintf(
            '[%s] %s [%s]: %s',
            strtoupper($level),
            $timestamp,
            $scriptName,
            AddressRedactor::redactWith(implode("\n", LogText::lines($message))),
        ) . "\n";
    }

    /**
     * The current time as a log-ready display string, in the host timezone with an explicit
     * offset as `Y-m-d H:i:s.v P`.
     *
     * It matches the real Logger's format, through {@see LogClock}, so a boot line does not
     * read as a different zone in the shared log. Pre-DI code cannot reach the database
     * `general.timezone` override, so it uses the host zone from {@see SystemTimezone}, and
     * on a typical self-hosted deployment the two agree. A failure to construct the zone
     * falls back to a bare local timestamp, because this never throws.
     */
    private static function nowFormatted(): string
    {
        try {
            $zone = new \DateTimeZone(SystemTimezone::detect());
            return (new \DateTimeImmutable('now', $zone))->format('Y-m-d H:i:s.v P');
            // Timestamp formatting is best-effort. BootError is the floor, and a bare
            // local timestamp is better than letting a panic line throw.
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return date('Y-m-d H:i:s');
        }
    }

    /**
     * The fallback log file when normal resolution fails: boot-error.log inside the runtime
     * dir, which is `<approot>/runtime` in legacy mode and `{data-root}/runtime` under a
     * data root, from {@see AppDataRoot::runtimeDir()}.
     *
     * It is public because this is the one log the Logs viewer cannot show.
     * {@see LogDirectoryLister} enumerates the configured log directory, and this file is
     * written when that directory could not be resolved. {@see BootErrorLog} reads it back
     * so the UI can surface it, and nothing else assembles this path itself.
     */
    public static function fallbackLogPath(): string
    {
        return AppDataRoot::runtimeDir() . '/' . AppDataRoot::BOOT_ERROR_LOG;
    }

    /**
     * Appends a line to a file, suppressing any error, and never waits for its lock forever.
     *
     * Invariant: the lock is asked for without blocking, for at most
     * {@see SettingsRegistry::BOOT_ERROR_LOCK_WAIT_SECONDS}, and the line is appended without it
     * after that. This class runs from error and shutdown handlers, which can fire while this
     * same process holds the file's lock through a log sink's handle. A blocking wait there is
     * on a lock only this process can release, so every process that logs would queue behind
     * it. A line written without the lock can interleave with another, which is the lesser loss.
     */
    private static function writeQuietly(string $path, string $line): bool
    {
        $handle = @fopen($path, LogPaths::APPEND_MODE);
        if ($handle === false) {
            return false;
        }
        $deadline = microtime(true) + SettingsRegistry::BOOT_ERROR_LOCK_WAIT_SECONDS;
        $locked = @flock($handle, LOCK_EX | LOCK_NB);
        while (!$locked && microtime(true) < $deadline) {
            usleep(SettingsRegistry::BOOT_ERROR_LOCK_RETRY_MICROSECONDS);
            $locked = @flock($handle, LOCK_EX | LOCK_NB);
        }
        $wrote = @fwrite($handle, $line) === strlen($line);
        if ($locked) {
            @flock($handle, LOCK_UN);
        }
        @fclose($handle);

        return $wrote;
    }
}
