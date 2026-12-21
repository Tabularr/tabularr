<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;

/**
 * v122 to v123: a stored path gets back the whitespace an older scan trimmed from its end.
 *
 * Until v123 every stored path went through a `trim()`, so `Episode.mkv ` was stored as
 * `Episode.mkv`, a file that does not exist. Each later scan found the row missing and paired
 * it with an identical file as a rename, so the library never settled. The path is rebuilt
 * from what the row kept, which makes this a fix the database can make alone.
 *
 * - A `media_files` row kept its `filename` untrimmed. When `file_path` ends in that name with
 *   its trailing whitespace gone, the whitespace is put back.
 * - A `media_titles` row kept nothing untrimmed, but its files' paths name the folder in full.
 *   When no file of the title lies under `title_path` and every file names one folder that is
 *   `title_path` plus trailing whitespace, `title_path` becomes that folder.
 *
 * Rows are rewritten in place, so `media_item_id` and every identity row stay as they are,
 * as docs/MEDIA_IDENTITY.md requires. A title whose files name two folders, or whose repaired
 * path another title already holds, is left alone.
 */
final class V123TrimmedPathRepair implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** The characters PHP's `trim()` removed, less NUL, which no file name can hold. */
    public const string WHITESPACE = " \t\n\r\x0B";

    public function targetVersion(): int
    {
        return 123;
    }

    public function describe(): string
    {
        return 'Giving back the trailing spaces older scans trimmed from stored file and title paths';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('media_files', 'filename') || !$ddl->columnExists('media_titles', 'title_path')) {
            return Result::success('media_files or media_titles absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $files = $this->repairFilePaths($db);
        if ($files->isFailure()) {
            $db->exec('ROLLBACK');
            return $files;
        }

        // After the files, because a title is repaired from its files' paths.
        $titles = $this->repairTitlePaths($db);
        if ($titles->isFailure()) {
            $db->exec('ROLLBACK');
            return $titles;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $fileCount = $files->getValue();
        $titleCount = $titles->getValue();

        return Result::success(
            sprintf(
                'Gave back trailing whitespace to %s and %s.',
                CountFormatter::withNoun($fileCount, 'file path', 'file paths'),
                CountFormatter::withNoun($titleCount, 'title path', 'title paths'),
            ),
            $fileCount + $titleCount > 0 ? LogLevel::Info : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The `file_path` a row should have had, or null when its trim cannot be read back.
     */
    public static function untrimmedFilePath(string $filePath, string $filename): ?string
    {
        $trimmedName = rtrim($filename, self::WHITESPACE);
        if ($trimmedName === '' || $trimmedName === $filename) {
            return null;
        }
        if (!str_ends_with($filePath, '/' . $trimmedName)) {
            return null;
        }

        return substr($filePath, 0, strlen($filePath) - strlen($trimmedName)) . $filename;
    }

    /**
     * The folder a title's file path names where its trimmed `title_path` stood, or null when
     * the file path does not continue `title_path` with whitespace alone.
     */
    public static function untrimmedTitlePath(string $titlePath, string $filePath): ?string
    {
        if ($titlePath === '' || !str_starts_with($filePath, $titlePath)) {
            return null;
        }

        $rest = substr($filePath, strlen($titlePath));
        $slash = strpos($rest, '/');
        $suffix = $slash === false ? $rest : substr($rest, 0, $slash);
        if ($suffix === '' || trim($suffix, self::WHITESPACE) !== '') {
            return null;
        }

        return $titlePath . $suffix;
    }

    /** @return Result<int> The rows repaired. */
    private function repairFilePaths(SqliteConnection $db): Result
    {
        // The filter keeps the PHP pass to rows whose name ends in whitespace, a handful in a
        // library of any size.
        $rows = $this->rows(
            $db,
            'SELECT id, file_path, filename FROM media_files WHERE filename <> rtrim(filename, :ws)',
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        /** @var array<int, string> $repairs */
        $repairs = [];
        foreach ($rows->getValue() as $row) {
            $repaired = self::untrimmedFilePath(
                RowCast::string($row['file_path'] ?? null),
                RowCast::string($row['filename'] ?? null),
            );
            if ($repaired !== null) {
                $repairs[RowCast::int($row['id'] ?? null)] = $repaired;
            }
        }

        return $this->rewrite($db, 'UPDATE media_files SET file_path = :path WHERE id = :id', $repairs);
    }

    /** @return Result<int> The rows repaired. */
    private function repairTitlePaths(SqliteConnection $db): Result
    {
        // A title qualifies when one of its files continues title_path with whitespace. That
        // first character is matched in SQL, so the PHP pass sees only those titles, with
        // every file they hold.
        $rows = $this->rows(
            $db,
            'SELECT t.id, t.title_path, f.file_path
             FROM media_titles t
             JOIN media_items i ON i.media_title_id = t.id
             JOIN media_files f ON f.media_item_id = i.id
             WHERE t.id IN (
                 SELECT t2.id
                 FROM media_titles t2
                 JOIN media_items i2 ON i2.media_title_id = t2.id
                 JOIN media_files f2 ON f2.media_item_id = i2.id
                 WHERE substr(f2.file_path, 1, length(t2.title_path)) = t2.title_path
                   AND instr(:ws, substr(f2.file_path, length(t2.title_path) + 1, 1)) > 0
             )
             ORDER BY t.id',
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        /** @var array<int, array{string, array<string, true>, bool}> $titles title path, folders named, any file under it */
        $titles = [];
        foreach ($rows->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $titlePath = RowCast::string($row['title_path'] ?? null);
            $filePath = RowCast::string($row['file_path'] ?? null);
            $titles[$id] ??= [$titlePath, [], false];
            if ($filePath === $titlePath || str_starts_with($filePath, $titlePath . '/')) {
                $titles[$id][2] = true;
                continue;
            }
            $folder = self::untrimmedTitlePath($titlePath, $filePath);
            if ($folder !== null) {
                $titles[$id][1][$folder] = true;
            }
        }

        /** @var array<int, string> $repairs */
        $repairs = [];
        foreach ($titles as $id => [, $folders, $hasFileUnderPath]) {
            if (!$hasFileUnderPath && count($folders) === 1) {
                $repairs[$id] = (string) array_key_first($folders);
            }
        }

        return $this->rewrite(
            $db,
            'UPDATE media_titles SET title_path = :path
             WHERE id = :id AND NOT EXISTS (SELECT 1 FROM media_titles other WHERE other.title_path = :path)',
            $repairs,
        );
    }

    /**
     * The rows of a read that binds {@see WHITESPACE} as `:ws`.
     *
     * @return Result<list<array<string, mixed>>>
     */
    private function rows(SqliteConnection $db, string $sql): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare a path read: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $statement->bindValue(':ws', self::WHITESPACE, SQLITE3_TEXT);
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not read stored paths: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $fetched = $result->fetchAll(SQLITE3_ASSOC);
        $result->finalize();
        $statement->close();

        $rows = [];
        foreach ($fetched === false ? [] : $fetched as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }
        }

        return Result::successWithArray($rows);
    }

    /**
     * @param array<int, string> $repairs id to repaired path
     * @return Result<int> The rows changed.
     */
    private function rewrite(SqliteConnection $db, string $sql, array $repairs): Result
    {
        if ($repairs === []) {
            return Result::successWithInt(0, 'Nothing to repair.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $update = $db->prepare($sql);
        if ($update === false) {
            return Result::databaseFailure('Could not prepare a path repair: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $changed = 0;
        foreach ($repairs as $id => $path) {
            $update->reset();
            $update->bindValue(':id', $id, SQLITE3_INTEGER);
            $update->bindValue(':path', $path, SQLITE3_TEXT);
            if ($update->execute() === false) {
                $update->close();
                return Result::databaseFailure('Could not repair a stored path: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $changed += $db->changes();
        }
        $update->close();

        return Result::successWithInt($changed, 'Paths repaired.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
