<?php

declare(strict_types=1);

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionMonitoringDuty;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\DatabaseOpenedRecord;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Core\Logging\LogText;
use App\Core\Utils\ResultHandler;
use App\Kernel\Bootstrap;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\MediaTable\Presets\UiPresetRepository;
use App\Scheduling\ScheduleSeeder;
use App\Tasks\Execution\TaskPresetBuiltInSync;
use App\Web\Services\StarterPresetSeeder;
use Tests\Visual\VisualFixtureSeed;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

if (!defined('PHPUNIT_COMPOSER_INSTALL')) {
    define('PHPUNIT_COMPOSER_INSTALL', true);
}

// One worker slot's data root under the system temp, told by tests/Visual/fixture-server.mjs,
// which seeds its slot before it starts PHP. Told, never derived, like the port: tests/Visual/fixture-paths.mjs owns the
// folder, and a second derivation here could reset a folder no server of this run reads.
$rawFixtureDir = getenv('VISUAL_FIXTURE_DIR');
if (!is_string($rawFixtureDir) || $rawFixtureDir === '') {
    fwrite(STDERR, "VISUAL_FIXTURE_DIR is not set. Run this through `npm run test:visual`, whose tests/Visual/fixture-server.mjs names each slot's data root.\n");
    exit(1);
}
$fixtureDir = rtrim($rawFixtureDir, '/\\');

$databasePath = $fixtureDir . '/tabularr.db';
putenv('TABULARR_DB_PATH=' . $databasePath);

// The app data root is TABULARR_DATA_DIR or <app>/data, and nothing else (docs/DATA_DIRECTORY.md). A
// `data_dir` key inside config.json has not been read for some time. Without this, both the
// seeder and the Playwright web server resolve <checkout>/data, seed a template config.json
// there with no libraries, and never even open the config.json written below. The web server
// then finds its signature mismatched, runs LibraryConfigSyncService, and soft-deletes the
// seeded library, its path, and both media_files (deleted_reason 'library_deleted'). Leaving
// every snapshot to be taken of an empty Media Table. playwright.config.mjs sets the same
// TABULARR_DATA_DIR for the server; the two MUST agree.
putenv('TABULARR_DATA_DIR=' . $fixtureDir);
if (!is_dir($fixtureDir) && !mkdir($fixtureDir, 0775, true) && !is_dir($fixtureDir)) {
    fwrite(STDERR, "Could not create visual fixture directory: {$fixtureDir}\n");
    exit(1);
}

// One separator convention for what goes into the database and the configuration
// (docs/CODING_STANDARDS.md): stored paths are forward-slashed whatever the host does, and
// the filesystem calls below are happy with either on Windows. Needed this early because the
// client mount in config.json and the media_files rows seeded much further down have to name
// the same directory byte for byte. MountMap::serverMountFor() matches on the string.
$fixtureRoot = str_replace(DIRECTORY_SEPARATOR, '/', $fixtureDir);
$fixtureMediaRoot = $fixtureRoot . '/' . VisualFixtureSeed::MEDIA_MOUNT_DIR;

$knownFiles = [
    $databasePath,
    $databasePath . '-wal',
    $databasePath . '-shm',
    $databasePath . '-journal',
    $fixtureDir . DIRECTORY_SEPARATOR . 'runtime.db',
    $fixtureDir . DIRECTORY_SEPARATOR . 'runtime.db-wal',
    $fixtureDir . DIRECTORY_SEPARATOR . 'runtime.db-shm',
    $fixtureDir . DIRECTORY_SEPARATOR . 'cache.db',
    $fixtureDir . DIRECTORY_SEPARATOR . 'cache.db-wal',
    $fixtureDir . DIRECTORY_SEPARATOR . 'cache.db-shm',
    $fixtureDir . DIRECTORY_SEPARATOR . 'config.json',
    // The record that a database opened here. Left behind, it makes the next start refuse the
    // missing database this reset leaves, and a second run in one checkout cannot seed.
    AppDataRoot::runtimeDir() . '/' . DatabaseOpenedRecord::FILE_NAME,
];
// Release the previous run's background processes and fixture server before deleting
// anything. Shared with tests/Visual/global-teardown.mjs, which runs the same reaper after the
// last test. The two ends of a run guard against the same pair of survivors, so they must not
// be two copies of the logic. See release-fixture-processes.php for what is killed and why.
require_once __DIR__ . '/release-fixture-processes.php';

