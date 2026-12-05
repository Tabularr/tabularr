<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The video player must not be on any page's critical path.
 *
 * It used to be: four local <script>s, a cross-origin <script> and two
 * cross-origin @imports, emitted by the layout on every request. A settings page
 * Which can never show a player. Therefore blocked first paint on DNS, TLS and
 * transfer to cdn.plyr.io and cdn.jsdelivr.net, and spent four of HTTP/1.1's six
 * connections on libraries it would not call.
 *
 * Now the layout only publishes the URL list and app/player-runtime fetches it
 * when a video preview actually opens. Versioning has to stay here, though, since
 * only PHP reads the files a stamp is a hash of, and only a ?v= stamp earns the Caddyfile's
 * immutable year. See {@see StaticAssetCachingTest}.
 */
final class LayoutPlayerRuntimeTest extends TestCase
{
    private function renderLayout(): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            $renderer = new CheckedViewRenderer($projectRoot . '/src/Web/Views');

            return $renderer->render('layout.php', [
                'activeNav' => 'none',
                'contentHtml'   => '',
                'csrfToken' => 'test-token',
                'pageTitle' => 'Player runtime test',
                'theme'     => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }

    public function testNoPageLoadsThePlayerLibrariesUpFront(): void
    {
        $html = $this->renderLayout();

        // Only the URL list may mention these. Never a <script src> or an @import.
        preg_match_all('~<script[^>]*\bsrc="([^"]+)"~', $html, $scripts);
        preg_match_all('~@import url\("([^"]+)"\)~', $html, $imports);
        $eagerlyLoaded = array_merge($scripts[1], $imports[1]);

        foreach (['jassub', 'libbitsub', 'libpgs', 'bitmap-subtitle-adapter', 'shaka', 'plyr'] as $library) {
            $offenders = array_values(array_filter(
                $eagerlyLoaded,
                static fn(string $url): bool => str_contains($url, $library),
            ));

            self::assertSame([], $offenders, "$library is back on every page's critical path: " . implode(', ', $offenders));
        }
    }

    public function testPlyrIsGoneRatherThanMerelyDeferred(): void
    {
        // Nothing has called `new Plyr` since the move to shaka's UI overlay, so it
        // is not deferred. It is deleted. If it ever comes back it needs a call site.
        self::assertStringNotContainsString('plyr', $this->renderLayout());
    }

    public function testThePublishedPlayerUrlsAreVersionedLikeEveryOtherAsset(): void
    {
        $html = $this->renderLayout();

        if (preg_match('~playerAssets = (\{.*?\});~', $html, $payload) !== 1) {
            self::fail('The layout published no playerAssets payload.');
        }

        $assets = json_decode($payload[1], true);
        self::assertIsArray($assets);
        self::assertArrayHasKey('scripts', $assets);
        self::assertIsArray($assets['scripts']);
        self::assertArrayHasKey('styles', $assets);

        $localScripts = array_values(array_filter(
            $assets['scripts'],
            static fn(mixed $url): bool => is_string($url) && str_starts_with($url, '/assets/'),
        ));

        self::assertNotEmpty($localScripts, 'The layout published no local player scripts at all.');

        foreach ($localScripts as $url) {
            self::assertMatchesRegularExpression('~\?v=[0-9a-f]{16}$~', (string) $url);
        }

        // The player gives JASSUB these addresses, and one without a stamp can come from an older install.
        self::assertIsArray($assets['jassub'] ?? null);
        self::assertSame(['workerUrl', 'wasmUrl', 'wasmWorkerUrl', 'modernWasmUrl', 'modernWasmWorkerUrl', 'fontUrl'], array_keys($assets['jassub']));
        foreach ($assets['jassub'] as $url) {
            self::assertMatchesRegularExpression('~^/assets/js/jassub-[a-z0-9.-]+\?v=[0-9a-f]{16}$~', is_string($url) ? $url : '');
        }

        // jassub is not optional the way libbitsub/libpgs-js are. A missing one
        // would silently disable ASS/SSA rendering rather than fail loudly.
        self::assertNotEmpty(array_filter(
            $localScripts,
            static fn(mixed $url): bool => is_string($url) && str_contains($url, 'jassub.js'),
        ));
    }
}
