<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * Persistence for `tag_sync_connections`, one row of tag sync settings per connection.
 *
 * A connection with no row reads as {@see TagSyncSettings::defaults()}. Every write names
 * every settings column, because the table has no column defaults. An own schedule's interval
 * is not a column here, because its schedule row holds it.
 */
final class TagSyncSettingsRepository
{
    private const string CATEGORY = self::class;

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Every enabled connection of the given types, in the order of `$types` and then by
     * name, each with its saved settings or the defaults.
     *
     * @param list<string> $types
     * @return Result<list<TagSyncConnection>>
     */
    public function listConnections(array $types): Result
    {
        return $this->connections($types, null, false);
    }

    /**
     * One connection of the given types with its settings, or null when the id names no such
     * connection. A disabled connection counts only when `$includeDisabled` is set.
     *
     * @param list<string> $types
     * @return Result<TagSyncConnection|null>
     */
    public function findConnection(int $connectionId, array $types, bool $includeDisabled = false): Result
    {
        $found = $this->connections($types, $connectionId, $includeDisabled);
        if ($found->isFailure()) {
            return $found;
        }

        return Result::successWithNullableObject(
            $found->getValue()[0] ?? null,
            TagSyncConnection::class,
            'Tag sync connection looked up.',
            LogLevel::Debug,
        );
    }

