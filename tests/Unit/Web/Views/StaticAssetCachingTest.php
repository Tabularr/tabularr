<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The two halves of one invariant: layout.php stamps ?v=<hash of the file's bytes> on
 * every same-origin asset URL, and the Caddyfile only promises an immutable year to
 * URLs that carry that stamp.
 *
 * Break either half and the browser is back to guessing freshness from
 * Last-Modified. 10% of the file's age, which is seconds for anything a deploy
 * just wrote. That put all ~140 sub-resources of every page back on the wire on
 * every navigation and cost ~700 ms a click, with the server answering in 20-40 ms.
 */
final class StaticAssetCachingTest extends TestCase
{
    /** @return array{0: string, 1: string} The rendered layout and the project root. */
    private function renderLayout(): array
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            $renderer = new CheckedViewRenderer($projectRoot . '/src/Web/Views');
            $html = $renderer->render('layout.php', [
                'activeNav'  => 'none',
                'contentHtml'    => '',
                'csrfToken'  => 'test-token',
                'pageTitle'  => 'Asset caching test',
                'theme'      => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }

        return [$html, $projectRoot];
    }

    public function testEverySameOriginAssetUrlCarriesAFileMtimeVersion(): void
    {
        [$html] = $this->renderLayout();

        $urls = $this->criticalPathAssetUrls($html);

        // 48 stylesheets + 84 ES modules + the player libs. If this collapses to a
        // handful the extraction broke and the assertion below stopped guarding anything.
        self::assertGreaterThan(100, count($urls), 'Too few asset URLs found — the extraction is wrong.');

        $unversioned = array_values(array_filter(
            $urls,
            static fn(string $url): bool => preg_match('~\?v=[0-9a-f]{16}$~', $url) !== 1,
        ));

        self::assertSame(
            [],
            $unversioned,
            'These asset URLs carry no ?v=<hash>, so the Caddyfile can only give them '
            . 'a day of freshness instead of an immutable year: ' . implode(', ', $unversioned),
        );
    }

    /** A changed robot is a new URL, so it shows on the next page load rather than a day later. */
    public function testEveryIllustrationUrlCarriesTheHashOfItsFile(): void
    {
        [$html, $projectRoot] = $this->renderLayout();

        if (preg_match('~window\.mediaUiBootstrap\.illustrations = (\{.*?\});~', $html, $published) !== 1) {
            self::fail('The layout published no illustration pools.');
        }

        $pools = json_decode($published[1], true);
        self::assertIsArray($pools);
        self::assertNotSame([], $pools);

        foreach ($pools as $urls) {
            self::assertIsArray($urls);
            foreach ($urls as $url) {
                self::assertIsString($url);
                $path = strtok($url, '?');
                self::assertSame($path . '?v=' . substr((string) hash_file('xxh128', $projectRoot . '/web' . $path), 0, 16), $url);
            }
        }
    }

    /**
     * The TRACKED source of the caching policy. This used to read the rendered
     * `/Caddyfile`, which stopped being a repo file when it was untracked for
     * inlining the Mercure JWT keys - after which the test passed on any checkout
     * that happened to have a locally rendered copy and failed on every fresh
     * worktree. The cache matchers are static template content the renderer never
     * touches, so the template is both sufficient and the only honest thing to
     * assert against.
     */
    private function caddyfileTemplate(string $projectRoot): string
    {
        $template = file_get_contents($projectRoot . '/Caddyfile.template');
        self::assertIsString($template, 'Caddyfile.template is missing - nothing defines the caching policy.');
        self::assertNotSame('', $template);

        return $template;
    }

    public function testCaddyGivesVersionedAssetsAnImmutableYear(): void
    {
        [, $projectRoot] = $this->renderLayout();
        $caddyfile = $this->caddyfileTemplate($projectRoot);

        $matcher = $this->namedMatcherFor($caddyfile, 'path /assets/*', 'query v=*');
        self::assertNotNull(
            $matcher,
            'No named matcher selects /assets/* requests that carry a ?v= version.',
        );

        $header = $this->cacheControlFor($caddyfile, $matcher);
        self::assertNotNull($header, "No Cache-Control header is bound to @$matcher.");
        self::assertStringContainsString('immutable', $header);
        self::assertStringContainsString('max-age=31536000', $header);
    }

    public function testCaddyKeepsUnversionedAssetsOnAShortLeash(): void
    {
        [, $projectRoot] = $this->renderLayout();
        $caddyfile = $this->caddyfileTemplate($projectRoot);

        $matcher = $this->namedMatcherFor($caddyfile, 'path /assets/*', 'not query v=*');
        self::assertNotNull(
            $matcher,
            'Assets a library fetches at runtime (FontAwesome webfonts, jassub workers) carry '
            . 'no version, so they need their own bounded matcher — never the immutable one.',
        );

        $header = $this->cacheControlFor($caddyfile, $matcher);
        self::assertNotNull($header, "No Cache-Control header is bound to @$matcher.");
        self::assertStringNotContainsString('immutable', $header);

        if (preg_match('~max-age=(\d+)~', $header, $age) !== 1) {
            self::fail("No max-age in the unversioned bucket's Cache-Control: $header");
        }

        self::assertLessThanOrEqual(
            86400,
            (int) $age[1],
            'An unversioned asset has no cache buster, so a vendor bump can only land by expiry.',
        );
    }

    /**
     * The same-origin assets the layout puts on the render path: the cascade's
     * `@import`s, the classic `<script src>`s, and every entry of the import map.
     * Deliberately NOT every `/assets/…` string in the document. The illustration
     * pools published into window.mediaUiBootstrap are a curated SettingsRegistry
     * list that JS picks from at random, and have their own test above.
     *
     * @return list<string>
     */
    private function criticalPathAssetUrls(string $html): array
    {
        preg_match_all('~@import url\("([^"]+)"\)~', $html, $imports);
        preg_match_all('~\bsrc="([^"]+)"~', $html, $scripts);

        $urls = array_merge($imports[1], $scripts[1]);

        // The tag carries a CSP nonce before its type, so the attributes are matched loosely
        // rather than by the one spelling the layout happened to use.
        if (preg_match('~<script[^>]*type="importmap"[^>]*>(.*?)</script>~s', $html, $map) !== 1) {
            self::fail('The layout emitted no import map.');
        }

        $decoded = json_decode(html_entity_decode($map[1], ENT_QUOTES, 'UTF-8'), true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('imports', $decoded);
        self::assertIsArray($decoded['imports']);

        foreach ($decoded['imports'] as $moduleUrl) {
            self::assertIsString($moduleUrl);
            $urls[] = $moduleUrl;
        }

        $sameOrigin = array_filter($urls, static fn(string $url): bool => str_starts_with($url, '/assets/'));

        return array_values(array_unique($sameOrigin));
    }

    /** Name of the first named matcher whose block contains every one of $lines. */
    private function namedMatcherFor(string $caddyfile, string ...$lines): ?string
    {
        preg_match_all('~@(\w+)\s*\{([^}]*)\}~', $caddyfile, $blocks, PREG_SET_ORDER);

        foreach ($blocks as [, $name, $body]) {
            foreach ($lines as $line) {
                if (!str_contains($body, $line)) {
                    continue 2;
                }
            }

            return $name;
        }

        return null;
    }

    private function cacheControlFor(string $caddyfile, string $matcher): ?string
    {
        $pattern = '~^\s*header\s+@' . preg_quote($matcher, '~') . '\s+Cache-Control\s+"([^"]+)"~m';

        return preg_match($pattern, $caddyfile, $found) === 1 ? $found[1] : null;
    }
}
