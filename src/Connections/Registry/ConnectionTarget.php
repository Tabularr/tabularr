<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Loading\ConfigNormalizer;
use App\Core\Utils\Cast;

/**
 * The service address a set of connection fields points at, as one comparable string.
 *
 * A key is released only to the address it belongs to, so a stored key and a key a sign-in
 * granted are both compared through this. It reads a stored connection and a posted form with
 * the same code, so `ssl` arrives as a real boolean from one and as "1" or "on" from the other.
 *
 * A type with a fixed base URL, such as TMDB or TheTVDB, stores no address of its own, so its
 * target is that URL when the fields name the type. Two such types would otherwise share the
 * target of an empty address, and one's key would be released to the other's service.
 */
final class ConnectionTarget
{
    /** @param array<string, mixed> $fields */
    public static function of(array $fields): string
    {
        $fixedBaseUrl = ConnectionTypes::find(strtolower(trim(Cast::toString($fields['type'] ?? ''))))?->fixedBaseUrl;
        if ($fixedBaseUrl !== null) {
            return $fixedBaseUrl;
        }

        return implode("\0", [
            strtolower(trim(Cast::toString($fields['address'] ?? ''))),
            (string) Cast::toInt($fields['port'] ?? 0),
            Cast::toBool($fields['ssl'] ?? null) ? '1' : '0',
            ConfigNormalizer::normalizeBaseUrlPath(Cast::toString($fields['base_url'] ?? '')),
        ]);
    }
}
