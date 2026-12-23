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

    /**
     * mkvmerge starts a stretch where the sound of the one before it ends, a few hundredths of a second after
     * its last picture, so a stretch the trim found in the file counts from its first picture there, and
     * what the marks add does not add up over them.
     */
    public function testATimeCountsFromTheFirstPictureOfItsStretchWhereTheTrimFoundIt(): void
    {
        $joined = (new JoinedParts('/tmp/a.mkv', [0.0, 600.0, 1200.0], 1800.0, []))->trimmedTo('/tmp/b.mkv', [[0.0, 590.0], [610.0, 1190.0], [1210.0, 1800.0]], 1760.0, placed: [0.0, 590.03, 1170.07]);

        self::assertSame(100.0, $joined->outputTime(100.0));
        self::assertSame(590.03, $joined->outputTime(600.0), 'a time in a stretch cut out lands on the first picture of the next');
        self::assertSame(600.03, $joined->outputTime(620.0));
        self::assertSame(1170.07, $joined->outputTime(1200.0));
        self::assertSame(1760.07, $joined->outputTime(1800.0));
    }

    /** A part's subtitles and chapters count from where its own file starts, and a trim keeps where that is. */
    public function testThePartsOwnTimesCountFromTheirFiles(): void
    {
        $joined = new JoinedParts('/tmp/a.mkv', [0.0, 131.021], 261.0, [], zeros: [0.0, 130.5]);

        self::assertSame([0.0, 130.5], $joined->ownStarts());
        self::assertSame([0.0, 130.5], $joined->trimmedTo('/tmp/b.mkv', [[0.0, 70.0]], 70.0)->ownStarts());
        self::assertSame([0.0, 131.021], (new JoinedParts('/tmp/a.mkv', [0.0, 131.021], 261.0, []))->ownStarts());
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

    /**
     * The stretches kept count from the start of the video, as the marks do, and a chapter, a subtitle,
     * and a part's start count from the start of the file, half a second earlier here. A stretch from the
     * first picture on keeps the half second of sound before it, and one that ends with the file ends there.
     */
    public function testATimeOfTheFileIsHalfASecondAfterOneOfAVideoThatStartsAfterItsSound(): void
    {
        $whole = new JoinedParts('/tmp/a.mkv', [0.0, 600.5], 1200.0, []);
        $fromTheStart = $whole->trimmedTo('/tmp/b.mkv', [[0.0, 590.0], [610.0, 1200.0]], 1180.0, videoStart: 0.5);
        self::assertSame([[0.0, 590.5], [610.5, 1200.0]], $fromTheStart->keptInFile());
        self::assertSame([[0.0, 590.0], [610.0, 1200.0]], $fromTheStart->kept);
        self::assertSame(590.5, $fromTheStart->outputTime(600.5));

        $later = $whole->trimmedTo('/tmp/b.mkv', [[20.0, 1200.0]], 1180.0, videoStart: 0.5);
        self::assertSame(79.5, $later->outputTime(100.0));
        self::assertSame(0.0, $later->outputTime(20.5));
    }
}
