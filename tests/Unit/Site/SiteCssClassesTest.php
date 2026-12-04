<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

/**
 * Keeps a class of the site's one stylesheet from reaching a page it was not written for.
 *
 * Every page shares `site.css`, so a class two pages' templates both use either means the same
 * thing on each, as a component, or means something different, and then every rule that names
 * it sits under another class. A class a page uses alone carries that page's prefix by habit,
 * such as `.download-panel`.
 */
final class SiteCssClassesTest extends TestCase
{
    private const string SITE = __DIR__ . '/../../../site';

    /** The templates of each page, by page. `layout.php` and `desktop.php` are shared parts. */
    private const array PAGES = [
        'home'      => ['home'],
        'download'  => ['download'],
        'about'     => ['about'],
        'brand'     => ['brand'],
        'docs'      => ['docs', 'docs-nav', 'api-operation'],
        'changelog' => ['changelog', 'changelog-version', 'changelog-kinds'],
        'search'    => ['search'],
        'errors'    => ['not-found', 'unavailable'],
    ];

    /** Classes that mean the same on every page, so a rule may name them alone. */
    private const array COMPONENTS = ['btn', 'caps', 'center', 'kicker', 'page-head', 'primary', 'wrap'];

    /** Classes two pages use for different things, so every rule names them under another class. */
    private const array SCOPED = ['copy', 'meta', 'note', 'sub', 'when'];

    public function testAClassTwoPagesUseIsAComponentOrScoped(): void
    {
        $shared = array_filter($this->pagesByClass(), static fn(array $pages): bool => count($pages) > 1);
        self::assertArrayHasKey('wrap', $shared, 'The scan found no class two pages share, so it reads no template.');

        $undeclared = [];
        foreach ($shared as $class => $pages) {
            if (!in_array($class, self::COMPONENTS, true) && !in_array($class, self::SCOPED, true)) {
                $undeclared[] = sprintf('.%s is used by the %s pages. Give each page its own prefixed class, or declare it here.', $class, implode(', ', $pages));
            }
        }

        self::assertSame([], $undeclared, implode("\n", $undeclared));
    }

    public function testEveryRuleNamingAScopedClassSitsUnderAnotherClass(): void
    {
        $selectors = $this->selectors((string) file_get_contents(self::SITE . '/public/assets/site.css'));
        self::assertGreaterThan(300, count($selectors), 'Too few selectors were read from site.css.');

        self::assertSame([], $this->unscoped($selectors));
    }

    public function testTheCheckFindsAScopedClassStandingAlone(): void
    {
        $selectors = $this->selectors(".note { color: red; }\n.annot .note, .meta.big { x: y; }\n@media (width <= 9px) { .copy:hover { x: y; } }\n/* .sub { } */");

        self::assertSame([
            '.note stands alone in ".note"',
            '.meta stands alone in ".meta.big"',
            '.copy stands alone in ".copy:hover"',
        ], $this->unscoped($selectors));
    }

    /**
     * Each class the page templates use, with the pages that use it.
     *
     * @return array<string, list<string>>
     */
    private function pagesByClass(): array
    {
        $pages = [];
        foreach (self::PAGES as $page => $templates) {
            foreach ($templates as $template) {
                $source = (string) file_get_contents(self::SITE . '/templates/' . $template . '.php');
                preg_match_all('/class="([^"]*)"/', $source, $attributes);
                foreach ($attributes[1] as $value) {
                    $static = (string) preg_replace('/<\?.*?\?>/s', ' ', $value);
                    foreach (preg_split('/\s+/', trim($static)) ?: [] as $class) {
                        if ($class !== '' && !in_array($page, $pages[$class] ?? [], true)) {
                            $pages[$class][] = $page;
                        }
                    }
                }
            }
        }

        return $pages;
    }

    /**
     * Every selector of a stylesheet, comments and at-rule preludes left out.
     *
     * @return list<string>
     */
    private function selectors(string $css): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        preg_match_all('/([^{}]+)\{/', $css, $blocks);

        $selectors = [];
        foreach ($blocks[1] as $prelude) {
            if (str_starts_with(trim($prelude), '@')) {
                continue;
            }
            foreach (explode(',', $prelude) as $selector) {
                $selectors[] = trim($selector);
            }
        }

        return $selectors;
    }

    /**
     * @param list<string> $selectors
     * @return list<string>
     */
    private function unscoped(array $selectors): array
    {
        $found = [];
        foreach ($selectors as $selector) {
            foreach (self::SCOPED as $class) {
                if (preg_match('/^\.' . preg_quote($class, '/') . '(?![\w-])/', $selector) === 1) {
                    $found[] = sprintf('.%s stands alone in "%s"', $class, $selector);
                }
            }
        }

        return $found;
    }
}
