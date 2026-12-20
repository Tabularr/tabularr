<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Identity\SameIdentitySql;

/**
 * Reads the files scans marked missing lately, for {@see \App\Library\Cleanup\MissingFilesGuard}.
 */
class RecentlyMissingFileRepository
{
    /**
     * Whether a size and a date, rather than a hash, could pair the missing row `g` with a live
     * one, which takes a row with no edge hash on one side. It answers from the index alone.
     */
    private const string PAIRED_BY_SIZE_AND_DATE
        = '(g.edge_hash IS NULL OR EXISTS (SELECT 1 FROM media_files a INDEXED BY idx_media_files_edge_live'
        . ' WHERE a.edge_hash IS NULL AND a.file_size = g.file_size AND a.deleted_at IS NULL))';

    /** The index on each column that pairs files by size and date. Both hold live rows. */
    private const array PAIRING_INDEXES = [
        'file_mtime' => 'idx_media_files_sort_file_mtime',
        'file_size' => 'idx_media_files_sort_size',
    ];

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * How many rows were soft-deleted in the window for any reason, which is the most files that
     * can have gone missing in it. One index answers it.
     *
     * @return Result<int>
     */
    public function countDeletedBetween(string $since, string $until): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM media_files WHERE deleted_at >= :since AND deleted_at <= :until',
            [':since' => [$since, SQLITE3_TEXT], ':until' => [$until, SQLITE3_TEXT]],
            'countDeletedBetween',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many rows scans marked missing since `$since`, whether they still are or not.
     *
     * @return Result<int>
     */
    public function countMarkedSince(string $since): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM media_files WHERE deleted_at >= :since AND deleted_reason = :missing',
            [':since' => [$since, SQLITE3_TEXT], ':missing' => [DeleteReason::MISSING, SQLITE3_TEXT]],
            'countMarkedSince',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Whether a scan marked any file missing at exactly `$deletedAt`.
     *
     * @return Result<bool>
     */
    public function anyMissingAt(string $deletedAt): Result
    {
        $read = $this->runner->fetchOne(
            'SELECT 1 AS present FROM media_files WHERE deleted_at = :at AND deleted_reason = :missing',
            [':at' => [$deletedAt, SQLITE3_TEXT], ':missing' => [DeleteReason::MISSING, SQLITE3_TEXT]],
            'anyMissingAt',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithBool($read->getValue() !== null, 'Probed for missing files.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many of `$paths` are live rows now.
     *
     * @param list<string> $paths
     * @return Result<int>
     */
    public function countLiveAmong(array $paths): Result
    {
        $total = 0;
        foreach (array_chunk($paths, SettingsRegistry::RECENTLY_MISSING_FILE_CHUNK) as $chunk) {
            $scope = SqlFragment::inList('file_path', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: a run of named placeholders, one per bound path */
            $count = $this->runner->fetchScalarInt(
                'SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND ' . $scope->sql,
                $scope->bindings,
                'countLiveAmong',
                LogCategory::forClass(self::class),
            );
            if ($count->isFailure()) {
                return $count;
            }
            $total += $count->getValue();
        }

        return Result::successWithInt($total, 'Counted live files.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many files scans marked missing in the window are still missing, among the rows
     * `$counts` takes.
     *
     * A file is not missing when a live row has its path, when it was moved, or when another
     * file replaced it. A row with a trash copy, and one a task run replaced, left by that run.
     * A newer live row with the content of a missing file stands in for that file alone. A newer
     * live row that holds an episode of it stands in for that episode once, so a file of two
     * episodes is replaced only once a new file holds each of them.
     *
     * @param \Closure(string, string): bool $counts Asked of each row's `deleted_at` and path.
     * @return Result<int>
     */
    public function countStillMissing(string $since, string $until, \Closure $counts): Result
    {
        // It carries `/* bulk-read-allow */` because the list is ids alone, of the files that went
        // missing in one day. 350,000 of them hold 24 MB.
        $gone = $this->runner->fetchColumnList(
            'SELECT /* bulk-read-allow */ id FROM media_files WHERE deleted_at >= :since AND deleted_at <= :until AND deleted_reason = :missing',
            [
                ':since' => [$since, SQLITE3_TEXT],
                ':until' => [$until, SQLITE3_TEXT],
                ':missing' => [DeleteReason::MISSING, SQLITE3_TEXT],
            ],
            'countStillMissing',
            LogCategory::forClass(self::class),
        );
        if ($gone->isFailure()) {
            return $gone;
        }

        $missing = 0;
        /** @var array<int, true|array<int, true>> $used Each live row used for its content, or the entries it was used for. */
        $used = [];
        foreach (array_chunk($gone->getValue(), SettingsRegistry::RECENTLY_MISSING_FILE_CHUNK) as $chunk) {
            $ids = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            // A row no newer file could stand in for, which is every hashed row of a share that is
            // gone, is told apart here rather than asked about again. Where either file has no
            // edge hash, standInsFor() compares the dates. The chunk of ids bounds the read, which
            // the range inside each EXISTS hides from the rule.
            /* sql-identifier: literals and a run of named placeholders, one per bound id */
            $read = $this->runner->fetchAll(
                'SELECT /* bulk-read-allow */ g.id, g.deleted_at, g.file_path, g.file_extension,
                        EXISTS (SELECT 1 FROM media_files a INDEXED BY idx_media_files_edge_live
                                 WHERE a.edge_hash = g.edge_hash AND a.file_size = g.file_size AND a.deleted_at IS NULL AND (a.id > g.id OR a.deleted_reason = :restored))
                     OR ' . self::PAIRED_BY_SIZE_AND_DATE . '
                     OR EXISTS (SELECT 1 FROM media_items gi CROSS JOIN media_files a INDEXED BY idx_media_files_media_item_id
                                 WHERE gi.id = g.media_item_id AND a.media_item_id IN (' . SameIdentitySql::itemIdsOfItsEntries('gi')->sql . ')
                                   AND a.deleted_at IS NULL AND a.id > g.id) AS followed
                   FROM media_files g
                  WHERE g.id IN (' . $ids->sql . ')
                    AND NOT EXISTS (SELECT 1 FROM media_files l WHERE l.file_path = g.file_path AND l.deleted_at IS NULL)
                    AND NOT EXISTS (SELECT 1 FROM media_file_trash_entries t
                                     WHERE t.media_file_id = g.id AND (t.deleted_at IS NULL OR t.deleted_at >= g.deleted_at))
                    AND NOT EXISTS (SELECT 1 FROM media_file_events e
                                     WHERE e.media_file_id = g.id AND e.new_media_file_id <> g.id
                                       AND e.created_at >= datetime(g.deleted_at, :lead))',
                [
                    ...$ids->bindings,
                    ':restored' => [DeleteReason::RESTORED_FROM_MISSING, SQLITE3_TEXT],
                    ':lead' => [self::lead(), SQLITE3_TEXT],
                ],
                'countStillMissing',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }

            $extensions = [];
            foreach ($read->getValue() as $row) {
                if (!$counts(RowCast::string($row['deleted_at']), RowCast::string($row['file_path']))) {
                    continue;
                }
                if (RowCast::int($row['followed']) === 1) {
                    $extensions[RowCast::int($row['id'])] = RowCast::string($row['file_extension']);
                } else {
                    $missing++;
                }
            }
            if ($extensions === []) {
                continue;
            }
            $standIns = $this->standInsFor($extensions);
            if ($standIns->isFailure()) {
                return $standIns;
            }
            foreach ($standIns->getValue() as ['moved' => $moved, 'entries' => $entries]) {
                $free = array_values(array_filter($moved, static fn(int $liveId): bool => !isset($used[$liveId])));
                if ($free !== []) {
                    $used[$free[0]] = true;
                    continue;
                }
                $chosen = [];
                foreach ($entries as $entryId => $liveIds) {
                    foreach ($liveIds as $liveId) {
                        $usedFor = $used[$liveId] ?? [];
                        if ($usedFor !== true && !isset($usedFor[$entryId])) {
                            $chosen[$entryId] = $liveId;
                            break;
                        }
                    }
                }
                if ($entries === [] || count($chosen) < count($entries)) {
                    $missing++;
                    continue;
                }
                foreach ($chosen as $entryId => $liveId) {
                    $usedFor = $used[$liveId] ?? [];
                    $used[$liveId] = ($usedFor === true ? [] : $usedFor) + [$entryId => true];
                }
            }
        }

        return Result::successWithInt($missing, 'Counted files still missing.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The newer live rows that can stand in for each missing file: `moved` the ones with its content,
     * as the scan's classifier recognizes a move, and `entries` the ones of its kind that hold each of
     * its episodes or tracks, by entry id, as an upgrade leaves them, whichever line of versions they
     * are on. A film, an extra, or a file nothing identified holds one thing, under the key 0. Each row
     * arrived at most a day before the file went.
     *
     * @param non-empty-array<int, string> $extensions Each missing row's extension, by its id.
     * @return Result<array<int, array{moved: list<int>, entries: array<int, list<int>>}>>
     */
    private function standInsFor(array $extensions): Result
    {
        $ids = SqlBoundValues::of(array_keys($extensions), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $bindings = [
            ...$ids->bindings,
            ':lead' => [self::lead(), SQLITE3_TEXT],
        ];
        $live = 'g.id IN (' . $ids->sql . ') AND a.deleted_at IS NULL AND ';
        $newer = 'a.id > g.id AND a.created_at >= datetime(g.deleted_at, :lead)';
        // A file moved back to a path it had is its old row again, which a scan restored.
        $moved = $live . '((' . $newer . ') OR a.deleted_reason = :restored)';
        $movedBindings = [...$bindings, ':restored' => [DeleteReason::RESTORED_FROM_MISSING, SQLITE3_TEXT]];

        $bySizeAndDate = $this->pairsBySizeAndDate($ids, "AND (g.edge_hash IS NULL OR a.edge_hash IS NULL) AND (({$newer}) OR a.deleted_reason = :restored) ORDER BY g.id, a.id");
        if ($bySizeAndDate->isFailure()) {
            return $bySizeAndDate;
        }

        $held = $this->runner->fetchAll(
            'SELECT g.id AS gone_id, l.media_entry_id AS entry_id FROM media_files g LEFT JOIN media_entry_items l ON l.media_item_id = g.media_item_id WHERE g.id IN (' . $ids->sql . ') ORDER BY g.id, l.position',
            $ids->bindings,
            'standInsFor',
            LogCategory::forClass(self::class),
        );
        if ($held->isFailure()) {
            return $held;
        }
        $standIns = array_fill_keys(array_keys($extensions), ['moved' => [], 'entries' => []]);
        foreach ($held->getValue() as $row) {
            $goneId = RowCast::int($row['gone_id']);
            if (isset($standIns[$goneId])) {
                $standIns[$goneId]['entries'][RowCast::int($row['entry_id'])] = [];
            }
        }
        foreach ([
            'SELECT g.id AS gone_id, a.id AS live_id FROM media_files g
               CROSS JOIN media_files a INDEXED BY idx_media_files_edge_live
                 ON a.edge_hash = g.edge_hash AND a.file_size = g.file_size
              WHERE g.file_size > 0 AND ' . $moved . ' ORDER BY g.id, a.id' => $movedBindings,
            ...array_map(
                static fn(array $chosen): array => [...$chosen, ':lead' => $movedBindings[':lead'], ':restored' => $movedBindings[':restored']],
                $bySizeAndDate->getValue(),
            ),
            'SELECT g.id AS gone_id, a.id AS live_id, a.file_extension, own.media_entry_id AS entry_id FROM media_files g
               CROSS JOIN media_items gi ON gi.id = g.media_item_id
               CROSS JOIN media_entry_items own ON own.media_item_id = gi.id
               CROSS JOIN media_entry_items held ON held.media_entry_id = own.media_entry_id
               CROSS JOIN media_items hi ON hi.id = held.media_item_id AND hi.part_number = gi.part_number
               CROSS JOIN media_files a INDEXED BY idx_media_files_media_item_id ON a.media_item_id = hi.id
              WHERE ' . $live . $newer . ' ORDER BY g.id, a.id' => $bindings,
            'SELECT g.id AS gone_id, a.id AS live_id, a.file_extension, 0 AS entry_id FROM media_files g
               CROSS JOIN media_items gi ON gi.id = g.media_item_id AND NOT EXISTS (SELECT 1 FROM media_entry_items n WHERE n.media_item_id = gi.id)
               CROSS JOIN media_files a INDEXED BY idx_media_files_media_item_id ON a.media_item_id IN (' . SameIdentitySql::itemIds('gi')->sql . ')
              WHERE ' . $live . $newer . ' ORDER BY g.id, a.id' => $bindings,
        ] as $sql => $sqlBindings) {
            /* sql-identifier: literals above and a run of named placeholders, one per bound id */
            $read = $this->runner->fetchAll($sql, $sqlBindings, 'standInsFor', LogCategory::forClass(self::class));
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                $goneId = RowCast::int($row['gone_id']);
                $liveId = RowCast::int($row['live_id']);
                if (!isset($standIns[$goneId])) {
                    continue;
                }
                if (!isset($row['file_extension'])) {
                    $standIns[$goneId]['moved'][] = $liveId;
                } elseif (self::kindOf(RowCast::string($row['file_extension'])) === self::kindOf($extensions[$goneId] ?? '')) {
                    $standIns[$goneId]['entries'][RowCast::int($row['entry_id'])][] = $liveId;
                }
            }
        }

        return Result::successWithArray($standIns, 'Read the files standing in for missing ones.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The statements that pair missing rows with live files of their size and date, each with the
     * ids it binds. `$condition` is the rest of their WHERE clause.
     *
     * A row whose size or date few live files share seeks those. The others are read together,
     * through the column that reaches fewer live files, because a library may hold tens of
     * thousands of one size, as DVD rips do, or of one date, as a copied library does. A row
     * whose size or date no live file has is in no statement.
     *
     * @return Result<array<string, array<string, array{0: mixed, 1: int}>>>
     */
    private function pairsBySizeAndDate(SqlBoundValues $ids, string $condition): Result
    {
        $reach = [];
        foreach (self::PAIRING_INDEXES as $column => $index) {
            $reach[] = "(SELECT COUNT(*) FROM (SELECT 1 FROM media_files a INDEXED BY {$index} WHERE a.{$column} = g.{$column}"
                . ' AND a.deleted_at IS NULL LIMIT ' . SettingsRegistry::RECENTLY_MISSING_FILE_FEW_ALIKE . ')) AS ' . $column;
        }
        /* sql-identifier: literals, the constants above, and a run of named placeholders */
        $read = $this->runner->fetchAll(
            'SELECT g.id, ' . implode(', ', $reach) . ' FROM media_files g
              WHERE g.id IN (' . $ids->sql . ') AND g.file_size > 0 AND ' . self::PAIRED_BY_SIZE_AND_DATE,
            $ids->bindings,
            'pairsBySizeAndDate',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        $seeking = ['file_mtime' => [], 'file_size' => []];
        $together = [];
        foreach ($read->getValue() as $row) {
            $bySize = RowCast::int($row['file_size']);
            $byDate = RowCast::int($row['file_mtime']);
            if ($bySize === 0 || $byDate === 0) {
                continue;
            }
            if (min($bySize, $byDate) < SettingsRegistry::RECENTLY_MISSING_FILE_FEW_ALIKE) {
                $seeking[$bySize < $byDate ? 'file_size' : 'file_mtime'][] = RowCast::int($row['id']);
            } else {
                $together[] = RowCast::int($row['id']);
            }
        }

        $statements = [];
        foreach ($seeking as $column => $chosen) {
            if ($chosen === []) {
                continue;
            }
            $chosenIds = SqlFragment::placeholders($chosen, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $statements['SELECT g.id AS gone_id, a.id AS live_id FROM media_files g
               CROSS JOIN media_files a INDEXED BY ' . self::PAIRING_INDEXES[$column] . ' ON a.' . $column . ' = g.' . $column . '
              WHERE g.id IN (' . $chosenIds->sql . ') AND a.deleted_at IS NULL
                AND a.file_size = g.file_size AND a.file_mtime = g.file_mtime ' . $condition] = $chosenIds->bindings;
        }
        if ($together !== []) {
            $chosenIds = SqlFragment::placeholders($together, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $gone = 'WITH gone AS MATERIALIZED (SELECT g.id, g.file_size, g.file_mtime, g.edge_hash, g.deleted_at FROM media_files g
                                                 WHERE g.id IN (' . $chosenIds->sql . ')) ';
            $fewer = $this->pairingColumn($gone, $chosenIds->bindings);
            if ($fewer->isFailure()) {
                return $fewer;
            }
            $column = $fewer->getValue();
            $statements[$gone . 'SELECT g.id AS gone_id, a.id AS live_id FROM (SELECT DISTINCT ' . $column . ' FROM gone) v
               CROSS JOIN media_files a INDEXED BY ' . self::PAIRING_INDEXES[$column] . ' ON a.' . $column . ' = v.' . $column . '
               CROSS JOIN gone g ON g.file_size = a.file_size AND g.file_mtime = a.file_mtime
              WHERE (a.file_size, a.file_mtime) IN (SELECT file_size, file_mtime FROM gone) AND a.deleted_at IS NULL ' . $condition] = $chosenIds->bindings;
        }

        return Result::successWithArray($statements, 'Picked how missing files are paired by size and date.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The column that reaches fewer live files from the rows of `gone`.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<string>
     */
    private function pairingColumn(string $gone, array $bindings): Result
    {
        $reach = [];
        foreach (self::PAIRING_INDEXES as $column => $index) {
            $reach[] = '(SELECT COUNT(*) FROM (SELECT DISTINCT ' . $column . ' FROM gone) v
                CROSS JOIN media_files a INDEXED BY ' . $index . ' ON a.' . $column . ' = v.' . $column . ' AND a.deleted_at IS NULL) AS ' . $column;
        }
        /* sql-identifier: literals, the constants above, and a run of named placeholders */
        $read = $this->runner->fetchOne($gone . 'SELECT ' . implode(', ', $reach), $bindings, 'pairingColumn', LogCategory::forClass(self::class));
        if ($read->isFailure()) {
            return $read;
        }
        $column = RowCast::int($read->getValue()['file_size'] ?? null) < RowCast::int($read->getValue()['file_mtime'] ?? null) ? 'file_size' : 'file_mtime';

        return Result::successWithString($column, 'Picked the column that pairs missing files.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** How long before a file went missing what replaced it may have arrived. */
    private static function lead(): string
    {
        return sprintf('-%d seconds', SettingsRegistry::BULK_DELETE_GUARD_WINDOW_SECONDS);
    }

    /** What a file is, so a subtitle never stands in for its video. An unknown type is its own kind. */
    private static function kindOf(string $extension): string
    {
        $category = FileTypeService::getCategory($extension);

        return $category === FileTypeService::CATEGORY_OTHER ? strtolower($extension) : $category;
    }
}
