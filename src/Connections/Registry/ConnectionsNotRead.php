<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DbClock;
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
 *
 * A run that reads several accounts of a server, such as Save Watch History, adds an account the
 * server answered about and could not give, and the same sentence names it beside the
 * connections, as "Kid on Lab Plex", with its reason after theirs.
 *
 * Each connection is kept by its config key, because an imported or restored settings file can give
 * two connections one name, and a list kept by name would lose the second one and its reason. The
 * sentences then say the address after each of the names that are the same.
 */
final class ConnectionsNotRead
{
    /** @var array<string, array{name: string, address: string, failure: ConnectionFailure|null, credential: string, connection: Connection|null, metAt: string}> by config key */
    private array $failed = [];

    /** @var array<string, array{name: string, address: string, outage: ConnectionOutage}> by config key */
    private array $leftOut = [];

    /** @var array<string, array{server: string, account: string, reason: string}> by "account on server" */
    private array $accounts = [];

    public function __construct(private readonly DateFormatter $dates) {}

    /**
     * Adds a connection a request failed to reach or to read, with the kind of failure, or null
     * when the failure carried none. A connection already added keeps its first failure and the
     * time the run met it, which is now unless `$metAt` names another time.
     */
    public function failed(Connection $connection, ?ConnectionFailure $failure, ?string $metAt = null): void
    {
        if ($this->has($connection->id)) {
            return;
        }
        $this->failed[$connection->id] = [
            'name'       => self::nameOf($connection),
            'address'    => ConnectionFailure::addressOf($connection),
            'failure'    => $failure,
            'credential' => ConnectionFailure::credentialOf($connection->type),
            'connection' => $connection,
            'metAt'      => $metAt ?? DbClock::now(),
        ];
    }

    /**
     * Adds a connection the connection monitor holds unavailable, which the run did not ask. A
     * connection the run already asked and could not read stays a failed one, because the monitor
     * can hold a connection unavailable while a run still works, and the run's own failure is what
     * happened to it in this run.
     */
    public function leftOut(Connection $connection, ConnectionOutage $outage): void
    {
        if (!$this->has($connection->id)) {
            $this->leftOut[$connection->id] = ['name' => self::nameOf($connection), 'address' => ConnectionFailure::addressOf($connection), 'outage' => $outage];
        }
    }

    /**
     * Adds an account of a server that answered, which the server could not give, with the sentence
     * that says why. An account already added keeps its first reason.
     */
    public function accountNotRead(Connection $server, string $account, string $reason): void
    {
        $server = self::nameOf($server);
        $this->accounts[$account . ' on ' . $server] ??= ['server' => $server, 'account' => $account, 'reason' => trim($reason)];
    }

    /**
     * Takes back a connection the run could not read, failed or left out, because it answers
     * again, so the leading sentence no longer names it.
     */
    public function answeredAgain(string $key): void
    {
        unset($this->failed[$key], $this->leftOut[$key]);
    }

    public function isEmpty(): bool
    {
        return $this->failed === [] && $this->leftOut === [] && $this->accounts === [];
    }

    /**
     * The sentence a row of the run that names the connection gives it, without the address the
     * run's leading sentence gives, such as "Lab Jellyfin did not answer." or "Lab Emby has been
     * unavailable since 2026-12-10 07:02:02.", or '' for a connection the run read.
     */
    public function briefly(string $key): string
    {
        if (isset($this->leftOut[$key])) {
            return sprintf('%s has been unavailable since %s.', $this->leftOut[$key]['name'], $this->dates->absoluteUnbroken($this->leftOut[$key]['outage']->since));
        }
        $failed = $this->failed[$key] ?? null;
        if ($failed === null) {
            return '';
        }

        return $failed['failure'] !== null ? $failed['failure']->brief($failed['name'], $failed['credential']) : sprintf('%s could not be read.', $failed['name']);
    }

    /** How many connections the run could not read, failed and left out together. */
    public function count(): int
    {
        return count($this->failed) + count($this->leftOut);
    }

    /** How many accounts of servers that answered the run could not read. */
    public function accountsNotRead(): int
    {
        return count($this->accounts);
    }

