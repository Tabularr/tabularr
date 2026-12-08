<?php

declare(strict_types=1);

use App\Config\AppDataRoot;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Http\StandInServices;
use App\Core\Platform\HostPlatform;
use App\Core\Database\MainDatabase;
use App\Core\Process\ProcessSwitch;
use App\Core\Utils\Json;

/**
 * The rules behind `tools/preview-server.php`, kept free of side effects so that
 * `Tests\Unit\Tools\PreviewServerTest` can load it.
 *
 * A preview sends no request to a connection, runs no job, and publishes to no hub but its
 * own, unless an option before `--` asks for the first two.
 *
 * A worktree serves the main checkout's data root. Its own would be created empty on first
 * boot, and every page would then render with empty lists. The main checkout is the folder
 * that holds the shared git directory, so the same `launch.json` works in every checkout on
 * every machine. A `TABULARR_DATA_DIR` already in the environment wins.
 */
final class PreviewServer
{
    /**
     * The branches whose schema steps a worktree's preview on the main checkout's data root may
     * apply to the shared database copy, of which the first that exists counts.
     */
    public const array TRUNKS = ['develop', 'master'];

    /**
     * What `TABULARR_SHARED_COPY_STEPS` holds for a preview that may update no database, which
     * no fingerprint of steps equals.
     */
    public const string NO_STEPS = 'none';

    /** The placeholder in a command argument that stands for the main checkout. */
    public const string MAIN_PLACEHOLDER = '{main}';

    /** Lets this server send requests to the connections its data root names. */
    public const string WITH_SERVICES = '--with-services';

    /** Lets this server run jobs. It implies {@see WITH_SERVICES}, because a job sends its own requests. */
    public const string WITH_JOBS = '--with-jobs';

    /** An address this server may send requests to, as `127.0.0.1:8372`, and then to no other. */
    public const string STAND_IN = '--stand-in=';

    /**
     * Names the data root. A relative folder is read from this checkout, `{temp}` stands for the
     * system temp directory, and `{tree}` for the name of this checkout's folder, so a scratch
     * root such as `{temp}/tabularr-preview-data/{tree}` stays out of the checkout and apart
     * from every other worktree's.
     */
    public const string DATA_ROOT = '--data-root=';

    /**
     * What the options before `--` ask for, or the sentence that refuses one.
     *
     * @param list<string> $options
     * @param string|null $systemTemp the folder `{temp}` stands for, `sys_get_temp_dir()` unless given
     * @return array{services: bool, jobs: bool, dataRoot: string, standIns: list<string>}|string
     */
    public static function options(array $options, string $appRoot, ?string $systemTemp = null): array|string
    {
        $asked = ['services' => false, 'jobs' => false, 'dataRoot' => '', 'standIns' => []];
        foreach ($options as $option) {
            $folder = str_starts_with($option, self::DATA_ROOT) ? substr($option, strlen(self::DATA_ROOT)) : '';
            $standIn = str_starts_with($option, self::STAND_IN) ? substr($option, strlen(self::STAND_IN)) : '';
            if ($option === self::WITH_SERVICES) {
                $asked['services'] = true;
            } elseif (preg_match('/^[\d.]+:\d{1,5}$/', $standIn) === 1) {
                $asked['standIns'][] = $standIn;
            } elseif ($option === self::WITH_JOBS) {
                $asked['services'] = $asked['jobs'] = true;
            } elseif ($folder !== '') {
                $folder = str_replace(
                    ['{temp}', '{tree}', '\\'],
                    [rtrim(str_replace('\\', '/', $systemTemp ?? sys_get_temp_dir()), '/'), basename(rtrim(str_replace('\\', '/', $appRoot), '/')), '/'],
                    $folder,
                );
                $isAbsolute = str_starts_with($folder, '/') || preg_match('/^[A-Za-z]:/', $folder) === 1;
                $asked['dataRoot'] = $isAbsolute ? $folder : $appRoot . '/' . $folder;
            } else {
                return sprintf('%s is not an option. The options are %s, %s, %s<address:port>, and %s<folder>.', $option, self::WITH_SERVICES, self::WITH_JOBS, self::STAND_IN, self::DATA_ROOT);
            }
        }

        return $asked;
    }

