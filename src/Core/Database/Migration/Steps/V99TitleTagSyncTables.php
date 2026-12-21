<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;

/**
 * v98 to v99: tag groups, per-connection tag sync, and one connection for every tag link.
 *
 * The step adds `tag_groups` with `tags.group_id`, `tag_sync_connections` and
 * `tag_remote_skips`, and rebuilds `tag_mappings` so that every link names its connection and
 * a remote tag has one link per connection. `provider` goes, because the connection's type
 * says the same thing, and the display alias `remote_label` becomes `remote_name`, the app's
 * own name for the tag.
 *
 * A link with no connection is pinned in this order. Each enabled connection of its type
 * whose catalog holds the key gets a copy. With no catalog match, a type with exactly one
 * connection gets the link. Anything left stops the step with a warning per link, because
 * deleting a link the user made is not the migration's decision.
 *
 * A key the connection's catalog knows is rewritten to the catalog's form, the tag id for
 * Sonarr, Radarr and Lidarr and the label name for a media server. The key compares without
 * letter case, as Plex matches labels. Links that then share a connection and key collapse
 * into the oldest. It takes the union of their directions, and
 * the others' pulled assignments move to it by the titles each connection holds. A title no
 * satellite row places on a connection has no evidence either way and stays where it is.
 * Queued pushes of a link that was split or collapsed are dropped, because the reconcile's
 * difference pass queues whatever is still owed. One transaction covers the step.
 * See docs/TITLE_TAG_SYNC.md "Identity and catalog".
 */
final class V99TitleTagSyncTables implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** Connection types whose titles and labels live in the media-server satellite tables. */
    private const array MEDIA_SERVER_TYPES = ['plex', 'jellyfin', 'emby'];

    public const string TAG_GROUPS_DDL = <<<'SQL'
CREATE TABLE tag_groups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    name_normalized TEXT NOT NULL UNIQUE,
    color TEXT,
    sort_order INTEGER NOT NULL DEFAULT 0,
    join_filters_json TEXT NOT NULL DEFAULT '[]',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL;

    public const string TAG_SYNC_CONNECTIONS_DDL = <<<'SQL'
CREATE TABLE tag_sync_connections (
    connection_id INTEGER PRIMARY KEY,
    sync_kind TEXT NOT NULL CHECK (sync_kind IN ('off', 'review', 'automatic')),
    direction_kind TEXT NOT NULL CHECK (direction_kind IN ('pull', 'both')),
    schedule_kind TEXT NOT NULL CHECK (schedule_kind IN ('with_app', 'own')),
    interval_minutes INTEGER NOT NULL CHECK (interval_minutes > 0),
    scope_kind TEXT NOT NULL CHECK (scope_kind IN ('all', 'except', 'only')),
    filters_json TEXT NOT NULL,
    clean_separators INTEGER NOT NULL,
    title_case INTEGER NOT NULL,
    keep_short_upper INTEGER NOT NULL,
    random_colors INTEGER NOT NULL,
    random_icons INTEGER NOT NULL,
    link_same_names INTEGER NOT NULL,
    remote_delete_kind TEXT NOT NULL CHECK (remote_delete_kind IN ('archive', 'keep', 'delete')),
    last_run_at TEXT,
    last_error TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (connection_id) REFERENCES connections(id)
)
SQL;

    public const string TAG_REMOTE_SKIPS_DDL = <<<'SQL'
CREATE TABLE tag_remote_skips (
    connection_id INTEGER NOT NULL,
    remote_key TEXT NOT NULL COLLATE NOCASE,
    skip_kind TEXT NOT NULL CHECK (skip_kind IN ('unlinked', 'skipped')),
    created_at TEXT NOT NULL,
    PRIMARY KEY (connection_id, remote_key),
    FOREIGN KEY (connection_id) REFERENCES connections(id)
)
SQL;

    public const string TAG_MAPPINGS_DDL = <<<'SQL'
