<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PresetSite\Release\PresetTree;
use Site\Release\ShellPrint;
use Site\View\LayoutView;
use Site\View\SiteUrls;
use Site\View\Templates;

/**
 * Keeps tabularr.com and presets.tabularr.com one website to a visitor.
 *
 * Both hosts render the page around a page from `site/templates/layout.php`. This test compares
 * the two with the hosts taken out, and keeps the preset pages' own files away from the shell.
 */
final class PresetShellTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    public function testTheHeaderAndTheFooterAreTheSameOnBothHosts(): void
    {
        $main    = $this->render(SiteUrls::MAIN);
        $presets = $this->render(SiteUrls::PRESETS);

        self::assertNotSame($main, $presets, 'Both hosts rendered one page, so nothing was compared.');
        self::assertStringContainsString('<a href="https://presets.tabularr.com/">Presets</a>', $main);
        self::assertStringContainsString('<a href="/guides">Guides</a>', $main);
        self::assertStringContainsString('<a href="https://tabularr.com/guides">Guides</a>', $presets);
        self::assertStringContainsString('<a href="/">Presets</a>', $presets);
        self::assertSame(ShellPrint::of($main), ShellPrint::of($presets));
    }

    public function testThePrintSeesAnyOtherChange(): void
    {
        $page = $this->render(SiteUrls::MAIN);

        self::assertNotNull(ShellPrint::of($page));
        self::assertNotSame(ShellPrint::of($page), ShellPrint::of(str_replace('>Changelog<', '>Changes<', $page)));
        self::assertNotSame(ShellPrint::of($page), ShellPrint::of(str_replace('href="/about"', 'href="/who"', $page)));
        self::assertNull(ShellPrint::of('<p>Nothing</p>'));
    }

    public function testBothMenusShowPresetsOnlyOnceTheSiteIsUp(): void
    {
        self::assertStringNotContainsString('Presets', $this->render(SiteUrls::MAIN, false));
        self::assertSame(2, substr_count($this->render(SiteUrls::MAIN), '>Presets</a>'), 'One in the header and one in the footer.');
    }

    public function testPresetsComesAfterChangelogInBothMenus(): void
    {
        $keys = array_keys(LayoutView::NAV);
        self::assertSame('presets', $keys[(int) array_search('changelog', $keys, true) + 1] ?? '');
        $keys = array_keys(LayoutView::PRODUCT);
        self::assertSame('presets', $keys[(int) array_search('changelog', $keys, true) + 1] ?? '');
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function addresses(): iterable
    {
        yield 'tabularr.com' => [SiteUrls::MAIN, '', '/guides', 'https://presets.tabularr.com/?q=hdr'];
        yield 'presets.tabularr.com' => [SiteUrls::PRESETS, '', 'https://tabularr.com/guides', '/?q=hdr'];
        yield 'tabularr.com on this machine' => [SiteUrls::MAIN, '127.0.0.1', '/guides', 'http://127.0.0.1:8862/?q=hdr'];
        yield 'presets.tabularr.com on this machine' => [SiteUrls::PRESETS, 'localhost', 'http://localhost:8861/guides', '/?q=hdr'];
    }

    #[DataProvider('addresses')]
    public function testEachHostLinksToBoth(string $here, string $machine, string $guides, string $search): void
    {
        $urls = new SiteUrls($here, $machine);

        self::assertSame($guides, $urls->main('/guides'));
        self::assertSame($search, $urls->presets('/?q=hdr'));
    }

    public function testThePresetPagesStyleNothingOfTheShell(): void
    {
        $css   = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(self::ROOT . '/presets/public/assets/presets.css'));
        $found = self::outside($css);
        self::assertGreaterThan(60, preg_match_all('~\.ps-~', $css), 'Too few rules were read.');
        self::assertSame([], $found, 'A rule of presets.css names no class of its own, so it can reach the shell.');

        self::assertSame(
            ['header.site .wrap', '.btn', ':root', '.nav .ps-x'],
            self::outside("header.site .wrap { a: b; } .btn, .ps-a .btn { a: b; } :root { --x: y; } :root[data-theme=\"light\"] .ps-a { a: b; } .nav .ps-x { a: b; } @media (width <= 9px) { .ps-a:hover { a: b; } }"),
            'The check misses a rule that reaches the shell.',
        );
    }

    /** The filter's blue is the app's `--info-text`, which its light theme derives from `--info`. */
    public function testTheFiltersBlueIsTheApps(): void
    {
        $css   = (string) file_get_contents(self::ROOT . '/presets/public/assets/presets.css');
        $dark  = (string) file_get_contents(self::ROOT . '/web/assets/css/themes/dark.css');
        $light = (string) file_get_contents(self::ROOT . '/web/assets/css/themes/light.css');

        if (preg_match('~--info-text: (oklch\([^)]+\));~', $dark, $blue) !== 1
            || preg_match('~--info-text: oklch\(from var\(--info\) ([\d.]+) c h\);~', $light, $lightness) !== 1
            || preg_match('~--info: oklch\([\d.]+% ([\d.]+ [\d.]+)\);~', $light, $hue) !== 1) {
            self::fail('The app writes its info colors another way.');
        }
        self::assertStringContainsString('.ps-type--filter { --ps-blue: ' . $blue[1] . ';', $css);
        self::assertStringContainsString('.ps-type--filter { --ps-blue: oklch(' . $lightness[1] . ' ' . $hue[1] . '); }', $css);
    }

    public function testThePresetSiteHoldsNoCopyOfTheShell(): void
    {
        $tree = (new PresetTree(self::ROOT))->files();
        foreach (['site/templates/layout.php', 'site/src/View/LayoutView.php', ...array_map(static fn(string $file): string => 'public/assets/' . $file, PresetTree::SHELL_ASSETS)] as $path) {
            self::assertStringContainsString('/site/', str_replace('\\', '/', $tree[$path] ?? ''), "The tree's {$path} is not tabularr.com's own.");
        }
        foreach (glob(self::ROOT . '/presets/templates/*.php') ?: [] as $template) {
            self::assertDoesNotMatchRegularExpression('~<(?:!doctype|html|head|header|footer)\b~i', (string) file_get_contents($template), basename($template));
        }
    }

    /**
     * The tree carries every class of tabularr.com that a preset template or the shell names, so
     * a page of the built website never stops on a class the repository has and the tree lacks.
     */
    public function testTheTreeHoldsEverySiteClassItsTemplatesUse(): void
    {
        $tree = (new PresetTree(self::ROOT))->files();
        $named = [];
        foreach ([...glob(self::ROOT . '/presets/templates/*.php') ?: [], self::ROOT . '/site/templates/layout.php'] as $template) {
            preg_match_all('~^use Site\\\\([\w\\\\]+);~m', (string) file_get_contents($template), $uses);
            foreach ($uses[1] as $class) {
                $named['site/src/' . str_replace('\\', '/', $class) . '.php'] = basename($template);
            }
        }

        self::assertArrayHasKey('site/src/View/Html.php', $named, 'Too few templates were read.');
        foreach ($named as $path => $template) {
            self::assertArrayHasKey($path, $tree, "{$template} uses {$path}, which the tree lacks.");
        }
    }

    /**
     * The selectors whose first class or element is not a preset page's own.
     *
     * @return list<string>
     */
    private static function outside(string $css): array
    {
        preg_match_all('/([^{}]+)\{/', $css, $blocks);
        $found = [];
        foreach ($blocks[1] as $prelude) {
            if (str_starts_with(trim($prelude), '@')) {
                continue;
            }
            foreach (explode(',', $prelude) as $selector) {
                $own = (string) preg_replace('~^:root\[data-theme="(?:dark|light)"\]\s+~', '', trim($selector));
                if (!str_starts_with($own, '.ps-')) {
                    $found[] = trim($selector);
                }
            }
        }

        return $found;
    }

    private function render(string $here, bool $open = true): string
    {
        return (new Templates(self::ROOT . '/site/templates'))->render('layout', new LayoutView(
            'A page',
            '',
            'presets',
            'presets',
            '<main>A page</main>',
            ['guides', 'manual', 'api'],
            new SiteUrls($here),
            $open,
        ));
    }
}
