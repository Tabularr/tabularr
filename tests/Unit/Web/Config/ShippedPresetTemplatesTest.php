<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Database\Migration\Steps\V145SameTrackRules;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\Core\Utils\TitleCase;
use App\Library\TitleTags\Models\TitleTag;
use App\MediaTable\Fields\FieldComparisonRuleValidator;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\NumberColumns;
use App\MediaTable\Fields\TrackPosition;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\BarForm;
use App\MediaTable\Presets\PresetLimits;
use App\MediaTable\Presets\StyleDisplay;
use App\MediaTable\Presets\StyleShape;
use App\Web\Query\FilterConditionBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds the templates shipped under `web/assets/templates/` to the same catalogs the
 * builders validate a user's own preset against.
 *
 * All three types are covered. Filter, column AND style. These files are not decoration: a
 * user imports one into their preset list and expects it to work. Nothing validated them
 * before, and every one of them had rotted. The filter and style templates named an operator
 * spelling the catalog never accepted (`">="` rather than `gte`) and a `video.codec_name`
 * field that does not exist, and both column templates listed `video.codec_name`,
 * `title.year`, `general.season_number` or `title.episode`.
 *
 * The failure is silent by construction: FilterConditionBuilder drops a rule it cannot
 * compile, UiPresetRepository drops a style rule the catalog does not know, and
 * sanitizeColumnKeys() drops an unknown key. So an imported filter template matched the
 * WHOLE library, an imported style template decorated nothing, and an imported column
 * template rendered short, with no error anywhere. Hence a test rather than a code comment.
 *
 * A shipped template that stops resolving is a bug in the template, not in the catalog:
 * renaming a column is allowed, leaving a template pointing at the old name is not.
 */
final class ShippedPresetTemplatesTest extends TestCase
{
    private const string TEMPLATES_DIR = __DIR__ . '/../../../../web/assets/templates';

    /** @return array<string, array{0: string, 1: array<mixed>}> */
    public static function filterTemplateProvider(): array
    {
        return self::templatesOfType('filter');
    }

    /** @return array<string, array{0: string, 1: array<mixed>}> */
    public static function fieldComparisonTemplateProvider(): array
    {
        return array_filter(self::filterTemplateProvider(), static function (array $entry): bool {
            foreach (self::filterRules($entry[1]) as $rule) {
                if (FieldComparisonRuleValidator::claimsComparison($rule)) {
                    return true;
                }
            }
            return false;
        });
    }

    /** @return array<string, array{0: string, 1: array<mixed>}> */
    public static function columnTemplateProvider(): array
    {
        return self::templatesOfType('column');
    }

    /** @return array<string, array{0: string, 1: array<mixed>}> */
    public static function styleTemplateProvider(): array
    {
        return self::templatesOfType('style');
    }

    /** @return array<string, array{0: string, 1: array<mixed>}> */
    public static function colorTemplateProvider(): array
    {
        return array_filter(
            self::styleTemplateProvider(),
            static fn(array $entry): bool => str_ends_with(Cast::toString($entry[1]['name'] ?? ''), ' Colors'),
        );
    }

    /** @return array<string, array{0: string, 1: array<mixed>}> */
    public static function allTemplateProvider(): array
    {
        return array_merge(
            self::filterTemplateProvider(),
            self::columnTemplateProvider(),
            self::styleTemplateProvider(),
        );
    }

    /** @param array<mixed> $template */
    #[DataProvider('allTemplateProvider')]
    public function testShippedTemplateHasSearchMetadata(string $file, array $template): void
    {
        foreach (['category', 'description'] as $field) {
            self::assertIsString($template[$field] ?? null, "{$file}: {$field} is required.");
            self::assertNotSame('', trim($template[$field]), "{$file}: {$field} is empty.");
        }
        self::assertIsArray($template['keywords'] ?? null, "{$file}: keywords is required.");
        self::assertTrue(array_is_list($template['keywords']), "{$file}: keywords must be a list.");
        self::assertNotEmpty($template['keywords'], "{$file}: searchable keywords are required.");
        foreach ($template['keywords'] as $keyword) {
            self::assertIsString($keyword, "{$file}: keyword must be text.");
            self::assertNotSame('', trim($keyword), "{$file}: keyword is empty.");
        }
    }

