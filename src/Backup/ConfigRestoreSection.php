<?php

declare(strict_types=1);

namespace App\Backup;

use App\Backup\SettingsBundle\ConfigBundleSection;
use App\Config\Config;
use App\Config\ConfigSchema;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\SettingsRegistry;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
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
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Access\LibraryPathPresence;
use App\Library\Services\LibrariesAndConnectionsImport;
use App\Library\Services\LibrariesAndConnectionsSave;

/**
 * Puts back the part of a backup that its database does not hold: the portable preferences of its
 * config.json, and, for a backup made by a version that kept the libraries and the connections in
 * config.json too, the settings of theirs that only config.json held.
 *
 * The swap brings the backup's `libraries` and `connections` tables, which are the libraries and
 * the connections the backup was made with. A version with two stores kept some of their settings
 * in config.json alone, such as whether a path is watched or read only, a path's metadata choices,
 * and a connection's path mappings, so its snapshot's blocks are imported into the restored tables,
 * see {@see LibrariesAndConnectionsImport::merge()}. A backup made with one store carries them in
 * its tables, and its snapshot has no blocks.
 *
 * What the app may change in a service is today's say and never the backup's, whichever version
 * made the backup, so each connection keeps the permissions it had before the restore.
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
 * a private local artifact that must come back whole, so the keys travel with it.
 *
 * It runs once the restored database is the live one and its schema is current, see
 * {@see RestoredSettings}.
 *
 * @phpstan-type RestoreSummary array{libraries:int, connections:int, global:int, keys:int}
 */
class ConfigRestoreSection
{
    public function __construct(
        private readonly Config                   $config,
        private readonly LibrariesAndConnectionsSave $saves,
        private readonly LibrariesAndConnectionsImport $import,
        private readonly ConnectionRegistry       $connectionRegistry,
        private readonly ConfigJsonStore          $configJsonStore,
        private readonly ResultHandler            $resultHandler,
        private readonly LoggerInterface          $logger,
        private readonly LibraryPathPresence      $libraryPathPresence,
    ) {}

