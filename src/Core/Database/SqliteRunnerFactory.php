<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Logging\LoggerInterface;
use WeakReference;

final class SqliteRunnerFactory
{
    /**
     * Every statement runner handed out and not yet garbage-collected.
     *
     * The list exists so {@see forgetCachedStatements()} can reach all of them when the
     * connection underneath is closed and reopened onto a restored database file. That has
     * to be possible from one place: a runner caches prepared statements, about 64 call
     * sites build one, and most park it in a repository property for the life of a
     * long-running process. A statement does not survive its connection's close, so a reopen
     * without this leaves dead statements cached in objects nothing has a list of.
     *
     * The entries are {@see WeakReference}s rather than the runners themselves, because this
     * factory is a container singleton and a strong list would pin every runner ever
     * created, throwaway ones included, for the life of the process. A dead reference is
     * pruned as it is found.
     *
     * @var list<WeakReference<SqliteStatementRunner>>
     */
    private array $statementRunners = [];

    /**
     * @param int|null $slowStatementMs The time in milliseconds from which each runner logs a
     *     statement by itself, as {@see SqliteStatementRunner} describes, or null for none. The
     *     container's factory names {@see \App\Config\SettingsRegistry::SQLITE_SLOW_STATEMENT_MS},
     *     and a factory built by hand names none.
     */
    public function __construct(private readonly ?int $slowStatementMs = null) {}

    /**
     * How to un-wedge each connection that has registered itself, keyed by the connection's
     * `spl_object_id()`.
     *
     * The object that owns a connection's lifecycle,
     * {@see \App\Core\Database\MainDatabase}, registers it rather than being
     * injected here, because the dependency runs one way. This factory is a container
     * singleton that the owning object holds, and injecting that object back into the
     * factory would be a cycle. It is keyed by connection because a process opens several,
     * the library and each metadata cache, and only some know how to recover.
     *
     * The path rides along because {@see StaleReadSnapshot::databaseAcceptsWrites()} needs a
     * file to probe, and its own path is the question a wedged connection may be unable to
     * answer.
     *
     * @var array<int, array{recovery: RecoverableConnection, path: string}>
     */
    private array $recoveries = [];

    public function createStatementRunner(SqliteConnection $db, LoggerInterface $logger, ?SqliteRetryPolicy $policy = null): SqliteStatementRunner
    {
        $registered = $this->recoveries[spl_object_id($db)] ?? null;
        $runner = new SqliteStatementRunner(
            $db,
            $logger,
            $policy ?? SqliteRetryPolicy::defaultWrite(),
            $registered['recovery'] ?? null,
            $registered['path'] ?? '',
            $this->slowStatementMs,
        );
        $this->statementRunners[] = WeakReference::create($runner);

        return $runner;
    }

    /**
     * Records that $db can be reopened in place, and on which file.
     *
     * The object that opened the connection calls it once, before any runner is built on it.
     * The dependency graph guarantees the order, because every repository that asks for a
     * runner takes the connection's owner in its own constructor.
     */
    public function registerRecovery(SqliteConnection $db, RecoverableConnection $recovery, string $dbPath): void
    {
        $this->recoveries[spl_object_id($db)] = ['recovery' => $recovery, 'path' => $dbPath];
    }

    public function createTransactionRunner(SqliteConnection $db, LoggerInterface $logger, ?SqliteRetryPolicy $policy = null): SqliteTransactionRunner
    {
        return new SqliteTransactionRunner($db, $logger, $policy ?? SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Invalidates the statement cache of every live runner, and reports how many were
     * reached.
     *
     * {@see \App\Core\Database\MainDatabase::reopenIfReplaced()} calls it after a
     * restore has swapped the database file. The count is returned because it is the only
     * observable evidence the sweep happened: a no-op here and a working app look identical
     * until the first cached statement is reused.
     *
     * @phpstan-impure
     */
    public function forgetCachedStatements(): int
    {
        $live = [];
        $reached = 0;

        foreach ($this->statementRunners as $reference) {
            $runner = $reference->get();
            if ($runner === null) {
                continue;
            }
            $runner->forgetCachedStatements();
            $live[] = $reference;
            $reached++;
        }

        $this->statementRunners = $live;

        return $reached;
    }
}
