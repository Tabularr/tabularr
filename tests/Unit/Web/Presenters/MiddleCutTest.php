<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\MiddleCut;
use PHPUnit\Framework\TestCase;

/** A name cut in the middle keeps its end whole and loses no character. */
final class MiddleCutTest extends TestCase
{
    public function testTheEndOfALongNameIsItsOwnPart(): void
    {
        $html = MiddleCut::html('Aster Station - S01E05 - The Long Way Round.en.sdh.backup.srt');

        self::assertMatchesRegularExpression('~<span class="data-table__cut-tail">[^<]*\.en\.sdh\.backup\.srt</span>~', $html);
        self::assertSame('Aster Station - S01E05 - The Long Way Round.en.sdh.backup.srt', strip_tags($html));
    }

    public function testAShortNameIsOnePart(): void
    {
        self::assertStringNotContainsString('data-table__cut-head', MiddleCut::html('Ashes.mkv'));
        self::assertSame('Ashes.mkv', strip_tags(MiddleCut::html('Ashes.mkv')));
    }

    /** A letter of several code points is never split between the parts, and a name that is not UTF-8 stays whole. */
    public function testNamesAreCutBetweenLettersAndEscaped(): void
    {
        $html = MiddleCut::html(str_repeat('é', 60) . ' <b>');

        self::assertStringContainsString('&lt;b&gt;', $html);
        self::assertDoesNotMatchRegularExpression('~<span class="data-table__cut-tail">\x{0301}~u', $html);
        self::assertStringContainsString('data-table__cut-tail', MiddleCut::html("Stra\xDFe " . str_repeat('x', 40)));
    }

    /**
     * A right-to-left name cut in two would show its two parts in the wrong order, so it stays
     * whole and isolated in the part that shortens, and a number after its letters stays on
     * their side, as in "סדרות 4K".
     */
    public function testARightToLeftNameStaysWholeAndIsolated(): void
    {
        $name = 'סדרות 4K - פרק ראשון של העונה הראשונה.mkv';

        self::assertSame(
            '<span class="data-table__cut"><span class="data-table__cut-head"><bdi>' . $name . '</bdi></span></span>',
            MiddleCut::html($name),
        );
    }

    /** Words before the name, such as "Copy of", stand outside its isolate, and a left-to-right name is cut with them. */
    public function testWordsBeforeTheNameStandOutsideItsIsolate(): void
    {
        self::assertSame(
            '<span class="data-table__cut"><span class="data-table__cut-head">Copy of <bdi>סדרות 4K.mkv</bdi></span></span>',
            MiddleCut::html('סדרות 4K.mkv', 'Copy of '),
        );
        self::assertSame('Copy of Aster Station - S01E05 - The Long Way Round.mkv', strip_tags(MiddleCut::html('Aster Station - S01E05 - The Long Way Round.mkv', 'Copy of ')));
        self::assertStringContainsString('data-table__cut-tail">', MiddleCut::html('Aster Station - S01E05 - The Long Way Round.mkv', 'Copy of '));
    }
}
