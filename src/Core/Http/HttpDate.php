<?php

declare(strict_types=1);

namespace App\Core\Http;

/** Reads a `Date` header, which RFC 9110 defines as always UTC, so it is the sender's own clock. */
final class HttpDate
{
    /** The header as a Unix time, or null when it is absent or does not read. */
    public static function toUnixTime(?string $header): ?int
    {
        $time = $header === null || trim($header) === '' ? false : strtotime(trim($header));

        return $time === false ? null : $time;
    }
}
