<?php

declare(strict_types=1);

namespace Tests\Support\Scanner;

use App\Library\Scanner\Parallel\EnrichmentLane;
use App\Library\ValueObjects\ScanPhase;

/**
 * The connection phases and lanes of the real catalog, by type, for tests that name one.
 * Production code reaches them through the catalog and never names a type.
 */
final class ScanPhases
{
    public static function of(string $type): ScanPhase
    {
        $phase = ScanPhase::forType($type);
        \assert($phase !== null, 'No scan phase for the type "' . $type . '".');

        return $phase;
    }

    public static function lane(string $type): EnrichmentLane
    {
        $lane = EnrichmentLane::forPhase(self::of($type));
        \assert($lane !== null, 'No lane for the type "' . $type . '".');

        return $lane;
    }
}
