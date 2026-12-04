<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\IconSpecRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins shared icon markup and the caller-owned fallback behavior. */
final class IconSpecRendererTest extends TestCase
{
    /** Both font prefixes and the catalog prefix use the expected HTML. */
    #[DataProvider('iconSpecs')]
    public function testSupportedSpecs(string $spec, string $expected): void
    {
        self::assertSame($expected, IconSpecRenderer::render($spec));
    }

    /** @return array<string, array{string, string}> */
    public static function iconSpecs(): array
    {
        return MediaRowPresenterTest::iconSpecs();
    }

    /** Unknown and empty specs preserve each caller's fallback. */
    public function testUnknownSpecsUseTheCallerFallback(): void
    {
        foreach (['', 'unknown', ' fa-film '] as $spec) {
            self::assertSame(IconSpecRenderer::PLAIN_FILE_ICON, IconSpecRenderer::render($spec));
            self::assertSame('', IconSpecRenderer::render($spec, unknownHtml: ''));
        }
    }

    /** Malformed catalog names use the file glyph before asking about availability. */
    public function testMalformedCatalogSpecsUseTheFileGlyph(): void
    {
        $calls = 0;
        foreach (['sh-../bad', 'ti-../bad'] as $spec) {
            self::assertSame(IconSpecRenderer::PLAIN_FILE_ICON, IconSpecRenderer::render(
                $spec,
                unknownHtml: '',
                catalogWillDraw: static function () use (&$calls): bool {
                    $calls++;
                    return false;
                },
            ));
        }
        self::assertSame(0, $calls);
    }

    /** Catalog availability can suppress a valid image or mask without a placeholder. */
    public function testCatalogAvailabilityPreservesTheCallerDecision(): void
    {
        $asked = [];
        $willDraw = static function (string $catalog, string $name) use (&$asked): bool {
            $asked[] = [$catalog, $name];
            return false;
        };
        self::assertSame('', IconSpecRenderer::render('sh-plex', catalogWillDraw: $willDraw));
        self::assertSame('', IconSpecRenderer::render('md-film-#ff0000', catalogWillDraw: $willDraw));
        self::assertSame([['selfhst', 'plex'], ['mdi', 'film']], $asked);
        self::assertStringContainsString('/ui/icons/selfhst/plex', IconSpecRenderer::render('sh-plex'));
    }

    /** Glyph text and flag titles remain escaped. */
    public function testUtfSpecsKeepTheirTextAndFlagTitle(): void
    {
        self::assertSame('<span class="utf-icon">&lt;</span>', IconSpecRenderer::render('utf:<'));
        self::assertStringContainsString('data-tooltip="English &amp; French"', IconSpecRenderer::render('utf:🇺🇸', 'English & French'));
    }
}
