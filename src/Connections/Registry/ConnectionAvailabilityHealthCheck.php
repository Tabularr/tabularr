<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * Reports enabled connections that {@see ConnectionMonitoringDuty} holds unavailable, each
 * with the time it stopped answering and the failure its latest probe returned.
 *
 * It reads {@see ConnectionHealthLedger} and opens no socket, so it shows the monitor's last
 * confirmed state rather than probing on the request path. The issue clears once the monitor
 * sees the connection answer again, or when the connection is disabled or its address or key
 * changes. One issue names every affected connection, so {@see self::KEY} stays stable.
 *
 * It closes with what waits on the connections: the syncs and updates of most of them, and for a
 * subtitle manager such as Bazarr the provider and the score New Subtitles shows and the requests
 * its rows send, because a subtitle manager runs no sync or update of Tabularr's.
 */
final readonly class ConnectionAvailabilityHealthCheck implements HealthCheck
{
    /** Stable id for the list row, so the UI can target it. */
    public const string KEY = 'connections.unavailable';

    public function __construct(
        private ConnectionRegistry     $connectionRegistry,
        private ConnectionHealthLedger $healthLedger,
        private DateFormatterFactory   $dateFormatterFactory,
        private ResultHandler          $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $connections = array_values(array_filter(
            $this->connectionRegistry->getEnabledConnections(),
            static fn(Connection $connection): bool => $connection->isUsable(),
        ));
        if ($connections === []) {
            return [];
        }
        $read = $this->healthLedger->outages($connections)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check the connections', 'the record of which connections stopped answering', 'a connection stopped answering')];
        }
        if ($read->getValue() === []) {
            return [];
        }
        $outages = $read->getValue();

        $dates = $this->dateFormatterFactory->create();
        /** @var list<array{string, string, string, string}> $affected display name, since, failure, and a subtitle manager's label */
        $affected = [];
        foreach ($connections as $connection) {
            $outage = $outages[$connection->id] ?? null;
            if ($outage === null) {
                continue;
            }
            $affected[] = [
                $connection->name !== '' ? $connection->name : $connection->id,
                $dates->absoluteUnbroken($outage->since),
                $outage->failure,
                ConnectionTypes::find($connection->type)?->role === ConnectionRole::SubtitleManager ? ConnectionTypeCatalog::label($connection->type) : '',
            ];
        }
        if ($affected === []) {
            return [];
        }

        return [
            new HealthIssue(
                key: self::KEY,
                severity: HealthSeverity::Warning,
                title: count($affected) === 1
                    ? $affected[0][0] . ' is unavailable'
                    : count($affected) . ' connections are unavailable',
                message: self::message($affected),
                actionUrl: '/settings/connections',
                actionLabel: 'Open Connections',
            ),
        ];
    }

    /**
     * Names each connection with the time it became unavailable and why, then what waits on it.
     *
     * @param list<array{string, string, string, string}> $affected display name, since, failure, and a subtitle manager's label
     */
    private static function message(array $affected): string
    {
        if (count($affected) === 1) {
            $sentences = [sprintf('The connection "%s" has been unavailable since %s.', $affected[0][0], $affected[0][1])];
            if ($affected[0][2] !== '') {
                $sentences[] = $affected[0][2];
            }
        } else {
            $clauses = array_map(
                static fn(array $row): string => sprintf('"%s" since %s', $row[0], $row[1]),
                $affected,
            );
            $sentences = [sprintf('The connections %s have been unavailable.', ListWords::joined($clauses))];
            foreach ($affected as [$name, , $failure]) {
                if ($failure !== '') {
                    $sentences[] = sprintf('The check of "%s" says: %s', $name, $failure);
                }
            }
        }

        $managers = array_values(array_unique(array_filter(array_column($affected, 3), static fn(string $label): bool => $label !== '')));
        $others = array_values(array_filter($affected, static fn(array $row): bool => $row[3] === ''));
        if ($managers === []) {
            $sentences[] = 'Syncs and updates that need ' . (count($affected) === 1 ? 'it' : 'them')
                . ' fail until the connection is available again, and this clears when it is.';

            return implode(' ', $sentences);
        }
        if ($others !== []) {
            $sentences[] = 'Syncs and updates that need ' . ListWords::joined(array_map(static fn(array $row): string => '"' . $row[0] . '"', $others))
                . ' fail until ' . (count($others) === 1 ? 'it is' : 'they are') . ' available again.';
        }
        foreach ($managers as $label) {
            $sentences[] = NameMark::fromStars('*New Subtitles* gets no provider or score for a subtitle ') . $label . NameMark::fromStars(' downloads, and *Delete and Blacklist* and *Ask* ')
                . $label . ' to Sync fail, until ' . $label . ' answers again' . ($others === [] && count($managers) === 1 ? ', and this clears when it does.' : '.');
        }
        if ($others !== [] || count($managers) > 1) {
            $sentences[] = 'This clears when every connection answers.';
        }

        return implode(' ', $sentences);
    }
}
