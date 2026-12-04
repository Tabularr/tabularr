<?php

declare(strict_types=1);

/**
 * Measures how long the media table takes to load, on a frozen copy of the library.
 *
 *     php tools/table-bench.php snapshot [--name=NAME] [--source=PATH | --from=SNAPSHOT]
 *     php tools/table-bench.php run [--snapshot=NAME] [--profile=quick|standard|full] [--label=TEXT]
 *                                   [--kinds=scenario,preset,combo,context,filter] [--views=flat,folder]
 *                                   [--only=PATTERN,...] [--limit=N] [--repeats=N]
 *                                   [--column-preset=ID] [--drop-os-cache] [--refresh-values] [--migrate]
 *     php tools/table-bench.php report <run> [--budget-hot-ms=N] [--budget-cold-ms=N] [--heavy-ratio=N]
 *     php tools/table-bench.php compare [<baseline run>] [<run>] [--tolerance=1.5] [--floor-ms=50]
 *     php tools/table-bench.php accept <run>
 *     php tools/table-bench.php list
 *
 * Each case goes through `MediaTableService::fetchRows()`, which is the table load a page
 * or a scroll asks for, minus the HTML. A cold sample closes and reopens the library
 * connection first, so SQLite's page cache is empty. One more load goes through
 * `MediaTableRepository::fetchRows()` alone, which is the query part the verdicts compare.
 * A filter-sweep case times only that repository load, because the payload the service
 * builds around it costs the same for every filter and the load matrix measures it.
 *
 * Run it with `php -dxdebug.mode=off -dopcache.enable_cli=1`, which is how production runs
 * PHP. The tool refuses to measure with Xdebug active.
 *
 * Runs live under `$TABULARR_DATA_DIR/bench/`. `TABULARR_DATA_DIR` must name a data root that
 * already has a config.json, so a worktree cannot create a stray one. A snapshot is a data
 * root of its own under the system temp directory, and a run boots the app on it. The tool
 * removes a snapshot nothing has used for a month, and the runs of a removed snapshot after
 * half a year, as `TableBenchRetention` decides.
 *
 * Exit codes: 0 nothing got worse, 1 a regression against the accepted baseline, 2 the runs
 * are incomparable, 3 the tool could not do its job.
 *
 * The pure half lives in tools/table-bench-core.php. docs/TABLE_BENCHMARK.md is the guide.
 */

use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\ScratchDataRoot;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\QueryPlanAuditor;
use App\Core\Database\QueryPlanViolation;
use App\Core\Logging\Logger;
use App\Kernel\Bootstrap;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TransientCountMemo;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaTableContextResolver;
use App\Web\Services\MediaTableService;
use DI\Container;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/table-bench-core.php';

const TABLE_BENCH_EXIT_OK = 0;
const TABLE_BENCH_EXIT_REGRESSION = 1;
const TABLE_BENCH_EXIT_INCOMPARABLE = 2;
const TABLE_BENCH_EXIT_FAILURE = 3;

/** Stops the tool with a message and the failure exit code. */
function bench_fail(string $message): never
{
    fwrite(STDERR, 'table-bench: ' . $message . "\n");
    exit(TABLE_BENCH_EXIT_FAILURE);
}

function bench_say(string $message): void
{
    fwrite(STDERR, $message . "\n");
}

/**
 * Splits argv into positional arguments and `--name=value` options. A bare `--flag` is true.
 *
 * @param list<string> $args
 * @return array{0: list<string>, 1: array<string, string|true>}
 */
function bench_parse_args(array $args): array
{
    $positional = [];
    $options = [];
    foreach ($args as $arg) {
        if (str_starts_with($arg, '--')) {
            $pair = explode('=', substr($arg, 2), 2);
            $options[$pair[0]] = $pair[1] ?? true;
            continue;
        }
        $positional[] = $arg;
    }

    return [$positional, $options];
}

/** @param array<string, string|true> $options */
function bench_opt(array $options, string $name, ?string $default = null): ?string
{
    $value = $options[$name] ?? null;
    if ($value === null || $value === true) {
        return $value === true ? '1' : $default;
    }

    return $value;
}

/**
 * @param array<string, string|true> $options
 * @return list<string>
 */
function bench_list_opt(array $options, string $name): array
{
    $raw = bench_opt($options, $name, '') ?? '';

    return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn(string $v): bool => $v !== ''));
}

/**
 * The data root `TABULARR_DATA_DIR` names, which must already hold a config.json.
 *
 * The tool never falls back to the default root, because a worktree's default is a directory
 * that does not exist yet and booting would create it.
 */
function bench_data_root(): string
{
    $dataRoot = rtrim(trim((string) getenv(AppDataRoot::ENV_VAR)), '/\\');
    if ($dataRoot === '') {
        bench_fail('set TABULARR_DATA_DIR to an existing data root, such as the main checkout\'s data directory');
    }
    if (!is_file($dataRoot . '/config.json')) {
        bench_fail('the data root ' . $dataRoot . ' has no config.json');
    }

    return $dataRoot;
}

/** Where runs live, under the data root, because `compare` and `accept` read them back. */
function bench_root(): string
{
    return bench_data_root() . '/bench';
}

/** Where snapshots live, under the system temp directory, because each is a whole data root. */
function bench_snapshots_dir(): string
{
    return TableBenchRetention::snapshotRoot(sys_get_temp_dir());
}

/** Deletes a folder and everything in it, and says whether it is gone. */
function bench_remove_tree(string $dir): bool
{
    if (!is_dir($dir)) {
        return true;
    }
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        /** @var SplFileInfo $entry */
        $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }

    return @rmdir($dir) || !is_dir($dir);
}

/**
 * Removes the snapshots nothing has used for a month, and the run folders of removed snapshots
 * once they are half a year old.
 *
 * A snapshot another process holds the run lock of is in use and stays. Each removal is
 * reported, and one that fails leaves the snapshot for the next command to try again.
 */
function bench_prune(string $root): void
{
    $lastUsed = [];
    foreach (bench_snapshot_names() as $name) {
        $dir = bench_snapshots_dir() . '/' . $name;
        $lastUsed[$name] = max((int) @filemtime($dir . '/snapshot.json'), (int) @filemtime($dir . '/run.lock'));
    }
    foreach (TableBenchRetention::idleSnapshots($lastUsed, time()) as $name) {
        $dir = bench_snapshots_dir() . '/' . $name;
        $handle = @fopen($dir . '/run.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            continue;
        }
        flock($handle, LOCK_UN);
        fclose($handle);
        bench_say(bench_remove_tree($dir)
            ? sprintf('Removed snapshot %s, which nothing has used for %d days.', $name, TableBenchRetention::SNAPSHOT_IDLE_DAYS)
            : 'Could not remove all of snapshot ' . $name . ' at ' . $dir . '. The next command tries again.');
    }

    $used = [];
    foreach (bench_snapshot_names() as $name) {
        $used[] = $name;
        $used[] = bench_lineage(bench_read_json(bench_snapshots_dir() . '/' . $name . '/snapshot.json'));
    }
    $lastChanged = [];
    foreach (bench_run_folders($root) as $name) {
        $times = array_map(static fn(string $file): int => (int) @filemtime($file), glob($root . '/runs/' . $name . '/*') ?: []);
        $lastChanged[$name] = $times === [] ? 0 : max($times);
    }
    foreach (TableBenchRetention::expiredRunFolders($lastChanged, $used, time()) as $name) {
        if (bench_remove_tree($root . '/runs/' . $name)) {
            bench_say(sprintf('Removed the runs of snapshot %s, which is gone and whose last run is over %d days old.', $name, TableBenchRetention::RUN_KEEP_DAYS));
        }
    }
}

function bench_ensure_dir(string $dir): void
{
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        bench_fail('could not create ' . $dir);
    }
}

/** @return array<string, mixed> */
function bench_read_json(string $path): array
{
    $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

    return is_array($decoded) ? $decoded : [];
}

