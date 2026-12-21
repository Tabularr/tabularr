<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * Reads the names directly under a library path that hold live indexed files, and the folders
 * below it that hold live media.
 *
 * {@see namesUnder()} seeks the path index once per name rather than reading every file under
 * the path, by jumping past each folder's subtree to the next name. On a copy of the live
 * library the music path's 740 folders over 63,400 files took about 6 ms this way, against
 * about 80 ms for a `DISTINCT` over every file, which the planner runs through the `deleted_at`
 * index. {@see mediaDirectoriesUnder()} needs every folder and reads them all through the path
 * index, 4,600 of them in about 30 ms.
 */
class TopLevelFolderRepository
{
    /** The first live path from `:from` on. */
    private const string SQL_FROM = 'SELECT file_path FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
        . ' WHERE deleted_at IS NULL AND file_path >= :from AND file_path < :hi ORDER BY file_path';

    /** The first live path after `:from`. */
    private const string SQL_AFTER = 'SELECT file_path FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
        . ' WHERE deleted_at IS NULL AND file_path > :from AND file_path < :hi ORDER BY file_path';

    /**
     * Each folder holding a live media file under the range. The expression is the one the
     * generated `directory` column holds, without its NOCASE collation, so two folders whose
     * names differ only in letter case stay two.
     */
    private const string SQL_MEDIA_DIRECTORIES = 'SELECT DISTINCT substr(file_path, 1, length(file_path) - length(filename) - 1) AS directory'
        . ' FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
        . ' WHERE deleted_at IS NULL AND file_path >= :lo AND file_path < :hi AND lower(file_extension) IN (%s)';

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * The folders directly under `$root` that hold a live file, and the live files directly
     * in it, each in stored path order.
     *
     * @return Result<array{folders: list<string>, files: list<string>}>
     */
    public function namesUnder(string $root): Result
    {
        if (PathNormalizer::isBlank($root)) {
            return Result::invalidArgumentFailure('namesUnder requires a library path.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        [$lo, $hi] = PathNormalizer::prefixRange($root);
        $folders = [];
        $files = [];
        $cursor = $lo;
        $sql = self::SQL_FROM;
        while (true) {
            $row = $this->sqliteStatementRunner->fetchOne(
                $sql,
                [':from' => [$cursor, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
                'namesUnder',
                LogCategory::forClass(self::class),
            );
            if ($row->isFailure()) {
                return Result::databaseFailure($row->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $value = $row->getValue();
            if ($value === null) {
                break;
            }

            $filePath = RowCast::string($value['file_path'] ?? '');
            $rest = substr($filePath, strlen($lo));
            $slash = strpos($rest, '/');
            if ($slash === false) {
                $files[] = $rest;
                $cursor = $filePath;
                $sql = self::SQL_AFTER;
                continue;
            }

            $folder = substr($rest, 0, $slash);
            $folders[] = $folder;
            // Past every path under this folder, by the reasoning of prefixRange().
            $cursor = $lo . $folder . '0';
            $sql = self::SQL_FROM;
        }

        return Result::successWithArray(
            ['folders' => $folders, 'files' => $files],
            'Read ' . CountFormatter::withNoun(count($folders), 'folder', 'folders') . ' and ' . CountFormatter::withNoun(count($files), 'file', 'files') . ' under ' . $root . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every folder under `$root` that holds a live file with a primary media extension,
     * relative to `$root` with forward slashes, where '' is `$root` itself.
     *
     * @return Result<list<string>>
     */
    public function mediaDirectoriesUnder(string $root): Result
    {
        if (PathNormalizer::isBlank($root)) {
            return Result::invalidArgumentFailure('mediaDirectoriesUnder requires a library path.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        [$lo, $hi] = PathNormalizer::prefixRange($root);
        $bindings = [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]];
        $placeholders = [];
        foreach (FileTypeService::primaryMediaExtensions() as $index => $extension) {
            $placeholders[] = ':e' . $index;
            $bindings[':e' . $index] = [$extension, SQLITE3_TEXT];
        }

        /* sql-identifier: the :e0.. placeholder names built above, one per extension, each bound */
        $rows = $this->sqliteStatementRunner->fetchAll(
            sprintf(self::SQL_MEDIA_DIRECTORIES, implode(', ', $placeholders)),
            $bindings,
            'mediaDirectoriesUnder',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $directories = [];
        foreach ($rows->getValue() as $row) {
            $directory = RowCast::string($row['directory'] ?? '');
            $directories[] = strlen($directory) < strlen($lo) ? '' : substr($directory, strlen($lo));
        }

        return Result::successWithArray(
            $directories,
            'Read ' . CountFormatter::withNoun(count($directories), 'media folder', 'media folders') . ' under ' . $root . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
