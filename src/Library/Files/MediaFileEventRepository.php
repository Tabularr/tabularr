<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * The durable per-file change log, in the main database's media_file_events table.
 *
 * It holds one row per file mutation: a conversion, which sets new_media_file_id, a rename, a
 * trash, or an in-place edit such as a subtitle clean. A row is written when a task finalizes a
 * file with a changing disposition. Where runtime.job_files is pruned with the per-run history,
 * these rows survive it, so the Media Table's file history modal can always reconstruct what
 * happened to a file.
 */
class MediaFileEventRepository
{
    /**
     * `kind` of the event a split writes on its original. It names no new file, because the
     * original became several files and none of them replaced it, so no walk of the lineage takes
     * it for a hop. Its details list the parts under `parts`, which a Restore of the original
     * moves to the trash. File History and the folder history leave it out, because the split
     * run's own row already says the file was split.
     */
    public const string KIND_SPLIT = 'split';

    /**
     * `kind` of the event that says Tabularr placed a new file itself, such as an upload, a copy,
     * or a part of a split. It names the file as both its own file and the new one, the shape of
     * an in-place edit, so no lineage walk takes it for a hop, and it gives the file self-write
     * custody in {@see MediaFileRepository::findProducedFingerprintByPath()}, so a task that
     * follows within the hot window reads the file as finished. It is provenance and no change a
     * person made, so File History and the folder history leave it out.
     */
    public const string KIND_ADDED = 'added';

    /**
     * The key in an `added` event's details that names the file of the run the new file was
     * made from, such as the video an audio track was extracted from. The task monitor's row for
     * that file reads it to offer the new file for preview.
     */
    public const string MADE_FROM = 'made_from';

