<?php

declare(strict_types=1);

namespace App\Backup;

use App\Backup\SettingsBundle\ConfigBundleSection;
use App\Config\Config;
use App\Config\ConfigSchema;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Migration\LibraryMediaServersMigration;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\SettingsRegistry;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Access\LibraryPathPresence;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Services\LibraryWriteOrigin;

/**
 * Puts the user's half of a backup's config.json back: libraries, connections with their
 * API keys, the client mount map, and the few preferences that are not wiring.
 *
 * Restoring the database alone is not restoring the installation. `media_files`,
 * `app_settings`, the identity chain and every preset live in `tabularr.db` and come
 * back with the swap, while libraries and connections live in config.json, so a
 * database-only restore hands the user their old library contents indexed against their
 * current library definitions. A restore of a six-day-old backup left the user with the
 * right rows, the wrong libraries and no way back to the old ones short of retyping them.
 *
 * Sonarr, Radarr and Plex all define a restore as the installation as it was, and so does
 * this. Every backup carries the whole config.json. See
 * {@see \App\Backup\SystemBackup::$configJson}.
 *
 * Machine wiring is not restored: `db_dir`, `log_dir`, `db_backup_dir`, `trash_dir`,
 * `temp_dir`, `transcode_dir`, `main_log_filename`, `tools.*`, `server.*`, `mercure_*` and
 * `security_*`. Those describe the host rather than the user's state. On the machine that
 * took the backup they are already correct, so restoring them is a no-op. On any other
 * machine they are harmful, because carrying a Windows `db_dir` onto the Linux server has
 * broken this deployment before and a restore is the worst moment to repoint a host at
 * another box's directories. {@see ConfigBundleSection::PORTABLE_GLOBAL_KEYS} is the
 * allowlist, referenced rather than copied, because a hand-copied second list drifts.
 *
 * This is not ConfigBundleSection. A bundle is a file people mail to each other, so it
 * strips every `api_key` and lands unknown connections disabled. A backup is the opposite,
 * a private local artifact that must come back whole, so the keys travel with it. Sonarr
 * and Radarr do the same, putting `config.xml` and its key inside every backup zip, and so
 * does Plex, with its database plus `Preferences.xml` and its token. The two classes share
 * the allowlist and the write path, and disagree about secrets.
 *
 * A restore replaces rather than merges. A library added after the backup was taken is gone
 * after a restore, and a connection deleted since is back. That is the contract, the state
 * it was in, and it is the one reading that keeps config.json coherent with the database it
 * was captured beside. The restored `media_files` rows were written against this library
 * set, so the two apply together.
 *
 * @phpstan-type RestoreSummary array{libraries:int, connections:int, global:int, keys:int}
 */
class ConfigRestoreSection
{
    public function __construct(
        private readonly Config                   $config,
        private readonly LibraryConfigSyncService $libraryConfigSyncService,
        private readonly ConfigJsonStore          $configJsonStore,
        private readonly ResultHandler            $resultHandler,
        private readonly LoggerInterface          $logger,
        private readonly LibraryMediaServersMigration $libraryMediaServersMigration,
        private readonly LibraryPathPresence      $libraryPathPresence,
        private readonly ConfigNormalizer         $configNormalizer,
    ) {}

    /**
     * Apply a backup's config.json snapshot, and report what landed.
     *
     * A newer config schema is refused before any setting is written. Other settings
     * failures are partial restore results because the database has already been swapped.
     * `$notes` carries both outcomes to the user.
     *
     * The swap brought back the backup's `libraries` and `connections` tables, and config.json
     * keeps whatever part of the snapshot was not applied: all of it for a backup with no
     * settings, one that does not parse, and one from a newer version. So the tables are synced
     * to it here rather than at the app's next start. Until then a Settings save, and the
     * caller's own compare, reads what each connection serves from the backup's rows, which can
     * list a connection config.json has switched off. It does nothing when both agree.
     *
     * It runs after the swap. {@see LibraryConfigSyncService::saveLibraries()} writes
     * config.json and syncs the `libraries` table and media-file affinity. Run before the
     * swap it writes those rows into the database that is about to be thrown away, and run
     * against the restored one, config.json and the tables agree.
     *
     * @param string $snapshot raw config.json bytes out of the backup
     * @param list<string> $notes appended to; human-readable, surfaced to the user
     * @return Result<RestoreSummary>
     */
    public function apply(string $snapshot, array &$notes): Result
    {
        $applied = $this->applySnapshot($snapshot, $notes);
        $this->libraryConfigSyncService->syncFromConfigIfNeeded()->log($this->resultHandler, __METHOD__);

        return $applied;
    }

