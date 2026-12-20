<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;

/**
 * What a task asks before it reads connections: which of them the connection monitor already
 * holds unavailable, so the task sends them no request that cannot succeed, and the
 * {@see ConnectionsNotRead} its message names them in.
 *
 * A failed read of the monitor's states leaves every connection to be asked, because a task
 * that skipped connections on a database fault would say they were unavailable when nothing
 * says so.
 */
class ConnectionReach
{
    public function __construct(
        private readonly ConnectionHealthLedger $healthLedger,
        private readonly DateFormatterFactory $dateFormatterFactory,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** A new list of the connections a run could not read, which words dates in this install's format. */
    public function notRead(): ConnectionsNotRead
    {
        return new ConnectionsNotRead($this->dateFormatterFactory->create());
    }

    /**
     * The connections a run may ask, in their order. Each connection the monitor holds
     * unavailable is added to `$notRead` as left out, and not returned.
     *
     * @template T of Connection
     * @param list<T> $connections
     * @return list<T>
     */
    public function askable(array $connections, ConnectionsNotRead $notRead): array
    {
        $outages = $this->outages($connections);
        $askable = [];
        foreach ($connections as $connection) {
            $outage = $outages[$connection->id] ?? null;
            if ($outage === null) {
                $askable[] = $connection;
                continue;
            }
            $notRead->leftOut($connection, $outage);
        }

        return $askable;
    }

    /** Whether the monitor holds the connection unavailable, which adds it to `$notRead` as left out. */
    public function heldUnavailable(Connection $connection, ConnectionsNotRead $notRead): bool
    {
        return $this->askable([$connection], $notRead) === [];
    }

    /**
     * Whether the monitor saw the connection answer after `$since`, a DbClock time, so a run that
     * met it down then may ask it again. A failed read of the monitor's states says no, because
     * the run then keeps what it knew.
     */
    public function answeredSince(Connection $connection, string $since): bool
    {
        $read = $this->healthLedger->answeredSince($connection, $since)->log($this->resultHandler, __METHOD__);

        return $read->isSuccess() && $read->getValue();
    }

    /**
     * The run's problem when these lists name it whole: connections that gave the run nothing to
     * read. Null when they name none, and when they name another problem, which is a connection
     * that answered with an error the monitor does not hold it unavailable for, one whose failure
     * has no known kind, and an account its server could not give, because that server answers.
     *
     * A connection a request failed to read is looked up now, at the end of the run, because the
     * monitor can find it down while the run still works. One the monitor does not hold then is
     * answered as waiting, since the monitor may not have found the outage yet. A refused API key
     * waits too, because the monitor's own probe is refused the same way.
     */
    public function onlyOutages(ConnectionsNotRead ...$lists): ?OnlyConnectionOutages
    {
        $only = new OnlyConnectionOutages();
        $named = 0;
        foreach ($lists as $list) {
            $failures = $list->failures();
            if ($failures === null || $list->accountsNotRead() > 0) {
                return null;
            }
            $outages = $this->outages(array_column($failures, 'connection'));
            $waiting = [];
            foreach ($failures as ['connection' => $connection, 'failure' => $failure, 'metAt' => $metAt]) {
                if (isset($outages[$connection->id])) {
                    continue;
                }
                if ($failure?->gaveNothing() !== true) {
                    return null;
                }
                $waiting[] = new UnreadConnection($connection->id, ConnectionHealthLedger::fingerprint($connection), $metAt);
            }
            $only = OnlyConnectionOutages::both($only, new OnlyConnectionOutages($waiting));
            $named += $list->count();
        }

        return $named > 0 ? $only : null;
    }

    /**
     * The outage of each given connection the monitor holds unavailable, by id, or none when
     * the monitor's states could not be read.
     *
     * @param list<Connection> $connections
     * @return array<string, ConnectionOutage>
     */
    public function outages(array $connections): array
    {
        if ($connections === []) {
            return [];
        }
        $read = $this->healthLedger->outages($connections)->log($this->resultHandler, __METHOD__);

        return $read->isSuccess() ? $read->getValue() : [];
    }
}
