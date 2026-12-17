<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Joining;

use App\MediaProcessing\Joining\JoinedChapters;
use App\MediaProcessing\Joining\JoinedParts;
use PHPUnit\Framework\TestCase;

/**
 * A join that Trim at the Joins cut stretches out of plays only the stretches it kept, one after
 * another, so a time of the parts joined whole moves back by every stretch cut out before it, and
 * a time in a stretch cut out lands where the next stretch kept starts.
 */
final class JoinedPartsTest extends TestCase
{
    public function testATimeMovesBackByEveryStretchCutOutBeforeIt(): void
    {
        $joined = (new JoinedParts('/tmp/a.mkv', [0.0, 600.0, 1200.0], 1800.0, []))->trimmedTo('/tmp/b.mkv', [[0.0, 590.0], [610.0, 1190.0], [1210.0, 1800.0]], 1760.0);

        self::assertSame(1760.0, $joined->outputSeconds());
        self::assertSame(100.0, $joined->outputTime(100.0));
        self::assertSame(590.0, $joined->outputTime(600.0), 'a time in a stretch cut out lands where the next stretch starts');
        self::assertSame(600.0, $joined->outputTime(620.0));
        self::assertSame(1170.0, $joined->outputTime(1200.0));
        self::assertSame(1760.0, $joined->outputTime(1800.0));
    }

    public function testAJoinThatCutNothingKeepsItsTimes(): void
    {
        $joined = new JoinedParts('/tmp/a.mkv', [0.0, 600.0], 1200.0, []);

        self::assertSame(1200.0, $joined->outputSeconds());
        self::assertSame(600.0, $joined->outputTime(600.0));
    }

    /** The chapters of a trimmed join move with the stretches, nested ones and their ends too. */
    public function testTheChaptersMoveWithTheStretches(): void
    {
        $joined = (new JoinedParts('/tmp/a.mkv', [0.0, 600.0], 1200.0, []))->trimmedTo('/tmp/b.mkv', [[0.0, 590.0], [610.0, 1200.0]], 1180.0);
        $xml = '<Chapters><EditionEntry><ChapterAtom><ChapterTimeStart>00:00:00.000000000</ChapterTimeStart></ChapterAtom>'
            . '<ChapterAtom><ChapterTimeStart>00:10:00.000000000</ChapterTimeStart><ChapterTimeEnd>00:15:00.000000000</ChapterTimeEnd></ChapterAtom></EditionEntry></Chapters>';

        self::assertSame(
            '<Chapters><EditionEntry><ChapterAtom><ChapterTimeStart>00:00:00.000000000</ChapterTimeStart></ChapterAtom>'
            . '<ChapterAtom><ChapterTimeStart>00:09:50.000000000</ChapterTimeStart><ChapterTimeEnd>00:14:40.000000000</ChapterTimeEnd></ChapterAtom></EditionEntry></Chapters>',
            JoinedChapters::moved($xml, $joined->outputTime(...)),
        );
    }
}