/** @param array<string, mixed> $data */
function bench_write_json(string $path, array $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false || file_put_contents($path, $json . "\n") === false) {
        bench_fail('could not write ' . $path);
    }
}

/**
 * The library database the app on this data root opens, read from the environment and
 * config.json without booting the app.
 */
function bench_default_source(): string
{
    $override = trim((string) getenv('TABULARR_DB_PATH'));
    if ($override !== '') {
        return $override;
    }
    $config = bench_read_json(bench_data_root() . '/config.json');
    $dbDir = trim((string) ($config['global_config']['db_dir'] ?? ''));
    if ($dbDir === '') {
        $dbDir = bench_data_root() . '/databases';
    }

    return rtrim($dbDir, '/\\') . '/tabularr.db';
}

/**
 * Row counts and page layout of a database file, opened read-only.
 *
 * @return array<string, mixed>
 */
function bench_describe_database(string $path): array
{
    $db = new SQLite3($path, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(30000);
    $read = static fn(string $sql): int => (int) $db->querySingle($sql);
    $description = [
        'stored_files'   => $read('SELECT COUNT(*) FROM media_files'),
        'live_files'     => $read('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'),
        'user_version'   => $read('PRAGMA user_version'),
        'page_size'      => $read('PRAGMA page_size'),
        'page_count'     => $read('PRAGMA page_count'),
        'freelist_count' => $read('PRAGMA freelist_count'),
        'has_stat1'      => $read("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'") > 0,
    ];
    $db->close();
    $description['file_bytes'] = (int) filesize($path);

    return $description;
}

/**
 * Takes the snapshot's run lock for the life of the process, or stops the tool.
 *
 * Two runs on one snapshot slow each other down and empty each other's count cache,
 * so both would record wrong numbers.
 *
 * @return resource
 */
function bench_lock_snapshot(string $snapshotDir)
{
    $handle = fopen($snapshotDir . '/run.lock', 'c');
    if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
        bench_fail('another table-bench process is using the snapshot at ' . $snapshotDir);
    }
    // The lock file's time is when the snapshot was last used, which keeps it from being pruned.
    touch($snapshotDir . '/run.lock');

    return $handle;
}

/** The `user_version` of a database file, read without booting the app. */
function bench_schema_version(string $path): int
{
    $db = new SQLite3($path, SQLITE3_OPEN_READONLY);
    $version = (int) $db->querySingle('PRAGMA user_version');
    $db->close();

    return $version;
}

/**
 * The snapshot whose runs a snapshot's runs are compared with. A clone keeps the lineage of
 * the snapshot it was cloned from.
 *
 * @param array<string, mixed> $manifest
 */
function bench_lineage(array $manifest): string
{
    return (string) ($manifest['lineage'] ?? $manifest['name'] ?? '');
}

/**
 * Copies the data root's config.json into the snapshot, which is a data root of its own.
 *
 * Every `*_dir` key is blanked, so the database, logs, temp and runtime files of a run
 * resolve inside the snapshot and a trash directory from another machine cannot stop the
 * boot. The port is {@see ScratchDataRoot::PORT}, so a run publishes no event to the hub of
 * a Tabularr installed on this computer. The libraries, connections and other settings stay
 * as they are.
 *
 * @return array<string, string> The `*_dir` keys that were changed, with their original values.
 */
function bench_write_snapshot_config(string $sourceConfig, string $targetConfig): array
{
    $config = bench_read_json($sourceConfig);
    $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
    $overrides = [];
    foreach ($global as $key => $value) {
        if (is_string($key) && str_ends_with($key, '_dir') && is_string($value) && $value !== '') {
            $overrides[$key] = $value;
            $global[$key] = '';
        }
    }
    $config['global_config'] = $global;
    bench_write_json($targetConfig, ScratchDataRoot::config($config));

    return $overrides;
}

/** @param array<string, string|true> $options */
function bench_cmd_snapshot(array $options): int
{
    $root = bench_root();
    bench_prune($root);
    $name = bench_opt($options, 'name', date('Y-m-d')) ?? '';
    if (preg_match('/^[A-Za-z0-9._-]+$/', $name) !== 1) {
        bench_fail('a snapshot name may hold letters, digits, dots, dashes and underscores only');
    }
    $dir = bench_snapshots_dir() . '/' . $name;
    if (file_exists($dir)) {
        bench_fail('snapshot ' . $name . ' already exists at ' . $dir . '. Pass --name to create another one.');
    }
    $from = bench_opt($options, 'from');
    $fromDir = $from !== null ? bench_snapshots_dir() . '/' . $from : null;
    $fromManifest = [];
    if ($fromDir !== null) {
        $fromManifest = bench_read_json($fromDir . '/snapshot.json');
        if ($fromManifest === []) {
            bench_fail('there is no snapshot named ' . $from);
        }
        $fromLock = bench_lock_snapshot($fromDir);
    }
    $source = $fromDir !== null ? $fromDir . '/databases/tabularr.db' : (bench_opt($options, 'source') ?? bench_default_source());
    if (!is_file($source)) {
        bench_fail('the source database ' . $source . ' does not exist');
    }

    bench_ensure_dir($dir . '/databases');
    $partial = $dir . '/databases/tabularr.db.partial';
    $final = $dir . '/databases/tabularr.db';
    bench_say(sprintf('Copying %s (%.2f GB) to %s', $source, filesize($source) / 1073741824, $final));

    // The online backup API copies pages as they are, so the copy keeps the source's
    // fragmentation and statistics, and a WAL source is read as one consistent snapshot.
    $startedAt = microtime(true);
    $sourceDb = new SQLite3($source, SQLITE3_OPEN_READONLY);
    $sourceDb->busyTimeout(30000);
    $targetDb = new SQLite3($partial);
    $copied = $sourceDb->backup($targetDb);
    $sourceDb->close();
    $targetDb->close();
    if (!$copied) {
        @unlink($partial);
        bench_fail('the backup API failed to copy ' . $source);
    }
    if (!rename($partial, $final)) {
        bench_fail('could not move ' . $partial . ' into place');
    }

    // A clone takes its config and sampled values from the snapshot it copies, so its cases
    // and their values are the ones the original's runs measured.
    if ($fromDir !== null) {
        foreach (['config.json', 'values.json'] as $file) {
            if (is_file($fromDir . '/' . $file) && !copy($fromDir . '/' . $file, $dir . '/' . $file)) {
                bench_fail('could not copy ' . $file . ' from snapshot ' . $from);
            }
        }
        $overrides = (array) ($fromManifest['config_overrides'] ?? []);
    } else {
        $overrides = bench_write_snapshot_config(bench_data_root() . '/config.json', $dir . '/config.json');
    }

    $manifest = [
        'name'             => $name,
        'lineage'          => $fromDir !== null ? bench_lineage($fromManifest) : $name,
        'cloned_from'      => $from,
        'source'           => $source,
        'created_at'       => date(DATE_ATOM),
        'copy_seconds'     => round(microtime(true) - $startedAt, 1),
        'config_overrides' => $overrides,
    ] + bench_describe_database($final);
    bench_write_json($dir . '/snapshot.json', $manifest);

    bench_say(sprintf(
        'Snapshot %s: %s stored files, %s live, schema %d, copied in %.1f s.',
        $name,
        number_format($manifest['stored_files']),
        number_format($manifest['live_files']),
        $manifest['user_version'],
        $manifest['copy_seconds'],
    ));

    return TABLE_BENCH_EXIT_OK;
}

/** @return list<string> Snapshot names, oldest first. */
function bench_snapshot_names(): array
{
    $names = [];
    foreach (glob(bench_snapshots_dir() . '/*/snapshot.json') ?: [] as $manifest) {
        $names[] = basename(dirname($manifest));
    }
    sort($names);

    return $names;
}

/** @return list<string> The names of the snapshots that have a run folder, whether or not the snapshot is left. */
function bench_run_folders(string $root): array
{
    $names = array_map('basename', glob($root . '/runs/*', GLOB_ONLYDIR) ?: []);
    sort($names);

    return $names;
}

