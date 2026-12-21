<?php

declare(strict_types=1);

namespace App\Backup\SettingsBundle;

use App\Backup\ConnectionServingSave;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryDefaultView;
use App\Config\Model\LibraryKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionFolderTimes;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTarget;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathPresence;
use App\Library\Libraries\LibraryEditLock;
use App\Library\Services\LibrariesAndConnectionsSave;

/**
 * The configuration half of a settings bundle: libraries, connections, the client mount
 * map, and the handful of `global_config` keys that are preferences rather than wiring.
 *
 * It exists because {@see SettingsBundleService} owns the bundle format and must not also
 * know where each setting is kept. The read path goes through the registries and the write
 * path through {@see \App\Library\Services\LibrariesAndConnectionsSave}, which saves the
 * libraries and the connections in the database, and {@see ConfigJsonStore}, which writes
 * config.json, so an imported configuration lands through the same checks, writes, and cache
 * bumps a Settings save uses.
 *
 * This group is off by default. Everything else in a bundle is inert data, while this group
 * changes which services the installation talks to and which directories it indexes, so it
 * is opt-in per export and per import.
 *
 * Four things never travel, at any setting.
 *
 *  - Secrets: `api_key` on every connection, and the whole `mercure_*` key set. A bundle
 *    is a file people mail to each other and paste into issue trackers.
 *  - Directories: `db_dir`, `log_dir`, `db_backup_dir`, `trash_dir`, `temp_dir`,
 *    `transcode_dir`, `main_log_filename` and `tools.*`. Carrying a
 *    Windows `db_dir` onto the Linux server has broken this deployment before, which is
 *    why the `settings` group filters config.json-owned keys at all.
 *  - Server identity: `server.*`, the port, worker count, threads and memory, describes
 *    the host rather than the user.
 *  - Security policy: `security_*`. An imported bundle must not turn off another
 *    installation's login requirement or its certificate validation.
 *
 * {@see PORTABLE_GLOBAL_KEYS} is an allowlist rather than a denylist, so a `global_config`
 * key added later stays out of bundles until someone puts it in.
 *
 * It is not `final`, for the reason {@see SettingsBundleService} is not. That class's tests
 * double this boundary to exercise the bundle format without standing up config.json, the
 * two registries and LibrariesAndConnectionsSave's many collaborators. The behavior here is
 * covered directly by {@see \Tests\Unit\Backup\SettingsBundle\ConfigBundleSectionTest}.
 *
 * @phpstan-type ConfigSummary array{libraries:int, connections:int, global:int, missing_paths:list<string>, keys_needed:list<string>}
 */
class ConfigBundleSection
{
    /**
     * The `global_config` keys a bundle carries, which are the app-level preferences that
     * mean the same thing on any machine. Every one is declared in {@see SettingsRegistry}
     * with `store => STORE_FILE`, and this is a subset of
     * {@see SettingsRegistry::fileBackedKeys()} and never a superset.
     *
     * @var list<string>
     */
    public const array PORTABLE_GLOBAL_KEYS = [
        'minimum_log_level',
        'task_log_level',
        'skip_hidden',
        'mediainfo_workers',
        'library_cache_size_mb',
        'scan.parallel_enrichment_processes',
        'tasks.max_parallel_workers',
        'tdarr_cache_ttl',
    ];

    public function __construct(
        private readonly Config                   $config,
        private readonly LibraryRegistry          $libraryRegistry,
        private readonly ConnectionRegistry       $connectionRegistry,
        private readonly SettingsStoreReader      $settingsStoreReader,
        private readonly LibrariesAndConnectionsSave $librariesAndConnectionsSave,
        private readonly ConfigJsonStore          $configJsonStore,
        private readonly ResultHandler            $resultHandler,
        private readonly LoggerInterface          $logger,
        private readonly LibraryPathPresence      $libraryPathPresence,
        private readonly ConnectionServingSave    $connectionServing,
        private readonly LibraryEditLock          $libraryEditLock,
    ) {}

    // Export

