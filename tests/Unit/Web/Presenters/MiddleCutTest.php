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
}
