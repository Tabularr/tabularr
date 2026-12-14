<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Connections\Registry\ConnectionInUseSql;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\HeldTagLink;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Remote\ServarrTagKey;
use App\Library\TitleTags\State\TitleTagSends;
use App\MediaServer\MediaServerService;

/**
 * Stores, pulls and pushes the links between local tags and the tags of Servarr and Plex connections.
 *
 * A mapping is one remote tag on one connection. `sonarr`, `radarr` and `lidarr` share one
 * physical satellite, the `tags_json` column of `mediamanager_titles`, and `plex` reads
 * `mediaserver_titles.labels_json`, which Jellyfin and Emby rows share. The connection's type
 * picks the satellite and its id picks the rows, because Sonarr's tag 5 and Radarr's tag 5 are
 * unrelated tags, and so are tag 5 on two Sonarr instances. The provider a caller names is the
 * connection's type, and it is checked against the connection rather than stored.
 */
final class TitleTagIntegrationService
{
    private readonly SqliteStatementRunner $runner;

    private readonly SqliteConnection $db;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly TitleTagSends $sends,
        private readonly RemoteTagGatewayRegistry $gateways,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Connection types a mapping provider can be scoped to.
     *
     * @return list<string>
     */
    public function connectionTypesFor(string $provider): array
    {
        return in_array($provider, $this->providers(), true) ? [$provider] : [];
    }

    /**
     * Every registered title tag provider, in catalog order.
     *
     * @return list<string>
     */
    public function providers(): array
    {
        $providers = [];
        foreach (ConnectionTypes::all() as $descriptor) {
            if ($this->gateways->forType($descriptor->type) !== null) {
                $providers[] = $descriptor->type;
            }
        }

        return $providers;
    }

