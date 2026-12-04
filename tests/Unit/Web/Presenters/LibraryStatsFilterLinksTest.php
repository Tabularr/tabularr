<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\LibraryStatsFilterLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LibraryStatsFilterLinksTest extends TestCase
{
    /**
     * @param array<string, string>|null $expected
     */
    #[DataProvider('dimensionProvider')]
    public function testMapsADimensionOntoItsFilterTarget(string $dimension, ?array $expected): void
    {
        self::assertSame($expected, LibraryStatsFilterLinks::forDimension($dimension));
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>|null}>
     */
    public static function dimensionProvider(): array
    {
        return [
            'track language keeps the raw code key' => [
                'audio.languages',
                ['source' => 'audio', 'field' => 'language_normalized', 'value_key' => 'language_code'],
            ],
            'title column reads the row value' => [
                'title.studios',
                ['source' => 'title', 'field' => 'studio', 'value_key' => 'value'],
            ],
            'label is the value' => ['video.resolutions', ['source' => 'video', 'field' => 'resolution']],
            'every file-type category shares one filter' => [
                'files.extensions.video',
                ['source' => 'file', 'field' => 'file_extension'],
            ],
            'service kind keeps its raw value key' => [
                'audio.service_kinds',
                ['source' => 'audio', 'field' => 'service_kind', 'value_key' => 'value'],
            ],
            'media type has no filter field' => ['title.kinds', null],
            'unknown dimension' => ['video.not_a_column', null],
        ];
    }

    /**
     * The 'und' bucket holds tracks whose language is NULL as well as ones
     * literally tagged "und", so it can only be expressed as an OR-group.
     */
    public function testUndefinedLanguageBecomesAnOrGroupWithIsNull(): void
    {
        $filter = LibraryStatsFilterLinks::forDimension('text.languages');
        self::assertNotNull($filter);

        self::assertSame(
            [
                ['source' => 'text', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['und'], 'connector' => 'or'],
                ['source' => 'text', 'field' => 'language_normalized', 'operator' => 'is_null', 'values' => []],
            ],
            LibraryStatsFilterLinks::rulesForValue($filter, 'und'),
        );

        self::assertSame(
            [['source' => 'text', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['EN']]],
            LibraryStatsFilterLinks::rulesForValue($filter, 'EN'),
        );
        self::assertNull(LibraryStatsFilterLinks::rulesForValue($filter, '   '));
    }

    public function testRowRulesReadTheValueKeyNotTheLabel(): void
    {
        $filter = LibraryStatsFilterLinks::forDimension('audio.languages');
        self::assertNotNull($filter);

        // The label is the friendly name; the filter's currency is the code beside it.
        self::assertSame(
            [['source' => 'audio', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['JA']]],
            LibraryStatsFilterLinks::rulesForRow(
                $filter,
                ['language' => 'Japanese', 'language_code' => 'JA', 'count' => 3],
                'language',
            ),
        );

        // A payload cached before language_code existed renders unlinked.
        self::assertNull(LibraryStatsFilterLinks::rulesForRow(
            $filter,
            ['language' => 'Japanese', 'count' => 3],
            'language',
        ));
    }

    public function testRowRulesTranslateAPresenceLabelThroughItsValueMap(): void
    {
        $filter = [
            'source'    => 'file',
            'field'     => 'media_manager_state',
            'value_map' => ['Servarr linked' => 'linked', 'Servarr missing' => 'missing'],
        ];

        self::assertSame(
            [['source' => 'file', 'field' => 'media_manager_state', 'operator' => 'eq', 'values' => ['linked']]],
            LibraryStatsFilterLinks::rulesForRow($filter, ['label' => 'Servarr linked'], 'label'),
        );

        // A label the map does not cover must not fall through to a raw `eq`.
        self::assertNull(LibraryStatsFilterLinks::rulesForRow($filter, ['label' => 'Something else'], 'label'));
    }

    public function testServiceKindRowsTargetTheirExactSourceColumns(): void
    {
        $filter = LibraryStatsFilterLinks::forDimension('audio.service_kinds');
        self::assertNotNull($filter);

        self::assertSame(
            [['source' => 'audio', 'field' => 'service_kind', 'operator' => 'contains_token', 'values' => ['CM']]],
            LibraryStatsFilterLinks::rulesForRow($filter, ['label' => 'Complete Main', 'value' => 'CM'], 'label'),
        );
        self::assertSame(
            [['source' => 'audio', 'field' => 'default', 'operator' => 'eq', 'values' => ['1']]],
            LibraryStatsFilterLinks::rulesForValue($filter, '__default__'),
        );
        self::assertSame(
            [['source' => 'audio', 'field' => 'forced', 'operator' => 'eq', 'values' => ['1']]],
            LibraryStatsFilterLinks::rulesForValue($filter, '__forced__'),
        );
    }

    public function testHrefResetsThePresetAndKeepsTheLibraryScope(): void
    {
        $rules = [['source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['AAC']]];

        $scoped = LibraryStatsFilterLinks::href($rules, 7);
        self::assertStringStartsWith('/media?', $scoped);
        self::assertStringContainsString('filter_preset_id=__none__', $scoped);
        self::assertStringContainsString('library_ids=7', $scoped);

        $queryString = parse_url($scoped, PHP_URL_QUERY);
        self::assertIsString($queryString);
        $query = [];
        parse_str($queryString, $query);
        $encodedRules = $query['temp_filters'] ?? null;
        self::assertIsString($encodedRules);
        self::assertSame($rules, json_decode($encodedRules, true));

        // All-libraries scope carries no library filter at all.
        self::assertStringNotContainsString('library_ids', LibraryStatsFilterLinks::href($rules, null));
    }
}
