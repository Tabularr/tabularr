<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\PathScopeColumn;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Files\SearchQueryValidator;
use App\Library\Files\VideoCopyRepository;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Conversion\DurationToleranceValidator;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Utils\QueryPathFilter;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LibraryLookups;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Facts\VideoCopies;
use App\Tasks\User\Convert\ConvertToMp4;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\ReadsFolders;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\BuildsTaskFacts;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins the query plan of every statement that scopes `media_files` by path.
 *
 * These predicates used to be spelled `file_path LIKE 'dir/%'` (and, in the
 * servarr copy, `COLLATE NOCASE` on top). LIKE is case-insensitive by default,
 * so SQLite will only use an index for it when that index is NOCASE. And every
 * `file_path` b-tree here is BINARY. The predicate therefore degraded to a full
 * scan of `media_files`: measured against the live 138k-row library, about 23 ms per
 * statement, six statements per scan finalization, all inside the media write
 * transaction, and the cost identical whether the scope was the whole library or
 * one directory that lost one file. The half-open range form
 * ({@see \App\Core\Database\PathScopeCondition}) plans as a MULTI-INDEX OR over
 * `idx_media_files_path_range` and measured 0.17 ms for the same scope, with a
 * byte-identical result set.
 *
 * The planner's refusal is visible at prepare time at ANY data size, which is why
 * this test works against an empty in-memory schema. It fails if anyone puts LIKE
 * or a COLLATE back.
 *
 * Statements are asserted to still exist in their source file (whitespace-
 * normalized) before being EXPLAINed, so the tested SQL cannot drift from what
 * production runs.
 */
#[ReadsFolders('src/Tasks/User')]
final class MediaFilesScopeQueryPlanTest extends TestCase
{
    use BuildsTaskFacts;

    use CreatesTemporaryDirectories;

