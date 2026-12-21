<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * How often the provider's address may be asked, and who asked it last.
 *
 * Both are one small file under the runtime directory, because every worker thread has its own
 * objects and the limit holds over all of them. The file holds times, counts, the names servers
 * gave, the keys of the connections requests came from, and the ids of the servers Tabularr has a
 * connection to, never an address. A file that cannot be opened allows nothing, so the limit never
 * opens by a failure.
 *
 * Each Plex that Tabularr has a connection to has an allowance of its own, which a request uses when
 * {@see PlexProviderCallers} found that it came from that connection's address, and every other
 * caller shares one more. A caller that uses its allowance up is refused while a connected Plex is
 * still answered, because nobody can choose the address a request comes from as it can choose a
 * header.
 *
 * Who asked is kept for a few servers. Anyone who has the address can name a new server with each
 * request, so a server Tabularr has a connection to keeps its line, and the others take turns in
 * what is left. A server is known to be connected when its request came from its connection's
 * address, from its first request, or when a sync or a check recorded its id. A line that came
 * from a connection's address is changed only by requests from that address, so another caller that
 * gives the same id adds nothing to it.
 */
class PlexProviderActivity
{
    /** The file name under the runtime directory. */
    public const string FILE_NAME = AppDataRoot::PLEX_PROVIDER_ACTIVITY;

    /** The servers kept, so a caller that names itself anew each time adds no more. */
    private const int SERVERS_KEPT = 8;

    /** How long the ids of the connected servers are used before they are read again. */
    private const int CONNECTED_SECONDS = 60;

    private readonly \Closure $now;

    private readonly \Closure $connected;

    /**
     * @param (\Closure(): float)|null $now the time, which a test replaces
     * @param (\Closure(): list<string>)|null $connected the ids of the servers Tabularr has a
     *        connection to, read only when a line has to make room for another, and at most once a minute
     */
    public function __construct(
        private readonly string $path,
        ?\Closure $now = null,
        ?\Closure $connected = null,
    ) {
        $this->now = $now ?? static fn(): float => microtime(true);
        $this->connected = $connected ?? static fn(): array => [];
    }

    /**
     * Takes one request off the caller's allowance, and notes who asked. False when the allowance
     * is used up.
     *
     * @param string $connection the key of the connection whose address the request came from, or
     *        '' for any other caller
     */
    public function admit(PlexProviderAsker $asker, string $connection = ''): bool
    {
        return $this->admission($asker, $connection)->isAdmitted();
    }

    /**
     * Takes one request off the caller's allowance, and notes who asked. A refusal says whether it
     * is one of the first {@see SettingsRegistry::PLEX_PROVIDER_REFUSALS_KEPT_A_MINUTE} of its
     * caller's minute, which the Recent Requests list keeps.
     *
     * Each allowance refills at {@see SettingsRegistry::PLEX_PROVIDER_REQUESTS_PER_SECOND} a second up
     * to {@see SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST}.
     *
     * @param string $connection the key of the connection whose address the request came from, or
     *        '' for any other caller
     */
    public function admission(PlexProviderAsker $asker, string $connection = ''): PlexProviderAdmission
    {
        $now = ($this->now)();
        $allowed = false;
        $keepRefusal = false;
        $kept = $this->change(function (array $state) use ($now, $asker, $connection, &$allowed, &$keepRefusal): array {
            $allowance = self::allowanceOf($state, $connection);
            $left = Cast::toFloat($allowance['left'] ?? SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST);
            $elapsed = max(0.0, $now - Cast::toFloat($allowance['at'] ?? $now));
            $left = min((float) SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST, $left + $elapsed * SettingsRegistry::PLEX_PROVIDER_REQUESTS_PER_SECOND);
            $allowed = $left >= 1.0;
            $allowance['left'] = $allowed ? $left - 1.0 : $left;
            $allowance['at'] = $now;
            if ($allowed) {
                return $this->noted(self::withAllowance($state, $connection, $allowance), $asker, $connection, ['asked' => (int) $now], (int) $now);
            }
            $minute = (int) floor($now / 60);
            $refused = Cast::toInt($allowance['refused_minute'] ?? 0) === $minute ? Cast::toInt($allowance['refused'] ?? 0) : 0;
            $keepRefusal = $refused < SettingsRegistry::PLEX_PROVIDER_REFUSALS_KEPT_A_MINUTE;
            $allowance['refused_minute'] = $minute;
            $allowance['refused'] = $refused + ($keepRefusal ? 1 : 0);

            return self::withAllowance($state, $connection, $allowance);
        });

        return match (true) {
            !$kept       => PlexProviderAdmission::Refused,
            $allowed     => PlexProviderAdmission::Admitted,
            $keepRefusal => PlexProviderAdmission::RefusedAndKept,
            default      => PlexProviderAdmission::Refused,
        };
    }