    /**
     * Writes every settings column of one connection. The first save stamps `created_at`,
     * and a later save keeps it along with the last run and its error.
     *
     * @return Result<null>
     */
    public function save(TagSyncSettings $settings): Result
    {
        $filtersJson = Json::encodeValue($settings->filters->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($filtersJson === null) {
            return Result::invalidArgumentFailure('A filter value is not valid UTF-8 text.');
        }
        $now = DbClock::now();

        $saved = $this->runner->execute(
            'INSERT INTO tag_sync_connections
                (connection_id, sync_kind, direction_kind, schedule_kind, scope_kind,
                 filters_json, clean_separators, smart_case, keep_short_upper, random_colors,
                 random_icons, link_same_names, remote_delete_kind, created_at, updated_at, group_colors, group_icons, show_in_media_panel, color, icon)
             VALUES
                (:connection_id, :sync_kind, :direction_kind, :schedule_kind, :scope_kind,
                 :filters_json, :clean_separators, :smart_case, :keep_short_upper, :random_colors,
                 :random_icons, :link_same_names, :remote_delete_kind, :now, :now, :group_colors, :group_icons, :show_in_media_panel, :color, :icon)
             ON CONFLICT (connection_id) DO UPDATE SET
                sync_kind = excluded.sync_kind,
                direction_kind = excluded.direction_kind,
                schedule_kind = excluded.schedule_kind,
                scope_kind = excluded.scope_kind,
                filters_json = excluded.filters_json,
                clean_separators = excluded.clean_separators,
                smart_case = excluded.smart_case,
                keep_short_upper = excluded.keep_short_upper,
                random_colors = excluded.random_colors,
                random_icons = excluded.random_icons,
                group_colors = excluded.group_colors,
                group_icons = excluded.group_icons,
                color = excluded.color,
                icon = excluded.icon,
                show_in_media_panel = excluded.show_in_media_panel,
                link_same_names = excluded.link_same_names,
                remote_delete_kind = excluded.remote_delete_kind,
                updated_at = excluded.updated_at',
            [
                ':connection_id' => [$settings->connectionId, SQLITE3_INTEGER],
                ':sync_kind' => [$settings->mode->value, SQLITE3_TEXT],
                ':direction_kind' => [$settings->direction->value, SQLITE3_TEXT],
                ':schedule_kind' => [$settings->schedule->value, SQLITE3_TEXT],
                ':scope_kind' => [$settings->scope->value, SQLITE3_TEXT],
                ':filters_json' => [$filtersJson, SQLITE3_TEXT],
                ':clean_separators' => [(int) $settings->cleanSeparators, SQLITE3_INTEGER],
                ':smart_case' => [(int) $settings->smartCase, SQLITE3_INTEGER],
                ':keep_short_upper' => [(int) $settings->keepShortUpper, SQLITE3_INTEGER],
                ':random_colors' => [(int) $settings->randomColors, SQLITE3_INTEGER],
                ':random_icons' => [(int) $settings->randomIcons, SQLITE3_INTEGER],
                ':group_colors' => [(int) $settings->groupColors, SQLITE3_INTEGER],
                ':group_icons' => [(int) $settings->groupIcons, SQLITE3_INTEGER],
                ':color' => [$settings->color, $settings->color === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':icon' => [$settings->icon, $settings->icon === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':show_in_media_panel' => [(int) $settings->showInMediaPanel, SQLITE3_INTEGER],
                ':link_same_names' => [(int) $settings->linkSameNames, SQLITE3_INTEGER],
                ':remote_delete_kind' => [$settings->remoteDelete->value, SQLITE3_TEXT],
                ':now' => [$now, SQLITE3_TEXT],
            ],
            'save',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($saved->isFailure()) {
            return $saved;
        }

        return Result::success('Tag sync settings saved for connection ' . $settings->connectionId . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Records when a connection's sync last ran and what stopped it, null for a run that
     * finished. A connection with no saved settings gets a row of the defaults, because every
     * settings column is required, so its settings read as they did before.
     *
     * @return Result<null>
     */
    public function recordRun(int $connectionId, ?string $error): Result
    {
        $defaults = TagSyncSettings::defaults($connectionId);
        $now = DbClock::now();

        $recorded = $this->runner->execute(
            'INSERT INTO tag_sync_connections
                (connection_id, sync_kind, direction_kind, schedule_kind, scope_kind,
                 filters_json, clean_separators, smart_case, keep_short_upper, random_colors,
                 random_icons, link_same_names, remote_delete_kind, last_run_at, last_error,
                 created_at, updated_at, group_colors, group_icons, show_in_media_panel)
             VALUES
                (:connection_id, :sync_kind, :direction_kind, :schedule_kind, :scope_kind,
                 json_array(), :clean_separators, :smart_case, :keep_short_upper, :random_colors,
                 :random_icons, :link_same_names, :remote_delete_kind, :now, :error, :now, :now,
                 :group_colors, :group_icons, :show_in_media_panel)
             ON CONFLICT (connection_id) DO UPDATE SET
                last_run_at = excluded.last_run_at,
                last_error = excluded.last_error',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':sync_kind' => [$defaults->mode->value, SQLITE3_TEXT],
                ':direction_kind' => [$defaults->direction->value, SQLITE3_TEXT],
                ':schedule_kind' => [$defaults->schedule->value, SQLITE3_TEXT],
                ':scope_kind' => [$defaults->scope->value, SQLITE3_TEXT],
                ':clean_separators' => [(int) $defaults->cleanSeparators, SQLITE3_INTEGER],
                ':smart_case' => [(int) $defaults->smartCase, SQLITE3_INTEGER],
                ':keep_short_upper' => [(int) $defaults->keepShortUpper, SQLITE3_INTEGER],
                ':random_colors' => [(int) $defaults->randomColors, SQLITE3_INTEGER],
                ':random_icons' => [(int) $defaults->randomIcons, SQLITE3_INTEGER],
                ':group_colors' => [(int) $defaults->groupColors, SQLITE3_INTEGER],
                ':group_icons' => [(int) $defaults->groupIcons, SQLITE3_INTEGER],
                ':show_in_media_panel' => [(int) $defaults->showInMediaPanel, SQLITE3_INTEGER],
                ':link_same_names' => [(int) $defaults->linkSameNames, SQLITE3_INTEGER],
                ':remote_delete_kind' => [$defaults->remoteDelete->value, SQLITE3_TEXT],
                ':error' => $error === null ? [null, SQLITE3_NULL] : [$error, SQLITE3_TEXT],
                ':now' => [$now, SQLITE3_TEXT],
            ],
            'recordRun',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($recorded->isFailure()) {
            return $recorded;
        }

        return Result::success('Tag sync run recorded for connection ' . $connectionId . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * @param list<string> $types
     * @return Result<list<TagSyncConnection>>
     */
    private function connections(array $types, ?int $connectionId, bool $includeDisabled): Result
    {
        if ($types === []) {
            return Result::successWithArray([], 'No connection types sync tags.', LogLevel::Debug);
        }

        $placeholders = [];
        $order = [];
        $bindings = [];
        foreach (array_values($types) as $index => $type) {
            $placeholder = ':type' . $index;
            $placeholders[] = $placeholder;
            $order[] = 'WHEN ' . $placeholder . ' THEN ' . $index;
            $bindings[$placeholder] = [$type, SQLITE3_TEXT];
        }
        $idPredicate = '';
        if ($connectionId !== null) {
            $idPredicate = ' AND c.id = :connection_id';
            $bindings[':connection_id'] = [$connectionId, SQLITE3_INTEGER];
        }

        $livePredicate = $includeDisabled ? 'c.deleted_at IS NULL' : ConnectionInUseSql::row('c');

        /* sql-identifier: runs of named placeholders, one per bound connection type, and literal id and enabled predicates */
        $rows = $this->runner->fetchAll(
            'SELECT c.id, c.name, c.type, s.*
               FROM connections c
               LEFT JOIN tag_sync_connections s ON s.connection_id = c.id
              WHERE ' . $livePredicate . '
                AND c.type IN (' . implode(', ', $placeholders) . ')' . $idPredicate . '
              ORDER BY CASE c.type ' . implode(' ', $order) . ' END, c.name COLLATE NOCASE, c.id',
            $bindings,
            'connections',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $connections = [];
        foreach ($rows->getValue() as $row) {
            $settings = $this->settingsFromRow($row);
            if ($settings->isFailure()) {
                return $settings;
            }
            $connections[] = TagSyncConnection::fromRow($row, $settings->getValue());
        }

        return Result::successWithArray($connections, 'Tag sync connections loaded.', LogLevel::Debug);
    }

    /**
     * The saved settings of a joined row, or the defaults when the connection has none.
     *
     * @param array<string, mixed> $row
     * @return Result<TagSyncSettings>
     */
    private function settingsFromRow(array $row): Result
    {
        $connectionId = RowCast::int($row['id'] ?? null);
        if (($row['connection_id'] ?? null) === null) {
            return Result::successWithObject(TagSyncSettings::defaults($connectionId));
        }

        $filters = TagFilterSet::fromJson(RowCast::string($row['filters_json'] ?? null));
        if ($filters->isFailure()) {
            return Result::unexpectedValueFailure(
                'The saved tag filters of connection ' . $connectionId . ' no longer validate. '
                . ReaderMessage::of($filters),
            )->withCause($filters)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::successWithObject(TagSyncSettings::fromRow($row, $filters->getValue()));
    }
}
