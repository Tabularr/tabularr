<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * Reads the libraries and the connections from the database, which is their one store, in the
 * shape config.json gave them before: the `connections` object keyed by each connection's id, and
 * the `libraries` list with each library's paths.
 *
 * {@see ConnectionRegistry} and {@see \App\Config\Registry\LibraryRegistry} normalize what this
 * answers as they normalized config.json's blocks, so every caller of theirs reads the same models.
 * {@see \App\Library\Services\LibrariesAndConnectionsCopy} writes the same shape to the copy file.
 *
 * A row's columns give the fields that other tables join on or that SQL reads, and its
 * `settings_json` gives the rest of the entry. A library's `settings_json` also holds its
 * `refused_paths`, the entries that name no folder, which {@see \App\Config\Model\Library::$refusedPaths}
 * keeps. Only live rows are read, in the order a person listed them.
 */
final class StoredLibrariesAndConnections
{
    /** The key of a library's `settings_json` that holds the paths that name no folder. */
    public const string REFUSED_PATHS = 'refused_paths';

    /** The fields of a connection entry its own columns hold, so `settings_json` holds none of them. */
    public const array CONNECTION_COLUMNS = ['id', 'name', 'type', 'enabled', 'address', 'port', 'ssl', 'base_url', 'api_key', 'web_url'];

    /** The fields of a library entry its own columns hold. */
    public const array LIBRARY_COLUMNS = ['id', 'config_key', 'name', 'description', 'kind', 'paths', self::REFUSED_PATHS];

    /** The fields of a library path entry its own columns or the media server table hold. */
    public const array PATH_COLUMNS = ['path', 'media_type', 'title_depth', 'connection_id', 'connection_config_key', 'media_servers'];

    private readonly SqliteStatementRunner $runner;

    // The statements a read of the libraries and the connections runs, which
    // StoredLibrariesAndConnectionsPlanTest reads to check their query plans.
    private const string ANY_ROW_SQL = 'SELECT EXISTS (SELECT 1 FROM libraries) OR EXISTS (SELECT 1 FROM connections) AS any_row';

    // A row under a retired `key@type` ID is a connection an earlier version stopped using, which
    // the first start after an update brings back under a free ID, so until then it is not in use,
    // see ConnectionRepository::bringBackHidden().
    private const string CONNECTIONS_SQL = "SELECT config_key, name, type, enabled, address, port, ssl, base_url, api_key, web_url, settings_json
        FROM connections
       WHERE deleted_at IS NULL AND instr(config_key, '" . ConnectionRepository::RETIRED_KEY_SEPARATOR . "') = 0
       ORDER BY position, id";

    private const string LIBRARIES_SQL = 'SELECT id, config_key, name, description, kind, settings_json
        FROM libraries
       WHERE deleted_at IS NULL AND config_key IS NOT NULL
       ORDER BY position, id';

