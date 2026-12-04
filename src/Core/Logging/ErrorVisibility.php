<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * Where PHP's own diagnostics go: the log always, and the browser only on request.
 *
 * A `display_errors` of `1` at the composition root writes every warning PHP raises into the
 * HTTP response, mid-page, mid-partial or mid-JSON. The reported instance was a
 * `proc_open(): CreateProcess failed` warning naming
 * `C:\Program Files\Tabularr\src\...\CommandRunner.php` at line 257, rendered inside a
 * mediainfo panel: unreadable to the user it reached, and a disclosure of the install's
 * layout to anyone else looking at the same screen.
 *
 * Turning it off hides nothing. `log_errors` is set here rather than left to PHP's default,
 * so it cannot be switched off underneath the app, and with no `error_log` destination PHP
 * hands the message to the SAPI's logger. Under FrankenPHP that is the service's stderr,
 * which the packaged install captures to `tabularr.server.err.log` inside the app's own
 * log directory, where `LogDirectoryLister` lists it for the log viewer. `html_errors`
 * follows the display for the same reason: a line destined for a log file is not marked up
 * with `<br />` for a browser that will never see it.
 *
 * CLI is exempt and stays visible. An operator running `bin/run.php` is the intended reader
 * of its own stderr, and a task worker's output is redirected into that task's log, which is
 * the opposite of a response body. `bin/_cli_bootstrap.php` turns display on before any of
 * this runs, and this class agrees with it.
 *
 * It is static because `ini_set()` is process-global and an injected instance would imply a
 * scope that does not exist. The `$sapi` parameter makes both branches testable from a CLI
 * test runner, and without it PHPUnit could never exercise the web branch, which is the
 * branch a shipped install runs.
 */
final class ErrorVisibility
{
    /**
     * The setting in force before config.json has been read.
     *
     * It is off for the web, because an install that cannot yet say it is a development box
     * must not print warnings at its users. It runs at every boot and is narrowed or
     * confirmed once `development_mode` is readable.
     */
    public static function applyBootDefault(string $sapi = PHP_SAPI): void
    {
        self::apply(false, $sapi);
    }

    /**
     * @param bool $developmentInstall `development_mode` from config.json, read with
     *        `fileSettingBool()`, because `settingBool()` on a `store => file` key returns
     *        the registry default and would answer no on a box that said yes.
     */
    public static function apply(bool $developmentInstall, string $sapi = PHP_SAPI): void
    {
        error_reporting(E_ALL);
        ini_set('log_errors', '1');
        // A trace is logged, and PHP writes the first 15 characters of each argument into it.
        ini_set('zend.exception_ignore_args', '1');

        if ($sapi === 'cli') {
            ini_set('display_errors', '1');
            ini_set('display_startup_errors', '1');

            return;
        }

        $display = $developmentInstall ? '1' : '0';
        ini_set('display_errors', $display);
        ini_set('display_startup_errors', $display);
        ini_set('html_errors', $display);
    }
}