/** @return list<string> Run file paths of a snapshot, oldest first. */
function bench_run_files(string $root, string $snapshot): array
{
    $files = glob($root . '/runs/' . $snapshot . '/*.jsonl') ?: [];
    sort($files);

    return $files;
}

function bench_baseline_marker(string $root, string $snapshot): string
{
    return $root . '/runs/' . $snapshot . '/baseline.txt';
}

function bench_baseline_path(string $root, string $snapshot): ?string
{
    $marker = bench_baseline_marker($root, $snapshot);
    if (!is_file($marker)) {
        return null;
    }
    $path = $root . '/runs/' . $snapshot . '/' . trim((string) file_get_contents($marker)) . '.jsonl';

    return is_file($path) ? $path : null;
}

/**
 * The accepted baseline a run of this snapshot is compared with: its own, or else the one
 * of the snapshot it was cloned from.
 *
 * @param array<string, mixed> $snapshotMeta
 */
function bench_baseline_for(string $root, array $snapshotMeta): ?string
{
    return bench_baseline_path($root, (string) ($snapshotMeta['name'] ?? ''))
        ?? bench_baseline_path($root, bench_lineage($snapshotMeta));
}

/**
 * Resolves a run argument: a path to a run file, a run id, or `latest`.
 */
function bench_resolve_run(string $root, string $arg): string
{
    if (is_file($arg)) {
        return $arg;
    }
    $all = [];
    foreach (bench_run_folders($root) as $snapshot) {
        foreach (bench_run_files($root, $snapshot) as $file) {
            $all[basename($file, '.jsonl')] = $file;
        }
    }
    if ($arg === 'latest') {
        uksort($all, 'strcmp');
        $last = end($all);
        return $last !== false ? $last : bench_fail('there are no runs yet');
    }

    return $all[$arg] ?? bench_fail('no run named ' . $arg);
}

/**
 * @return array{meta: array<string, mixed>, results: list<array<string, mixed>>, end: array<string, mixed>|null}
 */
function bench_load_run(string $path): array
{
    $contents = file_get_contents($path);
    if ($contents === false) {
        bench_fail('could not read ' . $path);
    }

    return TableBenchRunFile::parse($contents);
}

/**
 * @param array<string, string|true> $options
 * @return array<string, float>
 */
function bench_thresholds(array $options): array
{
    $map = ['budget-hot-ms' => 'budget_hot_ms', 'budget-cold-ms' => 'budget_cold_ms', 'heavy-ratio' => 'heavy_ratio', 'heavy-floor-ms' => 'heavy_floor_ms'];
    $out = [];
    foreach ($map as $option => $key) {
        $value = bench_opt($options, $option);
        if ($value !== null) {
            $out[$key] = (float) $value;
        }
    }

    return $out;
}

function bench_cmd_list(): int
{
    $root = bench_root();
    bench_prune($root);
    $snapshots = bench_snapshot_names();
    $names = array_values(array_unique([...$snapshots, ...bench_run_folders($root)]));
    sort($names);
    if ($names === []) {
        bench_say('No snapshots under ' . bench_snapshots_dir() . '. Create one with: php tools/table-bench.php snapshot');
        return TABLE_BENCH_EXIT_OK;
    }
    foreach ($names as $name) {
        if (!in_array($name, $snapshots, true)) {
            echo sprintf("%s  snapshot removed, runs kept\n", $name);
        } else {
            $manifest = bench_read_json(bench_snapshots_dir() . '/' . $name . '/snapshot.json');
            echo sprintf(
                "%s  %s live files, schema %d, created %s\n",
                $name,
                number_format((int) ($manifest['live_files'] ?? 0)),
                (int) ($manifest['user_version'] ?? 0),
                $manifest['created_at'] ?? '?',
            );
        }
        $baseline = bench_baseline_path($root, $name);
        foreach (bench_run_files($root, $name) as $file) {
            $run = bench_load_run($file);
            echo sprintf(
                "  %s%s  profile %s, %d cases%s\n",
                basename($file, '.jsonl'),
                $file === $baseline ? ' (baseline)' : '',
                $run['meta']['profile'] ?? '?',
                count($run['results']),
                $run['end'] === null ? ', unfinished' : '',
            );
        }
    }

    return TABLE_BENCH_EXIT_OK;
}

/** @param array<string, string|true> $options */
function bench_cmd_report(array $positional, array $options): int
{
    $root = bench_root();
    $path = bench_resolve_run($root, $positional[0] ?? 'latest');
    $run = bench_load_run($path);
    $report = TableBenchReport::render($run['meta'], $run['results'], $run['end'], bench_thresholds($options));
    $mdPath = substr($path, 0, -strlen('.jsonl')) . '.md';
    file_put_contents($mdPath, $report);
    echo $report;
    bench_say('Wrote ' . $mdPath);

    return TABLE_BENCH_EXIT_OK;
}

/**
 * Compares two run files, prints the comparison and returns its exit code.
 *
 * @param array<string, string|true> $options
 */
function bench_compare_files(string $oldPath, string $newPath, array $options, bool $print): int
{
    $old = bench_load_run($oldPath);
    $new = bench_load_run($newPath);
    $comparison = TableBenchCompare::compare(
        $old['meta'],
        $old['results'],
        $new['meta'],
        $new['results'],
        (float) (bench_opt($options, 'tolerance', '1.5') ?? '1.5'),
        (float) (bench_opt($options, 'floor-ms', '50') ?? '50'),
    );
    $text = TableBenchReport::renderComparison(basename($oldPath, '.jsonl'), basename($newPath, '.jsonl'), $comparison);
    $mdPath = substr($newPath, 0, -strlen('.jsonl')) . '.compare.md';
    file_put_contents($mdPath, $text);
    if ($print) {
        echo $text;
    }
    bench_say(sprintf(
        'Compared %d cases: %d regressions, %d improvements, %d row count changes, %d stopped loading. Wrote %s',
        $comparison['compared'],
        count($comparison['regressions']),
        count($comparison['improvements']),
        count($comparison['count_changes']),
        count($comparison['broke']),
        $mdPath,
    ));

    return TableBenchCompare::exitCode($comparison);
}

/** @param array<string, string|true> $options */
function bench_cmd_compare(array $positional, array $options): int
{
    $root = bench_root();
    $newPath = bench_resolve_run($root, $positional[1] ?? $positional[0] ?? 'latest');
    if (count($positional) >= 2) {
        $oldPath = bench_resolve_run($root, $positional[0]);
    } else {
        $snapshotMeta = (array) (bench_load_run($newPath)['meta']['snapshot'] ?? []);
        $snapshot = (string) ($snapshotMeta['name'] ?? '');
        $oldPath = bench_baseline_for($root, $snapshotMeta)
            ?? bench_fail('snapshot ' . $snapshot . ' has no accepted baseline. Accept one with: php tools/table-bench.php accept <run>');
    }

    return bench_compare_files($oldPath, $newPath, $options, true);
}

/** @param list<string> $positional */
function bench_cmd_accept(array $positional): int
{
    $root = bench_root();
    $path = bench_resolve_run($root, $positional[0] ?? bench_fail('name the run to accept'));
    $run = bench_load_run($path);
    if ($run['end'] === null) {
        bench_fail('run ' . basename($path, '.jsonl') . ' did not finish, so it cannot be a baseline');
    }
    $snapshot = (string) ($run['meta']['snapshot']['name'] ?? '');
    file_put_contents(bench_baseline_marker($root, $snapshot), basename($path, '.jsonl') . "\n");
    bench_say('Run ' . basename($path, '.jsonl') . ' is now the baseline for snapshot ' . $snapshot . '.');

    return TABLE_BENCH_EXIT_OK;
}

/**
 * Drives the booted app for one run: sampled values, case list, measurement and plans.
 */