    /**
     * The config.json section of a bundle.
     *
     * `api_key` is absent rather than blanked. A key that is present and empty reads as a
     * connection with no key, and an import then cannot tell a redacted key from a source
     * that had none, which is the difference between keeping the target's working key and
     * wiping it. The record of a key a sign-in created, and of the device that sign-in made,
     * goes with the key, because it names that key and means nothing on another machine.
     *
     * @return Result<array<string, mixed>>
     */
    public function export(): Result
    {
        $connections = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            $row = $connection->toArray();
            unset($row['api_key'], $row['signed_in_key_sha256'], $row['signed_in_device']);
            $connections[] = $row;
        }

        // Libraries alone. A work folder's files are rows in this database, so on the install
        // that imports the bundle it would name a folder with nothing tracked in it.
        $libraries = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            $libraries[] = $library->toConfigArray();
        }

        $globalConfig = $this->settingsStoreReader->loadGlobalConfig();
        $global = [];
        foreach (self::PORTABLE_GLOBAL_KEYS as $key) {
            if (array_key_exists($key, $globalConfig)) {
                $global[$key] = $globalConfig[$key];
            }
        }

        $mountMap = $this->config->getMountMap();

        $section = [
            'global'        => $global,
            'path_mappings' => [
                'client_mounts'     => $mountMap->all(),
                'client_filesystem' => $mountMap->clientFilesystem()->value,
            ],
            'connections'   => $connections,
            'libraries'     => $libraries,
        ];

        /** @var Result<array<string, mixed>> $result */
        $result = Result::successWithArray(
            $section,
            'Exported ' . CountFormatter::withNoun(count($libraries), 'library', 'libraries')
            . ' and ' . CountFormatter::withNoun(count($connections), 'connection', 'connections') . ', API keys withheld.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    // Import

    /**
     * Apply the config.json section. Each part is independent: a bundle carrying only
     * libraries leaves connections and global keys alone.
     *
     * Two of the things this reports come back as lists in the summary rather than as
     * sentences in `$skipped`: the library paths this machine does not have, and the
     * connections that arrived without a key. Both are per-item and unbounded, because an
     * import that seeds an unmounted machine names every path it carries, so a sentence has
     * to truncate them, which is how twenty-one missing paths became five and an ellipsis.
     * The post-import report lists them in full, and `$skipped` keeps the notes that are
     * one sentence each.
     *
     * @param array<string, mixed> $section
     * @param list<string> $skipped Import notes, appended to.
     * @param ConfigSummary|null $summary Set to what landed, also when a later part fails.
     * @param-out ConfigSummary $summary
     * @return Result<ConfigSummary>
     */
    public function import(array $section, array &$skipped, ?array &$summary = null): Result
    {
        $summary = [
            'libraries'     => 0,
            'connections'   => 0,
            'global'        => 0,
            'missing_paths' => [],
            'keys_needed'   => [],
        ];

        // Order matters twice over, so it is fixed here rather than following the payload.
        // The mount map goes first, because library paths are normalized and
        // existence-checked against it and applying it afterwards checks them against the
        // old map. Connections go before libraries, because a library path may name a
        // connection id and normalizeLibraries() drops a reference to one that does not
        // exist yet.
        $global = is_array($section['global'] ?? null) ? $section['global'] : [];
        $pathMappings = is_array($section['path_mappings'] ?? null) ? $section['path_mappings'] : null;
        if ($global !== [] || $pathMappings !== null) {
            /** @var array<int|string, mixed> $global */
            /** @var array<string, mixed>|null $pathMappings */
            $written = $this->importGlobal($global, $pathMappings, $skipped);
            if ($written->isFailure()) {
                return $written;
            }
            $summary['global'] = $written->getValue();
        }

        if (is_array($section['connections'] ?? null) || is_array($section['libraries'] ?? null)) {
            // The settings pages bracket their saves the same way, so a connection the import
            // turns on or checks for a library starts that library unfilled. A failed library
            // save still closes the bracket, because the connections are saved by then.
            $servingBefore = $this->connectionServing->beforeSave();
            $served = $this->importConnectionsAndLibraries($section, $summary, $skipped);
            $this->connectionServing->afterSave($servingBefore);
            if ($served->isFailure()) {
                return $served;
            }
        }

        /** @var Result<ConfigSummary> $result */
        $result = Result::successWithArray(
            $summary,
            'Imported ' . CountFormatter::withNoun($summary['libraries'], 'library', 'libraries') . ', ' . CountFormatter::withNoun($summary['connections'], 'connection', 'connections') . ', ' . CountFormatter::withNoun($summary['global'], 'config value', 'config values') . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Imports the connections, then the libraries, and fills their counts and lists into
     * `$summary`.
     *
     * @param array<string, mixed> $section
     * @param ConfigSummary $summary
     * @param list<string> $skipped
     * @return Result<null>
     */
    private function importConnectionsAndLibraries(array $section, array &$summary, array &$skipped): Result
    {
        if (is_array($section['connections'] ?? null)) {
            /** @var array<int|string, mixed> $rows */
            $rows = $section['connections'];
            $keysNeeded = [];
            $imported = $this->importConnections($rows, $keysNeeded, $skipped);
            if ($imported->isFailure()) {
                return $imported;
            }
            $summary['connections'] = $imported->getValue();
            $summary['keys_needed'] = $keysNeeded;
        }

        if (is_array($section['libraries'] ?? null)) {
            /** @var array<int|string, mixed> $rows */
            $rows = $section['libraries'];
            $missingPaths = [];
            $imported = $this->importLibraries($rows, $missingPaths);
            if ($imported->isFailure()) {
                return $imported;
            }
            $summary['libraries'] = $imported->getValue();
            $summary['missing_paths'] = $missingPaths;
        }

        return Result::success();
    }

    /**
     * Upsert connections by id, preserving each existing connection's API key while the row
     * keeps its address, and its path mappings and scan requests where the bundle's row
     * carries none. A row that gives an existing connection another type is left out and
     * named in `$skipped`.
     *
     * A connection that keeps its address stays on or off as it is here, and one the bundle
     * moves lands disabled. One the bundle introduces has no key, so it lands disabled too, and
     * a service that needs no key takes the bundle's switch. An enabled Servarr with a blank key
     * is not a working connection, it is a health check that fails on every request until
     * someone notices.
     *
     * @param array<int|string, mixed> $rows
     * @param list<string> $keysNeeded Filled with the connections that arrived keyless.
     * @param list<string> $skipped
     * @return Result<int>
     */
    private function importConnections(array $rows, array &$keysNeeded, array &$skipped): Result
    {
        $existing = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            $existing[$connection->id] = $connection;
        }

        $payload = $existing === [] ? [] : array_map(
            static fn(Connection $connection): array => $connection->toArray(),
            $existing,
        );

        $imported = 0;
        $needKeys = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim(Cast::toString($row['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            // The connections page refuses a new type for a connection it already has.
            $type = strtolower(trim(Cast::toString($row['type'] ?? '')));
            if (isset($existing[$id]) && $type !== '' && $existing[$id]->type !== $type) {
                $skipped[] = 'Connection "' . $existing[$id]->name . '" was skipped. The file gives it another type, and a connection keeps its type.';
                continue;
            }

            // The bundle never carries a key. An id this installation knows keeps the key
            // it has, and a new one arrives keyless and therefore disabled. A fresh
            // installation's connections all carry the template's `replace-me` prompt, so
            // having a key has to mean having a usable one, or importing onto a brand-new
            // install enables every Servarr against a placeholder.
            // A key belongs to the address it was stored for, so a row that points the
            // connection somewhere else arrives keyless and switched off. docs/SECURITY.md "Stored
            // secrets are absent until an explicit reveal" holds the rule.
            $target = [
                // The type the row is stored under, which is the address of a type with a fixed one.
                'type'     => $type !== '' ? $type : ($existing[$id]->type ?? ''),
                'address'  => Cast::toString($row['address'] ?? ''),
                'port'     => Cast::toInt($row['port'] ?? 0),
                'ssl'      => (bool) ($row['ssl'] ?? false),
                'base_url' => Cast::toString($row['base_url'] ?? ''),
            ];
            $known = $existing[$id] ?? null;
            $moved = $known !== null && ConnectionTarget::of($known->toArray()) !== ConnectionTarget::of($target);
            $hadKey = $known !== null && $known->hasUsableApiKey();
            $hasKey = $hadKey && !$moved;
            $currentKey = $known !== null && $hasKey ? $known->apiKey : '';
            $works = $hasKey || !Connection::typeRequiresApiKey(Cast::toString($row['type'] ?? ''));
            $enabled = match (true) {
                $known === null => $works && (bool) ($row['enabled'] ?? false),
                $moved          => false,
                default         => $known->enabled,
            };
            $label = trim(Cast::toString($row['name'] ?? '')) !== '' ? Cast::toString($row['name']) : $id;
            if ((!$works && !$enabled) || ($moved && $hadKey)) {
                $needKeys[] = $label;
            } elseif ($moved && $known->enabled) {
                $skipped[] = 'Connection "' . $label . '" arrived switched off, because the file gives it another address.';
            }

            // The whole row is rewritten, so a field it leaves out is lost.
            $kept = isset($existing[$id]) ? $existing[$id]->toArray() : [];
            $scanRequests = $row['scan_requests'] ?? $kept['scan_requests'] ?? null;
            $detailsKept = $row['details_kept'] ?? $kept['details_kept'] ?? null;
            $follows = $row['follows'] ?? $kept['follows'] ?? null;
            $folderTimes = $row[ConnectionFolderTimes::FIELD] ?? $kept[ConnectionFolderTimes::FIELD] ?? null;
            $mappings = is_array($row['path_mappings'] ?? null) ? $row['path_mappings'] : [];
            $payload[$id] = [
                'id'       => $id,
                'name'     => Cast::toString($row['name'] ?? $id),
                'type'     => Cast::toString($row['type'] ?? ''),
                'enabled'  => $enabled,
                'address'  => Cast::toString($row['address'] ?? ''),
                'port'     => Cast::toInt($row['port'] ?? 0),
                'ssl'      => (bool) ($row['ssl'] ?? false),
                'base_url' => Cast::toString($row['base_url'] ?? ''),
                'api_key'  => $currentKey,
                'web_url'  => Cast::toString($row['web_url'] ?? ''),
                'path_mappings' => $mappings !== [] ? $mappings : ($kept['path_mappings'] ?? []),
                ...($scanRequests === null ? [] : ['scan_requests' => Cast::toString($scanRequests)]),
                ...($detailsKept === null ? [] : ['details_kept' => Cast::toString($detailsKept)]),
                ...(is_array($follows) ? ['follows' => Connection::followsFrom($follows, $type)] : []),
                ...($folderTimes === false ? [ConnectionFolderTimes::FIELD => false] : []),
                'allowed_changes' => ConnectionChange::keptBy($known, ['type' => $row['type'] ?? ''] + $target),
                // The connection keeps its key, so it keeps the record of who created that key.
                ...($currentKey !== '' && $known !== null ? ['signed_in_key_sha256' => $known->signedInKeySha256, 'signed_in_device' => $known->signedInDevice] : []),
            ];
            $imported++;
        }

        if ($imported === 0) {
            return Result::successWithInt(0, 'No connections in the bundle.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $saved = $this->librariesAndConnectionsSave->saveConnections($payload)->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return Result::invalidArgumentFailure(
                'Connections could not be saved: ' . ReaderMessage::of($saved),
                LogLevel::Warning,
            )->withCause($saved)->withCategory(LogCategory::forClass(self::class));
        }

        $keysNeeded = $needKeys;

        return Result::successWithInt($imported, 'Imported ' . CountFormatter::withNoun($imported, 'connection', 'connections') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Upsert libraries by id, merged over the ones already configured. A library whose id is
     * not here goes onto the library of the same name, when there is one.
     *
     * It is saved with `requirePathsExist: false`, unlike the Settings UI, because a
     * bundle exists to seed a machine that is not set up yet and refusing the whole group
     * because a media mount is not attached makes the feature useless for its main case. A
     * path that does not resolve is reported instead, in full, because the alternative is
     * the user meeting them one at a time as `[Config] Library path does not exist` in the
     * log.
     *
     * The check only asks whether each folder exists. It writes no test file, for the reason
     * {@see LibraryPathPresence} gives.
     *
     * It holds the edit lock of the libraries from their read to their save, as an edit on the
     * Settings → Libraries page does, so a library another page adds or changes in the same moment
     * is not saved over.
     *
     * @param array<int|string, mixed> $rows
     * @param list<string> $missingPaths Filled with the paths this machine does not have.
     * @return Result<int>
     */
    private function importLibraries(array $rows, array &$missingPaths): Result
    {
        return $this->libraryEditLock->hold(function () use ($rows, &$missingPaths): Result {
            return $this->importLibrariesUnderLock($rows, $missingPaths);
        });
    }

    /**
     * {@see importLibraries()} once it holds the edit lock.
     *
     * @param array<int|string, mixed> $rows
     * @param list<string> $missingPaths
     * @return Result<int>
     */
    private function importLibrariesUnderLock(array $rows, array &$missingPaths): Result
    {
        $payload = [];
        $idsByName = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            $payload[$library->id] = $library->toConfigArray();
            if ($library->kind === LibraryKind::Library) {
                $idsByName[mb_strtolower(trim($library->name))] ??= $library->id;
            }
        }

        $imported = 0;
        $missing = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim(Cast::toString($row['id'] ?? ''));
            $name = trim(Cast::toString($row['name'] ?? ''));
            if ($id === '' && $name === '') {
                continue;
            }
            // A work folder is not a setting. Its files are rows in the database it came
            // from, and this install keeps its own work folders, because saveLibraries()
            // carries over every one the payload does not name.
            if (strtolower(trim(Cast::toString($row['kind'] ?? ''))) === LibraryKind::WorkFolder->value) {
                continue;
            }

            $paths = [];
            foreach (is_array($row['paths'] ?? null) ? $row['paths'] : [] as $path) {
                if (!is_array($path)) {
                    continue;
                }
                $pathValue = trim(Cast::toString($path['path'] ?? ''));
                // A path that names no folder goes on, and the save refuses it. Left out, it would
                // read as removed from a library this install has.
                if (!PathNormalizer::namesNoFolder($pathValue) && !$this->libraryPathPresence->exists($pathValue)) {
                    $missing[$pathValue] = true;
                }
                $paths[] = $path;
            }

            // An id this install does not have, on a library whose name it does have, is that
            // library under the id of the machine the file came from. Saved as a second library
            // of one name, it would take over the first one's row in the database, because the
            // sync finds a row by its name when no row has the id.
            $here = $idsByName[mb_strtolower($name !== '' ? $name : $id)] ?? null;
            if ($here !== null && !isset($payload[$id])) {
                $id = $here;
            }

            $payload[$id !== '' ? $id : $name] = [
                'id'          => $id,
                'name'        => $name !== '' ? $name : $id,
                'description' => Cast::toString($row['description'] ?? ''),
                'kind'        => Cast::toString($row['kind'] ?? ''),
                'default_view' => LibraryDefaultView::fromConfig($row['default_view'] ?? null)->value,
                'paths'       => $paths,
            ];
            $imported++;
        }

        if ($imported === 0) {
            return Result::successWithInt(0, 'No libraries in the bundle.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $saved = $this->librariesAndConnectionsSave
            ->saveLibraries(array_values($payload), requirePathsExist: false)
            ->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return Result::invalidArgumentFailure(
                'Libraries could not be saved: ' . ReaderMessage::of($saved),
                LogLevel::Warning,
            )->withCause($saved)->withCategory(LogCategory::forClass(self::class));
        }

        $missingPaths = array_keys($missing);

        return Result::successWithInt($imported, 'Imported ' . $imported . ' library/libraries.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Write the allowlisted `global_config` keys and the client mount map in one
     * config.json mutation.
     *
     * A key outside {@see PORTABLE_GLOBAL_KEYS} is rejected the same way the `settings`
     * group rejects a config.json-owned row: a hand-edited bundle must not be able to
     * plant a `db_dir` by putting it in this section instead.
     *
     * @param array<int|string, mixed> $global
     * @param array<string, mixed>|null $pathMappings
     * @param list<string> $skipped
     * @return Result<int>
     */
    private function importGlobal(array $global, ?array $pathMappings, array &$skipped): Result
    {
        $accepted = [];
        $rejected = 0;
        foreach ($global as $key => $value) {
            $key = trim(Cast::toString($key));
            if (!in_array($key, self::PORTABLE_GLOBAL_KEYS, true)) {
                $this->logger->notice(
                    'Import rejected non-portable config key=' . $key
                    . '; only ' . count(self::PORTABLE_GLOBAL_KEYS) . ' global_config keys travel in a bundle.',
                    LogCategory::forClass(self::class),
                );
                $rejected++;
                continue;
            }
            $accepted[$key] = self::coerceForConfig($key, $value);
        }

        $mounts = null;
        $clientFilesystem = null;
        if ($pathMappings !== null) {
            if (is_array($pathMappings['client_mounts'] ?? null)) {
                $mounts = [];
                foreach ($pathMappings['client_mounts'] as $root => $target) {
                    $root = trim(Cast::toString($root));
                    $target = trim(Cast::toString($target));
                    if ($root !== '' && $target !== '') {
                        $mounts[$root] = $target;
                    }
                }
            }
            $filesystem = trim(Cast::toString($pathMappings['client_filesystem'] ?? ''));
            if ($filesystem !== '') {
                $clientFilesystem = $filesystem;
            }
        }

        $written = count($accepted) + ($mounts === null ? 0 : 1) + ($clientFilesystem === null ? 0 : 1);
        if ($written === 0) {
            if ($rejected > 0) {
                $skipped[] = CountFormatter::withNoun($rejected, 'Tabularr preference keeps', 'Tabularr preferences keep') . " this installation's value, because each installation sets its own.";
            }
            return Result::successWithInt(0, 'Nothing portable in the config section.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $mutated = $this->configJsonStore->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document) use ($accepted, $mounts, $clientFilesystem): array {
                $globalConfig = (array) ($document['global_config'] ?? []);
                foreach ($accepted as $key => $value) {
                    $globalConfig[$key] = $value;
                }
                $document['global_config'] = $globalConfig;

                if ($mounts !== null || $clientFilesystem !== null) {
                    $section = (array) ($document['path_mappings'] ?? []);
                    if ($mounts !== null) {
                        $section['client_mounts'] = $mounts;
                    }
                    if ($clientFilesystem !== null) {
                        $section['client_filesystem'] = $clientFilesystem;
                    }
                    $document['path_mappings'] = $section;
                }

                return $document;
            },
        )->log($this->resultHandler, __METHOD__);
        if ($mutated->isFailure()) {
            return Result::fileSystemFailure('config.json could not be written: ' . ReaderMessage::of($mutated))->withCause($mutated)->withCategory(LogCategory::forClass(self::class));
        }

        if ($rejected > 0) {
            $skipped[] = CountFormatter::withNoun($rejected, 'Tabularr preference keeps', 'Tabularr preferences keep') . " this installation's value, because each installation sets its own.";
        }

        return Result::successWithInt($written, 'Wrote ' . CountFormatter::withNoun($written, 'config value', 'config values') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Coerce a bundle value to the JSON type the key is declared with, so a `"1"` from a
     * hand-edited file lands as a real boolean rather than as a truthy string.
     * {@see MachineBundleSection} reads its values through it too.
     */
    public static function coerceForConfig(string $key, mixed $value): bool|int|string
    {
        // "Automatic" survives the trip verbatim, which is why a machine-derived setting
        // is stored as a sentinel rather than as the number it resolved to. A bundle
        // carrying `mediainfo_workers: 8` from a 32-core server pins 8 workers onto the
        // 2-core NAS it is imported into, and one carrying "auto" re-derives there. Falling
        // through to the int arm below runs it through Cast::toInt('auto'), which is 0, and
        // then clamps it to the key's minimum, turning "size this for the machine" into one
        // worker with no error anywhere.
        if (SettingsRegistry::isAutoValue($key, Cast::toString($value))) {
            return SettingsRegistry::AUTO;
        }

        return match (SettingsRegistry::typeFor($key)) {
            'bool'  => is_bool($value) ? $value : in_array(strtolower(trim(Cast::toString($value))), ['1', 'true', 'on', 'yes'], true),
            'int'   => self::clampToBounds($key, Cast::toInt($value)),
            default => Cast::toString($value),
        };
    }

    private static function clampToBounds(string $key, int $value): int
    {
        ['min' => $min, 'max' => $max] = SettingsRegistry::intBounds($key);
        if ($min !== null && $value < $min) {
            return $min;
        }
        if ($max !== null && $value > $max) {
            return $max;
        }

        return $value;
    }
}
