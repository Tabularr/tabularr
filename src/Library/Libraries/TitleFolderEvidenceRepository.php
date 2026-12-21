<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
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
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * The facts the title folder warning reads, in `runtime.mediamanager_root_reads` and
 * `runtime.scan_tagged_subfolders`.
 *
 * The Servarr pass writes each connection's root folders and the scan writes each tagged
 * subfolder it finds, because a health check may call no service and walk no folder.
 * {@see TitleFolderEvidence} derives the verdict from these rows and the current layouts. See
 * docs/LIBRARY_SCAN_CONTRACT.md "The title folder warning records two facts".
 */
class TitleFolderEvidenceRepository
{
    /** Whether a live file sits under the subfolder, one seek on the path index. */
    private const string SQL_HOLDS_LIVE_FILE = 'SELECT 1 FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
        . ' WHERE deleted_at IS NULL AND file_path >= :lo AND file_path < :hi';

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * How many titles under a library path are a live video file of their own rather than a
     * folder, and the first of them by path, or an empty path when there is none. On a Series
     * path such a title is an episode file that sits where a series folder belongs, which
     * {@see \App\Library\Health\SeriesFilesAtTitleDepthHealthCheck} reports. Each title under
     * the path costs one seek on the file path index.
     *
     * @return Result<array{count: int, first: string}>
     */
    public function titlesThatAreVideoFiles(string $libraryPath): Result
    {
        $extensions = FileTypeService::extensionsIn(FileTypeService::CATEGORY_VIDEO);
        if ($extensions === []) {
            return Result::successWithArray(['count' => 0, 'first' => ''], 'No video extensions are known.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        [$lo, $hi] = PathNormalizer::prefixRange($libraryPath);
        $video = SqlFragment::placeholders($extensions, new SqlPlaceholderAllocator('ext'), SQLITE3_TEXT);
        $row = $this->sqliteStatementRunner->fetchOne(
            "SELECT COUNT(*) AS titles, COALESCE(MIN(mt.title_path), '') AS first
               FROM media_titles mt
              WHERE mt.title_path >= :lo AND mt.title_path < :hi
                AND EXISTS (SELECT 1 FROM media_files mf
                             WHERE mf.file_path = mt.title_path AND mf.deleted_at IS NULL
                               AND LOWER(COALESCE(mf.file_extension, '')) IN (" . $video->sql . '))',
            [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]] + $video->bindings,
            'titlesThatAreVideoFiles',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return Result::databaseFailure($row->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $value = $row->getValue() ?? [];

        return Result::successWithArray(
            ['count' => RowCast::int($value['titles'] ?? 0), 'first' => RowCast::string($value['first'] ?? null)],
            'Counted the titles that are video files under the path.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records a read of the connection's root folders. A null list is a failed read, which
     * keeps the folders of the last read and still stamps the attempt.
     *
     * @param string $itemLabel the plural of the connection's items, such as `series` or `movies`
     * @param int $titleDepth how many folders below a root folder the connection keeps a title
     * @param list<string>|null $rootFolders local paths
     * @return Result<int>
     */
    public function recordRootRead(string $connectionKey, string $name, string $itemLabel, int $titleDepth, ?array $rootFolders, string $now): Result
    {
        return $this->sqliteStatementRunner->execute(
            'INSERT INTO "runtime"."mediamanager_root_reads"
                (connection_config_key, connection_name, item_label, title_depth, root_folders_json, read_at)
             VALUES (:key, :name, :label, :depth, :roots, :now)
             ON CONFLICT(connection_config_key) DO UPDATE SET
                connection_name = excluded.connection_name,
                item_label = excluded.item_label,
                title_depth = excluded.title_depth,
                root_folders_json = CASE WHEN :keep = 1 THEN root_folders_json ELSE excluded.root_folders_json END,
                read_at = excluded.read_at',
            [
                ':key'   => [$connectionKey, SQLITE3_TEXT],
                ':name'  => [$name, SQLITE3_TEXT],
                ':label' => [$itemLabel, SQLITE3_TEXT],
                ':depth' => [$titleDepth, SQLITE3_INTEGER],
                ':roots' => [Json::encodeStored($rootFolders ?? []) ?? '[]', SQLITE3_TEXT],
                ':keep'  => [$rootFolders === null ? 1 : 0, SQLITE3_INTEGER],
                ':now'   => [$now, SQLITE3_TEXT],
            ],
            'recordRootRead',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every connection's last root folder read.
     *
     * @return Result<list<TitleFolderRootRead>>
     */
    public function rootReads(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT connection_config_key, connection_name, item_label, title_depth, root_folders_json, read_at
             FROM "runtime"."mediamanager_root_reads" ORDER BY connection_config_key',
            [],
            'rootReads',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $reads = [];
        foreach ($rows->getValue() as $row) {
            $folders = [];
            foreach (Json::decodeStoredArrayOrEmpty(RowCast::string($row['root_folders_json'] ?? '')) as $folder) {
                if (is_string($folder) && $folder !== '') {
                    $folders[] = $folder;
                }
            }
            $reads[] = new TitleFolderRootRead(
                RowCast::string($row['connection_config_key'] ?? ''),
                RowCast::string($row['connection_name'] ?? ''),
                RowCast::string($row['item_label'] ?? ''),
                RowCast::int($row['title_depth'] ?? 0),
                $folders,
                RowCast::string($row['read_at'] ?? ''),
            );
        }

        return Result::successWithArray($reads, 'Read ' . CountFormatter::withNoun(count($reads), 'root folder read', 'root folder reads') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records the tagged subfolders a scan found, one per title folder. A title folder that
     * already has a row keeps it, because the warning needs one example and every page render
     * reads each row.
     *
     * @param list<string> $subfolders
     * @return Result<int>
     */
    public function noteTaggedSubfolders(array $subfolders, string $now): Result
    {
        $written = 0;
        foreach ($subfolders as $subfolder) {
            $path = PathNormalizer::normalize($subfolder);
            $titleFolder = substr($path, 0, (int) strrpos($path, '/'));
            [$lo, $hi] = PathNormalizer::prefixRange($titleFolder);
            // A row deeper in the title folder is another title folder's, so only a direct
            // child counts. The cut is in bytes, which the BLOB casts keep for any name.
            $result = $this->sqliteStatementRunner->execute(
                'INSERT INTO "runtime"."scan_tagged_subfolders" (subfolder_path, noted_at)
                 SELECT :path, :now WHERE NOT EXISTS (
                     SELECT 1 FROM "runtime"."scan_tagged_subfolders"
                     WHERE subfolder_path >= :lo AND subfolder_path < :hi
                       AND instr(substr(CAST(subfolder_path AS BLOB), :cut), CAST(\'/\' AS BLOB)) = 0
                 )',
                [
                    ':path' => [$path, SQLITE3_TEXT],
                    ':now'  => [$now, SQLITE3_TEXT],
                    ':lo'   => [$lo, SQLITE3_TEXT],
                    ':hi'   => [$hi, SQLITE3_TEXT],
                    ':cut'  => [strlen($lo) + 1, SQLITE3_INTEGER],
                ],
                'noteTaggedSubfolders',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $written++;
        }

        return Result::successWithInt($written, 'Noted ' . CountFormatter::withNoun($written, 'tagged subfolder', 'tagged subfolders') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The noted subfolders that still hold a live file. The table holds one row per title
     * folder that holds tagged subfolders, so each costs one seek.
     *
     * @return Result<list<string>>
     */
    public function liveTaggedSubfolders(): Result
    {
        $split = $this->splitTaggedSubfolders();
        if ($split->isFailure()) {
            return Result::databaseFailure($split->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($split->getValue()[0], 'Read the live tagged subfolders.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes each noted subfolder that no longer holds a live file.
     *
     * @return Result<int> how many were removed
     */
    public function pruneTaggedSubfolders(): Result
    {
        $split = $this->splitTaggedSubfolders();
        if ($split->isFailure()) {
            return Result::databaseFailure($split->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $removed = 0;
        foreach ($split->getValue()[1] as $subfolder) {
            $result = $this->sqliteStatementRunner->execute(
                'DELETE FROM "runtime"."scan_tagged_subfolders" WHERE subfolder_path = :path',
                [':path' => [$subfolder, SQLITE3_TEXT]],
                'pruneTaggedSubfolders',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $removed++;
        }

        return Result::successWithInt($removed, 'Removed ' . CountFormatter::withNoun($removed, 'tagged subfolder', 'tagged subfolders') . ' with no live file.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The noted subfolders, split into those holding a live file and those holding none.
     *
     * @return Result<array{0: list<string>, 1: list<string>}>
     */
    private function splitTaggedSubfolders(): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT subfolder_path FROM "runtime"."scan_tagged_subfolders" ORDER BY subfolder_path',
            [],
            'taggedSubfolders',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $live = [];
        $empty = [];
        foreach ($rows->getValue() as $row) {
            $path = RowCast::string($row['subfolder_path'] ?? '');
            [$lo, $hi] = PathNormalizer::prefixRange($path);
            $holds = $this->sqliteStatementRunner->fetchOne(
                self::SQL_HOLDS_LIVE_FILE,
                [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
                'taggedSubfolderHoldsLiveFile',
                LogCategory::forClass(self::class),
            );
            if ($holds->isFailure()) {
                return Result::databaseFailure($holds->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            if ($holds->getValue() === null) {
                $empty[] = $path;
            } else {
                $live[] = $path;
            }
        }

        return Result::successWithArray([$live, $empty], 'Split the tagged subfolders.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