    /**
     * A preset copied from a template takes its description, so the description fits a preset's.
     *
     * @param array<mixed> $template
     */
    #[DataProvider('allTemplateProvider')]
    public function testShippedTemplateDescriptionFitsAPreset(string $file, array $template): void
    {
        self::assertLessThanOrEqual(PresetLimits::DESCRIPTION_LENGTH, mb_strlen(Cast::toString($template['description'] ?? '')), "{$file}: the description is longer than a preset's.");
    }

    /** @param array<mixed> $template */
    #[DataProvider('allTemplateProvider')]
    public function testShippedTemplateNameUsesTitleCase(string $file, array $template): void
    {
        $name = Cast::toString($template['name'] ?? '');
        self::assertNotSame('', $name, "{$file}: a template needs a name.");

        $words = preg_split('/[\s\/]+/u', $name);
        self::assertIsArray($words);
        foreach ($words as $word) {
            if (in_array($word, TitleCase::SMALL_WORDS, true)) {
                continue;
            }
            if (preg_match('/^x\d+/u', $word) === 1) {
                continue;
            }
            self::assertSame(0, preg_match('/^[a-z]/u', $word), "{$file}: '{$word}' starts lowercase in '{$name}'.");
        }
    }

    /**
     * A template names the service or the media manager role, never the Servarr adapter.
     * An imported template copies its name and labels into the user's preset list.
     *
     * @param array<mixed> $template
     */
    #[DataProvider('allTemplateProvider')]
    public function testShippedTemplateTextNamesNoAdapter(string $file, array $template): void
    {
        $texts = [$file, Cast::toString($template['name'] ?? '')];
        foreach (self::configEntries($template) as $entry) {
            $texts[] = Cast::toString($entry['label'] ?? '');
        }

        foreach ($texts as $text) {
            self::assertSame(0, preg_match('/servarr|\*arr/i', $text), "{$file}: '{$text}' names the adapter.");
        }
    }

    /**
     * Decoding happens here so a malformed file names itself in the failure. A provider
     * cannot assert, so anything unreadable is passed through as an empty array and the
     * test methods below fail on it by name.
     *
     * @return array<string, array{0: string, 1: array<mixed>}>
     */
    private static function templatesOfType(string $type): array
    {
        $files = glob(self::TEMPLATES_DIR . '/' . $type . '/*.json');
        if ($files === false || $files === []) {
            return ['<no ' . $type . ' templates found>' => ['<none>', []]];
        }

        $cases = [];
        foreach ($files as $file) {
            $decoded = json_decode((string) file_get_contents($file), true);
            $cases[basename($file)] = [basename($file), is_array($decoded) ? $decoded : []];
        }

        return $cases;
    }

    /**
     * A filter template's rules, which its `config` holds under `rules`.
     *
     * @param array<mixed> $template
     * @return list<array<string, mixed>>
     */
    private static function filterRules(array $template): array
    {
        $config = $template['config'] ?? null;

        return self::configEntries(['config' => is_array($config) ? ($config['rules'] ?? null) : null]);
    }

    /**
     * The template's `config` entries, keeping only the ones shaped like an object so the
     * assertions below read offsets off a known array rather than mixed.
     *
     * @param array<mixed> $template
     * @return list<array<string, mixed>>
     */
    private static function configEntries(array $template): array
    {
        $config = $template['config'] ?? null;
        if (!is_array($config)) {
            return [];
        }

        $entries = [];
        foreach ($config as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $properties = [];
            foreach ($entry as $key => $value) {
                if (is_string($key)) {
                    $properties[$key] = $value;
                }
            }
            $entries[] = $properties;
        }

        return $entries;
    }

    /**
     * A template that ties rules to one track says Same, so no shipped template leans on the
     * pooled meaning rules on any track had up to schema version 144.
     *
     * @param array<mixed> $template
     */
    #[DataProvider('filterTemplateProvider')]
    public function testShippedFilterTemplatesTieRulesWithSame(string $name, array $template): void
    {
        $rules = self::filterRules($template);

        self::assertSame($rules, V145SameTrackRules::tiePooledRules($rules), "{$name}: rules that share a track need track \"same\".");
    }

