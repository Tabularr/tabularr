<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use App\Web\Services\FileIconService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileIconServiceTest extends TestCase
{
    private FileIconService $service;

    protected function setUp(): void
    {
        $this->service = new FileIconService();
    }

    public function testDefaultMapHasKeys(): void
    {
        $map = SettingsRegistry::FILE_ICON_DEFAULT_MAP;
        $this->assertArrayHasKey('mkv', $map);
        $this->assertArrayHasKey('mp3', $map);
        $this->assertArrayHasKey('srt', $map);
    }

    public function testBuildExtensionMapReturnsDefaults(): void
    {
        $map = $this->service->buildExtensionMap();
        $this->assertSame('fa-file-video-#00ae9e', $map['mkv']);
    }

    // resolveIconSpec

    public function testResolveIconSpecReturnsMatchFromMap(): void
    {
        $map = ['mkv' => 'fa-file-video-#6a4fd4'];
        self::assertSame('fa-file-video-#6a4fd4', $this->service->resolveIconSpec('mkv', $map));
    }

    public function testResolveIconSpecCaseInsensitive(): void
    {
        $map = ['mkv' => 'fa-file-video-#6a4fd4'];
        self::assertSame('fa-file-video-#6a4fd4', $this->service->resolveIconSpec('MKV', $map));
    }

    public function testResolveIconSpecReturnsFallbackForUnknownExtension(): void
    {
        self::assertSame('fa-file', $this->service->resolveIconSpec('unknown-ext', []));
    }

    // renderIconHtml: fa- (FontAwesome)

    public function testRenderFaIconWithoutColor(): void
    {
        $html = $this->service->renderIconHtml('fa-file-video');
        self::assertStringContainsString('<i class="fa-solid fa-file-video"', $html);
        self::assertStringNotContainsString('style=', $html);
    }

    public function testRenderFaIconWithColor(): void
    {
        $html = $this->service->renderIconHtml('fa-file-video-#6a4fd4');
        self::assertStringContainsString('<i class="fa-solid fa-file-video"', $html);
        self::assertStringContainsString('style="color:#6a4fd4"', $html);
    }

    // renderIconHtml: Iconify SVG

    public function testRenderMdiIcon(): void
    {
        $html = $this->service->renderIconHtml('md-filmstrip');
        self::assertStringContainsString('<span class="file-icon file-icon-ic"', $html);
        self::assertStringContainsString('/ui/icons/iconify/mdi/filmstrip', $html);
    }

    public function testRenderSiIcon(): void
    {
        $html = $this->service->renderIconHtml('si-matroska');
        self::assertStringContainsString('/ui/icons/iconify/simple-icons/matroska', $html);
    }

    // renderIconHtml: sh- (selfh.st)

    public function testRenderShIcon(): void
    {
        $html = $this->service->renderIconHtml('sh-plex');
        self::assertStringContainsString('<img ', $html);
        self::assertStringContainsString('/ui/icons/selfhst/plex', $html);
    }

    // renderIconHtml: utf:

    public function testRenderUtfIcon(): void
    {
        $html = $this->service->renderIconHtml('utf:★');
        self::assertStringContainsString('utf-icon', $html);
        self::assertStringContainsString('★', $html);
    }

    // renderIconHtml: fallback

    public function testRenderEmptySpecReturnsFallback(): void
    {
        $html = $this->service->renderIconHtml('');
        self::assertStringContainsString('<i class="fa-solid fa-file"', $html);
    }

    public function testRenderUnknownPrefixReturnsFallback(): void
    {
        $html = $this->service->renderIconHtml('unknown-icon');
        self::assertStringContainsString('<i class="fa-solid fa-file"', $html);
    }

    // The spec grammar, and the markup it produces

    /**
     * Every icon spec is `prefix + name`, optionally `-#color`, and the whole grammar is
     * parsed with `substr` offsets counted by hand. A baseline found every one of those
     * offsets mutable. `substr($spec, 4)` for `utf:` could take 3 or 5, the color split
     * could read from one character either side of the `#`. And the markup they build
     * likewise. What that costs is a broken icon on every row of a column the user chose,
     * which reads as "the icon pack is down", not as a parse bug.
     *
     * The markup is asserted whole rather than by substring: it is the product here, it is
     * short, and a `Concat` shuffle inside a `style="…"` still parses as HTML.
     */
    #[DataProvider('iconSpecsAndTheirMarkup')]
    public function testEachIconSpecRendersItsOwnMarkup(string $spec, string $expected): void
    {
        self::assertSame($expected, $this->service->renderIconHtml($spec));
    }

    /** @return array<string, array{string, string}> */
    public static function iconSpecsAndTheirMarkup(): array
    {
        $iconify = static fn(string $prefix, string $name, string $background): string
            => '<span class="file-icon file-icon-ic"'
            . ' style="display:inline-block;width:14px;height:14px;' . $background
            . ';mask-image:url(/ui/icons/iconify/' . $prefix . '/' . $name . ')'
            . ';mask-size:contain"'
            . ' role="img" aria-label="' . $name . '"></span>';

        return [
            // The four spellings that all mean "no icon I know about".
            'the empty spec'      => ['', '<i class="fa-solid fa-file" aria-hidden="true"></i>'],
            'whitespace only'     => ['   ', '<i class="fa-solid fa-file" aria-hidden="true"></i>'],
            'an unknown prefix'   => ['zz-thing', '<i class="fa-solid fa-file" aria-hidden="true"></i>'],
            'a bare name'         => ['thing', '<i class="fa-solid fa-file" aria-hidden="true"></i>'],

            // Font Awesome: the class is the whole spec, and a color is a style, not a class.
            'font awesome'        => ['fa-film', '<i class="fa-solid fa-film" aria-hidden="true"></i>'],
            'font awesome with a color' => [
                'fa-film-#ff8800',
                '<i class="fa-solid fa-film" style="color:#ff8800" aria-hidden="true"></i>',
            ],
            'font awesome keeps interior dashes' => [
                'fa-file-audio',
                '<i class="fa-solid fa-file-audio" aria-hidden="true"></i>',
            ],
            'the LAST color marker splits' => [
                'fa-file-#-#abc',
                '<i class="fa-solid fa-file-#" style="color:#abc" aria-hidden="true"></i>',
            ],

            // utf: takes everything after the four-character prefix, verbatim.
            'a utf glyph'         => ['utf:♪', '<span class="utf-icon">♪</span>'],
            'a utf glyph of several characters' => ['utf:→→', '<span class="utf-icon">→→</span>'],
            'an empty utf glyph'  => ['utf:', '<span class="utf-icon"></span>'],

            // The five iconify prefixes each map to their own collection.
            'mdi'                 => ['md-movie', $iconify('mdi', 'movie', 'background-color:var(--text)')],
            'simple icons'        => ['si-plex', $iconify('simple-icons', 'plex', 'background-color:var(--text)')],
            'solar'               => ['so-play', $iconify('solar', 'play', 'background-color:var(--text)')],
            'tabler'              => ['ti-music', $iconify('tabler', 'music', 'background-color:var(--text)')],
            'phosphor'            => ['ph-film', $iconify('phosphor', 'film', 'background-color:var(--text)')],
            'an iconify color replaces the default' => [
                'md-movie-#0088ff',
                $iconify('mdi', 'movie', 'background-color:#0088ff'),
            ],
            'an empty iconify color keeps the default' => [
                'md-movie-#',
                $iconify('mdi', 'movie', 'background-color:var(--text)'),
            ],

            // selfh.st: an <img> without a color, a masked <span> with one.
            'selfhst without a color' => [
                'sh-sonarr',
                '<img src="/ui/icons/selfhst/sonarr" alt="sonarr"'
                . ' class="file-icon file-icon-sh" height="14" width="14" loading="lazy">',
            ],
            'selfhst with a color' => [
                'sh-sonarr-#00aaff',
                '<span class="file-icon file-icon-sh" style="display:inline-block;width:14px;height:14px;background-color:#00aaff'
                . ';mask-image:url(/ui/icons/selfhst/sonarr)'
                . ';mask-size:contain"'
                . ' role="img" aria-label="sonarr"></span>',
            ],
        ];
    }

    /**
     * A spec is trimmed before it is read: these come out of a settings text field, and a
     * stray space would send a perfectly good `fa-film` to the unknown-prefix fallback.
     */
    public function testASpecIsTrimmedBeforeItsPrefixIsRead(): void
    {
        self::assertSame(
            $this->service->renderIconHtml('fa-film'),
            $this->service->renderIconHtml("  fa-film \t"),
        );
    }

    /**
     * Every value interpolated into the markup is escaped. The name and the color reach
     * here from a settings field, and both land inside an attribute. An unescaped quote
     * there closes the attribute and everything after it is markup the user wrote.
     *
     * The property asserted is exactly that: the payload's own quote must not survive AS a
     * quote. `onerror=&quot;…` sitting inside an attribute value is inert text, so the
     * check is on the delimiter rather than on the word.
     */
    #[DataProvider('specsCarryingMarkup')]
    public function testAValueCarryingMarkupIsEscapedRatherThanRendered(string $spec): void
    {
        $html = $this->service->renderIconHtml($spec);

        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('" onerror="', $html, 'the payload closed its own attribute');
        self::assertStringContainsString('&quot;', $html, 'the payload quote must survive as an entity');
    }

    /**
     * A catalog name carrying markup is refused rather than escaped into an address.
     *
     * {@see \App\Web\Services\IconProxyUrls::isName()} admits the lowercase slug both
     * catalogs use, so a name like this addresses nothing and the fallback glyph is
     * rendered instead. That is one rule further back than escaping: the value never
     * reaches the markup, and it never reaches the proxy's upstream address either.
     */
    #[DataProvider('catalogNamesCarryingMarkup')]
    public function testACatalogNameCarryingMarkupRendersTheFallback(string $spec): void
    {
        self::assertSame(
            '<i class="fa-solid fa-file" aria-hidden="true"></i>',
            $this->service->renderIconHtml($spec),
        );
    }

    /** @return array<string, array{string}> */
    public static function catalogNamesCarryingMarkup(): array
    {
        return [
            'an iconify name' => ['md-x" onerror="alert(1)'],
            'a selfhst name'  => ['sh-x" onerror="alert(1)'],
            'a path segment'  => ['md-../../etc/passwd'],
            'an absolute url' => ['sh-https://example.test/x.png'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function specsCarryingMarkup(): array
    {
        return [
            'font awesome class'   => ['fa-x" onerror="alert(1)'],
            'font awesome color'  => ['fa-film-#fff" onerror="alert(1)'],
            'a utf glyph'          => ['utf:\"><script>alert(1)</script>'],
            'an iconify color'    => ['md-movie-#fff" onerror="alert(1)'],
            'a selfhst color'     => ['sh-sonarr-#fff" onerror="alert(1)'],
        ];
    }

    /**
     * The extension lookup lowercases AND trims. The map's keys are lowercase, and an
     * extension arrives from a filename by way of a config field where a stray space is
     * ordinary. Without the trim a real extension silently gets the fallback icon.
     */
    #[DataProvider('extensionSpellings')]
    public function testTheExtensionLookupIsTrimmedAndLowercased(string $extension): void
    {
        self::assertSame('fa-film', $this->service->resolveIconSpec($extension, ['mkv' => 'fa-film']));
    }

    /** @return array<string, array{string}> */
    public static function extensionSpellings(): array
    {
        return [
            'as stored'      => ['mkv'],
            'uppercased'     => ['MKV'],
            'mixed case'     => ['MkV'],
            'padded'         => ['  mkv  '],
            'padded and uppercased' => [" \tMKV\n"],
        ];
    }

}
