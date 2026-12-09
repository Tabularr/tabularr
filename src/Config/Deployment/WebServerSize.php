<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Process\ProcessEnvironment;
use App\Core\Utils\Cast;

/**
 * How many web workers and PHP threads the web server runs, and what decided each.
 *
 * An environment variable wins over the setting, so a container or a service can be sized where
 * it is defined. A variable the app cannot use is ignored with a note, and a stored number is
 * held to its bounds, because a server that does not start over its size has no page to fix it
 * on. FrankenPHP adds the threads to the workers, so any two of these numbers start.
 *
 * It needs no extension, container, or database, because `bin/render-caddyfile.php` reads it.
 */
final readonly class WebServerSize
{
    public const string WORKERS_SETTING = 'server.worker_count';
    public const string THREADS_SETTING = 'server.php_threads';
    public const string WORKERS_VARIABLE = 'TABULARR_WEB_WORKERS';
    public const string THREADS_VARIABLE = 'TABULARR_PHP_THREADS';

    /**
     * @param bool         $workersFromEnvironment Whether the variable decided the workers.
     * @param bool         $threadsFromEnvironment Whether the variable decided the threads.
     * @param list<string> $notes                  A sentence for each variable that was not used.
     */
    private function __construct(
        public int $workers,
        public int $phpThreads,
        public bool $workersFromEnvironment,
        public bool $threadsFromEnvironment,
        public array $notes,
    ) {}

    /** The size this process's environment and config.json give. */
    public static function of(Config $config): self
    {
        return self::from(
            $config->fileSettingInt(self::WORKERS_SETTING),
            $config->fileSettingInt(self::THREADS_SETTING),
            ProcessEnvironment::get(self::WORKERS_VARIABLE),
            ProcessEnvironment::get(self::THREADS_VARIABLE),
        );
    }

    /**
     * The size the next start runs, from the two settings as config.json holds them now and this
     * process's environment. The settings page passes the values it read from the file for its
     * fields, because a running worker's Config keeps what it read until something it wrote tells
     * it to read the file again, and a person may edit config.json by hand.
     */
    public static function fromSaved(string $workersSetting, string $threadsSetting): self
    {
        return self::from(
            Cast::toInt($workersSetting),
            Cast::toInt($threadsSetting),
            ProcessEnvironment::get(self::WORKERS_VARIABLE),
            ProcessEnvironment::get(self::THREADS_VARIABLE),
        );
    }

    /** The rule behind {@see of()}, over a supplied environment. */
    public static function from(int $workersSetting, int $threadsSetting, ?string $workersVariable, ?string $threadsVariable): self
    {
        $notes = [];
        $workers = self::number(self::WORKERS_VARIABLE, $workersVariable, self::WORKERS_SETTING, 'Web Workers', $notes);
        $threads = self::number(self::THREADS_VARIABLE, $threadsVariable, self::THREADS_SETTING, 'PHP Threads', $notes);

        return new self(
            $workers ?? SettingsRegistry::clampedInt(self::WORKERS_SETTING, $workersSetting),
            $threads ?? SettingsRegistry::clampedInt(self::THREADS_SETTING, $threadsSetting),
            $workers !== null,
            $threads !== null,
            $notes,
        );
    }

    /**
     * The number a variable holds, or null when it is unset, empty, or no number the setting
     * takes, which adds a note.
     *
     * @param list<string> $notes
     */
    private static function number(string $variable, ?string $value, string $setting, string $label, array &$notes): ?int
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value) && SettingsRegistry::intBoundError($setting, $value, $variable) === null) {
            return (int) $value;
        }
        $bounds = SettingsRegistry::intBounds($setting);
        $notes[] = sprintf(
            '%s is "%s", which is not a whole number from %d to %d, so the %s setting is used.',
            $variable,
            $value,
            (int) $bounds['min'],
            (int) $bounds['max'],
            $label,
        );

        return null;
    }
}
