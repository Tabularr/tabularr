<?php

declare(strict_types=1);

namespace App\Web\Query;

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
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Sync\TagSyncEngine;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncRowKind;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\TagGroupService;

/**
 * Reads the counts behind the title tag page's app cards and left nav.
 *
 * A connection on Review counts its waiting tags through a sync preview, the same plan To
 * review lists. A preview that fails costs that connection its count alone, and the card
 * says so.
 */
final class TagPageSummaryQuery
{
    private const string CATEGORY = self::class;

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TagSyncSettingsService $settingsService,
        private readonly TagSyncEngine $syncEngine,
        private readonly TagGroupService $groupService,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * The page's counts. Without `$countReview` no connection runs its review preview, and
     * every review count is null.
     *
     * @return Result<TagPageSummary>
     */
    public function summary(bool $countReview = true): Result
    {
        $connections = $this->settingsService->connections();
        if ($connections->isFailure()) {
            return $connections;
        }
        // A link on a deleted connection leaves its tag local, as TagViewQuery's Local only reads it.
        $tags = $this->runner->fetchOne(
            'SELECT COALESCE(SUM(t.is_archived = 0), 0) AS active,
                    COALESCE(SUM(t.is_archived = 1), 0) AS archived,
                    COALESCE(SUM(t.is_archived = 0 AND t.show_in_media_panel = 1), 0) AS panel_shown,
                    COALESCE(SUM(t.is_archived = 0 AND t.show_in_media_panel = 0), 0) AS panel_hidden,
                    COALESCE(SUM(t.is_archived = 0 AND NOT EXISTS (
                        SELECT 1 FROM tag_mappings m JOIN connections c ON c.id = m.connection_id
                         WHERE m.tag_id = t.id AND c.deleted_at IS NULL)), 0) AS local
               FROM tags t',
            [],
            'tag page tag counts',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($tags->isFailure()) {
            return $tags;
        }
        $definitions = $this->runner->fetchAll(
            'SELECT kind, COUNT(*) AS total FROM tag_definitions GROUP BY kind',
            [],
            'tag page definition counts',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($definitions->isFailure()) {
            return $definitions;
        }
        /* sql-identifier: TagConnectionSummary builds the catalog test from the literal alias it is given */
        $links = $this->runner->fetchAll(
            'SELECT m.connection_id, COUNT(*) AS total,
                    COALESCE(SUM(' . TagConnectionSummary::inCatalogSql('m') . '), 0) AS in_catalog
               FROM tag_mappings m GROUP BY m.connection_id',
            [],
            'tag page link counts',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($links->isFailure()) {
            return $links;
        }
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $unlinked = $this->runner->fetchOne(
            'SELECT COUNT(*) AS total FROM tag_remote_skips k
               JOIN connections c ON c.id = k.connection_id
              WHERE ' . ConnectionInUseSql::row('c') . ' AND k.skip_kind = :kind',
            [':kind' => ['unlinked', SQLITE3_TEXT]],
            'unlinked connection tag count',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($unlinked->isFailure()) {
            return $unlinked;
        }
        // Plex lists one label per section, so a label counts once per server by its name.
        $catalog = $this->runner->fetchAll(
            'SELECT connection_id, COUNT(*) AS total FROM mediamanager_tags GROUP BY connection_id
             UNION ALL
             SELECT connection_id, COUNT(DISTINCT UNICODE_LOWER(name)) AS total FROM mediaserver_labels GROUP BY connection_id',
            [],
            'tag page catalog counts',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($catalog->isFailure()) {
            return $catalog;
        }
        $groups = $this->groupService->counts();
        if ($groups->isFailure()) {
            return $groups;
        }

        $definitionCounts = [];
        foreach ($definitions->getValue() as $row) {
            $definitionCounts[RowCast::string($row['kind'] ?? null)] = RowCast::int($row['total'] ?? null);
        }
        $linkCounts = self::totalsByConnection($links->getValue());
        $catalogLinkCounts = [];
        foreach ($links->getValue() as $row) {
            $catalogLinkCounts[RowCast::int($row['connection_id'] ?? null)] = RowCast::int($row['in_catalog'] ?? null);
        }
        $catalogCounts = self::totalsByConnection($catalog->getValue());
        $summaries = [];
        foreach ($connections->getValue() as $connection) {
            [$reviewCount, $reviewError] = $countReview
                ? $this->reviewCount($connection->connectionId, $connection->settings->mode)
                : [null, null];
            $summaries[] = new TagConnectionSummary(
                $connection->connectionId,
                $connection->name,
                $connection->type,
                $connection->settings->mode,
                $connection->settings->lastRunAt,
                $connection->settings->lastError,
                $catalogCounts[$connection->connectionId] ?? 0,
                $linkCounts[$connection->connectionId] ?? 0,
                $reviewCount,
                $reviewError,
                $catalogLinkCounts[$connection->connectionId] ?? 0,
            );
        }
        $tagRow = $tags->getValue();

        return Result::successWithObject(new TagPageSummary(
            RowCast::int($tagRow['active'] ?? null),
            RowCast::int($tagRow['local'] ?? null),
            RowCast::int($tagRow['archived'] ?? null),
            $definitionCounts['rule'] ?? 0,
            $definitionCounts['policy'] ?? 0,
            $groups->getValue()->groups,
            $groups->getValue()->tagCounts,
            $groups->getValue()->ungroupedTagCount,
            $summaries,
            RowCast::int($unlinked->getValue()['total'] ?? null),
            RowCast::int($tagRow['panel_shown'] ?? null),
            RowCast::int($tagRow['panel_hidden'] ?? null),
        ), 'Tag page summary loaded.', LogLevel::Debug);
    }

    /**
     * Sums the `total` of each row per `connection_id`.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, int>
     */
    private static function totalsByConnection(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $connectionId = RowCast::int($row['connection_id'] ?? null);
            $counts[$connectionId] = ($counts[$connectionId] ?? 0) + RowCast::int($row['total'] ?? null);
        }

        return $counts;
    }

    /** @return array{0: int|null, 1: string|null} the waiting count, or the reason it is missing */
    private function reviewCount(int $connectionId, TagSyncMode $mode): array
    {
        if ($mode !== TagSyncMode::Review) {
            return [null, null];
        }
        $preview = $this->syncEngine->preview($connectionId)->log($this->resultHandler, __METHOD__);
        if ($preview->isFailure()) {
            return [null, ReaderMessage::of($preview)];
        }

        return [count($preview->getValue()->rowsOf(TagSyncRowKind::Review)), null];
    }
}
