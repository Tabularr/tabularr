<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Utils\NameMark;
use App\Core\Utils\ListWords;

/**
 * The warning a person reads on the Events page when Tabularr keeps a connection turned off
 * rather than use it, which {@see ConnectionRepository} answers with each connection's name
 * before and the name Settings lists it by.
 */
final class KeptConnections
{
    /**
     * The warning for connections an import turned off because their connection ID now names
     * another service, or an empty string when there are none.
     *
     * @param list<array{from: string, as: string}> $kept
     */
    public static function turnedOff(array $kept): string
    {
        if ($kept === []) {
            return '';
        }
        $one = count($kept) === 1;

        return sprintf(
            NameMark::fromStars('Tabularr turned off %s, because %s now %s, and kept %s with %s data%s. Turn %s on or delete %s in *Settings*, on the *Connections* page.'),
            ListWords::joined(array_column($kept, 'from')),
            $one ? 'its connection ID' : 'their connection IDs',
            $one ? 'names another service' : 'name other services',
            $one ? 'it' : 'them',
            $one ? 'its' : 'their',
            self::renamed($kept),
            $one ? 'it' : 'them',
            $one ? 'it' : 'them',
        );
    }

    /**
     * The warning for connections an earlier version stopped using without showing them, which a
     * start brought back, or an empty string when there are none.
     *
     * @param list<array{from: string, as: string}> $kept
     */
    public static function broughtBack(array $kept): string
    {
        if ($kept === []) {
            return '';
        }
        $one = count($kept) === 1;

        return sprintf(
            NameMark::fromStars('An earlier version of Tabularr stopped using %s without showing %s, so Tabularr brought %s back, turned off and with %s data%s. Turn %s on or delete %s in *Settings*, on the *Connections* page.'),
            ListWords::joined(array_column($kept, 'from')),
            $one ? 'it' : 'them',
            $one ? 'it' : 'them',
            $one ? 'its' : 'their',
            self::renamed($kept),
            $one ? 'it' : 'them',
            $one ? 'it' : 'them',
        );
    }

    /**
     * The names Settings lists the connections by where they differ from the names they had, as
     * ", as Plex A (Plex)", or an empty string when every connection kept its name.
     *
     * @param list<array{from: string, as: string}> $kept
     */
    private static function renamed(array $kept): string
    {
        $renamed = array_values(array_filter($kept, static fn(array $one): bool => $one['as'] !== $one['from']));
        if ($renamed === []) {
            return '';
        }
        if (count($kept) === 1) {
            return ', as ' . $renamed[0]['as'];
        }

        return NameMark::fromStars(', and *Settings* lists ') . ListWords::joined(array_map(static fn(array $one): string => $one['from'] . ' as ' . $one['as'], $renamed));
    }
}
