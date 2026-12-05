<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Holds the number of files a browser fetches before the Media page can run to a budget, because
 * each one is a request of its own: the page ran no bundler, so every stylesheet and every module
 * is a file. Over a LAN with an empty browser cache, which is every browser's first page after an
 * update that changed the files, the 582 files of a page cost 2.5 s more than the page with a warm
 * cache (SPEED-HUNT, 2026-12-04).
 *
 * The files counted are those the layout names, which every page loads, the Media page among
 * them, whose own markup adds no stylesheet or script: each stylesheet the cascade preloads and
 * imports, each font and script it names, and each module `app/main` reaches by its static
 * imports through the import map. A module a page loads later with `import()` is not counted,
 * because the page runs before it is asked for.
 */
final class MediaPageRequestBudgetTest extends TestCase
{
    /** The most files the Media page fetches before it runs, a few above the 576 it fetches now: 152 stylesheets, 421 modules, two fonts, and htmx. */
    private const int BUDGET = 590;

    private const string APP_JS_DIR = __DIR__ . '/../../../../web/assets/js/app';

    public function testTheMediaPageFetchesNoMoreFilesThanItsBudget(): void
    {
        $html = self::renderLayout();
        $stylesheets = self::urlsOf('~<link rel="preload" as="style" href="([^"]+)"~', $html);
        $fonts = self::urlsOf('~<link rel="preload" as="font"[^>]*href="([^"]+)"~', $html);
        $scripts = self::urlsOf('~<script[^>]*\ssrc="([^"]+)"~', $html);
        $modules = self::modulesMainReaches(self::importMap($html));

        self::assertGreaterThan(100, count($stylesheets), 'Too few stylesheets were read from the layout.');
        self::assertGreaterThan(300, count($modules), 'Too few modules were read from the imports of app/main.');
        $files = count(array_unique([...$stylesheets, ...$fonts, ...$scripts, ...$modules]));
        self::assertLessThanOrEqual(self::BUDGET, $files, sprintf(
            'The Media page fetches %d files before it runs (%d stylesheets, %d modules), over its budget of %d. '
            . 'Fold the new module or stylesheet into one the page loads already, or load it with import() when it is used.',
            $files,
            count($stylesheets),
            count($modules),
            self::BUDGET,
        ));
    }

    /**
     * The module URLs `app/main` reaches through its static imports, itself included.
     *
     * @param array<string, string> $map The import map, each specifier's URL by its specifier.
     * @return list<string>
     */
    private static function modulesMainReaches(array $map): array
    {
        $reached = [];
        $waiting = ['main'];
        while ($waiting !== []) {
            $name = array_pop($waiting);
            if (isset($reached[$name])) {
                continue;
            }
            $reached[$name] = $map['app/' . $name] ?? ('app/' . $name);
            $source = (string) file_get_contents(self::APP_JS_DIR . '/' . $name . '.js');
            // A static import names its module after `from` or right after `import`, and an
            // `import(` call is left for later, as the browser leaves it.
            preg_match_all('~(?:^|[;\s])(?:import|export)\s*(?:[\w*${}\s,]+?\s*from\s*)?["\']app/([\w-]+)["\']~m', $source, $found);
            foreach ($found[1] as $imported) {
                $waiting[] = $imported;
            }
        }

        return array_values($reached);
    }

    /** @return array<string, string> */
    private static function importMap(string $html): array
    {
        if (preg_match('~<script[^>]*type="importmap">(.*?)</script>~s', $html, $map) !== 1) {
            self::fail('The layout wrote no import map.');
        }
        $decoded = json_decode($map[1], true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['imports'] ?? null);

        $map = [];
        foreach ($decoded['imports'] as $specifier => $url) {
            $map[(string) $specifier] = is_string($url) ? $url : '';
        }

        return $map;
    }

    /** @return list<string> */
    private static function urlsOf(string $pattern, string $html): array
    {
        preg_match_all($pattern, $html, $found);

        return array_values(array_map(html_entity_decode(...), $found[1]));
    }

    private static function renderLayout(): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';
        try {
            return (new CheckedViewRenderer($projectRoot . '/src/Web/Views'))->render('layout.php', [
                'activeNav'   => 'media',
                'contentHtml' => '',
                'csrfToken'   => 'test-token',
                'pageTitle'   => 'Media',
                'theme'       => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }
}
