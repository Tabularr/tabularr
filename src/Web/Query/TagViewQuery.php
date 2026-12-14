<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Remote\HeldTagLink;
use App\Library\TitleTags\Sync\RuleTagSendService;
use App\Library\TitleTags\Sync\TagReviewService;
use App\Library\TitleTags\Sync\TagSkipRepository;
use App\Library\TitleTags\Sync\TagSyncEngine;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncPlanRow;
use App\Library\TitleTags\Sync\TagSyncRowKind;
use App\Library\TitleTags\Sync\TagSyncSettingsService;

/** Reads the server-sorted pages behind the title tag navigation. */
final class TagViewQuery
{
    private const string CATEGORY = self::class;

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TagSyncEngine $syncEngine,
        private readonly TagSyncSettingsService $settingsService,
        private readonly TagReviewService $reviewService,
        private readonly TagSkipRepository $skips,
        private readonly ResultHandler $resultHandler,
        private readonly RuleTagSendService $ruleTagSends,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * Reads All tags, Local only, Archived, a group or Ungrouped.
     *
     * @return Result<TagViewPage<TagViewTagRow>>
     */
    public function tags(string $view, string $sort = 'tag', string $dir = 'asc', string $q = '', int $page = 1, int $per = 25): Result
    {
        $groupId = null;
        if (str_starts_with($view, 'group:')) {
            $groupId = filter_var(substr($view, 6), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($groupId === false) {
                return Result::invalidArgumentFailure('Choose a group.');
            }
            $view = 'group';
        }
        if (!in_array($view, ['all', 'local', 'archived', 'group', 'ungrouped', 'panel:shown', 'panel:hidden'], true) || ($view === 'group' && $groupId === null)) {
            return Result::invalidArgumentFailure('Choose a tag view.');
        }

        $conditions = [$view === 'archived' ? 't.is_archived = 1' : 't.is_archived = 0'];
        $bindings = [];
        if ($view === 'local') {
            // A deleted connection's link is not shown and the sync ignores it, so it leaves the tag local.
            $conditions[] = 'NOT EXISTS (SELECT 1 FROM tag_mappings m JOIN connections c ON c.id = m.connection_id
                WHERE m.tag_id = t.id AND c.deleted_at IS NULL)';
        } elseif ($view === 'group') {
            $conditions[] = 't.group_id = :group_id';
            $bindings[':group_id'] = [$groupId, SQLITE3_INTEGER];
        } elseif ($view === 'ungrouped') {
            $conditions[] = 't.group_id IS NULL';
        } elseif ($view === 'panel:shown' || $view === 'panel:hidden') {
            $conditions[] = 't.show_in_media_panel = :panel_visibility';
            $bindings[':panel_visibility'] = [(int) ($view === 'panel:shown'), SQLITE3_INTEGER];
        }
        $search = self::search($q);
        if ($search !== null) {
            $conditions[] = "(t.label LIKE :search ESCAPE '\\' COLLATE NOCASE
                OR EXISTS (SELECT 1 FROM tag_mappings m WHERE m.tag_id = t.id
                    AND m.remote_name LIKE :search ESCAPE '\\' COLLATE NOCASE))";
            $bindings[':search'] = [$search, SQLITE3_TEXT];
        }
        $where = implode(' AND ', $conditions);
        $count = $this->runner->fetchOne(
            "SELECT COUNT(*) AS total FROM tags t WHERE {$where}",
            $bindings,
            'tag view count',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($count->isFailure()) {
            return $count;
        }

        $order = self::tagOrder($view, $sort);
        $direction = self::direction($dir);
        [$page, $per, $offset] = self::pagination($page, $per);
        /* sql-identifier: tagOrder and direction return only fixed SQL expressions selected by this class */
        $rows = $this->runner->fetchAll(
            "WITH usage AS (
                SELECT tag_id, COUNT(DISTINCT media_title_id) AS title_count,
                       SUM(source_kind = 'manual') AS manual_assignment_count,
                       SUM(source_kind = 'rule') AS rule_assignment_count
                  FROM media_title_tags GROUP BY tag_id
             )
             SELECT t.*, g.name AS group_name, ac.name AS archive_connection_name, ac.type AS archive_connection_type,
                    COALESCE(u.title_count, 0) AS title_count,
                    COALESCE(u.manual_assignment_count, 0) AS manual_assignment_count,
                    COALESCE(u.rule_assignment_count, 0) AS rule_assignment_count
               FROM tags t
               LEFT JOIN usage u ON u.tag_id = t.id
               LEFT JOIN tag_groups g ON g.id = t.group_id
               LEFT JOIN connections ac ON ac.id = t.archive_connection_id
              WHERE {$where}
              ORDER BY {$order} {$direction}, t.label_normalized, t.id
              LIMIT :limit OFFSET :offset",
            [
                ...$bindings,
                ':limit' => [$per, SQLITE3_INTEGER],
                ':offset' => [$offset, SQLITE3_INTEGER],
            ],
            'tag view rows',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $links = $this->linksFor($rows->getValue());
        if ($links->isFailure()) {
            return $links;
        }
        $items = [];
        foreach ($rows->getValue() as $row) {
            $items[] = TagViewTagRow::fromRow($row, $links->getValue()[RowCast::int($row['id'] ?? null)] ?? []);
        }

        return Result::successWithObject(new TagViewPage(
            $items,
            RowCast::int($count->getValue()['total'] ?? null),
            $page,
            $per,
        ));
    }