final class TableBenchRunner
{
    private MediaTableService $service;
    private MediaTableRepository $repository;
    private MediaTableContextResolver $contextResolver;
    private MediaFilterRuleResolver $ruleResolver;

    /** @var array<int, array<string, mixed>> */
    private array $libraries = [];
    private MainDatabase $mainDatabase;
    private FolderGroupCountCacheRepository $folderCache;
    private MediaTableQueryBuilder $queryBuilder;
    private FolderGroupQueryBuilder $folderQueryBuilder;
    private CalculatedRollupMaterializer $rollupMaterializer;
    private FilterSetMaterializer $filterSetMaterializer;
    private AdditionalFilesMaterializer $additionalFilesMaterializer;

    /** @var array<string, string> */
    private array $baseParams = [];

    /** @var array{sort: string, dir: string, source: string} */
    private array $sort = ['sort' => '', 'dir' => '', 'source' => ''];

    /** @var list<string> */
    private array $visibleColumnKeys = [];

    /**
     * @param array<string, string|true> $options
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $options,
        private readonly int $repeats,
        private readonly bool $dropOsCache,
    ) {
        $this->service = $container->get(MediaTableService::class);
        $this->repository = $container->get(MediaTableRepository::class);
        $this->contextResolver = $container->get(MediaTableContextResolver::class);
        $this->ruleResolver = $container->get(MediaFilterRuleResolver::class);
        $this->mainDatabase = $container->get(MainDatabase::class);
        $this->folderCache = $container->get(FolderGroupCountCacheRepository::class);
        $this->queryBuilder = $container->get(MediaTableQueryBuilder::class);
        $this->folderQueryBuilder = $container->get(FolderGroupQueryBuilder::class);
        $this->rollupMaterializer = $container->get(CalculatedRollupMaterializer::class);
        $this->filterSetMaterializer = $container->get(FilterSetMaterializer::class);
        $this->additionalFilesMaterializer = $container->get(AdditionalFilesMaterializer::class);
    }

    public function databasePath(): string
    {
        return $this->mainDatabase->getDatabasePath();
    }

    /**
     * The request parameters every case starts from: the saved default sort, no filter preset,
     * and the column preset the command line names. Every load pages in the grid's block of
     * MediaTableMetadata::GRID_BLOCK_ROWS rows, which no parameter changes.
     *
     * A column preset that sorts leaves `sort` and `dir` out, so every case loads in the
     * preset's order the way a page load does. A case that names a sort overrides it, as a
     * header click does.
     *
     * @return array<string, string>
     */
    public function resolveBaseParams(): array
    {
        $settings = $this->container->get(AppSettingsRepository::class);
        $read = static function (string $key) use ($settings): string {
            $result = $settings->getByKey($key);
            $value = $result->isSuccess() ? ($result->getValue()['value'] ?? null) : null;
            return is_scalar($value) && (string) $value !== '' ? (string) $value : SettingsRegistry::defaultFor($key);
        };

        $dir = strtolower($read('ui.default_sort_direction'));
        $this->baseParams = [
            'sort'             => MediaTableMetadata::normalizeSortKey($read('ui.default_sort_field')),
            'dir'              => $dir === 'desc' ? 'desc' : 'asc',
            'filter_preset_id' => MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID,
        ];
        $columnPreset = bench_opt($this->options, 'column-preset');
        if ($columnPreset !== null) {
            $this->baseParams['column_preset_id'] = $columnPreset;
        }
        $this->sort = ['sort' => $this->baseParams['sort'], 'dir' => $this->baseParams['dir'], 'source' => 'saved default'];

        $probe = $this->baseParams;
        unset($probe['sort'], $probe['dir']);
        $context = $this->contextResolver->resolveTableContext(MediaQueryState::fromRequest(new Request('GET', '/media/table', $probe)), __METHOD__);
        if ($context->isFailure()) {
            bench_fail('the table context did not resolve: ' . $context->getMessage());
        }
        $additionalFilesValue = (array) $context->getValue();
        /** @var list<array<string, mixed>> $configs */
        $configs = array_values(array_filter((array) ($additionalFilesValue['visible_column_configs'] ?? []), 'is_array'));
        $presetSort = MediaColumnReferenceCatalog::presetSort($configs);
        if ($presetSort !== null) {
            $this->baseParams = $probe;
            $this->sort = $presetSort + ['source' => 'column preset'];
        }

        return $this->baseParams;
    }

    /**
     * The order every case loads in unless it names its own, and where it came from.
     *
     * @return array{sort: string, dir: string, source: string}
     */
    public function sort(): array
    {
        return $this->sort;
    }

    /**
     * One untimed load of the unfiltered table. It loads the classes and catalogs a first
     * request pays for, and its payload lists the libraries, presets and lookup values.
     *
     * @return array<string, mixed>
     */
    public function warmUp(): array
    {
        $fetch = $this->fetch($this->baseParams + ['view' => 'flat'], []);
        if ($fetch['payload'] === null) {
            bench_fail('the unfiltered table did not load: ' . $fetch['message']);
        }
        $payload = $fetch['payload'];
        $this->visibleColumnKeys = array_values(array_filter((array) ($payload['visible_column_keys'] ?? []), 'is_string'));
        $this->libraries = array_values(array_filter((array) ($payload['libraries'] ?? []), 'is_array'));

        return $payload;
    }

    /** @return list<string> */
    public function visibleColumnKeys(): array
    {
        return $this->visibleColumnKeys;
    }

    /**
     * A value per filter field that the library holds, plus the scope the load matrix uses.
     *
     * A lookup field takes the first entry of its lookup pool, since the distinct-values
     * endpoint refuses it. Every other field asks that endpoint, which the filter builder
     * also asks.
     *
     * @param array<string, mixed> $payload The warm-up payload.
     * @return array<string, mixed>
     */
    public function sampleValues(array $payload): array
    {
        $startedAt = microtime(true);
        $fields = [];
        $lookupData = (array) ($payload['filter_lookup_data'] ?? []);
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            $source = (string) $meta['source'];
            $field = (string) $meta['field'];
            // A calculated field has no stored column to take distinct values from.
            if (($meta['type'] ?? '') === 'boolean'
                || ($meta['value_type'] ?? '') === 'static_enum'
                || CalculatedFieldCatalog::isCalculatedSource($source)) {
                continue;
            }
            if (MediaTableMetadata::isLookupFilterField($source, $field)) {
                $fields[$key] = ['present' => self::firstLookupValue($lookupData[(string) ($meta['lookup_type'] ?? '')] ?? null)];
                continue;
            }
            $result = $this->service->fetchDistinctFilterValues($source, $field, 5);
            if ($result->isFailure()) {
                $fields[$key] = ['present' => null, 'error' => $result->getMessage()];
                continue;
            }
            $present = null;
            foreach ((array) ($result->getValue()['values'] ?? []) as $value) {
                if (is_scalar($value) && trim((string) $value) !== '') {
                    $present = (string) $value;
                    break;
                }
            }
            $fields[$key] = ['present' => $present];
        }

        [$largestLibrary, $samplePath] = $this->largestLibrary((array) ($payload['libraries'] ?? []));
        if ($largestLibrary !== null) {
            $fields['file.library_id'] = ['present' => (string) $largestLibrary];
        }

