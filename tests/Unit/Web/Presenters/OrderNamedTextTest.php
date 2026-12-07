<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\OrderNamedText;
use PHPUnit\Framework\TestCase;

/**
 * A sentence that names episode orders keeps each name apart, escapes every part once, and reads
 * as plain words where markup cannot show.
 */
final class OrderNamedTextTest extends TestCase
{
    public function testEachNameIsItsOwnElementAndEveryPartIsEscaped(): void
    {
        $text = OrderNamedText::of('Plex does not offer ', OrderNamedText::name('TMDB <Absolute> & Aired'), ' for "this" series.');

        self::assertSame('Plex does not offer <span class="order-name">TMDB &lt;Absolute&gt; &amp; Aired</span> for &quot;this&quot; series.', $text->namedHtml());
        self::assertSame('Plex does not offer TMDB <Absolute> & Aired for "this" series.', (string) $text);
    }

    public function testNamesAreListedAsWordsAreAndSentencesJoinWithASpace(): void
    {
        self::assertSame('<span class="order-name">A</span>', OrderNamedText::names(['A'])->namedHtml());
        self::assertSame('<span class="order-name">A</span> and <span class="order-name">B</span>', OrderNamedText::names(['A', 'B'])->namedHtml());
        self::assertSame('A, B, and C', (string) OrderNamedText::names(['A', 'B', 'C']));
        self::assertSame('One. Two.', (string) OrderNamedText::joined('One.', '', OrderNamedText::of('Two.')));
    }
}
