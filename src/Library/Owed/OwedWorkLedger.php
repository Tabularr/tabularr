<?php

declare(strict_types=1);

namespace App\Library\Owed;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * The ledger of the work a library scan and the background tasks owe, the `scan_owed_work_items` table of the
 * main database, which the repository of each kind of owed work writes and reads by its reason.
 *
 * One row is a subject a later pass owes something: the reason says what and whether the subject is
 * `subject_id` or `subject_path`, the source names who drains it when more than one does, `detail`
 * holds what the reason needs beside the subject, `attempts` counts the tries that failed, and
 * `due_at` is when the next try may run. Each write takes the next number of the ledger's sequence
 * as its `written_seq` inside the same transaction, so a pass that read rows at one number and
 * ends them later ends only the rows no write touched since, whatever the clock says. See
 * {@see \App\Core\Database\Schema\CurrentSchema::owedWorkStatements()}.
 */
final class OwedWorkLedger
{
    /** The titles a library scan owes a read by every source, after a read outside a scan changed them. Subject: the title folder. Detail: the file category. */
    public const string TITLE_READ = 'scan-title-read';

    /** The videos whose subtitle tracks New Subtitles owes a listing. Subject: the media file id. */
    public const string TRACK_LISTING = 'subtitle-track-listing';

    /** The scans whose canonical merge has not committed. Subject: the job id, 0 for a scan with no job and a schema step. */
    public const string CANONICAL_MERGE = 'canonical-merge';

    /** The titles a metadata provider owes an answer. Source: the connection id. Subject: the media title id. Detail: `credits` when the fetch asks for the cast. */
    public const string PROVIDER_FETCH = 'provider-fetch';

    /** The connections whose recent changes a run or a scan could not read, which a run reads once each answers again. Source: the connection's config key. */
    public const string RECENT_CHANGES_READ = 'recent-changes-read';

    /** The name of the ledger's sequence in `scan_owed_sequences`. */
    private const string SEQUENCE = 'scan_owed_work_items';

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Runs one write of the ledger with the next number of its sequence, in one transaction, or in a
     * savepoint of the caller's.
     *
     * @template T
     * @param callable(int): Result<T> $write
     * @return Result<T>
     */
    public function write(callable $write, string $context): Result
    {
        return $this->transactions->runSavepoint(
            function () use ($write, $context): Result {
                $next = $this->runner->executeReturning(
                    'UPDATE scan_owed_sequences SET value = value + 1 WHERE name = :name RETURNING value',
                    [':name' => [self::SEQUENCE, SQLITE3_TEXT]],
                    $context . ' (sequence)',
                    LogCategory::forClass(self::class),
                );
                if ($next->isFailure()) {
                    return $next;
                }
                $row = $next->getValue()[0] ?? null;
                if (!is_array($row)) {
                    return Result::databaseFailure('The owed work ledger has no sequence.')->withCategory(LogCategory::forClass(self::class));
                }

                return $write(RowCast::int($row['value'] ?? null));
            },
            $context,
        );
    }

    /**
     * The number of the ledger's last write, which a pass that reads rows now passes back when it
     * ends them.
     *
     * @return Result<int>
     */
    public function lastWrite(): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT value FROM scan_owed_sequences WHERE name = :name',
            [':name' => [self::SEQUENCE, SQLITE3_TEXT]],
            'owed work sequence',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $value = $row->getValue();

        return Result::successWithInt(is_array($value) ? RowCast::int($value['value'] ?? null) : 0, 'Read the owed work sequence.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
