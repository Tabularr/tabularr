<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Utils\DateFormatter;
use App\Core\Utils\ListWords;

/**
 * The connections one task run could not read, and the sentences that lead the run's message.
 *
 * A task that reads several connections adds each one it could not read, and its message then
 * opens with one sentence that names them together, says why, and says what the task did
 * about them, such as "Sonarr and Radarr did not answer, so their filename layouts were not
 * refreshed. Nothing is accepting connections at 127.0.0.1:8989 or 127.0.0.1:7878." The same
 * words are never repeated for each connection or for each step, and the names come first, so
 * the part of the message the Tasks row shows before it is cut names the connections.
 *
 * A connection the connection monitor already holds unavailable is left out rather than asked,
 * and its sentence says so, since when, and the reason the monitor's latest check gave.
 */
final class ConnectionsNotRead
{
    /** @var array<string, array{address: string, failure: ConnectionFailure|null, credential: string}> by name */
    private array $failed = [];

    /** @var array<string, ConnectionOutage> by name */
    private array $leftOut = [];

    public function __construct(private readonly DateFormatter $dates) {}

    /**
     * Adds a connection a request failed to reach or to read, with the kind of failure, or null
     * when the failure carried none. A connection already added keeps its first failure.
     */
    public function failed(Connection $connection, ?ConnectionFailure $failure): void
    {
        $this->failedAt(
            self::nameOf($connection),
            ConnectionFailure::addressOf($connection),
            $failure,
            ConnectionFailure::credentialOf($connection->type),
        );
    }

    /** {@see failed()} for a caller that knows the connection by its name and address alone. */
    public function failedAt(string $name, string $address, ?ConnectionFailure $failure, string $credential = 'API key'): void
    {
        if (isset($this->failed[$name]) || isset($this->leftOut[$name])) {
            return;
        }
        $this->failed[$name] = ['address' => $address, 'failure' => $failure, 'credential' => $credential];
    }

    /** Adds a connection the connection monitor holds unavailable, which the run did not ask. */
    public function leftOut(Connection $connection, ConnectionOutage $outage): void
    {
        $this->leftOut[self::nameOf($connection)] = $outage;
    }

    public function isEmpty(): bool
    {
        return $this->failed === [] && $this->leftOut === [];
    }

    /** How many connections the run could not read, failed and left out together. */
    public function count(): int
    {
        return count($this->failed) + count($this->leftOut);
    }

    /**
     * The names of the connections the run could not read, failed first.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(strval(...), [...array_keys($this->failed), ...array_keys($this->leftOut)]);
    }

    /** Whether the connection by this name is one the run could not read. */
    public function has(string $name): bool
    {
        return isset($this->failed[$name]) || isset($this->leftOut[$name]);
    }

    /**
     * The sentences that lead the run's message, or '' when every connection was read.
     *
     * `$one` and `$many` say what the task did about the connections it could not read, for
     * one connection and for several, such as "its recent changes are read again on the next
     * run" and "their recent changes are read again on the next run".
     */
    public function sentences(string $one, string $many): string
    {
        return trim($this->failedSentences($one, $many) . ' ' . $this->leftOutSentences($one, $many));
    }

    private function failedSentences(string $one, string $many): string
    {
        if ($this->failed === []) {
            return '';
        }
        $names = array_map(strval(...), array_keys($this->failed));
        $kinds = array_values(array_unique(array_map(
            static fn(array $failed): string => $failed['failure']?->value ?? '',
            $this->failed,
        )));
        $unanswered = !in_array('', $kinds, true) && array_filter(
            $this->failed,
            static fn(array $failed): bool => $failed['failure']?->answered() ?? true,
        ) === [];
        $lead = sprintf(
            '%s %s, so %s.',
            ListWords::joined($names),
            $unanswered ? 'did not answer' : 'could not be read',
            count($names) === 1 ? $one : $many,
        );

        $first = $this->failed[$names[0]];
        if (count($kinds) === 1 && $first['failure'] !== null) {
            return $lead . ' ' . $first['failure']->reasonAt(
                array_values(array_unique(array_column($this->failed, 'address'))),
                $first['credential'],
            );
        }

        $reasons = [];
        foreach ($this->failed as $name => $failed) {
            $reasons[] = $failed['failure'] !== null
                ? $failed['failure']->sentence((string) $name, $failed['address'], $failed['credential'])
                : sprintf('The request to %s at %s failed.', $name, $failed['address']);
        }

        return $lead . ' ' . implode(' ', $reasons);
    }

    private function leftOutSentences(string $one, string $many): string
    {
        if ($this->leftOut === []) {
            return '';
        }
        $names = array_map(strval(...), array_keys($this->leftOut));
        $since = array_map(fn(ConnectionOutage $outage): string => $this->dates->absolute($outage->since), $this->leftOut);
        if (count($names) === 1) {
            $lead = sprintf('%s was left out because it has been unavailable since %s, so %s.', $names[0], $since[$names[0]], $one);
        } elseif (count(array_unique($since)) === 1) {
            $lead = sprintf('%s were left out because they have been unavailable since %s, so %s.', ListWords::joined($names), reset($since), $many);
        } else {
            $each = [];
            foreach ($since as $name => $at) {
                $each[] = $name . ' since ' . $at;
            }
            $lead = sprintf('%s were left out because they are unavailable, %s, so %s.', ListWords::joined($names), ListWords::joined($each), $many);
        }

        $reasons = array_filter(array_map(static fn(ConnectionOutage $outage): string => ConnectionOutage::reason($outage->failure), $this->leftOut));

        return trim($lead . ' ' . implode(' ', $reasons));
    }

    private static function nameOf(Connection $connection): string
    {
        return $connection->name !== '' ? $connection->name : $connection->id;
    }
}
