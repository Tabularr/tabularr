<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MetadataProvider\Models\MetadataProviderPassOutcome;
use App\MetadataProvider\Models\MetadataProviderPassRecord;

/**
 * `runtime.metadataprovider_passes`, how each metadata provider connection's last pass ended.
 *
 * Each pass that got an answer or ended early replaces its connection's row, so a pass that
 * finishes clears what an earlier one recorded. The rows are what the app knows about its own
 * runs and can lose, which is why they live in runtime.db.
 */
class MetadataProviderPassRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Replaces the connection's row with the pass that just ended.
     *
     * @return Result<null>
     */
    public function record(int $connectionId, string $fingerprint, string $endedAt, MetadataProviderPassOutcome $outcome, int $answers, int $throttledAnswers): Result
    {
        $written = $this->runner->execute(
            'INSERT INTO "runtime"."metadataprovider_passes"
                    (connection_id, fingerprint, ended_at, outcome_kind, answers, throttled_answers)
                VALUES (:connection_id, :fingerprint, :ended_at, :outcome_kind, :answers, :throttled_answers)
                ON CONFLICT(connection_id) DO UPDATE SET
                    fingerprint = excluded.fingerprint,
                    ended_at = excluded.ended_at,
                    outcome_kind = excluded.outcome_kind,
                    answers = excluded.answers,
                    throttled_answers = excluded.throttled_answers',
            [
                ':connection_id'     => [$connectionId, SQLITE3_INTEGER],
                ':fingerprint'       => [$fingerprint, SQLITE3_TEXT],
                ':ended_at'          => [$endedAt, SQLITE3_TEXT],
                ':outcome_kind'      => [$outcome->value, SQLITE3_TEXT],
                ':answers'           => [$answers, SQLITE3_INTEGER],
                ':throttled_answers' => [$throttledAnswers, SQLITE3_INTEGER],
            ],
            'record metadata provider pass',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }

        /** @var Result<null> */
        return Result::success('Metadata provider pass recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The last pass of every connection that still has a row in `connections`, keyed by its
     * config key.
     *
     * @return Result<array<string, MetadataProviderPassRecord>>
     */
    public function lastPasses(): Result
    {
        $rows = $this->runner->fetchAll(
            /* bulk-read-allow: one row per metadata provider connection */
            'SELECT p.connection_id, c.config_key, p.fingerprint, p.ended_at, p.outcome_kind, p.answers, p.throttled_answers
               FROM "runtime"."metadataprovider_passes" p
               JOIN "main"."connections" c ON c.id = p.connection_id AND c.deleted_at IS NULL',
            [],
            'read metadata provider passes',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $passes = [];
        foreach ($rows->getValue() as $row) {
            $record = MetadataProviderPassRecord::fromRow($row);
            $passes[$record->configKey] = $record;
        }

        return Result::successWithArray($passes, 'Metadata provider passes read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the connection's row.
     *
     * @return Result<null>
     */
    public function purgeConnection(int $connectionId): Result
    {
        $deleted = $this->runner->execute(
            'DELETE FROM "runtime"."metadataprovider_passes" WHERE connection_id = :connection_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'purge metadata provider pass',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }

        /** @var Result<null> */
        return Result::success('Metadata provider pass purged.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
