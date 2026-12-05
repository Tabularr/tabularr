<?php

declare(strict_types=1);

/**
 * Checks existing data before Windows Setup replaces an installed build.
 *
 * It takes the data root, the target's database schema, the oldest database schema the target
 * brings up to date, its settings file schema, and its version.
 *
 * Exit 0 permits replacement, 3 means newer data, and 2 means the check could not finish. On
 * newer data the report also says whether a backup an update made before it changed the database
 * is there for the target version to offer, and what restoring it loses, because Setup asks the
 * person whether to install the older version anyway, and the older version then offers that
 * backup. docs/DATABASE_RESTORE.md "Going back to an older version" has the whole path.
 */

$arguments = [];
$rawArguments = $GLOBALS['argv'] ?? [];
foreach (is_array($rawArguments) ? $rawArguments : [] as $argument) {
    if (is_string($argument)) {
        $arguments[] = $argument;
    }
}
if (count($arguments) !== 6 || !ctype_digit($arguments[2]) || !ctype_digit($arguments[3]) || !ctype_digit($arguments[4])) {
    fwrite(STDOUT, "Downgrade check needs a data root, the target's database schema, the oldest database schema it updates, its settings file schema, and the target version.\n");
    exit(2);
}

// A path as the system it belongs to spells it. The paths here are joined with '/'.
$shown = static fn(string $path): string => preg_match('#^(?:[A-Za-z]:|\\\\\\\\)#', $path) === 1 ? str_replace('/', '\\', $path) : $path;

$dataRoot = rtrim($arguments[1], '/\\');
$targetDatabaseSchema = (int) $arguments[2];
$targetMinimumDatabaseSchema = (int) $arguments[3];
$targetConfigSchema = (int) $arguments[4];
$targetVersion = $arguments[5];
$configPath = $dataRoot . '/config.json';
$source = @file_get_contents($configPath);
if (!is_string($source)) {
    fwrite(STDOUT, "Cannot read {$shown($configPath)}; the existing data cannot be checked.\n");
    exit(2);
}

// The installer runs this file alone from its temp folder, without the app's autoloader, so
// it drops a UTF-8 byte order mark itself rather than through Json::withoutBom().
if (str_starts_with($source, "\xEF\xBB\xBF")) {
    $source = substr($source, 3);
}
$config = json_decode($source, true);
if (!is_array($config) || !is_array($config['global_config'] ?? null)) {
    fwrite(STDOUT, "Cannot parse {$shown($configPath)}; the existing data cannot be checked.\n");
    exit(2);
}

$rawConfigSchema = $config['schema_version'] ?? null;
$configSchema = is_int($rawConfigSchema)
    ? $rawConfigSchema
    : (is_string($rawConfigSchema) && ctype_digit($rawConfigSchema) ? (int) $rawConfigSchema : null);
if ($configSchema === null) {
    fwrite(STDOUT, "Cannot read the config schema version from {$shown($configPath)}.\n");
    exit(2);
}
$global = $config['global_config'];

// What the older version offers on newer data, by the rules of App\Backup\Recovery\NewerDataRestore::offer():
// the newest backup an update made before it changed the database, from a schema the target opens
// and brings up to date, in the backup folder or still waiting in the working folder beside the
// database, where an update leaves it while the backup folder is on another disk. The installer
// runs this file without the app's autoloader, so the name is read with the pattern of
// App\Backup\Recovery\PreUpdateBackupName, which DowngradePreflightTest holds to that class.
$configuredBackups = is_string($global['db_backup_dir'] ?? null) ? trim($global['db_backup_dir']) : '';
$offerSentence = static function (string $effectiveDataRoot, string $databaseDirectory) use ($configuredBackups, $targetDatabaseSchema, $targetMinimumDatabaseSchema, $targetVersion, $shown): string {
    $backupDirectory = $configuredBackups !== '' ? rtrim($configuredBackups, '/\\') : $effectiveDataRoot . '/backups';
    // The name of App\Backup\BackupWorkingFolder, beside the database.
    $workingFolder = $databaseDirectory . '/.backup-working';
    $newest = null;
    foreach ([...(glob($backupDirectory . '/pre_update_*') ?: []), ...(glob($workingFolder . '/*.db') ?: []), ...(glob($workingFolder . '/*.db.gz') ?: [])] as $path) {
        if (preg_match('/^pre_update_(v\d[^_]*)_from_v(\d+)_(\d{8})_(\d{6})\.db(?:\.gz)?$/', basename($path), $parts) !== 1
            || (int) $parts[2] > $targetDatabaseSchema || (int) $parts[2] < $targetMinimumDatabaseSchema || !is_file($path)) {
            continue;
        }
        $madeAt = $parts[3] . $parts[4];
        if ($newest === null || $madeAt > $newest['madeAt']) {
            $newest = ['name' => basename($path), 'folder' => dirname($path), 'updatedBy' => $parts[1], 'madeAt' => $madeAt];
        }
    }
    if ($newest === null) {
        return "No backup from before that update was found in {$shown($backupDirectory)}, so {$targetVersion} cannot open this data, and installing it leaves Tabularr on a page that says so. To keep your data, install the newer version again instead.";
    }
    $when = substr($newest['madeAt'], 0, 4) . '-' . substr($newest['madeAt'], 4, 2) . '-' . substr($newest['madeAt'], 6, 2)
        . ' ' . substr($newest['madeAt'], 8, 2) . ':' . substr($newest['madeAt'], 10, 2) . ' UTC';

    // The backup is named by its date, its update, and its folder, not by its file name. That name
    // is about 63 characters with no space, wider than the text of Setup's message box, which then
    // breaks it in the middle wherever it stands. The offer page after the install gives it whole.
    return "After {$targetVersion} is installed, Tabularr offers to restore the backup made on {$when} before the update to {$newest['updatedBy']} changed the database. It restores it only when you confirm. Everything Tabularr recorded since then is lost, and your media files are not touched.\n\n"
        . "That backup is in the folder {$shown($newest['folder'])}, and the page Tabularr shows once it is installed gives its file name.";
};

