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
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;

/**
 * The titles that changed outside a library scan in a way the media managers and the media
 * servers have not read, which the next Library Scan over them enters in its changed-title
 * ledger. They are the rows of the reason {@see OwedWorkLedger::TITLE_READ} in the owed work
 * ledger, whose subject is the title folder and whose detail is the file category.
 *
 * Read Missing MediaInfo writes them. A music file a scan indexed without MediaInfo stays on the
 * album its folder names, because only its tags name its album, and the task that reads it later
 * places it on its album. The scan's own MediaInfo step enters such a title in its ledger, so
 * every source reads it in that scan, and the task has no ledger to write into. Each row keeps
 * the category of the files that changed the title, as the ledger takes it, so only the sources
 * that read such files read the title.
 *
 * A scan takes the rows inside its folders when it begins and ends them once it finishes, so a
 * scan that stops partway leaves them for the next. A row written again while a scan runs takes
 * a later number of the ledger's sequence than the scan read, and is kept.
 */
class ScanOwedTitleReadRepository
{
    private readonly SqliteStatementRunner $runner;
    private readonly OwedWorkLedger $ledger;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory, OwedWorkLedger $ledger)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->ledger = $ledger;
    }

    /**
     * Owes a read of each live title among `$titleIds`, for files of `$fileCategory`. A title
     * already owed takes the new write's number, so a scan that read it before this write keeps it.
     *
     * @param list<int> $titleIds
     * @return Result<int> the rows written
     */
    public function owe(array $titleIds, string $fileCategory, string $now): Result
    {
        $ids = array_values(array_unique(array_filter($titleIds, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return Result::successWithInt(0, 'No title read to owe.', LogLevel::Debug);
        }

        return $this->ledger->write(function (int $seq) use ($ids, $fileCategory, $now): Result {
            $written = 0;
            foreach (array_chunk($ids, 400) as $chunk) {
                $in = SqlFragment::inList('mt.id', $chunk, new SqlPlaceholderAllocator());
                $result = $this->runner->execute(
                    'INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
                     SELECT :reason, \'\', 0, mt.title_path, :category, :now, :seq FROM media_titles mt
                      WHERE ' . $in->sql . ' AND mt.title_path <> \'\'
                     ON CONFLICT(reason, source, subject_id, subject_path) DO UPDATE SET written_at = excluded.written_at, written_seq = excluded.written_seq,
                        detail = CASE WHEN detail = excluded.detail THEN detail ELSE NULL END',
                    [...$in->bindings, ':reason' => [OwedWorkLedger::TITLE_READ, SQLITE3_TEXT], ':category' => [$fileCategory, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT], ':seq' => [$seq, SQLITE3_INTEGER]],
                    'owe scan title reads',
                    LogCategory::forClass(self::class),
                );
                if ($result->isFailure()) {
                    return $result;
                }
                $written += $result->getValue();
            }

            return Result::successWithInt($written, 'Owed the next library scan a read of ' . CountFormatter::withNoun($written, 'title', 'titles') . '.', LogLevel::Debug);
        }, 'owe scan title reads');
    }

    /**
     * The number of the ledger's last write, which a scan reads before {@see all()} and passes to
     * {@see settle()}, so a row written after the read is kept.
     *
     * @return Result<int>
     */
    public function lastWrite(): Result
    {
        return $this->ledger->lastWrite();
    }

    /**
     * Every owed title with the category of the files that changed it, null when files of more
     * than one category did. The rows hold what one run of Read Missing MediaInfo placed, so a
     * scan reads them whole and keeps the titles inside its folders.
     *
     * @return Result<array<string, ?string>> title path => file category
     */
    public function all(): Result
    {
        $fetch = $this->runner->fetchAll(
            'SELECT subject_path, detail FROM scan_owed_work_items WHERE reason = :reason',
            [':reason' => [OwedWorkLedger::TITLE_READ, SQLITE3_TEXT]],
            'scan owed title reads',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        $out = [];
        foreach ($fetch->getValue() as $row) {
            $out[RowCast::string($row['subject_path'] ?? null)] = RowCast::nullableString($row['detail'] ?? null);
        }

        return Result::successWithArray($out);
    }

    /**
     * Ends the rows of `$titlePaths` that no write touched after the ledger's write `$takenSeq`,
     * which a scan that read them passes once it finished.
     *
     * @param list<string> $titlePaths
     * @return Result<int> the rows ended
     */
    public function settle(array $titlePaths, int $takenSeq): Result
    {
        $ended = 0;
        foreach (array_chunk(array_values(array_unique($titlePaths)), 400) as $chunk) {
            $in = SqlFragment::inList('subject_path', $chunk, new SqlPlaceholderAllocator());
            // A title read is written with no source and subject 0, which the query names so that the
            // ledger's key seeks each title, where the reason alone would read every owed title read.
            $result = $this->runner->execute(
                "DELETE FROM scan_owed_work_items WHERE reason = :reason AND source = '' AND subject_id = 0 AND " . $in->sql . ' AND written_seq <= :taken_seq',
                [...$in->bindings, ':reason' => [OwedWorkLedger::TITLE_READ, SQLITE3_TEXT], ':taken_seq' => [$takenSeq, SQLITE3_INTEGER]],
                'settle scan title reads',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $ended += $result->getValue();
        }

        return Result::successWithInt($ended, 'Settled ' . CountFormatter::withNoun($ended, 'title read', 'title reads') . ' owed to a library scan.', LogLevel::Debug);
    }
}
