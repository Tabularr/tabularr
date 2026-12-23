<?php

declare(strict_types=1);

namespace App\MediaInfo\Database;

use App\Core\Database\MainDatabase;
use App\Core\Database\MediaInfoTrackFigures;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Exclusions\EnrichmentScopePredicate;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoRecordBuilder;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\VideoBitrate;

/**
 * The sole write path to any `mediainfo_*` table. The scanner, the worker pool, the force
 * refresh and a task's re-persist through OutputFileReconciler all reach it through
 * {@see replaceRecord()}, which is why the field-population cache bump lives here rather
 * than in each caller.
 */
class MediaInfoRepository
{
    /**
     * A `mediainfo_general_tracks` row that records a probe which produced nothing usable.
     *
     * mediainfo answered, so the row exists and carries a version, and reported no format,
     * no duration and no stream of any kind. That is a failed read rather than a described
     * file, and {@see getLiveMediaFileIdsWithoutMediaInfo()} treats it as absent so the file
     * is probed again.
     *
     * Two things keep it from over-matching. `image_count` is in the counter test, so
     * artwork, which legitimately has no duration and no audio or video streams, is never a
     * candidate; 20,000 JPEGs on a large library would otherwise be re-probed on every
     * scan. And the stored counters are General-track values, so a row can carry real tracks
     * while its counters read zero, which is why the NOT EXISTS pass asks the track tables
     * directly: any `mediainfo_*` row for the file means the probe produced something and
     * the file is left alone. Each of those tables is indexed on `media_file_id`, and the
     * counter test short-circuits first, so this is evaluated only for rows that already
     * look empty.
     *
     * The final clause excludes rows where every prober has already failed, meaning
     * mediainfo read nothing and the ffprobe fallback refused the file too; see
     * {@see \App\MediaInfo\Models\MediaInfoGeneral::UNREADABLE_MISC_KEY}. Those are the
     * `.txt`, `.lnk` and `.rar` rows in `media_files`, which are not media and carry a
     * verdict re-probing cannot change. Without the clause, treating an unusable row as
     * stale puts all of them through both tools on every scan, which the scan contract
     * forbids. The key is matched with its quotes, so it cannot collide with the same word
     * appearing inside a mediainfo field's value.
     */
    private const string UNUSABLE_MEDIAINFO_ROW = "(COALESCE(mg.format, '') = ''
                     AND mg.duration IS NULL
                     AND COALESCE(mg.video_count, 0) = 0
                     AND COALESCE(mg.audio_count, 0) = 0
                     AND COALESCE(mg.text_count, 0) = 0
                     AND COALESCE(mg.image_count, 0) = 0
                     AND NOT EXISTS (SELECT 1 FROM mediainfo_video_tracks v WHERE v.media_file_id = mf.id)
                     AND NOT EXISTS (SELECT 1 FROM mediainfo_audio_tracks a WHERE a.media_file_id = mf.id)
                     AND NOT EXISTS (SELECT 1 FROM mediainfo_text_tracks  t WHERE t.media_file_id = mf.id)
                     AND NOT EXISTS (SELECT 1 FROM mediainfo_music_tags mu WHERE mu.media_file_id = mf.id)
                     AND instr(COALESCE(mg.misc_json, ''), '\"" . MediaInfoGeneral::UNREADABLE_MISC_KEY . "\"') = 0)";

    private readonly SqliteConnection $db;
    private readonly SqliteTransactionRunner $transactions;
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase                              $mainDatabase,
        private readonly LoggerInterface                              $logger,
        private readonly ResultHandler                                $resultHandler,
        SqliteRunnerFactory                          $sqliteRunnerFactory,
        private readonly ScanExclusionPolicyFactory  $exclusionPolicyFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * @return array{id:int,file_path:string,file_size:int,file_mtime:int,original_language:string|null}|null
     */
    public function findLiveMediaFileByPath(string $path): ?array
    {
        $this->logger->debug('Looking up live media_file by path: ' . LogText::path($path), LogCategory::forClass(self::class));

        $fetchResult = $this->runner->fetchOne(
            'SELECT mf.id, mf.file_path, mf.file_size, mf.file_mtime, mtd.original_language
             FROM media_files mf
             LEFT JOIN media_items mi ON mi.id = mf.media_item_id
             LEFT JOIN media_title_details mtd ON mtd.media_title_id = mi.media_title_id
             WHERE mf.deleted_at IS NULL AND mf.file_path = :file_path',
            [':file_path' => [$path, SQLITE3_TEXT]],
            'findLiveMediaFileByPath',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return null;
        }
        $row = $fetchResult->getValue();
        if ($row === null) {
            $this->logger->debug('No live media_file row for path.', LogCategory::forClass(self::class));
            return null;
        }

        return [
            'id'         => RowCast::int($row['id']),
            'file_path'  => RowCast::string($row['file_path']),
            'file_size'  => RowCast::int($row['file_size']),
            'file_mtime' => RowCast::int($row['file_mtime']),
            'original_language' => RowCast::nullableString($row['original_language'] ?? null),
        ];
    }

    /**
     * @param array<int> $mediaFileIds
     * @return array<int, array{id:int,file_path:string,file_size:int,file_mtime:int}>
     */
    public function getLiveMediaFilesByIds(array $mediaFileIds): array
    {
        if ($mediaFileIds === []) {
            return [];
        }

        $ids = array_values(array_unique(array_map('intval', $mediaFileIds)));
        if ($ids === []) {
            return [];
        }

        $this->logger->debug('Loading live media_files by ID list count=' . count($ids), LogCategory::forClass(self::class));

        $rows = [];
        foreach (array_chunk($ids, 900) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $fetchResult = $this->runner->fetchAll(
                'SELECT id, file_path, file_size, file_mtime
                 FROM media_files
                 WHERE deleted_at IS NULL AND id IN (' . $in->sql . ')',
                $in->bindings,
                'getLiveMediaFilesByIds chunk',
                LogCategory::forClass(self::class),
            );

            if ($fetchResult->isFailure()) {
                continue;
            }

            foreach ($fetchResult->getValue() as $row) {
                $rows[] = [
                    'id'         => RowCast::int($row['id']),
                    'file_path'  => RowCast::string($row['file_path']),
                    'file_size'  => RowCast::int($row['file_size']),
                    'file_mtime' => RowCast::int($row['file_mtime']),
                ];
            }
        }

        $this->logger->verbose('Loaded live media_files by ids: ' . count($rows), LogCategory::forClass(self::class));

        return $rows;
    }

    /**
     * The ids among `$mediaFileIds` whose stored extension is one of `$extensions`, which are
     * lowercase and without the dot. A scan classes the files its gap fill queues with it. A
     * chunk that cannot be read adds none of its ids.
     *
     * @param list<int> $mediaFileIds
     * @param list<string> $extensions
     * @return list<int>
     */
    public function filterMediaFileIdsByExtension(array $mediaFileIds, array $extensions): array
    {
        if ($mediaFileIds === [] || $extensions === []) {
            return [];
        }
        $matched = [];
        foreach (array_chunk($mediaFileIds, 900) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $ids = SqlBoundValues::of($chunk, $allocator, SQLITE3_INTEGER);
            $named = SqlFragment::inList("lower(COALESCE(file_extension, ''))", $extensions, $allocator);
            $result = $this->runner->fetchColumnList(
                'SELECT id FROM media_files WHERE id IN (' . $ids->sql . ') AND ' . $named->sql,
                $ids->bindings + $named->bindings,
                'filterMediaFileIdsByExtension',
                LogCategory::forClass(self::class),
            )->log($this->resultHandler, __METHOD__);
            if ($result->isSuccess()) {
                array_push($matched, ...$result->getValue());
            }
        }

        return $matched;
    }

    /**
     * How many live files under the given directory prefixes need media info, with how many of
     * them are audio files, by the same rule as {@see getLiveMediaFileIdsWithoutMediaInfo()}.
     * An empty list counts every live file. A scan asks it before its walk's first slice is
     * sized, so its bar knows the files an earlier scan left unread, and it counts rather than
     * lists, because the scan lists them once its walk is done. Scopes that nest across chunks
     * count a file once for each chunk, which an estimate can bear.
     *
     * @param list<string> $directoryScopes
     * @return Result<array{files: int, audio: int}>
     */
    public function countFilesWithoutMediaInfoUnder(array $directoryScopes): Result
    {
        $scopeChunks = PathScopeCondition::chunks($directoryScopes, []);
        $covered = EnrichmentScopePredicate::covers($this->exclusionPolicyFactory->current(), new SqlPlaceholderAllocator('x'));
        $files = 0;
        $audio = 0;
        foreach ($scopeChunks === [] ? [null] : $scopeChunks as $scope) {
            $whereClauses = ['mf.deleted_at IS NULL', '(mg.id IS NULL OR ' . self::UNUSABLE_MEDIAINFO_ROW . ')', $covered->sql];
            $params = $covered->bindings;
            $indexHint = '';
            if ($scope !== null) {
                $whereClauses[] = '(' . $scope->sql . ')';
                $params = $covered->bindings + $scope->bindings;
                $indexHint = PathScopeCondition::LIVE_SCOPE_INDEX_HINT;
            }
            $audioList = SqlFragment::inList("lower(COALESCE(mf.file_extension, ''))", FileTypeService::extensionsIn(FileTypeService::CATEGORY_AUDIO), new SqlPlaceholderAllocator('a'));

            /* sql-identifier: the index hint is a class constant and the WHERE is a literal predicate list with bound values */
            $result = $this->runner->fetchOne(
                'SELECT COUNT(*) AS files, COALESCE(SUM(CASE WHEN ' . $audioList->sql . ' THEN 1 ELSE 0 END), 0) AS audio
                FROM media_files mf' . $indexHint . '
                LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id
                WHERE ' . implode(' AND ', $whereClauses),
                $params + $audioList->bindings,
                'countFilesWithoutMediaInfoUnder',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $row = $result->getValue() ?? [];
            $files += RowCast::int($row['files'] ?? 0);
            $audio += RowCast::int($row['audio'] ?? 0);
        }

        return Result::successWithArray(['files' => $files, 'audio' => $audio]);
    }

    /**
     * Ids of live media_files whose mediainfo is missing or unusable, scoped to the given
     * directory prefixes, explicit file paths, or both. Two empty arrays return every live
     * media_file needing mediainfo.
     *
     * Unusable belongs in that question. Asking only `mg.id IS NULL` makes a file whose
     * probe failed, leaving a row that records a mediainfo version and nothing else, look
     * like a file read successfully. It is never re-queued, and because the row's
     * `source_size` and `source_mtime` match the file on disk, the refresh check skips it
     * too. On a large library a mediainfo bug left 365 such rows, 319 of them MP3s
     * with no duration, no bitrate, no tags and no MusicBrainz ids, and re-scanning could
     * not recover them once the underlying bug was fixed.
     *
     * An empty row therefore counts as absent. The emptiness test requires every stream
     * counter to be zero, `image_count` included, so a legitimately duration-less artwork
     * row, of which that library has 20,000, is not dragged back in on every scan.
     *
     * @param array<int, string> $directoryScopes
     * @param array<int, string> $fileScopes
     * @return array<int, int>
     */
    public function getLiveMediaFileIdsWithoutMediaInfo(array $directoryScopes, array $fileScopes): array
    {
        $scopeChunks = PathScopeCondition::chunks($directoryScopes, $fileScopes);

        // An empty scope means every live file, which is one unscoped statement. Otherwise
        // there is one statement per chunk, unioned. Chunks can overlap through nested
        // scopes, so the ids are collected as a set.
        //
        // The Tier-B exclusion predicate belongs in the query rather than in a filter over
        // the result. This pass is the sanctioned absence-driven sweep; see
        // docs/LIBRARY_SCAN_CONTRACT.md. It is legal because doing the work writes the fact
        // that removes the row from the predicate: a probe leaves either a real mediainfo row
        // or an unreadable marker, and the file is never asked about again. A file another
        // program holds without read sharing writes neither and stays a candidate, for one
        // failed open a scan, until the program closes it. A Tier-B file is never probed, so
        // it writes nothing and answers this query identically on every scan. Filtering the ids afterwards would suppress the probe but not the candidacy,
        // which produces correct results that cost an hour.
        $covered = EnrichmentScopePredicate::covers($this->exclusionPolicyFactory->current(), new SqlPlaceholderAllocator('x'));

        $seen = [];
        foreach ($scopeChunks === [] ? [null] : $scopeChunks as $scope) {
            $whereClauses = ['mf.deleted_at IS NULL', '(mg.id IS NULL OR ' . self::UNUSABLE_MEDIAINFO_ROW . ')', $covered->sql];
            $params = $covered->bindings;
            $indexHint = '';
            if ($scope !== null) {
                $whereClauses[] = '(' . $scope->sql . ')';
                // Union rather than assignment, because the exclusion bindings are already
                // in $params. Placeholder names cannot collide: the scope's come from
                // SqlPlaceholderAllocator with a `:v…` prefix and the exclusions' use `:x…`.
                $params = $covered->bindings + $scope->bindings;
                $indexHint = PathScopeCondition::LIVE_SCOPE_INDEX_HINT;
            }

            $sql = 'SELECT /* bulk-read-allow: one id per file without usable MediaInfo, read by the scan worker */ mf.id
                FROM media_files mf' . $indexHint . '
                LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id
                WHERE ' . implode(' AND ', $whereClauses);

            /* sql-identifier: the index hint is a class constant and the WHERE is a literal predicate list with bound values */
            $result = $this->runner->fetchColumnList(
                $sql,
                $params,
                'getLiveMediaFileIdsWithoutMediaInfo',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                $this->logger->error('getLiveMediaFileIdsWithoutMediaInfo failed: ' . $result->getMessage(), LogCategory::forClass(self::class));
                return [];
            }

            foreach ($result->getValue() as $id) {
                $seen[$id] = true;
            }
        }

        $ids = array_keys($seen);
        $this->logger->verbose('Live media_files missing MediaInfo in scope: ' . count($ids), LogCategory::forClass(self::class));
        return $ids;
    }

    /**
     * Ids of live media_files in scope whose row is the verdict of reads that timed out; see
     * {@see MediaInfoGeneral::TIMED_OUT_MISC_VALUE}, or a verdict written before timeouts were told
     * apart from a file no reader could describe, which may stand for either; see
     * {@see MediaInfoGeneral::UNREADABLE_MISC_VALUE}. Scan & Update reads them once more, and
     * {@see getLiveMediaFileIdsWithoutMediaInfo()} leaves them out, as it does every marked row.
     *
     * The value is matched with its key and its quotes, as the row's JSON stores them, and the
     * tests on the format and the duration come first, so only a row that describes nothing
     * pays for the search of its JSON. A file left out of enrichment is left out here too.
     *
     * @param array<int, string> $directoryScopes
     * @param array<int, string> $fileScopes
     * @return list<int>
     */
    public function getLiveMediaFileIdsMarkedTimedOut(array $directoryScopes, array $fileScopes): array
    {
        $scopeChunks = PathScopeCondition::chunks($directoryScopes, $fileScopes);
        $covered = EnrichmentScopePredicate::covers($this->exclusionPolicyFactory->current(), new SqlPlaceholderAllocator('x'));
        $marker = '"' . MediaInfoGeneral::UNREADABLE_MISC_KEY . '":"' . MediaInfoGeneral::TIMED_OUT_MISC_VALUE . '"';
        $oldMarker = '"' . MediaInfoGeneral::UNREADABLE_MISC_KEY . '":"' . MediaInfoGeneral::UNREADABLE_MISC_VALUE . '"';

        $seen = [];
        foreach ($scopeChunks === [] ? [null] : $scopeChunks as $scope) {
            $whereClauses = [
                'mf.deleted_at IS NULL',
                "COALESCE(mg.format, '') = ''",
                'mg.duration IS NULL',
                "(instr(COALESCE(mg.misc_json, ''), :timed_out_marker) > 0 OR instr(COALESCE(mg.misc_json, ''), :old_marker) > 0)",
                $covered->sql,
            ];
            $params = $covered->bindings + [':timed_out_marker' => [$marker, SQLITE3_TEXT], ':old_marker' => [$oldMarker, SQLITE3_TEXT]];
            $indexHint = '';
            if ($scope !== null) {
                $whereClauses[] = '(' . $scope->sql . ')';
                $params += $scope->bindings;
                $indexHint = PathScopeCondition::LIVE_SCOPE_INDEX_HINT;
            }

            $sql = 'SELECT /* bulk-read-allow: one id per file whose MediaInfo read timed out, read by Scan & Update */ mf.id
                FROM media_files mf' . $indexHint . '
                JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id
                WHERE ' . implode(' AND ', $whereClauses);

            /* sql-identifier: the index hint is a class constant and the WHERE is a literal predicate list with bound values */
            $result = $this->runner->fetchColumnList(
                $sql,
                $params,
                'getLiveMediaFileIdsMarkedTimedOut',
                LogCategory::forClass(self::class),
            )->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                return [];
            }
            foreach ($result->getValue() as $id) {
                $seen[$id] = true;
            }
        }

        return array_keys($seen);
    }

    /**
     * How many live media_files the gap fill would read in a scan of every library, which is
     * {@see getLiveMediaFileIdsWithoutMediaInfo()} unscoped, counted in the same statement
     * shape with the same enrichment exclusions. The Libraries page shows it while Read MediaInfo
     * in Library Scans is off, as the files that wait for Read Missing MediaInfo.
     *
     * @return Result<int>
     */
    public function countLiveMediaFilesWithoutMediaInfo(): Result
    {
        $covered = EnrichmentScopePredicate::covers($this->exclusionPolicyFactory->current(), new SqlPlaceholderAllocator('x'));

        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*)
                FROM media_files mf
                LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id
                WHERE mf.deleted_at IS NULL AND (mg.id IS NULL OR ' . self::UNUSABLE_MEDIAINFO_ROW . ') AND ' . $covered->sql,
            $covered->bindings,
            'countLiveMediaFilesWithoutMediaInfo',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The live files whose stored MediaInfo a fast read wrote, newest file first by its
     * modification time, which are the files Read Detailed MediaInfo reads.
     *
     * A file whose detailed read failed for its own reason is left out, see
     * {@see MediaInfoGeneral::DETAILED_UNREADABLE_MISC_KEY}, unless `$withUnreadable` asks for
     * it, as a run a person started on chosen files does. A file excluded from enrichment is
     * left out in the query, as the gap fill leaves it out, because it is never read and would
     * otherwise be found again on every run. The partial index
     * `idx_mediainfo_general_tracks_fast_read` holds only the fast rows, so the query costs
     * nothing on a library read in detail.
     *
     * @param array<int, string> $scopes Folders and files to stay within. Empty means every library.
     * @return Result<list<int>>
     */
    public function fastReadMediaFileIds(array $scopes = [], bool $withUnreadable = false): Result
    {
        $covered = EnrichmentScopePredicate::covers($this->exclusionPolicyFactory->current(), new SqlPlaceholderAllocator('x'));
        $scopeChunks = PathScopeCondition::chunks($scopes, []);

        /** @var array<int, int> $mtimes */
        $mtimes = [];
        foreach ($scopeChunks === [] ? [null] : $scopeChunks as $scope) {
            $where = ["mg.parse_speed = '0'", 'mf.deleted_at IS NULL', $covered->sql];
            $params = $covered->bindings + ($scope === null ? [] : $scope->bindings);
            if (!$withUnreadable) {
                $where[] = "COALESCE(mg.misc_json, '') NOT LIKE :marker";
                $params[':marker'] = [self::detailedUnreadablePattern(), SQLITE3_TEXT];
            }
            if ($scope !== null) {
                $where[] = '(' . $scope->sql . ')';
            }
            // `/* bulk-read-allow */`: two integers a row, bounded by width as
            // getLiveMediaFileIdsInScope() is, because the run reads every one of them. The rows
            // are taken one at a time, because an install that read its whole library fast
            // holds every file here, and all the rows at once cost about 550 bytes a file.
            /* sql-identifier: the WHERE is a literal predicate list with bound values */
            $rows = $this->runner->fetchUntil(
                'SELECT /* bulk-read-allow */ mf.id, mf.file_mtime
                   FROM mediainfo_general_tracks mg INDEXED BY idx_mediainfo_general_tracks_fast_read
                   JOIN media_files mf ON mf.id = mg.media_file_id
                  WHERE ' . implode(' AND ', $where),
                $params,
                'fastReadMediaFileIds',
                static function (array $row) use (&$mtimes): bool {
                    $mtimes[RowCast::int($row['id'] ?? null)] = RowCast::int($row['file_mtime'] ?? null);

                    return true;
                },
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
        }
        // Newest first, and the higher id first among files of one second, so every run takes the same order.
        $ids = array_keys($mtimes);
        usort($ids, static fn(int $a, int $b): int => [$mtimes[$b], $b] <=> [$mtimes[$a], $a]);

        return Result::successWithArray($ids, 'Fast-read files listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether any live file still holds a fast read that Read Detailed MediaInfo would read,
     * answered from the partial index, so the schedule may ask every few minutes.
     *
     * @param list<string> $outside Folders whose files do not count, such as shares recorded as
     *        silent, which the schedule leaves alone.
     * @return Result<bool>
     */
    public function hasFastReadFiles(array $outside = []): Result
    {
        $covered = EnrichmentScopePredicate::covers($this->exclusionPolicyFactory->current(), new SqlPlaceholderAllocator('x'));
        $where = '';
        $bindings = $covered->bindings + [':marker' => [self::detailedUnreadablePattern(), SQLITE3_TEXT]];
        $chunks = PathScopeCondition::chunks($outside, []);
        if (count($chunks) > 1) {
            // Each chunk names its values alike, so two cannot share one statement. One chunk
            // holds 200 folders, far more silent shares than an install has, and past that every
            // file counts, so the schedule runs as it would without the record.
            $chunks = [];
        }
        foreach ($chunks as $chunk) {
            $where .= ' AND NOT (' . $chunk->sql . ')';
            $bindings += $chunk->bindings;
        }
        /* sql-identifier: the exclusion predicate and the folder predicates are literal fragments with bound values */
        $found = $this->runner->fetchOne(
            "SELECT mf.id
               FROM mediainfo_general_tracks mg INDEXED BY idx_mediainfo_general_tracks_fast_read
               JOIN media_files mf ON mf.id = mg.media_file_id
              WHERE mg.parse_speed = '0' AND mf.deleted_at IS NULL AND COALESCE(mg.misc_json, '') NOT LIKE :marker AND " . $covered->sql . $where,
            $bindings,
            'hasFastReadFiles',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }

        return Result::successWithBool($found->getValue() !== null, 'Fast-read files asked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The audio and video tracks of a file whose stored row a fast read wrote, in the file's
     * track order, or null when the file has no row or its row is detailed.
     *
     * Each track carries only the columns {@see \App\MediaInfo\FastReadFacts} judges by, as the
     * fast read stored them, with an empty string for an empty column. `unreadable` is true
     * when the file's last detailed read failed for the file's own reason.
     *
     * @return Result<array{audio: list<array<string, string>>, video: list<array<string, string>>, unreadable: bool}|null>
     */
    public function fastReadTracks(int $mediaFileId): Result
    {
        $category = LogCategory::forClass(self::class);
        $general = $this->runner->fetchOne(
            "SELECT COALESCE(misc_json, '') AS misc_json FROM mediainfo_general_tracks WHERE media_file_id = :media_file_id AND parse_speed = '0'",
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'fastReadTracks.general',
            $category,
        );
        if ($general->isFailure()) {
            return $general;
        }
        $row = $general->getValue();
        if ($row === null) {
            return Result::success('The file holds no fast read.', LogLevel::Debug)->withCategory($category);
        }
        $audio = $this->runner->fetchAll(
            'SELECT format, format_commercial_if_any, channel_layout, service_kind
               FROM mediainfo_audio_tracks WHERE media_file_id = :media_file_id ORDER BY stream_kind_order, stream_order, id',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'fastReadTracks.audio',
            $category,
        );
        if ($audio->isFailure()) {
            return $audio;
        }
        $video = $this->runner->fetchAll(
            'SELECT format, hdr_format, frame_count, delay
               FROM mediainfo_video_tracks WHERE media_file_id = :media_file_id ORDER BY stream_kind_order, stream_order, id',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'fastReadTracks.video',
            $category,
        );
        if ($video->isFailure()) {
            return $video;
        }
        $tracks = ['audio' => [], 'video' => []];
        foreach (['audio' => $audio->getValue(), 'video' => $video->getValue()] as $kind => $rows) {
            foreach ($rows as $track) {
                $columns = [];
                foreach ($track as $column => $value) {
                    $columns[(string) $column] = trim(RowCast::string($value));
                }
                $tracks[$kind][] = $columns;
            }
        }

        return Result::successWithArray([
            'audio'      => $tracks['audio'],
            'video'      => $tracks['video'],
            'unreadable' => str_contains(RowCast::string($row['misc_json'] ?? null), '"' . MediaInfoGeneral::DETAILED_UNREADABLE_MISC_KEY . '"'),
        ], 'Fast-read tracks listed.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Marks the stored row of a file whose detailed read failed for the file's own reason, and
     * keeps everything the fast read found. See {@see MediaInfoGeneral::DETAILED_UNREADABLE_MISC_KEY}.
     *
     * Only the row the read began from is marked, so a row that a task wrote for a new file
     * while the read ran still waits for its own detailed read. See {@see replaceRecordOver()}.
     *
     * @return Result<int> The rows marked, which is none when the row is no longer the one `$readFrom` describes.
     */
    public function markDetailedUnreadable(MediaInfoGeneral $readFrom): Result
    {
        return $this->runner->execute(
            "UPDATE mediainfo_general_tracks
                SET misc_json = json_set(CASE WHEN json_valid(misc_json) THEN misc_json ELSE '{}' END, :path, :value)
              WHERE media_file_id = :id AND parse_speed = '0'
                AND source_mtime = :mtime AND source_size = :size AND updated_at IS :updated",
            [
                ':path'    => ['$.' . MediaInfoGeneral::DETAILED_UNREADABLE_MISC_KEY, SQLITE3_TEXT],
                ':value'   => [MediaInfoGeneral::UNREADABLE_MISC_VALUE, SQLITE3_TEXT],
                ':id'      => [$readFrom->mediaFileId, SQLITE3_INTEGER],
                ':mtime'   => [$readFrom->sourceMtime, SQLITE3_INTEGER],
                ':size'    => [$readFrom->sourceSize, SQLITE3_INTEGER],
                ':updated' => $readFrom->updatedAt === null ? [null, SQLITE3_NULL] : [$readFrom->updatedAt, SQLITE3_TEXT],
            ],
            'markDetailedUnreadable',
            LogCategory::forClass(self::class),
        );
    }

    /** The LIKE pattern that finds {@see MediaInfoGeneral::DETAILED_UNREADABLE_MISC_KEY} in a stored `misc_json`. */
    private static function detailedUnreadablePattern(): string
    {
        return '%"' . MediaInfoGeneral::DETAILED_UNREADABLE_MISC_KEY . '"%';
    }

    /**
     * Every live media_file id under the given directory prefixes; an empty scope means
     * the whole live table.
     *
     * The id-only twin of {@see getLiveMediaFiles()}, and the reason the library-wide
     * populate paths do not hold their whole scope as rows. An id is about 16 bytes in a
     * packed list where a hydrated row costs about 600, so the caller sizes its work from
     * this list and hydrates one bounded chunk at a time. See
     * {@see \App\MediaInfo\Services\MediaInfoService::populateForMediaFileIds()}.
     *
     * @param string[] $directoryPrefixes Keys are ignored, as in {@see getLiveMediaFiles()}.
     * @return list<int>
     */
    public function getLiveMediaFileIdsInScope(array $directoryPrefixes): array
    {
        $scopeChunks = PathScopeCondition::chunks($directoryPrefixes, []);

        /** @var list<list<int>> $idLists */
        $idLists = [];
        foreach ($scopeChunks === [] ? [null] : $scopeChunks as $scope) {
            $whereClauses = ['deleted_at IS NULL'];
            $params = [];
            $indexHint = '';
            if ($scope !== null) {
                $whereClauses[] = '(' . $scope->sql . ')';
                $params = $scope->bindings;
                // Only with a scope present, because INDEXED BY is a hard constraint and an
                // unscoped query would lose its only usable index.
                $indexHint = PathScopeCondition::LIVE_SCOPE_INDEX_HINT;
            }

            // `/* bulk-read-allow */`: unscoped, this is every live id, 138,000 of them.
            // Bounded by width rather than by row count. The projection is one integer
            // column, about 16 bytes packed against about 600 for a row, so the whole
            // library costs about 2 MB. The caller needs all of them, because this is the
            // gap-fill candidate set. See the de-duplication note below on the packing.
            /* sql-identifier: the index hint is a class constant and the WHERE is a literal predicate list with bound values */
            $result = $this->runner->fetchColumnList(
                'SELECT /* bulk-read-allow */ id FROM media_files' . $indexHint
                . ' WHERE ' . implode(' AND ', $whereClauses),
                $params,
                'getLiveMediaFileIdsInScope',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                $this->logger->error('getLiveMediaFileIdsInScope failed: ' . $result->getMessage(), LogCategory::forClass(self::class));
                return [];
            }

            $idLists[] = array_map('intval', $result->getValue());
        }

        // One statement cannot return the same row twice, so the common case, an empty scope
        // or one small enough for a single chunk, skips de-duplication. That matters at
        // library scale: an int-keyed set costs about 80 bytes per entry against about 16
        // for the packed list, which is about 11 MB against about 2 MB at 137k files.
        if (count($idLists) === 1) {
            $ids = $idLists[0];
        } else {
            // Chunks are OR branches of one predicate, so nested scopes can match a row more
            // than once.
            $seenIds = [];
            foreach ($idLists as $idList) {
                foreach ($idList as $id) {
                    $seenIds[$id] = true;
                }
            }
            $ids = array_keys($seenIds);
        }
        unset($idLists);

        $this->logger->verbose('Live media_file ids in scope: ' . count($ids), LogCategory::forClass(self::class));
        return $ids;
    }

    /**
     * @param string[] $directoryPrefixes One or more directory prefixes scoping the query.
     *                                    An empty array means all live files.
     * @return array<int, array{id:int,file_path:string,file_size:int,file_mtime:int,original_language:string|null}>
     */
    public function getLiveMediaFiles(array $directoryPrefixes): array
    {
        $this->logger->debug('Loading live media_files for population scope: ' . ($directoryPrefixes === [] ? 'ALL' : implode(', ', $directoryPrefixes)), LogCategory::forClass(self::class));
        $scopeChunks = PathScopeCondition::chunks($directoryPrefixes, []);

        // Streamed rather than fetchAll(), because a whole-library population run covers the
        // live table and holding the raw rows while the normalized list is built doubles
        // peak memory, about 158 MB against about 79 MB at 137k rows. Keyed by id rather than appended,
        // because chunks are OR branches of one predicate and a file under two nested scopes
        // would otherwise be populated twice.
        $rows = [];
        foreach ($scopeChunks === [] ? [null] : $scopeChunks as $scope) {
            $sql = 'SELECT mf.id, mf.file_path, mf.file_size, mf.file_mtime, mtd.original_language
                FROM media_files mf' . ($scope === null ? '' : PathScopeCondition::LIVE_SCOPE_INDEX_HINT) . '
                LEFT JOIN media_items mi ON mi.id = mf.media_item_id
                LEFT JOIN media_title_details mtd ON mtd.media_title_id = mi.media_title_id
                WHERE mf.deleted_at IS NULL';

            if ($scope !== null) {
                $sql .= ' AND (' . $scope->sql . ')';
            }

            /* sql-identifier: the index hint is a class constant and the scope is a PathScopeCondition fragment */
            $streamResult = $this->runner->fetchUntil(
                $sql,
                $scope === null ? [] : $scope->bindings,
                'getLiveMediaFiles',
                static function (array $row) use (&$rows): bool {
                    $id = RowCast::int($row['id']);
                    $rows[$id] = [
                        'id'         => $id,
                        'file_path'  => RowCast::string($row['file_path']),
                        'file_size'  => RowCast::int($row['file_size']),
                        'file_mtime' => RowCast::int($row['file_mtime']),
                        'original_language' => RowCast::nullableString($row['original_language'] ?? null),
                    ];

                    return true;
                },
                LogCategory::forClass(self::class),
            );

            if ($streamResult->isFailure()) {
                return [];
            }
        }

        $rows = array_values($rows);
        $this->logger->verbose('Loaded live media_files for population: ' . count($rows), LogCategory::forClass(self::class));

        return $rows;
    }

    /** @return Result<MediaInfoGeneral|null> */

    public function findGeneralByMediaFileId(int $mediaFileId): Result
    {
        $this->logger->debug('Loading mediainfo_general_tracks for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));

        $fetchResult = $this->runner->fetchOne(
            'SELECT * FROM mediainfo_general_tracks WHERE media_file_id = :media_file_id',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findGeneralByMediaFileId',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure('findGeneralByMediaFileId: ' . $fetchResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            $this->logger->debug('mediainfo_general_tracks cache miss for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return Result::success();
        }

        return $this->hydrateGeneral($row);
    }

    /**
     * The file's MediaInfo with every value Tabularr works out current: a file whose stamp is older than
     * {@see MediaInfoDerivation::VERSION} is worked out again here, in memory, about 0.1 ms a file, so a
     * task never judges a file by a value that waits for the background runner's
     * MediaInfoDerivationDuty.
     *
     * @return Result<MediaInfoRecord|null>
     */
    public function findRecordByMediaFileId(int $mediaFileId): Result
    {
        $stored = $this->findStoredRecordByMediaFileId($mediaFileId);
        $record = $stored->isSuccess() ? $stored->getValue() : null;
        if (!$record instanceof MediaInfoRecord || $record->general === null || $record->general->derivationVersion >= MediaInfoDerivation::VERSION) {
            return $stored;
        }

        return Result::successWithObject(MediaInfoDerivation::again($record));
    }

    /**
     * The file's MediaInfo as its rows hold it, whose values a derivation works out may come from an
     * older version of its rules, which only MediaInfoDerivationDuty reads.
     *
     * @return Result<MediaInfoRecord|null>
     */
    public function findStoredRecordByMediaFileId(int $mediaFileId): Result
    {
        $this->logger->debug('Hydrating full MediaInfo mediainfoRecord for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));

        $findResult = $this->findGeneralByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($findResult->isFailure()) {
            return Result::databaseFailure('findStoredRecordByMediaFileId: findGeneral failed: ' . $findResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $general = $findResult->getValue();

        if ($general === null) {
            // No general track means no mediainfoRecord rather than an error. The caller
            // checks for null and treats it as a cache miss.
            return Result::success();
        }

        assert($general instanceof MediaInfoGeneral);
        $builder = new MediaInfoRecordBuilder();
        $builder->setGeneral($general);
        $builder->setVideoTracks($this->findVideoTracksByMediaFileId($mediaFileId));
        $builder->setAudioTracks($this->findAudioTracksByMediaFileId($mediaFileId));
        $builder->setTextTracks($this->findTextTracksByMediaFileId($mediaFileId));
        $builder->setMusic($this->findMusicByMediaFileId($mediaFileId));
        $mediainfoRecord = $builder->build();

        $this->logger->verbose(sprintf(
            'Hydrated MediaInfo mediainfoRecord media_file_id=%d tracks: video=%d audio=%s text=%s',
            $mediaFileId,
            count($mediainfoRecord->videoTracks),
            CountFormatter::format(count($mediainfoRecord->audioTracks)),
            CountFormatter::format(count($mediainfoRecord->textTracks)),
        ), LogCategory::forClass(self::class));

        return Result::successWithObject($mediainfoRecord);
    }

    /**
     * @return Result<null>
     */
    public function replaceRecord(MediaInfoRecord $mediainfoRecord): Result
    {
        $written = $this->writeRecord($mediainfoRecord, null);

        return $written->isFailure() ? $written : Result::success();
    }

    /**
     * Stores every record of `$records` in one transaction, each in a savepoint of its own, so a
     * record the database refuses leaves its file as it was and the others are still stored.
     *
     * A scan's reads write through here about fifty files at a time, because one transaction a
     * file took the write lock once for each and waited for it beside the media server steps.
     * With `$waitForTheLock` false a lock another connection holds is not waited for: nothing is
     * stored, and the answer is a no-op, so the reads can go on and the caller try again.
     *
     * @param list<MediaInfoRecord> $records
     * @return Result<list<int>> The media file IDs whose records were not stored, each failure
     *         logged. A failure means the transaction itself failed and stored none of them.
     */
    public function replaceRecords(array $records, bool $waitForTheLock = true): Result
    {
        /** @var list<int> $unstored */
        $unstored = [];
        $operation = function () use ($records, &$unstored): Result {
            // A busy BEGIN or COMMIT runs this again, so it starts from nothing each time.
            $unstored = [];
            foreach ($records as $record) {
                $stored = $this->writeRecord($record, null)->log($this->resultHandler, __METHOD__);
                if ($stored->isFailure()) {
                    $unstored[] = $record->general->mediaFileId ?? 0;
                }
            }

            return Result::success();
        };
        $written = $waitForTheLock
            ? $this->transactions->runSavepoint($operation, 'replaceRecords')
            : $this->transactions->runSavepointUnlessBusy($operation, 'replaceRecords');
        if ($written->isFailureOrNoOp()) {
            return $written->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($unstored, '', LogLevel::Debug);
    }

    /**
     * Stores `$mediainfoRecord` only when the stored row is still the one `$readFrom` describes,
     * checked in the same transaction as the write.
     *
     * A read outside a scan, such as a detailed read, takes seconds, and a task can install a
     * new file and write the row of its own read in that time. The read describes bytes that
     * are no longer on disk then, so it is not stored, and the task's row stays. The row is
     * still the same when it holds the same source size, source modified time, parse speed,
     * and time of its last write.
     *
     * @return Result<bool> True when the record was stored, false when the row had changed.
     */
    public function replaceRecordOver(MediaInfoRecord $mediainfoRecord, MediaInfoGeneral $readFrom): Result
    {
        $written = $this->writeRecord($mediainfoRecord, $readFrom);

        return $written->isFailure() ? $written : Result::successWithBool($written->getValue() === true);
    }

    /**
     * Live files whose stored MediaInfo needs the name of the program that wrote their statistics
     * tags, as {@see VideoBitrate::needsStatisticsWriter()} says, the newest first and each between
     * `$above` and `$below`, which the general row's `waits_for_read` marks, so the background runner's
     * StatisticsWriterBackfillDuty reads a batch at a time from a partial index, each under the last
     * file of the batch before.
     *
     * @return Result<list<array{id: int, path: string}>>
     */
    public function filesNeedingStatisticsWriter(int $limit, int $below = PHP_INT_MAX, int $above = 0): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT f.id, f.file_path FROM mediainfo_general_tracks g JOIN media_files f ON f.id = g.media_file_id
              WHERE g.waits_for_read = 1 AND g.media_file_id < :below AND g.media_file_id > :above AND f.deleted_at IS NULL
              ORDER BY g.media_file_id DESC LIMIT :limit',
            [':below' => [$below, SQLITE3_INTEGER], ':above' => [$above, SQLITE3_INTEGER], ':limit' => [$limit, SQLITE3_INTEGER]],
            'filesNeedingStatisticsWriter',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => ['id' => RowCast::int($row['id'] ?? null), 'path' => RowCast::string($row['file_path'] ?? null)], $rows->getValue()));
    }

    /**
     * Stores `$writer` as the program that wrote the statistics tags of the file `$record` describes,
     * with the bitrate {@see VideoBitrate} then gives each of its video tracks and the record's new
     * hash, but only while the stored MediaInfo is still the one `$record` was read from, checked in
     * the transaction of the write, because a scan or a task may have written it again meanwhile.
     *
     * @return Result<bool> True when it was stored, false when the stored MediaInfo had changed.
     */
    public function storeStatisticsWriter(MediaInfoRecord $record, string $writer): Result
    {
        $general = $record->general;
        if ($general === null) {
            return Result::runtimeFailure('Cannot store the writer of statistics tags without a general track.');
        }
        $read = $record->withStatisticsWriter($writer);
        $completed = new MediaInfoRecord(
            general    : $read->general,
            videoTracks: array_map(static function (MediaInfoVideo $video) use ($read): MediaInfoVideo {
                $figure = VideoBitrate::of($video, $read);

                return $video->withDerived(['bitRateFigure' => $figure->stored(), 'bitRateFigureSource' => $figure->source?->value]);
            }, $read->videoTracks),
            audioTracks: $read->audioTracks,
            textTracks : $read->textTracks,
            music      : $read->music,
        );

        return $this->transactions->runSavepoint(function () use ($general, $completed, $writer): Result {
            $still = $this->stillHolds($general, sameValues: true);
            if ($still->isFailure() || $still->getValue() !== true) {
                return $still;
            }
            foreach ($completed->videoTracks as $video) {
                $updated = $this->runner->execute(
                    'UPDATE mediainfo_video_tracks SET statistics_writer = :writer, bit_rate_figure = :figure, bit_rate_figure_source = :source WHERE id = :id',
                    [
                        ':writer' => [$writer, SQLITE3_TEXT],
                        ':figure' => [$video->bitRateFigure, $video->bitRateFigure === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                        ':source' => [$video->bitRateFigureSource, $video->bitRateFigureSource === null ? SQLITE3_NULL : SQLITE3_TEXT],
                        ':id'     => [$video->id ?? 0, SQLITE3_INTEGER],
                    ],
                    'storeStatisticsWriter',
                    LogCategory::forClass(self::class),
                );
                if ($updated->isFailure()) {
                    return $updated;
                }
            }
            $hashed = $this->runner->execute(
                'UPDATE mediainfo_general_tracks SET mediainfo_hash = :hash, waits_for_read = 0 WHERE media_file_id = :media_file_id',
                [':hash' => [$completed->computeHash(), SQLITE3_BLOB], ':media_file_id' => [$general->mediaFileId, SQLITE3_INTEGER]],
                'storeStatisticsWriterHash',
                LogCategory::forClass(self::class),
            );

            return $hashed->isFailure() ? $hashed : Result::successWithBool(true);
        }, 'storeStatisticsWriter')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The files whose general row stamps a version of {@see MediaInfoDerivation} older than the present
     * one, the newest first and each between `$above` and `$below`. The index on the stamp says whether any file
     * waits, so a look that finds none reads no file's row.
     *
     * @return Result<list<int>>
     */
    public function filesWaitingForDerivation(int $limit, int $below = PHP_INT_MAX, int $above = 0): Result
    {
        // Whether any file waits is asked first, from the index of the stamp, so a look that finds
        // none reads no other row.
        $any = $this->runner->exists(
            'SELECT 1 FROM mediainfo_general_tracks WHERE derivation_version < :version',
            [':version' => [MediaInfoDerivation::VERSION, SQLITE3_INTEGER]],
            'anyFileWaitingForDerivation',
            LogCategory::forClass(self::class),
        );
        if ($any->isFailure() || $any->getValue() !== true) {
            return $any->isFailure() ? $any : Result::successWithArray([]);
        }
        $rows = $this->runner->fetchAll(
            // The files are read newest first in the order of their ids, because right after an update
            // every file waits, and SQLite would otherwise read them through the stamp's index and sort
            // every one below the last batch for each batch.
            'SELECT media_file_id FROM mediainfo_general_tracks INDEXED BY idx_mediainfo_general_tracks_media_file_id
              WHERE derivation_version < :version AND media_file_id < :below AND media_file_id > :above
              ORDER BY media_file_id DESC LIMIT :limit',
            [
                ':version' => [MediaInfoDerivation::VERSION, SQLITE3_INTEGER],
                ':below'   => [$below, SQLITE3_INTEGER],
                ':above'   => [$above, SQLITE3_INTEGER],
                ':limit'   => [$limit, SQLITE3_INTEGER],
            ],
            'filesWaitingForDerivation',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): int => RowCast::int($row['media_file_id'] ?? null), $rows->getValue()));
    }

    /**
     * Stores the values each `derived` record holds in place of those its `stored` record held, in one
     * transaction, with the present version's stamp and MediaInfo's own value of each field a rule
     * changed, for every file whose stored MediaInfo is still the one `stored` was read from, checked
     * in the transaction, because a scan or a task may have read the file again meanwhile.
     *
     * Only the values a derivation works out are written, with the fields a version moves out of
     * `misc_json` into their own columns, and a track whose values did not change is
     * not written at all, so nothing else of the row and no time of its last write changes, and no
     * MediaInfo History snapshot is taken, because nothing was read again. A track's language code that
     * changes takes the New Subtitles row of that track with it, which shows the track's language.
     *
     * @param list<array{stored: MediaInfoRecord, derived: MediaInfoRecord}> $files
     * @return Result<array{stored: int, changed: int, music: list<int>}> How many files were stored,
     *         how many of them had a value that changed, and the files whose music tags changed, which
     *         the caller places on their albums again as a read does.
     */
    public function storeDerived(array $files): Result
    {
        $counts = ['stored' => 0, 'changed' => 0, 'music' => []];

        $written = $this->transactions->runSavepoint(function () use ($files, &$counts): Result {
            // A busy BEGIN or COMMIT runs this again, so it counts from nothing each time.
            $counts = ['stored' => 0, 'changed' => 0, 'music' => []];
            foreach ($files as $file) {
                $general = $file['stored']->general;
                $derived = $file['derived']->general;
                if ($general === null || $derived === null) {
                    continue;
                }
                $still = $this->stillHolds($general, sameValues: true);
                if ($still->isFailure()) {
                    return $still;
                }
                if ($still->getValue() !== true) {
                    continue;
                }
                $changed = $this->writeDerived($file['stored'], $file['derived']);
                if ($changed->isFailure()) {
                    return $changed;
                }
                $counts['stored']++;
                $counts['changed'] += $changed->getValue()['changed'] ? 1 : 0;
                if ($changed->getValue()['music']) {
                    $counts['music'][] = $general->mediaFileId;
                }
            }

            return Result::success();
        }, 'storeDerived');
        if ($written->isFailure()) {
            return $written->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($counts);
    }

    /**
     * Writes the derived values of one file. See {@see storeDerived()}.
     *
     * @return Result<array{changed: bool, music: bool}> Whether a value other than the stamp changed,
     *         and whether one of the music tags did.
     */
    private function writeDerived(MediaInfoRecord $stored, MediaInfoRecord $derived): Result
    {
        $general = $derived->general;
        assert($general !== null);
        $changed = false;
        $before = $stored->general;
        foreach (['duration', 'overallBitRate', 'frameCount'] as $property) {
            $changed = $changed || get_object_vars($before ?? $general)[$property] !== get_object_vars($general)[$property];
        }
        $wrote = $this->runner->execute(
            'UPDATE mediainfo_general_tracks SET duration = :duration, overall_bit_rate = :overall_bit_rate, frame_count = :frame_count,
                    derivation_version = :version, waits_for_read = :waits,
                    given_json = :given, mediainfo_hash = :hash
              WHERE media_file_id = :media_file_id',
            [
                ':duration'         => self::bound($general->duration, SQLITE3_FLOAT),
                ':overall_bit_rate' => self::bound($general->overallBitRate, SQLITE3_INTEGER),
                ':frame_count'      => self::bound($general->frameCount, SQLITE3_INTEGER),
                ':version'          => [$general->derivationVersion, SQLITE3_INTEGER],
                ':waits'            => [$general->waitsForRead ? 1 : 0, SQLITE3_INTEGER],
                ':given'            => self::bound(self::generalGivenJson($general), SQLITE3_TEXT),
                ':hash'             => [$derived->computeHash(), SQLITE3_BLOB],
                ':media_file_id'    => [$general->mediaFileId, SQLITE3_INTEGER],
            ],
            'storeDerivedGeneral',
            LogCategory::forClass(self::class),
        );
        if ($wrote->isFailure()) {
            return $wrote;
        }
        foreach ($derived->videoTracks as $key => $video) {
            if (self::sameDerived($stored->videoTracks[$key] ?? null, $video, ['delay', 'delaySource', 'duration', 'frameCount', 'languageNormalized', 'bitRateFigure', 'bitRateFigureSource', 'given', ...self::PROMOTED_VIDEO, 'misc'])) {
                continue;
            }
            $changed = true;
            $misc = self::storedMaps($video->extra, $video->misc);
            if ($misc === null) {
                return Result::invalidJsonFailure('The miscellaneous MediaInfo fields of a video track could not be encoded.')->withCategory(LogCategory::forClass(self::class));
            }
            $wrote = $this->runner->execute(
                'UPDATE mediainfo_video_tracks SET delay = :delay, delay_source = :delay_source, duration = :duration, frame_count = :frame_count,
                        language_normalized = :language, bit_rate_figure = :figure, bit_rate_figure_source = :source, given_json = :given,
                        bit_rate_mode = :bit_rate_mode, bit_rate_maximum = :bit_rate_maximum, bit_rate_nominal = :bit_rate_nominal,
                        buffer_size = :buffer_size, frame_rate_mode_original = :frame_rate_mode_original, frame_rate_original = :frame_rate_original,
                        stored_width = :stored_width, stored_height = :stored_height, format_settings_gop = :format_settings_gop, misc_json = :misc
                  WHERE id = :id',
                [
                    ':bit_rate_mode'            => self::bound($video->bitRateMode, SQLITE3_TEXT),
                    ':bit_rate_maximum'         => self::bound($video->bitRateMaximum, SQLITE3_INTEGER),
                    ':bit_rate_nominal'         => self::bound($video->bitRateNominal, SQLITE3_INTEGER),
                    ':buffer_size'              => self::bound($video->bufferSize, SQLITE3_INTEGER),
                    ':frame_rate_mode_original' => self::bound($video->frameRateModeOriginal, SQLITE3_TEXT),
                    ':frame_rate_original'      => self::bound($video->frameRateOriginal, SQLITE3_FLOAT),
                    ':stored_width'             => self::bound($video->storedWidth, SQLITE3_INTEGER),
                    ':stored_height'            => self::bound($video->storedHeight, SQLITE3_INTEGER),
                    ':format_settings_gop'      => self::bound($video->formatSettingsGop, SQLITE3_TEXT),
                    ':misc'                     => self::bound($misc['misc'], SQLITE3_TEXT),
                    ':delay'        => self::bound($video->delay, SQLITE3_FLOAT),
                    ':delay_source' => self::bound($video->delaySource, SQLITE3_TEXT),
                    ':duration'     => self::bound($video->duration, SQLITE3_FLOAT),
                    ':frame_count'  => self::bound($video->frameCount, SQLITE3_INTEGER),
                    ':language'     => self::bound($video->languageNormalized, SQLITE3_TEXT),
                    ':figure'       => self::bound($video->bitRateFigure, SQLITE3_INTEGER),
                    ':source'       => self::bound($video->bitRateFigureSource, SQLITE3_TEXT),
                    ':given'        => self::bound(self::trackGivenJson($video->given), SQLITE3_TEXT),
                    ':id'           => [$video->id ?? 0, SQLITE3_INTEGER],
                ],
                'storeDerivedVideo',
                LogCategory::forClass(self::class),
            );
            if ($wrote->isFailure()) {
                return $wrote;
            }
        }
        foreach ($derived->audioTracks as $key => $audio) {
            if (self::sameDerived($stored->audioTracks[$key] ?? null, $audio, ['delay', 'delaySource', 'duration', 'languageNormalized', 'hasReplayGain', 'given', 'bitRateMode', 'bitRateMinimum', 'encodedLibrarySettings', 'misc'])) {
                continue;
            }
            $changed = true;
            $misc = self::storedMaps($audio->extra, $audio->misc);
            $settings = SharedStrings::intern($this->runner, SharedStrings::KIND_ENCODER_SETTINGS, $audio->encodedLibrarySettings);
            if ($misc === null || $settings->isFailure()) {
                return $settings->isFailure() ? $settings : Result::invalidJsonFailure('The miscellaneous MediaInfo fields of an audio track could not be encoded.')->withCategory(LogCategory::forClass(self::class));
            }
            $wrote = $this->runner->execute(
                'UPDATE mediainfo_audio_tracks SET delay = :delay, delay_source = :delay_source, duration = :duration,
                        language_normalized = :language, has_replay_gain = :replay_gain, given_json = :given,
                        bit_rate_mode = :bit_rate_mode, bit_rate_minimum = :bit_rate_minimum, encoded_library_settings_id = :settings, misc_json = :misc
                  WHERE id = :id',
                [
                    ':bit_rate_mode'    => self::bound($audio->bitRateMode, SQLITE3_TEXT),
                    ':bit_rate_minimum' => self::bound($audio->bitRateMinimum, SQLITE3_INTEGER),
                    ':settings'         => self::bound($settings->getValue(), SQLITE3_INTEGER),
                    ':misc'             => self::bound($misc['misc'], SQLITE3_TEXT),
                    ':delay'        => self::bound($audio->delay, SQLITE3_FLOAT),
                    ':delay_source' => self::bound($audio->delaySource, SQLITE3_TEXT),
                    ':duration'     => self::bound($audio->duration, SQLITE3_FLOAT),
                    ':language'     => self::bound($audio->languageNormalized, SQLITE3_TEXT),
                    ':replay_gain'  => self::bound($audio->hasReplayGain === null ? null : ($audio->hasReplayGain ? 1 : 0), SQLITE3_INTEGER),
                    ':given'        => self::bound(self::trackGivenJson($audio->given), SQLITE3_TEXT),
                    ':id'           => [$audio->id ?? 0, SQLITE3_INTEGER],
                ],
                'storeDerivedAudio',
                LogCategory::forClass(self::class),
            );
            if ($wrote->isFailure()) {
                return $wrote;
            }
        }
        foreach ($derived->textTracks as $key => $text) {
            $was = $stored->textTracks[$key] ?? null;
            if (self::sameDerived($was, $text, ['duration', 'languageNormalized', 'given'])) {
                continue;
            }
            $changed = true;
            $wrote = $this->runner->execute(
                'UPDATE mediainfo_text_tracks SET duration = :duration, language_normalized = :language, given_json = :given WHERE id = :id',
                [
                    ':duration' => self::bound($text->duration, SQLITE3_FLOAT),
                    ':language' => self::bound($text->languageNormalized, SQLITE3_TEXT),
                    ':given'    => self::bound(self::trackGivenJson($text->given), SQLITE3_TEXT),
                    ':id'       => [$text->id ?? 0, SQLITE3_INTEGER],
                ],
                'storeDerivedText',
                LogCategory::forClass(self::class),
            );
            if ($wrote->isFailure()) {
                return $wrote;
            }
            if ($was !== null && $was->languageNormalized !== $text->languageNormalized && $text->streamOrder !== null) {
                // A New Subtitles row of an embedded track shows the track's language uppercased, as
                // its listing took it, so the row follows the code that took the old one's place.
                $wrote = $this->runner->execute(
                    "UPDATE media_new_subtitles SET language = nullif(upper(trim(ifnull(:language, ''))), '')
                      WHERE media_file_id = :media_file_id AND track_number = :track AND language IS nullif(upper(trim(ifnull(:was, ''))), '')",
                    [
                        ':language'      => self::bound($text->languageNormalized, SQLITE3_TEXT),
                        ':was'           => self::bound($was->languageNormalized, SQLITE3_TEXT),
                        ':media_file_id' => [$general->mediaFileId, SQLITE3_INTEGER],
                        ':track'         => [$text->streamOrder, SQLITE3_INTEGER],
                    ],
                    'storeDerivedNewSubtitleLanguage',
                    LogCategory::forClass(self::class),
                );
                if ($wrote->isFailure()) {
                    return $wrote;
                }
            }
        }
        if ($changed) {
            $wrote = $this->writeTrackFigures($general->mediaFileId);
            if ($wrote->isFailure()) {
                return $wrote;
            }
        }
        $music = $derived->music !== null && !self::sameDerived($stored->music, $derived->music, self::MUSIC_VALUES);
        $changed = $changed || $music;
        if ($derived->music !== null && ($music || !self::sameDerived($stored->music, $derived->music, ['given']))) {
            $wrote = $this->upsertMusic($derived->music);
            if ($wrote->isFailure()) {
                return $wrote;
            }
        }

        return Result::successWithArray(['changed' => $changed, 'music' => $music]);
    }

    /** The properties of a music row that hold the values the rules work out, every one but its keys, times, and MediaInfo's own tags. */
    private const array MUSIC_VALUES = ['album', 'albumPerformer', 'albumPerformerSort', 'trackTitle', 'trackPosition', 'trackPositionTotal', 'partPosition', 'partPositionTotal',
        'performer', 'performerSort', 'composer', 'composerSort', 'conductor', 'lyricist', 'arranger', 'producer', 'mixer', 'remixer', 'label', 'genre', 'recordedDate',
        'originalReleasedDate', 'originalYear', 'work', 'isrc', 'barcode', 'catalogNumber', 'media', 'script', 'releaseStatus', 'releaseCountry', 'releaseType', 'cover',
        'coverType', 'coverMime', 'musicbrainzArtistId', 'musicbrainzAlbumArtistId', 'musicbrainzReleaseId', 'musicbrainzReleaseGroupId', 'musicbrainzRecordingId',
        'musicbrainzTrackId', 'musicbrainzWorkId', 'musicbrainzDiscId', 'musicbrainzOriginalArtistId', 'musicbrainzOriginalAlbumId', 'discSubtitle', 'acoustidId'];

    /** The properties of the video columns step 192 added, which a derivation may move out of `misc_json`. */
    private const array PROMOTED_VIDEO = ['bitRateMode', 'bitRateMaximum', 'bitRateNominal', 'bufferSize', 'frameRateModeOriginal', 'frameRateOriginal', 'storedWidth', 'storedHeight', 'formatSettingsGop'];

    /**
     * Whether `$stored` holds the same value of each of `$properties` as `$derived`, so the track
     * needs no write.
     *
     * @param list<string> $properties
     */
    private static function sameDerived(?object $stored, object $derived, array $properties): bool
    {
        if ($stored === null) {
            return false;
        }
        $before = get_object_vars($stored);
        $after = get_object_vars($derived);

        return array_all($properties, static fn(string $property): bool => ($before[$property] ?? null) === ($after[$property] ?? null));
    }

    /**
     * A value with the type it binds as, or as NULL when it is null.
     *
     * @return array{mixed, int}
     */
    private static function bound(mixed $value, int $type): array
    {
        return [$value, $value === null ? SQLITE3_NULL : $type];
    }

    /**
     * Writes the record's rows in one transaction, after checking the stored row against
     * `$readFrom` when one is given. See {@see replaceRecordOver()}.
     *
     * @return Result<mixed>
     */
    private function writeRecord(MediaInfoRecord $mediainfoRecord, ?MediaInfoGeneral $readFrom): Result
    {
        if ($mediainfoRecord->general === null) {
            return Result::runtimeFailure('Cannot store MediaInfo record without a general track.');
        }
        // A record no parser built, as the verdict on a file no reader could read, is worked out here,
        // so every stored row holds the values of the present rules and stamps their version.
        if ($mediainfoRecord->general->derivationVersion < MediaInfoDerivation::VERSION) {
            $mediainfoRecord = MediaInfoDerivation::derive($mediainfoRecord);
        }
        $general = $mediainfoRecord->general;
        if ($general === null) {
            return Result::runtimeFailure('Cannot store MediaInfo record without a general track.');
        }
        $mediaFileId = $general->mediaFileId;

        $hasGeneralResult = $this->hasGeneralByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($hasGeneralResult->isFailure()) {
            return Result::databaseFailure('replaceRecord: hasGeneral check failed: ' . $hasGeneralResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $isExistingRecord = $hasGeneralResult->getValue();

        $operationLabel = $isExistingRecord ? 'replace existing' : 'insert new';
        $this->logger->verbose(sprintf(
            '%s MediaInfo record for media_file_id=%d tracks: video=%d audio=%s text=%s',
            LogText::name(ucfirst($operationLabel)),
            $mediaFileId,
            count($mediainfoRecord->videoTracks),
            CountFormatter::format(count($mediainfoRecord->audioTracks)),
            CountFormatter::format(count($mediainfoRecord->textTracks)),
        ), LogCategory::forClass(self::class));

        $result = $this->transactions->runSavepoint(function () use ($mediaFileId, $general, $mediainfoRecord, $readFrom): Result {
            if ($readFrom !== null) {
                $still = $this->stillHolds($readFrom);
                if ($still->isFailure() || $still->getValue() !== true) {
                    return $still;
                }
            }
            // Only the track tables are deleted. General is upserted to preserve
            // created_at.
            foreach (['mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks'] as $table) {
                $deleted = $this->runner->execute(
                    'DELETE FROM ' . $table . ' WHERE media_file_id = :id',
                    [':id' => [$mediaFileId, SQLITE3_INTEGER]],
                    'deleteTracksForReplace(' . $table . ')',
                    LogCategory::forClass(self::class),
                );
                $this->resultHandler->log($deleted, __METHOD__);
                if ($deleted->isFailure()) {
                    return $deleted;
                }
            }
            $written = $this->upsertGeneral($general, $mediainfoRecord->computeHash());
            $this->resultHandler->log($written, __METHOD__);
            if ($written->isFailure()) {
                return $written;
            }
            foreach ($mediainfoRecord->videoTracks as $video) {
                $written = $this->insertVideo($video);
                $this->resultHandler->log($written, __METHOD__);
                if ($written->isFailure()) {
                    return $written;
                }
            }
            foreach ($mediainfoRecord->audioTracks as $audio) {
                $written = $this->insertAudio($audio);
                $this->resultHandler->log($written, __METHOD__);
                if ($written->isFailure()) {
                    return $written;
                }
            }
            foreach ($mediainfoRecord->textTracks as $text) {
                $written = $this->insertText($text);
                $this->resultHandler->log($written, __METHOD__);
                if ($written->isFailure()) {
                    return $written;
                }
            }
            $figures = $this->writeTrackFigures($mediaFileId);
            if ($figures->isFailure()) {
                return $figures;
            }
            // The music satellite exists only for tagged files. It is upserted when
            // present, preserving created_at, and a stale row is deleted when a file has
            // lost its tags.
            $music = $mediainfoRecord->music !== null
                ? $this->upsertMusic($mediainfoRecord->music)
                : $this->runner->execute(
                    'DELETE FROM mediainfo_music_tags WHERE media_file_id = :id',
                    [':id' => [$mediaFileId, SQLITE3_INTEGER]],
                    'deleteMusicForReplace',
                    LogCategory::forClass(self::class),
                );
            $this->resultHandler->log($music, __METHOD__);
            if ($music->isFailure()) {
                return $music;
            }
            return $readFrom === null ? Result::success() : Result::successWithBool(true);
        }, 'replaceRecord');
        if ($result->isFailure()) {
            $this->logger->debug('MediaInfo transaction rolled back for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return $result->withCategory(LogCategory::forClass(self::class));
        }
        return $result;
    }

    /**
     * Whether ANY `mediainfo_*` track or music row exists for this file.
     *
     * The other half of whether a cached row is usable, asked of the tables rather than of
     * the General row's own counters. It is the completion the four `NOT EXISTS`
     * sub-queries perform inside {@see UNUSABLE_MEDIAINFO_ROW}, for the caller that holds
     * only a hydrated {@see MediaInfoGeneral}, which is the freshness check in
     * {@see \App\MediaInfo\Services\MediaInfoService}.
     *
     * Callers short-circuit as the SQL does: ask {@see MediaInfoGeneral::describesNoContent()}
     * first and come here only when it says yes. Every one of these tables is indexed on
     * `media_file_id`, but four `EXISTS` probes per file across a library-sized populate is
     * 2.7 million lookups. Gated behind the counter test they run for the rows that already
     * look empty.
     */
    public function hasAnyTrackOrMusicRow(int $mediaFileId): bool
    {
        foreach (['mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks', 'mediainfo_music_tags'] as $table) {
            $existsResult = $this->runner->exists(
                'SELECT 1 FROM ' . $table . ' WHERE media_file_id = :media_file_id',
                [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
                'hasAnyTrackOrMusicRow(' . $table . ')',
                LogCategory::forClass(self::class),
            );
            $existsResult->log($this->resultHandler, __METHOD__);
            // A failed probe must not read as no rows, which would call a healthy file
            // unusable and re-probe it on every scan. Content is assumed and the file is
            // left alone.
            if ($existsResult->isFailure() || $existsResult->getValue() === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the stored General row is still the one `$readFrom` describes. See
     * {@see replaceRecordOver()}.
     *
     * With `$sameValues`, the row must also hold the hash of the values `$readFrom` was read with,
     * for a write of values worked out from that read rather than read from the file, because a read
     * in the same second keeps the time of the last write, and a derivation or a statistics writer
     * stored meanwhile changes the values and the hash but not that time. A new read of the file
     * leaves it out, because what it stores comes from the file and not from the row.
     *
     * @return Result<bool>
     */
    private function stillHolds(MediaInfoGeneral $readFrom, bool $sameValues = false): Result
    {
        $fetched = $this->runner->fetchOne(
            'SELECT source_mtime, source_size, parse_speed, updated_at, mediainfo_hash FROM mediainfo_general_tracks WHERE media_file_id = :media_file_id',
            [':media_file_id' => [$readFrom->mediaFileId, SQLITE3_INTEGER]],
            'stillHolds',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $row = $fetched->getValue();
        $same = is_array($row)
            && RowCast::int($row['source_mtime'] ?? null) === $readFrom->sourceMtime
            && RowCast::int($row['source_size'] ?? null) === $readFrom->sourceSize
            && RowCast::nullableString($row['parse_speed'] ?? null) === $readFrom->parseSpeed?->value
            && RowCast::nullableString($row['updated_at'] ?? null) === $readFrom->updatedAt
            && (!$sameValues || RowCast::nullableString($row['mediainfo_hash'] ?? null) === $readFrom->mediainfoHash);

        return Result::successWithBool($same);
    }

    /** @return Result<bool> */
    private function hasGeneralByMediaFileId(int $mediaFileId): Result
    {
        return $this->runner->exists(
            'SELECT 1 FROM mediainfo_general_tracks WHERE media_file_id = :media_file_id',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'hasGeneralByMediaFileId',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Hard-deletes all mediainfo_* rows for a given media_file_id.
     *
     * @return Result<int>  Total rows affected across all mediainfo tables.
     */
    public function deleteByMediaFileId(int $mediaFileId): Result
    {
        return $this->transactions->runSavepoint(function () use ($mediaFileId): Result {
            $this->logger->debug('Deleting all MediaInfo rows for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));

            $totalDeleted = 0;
            foreach (['mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks', 'mediainfo_general_tracks', 'mediainfo_music_tags', MediaInfoTrackFigures::TABLE] as $table) {
                $stmt = $this->db->prepare('DELETE FROM ' . $table . ' WHERE media_file_id = :id');
                if ($stmt === false) {
                    return Result::databaseFailure(sprintf(
                        'deleteByMediaFileId(%s) prepare failed (%d): %s',
                        $table,
                        $this->db->lastErrorCode(),
                        $this->db->lastErrorMsg(),
                    ))->withCategory(LogCategory::forClass(self::class));
                }
                $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
                $write = $this->runner->executePreparedWrite($stmt, 'deleteByMediaFileId(' . $table . ')', LogCategory::forClass(self::class));
                if ($write->isFailure()) {
                    return $write;
                }
                $totalDeleted += $this->db->changes();
            }

            if ($totalDeleted > 0) {
                $this->logger->debug('Deleted ' . $totalDeleted . ' MediaInfo rows for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            }

            return Result::successWithInt($totalDeleted);
        }, 'deleteByMediaFileId');
    }

    /**
     * Batch hard-deletes mediainfo_* rows for multiple media_file_ids.
     *
     * Chunked at 500 ids per statement to stay within SQLite limits.
     *
     * @param int[] $mediaFileIds
     * @return Result<int>  Total rows affected across all mediainfo tables.
     */
    public function deleteByMediaFileIds(array $mediaFileIds): Result
    {
        return $this->transactions->runSavepoint(function () use ($mediaFileIds): Result {
            if ($mediaFileIds === []) {
                return Result::successWithInt(0);
            }

            $totalDeleted = 0;
            foreach (['mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks', 'mediainfo_general_tracks', 'mediainfo_music_tags', MediaInfoTrackFigures::TABLE] as $table) {
                foreach (array_chunk($mediaFileIds, 500) as $chunk) {
                    $run = SqlFragment::positional(count($chunk));
                    $stmt = $this->db->prepare('DELETE FROM ' . $table . ' WHERE media_file_id IN (' . $run->sql . ')');
                    if ($stmt === false) {
                        return Result::databaseFailure(sprintf(
                            'deleteByMediaFileIds(%s) batch prepare failed (%d): %s',
                            $table,
                            $this->db->lastErrorCode(),
                            $this->db->lastErrorMsg(),
                        ))->withCategory(LogCategory::forClass(self::class));
                    }
                    foreach (array_values($chunk) as $i => $id) {
                        $stmt->bindValue($i + 1, $id, SQLITE3_INTEGER);
                    }
                    $write = $this->runner->executePreparedWrite($stmt, 'deleteByMediaFileIds(' . $table . ')', LogCategory::forClass(self::class));
                    if ($write->isFailure()) {
                        return $write;
                    }
                    $totalDeleted += $this->db->changes();
                }
            }

            if ($totalDeleted > 0) {
                $this->logger->debug('Batch-deleted ' . $totalDeleted . ' MediaInfo rows for ' . count($mediaFileIds) . ' media_file_ids.', LogCategory::forClass(self::class));
            }

            return Result::successWithInt($totalDeleted);
        }, 'deleteByMediaFileIds');
    }

    /**
     * Gives the stored MediaInfo of a file that moved to the file's new row, and answers with how
     * many rows describe the file there. Zero says that none does, so the file has to be read.
     *
     * Two reads do not follow, and {@see readFollowsTheFile()} names them. A library scan or the
     * folder watcher may have read the file through its new row already, because the write of the
     * move and this one are two transactions. The better of the two reads then stays, and the
     * other goes, so the file never ends with two reads or with a write the database refuses.
     *
     * @return Result<int>
     */
    public function relinkMediaFileId(int $oldMediaFileId, int $newMediaFileId): Result
    {
        return $this->transactions->runSavepoint(function () use ($oldMediaFileId, $newMediaFileId): Result {
            if ($oldMediaFileId === $newMediaFileId) {
                return Result::successWithInt(0);
            }

            $stored = $this->findGeneralByMediaFileId($oldMediaFileId);
            if ($stored->isFailure()) {
                return $stored;
            }
            $read = $stored->getValue();
            $follows = $read instanceof MediaInfoGeneral ? $this->readFollowsTheFile($read, $newMediaFileId) : Result::successWithBool(false, '', LogLevel::Debug);
            if ($follows->isFailure()) {
                return $follows;
            }
            if (!$read instanceof MediaInfoGeneral || !$follows->getValue()) {
                return Result::successWithInt(0);
            }

            $there = $this->findGeneralByMediaFileId($newMediaFileId);
            if ($there->isFailure()) {
                return $there;
            }
            $newer = $there->getValue();
            if ($newer instanceof MediaInfoGeneral) {
                if (self::isBetterRead($newer, $read)) {
                    return Result::successWithInt(1);
                }
                $cleared = $this->deleteByMediaFileId($newMediaFileId);
                if ($cleared->isFailure()) {
                    return $cleared;
                }
            }

            $this->logger->debug(sprintf(
                'Relinking MediaInfo rows old_media_file_id=%d -> new_media_file_id=%d',
                $oldMediaFileId,
                $newMediaFileId,
            ), LogCategory::forClass(self::class));

            $total = 0;
            foreach (['mediainfo_general_tracks', 'mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks', 'mediainfo_music_tags', MediaInfoTrackFigures::TABLE] as $table) {
                $stmt = $this->db->prepare('UPDATE ' . $table . ' SET media_file_id = :new_id WHERE media_file_id = :old_id');
                if ($stmt === false) {
                    $this->logger->error('relinkMediaFileId prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                    return Result::databaseFailure('relinkMediaFileId prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
                }
                $stmt->bindValue(':new_id', $newMediaFileId, SQLITE3_INTEGER);
                $stmt->bindValue(':old_id', $oldMediaFileId, SQLITE3_INTEGER);
                $write = $this->runner->executePreparedWrite($stmt, 'relinkMediaFileId(' . $table . ')', LogCategory::forClass(self::class));
                if ($write->isFailure()) {
                    return $write;
                }
                $total += $this->db->changes();
            }

            $this->logger->verbose('Relink updated row count: ' . $total, LogCategory::forClass(self::class));

            return Result::successWithInt($total);
        }, 'relinkMediaFileId');
    }

    /**
     * Whether the read of a file still describes it at the path of its new row.
     *
     * MediaInfo reports the extension and whether it fits the format, so a name with another
     * extension has another answer. Reads that timed out say how the drive or the share answered
     * and nothing about the file, so in another folder, which may be on another drive, the file is
     * read again. Everything else comes from the bytes, which a move keeps.
     *
     * @return Result<bool>
     */
    private function readFollowsTheFile(MediaInfoGeneral $read, int $newMediaFileId): Result
    {
        $paths = $this->runner->fetchOne(
            'SELECT o.file_path AS old_path, n.file_path AS new_path
               FROM media_files o JOIN media_files n ON n.id = :new_id
              WHERE o.id = :old_id',
            [':old_id' => [$read->mediaFileId, SQLITE3_INTEGER], ':new_id' => [$newMediaFileId, SQLITE3_INTEGER]],
            'readFollowsTheFile',
            LogCategory::forClass(self::class),
        );
        if ($paths->isFailure()) {
            return Result::databaseFailure('readFollowsTheFile: ' . $paths->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $row = $paths->getValue();
        $old = RowCast::string($row['old_path'] ?? null);
        $new = RowCast::string($row['new_path'] ?? null);

        return Result::successWithBool(
            FileExtension::of($old) === FileExtension::of($new)
                && !($read->readsTimedOut() && dirname($old) !== dirname($new)),
            '',
            LogLevel::Debug,
        );
    }

    /**
     * Whether the read the new row holds already is worth more than the one the old row hands over.
     * A read of another size or time never is, because the file has the ones of the read handed
     * over, which every caller checks first. Neither is a read that found no content, nor a fast
     * one while the other is detailed.
     */
    private static function isBetterRead(MediaInfoGeneral $there, MediaInfoGeneral $handedOver): bool
    {
        return $there->sourceSize === $handedOver->sourceSize
            && $there->sourceMtime === $handedOver->sourceMtime
            && !$there->describesNoContent()
            && (!$there->isFastRead() || $handedOver->isFastRead());
    }

    /**
     * @param array<int, string> $directoryScopes
     * @param array<int, string> $fileScopes
     * @return Result<int>
     */
    public function cleanupDeletedRowsInScope(array $directoryScopes, array $fileScopes): Result
    {
        return $this->transactions->runSavepoint(function () use ($directoryScopes, $fileScopes): Result {
            $this->logger->debug(sprintf(
                'Cleanup start scopes: directories=%s files=%s',
                CountFormatter::format(count($directoryScopes)),
                CountFormatter::format(count($fileScopes)),
            ), LogCategory::forClass(self::class));
            $scopeChunks = PathScopeCondition::chunks($directoryScopes, $fileScopes);
            if ($scopeChunks === []) {
                $this->logger->debug('Cleanup skipped: empty scope.', LogCategory::forClass(self::class));
                return Result::successWithInt(0);
            }

            $deletedRows = 0;
            foreach (['mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks', 'mediainfo_general_tracks', 'mediainfo_music_tags', MediaInfoTrackFigures::TABLE] as $table) {
                foreach ($scopeChunks as $scope) {
                    $stmt = $this->db->prepare(
                        'DELETE FROM ' . $table . '
                 WHERE media_file_id IN (
                     SELECT id FROM media_files' . PathScopeCondition::DELETED_SCOPE_INDEX_HINT . '
                     WHERE deleted_at IS NOT NULL
                       AND deleted_reason != :restored_reason
                       AND (' . $scope->sql . ')
                 )',
                    );
                    if ($stmt === false) {
                        $this->logger->error('cleanupDeletedRowsInScope prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                        return Result::databaseFailure('cleanupDeletedRowsInScope prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
                    }
                    $stmt->bindValue(':restored_reason', 'restored_from_missing', SQLITE3_TEXT);
                    foreach ($scope->bindings as $key => [$value, $type]) {
                        $stmt->bindValue($key, $value, $type);
                    }
                    $write = $this->runner->executePreparedWrite($stmt, 'cleanupDeletedRowsInScope(' . $table . ')', LogCategory::forClass(self::class));
                    if ($write->isFailure()) {
                        return $write;
                    }
                    $deletedRows += $this->db->changes();
                }
            }

            $this->logger->debug('Cleanup deleted MediaInfo rows in scope: ' . $deletedRows, LogCategory::forClass(self::class));

            return Result::successWithInt($deletedRows);
        }, 'cleanupDeletedRowsInScope');
    }

    /** @return array<int, MediaInfoVideo> */
    private function findVideoTracksByMediaFileId(int $mediaFileId): array
    {
        $fetchResult = $this->runner->fetchAll(
            'SELECT mv.*, (SELECT value FROM shared_strings WHERE id = mv.encoded_library_settings_id) AS encoded_library_settings
             FROM mediainfo_video_tracks mv
             WHERE mv.media_file_id = :media_file_id ORDER BY mv.id ASC',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findVideoTracks',
            LogCategory::forClass(self::class),
        );

        $items = [];
        if (!$fetchResult->isFailure()) {
            foreach ($fetchResult->getValue() as $row) {
                $decoded = $this->hydrateVideo($row);
                if ($decoded->isFailure()) {
                    continue;
                }
                $items[] = $decoded->getValue();
            }
        }
        return $items;
    }

    /** @return array<int, MediaInfoAudio> */
    private function findAudioTracksByMediaFileId(int $mediaFileId): array
    {
        $fetchResult = $this->runner->fetchAll(
            'SELECT ma.*, (SELECT value FROM shared_strings WHERE id = ma.encoded_library_settings_id) AS encoded_library_settings
             FROM mediainfo_audio_tracks ma
             WHERE ma.media_file_id = :media_file_id ORDER BY ma.id ASC',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findAudioTracks',
            LogCategory::forClass(self::class),
        );

        $items = [];
        if (!$fetchResult->isFailure()) {
            foreach ($fetchResult->getValue() as $row) {
                $decoded = $this->hydrateAudio($row);
                if ($decoded->isFailure()) {
                    continue;
                }
                $items[] = $decoded->getValue();
            }
        }
        return $items;
    }

    /** @return array<int, MediaInfoText> */
    private function findTextTracksByMediaFileId(int $mediaFileId): array
    {
        $fetchResult = $this->runner->fetchAll(
            'SELECT * FROM mediainfo_text_tracks WHERE media_file_id = :media_file_id ORDER BY id ASC',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findTextTracks',
            LogCategory::forClass(self::class),
        );

        $items = [];
        if (!$fetchResult->isFailure()) {
            foreach ($fetchResult->getValue() as $row) {
                $decoded = $this->hydrateText($row);
                if ($decoded->isFailure()) {
                    continue;
                }
                $items[] = $decoded->getValue();
            }
        }
        return $items;
    }

    private function findMusicByMediaFileId(int $mediaFileId): ?MediaInfoMusic
    {
        $fetchResult = $this->runner->fetchOne(
            'SELECT * FROM mediainfo_music_tags WHERE media_file_id = :media_file_id',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findMusicByMediaFileId',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return null;
        }
        $row = $fetchResult->getValue();

        return $row === null ? null : MediaInfoMusic::fromRow($row);
    }

    // Raw row accessors, using SELECT * for XML and internal display.

    /**
     * Returns the raw mediainfo_general_tracks row for a media_file_id, or null.
     *
     * @return array<string, mixed>|null
     */
    public function findGeneralRowByMediaFileId(int $mediaFileId): ?array
    {
        $fetchResult = $this->runner->fetchOne(
            'SELECT * FROM mediainfo_general_tracks WHERE media_file_id = :media_file_id',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findGeneralRowByMediaFileId',
            LogCategory::forClass(self::class),
        );
        return $fetchResult->isFailure() ? null : $fetchResult->getValue();
    }

    /**
     * Returns raw mediainfo_video_tracks rows for a media_file_id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findVideoTrackRowsByMediaFileId(int $mediaFileId): array
    {
        $fetchResult = $this->runner->fetchAll(
            'SELECT mv.*, (SELECT value FROM shared_strings WHERE id = mv.encoded_library_settings_id) AS encoded_library_settings
             FROM mediainfo_video_tracks mv
             WHERE mv.media_file_id = :media_file_id ORDER BY mv.id ASC',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findVideoTrackRowsByMediaFileId',
            LogCategory::forClass(self::class),
        );
        return $fetchResult->isFailure() ? [] : $fetchResult->getValue();
    }

    /**
     * Returns raw mediainfo_audio_tracks rows for a media_file_id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAudioTrackRowsByMediaFileId(int $mediaFileId): array
    {
        $fetchResult = $this->runner->fetchAll(
            'SELECT ma.*, (SELECT value FROM shared_strings WHERE id = ma.encoded_library_settings_id) AS encoded_library_settings
             FROM mediainfo_audio_tracks ma
             WHERE ma.media_file_id = :media_file_id ORDER BY ma.id ASC',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findAudioTrackRowsByMediaFileId',
            LogCategory::forClass(self::class),
        );
        return $fetchResult->isFailure() ? [] : $fetchResult->getValue();
    }

    /**
     * Returns raw mediainfo_text_tracks rows for a media_file_id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findTextTrackRowsByMediaFileId(int $mediaFileId): array
    {
        $fetchResult = $this->runner->fetchAll(
            'SELECT * FROM mediainfo_text_tracks WHERE media_file_id = :media_file_id ORDER BY id ASC',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findTextTrackRowsByMediaFileId',
            LogCategory::forClass(self::class),
        );
        return $fetchResult->isFailure() ? [] : $fetchResult->getValue();
    }

    /**
     * Writes the figures the media table reads of all of a file's tracks, from the rows the caller's
     * transaction just wrote. See {@see MediaInfoTrackFigures}.
     *
     * @return Result<int>
     */
    private function writeTrackFigures(int $mediaFileId): Result
    {
        /* sql-identifier: MediaInfoTrackFigures::writeSql() builds the statement from its own constants, and the file's ID is bound */
        return $this->runner->execute(
            MediaInfoTrackFigures::writeSql('g.media_file_id = :media_file_id'),
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'writeTrackFigures',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<null> */
    private function upsertGeneral(MediaInfoGeneral $general, string $mediainfoHash): Result
    {
        $stmt = $this->db->prepare(
            'INSERT INTO mediainfo_general_tracks (
                media_file_id, source_mtime, source_size, mediainfo_hash, mediainfo_version, unique_id,
                video_count, audio_count, text_count, image_count, menu_count, other_count,
                file_extension, format, format_version, format_profile,
                codec_id, codec_id_compatible,
                file_size, duration, overall_bit_rate_mode, overall_bit_rate, frame_rate,
                frame_count, stream_size, header_size, data_size, footer_size, is_streamable, title,
                encoded_date, tagged_date, encoded_application, encoded_application_name,
                encoded_application_version, encoded_library,
                encoded_library_name, extra_json, misc_json, parse_speed, derivation_version, waits_for_read, given_json, created_at, updated_at
            ) VALUES (
                :media_file_id, :source_mtime, :source_size, :mediainfo_hash, :mediainfo_version, :unique_id,
                :video_count, :audio_count, :text_count, :image_count, :menu_count, :other_count,
                :file_extension, :format, :format_version, :format_profile,
                :codec_id, :codec_id_compatible,
                :file_size, :duration, :overall_bit_rate_mode, :overall_bit_rate, :frame_rate,
                :frame_count, :stream_size, :header_size, :data_size, :footer_size, :is_streamable, :title,
                :encoded_date, :tagged_date, :encoded_application, :encoded_application_name,
                :encoded_application_version, :encoded_library,
                :encoded_library_name, :extra, :misc, :parse_speed, :derivation_version, :waits_for_read, :given, :created_at, :updated_at
            ) ON CONFLICT(media_file_id) DO UPDATE SET
                source_mtime              = :source_mtime,
                source_size               = :source_size,
                mediainfo_hash            = :mediainfo_hash,
                mediainfo_version         = :mediainfo_version,
                unique_id                 = :unique_id,
                video_count               = :video_count,
                audio_count               = :audio_count,
                text_count                = :text_count,
                image_count               = :image_count,
                menu_count                = :menu_count,
                other_count               = :other_count,
                file_extension            = :file_extension,
                format                    = :format,
                format_version            = :format_version,
                format_profile            = :format_profile,
                codec_id                  = :codec_id,
                codec_id_compatible       = :codec_id_compatible,
                file_size                 = :file_size,
                duration                  = :duration,
                overall_bit_rate_mode     = :overall_bit_rate_mode,
                overall_bit_rate          = :overall_bit_rate,
                frame_rate                = :frame_rate,
                frame_count               = :frame_count,
                stream_size               = :stream_size,
                header_size               = :header_size,
                data_size                 = :data_size,
                footer_size               = :footer_size,
                is_streamable             = :is_streamable,
                title                     = :title,
                encoded_date              = :encoded_date,
                tagged_date               = :tagged_date,
                encoded_application       = :encoded_application,
                encoded_application_name  = :encoded_application_name,
                encoded_application_version = :encoded_application_version,
                encoded_library           = :encoded_library,
                encoded_library_name      = :encoded_library_name,
                extra_json                = :extra,
                misc_json                 = :misc,
                parse_speed               = :parse_speed,
                derivation_version        = :derivation_version,
                waits_for_read            = :waits_for_read,
                given_json                = :given,
                updated_at                = :updated_at
            ',
        );
        if ($stmt === false) {
            $this->logger->error('insertGeneral prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('upsertGeneral prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $this->bindValue($stmt, ':media_file_id', $general->mediaFileId, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':source_mtime', $general->sourceMtime, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':source_size', $general->sourceSize, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':mediainfo_hash', $mediainfoHash, SQLITE3_BLOB);
        $this->bindValue($stmt, ':mediainfo_version', $general->mediainfoVersion, SQLITE3_TEXT);
        $this->bindValue($stmt, ':unique_id', $general->uniqueId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':video_count', $general->videoCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':audio_count', $general->audioCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':text_count', $general->textCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':image_count', $general->imageCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':menu_count', $general->menuCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':other_count', $general->otherCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':file_extension', $general->fileExtension, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format', $general->format, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_version', $general->formatVersion, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_profile', $general->formatProfile, SQLITE3_TEXT);
        $this->bindValue($stmt, ':codec_id', $general->codecId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':codec_id_compatible', $general->codecIdCompatible, SQLITE3_TEXT);
        $this->bindValue($stmt, ':file_size', $general->fileSize, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':duration', $general->duration, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':overall_bit_rate_mode', $general->overallBitRateMode, SQLITE3_TEXT);
        $this->bindValue($stmt, ':overall_bit_rate', $general->overallBitRate, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':frame_rate', $general->frameRate, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':frame_count', $general->frameCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':stream_size', $general->streamSize, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':header_size', $general->headerSize, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':data_size', $general->dataSize, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':footer_size', $general->footerSize, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':is_streamable', $general->isStreamable, SQLITE3_INTEGER, static fn(?bool $v) => $v === null ? null : ($v ? 1 : 0));
        $this->bindValue($stmt, ':title', $general->title, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_date', $general->encodedDate, SQLITE3_TEXT);
        $this->bindValue($stmt, ':tagged_date', $general->taggedDate, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_application', $general->encodedApplication, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_application_name', $general->encodedApplicationName, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_application_version', $general->encodedApplicationVersion, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_library', $general->encodedLibrary, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_library_name', $general->encodedLibraryName, SQLITE3_TEXT);
        $maps = self::storedMaps($general->extra, $general->misc);
        if ($maps === null) {
            return Result::invalidJsonFailure('Could not encode general metadata maps for storage.');
        }
        $this->bindValue($stmt, ':extra', $maps['extra'], SQLITE3_TEXT);
        $this->bindValue($stmt, ':misc', $maps['misc'], SQLITE3_TEXT);
        $this->bindValue($stmt, ':parse_speed', $general->parseSpeed?->value, SQLITE3_TEXT);
        $this->bindValue($stmt, ':derivation_version', $general->derivationVersion, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':waits_for_read', $general->waitsForRead ? 1 : 0, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':given', self::generalGivenJson($general), SQLITE3_TEXT);
        // Audit timestamps are independent of MediaInfo freshness, which source_mtime,
        // source_size and mediainfo_hash decide on their own. These bookkeeping columns stay
        // in the canonical SQLite UTC format.
        $now = DbClock::now();
        $this->bindValue($stmt, ':created_at', $now, SQLITE3_TEXT);
        $this->bindValue($stmt, ':updated_at', $now, SQLITE3_TEXT);
        $write = $this->runner->executePreparedWrite($stmt, 'insertGeneral', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }
        return Result::success();
    }

    /** @return Result<null> */
    private function insertVideo(MediaInfoVideo $video): Result
    {
        // Interned in the caller's savepoint, beside the track that references it, so the
        // Prune History and Logs sweep never sees the string without its reference.
        $settingsId = SharedStrings::intern($this->runner, SharedStrings::KIND_ENCODER_SETTINGS, $video->encodedLibrarySettings);
        if ($settingsId->isFailure()) {
            return $settingsId;
        }

        $stmt = $this->db->prepare(
            'INSERT INTO mediainfo_video_tracks (
                media_file_id, stream_order, stream_kind_order, track_id, unique_id, format, format_profile,
                format_level, format_tier, hdr_format, hdr_format_compatibility, hdr_format_profile, hdr_format_version, hdr_format_level, hdr_format_settings, format_settings_cabac, format_settings_ref_frames,
                format_settings_slice_count, codec_id, duration, bit_rate, width, height,
                sampled_width, sampled_height, pixel_aspect_ratio, display_aspect_ratio,
                rotation,
                frame_rate_mode, frame_rate, frame_rate_num, frame_rate_den, frame_count,
                color_space, chroma_subsampling, chroma_subsampling_position, bit_depth,
                compression_mode, scan_type, delay, delay_source, stream_size, title, encoded_library, encoded_library_name,
                encoded_library_version, encoded_library_settings_id, language,
                language_normalized, encoded_date, tagged_date, "default", "forced", colour_range,
                colour_range_source, colour_description_present, colour_description_present_source,
                colour_primaries, colour_primaries_source, transfer_characteristics,
                transfer_characteristics_source, matrix_coefficients, matrix_coefficients_source,
                extra_json, misc_json, bit_rate_mode, bit_rate_maximum, bit_rate_nominal, buffer_size,
                frame_rate_mode_original, frame_rate_original, stored_width, stored_height, format_settings_gop,
                bit_rate_figure, bit_rate_figure_source, statistics_writer, given_json
            ) VALUES (
                :media_file_id, :stream_order, :stream_kind_order, :track_id, :unique_id, :format, :format_profile,
                :format_level, :format_tier, :hdr_format, :hdr_format_compatibility, :hdr_format_profile, :hdr_format_version, :hdr_format_level, :hdr_format_settings, :format_settings_cabac, :format_settings_ref_frames,
                :format_settings_slice_count, :codec_id, :duration, :bit_rate, :width, :height,
                :sampled_width, :sampled_height, :pixel_aspect_ratio, :display_aspect_ratio,
                :rotation,
                :frame_rate_mode, :frame_rate, :frame_rate_num, :frame_rate_den, :frame_count,
                :color_space, :chroma_subsampling, :chroma_subsampling_position, :bit_depth,
                :compression_mode, :scan_type, :delay, :delay_source, :stream_size, :title, :encoded_library, :encoded_library_name,
                :encoded_library_version, :encoded_library_settings_id, :language,
                :language_normalized, :encoded_date, :tagged_date, :default_flag, :forced_flag, :colour_range,
                :colour_range_source, :colour_description_present, :colour_description_present_source,
                :colour_primaries, :colour_primaries_source, :transfer_characteristics,
                :transfer_characteristics_source, :matrix_coefficients, :matrix_coefficients_source,
                :extra, :misc, :bit_rate_mode, :bit_rate_maximum, :bit_rate_nominal, :buffer_size,
                :frame_rate_mode_original, :frame_rate_original, :stored_width, :stored_height, :format_settings_gop,
                :bit_rate_figure, :bit_rate_figure_source, :statistics_writer, :given
            )',
        );
        if ($stmt === false) {
            $this->logger->error('insertVideo prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('insertVideo prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $this->bindValue($stmt, ':media_file_id', $video->mediaFileId, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':stream_order', $video->streamOrder, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':stream_kind_order', $video->streamKindOrder, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':track_id', $video->trackId, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':unique_id', $video->uniqueId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format', $video->format, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_profile', $video->formatProfile, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_level', $video->formatLevel, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_tier', $video->formatTier, SQLITE3_TEXT);
        $this->bindValue($stmt, ':hdr_format', $video->hdrFormat, SQLITE3_TEXT);
        $this->bindValue($stmt, ':hdr_format_compatibility', $video->hdrFormatCompatibility, SQLITE3_TEXT);
        $this->bindValue($stmt, ':hdr_format_profile', $video->hdrFormatProfile, SQLITE3_TEXT);
        $this->bindValue($stmt, ':hdr_format_version', $video->hdrFormatVersion, SQLITE3_TEXT);
        $this->bindValue($stmt, ':hdr_format_level', $video->hdrFormatLevel, SQLITE3_TEXT);
        $this->bindValue($stmt, ':hdr_format_settings', $video->hdrFormatSettings, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_settings_cabac', $video->formatSettingsCabac, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_settings_ref_frames', $video->formatSettingsRefFrames, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':format_settings_slice_count', $video->formatSettingsSliceCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':codec_id', $video->codecId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':duration', $video->duration, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':bit_rate', $video->bitRate, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':width', $video->width, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':height', $video->height, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':sampled_width', $video->sampledWidth, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':sampled_height', $video->sampledHeight, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':pixel_aspect_ratio', $video->pixelAspectRatio, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':display_aspect_ratio', $video->displayAspectRatio, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':rotation', $video->rotation, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':frame_rate_mode', $video->frameRateMode, SQLITE3_TEXT);
        $this->bindValue($stmt, ':frame_rate', $video->frameRate, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':frame_rate_num', $video->frameRateNum, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':frame_rate_den', $video->frameRateDen, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':frame_count', $video->frameCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':color_space', $video->colorSpace, SQLITE3_TEXT);
        $this->bindValue($stmt, ':chroma_subsampling', $video->chromaSubsampling, SQLITE3_TEXT);
        $this->bindValue($stmt, ':chroma_subsampling_position', $video->chromaSubsamplingPosition, SQLITE3_TEXT);
        $this->bindValue($stmt, ':bit_depth', $video->bitDepth, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':compression_mode', $video->compressionMode, SQLITE3_TEXT);
        $this->bindValue($stmt, ':scan_type', $video->scanType, SQLITE3_TEXT);
        $this->bindValue($stmt, ':delay', $video->delay, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':delay_source', $video->delaySource, SQLITE3_TEXT);
        $this->bindValue($stmt, ':stream_size', $video->streamSize, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':title', $video->title, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_library', $video->encodedLibrary, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_library_name', $video->encodedLibraryName, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_library_version', $video->encodedLibraryVersion, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_library_settings_id', $settingsId->getValue(), SQLITE3_INTEGER);
        $this->bindValue($stmt, ':language', $video->language, SQLITE3_TEXT);
        $this->bindValue($stmt, ':language_normalized', $video->languageNormalized, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_date', $video->encodedDate, SQLITE3_TEXT);
        $this->bindValue($stmt, ':tagged_date', $video->taggedDate, SQLITE3_TEXT);
        $this->bindValue($stmt, ':default_flag', $video->default, SQLITE3_INTEGER, static fn(?bool $v) => $v === null ? null : ($v ? 1 : 0));
        $this->bindValue($stmt, ':forced_flag', $video->forced, SQLITE3_INTEGER, static fn(?bool $v) => $v === null ? null : ($v ? 1 : 0));
        $this->bindValue($stmt, ':colour_range', $video->colourRange, SQLITE3_TEXT);
        $this->bindValue($stmt, ':colour_range_source', $video->colourRangeSource, SQLITE3_TEXT);
        $this->bindValue($stmt, ':colour_description_present', $video->colourDescriptionPresent, SQLITE3_TEXT);
        $this->bindValue($stmt, ':colour_description_present_source', $video->colourDescriptionPresentSource, SQLITE3_TEXT);
        $this->bindValue($stmt, ':colour_primaries', $video->colourPrimaries, SQLITE3_TEXT);
        $this->bindValue($stmt, ':colour_primaries_source', $video->colourPrimariesSource, SQLITE3_TEXT);
        $this->bindValue($stmt, ':transfer_characteristics', $video->transferCharacteristics, SQLITE3_TEXT);
        $this->bindValue($stmt, ':transfer_characteristics_source', $video->transferCharacteristicsSource, SQLITE3_TEXT);
        $this->bindValue($stmt, ':matrix_coefficients', $video->matrixCoefficients, SQLITE3_TEXT);
        $this->bindValue($stmt, ':matrix_coefficients_source', $video->matrixCoefficientsSource, SQLITE3_TEXT);
        $this->bindValue($stmt, ':bit_rate_mode', $video->bitRateMode, SQLITE3_TEXT);
        $this->bindValue($stmt, ':bit_rate_maximum', $video->bitRateMaximum, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':bit_rate_nominal', $video->bitRateNominal, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':buffer_size', $video->bufferSize, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':frame_rate_mode_original', $video->frameRateModeOriginal, SQLITE3_TEXT);
        $this->bindValue($stmt, ':frame_rate_original', $video->frameRateOriginal, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':stored_width', $video->storedWidth, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':stored_height', $video->storedHeight, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':format_settings_gop', $video->formatSettingsGop, SQLITE3_TEXT);
        $this->bindValue($stmt, ':bit_rate_figure', $video->bitRateFigure, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':bit_rate_figure_source', $video->bitRateFigureSource, SQLITE3_TEXT);
        $this->bindValue($stmt, ':statistics_writer', $video->statisticsWriter, SQLITE3_TEXT);
        $this->bindValue($stmt, ':given', self::trackGivenJson($video->given), SQLITE3_TEXT);
        $maps = self::storedMaps($video->extra, $video->misc);
        if ($maps === null) {
            return Result::invalidJsonFailure('Could not encode video metadata maps for storage.');
        }
        $this->bindValue($stmt, ':extra', $maps['extra'], SQLITE3_TEXT);
        $this->bindValue($stmt, ':misc', $maps['misc'], SQLITE3_TEXT);
        $write = $this->runner->executePreparedWrite($stmt, 'insertVideo', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }
        return Result::success();
    }

    /** @return Result<null> */
    private function insertAudio(MediaInfoAudio $audio): Result
    {
        // Interned in the caller's savepoint, as a video track's settings are.
        $settingsId = SharedStrings::intern($this->runner, SharedStrings::KIND_ENCODER_SETTINGS, $audio->encodedLibrarySettings);
        if ($settingsId->isFailure()) {
            return $settingsId;
        }

        $stmt = $this->db->prepare(
            'INSERT INTO mediainfo_audio_tracks (
                media_file_id, stream_order, stream_kind_order, track_id, unique_id, format,
                format_version, format_profile, format_settings_mode,
                format_settings_sbr, format_commercial_if_any, format_settings_endianness,
                format_additional_features, codec_id, duration, bit_rate_mode, bit_rate,
                bit_rate_nominal, bit_rate_maximum,
                channels, channel_positions, channel_layout, samples_per_frame, sampling_rate,
                sampling_count, frame_rate, frame_count, bit_depth, compression_mode, delay, delay_source,
                video_delay, stream_size, title, encoded_library, language, language_normalized,
                service_kind, encoded_date, tagged_date, "default", "forced", extra_json, has_replay_gain, misc_json, given_json,
                bit_rate_minimum, encoded_library_settings_id
            ) VALUES (
                :media_file_id, :stream_order, :stream_kind_order, :track_id, :unique_id, :format,
                :format_version, :format_profile, :format_settings_mode,
                :format_settings_sbr, :format_commercial_if_any, :format_settings_endianness,
                :format_additional_features, :codec_id, :duration, :bit_rate_mode, :bit_rate,
                :bit_rate_nominal, :bit_rate_maximum,
                :channels, :channel_positions, :channel_layout, :samples_per_frame, :sampling_rate,
                :sampling_count, :frame_rate, :frame_count, :bit_depth, :compression_mode, :delay, :delay_source,
                :video_delay, :stream_size, :title, :encoded_library, :language, :language_normalized,
                :service_kind, :encoded_date, :tagged_date, :default_flag, :forced_flag, :extra, :has_replay_gain, :misc, :given,
                :bit_rate_minimum, :encoded_library_settings_id
            )',
        );
        if ($stmt === false) {
            $this->logger->error('insertAudio prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('insertAudio prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $this->bindValue($stmt, ':media_file_id', $audio->mediaFileId, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':stream_order', $audio->streamOrder, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':stream_kind_order', $audio->streamKindOrder, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':track_id', $audio->trackId, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':unique_id', $audio->uniqueId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format', $audio->format, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_version', $audio->formatVersion, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_profile', $audio->formatProfile, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_settings_mode', $audio->formatSettingsMode, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_settings_sbr', $audio->formatSettingsSbr, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_commercial_if_any', $audio->formatCommercialIfAny, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_settings_endianness', $audio->formatSettingsEndianness, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format_additional_features', $audio->formatAdditionalFeatures, SQLITE3_TEXT);
        $this->bindValue($stmt, ':codec_id', $audio->codecId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':duration', $audio->duration, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':bit_rate_mode', $audio->bitRateMode, SQLITE3_TEXT);
        $this->bindValue($stmt, ':bit_rate', $audio->bitRate, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':bit_rate_nominal', $audio->bitRateNominal, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':bit_rate_maximum', $audio->bitRateMaximum, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':channels', $audio->channels, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':channel_positions', $audio->channelPositions, SQLITE3_TEXT);
        $this->bindValue($stmt, ':channel_layout', $audio->channelLayout, SQLITE3_TEXT);
        $this->bindValue($stmt, ':samples_per_frame', $audio->samplesPerFrame, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':sampling_rate', $audio->samplingRate, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':sampling_count', $audio->samplingCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':frame_rate', $audio->frameRate, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':frame_count', $audio->frameCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':bit_depth', $audio->bitDepth, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':compression_mode', $audio->compressionMode, SQLITE3_TEXT);
        $this->bindValue($stmt, ':delay', $audio->delay, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':delay_source', $audio->delaySource, SQLITE3_TEXT);
        $this->bindValue($stmt, ':video_delay', $audio->videoDelay, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':stream_size', $audio->streamSize, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':title', $audio->title, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_library', $audio->encodedLibrary, SQLITE3_TEXT);
        $this->bindValue($stmt, ':language', $audio->language, SQLITE3_TEXT);
        $this->bindValue($stmt, ':language_normalized', $audio->languageNormalized, SQLITE3_TEXT);
        $this->bindValue($stmt, ':service_kind', $audio->serviceKind, SQLITE3_TEXT);
        $this->bindValue($stmt, ':encoded_date', $audio->encodedDate, SQLITE3_TEXT);
        $this->bindValue($stmt, ':tagged_date', $audio->taggedDate, SQLITE3_TEXT);
        $this->bindValue($stmt, ':default_flag', $audio->default, SQLITE3_INTEGER, static fn(?bool $v) => $v === null ? null : ($v ? 1 : 0));
        $this->bindValue($stmt, ':forced_flag', $audio->forced, SQLITE3_INTEGER, static fn(?bool $v) => $v === null ? null : ($v ? 1 : 0));
        $this->bindValue($stmt, ':bit_rate_minimum', $audio->bitRateMinimum, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':encoded_library_settings_id', $settingsId->getValue(), SQLITE3_INTEGER);
        $maps = self::storedMaps($audio->extra, $audio->misc);
        if ($maps === null) {
            return Result::invalidJsonFailure('Could not encode audio metadata maps for storage.');
        }
        $this->bindValue($stmt, ':extra', $maps['extra'], SQLITE3_TEXT);
        $this->bindValue($stmt, ':has_replay_gain', $audio->hasReplayGain, SQLITE3_INTEGER, static fn(?bool $v) => $v === null ? null : ($v ? 1 : 0));
        $this->bindValue($stmt, ':given', self::trackGivenJson($audio->given), SQLITE3_TEXT);
        $this->bindValue($stmt, ':misc', $maps['misc'], SQLITE3_TEXT);
        $write = $this->runner->executePreparedWrite($stmt, 'insertAudio', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }
        return Result::success();
    }

    /** @return Result<null> */
    private function insertText(MediaInfoText $text): Result
    {
        $stmt = $this->db->prepare(
            'INSERT INTO mediainfo_text_tracks (
                media_file_id, stream_order, stream_kind_order, track_id, unique_id, format, codec_id,
                duration, bit_rate, frame_rate, frame_count, element_count, compression_mode,
                stream_size, title, language, language_normalized, service_kind, "default", "forced",
                extra_json, misc_json, given_json
            ) VALUES (
                :media_file_id, :stream_order, :stream_kind_order, :track_id, :unique_id, :format, :codec_id,
                :duration, :bit_rate, :frame_rate, :frame_count, :element_count, :compression_mode,
                :stream_size, :title, :language, :language_normalized, :service_kind, :default_flag, :forced_flag,
                :extra, :misc, :given
            )',
        );
        if ($stmt === false) {
            $this->logger->error('insertText prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('insertText prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $this->bindValue($stmt, ':media_file_id', $text->mediaFileId, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':stream_order', $text->streamOrder, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':stream_kind_order', $text->streamKindOrder, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':track_id', $text->trackId, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':unique_id', $text->uniqueId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':format', $text->format, SQLITE3_TEXT);
        $this->bindValue($stmt, ':codec_id', $text->codecId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':duration', $text->duration, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':bit_rate', $text->bitRate, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':frame_rate', $text->frameRate, SQLITE3_FLOAT);
        $this->bindValue($stmt, ':frame_count', $text->frameCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':element_count', $text->elementCount, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':compression_mode', $text->compressionMode, SQLITE3_TEXT);
        $this->bindValue($stmt, ':stream_size', $text->streamSize, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':title', $text->title, SQLITE3_TEXT);
        $this->bindValue($stmt, ':language', $text->language, SQLITE3_TEXT);
        $this->bindValue($stmt, ':language_normalized', $text->languageNormalized, SQLITE3_TEXT);
        $this->bindValue($stmt, ':service_kind', $text->serviceKind, SQLITE3_TEXT);
        $this->bindValue($stmt, ':default_flag', $text->default, SQLITE3_INTEGER, static fn(?bool $v) => $v === null ? null : ($v ? 1 : 0));
        $this->bindValue($stmt, ':forced_flag', $text->forced, SQLITE3_INTEGER, static fn(?bool $v) => $v === null ? null : ($v ? 1 : 0));
        $maps = self::storedMaps($text->extra, $text->misc);
        if ($maps === null) {
            return Result::invalidJsonFailure('Could not encode text metadata maps for storage.');
        }
        $this->bindValue($stmt, ':extra', $maps['extra'], SQLITE3_TEXT);
        $this->bindValue($stmt, ':misc', $maps['misc'], SQLITE3_TEXT);
        $this->bindValue($stmt, ':given', self::trackGivenJson($text->given), SQLITE3_TEXT);
        $write = $this->runner->executePreparedWrite($stmt, 'insertText', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }
        return Result::success();
    }

    /** @return Result<null> */
    private function upsertMusic(MediaInfoMusic $music): Result
    {
        $stmt = $this->db->prepare(
            'INSERT INTO mediainfo_music_tags (
                media_file_id, album, album_performer, album_performer_sort, track_title,
                track_position, track_position_total, part_position, part_position_total,
                performer, performer_sort, composer, composer_sort, conductor, lyricist,
                arranger, producer, mixer, remixer, label, genre, recorded_date,
                original_released_date, original_year, work, isrc, barcode, catalog_number,
                media, script, release_status, release_country, release_type, cover, cover_type,
                cover_mime, musicbrainz_artist_id, musicbrainz_album_artist_id,
                musicbrainz_release_id, musicbrainz_release_group_id, musicbrainz_recording_id,
                musicbrainz_track_id, musicbrainz_work_id, musicbrainz_disc_id,
                musicbrainz_original_artist_id, musicbrainz_original_album_id, disc_subtitle,
                acoustid_id, given_json, created_at, updated_at
            ) VALUES (
                :media_file_id, :album, :album_performer, :album_performer_sort, :track_title,
                :track_position, :track_position_total, :part_position, :part_position_total,
                :performer, :performer_sort, :composer, :composer_sort, :conductor, :lyricist,
                :arranger, :producer, :mixer, :remixer, :label, :genre, :recorded_date,
                :original_released_date, :original_year, :work, :isrc, :barcode, :catalog_number,
                :media, :script, :release_status, :release_country, :release_type, :cover, :cover_type,
                :cover_mime, :musicbrainz_artist_id, :musicbrainz_album_artist_id,
                :musicbrainz_release_id, :musicbrainz_release_group_id, :musicbrainz_recording_id,
                :musicbrainz_track_id, :musicbrainz_work_id, :musicbrainz_disc_id,
                :musicbrainz_original_artist_id, :musicbrainz_original_album_id, :disc_subtitle,
                :acoustid_id, :given_json, :created_at, :updated_at
            ) ON CONFLICT(media_file_id) DO UPDATE SET
                album = :album, album_performer = :album_performer,
                album_performer_sort = :album_performer_sort, track_title = :track_title,
                track_position = :track_position, track_position_total = :track_position_total,
                part_position = :part_position, part_position_total = :part_position_total,
                performer = :performer, performer_sort = :performer_sort, composer = :composer,
                composer_sort = :composer_sort, conductor = :conductor, lyricist = :lyricist,
                arranger = :arranger, producer = :producer, mixer = :mixer, remixer = :remixer,
                label = :label, genre = :genre, recorded_date = :recorded_date,
                original_released_date = :original_released_date, original_year = :original_year,
                work = :work, isrc = :isrc, barcode = :barcode, catalog_number = :catalog_number,
                media = :media, script = :script, release_status = :release_status,
                release_country = :release_country, release_type = :release_type, cover = :cover,
                cover_type = :cover_type, cover_mime = :cover_mime,
                musicbrainz_artist_id = :musicbrainz_artist_id,
                musicbrainz_album_artist_id = :musicbrainz_album_artist_id,
                musicbrainz_release_id = :musicbrainz_release_id,
                musicbrainz_release_group_id = :musicbrainz_release_group_id,
                musicbrainz_recording_id = :musicbrainz_recording_id,
                musicbrainz_track_id = :musicbrainz_track_id,
                musicbrainz_work_id = :musicbrainz_work_id,
                musicbrainz_disc_id = :musicbrainz_disc_id,
                musicbrainz_original_artist_id = :musicbrainz_original_artist_id,
                musicbrainz_original_album_id = :musicbrainz_original_album_id,
                disc_subtitle = :disc_subtitle, acoustid_id = :acoustid_id,
                given_json = :given_json, updated_at = :updated_at
            ',
        );
        if ($stmt === false) {
            $this->logger->error('upsertMusic prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('upsertMusic prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $this->bindValue($stmt, ':media_file_id', $music->mediaFileId, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':album', $music->album, SQLITE3_TEXT);
        $this->bindValue($stmt, ':album_performer', $music->albumPerformer, SQLITE3_TEXT);
        $this->bindValue($stmt, ':album_performer_sort', $music->albumPerformerSort, SQLITE3_TEXT);
        $this->bindValue($stmt, ':track_title', $music->trackTitle, SQLITE3_TEXT);
        $this->bindValue($stmt, ':track_position', $music->trackPosition, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':track_position_total', $music->trackPositionTotal, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':part_position', $music->partPosition, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':part_position_total', $music->partPositionTotal, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':performer', $music->performer, SQLITE3_TEXT);
        $this->bindValue($stmt, ':performer_sort', $music->performerSort, SQLITE3_TEXT);
        $this->bindValue($stmt, ':composer', $music->composer, SQLITE3_TEXT);
        $this->bindValue($stmt, ':composer_sort', $music->composerSort, SQLITE3_TEXT);
        $this->bindValue($stmt, ':conductor', $music->conductor, SQLITE3_TEXT);
        $this->bindValue($stmt, ':lyricist', $music->lyricist, SQLITE3_TEXT);
        $this->bindValue($stmt, ':arranger', $music->arranger, SQLITE3_TEXT);
        $this->bindValue($stmt, ':producer', $music->producer, SQLITE3_TEXT);
        $this->bindValue($stmt, ':mixer', $music->mixer, SQLITE3_TEXT);
        $this->bindValue($stmt, ':remixer', $music->remixer, SQLITE3_TEXT);
        $this->bindValue($stmt, ':label', $music->label, SQLITE3_TEXT);
        $this->bindValue($stmt, ':genre', $music->genre, SQLITE3_TEXT);
        $this->bindValue($stmt, ':recorded_date', $music->recordedDate, SQLITE3_TEXT);
        $this->bindValue($stmt, ':original_released_date', $music->originalReleasedDate, SQLITE3_TEXT);
        $this->bindValue($stmt, ':original_year', $music->originalYear, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':work', $music->work, SQLITE3_TEXT);
        $this->bindValue($stmt, ':isrc', $music->isrc, SQLITE3_TEXT);
        $this->bindValue($stmt, ':barcode', $music->barcode, SQLITE3_TEXT);
        $this->bindValue($stmt, ':catalog_number', $music->catalogNumber, SQLITE3_TEXT);
        $this->bindValue($stmt, ':media', $music->media, SQLITE3_TEXT);
        $this->bindValue($stmt, ':script', $music->script, SQLITE3_TEXT);
        $this->bindValue($stmt, ':release_status', $music->releaseStatus, SQLITE3_TEXT);
        $this->bindValue($stmt, ':release_country', $music->releaseCountry, SQLITE3_TEXT);
        $this->bindValue($stmt, ':release_type', $music->releaseType, SQLITE3_TEXT);
        $this->bindValue($stmt, ':cover', $music->cover, SQLITE3_INTEGER);
        $this->bindValue($stmt, ':cover_type', $music->coverType, SQLITE3_TEXT);
        $this->bindValue($stmt, ':cover_mime', $music->coverMime, SQLITE3_TEXT);
        $this->bindValue($stmt, ':musicbrainz_artist_id', $music->musicbrainzArtistId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':musicbrainz_album_artist_id', $music->musicbrainzAlbumArtistId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':musicbrainz_release_id', $music->musicbrainzReleaseId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':musicbrainz_release_group_id', $music->musicbrainzReleaseGroupId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':musicbrainz_recording_id', $music->musicbrainzRecordingId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':musicbrainz_track_id', $music->musicbrainzTrackId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':musicbrainz_work_id', $music->musicbrainzWorkId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':musicbrainz_disc_id', $music->musicbrainzDiscId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':musicbrainz_original_artist_id', $music->musicbrainzOriginalArtistId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':musicbrainz_original_album_id', $music->musicbrainzOriginalAlbumId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':disc_subtitle', $music->discSubtitle, SQLITE3_TEXT);
        $this->bindValue($stmt, ':acoustid_id', $music->acoustidId, SQLITE3_TEXT);
        $this->bindValue($stmt, ':given_json', $music->given === [] ? null : self::givenJson($music->given), SQLITE3_TEXT);
        $now = DbClock::now();
        $this->bindValue($stmt, ':created_at', $now, SQLITE3_TEXT);
        $this->bindValue($stmt, ':updated_at', $now, SQLITE3_TEXT);
        $write = $this->runner->executePreparedWrite($stmt, 'upsertMusic', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }
        return Result::success();
    }

    /**
     * A track's extra and misc maps as stored, or null when PHP cannot encode one. An empty
     * misc map is stored as NULL, as most tracks have nothing beyond their columns.
     *
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $misc
     * @return array{extra: string, misc: ?string}|null
     */
    private static function storedMaps(array $extra, array $misc): ?array
    {
        $extraJson = RowCast::mapToJson($extra);
        $miscJson = $misc === [] ? null : RowCast::mapToJson($misc);
        if ($extraJson === null || ($misc !== [] && $miscJson === null)) {
            return null;
        }

        return ['extra' => $extraJson, 'misc' => $miscJson];
    }

    /**
     * The `given_json` of a general row: MediaInfo's own values of the fields a derivation changed,
     * '{}' when it changed none, or NULL for a row whose own values are not known, so a read stored
     * since Tabularr kept them is told apart from one stored before.
     */
    private static function generalGivenJson(MediaInfoGeneral $general): ?string
    {
        if ($general->given === null) {
            return null;
        }

        return $general->given === [] ? '{}' : self::givenJson($general->given);
    }

    /**
     * The `given_json` of a track: MediaInfo's own values of the fields a derivation changed, or
     * NULL when it changed none.
     *
     * @param array<string, mixed> $given
     */
    private static function trackGivenJson(array $given): ?string
    {
        return $given === [] ? null : self::givenJson($given);
    }

    /**
     * MediaInfo's own values as JSON, whose lengths keep their fraction, so a length of 720.0 seconds
     * reads back as the float it was.
     *
     * @param array<string, mixed> $given
     */
    private static function givenJson(array $given): ?string
    {
        return Json::encodeStored($given, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @template T
     * @param callable(T|null):mixed|null $transformer
     * @param T|null $value
     */
    private function bindValue(SqliteStatement $stmt, string $key, mixed $value, int $sqliteType, ?callable $transformer = null): void
    {
        $resolved = $transformer !== null ? $transformer($value) : $value;
        if ($resolved === null) {
            $stmt->bindValue($key, null, SQLITE3_NULL);
            return;
        }

        $stmt->bindValue($key, $resolved, $sqliteType);
    }

    /**
     * @param array<string, mixed> $row
     * @return Result<MediaInfoVideo>
     */
    private function hydrateVideo(array $row): Result
    {
        return MediaInfoVideo::fromRow($row)->log($this->resultHandler, __METHOD__);
    }

    /**
     * @param array<string, mixed> $row
     * @return Result<MediaInfoGeneral>
     */
    private function hydrateGeneral(array $row): Result
    {
        return MediaInfoGeneral::fromRow($row)->log($this->resultHandler, __METHOD__);
    }

    /**
     * @param array<string, mixed> $row
     * @return Result<MediaInfoAudio>
     */
    private function hydrateAudio(array $row): Result
    {
        return MediaInfoAudio::fromRow($row)->log($this->resultHandler, __METHOD__);
    }

    /**
     * @param array<string, mixed> $row
     * @return Result<MediaInfoText>
     */
    private function hydrateText(array $row): Result
    {
        return MediaInfoText::fromRow($row)->log($this->resultHandler, __METHOD__);
    }
}