$configuredDataRoot = $global['data_dir'] ?? '';
$rootForBackups = is_string($configuredDataRoot) && trim($configuredDataRoot) !== '' ? rtrim(trim($configuredDataRoot), '/\\') : $dataRoot;
if ($configSchema > $targetConfigSchema) {
    $configuredForBackups = is_string($global['db_dir'] ?? null) ? trim($global['db_dir']) : '';
    $overrideForBackups = trim((string) getenv('TABULARR_DB_PATH'));
    $directoryForBackups = $overrideForBackups !== '' ? dirname($overrideForBackups)
        : ($configuredForBackups !== '' ? rtrim($configuredForBackups, '/\\') : $rootForBackups . '/databases');
    fwrite(STDOUT, "The settings file {$shown($configPath)} was changed by a newer version of Tabularr (schema v{$configSchema}), and {$targetVersion} reads up to schema v{$targetConfigSchema}. {$offerSentence($rootForBackups, $directoryForBackups)}\n");
    exit(3);
}

if (!is_string($configuredDataRoot)) {
    fwrite(STDOUT, "The data folder in {$shown($configPath)} is invalid.\n");
    exit(2);
}
$effectiveDataRoot = trim($configuredDataRoot) !== ''
    ? rtrim(trim($configuredDataRoot), '/\\')
    : $dataRoot;
$configuredDirectory = $global['db_dir'] ?? '';
if (!is_string($configuredDirectory)) {
    fwrite(STDOUT, "The database folder in {$shown($configPath)} is invalid.\n");
    exit(2);
}
$databaseDirectory = trim($configuredDirectory) !== ''
    ? rtrim(trim($configuredDirectory), '/\\')
    : $effectiveDataRoot . '/databases';

$databaseFilename = 'tabularr.db';
$defaults = $config['defaults'] ?? null;
$defines = is_array($defaults) ? ($defaults['defines'] ?? []) : [];
if (is_array($defines)) {
    foreach ($defines as $define) {
        if (!is_string($define) || !str_contains($define, '=')) {
            continue;
        }
        [$name, $value] = explode('=', $define, 2);
        if (trim($name) === 'tabularr.db-file' && trim($value) !== '') {
            $databaseFilename = trim($value);
        }
    }
}

$databaseOverride = trim((string) getenv('TABULARR_DB_PATH'));
$databasePath = $databaseOverride !== '' ? $databaseOverride : $databaseDirectory . '/' . $databaseFilename;
$databasePaths = [];
foreach ([$databasePath, $databasePath . '.pending-restore'] as $candidate) {
    if (is_file($candidate)) {
        $databasePaths[] = $candidate;
    }
}

if ($databasePaths === [] && $databaseOverride === '' && $databaseFilename === 'tabularr.db'
    && is_dir($databaseDirectory)) {
    $discovered = glob($databaseDirectory . '/*.db');
    if (is_array($discovered)) {
        $discovered = array_values(array_filter(
            $discovered,
            static fn(string $path): bool => !in_array(basename($path), ['runtime.db', 'cache.db'], true),
        ));
        if (count($discovered) === 1) {
            $databasePath = $discovered[0];
            $databasePaths[] = $databasePath;
            if (is_file($databasePath . '.pending-restore')) {
                $databasePaths[] = $databasePath . '.pending-restore';
            }
        } elseif (count($discovered) > 1) {
            fwrite(STDOUT, "More than one possible library database was found in {$shown($databaseDirectory)}; the existing data cannot be checked.\n");
            exit(2);
        }
    }
}

if ($databasePaths === []) {
    $hasConfiguredLocation = $databaseOverride !== ''
        || trim($configuredDirectory) !== ''
        || trim($configuredDataRoot) !== ''
        || $databaseFilename !== 'tabularr.db';
    if ($hasConfiguredLocation) {
        fwrite(STDOUT, "No library database was found at {$shown($databasePath)}; the configured database location cannot be checked.\n");
        exit(2);
    }
    fwrite(STDOUT, "No library database was found at {$shown($databasePath)}; no database needs a compatibility check.\n");
    exit(0);
}
if (!class_exists(SQLite3::class)) {
    fwrite(STDOUT, "SQLite3 is unavailable, so the existing database cannot be checked.\n");
    exit(2);
}

$schemas = [];
foreach ($databasePaths as $path) {
    try {
        $database = new SQLite3($path, SQLITE3_OPEN_READONLY);
        $schema = $database->querySingle('PRAGMA user_version');
        $database->close();
    } catch (Throwable $error) {
        fwrite(STDOUT, "Cannot read the database schema at {$shown($path)}: {$error->getMessage()}\n");
        exit(2);
    }

    if (!is_int($schema)) {
        fwrite(STDOUT, "The database at {$shown($path)} did not return a schema version.\n");
        exit(2);
    }
    if ($schema > $targetDatabaseSchema) {
        fwrite(STDOUT, "The database {$shown($path)} was changed by a newer version of Tabularr (schema v{$schema}), and {$targetVersion} reads up to schema v{$targetDatabaseSchema}. {$offerSentence($effectiveDataRoot, dirname($databasePath))}\n");
        exit(3);
    }
    $schemas[] = 'v' . $schema;
}

fwrite(STDOUT, 'Existing database schema ' . implode(', ', $schemas) . " and config schema v{$configSchema} are compatible.\n");
exit(0);