    /**
     * Reads one connection's Imported, Skipped or All rows, with the count of each state.
     *
     * Skipped and All come from the sync preview, which an Off connection runs as if it were
     * on Review. A preview that fails costs Imported its other two counts alone.
     *
     * @return Result<TagViewPage<TagViewRemoteRow>>
     */
    public function app(
        int $connectionId,
        string $state = 'imported',
        string $sort = 'titles',
        string $dir = 'desc',
        string $q = '',
        int $page = 1,
        int $per = 25,
    ): Result {
        if (!in_array($state, ['imported', 'skipped', 'all'], true)) {
            return Result::invalidArgumentFailure('Choose a connection tag state.');
        }
        $connection = $this->settingsService->connection($connectionId);
        if ($connection->isFailure()) {
            return $connection;
        }
        $connection = $connection->getValue();

        $imported = $this->imported($connectionId);
        if ($imported->isFailure()) {
            return $imported;
        }
        $importedRows = $imported->getValue();
        $counts = ['imported' => count($importedRows)];

        $input = $connection->settings->mode === TagSyncMode::Off ? ['mode' => 'review'] : null;
        $preview = $this->syncEngine->preview($connectionId, $input);
        if ($preview->isFailure()) {
            if ($state !== 'imported') {
                return $preview;
            }
            $preview->log($this->resultHandler, __METHOD__);

            return Result::successWithObject(self::remotePage($importedRows, $sort, $dir, $q, $page, $per, $counts));
        }
        $dates = $this->skips->datesFor($connectionId);
        if ($dates->isFailure()) {
            return $dates;
        }
        $skipped = [];
        foreach ($preview->getValue()->rowsOf(TagSyncRowKind::Skip) as $row) {
            $skipped[] = TagViewRemoteRow::fromPlan(
                $connectionId,
                $connection->name,
                $connection->type,
                $row,
                'skipped',
                $dates->getValue()[UnicodeLower::lower($row->remoteKey)] ?? null,
            );
        }
        $newRows = [
            ...$preview->getValue()->rowsOf(TagSyncRowKind::Review),
            ...$preview->getValue()->rowsOf(TagSyncRowKind::Import),
        ];
        $counts += ['skipped' => count($skipped), 'all' => count($importedRows) + count($skipped) + count($newRows)];

        $items = match ($state) {
            'imported' => $importedRows,
            'skipped' => $skipped,
            default => [...$importedRows, ...$skipped],
        };
        if ($state === 'all') {
            $appearances = $this->appearances($newRows);
            if ($appearances->isFailure()) {
                return $appearances;
            }
            foreach ($newRows as $row) {
                $look = $row->tagId === null ? null : ($appearances->getValue()[$row->tagId] ?? null);
                $items[] = TagViewRemoteRow::fromPlan(
                    $connectionId,
                    $connection->name,
                    $connection->type,
                    $row,
                    'new',
                    null,
                    $look['color'] ?? null,
                    $look['icon'] ?? null,
                );
            }
        }

        return Result::successWithObject(self::remotePage($items, $sort, $dir, $q, $page, $per, $counts));
    }