        return [
            'sampled_at'     => date(DATE_ATOM),
            'seconds'        => round(microtime(true) - $startedAt, 1),
            'sample_library' => $largestLibrary,
            'sample_path'    => $samplePath,
            'fields'         => $fields,
        ];
    }

    /**
     * Every case of the run, in measuring order.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $values
     * @param list<string> $kinds
     * @param list<string> $views
     * @return list<array<string, mixed>>
     */
    public function buildCases(array $payload, array $values, string $profile, array $kinds, array $views): array
    {
        $libraries = [];
        foreach ((array) ($payload['libraries'] ?? []) as $library) {
            if (is_array($library) && isset($library['id'])) {
                $libraries[] = ['id' => (int) $library['id'], 'name' => (string) ($library['name'] ?? $library['id'])];
            }
        }
        $presets = TableBenchCases::presetsOf((array) ($payload['filter_presets'] ?? []));
        $sorts = [];
        foreach (TableBenchCases::SORTS as [$sort, $dir]) {
            $normalized = MediaTableMetadata::normalizeSortKey($sort);
            if ($normalized !== $this->sort['sort'] && $normalized !== 'file.file_path') {
                $sorts[] = [$normalized, $dir];
            }
        }

        $catalog = MediaTableMetadata::filterFields();
        $fieldValues = (array) ($values['fields'] ?? []);
        $byKind = [
            'scenario' => TableBenchCases::scenarioCases($libraries, $values['sample_path'] ?? null, $sorts),
            'preset'   => TableBenchCases::presetCases($presets),
            'combo'    => TableBenchCases::comboCases($catalog, $fieldValues),
            'context'  => TableBenchCases::contextCases($libraries),
            'filter'   => TableBenchCases::filterCases($catalog, $fieldValues, $profile, $views),
        ];
        $cases = [];
        foreach (TableBenchCases::KINDS as $kind) {
            if (in_array($kind, $kinds, true)) {
                array_push($cases, ...$byKind[$kind]);
            }
        }

        return $cases;
    }

    /**
     * Measures one case: a cold load, then `repeats` hot loads, then its query plans.
     *
     * @param array<string, mixed> $case
     * @return array<string, mixed>
     */
    public function measure(array $case): array
    {
        $result = $case + ['status' => 'ok', 'message' => '', 'cold' => null, 'hot' => [], 'total_rows' => null, 'returned_rows' => null];
        if (isset($case['skip'])) {
            return ['status' => 'skipped', 'message' => $case['skip']] + $result;
        }

        $params = $this->baseParams;
        foreach ((array) $case['params'] as $name => $value) {
            $params[(string) $name] = (string) $value;
        }
        $params['view'] = (string) $case['view'];
        $headers = [];
        if (!empty($case['known_total'])) {
            $first = $this->fetch(['page' => '1'] + $params, []);
            if ($first['payload'] === null) {
                return ['status' => $first['status'], 'message' => $first['message']] + $result;
            }
            $params['known_total_rows'] = (string) (int) ($first['payload']['meta']['total_rows'] ?? 0);
            if (!empty($case['middle_page'])) {
                $params['page'] = (string) TableBenchCases::middlePage(
                    (int) $params['known_total_rows'],
                    MediaTableMetadata::GRID_BLOCK_ROWS,
                );
                $result['resolved_page'] = (int) $params['page'];
            }
            $headers = ['hx-request' => 'true'];
        }
        if ($case['cache'] === 'filled') {
            $this->fetch($params, $headers);
        }

        if ($case['kind'] === 'filter') {
            return $this->measureQueryOnly($case, $params, $headers, $result);
        }

        QueryPlanAuditor::startCollecting();
        $lastState = null;
        try {
            $this->prepareSample($case);
            $this->resetConnection();
            $cold = $this->fetch($params, $headers);
            if ($cold['payload'] === null) {
                return ['status' => $cold['status'], 'message' => $cold['message'], 'cold' => $cold['sample']] + $result;
            }
            $result['cold'] = $cold['sample'];
            $result['total_rows'] = (int) ($cold['payload']['meta']['total_rows'] ?? 0);
            $result['returned_rows'] = (int) ($cold['payload']['meta']['returned_rows'] ?? 0);
            $lastState = $cold['state'];
            for ($i = 0; $i < $this->repeats; $i++) {
                $this->prepareSample($case);
                $hot = $this->fetch($params, $headers);
                if ($hot['payload'] === null) {
                    return ['status' => $hot['status'], 'message' => 'hot load: ' . $hot['message']] + $result;
                }
                $result['hot'][] = $hot['sample'];
            }
            $this->prepareSample($case);
            $query = $this->fetchRepository($params, $headers, $lastState);
            $result['query'] = $query['status'] === 'ok' ? $query['sample'] : null;
        } finally {
            $violations = QueryPlanAuditor::stopCollecting();
        }

        return $this->withPlans($result, $case, $params, $lastState, $violations);
    }

    /**
     * Measures a filter-sweep case through the repository alone: a cold load and `repeats`
     * hot loads, whose fastest is also the query time.
     *
     * @param array<string, mixed> $case
     * @param array<string, string> $params
     * @param array<string, string> $headers
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function measureQueryOnly(array $case, array $params, array $headers, array $result): array
    {
        $result['level'] = 'query';
        $resolved = $this->resolveRules($params, $headers);
        if ($resolved['state'] === null) {
            return ['status' => $resolved['status'], 'message' => $resolved['message']] + $result;
        }
        $template = $resolved['state'];

        QueryPlanAuditor::startCollecting();
        try {
            $this->prepareSample($case);
            $this->resetConnection();
            $cold = $this->fetchRepository($params, $headers, $template);
            if ($cold['status'] !== 'ok') {
                return ['status' => $cold['status'], 'message' => $cold['message'], 'cold' => $cold['sample']] + $result;
            }
            $result['cold'] = $cold['sample'];
            $result['total_rows'] = $cold['total_rows'];
            $result['returned_rows'] = $cold['returned_rows'];
            for ($i = 0; $i < $this->repeats; $i++) {
                $this->prepareSample($case);
                $hot = $this->fetchRepository($params, $headers, $template);
                if ($hot['status'] !== 'ok') {
                    return ['status' => $hot['status'], 'message' => 'hot load: ' . $hot['message']] + $result;
                }
                $result['hot'][] = $hot['sample'];
            }
            $result['query'] = ['ms' => TableBenchJudge::hotMs($result)];
        } finally {
            $violations = QueryPlanAuditor::stopCollecting();
        }

        return $this->withPlans($result, $case, $params, $template, $violations);
    }

    /**
     * Adds the auditor findings and query plans to a measured case.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $case
     * @param array<string, string> $params
     * @param list<QueryPlanViolation> $violations
     * @return array<string, mixed>
     */
    private function withPlans(array $result, array $case, array $params, ?MediaQueryState $state, array $violations): array
    {
        $result['auditor'] = array_values(array_unique(array_map(
            static fn(QueryPlanViolation $v): string => $v->rule . ': ' . $v->message . ' | plan: ' . $v->detail,
            $violations,
        )));
        [$plans, $planError] = $this->plans($case, $params, $state);
        $result['plans'] = $plans;
        $result['plan_error'] = $planError;
        $result['plan_flags'] = TableBenchPlan::caseFlags($plans);

        return $result;
    }

    /**
     * The request's state with its filter rules resolved the way the service resolves them,
     * without the load around it.
     *
     * @param array<string, string> $params
     * @param array<string, string> $headers
     * @return array{state: MediaQueryState|null, status: string, message: string}
     */
    private function resolveRules(array $params, array $headers): array
    {
        $state = MediaQueryState::fromRequest(new Request('GET', '/media/table', $params, $headers));
        $context = $this->contextResolver->resolveTableContext($state, __METHOD__);
        if ($context->isFailure()) {
            return ['state' => null, 'status' => 'error', 'message' => $context->getMessage()];
        }
        $additionalFilesValue = $context->getValue();
        $resolved = $this->ruleResolver->resolveFilterRulesWithErrorsFromContext(is_array($additionalFilesValue) ? $additionalFilesValue : [], $this->libraries);
        if ($resolved['errors'] !== []) {
            return ['state' => null, 'status' => 'rejected', 'message' => 'Filter could not be applied. ' . implode(' ', $resolved['errors'])];
        }
        $state->filterRules = $resolved['rules'];

        return ['state' => $state, 'status' => 'ok', 'message' => ''];
    }

    /**
     * Prepares the next sample of `$case`. The kept Additional files match sets and filter sets
     * are dropped, so a first page fills its own, unless the case measures a page that reuses
     * them.
     *
     * @param array<string, mixed> $case
     */
    private function prepareSample(array $case): void
    {
        $this->prepareCache((string) $case['cache']);
        if (empty($case['keeps_match_set'])) {
            $this->additionalFilesMaterializer->dropKeptSets();
            $this->filterSetMaterializer->dropKeptSets();
        }
    }

    /** Empties the count cache for an `empty` case. */
    private function prepareCache(string $cache): void
    {
        if ($cache !== 'empty') {
            return;
        }
        $result = $this->folderCache->clear();
        if ($result->isFailure()) {
            bench_fail('could not empty the count cache: ' . $result->getMessage());
        }
    }

    /**
     * Closes and reopens the library connection, which empties SQLite's page cache, and
     * with `--drop-os-cache` also the Linux page cache.
     */
    private function resetConnection(): void
    {
        $this->mainDatabase->close();
        if ($this->dropOsCache) {
            self::dropOsCache();
        }
        $this->mainDatabase->reopen();
    }

    private static function dropOsCache(): void
    {
        $sync = proc_open(['sync'], [], $pipes);
        if (is_resource($sync)) {
            proc_close($sync);
        }
        if (@file_put_contents('/proc/sys/vm/drop_caches', "3\n") === false) {
            bench_fail('could not write /proc/sys/vm/drop_caches, which --drop-os-cache needs root for');
        }
    }

    /**
     * One table load through the service, timed.
     *
     * @param array<string, string> $params
     * @param array<string, string> $headers
     * @return array{payload: array<string, mixed>|null, status: string, message: string, sample: array<string, mixed>, state: MediaQueryState}
     */
    private function fetch(array $params, array $headers): array
    {
        $state = MediaQueryState::fromRequest(new Request('GET', '/media/table', $params, $headers));
        memory_reset_peak_usage();
        $ioBefore = self::procIo();
        $startedAt = hrtime(true);
        $result = $this->service->fetchRows($state);
        $ms = (hrtime(true) - $startedAt) / 1e6;
        $ioAfter = self::procIo();

        $sample = ['ms' => round($ms, 2), 'peak_mb' => round(memory_get_peak_usage() / 1048576, 1)];
        if ($ioBefore !== null && $ioAfter !== null) {
            $sample['rchar'] = $ioAfter['rchar'] - $ioBefore['rchar'];
            $sample['read_bytes'] = $ioAfter['read_bytes'] - $ioBefore['read_bytes'];
        }
        if ($result->isFailure()) {
            return [
                'payload' => null,
                'status'  => $result->isInvalidArgumentFailure() ? 'rejected' : 'error',
                'message' => $result->getMessage(),
                'sample'  => $sample,
                'state'   => $state,
            ];
        }
        $payload = $result->getValue();

        return ['payload' => is_array($payload) ? $payload : [], 'status' => 'ok', 'message' => '', 'sample' => $sample, 'state' => $state];
    }

    /**
     * One load through the repository alone, which is the query part of a table load without
     * the payload the service builds around it.
     *
     * A fresh state carries the resolved rules and order, because a fetch records its TEMP
     * tables on the state it was given and a column preset's sort is resolved with the rules.
     *
     * @param array<string, string> $params
     * @param array<string, string> $headers
     * @return array{status: string, message: string, sample: array<string, mixed>, total_rows: int, returned_rows: int}
     */
    private function fetchRepository(array $params, array $headers, MediaQueryState $resolved): array
    {
        $state = MediaQueryState::fromRequest(new Request('GET', '/media/table', $params, $headers));
        $state->filterRules = $resolved->filterRules;
        $state->sort = $resolved->sort;
        $state->dir = $resolved->dir;
        $state->activeLibraryIds = $resolved->activeLibraryIds;
        $state->workFolderId = $resolved->workFolderId;
        $state->hiddenLibraryIds = $resolved->hiddenLibraryIds;
        memory_reset_peak_usage();
        $ioBefore = self::procIo();
        $startedAt = hrtime(true);
        $result = $this->repository->fetchRows($state, $this->visibleColumnKeys);
        $ms = (hrtime(true) - $startedAt) / 1e6;
        $ioAfter = self::procIo();

        $sample = ['ms' => round($ms, 2), 'peak_mb' => round(memory_get_peak_usage() / 1048576, 1)];
        if ($ioBefore !== null && $ioAfter !== null) {
            $sample['rchar'] = $ioAfter['rchar'] - $ioBefore['rchar'];
            $sample['read_bytes'] = $ioAfter['read_bytes'] - $ioBefore['read_bytes'];
        }
        if ($result->isFailure()) {
            return ['status' => 'error', 'message' => $result->getMessage(), 'sample' => $sample, 'total_rows' => 0, 'returned_rows' => 0];
        }
        $value = $result->getValue();

        return [
            'status'        => 'ok',
            'message'       => '',
            'sample'        => $sample,
            'total_rows'    => (int) ($value['total_rows'] ?? 0),
            'returned_rows' => count((array) ($value['rows'] ?? [])),
        ];
    }

    /**
     * The query plans of the statements a load of this case runs, untimed.
     *
     * The rules come from the measured load's state, which the service resolved, and the
     * materializers run first so the plans see the TEMP tables the load saw.
     *
     * @param array<string, mixed> $case
     * @param array<string, string> $params
     * @return array{0: array<string, list<string>>, 1: string|null}
     */
    private function plans(array $case, array $params, ?MediaQueryState $measured): array
    {
        if ($measured === null) {
            return [[], null];
        }
        unset($params['known_total_rows']);
        $state = MediaQueryState::fromRequest(new Request('GET', '/media/table', $params, []));
        $state->filterRules = $measured->filterRules;
        $state->sort = $measured->sort;
        $state->dir = $measured->dir;
        $state->knownTotalRows = $measured->knownTotalRows;
        $columns = $this->visibleColumnKeys;

        try {
            $this->additionalFilesMaterializer->openRequest();
            $this->filterSetMaterializer->openRequest();
            $rollups = $this->rollupMaterializer->materializeForRequest($state, $columns);
            $this->filterSetMaterializer->materializeForRequest($state);
            try {
                // An Also show mode load runs its statements in the membership state.
                $contextState = $this->additionalFilesMaterializer->materializeForRequest($state);
                $queries = $contextState === null ? [] : [
                    'match_set' => $this->queryBuilder->buildFilterMatchSetQuery($state->filterMatchState()),
                ];
                $state = $contextState ?? $state;
                $knownFiles = $state->view === 'flat' && $state->knownTotalRows !== null
                    ? $state->knownTotalRows
                    : $this->countedFiles($state);
                if ($knownFiles !== null) {
                    $state->filterMembership = $state->filterMembership?->withShownRows($knownFiles);
                }
                $queries += $case['view'] === 'folder'
                    ? [
                        'group_count' => $this->folderQueryBuilder->buildGroupCountQuery($state, $columns),
                        'structure'   => $this->folderQueryBuilder->buildGroupStructureQuery($state, $columns, $knownFiles),
                        'slice'       => $this->queryBuilder->buildFolderSliceQuery($state, $columns)->forDirectory('', 0, (int) $state->perPage),
                    ]
                    : [
                        'count' => $this->queryBuilder->buildCountQuery($state, $columns),
                        'data'  => $this->queryBuilder->buildDataQuery($state, $columns),
                    ];
                $plans = [];
                foreach ($queries as $name => $query) {
                    $plans[$name] = $this->explain($query->sql, $query->bindings);
                }
                return [$plans, null];
            } finally {
                $state->materializedFilterSets = [];
                if ($rollups) {
                    $this->rollupMaterializer->cleanup();
                }
                $this->filterSetMaterializer->closeRequest();
                $this->additionalFilesMaterializer->closeRequest();
            }
        } catch (Throwable $e) {
            return [[], get_class($e) . ': ' . $e->getMessage()];
        }
    }

    /**
     * The file total the measured load's group count cached, which decides whether its
     * structure query walked the grouping index, or null when nothing is cached.
     */
    private function countedFiles(MediaQueryState $state): ?int
    {
        if (!$state->isPersistable()) {
            $memo = $this->container->get(TransientCountMemo::class);
            $cached = $memo->find($state->cacheKey(), $memo->readMarks(), false);
            return $cached['total_files'] ?? null;
        }
        $stamp = $this->folderCache->stamp($state->scopeLibraryIds());
        if ($stamp->isFailure()) {
            return null;
        }
        $cached = $this->folderCache->find($state->cacheKey(), $stamp->getValue());

        return $cached->isSuccess() ? ($cached->getValue()['total_files'] ?? null) : null;
    }

    /**
     * `EXPLAIN QUERY PLAN` detail lines, indented by depth.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return list<string>
     */
    private function explain(string $sql, array $bindings): array
    {
        $db = $this->mainDatabase->getDb();
        $stmt = @$db->prepare('EXPLAIN QUERY PLAN ' . $sql);
        if ($stmt === false) {
            return ['prepare failed: ' . $db->lastErrorMsg()];
        }
        foreach ($bindings as $placeholder => $binding) {
            $stmt->bindValue($placeholder, $binding[0], $binding[1]);
        }
        $rows = @$stmt->execute();
        if ($rows === false) {
            $stmt->close();
            return ['execute failed: ' . $db->lastErrorMsg()];
        }
        $depth = [];
        $lines = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $level = isset($depth[(int) $row['parent']]) ? $depth[(int) $row['parent']] + 1 : 0;
            $depth[(int) $row['id']] = $level;
            $lines[] = str_repeat('  ', $level) . (string) $row['detail'];
        }
        $rows->finalize();
        $stmt->close();

        return $lines;
    }

    /**
     * The library with the most live files and a directory from its first page, which the
     * path-scoped cases load.
     *
     * @param array<int|string, mixed> $libraries
     * @return array{0: int|null, 1: string|null}
     */
    private function largestLibrary(array $libraries): array
    {
        $best = null;
        $bestRows = -1;
        $bestPath = null;
        foreach ($libraries as $library) {
            if (!is_array($library) || !isset($library['id'])) {
                continue;
            }
            $fetch = $this->fetch(['library_ids' => (string) $library['id'], 'view' => 'flat'] + $this->baseParams, []);
            $total = (int) ($fetch['payload']['meta']['total_rows'] ?? 0);
            if ($total <= $bestRows) {
                continue;
            }
            $best = (int) $library['id'];
            $bestRows = $total;
            $firstPath = (string) ($fetch['payload']['rows'][0]['file_path'] ?? '');
            $bestPath = $firstPath !== '' ? dirname($firstPath) : null;
        }

        return [$best, $bestPath];
    }

    private static function firstLookupValue(mixed $pool): ?string
    {
        if (!is_array($pool)) {
            return null;
        }
        foreach ($pool as $key => $entry) {
            if (is_array($entry)) {
                $value = $entry['value'] ?? $entry['id'] ?? $entry['name'] ?? null;
                if (is_scalar($value) && (string) $value !== '') {
                    return (string) $value;
                }
                continue;
            }
            if (is_scalar($entry) && (string) $entry !== '') {
                return is_string($key) ? $key : (string) $entry;
            }
        }

        return null;
    }

    /** @return array{rchar: int, read_bytes: int}|null Null where `/proc/self/io` does not exist. */
    private static function procIo(): ?array
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return null;
        }
        $raw = @file_get_contents('/proc/self/io');
        if ($raw === false) {
            return null;
        }
        $out = ['rchar' => 0, 'read_bytes' => 0];
        foreach (explode("\n", $raw) as $line) {
            $parts = explode(': ', trim($line));
            if (count($parts) === 2 && array_key_exists($parts[0], $out)) {
                $out[$parts[0]] = (int) $parts[1];
            }
        }

        return $out;
    }
}

