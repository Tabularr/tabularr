<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The stored group of each series in Metadata Matches' Episode Matching area, which pages count and list
 * through an index, and the work that keeps it current.
 *
 * Every write that can move a series to another group marks the series as owed in the same
 * transaction, through the triggers of {@see \App\Core\Database\Schema\CurrentSchema::episodeOrderGroupStatements()}.
 * {@see settle()} groups the owed series again with {@see EpisodeOrderGrouping} and stores the
 * result, and the background runner calls it every few seconds while anything is owed. A read
 * works out the few series owed since then itself, in {@see snapshot()}, so its counts and lists
 * match the database, and it never groups the library. While more series are owed than a read
 * works out, as just after a connection was turned on or off, a read shows the groups stored last
 * until the background runner has stored the new ones. See docs/METADATA_PROVIDERS.md
 * "Stored groups".
 */
class EpisodeOrderGroupStore
{
    private readonly SqliteStatementRunner $runner;

    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MetadataProviderTitlesRegistry $titles,
    ) {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The series owed a new grouping, each with the group it is in now, when there are no more of
     * them than a read works out. The owed series are those a write marked, and those with no
     * group that a file added since the last regrouping may have put into one.
     *
     * @return Result<EpisodeOrderGroupSnapshot>
     */
    public function snapshot(): Result
    {
        $limit = SettingsRegistry::EPISODE_ORDER_GROUPS_READ_SERIES;
        $owed = $this->runner->fetchColumnList(
            'SELECT media_title_id FROM cache_episode_order_groups INDEXED BY idx_cache_episode_order_groups_owed WHERE owed = 1 LIMIT :limit',
            [':limit' => [$limit + 1, SQLITE3_INTEGER]],
            'episode order series owed',
            LogCategory::forClass(self::class),
        );
        if ($owed->isFailure()) {
            return $owed;
        }
        $ids = array_map(RowCast::int(...), $owed->getValue());
        if (count($ids) <= $limit) {
            $found = $this->runner->fetchColumnList(
                'SELECT DISTINCT g.media_title_id FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                   JOIN cache_episode_order_groups g ON g.media_title_id = mi.media_title_id AND g.review_group IS NULL AND g.owed = 0
                  WHERE mf.id > COALESCE((SELECT last_id FROM cache_episode_order_group_marks WHERE source = :source), 0) AND mf.deleted_at IS NULL
                  LIMIT :limit',
                [':source' => ['media_files', SQLITE3_TEXT], ':limit' => [$limit + 1 - count($ids), SQLITE3_INTEGER]],
                'episode order series with new files',
                LogCategory::forClass(self::class),
            );
            if ($found->isFailure()) {
                return $found;
            }
            $ids = [...$ids, ...array_map(RowCast::int(...), $found->getValue())];
        }
        if ($ids === []) {
            return Result::successWithObject(new EpisodeOrderGroupSnapshot(), 'No series is owed a grouping.', LogLevel::Debug);
        }
        if (count($ids) > $limit) {
            return Result::successWithObject(new EpisodeOrderGroupSnapshot([], false), 'More series are owed a grouping than a read works out.', LogLevel::Debug);
        }
        $grouped = $this->grouped($ids);

        return $grouped->isFailure()
            ? $grouped
            : Result::successWithObject(new EpisodeOrderGroupSnapshot(array_map(static fn(array $row): ?string => $row['group'], $grouped->getValue())), 'Owed series grouped for this read.', LogLevel::Debug);
    }

    /**
     * How many series each group holds, keyed by group.
     *
     * @return Result<array<string, int>>
     */
    public function counts(EpisodeOrderGroupSnapshot $snapshot): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT review_group, COUNT(*) AS n FROM cache_episode_order_groups INDEXED BY idx_cache_episode_order_groups_group
              WHERE review_group IS NOT NULL' . ($snapshot->complete ? ' AND owed = 0' : '') . ' GROUP BY review_group',
            [],
            'episode order group counts',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $counts = [];
        foreach ($rows->getValue() as $row) {
            $counts[RowCast::string($row['review_group'] ?? null)] = RowCast::int($row['n'] ?? null);
        }
        if ($snapshot->complete) {
            foreach ($snapshot->live as $group) {
                if ($group !== null) {
                    $counts[$group] = ($counts[$group] ?? 0) + 1;
                }
            }
        }

        return Result::successWithArray($counts, 'Episode order groups counted.', LogLevel::Debug);
    }

    /**
     * One page of a group's series by title, all of them for a negative limit, narrowed to those
     * whose name, year, or folder holds a search's text.
     *
     * @return Result<list<int>>
     */
    public function ids(EpisodeOrderGroupSnapshot $snapshot, string $group, int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        [$where, $bindings] = self::inGroup($snapshot, $group, $search);
        $read = $this->runner->fetchColumnList(
            /* bulk-read-allow: the IDs of one page of a group, or of the whole group for Export Table as CSV */
            /* sql-identifier: inGroup() builds literal SQL over bound values */
            'SELECT g.media_title_id FROM cache_episode_order_groups g' . $where . ' ORDER BY g.sort_title, g.media_title_id LIMIT :limit OFFSET :offset',
            $bindings + [':limit' => [$limit, SQLITE3_INTEGER], ':offset' => [max(0, $offset), SQLITE3_INTEGER]],
            'episode order group series',
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithArray(array_map(RowCast::int(...), $read->getValue()), 'Series of the group read.', LogLevel::Debug);
    }

    /**
     * How many series a group holds whose name, year, or folder holds a search's text.
     *
     * @return Result<int>
     */
    public function count(EpisodeOrderGroupSnapshot $snapshot, string $group, ?TitleSearch $search = null): Result
    {
        [$where, $bindings] = self::inGroup($snapshot, $group, $search);

        /* sql-identifier: inGroup() builds literal SQL over bound values */
        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM cache_episode_order_groups g' . $where,
            $bindings,
            'episode order group searched count',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The group of each of these series that is in one, by the series' ID.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, string>>
     */
    public function groupsOf(EpisodeOrderGroupSnapshot $snapshot, array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No series to look up.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            /* bulk-read-allow: the group of each series a media server shows a file of wrong, about 370 on the reference library */
            /* sql-identifier: the id list is bound */
            'SELECT media_title_id, review_group FROM cache_episode_order_groups WHERE ' . $in->sql . ' AND review_group IS NOT NULL',
            $in->bindings,
            'episode order groups of series',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $groups = [];
        foreach ($rows->getValue() as $row) {
            $groups[RowCast::int($row['media_title_id'] ?? null)] = RowCast::string($row['review_group'] ?? null);
        }
        foreach ($snapshot->complete ? $snapshot->live : [] as $titleId => $group) {
            if (!in_array($titleId, $titleIds, true)) {
                continue;
            }
            if ($group === null) {
                unset($groups[$titleId]);
            } else {
                $groups[$titleId] = $group;
            }
        }

        return Result::successWithArray($groups, 'Groups of the series read.', LogLevel::Debug);
    }

    /**
     * Whether any series is owed a new grouping, or any file was added since the last regrouping.
     *
     * @return Result<bool>
     */
    public function anyOwed(): Result
    {
        $owed = $this->runner->exists(
            "SELECT 1 FROM cache_episode_order_groups INDEXED BY idx_cache_episode_order_groups_owed WHERE owed = 1
             UNION ALL SELECT 1 WHERE COALESCE((SELECT last_id FROM cache_episode_order_group_marks WHERE source = 'media_files'), 0)
                                    < COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'media_files'), 0)",
            [],
            'episode order groups owed',
            LogCategory::forClass(self::class),
        );

        return $owed;
    }

    /**
     * Groups up to `$limit` owed series again and stores their groups, in one transaction, after
     * marking the series with no group that a file added since the last regrouping belongs to.
     * Returns how many series it stored.
     *
     * @return Result<int>
     */
    public function settle(int $limit = SettingsRegistry::EPISODE_ORDER_GROUPS_SETTLE_BATCH): Result
    {
        $failure = null;
        $stored = $this->transactions->runImmediate(function () use ($limit, &$failure): int|false {
            $marked = $this->markNewFiles();
            if ($marked->isFailure()) {
                $failure = $marked;

                return false;
            }
            $owed = $this->runner->fetchColumnList(
                'SELECT media_title_id FROM cache_episode_order_groups INDEXED BY idx_cache_episode_order_groups_owed WHERE owed = 1 ORDER BY media_title_id LIMIT :limit',
                [':limit' => [max(1, $limit), SQLITE3_INTEGER]],
                'episode order series to group',
                LogCategory::forClass(self::class),
            );
            if ($owed->isFailure()) {
                $failure = $owed;

                return false;
            }
            $ids = array_map(RowCast::int(...), $owed->getValue());
            if ($ids === []) {
                return 0;
            }
            $grouped = $this->grouped($ids);
            if ($grouped->isFailure()) {
                $failure = $grouped;

                return false;
            }
            foreach ($grouped->getValue() as $titleId => $row) {
                $saved = $this->runner->execute(
                    'UPDATE cache_episode_order_groups SET review_group = :group, sort_title = COALESCE(:title, (SELECT COALESCE(title, \'\') FROM media_titles WHERE id = :id), sort_title), owed = 0 WHERE media_title_id = :id',
                    [
                        ':group' => $row['group'] === null ? [null, SQLITE3_NULL] : [$row['group'], SQLITE3_TEXT],
                        ':title' => $row['title'] === null ? [null, SQLITE3_NULL] : [$row['title'], SQLITE3_TEXT],
                        ':id'    => [$titleId, SQLITE3_INTEGER],
                    ],
                    'episode order group store',
                    LogCategory::forClass(self::class),
                );
                if ($saved->isFailure()) {
                    $failure = $saved;

                    return false;
                }
            }

            return count($ids);
        }, 'episode order groups');
        if ($failure instanceof Result) {
            return $failure;
        }
        if (!is_int($stored)) {
            return Result::databaseFailure('The episode order groups could not be stored.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($stored, 'Episode order groups stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Marks as owed each series with no group that a file added since the last regrouping belongs
     * to, and moves the mark to the newest file. A file can move a series only from no group into
     * one, so a series that has a group stays as it is.
     *
     * @return Result<null>
     */
    private function markNewFiles(): Result
    {
        $newest = $this->runner->fetchScalarInt(
            "SELECT COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'media_files'), 0)",
            [],
            'newest file',
            LogCategory::forClass(self::class),
        );
        $mark = $this->runner->fetchScalarInt(
            "SELECT COALESCE((SELECT last_id FROM cache_episode_order_group_marks WHERE source = 'media_files'), 0)",
            [],
            'episode order groups file mark',
            LogCategory::forClass(self::class),
        );
        if ($newest->isFailure()) {
            return $newest;
        }
        if ($mark->isFailure()) {
            return $mark;
        }
        if ($newest->getValue() <= $mark->getValue()) {
            /** @var Result<null> */
            return Result::success('No file was added.', LogLevel::Debug);
        }
        $marked = $this->runner->execute(
            'UPDATE cache_episode_order_groups SET owed = 1
              WHERE owed = 0 AND review_group IS NULL
                AND media_title_id IN (SELECT mi.media_title_id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id
                                        WHERE mf.id > :mark AND mf.deleted_at IS NULL)',
            [':mark' => [$mark->getValue(), SQLITE3_INTEGER]],
            'episode order series with new files',
            LogCategory::forClass(self::class),
        );
        if ($marked->isFailure()) {
            return $marked;
        }
        $moved = $this->runner->execute(
            "INSERT INTO cache_episode_order_group_marks (source, last_id) VALUES ('media_files', :newest)
             ON CONFLICT(source) DO UPDATE SET last_id = excluded.last_id",
            [':newest' => [$newest->getValue(), SQLITE3_INTEGER]],
            'episode order groups file mark move',
            LogCategory::forClass(self::class),
        );

        /** @var Result<null> */
        return $moved->isFailure() ? $moved : Result::success('Series with new files marked.', LogLevel::Debug);
    }

    /**
     * The group and title of each of these series now, by its ID, with a null group for a series
     * in none, which one with no file is, and a null title for a series that is gone.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, array{group: string|null, title: string|null}>>
     */
    private function grouped(array $titleIds): Result
    {
        $in = SqlFragment::inList('mt.id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            /* sql-identifier: EpisodeOrderGrouping::sql() is literal SQL, and the id list is bound */
            'SELECT id, title, grp FROM (' . EpisodeOrderGrouping::sql(' AND ' . $in->sql) . ')',
            EpisodeOrderGrouping::bindings($this->service(ExternalIdScheme::Tmdb), $this->service(ExternalIdScheme::Tvdb)) + $in->bindings,
            'episode order groups of owed series',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $groups = array_fill_keys($titleIds, ['group' => null, 'title' => null]);
        foreach ($rows->getValue() as $row) {
            $groups[RowCast::int($row['id'] ?? null)] = ['group' => RowCast::string($row['grp'] ?? null), 'title' => RowCast::string($row['title'] ?? null)];
        }

        return Result::successWithArray($groups, 'Owed series grouped.', LogLevel::Debug);
    }

    /**
     * The condition that keeps the series of `$group`, as a `FROM` tail on `g` and its bindings:
     * the stored ones that are not owed and the owed ones that are in it now, or while the read did
     * not work out every owed series, the stored ones.
     *
     * @return array{0: string, 1: array<string, array{0: mixed, 1: int}>}
     */
    private static function inGroup(EpisodeOrderGroupSnapshot $snapshot, string $group, ?TitleSearch $search): array
    {
        $bindings = [':group' => [$group, SQLITE3_TEXT]];
        $live = $snapshot->complete ? $snapshot->liveIn($group) : [];
        if (!$snapshot->complete) {
            $where = 'g.review_group = :group';
        } elseif ($live === []) {
            $where = 'g.review_group = :group AND g.owed = 0';
        } else {
            $in = SqlFragment::inList('g.media_title_id', $live, new SqlPlaceholderAllocator());
            $where = '((g.review_group = :group AND g.owed = 0) OR ' . $in->sql . ')';
            $bindings += $in->bindings;
        }
        if ($search === null) {
            return [' WHERE ' . $where, $bindings];
        }
        $searched = $search->condition('mt', ':search');

        return [' JOIN media_titles mt ON mt.id = g.media_title_id WHERE ' . $where . ' AND ' . $searched->sql, $bindings + $searched->bindings];
    }

    /** The provider type of a scheme, such as TMDB's, or an empty string when none is installed. */
    private function service(ExternalIdScheme $scheme): string
    {
        return array_find($this->titles->types(), fn(string $type): bool => $this->titles->forType($type)?->idScheme() === $scheme) ?? '';
    }
}