    /** @param array<mixed> $template */
    #[DataProvider('filterTemplateProvider')]
    public function testShippedFilterTemplateRulesResolveAgainstTheFilterCatalog(string $name, array $template): void
    {
        self::assertSame('filter', $template['preset_type'] ?? null, "{$name}: not a readable filter template.");

        $allowed = MediaTableMetadata::allowedFilterFields();
        $fields = MediaTableMetadata::filterFields();

        $config = $template['config'] ?? null;
        self::assertIsArray($config, "{$name}: template has no config.");
        self::assertSame(['rules', 'additional_files'], array_keys($config), "{$name}: a filter template holds its rules and its default Also Show mode.");
        self::assertSame(
            Cast::toString($config['additional_files']),
            AdditionalFiles::fromRequestValue(Cast::toString($config['additional_files']))->value,
            "{$name}: the default Also Show mode is not one the URL names.",
        );

        $rules = self::filterRules($template);
        self::assertNotEmpty($rules, "{$name}: a filter template with no rules matches the whole library.");

        foreach ($rules as $index => $rule) {
            $source = Cast::toString($rule['source'] ?? '');
            $field = Cast::toString($rule['field'] ?? '');
            $operator = Cast::toString($rule['operator'] ?? '');
            $where = "{$name} rule #{$index} ({$source}.{$field})";

            self::assertArrayHasKey($source, $allowed, "{$where}: unknown filter source.");
            self::assertContains($field, $allowed[$source], "{$where}: field is not in the filter catalog.");

            if (FieldComparisonRuleValidator::claimsComparison($rule)) {
                self::assertNull(FieldComparisonRuleValidator::error($rule), "{$where}: invalid comparison operands.");
                continue;
            }

            $declared = $fields[$source . '.' . $field]['operators'] ?? null;
            self::assertIsArray($declared, "{$where}: field declares no operators.");

            $operators = array_map(static fn(mixed $o): string => Cast::toString($o), $declared);
            self::assertContains(
                $operator,
                $operators,
                "{$where}: operator '{$operator}' is not offered for this field. Valid: " . implode(', ', $operators),
            );
        }
    }

    /** @param array<mixed> $template */
    #[DataProvider('fieldComparisonTemplateProvider')]
    public function testFieldComparisonTemplatesCompileEveryRule(string $name, array $template): void
    {
        $builder = new FilterConditionBuilder();
        foreach (self::filterRules($template) as $rule) {
            if (!FieldComparisonRuleValidator::claimsComparison($rule)) {
                continue;
            }
            $conditions = $builder->buildFilterConditions([$rule], new SqlPlaceholderAllocator());
            self::assertCount(1, $conditions, "{$name}: comparison is dropped during compilation.");
            self::assertNotSame('1 = 0', $conditions[0]->sql, "{$name}: comparison cannot resolve its expressions.");
        }
    }

    /** @param array<mixed> $template */
    #[DataProvider('columnTemplateProvider')]
    public function testShippedColumnTemplateKeysResolveAgainstTheColumnCatalog(string $name, array $template): void
    {
        self::assertSame('column', $template['preset_type'] ?? null, "{$name}: not a readable column template.");

        $columns = MediaColumnReferenceCatalog::columns();

        $entries = self::configEntries($template);
        self::assertNotEmpty($entries, "{$name}: a column template with no columns renders an empty table.");

        foreach ($entries as $index => $entry) {
            $key = Cast::toString($entry['key'] ?? '');
            self::assertArrayHasKey(
                $key,
                $columns,
                "{$name} column #{$index}: '{$key}' is not a catalog column — it is silently dropped on import.",
            );
        }
    }

    /**
     * A width the reader does not hold as stored becomes Auto on import, so every shipped
     * width is already in its one stored spelling.
     *
     * @param array<mixed> $template
     */
    #[DataProvider('columnTemplateProvider')]
    public function testShippedColumnTemplateWidthsAreStoredWidths(string $name, array $template): void
    {
        foreach (self::configEntries($template) as $index => $entry) {
            $width = Cast::toString($entry['width'] ?? 'auto');
            self::assertSame(
                $width,
                MediaColumnReferenceCatalog::normalizeWidth($width),
                "{$name} column #{$index}: '{$width}' is not a stored width.",
            );
        }
    }