    /**
     * Reads the remote tags waiting for review, of every Review connection or of one.
     *
     * A connection whose plan fails is a failure row, and the others still list. The counts
     * are `all` and `app:{id}` for each connection with rows, before the connection filter.
     *
     * @return Result<TagViewPage<TagViewRemoteRow>>
     */
    public function review(
        string $sort = 'titles',
        string $dir = 'desc',
        string $q = '',
        int $page = 1,
        int $per = 25,
        ?int $connectionId = null,
    ): Result {
        $rows = $this->reviewRows($connectionId);
        if ($rows->isFailure()) {
            return $rows;
        }
        [$items, $counts, $failures] = $rows->getValue();

        return Result::successWithObject(self::remotePage($items, $sort, $dir, $q, $page, $per, $counts, $failures));
    }

    /** Reads unlinked app tags across active connections, even after they leave their catalog.
     * @return Result<TagViewPage<TagViewRemoteRow>>
     */
    public function unlinked(string $sort = 'remote', string $dir = 'asc', string $q = '', int $page = 1, int $per = 25): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            'SELECT k.connection_id, c.name AS connection_name, c.type AS connection_type,
                    k.remote_key, k.skip_kind, k.created_at,
                    COALESCE((SELECT name FROM mediamanager_tags mt
                               WHERE mt.connection_id = k.connection_id AND mt.remote_tag_id = k.remote_key),
                             (SELECT name FROM mediaserver_labels ml
                               WHERE ml.connection_id = k.connection_id AND UNICODE_LOWER(ml.name) = UNICODE_LOWER(k.remote_key)
                               ORDER BY ml.id LIMIT 1), k.remote_key) AS remote_name,
                    COALESCE((SELECT title_count FROM mediamanager_tags mt
                               WHERE mt.connection_id = k.connection_id AND mt.remote_tag_id = k.remote_key),
                             (SELECT MAX(title_count) FROM mediaserver_labels ml
                               WHERE ml.connection_id = k.connection_id AND UNICODE_LOWER(ml.name) = UNICODE_LOWER(k.remote_key)), 0) AS title_count
               FROM tag_remote_skips k
               JOIN connections c ON c.id = k.connection_id
              WHERE ' . ConnectionInUseSql::row('c') . ' AND k.skip_kind = :kind',
            [':kind' => ['unlinked', SQLITE3_TEXT]],
            'unlinked connection tags',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithObject(self::remotePage(
            array_map(TagViewRemoteRow::unlinked(...), $rows->getValue()),
            $sort,
            $dir,
            $q,
            $page,
            $per,
        ));
    }

    /**
     * Every review row the list shows under a search and a connection filter, on all pages,
     * as the selection Import All and Skip All act on.
     *
     * @return Result<list<array{connection_id: int, remote_key: string}>>
     */
    public function reviewSelection(string $q = '', ?int $connectionId = null): Result
    {
        $rows = $this->reviewRows($connectionId);
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(
            static fn(TagViewRemoteRow $row): array => ['connection_id' => $row->connectionId, 'remote_key' => $row->remoteKey],
            self::searched($rows->getValue()[0], $q),
        ), 'Review selection loaded.', LogLevel::Debug);
    }

    /**
     * The tags here a remote tag can be linked to by hand, every tag not archived, by label.
     *
     * @return Result<list<array{id: int, label: string}>>
     */
    public function linkableTags(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT id, label FROM tags WHERE is_archived = 0 ORDER BY label_normalized, id',
            [],
            'linkable tags',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(
            static fn(array $row): array => ['id' => RowCast::int($row['id'] ?? null), 'label' => RowCast::string($row['label'] ?? null)],
            $rows->getValue(),
        ), 'Linkable tags loaded.', LogLevel::Debug);
    }

    /**
     * Every tag by label, archived ones included, for the pickers of the rule, policy and
     * export dialogs. Each dialog decides whether an archived tag is offered.
     *
     * @return Result<list<TitleTag>>
     */
    public function pickerTags(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT * FROM tags ORDER BY label_normalized, id',
            [],
            'picker tags',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(TitleTag::fromRow(...), $rows->getValue()), 'Tags loaded.', LogLevel::Debug);
    }

    /**
     * The review rows of one connection or all, unpaged, with the counts and failure rows.
     *
     * @return Result<array{0: list<TagViewRemoteRow>, 1: array<string, int>, 2: list<TagViewRemoteRow>}>
     */
    private function reviewRows(?int $connectionId): Result
    {
        $list = $this->reviewService->review();
        if ($list->isFailure()) {
            return $list;
        }
        $appearances = $this->appearances(array_map(
            static fn(array $item): TagSyncPlanRow => $item['row'],
            $list->getValue()->items,
        ));
        if ($appearances->isFailure()) {
            return $appearances;
        }
        $counts = ['all' => count($list->getValue()->items)];
        $items = [];
        foreach ($list->getValue()->items as ['connection' => $connection, 'row' => $row]) {
            $key = 'app:' . $connection->connectionId;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            if ($connectionId !== null && $connection->connectionId !== $connectionId) {
                continue;
            }
            $look = $row->tagId === null ? null : ($appearances->getValue()[$row->tagId] ?? null);
            $items[] = TagViewRemoteRow::fromPlan(
                $connection->connectionId,
                $connection->name,
                $connection->type,
                $row,
                'review',
                null,
                $look['color'] ?? null,
                $look['icon'] ?? null,
            );
        }
        $failures = [];
        foreach ($list->getValue()->failures as ['connection' => $connection, 'message' => $message]) {
            if ($connectionId === null || $connection->connectionId === $connectionId) {
                $failures[] = TagViewRemoteRow::failed($connection->connectionId, $connection->name, $connection->type, $message);
            }
        }

        return Result::successWithArray([$items, $counts, $failures], 'Review rows loaded.', LogLevel::Debug);
    }

    /**
     * One link of a connection with how many titles its pulls tagged here, which the Unlink
     * dialog states before it removes them.
     *
     * @return Result<array{row: TagViewRemoteRow, assignments: int}>
     */
    public function importedLink(int $connectionId, string $remoteKey): Result
    {
        $rows = $this->imported($connectionId, $remoteKey);
        if ($rows->isFailure()) {
            return $rows;
        }
        $row = $rows->getValue()[0] ?? null;
        if ($row === null) {
            return Result::invalidArgumentFailure('This connection tag is not linked.');
        }
        $count = $this->runner->fetchOne(
            "SELECT COUNT(*) AS total FROM media_title_tags WHERE source_kind = 'integration' AND source_key = :source_key",
            [':source_key' => ['mapping:' . $row->mappingId, SQLITE3_TEXT]],
            'link assignment count',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($count->isFailure()) {
            return $count;
        }

        return Result::successWithArray(
            ['row' => $row, 'assignments' => RowCast::int($count->getValue()['total'] ?? null)],
            'Connection tag link loaded.',
            LogLevel::Debug,
        );
    }

    /**
     * The links of one connection that `$mappingIds` names, in the order they were made, with
     * how many titles their pulls tagged here, which the Unlink dialog of a selection states.
     * An id that names no link of this connection is left out.
     *
     * @param list<int> $mappingIds
     * @return Result<array{rows: non-empty-list<TagViewRemoteRow>, assignments: int}>
     */
    public function importedLinks(int $connectionId, array $mappingIds): Result
    {
        $rows = $this->imported($connectionId);
        if ($rows->isFailure()) {
            return $rows;
        }
        $wanted = array_flip($mappingIds);
        $chosen = array_values(array_filter($rows->getValue(), static fn(TagViewRemoteRow $row): bool => isset($wanted[(int) $row->mappingId])));
        if ($chosen === []) {
            return Result::invalidArgumentFailure('None of the selected links is linked to this connection any longer.');
        }
        $keys = SqlFragment::placeholders(
            array_map(static fn(TagViewRemoteRow $row): string => 'mapping:' . $row->mappingId, $chosen),
            new SqlPlaceholderAllocator(),
            SQLITE3_TEXT,
        );
        $count = $this->runner->fetchOne(
            "SELECT COUNT(*) AS total FROM media_title_tags WHERE source_kind = 'integration' AND source_key IN ({$keys->sql})",
            $keys->bindings,
            'selected links assignment count',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($count->isFailure()) {
            return $count;
        }

        return Result::successWithArray(
            ['rows' => $chosen, 'assignments' => RowCast::int($count->getValue()['total'] ?? null)],
            'Selected links loaded.',
            LogLevel::Debug,
        );
    }

    /**
     * A page of rules or policies, or the one row `$id` names, which the On switch answers with.
     *
     * @return Result<TagViewPage<TagViewDefinitionRow>>
     */
    public function definitions(
        string $view,
        string $sort = 'name',
        string $dir = 'asc',
        string $q = '',
        int $page = 1,
        int $per = 25,
        ?int $id = null,
    ): Result {
        $filter = self::definitionFilter($view, $q, $id);
        if ($filter->isFailure()) {
            return $filter;
        }
        $where = $filter->getValue();
        $count = $this->runner->fetchOne(
            "SELECT COUNT(*) AS total FROM tag_definitions WHERE {$where->sql}",
            $where->bindings,
            'definition view count',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($count->isFailure()) {
            return $count;
        }
        $order = match ($sort) {
            'enabled' => 'enabled',
            'updated' => 'updated_at',
            'titles' => "CAST(COALESCE(json_extract(stats_json, '$.matches'), 0) AS INTEGER)",
            default => 'name_normalized',
        };
        [$page, $per, $offset] = self::pagination($page, $per);
        /* sql-identifier: the order and direction are fixed expressions selected by this class */
        $rows = $this->runner->fetchAll(
            "SELECT * FROM tag_definitions WHERE {$where->sql}
              ORDER BY {$order} " . self::direction($dir) . ', name_normalized, id
              LIMIT :limit OFFSET :offset',
            [
                ...$where->bindings,
                ':limit' => [$per, SQLITE3_INTEGER],
                ':offset' => [$offset, SQLITE3_INTEGER],
            ],
            'definition view rows',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $tags = $this->definitionTags($rows->getValue());
        if ($tags->isFailure()) {
            return $tags;
        }

        $definitions = [];
        foreach ($rows->getValue() as $row) {
            $decoded = TagViewDefinitionRow::fromRow($row, $tags->getValue()[RowCast::int($row['id'] ?? null)] ?? [])->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $definition = $decoded->getValue();
            if ($definition->rule !== null && $definition->tags !== []) {
                // A failed read only leaves the row without its notice.
                $stopped = $this->ruleTagSends->stopped($definition->tagIds())->log($this->resultHandler, __METHOD__);
                if ($stopped->isSuccess() && $stopped->getValue() !== []) {
                    $definition = $definition->withStoppedSends(array_map(RuleTagSendService::refusal(...), $stopped->getValue()));
                }
            }
            $definitions[] = $definition;
        }
        return Result::successWithObject(new TagViewPage(
            $definitions,
            RowCast::int($count->getValue()['total'] ?? null),
            $page,
            $per,
        ));
    }

    /**
     * The id, name, On state, and live output tags of every rule or policy the search matches, on
     * every page, for Enable All and Disable All. An archived tag is left out, because a rule that
     * turns on adds no archived tag.
     *
     * @return Result<list<array{id: int, name: string, enabled: bool, tag_ids: list<int>}>>
     */
    public function definitionStates(string $view, string $q = ''): Result
    {
        $filter = self::definitionFilter($view, $q, null);
        if ($filter->isFailure()) {
            return $filter;
        }
        $where = $filter->getValue();
        $rows = $this->runner->fetchAll(
            "SELECT id, name, enabled,
                    (SELECT group_concat(dt.tag_id) FROM tag_definition_tags dt JOIN tags t ON t.id = dt.tag_id AND t.is_archived = 0
                      WHERE dt.definition_id = tag_definitions.id) AS tag_ids
               FROM tag_definitions WHERE {$where->sql} ORDER BY name_normalized, id",
            $where->bindings,
            'definition states',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'id' => RowCast::int($row['id'] ?? null),
            'name' => RowCast::string($row['name'] ?? null),
            'enabled' => RowCast::bool($row['enabled'] ?? null),
            'tag_ids' => array_values(array_filter(array_map(intval(...), explode(',', RowCast::string($row['tag_ids'] ?? null))), static fn(int $id): bool => $id > 0)),
        ], $rows->getValue()));
    }

    /**
     * The WHERE clause of an automation view with its bindings: its kind, its search, and one row.
     *
     * @return Result<SqlFragment>
     */
    private static function definitionFilter(string $view, string $q, ?int $id): Result
    {
        $kind = match ($view) {
            'rules' => 'rule',
            'policies' => 'policy',
            default => null,
        };
        if ($kind === null) {
            return Result::invalidArgumentFailure('Choose an automation view.');
        }
        $bindings = [':kind' => [$kind, SQLITE3_TEXT]];
        $where = 'kind = :kind';
        $search = self::search($q);
        if ($search !== null) {
            $where .= " AND name LIKE :search ESCAPE '\\' COLLATE NOCASE";
            $bindings[':search'] = [$search, SQLITE3_TEXT];
        }
        if ($id !== null) {
            $where .= ' AND id = :id';
            $bindings[':id'] = [$id, SQLITE3_INTEGER];
        }

        return Result::successWithObject(new SqlFragment($where, $bindings));
    }

    /**
     * The tags each page rule assigns or each page policy protects, as `tags` rows by label.
     *
     * @param list<array<string, mixed>> $rows
     * @return Result<array<int, list<array<string, mixed>>>>
     */
    private function definitionTags(array $rows): Result
    {
        if ($rows === []) {
            return Result::successWithArray([]);
        }
        $slots = [];
        $bindings = [];
        foreach ($rows as $index => $row) {
            $key = ':id' . $index;
            $slots[] = $key;
            $bindings[$key] = [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER];
        }
        $in = implode(', ', $slots);
        /* sql-identifier: in is a run of named placeholders bound to page definition ids */
        $tags = $this->runner->fetchAll(
            "SELECT dt.definition_id, t.*
               FROM tag_definition_tags dt JOIN tags t ON t.id = dt.tag_id
              WHERE dt.definition_id IN ({$in})
              ORDER BY t.label_normalized, t.id",
            $bindings,
            'definition view tags',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($tags->isFailure()) {
            return $tags;
        }
        $byDefinition = [];
        foreach ($tags->getValue() as $row) {
            $byDefinition[RowCast::int($row['definition_id'] ?? null)][] = $row;
        }

        return Result::successWithArray($byDefinition);
    }

    /**
     * Loads each page tag's links with the catalog's title count for that connection.
     *
     * @param list<array<string, mixed>> $rows
     * @return Result<array<int, list<TagViewLink>>>
     */
    private function linksFor(array $rows): Result
    {
        if ($rows === []) {
            return Result::successWithArray([]);
        }
        $slots = [];
        $bindings = [];
        foreach ($rows as $index => $row) {
            $key = ':id' . $index;
            $slots[] = $key;
            $bindings[$key] = [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER];
        }
        $in = implode(', ', $slots);
        $held = HeldTagLink::appNameSql('m');
        $gone = HeldTagLink::goneSql('m');
        /* sql-identifier: in is a run of named placeholders bound to page tag ids, and HeldTagLink builds the held test from a literal alias */
        $links = $this->runner->fetchAll(
            "SELECT m.tag_id, m.id, m.connection_id, c.name AS connection_name,
                    c.type AS connection_type, m.remote_key, {$held} AS app_name, {$gone} AS app_gone,
                    COALESCE(CASE WHEN {$held} IS NOT NULL THEN m.remote_name END,
                             (SELECT name FROM mediamanager_tags mt
                               WHERE mt.connection_id = m.connection_id AND mt.remote_tag_id = m.remote_key),
                             (SELECT name FROM mediaserver_labels ml
                               WHERE ml.connection_id = m.connection_id AND UNICODE_LOWER(ml.name) = UNICODE_LOWER(m.remote_key)
                               ORDER BY ml.id LIMIT 1), m.remote_name) AS remote_name,
                    m.direction,
                    COALESCE((SELECT title_count FROM mediamanager_tags mt
                               WHERE mt.connection_id = m.connection_id AND mt.remote_tag_id = m.remote_key),
                             (SELECT MAX(title_count) FROM mediaserver_labels ml
                               WHERE ml.connection_id = m.connection_id AND UNICODE_LOWER(ml.name) = UNICODE_LOWER(m.remote_key)), 0) AS title_count
               FROM tag_mappings m JOIN connections c ON c.id = m.connection_id
              WHERE m.tag_id IN ({$in}) AND c.deleted_at IS NULL
              ORDER BY m.id",
            $bindings,
            'tag view links',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($links->isFailure()) {
            return $links;
        }
        $byTag = [];
        foreach ($links->getValue() as $row) {
            $byTag[RowCast::int($row['tag_id'] ?? null)][] = TagViewLink::fromRow($row);
        }

        return Result::successWithArray($byTag);
    }

    /**
     * The links of one connection, or its one link on `$remoteKey`, compared without case.
     *
     * @return Result<list<TagViewRemoteRow>>
     */
    private function imported(int $connectionId, ?string $remoteKey = null): Result
    {
        $bindings = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        $keyPredicate = '';
        if ($remoteKey !== null) {
            $keyPredicate = ' AND UNICODE_LOWER(m.remote_key) = UNICODE_LOWER(:remote_key)';
            $bindings[':remote_key'] = [$remoteKey, SQLITE3_TEXT];
        }
        $rows = $this->runner->fetchAll(
            "SELECT m.id AS mapping_id, m.connection_id, c.name AS connection_name,
                    c.type AS connection_type, m.remote_key,
                    COALESCE((SELECT name FROM mediamanager_tags mt
                               WHERE mt.connection_id = m.connection_id AND mt.remote_tag_id = m.remote_key),
                             (SELECT name FROM mediaserver_labels ml
                               WHERE ml.connection_id = m.connection_id AND UNICODE_LOWER(ml.name) = UNICODE_LOWER(m.remote_key)
                               ORDER BY ml.id LIMIT 1), m.remote_name) AS remote_name,
                    COALESCE((SELECT title_count FROM mediamanager_tags mt
                               WHERE mt.connection_id = m.connection_id AND mt.remote_tag_id = m.remote_key),
                             (SELECT MAX(title_count) FROM mediaserver_labels ml
                               WHERE ml.connection_id = m.connection_id AND UNICODE_LOWER(ml.name) = UNICODE_LOWER(m.remote_key)), 0) AS title_count,
                    m.tag_id, t.tag_key, t.label AS tag_label, t.color AS tag_color, t.icon AS tag_icon,
                    t.group_id, g.name AS group_name, m.direction
               FROM tag_mappings m
               JOIN connections c ON c.id = m.connection_id
               JOIN tags t ON t.id = m.tag_id
               LEFT JOIN tag_groups g ON g.id = t.group_id
              WHERE m.connection_id = :connection_id{$keyPredicate}
              ORDER BY m.id",
            $bindings,
            'connection imported tags',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(TagViewRemoteRow::imported(...), $rows->getValue()));
    }

    /**
     * The color and icon of each existing tag a plan row lands on, by tag id.
     *
     * @param list<TagSyncPlanRow> $rows
     * @return Result<array<int, array{color: string|null, icon: string|null}>>
     */
    private function appearances(array $rows): Result
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row->tagId !== null) {
                $ids[$row->tagId] = $row->tagId;
            }
        }
        if ($ids === []) {
            return Result::successWithArray([], 'No tag appearance to load.', LogLevel::Debug);
        }
        $idList = SqlFragment::placeholders(array_values($ids), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $rows = $this->runner->fetchAll(
            "SELECT id, color, icon FROM tags WHERE id IN ({$idList->sql})",
            $idList->bindings,
            'landing tag appearance',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $looks = [];
        foreach ($rows->getValue() as $row) {
            $looks[RowCast::int($row['id'] ?? null)] = [
                'color' => RowCast::nullableString($row['color'] ?? null),
                'icon' => RowCast::nullableString($row['icon'] ?? null),
            ];
        }

        return Result::successWithArray($looks, 'Tag appearance loaded.', LogLevel::Debug);
    }

    /**
     * Sorts and slices remote rows after the sync planner has classified their skips.
     *
     * @param list<TagViewRemoteRow> $rows
     * @param array<string, int> $counts
     * @param list<TagViewRemoteRow> $failures
     * @return TagViewPage<TagViewRemoteRow>
     */
    private static function remotePage(
        array $rows,
        string $sort,
        string $dir,
        string $q,
        int $page,
        int $per,
        array $counts = [],
        array $failures = [],
    ): TagViewPage {

        $rows = self::searched($rows, $q);
        $factor = self::direction($dir) === 'DESC' ? -1 : 1;
        usort($rows, static function (TagViewRemoteRow $a, TagViewRemoteRow $b) use ($sort, $factor): int {
            $first = match ($sort) {
                'tag' => strcasecmp((string) $a->tagLabel, (string) $b->tagLabel),
                'group' => strcasecmp((string) $a->groupName, (string) $b->groupName),
                'app' => strcasecmp($a->connectionName, $b->connectionName),
                'remote' => strcasecmp($a->remoteName, $b->remoteName),
                'direction' => strcmp((string) $a->direction, (string) $b->direction),
                default => $a->titleCount <=> $b->titleCount,
            };
            return ($first ?: strcasecmp($a->remoteName, $b->remoteName) ?: ($a->connectionId <=> $b->connectionId)) * $factor;
        });
        [$page, $per, $offset] = self::pagination($page, $per);

        return new TagViewPage(array_slice($rows, $offset, $per), count($rows), $page, $per, $counts, $failures);
    }

    /**
     * The rows whose remote name or tag here contains the search, without case.
     *
     * @param list<TagViewRemoteRow> $rows
     * @return list<TagViewRemoteRow>
     */
    private static function searched(array $rows, string $q): array
    {
        $needle = UnicodeLower::lower(trim($q));
        if ($needle === '') {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            static fn(TagViewRemoteRow $row): bool
            => str_contains(UnicodeLower::lower($row->remoteName), $needle)
            || str_contains(UnicodeLower::lower((string) $row->tagLabel), $needle)
            || str_contains(UnicodeLower::lower($row->connectionName), $needle),
        ));
    }

    /** @return array{int, int, int} */
    private static function pagination(int $page, int $per): array
    {
        $page = max(1, $page);
        $per = min(SettingsRegistry::TITLE_TAG_VIEW_MAX_PAGE_SIZE, max(1, $per));
        return [$page, $per, ($page - 1) * $per];
    }

    private static function direction(string $dir): string
    {
        return strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
    }

    private static function tagOrder(string $view, string $sort): string
    {
        return match ($sort) {
            'tag' => 't.label_normalized',
            'linked' => "(SELECT MIN(m.remote_name COLLATE NOCASE) FROM tag_mappings m
                JOIN connections c ON c.id = m.connection_id
                WHERE m.tag_id = t.id AND c.deleted_at IS NULL) COLLATE NOCASE",
            'group' => in_array($view, ['all', 'local', 'panel:shown', 'panel:hidden'], true) ? 'g.name COLLATE NOCASE' : 't.label_normalized',
            'assigned' => $view === 'local' ? 'COALESCE(u.rule_assignment_count, 0)' : 'COALESCE(u.title_count, 0)',
            'when' => $view === 'archived' ? 't.archived_at' : 'COALESCE(u.title_count, 0)',
            'why' => $view === 'archived' ? 't.archive_kind' : 'COALESCE(u.title_count, 0)',
            default => $view === 'archived' ? 't.archived_at' : 'COALESCE(u.title_count, 0)',
        };
    }

    private static function search(string $q): ?string
    {
        $q = trim($q);
        if ($q === '') {
            return null;
        }
        return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    }
}
