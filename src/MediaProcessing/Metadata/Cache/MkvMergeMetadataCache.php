<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata\Cache;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\MediaProcessing\Pipeline\Contracts\DatabaseInterface;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

class MkvMergeMetadataCache implements DatabaseInterface
{
    /**
     * The fields {@see update()} accepts, each with the column it writes. Only these names reach
     * the SQL, as identifiers this class spells.
     */
    private const array JSON_UPDATE_FIELDS = [
        'modified' => 'modified',
        'filesize' => 'filesize',
        'json' => 'payload_json',
    ];

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private string $tableName = 'cache_mkvmerge_entries';

    /**
     * {@see $tableName}, quoted once at open time and interpolated everywhere below.
     *
     * The name is fixed in this class and quotes as an SQL identifier.
     */
    private readonly SqlIdentifier $quotedTable;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger);
        $this->quotedTable = SqlIdentifier::quote($this->tableName);
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @param string $json
     * @return Result<int>
     */
    public function add(TaskRunFile $taskRunFile, string $json): Result
    {
        if (!file_exists(WindowsLongPath::forPhp($taskRunFile->getRealPath()))) {
            return Result::fileNotFoundFailure('Cannot add file to ' . LogText::name($this->tableName) . '. File does not exist.');
        }

        if (!$json) {
            return Result::invalidArgumentFailure('JSON string cannot be empty.', LogLevel::Error);
        }

        $modifiedAtSeconds = $taskRunFile->getModifiedTime();
        $fileSize = $taskRunFile->getFileSize();

        $existsResult = $this->exists($taskRunFile);
        if ($existsResult->isFailure()) {
            return Result::databaseFailure('add: exists check failed: ' . $existsResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        if ($existsResult->getValue()) {
            $updateResult = $this->update($taskRunFile, ['modified' => $modifiedAtSeconds, 'filesize' => $fileSize, 'json' => $json]);
            if ($updateResult->isFailure()) {
                return Result::databaseFailure('add: update failed: ' . $updateResult->getMessage())->withCategory(LogCategory::forClass(self::class));
            }

            return $this->resolveRowIdByPath($taskRunFile);
        }

        $stmt = $this->db->prepare(/** @lang SQLite */ "
                INSERT OR REPLACE INTO runtime.{$this->quotedTable} (path, modified, filesize, payload_json)
                VALUES (:path, :modified, :filesize, :json)
            ");
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'add prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':path', $taskRunFile->getRealPath(), SQLITE3_TEXT);
        $stmt->bindValue(':modified', $modifiedAtSeconds, SQLITE3_INTEGER);
        $stmt->bindValue(':filesize', $fileSize, SQLITE3_INTEGER);
        $stmt->bindValue(':json', $json, SQLITE3_TEXT);

        if ($this->executeWithRetry($stmt, 'add') === false) {
            return Result::databaseFailure('add execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt((int) $this->db->lastInsertRowID());
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @return Result<bool>
     */
    public function exists(TaskRunFile $taskRunFile): Result
    {
        // The EXISTS() column must be aliased. Without `AS present` SQLite names the column
        // after the whole expression text, so reading a fixed key returns false for every
        // row and add() cannot take its update branch.
        $stmt = $this->db->prepare(/** @lang SQLite */ "
            SELECT EXISTS (
                SELECT 1 FROM runtime.{$this->quotedTable}
                WHERE path = :path
            ) AS present
        ");
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'exists prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':path', $taskRunFile->getRealPath(), SQLITE3_TEXT);
        $execResult = $this->executeWithRetry($stmt, 'exists');
        if ($execResult === false) {
            return Result::databaseFailure('exists execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $row = $execResult->fetchArray(SQLITE3_ASSOC);
        $execResult->finalize();
        return Result::successWithBool($row !== false && (bool) ($row['present'] ?? false));
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @return Result<array<mixed>>
     */
    public function getCache(TaskRunFile $taskRunFile): Result
    {
        $stmt = $this->db->prepare(/** @lang SQLite */ "
                SELECT id, path, modified, filesize, payload_json AS json
                FROM runtime.{$this->quotedTable}
                WHERE path = :path
                AND modified = :modified
                AND filesize = :filesize
            ");
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'getCache prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':path', $taskRunFile->getRealPath(), SQLITE3_TEXT);
        $stmt->bindValue(':modified', $taskRunFile->getModifiedTime(), SQLITE3_INTEGER);
        $stmt->bindValue(':filesize', $taskRunFile->getFileSize(), SQLITE3_INTEGER);
        $execResult = $this->executeWithRetry($stmt, 'getCache');
        if ($execResult === false) {
            return Result::databaseFailure('getCache execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $row = $execResult->fetchArray(SQLITE3_ASSOC);
        $execResult->finalize();
        return Result::successWithArray($row ?: []);
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @param string $jsonPath
     * @return Result<array<mixed>>
     */
    public function getJsonValue(TaskRunFile $taskRunFile, string $jsonPath): Result
    {
        $stmt = $this->db->prepare(/** @lang SQLite */ "
                SELECT json_extract(payload_json, :jsonPath) as value
                FROM runtime.{$this->quotedTable}
                WHERE path = :path
                AND modified = :modified
                AND filesize = :filesize
            ");
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'getJsonValue prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':path', $taskRunFile->getRealPath(), SQLITE3_TEXT);
        $stmt->bindValue(':jsonPath', $jsonPath, SQLITE3_TEXT);
        $stmt->bindValue(':modified', $taskRunFile->getModifiedTime(), SQLITE3_INTEGER);
        $stmt->bindValue(':filesize', $taskRunFile->getFileSize(), SQLITE3_INTEGER);
        $execResult = $this->executeWithRetry($stmt, 'getJsonValue');
        if ($execResult === false) {
            return Result::databaseFailure('getJsonValue execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $row = $execResult->fetchArray(SQLITE3_ASSOC);
        $execResult->finalize();
        return Result::successWithArray(['value' => $row['value'] ?? null]);
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @param array<string, mixed> $data
     * @return Result<null>
     */
    public function update(TaskRunFile $taskRunFile, array $data): Result
    {
        $updates = [];
        $params = [':path' => $taskRunFile->getRealPath()];

        foreach ($data as $field => $value) {
            $column = self::JSON_UPDATE_FIELDS[$field] ?? null;
            if ($column === null) {
                return Result::invalidArgumentFailure('Field not allowed: ' . $field, LogLevel::Error);
            }
            $updates[] = $column . ' = :' . $field;
            $params[':' . $field] = $value;
        }

        if (empty($updates)) {
            return Result::invalidArgumentFailure('No updates to make from parameters.' . Json::encodeDisplayValue($data), LogLevel::Error);
        }

        $stmt = $this->db->prepare(/** @lang SQLite */ "
                UPDATE runtime.{$this->quotedTable}
                SET /* sql-identifier: assignments built from JSON_UPDATE_FIELDS, one bound placeholder each */ " . implode(', ', $updates) . "
                WHERE path = :path
            ");
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'update prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        foreach ($params as $param => $value) {
            $type = is_numeric($value) ? SQLITE3_INTEGER : SQLITE3_TEXT;
            $stmt->bindValue($param, $value, $type);
        }

        if ($this->executeWithRetry($stmt, 'update') === false) {
            return Result::databaseFailure('update execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success();
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @return Result<null>
     */
    public function delete(TaskRunFile $taskRunFile): Result
    {
        $stmt = $this->db->prepare(/** @lang SQLite */ "
                DELETE FROM runtime.{$this->quotedTable}
                WHERE path = :path
            ");
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'delete prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':path', $taskRunFile->getRealPath(), SQLITE3_TEXT);

        if ($this->executeWithRetry($stmt, 'delete') === false) {
            return Result::databaseFailure('delete execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success();
    }

    /**
     * Checks all paths in the database and removes records for files that no longer exist.
     * @return Result<null>
     */
    public function optimize(): Result
    {
        $stmt = $this->db->prepare(/** @lang SQLite */ "
            SELECT path FROM runtime.{$this->quotedTable}
        ");
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'optimize select prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $result = $this->executeWithRetry($stmt, 'optimize(select paths)');
        if ($result === false) {
            $this->logger->error('optimize select execute failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::success();
        }

        $deletedCount = 0;
        $skippedUnreachable = 0;

        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            /** @var array{path: string} $row */
            $path = $row['path'];

            // The file is still present, so keep its cache row.
            if (file_exists(WindowsLongPath::forPhp($path))) {
                continue;
            }

            // Prune only when the file is gone and its parent directory is reachable. A
            // missing parent directory means the drive or mount is offline, such as an
            // unmounted network share. Pruning then wipes the whole regenerable cache for
            // that drive on a temporary absence, and the next scan pays for a full
            // mediainfo and mkvmerge regeneration. Skip those rows and leave the cache
            // intact.
            if (!is_dir(WindowsLongPath::forPhp(dirname($path)))) {
                $skippedUnreachable++;
                continue;
            }

            $deleteStmt = $this->db->prepare(/** @lang SQLite */ "
                DELETE FROM runtime.{$this->quotedTable}
                WHERE path = :path
            ");
            if ($deleteStmt === false) {
                $this->logger->error('optimize delete prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                continue;
            }
            $deleteStmt->bindValue(':path', $path, SQLITE3_TEXT);

            if ($this->executeWithRetry($deleteStmt, 'optimize(delete missing path)') !== false) {
                $deletedCount++;
                $this->logger->verbose("[MkvMergeMetadataCache] Pruned stale row from metadata cache '" . LogText::name($this->tableName) . "' (file no longer on disk): " . LogText::path($path));
            }
        }

        if ($skippedUnreachable > 0) {
            $this->logger->warning(self::keptLine($skippedUnreachable, $this->tableName), LogCategory::forClass(self::class));
        }
        $this->logger->debug(sprintf(
            "Pruned %s from metadata cache '%s'. This regenerable cache is separate from the media_files table.",
            CountFormatter::withNoun($deletedCount, 'stale row', 'stale rows'),
            LogText::name($this->tableName),
        ), LogCategory::forClass(self::class));

        $this->logger->echo("");

        return Result::success();
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @return Result<int>
     */
    private function resolveRowIdByPath(TaskRunFile $taskRunFile): Result
    {
        $stmt = $this->db->prepare("SELECT id FROM runtime.{$this->quotedTable} WHERE path = :path LIMIT 1");
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'resolveRowIdByPath prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':path', $taskRunFile->getRealPath(), SQLITE3_TEXT);
        $execResult = $this->executeWithRetry($stmt, 'resolveRowIdByPath');
        if ($execResult === false) {
            return Result::databaseFailure('resolveRowIdByPath execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $row = $execResult->fetchArray(SQLITE3_ASSOC);
        $execResult->finalize();
        if ($row === false || !isset($row['id'])) {
            return Result::databaseFailure('resolveRowIdByPath: row not found after update')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(Cast::toInt($row['id']));
    }

    private function executeWithRetry(SqliteStatement $stmt, string $context): SqliteResultSet|false
    {
        return $this->sqliteStatementRunner->executeWrite($stmt, 'MkvMergeMetadataCache ' . $this->tableName . ' ' . $context);
    }

    /** The warning of the cache rows kept because their parent folder cannot be reached. */
    private static function keptLine(int $rows, string $table): string
    {
        return sprintf(
            "Kept %s in metadata cache '%s' because %s parent folder is unreachable. The drive may be offline. %s not pruned.",
            CountFormatter::withNoun($rows, 'row', 'rows'),
            LogText::name($table),
            CountFormatter::noun($rows, 'its', 'their'),
            CountFormatter::noun($rows, 'This row is', 'These rows are'),
        );
    }
}
