<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Extensions\FileTypeService;

/**
 * Reads a folder's growth chart: the live title count, file count, and size at the end of each
 * calendar day, week, month, or year, and the files that arrived and left during it. It is built from every
 * file row under the folder, soft-deleted ones included. A {@see FolderGrowthBasis} picks
 * whether a file arrives at its file date or at the scan that found it.
 */
class FolderGrowthRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase                     $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly DateFormatterFactory $dateFormatterFactory,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * "Still live" marker in {@see fetchFolderGrowth()}'s parallel deleted-at
     * list. Not 0: `deleted_at` of `0` / `1970-01-01 00:00:00` parses to 0 and
     * means deleted at the epoch, which the bucket loop must keep treating as
     * deleted (it lands before every in-range snapshot and drops out).
     */
    private const int FOLDER_GROWTH_NOT_DELETED = PHP_INT_MIN;

    /** Periods the day, week and month charts cover, the current one included. */
    private const int DAY_PERIODS = 30;
    private const int WEEK_PERIODS = 12;
    private const int MONTH_PERIODS = 12;

    /** The most periods one chart draws. Older rows fold into the baseline. */
    private const int MAX_PERIODS = 365;

    /**
     * Each bucket's `added_*` counts the files that appeared during it and were live at its
     * end, and `removed_*` the files live at the previous end and gone by this one, so a
     * bucket's size is the previous size plus added minus removed. `baseline` is the folder
     * at the start of the first bucket, and null when no row is older than the chart. Both
     * bases agree on the current bucket, because a removal is never dated later than its scan.
     * A title counts while any of its files under the folder is live.
     *
     * @return Result<array{
     *     path: string,
     *     granularity: string,
     *     basis: string,
     *     baseline: array{file_count: int, total_size_bytes: int}|null,
     *     buckets: list<array{index: int, start_at_ts: int, end_at_ts: int, title_count: int, file_count: int, total_size_bytes: int, added_files: int, added_bytes: int, removed_files: int, removed_bytes: int}>
     * }>
     */
    public function fetchFolderGrowth(string $folderPath, string $granularity, FolderGrowthBasis $basis): Result
    {
        $normalizedPath = PathNormalizer::normalize($folderPath);
        if ($normalizedPath === '') {
            return Result::invalidArgumentFailure('folder path is required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $granularity = $this->normalizeFolderGranularity($granularity);

        $startedAt = $this->monotonicClock->now();
        // A half-open path range rather than `file_path LIKE :prefix`. LIKE is
        // case-insensitive by default and every file_path b-tree here is BINARY, so the
        // LIKE form scans all 138k rows to chart one folder, at about 27 ms on every load of the
        // folder growth panel and the same 27 ms for a folder holding two files. See
        // PathScopeCondition. There is no index hint, because this read covers soft-deleted
        // rows, which are what the chart's removals are made of, so there is no
        // `deleted_at IS NULL` term for the planner to prefer wrongly.
        $scope = PathScopeCondition::chunks([$normalizedPath], [])[0] ?? null;
        if ($scope === null) {
            return Result::invalidArgumentFailure('folder path is required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $byFileDate = $basis === FolderGrowthBasis::FileDate;
        $oldestCreatedAt = null;
        $nowTs = time();

        // Four parallel int lists rather than one array per row, and streamed rather
        // than read through fetchAll(). A row-shaped accumulator costs about 132 MB per copy at
        // this folder's scale, and fetchAll()'s result set stays alive while the
        // second copy is built, so ~264 MB was live at once: that is what
        // exhausted the 256 MB limit and made folder history fatal for
        // /srv/library/media/Music. Measured over that folder's rows, the
        // whole request peaks at 42 MB this way against 270 MB before, for
        // byte-identical buckets. Same trap as
        // LiveFileSnapshotRepository::streamInto().
        $sizes = [];
        $createdList = [];
        $deletedList = [];
        $titleList = [];
        // The file date basis also keeps each deleted row's position, item, file category and
        // found date, which pair a replaced version with the version that replaced it.
        $replacedRows = [];

        // A scan stamps every file it touches with the same second, so these
        // columns repeat hard: this folder's rows carry 5,728 distinct
        // created_at values and 4 distinct deleted_at values (measured). Parsing
        // per row therefore ran strtotime() once a row for 5,732 distinct answers.
        // Memoizing the parse, the now-clamp included because $nowTs is fixed for the
        // call, is what pays for the per-row closure: 3.23 s unstreamed, 3.90 s streamed
        // without it and 2.61 s with it. It is capped, so a folder of all-distinct stamps
        // degrades to a per-row parse rather than growing a second unbounded structure.
        // The caches are per-call locals rather than state on this long-lived object.
        $parseCap = 50000;
        $createdCache = [];
        $deletedCache = [];

        $onRow = function (array $row) use (
            &$sizes,
            &$createdList,
            &$deletedList,
            &$titleList,
            &$replacedRows,
            &$oldestCreatedAt,
            &$createdCache,
            &$deletedCache,
            $parseCap,
            $nowTs,
            $byFileDate
        ): bool {
            $rawCreated = RowCast::string($row['created_at'] ?? '');
            // Only ints are stored, so ?? fires on a cache miss.
            $createdTs = $createdCache[$rawCreated] ?? null;
            if ($createdTs === null) {
                $parsed = $this->parseTimestamp($rawCreated);
                if ($parsed === null) {
                    // An unparseable value is skipped and not cached, so a miss
                    // stays distinguishable from a stored value.
                    return true;
                }

                // Wall-clock-skew guard. A live file's created_at can land a hair
                // ahead of this request's time(), from a near-simultaneous scan and
                // view or from clock skew. Left alone it maps past the final bucket and
                // the file vanishes, so a folder of live files reads as 0 files. It is
                // pinned to now so it lands in the current bucket. Parsing went through
                // DbClock::parse, so the value is normalized UTC.
                $createdTs = min($parsed, $nowTs);
                if (count($createdCache) < $parseCap) {
                    $createdCache[$rawCreated] = $createdTs;
                }
            }

            $rawDeleted = RowCast::string($row['deleted_at'] ?? '');
            $deletedTs = $deletedCache[$rawDeleted] ?? null;
            if ($deletedTs === null) {
                // A row carrying deleted_at is deleted, and a value ahead of now is
                // skew, so it is clamped to now. The file is gone as of this read
                // either way.
                $parsed = $this->parseTimestamp($rawDeleted);
                $deletedTs = $parsed === null
                    ? self::FOLDER_GROWTH_NOT_DELETED
                    : min($parsed, $nowTs);
                if (count($deletedCache) < $parseCap) {
                    $deletedCache[$rawDeleted] = $deletedTs;
                }
            }

            $arrivedTs = $createdTs;
            if ($byFileDate) {
                // A file arrived at its modification time, but never later than the scan
                // that found it, so a file edited after it was found keeps its found date.
                $mtime = RowCast::int($row['file_mtime'] ?? 0);
                if ($mtime > 0) {
                    $arrivedTs = min($mtime, $createdTs);
                }
                $replacedItemId = $deletedTs === self::FOLDER_GROWTH_NOT_DELETED ? 0 : RowCast::int($row['replaced_item_id'] ?? 0);
                if ($replacedItemId > 0) {
                    $replacedRows[] = [
                        'index'    => count($createdList),
                        'item'     => $replacedItemId,
                        'category' => FileTypeService::getCategory(RowCast::string($row['replaced_extension'] ?? '')),
                        'found'    => $createdTs,
                        'arrived'  => $arrivedTs,
                    ];
                }
            }

            $oldestCreatedAt = $oldestCreatedAt === null ? $arrivedTs : min($oldestCreatedAt, $arrivedTs);
            $sizes[] = max(0, RowCast::int($row['file_size'] ?? 0));
            $createdList[] = $arrivedTs;
            $deletedList[] = $deletedTs;
            $titleList[] = RowCast::int($row['media_title_id'] ?? 0);

            return true;
        };

        // The pairing columns are null on a live row. Reading the item and extension of every
        // row cost the Music folder about 110 ms, and only a deleted row starts a pairing.
        $streamResult = $byFileDate
            ? $this->sqliteStatementRunner->fetchUntil(
                'SELECT mf.file_size, mf.created_at, mf.deleted_at, mf.file_mtime, mi.media_title_id,
                        CASE WHEN mf.deleted_at IS NULL THEN NULL ELSE mf.media_item_id END AS replaced_item_id,
                        CASE WHEN mf.deleted_at IS NULL THEN NULL ELSE mf.file_extension END AS replaced_extension
                   FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id
                  WHERE (' . $scope->sql . ')',
                $scope->bindings,
                'fetchFolderGrowth',
                $onRow,
                LogCategory::forClass(self::class),
            )
            : $this->sqliteStatementRunner->fetchUntil(
                'SELECT mf.file_size, mf.created_at, mf.deleted_at, mi.media_title_id
                   FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id
                  WHERE (' . $scope->sql . ')',
                $scope->bindings,
                'fetchFolderGrowth',
                $onRow,
                LogCategory::forClass(self::class),
            );

        if ($streamResult->isFailure()) {
            return $streamResult;
        }

        if ($createdList === [] || $oldestCreatedAt === null) {
            return Result::successWithArray([
                'path'        => $normalizedPath,
                'granularity' => $granularity,
                'basis'       => $basis->value,
                'baseline'    => null,
                'buckets'     => [],
            ], 'No folder history rows found.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($replacedRows !== []) {
            $pairResult = $this->dateRemovalsBySuccessor($scope, $replacedRows, $deletedList, $nowTs);
            if ($pairResult->isFailure()) {
                return $pairResult;
            }
        }

        $periodStarts = $this->periodStarts($granularity, $oldestCreatedAt, $nowTs, $this->dateFormatterFactory->create()->timezone());
        $bucketCount = count($periodStarts);
        $lastIndex = $bucketCount - 1;

        // Index of the period holding a timestamp, or -1 before the first one. Timestamps
        // repeat as hard as the raw stamps do, so the binary search is memoized under the
        // same cap as the parse.
        $periodCache = [];
        $firstStart = $periodStarts[0];
        $periodOf = static function (int $timestamp) use ($periodStarts, $firstStart, $lastIndex, &$periodCache, $parseCap): int {
            // File dates are mostly distinct and mostly older than the chart, so that answer
            // skips the memo.
            if ($timestamp < $firstStart) {
                return -1;
            }
            $cached = $periodCache[$timestamp] ?? null;
            if ($cached !== null) {
                return $cached;
            }

            $low = 0;
            $high = $lastIndex;
            while ($low < $high) {
                $middle = ($low + $high + 1) >> 1;
                if ($periodStarts[$middle] <= $timestamp) {
                    $low = $middle;
                } else {
                    $high = $middle - 1;
                }
            }
            $index = $low;
            if (count($periodCache) < $parseCap) {
                $periodCache[$timestamp] = $index;
            }

            return $index;
        };

        $addedFiles = array_fill(0, $bucketCount, 0);
        $addedBytes = array_fill(0, $bucketCount, 0);
        $removedFiles = array_fill(0, $bucketCount, 0);
        $removedBytes = array_fill(0, $bucketCount, 0);
        $baselineFiles = 0;
        $baselineBytes = 0;

        $titleSpans = new FolderTitleSpans($bucketCount);

        // Point-in-time semantics: a file counts in a period when it is live at that
        // period's end. It is added in the period it appears in and removed in the period
        // it disappears in, so a version created and replaced inside one period shows in
        // neither. Period -1 is the folder as it stood before the chart starts, and a live
        // file's removal period is one past the last.
        $rowTotal = count($createdList);
        for ($rowIndex = 0; $rowIndex < $rowTotal; $rowIndex++) {
            $createdPeriod = $periodOf($createdList[$rowIndex]);
            $deletedTs = $deletedList[$rowIndex];
            $deletedPeriod = $deletedTs === self::FOLDER_GROWTH_NOT_DELETED ? $bucketCount : $periodOf($deletedTs);
            if ($deletedPeriod <= $createdPeriod) {
                continue;
            }

            $titleSpans->add($titleList[$rowIndex], $createdPeriod, $deletedPeriod);
            $size = $sizes[$rowIndex];
            if ($createdPeriod < 0) {
                $baselineFiles++;
                $baselineBytes += $size;
            } else {
                $addedFiles[$createdPeriod]++;
                $addedBytes[$createdPeriod] += $size;
            }
            if ($deletedPeriod < $bucketCount) {
                $removedFiles[$deletedPeriod]++;
                $removedBytes[$deletedPeriod] += $size;
            }
        }

        $titleCounts = $titleSpans->counts();
        $buckets = [];
        $runningFiles = $baselineFiles;
        $runningSize = $baselineBytes;
        foreach ($periodStarts as $index => $periodStart) {
            $runningFiles += $addedFiles[$index] - $removedFiles[$index];
            $runningSize += $addedBytes[$index] - $removedBytes[$index];
            $buckets[] = [
                'index'            => $index,
                'start_at_ts'      => $periodStart,
                'end_at_ts'        => $index < $lastIndex ? $periodStarts[$index + 1] - 1 : $nowTs,
                'title_count'      => $titleCounts[$index],
                'file_count'       => $runningFiles,
                'total_size_bytes' => $runningSize,
                'added_files'      => $addedFiles[$index],
                'added_bytes'      => $addedBytes[$index],
                'removed_files'    => $removedFiles[$index],
                'removed_bytes'    => $removedBytes[$index],
            ];
        }

        $this->logger->debug(sprintf(
            'Folder growth loaded in %.2fms (path=%s granularity=%s basis=%s buckets=%s rows=%s peak=%.1fMB).',
            ($this->monotonicClock->now() - $startedAt) * 1000,
            LogText::path($normalizedPath),
            $granularity,
            $basis->value,
            CountFormatter::format(count($buckets)),
            CountFormatter::format($rowTotal),
            memory_get_peak_usage(true) / 1048576,
        ), LogCategory::forClass(self::class));

        return Result::successWithArray([
            'path'        => $normalizedPath,
            'granularity' => $granularity,
            'basis'       => $basis->value,
            'baseline'    => $oldestCreatedAt < $periodStarts[0]
                ? ['file_count' => $baselineFiles, 'total_size_bytes' => $baselineBytes]
                : null,
            'buckets'     => $buckets,
        ], 'Folder growth loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Dates a replaced version's removal at its successor's arrival, so the time between a
     * download and the scan that noticed it does not count both versions. A successor shares
     * the item and file category, was found later, and was found within the replacement
     * window of the removal. A successor no newer than the version it replaced is a move or a
     * rename, so that removal keeps its scan date, as an outright deletion does.
     *
     * The successors are read by item, so the cost follows the folder's deleted rows rather
     * than its size, and an item's own sidecars are told apart by their file category.
     *
     * @param non-empty-list<array{index: int, item: int, category: string, found: int, arrived: int}> $replacedRows
     * @param array<int, int> $deletedList
     * @return Result<null>
     */
    private function dateRemovalsBySuccessor(SqlFragment $scope, array $replacedRows, array &$deletedList, int $nowTs): Result
    {
        $replacedByKey = [];
        foreach ($replacedRows as $replaced) {
            $replacedByKey[$replaced['item']][$replaced['category']][] = $replaced;
        }

        // The closest successor wins, measured from the removal to the successor's found
        // date. A scan records both sides of a replacement, so they are seconds apart.
        $closestGap = [];
        $successorArrival = [];
        foreach (array_chunk(array_keys($replacedByKey), SettingsRegistry::FOLDER_HISTORY_ITEM_ID_CHUNK) as $itemIds) {
            $in = SqlBoundValues::of($itemIds, new SqlPlaceholderAllocator('item'), SQLITE3_INTEGER);
            $versionsResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT media_item_id, file_extension, created_at, file_mtime FROM media_files
                  WHERE media_item_id IN (' . $in->sql . ') AND (' . $scope->sql . ')',
                $in->bindings + $scope->bindings,
                'fetchFolderGrowth:successors',
                LogCategory::forClass(self::class),
            );
            if ($versionsResult->isFailure()) {
                return $versionsResult;
            }

            foreach ($versionsResult->getValue() as $version) {
                $category = FileTypeService::getCategory(RowCast::string($version['file_extension'] ?? ''));
                $candidates = $replacedByKey[RowCast::int($version['media_item_id'] ?? 0)][$category] ?? [];
                $parsedFound = $this->parseTimestamp(RowCast::string($version['created_at'] ?? ''));
                if ($candidates === [] || $parsedFound === null) {
                    continue;
                }
                $foundTs = min($parsedFound, $nowTs);
                $mtime = RowCast::int($version['file_mtime'] ?? 0);
                $arrivedTs = $mtime > 0 ? min($mtime, $foundTs) : $foundTs;
                foreach ($candidates as $replaced) {
                    $rowIndex = $replaced['index'];
                    if ($foundTs <= $replaced['found']) {
                        continue;
                    }
                    $gap = abs($foundTs - $deletedList[$rowIndex]);
                    if ($gap <= SettingsRegistry::FOLDER_HISTORY_REPLACEMENT_WINDOW_SECONDS && $gap < ($closestGap[$rowIndex] ?? PHP_INT_MAX)) {
                        $closestGap[$rowIndex] = $gap;
                        $successorArrival[$rowIndex] = $arrivedTs > $replaced['arrived'] ? $arrivedTs : null;
                    }
                }
            }
        }

        foreach ($successorArrival as $rowIndex => $arrivedTs) {
            if ($arrivedTs !== null) {
                $deletedList[$rowIndex] = min($arrivedTs, $deletedList[$rowIndex]);
            }
        }

        return Result::success('Folder growth replacements paired.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    private function normalizeFolderGranularity(string $granularity): string
    {
        $granularity = strtolower(trim($granularity));
        return in_array($granularity, ['day', 'week', 'month', 'year'], true) ? $granularity : 'week';
    }

    /**
     * The start of every charted period, oldest first. Periods are calendar days, Monday
     * weeks, months and years in `$timezone`. The chart covers the last 30 days, 12 weeks
     * or 12 months, or every year, and never starts before the period of the oldest row.
     *
     * @return non-empty-list<int>
     */
    private function periodStarts(string $granularity, int $oldestTs, int $nowTs, \DateTimeZone $timezone): array
    {
        $current = $this->periodStart((new \DateTimeImmutable('@' . $nowTs))->setTimezone($timezone), $granularity);
        $oldest = $this->periodStart((new \DateTimeImmutable('@' . $oldestTs))->setTimezone($timezone), $granularity);
        $lookbackStart = match ($granularity) {
            'day' => $current->modify('-' . (self::DAY_PERIODS - 1) . ' days'),
            'month' => $current->modify('-' . (self::MONTH_PERIODS - 1) . ' months'),
            'year' => $oldest,
            default => $current->modify('-' . (self::WEEK_PERIODS - 1) . ' weeks'),
        };
        $step = match ($granularity) {
            'day' => '+1 day',
            'month' => '+1 month',
            'year' => '+1 year',
            default => '+1 week',
        };

        $starts = [];
        for ($cursor = max($oldest, $lookbackStart); $cursor <= $current; $cursor = $this->periodStart($cursor->modify($step), $granularity)) {
            $starts[] = $cursor->getTimestamp();
        }

        // A stamp centuries old would chart one year per period since then, so the newest
        // periods are kept and the rest fold into the baseline.
        $starts = array_slice($starts, -self::MAX_PERIODS);

        return $starts !== [] ? $starts : [$current->getTimestamp()];
    }

    /** The local midnight that opens the period holding `$moment`. */
    private function periodStart(\DateTimeImmutable $moment, string $granularity): \DateTimeImmutable
    {
        $midnight = $moment->setTime(0, 0);

        return match ($granularity) {
            'day' => $midnight,
            'month' => $midnight->setDate((int) $moment->format('Y'), (int) $moment->format('n'), 1),
            'year' => $midnight->setDate((int) $moment->format('Y'), 1, 1),
            default => $midnight->modify('-' . ((int) $moment->format('N') - 1) . ' days')->setTime(0, 0),
        };
    }

    private function parseTimestamp(string $value): ?int
    {
        // Delegate to the single timestamp authority so a naive column value is
        // always read as UTC (never the process TZ) and legacy ISO-8601 `…Z` /
        // offset rows still parse until the normalization migration rewrites them.
        return DbClock::parse($value);
    }
}
