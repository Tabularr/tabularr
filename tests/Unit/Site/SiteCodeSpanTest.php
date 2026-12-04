<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Web\Presenters\HelpPageMarkup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Site\Markdown\CodeSpan;
use Site\View\SiteBlocks;

/**
 * A code span keeps a short command or flag on one line, and a long path or address wraps.
 */
final class SiteCodeSpanTest extends TestCase
{
    private const string KEEP_OPEN = '<span class="code-keep">';

    public function testAShortCommandStaysWhole(): void
    {
        self::assertSame(
            '<code>' . self::KEEP_OPEN . 'hostname -I</span></code>',
            CodeSpan::spanHtml('hostname -I'),
        );
        self::assertSame('<code>' . self::KEEP_OPEN . 'dpkg -i</span></code>', CodeSpan::spanHtml('dpkg -i'));
    }

    public function testALongCommandBreaksOnlyAtItsSpaces(): void
    {
        self::assertSame(
            '<code>' . self::KEEP_OPEN . 'journalctl</span> ' . self::KEEP_OPEN . '-u</span> '
            . self::KEEP_OPEN . 'tabularr</span> ' . self::KEEP_OPEN . '--no-pager</span></code>',
            CodeSpan::spanHtml('journalctl -u tabularr --no-pager'),
        );
    }

    public function testALongPathOrAddressHasNoKeptPart(): void
    {
        $path = '/var/lib/tabularr/databases/tabularr.db';
        $url  = 'https://user:password@ntfy.example.com/tabularr';

        self::assertSame('<code>' . $path . '</code>', CodeSpan::spanHtml($path));
        self::assertSame('<code>' . $url . '</code>', CodeSpan::spanHtml($url));
    }

    public function testALongWordInALongSpanStaysFreeWhileTheShortWordsAreKept(): void
    {
        self::assertSame(
            '<code>' . self::KEEP_OPEN . 'ls</span> /var/lib/tabularr/databases/tabularr.db</code>',
            CodeSpan::spanHtml('ls /var/lib/tabularr/databases/tabularr.db'),
        );
    }

    public function testTheKeptLengthIsTwentyFourCharacters(): void
    {
        self::assertSame(
            '<code>' . self::KEEP_OPEN . str_repeat('a', 24) . '</span></code>',
            CodeSpan::spanHtml(str_repeat('a', 24)),
        );
        self::assertSame('<code>' . str_repeat('a', 25) . '</code>', CodeSpan::spanHtml(str_repeat('a', 25)));
        self::assertSame(
            '<code>' . self::KEEP_OPEN . str_repeat('é', 24) . '</span></code>',
            CodeSpan::spanHtml(str_repeat('é', 24)),
            'The length counts characters, not bytes.',
        );
    }

    /** @return array<string, array{string}> */
    public static function literals(): array
    {
        return [
            'short'         => ['hostname -I'],
            'markup'        => ['Sign-in locked for <address> & "more"'],
            'long command'  => ['journalctl -u tabularr -n 50 --no-pager'],
            'two spaces'    => ['one  two three four five six seven eight'],
            'long filename' => ['The Boys (2019) - S04E01 - Department of Dirty Tricks [AMZN WEBDL-1080p].mkv'],
            'empty'         => [''],
        ];
    }

    #[DataProvider('literals')]
    public function testCopyingASpanGivesExactlyWhatThePageWrote(string $literal): void
    {
        $html = CodeSpan::spanHtml($literal);

        self::assertSame($literal, html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        self::assertStringNotContainsString('<address>', $html, 'A code span escapes its text.');
    }

    public function testASpanTakesTheMarkupOfTheCopyThatDrawsIt(): void
    {
        $markup = new SiteBlocks();
        self::assertSame(
            '<code>' . self::KEEP_OPEN . 'hostname -I</span></code>',
            CodeSpan::spanHtml('hostname -I', $markup),
        );
        self::assertSame(
            '<code class="code-token code-token--wrap"><span class="code-token__keep">hostname -I</span></code>',
            HelpPageMarkup::inlineCode(HelpPageMarkup::inlineCodeKept('hostname -I')),
        );
    }

    /** The marks count only once a script finds the table too wide, so a table that fits keeps its code whole. */
    public function testCodeInATableMarksThePlacesBetweenItsWords(): void
    {
        $marked = static fn(string $literal): string => CodeSpan::spanHtml($literal, inTable: true);

        self::assertStringContainsString('video.<wbr>frame_<wbr>rate<', $marked('video.frame_rate'));
        self::assertStringContainsString('Video.<wbr>Display<wbr>Aspect<wbr>Ratio<', $marked('Video.DisplayAspectRatio'));
        self::assertStringNotContainsString('<wbr>', $marked('24.04'));
        self::assertStringNotContainsString('<wbr>', $marked('--dry-run'));
        self::assertStringNotContainsString('<wbr>', CodeSpan::spanHtml('video.frame_rate'));
    }

    public function testASiteTableScrollsInItsOwnBox(): void
    {
        self::assertSame(
            '<div class="table-scroll"><table><tbody></tbody></table></div>',
            (new SiteBlocks())->table('<tbody></tbody>'),
        );
    }

    public function testATableOfShortLabelsKeepsItsFirstColumnOnOneLine(): void
    {
        $label = str_repeat('a', 40);

        self::assertStringStartsWith(
            '<div class="table-scroll"><table>',
            (new SiteBlocks())->table("<tbody>\n<tr>\n<td><strong>" . $label . "</strong></td>\n<td>" . str_repeat('b', 200) . "</td>\n</tr>\n</tbody>"),
        );
    }

    public function testATableWhoseFirstColumnHoldsASentenceLetsItWrap(): void
    {
        $sentence = 'Subtitle tracks are removed from MKV, MP4, M4V and MOV files only';

        self::assertStringStartsWith(
            '<div class="table-scroll"><table class="wrap-first">',
            (new SiteBlocks())->table("<tbody>\n<tr>\n<td>Short</td>\n<td>x</td>\n</tr>\n<tr>\n<td align=\"left\">" . $sentence . "</td>\n<td>x</td>\n</tr>\n</tbody>"),
        );
        $site = (string) file_get_contents(__DIR__ . '/../../../site/public/assets/site.css');
        self::assertStringContainsString('.prose table.wrap-first td:first-child { white-space: normal; }', $site);
    }

    public function testBothStylesheetsKeepTheMarkedPartAndWrapTheRest(): void
    {
        $site = (string) file_get_contents(__DIR__ . '/../../../site/public/assets/site.css');
        self::assertStringContainsString('.code-keep { overflow-wrap: normal; white-space: nowrap; }', $site);
        self::assertStringContainsString('.code-keep wbr { display: none; }', $site, 'A browser breaks at a wbr inside nowrap.');
        self::assertStringContainsString(':not(pre) > code { white-space: normal; overflow-wrap: anywhere; }', $site);
        self::assertStringContainsString('.table-scroll { margin: var(--gap-box) 0; overflow-x: auto; }', $site);

        $app = (string) file_get_contents(__DIR__ . '/../../../web/assets/css/app/code-token.css');
        self::assertStringContainsString('display: var(--code-token-break, none);', $app);
        self::assertMatchesRegularExpression('/\.code-token__keep \{\s+overflow-wrap: normal;\s+white-space: var\(--code-token-keep, nowrap\);/', $app);
        self::assertMatchesRegularExpression('/\.code-token--wrap \{\s+overflow-wrap: anywhere;/', $app);
    }
}