    /**
     * Takes what an answer cost beyond the one request {@see admission()} took: one more for each
     * {@see SettingsRegistry::PLEX_PROVIDER_EPISODES_A_REQUEST} episodes it was made from, from the
     * allowance of the caller that asked. The allowance may fall below nothing, so the caller's
     * requests after a costly answer are refused until the rate has filled it again. An answer is
     * counted after it is made, because only then is its size known.
     */
    public function chargeEpisodes(int $episodes, string $connection = ''): void
    {
        $more = intdiv(max(0, $episodes), SettingsRegistry::PLEX_PROVIDER_EPISODES_A_REQUEST);
        if ($more === 0) {
            return;
        }
        $this->change(static function (array $state) use ($more, $connection): array {
            $allowance = self::allowanceOf($state, $connection);
            $allowance['left'] = Cast::toFloat($allowance['left'] ?? SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST) - $more;

            return self::withAllowance($state, $connection, $allowance);
        });
    }

    /** Counts a season that was answered with text. */
    public function countSeason(): void
    {
        $this->change(static function (array $state): array {
            $state['seasons'] = Cast::toInt($state['seasons'] ?? 0) + 1;

            return $state;
        });
    }

    /**
     * Notes that a server still asks an address that was replaced, at most once a minute. Whoever
     * has an old address can claim any name, so it takes the place of no server that is listed.
     */
    public function noteFormerAddress(PlexProviderAsker $asker, string $connection = ''): void
    {
        $now = (int) ($this->now)();
        if ($asker->machineId === '') {
            return;
        }
        $servers = $this->servers();
        $known = array_find($servers, static fn(array $server): bool => $server['machine'] === $asker->machineId);
        if ($known === null ? count($servers) >= self::SERVERS_KEPT : $now - $known['former'] < 60) {
            return;
        }
        $this->change(fn(array $state): array => $this->noted($state, $asker, $connection, ['former' => $now], $now));
    }

    /** Forgets what was asked, for a new address. The allowance stays. */
    public function forgetAsked(): void
    {
        $this->change(static function (array $state): array {
            unset($state['servers'], $state['seasons']);

            return $state;
        });
    }

    /** How many seasons were answered with text since the address was made. */
    public function seasons(): int
    {
        return Cast::toInt($this->state()['seasons'] ?? 0);
    }

    /**
     * The servers that asked, the last one first, with the times of the last request to the address
     * and to one that was replaced, 0 for never, and the key of the connection whose address the
     * server asked from, '' for none.
     *
     * @return list<array{machine: string, name: string, asked: int, former: int, connection: string}>
     */
    public function servers(): array
    {
        return self::serversOf($this->state()['servers'] ?? null);
    }

    /** @return array<array-key, mixed> */
    private function state(): array
    {
        $raw = @file_get_contents($this->path);

        return is_string($raw) ? Json::decodeObjectOrEmpty($raw) : [];
    }

    /**
     * Writes over what is there rather than emptying the file first, because an empty file is a full allowance.
     *
     * @param \Closure(array<array-key, mixed>): array<array-key, mixed> $next
     * @return bool whether the change was kept
     */
    private function change(\Closure $next): bool
    {
        if (!is_dir(dirname($this->path))) {
            @mkdir(dirname($this->path), 0700, true);
        }
        $handle = @fopen($this->path, 'c+b');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            return false;
        }
        $text = Json::encodeValue($next(Json::decodeObjectOrEmpty((string) stream_get_contents($handle))));
        $kept = $text !== null && rewind($handle) && @fwrite($handle, $text) === strlen($text) && @fflush($handle) && ftruncate($handle, strlen($text));
        fclose($handle);

