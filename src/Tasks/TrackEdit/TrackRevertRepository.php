<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * The undo records of in-place track edits, `task_track_reverts`, one per version an edit
 * replaced. An in-place edit keeps no copy of the file, so this record is the only way back.
 *
 * A newer edit of the same version replaces the record. A write-back spends it, and so does a
 * later version of the edit's output, which {@see deleteSpent()} collects. A purge deletes the
 * records of the files it removes.
 */
class TrackRevertRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Records the edit that turned `$mediaFileId` into `$outputMediaFileId`, replacing an older
     * record of the same version.
     *
     * @return Result<int>
     */
    public function record(int $mediaFileId, int $outputMediaFileId, int $jobId, string $revertJson, string $createdAt): Result
    {
        return $this->runner->execute(
            'INSERT INTO task_track_reverts (media_file_id, output_media_file_id, job_id, revert_json, created_at)
             VALUES (:media_file_id, :output_media_file_id, :job_id, :revert_json, :created_at)
             ON CONFLICT(media_file_id) DO UPDATE SET
                 output_media_file_id = excluded.output_media_file_id,
                 job_id               = excluded.job_id,
                 revert_json          = excluded.revert_json,
                 created_at           = excluded.created_at',
            [
                ':media_file_id'        => [$mediaFileId, SQLITE3_INTEGER],
                ':output_media_file_id' => [$outputMediaFileId, SQLITE3_INTEGER],
                ':job_id'               => [$jobId, SQLITE3_INTEGER],
                ':revert_json'          => [$revertJson, SQLITE3_TEXT],
                ':created_at'           => [$createdAt, SQLITE3_TEXT],
            ],
            'record track revert',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The record of a version, or null when it has none.
     *
     * @return Result<array{output_media_file_id: int, revert_json: string}|null>
     */
    public function find(int $mediaFileId): Result
    {
        $found = $this->runner->fetchOne(
            'SELECT output_media_file_id, revert_json FROM task_track_reverts WHERE media_file_id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'find track revert',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();
        if ($row === null) {
            return Result::success('', LogLevel::Debug);
        }

        return Result::successWithArray([
            'output_media_file_id' => RowCast::int($row['output_media_file_id'] ?? 0),
            'revert_json'          => RowCast::string($row['revert_json'] ?? ''),
        ], '', LogLevel::Debug);
    }

    /**
     * Spends a version's record once it has been written back.
     *
     * @return Result<int>
     */
    public function delete(int $mediaFileId): Result
    {
        return $this->runner->execute(
            'DELETE FROM task_track_reverts WHERE media_file_id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'delete track revert',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes the records whose output is no longer the live version, because Restore refuses
     * them and nothing makes them usable again.
     *
     * @return Result<int>
     */
    public function deleteSpent(): Result
    {
        return $this->runner->execute(
            'DELETE FROM task_track_reverts
              WHERE NOT EXISTS (
                  SELECT 1 FROM media_files mf WHERE mf.id = task_track_reverts.output_media_file_id AND mf.deleted_at IS NULL)',
            [],
            'delete spent track reverts',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes the records that name any of these files as the edited version or its output,
     * which a purge needs before it deletes the files.
     *
     * @param list<int> $mediaFileIds
     * @return Result<int>
     */
    public function deleteForFiles(array $mediaFileIds): Result
    {
        $deleted = 0;
        foreach (array_chunk(array_values($mediaFileIds), SettingsRegistry::TRASH_RECORD_DELETE_CHUNK) as $chunk) {
            $in = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $result = $this->runner->execute(
                'DELETE FROM task_track_reverts WHERE media_file_id IN (' . $in->sql . ') OR output_media_file_id IN (' . $in->sql . ')',
                $in->bindings,
                'delete track reverts for files',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $deleted += $result->getValue();
        }

        return Result::successWithInt($deleted, '', LogLevel::Debug);
    }
}
