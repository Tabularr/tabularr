<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\RunSentence;
use PHPUnit\Framework\TestCase;

/** A run's sentence shows whole up to its bound, and is cut at a word with an ellipsis past it. */
final class RunSentenceTest extends TestCase
{
    public function testASentenceWithinTheBoundIsWhole(): void
    {
        $sentence = str_repeat('a', RunSentence::SHOWN);

        self::assertSame($sentence, RunSentence::shown($sentence));
    }

    public function testALongerSentenceIsCutAtAWord(): void
    {
        $shown = RunSentence::shown(trim(str_repeat('word, ', 200)));

        self::assertStringEndsWith('word…', $shown);
        self::assertLessThanOrEqual(RunSentence::SHOWN + 1, mb_strlen($shown));
    }

    public function testASentenceWithoutSpacesIsCutAtTheBound(): void
    {
        self::assertSame(str_repeat('x', RunSentence::SHOWN) . '…', RunSentence::shown(str_repeat('x', 2000)));
    }

    /**
     * A sentence stored before direction marks were escaped shows them as their escapes, so a
     * folder name with a right-to-left override does not turn the words after it backwards.
     */
    public function testADirectionOverrideInANameIsShownAsItsEscape(): void
    {
        self::assertSame(
            'A shorter name for the folder "\u{202e}RTL (2022)" does not make enough room.',
            RunSentence::shown("A shorter name for the folder \"\u{202e}RTL (2022)\" does not make enough room."),
        );
    }
}