// Told, never derived: the port belongs to tests/Visual/fixture-port.mjs, and
// tests/Visual/fixture-server.mjs hands this script the one its server will bind.
// Running this file directly still resets the fixture. It just cannot free a held port.
$rawPort = getenv('VISUAL_PORT');
$fixturePort = is_string($rawPort) && ctype_digit($rawPort) ? (int) $rawPort : null;
foreach (visual_release_fixture_processes($databasePath, $fixturePort) as $releaseLine) {
    fwrite(STDOUT, $releaseLine . "\n");
}

/** Delete a file, giving a lingering OS handle a few seconds to clear first. */
function unlinkWithRetry(string $path, int $attempts = 10, int $delayMicroseconds = 300_000): bool
{
    for ($attempt = 1; $attempt <= $attempts; $attempt++) {
        if (@unlink($path)) {
            return true;
        }
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return true;
        }
        if ($attempt < $attempts) {
            usleep($delayMicroseconds);
        }
    }

    return false;
}

foreach ($knownFiles as $knownFile) {
    // Retried, because on Windows a handle outlives the code that dropped it: a process
    // killed above is not reaped instantly, and a SQLite handle this script itself opened
    // (the lease read) can still be closing when unlink() runs microseconds later. Both
    // surface as a bare "Resource temporarily unavailable" and both clear on their own
    // within a second. A single attempt turns that into a failed run for no reason.
    if (is_file($knownFile) && !unlinkWithRetry($knownFile)) {
        fwrite(STDERR, "Could not reset visual fixture file: {$knownFile}\n");
        fwrite(STDERR, "Something still holds it open after several seconds. A background runner\n");
        fwrite(STDERR, "left over from an earlier run is the usual cause; the release step above only\n");
        fwrite(STDERR, "kills a holder whose lease heartbeat is still fresh, so a hung one — or one\n");
        fwrite(STDERR, "recorded in a database too old to have a process_leases table — has to go by\n");
        fwrite(STDERR, "hand. On Windows: Get-CimInstance Win32_Process | Where-Object CommandLine -like '*background-runner.php*'\n");
        exit(1);
    }
}

// Settings → Logs lists the files in the log directory by name, size and mtime. Files left
// behind by an earlier run make that list depend on how many runs the fixture has seen, so the
// directory starts empty and the run writes its own. The sizes and times still move within a
// single run (every request logs), which is what the [data-visual-nondeterministic] markers in
// pages/settings/logs.php are for. This only pins WHICH files are listed.
foreach ((glob($fixtureDir . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . '*') ?: []) as $logFile) {
    if (is_file($logFile)) {
        unlinkWithRetry($logFile);
    }
}

