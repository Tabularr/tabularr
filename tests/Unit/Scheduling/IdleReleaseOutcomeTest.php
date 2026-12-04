<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Scheduling\IdleReleaseOutcome;
use PHPUnit\Framework\TestCase;

/** Verifies empty idle-release counters and the release predicate. */
final class IdleReleaseOutcomeTest extends TestCase
{
    /** Verifies empty idle-release counters and positive release detection. */
    public function testAnEmptyOutcomeReportsNoWorkOrErrors(): void
    {
        $outcome = new IdleReleaseOutcome(IdleReleaseOutcome::REASON_DISABLED);
        self::assertSame([0, 0, 0, 0, 0], [$outcome->workersAsked, $outcome->workersReleased, $outcome->freedBytes, $outcome->errors, $outcome->probes]);
        self::assertFalse($outcome->didRelease());
        self::assertTrue((new IdleReleaseOutcome(IdleReleaseOutcome::REASON_FANNED_OUT, workersReleased: 1))->didRelease());
    }
}