    /**
     * The style templates carry the same rot the filter and column ones did, and hid it the
     * same way: {@see \App\MediaTable\Presets\StylePresetCheck::forImport()} drops
     * a rule whose field or operator the catalog does not know, so importing *4K Highlight*
     * (`">="` where the catalog wants `gte`) or *HEVC Badge* (a `video.codec_name` that does
     * not exist) produced a style preset that decorated nothing at all, with no error.
     *
     * Their shape differs from a filter template's. The rules live under `config.styles`
     * beside a `version`, not directly under `config`. Which is exactly why validating two
     * of the three template types left this one rotting.
     *
     * @param array<mixed> $template
     */
    #[DataProvider('styleTemplateProvider')]
    public function testShippedStyleTemplateRulesResolveAgainstTheFilterCatalog(string $name, array $template): void
    {
        self::assertSame('style', $template['preset_type'] ?? null, "{$name}: not a readable style template.");

        $allowed = MediaTableMetadata::allowedFilterFields();
        $fields = MediaTableMetadata::filterFields();

        $config = $template['config'] ?? null;
        self::assertIsArray($config, "{$name}: template has no config.");
        $styles = $config['styles'] ?? null;
        self::assertIsArray($styles, "{$name}: a style template must carry a config.styles list.");
        self::assertNotEmpty($styles, "{$name}: a style template with no rules decorates nothing.");

        foreach ($styles as $index => $style) {
            self::assertIsArray($style, "{$name} style #{$index}: not an object.");

            $operator = Cast::toString($style['operator'] ?? '');
            $columns = $style['columns'] ?? null;
            self::assertIsArray($columns, "{$name} style #{$index}: lists no columns.");
            self::assertNotSame([], $columns, "{$name} style #{$index}: lists no columns.");
            self::assertOnlyWhenRulesResolve("{$name} style #{$index}", $style['when'] ?? null);
            foreach ($columns as $column) {
                self::assertIsArray($column);
                $source = Cast::toString($column['source'] ?? '');
                $field = Cast::toString($column['field'] ?? '');
                $where = "{$name} style #{$index} ({$source}.{$field})";

                self::assertArrayHasKey($source, $allowed, "{$where}: unknown style source.");
                self::assertContains($field, $allowed[$source], "{$where}: field is not in the catalog.");

                $declared = $fields[$source . '.' . $field]['operators'] ?? null;
                self::assertIsArray($declared, "{$where}: field declares no operators.");

                $operators = array_map(static fn(mixed $o): string => Cast::toString($o), $declared);
                self::assertContains(
                    $operator,
                    $operators,
                    "{$where}: operator '{$operator}' is not offered for this field. Valid: " . implode(', ', $operators),
                );
            }
        }
    }

    /**
     * An Only When rule that does not resolve is dropped when the style compiles, so a style
     * whose rules are all dropped marks nothing and one that loses some marks too much.
     */
    private static function assertOnlyWhenRulesResolve(string $where, mixed $when): void
    {
        self::assertIsArray($when, "{$where}: the Only When list is missing.");
        foreach ($when as $index => $rule) {
            $rule = Cast::toStringKeyedArray($rule);
            $key = Cast::toString($rule['source'] ?? '') . '.' . Cast::toString($rule['field'] ?? '');
            $declared = MediaTableMetadata::filterFields()[$key]['operators'] ?? null;
            self::assertIsArray($declared, "{$where}: Only When rule #{$index} names no field ({$key}).");
            self::assertContains($rule['operator'] ?? null, $declared, "{$where}: Only When rule #{$index} ({$key}) takes no such operator.");
            self::assertContains($rule['connector'] ?? null, ['and', 'or'], "{$where}: Only When rule #{$index} has no connector.");
            self::assertSame($rule['track'] ?? null, TrackPosition::ofRule($rule), "{$where}: Only When rule #{$index} ({$key}) names a track its source does not have.");
        }
    }

    /** @param array<mixed> $template */
    #[DataProvider('colorTemplateProvider')]
    public function testColorTemplatesColorValuesWithoutRepeatingIcons(string $name, array $template): void
    {
        $config = $template['config'] ?? null;
        self::assertIsArray($config);
        $styles = $config['styles'] ?? [];
        self::assertIsArray($styles);
        foreach ($styles as $style) {
            self::assertIsArray($style);
            $decoration = $style['decoration'] ?? [];
            self::assertIsArray($decoration);
            self::assertSame('', $decoration['icon'] ?? null, "{$name}: colors should not add a repeated icon.");
            self::assertSame('', $decoration['iconColor'] ?? null, "{$name}: an absent icon needs no color.");
            $colors = Cast::toString($decoration['textColor'] ?? '') . Cast::toString($decoration['fillColor'] ?? '');
            self::assertNotSame('', $colors, "{$name}: the value needs a text color or a fill.");
        }
    }