    /**
     * Whether {@see apply()} has settings to apply from the snapshot. It has none from one that is
     * blank, does not parse, or comes from a newer version, and then every connection stays as
     * config.json has it.
     */
    public static function brings(string $snapshot): bool
    {
        $error = null;
        $document = Json::decodeValue(Json::withoutBom($snapshot), $error);

        return is_array($document) && (self::schemaOf($document) ?? 0) <= ConfigSchema::VERSION;
    }

    /** @param array<mixed> $document */
    private static function schemaOf(array $document): ?int
    {
        $schema = $document['schema_version'] ?? null;
        if (is_int($schema)) {
            return $schema;
        }

        return is_string($schema) && ctype_digit($schema) ? (int) $schema : null;
    }

    /**
     * @param list<string> $notes
     * @return Result<RestoreSummary>
     */
    private function applySnapshot(string $snapshot, array &$notes): Result
    {
        $empty = ['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0];

        if (trim($snapshot) === '') {
            // This is a hand-made copy of the database, or an archive old enough to
            // predate config snapshots. Restoring the data without the settings is the only
            // possible outcome, and the user has to be told, or the libraries they are
            // still looking at read as a bug.
            $notes[] = 'This backup carried no settings snapshot, so the libraries and connections '
                . 'configured on this machine were not changed.';

            return $this->summarized($empty, 'No config snapshot in the backup.');
        }

        $document = Json::decodeValue(Json::withoutBom($snapshot), $jsonError);
        if (!is_array($document)) {
            $this->logger->error('The backup config snapshot is invalid: ' . ($jsonError ?? 'Expected an object.'), LogCategory::forClass(self::class));
            // A restore does not guess at a damaged snapshot. The caller has already parked
            // it beside the live config for a human.
            $notes[] = 'This backup\'s settings snapshot is not valid JSON, so its libraries and '
                . 'connections were not applied. A copy was saved next to the config file.';

            return $this->summarized($empty, 'Config snapshot is not JSON; left for manual recovery.');
        }

        $schema = self::schemaOf($document);
        if ($schema !== null && $schema > ConfigSchema::VERSION) {
            $message = 'The settings in the backup come from a newer version (config schema v' . $schema
                . ', Tabularr supports up to v' . ConfigSchema::VERSION
                . '), so its libraries, connections, and preferences were not applied. '
                . 'Update Tabularr, then restore the backup again.';
            $notes[] = $message;

            return Result::invalidArgumentFailure($message, LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $summary = $empty;

        // Order is fixed here and does not follow the payload, for the same two reasons the
        // bundle import fixes it: library paths are normalized and existence-checked
        // against the mount map, so the map has to be in place first; and a library path
        // may name a connection id, which normalizeLibraries() drops if the connection
        // does not exist yet.
        $synced = $this->libraryConfigSyncService->getSyncStatus();
        $global = $this->applyGlobal($document, $notes);
        if ($global->isSuccess()) {
            $summary['global'] = $global->getValue();
        }

        $connections = $this->applyConnections($document, $notes);
        if ($connections->isSuccess()) {
            ['connections' => $summary['connections'], 'keys' => $summary['keys']] = $connections->getValue();
        }

        // The restored tables are the backup's, so this machine's config.json is never projected
        // onto them before the backup's libraries follow. When none do, the sync at the end decides
        // between the two as at any start.
        $bringsLibraries = is_array($document['libraries'] ?? null) && $document['libraries'] !== [];
        if ($bringsLibraries) {
            $this->libraryConfigSyncService->stampConfigSignature('ui_to_file_to_db')->log($this->resultHandler, __METHOD__);
        }
        $libraries = $this->applyLibraries($document, $notes);
        $applied = $libraries->isSuccess() ? $libraries->getValue() : null;
        $summary['libraries'] = $applied ?? 0;
        if ($applied === null) {
            $this->libraryConfigSyncService->putBackConfigSignature($synced)->log($this->resultHandler, __METHOD__);
        }

        return $this->summarized($summary, sprintf(
            'Restored %s, %s, and %s.',
            CountFormatter::withNoun($summary['libraries'], 'library', 'libraries'),
            CountFormatter::withNoun($summary['connections'], 'connection', 'connections'),
            CountFormatter::withNoun($summary['global'], 'setting', 'settings'),
        ));
    }

    /**
     * Restore the connections as the backup had them, API keys included.
     *
     * See the class docblock for why that is right. The one thing still checked is whether
     * each key is usable. A connection whose snapshot carries an empty key, or the
     * template's `replace-me` placeholder, is enabled only if it can work. An enabled
     * Servarr with no key is not a connection, it is a health check that fails on every
     * request until somebody notices. A service that needs no key keeps its switch.
     *
     * What the app may change in a service is today's say and never the backup's, as a settings file's
     * import has it, so a permission taken away stays away. `$notes` names each connection whose
     * boxes the backup had on and the restore leaves off.
     *
     * @param array<mixed> $document
     * @param list<string> $notes
     * @return Result<array{connections:int, keys:int}>
     */
    private function applyConnections(array $document, array &$notes): Result
    {
        if (!isset($document['connections']) || !is_array($document['connections'])) {
            return Result::successWithArray(
                ['connections' => 0, 'keys' => 0],
                'No connections in the snapshot.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $payload = [];
        $keys = 0;
        $keyless = [];
        $unchecked = [];
        $now = $this->connectionsNow();
        foreach ($document['connections'] as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            // config.json keys the map by connection id and does not repeat it inside the
            // entry; ConfigNormalizer already reads the key as the id, so the row is passed
            // through as-is apart from the two fields decided here.
            $id = trim(Cast::toString($row['id'] ?? (is_string($key) ? $key : '')));
            if ($id === '') {
                continue;
            }

            $apiKey = Cast::toString($row['api_key'] ?? '');
            $usable = $apiKey !== '' && $apiKey !== Connection::PLACEHOLDER_API_KEY;
            $works = $usable || !Connection::typeRequiresApiKey(Cast::toString($row['type'] ?? ''));
            if ($usable) {
                $keys++;
            }
            if (!$works) {
                $keyless[] = trim(Cast::toString($row['name'] ?? '')) !== ''
                    ? Cast::toString($row['name'])
                    : $id;
            }

            $row = Cast::toStringKeyedArray($row);
            $had = ConnectionChange::listFrom($row['allowed_changes'] ?? null, strtolower(trim(Cast::toString($row['type'] ?? ''))));
            $row['allowed_changes'] = ConnectionChange::keptBy($now[ConfigNormalizer::sanitizeKey($id)] ?? null, $row);
            $off = array_filter($had, static fn(ConnectionChange $change): bool => !in_array($change->value, $row['allowed_changes'], true));
            if ($off !== []) {
                $unchecked[] = (trim(Cast::toString($row['name'] ?? '')) ?: $id) . ' (' . implode(', ', array_map(static fn(ConnectionChange $change): string => $change->label(), $off)) . ')';
            }

            $row['id'] = $id;
            $row['enabled'] = $works && (bool) ($row['enabled'] ?? false);
            $payload[$id] = $row;
        }

        if ($payload === []) {
            return Result::successWithArray(
                ['connections' => 0, 'keys' => 0],
                'No usable connections in the snapshot.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $saved = $this->libraryConfigSyncService->saveConnections($payload)->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            $notes[] = 'The backup\'s connections could not be applied: ' . ReaderMessage::of($saved);

            return Result::invalidArgumentFailure(
                'Connections could not be saved: ' . ReaderMessage::of($saved),
                LogLevel::Warning,
            )->withCause($saved)->withCategory(LogCategory::forClass(self::class));
        }

        if ($keyless !== []) {
            $notes[] = (count($keyless) === 1 ? 'This connection was' : 'These connections were')
                . ' restored switched off, because Tabularr needs an API key before it can use '
                . (count($keyless) === 1 ? 'it' : 'them') . ': ' . ListWords::joined($keyless) . '.'
                . (count($keyless) === 1
                    ? ' Enter the key on the ' . SettingsPath::Connections->value . ' page, then turn on the connection\'s Enabled switch.'
                    : ' Enter each key on the ' . SettingsPath::Connections->value . ' page, then turn on each connection\'s Enabled switch.');
        }
        if ($unchecked !== []) {
            $notes[] = 'These permissions stay off, although the backup had them on, because a restore keeps the permissions each connection has now: '
                . implode('; ', $unchecked) . '. If ' . AppVersion::NAME . ' may make these changes,'
                . ' turn them on in the connection\'s settings on the ' . SettingsPath::Connections->value . ' page.';
        }

        return Result::successWithArray(
            ['connections' => count($payload), 'keys' => $keys],
            'Restored ' . count($payload) . ' connection(s), ' . $keys . ' with an API key.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The connections config.json holds now, by id. It is read from the file, because a restore may have
     * made the cached list another database's. A file that is missing or does not read holds none.
     *
     * @return array<string, Connection>
     */
    private function connectionsNow(): array
    {
        $document = $this->configJsonStore->read($this->config->getConfigJsonPath())->log($this->resultHandler, __METHOD__);
        $stored = $document->isSuccess() ? $document->getValue()['connections'] ?? null : null;
        $connections = $this->configNormalizer->normalizeConnections(is_array($stored) ? $stored : [])->log($this->resultHandler, __METHOD__);

        return $connections->isSuccess() ? $connections->getValue() : [];
    }

    /**
     * Restore the library definitions the backup was taken with.
     *
     * It uses `requirePathsExist: false`, unlike the Settings UI. A restore routinely runs
     * on a box whose media is not mounted, such as a rebuilt server or a mount that has not
     * come up yet, and refusing to restore the library set because a path is unreachable
     * makes the feature useless for the case it exists for. An unresolvable path is
     * reported instead. The check only asks whether each folder exists and writes nothing
     * into it, for the reason {@see LibraryPathPresence} gives.
     *
     * Work folders are replaced with the backup's rather than merged. One created after the
     * backup has no rows in the restored database, so keeping it would keep a folder the
     * installation did not have. The count names libraries alone.
     *
     * A snapshot taken before `media_servers` is migrated first, against the restored
     * database. The library save writes the key on every path, so the boot migration would
     * never see these paths, and each would read as None.
     *
     * @param array<mixed> $document
     * @param list<string> $notes
     * @return Result<int|null> how many libraries were applied, or null when none followed
     */
    private function applyLibraries(array $document, array &$notes): Result
    {
        if (!isset($document['libraries']) || !is_array($document['libraries'])) {
            return Result::successWithNullableInt(null, 'No libraries in the snapshot.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $migrated = $this->libraryMediaServersMigration->migrateRestoredLibraries(
            $document['libraries'],
            is_array($document['connections'] ?? null) ? $document['connections'] : [],
        )->log($this->resultHandler, __METHOD__);
        if ($migrated->isFailure()) {
            $notes[] = 'The backup\'s libraries could not be applied: ' . ReaderMessage::of($migrated);

            return Result::invalidArgumentFailure(
                'Libraries could not be migrated: ' . ReaderMessage::of($migrated),
                LogLevel::Warning,
            )->withCause($migrated)->withCategory(LogCategory::forClass(self::class));
        }

        $payload = [];
        $libraryCount = 0;
        $missing = [];
        $refused = [];
        foreach ($migrated->getValue() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim(Cast::toString($row['id'] ?? ''));
            $name = trim(Cast::toString($row['name'] ?? ''));
            if ($id === '' && $name === '') {
                continue;
            }

            foreach (is_array($row['paths'] ?? null) ? $row['paths'] : [] as $path) {
                if (!is_array($path)) {
                    continue;
                }
                $pathValue = trim(Cast::toString($path['path'] ?? ''));
                if (PathNormalizer::namesNoFolder($pathValue)) {
                    $refused[Library::blankPathRefusal($id !== '' ? $id : $name)] = true;
                    continue;
                }
                if (!$this->libraryPathPresence->exists($pathValue)) {
                    $missing[$pathValue] = true;
                }
            }

            $payload[] = $row;
            if (strtolower(trim(Cast::toString($row['kind'] ?? ''))) !== LibraryKind::WorkFolder->value) {
                $libraryCount++;
            }
        }

        if ($payload === []) {
            // An empty `libraries` array is a state a backup can hold, and restoring it
            // means clearing them. It is indistinguishable here from a snapshot whose
            // libraries were malformed, and clearing every library is not something to do
            // on a guess. The database restore already succeeded, so the safe reading is to
            // leave them and say so.
            $notes[] = 'The backup listed no libraries, so the ones configured on this machine were kept.';

            return Result::successWithNullableInt(null, 'Snapshot listed no libraries.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $saved = $this->libraryConfigSyncService
            ->saveLibraries($payload, requirePathsExist: false, keepUnsubmittedWorkFolders: false, keepBlankPaths: true, origin: LibraryWriteOrigin::Settled)
            ->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            $notes[] = 'The backup\'s libraries could not be applied: ' . ReaderMessage::of($saved);

            return Result::invalidArgumentFailure(
                'Libraries could not be saved: ' . ReaderMessage::of($saved),
                LogLevel::Warning,
            )->withCause($saved)->withCategory(LogCategory::forClass(self::class));
        }

        foreach (array_keys($refused) as $sentence) {
            $notes[] = $sentence . '. What the backup holds of it is kept. Correct the path in config.json.';
        }
        if ($missing !== []) {
            $names = array_keys($missing);
            $shown = array_slice($names, 0, 5);
            $notes[] = CountFormatter::withNoun(count($names), 'restored library path does', 'restored library paths do') . ' not exist on this machine: '
                . implode(', ', $shown) . (count($names) > count($shown) ? ', …' : '')
                . '. Fix them in ' . SettingsPath::Libraries->value . ' before scanning.';
        }

        return Result::successWithNullableInt(
            $libraryCount,
            'Restored ' . $libraryCount . ' library/libraries.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Write back the portable `global_config` keys and the client mount map, in one
     * config.json mutation.
     *
     * The allowlist is applied to the snapshot, which is a file this installation wrote,
     * so unlike the bundle importer this is not filtering hostile input. It enforces one
     * distinction: a value that describes the user's preferences travels, and a value that
     * describes the machine stays. A `db_dir` in the snapshot is rejected because it is the
     * other machine's, or, on the same machine, identical and pointless to rewrite.
     *
     * @param array<mixed> $document
     * @param list<string> $notes
     * @return Result<int>
     */
    private function applyGlobal(array $document, array &$notes): Result
    {
        $global = isset($document['global_config']) && is_array($document['global_config'])
            ? $document['global_config']
            : [];

        $accepted = [];
        $held = 0;
        foreach ($global as $key => $value) {
            $key = trim(Cast::toString($key));
            if (!in_array($key, ConfigBundleSection::PORTABLE_GLOBAL_KEYS, true)) {
                $held++;
                continue;
            }
            $accepted[$key] = self::coerceForConfig($key, $value);
        }

        $mounts = null;
        $clientFilesystem = null;
        $pathMappings = isset($document['path_mappings']) && is_array($document['path_mappings'])
            ? $document['path_mappings']
            : null;
        if ($pathMappings !== null) {
            if (isset($pathMappings['client_mounts']) && is_array($pathMappings['client_mounts'])) {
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

        if ($held > 0) {
            $this->logger->verbose(
                'Kept ' . $held . ' machine-specific config value(s) as configured '
                . 'on this host (directories, tool paths, server and security settings are never restored).',
                LogCategory::forClass(self::class),
            );
        }

        $written = count($accepted) + ($mounts === null ? 0 : 1) + ($clientFilesystem === null ? 0 : 1);
        if ($written === 0) {
            return Result::successWithInt(0, 'Nothing portable in the snapshot.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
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
            $notes[] = 'The backup\'s preferences could not be applied: ' . ReaderMessage::of($mutated);

            return Result::fileSystemFailure('config.json could not be written: ' . ReaderMessage::of($mutated))->withCause($mutated)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($written, 'Wrote ' . $written . ' config value(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param RestoreSummary $summary
     * @return Result<RestoreSummary>
     */
    private function summarized(array $summary, string $message): Result
    {
        /** @var Result<RestoreSummary> $result */
        $result = Result::successWithArray($summary, $message, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * Coerce a snapshot value to the JSON type its key is declared with, so a `"1"` from a
     * hand-edited config lands as a real boolean rather than a truthy string.
     */
    private static function coerceForConfig(string $key, mixed $value): bool|int|string
    {
        // It is preserved verbatim for the reason ConfigBundleSection gives. The int arm
        // below reads the sentinel as 0 and clamps it to the key's minimum, converting
        // "size this for the machine" into the smallest legal value.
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