/** @param array<string, string|true> $options */
function bench_cmd_run(array $options): int
{
    $root = bench_root();
    bench_prune($root);
    $names = bench_snapshot_names();
    $snapshot = bench_opt($options, 'snapshot') ?? (end($names) ?: bench_fail('there is no snapshot yet. Create one with: php tools/table-bench.php snapshot'));
    $snapshotDir = bench_snapshots_dir() . '/' . $snapshot;
    $snapshotDb = $snapshotDir . '/databases/tabularr.db';
    if (!is_file($snapshotDb)) {
        bench_fail('snapshot ' . $snapshot . ' has no database at ' . $snapshotDb);
    }
    $lock = bench_lock_snapshot($snapshotDir);

    // Booting migrates the snapshot, and a migrated snapshot cannot go back, so the older
    // code every other branch runs could no longer open it.
    $schema = bench_schema_version($snapshotDb);
    if ($schema > SchemaMigrator::SCHEMA_VERSION) {
        bench_fail(sprintf(
            'snapshot %s is at schema %d, newer than the %d this code knows. Run a snapshot made for this code.',
            $snapshot,
            $schema,
            SchemaMigrator::SCHEMA_VERSION,
        ));
    }
    if ($schema < SchemaMigrator::SCHEMA_VERSION && bench_opt($options, 'migrate') === null) {
        bench_fail(sprintf(
            'snapshot %s is at schema %d and this code migrates it to %d, which cannot be undone. On the trunk pass --migrate. On a branch clone it first: php tools/table-bench.php snapshot --from=%s --name=<branch>',
            $snapshot,
            $schema,
            SchemaMigrator::SCHEMA_VERSION,
            $snapshot,
        ));
    }
    $profile = bench_opt($options, 'profile', 'quick') ?? 'quick';
    if (!isset(TableBenchCases::PROFILES[$profile])) {
        bench_fail('unknown profile ' . $profile . '. Use quick, standard or full.');
    }
    $kinds = bench_list_opt($options, 'kinds') ?: TableBenchCases::KINDS;
    $views = bench_list_opt($options, 'views') ?: TableBenchCases::PROFILES[$profile]['views'];
    foreach ($views as $view) {
        if (!isset(TableBenchCases::SWEEP_VIEWS[$view])) {
            bench_fail('unknown view ' . $view . '. Use flat or folder.');
        }
    }
    $repeats = max(1, (int) (bench_opt($options, 'repeats', '1') ?? '1'));
    $dropOsCache = bench_opt($options, 'drop-os-cache') !== null;
    if ($dropOsCache && PHP_OS_FAMILY !== 'Linux') {
        bench_fail('--drop-os-cache works on Linux only');
    }
    if (extension_loaded('xdebug') && !in_array((string) ini_get('xdebug.mode'), ['', 'off'], true)) {
        bench_fail('Xdebug is active, which slows PHP several times over. Run: php -dxdebug.mode=off -dopcache.enable_cli=1 tools/table-bench.php run ...');
    }
    if (trim((string) getenv('SCRIPTS_LIBRARY_CACHE_MB')) !== '') {
        bench_fail('SCRIPTS_LIBRARY_CACHE_MB is set, which overrides the page cache the app uses. Unset it.');
    }

    // The snapshot is the data root, so every connection, log and runtime file of the run
    // lands inside it and nothing reaches the database the dev servers use. The two
    // override variables would point the connection somewhere else, so they go.
    putenv(AppDataRoot::ENV_VAR . '=' . $snapshotDir);
    putenv('TABULARR_DB_PATH');
    putenv('SCRIPTS_DEV_DB_PATH');
    // Bootstrap parses the global argv as app options, and this tool's options are not theirs.
    $GLOBALS['argv'] = [$GLOBALS['argv'][0] ?? 'table-bench.php'];
    $bootstrap = new Bootstrap();
    $bootstrap->initialize();
    $container = $bootstrap->getContainer();
    // The app logs every table load at info, and the tool's progress lines are what a reader wants.
    $container->get(Logger::class)->setDirectOutputEnabled(false);

    $runner = new TableBenchRunner($container, $options, $repeats, $dropOsCache);
    if (realpath($runner->databasePath()) !== realpath($snapshotDb)) {
        bench_fail('the app opened ' . $runner->databasePath() . ' instead of the snapshot, so the run stopped before writing to it');
    }
    $manifest = bench_read_json($snapshotDir . '/snapshot.json');
    $baseParams = $runner->resolveBaseParams();
    $sort = $runner->sort();
    $payload = $runner->warmUp();

    $valuesPath = $snapshotDir . '/values.json';
    $values = bench_read_json($valuesPath);
    if ($values === [] || bench_opt($options, 'refresh-values') !== null) {
        bench_say('Sampling a value for every filter field. This happens once per snapshot.');
        $values = $runner->sampleValues($payload);
        bench_write_json($valuesPath, $values);
        bench_say(sprintf('Sampled values in %.1f s.', $values['seconds']));
    }

    $cases = $runner->buildCases($payload, $values, $profile, $kinds, $views);
    $cases = TableBenchCases::filterByPatterns($cases, bench_list_opt($options, 'only'));
    $limit = (int) (bench_opt($options, 'limit', '0') ?? '0');
    if ($limit > 0) {
        $cases = array_slice($cases, 0, $limit);
    }

    $label = bench_opt($options, 'label');
    $runId = date('Ymd-His') . ($label !== null ? '-' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $label) : '');
    $runDir = $root . '/runs/' . $snapshot;
    bench_ensure_dir($runDir);
    $runPath = $runDir . '/' . $runId . '.jsonl';
    $handle = fopen($runPath, 'xb') ?: bench_fail('could not create ' . $runPath);

    $config = $container->get(Config::class);
    $state = (array) ($payload['state'] ?? []);
    $meta = [
        'run_id'     => $runId,
        'method'     => TableBenchCases::METHOD_VERSION,
        'label'      => $label,
        'profile'    => $profile,
        'kinds'      => $kinds,
        'views'      => $views,
        'only'       => bench_list_opt($options, 'only'),
        'case_count' => count($cases),
        'started_at' => date(DATE_ATOM),
        'version'    => AppVersion::full(),
        'commit'     => AppVersion::commit(),
        'snapshot'   => $manifest + ['name' => $snapshot, 'user_version_at_run' => (int) $container->get(MainDatabase::class)->getDb()->querySingle('PRAGMA user_version')],
        'settings'   => [
            'per_page'            => (string) MediaTableMetadata::GRID_BLOCK_ROWS,
            'sort'                => $sort['sort'],
            'dir'                 => $sort['dir'],
            'sort_source'         => $sort['source'],
            'column_preset'       => (string) ($state['column_preset_id'] ?? ''),
            'visible_column_keys' => $runner->visibleColumnKeys(),
            'page_cache'          => $container->get(MainDatabase::class)->pageCacheLabel(),
            'check_file'          => $config->settingBool('ui.check_file'),
            'repeats'             => $repeats,
            'drop_os_cache'       => $dropOsCache,
            'os_family'           => PHP_OS_FAMILY,
            'host'                => (string) gethostname(),
            'php'                 => PHP_VERSION,
            'opcache'             => function_exists('opcache_get_status') && is_array(@opcache_get_status(false)),
            'sqlite'              => SQLite3::version()['versionString'],
        ],
    ];
    fwrite($handle, TableBenchRunFile::line('meta', $meta));
    bench_say(sprintf('Run %s: %d cases on snapshot %s, profile %s, %d hot repeats.', $runId, count($cases), $snapshot, $profile, $repeats));

    $startedAt = microtime(true);
    $count = count($cases);
    foreach ($cases as $index => $case) {
        $result = $runner->measure($case);
        fwrite($handle, TableBenchRunFile::line('case', $result));
        fflush($handle);
        bench_say(sprintf(
            '[%d/%d] %-70s %-8s cold %8s  hot %8s  query %8s  rows %s',
            $index + 1,
            $count,
            $case['key'],
            $result['status'],
            TableBenchJudge::coldMs($result) !== null ? number_format((float) TableBenchJudge::coldMs($result), 1) : '-',
            $result['hot'] !== [] ? number_format((float) TableBenchJudge::hotMs($result), 1) : '-',
            TableBenchJudge::queryMs($result) !== null ? number_format((float) TableBenchJudge::queryMs($result), 1) : '-',
            $result['total_rows'] ?? '-',
        ));
    }
    fwrite($handle, TableBenchRunFile::line('end', ['finished_at' => date(DATE_ATOM), 'duration_s' => round(microtime(true) - $startedAt, 1)]));
    fclose($handle);

    $baseline = bench_baseline_for($root, (array) $meta['snapshot']);
    if ($baseline !== null) {
        bench_confirm_regressions($runner, $cases, $baseline, $runPath, $options);
    }

    $run = bench_load_run($runPath);
    $mdPath = $runDir . '/' . $runId . '.md';
    file_put_contents($mdPath, TableBenchReport::render($run['meta'], $run['results'], $run['end'], bench_thresholds($options)));
    bench_say('Wrote ' . $runPath);
    bench_say('Wrote ' . $mdPath);

    if ($baseline === null) {
        bench_say('Snapshot ' . $snapshot . ' has no baseline yet. Review the report, then accept it with: php tools/table-bench.php accept ' . $runId);
        return TABLE_BENCH_EXIT_OK;
    }

    return bench_compare_files($baseline, $runPath, $options, false);
}