    /**
     * The environment that holds a preview to what was asked for.
     *
     * Publishing is off whatever was asked for. `php -S` has no hub, so the hub its data root
     * names is another install's. `tools/dev-server.php` switches it on for the hub it starts.
     * A stand-in holds requests to itself whatever else was asked for.
     *
     * @param array{services: bool, jobs: bool, dataRoot: string, standIns: list<string>} $asked
     * @return array<string, string>
     */
    public static function environment(array $asked): array
    {
        $environment = ['MERCURE_PUBLISH_ENABLED' => '0', 'MERCURE_SUBSCRIBE_URL' => '/.well-known/mercure'];
        if (!$asked['services'] || $asked['standIns'] !== []) {
            $environment[ProcessSwitch::OutboundRequests->value] = '1';
            $environment[StandInServices::ENV_VAR] = implode(',', $asked['standIns']);
        }
        if (!$asked['jobs']) {
            $environment[ProcessSwitch::Jobs->value] = '1';
            $environment[ProcessSwitch::BackgroundRunner->value] = '1';
        }

        return $environment;
    }

    /**
     * The config.json a private data root starts with, which names the preview's own port.
     *
     * The default port is an installed app's. The runner's idle memory release connects to the
     * port a worker mode server has, so a private root without this reaches that install. It is
     * read only, as a new install's template is, so the preview starts where a stranger does and
     * no config migration takes it for an upgrade. It holds throwaway data, so `development_mode`
     * and `skip_update_backup` are on and an update on it makes no backup first.
     *
     * @param list<string> $command
     * @return array{schema_version: int, global_config: array<string, int|bool|string>}|null null when the command names no port
     */
    public static function privateConfig(array $command): ?array
    {
        foreach ($command as $index => $argument) {
            $address = $argument === '-S' ? ($command[$index + 1] ?? '') : (str_starts_with($argument, '--port=') ? $argument : '');
            if (preg_match('/[:=](\d{1,5})$/', $address, $match) === 1) {
                return ['schema_version' => ConfigJsonStore::SCHEMA_VERSION, 'global_config' => [
                    'server.port' => (int) $match[1],
                    'server.worker_mode' => false,
                    'library_read_only' => true,
                    // The root holds throwaway data, so an update on it makes no backup first.
                    'development_mode' => true,
                    'skip_update_backup' => true,
                ]];
            }
        }

        return null;
    }

    /**
     * What the preview does and does not do, for the first lines of its output.
     *
     * @param array{services: bool, jobs: bool, dataRoot: string, standIns: list<string>} $asked
     */
    public static function summary(array $asked): string
    {
        $requests = match (true) {
            $asked['standIns'] !== [] => 'Requests reach ' . implode(', ', $asked['standIns']) . ' and nothing else.',
            $asked['services'] => 'Requests reach every connection of this data root.',
            default => 'No request reaches a connection. ' . self::WITH_SERVICES . ' before the -- allows them.',
        };

        return $requests . ($asked['jobs']
            ? ' Jobs run and the background runner starts.'
            : ' No job runs. ' . self::WITH_JOBS . ' before the -- allows jobs, and requests with them.');
    }

    /**
     * The main checkout for the shared git directory `git rev-parse --git-common-dir`
     * printed, or null when that directory is not a `.git` folder inside a checkout.
     */
    public static function mainCheckout(string $commonDir): ?string
    {
        $commonDir = rtrim(str_replace('\\', '/', trim($commonDir)), '/');
        if ($commonDir === '' || basename($commonDir) !== '.git') {
            return null;
        }

        return dirname($commonDir);
    }

