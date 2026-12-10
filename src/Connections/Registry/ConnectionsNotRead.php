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

    /**
     * Adds a connection the connection monitor holds unavailable, which the run did not ask. A
     * connection the run already asked and could not read stays a failed one, because the monitor
     * can hold a connection unavailable while a run still works, and the run's own failure is what
     * happened to it in this run.
     */
    public function leftOut(Connection $connection, ConnectionOutage $outage): void
    {
        $name = self::nameOf($connection);
        if (isset($this->failed[$name]) || isset($this->leftOut[$name])) {
            return;
        }
        $this->leftOut[$name] = $outage;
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

    /** Whether the run left the connection by this name out, unasked, because the monitor holds it unavailable. */
    public function wasLeftOut(string $name): bool
    {
        return isset($this->leftOut[$name]);
    }

    /**
     * The sentences that lead the run's message, or '' when every connection was read.
     *
     * `$one` and `$many` say what the task did about the connections it could not read, for
     * one connection and for several, such as "its recent changes are read again on the next
     * run" and "their recent changes are read again on the next run". One sentence names every
     * such connection with that consequence, and the sentences after it say why: the shared
     * reason when the requests failed the same way, each connection's own when they did not,
     * and for a connection left out, since when the connection monitor has held it
     * unavailable and the reason its last check gave.
     */
    public function sentences(string $one, string $many): string
    {
        if ($this->failed === []) {
            return $this->leftOutSentences($one, $many);
        }
        $names = $this->names();
        $lead = sprintf(
            '%s %s, so %s.',
            ListWords::joined($names),
            $this->leftOut === [] && $this->noneAnswered() ? 'did not answer' : 'could not be read',
            count($names) === 1 ? $one : $many,
        );

        return trim($lead . ' ' . $this->failedReasons() . ' ' . $this->leftOutSentences(null, null));
    }

    /** Whether every failed request reached nothing, rather than an answer Tabularr could not use. */
    private function noneAnswered(): bool
    {
        foreach ($this->failed as $failed) {
            if ($failed['failure'] === null || $failed['failure']->answered()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Why the failed requests failed: the shared reason when they failed the same way, else each
     * one's own. A refused credential is the same way only when the services send the same kind of
     * credential, because one sentence names it for all of them.
     */
    private function failedReasons(): string
    {
        $kinds = array_values(array_unique(array_map(
            static fn(array $failed): string => ($failed['failure']->value ?? '') . ($failed['failure'] === ConnectionFailure::CredentialRefused ? ' ' . $failed['credential'] : ''),
            $this->failed,
        )));
        $first = reset($this->failed);
        $addresses = array_values(array_unique(array_column($this->failed, 'address')));
        if ($first !== false && $addresses !== [] && count($kinds) === 1 && $first['failure'] !== null) {
            return $first['failure']->reasonAt($addresses, $first['credential']);
        }

        $reasons = [];
        foreach ($this->failed as $name => $failed) {
            $reasons[] = $failed['failure'] !== null
                ? $failed['failure']->sentence((string) $name, $failed['address'], $failed['credential'])
                : sprintf('The request to %s at %s failed.', $name, $failed['address']);
        }

        return implode(' ', $reasons);
    }

    /**
     * The sentence that says which connections were left out and since when, followed by the
     * reason the connection monitor's last check gave. It ends with what the task did about
     * them when `$one` and `$many` are given, which is when no lead sentence said it already.
     */
    private function leftOutSentences(?string $one, ?string $many): string
    {
        if ($this->leftOut === []) {
            return '';
        }
        $names = array_map(strval(...), array_keys($this->leftOut));
        $since = array_map(fn(ConnectionOutage $outage): string => $this->dates->absolute($outage->since), $this->leftOut);
        $so = $one === null || $many === null ? '' : ', so ' . (count($names) === 1 ? $one : $many);
        if (count($names) === 1) {
            $lead = sprintf('%s was left out because it has been unavailable since %s%s.', $names[0], $since[$names[0]], $so);
        } elseif (count(array_unique($since)) === 1) {
            $lead = sprintf('%s were left out because they have been unavailable since %s%s.', ListWords::joined($names), reset($since), $so);
        } else {
            $each = [];
            foreach ($since as $name => $at) {
                $each[] = $name . ' since ' . $at;
            }
            $lead = sprintf('%s were left out because they are unavailable, %s%s.', ListWords::joined($names), ListWords::joined($each), $so);
        }

        $reasons = array_filter(array_map(static fn(ConnectionOutage $outage): string => ConnectionOutage::reason($outage->failure), $this->leftOut));

        return trim($lead . ' ' . implode(' ', $reasons));
    }

    private static function nameOf(Connection $connection): string
    {
        return $connection->name !== '' ? $connection->name : $connection->id;
    }
}
