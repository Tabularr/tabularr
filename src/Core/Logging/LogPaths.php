<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Config\SettingsRegistry;

/**
 * The one source of truth for log file paths.
 *
 * It is dependency-free, so it is safe to reference when the DI container is broken. The
 * Logger, through Config, and the panic logger BootError both derive their target file paths
 * from these statics, so a filename change propagates everywhere.
 *
 * {@see SettingsRegistry} is the one thing it reaches for, and it is dependency-free on the
 * same terms as a static catalog with no constructor and no DI registration. The main log's
 * name belongs there with every other app default, and how a configured value and that
 * default combine into a path belongs here.
 */
final class LogPaths
{
    /**
     * The registry key for the aggregate log's filename, which a deployment overrides through
     * config.json's `global_config`. The name itself is declared once, in
     * {@see SettingsRegistry::SETTING_DEFAULTS}, and is not restated here or at a call site.
     */
    public const string MAIN_LOG_FILENAME_KEY = 'main_log_filename';

    /** The file every DatabaseException is also written to, in the log directory. */
    public const string DATABASE_ERRORS_LOG = 'database_errors.log';

    /** The file every CommandException is also written to, in the log directory. */
    public const string COMMAND_ERRORS_LOG = 'command_errors.log';

    /**
     * The `fopen()` mode of every log a process keeps open: append, binary, close-on-exec.
     * PHP ignores the `e` where the platform has no close-on-exec, which is Windows.
     */
    public const string APPEND_MODE = 'abe';

    /**
     * Narrows a raw `global_config` value from config.json to the string this class works in.
     * A scalar becomes its string form, an array, object, absent key or null becomes blank,
     * and surrounding whitespace is dropped either way.
     *
     * config.json is hand-maintained, so a key can hold any JSON type, and what a non-string
     * means is a per-key answer given once. Two coercions disagree: `"main_log_filename":
     * true` sends one reader to `1` and the other to `app.log`, and the Logger and the panic
     * logger are the pair whose contract is that they name the same file. The trim is here
     * for the same reason, because a `log_dir` with a stray space otherwise resolves to two
     * different directories.
     */
    public static function configuredValue(mixed $raw): string
    {
        return is_scalar($raw) ? trim((string) $raw) : '';
    }

    /**
     * Resolves the aggregate log's filename to the configured value, or to the registry
     * default when nothing is configured.
     *
     * It is one resolver for both readers: Config, which has the parsed document, and
     * BootError, which re-reads the raw JSON because it runs before Config exists. A copy of
     * the blank-means-default rule in each is how two readers of one key drift apart.
     *
     * @param mixed $configured The `main_log_filename` value as configured, raw from the
     *                          document. {@see configuredValue()} owns the narrowing, so
     *                          neither caller performs its own.
     */
    public static function mainLogFilename(mixed $configured = ''): string
    {
        $value = self::configuredValue($configured);

        return $value !== '' ? $value : SettingsRegistry::defaultFor(self::MAIN_LOG_FILENAME_KEY);
    }

    /**
     * Builds the absolute path to the shared main log file.
     *
     * @param string $logDir Absolute path to the log directory
     * @param mixed $configuredFilename The configured override, raw. Blank uses the default.
     * @return string Absolute path to the main log file
     */
    public static function mainLogFile(string $logDir, mixed $configuredFilename = ''): string
    {
        return $logDir . '/' . self::mainLogFilename($configuredFilename);
    }

    /**
     * Builds the absolute path to a per-process log file.
     *
     * @param string $logDir Absolute path to the log directory
     * @param string $scriptName Script name without extension, such as "task-worker"
     * @return string Absolute path to the process-specific log file
     */
    public static function processLogFile(string $logDir, string $scriptName): string
    {
        return $logDir . '/' . $scriptName . '.log';
    }

    /** Resolves a task log, `<handle>.log`, using the same filename normalization as the worker. */
    public static function taskLogFile(string $logDir, string $handle): string
    {
        return self::processLogFile($logDir, self::taskLogName($handle));
    }

    /** Normalizes a task handle to the worker's filename stem. */
    public static function taskLogName(string $handle): string
    {
        return trim((string) preg_replace('/[^a-zA-Z0-9._-]/', '-', trim($handle)), '-.');
    }
}
