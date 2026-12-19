<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\NameMark;
use PHPUnit\Framework\TestCase;

/**
 * A text that is stored or passed as plain text carries each name of a control, an option, a
 * page, or a task in a mark the page draws in semibold, and a reader of plain text reads the
 * words alone.
 */
final class NameMarkTest extends TestCase
{
    public function testANameWrittenBetweenAsterisksIsMarkedAndItsWordsStayPlainForAPlainReader(): void
    {
        $text = NameMark::fromStars('Press *Install* beside *Tesseract* on *Settings → Media Tools*.');

        self::assertSame('Press ' . NameMark::of('Install') . ' beside ' . NameMark::of('Tesseract') . ' on ' . NameMark::of('Settings → Media Tools') . '.', $text);
        self::assertSame('Press Install beside Tesseract on Settings → Media Tools.', NameMark::plain($text));
        self::assertSame([['Press ', false], ['Install', true], [' beside ', false], ['Tesseract', true], [' on ', false], ['Settings → Media Tools', true], ['.', false]], NameMark::parts($text));
    }

    /**
     * Only a name a sentence writes between asterisks is marked: an asterisk inside a word, one a
     * value brings, such as a file name filled in later, or a lone one stays as it is.
     */
    public function testAnAsteriskThatEnclosesNoNameStaysAsItIs(): void
    {
        foreach (['2*3*4 is 24.', 'A * B', 'the file my*file*.mkv', '*lowercase words* stay', '** stays', '*Name *'] as $text) {
            self::assertSame($text, NameMark::fromStars($text));
        }
        self::assertSame('Set ' . NameMark::of('Track Languages to Convert') . ', then run it.', NameMark::fromStars('Set *Track Languages to Convert*, then run it.'));
        self::assertSame('(' . NameMark::of('Auto') . ')', NameMark::fromStars('(*Auto*)'));
    }

    public function testAMarkedTextReadsBackAsTheStarsItWasWrittenWith(): void
    {
        $written = 'Press *Install* beside *Tesseract*.';

        self::assertSame($written, NameMark::stars(NameMark::fromStars($written)));
        self::assertSame('Tesseract', NameMark::plain(NameMark::of('Tesseract')));
        self::assertSame([['Plain text.', false]], NameMark::parts('Plain text.'));
        self::assertSame([], NameMark::parts(''));
    }
}
