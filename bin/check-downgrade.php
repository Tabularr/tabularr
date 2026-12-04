<?php

declare(strict_types=1);

/**
 * Checks existing data before Windows Setup replaces an installed build.
 * Exit 0 permits replacement, 3 means newer data, and 2 means the check could not finish.
 */

$arguments = [];
$rawArguments = $GLOBALS['argv'] ?? [];
foreach (is_array($rawArguments) ? $rawArguments : [] as $argument) {
    if (is_string($argument)) {
        $arguments[] = $argument;
    }
}
if (count($arguments) !== 5 || !ctype_digit($arguments[2]) || !ctype_digit($arguments[3])) {
    fwrite(STDOUT, "Downgrade check needs a data root, both target schema versions, and the target version.\n");
    exit(2);
}

// A path as the system it belongs to spells it. The paths here are joined with '/'.
$shown = static fn(string $path): string => preg_match('#^(?:[A-Za-z]:|\\\\\\\\)#', $path) === 1 ? str_replace('/', '\\', $path) : $path;

$dataRoot = rtrim($arguments[1], '/\\');
$targetDatabaseSchema = (int) $arguments[2];
$targetConfigSchema = (int) $arguments[3];
$targetVersion = $arguments[4];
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
if ($configSchema > $targetConfigSchema) {
    fwrite(STDOUT, "The settings file {$shown($configPath)} was changed by a newer version of Tabularr (schema v{$configSchema}), and {$targetVersion} reads up to schema v{$targetConfigSchema}. Restore a compatible backup before downgrading.\n");
    exit(3);
}

$global = $config['global_config'];
$configuredDataRoot = $global['data_dir'] ?? '';
if (!is_string($configuredDataRoot)) {
    fwrite(STDOUT, "The data directory in {$shown($configPath)} is invalid.\n");
    exit(2);
}
$effectiveDataRoot = trim($configuredDataRoot) !== ''
    ? rtrim(trim($configuredDataRoot), '/\\')
    : $dataRoot;
$configuredDirectory = $global['db_dir'] ?? '';
if (!is_string($configuredDirectory)) {
    fwrite(STDOUT, "The database directory in {$shown($configPath)} is invalid.\n");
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
        fwrite(STDOUT, "The database {$shown($path)} was changed by a newer version of Tabularr (schema v{$schema}), and {$targetVersion} reads up to schema v{$targetDatabaseSchema}. Restore a compatible backup before downgrading.\n");
        exit(3);
    }
    $schemas[] = 'v' . $schema;
}

fwrite(STDOUT, 'Existing database schema ' . implode(', ', $schemas) . " and config schema v{$configSchema} are compatible.\n");
exit(0);
