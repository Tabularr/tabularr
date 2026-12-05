<?php

declare(strict_types=1);

/**
 * Build-time probe that build-sqlite.ps1 runs under the FrankenPHP bundle's php.exe.
 *
 * `hash <file>` prints the file's SHA3-256, which Windows PowerShell 5.1 cannot compute.
 * `bundle` prints one JSON line with the SQLite version and `PRAGMA compile_options` of the
 * libsqlite3.dll that php_sqlite3.dll loaded, which is the bundle's own.
 * `check` opens an in-memory database through SQLite3 and through Pdo\Sqlite, prints one JSON
 * line describing both, and waits for a line on STDIN so the caller can read this process's
 * module list while libsqlite3.dll is loaded.
 */

$mode = $argv[1] ?? '';

if ($mode === 'hash') {
    $hash = hash_file('sha3-256', $argv[2] ?? '');
    if ($hash === false) {
        fwrite(STDOUT, 'FAIL cannot read ' . ($argv[2] ?? '') . "\n");
        exit(1);
    }
    fwrite(STDOUT, $hash . "\n");
    exit(0);
}

if ($mode === 'bundle') {
    if (!class_exists(SQLite3::class)) {
        fwrite(STDOUT, "FAIL php_sqlite3.dll did not load\n");
        exit(1);
    }
    try {
        $bundle = new SQLite3(':memory:');
        $bundle->enableExceptions(true);
        $bundleOptions = [];
        $options = $bundle->query('PRAGMA compile_options');
        while (($row = $options->fetchArray(SQLITE3_NUM)) !== false) {
            $bundleOptions[] = (string) $row[0];
        }
    } catch (Throwable $e) {
        fwrite(STDOUT, 'FAIL ' . $e->getMessage() . "\n");
        exit(1);
    }
    fwrite(STDOUT, json_encode([
        'version' => SQLite3::version()['versionString'],
        'compile_options' => $bundleOptions,
    ], JSON_THROW_ON_ERROR) . "\n");
    exit(0);
}

if ($mode !== 'check') {
    fwrite(STDOUT, "FAIL usage: probe-sqlite.php hash <file> | bundle | check\n");
    exit(2);
}

if (!class_exists(SQLite3::class) || !class_exists(Pdo\Sqlite::class)) {
    fwrite(STDOUT, "FAIL php_sqlite3.dll or php_pdo_sqlite.dll did not load\n");
    exit(1);
}

try {
    $native = new SQLite3(':memory:');
    $native->enableExceptions(true);
    $nativeOptions = [];
    $options = $native->query('PRAGMA compile_options');
    while (($row = $options->fetchArray(SQLITE3_NUM)) !== false) {
        $nativeOptions[] = (string) $row[0];
    }
    $native->exec('CREATE VIRTUAL TABLE probe USING fts5(body)');
    // The Media table's search reads a trigram index of the file names, see V298FileNameSearchIndex.
    $native->exec("CREATE VIRTUAL TABLE probe_names USING fts5(name, tokenize='trigram', detail=full)");

    $pdo = new Pdo\Sqlite('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdoOptions = array_map('strval', $pdo->query('PRAGMA compile_options')->fetchAll(PDO::FETCH_COLUMN));
    $pdo->exec('CREATE VIRTUAL TABLE probe USING fts5(body)');
    $pdo->exec("CREATE VIRTUAL TABLE probe_names USING fts5(name, tokenize='trigram', detail=full)");

    $report = [
        'sqlite3_version' => SQLite3::version()['versionString'],
        'sqlite3_source_id' => (string) $native->querySingle('SELECT sqlite_source_id()'),
        'sqlite3_compile_options' => $nativeOptions,
        'pdo_version' => (string) $pdo->query('SELECT sqlite_version()')->fetchColumn(),
        'pdo_source_id' => (string) $pdo->query('SELECT sqlite_source_id()')->fetchColumn(),
        'pdo_compile_options' => $pdoOptions,
    ];
} catch (Throwable $e) {
    fwrite(STDOUT, 'FAIL ' . $e->getMessage() . "\n");
    exit(1);
}

fwrite(STDOUT, json_encode($report, JSON_THROW_ON_ERROR) . "\n");
fflush(STDOUT);
fgets(STDIN);
exit(0);
