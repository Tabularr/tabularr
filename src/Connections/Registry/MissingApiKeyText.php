<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;

/**
 * Words for the enabled connections that hold no API key, such as
 * `the connection "Sonarr" has no API key`.
 *
 * A run, a schedule, or a task with no usable connection says this instead of "no connection is
 * enabled" when an enabled one only lacks its key.
 */
final class MissingApiKeyText
{
    /**
     * The clause that names every connection, or an empty string for none.
     *
     * @param list<Connection> $keyless
     */
    public static function clause(array $keyless): string
    {
        return $keyless === []
            ? ''
            : self::subject($keyless) . (count($keyless) === 1 ? ' has no API key' : ' have no API key');
    }

    /**
     * The connections by name, as in `the connections "Sonarr" and "Sonarr 4K"`.
     *
     * @param non-empty-list<Connection> $connections
     */
    public static function subject(array $connections): string
    {
        $names = array_map(
            static fn(Connection $connection): string => '"' . ($connection->name !== '' ? $connection->name : $connection->id) . '"',
            $connections,
        );

        return CountFormatter::noun(count($names), 'the connection ', 'the connections ') . ListWords::joined($names);
    }
}
