<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Models;

use App\MediaProcessing\Pipeline\Models\HardwareDecoding;
use App\MediaProcessing\Pipeline\Models\IntegrityCheckOptions;
use App\MediaProcessing\Pipeline\Models\IntegrityTrackScope;
use PHPUnit\Framework\TestCase;

/** Defaults of a bare options object and when the check needs the timeline. */
final class IntegrityCheckOptionsTest extends TestCase
{
    public function testABareObjectDecodesEverythingInSoftwareWithBothComparisonsOff(): void
    {
        $options = new IntegrityCheckOptions();

        self::assertSame([], $options->ignoredErrorPatterns);
        self::assertSame(HardwareDecoding::Software, $options->hardwareDecoding);
        self::assertSame(IntegrityTrackScope::All, $options->trackScope);
        self::assertTrue($options->checkAudioChecksums);
        self::assertFalse($options->needsTimeline());
    }

    public function testEitherComparisonNeedsTheTimeline(): void
    {
        self::assertTrue((new IntegrityCheckOptions(durationToleranceSeconds: 0.1))->needsTimeline());
        self::assertTrue((new IntegrityCheckOptions(timestampGapSeconds: 0.1))->needsTimeline());
    }
}
