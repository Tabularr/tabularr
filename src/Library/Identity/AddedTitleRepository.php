<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * SQL owner for the titles a scan added, read by their ids against the scan's starting id.
 *
 * `media_titles.id` is `AUTOINCREMENT`, so the ids above the highest one a scan saw when it
 * started are the titles created since. A title created inside a transaction that rolled back
 * is not there to read.
 */
class AddedTitleRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /** @return Result<int> The highest title id, or 0 for an empty library. */
    public function highestTitleId(): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT COALESCE(MAX(id), 0) AS highest FROM media_titles',
            [],
            'highestTitleId',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithInt(RowCast::int($row->getValue()['highest'] ?? 0), '', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Streams every title above $startId that holds a live file to $onTitle, in id order.
     * A library's first scan can add tens of thousands, so they are not held at once.
     *
     * The joins are written as `CROSS JOIN` so the plan starts from the id range. With the
     * library's statistics the planner otherwise walks every live file, about 70 ms against 1 ms
     * for 74 new titles on a 138,000-file library.
     *
     * @param callable(AddedTitle): void $onTitle
     * @return Result<int> The number of titles streamed.
     */
    public function eachTitleAbove(int $startId, callable $onTitle): Result
    {
        return $this->runner->fetchUntil(
            'SELECT t.id, t.title, t.title_path, MIN(f.library_id) AS library_id, l.name AS library_name
               FROM media_titles t
              CROSS JOIN media_items i ON i.media_title_id = t.id
              CROSS JOIN media_files f ON f.media_item_id = i.id AND f.deleted_at IS NULL
               LEFT JOIN libraries l ON l.id = f.library_id
              WHERE t.id > :start
              GROUP BY t.id
              ORDER BY t.id',
            [':start' => [$startId, SQLITE3_INTEGER]],
            'eachTitleAbove',
            static function (array $row) use ($onTitle): bool {
                $onTitle(AddedTitle::fromRow($row));
                return true;
            },
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Whether the library holds a live file of a title at or below $startId, which is what
     * makes a scan of it something other than its first.
     *
     * The library's live-file index walks its files oldest first, so a library that held
     * titles before answers on its first row.
     *
     * @return Result<bool>
     */
    public function holdsTitlesUpTo(int $libraryId, int $startId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT 1 AS held
               FROM media_files f INDEXED BY idx_media_files_library_live
              CROSS JOIN media_items i ON i.id = f.media_item_id
              WHERE f.library_id = :library AND f.deleted_at IS NULL AND i.media_title_id <= :start',
            [':library' => [$libraryId, SQLITE3_INTEGER], ':start' => [$startId, SQLITE3_INTEGER]],
            'holdsTitlesUpTo',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithBool($row->getValue() !== null, '', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