    /**
     * Every mapping, with the local tag it points at, its connection's type as `provider`, and
     * whether its remote tag still exists.
     *
     * `remote_missing` is derived from the catalog tables rather than stored, so it cannot go
     * stale and is as current as the last refresh. It reads 1 only when the connection's
     * catalog has been indexed, so a never-synced connection shows nothing rather than every
     * mapping broken. `app_name` is the name a Sonarr, Radarr, or Lidarr catalog now shows for a
     * held link, and NULL for every other.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function listMappings(): Result
    {
        $mediaServerLiterals = implode(', ', array_map(
            static fn(MediaServerService $service): string => $service->sqlLiteral(),
            MediaServerService::cases(),
        ));

        /* sql-identifier: the provider list is every MediaServerService case, spelled by the enum's own sqlLiteral(), and HeldTagLink's held test takes a literal alias */
        return $this->runner->fetchAll(
            "SELECT m.*, c.type AS provider, t.label AS tag_label, t.tag_key, c.name AS connection_name,
                    CASE
                        WHEN c.type IN ({$mediaServerLiterals}) THEN
                            CASE WHEN NOT EXISTS (
                                    SELECT 1 FROM mediaserver_labels ml WHERE ml.connection_id = m.connection_id)
                                 THEN 0
                                 WHEN EXISTS (
                                    SELECT 1 FROM mediaserver_labels ml
                                     WHERE ml.connection_id = m.connection_id
                                       AND (UNICODE_LOWER(ml.name) = UNICODE_LOWER(m.remote_key)
                                            OR ml.remote_tag_id = m.remote_key))
                                 THEN 0 ELSE 1 END
                        ELSE
                            CASE WHEN NOT EXISTS (
                                    SELECT 1 FROM mediamanager_tags st WHERE st.connection_id = m.connection_id)
                                 THEN 0
                                 WHEN EXISTS (
                                    SELECT 1 FROM mediamanager_tags st
                                     WHERE st.connection_id = m.connection_id
                                       AND CASE WHEN " . ServarrTagKey::isNumberSql('m.remote_key') . "
                                                THEN st.remote_tag_id = m.remote_key
                                                ELSE UNICODE_LOWER(st.name) = UNICODE_LOWER(" . ServarrTagKey::nameSql('m.remote_key') . ") END)
                                 THEN 0 ELSE 1 END
                    END AS remote_missing,
                    " . HeldTagLink::columnsSql('m') . "
               FROM tag_mappings m
               JOIN tags t ON t.id = m.tag_id
               JOIN connections c ON c.id = m.connection_id
              ORDER BY c.type, c.name, m.remote_name, t.label_normalized",
            [],
            'listMappings',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The connections a mapping can be scoped to, which is every type any provider can read.
     * Lidarr belongs here because it writes `mediamanager_titles.tags_json` as Sonarr and Radarr do.
     * Jellyfin and Emby do not, because their tags are scraped keywords.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function listConnections(): Result
    {
        $types = $this->providers();
        $placeholders = [];
        $bindings = [];
        $index = 0;
        foreach ($types as $type) {
            $placeholder = ':type' . $index++;
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = [$type, SQLITE3_TEXT];
        }

        /* sql-identifier: placeholders are generated from the provider count and every type is bound */
        return $this->runner->fetchAll(
            'SELECT id, name, type FROM connections
              WHERE ' . ConnectionInUseSql::row('connections') . ' AND type IN (' . implode(', ', $placeholders) . ')
              ORDER BY type, name',
            $bindings,
            'listConnections',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every remote tag and label this installation has indexed, as pick-list rows for the
     * mapping editor.
     *
     * `mediamanager_titles.tags_json` stores Servarr's numeric tag ids rather than labels, so a mapping
     * typed as a label matches nothing and reports no error, because no title carrying the tag
     * is a legitimate answer. The picker writes the id the satellite holds. A media-server
     * label is stored by name, so those rows carry the name as their key.
     *
     * `mediamanager_tags` and `mediaserver_labels` are both per connection, and each row's
     * `service` is the provider, so a Sonarr row belongs to the `sonarr` provider rather than a
     * pooled one, which keeps the picker from offering all three instances' tags at once.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function listRemoteTagOptions(): Result
    {
        return $this->runner->fetchAll(
            "SELECT service AS provider, service, connection_id,
                    remote_tag_id AS remote_key, name AS remote_name
               FROM mediamanager_tags
              UNION ALL
             SELECT service AS provider, service, connection_id,
                    name AS remote_key, name AS remote_name
               FROM mediaserver_labels
              ORDER BY provider, service, remote_name COLLATE NOCASE",
            [],
            'listRemoteTagOptions',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    public function saveMapping(
        ?int $id,
        string $provider,
        string $direction,
        int $connectionId,
        string $remoteKey,
        int $tagId,
        bool $enabled,
    ): Result {
        $provider = strtolower(trim($provider));
        $direction = strtolower(trim($direction));
        $remoteKey = trim($remoteKey);
        $shape = $this->validateMappingShape($provider, $direction, $remoteKey, $connectionId);
        if ($shape->isFailure()) {
            return $shape;
        }
        if ($tagId <= 0) {
            return Result::invalidArgumentFailure('Choose a provider, direction, remote tag or label, and local tag.');
        }

        $outcome = $this->mediaWriteTransaction->run(fn(): Result => $this->persistMapping(
            $id,
            $provider,
            $direction,
            $connectionId,
            $remoteKey,
            $tagId,
            $enabled,
        ));

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The tag mapping save transaction failed.');
    }

    /**
     * Everything a mapping satisfies before anything is written.
     *
     * @return Result<bool>
     */
    private function validateMappingShape(
        string $provider,
        string $direction,
        string $remoteKey,
        int $connectionId,
    ): Result {
        if (!in_array($provider, $this->providers(), true)
            || !in_array($direction, ['inbound', 'outbound', 'bidirectional'], true)
            || $remoteKey === ''
        ) {
            return Result::invalidArgumentFailure('Choose a provider, direction, remote tag or label, and local tag.');
        }

        return $this->validateConnectionScope($provider, $connectionId);
    }

    /**
     * The insert or update itself, inside the transaction `saveMapping()` opens.
     *
     * A remote tag has one mapping per connection, so a save that would give it a second is
     * refused by name rather than by the unique index. `remote_name` is the app's own name for
     * the tag, read from the connection's catalog.
     *
     * @return Result<int>
     */
    private function persistMapping(
        ?int $id,
        string $provider,
        string $direction,
        int $connectionId,
        string $remoteKey,
        int $tagId,
        bool $enabled,
    ): Result {
        $canonical = $this->canonicalRemoteKey($provider, $connectionId, $remoteKey);
        if ($canonical->isFailure()) {
            return $canonical;
        }
        $remoteKey = $canonical->getValue();
        $holder = $this->mappingIdFor($connectionId, $remoteKey);
        if ($holder->isFailure()) {
            return $holder;
        }
        if ($holder->getValue() > 0 && $holder->getValue() !== $id) {
            return Result::invalidArgumentFailure('This remote tag already has a mapping on that connection. Edit that mapping instead.');
        }
        $remoteName = $this->remoteNameFor($provider, $connectionId, $remoteKey);
        if ($remoteName->isFailure()) {
            return $remoteName;
        }

        $now = DbClock::now();
        $bindings = [
            ':direction' => [$direction, SQLITE3_TEXT],
            ':connection_id' => [$connectionId, SQLITE3_INTEGER],
            ':remote_key' => [$remoteKey, SQLITE3_TEXT],
            ':remote_name' => [$remoteName->getValue(), SQLITE3_TEXT],
            ':tag_id' => [$tagId, SQLITE3_INTEGER],
            ':enabled' => [$enabled ? 1 : 0, SQLITE3_INTEGER],
            ':updated_at' => [$now, SQLITE3_TEXT],
        ];
        if ($id === null) {
            $bindings[':created_at'] = [$now, SQLITE3_TEXT];
            return $this->runner->execute(
                'INSERT INTO tag_mappings
                    (direction, connection_id, remote_key, remote_name, tag_id,
                     enabled, created_at, updated_at)
                 VALUES (:direction, :connection_id, :remote_key, :remote_name,
                         :tag_id, :enabled, :created_at, :updated_at)',
                $bindings,
                'insert mapping',
                LogCategory::forClass(self::class),
            );
        }
        $existing = $this->runner->fetchOne(
            'SELECT direction, connection_id, remote_key, tag_id
               FROM tag_mappings WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'load mapping before update',
            LogCategory::forClass(self::class),
        );
        if ($existing->isFailure()) {
            return $existing;
        }
        $row = $existing->getValue();
        if ($row === null) {
            return Result::invalidArgumentFailure('The tag mapping no longer exists.');
        }

        // A mapping's assignments are derived from its direction, connection, remote key and
        // tag. Changing any of those retires what the mapping produced, because the next sync
        // reconciles the new identity and rows minted under the old one would linger. They are
        // dropped with the update, atomically.
        $identityChanged = RowCast::int($row['connection_id'] ?? null) !== $connectionId
            || UnicodeLower::lower(RowCast::string($row['remote_key'] ?? null)) !== UnicodeLower::lower($remoteKey)
            || RowCast::int($row['tag_id'] ?? null) !== $tagId;

        $bindings[':id'] = [$id, SQLITE3_INTEGER];
        if ($identityChanged) {
            // The link names another remote tag or another tag here now, so what it confirmed
            // and owes says nothing about the new pair, and its next read is a first read.
            $stale = $this->sends->forgetMapping($id);
            if ($stale->isFailure()) {
                return $stale;
            }
        }

        return $this->runner->execute(
            'UPDATE tag_mappings
                SET direction = :direction, connection_id = :connection_id,
                    remote_key = :remote_key, remote_name = :remote_name, tag_id = :tag_id,
                    enabled = :enabled, updated_at = :updated_at
              WHERE id = :id',
            $bindings,
            'update mapping',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Whether this provider may be scoped to this connection, and the reason when it may not.
     *
     * Every mapping names its connection. The editor offers only fitting connections, and the
     * endpoint is reachable without it, where a `sonarr` mapping scoped to a Radarr connection
     * would not fail and would sync zero titles forever.
     *
     * @return Result<bool>
     */
    private function validateConnectionScope(string $provider, int $connectionId): Result
    {
        if ($connectionId < 1) {
            return Result::invalidArgumentFailure('Choose the connection this tag belongs to.');
        }

        $scoped = $this->runner->fetchOne(
            'SELECT type FROM connections WHERE id = :id AND deleted_at IS NULL',
            [':id' => [$connectionId, SQLITE3_INTEGER]],
            'load mapping connection type',
            LogCategory::forClass(self::class),
        );
        if ($scoped->isFailure()) {
            return $scoped;
        }
        $connectionType = RowCast::string($scoped->getValue()['type'] ?? null);
        if ($connectionType === '') {
            return Result::invalidArgumentFailure('The selected connection no longer exists.');
        }
        if (!in_array($connectionType, $this->connectionTypesFor($provider), true)) {
            return Result::invalidArgumentFailure(sprintf(
                'A %s mapping cannot be scoped to a %s connection.',
                $provider,
                $connectionType,
            ));
        }

        return Result::successWithBool(true, 'Connection fits the provider.', LogLevel::Debug);
    }

    /**
     * The mapping that holds this remote tag on this connection, or 0.
     *
     * A remote tag has one mapping per connection whatever its direction or local tag, so this
     * is the single existence question. The editor's save, the remote-tag import and the
     * configuration-file import all ask it.
     *
     * @return Result<int>
     */
    public function mappingIdFor(int $connectionId, string $remoteKey): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT id FROM tag_mappings WHERE connection_id = :connection_id AND UNICODE_LOWER(remote_key) = UNICODE_LOWER(:remote_key)',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':remote_key' => [$remoteKey, SQLITE3_TEXT],
            ],
            'mapping for remote tag',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithInt(
            RowCast::int($row->getValue()['id'] ?? null),
            'Mapping for remote tag looked up.',
            LogLevel::Debug,
        );
    }

    /**
     * The key the connection's catalog holds a remote tag under, which a mapping stores.
     *
     * A Servarr tag is held by its id and a media-server label by its name, so a Servarr tag
     * typed by name, or a label given by its numeric id, is rewritten as V99 rewrote existing
     * links. Otherwise one remote tag could hold two mappings on one connection under its two
     * spellings. A key the catalog has not indexed is kept as given.
     *
     * @return Result<string>
     */
    public function canonicalRemoteKey(string $provider, int $connectionId, string $remoteKey): Result
    {
        // A Servarr tag number is its own key, and a name is looked up by the name alone, so a
        // name of digits is never taken for a tag number.
        $name = ServarrTagKey::nameOf($remoteKey);
        $sql = match (true) {
            MediaServerService::tryFrom($provider) !== null => 'SELECT name AS catalog_key FROM mediaserver_labels
                WHERE connection_id = :connection_id
                  AND (UNICODE_LOWER(name) = UNICODE_LOWER(:remote_key) OR remote_tag_id = :remote_key)
                ORDER BY UNICODE_LOWER(name) = UNICODE_LOWER(:remote_key) DESC, id',
            $name === null => 'SELECT remote_tag_id AS catalog_key FROM mediamanager_tags
                WHERE connection_id = :connection_id AND remote_tag_id = :remote_key',
            default => 'SELECT remote_tag_id AS catalog_key FROM mediamanager_tags
                WHERE connection_id = :connection_id AND UNICODE_LOWER(name) = UNICODE_LOWER(:remote_key) ORDER BY id',
        };
        $row = $this->runner->fetchOne(
            $sql,
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':remote_key' => [MediaServerService::tryFrom($provider) !== null ? $remoteKey : ($name ?? $remoteKey), SQLITE3_TEXT],
            ],
            'catalog key for remote tag',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $catalogKey = RowCast::string($row->getValue()['catalog_key'] ?? null);

        return Result::successWithString(
            $catalogKey !== '' ? $catalogKey : $remoteKey,
            'Remote tag key resolved.',
            LogLevel::Debug,
        );
    }

    /**
     * The app's own name for a remote tag on one connection, as a mapping stores it.
     *
     * A key the catalog has not indexed keeps its own text when it is a name, which a media
     * server key and a typed Servarr label are. A bare Servarr id names nothing, so it stores
     * no name.
     *
     * @return Result<string>
     */
    public function remoteNameFor(string $provider, int $connectionId, string $remoteKey): Result
    {
        $names = $this->remoteTagNames($provider, $connectionId);
        if ($names->isFailure()) {
            return $names;
        }
        $name = $names->getValue()[UnicodeLower::lower($remoteKey)] ?? null;
        if ($name === null) {
            $name = MediaServerService::tryFrom($provider) === null ? (ServarrTagKey::nameOf($remoteKey) ?? '') : $remoteKey;
        }

        return Result::successWithString($name, 'Remote tag name resolved.', LogLevel::Debug);
    }

    /**
     * Each remote key and the satellite's own name for it, for one provider.
     *
     * It is scoped the way the import dialog scopes its list, where every row is per
     * connection.
     *
     * @return Result<array<string, string>>
     */
    private function remoteTagNames(string $provider, ?int $connectionId): Result
    {
        $options = $this->listRemoteTagOptions();
        if ($options->isFailure()) {
            return $options;
        }

        $names = [];
        foreach ($options->getValue() as $option) {
            if (RowCast::string($option['provider'] ?? null) !== $provider) {
                continue;
            }
            $rowConnectionId = RowCast::nullableInt($option['connection_id'] ?? null);
            if ($connectionId !== null && $rowConnectionId !== null && $rowConnectionId !== $connectionId) {
                continue;
            }
            $key = UnicodeLower::lower(RowCast::string($option['remote_key'] ?? null));
            $label = RowCast::string($option['remote_name'] ?? null);
            if ($key === '' || isset($names[$key])) {
                continue;
            }
            $names[$key] = $label !== '' ? $label : $key;
        }

        return Result::successWithArray($names, 'Remote tag names loaded.', LogLevel::Debug);
    }

    /**
     * Inserts a link for one remote tag and hands back its id, inside the caller's transaction.
     *
     * A Unicode key lookup confirms that no link holds this key on the connection. A
     * duplicate returns a failure so the caller's transaction can roll back. The id is
     * returned because the sweep after an import or a sync is scoped to the links it made.
     *
     * @return Result<int> the new link's id
     */
    public function insertLink(
        int $connectionId,
        string $remoteKey,
        string $remoteName,
        int $tagId,
        string $direction,
    ): Result {
        $holder = $this->mappingIdFor($connectionId, $remoteKey);
        if ($holder->isFailure()) {
            return $holder;
        }
        if ($holder->getValue() > 0) {
            return Result::invalidArgumentFailure('This remote tag already has a mapping on that connection. Edit that mapping instead.');
        }

        $now = DbClock::now();
        $insert = $this->runner->execute(
            'INSERT INTO tag_mappings
                (direction, connection_id, remote_key, remote_name, tag_id,
                 enabled, created_at, updated_at)
             VALUES (:direction, :connection_id, :remote_key, :remote_name,
                     :tag_id, :enabled, :created_at, :updated_at)',
            [
                ':direction' => [$direction, SQLITE3_TEXT],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':remote_key' => [$remoteKey, SQLITE3_TEXT],
                ':remote_name' => [$remoteName, SQLITE3_TEXT],
                ':tag_id' => [$tagId, SQLITE3_INTEGER],
                ':enabled' => [1, SQLITE3_INTEGER],
                ':created_at' => [$now, SQLITE3_TEXT],
                ':updated_at' => [$now, SQLITE3_TEXT],
            ],
            'import remote mapping',
            LogCategory::forClass(self::class),
        );
        if ($insert->isFailure()) {
            return $insert;
        }

        return Result::successWithInt(
            (int) $this->db->lastInsertRowID(),
            'Inbound mapping created.',
            LogLevel::Debug,
        );
    }

    /**
     * Removes a link and what it confirmed and owes. The titles keep their tags, because a tag is
     * one state with no sources to count (decision 4 A of the redesign).
     *
     * @return Result<int>
     */
    public function deleteMapping(int $id): Result
    {
        $outcome = $this->mediaWriteTransaction->run(fn(): Result => $this->deleteLinkRows($id));

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The tag mapping delete transaction failed.');
    }

    /**
     * The statements of {@see deleteMapping()}, inside the caller's transaction, for a sync
     * that removes a link among other writes.
     *
     * The link's remote name and tag are remembered in `tag_former_links`, so the next link
     * under that name on the connection lands on the same tag even when its label differs.
     *
     * @return Result<int>
     */
    public function deleteLinkRows(int $id): Result
    {
        $remembered = $this->runner->execute(
            "INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at)
             SELECT connection_id, remote_name, tag_id, :created_at FROM tag_mappings
              WHERE id = :id AND remote_name <> ''
             ON CONFLICT (connection_id, remote_name)
             DO UPDATE SET tag_id = excluded.tag_id, created_at = excluded.created_at",
            [':id' => [$id, SQLITE3_INTEGER], ':created_at' => [DbClock::now(), SQLITE3_TEXT]],
            'remember former link',
            LogCategory::forClass(self::class),
        );
        if ($remembered->isFailure()) {
            return $remembered;
        }
        $records = $this->sends->forgetMapping($id);
        if ($records->isFailure()) {
            return $records;
        }

        return $this->runner->execute(
            'DELETE FROM tag_mappings WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'delete mapping',
            LogCategory::forClass(self::class),
        );
    }
}