$configPath = $fixtureDir . DIRECTORY_SEPARATOR . 'config.json';
$configDocument = VisualFixtureSeed::configDocument($fixtureRoot, $fixtureMediaRoot, $fixturePort);
$configJson = json_encode($configDocument, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
if (file_put_contents($configPath, $configJson . "\n") === false) {
    fwrite(STDERR, "Could not write visual fixture configuration.\n");
    exit(1);
}

$bootstrap = new Bootstrap();
$bootstrap->initialize([], $configPath);

$database = new SqliteConnection($databasePath);
$database->enableExceptions(true);
$database->exec('PRAGMA foreign_keys = ON');
$database->exec('BEGIN IMMEDIATE');

try {
    $now = '2026-01-15 12:00:00';

    $database->exec(VisualFixtureSeed::insertSql());

    // The task monitor's file rows, its captured log, and the Events page's history all live in
    // runtime.db, which the app ATTACHes as schema `runtime` on every connection it opens. This
    // handle is a plain SQLite3 the seeder opened itself, so it has to do the ATTACH too.
    // RuntimeDatabase created the file during Bootstrap above, tables and all.
    $runtimePath = $fixtureDir . DIRECTORY_SEPARATOR . RuntimeDatabase::DB_FILE_NAME;
    if (!is_file($runtimePath)) {
        BootError::log('Bootstrap did not create ' . LogText::path($runtimePath) . '; runtime fixtures cannot be seeded.', 'visual-fixture');
        exit(1);
    }
    $attach = $database->prepare('ATTACH DATABASE :path AS ' . RuntimeDatabase::SCHEMA_ALIAS);
    if ($attach === false) {
        BootError::log('Could not prepare the runtime ATTACH.', 'visual-fixture');
        exit(1);
    }
    $attach->bindValue(':path', $runtimePath, SQLITE3_TEXT);
    $attach->execute();
    $database->exec(VisualFixtureSeed::runtimeInsertSql());

    // The two files the bulk-rename dialog is photographed over. They have to exist on disk.
    // see VisualFixtureSeed::RENAME_FIXTURE_FILES, and their absolute paths are only known
    // now, so the rows go in with bound statements rather than in the seed script.
    $renameFile = $database->prepare(<<<'SQL'
        INSERT INTO media_files
            (id, media_item_id, library_id, file_path, filename, file_extension, file_size,
             file_mtime, deleted_at, deleted_reason, created_at)
        VALUES (:id, :media_item_id, :library_id, :file_path, :filename, 'mkv', 2147483648,
                1736942400, NULL, NULL, '2026-01-15 12:00:00')
        SQL);
    if ($renameFile === false) {
        BootError::log('Could not prepare the rename-fixture statement.', 'visual-fixture');
        exit(1);
    }
    $mediaItemId = 9001;
    foreach (VisualFixtureSeed::RENAME_FIXTURE_FILES as $fileId => $relativePath) {
        $absolutePath = $fixtureRoot . '/' . $relativePath;
        $directory = dirname($absolutePath);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            BootError::log('Could not create the rename fixture directory: ' . LogText::path($directory), 'visual-fixture');
            exit(1);
        }
        // Empty is enough: nothing reads these, the dialog only needs is_file() to say yes.
        if (file_put_contents($absolutePath, '') === false) {
            BootError::log('Could not create the rename fixture file: ' . LogText::path($absolutePath), 'visual-fixture');
            exit(1);
        }

        $renameFile->bindValue(':id', $fileId, SQLITE3_INTEGER);
        $renameFile->bindValue(':media_item_id', $mediaItemId, SQLITE3_INTEGER);
        // No library, because no library path holds the data root, and the library affinity
        // recompute that a settings save starts gives these rows no library. Seeded in the
        // library, they left it partway through a run, so a page that counts a library's files
        // drew another count in each worker slot.
        $renameFile->bindValue(':library_id', null, SQLITE3_NULL);
        $renameFile->bindValue(':file_path', $absolutePath, SQLITE3_TEXT);
        $renameFile->bindValue(':filename', basename($relativePath), SQLITE3_TEXT);
        $renameFile->execute();
        $renameFile->reset();
        $renameFile->clear();
        $mediaItemId++;
    }

    $setting = $database->prepare(<<<'SQL'
        INSERT INTO app_settings
            (setting_key, setting_value, deleted_at, created_at, updated_at)
        VALUES (:key, :value, NULL, :created_at, :updated_at)
        ON CONFLICT(setting_key) DO UPDATE SET
            setting_value = excluded.setting_value,
            deleted_at = NULL,
            updated_at = excluded.updated_at
        SQL);
    // Pre-seed the config→DB sync signature so the first request finds config.json and the
    // database already in agreement and skips LibraryConfigSyncService::syncFromConfigIfNeeded().
    // That sync is not cosmetic here: the fixture config declares no libraries, so letting it
    // run would purge the seeded `libraries`/`library_paths` rows and every page would render
    // against an empty library. The signature must therefore cover the config the app actually
    // reads. Config::getConfigJsonPath(), i.e. THIS fixture's config.json. (It pointed at
    // an in-tree src/Config/config.json, which no longer exists. See docs/DATA_DIRECTORY.md.)
    // Read it after Bootstrap, which may normalize the file on boot, and drop the stat cache so
    // the mtime is the post-boot one rather than the value cached at write time.
    clearstatcache(true, $configPath);
    $appConfigMtime = filemtime($configPath);
    $appConfigHash = sha1_file($configPath);
    if ($appConfigMtime === false || $appConfigHash === false) {
        BootError::log('Could not read the application config signature.', 'visual-fixture');
        exit(1);
    }

    foreach ([
        // The registry owns each key's type and category; fixture rows carry values only.
        ['general.theme', 'dark', 'string', 'general', 'Visual-regression default theme'],
        // The registry default is 'relative', and every fixture date is fixed in the past, so
        // a relative rendering drifts on its own. A baseline showing "7 months ago" starts
        // failing once it becomes eight. 'iso' is absolute and locale-independent.
        ['general.date_format', 'iso', 'string', 'general', 'Absolute dates keep snapshots stable'],
        // Task 9100 finished on a fixed date long past the 30-day no-op retention, so with
        // pruning on the monitor reports its skipped and unchanged files cleared and fills the
        // counts from the job row. The task monitor snapshots show a run as it reads while recent.
        ['tasks.prune.enabled', '0', 'bool', 'tasks', 'Keep the fixture run reading as recent'],
        ['ui.defer_initial_table_load', '0', 'bool', 'ui', 'Render fixture rows on the first request'],
        // The other half of the client mount declared in config.json above: the map alone
        // changes nothing until a path is asked for in client form. Without it the two files
        // this fixture creates on disk are photographed at their real absolute path, and the
        // baseline belongs to one checkout. See the `path_mappings` comment.
        ['ui.path_display', 'client', 'string', 'ui', 'Show the fixture data root through its stable client alias'],
        ['ui.check_file', '0', 'bool', 'ui', 'Do not probe synthetic fixture paths'],
        ['ui.check_file_auto_scan', '0', 'bool', 'ui', 'Do not launch work from visual fixtures'],
        ['config_sync.config_json_mtime', (string) $appConfigMtime, 'int', 'config_sync', 'Visual fixture config signature'],
        ['config_sync.config_json_hash', $appConfigHash, 'string', 'config_sync', 'Visual fixture config signature'],
        ['config_sync.schema_version', (string) ConfigJsonStore::SCHEMA_VERSION, 'int', 'config_sync', 'Visual fixture config signature'],
    ] as [$key, $value, $type, $category, $description]) {
        if ($setting === false) {
            BootError::log('Could not prepare the settings fixture statement.', 'visual-fixture');
            exit(1);
        }
        $setting->bindValue(':key', $key, SQLITE3_TEXT);
        $setting->bindValue(':value', $value, SQLITE3_TEXT);
        $setting->bindValue(':created_at', $now, SQLITE3_TEXT);
        $setting->bindValue(':updated_at', $now, SQLITE3_TEXT);
        $setting->execute();
        $setting->reset();
        $setting->clear();
    }

    $database->exec('COMMIT');
} catch (Throwable $throwable) {
    $database->exec('ROLLBACK');
    // BootError, not error_log: this runs under the CLI SAPI where error_log() lands on
    // stderr, which the fwrite below already covers. So it was a duplicate of the one
    // channel and absent from the log files, where a failed seed is worth finding later.
    BootError::capture($throwable, 'visual-fixture');
    fwrite(STDERR, "Could not seed visual fixtures: {$throwable->getMessage()}\n");
    exit(1);
} finally {
    $database->close();
}

