<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\MediaServer\ProviderSetup\ProviderRequestLog;
use App\MediaServer\ProviderSetup\ProviderRequestOutcome;
use App\Web\Presenters\StatusTone;

/**
 * What the Last Asked row says: how many seasons Tabularr answered, who asked, whose requests of
 * the last days all got no text and why, who still asks an address that was replaced, and who lists
 * the provider and does not ask. Plex itself says a provider is online in every case.
 *
 * The seasons are counted for the address and not for one server, so the count stands once above
 * the servers' lines as soon as one server has asked.
 */
final readonly class PlexProviderStatus
{
    private const int DAY = 86_400;

    /**
     * @param list<array{machine: string, name: string, asked: int, former: int, connection?: string}> $servers
     * @param list<array{connection: Connection, machine: string, lists: bool, former: bool}> $listings
     * @param array<string, array<string, int>> $recent How each caller's requests of the kept days
     *        ended, by outcome, less those for pictures and extras ({@see ProviderRequestLog::recentOutcomes()}).
     * @param string $unscanned The libraries whose first scan has not finished, named in one phrase,
     *        or empty when every first scan has finished.
     * @return list<PlexProviderStatusLine>
     */
    public static function lines(array $servers, array $listings, int $seasons, int $now, array $recent = [], string $unscanned = ''): array
    {
        $lines = [];
        $quietBefore = $now - SettingsRegistry::PLEX_PROVIDER_QUIET_DAYS * self::DAY;
        foreach ($servers as $server) {
            $listing = array_find($listings, static fn(array $listing): bool => $listing['machine'] === $server['machine']);
            $name = self::name($server, $listing['connection'] ?? null);
            if ($server['former'] > $server['asked']) {
                $lines[] = new PlexProviderStatusLine(StatusTone::Warning, $name . NameMark::fromStars(' still asks the old address. Add the new one with *Add to Plex*.'), steps: true);
            } elseif (($listing['lists'] ?? false) && $server['asked'] < $quietBefore) {
                $lines[] = new PlexProviderStatusLine(
                    StatusTone::Warning,
                    $name . ' lists the provider and has not asked since ' . PlexProviderStatusLine::TIME . '. Check that it reaches this address.',
                    $server['asked'],
                );
            } elseif ($server['asked'] > 0 && ($empty = self::noText($recent[self::callerOf($server)] ?? [], $unscanned)) !== '') {
                $lines[] = new PlexProviderStatusLine(StatusTone::Warning, $name . ' asked on ' . PlexProviderStatusLine::TIME . $empty, $server['asked']);
            } elseif ($server['asked'] > 0) {
                $lines[] = new PlexProviderStatusLine(StatusTone::Success, $name . ' asked on ' . PlexProviderStatusLine::TIME . '.', $server['asked']);
            }
        }
        foreach ($listings as $listing) {
            if (array_any($servers, static fn(array $server): bool => $server['machine'] === $listing['machine'])) {
                continue;
            }
            $name = self::name(['machine' => '', 'name' => '', 'asked' => 0, 'former' => 0], $listing['connection']);
            if ($listing['lists']) {
                $lines[] = new PlexProviderStatusLine(StatusTone::Warning, $name . ' lists the provider and has not asked yet. Check that it reaches this address.');
            } elseif ($listing['former']) {
                $lines[] = new PlexProviderStatusLine(StatusTone::Warning, $name . NameMark::fromStars(' has the old address and keeps asking it. Add the new one with *Add to Plex*.'), steps: true);
            }
        }

        if ($lines === []) {
            return [new PlexProviderStatusLine(StatusTone::Neutral, NameMark::fromStars('Plex has not asked yet. Add the address with *Add to Plex*, or add it in Plex yourself with the steps of *Add It Manually*.'), steps: true)];
        }
        if (array_any($servers, static fn(array $server): bool => $server['asked'] > 0)) {
            array_unshift($lines, new PlexProviderStatusLine(StatusTone::Neutral, 'Tabularr has answered ' . CountFormatter::withNoun($seasons, 'season', 'seasons') . ' since this address was made.'));
        }

        return $lines;
    }

    /**
     * What is left out of the answers, as sentences, for the connections without a key of their own
     * and the series fetched before one had it.
     *
     * @param list<Connection> $withoutKey
     * @param Result<int> $fetchedBefore
     * @return list<array{text: string, connection: string, type: string}>
     */
    public static function leftOut(array $withoutKey, Result $fetchedBefore): array
    {
        $lines = array_map(static function (Connection $connection): array {
            $label = ConnectionTypeCatalog::label($connection->type);
            $named = strcasecmp($connection->name, $label) === 0 ? 'its connection' : 'the ' . $connection->name . ' connection';

            return ['text' => $label . "'s text, because " . $named . ' has no API key of your own.', 'connection' => $connection->id, 'type' => $connection->type];
        }, $withoutKey);
        $before = $fetchedBefore->isSuccess() ? $fetchedBefore->getValue() : 0;
        if ($before > 0) {
            $lines[] = ['text' => CountFormatter::withNoun($before, 'series', 'series') . NameMark::fromStars(' fetched from TVDB before its connection had your API key. *Get Latest from TVDB* fetches them with it.'), 'connection' => '', 'type' => ''];
        }

        return $lines;
    }

    /**
     * The end of the line for a server none of whose requests of the kept days got text: how many
     * got nothing and the most common reason, and, when that reason is a file Tabularr does not
     * know while a first scan is unfinished, that the scan has to finish first. Empty when a
     * request got text or none was made.
     *
     * @param array<string, int> $outcomes requests by outcome value
     */
    private static function noText(array $outcomes, string $unscanned): string
    {
        $requests = array_sum($outcomes);
        if ($requests === 0 || ($outcomes[ProviderRequestOutcome::Answered->value] ?? 0) > 0) {
            return '';
        }
        $common = null;
        foreach (ProviderRequestOutcome::cases() as $outcome) {
            if (($outcomes[$outcome->value] ?? 0) > ($common === null ? 0 : $outcomes[$common->value] ?? 0)) {
                $common = $outcome;
            }
        }
        if ($common === null) {
            return '';
        }
        $text = ', but the ' . CountFormatter::withNoun($requests, 'request', 'requests') . ' it made in the last '
            . SettingsRegistry::PLEX_PROVIDER_REQUEST_DAYS . ' days got no text, ' . ($requests === 1 || count($outcomes) === 1 ? '' : 'most often ')
            . 'because ' . $common->reason() . '.';
        if ($common === ProviderRequestOutcome::NotFound && $unscanned !== '') {
            $text .= ' The first scan of ' . $unscanned . ' has not finished, and Tabularr knows a file only after the scan has read it, so the scan has to finish first.';
        }

        return $text;
    }

    /**
     * The caller whose requests a line speaks of: the ID the server gave, from the address of the
     * connection it asked from, or from any address when it asked from no connection's address.
     *
     * @param array{machine: string, name: string, asked: int, former: int, connection?: string} $server
     */
    private static function callerOf(array $server): string
    {
        return ProviderRequestLog::caller($server['connection'] ?? '', $server['machine']);
    }

    /** @param array{machine: string, name: string, asked: int, former: int, connection?: string} $server */
    private static function name(array $server, ?Connection $connection): string
    {
        if ($connection === null) {
            return $server['name'] === '' ? 'A Plex server' : 'Plex on ' . $server['name'];
        }

        return self::connectionName($connection);
    }

    /** A connected server as Last Asked and Recent Requests name it, such as "Plex on Attic". */
    public static function connectionName(Connection $connection): string
    {
        $label = ConnectionTypeCatalog::label($connection->type);
        $name = ConnectionTypeCatalog::displayName($connection->name, $connection->type);

        return strcasecmp($name, $label) === 0 ? $label : $label . ' on ' . $name;
    }
}
