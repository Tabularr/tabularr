<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\GridCellText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A grid cell read as text. `MediaGridSelectionTextContractTest` and `copy-rows.test.js` hold
 * it to the browser's reading; these cases say what each rule does.
 */
final class GridCellTextTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function cells(): iterable
    {
        yield 'plain text keeps its words' => ['WEBDL-1080p', 'WEBDL-1080p'];
        yield 'white space of every kind is one space' => ["\t A \u{A0}\u{2003} B\n\u{3000}", 'A B'];
        yield 'markup is read as its text' => ['<span class="pill">AAC</span> | <b>DTS</b>', 'AAC | DTS'];
        yield 'references are read as characters' => ['Tom &amp; Jerry &lt;Uncut&gt; &quot;Pilot&quot;', 'Tom & Jerry <Uncut> "Pilot"'];
        yield 'a decoded tag is text, not markup' => ['&lt;b&gt;bold&lt;/b&gt;', '<b>bold</b>'];
        yield 'an icon beside text adds nothing' => ['<i class="fa-solid fa-star" aria-hidden="true"></i> HEVC', 'HEVC'];
        yield 'an icon alone reads as its label' => ['<span aria-label="HEVC" title="Codec" role="img"><i></i></span>', 'HEVC'];
        yield 'an empty label gives way to the title' => ['<span aria-label="" title="Codec"></span>', 'Codec'];
        yield 'an image alone reads as its alternative text' => ['<img src="/flags/cn.svg" alt="🇨🇳">', '🇨🇳'];
        yield 'alternative text counts on an image only' => ['<span alt="no"></span>', ''];
        yield 'the first named element wins' => ['<i title="First"></i><i aria-label="Second"></i>', 'First'];
        yield 'a label is decoded and spaced like text' => ['<i title=" Tom &amp;  Jerry "></i>', 'Tom & Jerry'];
        yield 'an empty cell is empty' => ['', ''];
        yield 'a Unicode icon beside text adds nothing' => ['<span class="style-deco"><span class="utf-icon">★</span><span>HEVC</span></span>', 'HEVC'];
        yield 'a Unicode icon alone reads as its label' => ['<span title="H264" aria-label="H264" role="img"><span class="utf-icon">★</span></span>', 'H264'];
        yield 'a Unicode icon with no name reads as its glyph' => ['<span><span class="utf-icon">&#9733;</span></span>', '★'];
        yield 'title tag chips read as a list' => [
            '<span class="title-tag-column-chips"><a class="title-tag-chip" href="/x"><span class="title-tag-chip-dot" aria-hidden="true"></span>'
            . '<span class="title-tag-chip-label">Anime</span></a><a class="title-tag-chip" href="/y"><span class="title-tag-chip-label">Kids</span></a>'
            . '<span class="title-tag-chip title-tag-overflow"><span class="title-tag-chip-label">+1</span></span></span>',
            'Anime, Kids, +1',
        ];
        yield 'one title tag chip has no separator' => ['<a class="title-tag-chip" href="/x"><span class="title-tag-chip-label">4K</span></a>', '4K'];
    }

    #[DataProvider('cells')]
    public function testACellReadsAsItsTextOnScreen(string $html, string $text): void
    {
        self::assertSame($text, GridCellText::fromHtml($html));
    }

    public function testTextThatIsNotUtf8ReadsAsEmpty(): void
    {
        self::assertSame('', GridCellText::fromHtml("Caf\xE9"));
        self::assertSame('', GridCellText::fromHtml("<b>Caf\xE9</b>"));
    }

    public function testCleanTrimsAndJoinsWhiteSpace(): void
    {
        self::assertSame('a b c', GridCellText::clean("\u{FEFF} a\r\n\x0Bb\fc \u{205F}"));
    }
}