// The built-in system schedules, created here so that they can be switched off here.
//
// This runs AFTER the seed above rather than next to the Bootstrap call, and the order is not
// cosmetic: resolving anything out of the container wakes the library-config sync, which writes
// the config.json library into `libraries`, and the seed's own INSERT then dies on
// `UNIQUE constraint failed: libraries.config_key`.
//
// Left alone, the background runner seeds these itself on the suite's first request, with due
// times taken from whatever clock that run started on, and then fires them. A "Back Up Database"
// run a few minutes into a suite writes task-worker.log and back-up-database.log into the
// very directory Settings -> Logs photographs, so the page listed six files on the runs that
// crossed 01:00 UTC and four on all the others; the next-run time each row prints was the same
// problem more quietly, identical for every run on one day and different tomorrow.
//
// ScheduleSeeder never overwrites a system_key that already exists, which is what makes doing it
// here effective rather than a race with the runner, and why the list of schedules is not restated
// in this file: the seeder owns the definitions, and one added later is switched off by the same
// UPDATE without anyone editing this.
$container = $bootstrap->getContainer();
$scheduleSeeder = $container->get(ScheduleSeeder::class);
$fixtureResultHandler = $container->get(ResultHandler::class);
// The container answers `mixed`, and this script's habit for anything that can come back wrong is
// to say so and stop rather than carry an unchecked value forward.
if (!$scheduleSeeder instanceof ScheduleSeeder || !$fixtureResultHandler instanceof ResultHandler) {
    BootError::log('Could not resolve the schedule seeder; system schedules cannot be pinned.', 'visual-fixture');
    exit(1);
}
$scheduleSeeder->ensureSystemSchedules()->log($fixtureResultHandler, 'visual-fixture');