    /**
     * A filled pill takes a palette fill with Automatic text and icon, so it reads in both themes.
     * tools/css-tone-contrast.mjs measures the Automatic text of every Soft and Solid palette fill
     * in every theme.
     *
     * @param array<mixed> $template
     */
    #[DataProvider('styleTemplateProvider')]
    public function testFilledStylesUseAPaletteFillWithAutomaticText(string $name, array $template): void
    {
        $config = $template['config'] ?? null;
        self::assertIsArray($config);
        $styles = $config['styles'] ?? [];
        self::assertIsArray($styles);
        foreach ($styles as $index => $style) {
            self::assertIsArray($style);
            $decoration = $style['decoration'] ?? [];
            self::assertIsArray($decoration);
            if (($decoration['fillColor'] ?? '') === '') {
                continue;
            }
            $where = "{$name} style #{$index}";
            self::assertContains($decoration['fillColor'], TitleTag::COLOR_TOKENS, "{$where}: a pill's fill is a palette color.");
            self::assertSame('', $decoration['textColor'] ?? null, "{$where}: a pill's text is Automatic.");
            self::assertSame('', $decoration['iconColor'] ?? null, "{$where}: a pill's icon is Automatic.");
            self::assertIsBool($decoration['fillSoft'] ?? null, "{$where}: a pill says whether it is Soft.");
        }
    }

    /** Solid is for a pill that marks a problem, and for 4K Highlight. Every other pill is Soft. */
    public function testSolidPillsMarkAProblem(): void
    {
        $solid = [];
        $filled = 0;
        foreach (self::styleTemplateProvider() as [, $template]) {
            // A pack repeats the styles of the templates listed here.
            if (($template['category'] ?? null) === 'Packs') {
                continue;
            }
            $config = is_array($template['config'] ?? null) ? $template['config'] : [];
            foreach (self::configEntries(['config' => $config['styles'] ?? null]) as $style) {
                $decoration = is_array($style['decoration'] ?? null) ? $style['decoration'] : [];
                if (($decoration['fillColor'] ?? '') === '') {
                    continue;
                }
                $filled++;
                if (($decoration['fillSoft'] ?? null) !== true) {
                    $solid[] = Cast::toString($template['name'] ?? '') . ' ' . Cast::toString($decoration['fillColor']);
                }
            }
        }

        self::assertGreaterThan(30, $filled);
        self::assertSame([
            '4K Highlight style-amber',
            'Parse State Colors style-red',
            'Plex Health Marks style-red',
            'Problem Marks style-red',
            'Problem Marks style-red',
            'Problem Marks style-rose',
            'Streamable Status style-red',
        ], $solid);
    }

    /**
     * The truncated-files template is the reason `extra` became searchable at all, so it
     * gets its own assertion rather than only the generic one above. The quotes around the
     * key are load-bearing: `"IsTruncated"` matches the JSON KEY, where a bare
     * `IsTruncated` would also match a value that merely mentioned it.
     */
    public function testTruncatedFilesTemplateSearchesTheGeneralExtraJsonForTheKey(): void
    {
        $path = self::TEMPLATES_DIR . '/filter/truncated-files.json';
        self::assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($decoded);

        $rules = self::filterRules($decoded);
        self::assertCount(1, $rules);

        self::assertSame('general', $rules[0]['source'] ?? null);
        self::assertSame('extra', $rules[0]['field'] ?? null);
        self::assertSame('contains', $rules[0]['operator'] ?? null);
        self::assertSame(['"IsTruncated"'], $rules[0]['values'] ?? null);
    }

    /**
     * Rating Stars stars every rating the catalog offers, so a rating column added later
     * fails here until the template covers it. Content Rating is a certification rather
     * than a score.
     */
    public function testRatingStarsCoversEveryRatingField(): void
    {
        $expected = [];
        foreach (MediaTableMetadata::allowedFilterFields() as $source => $fields) {
            foreach ($fields as $field) {
                if (str_starts_with((string) $field, 'rating_')) {
                    $expected[] = $source . '.' . $field;
                }
            }
        }

        $covered = [];
        foreach (self::styleRules('rating-stars.json') as $style) {
            $covered[] = Cast::toString($style['source'] ?? '') . '.' . Cast::toString($style['field'] ?? '');
            self::assertSame('is_not_null', $style['operator'] ?? null);
        }

        sort($expected);
        sort($covered);
        self::assertSame($expected, $covered);
    }