    /**
     * The connections a request of the run failed to reach or to read, each with the kind of
     * failure and when the run met it, or null when Tabularr holds one of them no more.
     *
     * @return list<array{connection: Connection, failure: ConnectionFailure|null, metAt: string}>|null
     */
    public function failures(): ?array
    {
        $failures = [];
        foreach ($this->failed as $entry) {
            if ($entry['connection'] === null) {
                return null;
            }
            $failures[] = ['connection' => $entry['connection'], 'failure' => $entry['failure'], 'metAt' => $entry['metAt']];
        }

        return $failures;
    }

    /**
     * The names of the connections the run could not read, failed first, as the sentences give them.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_values([...array_map($this->shownName(...), array_keys($this->failed)), ...array_map($this->shownName(...), array_keys($this->leftOut))]);
    }

    /** @return list<string> the config keys of the connections the run could not read, failed first */
    public function keys(): array
    {
        return array_map(strval(...), [...array_keys($this->failed), ...array_keys($this->leftOut)]);
    }

    /** Whether the run asked every one of these connections nothing, because the monitor holds each unavailable. */
    public function allLeftOut(): bool
    {
        return $this->failed === [];
    }

    /** Whether the connection by this config key is one the run could not read. */
    public function has(string $key): bool
    {
        return isset($this->failed[$key]) || isset($this->leftOut[$key]);
    }

    /**
     * Whether the connection by this config key gave the run no answer: left out because the monitor
     * holds it unavailable, or asked and reached nothing, rather than an answer Tabularr could not
     * use or a failure of no known kind.
     */
    public function didNotAnswer(string $key): bool
    {
        if (isset($this->leftOut[$key])) {
            return true;
        }
        $failure = $this->failed[$key]['failure'] ?? null;

        return $failure !== null && !$failure->answered();
    }

    /** Whether the run left the connection by this config key out, unasked, because the monitor holds it unavailable. */
    public function wasLeftOut(string $key): bool
    {
        return isset($this->leftOut[$key]);
    }

    /**
     * The name the sentences give the connection: its own, with its address after it when another
     * connection of the list has the same name.
     */
    private function shownName(string|int $key): string
    {
        $entry = $this->failed[$key] ?? $this->leftOut[$key] ?? null;
        if ($entry === null) {
            return '';
        }
        $names = [...array_column($this->failed, 'name'), ...array_column($this->leftOut, 'name')];

        return count(array_keys($names, $entry['name'], true)) > 1 ? sprintf('%s (%s)', $entry['name'], $entry['address']) : $entry['name'];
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
        if ($this->failed === [] && $this->accounts === []) {
            return $this->leftOutSentences($one, $many);
        }
        $names = [...array_map($this->shownName(...), array_keys($this->failed)), ...array_map(strval(...), array_keys($this->accounts)), ...array_map($this->shownName(...), array_keys($this->leftOut))];
        $lead = sprintf(
            '%s %s, so %s.',
            ListWords::joined($names),
            $this->leftOut === [] && $this->accounts === [] && $this->noneAnswered() ? 'did not answer' : 'could not be read',
            CountFormatter::noun(count($names), $one, $many),
        );

        $reasons = [$this->failed === [] ? '' : $this->failedReasons(), $this->accountReasons(), $this->leftOutSentences(null, null)];

        return implode(' ', [$lead, ...array_filter($reasons, static fn(string $reason): bool => $reason !== '')]);
    }

