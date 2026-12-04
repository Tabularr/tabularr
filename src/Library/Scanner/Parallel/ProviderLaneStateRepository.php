<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * `runtime.scan_provider_lane_states`, what a metadata provider lane keeps while its process has
 * ended to wait for the scan's media managers and media servers. See
 * docs/LIBRARY_SCAN_CONTRACT.md "A provider's lane".
 *
 * One row holds one lane of one scan run, keyed by the run's lane folder name, which no other run
 * shares. The scan deletes its rows when it ends, whichever way it ends, through
 * {@see forgetRun()}, and a scan whose process was killed before it could is cleaned up by the
 * next scan's start through {@see forgetRunsOfEndedScans()}. A lost row costs the lane its rounds
 * and never a title, because the lane then treats every title of its scope as due.
 */
class ProviderLaneStateRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Saves one lane's state, in place of any it saved before.
     *
     * @param array<string, mixed> $state
     * @return Result<null>
     */
    public function save(string $runKey, string $lane, ProcessIdentity $owner, array $state): Result
    {
        $encoded = Json::encodeStored($state);
        if ($encoded === null) {
            return Result::invalidJsonFailure('Could not encode the ' . $lane . ' lane\'s state.')->withCategory(LogCategory::forClass(self::class));
        }
        $saved = $this->runner->execute(
            'INSERT OR REPLACE INTO "runtime"."scan_provider_lane_states" (run_key, lane, owner_pid, owner_mark, state_json, saved_at)
             VALUES (:run_key, :lane, :owner_pid, :owner_mark, :state_json, :saved_at)',
            [
                ':run_key' => [$runKey, SQLITE3_TEXT],
                ':lane' => [$lane, SQLITE3_TEXT],
                ':owner_pid' => [$owner->pid, SQLITE3_INTEGER],
                ':owner_mark' => [$owner->startMark, SQLITE3_TEXT],
                ':state_json' => [$encoded, SQLITE3_TEXT],
                ':saved_at' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'save a provider lane state',
            LogCategory::forClass(self::class),
        );

        /** @var Result<null> */
        return $saved->isFailure() ? $saved : Result::success('Provider lane state saved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One lane's saved state, or an empty array when there is none or it cannot be read as a
     * state. A saved state is never empty.
     *
     * @return Result<array<array-key, mixed>>
     */
    public function load(string $runKey, string $lane): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT state_json FROM "runtime"."scan_provider_lane_states" WHERE run_key = :run_key AND lane = :lane',
            [':run_key' => [$runKey, SQLITE3_TEXT], ':lane' => [$lane, SQLITE3_TEXT]],
            'read a provider lane state',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $json = $row->getValue() === null ? '' : RowCast::string($row->getValue()['state_json'] ?? null);
        /** @var mixed $state */
        $state = $json === '' ? null : Json::decodeStored($json, $jsonError);

        return Result::successWithArray(is_array($state) ? $state : [], 'Provider lane state read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes every lane state of one scan run.
     *
     * @return Result<int> How many rows went.
     */
    public function forgetRun(string $runKey): Result
    {
        return $this->runner->execute(
            'DELETE FROM "runtime"."scan_provider_lane_states" WHERE run_key = :run_key',
            [':run_key' => [$runKey, SQLITE3_TEXT]],
            'forget a scan run\'s provider lane states',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes the lane states of every other scan run whose scanning process is gone, which a
     * scan killed before its end leaves. A process whose presence cannot be confirmed keeps its
     * rows, because deleting a running scan's state would cost that scan its rounds.
     *
     * @param ?\Closure(ProcessIdentity): ProcessPresence $presence Defaults to {@see ProcessIdentity::presence()}.
     * @return Result<int> How many rows went.
     */
    public function forgetRunsOfEndedScans(string $keepRunKey, ?\Closure $presence = null): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT DISTINCT run_key, owner_pid, owner_mark FROM "runtime"."scan_provider_lane_states" WHERE run_key <> :keep',
            [':keep' => [$keepRunKey, SQLITE3_TEXT]],
            'list other scan runs\' provider lane states',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $presence ??= static fn(ProcessIdentity $owner): ProcessPresence => $owner->presence();
        $forgotten = 0;
        foreach ($rows->getValue() as $row) {
            $owner = new ProcessIdentity(RowCast::int($row['owner_pid'] ?? null), RowCast::string($row['owner_mark'] ?? null));
            if ($presence($owner) !== ProcessPresence::Gone) {
                continue;
            }
            $deleted = $this->forgetRun(RowCast::string($row['run_key'] ?? null));
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $forgotten += $deleted->getValue();
        }

        return Result::successWithInt($forgotten, 'Ended scans\' provider lane states forgotten.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
