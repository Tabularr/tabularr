<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\FileIcon;
use PHPUnit\Framework\TestCase;

/** File icons preserve catalog names, colors and escaped glyph text. */
final class FileIconMutationTest extends TestCase
{
    /** Icon specs normalize whitespace and escape fallback glyphs. */
    public function testWhitespaceAndEmptySpecsUseTheExpectedGlyph(): void
    {
        self::assertSame('<i class="fa-solid fa-file" aria-hidden="true"></i>', FileIcon::html('   '));
        self::assertSame(FileIcon::html('fa-film'), FileIcon::html('  fa-film  '));
        self::assertSame('<span class="utf-icon">&lt;&amp;&quot;</span>', FileIcon::html('utf:<&"'));
    }

    /** Catalog icons retain their proxy URL and configured color. */
    public function testEveryCatalogPrefixUsesTheLocalProxyAndKeepsItsColor(): void
    {
        foreach (['md' => 'mdi', 'si' => 'simple-icons', 'so' => 'solar', 'ti' => 'tabler', 'ph' => 'phosphor'] as $prefix => $catalog) {
            $html = FileIcon::html($prefix . '-film-#123456');
            self::assertStringContainsString('/ui/icons/iconify/' . $catalog . '/film', $html);
            self::assertStringContainsString('123456', $html);
            self::assertStringNotContainsString('film-#', $html);
        }
        self::assertStringContainsString('/ui/icons/selfhst/plex', FileIcon::html('sh-plex'));
        self::assertSame(FileIcon::html(''), FileIcon::html('ti-../bad'));
        self::assertSame(FileIcon::html(''), FileIcon::html('unknown'));
    }
}