    /**
     * Applies a backup's config.json snapshot to the restored database, and reports what landed.
     *
     * A newer config schema is refused before any setting is written. Other settings
     * failures are partial restore results because the database has already been swapped.
     * `$notes` carries both outcomes to the user.
     *
     * @param string $snapshot raw config.json bytes out of the backup
     * @param array<string, Connection> $connectionsBefore the connections as they were before the restore, by id
     * @param list<string> $notes appended to; human-readable, surfaced to the user
     * @return Result<RestoreSummary>
     */
    public function apply(string $snapshot, array $connectionsBefore, array &$notes): Result
    {
        $empty = ['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0];

        if (trim($snapshot) === '') {
            // A hand-made copy of the database, or an archive old enough to predate config
            // snapshots, brings its tables and nothing else.
            $notes[] = 'This backup carried no copy of config.json, so the libraries and the connections are as its database holds them.';
            $this->keepPermissions($connectionsBefore, $notes)->log($this->resultHandler, __METHOD__);

            return $this->summarized($empty, 'No config snapshot in the backup.');
        }

        $document = Json::decodeValue(Json::withoutBom($snapshot), $jsonError);
        if (!is_array($document)) {
            $this->logger->error('The backup config snapshot is invalid: ' . ($jsonError ?? 'Expected an object.'), LogCategory::forClass(self::class));
            // A restore does not guess at a damaged snapshot. The restore has already parked
            // it beside the live config for a human.
            $notes[] = 'This backup\'s copy of config.json is not valid JSON, so its preferences were not applied. A copy was saved next to the config file.';
            $this->keepPermissions($connectionsBefore, $notes)->log($this->resultHandler, __METHOD__);

            return $this->summarized($empty, 'Config snapshot is not JSON; left for manual recovery.');
        }

        $schema = self::schemaOf($document);
        if ($schema !== null && $schema > ConfigSchema::VERSION) {
            $message = 'The settings in the backup come from a newer version (config schema v' . $schema
                . ', Tabularr supports up to v' . ConfigSchema::VERSION
                . '), so its preferences were not applied. '
                . 'Update Tabularr, then restore the backup again.';
            $notes[] = $message;
            $this->keepPermissions($connectionsBefore, $notes)->log($this->resultHandler, __METHOD__);

            return Result::invalidArgumentFailure($message, LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $summary = $empty;
        $global = $this->applyGlobal($document, $notes);
        if ($global->isSuccess()) {
            $summary['global'] = $global->getValue();
        }

        if (!ConfigSchema::holdsLibrariesAndConnections($document)) {
            $kept = $this->keepPermissions($connectionsBefore, $notes);
            if ($kept->isSuccess()) {
                $summary['connections'] = $kept->getValue();
            }

            return $this->summarized($summary, sprintf('Restored %s.', CountFormatter::withNoun($summary['global'], 'setting', 'settings')));
        }

        $imported = $this->importBlocks($document, $connectionsBefore, $notes);
        if ($imported->isSuccess()) {
            ['libraries' => $summary['libraries'], 'connections' => $summary['connections'], 'keys' => $summary['keys']] = $imported->getValue();
        }

        return $this->summarized($summary, sprintf(
            'Restored %s, %s, and %s.',
            CountFormatter::withNoun($summary['libraries'], 'library', 'libraries'),
            CountFormatter::withNoun($summary['connections'], 'connection', 'connections'),
            CountFormatter::withNoun($summary['global'], 'setting', 'settings'),
        ));
    }

    /**
     * Whether a snapshot can be applied: one that is blank, does not parse, or comes from a newer
     * version applies nothing.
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
     * Gives each restored connection the permissions the connection of its id had before the
     * restore, and none to a connection that was not here then, and saves the connections when
     * that changes one. `$notes` names each connection whose boxes the backup had on and the
     * restore leaves off.
     *
     * @param array<string, Connection> $connectionsBefore
     * @param list<string> $notes
     * @return Result<int> how many connections the restore brought
     */
    private function keepPermissions(array $connectionsBefore, array &$notes): Result
    {
        $restored = $this->connectionRegistry->getConnections();
        $payload = [];
        $unchecked = [];
        $changed = false;
        foreach ($restored as $connection) {
            $row = $connection->toConfigArray();
            $kept = ConnectionChange::keptBy($connectionsBefore[$connection->id] ?? null, $connection->toArray());
            $had = array_map(static fn(ConnectionChange $change): string => $change->value, $connection->allowedChanges);
            $off = array_values(array_filter($connection->allowedChanges, static fn(ConnectionChange $change): bool => !in_array($change->value, $kept, true)));
            if ($off !== []) {
                $unchecked[] = ($connection->name !== '' ? $connection->name : $connection->id) . ' (' . implode(', ', array_map(static fn(ConnectionChange $change): string => $change->label(), $off)) . ')';
            }
            $changed = $changed || $kept !== $had;
            $payload[$connection->id] = [...$row, 'allowed_changes' => $kept];
        }
        if ($changed) {
            $saved = $this->saves->saveConnections($payload)->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                $notes[] = 'The permissions of the restored connections could not be set as they were before the restore: ' . ReaderMessage::of($saved);

                return $saved;
            }
        }
        $this->notePermissions($unchecked, $notes);

        return Result::successWithInt(count($restored), 'The connections keep their permissions.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<string> $unchecked
     * @param list<string> $notes
     */
    private function notePermissions(array $unchecked, array &$notes): void
    {
        if ($unchecked !== []) {
            $notes[] = 'These permissions stay off, although the backup had them on, because a restore keeps the permissions each connection has now: '
                . implode('; ', $unchecked) . '. If ' . AppVersion::NAME . ' may make these changes,'
                . ' turn them on in the connection\'s settings on the ' . NameMark::of(SettingsPath::Connections->value) . ' page.';
        }
    }

    /**
     * Imports the libraries and the connections of a snapshot from a version with two stores into
     * the restored tables, with the connections' API keys and the permissions each had before the
     * restore. A connection whose snapshot carries no usable API key is enabled only if it can work
     * without one, because an enabled Servarr with no key is a health check that fails on every
     * request until somebody notices.
     *
     * The paths are not required to exist, because a restore routinely runs on a machine whose media
     * is not mounted yet. A path that does not is named in `$notes`, and the check writes nothing
     * into the folder, for the reason {@see LibraryPathPresence} gives.
     *
     * @param array<mixed> $document
     * @param array<string, Connection> $connectionsBefore
     * @param list<string> $notes
     * @return Result<array{libraries: int, connections: int, keys: int}>
     */
    private function importBlocks(array $document, array $connectionsBefore, array &$notes): Result
    {
        $connections = [];
        $keys = 0;
        $keyless = [];
        $unchecked = [];
        foreach (is_array($document['connections'] ?? null) ? $document['connections'] : [] as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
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
            $name = trim(Cast::toString($row['name'] ?? '')) !== '' ? Cast::toString($row['name']) : $id;
            if (!$works) {
                $keyless[] = $name;
            }
            $row = Cast::toStringKeyedArray($row);
            $had = ConnectionChange::listFrom($row['allowed_changes'] ?? null, strtolower(trim(Cast::toString($row['type'] ?? ''))));
            $row['allowed_changes'] = ConnectionChange::keptBy($connectionsBefore[\App\Config\Loading\ConfigNormalizer::sanitizeKey($id)] ?? null, $row);
            $off = array_filter($had, static fn(ConnectionChange $change): bool => !in_array($change->value, $row['allowed_changes'], true));
            if ($off !== []) {
                $unchecked[] = $name . ' (' . implode(', ', array_map(static fn(ConnectionChange $change): string => $change->label(), $off)) . ')';
            }
            $row['id'] = $id;
            $row['enabled'] = $works && (bool) ($row['enabled'] ?? false);
            $connections[$id] = $row;
        }

        $libraries = is_array($document['libraries'] ?? null) ? $document['libraries'] : [];
        $missing = [];
        $refused = [];
        $libraryCount = 0;
        foreach ($libraries as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim(Cast::toString($row['id'] ?? ''));
            $name = trim(Cast::toString($row['name'] ?? ''));
            if ($id === '' && $name === '') {
                continue;
            }
            foreach (is_array($row['paths'] ?? null) ? $row['paths'] : [] as $path) {
                $pathValue = is_array($path) ? trim(Cast::toString($path['path'] ?? '')) : '';
                if (PathNormalizer::namesNoFolder($pathValue)) {
                    $refused[Library::blankPathRefusal($id !== '' ? $id : $name)] = true;
                } elseif (!$this->libraryPathPresence->exists($pathValue)) {
                    $missing[$pathValue] = true;
                }
            }
            if (strtolower(trim(Cast::toString($row['kind'] ?? ''))) !== LibraryKind::WorkFolder->value) {
                $libraryCount++;
            }
        }

        $merged = $this->import->merge(['connections' => $connections, 'libraries' => $libraries])->log($this->resultHandler, __METHOD__);
        if ($merged->isFailure()) {
            $notes[] = 'The settings of the backup\'s libraries and connections could not be applied: ' . ReaderMessage::of($merged);

            return Result::invalidArgumentFailure('The libraries and the connections could not be imported: ' . ReaderMessage::of($merged), LogLevel::Warning)
                ->withCause($merged)->withCategory(LogCategory::forClass(self::class));
        }

        if ($keyless !== []) {
            $notes[] = (count($keyless) === 1 ? 'This connection was' : 'These connections were')
                . ' restored switched off, because Tabularr needs an API key before it can use '
                . (count($keyless) === 1 ? 'it' : 'them') . ': ' . ListWords::joined($keyless) . '.'
                . (count($keyless) === 1
                    ? ' Enter the key on the ' . NameMark::of(SettingsPath::Connections->value) . NameMark::fromStars(' page, then turn on the connection\'s *Enabled* switch.')
                    : ' Enter each key on the ' . NameMark::of(SettingsPath::Connections->value) . NameMark::fromStars(' page, then turn on each connection\'s *Enabled* switch.'));
        }
        $this->notePermissions($unchecked, $notes);
        foreach (array_keys($refused) as $sentence) {
            $notes[] = $sentence . '. What the backup holds of it is kept. Correct the path on the ' . NameMark::of(SettingsPath::Libraries->value) . ' page.';
        }
        if ($missing !== []) {
            $names = array_keys($missing);
            $shown = array_slice($names, 0, 5);
            $notes[] = CountFormatter::withNoun(count($names), 'restored library path does', 'restored library paths do') . ' not exist on this machine: '
                . implode(', ', $shown) . (count($names) > count($shown) ? ', …' : '')
                . '. Fix them in ' . NameMark::of(SettingsPath::Libraries->value) . ' before scanning.';
        }

        return Result::successWithArray(
            ['libraries' => $libraryCount, 'connections' => count($connections), 'keys' => $keys],
            'The libraries and the connections of the snapshot were imported.',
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
                'Kept ' . CountFormatter::withNoun($held, 'machine-specific config value', 'machine-specific config values') . ' as configured '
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

        return Result::successWithInt($written, 'Wrote ' . CountFormatter::withNoun($written, 'config value', 'config values') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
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
