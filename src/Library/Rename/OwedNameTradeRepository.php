<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;

/**
 * The trades of names that tasks wrote down before they put a file aside, the rows of the reason
 * {@see OwedWorkLedger::NAME_TRADE} in the owed work ledger.
 *
 * {@see NameTrades} writes a trade here before it moves anything, writes each file it puts aside
 * before it does, and deletes the row once every file has a name of its own and the library lists it
 * there. A run that ends in between leaves the row, and the trade is finished without it.
 */
final class OwedNameTradeRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly OwedWorkLedger $ledger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Writes a trade of `$members` down, by the process `$writer` for the run `$jobId`, and gives the row's id.
     *
     * @param list<NameTradeMember> $members
     * @return Result<int>
     */
    public function write(array $members, ProcessIdentity $writer, int $now, int $jobId = 0): Result
    {
        $category = LogCategory::forClass(self::class);
        $json = Json::encodeStored(OwedNameTrade::stored($members, [], []) + [
            'worker_pid' => $writer->pid,
            'worker_start_mark' => $writer->startMark,
            'written_at' => $now,
            'unfinished_since' => 0,
            'job_id' => $jobId,
        ]);
        if ($json === null) {
            return Result::invalidJsonFailure('The trade of names could not be written as JSON: ' . json_last_error_msg())->withCategory($category);
        }
        $rows = $this->ledger->write(fn(int $seq): Result => $this->runner->executeReturning(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             VALUES (:reason, '', :seq, :folder, json(:trade_json), datetime(:now, 'unixepoch'), :seq)
             RETURNING subject_id AS id",
            [
                ':reason' => [OwedWorkLedger::NAME_TRADE, SQLITE3_TEXT],
                ':seq'    => [$seq, SQLITE3_INTEGER],
                ':folder' => [dirname($members[0]->oldPath), SQLITE3_TEXT],
                ':trade_json' => [$json, SQLITE3_TEXT],
                ':now'    => [$now, SQLITE3_INTEGER],
            ],
            'write down a trade of names',
            $category,
        ), 'write down a trade of names');
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithInt(RowCast::int($rows->getValue()[0]['id'] ?? 0), 'A trade of ' . count($members) . ' names written down.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Writes what the trade has put aside, or is about to, and what it gives back.
     *
     * @param list<NameTradeAside> $asides
     * @param array<int, string> $back
     * @return Result<null>
     */
    public function update(int $id, array $asides, array $back): Result
    {
        $category = LogCategory::forClass(self::class);
        $stored = OwedNameTrade::stored([], $asides, $back);
        $json = Json::encodeStored(['asides' => $stored['asides'], 'back' => $stored['back']]);
        if ($json === null) {
            return Result::invalidJsonFailure('The files a trade of names puts aside could not be written as JSON: ' . json_last_error_msg())->withCategory($category);
        }
        $changed = $this->runner->execute(
            "UPDATE scan_owed_work_items
                SET detail = json_set(detail, '$.asides', json_extract(:json, '$.asides'), '$.back', json_extract(:json, '$.back'))
              WHERE reason = :reason AND subject_id = :id",
            [
                ':json'   => [$json, SQLITE3_TEXT],
                ':reason' => [OwedWorkLedger::NAME_TRADE, SQLITE3_TEXT],
                ':id'     => [$id, SQLITE3_INTEGER],
            ],
            'write down what a trade of names puts aside',
            $category,
        );
        if ($changed->isFailure()) {
            return $changed;
        }
        if ($changed->getValue() !== 1) {
            return Result::databaseFailure('The trade of names of row ' . $id . ' is not in the ledger any more.')->withCategory($category);
        }

        return Result::success(count($asides) . ' files of the trade of row ' . $id . ' written down.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Writes that the file of member `$place` is about to go to another folder, where a move can be a
     * copy that a stop leaves at both ends.
     *
     * @return Result<null>
     */
    public function moving(int $id, int $place): Result
    {
        return $this->set($id, '$.moving', (string) $place, 'write down which file of a trade of names goes to another folder');
    }

    /**
     * Writes where every file of the trade ended, so a stop before the library lists them there leaves
     * that to the process that finishes the trade.
     *
     * @return Result<null>
     */
    public function ended(int $id, NameTradeEnd $end): Result
    {
        $json = Json::encodeStored(OwedNameTrade::storedEnd($end));

        return $json === null
            ? Result::invalidJsonFailure('Where the files of a trade of names ended could not be written as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class))
            : $this->set($id, '$.ended', $json, 'write down where the files of a trade of names ended');
    }

    /**
     * Sets one value of a row's detail from its JSON text.
     *
     * @return Result<null>
     */
    private function set(int $id, string $path, string $json, string $what): Result
    {
        $changed = $this->runner->execute(
            'UPDATE scan_owed_work_items SET detail = json_set(detail, :path, json(:json)) WHERE reason = :reason AND subject_id = :id',
            [
                ':path'   => [$path, SQLITE3_TEXT],
                ':json'   => [$json, SQLITE3_TEXT],
                ':reason' => [OwedWorkLedger::NAME_TRADE, SQLITE3_TEXT],
                ':id'     => [$id, SQLITE3_INTEGER],
            ],
            $what,
            LogCategory::forClass(self::class),
        );
        if ($changed->isFailure()) {
            return $changed;
        }

        return $changed->getValue() === 1
            ? Result::success('Row ' . $id . ' written down.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::databaseFailure('The trade of names of row ' . $id . ' is not in the ledger any more.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes a row once every file of the trade has a name of its own.
     *
     * @return Result<null>
     */
    public function delete(int $id): Result
    {
        $deleted = $this->runner->execute(
            'DELETE FROM scan_owed_work_items WHERE reason = :reason AND subject_id = :id',
            [':reason' => [OwedWorkLedger::NAME_TRADE, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
            'delete a finished trade of names',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }

        return Result::success('The trade of names of row ' . $id . ' is done.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every row, oldest first, those of runs still at work included, so a caller asks
     * {@see OwedNameTrade::$writer} whether the run that wrote it ended.
     *
     * @return Result<list<OwedNameTrade>>
     */
    public function all(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT subject_id AS id, detail FROM scan_owed_work_items WHERE reason = :reason ORDER BY subject_id',
            [':reason' => [OwedWorkLedger::NAME_TRADE, SQLITE3_TEXT]],
            'read the unfinished trades of names',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(OwedNameTrade::fromRow(...), $rows->getValue()), 'The unfinished trades of names are read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Takes a row over for the process `$taker` while it still names the process `$from`, and says
     * whether it did, so of two runs that start at once only one finishes the trade.
     *
     * @return Result<bool>
     */
    public function takeOver(int $id, ProcessIdentity $from, ProcessIdentity $taker): Result
    {
        $changed = $this->runner->execute(
            "UPDATE scan_owed_work_items SET detail = json_set(detail, '$.worker_pid', :pid, '$.worker_start_mark', :mark)
              WHERE reason = :reason AND subject_id = :id
                AND json_extract(detail, '$.worker_pid') = :from_pid AND json_extract(detail, '$.worker_start_mark') = :from_mark",
            [
                ':reason'    => [OwedWorkLedger::NAME_TRADE, SQLITE3_TEXT],
                ':pid'       => [$taker->pid, SQLITE3_INTEGER],
                ':mark'      => [$taker->startMark, SQLITE3_TEXT],
                ':id'        => [$id, SQLITE3_INTEGER],
                ':from_pid'  => [$from->pid, SQLITE3_INTEGER],
                ':from_mark' => [$from->startMark, SQLITE3_TEXT],
            ],
            'take over the trade of names of a stopped run',
            LogCategory::forClass(self::class),
        );
        if ($changed->isFailure()) {
            return $changed;
        }

        return Result::successWithBool($changed->getValue() === 1, 'Row ' . $id . ($changed->getValue() === 1 ? ' taken over.' : ' was taken over by another run.'), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Notes `$now`, a Unix time, as the time at which a run first could not finish the trade, unless
     * an earlier run noted one.
     *
     * @return Result<null>
     */
    public function markUnfinished(int $id, int $now): Result
    {
        $changed = $this->runner->execute(
            "UPDATE scan_owed_work_items SET detail = json_set(detail, '$.unfinished_since', :now)
              WHERE reason = :reason AND subject_id = :id AND json_extract(detail, '$.unfinished_since') = 0",
            [':reason' => [OwedWorkLedger::NAME_TRADE, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_INTEGER]],
            'note since when a trade of names could not be finished',
            LogCategory::forClass(self::class),
        );
        if ($changed->isFailure()) {
            return $changed;
        }

        return Result::success('The trade of names of row ' . $id . ' waits for a later run.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
