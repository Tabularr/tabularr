<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * The `media_file_shortened_names` rows: the files Shorten Long Paths for Windows gave a shorter
 * name, by the path each has now.
 *
 * Rename Files in Media Manager reads them, so it does not ask Sonarr or Radarr to give a shortened
 * file its long name back. A file renamed since by anything else has another path, so its row no
 * longer matches it, and a later shortening of the same path replaces the row. The Undo of a run
 * hands each row on with {@see putBack()}.
 */
class ShortenedFileNameRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Records that the file now at `$path` got its name from Shorten Long Paths for Windows, and
     * was at `$previousPath` before. A file the task shortens again keeps the name it had before
     * the first cut, and its record moves to the new path, so no record stays at a path no file
     * has.
     *
     * @return Result<int>
     */
    public function record(string $path, string $previousPath, string $now): Result
    {
        $new = PathNormalizer::normalize($path);
        $previous = PathNormalizer::normalize($previousPath);
        $recorded = $this->runner->execute(
            'INSERT INTO media_file_shortened_names (file_path, shortened_from, shortened_at)
             VALUES (:path, COALESCE((SELECT shortened_from FROM media_file_shortened_names WHERE file_path = :previous), :from), :now)
             ON CONFLICT(file_path) DO UPDATE SET
                 shortened_from = excluded.shortened_from,
                 shortened_at = excluded.shortened_at',
            [
                ':path'     => [$new, SQLITE3_TEXT],
                ':previous' => [$previous, SQLITE3_TEXT],
                ':from'     => [basename($previous), SQLITE3_TEXT],
                ':now'      => [$now, SQLITE3_TEXT],
            ],
            'record',
            LogCategory::forClass(self::class),
        );
        if ($recorded->isFailure() || $previous === $new) {
            return $recorded;
        }

        return $this->runner->execute(
            'DELETE FROM media_file_shortened_names WHERE file_path = :previous',
            [':previous' => [$previous, SQLITE3_TEXT]],
            'recordForget',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Hands the record of the file at `$path` on to `$restoredPath`, where an undo put the file back
     * under an earlier name. The record goes when that name is the one the file had before it was
     * shortened, because the file has its long name again, and follows the file otherwise, because
     * the name it got back is a shorter one an earlier run gave it. A file with no record keeps none.
     *
     * @return Result<int>
     */
    public function putBack(string $path, string $restoredPath): Result
    {
        $current = PathNormalizer::normalize($path);
        $restored = PathNormalizer::normalize($restoredPath);
        $forgotten = $this->runner->execute(
            'DELETE FROM media_file_shortened_names WHERE file_path = :path AND shortened_from = :name',
            [':path' => [$current, SQLITE3_TEXT], ':name' => [basename($restored), SQLITE3_TEXT]],
            'putBackForget',
            LogCategory::forClass(self::class),
        );
        if ($forgotten->isFailure() || $current === $restored) {
            return $forgotten;
        }

        return $this->runner->execute(
            'UPDATE OR REPLACE media_file_shortened_names SET file_path = :restored WHERE file_path = :path',
            [':path' => [$current, SQLITE3_TEXT], ':restored' => [$restored, SQLITE3_TEXT]],
            'putBackFollow',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Hands the records of files that traded names on, as {@see putBack()} hands on one. Each file's new
     * path is the path of another one, so every record first goes to a path below its file, which no file
     * has, and from there to the new path.
     *
     * @param array<string, string> $moves The path an undo put each file back at, by the path it had.
     * @return Result<int>
     */
    public function putBackTogether(array $moves): Result
    {
        $aside = static fn(string $path): string => PathNormalizer::normalize($path) . '/aside';
        foreach (array_map(strval(...), array_keys($moves)) as $path) {
            $put = $this->runner->execute(
                'UPDATE OR REPLACE media_file_shortened_names SET file_path = :aside WHERE file_path = :path',
                [':path' => [PathNormalizer::normalize($path), SQLITE3_TEXT], ':aside' => [$aside($path), SQLITE3_TEXT]],
                'putBackAside',
                LogCategory::forClass(self::class),
            );
            if ($put->isFailure()) {
                return $put;
            }
        }
        $handedOn = 0;
        foreach ($moves as $path => $restoredPath) {
            $put = $this->putBack($aside((string) $path), $restoredPath);
            if ($put->isFailure()) {
                return $put;
            }
            $handedOn += $put->getValue();
        }

        return Result::successWithInt($handedOn, 'The records of files that traded names followed them.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The name each of these files had before Shorten Long Paths for Windows shortened it, by the
     * path as given, for the files whose current path it gave them. A file it never shortened, or
     * that was renamed since, is left out.
     *
     * @param list<string> $paths
     * @return Result<array<string, string>>
     */
    public function shortenedAmong(array $paths): Result
    {
        $byKey = [];
        foreach ($paths as $path) {
            $byKey[PathNormalizer::normalize($path)][] = $path;
        }
        $found = [];
        foreach (array_chunk(array_keys($byKey), 500) as $chunk) {
            $bindings = [];
            foreach ($chunk as $index => $path) {
                $bindings[':p' . $index] = [(string) $path, SQLITE3_TEXT];
            }
            /* sql-identifier: a run of named placeholders, one per bound path */
            $rows = $this->runner->fetchAll(
                'SELECT file_path, shortened_from FROM media_file_shortened_names WHERE file_path IN (' . implode(', ', array_keys($bindings)) . ')',
                $bindings,
                'shortenedAmong',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                foreach ($byKey[RowCast::string($row['file_path'] ?? null)] ?? [] as $path) {
                    $found[$path] = RowCast::string($row['shortened_from'] ?? null);
                }
            }
        }

        return Result::successWithArray($found, 'Read the shortened files.', LogLevel::Debug);
    }

    /**
     * Moves the rows of the files below `$oldFolder` to `$newFolder`, because the title folder
     * moved and its files keep the names Shorten Long Paths for Windows gave them. A file in a
     * folder whose name only starts the same stays where it is.
     *
     * @return Result<int>
     */
    public function moveFolder(string $oldFolder, string $newFolder): Result
    {
        $old = rtrim(PathNormalizer::normalize($oldFolder), '/') . '/';
        $new = rtrim(PathNormalizer::normalize($newFolder), '/') . '/';

        return $this->runner->execute(
            'UPDATE media_file_shortened_names SET file_path = :new || substr(file_path, :tail)
              WHERE substr(file_path, 1, :length) = :old',
            [
                ':old'    => [$old, SQLITE3_TEXT],
                ':new'    => [$new, SQLITE3_TEXT],
                ':tail'   => [mb_strlen($old) + 1, SQLITE3_INTEGER],
                ':length' => [mb_strlen($old), SQLITE3_INTEGER],
            ],
            'moveFolder',
            LogCategory::forClass(self::class),
        );
    }
}
