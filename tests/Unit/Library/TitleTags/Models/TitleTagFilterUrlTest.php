<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Models;

use App\Library\TitleTags\Models\TitleTag;
use PHPUnit\Framework\TestCase;

/**
 * The one href builder for "show this tag".
 *
 * Three surfaces link here and all three mean the same thing. They are the
 * detail-panel chip lane, the media table's Tags column and the catalog's "Open in
 * Media Table". What the URL says is the contract:
 *
 *  - the rule is keyed by `tag_key`, the identity that survives a rename;
 *  - the preset and the library scope are named rather than omitted, because under
 *    a remembered "4K only" preset a bare `temp_filters` link shows a populated tag
 *    as empty, which is what the explicit `__none__` prevents;
 *  - path and text search stay out, because the temporary-filter apply clears both
 *    and a folder in the URL would AND with the rule.
 *
 * The path bar's Tags list keeps what the tab holds, so it builds its hrefs through
 * {@see \App\Web\Presenters\JumpLinks} instead.
 */
final class TitleTagFilterUrlTest extends TestCase
{
    /** @return array<int|string, mixed> The query parameters of a built URL. */
    private static function params(string $url): array
    {
        self::assertStringStartsWith('/media?', $url);
        parse_str(substr($url, strlen('/media?')), $params);

        return $params;
    }

    /** @return array<int|string, mixed> The single decoded rule a URL carries. */
    private static function rule(string $url): array
    {
        $raw = self::params($url)['temp_filters'] ?? null;
        self::assertIsString($raw);
        $rules = json_decode($raw, true);
        self::assertIsArray($rules);
        self::assertCount(1, $rules);
        self::assertIsArray($rules[0]);

        return $rules[0];
    }

    public function testTheRuleIsKeyedByTagKey(): void
    {
        $rule = self::rule(TitleTag::filterUrl('added_by_pmm_anime'));

        self::assertSame('title', $rule['source']);
        self::assertSame('title_tags', $rule['field']);
        self::assertSame('has_any', $rule['operator']);
        self::assertSame(['added_by_pmm_anime'], $rule['values']);
        self::assertTrue($rule['enabled']);
    }

    public function testTheCleanUrlNamesTheShowAllPresetAndEveryLibrary(): void
    {
        $params = self::params(TitleTag::filterUrl('anime'));

        self::assertSame('__none__', $params['filter_preset_id'] ?? null);
        self::assertSame('__all__', $params['library_ids'] ?? null);
    }

    public function testTheCleanUrlCarriesNoFolderAndNoSearch(): void
    {
        $params = self::params(TitleTag::filterUrl('anime'));

        self::assertArrayNotHasKey('path', $params);
        self::assertArrayNotHasKey('q', $params);
    }

    /**
     * A tag key is user-supplied text. It reaches the URL through rawurlencode and the
     * rule payload through the four JSON_HEX_* flags, so neither a separator nor a
     * script-closing sequence can escape into the page that renders the href.
     */
    public function testAnAwkwardTagKeySurvivesTheRoundTrip(): void
    {
        $key = 'a&b=c #x </script> "q"';

        $rule = self::rule(TitleTag::filterUrl($key));

        self::assertSame([$key], $rule['values']);
        self::assertStringNotContainsString('</script>', TitleTag::filterUrl($key));
    }
}
