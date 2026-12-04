<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * The requests each trigger received, in `runtime.trigger_receipts`, and the newest one the
 * API token check refused, in `runtime.trigger_refusals`, with the refused calls the health
 * list counts.
 *
 * The rows live in runtime.db, because the app produces them about itself and losing them
 * loses no configuration. Each insert prunes the trigger to its newest
 * {@see SettingsRegistry::TRIGGER_RECEIPTS_KEPT} rows, so the table never needs a sweep.
 * A refusal replaces the trigger's previous one. The reads list it among the receipts.
 */
class TriggerReceiptRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    /** @param (\Closure(): int)|null $wallClock the Unix time of a refusal, which a test sets */
    public function __construct(
        MainDatabase              $mainDatabase,
        SqliteRunnerFactory       $sqliteRunnerFactory,
        LoggerInterface           $logger,
        private readonly ?\Closure $wallClock = null,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Records one request and prunes the trigger's older rows.
     *
     * @return Result<int> the rows the prune removed
     */
    public function record(
        int            $triggerId,
        TriggerOutcome $outcome,
        ?string        $event,
        int            $pathCount,
        ?string        $reason = null,
        ?int           $jobId = null,
    ): Result {
        $inserted = $this->sqliteStatementRunner->execute(
            'INSERT INTO "runtime"."trigger_receipts" (trigger_id, received_at, event, path_count, outcome, reason, job_id)
             VALUES (:trigger_id, :received_at, :event, :path_count, :outcome, :reason, :job_id)',
            [
                ':trigger_id'  => [$triggerId, SQLITE3_INTEGER],
                ':received_at' => [DbClock::now(), SQLITE3_TEXT],
                ':event'       => $event === null || $event === '' ? [null, SQLITE3_NULL] : [$event, SQLITE3_TEXT],
                ':path_count'  => [max(0, $pathCount), SQLITE3_INTEGER],
                ':outcome'     => [$outcome->value, SQLITE3_TEXT],
                ':reason'      => $reason === null || $reason === '' ? [null, SQLITE3_NULL] : [$reason, SQLITE3_TEXT],
                ':job_id'      => $jobId === null || $jobId < 1 ? [null, SQLITE3_NULL] : [$jobId, SQLITE3_INTEGER],
            ],
            'record',
            LogCategory::forClass(self::class),
        );
        if ($inserted->isFailure()) {
            return $inserted;
        }

        return $this->sqliteStatementRunner->execute(
            'DELETE FROM "runtime"."trigger_receipts"
              WHERE trigger_id = :trigger_id
                AND id <= (SELECT id FROM "runtime"."trigger_receipts"
                            WHERE trigger_id = :trigger_id
                            ORDER BY id DESC LIMIT 1 OFFSET :kept)',
            [
                ':trigger_id' => [$triggerId, SQLITE3_INTEGER],
                ':kept'       => [SettingsRegistry::TRIGGER_RECEIPTS_KEPT, SQLITE3_INTEGER],
            ],
            'record prune',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Records a request to the trigger that the API token check refused, in place of the
     * trigger's previous one. A request naming no trigger writes nothing.
     *
     * The request was not authenticated, so it writes one row per trigger rather than a
     * receipt, and a stranger's requests cannot push the trigger's receipts out.
     *
     * @return Result<int> 1 when the trigger exists, 0 when it does not
     */
    public function recordRefusal(int $triggerId, string $reason, TriggerRefusalCause $cause, TriggerCaller $caller): Result
    {
        return $this->storeRefusal($triggerId, $reason, $cause, $caller);
    }

    /**
     * Counts a refused request that holds one of this installation's tokens. It leaves the
     * newest refusal as it is, because such a request writes a receipt.
     *
     * @return Result<int>
     */
    public function countRefusal(int $triggerId, TriggerRefusalCause $cause): Result
    {
        return $this->storeRefusal($triggerId, null, $cause, new TriggerCaller());
    }

    /**
     * Ends the trigger's run of counted refusals, because it accepted a call, and remembers the
     * address of a caller outside the local network.
     *
     * @return Result<int>
     */
    public function recordAccepted(int $triggerId, TriggerCaller $caller): Result
    {
        if ($caller->isNear || $caller->address === '') {
            return $this->endRefusals($triggerId);
        }

        return $this->sqliteStatementRunner->execute(
            'INSERT INTO "runtime"."trigger_refusals" (trigger_id, accepted_address)
             SELECT :trigger_id, :address WHERE EXISTS (SELECT 1 FROM "main"."triggers" WHERE id = :trigger_id)
             ON CONFLICT (trigger_id) DO UPDATE
                SET counted = 0, counted_since = NULL, counted_at = NULL, cause = NULL, accepted_address = excluded.accepted_address
              WHERE counted <> 0 OR accepted_address IS NOT excluded.accepted_address',
            [':trigger_id' => [$triggerId, SQLITE3_INTEGER], ':address' => [$caller->address, SQLITE3_TEXT]],
            'recordAccepted',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Ends the trigger's run of counted refusals. A trigger that was switched on or off, or was
     * given another token or source, starts a new one.
     *
     * @return Result<int>
     */
    public function endRefusals(int $triggerId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE "runtime"."trigger_refusals"
                SET counted = 0, counted_since = NULL, counted_at = NULL, cause = NULL
              WHERE trigger_id = :trigger_id AND counted <> 0',
            [':trigger_id' => [$triggerId, SQLITE3_INTEGER]],
            'endRefusals',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The enabled triggers whose counted refusals reach the warning, by name, and the newest
     * time any trigger's did. A trigger that recovers keeps its time, so its recovery does not
     * bring back a dismissed warning about the others.
     *
     * @return Result<array{triggers: list<RefusedTrigger>, warnedAt: string}>
     */
    public function refusedTriggers(): Result
    {
        $fetched = $this->sqliteStatementRunner->fetchAll(
            'SELECT t.id, t.name AS name, t.source, r.counted_since, r.cause,
                    (SELECT MAX(warned_at) FROM "runtime"."trigger_refusals") AS warned_at
               FROM "runtime"."trigger_refusals" r
               JOIN "main"."triggers" t ON t.id = r.trigger_id AND t.is_enabled = 1
              WHERE r.counted >= :warn_at
              ORDER BY t.name COLLATE NOCASE ASC',
            [':warn_at' => [SettingsRegistry::TRIGGER_REFUSALS_WARN_AT, SQLITE3_INTEGER]],
            'refusedTriggers',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $triggers = [];
        $warnedAt = '';
        foreach ($fetched->getValue() as $row) {
            $warnedAt = RowCast::string($row['warned_at'] ?? null);
            $triggers[] = new RefusedTrigger(
                id    : RowCast::int($row['id'] ?? null),
                name  : RowCast::string($row['name'] ?? null),
                source: RowCast::string($row['source'] ?? null),
                since : RowCast::string($row['counted_since'] ?? null),
                // Only this class writes the column, so an unknown value is a hand-edited row.
                cause : TriggerRefusalCause::tryFrom(RowCast::string($row['cause'] ?? null)) ?? TriggerRefusalCause::BadToken,
            );
        }

        /** @var Result<array{triggers: list<RefusedTrigger>, warnedAt: string}> $result */
        $result = Result::successWithArray(['triggers' => $triggers, 'warnedAt' => $warnedAt], 'Refused triggers loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * The trigger's receipts and its newest refusal, newest first.
     *
     * @return Result<list<TriggerReceipt>>
     */
    public function listForTrigger(int $triggerId, int $limit = SettingsRegistry::TRIGGER_RECEIPTS_KEPT): Result
    {
        $refusal = $this->refusals($triggerId);
        if ($refusal->isFailure()) {
            return $refusal;
        }

        $fetched = $this->sqliteStatementRunner->fetchAll(
            'SELECT * FROM "runtime"."trigger_receipts" WHERE trigger_id = :trigger_id ORDER BY id DESC LIMIT :limit',
            [
                ':trigger_id' => [$triggerId, SQLITE3_INTEGER],
                ':limit'      => [max(1, $limit), SQLITE3_INTEGER],
            ],
            'listForTrigger',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $receipts = array_map(TriggerReceipt::fromRow(...), $fetched->getValue());
        foreach ($refusal->getValue() as $refused) {
            $receipts = self::placeByTime($receipts, $refused);
        }

        /** @var Result<list<TriggerReceipt>> $result */
        $result = Result::successWithArray(
            array_slice($receipts, 0, max(1, $limit)),
            'Trigger receipts loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * The newest receipt or refusal of every trigger that has one, keyed by trigger id.
     *
     * @return Result<array<int, TriggerReceipt>>
     */
    public function latestByTrigger(): Result
    {
        $fetched = $this->sqliteStatementRunner->fetchAll(
            'SELECT * FROM "runtime"."trigger_receipts"
              WHERE id IN (SELECT MAX(id) FROM "runtime"."trigger_receipts" GROUP BY trigger_id)',
            [],
            'latestByTrigger',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $refusals = $this->refusals(null);
        if ($refusals->isFailure()) {
            return $refusals;
        }

        $latest = [];
        foreach ($fetched->getValue() as $row) {
            $receipt = TriggerReceipt::fromRow($row);
            $latest[$receipt->triggerId] = $receipt;
        }
        foreach ($refusals->getValue() as $refused) {
            $receipt = $latest[$refused->triggerId] ?? null;
            if ($receipt === null || $refused->receivedAt > $receipt->receivedAt) {
                $latest[$refused->triggerId] = $refused;
            }
        }

        /** @var Result<array<int, TriggerReceipt>> $result */
        $result = Result::successWithArray($latest, 'Latest trigger receipts loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Deletes every receipt and the refusal of a trigger, when the trigger itself is deleted.
     * Every other trigger that warned takes the newest time any did, so the deletion does not
     * bring back a dismissed warning about them.
     *
     * @return Result<int> the receipts removed
     */
    public function deleteForTrigger(int $triggerId): Result
    {
        $kept = $this->sqliteStatementRunner->execute(
            'UPDATE "runtime"."trigger_refusals" SET warned_at = (SELECT MAX(warned_at) FROM "runtime"."trigger_refusals")
              WHERE warned_at IS NOT NULL AND trigger_id <> :trigger_id',
            [':trigger_id' => [$triggerId, SQLITE3_INTEGER]],
            'deleteForTrigger warned time',
            LogCategory::forClass(self::class),
        );
        if ($kept->isFailure()) {
            return $kept;
        }

        $refusal = $this->sqliteStatementRunner->execute(
            'DELETE FROM "runtime"."trigger_refusals" WHERE trigger_id = :trigger_id',
            [':trigger_id' => [$triggerId, SQLITE3_INTEGER]],
            'deleteForTrigger refusal',
            LogCategory::forClass(self::class),
        );
        if ($refusal->isFailure()) {
            return $refusal;
        }

        return $this->sqliteStatementRunner->execute(
            'DELETE FROM "runtime"."trigger_receipts" WHERE trigger_id = :trigger_id',
            [':trigger_id' => [$triggerId, SQLITE3_INTEGER]],
            'deleteForTrigger',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Writes one refused request into the trigger's row, and counts it when it may.
     *
     * It counts when the caller is no stranger: it holds a token, it is near, or a trigger
     * accepted a call from its address before. It counts once in
     * {@see SettingsRegistry::TRIGGER_REFUSAL_COUNT_INTERVAL_SECONDS}, so a burst is one refusal.
     * A time that far ahead of now counts again too, because the clock was set back since, and a
     * warning is always newer than the one before it for the same reason. An uncounted refusal changes nothing the health list reads. docs/HEALTH.md "Refused
     * triggers" holds the rule.
     *
     * @return Result<int>
     */
    private function storeRefusal(int $triggerId, ?string $reason, TriggerRefusalCause $cause, TriggerCaller $caller): Result
    {
        $timestamp = $this->wallClock === null ? time() : ($this->wallClock)();
        $now = DbClock::fromTimestamp($timestamp);

        return $this->sqliteStatementRunner->execute(
            'INSERT INTO "runtime"."trigger_refusals" (trigger_id, refused_at, reason, counted, counted_since, counted_at, cause)
             SELECT :trigger_id, :refused_at, :reason, c.counts,
                    CASE WHEN c.counts = 1 THEN :now END,
                    CASE WHEN c.counts = 1 THEN :now END,
                    CASE WHEN c.counts = 1 THEN :cause END
               FROM (SELECT CASE WHEN :known = 1 OR EXISTS (
                                SELECT 1 FROM "runtime"."trigger_refusals" WHERE accepted_address = :address
                            ) THEN 1 ELSE 0 END AS counts) c
              WHERE EXISTS (SELECT 1 FROM "main"."triggers" WHERE id = :trigger_id)
             ON CONFLICT (trigger_id) DO UPDATE
                SET refused_at    = COALESCE(excluded.refused_at, refused_at),
                    reason        = COALESCE(excluded.reason, reason),
                    cause         = COALESCE(excluded.cause, cause),
                    counted_since = CASE WHEN excluded.counted = 1 THEN MIN(COALESCE(counted_since, :now), :now) ELSE counted_since END,
                    warned_at     = CASE WHEN excluded.counted = 1 AND counted = :warn_at - 1 AND (counted_at <= :counts_again OR counted_at >= :set_back)
                                         THEN MAX(:now, COALESCE((SELECT datetime(MAX(warned_at), \'+1 second\') FROM "runtime"."trigger_refusals"), :now))
                                         ELSE warned_at END,
                    counted       = CASE WHEN excluded.counted = 1 AND (counted_at IS NULL OR counted_at <= :counts_again OR counted_at >= :set_back)
                                         THEN counted + 1 ELSE counted END,
                    counted_at    = CASE WHEN excluded.counted = 1 AND (counted_at IS NULL OR counted_at <= :counts_again OR counted_at >= :set_back)
                                         THEN :now ELSE counted_at END',
            [
                ':trigger_id'   => [$triggerId, SQLITE3_INTEGER],
                ':refused_at'   => $reason === null ? [null, SQLITE3_NULL] : [$now, SQLITE3_TEXT],
                ':reason'       => $reason === null ? [null, SQLITE3_NULL] : [$reason, SQLITE3_TEXT],
                ':now'          => [$now, SQLITE3_TEXT],
                ':cause'        => [$cause->value, SQLITE3_TEXT],
                ':known'        => [$cause->holdsToken() || $caller->isNear ? 1 : 0, SQLITE3_INTEGER],
                // No stored address is null or '', so a caller with none matches nothing.
                ':address'      => [$caller->address, SQLITE3_TEXT],
                ':warn_at'      => [SettingsRegistry::TRIGGER_REFUSALS_WARN_AT, SQLITE3_INTEGER],
                ':counts_again' => [DbClock::fromTimestamp($timestamp - SettingsRegistry::TRIGGER_REFUSAL_COUNT_INTERVAL_SECONDS), SQLITE3_TEXT],
                ':set_back'     => [DbClock::fromTimestamp($timestamp + SettingsRegistry::TRIGGER_REFUSAL_COUNT_INTERVAL_SECONDS), SQLITE3_TEXT],
            ],
            'storeRefusal',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The stored refusals as rejected receipts, of one trigger or, given null, of every one.
     *
     * @return Result<list<TriggerReceipt>>
     */
    private function refusals(?int $triggerId): Result
    {
        $fetched = $triggerId === null
            ? $this->sqliteStatementRunner->fetchAll('SELECT * FROM "runtime"."trigger_refusals" WHERE refused_at IS NOT NULL', [], 'refusals', LogCategory::forClass(self::class))
            : $this->sqliteStatementRunner->fetchAll(
                'SELECT * FROM "runtime"."trigger_refusals" WHERE trigger_id = :trigger_id AND refused_at IS NOT NULL',
                [':trigger_id' => [$triggerId, SQLITE3_INTEGER]],
                'refusals',
                LogCategory::forClass(self::class),
            );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        /** @var Result<list<TriggerReceipt>> $result */
        $result = Result::successWithArray(
            array_map(TriggerReceipt::fromRefusalRow(...), $fetched->getValue()),
            'Trigger refusals loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Inserts a receipt into a newest-first list before the first one it is newer than.
     *
     * @param list<TriggerReceipt> $receipts
     * @return list<TriggerReceipt>
     */
    private static function placeByTime(array $receipts, TriggerReceipt $receipt): array
    {
        foreach ($receipts as $index => $listed) {
            if ($receipt->receivedAt > $listed->receivedAt) {
                array_splice($receipts, $index, 0, [$receipt]);
                return $receipts;
            }
        }
        $receipts[] = $receipt;

        return $receipts;
    }
}
