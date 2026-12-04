<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Net\IpRange;

/**
 * The addresses a preview may still reach while {@see \App\Core\Process\ProcessSwitch::OutboundRequests}
 * is off.
 *
 * Each entry is an address literal and a port, as `127.0.0.1:8372`, separated by commas. A
 * name never matches, so where a name resolves cannot widen the list. An unset or malformed
 * variable allows nothing.
 */
final class StandInServices
{
    public const string ENV_VAR = 'APP_STAND_IN_SERVICES';

    private function __construct() {}

    public static function allowsUrl(string $url): bool
    {
        $port = parse_url($url, PHP_URL_PORT);

        return is_int($port) && self::allows((string) (parse_url($url, PHP_URL_HOST) ?? ''), $port);
    }

    public static function allows(string $address, int $port): bool
    {
        $address = IpRange::normalize($address);
        if ($address === null) {
            return false;
        }
        foreach (explode(',', (string) getenv(self::ENV_VAR)) as $entry) {
            $colon = strrpos($entry, ':');
            if ($colon !== false
                && IpRange::normalize(trim(substr($entry, 0, $colon))) === $address
                && trim(substr($entry, $colon + 1)) === (string) $port) {
                return true;
            }
        }

        return false;
    }
}