    /**
     * Why each account could not be read: the reason alone when the run could not read only accounts
     * and for one reason, which the leading sentence then names, else the accounts of each reason
     * before it, as "Kid on Lab Plex: The server has no such account that can be read."
     */
    private function accountReasons(): string
    {
        $byReason = [];
        foreach ($this->accounts as $label => $account) {
            $byReason[$account['reason']][] = (string) $label;
        }
        if ($byReason === []) {
            return '';
        }
        if (count($byReason) === 1 && $this->failed === [] && $this->leftOut === []) {
            return (string) array_key_first($byReason);
        }
        $sentences = [];
        foreach ($byReason as $reason => $labels) {
            $sentences[] = ListWords::joined($labels) . ': ' . $reason;
        }

        return implode(' ', $sentences);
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
        foreach ($this->failed as $failed) {
            $reasons[] = $failed['failure'] !== null
                ? $failed['failure']->sentence($failed['name'], $failed['address'], $failed['credential'])
                : sprintf('The request to %s at %s failed.', $failed['name'], $failed['address']);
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
        $names = array_map($this->shownName(...), array_keys($this->leftOut));
        $since = array_map(fn(array $entry): string => $this->dates->absoluteUnbroken($entry['outage']->since), array_values($this->leftOut));
        // What the task did about them comes before the times, because the Task Dashboard shows the
        // first two lines of the message and several times can fill both.
        $so = $one === null || $many === null ? ' ' : ', so ' . CountFormatter::noun(count($names), $one, $many) . ', ';
        if (count($names) === 1) {
            $lead = sprintf('%s was left out%sbecause it has been unavailable since %s.', $names[0], $so, $since[0]);
        } elseif (count(array_unique($since)) === 1) {
            $lead = sprintf('%s were left out%sbecause they have been unavailable since %s.', ListWords::joined($names), $so, $since[0]);
        } else {
            $each = array_map(static fn(string $name, string $at): string => $name . ' since ' . $at, $names, $since);
            $lead = sprintf('%s were left out%sbecause they have been unavailable, %s.', ListWords::joined($names), $so, ListWords::joined($each));
        }

        $reasons = array_filter(array_map(static fn(array $entry): string => ConnectionOutage::reason($entry['outage']->failure), $this->leftOut));

        return trim($lead . ' ' . implode(' ', $reasons));
    }

    /**
     * The connections the run could not read, as plain values a scan's lane writes in its closing
     * summary, which {@see absorb()} reads in the scan's own process. The accounts are left out,
     * because no lane reads them.
     *
     * @return array{failed: array<string, array{name: string, address: string, failure: ?string, credential: string, metAt: string}>, leftOut: array<string, array{name: string, address: string, since: string, failure: string}>}
     */
    public function toArray(): array
    {
        return [
            'failed'  => array_map(static fn(array $entry): array => ['name' => $entry['name'], 'address' => $entry['address'], 'failure' => $entry['failure']?->value, 'credential' => $entry['credential'], 'metAt' => $entry['metAt']], $this->failed),
            'leftOut' => array_map(static fn(array $entry): array => ['name' => $entry['name'], 'address' => $entry['address'], 'since' => $entry['outage']->since, 'failure' => $entry['outage']->failure], $this->leftOut),
        ];
    }

    /**
     * Adds the connections another run could not read, from {@see toArray()}'s values, keeping
     * each connection this run already added as it is. Anything that is not such a value is passed
     * over, because it comes from a file another process wrote. `$connectionOf` answers the
     * connection a config key names, which {@see failures()} gives back.
     *
     * @param (\Closure(string): ?Connection)|null $connectionOf
     */
    public function absorb(mixed $saved, ?\Closure $connectionOf = null): void
    {
        if (!is_array($saved)) {
            return;
        }
        foreach (is_array($saved['failed'] ?? null) ? $saved['failed'] : [] as $key => $entry) {
            $key = (string) $key;
            if (is_array($entry) && !$this->has($key)) {
                $this->failed[$key] = [
                    'name'       => Cast::toString($entry['name'] ?? $key),
                    'address'    => Cast::toString($entry['address'] ?? ''),
                    'failure'    => ConnectionFailure::tryFrom(Cast::toString($entry['failure'] ?? '')),
                    'credential' => Cast::toString($entry['credential'] ?? 'API key'),
                    'connection' => $connectionOf === null ? null : $connectionOf($key),
                    'metAt'      => Cast::toString($entry['metAt'] ?? DbClock::now()),
                ];
            }
        }
        foreach (is_array($saved['leftOut'] ?? null) ? $saved['leftOut'] : [] as $key => $entry) {
            $key = (string) $key;
            if (is_array($entry) && !$this->has($key)) {
                $this->leftOut[$key] = [
                    'name'    => Cast::toString($entry['name'] ?? $key),
                    'address' => Cast::toString($entry['address'] ?? ''),
                    'outage'  => new ConnectionOutage(Cast::toString($entry['since'] ?? ''), Cast::toString($entry['failure'] ?? '')),
                ];
            }
        }
    }

    private static function nameOf(Connection $connection): string
    {
        return $connection->name !== '' ? $connection->name : $connection->id;
    }
}
