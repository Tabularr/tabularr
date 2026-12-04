<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\PathAnswer;
use App\Core\Files\PathSilences;
use PHPUnit\Framework\TestCase;

/** A poller pass says of each path whether it answered, was silent or was not checked. */
final class PathSilencesTest extends TestCase
{
    public function testEachPathReadsAsWhatThePassHeard(): void
    {
        $silences = new PathSilences(['/srv/held' => 4.0], ['/srv/slow-start' => true]);

        self::assertSame(PathAnswer::Silent, $silences->answerOf('/srv/held'));
        self::assertSame(PathAnswer::Unchecked, $silences->answerOf('/srv/slow-start'));
        self::assertSame(PathAnswer::Answered, $silences->answerOf('/srv/other'));
        self::assertFalse($silences->allAnswered());
    }

    public function testAPassWithNoSilenceAndNothingUncheckedAnsweredEverything(): void
    {
        self::assertTrue((new PathSilences())->allAnswered());
        self::assertFalse((new PathSilences([], ['/srv/slow-start' => true]))->allAnswered());
    }

    /** A late answer is still an answer, which the caller can tell from one that came in time. */
    public function testAPathThatAnsweredLateIsAnsweredAndSaysSo(): void
    {
        $silences = new PathSilences([], [], ['/srv/late' => true]);

        self::assertSame(PathAnswer::Answered, $silences->answerOf('/srv/late'));
        self::assertTrue($silences->answeredLate('/srv/late'));
        self::assertFalse($silences->answeredLate('/srv/other'));
        self::assertTrue($silences->allAnswered());
    }
}