    private string $tmpDir;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tmpDir = $this->createTemporaryDirectory('mf-scope-plan');
        $this->db = $this->migratedSchema();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * Every statement shape that scopes a path column by path, each rebuilt the
     * way its repository builds it.
     *
     * @return iterable<string, array{string, string, string, string, string}>
     *         [source file, SQL, source-drift needle, table that must not be scanned, index that must be named]
     */
    public static function statementProvider(): iterable
    {
        $root = dirname(__DIR__, 3) . '/../src/';
        $chunks = PathScopeCondition::chunks(['/media/Movies', '/media/TV'], ['/media/one.mkv']);
        self::assertCount(1, $chunks, 'the fixture scope must produce exactly one statement');
        $scope = $chunks[0];

        // The single-path form, for the callers that scope by exactly one folder.
        $oneChunks = PathScopeCondition::chunks(['/media/Movies'], []);
        self::assertCount(1, $oneChunks);
        $one = $oneChunks[0];

        $titleChunks = PathScopeCondition::chunks(['/media/Movies'], [], PathScopeColumn::TitlePath);
        self::assertCount(1, $titleChunks);
        $titleScope = $titleChunks[0];

        $files = 'media_files';
        $filesIndex = 'idx_media_files_path_range';
        $titles = 'media_titles';
        $titlesIndex = 'idx_media_titles_title_path';

        // The purges of the data of gone files name the paths index, because the planner with
        // statistics takes the index of the deleted rows and reads every one of them. See
        // PathScopeCondition::DELETED_SCOPE_INDEX_HINT.
        $deletedHint = PathScopeCondition::DELETED_SCOPE_INDEX_HINT;

        // MediaInfoRepository::cleanupDeletedRowsInScope. Five identical statements,
        // one per mediainfo_* table; the scoped subquery is what matters.
        yield 'mediainfo cleanupDeletedRowsInScope subquery' => [
            $root . 'MediaInfo/Database/MediaInfoRepository.php',
            'DELETE FROM mediainfo_video_tracks
                 WHERE media_file_id IN (
                     SELECT id FROM media_files' . $deletedHint . '
                     WHERE deleted_at IS NOT NULL
                       AND deleted_reason != :restored_reason
                       AND (' . $scope->sql . ')
                 )',
            'SELECT id FROM media_files\' . PathScopeCondition::DELETED_SCOPE_INDEX_HINT . \' WHERE deleted_at IS NOT NULL AND deleted_reason != :restored_reason AND (\' . $scope->sql . \')',
            $files,
            $filesIndex,
        ];

        yield 'MediaManagerSatelliteRepository deleteByScope' => [
            $root . 'MediaManager/Repositories/MediaManagerSatelliteRepository.php',
            'DELETE FROM mediamanager_files
             WHERE media_file_id IN (
                 SELECT id FROM media_files' . $deletedHint . '
                 WHERE deleted_at IS NOT NULL
                   AND deleted_reason != :restored_reason
                   AND (' . $scope->sql . ')
             )',
            'SELECT id FROM media_files\' . PathScopeCondition::DELETED_SCOPE_INDEX_HINT . \' WHERE deleted_at IS NOT NULL AND deleted_reason != :restored_reason AND (\' . $scope->sql . \')',
            $files,
            $filesIndex,
        ];

        // The two live-row (`deleted_at IS NULL`) statements carry the index hint, without
        // which a scope of many folders on a database with no statistics scans a whole live
        // index. See PathScopeCondition::LIVE_SCOPE_INDEX_HINT.
        $hint = PathScopeCondition::LIVE_SCOPE_INDEX_HINT;

        yield 'MediaInfoRepository getLiveMediaFileIdsWithoutMediaInfo' => [
            $root . 'MediaInfo/Database/MediaInfoRepository.php',
            'SELECT mf.id
                FROM media_files mf' . $hint . '
                LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id
                WHERE mf.deleted_at IS NULL AND mg.id IS NULL AND (' . $scope->sql . ')',
            'FROM media_files mf\' . $indexHint . \'',
            $files,
            $filesIndex,
        ];

        // The files of a scope whose MediaInfo reads timed out, which Scan & Update reads once
        // more. It seeks the scope first, as its sibling above does, and the join and the
        // search of the marker run only for the rows the scope holds.
        yield 'MediaInfoRepository getLiveMediaFileIdsMarkedTimedOut' => [
            $root . 'MediaInfo/Database/MediaInfoRepository.php',
            'SELECT mf.id
                FROM media_files mf' . $hint . '
                JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id
                WHERE mf.deleted_at IS NULL AND COALESCE(mg.format, \'\') = \'\' AND mg.duration IS NULL'
                . ' AND (instr(COALESCE(mg.misc_json, \'\'), \'"_ffprobe":"timed_out"\') > 0'
                . ' OR instr(COALESCE(mg.misc_json, \'\'), \'"_ffprobe":"unreadable"\') > 0) AND (' . $scope->sql . ')',
            "(instr(COALESCE(mg.misc_json, ''), :timed_out_marker) > 0 OR instr(COALESCE(mg.misc_json, ''), :old_marker) > 0)",
            $files,
            $filesIndex,
        ];

        // How many files of a scope have no MediaInfo, which a scan counts before its walk's
        // first slice is sized. It seeks the scope as the gap fill does.
        yield 'MediaInfoRepository countFilesWithoutMediaInfoUnder' => [
            $root . 'MediaInfo/Database/MediaInfoRepository.php',
            'SELECT COUNT(*) AS files, COALESCE(SUM(CASE WHEN lower(COALESCE(mf.file_extension, \'\')) IN (\'mp3\', \'flac\') THEN 1 ELSE 0 END), 0) AS audio
                FROM media_files mf' . $hint . '
                LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id
                WHERE mf.deleted_at IS NULL AND mg.id IS NULL AND (' . $scope->sql . ')',
            "'countFilesWithoutMediaInfoUnder',",
            $files,
            $filesIndex,
        ];

        // The id-only twin of getLiveMediaFiles, and what the library/force populate
        // paths now size their work from instead of hydrating the whole scope as rows.
        // Same scope, same hint discipline. An unhinted version would walk every live
        // row here exactly as it did there.
        yield 'MediaInfoRepository getLiveMediaFileIdsInScope' => [
            $root . 'MediaInfo/Database/MediaInfoRepository.php',
            'SELECT /* bulk-read-allow */ id FROM media_files' . $hint
                . ' WHERE deleted_at IS NULL AND (' . $scope->sql . ')',
            'SELECT /* bulk-read-allow */ id FROM media_files\' . $indexHint',
            $files,
            $filesIndex,
        ];

        yield 'MediaInfoRepository getLiveMediaFiles' => [
            $root . 'MediaInfo/Database/MediaInfoRepository.php',
            'SELECT mf.id, mf.file_path, mf.file_size, mf.file_mtime, mtd.original_language
                FROM media_files mf' . $hint . '
                LEFT JOIN media_items mi ON mi.id = mf.media_item_id
                LEFT JOIN media_title_details mtd ON mtd.media_title_id = mi.media_title_id
                WHERE mf.deleted_at IS NULL AND (' . $scope->sql . ')',
            'FROM media_files mf\' . ($scope === null ? \'\' : PathScopeCondition::LIVE_SCOPE_INDEX_HINT) . \'',
            $files,
            $filesIndex,
        ];

        // The move/copy dialog's folder expansion. It arrived here late. It kept
        // its own `file_path = :exact OR file_path LIKE :prefix` spelling long
        // after the scan-cleanup statements above were converted, and paid the
        // same full walk (145 ms) once per selected folder. Selecting 30 folders
        // and opening "Move to…" took 11 s.
        yield 'MediaFileScopeRepository streamLiveFilesByFolderPaths' => [
            $root . 'Library/Files/MediaFileScopeRepository.php',
            'SELECT id, file_path FROM media_files' . $hint . ' WHERE deleted_at IS NULL AND (' . $scope->sql . ')',
            'SELECT id, file_path FROM media_files\' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT'
                . ' . \' WHERE deleted_at IS NULL AND (\' . $scope->sql . \')\'',
            $files,
            $filesIndex,
        ];

        // The same dialog's summary, which replaced that row-by-row read with two
        // aggregate statements. Rebuilt here at EIGHT folders on purpose: the
        // grouped spelling of this question (VALUES CTE + GROUP BY file_path)
        // flips from a seek to a whole-table scan somewhere between five and seven
        // OR-branches (see PathScopeCondition::valueRowChunks()), so a two- or
        // three-folder fixture would pass either way. One independently-planned
        // UNION ALL branch per folder is what keeps the seek at any width.
        $summaryAllocator = new SqlPlaceholderAllocator();
        $summaryBranches = [];
        $sampleBranches = [];
        $sampleLimitName = $summaryAllocator->next();
        for ($folderIx = 0; $folderIx < 8; $folderIx++) {
            $folderScope = PathScopeCondition::directoryFragment('/media/TV/Show ' . $folderIx, $summaryAllocator);
            self::assertNotNull($folderScope);
            $summaryBranches[] = sprintf(
                'SELECT %d AS root_ix, COUNT(*) AS n, MIN(file_path) AS lo, MAX(file_path) AS hi'
                . ' FROM media_files%s WHERE deleted_at IS NULL AND %s',
                $folderIx,
                $hint,
                $folderScope->sql,
            );
            $sampleBranches[] = sprintf(
                'SELECT %d AS root_ix, file_path FROM (SELECT file_path FROM media_files%s'
                . ' WHERE deleted_at IS NULL AND %s LIMIT %s)',
                $folderIx,
                $hint,
                $folderScope->sql,
                $sampleLimitName,
            );
        }

        yield 'MediaFileScopeRepository summarizeLiveFilesByFolderPaths aggregates' => [
            $root . 'Library/Files/MediaFileScopeRepository.php',
            implode(' UNION ALL ', $summaryBranches),
            '\'SELECT %d AS root_ix, COUNT(*) AS n, MIN(file_path) AS lo, MAX(file_path) AS hi\''
                . ' . \' FROM media_files%s WHERE deleted_at IS NULL AND %s\',',
            $files,
            $filesIndex,
        ];

        yield 'MediaFileScopeRepository summarizeLiveFilesByFolderPaths sample' => [
            $root . 'Library/Files/MediaFileScopeRepository.php',
            implode(' UNION ALL ', $sampleBranches),
            '\'SELECT %d AS root_ix, file_path FROM (SELECT file_path FROM media_files%s\''
                . ' . \' WHERE deleted_at IS NULL AND %s LIMIT %s)\',',
            $files,
            $filesIndex,
        ];

        //  The sweep that followed the move/copy fix
        // Everything below was still spelled with LIKE (some of it additionally
        // wrapping the column in REPLACE() or COLLATE NOCASE, which rules the
        // index out even for the equality term). Each measured 93. 267 ms per call
        // on the reference library, invariant in how small the scoped folder was.

        yield 'MediaFileRemovalRepository softDeleteFilesUnderPath select' => [
            $root . 'Library/Files/MediaFileRemovalRepository.php',
            'SELECT id FROM media_files' . $hint . ' WHERE deleted_at IS NULL AND (' . $one->sql . ')',
            'id FROM media_files\' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT'
                . ' . \' WHERE deleted_at IS NULL AND (\' . $scope->sql . \')\'',
            $files,
            $filesIndex,
        ];

        // The write side of the same method. INDEXED BY is legal on an UPDATE's
        // qualified-table-name, and without it the writer walks every live row.
        yield 'MediaFileRemovalRepository softDeleteFilesUnderPath update' => [
            $root . 'Library/Files/MediaFileRemovalRepository.php',
            'UPDATE media_files' . $hint . ' SET deleted_at = :now, deleted_reason = :reason'
                . ' WHERE deleted_at IS NULL AND (' . $one->sql . ')',
            'UPDATE media_files\' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT',
            $files,
            $filesIndex,
        ];

        // Purge. Reads live AND soft-deleted rows, so it has no deleted_at term
        // for the planner to mis-prefer and deliberately carries no hint.
        yield 'MediaFileRemovalRepository collectFileIdsUnderPath' => [
            $root . 'Library/Files/MediaFileRemovalRepository.php',
            'SELECT /* bulk-read-allow */ id FROM media_files WHERE (' . $one->sql . ')',
            'SELECT /* bulk-read-allow */ id FROM media_files WHERE (\' . $condition->sql . \')',
            $files,
            $filesIndex,
        ];

        // The purge stages the same set into a TEMP table, so the read under its INSERT is the
        // statement above without the note.
        yield 'MediaFileRemovalRepository stageFilesUnderPath' => [
            $root . 'Library/Files/MediaFileRemovalRepository.php',
            'SELECT id FROM media_files WHERE (' . $one->sql . ')',
            ' (id) SELECT id FROM media_files WHERE (\' . $condition->sql . \')',
            $files,
            $filesIndex,
        ];

        yield 'MediaFileRepository findSubtitleSiblings' => [
            $root . 'Library/Files/MediaFileRepository.php',
            'SELECT id, file_path, file_extension, filename FROM media_files' . $hint
                . " WHERE deleted_at IS NULL AND LOWER(file_extension) IN ('srt','vtt','ass')"
                . ' AND (' . $one->sql . ') ORDER BY filename ASC',
            'AND LOWER(file_extension) IN (\'srt\',\'vtt\',\'ass\') AND (" . $scope->sql . \')',
            $files,
            $filesIndex,
        ];

        // The one statement that JOINs its scope in rather than filtering with it,
        // because it is the only one that GROUPs BY the scoped column. See
        // testTheDedupeStatementSeeksAtAProductionSizedChunk() below for why the
        // shape had to change, and why this entry alone cannot prove it did.
        $rowChunks = PathScopeCondition::valueRowChunks(['/media/Movies', '/media/TV'], ['/media/one.mkv']);
        self::assertCount(1, $rowChunks);

        yield 'MediaFileRemovalRepository dedupeDuplicateLivePathsInScope' => [
            $root . 'Library/Files/MediaFileRemovalRepository.php',
            self::dedupeStatement($rowChunks[0]->sql),
            // Includes the HAVING: the DISTINCT is not visible in a query plan, so
            // the source shape is the only place it can be pinned here.
            'CROSS JOIN media_files mf\' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT'
                . ' . \' WHERE mf.deleted_at IS NULL AND \' . PathScopeCondition::matchesScopeRow(\'mf.file_path\')'
                . ' . \' GROUP BY mf.file_path HAVING COUNT(DISTINCT mf.id) > 1\'',
            $files,
            $filesIndex,
        ];

        yield 'LiveFileSnapshotRepository getLiveFileSnapshotForScope' => [
            $root . 'Library/Files/LiveFileSnapshotRepository.php',
            'SELECT mf.id, mf.file_path, mf.file_size, mf.file_mtime, mt.title_path
             FROM media_files mf' . $hint . '
             LEFT JOIN media_items mi ON mi.id = mf.media_item_id
             LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
             WHERE mf.deleted_at IS NULL AND (' . $scope->sql . ')',
            'self::LIVE_FILE_SNAPSHOT_SELECT_SCOPED . \' WHERE mf.deleted_at IS NULL AND (\' . $scope->sql . \')\'',
            $files,
            $filesIndex,
        ];

        yield 'MediaServerTargetRepository resolveInScopeTitles' => [
            $root . 'MediaServer/Repositories/MediaServerTargetRepository.php',
            'SELECT DISTINCT mi.media_title_id AS media_title_id,
                    pt.remote_id AS remote_id, pt.library_type AS library_type,
                    pt.remote_library_id AS remote_library_id, mt.title_path AS title_path
               FROM media_files mf' . $hint . '
               JOIN media_items mi ON mi.id = mf.media_item_id
               LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
               LEFT JOIN mediaserver_titles pt ON pt.media_title_id = mi.media_title_id
                     AND pt.connection_id = :cid AND pt.service = \'plex\'
              WHERE mf.deleted_at IS NULL AND (' . $scope->sql . ')',
            'FROM media_files mf\' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT . \'',
            $files,
            $filesIndex,
        ];

        yield 'MediaServerTargetRepository hasLiveFilesAddedSince' => [
            $root . 'MediaServer/Repositories/MediaServerTargetRepository.php',
            'SELECT 1 AS hit FROM media_files' . $hint
                . ' WHERE deleted_at IS NULL AND created_at > :since AND (' . $one->sql . ')',
            '\'SELECT 1 AS hit FROM media_files\' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT',
            $files,
            $filesIndex,
        ];

        // The growth chart counts titles, so each row seeks its item by primary key.
        yield 'FolderGrowthRepository fetchFolderGrowth' => [
            $root . 'Web/Repositories/FolderGrowthRepository.php',
            'SELECT mf.file_size, mf.created_at, mf.deleted_at, mi.media_title_id'
                . ' FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id'
                . ' WHERE (' . $one->sql . ')',
            '\'SELECT mf.file_size, mf.created_at, mf.deleted_at, mi.media_title_id'
                . ' FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id'
                . ' WHERE (\' . $scope->sql . \')\'',
            $files,
            $filesIndex,
        ];

        yield 'FolderGrowthRepository fetchFolderGrowth by file date' => [
            $root . 'Web/Repositories/FolderGrowthRepository.php',
            'SELECT mf.file_size, mf.created_at, mf.deleted_at, mf.file_mtime, mi.media_title_id,'
                . ' CASE WHEN mf.deleted_at IS NULL THEN NULL ELSE mf.media_item_id END AS replaced_item_id,'
                . ' CASE WHEN mf.deleted_at IS NULL THEN NULL ELSE mf.file_extension END AS replaced_extension'
                . ' FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id'
                . ' WHERE (' . $one->sql . ')',
            '\'SELECT mf.file_size, mf.created_at, mf.deleted_at, mf.file_mtime, mi.media_title_id,'
                . ' CASE WHEN mf.deleted_at IS NULL THEN NULL ELSE mf.media_item_id END AS replaced_item_id,'
                . ' CASE WHEN mf.deleted_at IS NULL THEN NULL ELSE mf.file_extension END AS replaced_extension'
                . ' FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id'
                . ' WHERE (\' . $scope->sql . \')\'',
            $files,
            $filesIndex,
        ];

        // The successor read seeks by item, so its cost follows the folder's deleted rows.
        yield 'FolderGrowthRepository fetchFolderGrowth successors' => [
            $root . 'Web/Repositories/FolderGrowthRepository.php',
            'SELECT media_item_id, file_extension, created_at, file_mtime FROM media_files'
                . ' WHERE media_item_id IN (:item1, :item2) AND (' . $one->sql . ')',
            '\'SELECT media_item_id, file_extension, created_at, file_mtime FROM media_files'
                . ' WHERE media_item_id IN (\' . $in->sql . \') AND (\' . $scope->sql . \')\'',
            $files,
            'idx_media_files_media_item_id',
        ];

        yield 'MediaDetailRepository pathExistsInDatabase files probe' => [
            $root . 'Web/Repositories/MediaDetailRepository.php',
            'SELECT 1 AS hit FROM media_files' . $hint . ' WHERE deleted_at IS NULL AND (' . $one->sql . ')',
            '\'SELECT 1 AS hit FROM media_files\' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT'
                . ' . \' WHERE deleted_at IS NULL AND (%s)\'',
            $files,
            $filesIndex,
        ];

        //  media_titles
        // Same blindness, a smaller table: idx_media_titles_title_path is BINARY
        // too.

        // This one joins down to media_files to keep the "a live file must exist"
        // requirement the old single-statement form imposed, and that join is
        // exactly why it needs TITLE_SCOPE_INDEX_HINT: unhinted, the planner
        // drives from the 137k-row side and joins UP to test the title path
        // (about 21 ms vs 0.01 ms).
        $titleHint = PathScopeCondition::TITLE_SCOPE_INDEX_HINT;

        yield 'MediaDetailRepository pathExistsInDatabase titles probe' => [
            $root . 'Web/Repositories/MediaDetailRepository.php',
            'SELECT 1 AS hit FROM media_titles mt' . $titleHint
                . ' JOIN media_items mi ON mi.media_title_id = mt.id'
                . ' JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL'
                . ' WHERE (' . $titleScope->sql . ')',
            '\'SELECT 1 AS hit FROM media_titles mt\' . PathScopeCondition::TITLE_SCOPE_INDEX_HINT',
            $titles,
            $titlesIndex,
        ];

        yield 'MediaManagerSatelliteRepository queryTitles directory prefix' => [
            $root . 'MediaManager/Repositories/MediaManagerSatelliteRepository.php',
            'SELECT mt.id, mt.title_path FROM media_titles mt WHERE (' . $titleScope->sql . ')',
            'PathScopeCondition::chunks([$directoryPrefix], [], PathScopeColumn::TitlePath)[0] ?? null',
            $titles,
            $titlesIndex,
        ];

        // The query-mode tasks' --dir, --include-path and --exclude-path filter.
        // LiveFileQuery::select() takes the predicate from QueryPathFilter (bound
        // half-open ranges via PathScopeCondition::directoryFragment) with the hint,
        // gated on an include scope existing, and puts the hint after
        // `FROM media_files mf`. A folder run asks the track table about each file.
        // The shared caller allocator is the point: the task binds values of its own
        // from the same allocator, so the names cannot collide.
        $taskAllocator = new SqlPlaceholderAllocator();
        $include = PathScopeCondition::directoryFragment('/media/Movies', $taskAllocator);
        $exclude = PathScopeCondition::directoryFragment('/media/Movies/Trash', $taskAllocator);
        self::assertNotNull($include);
        self::assertNotNull($exclude);
        $taskFilter = '(' . $include->sql . ') AND NOT ' . $exclude->sql;

        yield 'query-mode task path filter (LiveFileQuery, a track condition)' => [
            $root . 'Tasks/Facts/LiveFileQuery.php',
            'SELECT mf.file_path FROM media_files mf' . $hint
                . ' WHERE mf.deleted_at IS NULL AND (' . $taskFilter . ')'
                . ' AND (EXISTS (SELECT 1 FROM mediainfo_text_tracks mt WHERE mt.media_file_id = mf.id'
                . " AND (UPPER(mt.format) = 'WEBVTT'))) ORDER BY mf.file_path",
            'FROM media_files mf{$hint}',
            $files,
            $filesIndex,
        ];
    }

    #[DataProvider('statementProvider')]
    public function testScopedStatementNeverScansItsPathTable(
        string $sourceFile,
        string $sql,
        string $needle,
        string $table,
        string $index,
    ): void {
        $source = file_get_contents($sourceFile);
        $this->assertNotFalse($source, 'source file must be readable: ' . $sourceFile);
        $this->assertStringContainsString(
            self::normalize($needle),
            self::normalize($source),
            'the tested statement must still be built this way in ' . basename($sourceFile)
            . ' — update this test whenever the statement changes',
        );

        $plan = $this->explain($sql);

        $this->assertDoesNotMatchRegularExpression(
            '/\bSCAN (TABLE )?' . preg_quote($table, '/') . '\b/',
            $plan,
            'the scoped statement must seek ' . $table . ', not scan it. Plan was: ' . $plan
            . ' — a scan means the path predicate went back to LIKE/COLLATE (or wrapped the '
            . 'column in REPLACE()) and the planner refused every path index.',
        );
        $this->assertStringContainsString(
            $index,
            $plan,
            'the scoped statement must seek ' . $table . ' through the path b-tree. Plan was: ' . $plan
            . '. Leading with another index instead walks every row it holds and applies the '
            . 'path predicate as a filter, which took seconds on the reference library however small '
            . 'the scope was.',
        );
    }

    /** The growth chart reads every row of a folder, so its title lookup is one seek by primary key for each. */
    public function testTheGrowthChartSeeksEachItemByPrimaryKey(): void
    {
        $scope = PathScopeCondition::chunks(['/media/Movies'], [])[0];

        $plan = $this->explain(
            'SELECT mf.file_size, mf.created_at, mf.deleted_at, mi.media_title_id'
                . ' FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id'
                . ' WHERE (' . $scope->sql . ')',
        );

        $this->assertStringContainsString('SEARCH mi USING INTEGER PRIMARY KEY', $plan);
    }

    /**
     * The hint is a hard constraint, so it must never reach a query that has no
     * scope to seek with. An ALL-scope population run must be free to pick its
     * own plan.
     */
    public function testTheIndexHintIsOnlyEmittedAlongsideAScope(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/../src/MediaInfo/Database/MediaInfoRepository.php');
        $this->assertNotFalse($source);

        preg_match_all('/LIVE_SCOPE_INDEX_HINT/', $source, $uses);
        $this->assertCount(
            5,
            $uses[0],
            'all five live-scope statements (and only those) may name the hint — a sixth use '
            . 'needs its own plan-test entry proving the hint is gated on a non-null scope',
        );

        $this->assertStringContainsString(
            'PathScopeCondition::LIVE_SCOPE_INDEX_HINT;',
            $source,
            'the hint must be assigned inside the `$scope !== null` branch, never inlined '
            . 'unconditionally into the FROM clause',
        );
    }

    /**
     * The folder lookup inlines the hint into its statement rather than gating it
     * on a `$scope !== null` branch, so what keeps the hard constraint off a
     * scope-less query there is the empty-scope early return. Without it, an empty
     * folder list would build `WHERE deleted_at IS NULL AND ()` under a forced
     * index. A statement that cannot even prepare.
     */
    public function testTheFolderLookupCannotReachItsStatementWithoutAScope(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/../src/Library/Files/MediaFileScopeRepository.php');
        $this->assertNotFalse($source);

        $this->assertStringContainsString(
            self::normalize('$scopeChunks = PathScopeCondition::chunks($folderPaths, []); if ($scopeChunks === []) { return true; }'),
            self::normalize($source),
            'streamLiveFilesByFolderPaths() must return early on an empty scope, before building '
            . 'its INDEXED BY statement',
        );
    }

    /**
     * Every query-mode task builds its query through LiveFileQuery::select(), which must
     * interpolate the clause's hint right after its `media_files` alias. Without it a
     * discovery query reverts to the 142 ms walk-every-live-row plan whenever a --dir
     * scope is set.
     */
    public function testLiveFileQueryInterpolatesThePathFilterHint(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/../src/Tasks/Facts/LiveFileQuery.php');
        $this->assertNotFalse($source);
        $this->assertStringContainsString('FROM media_files mf{$hint}', $source);
        $this->assertStringContainsString('$hint = $pathFilter === null ? \'\' : $pathFilter->mediaFilesIndexHint;', $source);
    }

    /**
     * The task tests all mock QueryPathFilter, and the provider entries above
     * rebuild the tasks' SQL by hand. So without this, no test ever pushes a
     * REAL filter through a REAL task's getSearchQuery() and prepares the
     * result. That composition is where a placeholder collision would live: the
     * task binds its extension list and target-extension exclusion from the same
     * allocator the filter draws from, and if the filter ever restarted its own
     * numbering, a later binding would silently overwrite an earlier one.
     */
    public function testARealTaskComposedWithARealPathFilterPreparesAndSeeks(): void
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('getIncludeExtensions')->willReturn(['mkv', 'avi']);
        $masterOptions->method('getDirectories')->willReturn(['/media/Movies']);
        $masterOptions->method('getIncludePaths')->willReturn([]);
        $masterOptions->method('getExcludePaths')->willReturn(['/media/Movies/Trash']);

        $task = new ConvertToMp4(
            $config,
            $this->silentLogger(),
            self::createStub(ResultHandler::class),
            self::createStub(FfmpegProcessor::class),
            self::createStub(MediaInfoService::class),
            new LiveFileQuery($masterOptions, new QueryPathFilter()),
            self::createStub(DurationToleranceValidator::class),
            new TaskRunOptions(),
        );

        $query = $task->getSearchQuery();
        $this->assertNotNull($query);

        // 2 source extension + 1 target-exclusion + 2 include_extensions + 3 folder-scope
        // bindings, all distinct. Excluded Paths are FileFilter's. One shared allocator.
        $this->assertCount(8, $query->bindings);
        $this->assertArrayHasKey(':v8', $query->bindings, 'numbering must be continuous across task and filter');

        $plan = $this->explain($query->sql);
        $this->assertDoesNotMatchRegularExpression('/\bSCAN (TABLE )?media_files\b/', $plan, 'plan was: ' . $plan);
        $this->assertStringContainsString('idx_media_files_path_range', $plan, 'plan was: ' . $plan);
    }