    /**
     * The stars take the gold's icon role by name, as the ratings in the media detail
     * sheet do, so the table and the panel share one gold in every theme. They run over the
     * whole range each rating has.
     */
    public function testRatingStarsUsesTheGoldIconToken(): void
    {
        $tokens = (string) file_get_contents(__DIR__ . '/../../../../web/assets/css/app/tokens.css');
        self::assertStringContainsString('--accent2-icon:', $tokens);

        foreach (self::styleRules('rating-stars.json') as $style) {
            $decoration = $style['decoration'] ?? null;
            self::assertIsArray($decoration);
            $display = StyleDisplay::fromDecoration($decoration);
            self::assertSame(StyleShape::Stars, $display->shape);
            self::assertSame('accent2-icon', $display->color);
            self::assertFalse($display->showNumber);
            self::assertSame(
                NumberColumns::knownRange(Cast::toString($style['source'] ?? ''), Cast::toString($style['field'] ?? '')),
                [$display->from, $display->to],
            );
        }
    }

    /**
     * A number with a bar behind it sits partly on the filled bar and partly on the empty track,
     * so it is written in the contrast color, which is black in the light theme and white in the
     * dark one. The row's own text color is a dark gray in the light theme, which reads more
     * weakly on the bar. tests/js/tabularr-default-colors.test.js measures the number on both parts.
     *
     * @param array<mixed> $template
     */
    #[DataProvider('styleTemplateProvider')]
    public function testANumberOnABarBehindItIsWrittenInTheContrastColor(string $name, array $template): void
    {
        $config = is_array($template['config'] ?? null) ? $template['config'] : [];
        foreach (is_array($config['styles'] ?? null) ? $config['styles'] : [] as $index => $style) {
            self::assertIsArray($style);
            $decoration = is_array($style['decoration'] ?? null) ? $style['decoration'] : [];
            $display = StyleDisplay::fromDecoration($decoration);
            if ($display->shape !== StyleShape::Bar || $display->form !== BarForm::Behind || !$display->showNumber) {
                continue;
            }
            self::assertSame('contrast', $decoration['textColor'] ?? null, "{$name} style #{$index}: the number on a bar behind it is written in the contrast color.");
        }
    }

    /**
     * Genre Mood Dots gives every genre column the same six moods, names each genre in one
     * mood only, and leaves Drama and the format genres plain.
     */
    public function testGenreMoodDotsGivesEveryGenreColumnTheSameMoods(): void
    {
        $sources = [];
        foreach (MediaTableMetadata::allowedFilterFields() as $source => $fields) {
            if (in_array('genres', $fields, true)) {
                $sources[] = $source;
            }
        }

        $moodsBySource = [];
        foreach (self::styleRules('genre-mood-dots.json') as $style) {
            self::assertSame('genres', $style['field'] ?? null);
            self::assertSame('eq', $style['operator'] ?? null);
            $values = $style['values'] ?? null;
            self::assertIsArray($values);
            $values = array_map(Cast::toString(...), $values);
            $decoration = $style['decoration'] ?? null;
            self::assertIsArray($decoration);
            $moodsBySource[Cast::toString($style['source'] ?? '')][Cast::toString($decoration['iconColor'] ?? '')] = $values;
        }

        sort($sources);
        $covered = array_keys($moodsBySource);
        sort($covered);
        self::assertSame($sources, $covered);

        $moods = $moodsBySource['title'];
        self::assertCount(6, $moods);
        $genres = array_merge(...array_values($moods));
        self::assertSame(array_unique($genres), $genres, 'A genre belongs to one mood only.');
        foreach (['Drama', 'Animation', 'Anime', 'Mini-Series', 'TV Movie', 'Short', 'Indie'] as $plain) {
            self::assertNotContains($plain, $genres);
        }
        foreach ($moodsBySource as $source => $sourceMoods) {
            self::assertSame($moods, $sourceMoods, "{$source} names other moods.");
        }
    }

    /**
     * The `config.styles` list of one shipped style template, one entry per column a style lists.
     *
     * @return list<array<string, mixed>>
     */
    private static function styleRules(string $file): array
    {
        $decoded = json_decode((string) file_get_contents(self::TEMPLATES_DIR . '/style/' . $file), true);
        self::assertIsArray($decoded);
        $config = $decoded['config'] ?? null;
        self::assertIsArray($config);

        $out = [];
        foreach (self::configEntries(['config' => $config['styles'] ?? null]) as $style) {
            foreach (Cast::toList($style['columns'] ?? null) as $column) {
                $out[] = Cast::toStringKeyedArray($column) + $style;
            }
        }

        return $out;
    }
}
