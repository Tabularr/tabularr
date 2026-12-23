<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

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
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\Inventory\TracksATaskAdded;

/**
 * The videos whose subtitle tracks the New Subtitles page still owes a listing, the rows of the
 * reason {@see OwedWorkLedger::TRACK_LISTING} in the owed work ledger, whose subject is the media
 * file id.
 *
 * A scan notes each video it found new or changed, and lists the video's subtitle tracks once
 * MediaInfo has read them. A read that failed, as one of a file still being copied does, would
 * leave the video noted only in the memory of a scan that ends, so the scan owes the listing
 * here, and a later scan whose gap fill reads the video's MediaInfo takes it and lists the
 * tracks. A row of a video that is gone is dropped when it is taken, while a row of a video in the trash
 * stays until a restore or the end of its copy there, because a restored video is listed then. A task that makes a new file
 * of an owed video, a rename, and a restore take the row to the new file with {@see follow()}, and
 * the row then says which tracks a task added, because those did not arrive with it.
 */
class OwedTrackListingRepository
{
    /** The ids one statement names, below SQLite's limit of bound values. */
    private const int CHUNK = 500;

    /** Leaves out the row of a video whose copy is in the trash, where a person can still restore it. */
    private const string NOT_IN_THE_TRASH = ' AND NOT EXISTS (SELECT 1 FROM media_file_trash_entries AS t
            JOIN media_files AS f ON f.id = t.media_file_id
            WHERE t.media_file_id = scan_owed_work_items.subject_id AND t.deleted_at IS NULL AND f.deleted_at IS NOT NULL)';

    private readonly SqliteStatementRunner $runner;
    private readonly OwedWorkLedger $ledger;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory, OwedWorkLedger $ledger)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->ledger = $ledger;
    }

    /**
     * Owes the listing of each live video among these. A video owed already keeps its row.
     *
     * @param list<int> $mediaFileIds
     * @param TracksATaskAdded $added the subtitle tracks a task added to each video
     * @return Result<null>
     */
    public function owe(array $mediaFileIds, TracksATaskAdded $added = new TracksATaskAdded()): Result
    {
        $now = DbClock::now();
        $detail = $added->toDetail();
        $chunks = array_chunk(array_values(array_unique($mediaFileIds)), self::CHUNK);
        if ($chunks === []) {
            return Result::success('No listing of subtitle tracks to owe.', LogLevel::Debug)->withCategory(self::category());
        }
        $written = $this->ledger->write(function (int $seq) use ($chunks, $now, $detail): Result {
            foreach ($chunks as $chunk) {
                $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
                $written = $this->runner->execute(
                    'INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
                     SELECT :reason, \'\', id, \'\', :added, :now, :seq FROM media_files WHERE deleted_at IS NULL AND ' . $in->sql . '
                     ON CONFLICT(reason, source, subject_id, subject_path) DO NOTHING',
                    [...$in->bindings, ':reason' => [OwedWorkLedger::TRACK_LISTING, SQLITE3_TEXT], ':added' => [$detail, $detail === null ? SQLITE3_NULL : SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT], ':seq' => [$seq, SQLITE3_INTEGER]],
                    'Owe the listing of subtitle tracks',
                    self::category(),
                );
                if ($written->isFailure()) {
                    return $written;
                }
            }

            return Result::success('Owed the listing of subtitle tracks.', LogLevel::Debug);
        }, 'Owe the listing of subtitle tracks');
        if ($written->isFailure()) {
            return $written;
        }

        return Result::success('Owed the listing of subtitle tracks.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Owes the videos made from an owed one in its place, and says whether it was owed. The old row
     * goes whether or not one of the new videos is live.
     *
     * @param list<int> $newMediaFileIds
     * @param EmbeddedTrackFacts|null $facts what the task recorded of the tracks it added, or null when
     *                                       the new video holds none, as a restored original does not
     * @return Result<bool>
     */
    public function follow(int $oldMediaFileId, array $newMediaFileIds, ?EmbeddedTrackFacts $facts): Result
    {
        $taken = $this->runner->executeReturning(
            'DELETE FROM scan_owed_work_items WHERE reason = :reason AND subject_id = :old RETURNING detail',
            [':reason' => [OwedWorkLedger::TRACK_LISTING, SQLITE3_TEXT], ':old' => [$oldMediaFileId, SQLITE3_INTEGER]],
            'Take the owed listing of a replaced video',
            self::category(),
        );
        if ($taken->isFailure()) {
            return $taken;
        }
        $row = $taken->getValue()[0] ?? null;
        if ($row === null) {
            return Result::successWithBool(false, 'No listing of the video\'s subtitle tracks is owed.', LogLevel::Debug)->withCategory(self::category());
        }
        $owed = $this->owe($newMediaFileIds, $facts === null ? new TracksATaskAdded() : TracksATaskAdded::fromDetail(RowCast::string($row['detail'] ?? null))->after($facts));

        return $owed->isFailure() ? $owed : Result::successWithBool(true, 'The owed listing follows the new video.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * Takes the owed videos among these, or every owed video when none are given, and returns
     * the subtitle tracks a task added to it, by the id of each that is still live. Each
     * taken row is deleted, so a video is listed once. The row of a video in the trash is not taken.
     *
     * @param list<int>|null $mediaFileIds
     * @return Result<array<int, TracksATaskAdded>>
     */
    public function take(?array $mediaFileIds = null): Result
    {
        $chunks = $mediaFileIds === null ? [null] : array_chunk(array_values(array_unique($mediaFileIds)), self::CHUNK);
        $taken = [];
        foreach ($chunks as $chunk) {
            $in = $chunk === null ? SqlFragment::raw('1 = 1') : SqlFragment::inList('subject_id', $chunk, new SqlPlaceholderAllocator());
            $deleted = $this->runner->executeReturning(
                'DELETE FROM scan_owed_work_items WHERE reason = :reason AND ' . $in->sql . self::NOT_IN_THE_TRASH . ' RETURNING subject_id, detail',
                [...$in->bindings, ':reason' => [OwedWorkLedger::TRACK_LISTING, SQLITE3_TEXT]],
                'Take owed listings of subtitle tracks',
                self::category(),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $added = [];
            foreach ($deleted->getValue() as $row) {
                $added[RowCast::int($row['subject_id'] ?? null)] = TracksATaskAdded::fromDetail(RowCast::string($row['detail'] ?? null));
            }
            $ids = array_keys($added);
            if ($ids === []) {
                continue;
            }
            $live = SqlFragment::inList('id', $ids, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                // One id of each video in a chunk, which holds at most CHUNK ids.
                'SELECT /* bulk-read-allow */ id FROM media_files WHERE deleted_at IS NULL AND ' . $live->sql,
                $live->bindings,
                'Read which owed videos are live',
                self::category(),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $id = RowCast::int($row['id'] ?? null);
                $taken[$id] = $added[$id] ?? new TracksATaskAdded();
            }
        }

        return Result::successWithArray($taken, 'Took ' . CountFormatter::withNoun(count($taken), 'owed listing', 'owed listings') . ' of subtitle tracks.', LogLevel::Debug)->withCategory(self::category());
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
