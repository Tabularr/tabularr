<?php

declare(strict_types=1);

namespace App\MediaManager\ReleaseLocks;

/**
 * Matches one term of a release profile as Sonarr and Radarr do: a term that holds `/pattern/`,
 * with the letters after it as its switches, is a pattern, and every other term is text a release
 * name contains, whatever its letter case. Both apps read a term the same way in every version
 * since Sonarr 3 and Radarr 3.
 */
final class ReleaseProfileTerm
{
    /** The delimiter a pattern is run with, a control character no term holds. */
    private const string DELIMITER = "\x01";

    public static function matches(string $term, string $releaseName): bool
    {
        if (preg_match('~/(?<pattern>.*)/(?<switches>[a-z]*)~', $term, $parts) !== 1) {
            return $term !== '' && str_contains(mb_strtolower($releaseName), mb_strtolower($term));
        }
        if (preg_match('/[^imnsx]/', $parts['switches']) === 1 || str_contains($parts['pattern'], self::DELIMITER)) {
            return false;
        }

        // A person can have written a pattern PHP does not read, which matches nothing here.
        return @preg_match(self::DELIMITER . $parts['pattern'] . self::DELIMITER . $parts['switches'] . 'u', $releaseName) === 1;
    }
}