    /**
     * A run of more folders than a chain of conditions holds passes them as one bound list, and
     * each folder still seeks the path index rather than the run reading every file.
     */
    public function testAFolderListSeeksThePathIndexForEachFolder(): void
    {
        $folders = array_map(static fn(int $index): string => sprintf('/media/Series/Show %04d', $index), range(1, QueryPathFilter::LIST_FROM + 1));
        $query = (new LiveFileQuery(RunOptionsFactory::with(['directories' => $folders]), new QueryPathFilter()))
            ->select(SqlFragment::raw('1 = 1'), new SqlPlaceholderAllocator());

        $this->assertCount(1, $query->bindings, 'the folders are one bound list');
        $plan = $this->explain($query->sql);
        $this->assertDoesNotMatchRegularExpression('/\bSCAN (TABLE )?(media_files|listed)\b(?! USING)/', $plan, 'plan was: ' . $plan);
        $this->assertStringContainsString('idx_media_files_path_range', $plan, 'plan was: ' . $plan);
    }

    /**
     * The start offset tasks' condition asks each file of a folder run about its track
     * delays, and the run seeks `media_files` through the path b-tree with the start bound once.
     */
    public function testTheStartConditionsComposedWithAPathFilterSeek(): void
    {
        $liveFileQuery = new LiveFileQuery(
            RunOptionsFactory::with(['directories' => ['/media/Movies'], 'exclude_paths' => ['/media/Movies/Trash']]),
            new QueryPathFilter(),
        );
        $audio = new SqlPlaceholderAllocator();
        $video = new SqlPlaceholderAllocator();

        foreach ([
            $liveFileQuery->select($liveFileQuery->audioMayStartAt(0.1, $audio), $audio),
            $liveFileQuery->select($liveFileQuery->videoMayStartAt(0.1, $video), $video),
        ] as $query) {
            // 1 start + 3 folder-scope bindings from one allocator.
            $this->assertCount(4, $query->bindings);
            $this->assertArrayHasKey(':v4', $query->bindings, 'numbering must be continuous across the start and the filter');

            $plan = $this->explain($query->sql);
            $this->assertDoesNotMatchRegularExpression('/\bSCAN (TABLE )?(media_files|mf)\b/', $plan, 'plan was: ' . $plan);
            $this->assertStringContainsString('idx_media_files_path_range', $plan, 'plan was: ' . $plan);
        }
    }