    /**
     * The folder a development tool keeps one tree's scratch in, `tabularr-<tool>/<tree>-<hash>`
     * under the system temp directory.
     *
     * The tree's folder name says whose it is, and a hash of its whole path keeps two trees with
     * one folder name apart, so nothing a tool renders or caches for a run lands in the checkout.
     */
    public static function treeTempFolder(string $systemTemp, string $tool, string $tree): string
    {
        $tree = strtolower(rtrim(str_replace('\\', '/', $tree), '/'));

        return rtrim(str_replace('\\', '/', $systemTemp), '/') . '/tabularr-' . $tool . '/' . basename($tree) . '-' . substr(md5($tree), 0, 8);
    }

    /** The data root a preview server opens: `TABULARR_DATA_DIR` when set, else the main checkout's default. */
    public static function dataRoot(string $env, string $mainCheckout, HostPlatform $platform, string $home): string
    {
        $env = trim($env);
        if ($env !== '') {
            return $env;
        }

        return AppDataRoot::defaultRootFor($platform, $mainCheckout, $home);
    }

    /**
     * Whether the data root must already hold a config.json before the server starts.
     *
     * Only a worktree on the default root must find one, because its first boot would build an
     * empty root. A `TABULARR_DATA_DIR` given on purpose may name a root to create, as a fresh install
     * test does, and the main checkout's own first start creates its root.
     */
    public static function needsExistingRoot(string $env, string $appRoot, string $mainCheckout, bool $caseInsensitive): bool
    {
        if (trim($env) !== '') {
            return false;
        }

        return !self::samePath($appRoot, $mainCheckout, $caseInsensitive);
    }

    /**
     * The checkout whose code the command serves: the main checkout when an argument names
     * {@see MAIN_PLACEHOLDER}, as `tabularr-master` does, and this checkout otherwise.
     *
     * @param list<string> $command
     */
    public static function codeRoot(array $command, string $appRoot, string $mainCheckout): string
    {
        foreach ($command as $argument) {
            if (str_contains($argument, self::MAIN_PLACEHOLDER)) {
                return $mainCheckout;
            }
        }

        return $appRoot;
    }

    /**
     * Whether the preview serves a worktree's code on the main checkout's own data root, whose
     * database copy only the schema steps the trunk has may update.
     */
    public static function borrowsMainRoot(string $dataRoot, string $codeRoot, string $mainCheckout, HostPlatform $platform, string $home, bool $caseInsensitive): bool
    {
        return !self::samePath($codeRoot, $mainCheckout, $caseInsensitive)
            && self::samePath($dataRoot, AppDataRoot::defaultRootFor($platform, $mainCheckout, $home), $caseInsensitive);
    }

    /**
     * The main database file a data root opens: `TABULARR_DB_PATH` when set, else `tabularr.db` in
     * the `db_dir` its config.json names, else in `<data root>/databases`, as `Config::getDbDir()`
     * resolves it once the app runs.
     */
    public static function databasePath(string $dataRoot, string $configJson, string $envPath): string
    {
        if (trim($envPath) !== '') {
            return trim($envPath);
        }
        $document = Json::decodeValue(Json::withoutBom($configJson), $jsonError);
        $global = is_array($document) && is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
        $directory = is_string($global['db_dir'] ?? null) ? trim($global['db_dir']) : '';

        return rtrim($directory !== '' ? $directory : rtrim($dataRoot, '/\\') . '/databases', '/\\') . '/' . MainDatabase::DEFAULT_FILE_NAME;
    }

    /**
     * Each file's blob, by its path, from the lines `git ls-tree -r <branch> -- <folder>` prints.
     *
     * @return array<string, string>
     */
    public static function treeBlobs(string $lsTree): array
    {
        $blobs = [];
        foreach (preg_split('/\R/', $lsTree) ?: [] as $line) {
            if (preg_match('/^\d+ blob ([0-9a-f]+)\t(.+)$/', $line, $match) === 1) {
                $blobs[$match[2]] = $match[1];
            }
        }

        return $blobs;
    }

