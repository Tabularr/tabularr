<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Utils\NameMark;
use App\Tasks\Staging\WaitWhenUnsureSentence;
use PHPUnit\Framework\TestCase;

final class WaitWhenUnsureSentenceTest extends TestCase
{
    public function testTheTaskMonitorsSentenceNamesTheSettingTheReasonAndWhatWaits(): void
    {
        self::assertSame(
            NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the cut at 10:28 can be in a dark scene, so the parts wait in *Staged Files*.'),
            WaitWhenUnsureSentence::of('the cut at 10:28 can be in a dark scene', 'the parts wait'),
        );
    }

    public function testTheReasonAloneIsASentenceOfItsOwn(): void
    {
        self::assertSame(
            'The cut at 10:28 can be in a dark scene.',
            WaitWhenUnsureSentence::reasonOf(WaitWhenUnsureSentence::of('the cut at 10:28 can be in a dark scene', 'the parts wait')),
        );
    }

    /** A reason with ", so " of its own keeps it, because only what waits follows the last one. */
    public function testAReasonThatHoldsSoOfItsOwnKeepsIt(): void
    {
        $unsure = 'FFmpeg reported 2 errors while it decoded the file, so its measured loudness may be off';

        self::assertSame(
            'FFmpeg reported 2 errors while it decoded the file, so its measured loudness may be off.',
            WaitWhenUnsureSentence::reasonOf(WaitWhenUnsureSentence::of($unsure, 'the tagged file waits')),
        );
    }

    /** A reason of another kind, such as one a split gives whatever Finished Output says, is given as it is. */
    public function testAnotherReasonIsGivenAsItIs(): void
    {
        $other = 'The subtitle a.sub has no cue times, so it goes to the trash whole and no part gets it.';

        self::assertSame($other, WaitWhenUnsureSentence::reasonOf($other));
        self::assertSame('', WaitWhenUnsureSentence::reasonOf(''));
    }

    /** The first letter becomes a capital, also where it is not plain ASCII. */
    public function testTheFirstLetterIsMadeACapital(): void
    {
        self::assertSame('Ünder the cover, 2 × 3, it is small.', WaitWhenUnsureSentence::reasonOf(WaitWhenUnsureSentence::of('ünder the cover, 2 × 3, it is small', 'the file waits')));
    }
}
