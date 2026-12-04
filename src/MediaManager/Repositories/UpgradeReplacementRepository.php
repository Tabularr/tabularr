<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\DeleteReason;
use App\Library\Models\MediaFile;

/** Finds an untracked live successor through recorded processing and rename events. */
class UpgradeReplacementRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $database, LoggerInterface $logger, SqliteRunnerFactory $factory)
    {
        $this->runner = $factory->createStatementRunner($database->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * $service and $deletedFileId name the media manager and the id its own webhook gave the
     * file it just deleted. A mediamanager_files row only excludes the candidate when it
     * names a different connection or remote file, because a rename carries the old row's
     * tracking forward onto the renamed file, and that carried-over row otherwise looks
     * exactly like confirmed, live tracking. An empty $deletedFileId never matches a row, so a
     * caller with no id to check keeps the exclusion unconditional.
     *
     * @return Result<MediaFile|null>
     */
    public function findCandidate(string $replacedPath, string $titlePath, string $service, string $deletedFileId): Result
    {
        $result = $this->runner->fetchOne(
            'WITH RECURSIVE replacements(id) AS (
                SELECT MAX(id) FROM media_files WHERE file_path = :path
                UNION
                SELECT e.new_media_file_id
                FROM replacements r
                JOIN media_files previous ON previous.id = r.id
                JOIN media_file_events e ON e.id = (
                    SELECT MAX(last.id) FROM media_file_events last
                    WHERE last.media_file_id = r.id
                      AND last.new_media_file_id IS NOT NULL
                      AND last.new_media_file_id != r.id
                )
                WHERE previous.deleted_at IS NOT NULL
                  AND previous.deleted_reason IN (:processed, :renamed)
            )
            SELECT f.* FROM replacements r
            JOIN media_files f ON f.id = r.id
            JOIN media_items item ON item.id = f.media_item_id
            JOIN media_titles title ON title.id = item.media_title_id
            WHERE f.deleted_at IS NULL
              AND f.file_path != :path
              AND title.title_path = :title
              AND NOT EXISTS (
                  SELECT 1 FROM mediamanager_files manager
                  WHERE manager.media_file_id = f.id
                    AND (manager.service != :service OR manager.remote_file_id != :deleted_id)
              )',
            [
                ':path' => [PathNormalizer::normalize($replacedPath), SQLITE3_TEXT],
                ':title' => [PathNormalizer::normalize($titlePath), SQLITE3_TEXT],
                ':processed' => [DeleteReason::PROCESSED, SQLITE3_TEXT],
                ':renamed' => [DeleteReason::RENAMED, SQLITE3_TEXT],
                ':service' => [$service, SQLITE3_TEXT],
                ':deleted_id' => [$deletedFileId, SQLITE3_TEXT],
            ],
            'findCandidate',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $row = $result->getValue();
        return $row === null ? Result::success() : Result::successWithObject(MediaFile::fromRow($row));
    }
}
