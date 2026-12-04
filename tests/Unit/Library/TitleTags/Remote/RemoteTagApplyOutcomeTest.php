<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Library\TitleTags\Remote\RemoteTagApplyOutcome;
use PHPUnit\Framework\TestCase;

/** Pins which accepted titles count as kept. */
final class RemoteTagApplyOutcomeTest extends TestCase
{
    /** A reverted title leaves every one of its satellite rows out, and the others keep their repeats. */
    public function testKeptTitlesLeaveTheRevertedOnesOut(): void
    {
        $outcome = new RemoteTagApplyOutcome([10, 11, 10, 12, 11], null, [], [10]);

        self::assertSame([11, 12, 11], $outcome->keptTitleIds());
    }

    public function testAllAcceptedReportsNothingReverted(): void
    {
        $outcome = RemoteTagApplyOutcome::allAccepted([10, 11]);

        self::assertSame([[10, 11], null, [], [], [10, 11]], [
            $outcome->acceptedTitleIds,
            $outcome->error,
            $outcome->reported,
            $outcome->revertedTitleIds,
            $outcome->keptTitleIds(),
        ]);
    }
}
