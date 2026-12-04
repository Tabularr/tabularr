<?php

declare(strict_types=1);

namespace App\Core;

/**
 * The single development database override, driven by an environment variable.
 *
 * It reads `SCRIPTS_DEV_DB_PATH` from the environment. When that file exists and
 * `TABULARR_DB_PATH` is not already set, it sets `TABULARR_DB_PATH` to the dev path
 * so MainDatabase picks it up.
 */
final class DevDatabaseOverride
{
    private const string DEV_PATH_ENV = 'SCRIPTS_DEV_DB_PATH';

    /** Applies the override when a dev path is configured and the file exists. */
    public static function apply(): void
    {
        if (trim((string) getenv('TABULARR_DB_PATH')) !== '') {
            return;
        }

        $devDbPath = trim((string) getenv(self::DEV_PATH_ENV));
        if ($devDbPath === '') {
            return;
        }

        if (is_file($devDbPath)) {
            putenv('TABULARR_DB_PATH=' . $devDbPath);
        }
    }
}