    private const string PATHS_SQL = 'SELECT lp.library_id, lp.path, lp.media_type, lp.title_depth, lp.settings_json, manager.config_key AS manager_key,
             (SELECT json_group_array(server.config_key)
                FROM library_path_media_servers lpms
                JOIN connections server ON server.id = lpms.connection_id AND server.deleted_at IS NULL
               WHERE lpms.library_path_id = lp.id) AS media_servers
        FROM library_paths lp
        JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL
        LEFT JOIN connections manager ON manager.id = lp.media_manager_connection_id AND manager.deleted_at IS NULL
       WHERE lp.deleted_at IS NULL
       ORDER BY lp.position, lp.id';

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $runnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The libraries and the connections as one document.
     *
     * @return Result<array{connections: array<string, array<string, mixed>>, libraries: list<array<string, mixed>>}>
     */
    public function document(): Result
    {
        $connections = $this->connectionEntries();
        if ($connections->isFailure()) {
            return $connections;
        }
        $libraries = $this->libraryEntries();
        if ($libraries->isFailure()) {
            return $libraries;
        }

        return Result::successWithArray(
            ['connections' => $connections->getValue(), 'libraries' => $libraries->getValue()],
            'Libraries and connections read from the database.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the database holds any library or connection, a removed one included. A database
     * that holds none is one Tabularr built new.
     *
     * @return Result<bool>
     */
    public function holdsAnyRow(): Result
    {
        $row = $this->runner->fetchOne(
            self::ANY_ROW_SQL,
            [],
            'any library or connection',
            LogCategory::forClass(self::class),
        );

        return $row->isFailure()
            ? $row
            : Result::successWithBool(RowCast::bool($row->getValue()['any_row'] ?? null), 'Read whether the database holds libraries or connections.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every live connection as config.json spelled its entry, keyed by its id.
     *
     * @return Result<array<string, array<string, mixed>>>
     */
    public function connectionEntries(): Result
    {
        $rows = $this->runner->fetchAll(
            self::CONNECTIONS_SQL,
            [],
            'stored connections',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $entries = [];
        foreach ($rows->getValue() as $row) {
            $id = RowCast::string($row['config_key'] ?? null);
            $entries[$id] = [
                ...$this->settingsOf($row, self::CONNECTION_COLUMNS),
                'name'     => RowCast::string($row['name'] ?? null),
                'type'     => RowCast::string($row['type'] ?? null),
                'enabled'  => RowCast::bool($row['enabled'] ?? null),
                'address'  => RowCast::string($row['address'] ?? null),
                'port'     => RowCast::int($row['port'] ?? null),
                'ssl'      => RowCast::bool($row['ssl'] ?? null),
                'base_url' => RowCast::string($row['base_url'] ?? null),
                'api_key'  => RowCast::string($row['api_key'] ?? null),
                'web_url'  => RowCast::string($row['web_url'] ?? null),
            ];
        }

        return Result::successWithArray($entries, 'Connections read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every live library and work folder as config.json spelled its entry, with its live paths.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function libraryEntries(): Result
    {
        $libraries = $this->runner->fetchAll(
            self::LIBRARIES_SQL,
            [],
            'stored libraries',
            LogCategory::forClass(self::class),
        );
        if ($libraries->isFailure()) {
            return $libraries;
        }
        $paths = $this->runner->fetchAll(
            self::PATHS_SQL,
            [],
            'stored library paths',
            LogCategory::forClass(self::class),
        );
        if ($paths->isFailure()) {
            return $paths;
        }

        $pathsOf = [];
        foreach ($paths->getValue() as $row) {
            $servers = Json::decodeValue(RowCast::string($row['media_servers'] ?? null), $problem);
            $servers = is_array($servers) ? array_values(array_unique(array_map(RowCast::string(...), $servers))) : [];
            sort($servers);
            $manager = $row['manager_key'] ?? null;
            $pathsOf[RowCast::int($row['library_id'] ?? null)][] = [
                ...$this->settingsOf($row, self::PATH_COLUMNS),
                'path'          => RowCast::string($row['path'] ?? null),
                'media_type'    => RowCast::string($row['media_type'] ?? null),
                'title_depth'   => RowCast::int($row['title_depth'] ?? null),
                'connection_id' => $manager === null ? null : RowCast::string($manager),
                'media_servers' => $servers,
            ];
        }

        $entries = [];
        foreach ($libraries->getValue() as $row) {
            $settings = Json::decodeArrayOrEmpty(RowCast::string($row['settings_json'] ?? null));
            $refused = is_array($settings[self::REFUSED_PATHS] ?? null) ? array_values($settings[self::REFUSED_PATHS]) : [];
            $entries[] = [
                ...$this->settingsOf($row, self::LIBRARY_COLUMNS),
                'id'          => RowCast::string($row['config_key'] ?? null),
                'name'        => RowCast::string($row['name'] ?? null),
                'description' => RowCast::string($row['description'] ?? null),
                'kind'        => RowCast::string($row['kind'] ?? null),
                'paths'       => [...$pathsOf[RowCast::int($row['id'] ?? null)] ?? [], ...$refused],
            ];
        }

        return Result::successWithArray($entries, 'Libraries read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The settings a row keeps in `settings_json`, without the fields its columns hold. A value
     * that does not decode is logged and read as no settings, so the row's defaults apply.
     *
     * @param array<string, mixed> $row
     * @param list<string> $columns
     * @return array<string, mixed>
     */
    private function settingsOf(array $row, array $columns): array
    {
        $raw = RowCast::string($row['settings_json'] ?? null);
        $settings = Json::decodeValue($raw === '' ? '{}' : $raw, $problem);
        if (!is_array($settings)) {
            $this->logger->warning('The settings kept for a library or a connection could not be read, so its defaults apply: ' . ($problem ?? 'not an object') . '.', LogCategory::forClass(self::class));

            return [];
        }

        $kept = [];
        foreach ($settings as $key => $value) {
            if (is_string($key) && !in_array($key, $columns, true)) {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }

    /**
     * The `settings_json` of an entry: every field its row's columns do not hold.
     *
     * @param array<string, mixed> $entry
     * @param list<string> $columns
     * @param array<string, mixed> $extra
     */
    public static function settingsJson(array $entry, array $columns, array $extra = []): string
    {
        $settings = array_diff_key($entry, array_flip($columns));

        return Json::encodeValue((object) [...$settings, ...$extra], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?? '{}';
    }
}
