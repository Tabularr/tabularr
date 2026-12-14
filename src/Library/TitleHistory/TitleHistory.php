<?php

declare(strict_types=1);

namespace App\Library\TitleHistory;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * The one authority over who made a change the Title History records.
 *
 * The triggers of {@see \App\Core\Database\Schema\CurrentSchema::titleHistoryStatements()} write a
 * row for every change to a title inside the writer's own transaction, so no writer can change a
 * title without its row, but a trigger cannot know who acted. {@see record()} runs a write and then
 * gives each row the write added the actor, the task run, and the merge or split it belongs to.
 * `TitleChangeWritersRule` lists the classes that may write the recorded tables, each of which
 * reaches the database through here when the default of its trigger is wrong. See
 * docs/MEDIA_IDENTITY.md "Title History".
 */
class TitleHistory
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Runs `$write` and names `$cause` on every row of the Title History it wrote. The caller holds
     * the write transaction, so no other writer adds a row between the two reads of the highest id.
     *
     * @template T
     * @param callable(): Result<T> $write
     * @return Result<T>
     */
    public function record(TitleChangeCause $cause, callable $write): Result
    {
        return self::recordOn($this->runner, $cause, $write);
    }

    /**
     * {@see record()} on a repository's own runner, for a repository whose write is Tabularr's
     * change while its trigger names a person, such as a provider fetch that takes back a person's
     * episode answers. The caller holds the write transaction.
     *
     * @template T
     * @param callable(): Result<T> $write
     * @return Result<T>
     */
    public static function recordOn(SqliteStatementRunner $runner, TitleChangeCause $cause, callable $write): Result
    {
        $before = self::lastEventIdOn($runner);
        if ($before->isFailure()) {
            return $before;
        }
        $written = $write();
        if ($written->isFailure()) {
            return $written;
        }
        $named = self::nameOn($runner, $cause, $before->getValue());

        return $named->isFailure() ? $named : $written;
    }

    /**
     * The highest row id of the Title History, 0 when it holds none.
     *
     * @return Result<int>
     */
    public function lastEventId(): Result
    {
        return self::lastEventIdOn($this->runner);
    }

    /**
     * Names `$cause` on every row above `$afterId`. A row that belongs to a merge or a split already
     * keeps it, and the merge or split row the cause names belongs to none.
     *
     * @return Result<int> The rows named.
     */
    public function name(TitleChangeCause $cause, int $afterId): Result
    {
        return self::nameOn($this->runner, $cause, $afterId);
    }

    /** @return Result<int> */
    private static function lastEventIdOn(SqliteStatementRunner $runner): Result
    {
        return $runner->fetchScalarInt('SELECT COALESCE(MAX(id), 0) FROM media_title_events', [], 'last title event', LogCategory::forClass(self::class));
    }

    /** @return Result<int> */
    private static function nameOn(SqliteStatementRunner $runner, TitleChangeCause $cause, int $afterId): Result
    {
        return $runner->execute(
            'UPDATE media_title_events SET actor = :actor, job_id = :job,
                    part_of = CASE WHEN id IS :part THEN part_of ELSE COALESCE(part_of, :part) END
              WHERE id > :after',
            [
                ':actor' => [$cause->actor, SQLITE3_INTEGER],
                ':job'   => [$cause->jobId, $cause->jobId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':part'  => [$cause->partOf, $cause->partOf === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':after' => [$afterId, SQLITE3_INTEGER],
            ],
            'name title events',
            LogCategory::forClass(self::class),
        );
    }
}
