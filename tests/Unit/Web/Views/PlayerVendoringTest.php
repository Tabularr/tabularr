<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The video player's third-party code is served from this app, and nothing it loads reaches
 * off this origin.
 *
 * Shaka Player and libbitsub used to be fetched from `cdn.jsdelivr.net` and `esm.sh`, which
 * is what put two whole origins in `script-src`. An origin is not a grant to one library: it
 * is a grant to everything that origin serves, so anyone who can inject one tag writes
 * `<script src="https://cdn.jsdelivr.net/npm/…">` and the nonce decides nothing. The same
 * spelling also meant a video could not play at all on an install with no outbound network,
 * which is the argument that vendored htmx.
 *
 * Three things a reader cannot see from each other, so each is asserted here:
 *
 *  - the files are on disk, and are the libraries they claim to be;
 *  - the layout names them by a path on this server rather than by a CDN URL;
 *  - nothing inside them reaches out, which is the half that would otherwise turn a clean
 *    policy into a page full of refusals the moment a video opened.
 *
 * {@see HtmxVendoringTest} is the same guard for the render-blocking half, and the reason
 * its hash is recomputed rather than copied applies here too.
 */
final class PlayerVendoringTest extends TestCase
{
    /**
     * Every vendored file, with something only that library would contain.
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function vendoredFiles(): iterable
    {
        yield 'Shaka Player'     => ['/web/assets/shaka/shaka-player.ui.min.js', 'shaka'];
        yield 'Shaka controls'   => ['/web/assets/shaka/controls.min.css', '.shaka-'];
        yield 'the Roboto face'  => ['/web/assets/shaka/roboto-400.ttf', ''];
        yield 'libbitsub'        => ['/web/assets/js/libbitsub/libbitsub.mjs', 'createAutoSubtitleRenderer'];
        yield 'its wasm binding' => ['/web/assets/js/libbitsub/libbitsub.mjs', 'new URL("libbitsub_bg.wasm",import.meta.url)'];
        yield 'its wasm'         => ['/web/assets/js/libbitsub/libbitsub_bg.wasm', ''];
    }

    /**
     * The vendored libbitsub is a release that bounds what a malformed subtitle may cost, and
     * the loader states the version the module is.
     *
     * libbitsub 1.13.0 limits the memory and the time a PGS, DVB, or VobSub stream may take
     * while it is read, so a damaged track in a library file cannot make the page that plays it
     * run out of memory or stop answering. The loader's `libbitsub.version` is what the notices
     * are held to, so it has to be the version of the module beside it, which only the module's
     * own first line says.
     */
    public function testLibbitsubIsAReleaseThatBoundsWhatASubtitleMayCost(): void
    {
        $module = (string) file_get_contents(self::projectRoot() . '/web/assets/js/libbitsub/libbitsub.mjs');
        $loader = (string) file_get_contents(self::projectRoot() . '/web/assets/js/libbitsub.js');

        preg_match('~^/\* esm\.sh - libbitsub@([0-9.]+) \*/~', $module, $vendored);
        preg_match('/libbitsub\.version = "([0-9.]+)"/', $loader, $stated);
        $version = $vendored[1] ?? '';
        self::assertNotSame('', $version, 'The module no longer opens with the esm.sh line that names its version.');
        self::assertSame($version, $stated[1] ?? '', 'The loader states another version than the module it loads.');
        self::assertTrue(
            version_compare($version, '1.13.0', '>='),
            "libbitsub {$version} reads a damaged subtitle with no limit on memory or time. 1.13.0 is the first release that limits both.",
        );
    }

    #[DataProvider('vendoredFiles')]
    public function testTheFileIsVendoredAndIsWhatItClaimsToBe(string $relativePath, string $marker): void
    {
        $path = self::projectRoot() . $relativePath;
        self::assertFileExists($path, $relativePath . ' is referenced but not vendored.');

        $bytes = (string) file_get_contents($path);
        self::assertNotSame('', $bytes, $relativePath . ' is empty.');

        if ($marker !== '') {
            self::assertStringContainsString($marker, $bytes, $relativePath . ' does not look like the right library.');
        }
    }

