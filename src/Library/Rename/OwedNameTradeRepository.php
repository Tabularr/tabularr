<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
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
 * there. A run that ends in between leaves the row, and the trade is finished without it. What is
 * written before a file moves is on the disk before it does, so a computer that loses its power right
 * after the move still finds the row, because otherwise nothing would know of the hidden folder.
 */
final class OwedNameTradeRepository
{
    private readonly SqliteStatementRunner $runner;

    private readonly SqliteConnection $db;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly OwedWorkLedger $ledger,
        public readonly OwedRenameRows $rows,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Writes a trade of `$members` down, by the process `$writer` for the run it is in, and gives the row's id.
     *
     * @param list<NameTradeMember> $members
     * @param bool $restores Whether the trade gives the files back the names they had, as an undo does.
     * @return Result<int>
     */
    public function write(array $members, ProcessIdentity $writer, int $now, bool $restores = false): Result
    {
        $category = LogCategory::forClass(self::class);
        $json = Json::encodeStored(OwedNameTrade::stored($members, [], []) + [
            'worker_pid' => $writer->pid,
            'worker_start_mark' => $writer->startMark,
            'written_at' => $now,
            'restores' => $restores,
        ] + $this->rows->noteOf(array_map(static fn(NameTradeMember $member): string => dirname($member->oldPath), $members))->stored());
        if ($json === null) {
            return Result::invalidJsonFailure('The trade of names could not be written as JSON: ' . json_last_error_msg())->withCategory($category);
        }
        $rows = $this->db->withSyncedCommits(fn(): Result => $this->ledger->write(fn(int $seq): Result => $this->runner->executeReturning(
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
        ), 'write down a trade of names'));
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
        $changed = $this->db->withSyncedCommits(fn(): Result => $this->runner->execute(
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
        ));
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
        return $this->db->withSyncedCommits(fn(): Result => $this->set($id, '$.moving', (string) $place, 'write down which file of a trade of names goes to another folder'));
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
     * Writes down the path each member gets, before the first file that waits is given one, so a stop
     * after the last of them leaves where every file is.
     *
     * @param array<int, string> $at
     * @return Result<null>
     */
    public function planned(int $id, array $at): Result
    {
        $json = Json::encodeStored((object) $at);

        return $json === null
            ? Result::invalidJsonFailure('The paths the files of a trade of names get could not be written as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class))
            : $this->db->withSyncedCommits(fn(): Result => $this->set($id, '$.planned', $json, 'write down the paths the files of a trade of names get'));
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
}
