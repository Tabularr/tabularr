<?php

declare(strict_types=1);

namespace App\Core\Net;

/**
 * Reads the address a Plex `plex.direct` host name embeds.
 *
 * A name such as `192-168-1-30.<server id>.plex.direct` spells an IPv4 address with dashes in
 * its first label, and Plex's DNS answers it with that address. The address is read from the
 * name alone, so no lookup on this computer or anywhere else decides it.
 */
final class PlexDirectName
{
    /**
     * The whole name, with at most the one trailing dot of a fully qualified name. `D` keeps `$`
     * from matching before a final newline.
     */
    private const string NAME = '/^(\d{1,3}(?:-\d{1,3}){3})\.[0-9a-f]+\.plex\.direct\.?$/iD';

    /** The address `$host` embeds, or null when it is not a `plex.direct` name. */
    public static function addressOf(string $host): ?string
    {
        if (preg_match(self::NAME, $host, $match) !== 1) {
            return null;
        }
        $address = str_replace('-', '.', $match[1]);

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false ? null : $address;
    }

    /**
     * The address a host names without a lookup: an address literal, or the address a
     * `plex.direct` name embeds. Null for any other name.
     */
    public static function addressNamedBy(string $host): ?string
    {
        return IpRange::normalize($host) ?? self::addressOf($host);
    }
}