CREATE TABLE tag_mappings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    connection_id INTEGER NOT NULL,
    remote_key TEXT NOT NULL COLLATE NOCASE,
    remote_name TEXT NOT NULL DEFAULT '',
    direction TEXT NOT NULL CHECK (direction IN ('inbound', 'outbound', 'bidirectional')),
    tag_id INTEGER NOT NULL,
    enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (connection_id) REFERENCES connections(id),
    FOREIGN KEY (tag_id) REFERENCES tags(id)
)
SQL;

    /** @var list<string> */
    public const array TAG_MAPPINGS_INDEXES = [
        'CREATE UNIQUE INDEX idx_tag_mappings_identity ON tag_mappings(connection_id, remote_key)',
        'CREATE INDEX idx_tag_mappings_tag ON tag_mappings(tag_id)',
    ];

    public function targetVersion(): int
    {
        return 99;
    }

    public function describe(): string
    {
        return 'Adding tag groups, tag sync settings and skips, and pinning every tag link to one connection';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($ddl->columnExists('tag_mappings', 'remote_name')) {
            return Result::success('Tag sync tables already present.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $foreignKeys = RowCast::int($db->querySingle('PRAGMA foreign_keys'));
        $legacyAlter = RowCast::int($db->querySingle('PRAGMA legacy_alter_table'));
        $restore = static function () use ($db, $foreignKeys, $legacyAlter): void {
            $db->exec('PRAGMA foreign_keys = ' . $foreignKeys);
            $db->exec('PRAGMA legacy_alter_table = ' . $legacyAlter);
        };
        // The rename leaves `tag_pushes` naming `tag_mappings` by its text, which then resolves
        // to the rebuilt table. Enforcement is off while the old table is dropped.
        $db->exec('PRAGMA foreign_keys = OFF');
        $db->exec('PRAGMA legacy_alter_table = ON');
        if (!$db->exec('BEGIN IMMEDIATE')) {
            $message = $db->lastErrorMsg();
            $restore();
            return Result::databaseFailure('Could not begin the tag sync migration: ' . $message)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $outcome = $this->migrate($db, $logger);
        if ($outcome->isFailure()) {
            $db->exec('ROLLBACK');
            $restore();
            return $outcome;
        }
        if (!$db->exec('COMMIT')) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            $restore();
            return Result::databaseFailure('Could not commit the tag sync migration: ' . $message)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $restore();

        $logger->info($outcome->getMessage(), LogCategory::forClass(self::CATEGORY));

        return Result::success('Tag sync tables added and tag links pinned.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function migrate(SqliteConnection $db, LoggerInterface $logger): Result
    {
        foreach ([
            self::TAG_GROUPS_DDL,
            'ALTER TABLE tags ADD COLUMN group_id INTEGER REFERENCES tag_groups(id)',
            self::TAG_SYNC_CONNECTIONS_DDL,
            self::TAG_REMOTE_SKIPS_DDL,
        ] as $sql) {
            if (!$db->exec($sql)) {
                return $this->failure('Could not create the tag sync tables: ' . $db->lastErrorMsg());
            }
        }

        $connections = $this->rows($db, 'SELECT id, type, enabled, deleted_at FROM connections ORDER BY id', []);
        if ($connections->isFailure()) {
            return $connections;
        }
        $links = $this->rows(
            $db,
            'SELECT id, provider, direction, connection_id, remote_key, tag_id, enabled, created_at, updated_at
               FROM tag_mappings ORDER BY id',
            [],
        );
        if ($links->isFailure()) {
            return $links;
        }

        $plan = $this->plan($db, $connections->getValue(), $links->getValue());
        if ($plan->isFailure()) {
            return $plan;
        }
        $value = $plan->getValue();
        if ($value['unresolved'] !== []) {
            foreach ($value['unresolved'] as $link) {
                $logger->warning(sprintf(
                    'Tag link %d (%s, remote key "%s", tag %d) names no connection, and no single connection of that type holds it.',
                    $link['id'],
                    $link['provider'],
                    $link['remote_key'],
                    $link['tag_id'],
                ), LogCategory::forClass(self::CATEGORY));
            }

            return $this->failure(sprintf(
                '%s %s no connection and could not be pinned to one. Each is logged with its tag and remote key. Give each a connection_id or remove it from tag_mappings, then restart.',
                CountFormatter::withNoun(count($value['unresolved']), 'tag link', 'tag links'),
                count($value['unresolved']) === 1 ? 'names' : 'name',
            ));
        }

        $rebuilt = $this->rebuild($db, $value['links'], $value['survivors']);
        if ($rebuilt->isFailure()) {
            return $rebuilt;
        }
        $moved = $this->moveAssignments($db, $value['links'], $value['survivors'], $rebuilt->getValue());
        if ($moved->isFailure()) {
            return $moved;
        }

        $dangling = $this->rows(
            $db,
            "SELECT COUNT(*) AS n FROM pragma_foreign_key_check('tag_pushes') WHERE parent = 'tag_mappings'",
            [],
        );
        if ($dangling->isFailure()) {
            return $dangling;
        }
        $danglingCount = RowCast::int($dangling->getValue()[0]['n'] ?? null);
        if ($danglingCount > 0) {
            return $this->failure(sprintf('%s would point at no tag link.', CountFormatter::withNoun($danglingCount, 'queued tag push', 'queued tag pushes')));
        }

        return Result::success(sprintf(
            'Tag links: %s already named a connection, %s pinned by catalog, %s pinned to the only connection, %s copied to another connection, %s collapsed into an older link; %s moved.',
            CountFormatter::format($value['counts']['named']),
            CountFormatter::format($value['counts']['catalog']),
            CountFormatter::format($value['counts']['sole']),
            CountFormatter::format($value['counts']['copies']),
            CountFormatter::format($value['counts']['collapsed']),
            CountFormatter::withNoun($moved->getValue(), 'pulled assignment', 'pulled assignments'),
        ))->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Where each old link lands.
     *
     * `links` holds one entry per old link and connection. `survivors` holds one entry per
     * connection and key, keyed by that pair, naming the old link that owns it, the union of
     * the directions that collapsed into it and the largest `enabled`.
     *
     * @param list<array<string, mixed>> $connections
     * @param list<array<string, mixed>> $links
     * @return Result<array{
     *     links: list<array{old_id: int, connection_id: int, type: string, key: string, name: string, tag_id: int, pair: string}>,
     *     survivors: array<string, array{old_id: int, connection_id: int, key: string, name: string, tag_id: int, direction: string, enabled: int, created_at: string, updated_at: string}>,
     *     unresolved: list<array{id: int, provider: string, remote_key: string, tag_id: int}>,
     *     counts: array{named: int, catalog: int, sole: int, copies: int, collapsed: int}
     * }>
     */
    private function plan(SqliteConnection $db, array $connections, array $links): Result
    {
        $typeById = [];
        foreach ($connections as $connection) {
            $typeById[RowCast::int($connection['id'] ?? null)] = strtolower(RowCast::string($connection['type'] ?? null));
        }

        $placed = [];
        $unresolved = [];
        $counts = ['named' => 0, 'catalog' => 0, 'sole' => 0, 'copies' => 0, 'collapsed' => 0];
        $survivors = [];
        foreach ($links as $link) {
            $id = RowCast::int($link['id'] ?? null);
            $provider = strtolower(trim(RowCast::string($link['provider'] ?? null)));
            $key = RowCast::string($link['remote_key'] ?? null);
            $named = RowCast::nullableInt($link['connection_id'] ?? null);

            if ($named !== null) {
                $targets = [$named];
                $counts['named']++;
            } else {
                $targets = [];
                foreach ($connections as $connection) {
                    if (RowCast::string($connection['type'] ?? null) !== $provider
                        || RowCast::nullableString($connection['deleted_at'] ?? null) !== null
                        || !RowCast::bool($connection['enabled'] ?? null)
                    ) {
                        continue;
                    }
                    $connectionId = RowCast::int($connection['id'] ?? null);
                    $match = $this->catalogMatch($db, $connectionId, $provider, $key);
                    if ($match->isFailure()) {
                        return $match;
                    }
                    if ($match->getValue() !== []) {
                        $targets[] = $connectionId;
                    }
                }
                if ($targets !== []) {
                    $counts['catalog']++;
                    $counts['copies'] += count($targets) - 1;
                } else {
                    $ofType = array_values(array_filter(
                        $connections,
                        static fn(array $connection): bool => RowCast::string($connection['type'] ?? null) === $provider
                            && RowCast::nullableString($connection['deleted_at'] ?? null) === null,
                    ));
                    if (count($ofType) === 1) {
                        $targets = [RowCast::int($ofType[0]['id'] ?? null)];
                        $counts['sole']++;
                    }
                }
            }

            if ($targets === []) {
                $unresolved[] = [
                    'id' => $id,
                    'provider' => $provider,
                    'remote_key' => $key,
                    'tag_id' => RowCast::int($link['tag_id'] ?? null),
                ];
                continue;
            }

            foreach ($targets as $connectionId) {
                $type = $typeById[$connectionId] ?? $provider;
                $match = $this->catalogMatch($db, $connectionId, $type, $key);
                if ($match->isFailure()) {
                    return $match;
                }
                $catalog = $match->getValue();
                $canonicalKey = $catalog['key'] ?? $key;
                $name = $catalog['name'] ?? self::fallbackName($type, $key);
                // The key column compares without case, as Plex matches labels, so the pair does.
                $pair = $connectionId . "\0" . strtolower($canonicalKey);
                $placed[] = [
                    'old_id' => $id,
                    'connection_id' => $connectionId,
                    'type' => $type,
                    'key' => $canonicalKey,
                    'name' => $name,
                    'tag_id' => RowCast::int($link['tag_id'] ?? null),
                    'pair' => $pair,
                ];

                $direction = RowCast::string($link['direction'] ?? null);
                $enabled = RowCast::bool($link['enabled'] ?? null) ? 1 : 0;
                $existing = $survivors[$pair] ?? null;
                if ($existing === null) {
                    $survivors[$pair] = [
                        'old_id' => $id,
                        'connection_id' => $connectionId,
                        'key' => $canonicalKey,
                        'name' => $name,
                        'tag_id' => RowCast::int($link['tag_id'] ?? null),
                        'direction' => $direction,
                        'enabled' => $enabled,
                        'created_at' => RowCast::string($link['created_at'] ?? null),
                        'updated_at' => RowCast::string($link['updated_at'] ?? null),
                    ];
                    continue;
                }

                // Links arrive in id order, so the first holder of a pair is the older one
                // unless its creation time says otherwise.
                $counts['collapsed']++;
                $older = strcmp(RowCast::string($link['created_at'] ?? null), $existing['created_at']) < 0;
                $merged = $older
                    ? [
                        'old_id' => $id,
                        'connection_id' => $connectionId,
                        'key' => $canonicalKey,
                        'name' => $name,
                        'tag_id' => RowCast::int($link['tag_id'] ?? null),
                        'direction' => $direction,
                        'enabled' => $enabled,
                        'created_at' => RowCast::string($link['created_at'] ?? null),
                        'updated_at' => RowCast::string($link['updated_at'] ?? null),
                    ]
                    : $existing;
                $merged['direction'] = self::unionDirection($existing['direction'], $direction);
                $merged['enabled'] = max($existing['enabled'], $enabled);
                $survivors[$pair] = $merged;
            }
        }

        return Result::successWithArray([
            'links' => $placed,
            'survivors' => $survivors,
            'unresolved' => $unresolved,
            'counts' => $counts,
        ]);
    }

    /**
     * The catalog's own key and name for a remote tag on one connection, or an empty array
     * when the catalog does not hold it. A key may be either form, the id or the name.
     *
     * @return Result<array{key?: string, name?: string}>
     */
    private function catalogMatch(SqliteConnection $db, int $connectionId, string $type, string $key): Result
    {
        $mediaServer = in_array($type, self::MEDIA_SERVER_TYPES, true);
        $sql = $mediaServer
            ? 'SELECT name AS catalog_key, name FROM mediaserver_labels
                WHERE connection_id = :connection_id AND (name = :key COLLATE NOCASE OR remote_tag_id = :key)
                ORDER BY name = :key COLLATE NOCASE DESC, id'
            : 'SELECT remote_tag_id AS catalog_key, name FROM mediamanager_tags
                WHERE connection_id = :connection_id AND (remote_tag_id = :key OR name = :key COLLATE NOCASE)
                ORDER BY remote_tag_id = :key DESC, id';
        $rows = $this->rows($db, $sql, [':connection_id' => $connectionId, ':key' => $key]);
        if ($rows->isFailure()) {
            return $rows;
        }
        $row = $rows->getValue()[0] ?? null;
        if ($row === null) {
            return Result::successWithArray([]);
        }

        return Result::successWithArray([
            'key' => RowCast::string($row['catalog_key'] ?? null),
            'name' => RowCast::string($row['name'] ?? null),
        ]);
    }

    /**
     * The remote name a link carries when the catalog does not hold its key. A media-server
     * key and a typed Servarr label are names already. A bare Servarr id names nothing.
     */
    private static function fallbackName(string $type, string $key): string
    {
        if (in_array($type, self::MEDIA_SERVER_TYPES, true) || !ctype_digit($key)) {
            return $key;
        }

        return '';
    }

    /** The direction that keeps every pull and every push the collapsed links made. */
    private static function unionDirection(string $first, string $second): string
    {
        $pulls = in_array($first, ['inbound', 'bidirectional'], true) || in_array($second, ['inbound', 'bidirectional'], true);
        $pushes = in_array($first, ['outbound', 'bidirectional'], true) || in_array($second, ['outbound', 'bidirectional'], true);

        return match (true) {
            $pulls && $pushes => 'bidirectional',
            $pushes => 'outbound',
            default => 'inbound',
        };
    }

    /**
     * Builds the new table, one row per surviving pair, and swaps it in.
     *
     * The first pair an old link survives on keeps the old id, so its `mapping:N` assignments
     * and queued pushes stay attached. Every other pair takes a new id.
     *
     * @param list<array{old_id: int, connection_id: int, type: string, key: string, name: string, tag_id: int, pair: string}> $links
     * @param array<string, array{old_id: int, connection_id: int, key: string, name: string, tag_id: int, direction: string, enabled: int, created_at: string, updated_at: string}> $survivors
     * @return Result<array<string, int>> the new id of each pair
     */
    private function rebuild(SqliteConnection $db, array $links, array $survivors): Result
    {
        $nextDdl = str_replace('CREATE TABLE tag_mappings', 'CREATE TABLE tag_mappings_next', self::TAG_MAPPINGS_DDL);
        if (!$db->exec($nextDdl)) {
            return $this->failure('Could not create the rebuilt tag link table: ' . $db->lastErrorMsg());
        }
        // A new id starts above every id the old table ever issued, so no `mapping:N` left
        // behind in an assignment or a push can name a different link.
        $issued = $this->run(
            $db,
            "INSERT INTO sqlite_sequence (name, seq)
             SELECT 'tag_mappings_next', MAX(COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'tag_mappings'), 0),
                                             COALESCE((SELECT MAX(id) FROM tag_mappings), 0))",
            [],
        );
        if ($issued->isFailure()) {
            return $issued;
        }

        $keptIds = [];
        $ordered = [];
        foreach ($survivors as $pair => $survivor) {
            if (!isset($keptIds[$survivor['old_id']])) {
                $keptIds[$survivor['old_id']] = $pair;
                $ordered[] = [$pair, $survivor['old_id']];
            }
        }
        foreach ($survivors as $pair => $survivor) {
            if ($keptIds[$survivor['old_id']] !== $pair) {
                $ordered[] = [$pair, null];
            }
        }

        $idByPair = [];
        foreach ($ordered as [$pair, $keptId]) {
            $survivor = $survivors[$pair];
            $insert = $this->run(
                $db,
                'INSERT INTO tag_mappings_next
                    (id, connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at)
                 VALUES (:id, :connection_id, :remote_key, :remote_name, :direction, :tag_id, :enabled, :created_at, :updated_at)',
                [
                    ':id' => $keptId,
                    ':connection_id' => $survivor['connection_id'],
                    ':remote_key' => $survivor['key'],
                    ':remote_name' => $survivor['name'],
                    ':direction' => $survivor['direction'],
                    ':tag_id' => $survivor['tag_id'],
                    ':enabled' => $survivor['enabled'],
                    ':created_at' => $survivor['created_at'],
                    ':updated_at' => $survivor['updated_at'],
                ],
            );
            if ($insert->isFailure()) {
                return $insert;
            }
            $idByPair[$pair] = $keptId ?? $db->lastInsertRowID();
        }

        // A queued push belongs to one connection's copy of a link. A link that was split or
        // folded into another loses its queue, and the difference pass queues what is owed.
        $copiesByOldId = [];
        foreach ($links as $link) {
            $copiesByOldId[$link['old_id']] = ($copiesByOldId[$link['old_id']] ?? 0) + 1;
        }
        foreach ($copiesByOldId as $oldId => $copies) {
            if ($copies === 1 && isset($keptIds[$oldId])) {
                continue;
            }
            $dropped = $this->run($db, 'DELETE FROM tag_pushes WHERE mapping_id = :id', [':id' => $oldId]);
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }

        foreach ([
            'DROP TABLE tag_mappings',
            'ALTER TABLE tag_mappings_next RENAME TO tag_mappings',
            ...self::TAG_MAPPINGS_INDEXES,
        ] as $sql) {
            if (!$db->exec($sql)) {
                return $this->failure('Could not swap in the rebuilt tag link table: ' . $db->lastErrorMsg());
            }
        }

        return Result::successWithArray($idByPair);
    }

    /**
     * Moves each old link's pulled assignments to the link that now owns each title's
     * connection, and returns the rows written.
     *
     * @param list<array{old_id: int, connection_id: int, type: string, key: string, name: string, tag_id: int, pair: string}> $links
     * @param array<string, array{old_id: int, connection_id: int, key: string, name: string, tag_id: int, direction: string, enabled: int, created_at: string, updated_at: string}> $survivors
     * @param array<string, int> $idByPair
     * @return Result<int>
     */
    private function moveAssignments(SqliteConnection $db, array $links, array $survivors, array $idByPair): Result
    {
        $byOldId = [];
        foreach ($links as $link) {
            $byOldId[$link['old_id']][] = $link;
        }
        $liveIds = array_flip(array_values($idByPair));

        $moved = 0;
        foreach ($byOldId as $oldId => $placements) {
            $source = 'mapping:' . $oldId;
            $holders = [];
            foreach ($placements as $placement) {
                $holders[] = self::holdersSql($placement['type'], $placement['connection_id']);
                $targetId = $idByPair[$placement['pair']];
                if ($targetId === $oldId) {
                    continue;
                }
                $copied = $this->copyAssignments(
                    $db,
                    $source,
                    $targetId,
                    $survivors[$placement['pair']]['tag_id'],
                    ' AND media_title_id IN (' . self::holdersSql($placement['type'], $placement['connection_id']) . ')',
                );
                if ($copied->isFailure()) {
                    return $copied;
                }
                $moved += $copied->getValue();
            }

            $anyHolder = implode(' UNION ', $holders);
            if (isset($liveIds[$oldId])) {
                // The old id kept its first pair. What another copy took over leaves it, and a
                // title no connection places stays.
                $own = null;
                foreach ($placements as $placement) {
                    if ($idByPair[$placement['pair']] === $oldId) {
                        $own = $placement;
                        break;
                    }
                }
                if ($own === null || count($placements) === 1) {
                    continue;
                }
                /* sql-identifier: holdersSql() builds each subquery from a literal table and an integer id */
                $removed = $this->run(
                    $db,
                    "DELETE FROM media_title_tags
                      WHERE source_kind = 'integration' AND source_key = :source
                        AND media_title_id NOT IN (" . self::holdersSql($own['type'], $own['connection_id']) . ")
                        AND media_title_id IN ({$anyHolder})",
                    [':source' => $source],
                );
                if ($removed->isFailure()) {
                    return $removed;
                }
                continue;
            }

            // The old id is gone. A title no connection places goes with the first placement.
            $first = $placements[0];
            $orphans = $this->copyAssignments(
                $db,
                $source,
                $idByPair[$first['pair']],
                $survivors[$first['pair']]['tag_id'],
                " AND media_title_id NOT IN ({$anyHolder})",
            );
            if ($orphans->isFailure()) {
                return $orphans;
            }
            $moved += $orphans->getValue();
            $removed = $this->run(
                $db,
                "DELETE FROM media_title_tags WHERE source_kind = 'integration' AND source_key = :source",
                [':source' => $source],
            );
            if ($removed->isFailure()) {
                return $removed;
            }
        }

        return Result::successWithInt($moved);
    }

    /** @return Result<int> */
    private function copyAssignments(SqliteConnection $db, string $source, int $targetId, int $tagId, string $titleFilter): Result
    {
        /* sql-identifier: the title filter is built from holdersSql(), a literal table and an integer id */
        return $this->run(
            $db,
            "INSERT OR IGNORE INTO media_title_tags
                (media_title_id, tag_id, source_kind, source_key, assigned_by_user_id, reason, created_at, updated_at)
             SELECT media_title_id, :tag_id, 'integration', :target, assigned_by_user_id, reason, created_at, updated_at
               FROM media_title_tags
              WHERE source_kind = 'integration' AND source_key = :source{$titleFilter}",
            [':tag_id' => $tagId, ':target' => 'mapping:' . $targetId, ':source' => $source],
        );
    }

    /** The titles a connection's satellite rows place, as a subquery. */
    private static function holdersSql(string $type, int $connectionId): string
    {
        $table = in_array($type, self::MEDIA_SERVER_TYPES, true) ? 'mediaserver_titles' : 'mediamanager_titles';

        return 'SELECT media_title_id FROM ' . $table . ' WHERE connection_id = ' . $connectionId;
    }

    /**
     * @param array<string, int|string|null> $bindings
     * @return Result<list<array<string, mixed>>>
     */
    private function rows(SqliteConnection $db, string $sql, array $bindings): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare a tag link read: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        self::bind($statement, $bindings);
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return $this->failure('Could not read tag links: ' . $error);
        }
        $fetched = $result->fetchAll(SQLITE3_ASSOC);
        $result->finalize();
        $rows = [];
        foreach ($fetched === false ? [] : $fetched as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }
        }
        $statement->close();

        return Result::successWithArray($rows);
    }

    /**
     * @param array<string, int|string|null> $bindings
     * @return Result<int> rows changed
     */
    private function run(SqliteConnection $db, string $sql, array $bindings): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare a tag link write: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        self::bind($statement, $bindings);
        if ($statement->execute() === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return $this->failure('Could not rewrite tag links: ' . $error);
        }
        $changed = $db->changes();
        $statement->close();

        return Result::successWithInt($changed);
    }

    /** @param array<string, int|string|null> $bindings */
    private static function bind(SqliteStatement $statement, array $bindings): void
    {
        foreach ($bindings as $name => $value) {
            $statement->bindValue($name, $value, match (true) {
                $value === null => SQLITE3_NULL,
                is_int($value) => SQLITE3_INTEGER,
                default => SQLITE3_TEXT,
            });
        }
    }

    /** @return Result<never> */
    private function failure(string $message): Result
    {
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