    /**
     * The vendored Shaka Player is the published file with the corrections tools/shaka.json lists,
     * and nothing else. An upgrade that leaves them out fails here, and tests/js/shaka-open-gop.test.js
     * and tests/js/shaka-picture-in-picture.test.js say what each is for.
     */
    public function testShakaPlayerIsThePublishedFileWithTheListedCorrections(): void
    {
        /** @var array{version: string, file: string, upstream: string, corrections: list<array{why: string, from: string, to: string}>} $pin */
        $pin = json_decode((string) file_get_contents(self::projectRoot() . '/tools/shaka.json'), true, 16, JSON_THROW_ON_ERROR);
        $code = (string) file_get_contents(self::projectRoot() . '/' . $pin['file']);
        self::assertStringContainsString('/shaka-player@' . $pin['version'] . '/', $code);

        foreach (array_reverse($pin['corrections']) as $correction) {
            self::assertSame(1, substr_count($code, $correction['to']), 'Run node tools/correct-shaka.mjs. The file misses this correction: ' . $correction['why']);
            $code = str_replace($correction['to'], $correction['from'], $code);
        }

        self::assertSame($pin['upstream'], hash('sha256', $code), 'The vendored Shaka Player differs from the published file in more than tools/shaka.json lists.');
    }

    /** The wasm is a wasm, which a truncated download would not be. */
    public function testTheWasmIsAWasm(): void
    {
        $bytes = (string) file_get_contents(self::projectRoot() . '/web/assets/js/libbitsub/libbitsub_bg.wasm');

        self::assertSame("\x00asm", substr($bytes, 0, 4), 'The vendored wasm has no wasm magic number.');
    }

    /**
     * Nothing the player loads names an origin off this server.
     *
     * The Shaka stylesheet is changed in one place: upstream's
     * `@font-face` names a Roboto `.ttf` on `fonts.gstatic.com`, which `font-src 'self'`
     * refuses, so the URL points at the copy beside it. The single deviation is asserted
     * here so it cannot be lost in an upgrade without the build saying so.
     *
     * @param string $relativePath
     */
    #[DataProvider('textFilesThatMustNotReachOut')]
    public function testNothingLoadsFromAnotherOrigin(string $relativePath): void
    {
        $bytes = (string) file_get_contents(self::projectRoot() . $relativePath);

        foreach (['cdn.jsdelivr.net', 'esm.sh/', 'fonts.googleapis.com', 'fonts.gstatic.com'] as $origin) {
            self::assertStringNotContainsString(
                '//' . $origin,
                $bytes,
                $relativePath . ' loads from ' . $origin . ', which the policy refuses.',
            );
        }
    }

    /** @return iterable<string, array{0: string}> */
    public static function textFilesThatMustNotReachOut(): iterable
    {
        yield 'Shaka controls'       => ['/web/assets/shaka/controls.min.css'];
        yield 'the libbitsub loader' => ['/web/assets/js/libbitsub.js'];
        yield 'libbitsub'            => ['/web/assets/js/libbitsub/libbitsub.mjs'];
        yield 'the libpgs shim'      => ['/web/assets/js/libpgs-js.js'];
        yield 'the jassub worker'    => ['/web/assets/js/jassub-worker-bundle.js'];
        yield 'the flag URL builder' => ['/web/assets/js/app/utf-symbols.js'];
    }

    /** The one rewritten URL in the Shaka stylesheet points at the vendored face. */
    public function testTheShakaStylesheetNamesTheVendoredFont(): void
    {
        $css = (string) file_get_contents(self::projectRoot() . '/web/assets/shaka/controls.min.css');

        self::assertStringContainsString(
            'url(/assets/shaka/roboto-400.ttf)',
            $css,
            "The @font-face no longer names the vendored Roboto, so the player controls fall "
            . 'back to a system font. Upstream names fonts.gstatic.com here.',
        );
    }

    /**
     * The jassub worker no longer fetches a subtitle's font from Google Fonts.
     *
     * The app has never set `queryFonts: "localandremote"`, so the branch was unreachable
     * and the policy carried `fonts.googleapis.com` for a path nothing took. It is now
     * unreachable by construction: a font the machine does not have falls back to the
     * bundled Liberation Sans.
     */
    public function testTheSubtitleWorkerFallsBackToTheBundledFont(): void
    {
        $worker = (string) file_get_contents(self::projectRoot() . '/web/assets/js/jassub-worker-bundle.js');

        self::assertStringNotContainsString('fonts.googleapis.com', $worker);
        self::assertMatchesRegularExpression(
            '/async _queryRemoteFont\([^)]*\)\s*\{\s*(?:return;\s*)?\}/',
            $worker,
            'The remote font query reaches the network again.',
        );
    }

