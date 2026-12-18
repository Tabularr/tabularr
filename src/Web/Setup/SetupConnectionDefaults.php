<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\FolderWatchStatus;
use App\Connections\Registry\ScanRequests;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Library\Services\LibrariesAndConnectionsSave;
use App\MediaServer\FolderWatchStatusStore;

/**
 * The Connections step's choices for every connection at once: Scan Requests, and each
 * permission a connected app offers.
 *
 * A connection's own dialog sets the same values for it alone, so the connections can differ,
 * and a row then holds no shared value. A save writes through the same
 * {@see LibrariesAndConnectionsSave::saveConnections()} the Connections page saves through, and
 * changes only the connections whose type offers the choice. The permissions it saves are also
 * the ones a connection added later starts with.
 */
final readonly class SetupConnectionDefaults
{
    public function __construct(
        private ConnectionRegistry $connections,
        private LibrariesAndConnectionsSave $configSync,
        private FolderWatchStatusStore $folderWatch,
        private ConnectionStartingPermissions $starting,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * Each choice with the connections it reaches. `shared` is the value they all hold, or null
     * when they differ. A choice no connection offers has no row. Scan Requests also carries,
     * by each choice that calls for it, the warning a connection's own dialog gives about a
     * media server that does not watch its folders, once for each such server, and `example`,
     * the change a library scan finds that its description and the warning give, from
     * {@see ScanRequests::importExample()}.
     *
     * @return array{
     *     scan: array{connections: list<array{name: string, value: ScanRequests}>, shared: ScanRequests|null, warnings: array<string, string>, example: string}|null,
     *     changes: list<array{change: ConnectionChange, connections: list<string>, on: list<string>, shared: bool|null}>
     * }
     */
    public function rows(): array
    {
        $apps = $this->apps();
        $scanning = [];
        foreach ($apps as $app) {
            if (ConnectionTypeCatalog::supportsScanRequests($app->type)) {
                $scanning[] = ['name' => self::name($app), 'value' => $app->scanRequests];
            }
        }
        $values = array_unique(array_map(static fn(array $row): string => $row['value']->value, $scanning));
        $example = ScanRequests::importExample(array_map(static fn(Connection $app): string => $app->type, $apps));
        $warnings = $scanning === [] ? [] : $this->scanWarnings($apps, $example);

        $changes = [];
        foreach (ConnectionChange::cases() as $change) {
            $offering = array_values(array_filter($apps, static fn(Connection $app): bool => in_array($change, ConnectionTypeCatalog::changesOf($app->type), true)));
            if ($offering === []) {
                continue;
            }
            $on = array_values(array_filter($offering, static fn(Connection $app): bool => $app->allows($change)));
            $changes[] = [
                'change'      => $change,
                'connections' => array_map(self::name(...), $offering),
                'on'          => array_map(self::name(...), $on),
                'shared'      => match (count($on)) {
                    0 => false,
                    count($offering) => true,
                    default => null,
                },
            ];
        }

        return [
            'scan'    => $scanning === [] ? null : ['connections' => $scanning, 'shared' => count($values) === 1 ? $scanning[0]['value'] : null, 'warnings' => $warnings, 'example' => $example],
            'changes' => $changes,
        ];
    }

    /**
     * Sets Scan Requests and each listed permission on every connection whose type offers it. A
     * null Scan Requests, and a permission left out, keep each connection's own value. Each listed
     * permission is also what a connection added later starts with, which
     * {@see ConnectionStartingPermissions} keeps.
     *
     * @param array<string, bool> $changes on or off, keyed by {@see ConnectionChange} value
     * @return Result<int> how many connections changed
     */
    public function save(?ScanRequests $scan, array $changes): Result
    {
        $kept = $changes === [] ? null : $this->starting->save($changes)->log($this->resultHandler, __METHOD__);
        if ($kept !== null && $kept->isFailure()) {
            return $kept;
        }
        $arrays = [];
        $changed = 0;
        foreach ($this->connections->getConnections() as $connection) {
            $row = $connection->toArray();
            $before = $row;
            if ($scan !== null && ConnectionTypeCatalog::supportsScanRequests($connection->type)) {
                $row['scan_requests'] = $scan->value;
            }
            $offered = ConnectionTypeCatalog::changesOf($connection->type);
            if ($offered !== []) {
                // Each permission the type offers, in its own order, on where the save turns it
                // on or where the connection holds it and the save leaves it alone.
                $row['allowed_changes'] = array_values(array_map(
                    static fn(ConnectionChange $change): string => $change->value,
                    array_filter($offered, static fn(ConnectionChange $change): bool => $changes[$change->value] ?? $connection->allows($change)),
                ));
            }
            $changed += $row === $before ? 0 : 1;
            $arrays[] = $row;
        }
        if ($changed === 0) {
            return Result::successWithInt(0, 'Every connection already held these choices.', LogLevel::Debug);
        }

        $saved = $this->configSync->saveConnections($arrays)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $saved;
        }
        $this->logger->info('Setup set ' . self::summary($scan, $changes) . ' for every connection, which changed ' . $changed . '.', LogCategory::forClass(self::class));

        return Result::successWithInt($changed, '', LogLevel::Debug);
    }

    /**
     * What each connection holds when they differ, after the words "Differs by connection", as
     * in "Plex and Jellyfin have Off, and Sonarr has All Changes."
     *
     * @param list<array{name: string, value: ScanRequests}> $connections
     */
    public static function scanDifference(array $connections): string
    {
        $names = [];
        foreach ($connections as $connection) {
            $names[$connection['value']->label()][] = $connection['name'];
        }
        $clauses = [];
        foreach ($names as $label => $named) {
            $clauses[] = ListWords::joined($named) . (count($named) === 1 ? ' has ' : ' have ') . $label;
        }

        return self::clauses($clauses) . '.';
    }

    /**
     * Which connections have a permission on and which off, as in "It is on for Plex, and off
     * for Jellyfin and Emby."
     *
     * @param list<string> $connections
     * @param list<string> $on
     */
    public static function changeDifference(array $connections, array $on): string
    {
        $off = array_values(array_diff($connections, $on));

        return 'It is on for ' . ListWords::joined($on) . ', and off for ' . ListWords::joined($off) . '.';
    }


    /**
     * Clauses that may hold "and" themselves, so even two take a comma, as in "A has X, and B has Y".
     *
     * @param list<string> $clauses
     */
    private static function clauses(array $clauses): string
    {
        $last = array_pop($clauses);

        return $clauses === [] ? (string) $last : implode(', ', $clauses) . ', and ' . $last;
    }

    /**
     * The folder watching warning of each Scan Requests choice that a media server would miss
     * changes under, keyed by the choice's value. A choice no server misses anything under has
     * no entry.
     *
     * @param list<Connection> $apps
     * @param string $example the change from outside Tabularr the warnings name
     * @return array<string, string>
     */
    private function scanWarnings(array $apps, string $example): array
    {
        $statuses = $this->folderWatch->statuses();
        $warnings = [];
        foreach (ScanRequests::cases() as $choice) {
            $said = [];
            foreach ($apps as $app) {
                if (ConnectionRole::forType($app->type) === ConnectionRole::MediaServer && ConnectionTypeCatalog::supportsScanRequests($app->type)) {
                    $said[] = ($statuses[$app->id] ?? FolderWatchStatus::Unknown)->namedWarning($choice, self::name($app), $example);
                }
            }
            $said = array_values(array_filter($said, static fn(string $text): bool => $text !== ''));
            if ($said !== []) {
                $warnings[$choice->value] = implode(' ', $said);
            }
        }

        return $warnings;
    }

    /** @return list<Connection> every connection that is not a metadata provider, in the stored order */
    private function apps(): array
    {
        return array_values(array_filter(
            $this->connections->getConnections(),
            static fn(Connection $connection): bool => ConnectionRole::forType($connection->type) !== ConnectionRole::MetadataProvider,
        ));
    }

    private static function name(Connection $connection): string
    {
        return ConnectionTypeCatalog::displayName($connection->name, $connection->type);
    }

    /** @param array<string, bool> $changes */
    private static function summary(?ScanRequests $scan, array $changes): string
    {
        $parts = $scan === null ? [] : ['Scan Requests to ' . $scan->label()];
        foreach ($changes as $value => $on) {
            $change = ConnectionChange::tryFrom($value);
            if ($change !== null) {
                $parts[] = $change->label() . ($on ? ' on' : ' off');
            }
        }

        return implode(', ', $parts);
    }
}
