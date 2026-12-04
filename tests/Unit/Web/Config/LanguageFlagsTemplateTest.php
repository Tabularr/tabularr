<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\UiPreset;
use App\Web\Presenters\FlagIcon;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * Holds the Language Flags template to every language and country column of every source, so
 * a source that gains one fails here until the template lists it.
 */
final class LanguageFlagsTemplateTest extends TestCase
{
    private const string LANGUAGE_FLAG = 'auto:language-flag';
    private const string COUNTRY_FLAG = 'auto:country-flag';

    public function testTheLanguageStyleListsEveryLanguageColumn(): void
    {
        $columns = self::catalogColumns('/^(.+_)?languages?(_code|_normalized)?$/');
        self::assertGreaterThanOrEqual(16, count($columns));
        self::assertContains('audio.language', $columns);

        self::assertSame($columns, self::templateColumns(self::LANGUAGE_FLAG));
    }

    public function testTheCountryStyleListsEveryCountryColumn(): void
    {
        $columns = self::catalogColumns('/^(.+_)?countr(y|ies)$/');
        self::assertGreaterThanOrEqual(3, count($columns));

        self::assertSame($columns, self::templateColumns(self::COUNTRY_FLAG));
    }

    public function testTheTemplateIsTwoStyles(): void
    {
        self::assertSame([self::LANGUAGE_FLAG, self::COUNTRY_FLAG], array_map(
            static fn(array $style): string => Cast::toString(Cast::toStringKeyedArray($style['decoration'] ?? null)['icon'] ?? ''),
            self::styles(),
        ));
        self::assertSame(['is_not_null', 'is_not_null'], array_column(self::styles(), 'operator'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function renderedValues(): iterable
    {
        yield 'an English name' => ['title.original_language', 'Filipino', '🇵🇭'];
        yield 'a media manager name' => ['mediamanager_title.metadata_language', 'Japanese', '🇯🇵'];
        yield 'a track tag' => ['audio.language', 'pt-BR', '🇧🇷'];
        yield 'a track code' => ['text.language', 'dut', '🇳🇱'];
        yield 'a regional track tag' => ['text.language', 'nl-BE', '🇧🇪'];
        yield 'a video tag' => ['video.language', 'es-419', '🇲🇽'];
        yield 'a normalized code' => ['audio.language_normalized', 'TL', '🇵🇭'];
        yield 'a list entry' => ['mediamanager_file.languages', 'French', '🇫🇷'];
        yield 'a provider code' => ['themoviedb_title.original_language_code', 'ko', '🇰🇷'];
        yield 'a provider name' => ['thetvdb_title.original_language', 'Cantonese', '🇨🇳'];
        yield 'a merged country' => ['title.countries', 'PH', '🇵🇭'];
        yield 'an origin country' => ['thetvdb_title.origin_countries', 'GB', '🇬🇧'];
        yield 'a release country' => ['music.release_country', 'DE', '🇩🇪'];
    }

    #[DataProvider('renderedValues')]
    public function testAValueDrawsOneVendoredFlag(string $column, string $value, string $glyph): void
    {
        $decoration = self::evaluator()->evaluate($column, $value);
        self::assertNotNull($decoration);
        self::assertSame('utf:' . $glyph, $decoration->icon);
        $html = FlagIcon::renderFlagImg($decoration->icon, $value);
        self::assertNotNull($html);
        self::assertSame(1, substr_count($html, '<img '));
        $asset = implode('-', FlagIcon::glyphToCodepoints($glyph)) . '.svg';
        self::assertStringContainsString('/assets/flags/' . $asset, $html);
        self::assertFileExists(__DIR__ . '/../../../../web/assets/flags/' . $asset);
    }

    public function testAValueWithoutAFlagIsLeftPlain(): void
    {
        foreach (['und', 'zxx', '-', ''] as $value) {
            self::assertNull(self::evaluator()->evaluate('audio.language', $value), $value);
        }
        self::assertNull(self::evaluator()->evaluate('music.release_country', 'XW'));
    }

    private static function evaluator(): StyleEvaluator
    {
        $preset = new UiPreset(1, 'style', 'Language Flags', false, false, ['version' => 2, 'styles' => self::styles()], '', '');

        return new StyleEvaluator([$preset], new MediaServerGroupVisibility(StubConnectionRegistry::withTypes('sonarr', 'thetvdb', 'themoviedb')->providers()));
    }

    /**
     * The catalog's columns whose field name matches, sorted. A calculated column counts
     * languages rather than naming one.
     *
     * @return list<string>
     */
    private static function catalogColumns(string $pattern): array
    {
        $columns = [];
        foreach (MediaTableMetadata::allowedFilterFields() as $source => $fields) {
            foreach ($fields as $field) {
                if (!str_starts_with($source, 'calc_') && preg_match($pattern, (string) $field) === 1) {
                    $columns[] = $source . '.' . $field;
                }
            }
        }
        sort($columns);

        return $columns;
    }

    /** @return list<string> */
    private static function templateColumns(string $icon): array
    {
        $columns = [];
        foreach (self::styles() as $style) {
            if ((Cast::toStringKeyedArray($style['decoration'] ?? null)['icon'] ?? null) !== $icon) {
                continue;
            }
            foreach (Cast::toList($style['columns'] ?? null) as $column) {
                $column = Cast::toStringKeyedArray($column);
                $columns[] = Cast::toString($column['source'] ?? '') . '.' . Cast::toString($column['field'] ?? '');
            }
        }
        sort($columns);

        return $columns;
    }

    /** @return list<array<string, mixed>> */
    private static function styles(): array
    {
        $template = Json::decodeArrayOrEmpty((string) file_get_contents(__DIR__ . '/../../../../web/assets/templates/style/language-flags.json'));
        $styles = [];
        foreach (Cast::toList(Cast::toStringKeyedArray($template['config'] ?? null)['styles'] ?? null) as $style) {
            $styles[] = Cast::toStringKeyedArray($style);
        }
        self::assertNotSame([], $styles);

        return $styles;
    }
}