    /**
     * Every task that defaults to query mode, run on a folder with its own defaults, answers
     * a query that prepares on the real schema, passes the validator and seeks `media_files`
     * through the path b-tree. A folder run uses the query since BatchFileDiscoverer
     * stopped walking named folders for it, so a new query-mode task is covered here unlisted.
     */
    public function testEveryQueryModeTaskSeeksThePathIndexOnAFolderRun(): void
    {
        $classes = self::queryModeTaskClasses();
        self::assertGreaterThanOrEqual(25, count($classes), 'the scan of src/Tasks/User must find the query-mode tasks');

        $faults = [];
        foreach ($classes as $class) {
            $fault = $this->folderRunFault($this->folderRunTask($class, '/media/Movies'));
            if ($fault !== null) {
                $faults[] = $class . ': ' . $fault;
            }
        }

        self::assertSame([], $faults);
    }

    /** What keeps a task's folder run off the path index, or null when it seeks it. */
    private function folderRunFault(ProcessorInterface $task): ?string
    {
        if ($task->getDefaultSearchMode() !== SearchMode::QUERY) {
            return 'it defaults to ' . $task->getDefaultSearchMode() . ' mode';
        }
        $query = $task->getSearchQuery();
        if ($query === null) {
            return 'it answers no query, so a folder run walks the disk';
        }
        if (SearchQueryValidator::validate($query->sql)->isFailure()) {
            return 'the search query validator refuses its query';
        }
        preg_match_all('/(?<![\w:]):[A-Za-z_]\w*/', $query->sql, $named);
        $bound = array_keys($query->bindings);
        sort($bound);
        $names = array_values(array_unique($named[0]));
        sort($names);
        if ($bound !== $names) {
            return 'its SQL names ' . implode(', ', $names) . ' and it binds ' . implode(', ', $bound);
        }
        if (!str_contains($query->sql, PathScopeCondition::LIVE_SCOPE_INDEX_HINT)
            || !in_array(['/media/Movies/', SQLITE3_TEXT], $query->bindings, true)) {
            return 'its query does not bind the folder as a range under the path index hint';
        }
        // An empty schema has no statistics, so a join that sorts may still walk the path
        // index here. It must never reach media_files through another index or none.
        $plan = $this->explain($query->sql);
        if (preg_match('/\bSCAN (TABLE )?(media_files|mf)\b(?! USING INDEX idx_media_files_path_range\b)/', $plan) === 1
            || !str_contains($plan, 'idx_media_files_path_range')) {
            return 'its folder run does not go through the path index. Plan was: ' . $plan;
        }

        return null;
    }

