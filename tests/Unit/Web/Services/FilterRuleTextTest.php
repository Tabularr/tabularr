<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Services\FilterRuleText;
use PHPUnit\Framework\TestCase;

/**
 * Holds the words of a filter rule, whole and in its parts.
 */
final class FilterRuleTextTest extends TestCase
{
    public function testARuleIsSaidInItsThreeParts(): void
    {
        $parts = FilterRuleText::parts(['source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['ASS', 'SSA']], new LibraryVocabulary(true));

        self::assertSame(['field' => 'Subtitle Format', 'operator' => '=', 'values' => ['ASS', 'SSA']], $parts);
    }

    public function testValuesTakeTheNamesTheBuilderShows(): void
    {
        self::assertSame(['Movie', 'Series'], FilterRuleText::parts(['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie', 'series']], new LibraryVocabulary(true))['values']);
        self::assertSame([], FilterRuleText::parts(['source' => 'video', 'field' => 'hdr_format', 'operator' => 'is_not_null', 'values' => []], new LibraryVocabulary(true))['values']);
    }

    /** A Yes or No field says Yes or No, as its value list in the builder does, and never 1 or 0. */
    public function testAYesOrNoValueIsSaidAsTheBuilderShowsIt(): void
    {
        self::assertSame(['No'], FilterRuleText::parts(['source' => 'text', 'field' => 'forced', 'operator' => 'eq', 'values' => ['0'], 'track' => 'same'], new LibraryVocabulary(true))['values']);
        self::assertSame('Subtitle Forced = “Yes”', FilterRuleText::describe(['source' => 'text', 'field' => 'forced', 'operator' => 'eq', 'values' => ['1']], new LibraryVocabulary(true)));
    }

    public function testATrackIsNamedInTheField(): void
    {
        self::assertSame('Video Same track Width', FilterRuleText::parts(['source' => 'video', 'field' => 'width', 'operator' => 'gte', 'values' => ['3840'], 'track' => 'same'], new LibraryVocabulary(true))['field']);
    }

    /** A rule on No track says so, and a Yes or No field's `≠` reads as the builder's operator list gives it. */
    public function testNoTrackIsNamedInTheField(): void
    {
        self::assertSame(
            'Subtitle No track Forced ≠ “Yes”',
            FilterRuleText::describe(['source' => 'text', 'field' => 'forced', 'operator' => 'neq', 'values' => ['1'], 'track' => 'none'], new LibraryVocabulary(true)),
        );
    }

    /**
     * Every source is named as the builder's source list names it, which is the catalog's label
     * unless `source-options.js` gives the list a name of its own, as it calls Text Subtitle. So a
     * summary under a rule never says a name the builder does not show, for every track kind.
     */
    public function testEverySourceIsNamedAsTheBuilderNamesIt(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/source-options.js');
        self::assertSame(1, preg_match('/const SOURCE_MENU_LABELS = \{(.*?)\};/s', $script, $block));
        preg_match_all('/^\s*(\w+): "([^"]+)",?$/m', $block[1] ?? '', $pairs, PREG_SET_ORDER);
        $menuNames = array_column($pairs, 2, 1);
        self::assertArrayHasKey('text', $menuNames);

        $checked = 0;
        foreach (MediaTableMetadata::filterBuilderCatalog() as $group) {
            $source = Cast::toString($group['group'] ?? '');
            $field = Cast::toString(Cast::toStringKeyedArray(Cast::toList($group['fields'] ?? null)[0] ?? null)['field'] ?? '');
            $expected = ($menuNames[$source] ?? Cast::toString($group['label'] ?? ''));
            if ($expected === '') {
                self::fail($source . ' has no name in the builder.');
            }
            self::assertStringStartsWith($expected, FilterRuleText::parts(['source' => $source, 'field' => $field, 'operator' => 'is_not_null'], new LibraryVocabulary(true))['field'], $source);
            // The builders call a subtitle track Subtitle, so no source, calculated ones included, says Text.
            self::assertDoesNotMatchRegularExpression('/\bText\b/', $expected, $source);
            $checked++;
        }
        self::assertGreaterThan(20, $checked);
    }

    /**
     * A rule is named as the builder names it on the library in view: a library with music says
     * Season / Disc, and one without says Season, in the source, the field, and the field a
     * comparison names.
     */
    public function testARuleTakesTheWordsOfTheLibrary(): void
    {
        $rule = ['source' => 'calc_volume', 'field' => 'avg_file_size', 'operator' => 'gt', 'values' => ['1'], 'compare_to' => ['source' => 'calc_title', 'field' => 'volume_count']];

        self::assertSame(
            ['Calc: Season / Disc Season / Disc Avg Size', '> Calc: Title Seasons / Discs'],
            array_values(array_slice(FilterRuleText::parts($rule, new LibraryVocabulary(true)), 0, 2)),
        );
        self::assertSame(
            ['Calc: Season Avg Size', '> Calc: Title Seasons'],
            array_values(array_slice(FilterRuleText::parts($rule, new LibraryVocabulary(false)), 0, 2)),
        );
        self::assertSame('Episode Number ≥ “3”', FilterRuleText::describe(['source' => 'entry', 'field' => 'number', 'operator' => 'gte', 'values' => ['3']], new LibraryVocabulary(false)));
    }

    public function testADateTakesTheDateWords(): void
    {
        self::assertSame('newer than or on', FilterRuleText::parts(['source' => 'file', 'field' => 'created_at', 'operator' => 'gte', 'values' => ['7 days ago']], new LibraryVocabulary(true))['operator']);
    }

    public function testEveryValueIsKeptInTheParts(): void
    {
        $values = ['a', 'b', 'c', 'd', 'e'];

        self::assertSame($values, FilterRuleText::parts(['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => $values], new LibraryVocabulary(true))['values']);
        self::assertStringEndsWith('“c”, 2 more', FilterRuleText::describe(['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => $values], new LibraryVocabulary(true)));
    }

    /** A preset card shows the parts, so a comparison names the other field and never its operator key. */
    public function testAComparisonOfTwoFieldsNamesTheOtherField(): void
    {
        $rule = ['source' => 'file', 'field' => 'file_size', 'operator' => 'percent_below_gte', 'values' => [], 'compare_to' => ['source' => 'calc_title', 'field' => 'avg_file_size'], 'percent' => '50'];

        self::assertSame(
            ['field' => 'File Size', 'operator' => 'at least 50% below Calc: Title Avg Size', 'values' => []],
            FilterRuleText::parts($rule, new LibraryVocabulary(true)),
        );
        self::assertSame('at least 25% above Calc: Title Avg Size', FilterRuleText::parts(['operator' => 'percent_above_gte', 'percent' => '25'] + $rule, new LibraryVocabulary(true))['operator']);
        self::assertSame('differs by more than 10% from Calc: Title Avg Size', FilterRuleText::parts(['operator' => 'percent_difference_gt', 'percent' => '10'] + $rule, new LibraryVocabulary(true))['operator']);
        self::assertSame('File Extension ≠ Container File Extension', FilterRuleText::describe(
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'neq', 'values' => [], 'compare_to' => ['source' => 'general', 'field' => 'file_extension']],
            new LibraryVocabulary(true),
        ));
    }
}
