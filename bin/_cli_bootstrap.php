<?php

declare(strict_types=1);

// Shared CLI bootstrap, included by the bin/*.php entry points that boot through cli_boot().
//
// It is a file-scope include rather than a class. It runs at the application's outermost
// edge, which is the sanctioned place to touch Bootstrap, the composition root.
//
// Before any task work it requires the Composer autoloader, turns on full error
// reporting, installs exception, error and shutdown handlers that route through
// BootError::capture() so a broken DI container still says something, and defines
// cli_boot() for the entry points to call.

use App\Config\ConfigSchemaGate;
use App\Core\Database\MainDatabase;
use App\Core\Events\EventBuffer;
use App\Core\Events\EventFlusher;
use App\Core\Logging\BootError;
use App\Core\Process\WindowsStandardHandles;
use App\Kernel\Bootstrap;
use DI\Container;

require_once __DIR__ . '/../vendor/autoload.php';

// Early error visibility.
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

// The script name BootError reports, derived once and shared by every handler.
$rawArgv = $GLOBALS['argv'] ?? [];
$scriptArg = (is_array($rawArgv) && isset($rawArgv[0]) && is_string($rawArgv[0]))
    ? $rawArgv[0]
    : 'script';
$bootScriptName = basename($scriptArg, '.php');

// Panic handlers. BootError::capture() swallows everything, so none of them throws.

set_exception_handler(static function (\Throwable $e) use ($bootScriptName): void {
    BootError::capture($e, $bootScriptName);
    exit(1);
});

// The places that have raised a deprecation in this process, each logged once.
$loggedDeprecations = [];

set_error_handler(static function (
    int    $severity,
    string $message,
    string $file,
    int    $line,
) use ($bootScriptName, &$loggedDeprecations): bool {
    if (!(error_reporting() & $severity)) {
        // Let PHP handle @-suppressed errors normally.
        return false;
    }
    if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
        // A deprecation changes nothing the code does, and each PHP version adds some, so the
        // process goes on rather than lose a task worker's job or a scan for one. It is logged
        // as a warning once for each place that raises it, because a loop would repeat it.
        $where = $file . ':' . $line;
        if (!isset($loggedDeprecations[$where])) {
            $loggedDeprecations[$where] = true;
            BootError::log('PHP deprecation, which this process goes on past: ' . $message . ' in ' . $where, $bootScriptName, 'WARNING');
        }

        return true;
    }
    BootError::capture(
        new \ErrorException($message, 0, $severity, $file, $line),
        $bootScriptName,
    );
    exit(1);
});

register_shutdown_function(static function () use ($bootScriptName): void {
    $last = error_get_last();
    if ($last === null) {
        return;
    }
    if (!($last['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR))) {
        return;
    }
    // A process that ran out of memory has almost none left, and a fatal error in a shutdown
    // function ends the ones after it, such as the update's record of the step that ran out, so
    // the process gets 32 MB of room to write what happened. It reads the limit without loading a
    // class, because loading one needs memory too.
    if (str_starts_with($last['message'], 'Allowed memory size')) {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0) {
            ini_set('memory_limit', (string) ($limit + 32 * 1024 * 1024));
        }
    }
    BootError::capture(
        new \ErrorException(
            $last['message'],
            0,
            $last['type'],
            $last['file'],
            $last['line'],
        ),
        $bootScriptName,
    );
});

/**
 * Boots the application and returns the DI container.
 *
 * A DI resolution failure is captured by BootError rather than ending the process
 * without a word, which is what a detached worker would otherwise do.
 *
 * A database that cannot be opened ends the process with exit code 1. With
 * `$repairsDatabase` set, which only bin/restore-backup.php does, the boot ends at a look at
 * the database files, which the script reads from {@see Bootstrap::databaseLook()}. Such a
 * process lands no events, because it opens no database to land them in.
 *
 * With `$landsEventsOfAnEarlyEnd` set, which only bin/migrate.php does, what the process
 * buffered lands also when the boot itself ends the process, as an update that fails or stops
 * does with exit code 1, so its error reaches the Events page. It lands only once runtime.db is
 * attached, which a failed or stopped update does before it ends, because a process that stopped
 * before that, such as one at a database below the floor, has nowhere to land it.
 *
 * @param array<string, mixed> $initOptions Passed to Bootstrap::initialize()
 * @return array{0: Bootstrap, 1: Container}
 */
function cli_boot(array $initOptions = [], bool $repairsDatabase = false, bool $landsEventsOfAnEarlyEnd = false): array
{
    // On Windows a child would otherwise hold this process's log for as long as it runs.
    WindowsStandardHandles::keepFromChildren();

    $schemaRefusal = (new ConfigSchemaGate())->refusal();
    if ($schemaRefusal !== null) {
        fwrite(STDERR, $schemaRefusal . PHP_EOL);
        exit(1);
    }

    try {
        $bootstrap = new Bootstrap();
        if ($repairsDatabase) {
            $bootstrap->lookAtDatabaseOnly();
        }
        if ($landsEventsOfAnEarlyEnd) {
            // Queued at the end of the shutdown, behind the handlers the boot registers, such
            // as the one that names a step PHP stopped with a fatal error.
            register_shutdown_function(static function () use ($bootstrap): void {
                register_shutdown_function(static function () use ($bootstrap): void {
                    cli_land_events_of_an_early_end($bootstrap);
                });
            });
        }
        $bootstrap->initialize($initOptions);
        $container = $bootstrap->getContainer();
        if ($repairsDatabase) {
            return [$bootstrap, $container];
        }

        // A warning or error lands on the Events page as it is logged, so a process killed
        // later keeps it. The flusher is resolved on the first one, so a quiet run costs
        // nothing.
        /** @var EventBuffer $eventBuffer */
        $eventBuffer = $container->get(EventBuffer::class);
        $eventBuffer->onFault(static function () use ($container): void {
            /** @var EventFlusher $flusher */
            $flusher = $container->get(EventFlusher::class);
            $flusher->flushFault();
        });

        register_shutdown_function(static function () use ($container): void {
            try {
                /** @var EventFlusher $flusher */
                $flusher = $container->get(EventFlusher::class);
                $flusher->flush();
            } catch (\Throwable) {
                // A log write must never take down the process being logged.
            }
        });

        return [$bootstrap, $container];
    } catch (\Throwable $e) {
        // BootError::capture() is the logging here, because the Logger and Result
        // pipeline is not available yet.
        $catchArgv = $GLOBALS['argv'] ?? [];
        $catchScript = (is_array($catchArgv) && isset($catchArgv[0]) && is_string($catchArgv[0]))
            ? basename($catchArgv[0], '.php')
            : 'script';
        BootError::capture($e, $catchScript);
        exit(1);
    }
}

/**
 * Lands the events of a process whose boot ended it, once runtime.db is attached, which is where
 * the Events page reads them.
 */
function cli_land_events_of_an_early_end(Bootstrap $bootstrap): void
{
    try {
        $container = $bootstrap->builtContainer();
        if ($container === null) {
            return;
        }
        /** @var MainDatabase $main */
        $main = $container->get(MainDatabase::class);
        $attached = $main->getDb()->query('PRAGMA database_list');
        $runtime = false;
        while ($attached !== false && is_array($row = $attached->fetchArray(SQLITE3_ASSOC))) {
            $runtime = $runtime || ($row['name'] ?? null) === 'runtime';
        }
        if ($runtime) {
            /** @var EventFlusher $flusher */
            $flusher = $container->get(EventFlusher::class);
            $flusher->flush();
        }
    } catch (\Throwable) {
        // A log write must never take down the process being logged.
    }
}
