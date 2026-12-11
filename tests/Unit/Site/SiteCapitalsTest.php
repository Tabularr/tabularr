<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Site\Data\SiteData;
use Site\Http\Request;
use Site\SiteApp;
use Site\View\SiteBlocks;
use Site\View\SmallCaps;

/**
 * Holds the three websites to the rule for small headings in capitals: a heading that is a single
 * word, a number, or a name may show in capitals, and one that reads as a phrase or a sentence
 * shows as written, with the headings of one set decided together.
 */
final class SiteCapitalsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** @var list<string> */
    private const array STYLESHEETS = ['site/public/assets/site.css', 'presets/public/assets/presets.css', 'feedback/public/assets/feedback.css'];

    /** @var list<string> */
    private const array TEMPLATES = ['site/templates', 'presets/templates', 'feedback/templates'];

    /** Only the `caps` class draws capitals, so no stylesheet puts a phrase in capitals by its kind. */
    public function testOnlyTheCapsClassDrawsCapitals(): void
    {
        $found = [];
        foreach (self::STYLESHEETS as $file) {
            $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(self::ROOT . '/' . $file));
            preg_match_all('~([^{}]+)\{([^{}]*)\}~', $css, $rules, PREG_SET_ORDER);
            foreach ($rules as [, $selector, $body]) {
                if (str_contains($body, 'uppercase') && trim($selector) !== '.' . SmallCaps::CLASS_NAME) {
                    $found[] = $file . ': ' . trim($selector);
                }
            }
        }

        self::assertSame([], $found);
        self::assertMatchesRegularExpression('~\n\.caps \{ text-transform: uppercase;~', (string) file_get_contents(self::ROOT . '/site/public/assets/site.css'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function headings(): iterable
    {
        foreach (['About', 'Brand', 'Changelog', 'Feedback', 'Search', 'Presets', 'Inbox', '404', '500', 'Metadata', 'Statistics', 'Tasks', 'Versions', 'Product', 'Added', '2020'] as $word) {
            yield $word => [$word, true];
        }
        foreach (['Version 0.1.0 beta', 'Version 1.0.0', 'Auto Tagging', 'Media Table', 'New Subtitles', 'Presets / Collections', 'Presets / People'] as $name) {
            yield $name => [$name, true];
        }
        foreach (['Make it yours', 'How it began', 'Your table', 'Every source', 'Extend it', 'And more', 'Desktop app', 'On this page', 'Built with open source', 'Before 2018', 'Task categories', 'Before You Update', 'Works with', 'Reply address', ''] as $phrase) {
            yield 'phrase ' . $phrase => [$phrase, false];
        }
    }

    #[DataProvider('headings')]
    public function testAWordOrANameMayShowInCapitalsAndAPhraseNot(string $heading, bool $caps): void
    {
        self::assertSame($caps, SmallCaps::fits($heading));
    }

    public function testASetShowsInCapitalsOnlyWhenEachOfItsHeadingsMay(): void
    {
        self::assertSame('kicker caps', SmallCaps::classes('kicker', ['About']));
        self::assertSame('caps', SmallCaps::classes('', ['Kind', 'Rating']));
        self::assertSame('', SmallCaps::classes('', ['Kind', 'Works with']));
        self::assertSame('release-kind', SmallCaps::classes('release-kind', []));
    }

    /**
     * Every heading a template writes with the class by hand is a word, a number, or a name, and
     * a heading of changing text goes through `SmallCaps`, which decides it as it is drawn.
     */
    public function testEveryHeadingATemplateWritesInCapitalsIsAWordOrAName(): void
    {
        $checked = 0;
        foreach (self::TEMPLATES as $folder) {
            foreach (glob(self::ROOT . '/' . $folder . '/*.php') ?: [] as $template) {
                $source = (string) file_get_contents($template);
                preg_match_all('~<(\w+)\s[^>]*class="[^"]*\bcaps\b[^"]*"[^>]*>(.*?)</\1>~s', $source, $elements, PREG_SET_ORDER);
                foreach ($elements as [, , $inner]) {
                    $name = basename($template) . ': ' . trim($inner);
                    self::assertStringNotContainsString('<?', $inner, $name . ' draws changing text in capitals without SmallCaps.');
                    self::assertTrue(SmallCaps::fits(html_entity_decode(strip_tags($inner))), $name . ' is a phrase in capitals.');
                    $checked++;
                }
            }
        }

        self::assertGreaterThan(10, $checked, 'Too few headings were read, so the check reads nothing.');
    }

    /** The home page keeps the kickers that are a word or a name, and shows the phrases as written. */
    public function testTheHomePageKickers(): void
    {
        $page = $this->page('/');
        preg_match_all('~<div class="kicker( caps)?">([^<]*)</div>~', $page, $kickers, PREG_SET_ORDER);
        $caps = [];
        $written = [];
        foreach ($kickers as [, $class, $text]) {
            if ($class === '') {
                $written[] = $text;
            } else {
                $caps[] = $text;
            }
        }

        self::assertSame(['Auto Tagging', 'Metadata', 'New Subtitles', 'Statistics', 'Tasks'], $caps);
        self::assertSame(['Your table', 'Every track', 'Every source', 'Make it yours', 'Extend it', 'Desktop app', 'And more', 'How it began'], $written);
        self::assertStringContainsString('<div class="desk" id="desktop">', $this->page('/download'));
        self::assertStringContainsString('<div class="kicker">Desktop app</div>', $this->page('/download'));
    }

    /** A table's head row shows in capitals only when each of its cells is a word or a name. */
    public function testATableHeadIsDecidedAsOneSet(): void
    {
        $table = static fn(string $first): string => (new SiteBlocks())->table("\n<thead>\n<tr>\n<th scope=\"col\">{$first}</th>\n<th scope=\"col\">Holds</th>\n</tr>\n</thead>\n<tbody>\n<tr>\n<td>One</td>\n<td>Two</td>\n</tr>\n</tbody>\n");

        self::assertSame(2, substr_count($table('Step'), '<th scope="col" class="caps">'), $table('Step'));
        self::assertSame(2, substr_count($table('<code>Field</code>'), 'class="caps"'));
        self::assertStringNotContainsString('caps', $table('Header key'));
        self::assertStringContainsString('<th scope="col" class="caps">Scope</th>', $this->page('/api/start-here/tokens-and-scopes'));
    }

    /**
     * The docs menu's group headings stand as one set, so a menu holding a phrase, as every menu
     * does, shows each heading as written.
     */
    public function testTheDocsMenuHeadingsAreDecidedAsOneSet(): void
    {
        $page = $this->page('/manual/settings');
        if (preg_match('~<nav class="docs-nav".*?</nav>~s', $page, $nav) !== 1) {
            self::fail('The manual page drew no menu.');
        }
        self::assertStringContainsString('Task categories', $nav[0]);
        self::assertStringNotContainsString('caps', $nav[0]);
    }

    private function page(string $path): string
    {
        $site = new SiteApp(self::ROOT . '/site', SiteData::load(self::ROOT . '/site'));

        return $site->handle(new Request('GET', $path))->body;
    }
}
