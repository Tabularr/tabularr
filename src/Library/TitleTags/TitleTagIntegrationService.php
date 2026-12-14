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
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\HeldTagLink;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\ServarrTagKey;
use App\Library\TitleTags\Remote\TitleTagMappingScopeSql;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagRemoteMatchesFactory;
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
final class TitleTagIntegrationService implements TitleTagInboundSync
{
    /** The temporary tables one connection's pull works in, dropped before it and after. */
    private const array PULL_TABLE_DROPS = [
        'DROP TABLE IF EXISTS temp.pull_links',
        'DROP TABLE IF EXISTS temp.pull_values',
        'DROP TABLE IF EXISTS temp.pull_matched',
        'DROP TABLE IF EXISTS temp.pull_scope',
    ];

    /** The pulled links, the titles each matched and the pull's title scope. */
    private const array PULL_TABLES = [
        'CREATE TEMP TABLE pull_links (mapping_id INTEGER PRIMARY KEY, tag_id INTEGER NOT NULL, source_key TEXT NOT NULL)',
        'CREATE TEMP TABLE pull_matched (source_key TEXT NOT NULL, media_title_id INTEGER NOT NULL, tag_id INTEGER NOT NULL,
            PRIMARY KEY (source_key, media_title_id)) WITHOUT ROWID',
        'CREATE TEMP TABLE pull_scope (media_title_id INTEGER PRIMARY KEY)',
    ];

    /** The values naming a Servarr link's tag, matched exactly. */
    private const string PULL_VALUES_TABLE_EXACT = 'CREATE TEMP TABLE pull_values (value TEXT NOT NULL,
        mapping_id INTEGER NOT NULL, PRIMARY KEY (value, mapping_id)) WITHOUT ROWID';

    /** The values naming a media server link's tag, matched without letter case. */
    private const string PULL_VALUES_TABLE_WITHOUT_CASE = 'CREATE TEMP TABLE pull_values (value TEXT NOT NULL,
        mapping_id INTEGER NOT NULL, PRIMARY KEY (value, mapping_id)) WITHOUT ROWID';

    /**
     * A Servarr link's key, and for a link keyed by a name the tag id its catalog holds under that
     * name. The name is read out of the key as ServarrTagKey::nameSql() reads it, and a key that
     * is a tag number is never matched as a name.
     */
    private const string PULL_VALUES_MEDIA_MANAGER = "INSERT OR IGNORE INTO temp.pull_values (value, mapping_id)
        SELECT m.remote_key, m.id FROM temp.pull_links l JOIN tag_mappings m ON m.id = l.mapping_id
        UNION ALL
        SELECT st.remote_tag_id, m.id FROM temp.pull_links l JOIN tag_mappings m ON m.id = l.mapping_id
          JOIN mediamanager_tags st ON st.connection_id = :connection_id
           AND NOT (m.remote_key <> '' AND m.remote_key NOT GLOB '*[^0-9]*')
           AND UNICODE_LOWER(st.name) = UNICODE_LOWER(CASE WHEN m.remote_key LIKE 'name:%' THEN substr(m.remote_key, 6) ELSE m.remote_key END)";

    /** A media server link's key, and the tag name its catalog holds under that id. */
    private const string PULL_VALUES_MEDIA_SERVER = 'INSERT OR IGNORE INTO temp.pull_values (value, mapping_id)
        SELECT m.remote_key, m.id FROM temp.pull_links l JOIN tag_mappings m ON m.id = l.mapping_id
        UNION ALL
        SELECT ml.name, m.id FROM temp.pull_links l JOIN tag_mappings m ON m.id = l.mapping_id
          JOIN mediaserver_labels ml ON ml.connection_id = :connection_id AND ml.remote_tag_id = m.remote_key';

    private readonly SqliteStatementRunner $runner;

    private readonly SqliteConnection $db;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly TitleTagOwedPushRepository $owedPushes,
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
        $identityChanged = RowCast::string($row['direction'] ?? null) !== $direction
            || RowCast::int($row['connection_id'] ?? null) !== $connectionId
            || UnicodeLower::lower(RowCast::string($row['remote_key'] ?? null)) !== UnicodeLower::lower($remoteKey)
            || RowCast::int($row['tag_id'] ?? null) !== $tagId;

        $bindings[':id'] = [$id, SQLITE3_INTEGER];
        if ($identityChanged) {
            $stale = $this->runner->execute(
                "DELETE FROM media_title_tags
                  WHERE source_kind = 'integration' AND source_key = :source_key",
                [':source_key' => ['mapping:' . $id, SQLITE3_TEXT]],
                'retire re-identified mapping assignments',
                LogCategory::forClass(self::class),
            );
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
     * Removes a mapping, its imported assignments, its queued pushes, and the artists it remembers.
     *
     * `tag_owed_pushes` references `tag_mappings` with no ON DELETE clause, so the owed push rows
     * go first and inside the same transaction. Leaving that to the caller makes the constraint
     * a trap for the next one.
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
        $assignments = $this->runner->execute(
            "DELETE FROM media_title_tags
              WHERE source_kind = 'integration' AND source_key = :source_key",
            [':source_key' => ['mapping:' . $id, SQLITE3_TEXT]],
            'delete mapping assignments',
            LogCategory::forClass(self::class),
        );
        if ($assignments->isFailure()) {
            return $assignments;
        }
        $queued = $this->owedPushes->deleteForMapping($id);
        if ($queued->isFailure()) {
            return $queued;
        }
        $split = $this->runner->execute(
            'DELETE FROM tag_mapping_split_artists WHERE mapping_id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'delete the artists a mapping remembers',
            LogCategory::forClass(self::class),
        );
        if ($split->isFailure()) {
            return $split;
        }

        return $this->runner->execute(
            'DELETE FROM tag_mappings WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'delete mapping',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Brings every inbound mapping's assignments back in line with the satellite data.
     *
     * `$mediaTitleIds` is the run's scope, and it keeps a routine sync from walking the whole
     * catalog:
     *
     *  - `null` means every title, which the explicit Sync action on the Title Tags settings
     *    page and the Sync Title Tags task both ask for by name.
     *  - A list means only those canonical titles, which is what a metadata sync passes: the
     *    titles it wrote a satellite row against, and so the only ones whose remote tag or
     *    label set can have moved.
     *  - An empty list means nothing, without a statement, because a sync that changed no title
     *    cannot have changed any mapping's membership.
     *
     * A scoped run is not a weaker full run, because outside the scope the satellite rows are
     * byte for byte what the last sweep reconciled against.
     *
     * `$mappingIds` and `$connectionIds` narrow the other axis. An import or a sync that
     * created two links has nothing to say about the rest, and a reconcile scoped to one
     * connection pulls that connection's links alone.
     *
     * Each connection is one pass over its satellite rows, whatever its link count. A pass per
     * link cost 54 s for Plex Main's 485 labels, one scan of 47,000 rows per label.
     *
     * @param list<int>|null $mediaTitleIds
     * @param list<int>|null $mappingIds
     * @param list<int>|null $connectionIds
     * @return Result<array{mappings: int, added: int, removed: int}>
     */
    public function syncInbound(?array $mediaTitleIds = null, ?array $mappingIds = null, ?array $connectionIds = null): Result
    {
        if ($mediaTitleIds !== null) {
            $mediaTitleIds = array_values(array_unique(array_filter(
                $mediaTitleIds,
                static fn(int $id): bool => $id > 0,
            )));
            if ($mediaTitleIds === []) {
                return Result::successWithArray(
                    ['mappings' => 0, 'added' => 0, 'removed' => 0],
                    'No titles changed; no tag mapping needed reconciling.',
                    LogLevel::Debug,
                );
            }
        }

        $mappings = $this->listMappings();
        if ($mappings->isFailure()) {
            return $mappings;
        }

        /** @var array<int, array{provider: string, mapping_ids: list<int>}> $byConnection */
        $byConnection = [];
        foreach ($mappings->getValue() as $mapping) {
            $enabled = RowCast::bool($mapping['enabled'] ?? null);
            $direction = RowCast::string($mapping['direction'] ?? null);
            if (!$enabled || !in_array($direction, ['inbound', 'bidirectional'], true)) {
                continue;
            }
            // A held link pulls nothing either way, because the titles carrying its tag id now
            // carry another tag or none. The assignments it pulled stay until a person settles it.
            // A link held because its app answered twice with no tags still pulls, so a removal
            // of every tag there reaches Tabularr, and an app's first answer with no tags is
            // taken as unread, because the app may not have been ready.
            if (!HeldTagLink::pullsRow($mapping)) {
                continue;
            }
            $id = RowCast::int($mapping['id'] ?? null);
            $connectionId = RowCast::int($mapping['connection_id'] ?? null);
            if ($mappingIds !== null && !in_array($id, $mappingIds, true)) {
                continue;
            }
            if ($connectionIds !== null && !in_array($connectionId, $connectionIds, true)) {
                continue;
            }
            $byConnection[$connectionId]['provider'] = RowCast::string($mapping['provider'] ?? null);
            $byConnection[$connectionId]['mapping_ids'][] = $id;
        }

        // A media server pulls before Sonarr, Radarr, and Lidarr, because a Lidarr pull asks which
        // albums the media servers' links hold a tag on now.
        uksort($byConnection, static fn(int $a, int $b): int => [MediaServerService::tryFrom($byConnection[$a]['provider']) === null, $a]
            <=> [MediaServerService::tryFrom($byConnection[$b]['provider']) === null, $b]);

        $outcome = $this->mediaWriteTransaction->run(function () use ($byConnection, $mediaTitleIds): Result {
            $processed = 0;
            $added = 0;
            $removed = 0;
            foreach ($byConnection as $connectionId => $links) {
                $pulled = $this->pullConnection($connectionId, $links['provider'], $links['mapping_ids'], $mediaTitleIds);
                if ($pulled->isFailure()) {
                    return $pulled;
                }
                $processed += count($links['mapping_ids']);
                $added += $pulled->getValue()['added'];
                $removed += $pulled->getValue()['removed'];
            }

            return Result::successWithArray(
                ['mappings' => $processed, 'added' => $added, 'removed' => $removed],
                sprintf('Synchronized %d tag mapping(s), adding %d and removing %d assignments.', $processed, $added, $removed),
                $added === 0 && $removed === 0 ? LogLevel::Debug : LogLevel::Info,
            );
        });

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The tag integration sync transaction failed.');
    }

    /**
     * Pulls one connection's links in one pass over its satellite rows, inside the caller's
     * transaction.
     *
     * The links and every value that names each link's remote tag go into temporary tables,
     * and one join against the satellite column matches them all. A value names a link's
     * remote tag when it is the link's key, or the other form of it the catalog holds: the tag
     * id of a Servarr link keyed by name, or the label name of a Plex link keyed by label id.
     * A Plex value matches without letter case, as Plex folds a label's case, and a Servarr id
     * matches exactly.
     *
     * A tag whose removal from the title is still queued for the link is not taken as the app's
     * own, because the app holds it only until Sync Title Tags sends that removal, and a scan that
     * pulled the title in between showed it in Tabularr as the app's tag until then. A removal the
     * app refused is no longer queued, so the app's tag counts again.
     *
     * Only a title with a satellite row on the connection is evidence either way. Another
     * connection's row says nothing about this one's tags, so when the connection's data is
     * absent, after it was removed or with a resync in flight, the pull leaves assignments
     * alone.
     *
     * Each statement names its join order with CROSS JOIN, because the planner has no
     * statistics for a temporary table. Left to itself it walked all of `media_title_tags`
     * and looked each link up inside that walk, 2.4 s against 0.25 s on Plex Main.
     *
     * @param list<int> $mappingIds
     * @param list<int>|null $mediaTitleIds
     * @return Result<array{added: int, removed: int}>
     */
    private function pullConnection(int $connectionId, string $provider, array $mappingIds, ?array $mediaTitleIds): Result
    {
        $mediaServer = MediaServerService::tryFrom($provider) !== null;
        $connection = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        $mappingIdsJson = Json::encodeValue($mappingIds);
        if ($mappingIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode mapping_ids as JSON: ' . json_last_error_msg());
        }

        $steps = [
            ...array_map(static fn(string $sql): array => [$sql, []], self::PULL_TABLE_DROPS),
            ...array_map(static fn(string $sql): array => [$sql, []], self::PULL_TABLES),
            [$mediaServer ? self::PULL_VALUES_TABLE_WITHOUT_CASE : self::PULL_VALUES_TABLE_EXACT, []],
            // The held test is asked again here, inside the write lock, because a tag refresh
            // can commit another app's name for a link's id while this pull waits for the lock.
            [
                "INSERT INTO temp.pull_links (mapping_id, tag_id, source_key)
                 SELECT m.id, m.tag_id, 'mapping:' || m.id FROM tag_mappings m
                  WHERE m.id IN (SELECT value FROM json_each(:mapping_ids))
                    AND " . HeldTagLink::pullsSql('m'),
                [':mapping_ids' => [$mappingIdsJson, SQLITE3_TEXT]],
            ],
            [$mediaServer ? self::PULL_VALUES_MEDIA_SERVER : self::PULL_VALUES_MEDIA_MANAGER, $connection],
        ];
        if ($mediaTitleIds !== null) {
            $titleIdsJson = Json::encodeValue($mediaTitleIds);
            if ($titleIdsJson === null) {
                return Result::invalidJsonFailure('Could not encode title_ids as JSON: ' . json_last_error_msg());
            }

            $steps[] = [
                'INSERT OR IGNORE INTO temp.pull_scope (media_title_id) SELECT value FROM json_each(:title_ids)',
                [':title_ids' => [$titleIdsJson, SQLITE3_TEXT]],
            ];
        }
        foreach ($steps as [$sql, $bindings]) {
            /* sql-identifier: every statement is a literal on this class */
            $made = $this->runner->execute($sql, $bindings, 'pull setup', LogCategory::forClass(self::class));
            if ($made->isFailure()) {
                return $made;
            }
        }

        if ($mediaServer) {
            $links = $this->runner->fetchAll(
                'SELECT m.id, m.remote_key FROM temp.pull_links l JOIN tag_mappings m ON m.id = l.mapping_id',
                [],
                'pull label mappings',
                LogCategory::forClass(self::class),
            );
            if ($links->isFailure()) {
                return $links;
            }
            $matches = TitleTagRemoteMatchesFactory::create($this->runner);
            foreach ($links->getValue() as $link) {
                $values = $matches->values($connectionId, true, RowCast::string($link['remote_key'] ?? null));
                if ($values->isFailure()) {
                    return $values;
                }
                $valuesJson = Json::encodeValue($values->getValue());
                if ($valuesJson === null) {
                    return Result::invalidJsonFailure('Could not encode values as JSON: ' . json_last_error_msg());
                }

                $inserted = $this->runner->execute(
                    'INSERT OR IGNORE INTO temp.pull_values (value, mapping_id)
                     SELECT value, :mapping_id FROM json_each(:values)',
                    [
                        ':mapping_id' => [RowCast::int($link['id'] ?? null), SQLITE3_INTEGER],
                        ':values' => [$valuesJson, SQLITE3_TEXT],
                    ],
                    'pull exact label spellings',
                    LogCategory::forClass(self::class),
                );
                if ($inserted->isFailure()) {
                    return $inserted;
                }
            }
        }

        [$satellite, $column] = $mediaServer ? ['mediaserver_titles', 'labels_json'] : ['mediamanager_titles', 'tags_json'];
        $source = $mediaTitleIds !== null
            ? "temp.pull_scope sc CROSS JOIN {$satellite} s ON s.media_title_id = sc.media_title_id"
            : "{$satellite} s";
        $splitArtist = '';
        // Only a Lidarr row names an artist, so on Sonarr and Radarr the memory finds no row.
        if (!$mediaServer) {
            $split = $this->rememberSplitArtists($source, $connectionId);
            if ($split->isFailure()) {
                return $split;
            }
            // A remembered artist's album takes the tag only when the tag is Lidarr's own and no
            // media server link that pulls the tag has the album on a connection in use, so
            // nothing else decides for it.
            $splitArtist = "
                AND NOT EXISTS (
                    SELECT 1 FROM tag_mapping_split_artists split
                     WHERE split.mapping_id = l.mapping_id AND split.artist_remote_id = s.artist_remote_id
                       AND (split.is_artist_tag = 0 OR EXISTS (
                            SELECT 1 FROM mediaserver_titles served
                             CROSS JOIN tag_mappings server ON server.connection_id = served.connection_id AND server.tag_id = l.tag_id
                             WHERE served.media_title_id = s.media_title_id AND " . ConnectionInUseSql::predicate('served.connection_id') . '
                               AND ' . self::pullingMediaServerLinkSql('server') . ')))';
        }
        /* sql-identifier: the satellite, its column, the scope join and the split artist test are literals chosen above */
        $matched = $this->runner->execute(
            "INSERT OR IGNORE INTO temp.pull_matched (source_key, media_title_id, tag_id)
             SELECT l.source_key, s.media_title_id, l.tag_id
               FROM {$source}
               CROSS JOIN json_each(COALESCE(s.{$column}, '[]')) j
               CROSS JOIN temp.pull_values v ON v.value = CAST(j.value AS TEXT)
               CROSS JOIN temp.pull_links l ON l.mapping_id = v.mapping_id
              WHERE s.connection_id = :connection_id AND s.media_title_id IS NOT NULL
                AND NOT EXISTS (
                    SELECT 1 FROM tag_mapping_exclusions hidden
                     WHERE hidden.mapping_id = l.mapping_id AND hidden.media_title_id = s.media_title_id)
                AND NOT EXISTS (
                    SELECT 1 FROM tag_owed_pushes owed
                     WHERE owed.mapping_id = l.mapping_id AND owed.media_title_id = s.media_title_id
                       AND owed.operation = 'remove' AND owed.attempts < :refused){$splitArtist}",
            [...$connection, ':refused' => [TitleTagOwedPushRepository::REFUSED_ATTEMPTS, SQLITE3_INTEGER]],
            'pull matched titles',
            LogCategory::forClass(self::class),
        );
        if ($matched->isFailure()) {
            return $matched;
        }

        $added = $this->runner->execute(
            "INSERT OR IGNORE INTO media_title_tags
                (media_title_id, tag_id, source_kind, source_key, reason, created_at, updated_at)
             SELECT media_title_id, tag_id, 'integration', source_key, :reason, :now, :now
               FROM temp.pull_matched",
            [
                ':reason' => ['Mapped from ' . $provider, SQLITE3_TEXT],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'add inbound assignments',
            LogCategory::forClass(self::class),
        );
        if ($added->isFailure()) {
            return $added;
        }

        // A scoped pull walks its titles' assignments, and a whole pull walks each link's.
        $candidates = $mediaTitleIds !== null
            ? "temp.pull_scope sc
                   CROSS JOIN media_title_tags t ON t.media_title_id = sc.media_title_id
                  WHERE t.source_kind = 'integration'
                    AND t.source_key IN (SELECT source_key FROM temp.pull_links)"
            : "temp.pull_links l
                   CROSS JOIN media_title_tags t
                  WHERE t.source_kind = 'integration' AND t.source_key = l.source_key";
        /* sql-identifier: the satellite and the candidate walk are literals chosen above */
        $removed = $this->runner->execute(
            "DELETE FROM media_title_tags WHERE rowid IN (
                 SELECT t.rowid
                   FROM {$candidates}
                    AND EXISTS (
                        SELECT 1 FROM {$satellite} s
                         WHERE s.media_title_id = t.media_title_id AND s.connection_id = :connection_id)
                    AND NOT EXISTS (
                        SELECT 1 FROM temp.pull_matched x
                         WHERE x.source_key = t.source_key AND x.media_title_id = t.media_title_id))",
            $connection,
            'remove stale inbound assignments',
            LogCategory::forClass(self::class),
        );
        if ($removed->isFailure()) {
            return $removed;
        }

        foreach (self::PULL_TABLE_DROPS as $sql) {
            $dropped = $this->runner->execute($sql, [], 'pull teardown', LogCategory::forClass(self::class));
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }

        return Result::successWithArray(
            ['added' => $added->getValue(), 'removed' => $removed->getValue()],
            'Pulled one connection.',
            LogLevel::Debug,
        );
    }

    /**
     * Remembers the artists whose albums carry a tag one by one for each Lidarr link of the pull,
     * and forgets those Lidarr no longer gives the tag, inside the caller's transaction.
     *
     * Lidarr tags an artist, so its pull would give the artist's tag to every album of the artist.
     * A link of Plex, Jellyfin, or Emby that pulls the same tag tags each album by itself, so the
     * artist is remembered once an album of it carries the tag from such a link, or from a person
     * or a rule here while such a link exists, and the pull then gives the tag to none of the
     * artist's albums that such a link has: each of them carries it only where a media server or
     * another owner holds it. Lidarr's push gives the artist the tag while one of its albums
     * carries it, which is how the artist came to hold it, and an owner here counts before any
     * media server has taken the tag, because Lidarr's push can land first, as it does while a
     * media server does not answer.
     *
     * An artist is not remembered while a media server's link still waits to add the tag to an
     * album that carries it only through this Lidarr link, because that album keeps the tag through
     * Lidarr until the add reaches the server. A tag a person adds to an artist in Lidarr reaches
     * every album, the media servers' links send it on, and the artist is remembered once they hold
     * it, with `is_artist_tag` set, because this link had given the albums the tag. The albums of
     * such an artist that no media server link of the tag has keep the tag from Lidarr, and those
     * of an artist whose albums were tagged one by one here or in a media server do not.
     *
     * The memory is what tells a tag a person removed from the last album in a media server
     * apart from a tag a person added in Lidarr: either leaves the artist with the tag in Lidarr
     * and no album carrying it, and only the first is an artist whose albums carried it one by one.
     * The artist is forgotten once Lidarr no longer carries the tag on it, so a later tag added in
     * Lidarr reaches every album again, and once no media server link pulls the tag, so a tag whose
     * media server links were unlinked is Lidarr's alone, reaches every album of the artist, and is
     * not sent to Lidarr as a removal. A scoped pull remembers only the artists of its titles, and
     * every pull forgets.
     *
     * `$source` is the pull's walk over `mediamanager_titles` under the alias `s`.
     *
     * @return Result<int>
     */
    private function rememberSplitArtists(string $source, int $connectionId): Result
    {
        $connection = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];

        $pullingServer = self::pullingMediaServerLinkSql('server');
        /* sql-identifier: the media server link test is a literal built from the MediaServerService cases and HeldTagLink's test */
        $forgotten = $this->runner->execute(
            "DELETE FROM tag_mapping_split_artists
              WHERE mapping_id IN (SELECT mapping_id FROM temp.pull_links)
                AND (NOT EXISTS (
                        SELECT 1 FROM mediamanager_titles s
                         CROSS JOIN json_each(COALESCE(s.tags_json, '[]')) j
                         CROSS JOIN temp.pull_values v ON v.value = CAST(j.value AS TEXT)
                         WHERE s.connection_id = :connection_id
                           AND s.artist_remote_id = tag_mapping_split_artists.artist_remote_id
                           AND v.mapping_id = tag_mapping_split_artists.mapping_id)
                     OR NOT EXISTS (
                        SELECT 1 FROM temp.pull_links l
                         CROSS JOIN tag_mappings server ON server.tag_id = l.tag_id
                         WHERE l.mapping_id = tag_mapping_split_artists.mapping_id AND {$pullingServer}))",
            $connection,
            'forget artists Lidarr no longer tags',
            LogCategory::forClass(self::class),
        );
        if ($forgotten->isFailure()) {
            return $forgotten;
        }

        /* sql-identifier: the scope walk is one of two literals, and the media server link test is a literal built from the MediaServerService cases and HeldTagLink's test */
        return $this->runner->execute(
            "INSERT OR IGNORE INTO tag_mapping_split_artists (mapping_id, artist_remote_id, is_artist_tag, created_at)
             SELECT DISTINCT l.mapping_id, s.artist_remote_id,
                    EXISTS (
                        SELECT 1 FROM mediamanager_titles album
                         CROSS JOIN media_title_tags given
                            ON given.media_title_id = album.media_title_id AND given.tag_id = l.tag_id
                           AND given.source_kind = 'integration' AND given.source_key = l.source_key
                         WHERE album.connection_id = :connection_id AND album.artist_remote_id = s.artist_remote_id),
                    :now
               FROM {$source}
               CROSS JOIN json_each(COALESCE(s.tags_json, '[]')) j
               CROSS JOIN temp.pull_values v ON v.value = CAST(j.value AS TEXT)
               CROSS JOIN temp.pull_links l ON l.mapping_id = v.mapping_id
              WHERE s.connection_id = :connection_id AND s.artist_remote_id IS NOT NULL
                AND EXISTS (
                    SELECT 1 FROM mediamanager_titles album
                     CROSS JOIN media_title_tags apart
                        ON apart.media_title_id = album.media_title_id AND apart.tag_id = l.tag_id
                     WHERE album.connection_id = :connection_id AND album.artist_remote_id = s.artist_remote_id
                       AND CASE WHEN apart.source_kind = 'integration'
                                THEN EXISTS (SELECT 1 FROM tag_mappings server
                                              WHERE apart.source_key = 'mapping:' || server.id AND {$pullingServer})
                                ELSE EXISTS (SELECT 1 FROM tag_mappings server
                                              WHERE server.tag_id = l.tag_id AND {$pullingServer})
                           END)
                AND NOT EXISTS (
                    SELECT 1 FROM mediamanager_titles album
                     CROSS JOIN tag_owed_pushes owed
                        ON owed.media_title_id = album.media_title_id AND owed.operation = 'add'
                       AND owed.attempts < :refused
                     CROSS JOIN tag_mappings server ON server.id = owed.mapping_id AND server.tag_id = l.tag_id
                     WHERE album.connection_id = :connection_id AND album.artist_remote_id = s.artist_remote_id
                       AND {$pullingServer}
                       AND NOT EXISTS (
                           SELECT 1 FROM media_title_tags other_owner
                            WHERE other_owner.media_title_id = album.media_title_id AND other_owner.tag_id = l.tag_id
                              AND NOT (other_owner.source_kind = 'integration' AND other_owner.source_key = l.source_key)))",
            [
                ...$connection,
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':refused' => [TitleTagOwedPushRepository::REFUSED_ATTEMPTS, SQLITE3_INTEGER],
            ],
            'remember artists whose albums carry a tag one by one',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Matches when the link under `$alias` is an enabled link of Plex, Jellyfin, or Emby that
     * pulls its tag, which is a link that holds the tag album by album. A link of a connection that
     * is turned off still counts, so the artists it holds apart stay as they are until the
     * connection is turned on again, rather than taking Lidarr's tag on every album and queueing
     * its adds for the connection.
     *
     * @param literal-string $alias the caller's alias of `tag_mappings`
     */
    private static function pullingMediaServerLinkSql(string $alias): string
    {
        $mediaServers = implode(', ', array_map(
            static fn(MediaServerService $service): string => $service->sqlLiteral(),
            MediaServerService::cases(),
        ));

        return "{$alias}.enabled = 1 AND {$alias}.direction IN ('inbound', 'bidirectional')
                AND (SELECT link_connection.type FROM connections link_connection WHERE link_connection.id = {$alias}.connection_id) IN ({$mediaServers})
                AND " . HeldTagLink::pullsSql($alias);
    }

    /**
     * Queues a removal of this mapping's remote tag from the titles that carry it.
     *
     * It is offered on the mapping delete confirmation and nowhere else. Removing a mapping
     * means to stop synchronizing, so clearing the remote side is a separate decision the user
     * makes at that moment.
     *
     * The returned count is the titles the remote holds the tag on, which is the number of
     * removals the user is told about.
     *
     * @return Result<int> owed push rows written
     */
    public function queueRemoteClear(int $mappingId): Result
    {
        if ($mappingId < 1) {
            return Result::invalidArgumentFailure('Choose a tag mapping.');
        }

        /* sql-identifier: HeldTagLink builds the held test from the literal alias it is given */
        $mapping = $this->runner->fetchOne(
            'SELECT m.connection_id, m.remote_key, m.remote_name, c.type, c.name AS connection_name, t.label AS tag_label, '
                . HeldTagLink::columnsSql('m') . '
               FROM tag_mappings m
               JOIN connections c ON c.id = m.connection_id
               JOIN tags t ON t.id = m.tag_id
              WHERE m.id = :mapping_id',
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER]],
            'mapping for remote clear',
            LogCategory::forClass(self::class),
        );
        if ($mapping->isFailure()) {
            return $mapping;
        }
        $row = $mapping->getValue();
        if ($row === null) {
            return Result::successWithInt(0, 'No remote tag to clear.', LogLevel::Debug);
        }
        $appName = RowCast::string($row['app_name'] ?? null);
        if (HeldTagLink::isHeldRow($row)) {
            return Result::invalidArgumentFailure(HeldTagLink::message(
                RowCast::string($row['tag_label'] ?? null),
                RowCast::string($row['connection_name'] ?? null),
                RowCast::string($row['remote_key'] ?? null),
                $appName,
                RowCast::string($row['remote_name'] ?? null),
                RowCast::bool($row['app_empty'] ?? null),
            ) . ($appName === '' ? '' : ' Clearing it would remove ' . LogText::name($appName) . ' instead.'))->withCategory(LogCategory::forClass(self::class));
        }
        $matches = TitleTagRemoteMatchesFactory::create($this->runner);
        $mediaServer = MediaServerService::tryFrom(RowCast::string($row['type'] ?? null)) !== null;
        $values = $matches->values(RowCast::int($row['connection_id'] ?? null), $mediaServer, RowCast::string($row['remote_key'] ?? null));
        if ($values->isFailure()) {
            return $values;
        }
        $holds = TitleTagMappingScopeSql::remoteHoldsTag('mt.id', $mediaServer, $values->getValue(), new SqlPlaceholderAllocator());

        // Only the titles whose satellite column says the remote carries this mapping's tag.
        // Every reachable title would queue one removal per title the provider knows about,
        // 66,000 of them for a provider-wide Servarr mapping on the measured library, for a tag
        // almost none of them hold.
        /* sql-identifier: TitleTagMappingScopeSql builds both predicates from the literal column names it is given */
        $titles = $this->runner->fetchAll(
            'SELECT mt.id AS media_title_id
               FROM tag_mappings m
               JOIN media_titles mt ON ' . TitleTagMappingScopeSql::reachesTitle('mt.id')
                . ' WHERE m.id = :mapping_id AND ' . $holds->sql,
            [':mapping_id' => [$mappingId, SQLITE3_INTEGER]] + $holds->bindings,
            'titles for remote clear',
            LogCategory::forClass(self::class),
        );
        if ($titles->isFailure()) {
            return $titles;
        }

        $rows = [];
        foreach ($titles->getValue() as $row) {
            $rows[] = [
                'mapping_id' => $mappingId,
                'media_title_id' => RowCast::int($row['media_title_id'] ?? null),
                'operation' => RemoteTagOperation::Remove,
            ];
        }

        $outcome = $this->mediaWriteTransaction->run(
            fn(): Result => $this->owedPushes->enqueue($rows),
        );

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The remote tag clear could not be queued.')->withFailureReason(MessageAudience::Reader);
    }
}