// The connections of config.json, written into the `connections` table as the library-config
// sync writes them on an install. The signature seeded above makes the app skip that sync, so
// without this the table stays empty until a test saves a setting, and a page that reads the
// table, such as Title Tags with its connection cards, then showed "no connection turned on"
// or the cards depending on which tests the slot had served before it.
$connectionRegistry = $container->get(ConnectionRegistry::class);
$connectionRepository = $container->get(ConnectionRepository::class);
if (!$connectionRegistry instanceof ConnectionRegistry || !$connectionRepository instanceof ConnectionRepository) {
    BootError::log('Could not resolve the connection registry; the connections cannot be seeded.', 'visual-fixture');
    exit(1);
}
$connectionsSynced = $connectionRepository->syncFromConfig($connectionRegistry->getConnections());
$connectionsSynced->log($fixtureResultHandler, 'visual-fixture');
if ($connectionsSynced->isFailure()) {
    fwrite(STDERR, "Could not seed the visual fixture's connections.\n");
    exit(1);
}

// Each connection the monitor watches has answered once, which is the state every picture of
// the Connections page shows. The fixture refuses every outbound request, and Setup's
// connections step asks a connection the monitor has not asked yet, so without this two visits
// to Setup in one worker slot held Sonarr and Radarr unavailable since that minute, and a later
// page in that slot showed them as Unavailable with one more health warning.
$healthLedger = $container->get(ConnectionHealthLedger::class);
$monitor = $container->get(ConnectionMonitoringDuty::class);
if (!$healthLedger instanceof ConnectionHealthLedger || !$monitor instanceof ConnectionMonitoringDuty) {
    BootError::log('Could not resolve the connection health ledger; the connections cannot be marked as answering.', 'visual-fixture');
    exit(1);
}
foreach ($connectionRegistry->getEnabledConnections() as $connection) {
    if (!$monitor->watches($connection)) {
        continue;
    }
    $answered = $healthLedger->observe(
        $connection->id,
        ConnectionHealthLedger::fingerprint($connection),
        null,
        '2026-01-15 12:00:00',
        SettingsRegistry::CONNECTION_MONITOR_FAILURE_THRESHOLD,
    );
    $answered->log($fixtureResultHandler, 'visual-fixture');
    if ($answered->isFailure()) {
        fwrite(STDERR, "Could not mark the visual fixture's connections as answering.\n");
        exit(1);
    }
}

