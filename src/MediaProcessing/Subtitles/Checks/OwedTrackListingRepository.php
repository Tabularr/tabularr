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
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * `runtime.media_file_owed_track_listings`, the videos whose subtitle tracks the New Subtitles
 * page still owes a listing.
 *
 * A scan notes each video it found new or changed, and lists the video's subtitle tracks once
 * MediaInfo has read them. A read that failed, as one of a file still being copied does, would
 * leave the video noted only in the memory of a scan that ends, so the scan owes the listing
 * here, and a later scan whose gap fill reads the video's MediaInfo takes it and lists the
 * tracks. A row of a video that is gone is dropped when it is taken. Losing the table loses only
 * the listing of those tracks, so it lives in runtime.db.
 */
class OwedTrackListingRepository
{
    /** The ids one statement names, below SQLite's limit of bound values. */
    private const int CHUNK = 500;

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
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
        foreach (array_chunk(array_values(array_unique($mediaFileIds)), self::CHUNK) as $chunk) {
            $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
            $written = $this->runner->execute(
                'INSERT OR IGNORE INTO "runtime"."media_file_owed_track_listings" (media_file_id, owed_at)
                 SELECT id, :now FROM media_files WHERE deleted_at IS NULL AND ' . $in->sql,
                [...$in->bindings, ':now' => [$now, SQLITE3_TEXT]],
                'Owe the listing of subtitle tracks',
                self::category(),
            );
            if ($written->isFailure()) {
                return $written;
            }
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
            $in = $chunk === null ? SqlFragment::raw('1 = 1') : SqlFragment::inList('media_file_id', $chunk, new SqlPlaceholderAllocator());
            $deleted = $this->runner->executeReturning(
                'DELETE FROM "runtime"."media_file_owed_track_listings" WHERE ' . $in->sql . ' RETURNING media_file_id',
                $in->bindings,
                'Take owed listings of subtitle tracks',
                self::category(),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $ids = array_map(static fn(array $row): int => RowCast::int($row['media_file_id'] ?? null), $deleted->getValue());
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

        return Result::successWithArray($taken, 'Took ' . count($taken) . ' owed listing(s) of subtitle tracks.', LogLevel::Debug)->withCategory(self::category());
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