    /**
     * The task classes under src/Tasks/User that name `SearchMode::QUERY`.
     *
     * @return list<class-string<ProcessorInterface>>
     */
    private static function queryModeTaskClasses(): array
    {
        $root = dirname(__DIR__, 4) . '/src/Tasks/User';
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            if (!str_contains((string) file_get_contents($file->getPathname()), 'SearchMode::QUERY')) {
                continue;
            }
            $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', $root)) + 1, -4);
            $class = 'App\\Tasks\\User\\' . str_replace('/', '\\', $relative);
            self::assertTrue(is_subclass_of($class, ProcessorInterface::class), $class);
            /** @var class-string<ProcessorInterface> $class */
            $classes[] = $class;
        }
        sort($classes);

        return $classes;
    }

    /**
     * The task built for a run on `$folder` with its `#[Task]` defaults, as the run applies them,
     * and a stub for each service its search query does not read.
     *
     * @param class-string<ProcessorInterface> $class
     */
    private function folderRunTask(string $class, string $folder): ProcessorInterface
    {
        $reflection = new \ReflectionClass($class);
        $defaults = [];
        foreach ($reflection->getAttributes(Task::class) as $attribute) {
            foreach ($attribute->newInstance()->defaults as $key => $value) {
                $defaults[(string) $key] = $value;
            }
        }
        // Every default goes in, as a run hands them over, and RunOptions keeps the run options among them.
        $runOptions = new \App\Config\Cli\RunOptions([]);
        $runOptions->setScriptDefaults([...$defaults, 'directories' => [$folder]]);
        foreach (['include' => $runOptions->getIncludeExtensions(), 'exclude' => $runOptions->getExcludeExtensions()] as $list => $extensions) {
            $expanded = ExtensionListParser::parse(implode(',', $extensions), ExtensionGroupDefaults::BUILT_IN_GROUPS);
            $list === 'include' ? $runOptions->replaceIncludeExtensions($expanded) : $runOptions->replaceExcludeExtensions($expanded);
        }
        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($defaults);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $languages = new LanguageUtils();
        $services = [
            Config::class => $config,
            RunOptions::class => $runOptions,
            TaskRunOptions::class => $taskRunOptions,
            QueryPathFilter::class => new QueryPathFilter(),
            LiveFileQuery::class => new LiveFileQuery($runOptions, new QueryPathFilter()),
            LanguageUtils::class => $languages,
            LanguageMatcher::class => new LanguageMatcher($languages),
        ];
        // The duplicate finders name the extensions of a copy through the library's groups, so their
        // search reads the built-in groups as a fresh install does.
        $groups = self::createStub(ExtensionGroupService::class);
        $groups->method('getMergedGroups')->willReturn(ExtensionGroupDefaults::BUILT_IN_GROUPS);
        $services[LibraryLookups::class] = self::libraryLookups(extensionGroupService: $groups);
        $services[VideoCopies::class] = new VideoCopies(self::createStub(VideoCopyRepository::class), $services[LibraryLookups::class]);

        $arguments = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type, $class . ' takes $' . $parameter->getName() . ' without a single class type');
            /** @var class-string $name */
            $name = $type->getName();
            $arguments[] = $services[$name] ?? ((new \ReflectionClass($name))->isFinal()
                ? (new \ReflectionClass($name))->newInstanceWithoutConstructor()
                : self::createStub($name));
        }
        $task = $reflection->newInstanceArgs($arguments);
        self::assertInstanceOf(ProcessorInterface::class, $task);

        return $task;
    }

    /** The scoped duplicate-live-path statement, built the way the repository builds it. */
    private static function dedupeStatement(string $valueRows): string
    {
        return 'WITH ' . PathScopeCondition::SCOPE_CTE . '(lo, hi, eq) AS (VALUES ' . $valueRows . ')'
            . ' SELECT mf.file_path FROM ' . PathScopeCondition::SCOPE_CTE
            . ' CROSS JOIN media_files mf' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
            . ' WHERE mf.deleted_at IS NULL AND ' . PathScopeCondition::matchesScopeRow('mf.file_path')
            . ' GROUP BY mf.file_path HAVING COUNT(DISTINCT mf.id) > 1';
    }

    /** The OR-list form the dedupe statement used to have, at any scope size. */
    private static function dedupeOrListStatement(string $scopeSql): string
    {
        return 'SELECT file_path FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
            . ' WHERE deleted_at IS NULL AND (' . $scopeSql . ')'
            . ' GROUP BY file_path HAVING COUNT(*) > 1';
    }

    /**
     * A scope of $n distinct directories. One full production chunk at $n = the chunk max.
     *
     * @return list<string>
     */
    private static function directoryScope(int $n): array
    {
        return array_map(static fn(int $i): string => '/media/Movies/d' . $i, range(1, $n));
    }

    /**
     * The dedupe statement at the size a real scan actually hands it.
     *
     * Every other entry in the provider is proved by a three-directory fixture,
     * because for those the scope is a plain filter and SQLite plans it the same
     * way at any width. This one is different, and the difference is a cliff:
     * `GROUP BY file_path` groups by the index's own column with the index's own
     * collation, so SQLite can drop the temp B-tree by walking
     * idx_media_files_path_range in order. And past roughly six OR-branches it
     * decides that is cheaper than the MULTI-INDEX OR seek. The scope stops being
     * a lookup and becomes a filter applied to every live row, at rows ×
     * branches: 3803 ms per 200-entry chunk against a large copy,
     * versus 18 ms for the form asserted here.
     *
     * A full scan scopes itself by one directory per distinct folder, so this ran
     * once per 200 folders of the library on every scan.
     */
    public function testTheDedupeStatementSeeksAtAProductionSizedChunk(): void
    {
        $chunks = PathScopeCondition::valueRowChunks(
            self::directoryScope(SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES),
            [],
        );
        $this->assertCount(1, $chunks, 'a chunk-max scope must still be exactly one chunk');

        $plan = $this->explain(self::dedupeStatement($chunks[0]->sql));

        $this->assertDoesNotMatchRegularExpression(
            '/\bSCAN (TABLE )?media_files\b/',
            $plan,
            'the dedupe statement must seek media_files at a full chunk, not scan it. Plan was: ' . $plan,
        );
        $this->assertStringContainsString('SEARCH mf USING INDEX idx_media_files_path_range', $plan, $plan);
    }

    /**
     * The regression itself, and the reason the old guard never caught it: the
     * OR-list form seeks at the three-entry fixture this test file uses
     * everywhere else, and scans at the width production runs. Both halves are
     * asserted, because only the pair proves the fixture. Not the statement.
     * was what kept the original entry green.
     */
    public function testTheOrListFormScansOnlyOnceTheChunkIsProductionSized(): void
    {
        $small = PathScopeCondition::chunks(['/media/Movies', '/media/TV'], ['/media/one.mkv']);
        $smallPlan = $this->explain(self::dedupeOrListStatement($small[0]->sql));
        $this->assertDoesNotMatchRegularExpression(
            '/\bSCAN (TABLE )?media_files\b/',
            $smallPlan,
            'the OR-list form DOES seek at a three-entry scope — that is exactly why the old '
            . 'provider entry passed while production scanned. Plan was: ' . $smallPlan,
        );

        $full = PathScopeCondition::chunks(
            self::directoryScope(SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES),
            [],
        );
        $fullPlan = $this->explain(self::dedupeOrListStatement($full[0]->sql));
        $this->assertMatchesRegularExpression(
            '/\bSCAN (TABLE )?media_files\b/',
            $fullPlan,
            'the OR-list form is expected to scan at a full chunk — if it no longer does, SQLite '
            . 'changed the heuristic this whole fix exists for and the guard needs revisiting. '
            . 'Plan was: ' . $fullPlan,
        );
    }

    /**
     * Joining the scope in changed what a group counts, and this proves the
     * statement compensates.
     *
     * The OR-list form visited each row once however many branches matched it.
     * The join emits it once per matching scope row, and a scan's scope is nested
     * by construction. A library root plus the subdirectories that changed under
     * it. So a single-copy file routinely matches two entries. Counting join
     * matches instead of rows reports it as a duplicate.
     *
     * Executed, not explained: this is the one property of the rewrite that a
     * query plan cannot show. Nothing would actually be deleted (see
     * {@see \Tests\Unit\Library\Files\MediaFileRepositoryDedupeTest::testASingleCopyUnderTwoOverlappingScopeEntriesIsNotDeduped()}),
     * so the cost is three wasted round-trips per false positive. Invisible
     * except as scan time, which is exactly the kind of thing that goes unnoticed.
     */
    public function testTheDedupeStatementCountsRowsNotJoinMatches(): void
    {
        $inserted = $this->db->exec(
            "INSERT INTO media_files"
            // No library_id: it carries a FK to `libraries`, and this fixture has none.
            . " (file_path, filename, file_extension, file_size, file_mtime, created_at)"
            . " VALUES ('/media/Movies/Season 01/only-copy.mkv', 'only-copy.mkv', 'mkv', 1, 1,"
            . " '2026-01-01 00:00:00')",
        );
        // Every column above is NOT NULL; a silent insert failure would leave the
        // table empty and make BOTH halves of this test pass for the wrong reason.
        $this->assertTrue($inserted, 'seed insert failed: ' . $this->db->lastErrorMsg());
        $this->assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_files'));

        // Overlapping entries: the file lies under both.
        $chunks = PathScopeCondition::valueRowChunks(['/media/Movies', '/media/Movies/Season 01'], []);
        $this->assertCount(1, $chunks);

        $this->assertSame(
            [],
            $this->pathsFrom(self::dedupeStatement($chunks[0]->sql), $chunks[0]->bindings),
            'one live row is one row, however many scope entries cover it',
        );

        $countingMatches = str_replace(
            'COUNT(DISTINCT mf.id)',
            'COUNT(*)',
            self::dedupeStatement($chunks[0]->sql),
        );
        $this->assertSame(
            ['/media/Movies/Season 01/only-copy.mkv'],
            $this->pathsFrom($countingMatches, $chunks[0]->bindings),
            'counting join matches is expected to report the file as a duplicate — if it no longer '
            . 'does, this test has stopped proving the DISTINCT is load-bearing',
        );
    }

    /**
     * @param array<string, array{0: int|float|string|null, 1: int}> $bindings
     * @return list<string>
     */
    private function pathsFrom(string $sql, array $bindings): array
    {
        $stmt = $this->db->prepare($sql);
        $this->assertNotFalse($stmt, 'prepare failed: ' . $this->db->lastErrorMsg());
        foreach ($bindings as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
        $result = $stmt->execute();
        $this->assertNotFalse($result);

        $paths = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $paths[] = Cast::toString($row['file_path'] ?? '');
        }
        $result->finalize();

        return $paths;
    }

    /**
     * The GROUP BY is the whole mechanism, so pin it: strip it from the OR-list
     * form and the same 200-branch scope seeks again. Without this, a reader
     * could reasonably conclude that OR-lists are simply unusable at width. And
     * "fix" the other fifteen statements in this file, all of which measured
     * fine at a full chunk and none of which group by the scoped column.
     */
    public function testItIsTheGroupByThatCostsTheSeekNotTheBranchCount(): void
    {
        $full = PathScopeCondition::chunks(
            self::directoryScope(SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES),
            [],
        );
        $base = 'SELECT file_path FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
            . ' WHERE deleted_at IS NULL AND (' . $full[0]->sql . ')';

        $this->assertDoesNotMatchRegularExpression(
            '/\bSCAN (TABLE )?media_files\b/',
            $this->explain($base),
            'the same 200-branch scope seeks fine without a GROUP BY',
        );
        $this->assertMatchesRegularExpression(
            '/\bSCAN (TABLE )?media_files\b/',
            $this->explain($base . ' GROUP BY file_path HAVING COUNT(*) > 1'),
            'adding GROUP BY on the scoped column is what flips it',
        );
    }

    /**
     * The regression itself: put LIKE back and no path index serves the scope, so the read
     * walks every deleted row. If this ever stops failing, the test above has stopped proving
     * anything.
     */
    public function testTheLikeFormThisReplacedSeeksNoPathIndex(): void
    {
        $plan = $this->explain(
            "SELECT id FROM media_files
             WHERE deleted_at IS NOT NULL
               AND deleted_reason != :restored_reason
               AND (file_path LIKE :a OR file_path LIKE :b)",
        );

        $this->assertStringNotContainsString(
            'file_path',
            $plan,
            'the pre-fix LIKE form is expected to seek no path index. If it does, SQLite changed '
            . 'its LIKE optimization and this whole guard needs revisiting. Plan was: ' . $plan,
        );
    }

    /**
     * The servarr copy additionally carried `COLLATE NOCASE`, which rules out the
     * BINARY index outright. Even for the plain equality term.
     */
    public function testTheCollateNocaseFormThisReplacedSeeksNoPathIndex(): void
    {
        $plan = $this->explain(
            "SELECT id FROM media_files
             WHERE deleted_at IS NOT NULL
               AND (file_path = :a COLLATE NOCASE OR file_path LIKE :b COLLATE NOCASE)",
        );

        $this->assertStringNotContainsString(
            'file_path',
            $plan,
            'the pre-fix COLLATE NOCASE form is expected to seek no path index. Plan was: ' . $plan,
        );
    }

    private function explain(string $sql): string
    {
        $stmt = $this->db->prepare('EXPLAIN QUERY PLAN ' . $sql);
        $this->assertNotFalse($stmt, 'EXPLAIN prepare failed: ' . $this->db->lastErrorMsg());

        $result = $stmt->execute();
        $this->assertNotFalse($result);
        $details = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $details[] = Cast::toString($row['detail'] ?? '');
        }
        $result->finalize();

        return implode(' | ', $details);
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    private function migratedSchema(): SqliteConnection
    {
        $mainDatabase = $this->mainDatabase();

        $migrator = new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $mainDatabase,
            $this->silentLogger(),
            new RuntimeDatabase($this->silentLogger(), $this->tmpDir),
            new CacheSchema($this->silentLogger()),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        );
        $migrator->migrate();

        return $mainDatabase->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $config->method('getDbDir')->willReturn($this->tmpDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $this->silentLogger());
    }

    private function silentLogger(): LoggerInterface
    {
        return self::createStub(LoggerInterface::class);
    }
}
