<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Loading\ConfigNormalizer;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

final class ConnectionRepository
{
    /**
     * Joins a key and a type in the key of a row whose own key another service took. No
     * connection key holds it, because {@see \App\Config\Loading\ConfigNormalizer::sanitizeKey()} replaces it.
     */
    public const string RETIRED_KEY_SEPARATOR = '@';

    /** What the app remembers under a config key alone, which another service that takes the key must not inherit. */
    private const array KEYED_READS = [
        'DELETE FROM "runtime"."connection_change_cursors" WHERE connection_config_key = :config_key',
        'DELETE FROM "runtime"."mediamanager_root_reads" WHERE connection_config_key = :config_key',
        'DELETE FROM "runtime"."mediaserver_unmatched_syncs" WHERE connection_config_key = :config_key',
    ];

    /** The JSON path of {@see ConnectionProperty::KeptFrom} in `properties_json`. */
    private const string KEPT_FROM_PATH = '$."' . ConnectionProperty::KeptFrom->value . '"';

    private const string SELECT_BY_KEY = "SELECT id, name, type, deleted_at,
            json_valid(properties_json) AND json_extract(properties_json, '" . MissingConnectionSql::PATH . "') IS NOT NULL AS is_missing
       FROM connections WHERE config_key = :config_key";

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $sqliteTransactionRunner;
    private readonly LoggerInterface $logger;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
        private readonly ConnectionTypeChangePurge $typeChangePurge,
        private readonly ConnectionDataClearRepository $dataClears,
        private readonly ?ConnectionUseChange $useChange = null,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->logger = $logger;
        $policy = SqliteRetryPolicy::defaultWrite();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, $policy);
        $this->sqliteTransactionRunner = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, $policy);
    }

    /**
     * Writes the connections, the one store of them, in one immediate transaction: a statement
     * error anywhere rolls the whole batch back and is surfaced as the originating {@see Result}
     * failure, never masked as success.
     *
     * Each connection keeps its row and its id, and its settings and its place in the list are
     * written with it. A connection named in `$deletedKeys` was deleted by a person who was told
     * what goes, so it owes a clear of its data. A connection that is neither in `$connections`
     * nor in `$deletedKeys` is left as it is, because a connection leaves only by Delete
     * Connection.
     *
     * @param list<Connection> $connections in the order a person listed them
     * @param list<string> $deletedKeys the config keys someone chose to delete
     * @param bool $undoesDeletion Whether this takes back a deletion that did not happen, so a connection
     *        it brings back keeps its data rather than having the rest of it cleared.
     *
     * @return Result<array{synced_count: int, kept: list<array{from: string, as: string}>, retyped_keys: list<string>}>
     *         each connection the save turned off because its key names another service now, by
     *         the name it had and the name Settings lists it by, and those keys
     */
    public function syncFromConfig(array $connections, array $deletedKeys = [], bool $undoesDeletion = false): Result
    {
        $this->logger->debug('syncFromConfig: processing ' . count($connections) . ' connections', LogCategory::forClass(self::class));

        $syncFailure = null;

        $synced = $this->sqliteTransactionRunner->runImmediate(
            function () use ($connections, $deletedKeys, $undoesDeletion, &$syncFailure): array|false {
                $inUseBefore = $this->inUse();
                if ($inUseBefore->isFailure()) {
                    $syncFailure = $inUseBefore;
                    return false;
                }
                $activeIds = [];
                $keptIds = [];
                $retypedKeys = [];

                foreach (array_values($connections) as $position => $connection) {
                    $configKey = trim($connection->id);
                    if ($configKey === '') {
                        continue;
                    }

                    $upsertResult = $this->upsertConnection($connection, $configKey, $position + 1);
                    if ($upsertResult->isFailure()) {
                        $syncFailure = $upsertResult;
                        return false;
                    }
                    $upserted = $upsertResult->getValue();
                    $activeIds[] = $upserted['id'];
                    if ($upserted['kept'] > 0) {
                        $keptIds[] = $upserted['kept'];
                    }
                    if ($upserted['retyped']) {
                        $retypedKeys[] = $configKey;
                    }
                }

                $kept = $undoesDeletion ? $this->dataClears->withdraw($activeIds) : Result::noOp();
                $kept = $kept->isFailure() ? $kept : $this->dataClears->revived($activeIds);
                if ($kept->isFailure()) {
                    $syncFailure = $kept;
                    return false;
                }

                $deletedResult = $this->deleteConnections($activeIds, $deletedKeys);
                if ($deletedResult->isFailure()) {
                    $syncFailure = $deletedResult;
                    return false;
                }
                $named = $this->nameKept($keptIds);
                if ($named->isFailure()) {
                    $syncFailure = $named;
                    return false;
                }
                $told = $this->tellUseChanges($inUseBefore->getValue());
                if ($told->isFailure()) {
                    $syncFailure = $told;
                    return false;
                }

                return [
                    'synced_count' => count($activeIds),
                    'kept'         => $named->getValue(),
                    'retyped_keys' => $retypedKeys,
                ];
            },
            'ConnectionRepository save connections',
        );

        // A captured failure carries the real statement error (message + subtype);
        // propagate it unchanged rather than flattening it to a generic message.
        if ($syncFailure !== null) {
            return $syncFailure;
        }

        // No captured failure and the transaction still aborted, so the begin or the
        // commit failed, or the runner exhausted its busy and locked retries.
        if (!is_array($synced)) {
            return Result::databaseFailure('Failed saving the connections.')->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array{synced_count: int, kept: list<array{from: string, as: string}>, retyped_keys: list<string>} $synced */
        return Result::successWithArray($synced, 'Connections saved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The connections in use: on, and not deleted.
     *
     * @return Result<list<int>>
     */
    private function inUse(): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $ids = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT id FROM connections WHERE ' . ConnectionInUseSql::row('connections') . ' ORDER BY id',
            [],
            'connections in use',
            LogCategory::forClass(self::class),
        );

        return $ids->isFailure() ? $ids : Result::successWithArray(array_map(RowCast::int(...), $ids->getValue()), 'Connections in use read.', LogLevel::Debug);
    }

    /**
     * Tells {@see ConnectionUseChange} which connections this sync took into use or out of it, in
     * the sync's own transaction.
     *
     * @param list<int> $before The connections in use before the sync.
     * @return Result<null>
     */
    private function tellUseChanges(array $before): Result
    {
        if ($this->useChange === null) {
            return Result::noOp();
        }
        $after = $this->inUse();
        if ($after->isFailure()) {
            return $after;
        }
        $changed = array_values(array_unique([...array_diff($before, $after->getValue()), ...array_diff($after->getValue(), $before)]));

        return $changed === [] ? Result::noOp() : $this->useChange->changed($changed);
    }

    /** The key a row goes by once another service took its own. */
    public static function retiredKey(string $configKey, string $type): string
    {
        return $configKey . self::RETIRED_KEY_SEPARATOR . $type;
    }

    /** @return Result<int> */
    public function getIdByConfigKey(string $configKey): Result
    {
        $configKey = trim($configKey);
        $this->logger->debug('getIdByConfigKey: configKey=' . $configKey, LogCategory::forClass(self::class));

        if ($configKey === '') {
            return Result::successWithInt(0, 'Empty config key.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM connections WHERE config_key = :config_key AND deleted_at IS NULL',
            [':config_key' => [$configKey, SQLITE3_TEXT]],
            'getIdByConfigKey',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        return Result::successWithInt($row !== null ? RowCast::int($row['id']) : 0, 'ID resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Resolves a numeric connections-table id into the `config_key` + `type`
     * needed to look the connection up via {@see ConnectionRegistry::getConnection()}.
     * Returns a success carrying null when no active row matches the id.
     *
     * @return Result<array{config_key: string, type: string}|null>
     */
    public function resolveById(int $id): Result
    {
        //$this->logger->debug('[ConnectionRepository] resolveById: id=' . $id);

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT config_key, type FROM connections WHERE id = :id AND deleted_at IS NULL',
            [':id' => [$id, SQLITE3_INTEGER]],
            'resolveById',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::success('Connection not found for ID ' . $id . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray([
            'config_key' => RowCast::string($row['config_key'] ?? null),
            'type'       => strtolower(RowCast::string($row['type'] ?? null)),
        ], 'Connection resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every connection row keyed by id, with its name and whether it is enabled or deleted.
     * A deleted row is included, because it keeps its id, its name and what refers to it.
     *
     * @return Result<array<int, array{name: string, enabled: bool, deleted: bool}>>
     */
    public function listStates(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, name, enabled, deleted_at FROM connections',
            [],
            'listStates',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $states = [];
        foreach ($fetchResult->getValue() as $row) {
            $states[RowCast::int($row['id'])] = [
                'name'    => RowCast::string($row['name']),
                'enabled' => RowCast::bool($row['enabled']),
                'deleted' => $row['deleted_at'] !== null,
            ];
        }

        return Result::successWithArray($states, sprintf('%s loaded.', CountFormatter::withNoun(count($states), 'connection state', 'connection states')), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Atomically merges provider-discovered values into a connection's JSON property
     * object. Existing keys not named by the patch remain untouched; a null patch
     * value removes that key according to SQLite's JSON MergePatch semantics.
     *
     * @param array<string, mixed> $properties
     * @return Result<int> number of changed connection rows
     */
    public function mergeProperties(int $connectionId, array $properties): Result
    {
        if ($connectionId < 1) {
            return Result::invalidArgumentFailure(
                'A positive connection ID is required.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($properties === []) {
            return Result::successWithInt(0, 'No connection properties to merge.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $patchJson = Json::encodeValue($properties);
        if ($patchJson === null) {
            return Result::invalidJsonFailure('Could not encode connections.properties_json as JSON: ' . json_last_error_msg());
        }

        return $this->sqliteStatementRunner->execute(
            "UPDATE connections
                SET properties_json = json_patch(
                        CASE WHEN json_valid(properties_json) THEN properties_json ELSE '{}' END,
                        :properties_json
                    ),
                    updated_at = CURRENT_TIMESTAMP
              WHERE id = :id
                AND deleted_at IS NULL
                AND properties_json <> json_patch(
                        CASE WHEN json_valid(properties_json) THEN properties_json ELSE '{}' END,
                        :properties_json
                    )",
            [
                ':id' => [$connectionId, SQLITE3_INTEGER],
                ':properties_json' => [$patchJson, SQLITE3_TEXT],
            ],
            'mergeProperties',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Stores the id a media server answers with. The first time it differs from the stored one,
     * the stored one is kept as the server the app's data came from, until the data is cleared
     * or kept on purpose. A connection that answers as that server again drops it, and one that
     * holds no title yet keeps none.
     *
     * @return Result<int> number of changed connection rows
     */
    public function recordServerId(int $connectionId, ConnectionProperty $property, string $serverId): Result
    {
        $found = $this->sqliteStatementRunner->fetchOne(
            'SELECT properties_json FROM connections WHERE id = :id AND deleted_at IS NULL',
            [':id' => [$connectionId, SQLITE3_INTEGER]],
            'recordServerId',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }
        $stored = Json::decodeArrayOrEmpty(RowCast::string($found->getValue()['properties_json'] ?? null));
        $known = Cast::toString($stored[$property->value] ?? '');
        $changedFrom = Cast::toString($stored[ConnectionProperty::ServerChangedFrom->value] ?? '');
        $patch = [$property->value => $serverId];
        if ($changedFrom === $serverId) {
            $patch[ConnectionProperty::ServerChangedFrom->value] = null;
        } elseif ($changedFrom === '' && $known !== '' && $known !== $serverId) {
            $holds = $this->sqliteStatementRunner->fetchScalarInt(
                'SELECT EXISTS (SELECT 1 FROM mediaserver_titles WHERE connection_id = :id)',
                [':id' => [$connectionId, SQLITE3_INTEGER]],
                'recordServerId data',
                LogCategory::forClass(self::class),
            );
            if ($holds->isFailure()) {
                return $holds;
            }
            if ($holds->getValue() > 0) {
                $patch[ConnectionProperty::ServerChangedFrom->value] = $known;
            }
        }

        return $this->mergeProperties($connectionId, $patch);
    }

    /**
     * The id of the server a connection's stored data came from while the connection answers as
     * another one, or '' when it does not. A connection that holds no title answers ''.
     *
     * @return Result<string>
     */
    public function serverChangedFrom(int $connectionId): Result
    {
        $found = $this->sqliteStatementRunner->fetchOne(
            'SELECT COALESCE(json_extract(properties_json, :path), \'\') AS changed_from,
                    EXISTS (SELECT 1 FROM mediaserver_titles t WHERE t.connection_id = connections.id) AS holds
               FROM connections
              WHERE id = :id AND deleted_at IS NULL AND json_valid(properties_json)',
            [
                ':id' => [$connectionId, SQLITE3_INTEGER],
                ':path' => ['$."' . ConnectionProperty::ServerChangedFrom->value . '"', SQLITE3_TEXT],
            ],
            'serverChangedFrom',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue() ?? [];
        $from = RowCast::int($row['holds'] ?? null) > 0 ? RowCast::string($row['changed_from'] ?? null) : '';

        return Result::successWithString($from, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The config keys of the live connections that answer as another server than the one their
     * stored data came from.
     *
     * @return Result<list<string>>
     */
    public function serverChangedKeys(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT config_key FROM connections
              WHERE deleted_at IS NULL AND json_valid(properties_json)
                AND COALESCE(json_extract(properties_json, :path), \'\') <> \'\'
                AND EXISTS (SELECT 1 FROM mediaserver_titles t WHERE t.connection_id = connections.id)',
            [':path' => ['$."' . ConnectionProperty::ServerChangedFrom->value . '"', SQLITE3_TEXT]],
            'serverChangedKeys',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): string => RowCast::string($row['config_key'] ?? null), $rows->getValue()), 'Changed servers read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The id each live media server connection's server answered with when it was last asked,
     * by config key, for the connections that have recorded one. Plex records its machine
     * identifier and Jellyfin and Emby their server id, and a connection holds the one of its type.
     *
     * @return Result<array<string, string>>
     */
    public function serverIdsByConfigKey(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT config_key, COALESCE(NULLIF(json_extract(properties_json, :plex), ''), NULLIF(json_extract(properties_json, :other), ''), '') AS server_id
               FROM connections WHERE deleted_at IS NULL AND json_valid(properties_json)",
            [
                ':plex'  => ['$."' . ConnectionProperty::PlexMachineIdentifier->value . '"', SQLITE3_TEXT],
                ':other' => ['$."' . ConnectionProperty::MediaServerId->value . '"', SQLITE3_TEXT],
            ],
            'serverIdsByConfigKey',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $ids = [];
        foreach ($rows->getValue() as $row) {
            $serverId = trim(RowCast::string($row['server_id'] ?? null));
            if ($serverId !== '') {
                $ids[RowCast::string($row['config_key'] ?? null)] = $serverId;
            }
        }

        return Result::successWithArray($ids, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<string, FolderWatchStatus>> */
    public function folderWatchStatuses(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT config_key, json_extract(properties_json, '$.watches_folders') AS watches_folders
               FROM connections WHERE deleted_at IS NULL",
            [],
            'folderWatchStatuses',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $statuses = [];
        foreach ($rows->getValue() as $row) {
            $statuses[RowCast::string($row['config_key'])] = FolderWatchStatus::tryFrom(RowCast::string($row['watches_folders']))
                ?? FolderWatchStatus::Unknown;
        }
        return Result::successWithArray($statuses);
    }

    /**
     * A property's value by the config key of each connection that holds it. A list is decoded.
     *
     * @return Result<array<string, mixed>>
     */
    public function propertyByConfigKey(ConnectionProperty $property): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT config_key, properties_json -> :path AS held FROM connections WHERE deleted_at IS NULL AND json_valid(properties_json) AND json_extract(properties_json, :path) IS NOT NULL',
            [':path' => ['$."' . $property->value . '"', SQLITE3_TEXT]],
            'propertyByConfigKey',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $held = [];
        foreach ($rows->getValue() as $row) {
            $held[RowCast::string($row['config_key'] ?? null)] = Json::decodeValue(RowCast::string($row['held'] ?? null), $problem);
        }

        return Result::successWithArray($held, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Returns all active connections from the database.
     *
     * @return Result<list<array{
     *     id: int, config_key: string, name: string, type: string, enabled: bool,
     *     address: string, port: int, ssl: bool, base_url: string, api_key: string, web_url: string
     * }>>
     */
    public function listConnections(): Result
    {
        $this->logger->debug('listConnections', LogCategory::forClass(self::class));

        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, config_key, name, type, enabled, address, port, ssl, base_url, api_key, web_url
               FROM connections
              WHERE deleted_at IS NULL
              ORDER BY name COLLATE NOCASE ASC',
            [],
            'listConnections',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            $rows[] = [
                'id'         => RowCast::int($row['id']),
                'config_key' => RowCast::string($row['config_key']),
                'name'       => RowCast::string($row['name']),
                'type'       => RowCast::string($row['type']),
                'enabled'    => RowCast::bool($row['enabled']),
                'address'    => RowCast::string($row['address']),
                'port'       => RowCast::int($row['port']),
                'ssl'        => RowCast::bool($row['ssl']),
                'base_url'   => RowCast::string($row['base_url']),
                'api_key'    => RowCast::string($row['api_key']),
                'web_url'    => RowCast::string($row['web_url']),
            ];
        }

        return Result::successWithArray($rows, 'Connections loaded.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Replaces the path mappings of the connection under `$configKey` in one statement, so a
     * save of the connection that commits meanwhile keeps every other setting it wrote.
     *
     * @param list<array{remote: string, local: string}> $mappings
     * @return Result<bool> False when no connection that is in use has the key.
     */
    public function replacePathMappings(string $configKey, array $mappings): Result
    {
        $encoded = Json::encodeValue($mappings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === null) {
            return Result::invalidJsonFailure('Failed encoding the path mappings.')->withCategory(LogCategory::forClass(self::class));
        }
        $sql = $mappings === []
            ? "UPDATE connections SET settings_json = json_remove(CASE WHEN json_valid(settings_json) THEN settings_json ELSE '{}' END, '$.path_mappings')
                WHERE config_key = :config_key AND deleted_at IS NULL"
            : "UPDATE connections SET settings_json = json_set(CASE WHEN json_valid(settings_json) THEN settings_json ELSE '{}' END, '$.path_mappings', json(:mappings))
                WHERE config_key = :config_key AND deleted_at IS NULL";
        $params = [':config_key' => [$configKey, SQLITE3_TEXT]];
        if ($mappings !== []) {
            $params[':mappings'] = [$encoded, SQLITE3_TEXT];
        }
        $updated = $this->sqliteStatementRunner->execute($sql, $params, __METHOD__);
        if ($updated->isFailure()) {
            return $updated;
        }

        return Result::successWithBool($updated->getValue() > 0, 'Path mappings saved.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Insert or update a single connection row, returning its database id, the id of the
     * connection the upsert turned off because its key names another service now, or 0, and
     * whether the key changed hands.
     *
     * A failing SELECT, INSERT or UPDATE comes back as the originating failure, so the
     * caller can roll the transaction back. A broken query is never read as "not found"
     * and re-inserted.
     *
     * @return Result<array{id: int, kept: int, retyped: bool}>
     */
    private function upsertConnection(Connection $connection, string $configKey, int $position): Result
    {
        $settings = StoredLibrariesAndConnections::settingsJson($connection->toConfigArray(), StoredLibrariesAndConnections::CONNECTION_COLUMNS);
        $name = trim($connection->name);
        if ($name === '') {
            $name = $configKey;
        }
        $type = strtolower(trim($connection->type));
        $enabled = (int) $connection->enabled;
        $ssl = (int) $connection->ssl;

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            self::SELECT_BY_KEY,
            [':config_key' => [$configKey, SQLITE3_TEXT]],
            'upsertConnection select',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        $kept = 0;
        $existingType = strtolower(trim(RowCast::string($row['type'] ?? '')));
        $retyped = $existingType !== '' && $existingType !== $type;
        if ($row !== null && $retyped) {
            $changed = $this->changeType($row, $configKey, $existingType, $type);
            if ($changed->isFailure()) {
                return $changed;
            }
            ['row' => $row, 'kept' => $kept] = $changed->getValue();
        }

        if ($row !== null) {
            $id = RowCast::int($row['id']);

            // A deletion took the data, or a task is taking it, and the key is added again as
            // another service under the same numeric id. The satellites stamp `service` per row
            // and their sweeps are connection-scoped, so a row left of the old type would be
            // immortal. A tag, custom format, or tag link keyed by a remote id would name
            // something in another app. They are purged now, before the row flips.
            $existingType = strtolower(trim(RowCast::string($row['type'] ?? '')));
            if ($existingType !== '' && $existingType !== $type) {
                $this->logger->warning('Connection ' . $configKey . ' (id ' . $id
                    . ') changed type ' . $existingType . ' -> ' . $type . '; purging its media-server and media manager satellite rows, its media manager tags and custom formats, and its tag links, skips, and sync settings.', LogCategory::forClass(self::class));
                $purgeResult = $this->typeChangePurge->purgeConnection($id);
                if ($purgeResult->isFailure()) {
                    return Result::databaseFailure($purgeResult->getMessage());
                }
            }
            $updateResult = $this->sqliteStatementRunner->execute(
                /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
                'UPDATE connections SET name = :name, type = :type, enabled = :enabled, address = :address,
                     port = :port, ssl = :ssl, base_url = :base_url, api_key = :api_key, web_url = :web_url,
                     settings_json = :settings_json, position = :position,
                     properties_json = CASE WHEN json_valid(properties_json) THEN json_remove(properties_json, :missing_path) ELSE properties_json END,
                     episodes_unread_since = CASE WHEN :enabled = 1 AND NOT ' . ConnectionInUseSql::row('connections') . ' THEN CURRENT_TIMESTAMP ELSE episodes_unread_since END,
                     deleted_at = NULL, updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id',
                [
                    ':missing_path' => [MissingConnectionSql::PATH, SQLITE3_TEXT],
                    ':id'       => [$id, SQLITE3_INTEGER],
                    ':name'     => [$name, SQLITE3_TEXT],
                    ':type'     => [$type, SQLITE3_TEXT],
                    ':enabled'  => [$enabled, SQLITE3_INTEGER],
                    ':address'  => [trim($connection->address), SQLITE3_TEXT],
                    ':port'     => [$connection->port, SQLITE3_INTEGER],
                    ':ssl'      => [$ssl, SQLITE3_INTEGER],
                    ':base_url' => [trim($connection->baseUrl), SQLITE3_TEXT],
                    ':api_key'  => [trim($connection->apiKey), SQLITE3_TEXT],
                    ':web_url'  => [trim($connection->webUrl), SQLITE3_TEXT],
                    ':settings_json' => [$settings, SQLITE3_TEXT],
                    ':position' => [$position, SQLITE3_INTEGER],
                ],
                'upsertConnection update',
                LogCategory::forClass(self::class),
            );
            if ($updateResult->isFailure()) {
                return $updateResult;
            }

            return self::upserted($id, $kept, $retyped);
        }

        $insertResult = $this->sqliteStatementRunner->execute(
            'INSERT INTO connections (config_key, name, type, enabled, address, port, ssl, base_url, api_key, web_url, settings_json, position, deleted_at, created_at, updated_at)
             VALUES (:config_key, :name, :type, :enabled, :address, :port, :ssl, :base_url, :api_key, :web_url, :settings_json, :position, NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
            [
                ':config_key' => [$configKey, SQLITE3_TEXT],
                ':name'       => [$name, SQLITE3_TEXT],
                ':type'       => [$type, SQLITE3_TEXT],
                ':enabled'    => [$enabled, SQLITE3_INTEGER],
                ':address'    => [trim($connection->address), SQLITE3_TEXT],
                ':port'       => [$connection->port, SQLITE3_INTEGER],
                ':ssl'        => [$ssl, SQLITE3_INTEGER],
                ':base_url'   => [trim($connection->baseUrl), SQLITE3_TEXT],
                ':api_key'    => [trim($connection->apiKey), SQLITE3_TEXT],
                ':web_url'    => [trim($connection->webUrl), SQLITE3_TEXT],
                ':settings_json' => [$settings, SQLITE3_TEXT],
                ':position'   => [$position, SQLITE3_INTEGER],
            ],
            'upsertConnection insert',
            LogCategory::forClass(self::class),
        );
        if ($insertResult->isFailure()) {
            return $insertResult;
        }

        return self::upserted((int) $this->db->lastInsertRowID(), $kept, $retyped);
    }

    /** @return Result<array{id: int, kept: int, retyped: bool}> */
    private static function upserted(int $id, int $kept, bool $retyped): Result
    {
        return Result::successWithArray(['id' => $id, 'kept' => $kept, 'retyped' => $retyped], 'Connection upserted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Makes room for a key that names another service than its row holds.
     *
     * The UI refuses to change a connection's type, so a row gets here through an import of a
     * document or of a backup, which nobody asked about its data. A row in use gives up the key and
     * stays a connection Settings lists, turned off and with its data, under a key of its own, and
     * {@see ConnectionProperty::KeptFrom} remembers the key it had, so an import that names the old
     * service with the key again gives the key back to that row. The new service takes the row an
     * earlier import kept for it that way, or else a row of its own. A row a deletion cleared keeps
     * the key unless such a kept row takes it, and the caller purges it.
     *
     * @param array<string, mixed> $row the key's row
     * @return Result<array{row: array<string, mixed>|null, kept: int}> the row the new service
     *         takes, and the id of the row turned off, or 0
     */
    private function changeType(array $row, string $configKey, string $fromType, string $toType): Result
    {
        $heldResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id, name, type, deleted_at, 0 AS is_missing FROM connections
              WHERE type = :type AND deleted_at IS NULL AND json_valid(properties_json)
                AND json_extract(properties_json, :kept_path) = :config_key
              ORDER BY id',
            [':type' => [$toType, SQLITE3_TEXT], ':kept_path' => [self::KEPT_FROM_PATH, SQLITE3_TEXT], ':config_key' => [$configKey, SQLITE3_TEXT]],
            'changeType held',
            LogCategory::forClass(self::class),
        );
        if ($heldResult->isFailure()) {
            return $heldResult;
        }
        $held = $heldResult->getValue();
        $live = $row['deleted_at'] === null || RowCast::bool($row['is_missing'] ?? null);
        if (!$live && $held === null) {
            return Result::successWithArray(['row' => $row, 'kept' => 0], 'The connection was deleted before.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $id = RowCast::int($row['id']);
        $freeKey = $this->freeKey($configKey, $fromType);
        if ($freeKey->isFailure()) {
            return $freeKey;
        }
        $moved = $live
            ? $this->keepTurnedOff($id, $freeKey->getValue(), $configKey)
            : $this->sqliteStatementRunner->execute(
                'UPDATE connections SET config_key = :config_key, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
                [':config_key' => [$freeKey->getValue(), SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
                'changeType deleted key',
                LogCategory::forClass(self::class),
            );
        if ($moved->isFailure()) {
            return Result::databaseFailure($moved->getMessage());
        }
        if ($held !== null) {
            $given = $this->sqliteStatementRunner->execute(
                'UPDATE connections SET config_key = :config_key, properties_json = json_remove(properties_json, :kept_path), updated_at = CURRENT_TIMESTAMP WHERE id = :id',
                [':config_key' => [$configKey, SQLITE3_TEXT], ':kept_path' => [self::KEPT_FROM_PATH, SQLITE3_TEXT], ':id' => [RowCast::int($held['id'] ?? null), SQLITE3_INTEGER]],
                'changeType key given back',
                LogCategory::forClass(self::class),
            );
            if ($given->isFailure()) {
                return Result::databaseFailure($given->getMessage());
            }
        }
        // What the app remembers under the key alone belonged to the other service, so the new
        // one starts without it.
        foreach (self::KEYED_READS as $sql) {
            /* sql-identifier: each statement is a literal of this class, and its value is bound */
            $forgotten = $this->sqliteStatementRunner->execute($sql, [':config_key' => [$configKey, SQLITE3_TEXT]], 'changeType reads', LogCategory::forClass(self::class));
            if ($forgotten->isFailure()) {
                return Result::databaseFailure($forgotten->getMessage());
            }
        }
        $this->logger->warning('Connection ' . $configKey . ' changed type ' . $fromType . ' -> ' . $toType
            . '. The ' . $fromType . ' connection is kept, turned off and with its data, as ' . $freeKey->getValue() . '.', LogCategory::forClass(self::class));

        return Result::successWithArray(['row' => $held, 'kept' => $live ? $id : 0], 'The key names another service.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Brings back, turned off and with its data, every connection that a version before the
     * database was the one store of the connections took out of use without showing it: one marked
     * missing from config.json, and one whose key another service took, which went by its key and
     * its type joined with {@see RETIRED_KEY_SEPARATOR}. A connection a person deleted, or whose data
     * a person cleared, stays as it is.
     *
     * Each takes a key of its own and a name no other connection's folds to, so Settings lists it
     * and Delete Connection removes it, and one whose key another service took remembers that key in
     * {@see ConnectionProperty::KeptFrom}, so a later import that names the key with its type gives
     * the key back to it.
     *
     * @return Result<list<array{from: string, as: string}>> each connection brought back, by the
     *         name it had and the name Settings lists it by
     */
    public function bringBackHidden(): Result
    {
        /** @var Result<mixed>|null $failure */
        $failure = null;
        $named = [];
        $done = $this->sqliteTransactionRunner->runImmediate(
            function () use (&$failure, &$named): bool {
                /* sql-identifier: MissingConnectionSql returns literals */
                $rows = $this->sqliteStatementRunner->fetchAll(
                    'SELECT id, config_key, type FROM connections c
                      WHERE ' . MissingConnectionSql::isMissing('c') . " OR (c.deleted_at IS NULL AND instr(c.config_key, '" . self::RETIRED_KEY_SEPARATOR . "') > 0)
                      ORDER BY id",
                    [],
                    'hidden connections',
                    LogCategory::forClass(self::class),
                );
                if ($rows->isFailure()) {
                    $failure = $rows;

                    return false;
                }
                $ids = [];
                foreach ($rows->getValue() as $row) {
                    $key = RowCast::string($row['config_key'] ?? null);
                    $at = strpos($key, self::RETIRED_KEY_SEPARATOR);
                    $from = $at === false ? null : substr($key, 0, $at);
                    $newKey = $from === null ? Result::successWithString($key) : $this->freeKey($from, RowCast::string($row['type'] ?? null));
                    $kept = $newKey->isFailure() ? $newKey : $this->keepTurnedOff(RowCast::int($row['id'] ?? null), $newKey->getValue(), $from);
                    if ($kept->isFailure()) {
                        $failure = $kept;

                        return false;
                    }
                    $ids[] = RowCast::int($row['id'] ?? null);
                }
                $names = $this->nameKept($ids);
                if ($names->isFailure()) {
                    $failure = $names;

                    return false;
                }
                $named = $names->getValue();

                return true;
            },
            'ConnectionRepository bring back hidden connections',
        );
        if ($failure !== null) {
            return $failure;
        }
        if ($done !== true) {
            return Result::databaseFailure('The connections an earlier version took out of use could not be brought back.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($named, 'Hidden connections brought back.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Keeps a connection as one Settings lists, live and turned off, under `$configKey`, with its
     * mark of an earlier version taken off, and with the key it had before another service took
     * it when `$keptFrom` names one.
     *
     * @return Result<int>
     */
    private function keepTurnedOff(int $id, string $configKey, ?string $keptFrom): Result
    {
        return $this->sqliteStatementRunner->execute(
            "UPDATE connections SET config_key = :config_key, enabled = 0, deleted_at = NULL, updated_at = CURRENT_TIMESTAMP,
                    properties_json = CASE WHEN :kept_from IS NULL
                        THEN json_remove(CASE WHEN json_valid(properties_json) THEN properties_json ELSE '{}' END, :missing_path)
                        ELSE json_set(json_remove(CASE WHEN json_valid(properties_json) THEN properties_json ELSE '{}' END, :missing_path), :kept_path, :kept_from) END
              WHERE id = :id",
            [
                ':config_key' => [$configKey, SQLITE3_TEXT],
                ':kept_from' => [$keptFrom, $keptFrom === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':missing_path' => [MissingConnectionSql::PATH, SQLITE3_TEXT],
                ':kept_path' => [self::KEPT_FROM_PATH, SQLITE3_TEXT],
                ':id' => [$id, SQLITE3_INTEGER],
            ],
            'keep a connection turned off',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * A key no connection row holds, deleted rows included, made of `$configKey` and `$type`:
     * `plex_a-plex`, then `plex_a-plex-2` and on.
     *
     * @return Result<string>
     */
    private function freeKey(string $configKey, string $type): Result
    {
        $base = ConfigNormalizer::sanitizeKey($configKey . '-' . $type);
        for ($n = 1; ; $n++) {
            $candidate = $n === 1 ? $base : $base . '-' . $n;
            $taken = $this->sqliteStatementRunner->fetchOne(
                'SELECT 1 AS taken FROM connections WHERE config_key = :config_key',
                [':config_key' => [$candidate, SQLITE3_TEXT]],
                'free connection key',
                LogCategory::forClass(self::class),
            );
            if ($taken->isFailure()) {
                return $taken;
            }
            if ($taken->getValue() === null) {
                return Result::successWithString($candidate, 'Free connection key found.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * Gives each connection `$ids` names a name that no other connection's name or key folds to,
     * as the Connections page asks of a name a person saves, so the page saves either connection
     * later: its own name where it is free, or else its name followed by its type, as in
     * "Plex A (Plex)", then "Plex A (Plex 2)" and on.
     *
     * @param list<int> $ids
     * @return Result<list<array{from: string, as: string}>> by the name each had and the name it has
     */
    private function nameKept(array $ids): Result
    {
        if ($ids === []) {
            return Result::successWithArray([], 'No connection was kept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, config_key, name, type, deleted_at FROM connections ORDER BY id',
            [],
            'connection names',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        /** @var array<int, array{key: string, name: string, type: string, live: bool}> $all */
        $all = [];
        foreach ($rows->getValue() as $row) {
            $type = RowCast::string($row['type'] ?? null);
            $all[RowCast::int($row['id'] ?? null)] = [
                'key' => RowCast::string($row['config_key'] ?? null),
                'name' => ConnectionTypeCatalog::displayName(RowCast::string($row['name'] ?? null), $type),
                'type' => $type,
                'live' => $row['deleted_at'] === null,
            ];
        }
        $named = [];
        foreach ($ids as $id) {
            $self = $all[$id] ?? null;
            if ($self === null) {
                continue;
            }
            $taken = [];
            foreach ($all as $otherId => $other) {
                if ($otherId === $id) {
                    continue;
                }
                $taken[Connection::foldName($other['key'])] = true;
                if ($other['live']) {
                    $taken[Connection::foldName($other['name'])] = true;
                }
            }
            $label = ConnectionTypeCatalog::label($self['type']);
            $name = $self['name'];
            for ($n = 1; isset($taken[Connection::foldName($name)]); $n++) {
                $name = $self['name'] . ' (' . $label . ($n === 1 ? '' : ' ' . $n) . ')';
            }
            if ($name !== $self['name']) {
                $renamed = $this->sqliteStatementRunner->execute(
                    'UPDATE connections SET name = :name, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
                    [':name' => [$name, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
                    'name a kept connection',
                    LogCategory::forClass(self::class),
                );
                if ($renamed->isFailure()) {
                    return $renamed;
                }
            }
            $named[] = ['from' => $self['name'], 'as' => $name];
            $all[$id]['name'] = $name;
        }

        return Result::successWithArray($named, 'Kept connections named.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Soft-deletes the named connections that are not in the active set and owes each a clear of
     * its data, in the same transaction. One that went missing before is deleted too.
     *
     * @param list<int> $activeIds
     * @param list<string> $deletedKeys
     * @return Result<null>
     */
    private function deleteConnections(array $activeIds, array $deletedKeys): Result
    {
        if ($deletedKeys === []) {
            /** @var Result<null> */
            return Result::success('No connection is deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $allocator = new SqlPlaceholderAllocator();
        $named = SqlFragment::inList('config_key', $deletedKeys, $allocator);
        $gone = self::notIn($activeIds, $allocator);
        /* sql-identifier: MissingConnectionSql returns literals, and the fragments bind their values */
        $deleted = $this->sqliteStatementRunner->executeReturning(
            'UPDATE connections SET deleted_at = COALESCE(deleted_at, CURRENT_TIMESTAMP), updated_at = CURRENT_TIMESTAMP
              WHERE ' . $named->sql . $gone->sql . ' AND ' . MissingConnectionSql::keepsData('connections') . ' RETURNING id',
            [...$named->bindings, ...$gone->bindings],
            'syncFromConfig delete',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }
        foreach ($deleted->getValue() as $row) {
            $owed = $this->dataClears->owe(RowCast::int($row['id']), ConnectionDataClearReason::Deleted);
            if ($owed->isFailure()) {
                return $owed;
            }
        }

        /** @var Result<null> */
        return Result::success('Connections deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @param list<int> $activeIds */
    private static function notIn(array $activeIds, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        if ($activeIds === []) {
            return new SqlFragment('');
        }
        $in = SqlFragment::placeholders(array_values(array_unique($activeIds)), $allocator, SQLITE3_INTEGER);

        return new SqlFragment(' AND id NOT IN (' . $in->sql . ')', $in->bindings);
    }
}
