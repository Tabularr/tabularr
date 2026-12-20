<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthIssueParts;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * Reports enabled connections that {@see ConnectionMonitoringDuty} holds unavailable, each with
 * the time it became unavailable.
 *
 * It reads {@see ConnectionHealthLedger} and opens no socket, so it shows the monitor's last
 * confirmed state rather than probing on the request path. The monitor holds a connection
 * unavailable when its service gives no answer, refuses the API key, or no longer offers the API
 * version, so every text here says that it is unavailable rather than that it does not answer.
 * The issue clears once a check of the connection succeeds again, or when the connection is
 * disabled or its address or key changes. One issue names every affected connection, so
 * {@see self::KEY} stays stable, and its {@see HealthIssueParts} give each connection a Health
 * Alert of its own.
 *
 * The title names the connections, the first {@see ListWords::LISTED} and a count of the rest,
 * and the message is one sentence of when each became unavailable. What each check said stays on
 * the Connections page, which the row's button opens. What waits on the connections is the row's
 * help: the syncs and updates of most of them, and for a subtitle manager such as Bazarr the
 * provider and the score New Subtitles shows and the requests its rows send, because a subtitle
 * manager runs no sync or update of Tabularr's.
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
            return [HealthIssue::notChecked(self::KEY, 'Could not check the connections', 'the record of which connections are unavailable', 'a connection is unavailable')];
        }
        if ($read->getValue() === []) {
            return [];
        }
        $outages = $read->getValue();

        $dates = $this->dateFormatterFactory->create();
        /** @var array<string, array{string, string, string}> $affected display name, since, and a subtitle manager's label, by the connection's key */
        $affected = [];
        $occurrences = [];
        foreach ($connections as $connection) {
            $outage = $outages[$connection->id] ?? null;
            if ($outage === null) {
                continue;
            }
            $occurrences[$connection->id] = $outage->since;
            $affected[$connection->id] = [
                $connection->name !== '' ? $connection->name : $connection->id,
                $dates->absoluteUnbroken($outage->since),
                ConnectionTypes::find($connection->type)?->role === ConnectionRole::SubtitleManager ? ConnectionTypeCatalog::label($connection->type) : '',
            ];
        }
        if ($affected === []) {
            return [];
        }

        return [self::naming(array_values($affected), new HealthIssueParts(
            $occurrences,
            static fn(array $ids): HealthIssue => self::naming(array_values(array_intersect_key($affected, array_flip($ids)))),
        ))];
    }

    /** @param list<array{string, string, string}> $affected display name, since, and a subtitle manager's label */
    private static function naming(array $affected, ?HealthIssueParts $parts = null): HealthIssue
    {
        $names = array_column($affected, 0);

        return new HealthIssue(
            key: self::KEY,
            severity: HealthSeverity::Warning,
            title: ListWords::bounded($names) . (count($names) === 1 ? ' is unavailable' : ' are unavailable'),
            message: self::since($affected),
            actionUrl: '/settings/connections',
            actionLabel: 'Open Connections',
            helpTitle: count($names) === 1 ? 'What Fails Until It Is Available' : 'What Fails Until They Are Available',
            help: self::waiting($affected),
            parts: $parts,
        );
    }

    /**
     * One sentence of when each connection became unavailable, such as "Lidarr has been unavailable
     * since 2026-12-19 14:55:00, and Bazarr since 2026-12-19 14:57:16."
     *
     * @param list<array{string, string, string}> $affected display name, since, and a subtitle manager's label
     */
    private static function since(array $affected): string
    {
        $clauses = array_map(static fn(array $row): string => sprintf('%s since %s', $row[0], $row[1]), $affected);
        $clauses[0] = sprintf('%s has been unavailable since %s', $affected[0][0], $affected[0][1]);

        return (count($clauses) === 2 ? $clauses[0] . ', and ' . $clauses[1] : ListWords::joined($clauses)) . '.';
    }

    /**
     * What fails until the connections are available, one sentence per line, then when the item clears.
     *
     * @param list<array{string, string, string}> $affected display name, since, and a subtitle manager's label
     * @return list<string>
     */
    private static function waiting(array $affected): array
    {
        $others = array_values(array_filter($affected, static fn(array $row): bool => $row[2] === ''));
        $managers = array_values(array_unique(array_filter(array_column($affected, 2), static fn(string $label): bool => $label !== '')));
        $lines = [];
        if ($others !== []) {
            $lines[] = 'Syncs and updates that need ' . ListWords::joined(array_column($others, 0))
                . ' fail until ' . (count($others) === 1 ? 'it is' : 'they are') . ' available again.';
        }
        foreach ($managers as $label) {
            $lines[] = NameMark::fromStars('*New Subtitles* gets no provider or score for a subtitle ') . $label . NameMark::fromStars(' downloads, and *Delete and Blacklist* and *Ask* ')
                . $label . ' to Sync fail, until ' . $label . ' is available again.';
        }
        $lines[] = count($affected) === 1
            ? 'This item clears when ' . $affected[0][0] . ' is available again.'
            : 'This item clears when every connection is available again.';

        return $lines;
    }
}
