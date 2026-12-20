<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;

/**
 * Probes one configured service per tick and records confirmed availability changes.
 * A full cycle covers every usable connection over five minutes. A lost connection's event
 * carries the failure its latest probe returned. A probe that passed hands the version the
 * service reported to {@see ServiceVersionObserver}, and the connection to
 * {@see ConnectionAnswerObserver}, which starts the work owed to a connection that answers again.
 * {@see ConnectionCheckObserver} hears every check.
 */
class ConnectionMonitoringDuty implements BackgroundDuty
{
    private ?float $lastTickAt = null;
    private int $tickSpacingSeconds = SettingsRegistry::CONNECTION_MONITOR_CYCLE_SECONDS;
    private ?string $lastProbedConnectionId = null;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly ConnectionProbe $connectionProbe,
        private readonly ConnectionHealthLedger $healthLedger,
        private readonly EventRecorder $eventRecorder,
        private readonly ServiceVersionObserver $versionObserver,
        private readonly ConnectionAnswerObserver $answerObserver,
        private readonly ConnectionCheckObserver $checkObserver,
    ) {}

    public function name(): string
    {
        return 'connections';
    }

    public function secondsUntilNextTick(): int
    {
        if ($this->lastTickAt === null) {
            return 0;
        }

        return (int) ceil(max(0, $this->tickSpacingSeconds - ($this->monotonicClock->now() - $this->lastTickAt)));
    }

    /** @return Result<null> */
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::success();
        }
        $this->lastTickAt = $this->monotonicClock->now();

        $connections = array_values(array_filter(
            $this->connectionRegistry->getEnabledConnections(),
            fn(Connection $connection): bool => $this->watches($connection),
        ));
        $this->tickSpacingSeconds = max(
            1,
            intdiv(SettingsRegistry::CONNECTION_MONITOR_CYCLE_SECONDS, max(1, count($connections))),
        );

        $connectionIds = array_map(
            static fn(Connection $connection): string => $connection->id,
            $connections,
        );
        $prune = $this->healthLedger->pruneExcept($connectionIds);
        if ($prune->isFailure()) {
            return $prune;
        }
        if ($connections === []) {
            $this->lastProbedConnectionId = null;
            return Result::success();
        }

        $connection = $this->nextConnection($connections);
        $this->lastProbedConnectionId = $connection->id;
        $checked = $this->check($connection);

        return $checked->isFailure() ? $checked : Result::success();
    }

    /** Whether the monitor asks this connection: one that can be reached and has a probe. */
    public function watches(Connection $connection): bool
    {
        return $connection->isUsable() && $this->connectionProbe->supports($connection->type);
    }

    /**
     * Probes one connection now and records the answer as a tick does, so a page that shows a
     * connection the monitor has not asked yet, such as one just saved, can ask it itself.
     *
     * @return Result<bool> Whether the connection answered.
     */
    public function check(Connection $connection): Result
    {
        $probe = $this->connectionProbe->test(
            $connection->toArray(),
            [
                'connect_timeout' => SettingsRegistry::CONNECTION_MONITOR_CONNECT_TIMEOUT_SECONDS,
                'timeout' => SettingsRegistry::CONNECTION_MONITOR_REQUEST_TIMEOUT_SECONDS,
                // A periodic outage is state for the ledger, not an error per probe.
                // The confirmed edge below is the user-facing event.
                'log_failure' => false,
            ],
        );
        $failure = $probe->isSuccess() ? null : ConnectionOutage::reason($probe->getMessage());
        $version = $probe->isSuccess() ? $probe->getValue()->version : null;
        if ($version !== null) {
            $this->versionObserver->observe($connection, $version);
        }

        $observed = $this->healthLedger->observe(
            $connection->id,
            ConnectionHealthLedger::fingerprint($connection),
            $failure,
            DbClock::now(),
            SettingsRegistry::CONNECTION_MONITOR_FAILURE_THRESHOLD,
        );
        if ($observed->isFailure()) {
            return $observed;
        }

        $transition = $observed->getValue();
        if ($transition === ConnectionHealthTransition::Lost) {
            $this->eventRecorder->record(
                EventType::ConnectionLost,
                trim(sprintf(
                    'Lost the connection to %s (%s). %s',
                    ConnectionTypeCatalog::label($connection->type),
                    $connection->id,
                    $failure ?? '',
                )),
            );
        } elseif ($transition === ConnectionHealthTransition::Restored) {
            $this->eventRecorder->record(
                EventType::ConnectionRestored,
                sprintf('The connection to %s (%s) is back.', ConnectionTypeCatalog::label($connection->type), $connection->id),
            );
        }

        $this->checkObserver->checked($transition);
        if ($failure === null) {
            $this->answerObserver->answered($connection);
        }

        return Result::successWithBool($failure === null, $failure === null ? 'The connection answered.' : 'The connection did not answer.');
    }

    public function shutdown(): void
    {
        // No process or socket is held between ticks.
    }

    /**
     * @param list<Connection> $connections
     */
    private function nextConnection(array $connections): Connection
    {
        if ($this->lastProbedConnectionId === null) {
            return $connections[0];
        }

        foreach ($connections as $index => $connection) {
            if ($connection->id !== $this->lastProbedConnectionId) {
                continue;
            }

            return $connections[($index + 1) % count($connections)];
        }

        return $connections[0];
    }
}
