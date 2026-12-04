<?php

declare(strict_types=1);

namespace App\Library\Release;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;

/**
 * Reads the earlier names of a file from the soft-deleted rows it left behind.
 *
 * The row a rename, a move, or a task's replacement retires is deleted at the second the new row
 * is made. A task's event names both rows. A scan writes no event, and pairs the two by their
 * bytes, or by their path for a file that changed in place. A file that was split or joined has
 * no one successor, so its name is no one's earlier name.
 */
final readonly class ReleaseNameHistoryReader
{
    /** It guards against a cycle, which rows made in order cannot hold. */
    private const int MAX_NAMES = 200;

    private SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The history ends at a row that two earlier rows could stand behind, because either could be
     * the file. It is complete when its last row is as old as its item, which its first file made.
     *
     * @return Result<ReleaseNameHistory>
     */
    public function forFile(int $mediaFileId, string $filename): Result
    {
        $names = [];
        $complete = false;
        $id = $mediaFileId;
        while (count($names) < self::MAX_NAMES) {
            $rows = $this->rowAndPredecessors($id);
            if ($rows->isFailure()) {
                return $rows;
            }
            $row = $rows->getValue()[0] ?? null;
            if ($row === null) {
                break;
            }
            $names[] = RowCast::string($row['filename'] ?? '');
            $complete = RowCast::string($row['created_at'] ?? '') === RowCast::string($row['item_created_at'] ?? '');
            $earlier = array_values(array_unique(array_map(
                static fn(array $found): int => RowCast::int($found['earlier_id'] ?? 0),
                $rows->getValue(),
            )));
            if (count($earlier) > 1) {
                $complete = false;
                break;
            }
            $id = $earlier[0];
            if ($id < 1) {
                break;
            }
        }

        return Result::successWithObject(
            new ReleaseNameHistory($names === [] ? [$filename] : $names, $complete && $names !== []),
            'The earlier names of the file are read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<list<array<string, mixed>>> */
    private function rowAndPredecessors(int $mediaFileId): Result
    {
        return $this->runner->fetchAll(
            'SELECT n.filename, n.created_at, i.created_at AS item_created_at, o.id AS earlier_id
               FROM media_files n
               LEFT JOIN media_items i ON i.id = n.media_item_id
               LEFT JOIN media_files o
                 ON o.deleted_at = n.created_at
                AND o.id < n.id
                AND o.deleted_reason NOT IN (:consumed, :joined)
                AND (
                    EXISTS (
                        SELECT 1 FROM media_file_events e
                         WHERE e.media_file_id = o.id AND e.new_media_file_id = n.id
                    )
                    OR (
                        o.deleted_reason IN (:renamed, :moved)
                        AND o.file_size > 0 AND o.file_size = n.file_size AND o.edge_hash = n.edge_hash
                    )
                    OR (o.deleted_reason = :changed AND o.file_path = n.file_path)
                )
              WHERE n.id = :id
              LIMIT 2',
            [
                ':consumed' => [DeleteReason::CONSUMED, SQLITE3_TEXT],
                ':joined' => [DeleteReason::JOINED, SQLITE3_TEXT],
                ':renamed' => [DeleteReason::RENAMED, SQLITE3_TEXT],
                ':moved' => [DeleteReason::MOVED, SQLITE3_TEXT],
                ':changed' => [DeleteReason::CHANGED, SQLITE3_TEXT],
                ':id' => [$mediaFileId, SQLITE3_INTEGER],
            ],
            'rowAndPredecessors',
            LogCategory::forClass(self::class),
        );
    }
}