/**
 * Measures every case that regressed or stopped loading against the baseline once more,
 * and appends the result as a `confirm` line, which the run file folds into the case.
 *
 * A single slow sample is most often other work on the machine, so a regression is
 * reported only when a second measurement repeats it.
 *
 * @param list<array<string, mixed>> $cases
 * @param array<string, string|true> $options
 */
function bench_confirm_regressions(TableBenchRunner $runner, array $cases, string $baselinePath, string $runPath, array $options): void
{
    $old = bench_load_run($baselinePath);
    $new = bench_load_run($runPath);
    $comparison = TableBenchCompare::compare(
        $old['meta'],
        $old['results'],
        $new['meta'],
        $new['results'],
        (float) (bench_opt($options, 'tolerance', '1.5') ?? '1.5'),
        (float) (bench_opt($options, 'floor-ms', '50') ?? '50'),
    );
    if ($comparison['incomparable'] !== []) {
        return;
    }
    $keys = array_values(array_unique(array_merge(array_column($comparison['regressions'], 'key'), $comparison['broke'])));
    if ($keys === []) {
        return;
    }

    bench_say(count($keys) === 1
        ? 'Measuring the case that regressed once more to confirm it.'
        : sprintf('Measuring the %d cases that regressed once more to confirm them.', count($keys)));
    $byKey = TableBenchJudge::indexByKey($cases);
    $handle = fopen($runPath, 'ab') ?: bench_fail('could not append to ' . $runPath);
    foreach ($keys as $key) {
        if (!isset($byKey[$key])) {
            continue;
        }
        $confirmation = $runner->measure($byKey[$key]);
        fwrite($handle, TableBenchRunFile::line('confirm', [
            'key'    => $key,
            'status' => $confirmation['status'],
            'cold'   => $confirmation['cold'],
            'hot'    => $confirmation['hot'],
            'query'  => $confirmation['query'] ?? null,
        ]));
        fflush($handle);
    }
    fclose($handle);
}

if (!class_exists(SQLite3::class)) {
    bench_fail('ext-sqlite3 is not loaded. A bundled runtime needs PHPRC pointing at its php.ini.');
}

[$positional, $options] = bench_parse_args(array_slice($argv, 1));
$command = array_shift($positional) ?? '';

exit(match ($command) {
    'snapshot' => bench_cmd_snapshot($options),
    'run'      => bench_cmd_run($options),
    'report'   => bench_cmd_report($positional, $options),
    'compare'  => bench_cmd_compare($positional, $options),
    'accept'   => bench_cmd_accept($positional),
    'list'     => bench_cmd_list(),
    default    => bench_fail('usage: php tools/table-bench.php snapshot|run|report|compare|accept|list. docs/TABLE_BENCHMARK.md has the options.'),
});