    /**
     * `$file` relative to `$root`, with forward slashes as git writes it, or null when the file
     * lies outside the root.
     */
    public static function relativeTo(string $root, string $file, bool $caseInsensitive): ?string
    {
        $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $file = str_replace('\\', '/', $file);
        $inside = $caseInsensitive ? stripos($file, $root) === 0 : str_starts_with($file, $root);

        return $inside ? substr($file, strlen($root)) : null;
    }

    /**
     * The schema steps whose file the trunk does not hold, or holds with other contents, by
     * class name. Two branches can each hold a different step with one version number, so the
     * file's contents decide, and not the number.
     *
     * @param array<string, string|null> $stepFiles each step's file relative to the checkout, by class name
     * @param array<string, string> $trunkBlobs each file's blob on the trunk, by path
     * @param array<string, string> $treeBlobs each step file's blob in this checkout, by path
     * @return list<string>
     */
    public static function stepsTrunkLacks(array $stepFiles, array $trunkBlobs, array $treeBlobs): array
    {
        $lacking = [];
        foreach ($stepFiles as $class => $path) {
            $blob = $path === null ? null : ($treeBlobs[$path] ?? null);
            if ($blob === null || ($trunkBlobs[$path] ?? null) !== $blob) {
                $lacking[] = $class;
            }
        }

        return $lacking;
    }

    /**
     * The refusal for a worktree's preview on the main checkout's data root whose
     * `TABULARR_DB_PATH` names another database at another schema. Updating that database there
     * writes its backup into the main checkout's data root and runs backup retention there from
     * the rows the database holds, which a copy of the shared database shares with it.
     */
    public static function otherDatabaseRefusal(string $databasePath, string $dataRoot): string
    {
        return sprintf(
            "TABULARR_DB_PATH names %s, which is not the database copy of the main checkout's data root, %s, and its schema "
            . "is not this worktree's. Updating it there would write its backup into that data root and remove backups there "
            . 'by the rows it holds, so the preview does not start. Start it on a private data root instead, with '
            . '--data-root=<folder> before the -- of its launch configuration, as docs/RUNNING_LOCALLY.md "A worktree preview '
            . 'on the shared copy" describes.',
            $databasePath,
            $dataRoot,
        );
    }

    /** Whether two paths name one folder or file, ignoring the separators and, where asked, the case. */
    public static function samePath(string $first, string $second, bool $caseInsensitive): bool
    {
        $normalize = static function (string $path) use ($caseInsensitive): string {
            $path = rtrim(str_replace('\\', '/', trim($path)), '/');
            return $caseInsensitive ? strtolower($path) : $path;
        };

        return $normalize($first) === $normalize($second);
    }

    /**
     * The command with `-d ffi.enable=1` after its PHP, when it starts PHP, and otherwise as it is.
     *
     * PHP's default `ffi.enable=preload` keeps FFI off under `php -S`, so on Windows every
     * request of such a preview asked PowerShell for the machine's memory, which took 0.8 seconds
     * on an idle Windows guest and 5 to 16 seconds on a loaded one, and asked `tasklist` whether
     * a process runs. With FFI on, both answers come from kernel32, as they do under FrankenPHP.
     * The switch comes first, so a `-d ffi.enable` that a launch entry gives itself still wins.
     *
     * @param list<string> $command
     * @return list<string>
     */
    public static function withFfi(array $command): array
    {
        $program = strtolower(basename(str_replace('\\', '/', $command[0] ?? '')));
        if (!in_array($program, ['php', 'php.exe'], true)) {
            return $command;
        }

        return [$command[0], '-d', 'ffi.enable=1', ...array_slice($command, 1)];
    }

    /**
     * The command with every `{main}` replaced by the main checkout.
     *
     * @param list<string> $command
     * @return list<string>
     */
    public static function expand(array $command, string $mainCheckout): array
    {
        return array_map(
            static fn(string $arg): string => str_replace(self::MAIN_PLACEHOLDER, $mainCheckout, $arg),
            $command,
        );
    }
}