    /**
     * `kind` of the event that says a task wrote a sidecar beside the file, such as a `.plexmatch`
     * or an NFO file. Its details name the file under `detail` and, when the task gave it, its whole
     * path under `path`, which the task monitor opens the file by.
     */
    public const string KIND_SIDECAR_WRITTEN = 'sidecar_written';

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $sqliteRunnerFactory, private readonly LoggerInterface $logger)
    {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Records one file-change event.
     *
     * @param int $mediaFileId The file the task operated on.
     * @param int|null $newMediaFileId Replacement file id when the change produced a new file row.
     * @param int|null $jobId Originating job (logical reference).
     * @param string|null $taskKey Task name, denormalized so events outlive job rows.
     * @param string $kind Disposition, such as 'success' or 'changed'.
     * @param string|null $detailsJson Optional JSON payload, such as the trash files.
     *
     * @return Result<int> Payload: the new event id.
     */
    public function record(
        int     $mediaFileId,
        ?int    $newMediaFileId,
        ?int    $jobId,
        ?string $taskKey,
        string  $kind,
        ?string $detailsJson = null,
    ): Result {
        if ($mediaFileId < 1) {
            return Result::invalidArgumentFailure('media_file_id must be > 0.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $stmt = $this->db->prepare(
            'INSERT INTO media_file_events
                (media_file_id, new_media_file_id, job_id, task_key, kind, details_json, created_at)
             VALUES
                (:media_file_id, :new_media_file_id, :job_id, :task_key, :kind, :details_json, :created_at)',
        );
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'record prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':new_media_file_id', $newMediaFileId, $newMediaFileId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':job_id', $jobId, $jobId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':task_key', $taskKey, $taskKey === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':kind', $kind, SQLITE3_TEXT);
        $stmt->bindValue(':details_json', $detailsJson, $detailsJson === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':created_at', DbClock::now(), SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'MediaFileEventRepository record') === false) {
            return Result::databaseFailure('record execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt((int) $this->db->lastInsertRowID(), 'Event recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The id of the file that replaced the given file, when one did. It is the newest event
     * whose `media_file_id` is this file and whose `new_media_file_id` is a different row,
     * whether live or dead. {@see \App\Tasks\Execution\Support\StaleTargetResolver} uses it to
     * walk a rename or conversion chain one hop forward, from the old id to the replacement.
     *
     * An in-place edit records `new_media_file_id = media_file_id` and is excluded, so it never
     * looks like a forward hop. A trash event has a NULL `new_media_file_id` and is excluded
     * too.
     *
     * A failed read is a failure and never null, because a caller that read it as null would
     * treat a file the database did not answer about as a file nothing replaced.
     *
     * @return Result<int|null> The replacement file id, or null when nothing replaced it.
     */
    public function findForwardReplacement(int $mediaFileId): Result
    {
        if ($mediaFileId < 1) {
            return self::replacement(null);
        }

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT new_media_file_id
             FROM media_file_events
             WHERE media_file_id = :id
               AND new_media_file_id IS NOT NULL
               AND new_media_file_id != media_file_id
             ORDER BY id DESC',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findForwardReplacement',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        $newId = $row === null ? 0 : RowCast::int($row['new_media_file_id'] ?? null);

        return self::replacement($newId > 0 ? $newId : null);
    }

    /** @return Result<int|null> */
    private static function replacement(?int $fileId): Result
    {
        return Result::successWithNullableInt($fileId, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the newest split of this file made and took with it, from its {@see KIND_SPLIT} event,
     * or an empty {@see SplitEvent} when no split made anything. A split recorded before it named
     * its subtitles names none. A row the database did not answer about is a failure, because a
     * Restore that read it as no parts would put the original back beside them.
     *
     * @return Result<SplitEvent>
     */
    public function findSplit(int $mediaFileId): Result
    {
        if ($mediaFileId < 1) {
            return Result::successWithObject(new SplitEvent(), '', LogLevel::Debug);
        }

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT details_json
             FROM media_file_events
             WHERE media_file_id = :id
               AND kind = :kind
             ORDER BY id DESC',
            [':id' => [$mediaFileId, SQLITE3_INTEGER], ':kind' => [self::KIND_SPLIT, SQLITE3_TEXT]],
            'findSplit',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage())->withCause($fetchResult)->withCategory(LogCategory::forClass(self::class));
        }

        $row = $fetchResult->getValue();
        $details = is_array($row) && is_string($row['details_json'] ?? null) ? Json::decodeStoredArrayOrEmpty($row['details_json']) : [];

        return Result::successWithObject(
            new SplitEvent(self::ids($details['parts'] ?? null), self::ids($details['subtitles'] ?? null), self::ids($details['subtitle_parts'] ?? null)),
            '',
            LogLevel::Debug,
        );
    }

    /**
     * The file this run recorded as written in this event, or null when the event is not a
     * `sidecar_written` event of this run with a whole path, such as one of another run or one
     * that names only a sidecar's kind. The task monitor opens a written file only through it, so
     * a request opens no path the run did not record.
     *
     * @return Result<WrittenSidecar|null>
     */
    public function findWrittenSidecar(int $eventId, int $jobId): Result
    {
        if ($eventId < 1 || $jobId < 1) {
            return Result::successWithNullableObject(null, WrittenSidecar::class, '', LogLevel::Debug);
        }

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT details_json, created_at
             FROM media_file_events
             WHERE id = :id
               AND job_id = :job
               AND kind = :kind',
            [':id' => [$eventId, SQLITE3_INTEGER], ':job' => [$jobId, SQLITE3_INTEGER], ':kind' => [self::KIND_SIDECAR_WRITTEN, SQLITE3_TEXT]],
            'findWrittenSidecar',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage())->withCause($fetchResult)->withCategory(LogCategory::forClass(self::class));
        }

        $row = $fetchResult->getValue();
        $details = is_array($row) && is_string($row['details_json'] ?? null) ? Json::decodeStoredArrayOrEmpty($row['details_json']) : [];
        $path = is_string($details['path'] ?? null) ? $details['path'] : '';
        $name = is_string($details['detail'] ?? null) ? $details['detail'] : '';
        $written = is_array($row) && $path !== '' && $name !== ''
            ? new WrittenSidecar($name, $path, is_string($row['created_at'] ?? null) ? $row['created_at'] : '', WrittenStamp::fromStored($details['written'] ?? null))
            : null;

        return Result::successWithNullableObject($written, WrittenSidecar::class, '', LogLevel::Debug);
    }

    /**
     * The positive ids of a list a split event stored, or none when it stored no list.
     *
     * @return list<int>
     */
    private static function ids(mixed $stored): array
    {
        if (!is_array($stored)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn(mixed $id): int => RowCast::int($id), $stored),
            static fn(int $id): bool => $id > 0,
        ));
    }

    /**
     * Every hop of a rename or conversion chain that ends in one of these files, as the old
     * file id and the new one.
     *
     * An in-place edit, whose new id is its own, and a trash event, which names no new file,
     * are no hops and are left out. A caller walks the chain back by asking again with the old
     * ids.
     *
     * @param list<int> $mediaFileIds
     * @return Result<list<array{from: int, to: int}>>
     */
    public function findHopsInto(array $mediaFileIds): Result
    {
        $hops = [];
        foreach (array_chunk($mediaFileIds, 500) as $chunk) {
            $placeholders = [];
            $bindings = [];
            foreach (array_values($chunk) as $position => $id) {
                $placeholders[] = ':id' . $position;
                $bindings[':id' . $position] = [$id, SQLITE3_INTEGER];
            }
            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT DISTINCT media_file_id, new_media_file_id FROM media_file_events
                 WHERE new_media_file_id IN ( /* sql-identifier: the :id0.. placeholder names built above, each bound */ ' . implode(', ', $placeholders) . ')
                   AND new_media_file_id != media_file_id',
                $bindings,
                'findHopsInto',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return Result::databaseFailure($fetchResult->getMessage());
            }
            foreach ($fetchResult->getValue() as $row) {
                $hops[] = [
                    'from' => RowCast::int($row['media_file_id'] ?? null),
                    'to'   => RowCast::int($row['new_media_file_id'] ?? null),
                ];
            }
        }

        return Result::successWithArray($hops);
    }

    /**
     * The files among these that a split took apart, which each have a {@see KIND_SPLIT} event, so
     * a page of the trash can say what restoring one does to its parts in one query.
     *
     * @param list<int> $mediaFileIds
     * @return Result<array<int, true>> Keyed by media file id.
     */
    public function splitOriginals(array $mediaFileIds): Result
    {
        $split = [];
        foreach (array_chunk(array_values(array_unique($mediaFileIds)), 500) as $chunk) {
            $placeholders = [];
            $bindings = [':kind' => [self::KIND_SPLIT, SQLITE3_TEXT]];
            foreach ($chunk as $position => $id) {
                $placeholders[] = ':id' . $position;
                $bindings[':id' . $position] = [$id, SQLITE3_INTEGER];
            }
            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT DISTINCT media_file_id FROM media_file_events
                 WHERE media_file_id IN ( /* sql-identifier: the :id0.. placeholder names built above, each bound */ ' . implode(', ', $placeholders) . ')
                   AND kind = :kind',
                $bindings,
                'splitOriginals',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return Result::databaseFailure($fetchResult->getMessage())->withCause($fetchResult)->withCategory(LogCategory::forClass(self::class));
            }
            foreach ($fetchResult->getValue() as $row) {
                $split[RowCast::int($row['media_file_id'] ?? null)] = true;
            }
        }
        ksort($split);

        return Result::successWithArray($split, 'Read which files a split took apart.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Hard-deletes every event touching any of the given file ids, as source or as replacement.
     * Purge uses it, because once the files are gone their change-log rows mean nothing.
     *
     * An empty array is a success that does nothing and returns 0.
     *
     * @param int[] $mediaFileIds
     * @return Result<int>  Rows-affected count.
     */
    public function deleteByMediaFileIds(array $mediaFileIds): Result
    {
        if ($mediaFileIds === []) {
            return Result::successWithInt(0);
        }

        $total = 0;
        foreach (array_chunk($mediaFileIds, 500) as $chunk) {
            $run = SqlFragment::positional(count($chunk));
            $stmt = $this->db->prepare(
                "DELETE FROM media_file_events WHERE media_file_id IN ({$run->sql}) OR new_media_file_id IN ({$run->sql})",
            );
            if ($stmt === false) {
                return Result::databaseFailure(sprintf(
                    'deleteByMediaFileIds prepare failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $position = 1;
            foreach (array_values($chunk) as $id) {
                $stmt->bindValue($position++, $id, SQLITE3_INTEGER);
            }
            foreach (array_values($chunk) as $id) {
                $stmt->bindValue($position++, $id, SQLITE3_INTEGER);
            }
            if ($this->sqliteStatementRunner->executeWrite($stmt, 'MediaFileEventRepository deleteByMediaFileIds') === false) {
                return Result::databaseFailure('deleteByMediaFileIds execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $total += $this->db->changes();
        }

        if ($total > 0) {
            $this->logger->debug('Deleted ' . CountFormatter::withNoun($total, 'event', 'events') . ' for purged files.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($total);
    }
}