        return $kept;
    }

    /**
     * The allowance of one caller: the top of the state for every caller without a connection, which
     * keeps the file of an earlier version valid, and an entry under `callers` for each connection.
     *
     * @param array<array-key, mixed> $state
     * @return array<array-key, mixed>
     */
    private static function allowanceOf(array $state, string $connection): array
    {
        if ($connection === '') {
            return $state;
        }

        return Cast::toStringKeyedArray(Cast::toStringKeyedArray($state['callers'] ?? [])[$connection] ?? []);
    }

    /**
     * @param array<array-key, mixed> $state
     * @param array<array-key, mixed> $allowance
     * @return array<array-key, mixed>
     */
    private static function withAllowance(array $state, string $connection, array $allowance): array
    {
        $fields = array_intersect_key($allowance, array_flip(['left', 'at', 'refused_minute', 'refused']));
        if ($connection === '') {
            return [...$state, ...$fields];
        }
        $callers = Cast::toStringKeyedArray($state['callers'] ?? []);
        $callers[$connection] = $fields;
        $state['callers'] = $callers;

        return $state;
    }

    /**
     * The state with the asker's line first. When the lines are more than are kept, each server
     * Tabularr has a connection to keeps its line, and the other lines that asked last fill the rest.
     *
     * @param array<array-key, mixed> $state
     * @param array{asked?: int, former?: int} $times
     * @return array<array-key, mixed>
     */
    private function noted(array $state, PlexProviderAsker $asker, string $connection, array $times, int $now): array
    {
        $kept = self::serversOf($state['servers'] ?? null);
        // Plex names itself on every request but the one it makes as the provider is added.
        if ($asker->machineId === '') {
            return $state;
        }
        $known = array_find($kept, static fn(array $server): bool => $server['machine'] === $asker->machineId);
        // Only the connection's own address changes a line that came from it.
        if ($known !== null && $known['connection'] !== '' && $known['connection'] !== $connection) {
            return $state;
        }
        $server = [
            'machine'    => $asker->machineId,
            'name'       => $asker->name !== '' ? $asker->name : $known['name'] ?? '',
            'asked'      => $times['asked'] ?? $known['asked'] ?? 0,
            'former'     => $times['former'] ?? $known['former'] ?? 0,
            'connection' => $connection,
        ];
        $listed = [$server, ...array_values(array_filter($kept, static fn(array $other): bool => $other['machine'] !== $asker->machineId))];
        if (count($listed) <= self::SERVERS_KEPT) {
            $state['servers'] = $listed;

            return $state;
        }
        if ($now - Cast::toInt($state['connected_at'] ?? 0) >= self::CONNECTED_SECONDS || $now < Cast::toInt($state['connected_at'] ?? 0)) {
            $state['connected'] = array_values(array_unique(array_filter(($this->connected)(), static fn(string $id): bool => $id !== '')));
            $state['connected_at'] = $now;
        }
        $connected = array_map(Cast::toString(...), Cast::toList($state['connected'] ?? []));
        $isConnected = static fn(array $line): bool => $line['connection'] !== '' || in_array($line['machine'], $connected, true);
        $room = max(0, self::SERVERS_KEPT - count(array_filter($listed, $isConnected)));
        $state['servers'] = array_values(array_filter($listed, static function (array $line) use ($isConnected, &$room): bool {
            return $isConnected($line) || $room-- > 0;
        }));

        return $state;
    }

    /** @return list<array{machine: string, name: string, asked: int, former: int, connection: string}> */
    private static function serversOf(mixed $servers): array
    {
        $read = [];
        foreach (Cast::toList($servers) as $server) {
            if (is_array($server)) {
                $read[] = [
                    'machine' => Cast::toString($server['machine'] ?? ''),
                    'name'    => Cast::toString($server['name'] ?? ''),
                    'asked'   => Cast::toInt($server['asked'] ?? 0),
                    'former'  => Cast::toInt($server['former'] ?? 0),
                    'connection' => Cast::toString($server['connection'] ?? ''),
                ];
            }
        }

        return $read;
    }
}
