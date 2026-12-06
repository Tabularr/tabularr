<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\FileNameText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileNameTextTest extends TestCase
{
    #[DataProvider('names')]
    public function testANameBreaksAtItsMarksAndKeepsItsExtensionWhole(string $name, string $html): void
    {
        self::assertSame($html, FileNameText::html($name));
        self::assertSame($name, html_entity_decode(strip_tags(str_replace('<wbr>', '', $html))), 'Nothing is added to the text.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        $ext = static fn(string $extension): string => '<span class="text-nowrap">' . $extension . '</span>';
        yield 'words' => ['Night Ferry - S01E01 - The Last Crossing.en.srt', 'Night Ferry - S01E01 - The Last Crossing<wbr>.en<wbr>' . $ext('.srt')];
        yield 'marks' => ['a_b-c.d.mkv', 'a_<wbr>b-<wbr>c<wbr>.d<wbr>' . $ext('.mkv')];
        yield 'a suffix alone' => ['.it.srt', '.it<wbr>' . $ext('.srt')];
        yield 'an extension alone' => ['.srt', $ext('.srt')];
        yield 'a part with no extension' => ['Paper Harbor', 'Paper Harbor'];
        yield 'a dot before a space' => ['Vol. 2', 'Vol. 2'];
        yield 'a cut name' => ['…S01E02 - Low Water', '…S01E02 - Low Water'];
        yield 'markup' => ['<b>&-x.srt', '&lt;b&gt;&amp;-<wbr>x<wbr>' . $ext('.srt')];
    }

    /**
     * A right-to-left name keeps its own direction inside its isolate, so the number at the end of
     * "סרטים בעברית 4K" stays with the name, and an isolate opened in it is closed by the element.
     */
    public function testANameIsIsolatedAndAnIsolateOpenedInItIsClosed(): void
    {
        self::assertSame('<bdi>סרטים בעברית 4K<wbr><span class="text-nowrap">.srt</span></bdi>', FileNameText::name('סרטים בעברית 4K.srt'));
        self::assertSame("<bdi data-bidi-close=\"\u{2069}\">\u{2067}a<wbr><span class=\"text-nowrap\">.srt</span></bdi>", FileNameText::name("\u{2067}a.srt"));
    }
}
