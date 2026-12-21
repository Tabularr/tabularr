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

/**
 * The videos whose subtitle tracks the New Subtitles page still owes a listing, the rows of the
 * reason {@see OwedWorkLedger::TRACK_LISTING} in the owed work ledger, whose subject is the media
 * file id.
 *
 * A scan notes each video it found new or changed, and lists the video's subtitle tracks once
 * MediaInfo has read them. A read that failed, as one of a file still being copied does, would
 * leave the video noted only in the memory of a scan that ends, so the scan owes the listing
 * here, and a later scan whose gap fill reads the video's MediaInfo takes it and lists the
 * tracks. A row of a video that is gone is dropped when it is taken.
 */
class OwedTrackListingRepository
{
    /** The ids one statement names, below SQLite's limit of bound values. */
    private const int CHUNK = 500;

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
     * @return Result<null>
     */
    public function owe(array $mediaFileIds): Result
    {
        $now = DbClock::now();
        $chunks = array_chunk(array_values(array_unique($mediaFileIds)), self::CHUNK);
        if ($chunks === []) {
            return Result::success('No listing of subtitle tracks to owe.', LogLevel::Debug)->withCategory(self::category());
        }
        $written = $this->ledger->write(function (int $seq) use ($chunks, $now): Result {
            foreach ($chunks as $chunk) {
                $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
                $written = $this->runner->execute(
                    'INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, written_at, written_seq)
                     SELECT :reason, \'\', id, \'\', :now, :seq FROM media_files WHERE deleted_at IS NULL AND ' . $in->sql . '
                     ON CONFLICT(reason, source, subject_id, subject_path) DO NOTHING',
                    [...$in->bindings, ':reason' => [OwedWorkLedger::TRACK_LISTING, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT], ':seq' => [$seq, SQLITE3_INTEGER]],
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
     * Takes the owed videos among these, or every owed video when none are given, and returns
     * those that are still live. Each taken row is deleted, so a video is listed once.
     *
     * @param list<int>|null $mediaFileIds
     * @return Result<list<int>>
     */
    public function take(?array $mediaFileIds = null): Result
    {
        $chunks = $mediaFileIds === null ? [null] : array_chunk(array_values(array_unique($mediaFileIds)), self::CHUNK);
        $taken = [];
        foreach ($chunks as $chunk) {
            $in = $chunk === null ? SqlFragment::raw('1 = 1') : SqlFragment::inList('subject_id', $chunk, new SqlPlaceholderAllocator());
            $deleted = $this->runner->executeReturning(
                'DELETE FROM scan_owed_work_items WHERE reason = :reason AND ' . $in->sql . ' RETURNING subject_id',
                [...$in->bindings, ':reason' => [OwedWorkLedger::TRACK_LISTING, SQLITE3_TEXT]],
                'Take owed listings of subtitle tracks',
                self::category(),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $ids = array_map(static fn(array $row): int => RowCast::int($row['subject_id'] ?? null), $deleted->getValue());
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
                $taken[] = RowCast::int($row['id'] ?? null);
            }
        }

        return Result::successWithArray($taken, 'Took ' . CountFormatter::withNoun(count($taken), 'owed listing', 'owed listings') . ' of subtitle tracks.', LogLevel::Debug)->withCategory(self::category());
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