// The library panel on /media renders its stat chips only from a statistics payload the cache
// accepts. The real calculator computes it once the seed has committed, through the
// container's own connection, so it reads the rows the seed wrote.
$statisticsCalculator = $container->get(LibraryStatisticsCalculator::class);
$statisticsCache = $container->get(LibraryStatisticsCache::class);
if (!$statisticsCalculator instanceof LibraryStatisticsCalculator || !$statisticsCache instanceof LibraryStatisticsCache) {
    BootError::log('Could not resolve the library statistics services; the library panel cannot be seeded.', 'visual-fixture');
    exit(1);
}
VisualFixtureSeed::seedLibraryStatistics($statisticsCalculator, $statisticsCache);

// Off, and dated past any run that could reach them. Disabled is the required half:
// SchedulingDuty recomputes a due time from its own boot timestamp, so a far-future date on its
// own would not survive it. The date is pinned anyway because the Schedules page prints one. The
// enabled/disabled pair that page is actually photographed over is the two user schedules in
// VisualFixtureSeed.
$scheduleDatabase = new SqliteConnection($databasePath);
$scheduleDatabase->enableExceptions(true);
$scheduleDatabase->exec(
    "UPDATE schedules SET enabled = 0, next_due_at = '2099-01-01 00:00:00' WHERE kind = 'system'",
);
$scheduleDatabase->close();

// The built-in task presets the tasks declare, written here and dated like the rest of the
// fixture. Left to the web kernel's boot sync, they carry the suite's start time, which the Task
// Presets page prints in its Changed column. The boot sync then finds them current and writes
// nothing.
$builtInPresets = $container->get(TaskPresetBuiltInSync::class);
if (!$builtInPresets instanceof TaskPresetBuiltInSync) {
    BootError::log('Could not resolve the built-in preset sync; built-in presets cannot be dated.', 'visual-fixture');
    exit(1);
}
if ($builtInPresets->sync()->log($fixtureResultHandler, 'visual-fixture')->isFailure()) {
    exit(1);
}
// The built-in rename presets and then the starter presets, such as Edit Tracks' Anime Dual
// Audio, written here in the order the web runtime's first boot writes them, so the date below
// reaches them too and their ids stay as the boot gives them.
$uiPresets = $container->get(UiPresetRepository::class);
$starterPresets = $container->get(StarterPresetSeeder::class);
if (!$uiPresets instanceof UiPresetRepository || !$starterPresets instanceof StarterPresetSeeder) {
    BootError::log('Could not resolve the preset seeders; the install\'s own presets cannot be dated.', 'visual-fixture');
    exit(1);
}
$uiPresets->seedSystemPresetsIfMissing('rename');
if ($starterPresets->seedIfPending()->log($fixtureResultHandler, 'visual-fixture')->isFailure()) {
    exit(1);
}
$presetDatabase = new SqliteConnection($databasePath);
$presetDatabase->enableExceptions(true);
// Every preset the install writes for itself, the built-in ones and the starter presets, takes
// the fixture's one date, because Task Presets prints it.
$presetDatabase->exec(
    "UPDATE task_presets SET created_at = '2026-01-15 12:00:00', updated_at = '2026-01-15 12:00:00'",
);
$presetDatabase->exec(
    "UPDATE ui_presets SET created_at = '2026-01-15 12:00:00', updated_at = '2026-01-15 12:00:00'",
);
$presetDatabase->close();

fwrite(STDOUT, "Prepared visual fixtures at {$databasePath}\n");
