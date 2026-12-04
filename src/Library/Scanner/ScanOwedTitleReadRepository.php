<?php

declare(strict_types=1);

namespace App\Library\Scanner;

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
 * `runtime.scan_owed_title_reads`, the titles that changed outside a library scan in a way the
 * media managers and the media servers have not read, which the next Library Scan over them
 * enters in its changed-title ledger.
 *
 * Read Missing MediaInfo writes it. A music file a scan indexed without MediaInfo stays on the
 * album its folder names, because only its tags name its album, and the task that reads it later
 * places it on its album. The scan's own MediaInfo step enters such a title in its ledger, so
 * every source reads it in that scan, and the task has no ledger to write into. Each row keeps
 * the category of the files that changed the title, as the ledger takes it, so only the sources
 * that read such files read the title.
 *
 * A scan takes the rows inside its folders when it begins and ends them once it finishes, so a
 * scan that stops partway leaves them for the next. A row written again while a scan runs is
 * newer than the scan's start and is kept.
 *
 * Rows live in `runtime.db`, because losing them costs a Scan & Update and they have no business
 * in a backup.
 */
class ScanOwedTitleReadRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Owes a read of each live title among `$titleIds`, for files of `$fileCategory`. A title
     * already owed takes the new time, so a scan that began before this write keeps the row.
     *
     * @param list<int> $titleIds
     * @return Result<int> the rows written
     */
    public function owe(array $titleIds, string $fileCategory, string $now): Result
    {
        $ids = array_values(array_unique(array_filter($titleIds, static fn(int $id): bool => $id > 0)));
        $written = 0;
        foreach (array_chunk($ids, 400) as $chunk) {
            $in = SqlFragment::inList('mt.id', $chunk, new SqlPlaceholderAllocator());
            $result = $this->runner->execute(
                'INSERT INTO "runtime"."scan_owed_title_reads" (title_path, file_category, owed_at)
                 SELECT mt.title_path, :category, :now FROM media_titles mt
                  WHERE ' . $in->sql . ' AND mt.title_path <> \'\'
                 ON CONFLICT(title_path) DO UPDATE SET owed_at = excluded.owed_at,
                    file_category = CASE WHEN file_category = excluded.file_category THEN file_category ELSE NULL END',
                [...$in->bindings, ':category' => [$fileCategory, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT]],
                'owe scan title reads',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $written += $result->getValue();
        }

        return Result::successWithInt($written, 'Owed the next library scan a read of ' . $written . ' title(s).', LogLevel::Debug);
    }

    /**
     * Every owed title with the category of the files that changed it, null when files of more
     * than one category did. The table holds what one run of Read Missing MediaInfo placed, so a
     * scan reads it whole and keeps the titles inside its folders.
     *
     * @return Result<array<string, ?string>> title path => file category
     */
    public function all(): Result
    {
        $fetch = $this->runner->fetchAll(
            'SELECT title_path, file_category FROM "runtime"."scan_owed_title_reads"',
            [],
            'scan owed title reads',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $out = [];
        foreach ($fetch->getValue() as $row) {
            $out[RowCast::string($row['title_path'] ?? null)] = RowCast::nullableString($row['file_category'] ?? null);
        }

        return Result::successWithArray($out);
    }

    /**
     * Ends the rows of `$titlePaths` written no later than `$takenAt`, which a scan that read
     * them passes once it finished.
     *
     * @param list<string> $titlePaths
     * @return Result<int> the rows ended
     */
    public function settle(array $titlePaths, string $takenAt): Result
    {
        $ended = 0;
        foreach (array_chunk(array_values(array_unique($titlePaths)), 400) as $chunk) {
            $in = SqlFragment::inList('title_path', $chunk, new SqlPlaceholderAllocator());
            $result = $this->runner->execute(
                'DELETE FROM "runtime"."scan_owed_title_reads" WHERE ' . $in->sql . ' AND owed_at <= :taken_at',
                [...$in->bindings, ':taken_at' => [$takenAt, SQLITE3_TEXT]],
                'settle scan title reads',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $ended += $result->getValue();
        }

        return Result::successWithInt($ended, 'Settled ' . $ended . ' title read(s) owed to a library scan.', LogLevel::Debug);
    }
}
