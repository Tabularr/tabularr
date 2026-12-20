<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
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
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileEventRepository;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\Models\TaskResultSnapshot;

/**
 * Reads a file's version history for the detail panel: every version of the file, found
 * by walking its lineage, its path and its episode, and the task runs that touched them.
 */
class FileHistoryRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase                     $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly FileHistoryIdentities $fileHistoryIdentities,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * @return Result<array{
     *     selected_media_file_id: int,
     *     media_item_id: int,
     *     scope_path: string,
     *     files: list<array{id: int, media_item_id: int, file_path: string, filename: string, file_extension: string, file_size: int, file_mtime: int, created_at: string, deleted_at: string|null, deleted_reason: string|null, trashed_path: string|null, had_trash_copy: bool, has_snapshot: bool, line: string, content: string}>,
     *     identities: list<array{key: string, kind: string, volume: int|null, number: int|null, held_before: bool, file_ids: list<int>}>,
     *     task_rows: list<array{task_file_history_id: int, media_file_id: int, new_media_file_id: int, task_job_id: int|null, result_status: string, created_at: string, task_key: string, task_job_status: string, report_summary: string, effect: string|null, matched: int|null, result_match_word: string, first_output_id: int}>
     * }>
     */
    public function fetchFileHistoryByMediaFileId(int $mediaFileId): Result
    {
        if ($mediaFileId < 1) {
            return Result::invalidArgumentFailure('media_file_id must be > 0.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $startedAt = $this->monotonicClock->now();

        $sourceFetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT media_item_id, file_path FROM media_files WHERE id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'fetchFileHistoryByMediaFileId source',
            LogCategory::forClass(self::class),
        );
        if ($sourceFetch->isFailure()) {
            return $sourceFetch;
        }
        $sourceRow = $sourceFetch->getValue();
        if ($sourceRow === null) {
            return Result::fileNotFoundFailure('Media file not found for id=' . $mediaFileId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array{media_item_id: int|null, file_path: string} $sourceRow */

        $mediaItemId = (int) ($sourceRow['media_item_id'] ?? 0);

        // A file's versions are the connected component of the file over its lineage,
        // meaning the replace, move and convert edges, plus a shared path. They are not
        // every media_files row sharing a media_item_id. For unmatched content, which has
        // no media_entry_items rows, one media_item spans a whole title, so grouping by
        // media_item_id pulls in sibling episodes. See collectRelatedFileIds().
        $relatedIds = $this->collectRelatedFileIds($mediaFileId);
        // Then the other files of what the file holds, each episode, track, film, or extra, found
        // through every item that holds a version of the file. See docs/MEDIA_IDENTITY.md
        // "History by identity".
        $identities = $this->fileHistoryIdentities->otherFilesOf($relatedIds);
        if ($identities->isFailure()) {
            return $identities;
        }
        $lineOfFile = array_fill_keys($relatedIds, FileHistoryIdentities::OWN_LINE);
        foreach ($identities->getValue() as $identity) {
            foreach ($identity['file_ids'] as $otherId) {
                $lineOfFile[$otherId] ??= $identity['key'];
            }
        }

        $in = SqlBoundList::in('mf.id', array_keys($lineOfFile), new SqlPlaceholderAllocator());

        $versionsFetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT mf.id, mf.media_item_id, mf.file_path, mf.filename, mf.file_extension, mf.file_size, mf.edge_hash, mf.file_mtime, mf.created_at, mf.deleted_at, mf.deleted_reason, CASE WHEN mft.deleted_at IS NULL THEN mft.trashed_path END AS trashed_path, mft.media_file_id IS NOT NULL AS had_trash_copy,
                    EXISTS (SELECT 1 FROM media_file_snapshots s WHERE s.media_file_id = mf.id) AS has_snapshot
             FROM media_files mf
             LEFT JOIN media_file_trash_entries mft ON mft.media_file_id = mf.id
             WHERE ' . $in->sql . '
             -- The current version is the timeline head even when a rollback restored
             -- older bytes whose filesystem mtime predates or postdates the discarded
             -- replacement. file_mtime orders only the superseded versions beneath it.
             ORDER BY CASE WHEN mf.deleted_at IS NULL THEN 0 ELSE 1 END,
                      mf.file_mtime DESC,
                      mf.id DESC',
            $in->bindings,
            'fetchFileHistoryByMediaFileId versions',
            LogCategory::forClass(self::class),
        );

        if ($versionsFetch->isFailure()) {
            return $versionsFetch;
        }

        $files = [];
        $fileIds = [];
        foreach ($versionsFetch->getValue() as $row) {
            /** @var array{id: int, media_item_id: int, file_path: string, filename: string, file_extension: string, file_size: int, edge_hash: string|null, file_mtime: int, created_at: string, deleted_at: string|null, deleted_reason: string|null, trashed_path: string|null, had_trash_copy: int, has_snapshot: int} $row */
            $fileId = (int) ($row['id'] ?? 0);
            if ($fileId < 1) {
                continue;
            }

            $fileIds[] = $fileId;
            $files[] = [
                'id'             => $fileId,
                'media_item_id'  => (int) ($row['media_item_id'] ?? 0),
                'file_path'      => (string) ($row['file_path'] ?? ''),
                'filename'       => (string) ($row['filename'] ?? ''),
                'file_extension' => (string) ($row['file_extension'] ?? ''),
                'file_size'      => (int) ($row['file_size'] ?? 0),
                'file_mtime'     => (int) ($row['file_mtime'] ?? 0),
                'created_at'     => (string) ($row['created_at'] ?? ''),
                'deleted_at'     => $row['deleted_at'] !== null ? (string) $row['deleted_at'] : null,
                'deleted_reason' => $row['deleted_reason'] !== null ? (string) $row['deleted_reason'] : null,
                'trashed_path'   => $row['trashed_path'] !== null ? (string) $row['trashed_path'] : null,
                'had_trash_copy' => (int) $row['had_trash_copy'] === 1,
                'has_snapshot'   => (int) $row['has_snapshot'] === 1,
                'line'           => $lineOfFile[$fileId] ?? FileHistoryIdentities::OWN_LINE,
                // Rows of the same size and edge hash are one version at several paths or times,
                // which the calculated field File Versions counts by the same two values.
                'content'        => (int) ($row['file_size'] ?? 0) . ':' . bin2hex(RowCast::string($row['edge_hash'] ?? null)),
            ];
        }

        if ($files === []) {
            return Result::fileNotFoundFailure('No media file history found for item=' . $mediaItemId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $taskRows = [];
        if ($fileIds !== []) {
            $idRun = SqlFragment::placeholders($fileIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            // Union the durable media_file_events, which survive runtime.db pruning, with the
            // runs' file lists, which name every disposition while the run data lasts. jobs
            // lives in the main database, so the list is joined across schemas.
            $historySql = "SELECT * FROM (
                               SELECT ev.id AS task_file_history_id,
                                      ev.media_file_id,
                                      ev.new_media_file_id,
                                      ev.job_id,
                                      ev.kind AS result_status,
                                      ev.created_at,
                                      -- The jobs row is authoritative for which task a job ran.
                                      -- media_file_events.task_key is stamped by the worker from
                                      -- its env, and a detached worker stamps its own script
                                      -- name, 'task-worker' or 'index' in older rows, onto events
                                      -- whose job knows the real task. History now NAMES the
                                      -- task that replaced a version, so a stale id is a wrong
                                      -- attribution, not just a vague one. Falls back to the event's own id when the
                                      -- event has no job scope.
                                      COALESCE(NULLIF(TRIM(ej.task_key), ''), NULLIF(TRIM(ev.task_key), ''), '') AS task_key,
                                      '' AS task_job_status,
                                      -- The run's report while runtime.db still holds the run, else
                                      -- the sentence the event kept. The literal media_file_id > 0
                                      -- lets the partial job index serve the run's row.
                                      COALESCE(
                                          (SELECT jf.report_json FROM \"runtime\".\"job_files\" jf
                                            WHERE jf.job_id = ev.job_id AND jf.media_file_id = ev.media_file_id
                                              AND jf.media_file_id > 0
                                            LIMIT 1),
                                          CASE WHEN json_valid(ev.details_json) AND json_type(ev.details_json, '$.summary') = 'text'
                                              THEN json_object('v', 1, 'summary', json_extract(ev.details_json, '$.summary'), 'details', json_array())
                                          END
                                      ) AS report_json,
                                      NULL AS effect,
                                      NULL AS matched,
                                      NULL AS result_snapshot_json,
                                      -- The first file a split's parts became, which its Compare opens.
                                      (SELECT CAST(o.value AS INTEGER) FROM \"runtime\".\"job_files\" jf, json_each(jf.output_media_file_ids_json) o
                                        WHERE jf.job_id = ev.job_id AND jf.media_file_id = ev.media_file_id AND jf.media_file_id > 0
                                        ORDER BY jf.id, o.key LIMIT 1) AS first_output_id
                               FROM media_file_events ev
                               LEFT JOIN jobs ej ON ej.id = ev.job_id
                               WHERE ev.media_file_id IN (" . $idRun->sql . ")
                                 -- That Tabularr placed a file, and which parts a split made, are
                                 -- provenance, which the run's own row already tells.
                                 AND ev.kind NOT IN ('" . MediaFileEventRepository::KIND_ADDED . "', '" . MediaFileEventRepository::KIND_SPLIT . "')

                               UNION ALL

                               SELECT COALESCE(tfh.id, 0) AS task_file_history_id,
                                      l.media_file_id,
                                      tfh.new_media_file_id,
                                      l.job_id,
                                      CASE l.state WHEN 1 THEN 'processing'
                                          ELSE COALESCE(tfh.status, CASE l.state WHEN 4 THEN 'skipped' WHEN 5 THEN 'failed' ELSE 'evaluated' END)
                                      END AS result_status,
                                      -- A file with no job_files row has no time of its own, so it
                                      -- takes its run's.
                                      COALESCE(tfh.created_at, tj.finished_at, tj.started_at, tj.created_at, '') AS created_at,
                                      COALESCE(NULLIF(TRIM(tj.task_key), ''), '') AS task_key,
                                      COALESCE(NULLIF(TRIM(tj.status), ''), '') AS task_job_status,
                                      COALESCE(tfh.report_json, CASE WHEN r.summary IS NOT NULL
                                          THEN json_object('v', 1, 'summary', r.summary, 'details', json_array()) END) AS report_json,
                                      tfh.effect,
                                      tfh.matched,
                                      tj.result_snapshot_json,
                                      (SELECT CAST(o.value AS INTEGER) FROM json_each(tfh.output_media_file_ids_json) o ORDER BY o.key LIMIT 1) AS first_output_id
                               FROM \"runtime\".\"job_listed_files\" l
                               LEFT JOIN \"runtime\".\"job_files\" tfh ON tfh.id = l.job_file_id
                               LEFT JOIN \"runtime\".\"job_file_reasons\" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
                               LEFT JOIN jobs tj ON tj.id = l.job_id
                               WHERE l.media_file_id IN (" . $idRun->sql . ") AND l.media_file_id > 0
                                 -- A queued file is enqueued but not yet touched, which is no
                                 -- disposition, so it is noise here.
                                 AND l.state <> 0
                                 -- A disposition that changed the file is also recorded durably in
                                 -- media_file_events by recordDurableDisposition(), so a listed file
                                 -- is dropped whenever an event for the same file, produced file and
                                 -- run already covers it. The match is on that identity rather than a
                                 -- status list, so every change status is covered.
                                 AND NOT EXISTS (
                                     SELECT 1 FROM media_file_events ev2
                                     WHERE ev2.media_file_id = l.media_file_id
                                       AND ev2.job_id IS l.job_id
                                       AND ev2.kind NOT IN ('" . MediaFileEventRepository::KIND_ADDED . "', '" . MediaFileEventRepository::KIND_SPLIT . "')
                                       AND COALESCE(ev2.new_media_file_id, 0) = COALESCE(tfh.new_media_file_id, 0)
                                 )
                           )
                           ORDER BY created_at DESC, task_file_history_id DESC";
            /* sql-identifier: $historySql is assembled above from literals, a class constant, and a bound id list */
            $historyFetch = $this->sqliteStatementRunner->fetchAll(
                $historySql,
                $idRun->bindings,
                'fetchFileHistoryByMediaFileId taskHistory',
                LogCategory::forClass(self::class),
            );

            if (!$historyFetch->isFailure()) {
                foreach ($historyFetch->getValue() as $row) {
                    /** @var array{task_file_history_id: int, media_file_id: int, new_media_file_id: int|null, job_id: int|null, result_status: string, created_at: string, task_key: string, task_job_status: string, report_json: string|null, effect: string|null, matched: int|null, result_snapshot_json: string|null, first_output_id: int|null} $row */
                    $taskRows[] = [
                        'task_file_history_id' => (int) ($row['task_file_history_id'] ?? 0),
                        'media_file_id'        => (int) ($row['media_file_id'] ?? 0),
                        'new_media_file_id'    => isset($row['new_media_file_id']) ? (int) $row['new_media_file_id'] : 0,
                        'task_job_id'          => isset($row['job_id']) ? (int) $row['job_id'] : null,
                        'result_status'        => (string) ($row['result_status'] ?? ''),
                        'created_at'           => (string) ($row['created_at'] ?? ''),
                        'task_key'              => (string) ($row['task_key'] ?? ''),
                        'task_job_status'      => (string) ($row['task_job_status'] ?? ''),
                        'report_summary'       => $this->reportSummary($row),
                        'effect'               => $row['effect'] ?? null,
                        'matched'              => isset($row['matched']) ? (int) $row['matched'] : null,
                        'result_match_word'    => $this->resultMatchWord($row),
                        'first_output_id'      => isset($row['first_output_id']) ? (int) $row['first_output_id'] : 0,
                    ];
                }
            }
        }

        $this->logger->debug(sprintf(
            'File history loaded in %.2fms (media_file_id=%d media_item_id=%d versions=%s task_rows=%s).',
            ($this->monotonicClock->now() - $startedAt) * 1000,
            $mediaFileId,
            $mediaItemId,
            CountFormatter::format(count($files)),
            CountFormatter::format(count($taskRows)),
        ), LogCategory::forClass(self::class));

        return Result::successWithArray([
            'selected_media_file_id' => $mediaFileId,
            'media_item_id'          => $mediaItemId,
            'scope_path'             => (string) ($sourceRow['file_path'] ?? ''),
            'files'                  => $files,
            'identities'             => FileHistoryIdentities::withTheirFiles($identities->getValue(), $lineOfFile),
            'task_rows'              => $taskRows,
        ], 'File history loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Collects every media_files.id that is a version of $seedId, being the connected
     * component of the seed over three kinds of edge:
     *
     *   (a) A lineage edge, pairing media_file_id with new_media_file_id, recorded durably
     *       in media_file_events and, while still fresh, in runtime.job_files.
     *   (b) A shared file_path, from an in-place replacement, or from a file that went
     *       missing and was later restored at the same path, but not from a file that came to
     *       the path, or left it, by a rename.
     *   (c) The same media_item, which is the line of versions of one file. Where an item of
     *       no episode holds several live files, it is not one line, and its primary media
     *       files are split by parsed entry.
     *
     * A real replacement often records no lineage edge and lands at a new path, so (c) is
     * what keeps successive versions of the same file together.
     *
     * The walk is bounded on both iterations and total ids so a pathological
     * graph can never turn one file's history into an unbounded scan.
     *
     * @return list<int> Distinct ids, always including $seedId.
     */
    private function collectRelatedFileIds(int $seedId): array
    {
        if ($seedId < 1) {
            return [];
        }

        $maxIterations = 32;
        $maxVersions = 512;

        $known = [$seedId => true];
        $frontier = [$seedId];
        $iterations = 0;

        while ($frontier !== [] && $iterations < $maxIterations && count($known) < $maxVersions) {
            $iterations++;
            $next = [];

            $neighbors = array_merge(
                $this->fetchLineageNeighbors($frontier),
                $this->fetchSamePathNeighbors($frontier),
                $this->fetchItemEpisodeNeighbors($frontier),
                $this->fetchFoundRenameNeighbors($frontier),
            );
            foreach ($neighbors as $neighborId) {
                if (count($known) >= $maxVersions) {
                    break;
                }
                if ($neighborId > 0 && !isset($known[$neighborId])) {
                    $known[$neighborId] = true;
                    $next[$neighborId] = true;
                }
            }

            $frontier = array_keys($next);
        }

        return array_map('intval', array_keys($known));
    }

    /**
     * Both ends of every lineage edge that touches any of $ids, drawn from the
     * durable media_file_events log and the live runtime.job_files rows.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function fetchLineageNeighbors(array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }

        $idRun = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT media_file_id AS a, new_media_file_id AS b FROM media_file_events
              WHERE media_file_id IN (' . $idRun->sql . ') OR new_media_file_id IN (' . $idRun->sql . ')
             UNION
             SELECT media_file_id AS a, new_media_file_id AS b FROM "runtime"."job_files"
              WHERE media_file_id IN (' . $idRun->sql . ') OR new_media_file_id IN (' . $idRun->sql . ')',
            $idRun->bindings,
            'fetchLineageNeighbors',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return [];
        }

        $out = [];
        foreach ($fetch->getValue() as $row) {
            $a = RowCast::int($row['a'] ?? null);
            $b = RowCast::int($row['b'] ?? null);
            if ($a > 0) {
                $out[$a] = true;
            }
            if ($b > 0) {
                $out[$b] = true;
            }
        }

        return array_map('intval', array_keys($out));
    }

    /** The episodes the line of a found rename's old row `oi` holds, a side file's line counting its video's, in ID order. */
    private const string OLD_LINE_EPISODES = '(SELECT group_concat(e.media_entry_id) FROM (SELECT l.media_entry_id FROM media_entry_items l
                  WHERE l.media_item_id = COALESCE(oi.video_item_id, oi.id) ORDER BY l.media_entry_id) e)';

    /** The episodes the line of a found rename's new row `ni` holds, a side file's line counting its video's, in ID order. */
    private const string NEW_LINE_EPISODES = '(SELECT group_concat(e.media_entry_id) FROM (SELECT l.media_entry_id FROM media_entry_items l
                  WHERE l.media_item_id = COALESCE(ni.video_item_id, ni.id) ORDER BY l.media_entry_id) e)';

    /**
     * Both ends of each rename or move a scan found that took a file of $ids to another item of
     * its title, as to another episode. A scan closes the old row as renamed or moved and writes
     * the new one in the same second with the same size and edge hash, and records no event, so the
     * two are joined here by those values. See docs/MEDIA_IDENTITY.md "History by identity".
     *
     * Two files of the same bytes renamed in the same second, such as the same subtitle beside two
     * episodes, give each old row two new ones. Of several, the one whose line holds the same
     * episodes as the old row's line is its next version, where a side file's line holds its
     * video's, and where none or more than one does, the old row has no next version here, so a
     * file's History never lists another episode's file by its checksum alone.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function fetchFoundRenameNeighbors(array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }
        $touching = $this->foundRenamePairs($ids);
        if ($touching === []) {
            return [];
        }
        $ends = [];
        foreach ($touching as $pair) {
            $ends[$pair['old']] = true;
            $ends[$pair['new']] = true;
        }
        // Every pair of every end, so each old row's and new row's other candidates are known.
        $pairs = $this->foundRenamePairs(array_values(array_map('intval', array_keys($ends))));
        $byOld = [];
        $byNew = [];
        foreach ($pairs as $pair) {
            $byOld[$pair['old']][$pair['new']] = $pair;
            $byNew[$pair['new']][$pair['old']] = $pair;
        }
        $seeds = array_fill_keys($ids, true);
        $out = [];
        foreach ($pairs as $pair) {
            if (self::onlyCandidate($byOld[$pair['old']]) !== $pair['new'] || self::onlyCandidate($byNew[$pair['new']]) !== $pair['old']) {
                continue;
            }
            if (isset($seeds[$pair['old']])) {
                $out[$pair['new']] = true;
            }
            if (isset($seeds[$pair['new']])) {
                $out[$pair['old']] = true;
            }
        }

        return array_map('intval', array_keys($out));
    }

    /**
     * The candidate of a row that is its other end: the only candidate, or of several the only one
     * whose line holds the same episodes as the row's own, else none.
     *
     * @param non-empty-array<int, array{old: int, new: int, same: bool}> $candidates
     */
    private static function onlyCandidate(array $candidates): ?int
    {
        if (count($candidates) === 1) {
            return array_key_first($candidates);
        }
        $same = array_keys(array_filter($candidates, static fn(array $pair): bool => $pair['same']));

        return count($same) === 1 ? $same[0] : null;
    }

    /**
     * Every pair of a renamed or moved row and a row of another item of its title written in the
     * second it was closed with the same size and edge hash, where either end is one of $ids, with
     * whether the two lines hold the same episodes, a side file's line counting its video's.
     *
     * @param non-empty-list<int> $ids
     * @return list<array{old: int, new: int, same: bool}>
     */
    private function foundRenamePairs(array $ids): array
    {
        $allocator = new SqlPlaceholderAllocator();
        $idRun = SqlBoundValues::of($ids, $allocator, SQLITE3_INTEGER);
        $reasons = SqlBoundValues::of([DeleteReason::RENAMED, DeleteReason::MOVED], $allocator, SQLITE3_TEXT);

        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the files one or two steps from the versions of one file, which are a handful */
                    o.id AS old_id, n.id AS new_id, ' . self::OLD_LINE_EPISODES . ' AS old_episodes, ' . self::NEW_LINE_EPISODES . ' AS new_episodes
               FROM media_files o
               JOIN media_items oi ON oi.id = o.media_item_id
               JOIN media_items ni ON ni.media_title_id = oi.media_title_id AND ni.id <> oi.id
               JOIN media_files n ON n.media_item_id = ni.id AND n.created_at = o.deleted_at AND n.file_size = o.file_size AND n.edge_hash = o.edge_hash AND n.id > o.id
              WHERE o.id IN (' . $idRun->sql . ') AND o.deleted_reason IN (' . $reasons->sql . ') AND o.edge_hash IS NOT NULL
             UNION
             SELECT o.id, n.id, ' . self::OLD_LINE_EPISODES . ', ' . self::NEW_LINE_EPISODES . ' FROM media_files n
               JOIN media_files o ON o.deleted_at = n.created_at AND o.file_size = n.file_size AND o.edge_hash = n.edge_hash AND o.id < n.id
                AND o.deleted_reason IN (' . $reasons->sql . ') AND o.media_item_id <> n.media_item_id
               JOIN media_items oi ON oi.id = o.media_item_id
               JOIN media_items ni ON ni.id = n.media_item_id AND ni.media_title_id = oi.media_title_id
              WHERE n.id IN (' . $idRun->sql . ') AND n.edge_hash IS NOT NULL',
            [...$idRun->bindings, ...$reasons->bindings],
            'fetchFoundRenameNeighbors',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return [];
        }
        $pairs = [];
        foreach ($fetch->getValue() as $row) {
            $old = RowCast::int($row['old_id'] ?? null);
            $new = RowCast::int($row['new_id'] ?? null);
            if ($old < 1 || $new < 1) {
                continue;
            }
            $oldEpisodes = RowCast::nullableString($row['old_episodes'] ?? null);
            $pairs[] = ['old' => $old, 'new' => $new, 'same' => $oldEpisodes !== null && $oldEpisodes === RowCast::nullableString($row['new_episodes'] ?? null)];
        }

        return $pairs;
    }

    /**
     * Ids of the files that followed one another at a path with any of $ids, such as a
     * soft-deleted row and the live row that replaced it in place.
     *
     * A rename or a move takes a file away from its path, so a file that arrives there later is
     * another file, and a file that a rename brought to a path is not the next version of the one
     * that left it. Neither joins the two, unless their size and edge hash are the same. A file
     * that a rename brought has a row closed as renamed or moved at another path in the second its
     * own row was written, with the same size and edge hash.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function fetchSamePathNeighbors(array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }

        $allocator = new SqlPlaceholderAllocator();
        $idRun = SqlBoundValues::of($ids, $allocator, SQLITE3_INTEGER);
        $reasons = SqlBoundValues::of([DeleteReason::RENAMED, DeleteReason::MOVED], $allocator, SQLITE3_TEXT);

        $fetch = $this->sqliteStatementRunner->fetchAll(
            "SELECT /* bulk-read-allow: the rows of the paths one file's history holds */ at_path.id, at_path.file_path, at_path.file_size || ':' || COALESCE(hex(at_path.edge_hash), '') AS content,
                    COALESCE(at_path.deleted_reason IN ({$reasons->sql}), 0) AS left_by_rename,
                    EXISTS (SELECT 1 FROM media_files o
                             WHERE o.deleted_at = at_path.created_at AND o.file_size = at_path.file_size AND o.edge_hash = at_path.edge_hash
                               AND o.id < at_path.id AND o.file_path <> at_path.file_path AND o.deleted_reason IN ({$reasons->sql})) AS came_by_rename
               FROM media_files at_path
              WHERE at_path.file_path <> ''
                AND at_path.file_path IN (
                    SELECT file_path FROM media_files WHERE id IN ({$idRun->sql}) AND file_path <> ''
                )
              ORDER BY at_path.file_path, at_path.id",
            [...$idRun->bindings, ...$reasons->bindings],
            'fetchSamePathNeighbors',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return [];
        }

        $runs = [];
        $before = null;
        foreach ($fetch->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            if ($id < 1) {
                continue;
            }
            $path = RowCast::string($row['file_path'] ?? null);
            $content = RowCast::string($row['content'] ?? null);
            $follows = $before !== null && $before['path'] === $path
                && ($before['content'] === $content || (!$before['left'] && RowCast::int($row['came_by_rename'] ?? null) === 0));
            if ($follows) {
                $runs[array_key_last($runs) ?? 0][] = $id;
            } else {
                $runs[] = [$id];
            }
            $before = ['path' => $path, 'content' => $content, 'left' => RowCast::int($row['left_by_rename'] ?? null) === 1];
        }

        $seeds = array_fill_keys($ids, true);
        $out = [];
        foreach ($runs as $run) {
            if (array_intersect_key($seeds, array_fill_keys($run, true)) !== []) {
                array_push($out, ...$run);
            }
        }

        return $out;
    }

    /**
     * Files on the same line of versions as any of $ids, which are the files of its media_item.
     * An item of no episode that holds several live files is no line of one file, as an
     * unmatched title's item once held each of its episodes, so there the files that share
     * the parsed episode key are the versions.
     *
     * The parsed key joins primary media only. A disc's `00800.clpi` shares its clip's
     * stem and a film's `.nfo` shares the film's, and neither is a version of the video.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function fetchItemEpisodeNeighbors(array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }

        $in = SqlBoundValues::of($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        $seedFetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT mf.media_item_id AS item_id, mf.filename, (SELECT mei.media_entry_id FROM media_entry_items mei WHERE mei.media_item_id = mi.id AND mei.position = 1 LIMIT 1) AS episode_id,
                    (SELECT COUNT(*) FROM media_files live WHERE live.media_item_id = mf.media_item_id AND live.deleted_at IS NULL) AS live_files
             FROM media_files mf
             LEFT JOIN media_items mi ON mi.id = mf.media_item_id
             WHERE mf.id IN (' . $in->sql . ') AND mf.media_item_id IS NOT NULL',
            $in->bindings,
            'fetchItemEpisodeNeighbors seeds',
            LogCategory::forClass(self::class),
        );
        if ($seedFetch->isFailure()) {
            return [];
        }

        /** @var array<int, bool> $lines item_id => include every file */
        $lines = [];
        /** @var array<int, array<string, bool>> $titleLevelKeys item_id => episode keys to match */
        $titleLevelKeys = [];
        foreach ($seedFetch->getValue() as $row) {
            $itemId = RowCast::int($row['item_id'] ?? null);
            if ($itemId < 1) {
                continue;
            }
            $episodeId = RowCast::nullableInt($row['episode_id'] ?? null);
            if (($episodeId !== null && $episodeId > 0) || RowCast::int($row['live_files'] ?? null) <= 1) {
                $lines[$itemId] = true;
                continue;
            }
            $filename = RowCast::string($row['filename'] ?? '');
            if (self::isPrimaryMedia($filename)) {
                $titleLevelKeys[$itemId][EpisodeFileKey::of($filename)] = true;
            }
        }

        $itemIds = array_values(array_unique(array_merge(array_keys($lines), array_keys($titleLevelKeys))));
        if ($itemIds === []) {
            return [];
        }

        $idRun = SqlBoundValues::of($itemIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        $candidateFetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, media_item_id, filename FROM media_files WHERE media_item_id IN (' . $idRun->sql . ')',
            $idRun->bindings,
            'fetchItemEpisodeNeighbors candidates',
            LogCategory::forClass(self::class),
        );
        if ($candidateFetch->isFailure()) {
            return [];
        }

        $out = [];
        foreach ($candidateFetch->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $itemId = RowCast::int($row['media_item_id'] ?? null);
            if ($id < 1 || $itemId < 1) {
                continue;
            }
            if (isset($lines[$itemId])) {
                $out[$id] = true;
                continue;
            }
            $filename = RowCast::string($row['filename'] ?? '');
            if (isset($titleLevelKeys[$itemId]) && self::isPrimaryMedia($filename)
                && isset($titleLevelKeys[$itemId][EpisodeFileKey::of($filename)])) {
                $out[$id] = true;
            }
        }

        return array_map('intval', array_keys($out));
    }

    private static function isPrimaryMedia(string $filename): bool
    {
        // A file with no extension is primary media to identity, so it is here too.
        $extension = pathinfo($filename, PATHINFO_EXTENSION);

        return $extension === '' || FileTypeService::isPrimaryMediaExtension($extension);
    }

    /**
     * The summary of the run's stored report, or '' when there is none.
     *
     * @param array{job_id: int|null, media_file_id: int, report_json: string|null} $row
     */
    private function reportSummary(array $row): string
    {
        $report = FileReport::fromJson($row['report_json'] ?? null, $problem);
        if ($problem !== null) {
            $identity = sprintf('job_id=%d:media_file_id=%d', $row['job_id'] ?? 0, $row['media_file_id']);
            $this->logger->warning(StoredJsonProblem::row('runtime.job_files', 'report_json', $identity, $problem, 'no report'), LogCategory::forClass(self::class));
        }

        return $report->summary ?? '';
    }

    /**
     * The match word a finder run stored at launch, or '' for a run that stored none.
     *
     * @param array{job_id: int|null, result_snapshot_json: string|null} $row
     */
    private function resultMatchWord(array $row): string
    {
        $snapshot = TaskResultSnapshot::fromStored($row['result_snapshot_json'] ?? null, $problem);
        if ($problem !== null) {
            $this->logger->warning(StoredJsonProblem::row('jobs', 'result_snapshot_json', $row['job_id'] ?? 0, $problem, 'no result snapshot'), LogCategory::forClass(self::class));
        }

        return $snapshot?->finderWording()->match ?? '';
    }
}