    /**
     * The JASSUB worker asks for no low-latency canvas, because Chromium shows a WebGL canvas that
     * asks for one as opaque, so the subtitles draw over a black picture instead of the video.
     *
     * Upstream's 2D, WebGL1, and WebGL2 renderers each pass `desynchronized: true`, and
     * `tools/build-jassub.mjs` sets it to false before it bundles them. Firefox ignores the hint,
     * which is why the same track plays over the video there.
     */
    public function testTheSubtitleWorkerAsksForNoLowLatencyCanvas(): void
    {
        $worker = (string) file_get_contents(self::projectRoot() . '/web/assets/js/jassub-worker-bundle.js');

        self::assertSame(
            0,
            preg_match_all('/desynchronized\s*:(?!\s*false\b)/', $worker),
            'A JASSUB renderer asks for a low-latency canvas again, which Chromium draws as a black picture.',
        );
        self::assertSame(3, preg_match_all('/desynchronized\s*:\s*false\b/', $worker), 'The 2D, WebGL1, and WebGL2 renderers each ask for a synchronized canvas.');
    }

    /**
     * Each file of JASSUB is the one `tools/build-jassub.mjs` wrote from the packages `tools/jassub.json`
     * pins, and the notices name the version those packages are.
     */
    public function testJassubIsTheBuildItsPinNames(): void
    {
        $pin = json_decode((string) file_get_contents(self::projectRoot() . '/tools/jassub.json'), true);
        self::assertIsArray($pin);
        self::assertIsArray($pin['files'] ?? null);
        $shipped = array_map(
            static fn(string $path): string => 'web/assets/js/' . basename($path),
            glob(self::projectRoot() . '/web/assets/js/jassub*') ?: [],
        );
        self::assertEqualsCanonicalizing($shipped, array_keys($pin['files']));
        foreach ($pin['files'] as $path => $sha256) {
            $path = (string) $path;
            self::assertSame($sha256, hash_file('sha256', self::projectRoot() . '/' . $path), $path . ' is not the file the build wrote. Run: node tools/build-jassub.mjs');
        }

        $packages = $pin['packages'] ?? null;
        self::assertIsArray($packages);
        $jassub = $packages['jassub'] ?? null;
        self::assertIsArray($jassub);
        self::assertIsArray($pin['libass'] ?? null);
        $version = $jassub['version'] ?? '';
        self::assertIsString($version);
        self::assertStringStartsWith('/* JASSUB ' . $version . ',', (string) file_get_contents(self::projectRoot() . '/web/assets/js/jassub.js'));
        $notices = (string) file_get_contents(self::projectRoot() . '/THIRD-PARTY-NOTICES.txt');
        foreach ($packages as $name => $package) {
            self::assertIsArray($package);
            self::assertIsString($package['version'] ?? null);
            self::assertMatchesRegularExpression('/^' . preg_quote((string) $name, '/') . ' ' . preg_quote($package['version'], '/') . '$/mi', $notices);
        }
        $libass = $pin['libass']['version'] ?? '';
        self::assertIsString($libass);
        self::assertTrue(version_compare($libass, '0.17.5', '>='), 'CVE-2026-61627 is fixed in libass 0.17.5.');
        self::assertMatchesRegularExpression('/^libass ' . preg_quote($libass, '/') . '$/m', $notices);
    }

    /** The layout publishes the player URLs, and every one of them is on this server. */
    public function testTheLayoutNamesOnlyLocalPlayerAssets(): void
    {
        $layout = (string) file_get_contents(self::projectRoot() . '/src/Web/Views/layout.php');

        self::assertMatchesRegularExpression(
            "/\\\$playerAssetUrl\('shaka\/shaka-player\.ui\.min\.js'\)/",
            $layout,
            'The layout no longer loads Shaka Player from this server.',
        );
        self::assertMatchesRegularExpression(
            "/\\\$playerAssetUrl\('shaka\/controls\.min\.css'\)/",
            $layout,
            'The layout no longer loads the Shaka stylesheet from this server.',
        );
    }

    /** The bootstrap that imports libbitsub names the vendored module. */
    public function testTheLibbitsubBootstrapImportsTheVendoredModule(): void
    {
        $bootstrap = (string) file_get_contents(self::projectRoot() . '/web/assets/js/libbitsub.js');

        self::assertStringContainsString('"/assets/js/libbitsub/libbitsub.mjs"', $bootstrap);
    }

    private static function projectRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
