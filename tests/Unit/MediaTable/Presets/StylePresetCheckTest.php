<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Core\Utils\Cast;
use App\MediaTable\Presets\FilterValueChoices;
use App\MediaTable\Presets\PresetLimits;
use App\MediaTable\Presets\PresetNote;
use App\MediaTable\Presets\StylePresetCheck;
use App\MediaTable\Presets\UiPreset;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Covers {@see StylePresetCheck}: what a save refuses, an import leaves out, and the builder is told. */
final class StylePresetCheckTest extends TestCase
{
    use AssertsResults;

    private const array STYLE = ['id' => 's', 'columns' => [['source' => 'file', 'field' => 'file_size']], 'operator' => 'is_not_null', 'values' => [], 'when' => [], 'decoration' => []];

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function unusableParts(): array
    {
        $cases = [];
        foreach (['iconColor' => 'icon color', 'borderColor' => 'border color', 'fillColor' => 'fill color', 'textColor' => 'text color'] as $key => $name) {
            $cases[$name] = [['decoration' => [$key => '#f00;position:fixed']], 'Style 1: “#f00;position:fixed” is not a color.', 'Its ' . $name . ' was removed.'];
        }
        $display = static fn(array $entry): array => ['decoration' => ['display' => $entry + ['as' => 'bar']]];

        return $cases + [
            'icon' => [['decoration' => ['icon' => 'fa-star modal', 'iconOnly' => true]], 'Style 1: “fa-star modal” is not an icon.', 'Its icon was removed.'],
            'shape color' => [$display(['color' => 'red;}']), 'Style 1: “red;}” is not a color.', 'Its shape takes the default color.'],
            'scale color' => [$display(['scale' => ['style-red', 'x)', 'style-green']]), 'Style 1: “x)” is not a color.', 'The scale goes on without it.'],
            'scale of one' => [$display(['scale' => ['style-red']]), 'Style 1: A scale takes two or three colors.', 'The scale was removed.'],
            'scale of four' => [$display(['scale' => ['style-red', 'style-blue', 'style-green', 'style-teal']]), 'Style 1: A scale takes two or three colors.', 'The scale keeps the first three.'],
            'scale that is text' => [$display(['scale' => 'style-red']), 'Style 1: A scale takes two or three colors.', 'The scale was removed.'],
            'shape' => [$display(['as' => 'blob']), 'Style 1: “blob” is not a shape.', 'It shows the value in place of the shape.'],
            'bar form' => [$display(['form' => 'sideways']), 'Style 1: “sideways” is not a way to show a number.', 'It became “beside”.'],
            'what a scale colors' => [$display(['as' => 'value', 'scale' => ['red', 'blue'], 'on' => 'cell']), 'Style 1: “cell” is not a way to show a number.', 'It became “text”.'],
            'range' => [$display(['from' => str_repeat('1', 41)]), 'Style 1: From is longer than 40 characters.', 'From is blank.'],
            'display that is text' => [['decoration' => ['display' => 'bar']], 'Style 1: Its Show As is not one.', 'It shows the plain value.'],
            'unknown column' => [['columns' => [...self::STYLE['columns'], ['source' => 'file', 'field' => 'nope']]], 'Style 1: “file.nope” is not a column this version knows.', 'The column was left out.'],
            'nameless column' => [['columns' => [...self::STYLE['columns'], 'junk']], 'Style 1 has a column with no name.', 'The column was left out.'],
            'column of another kind' => [['columns' => [...self::STYLE['columns'], ['source' => 'title', 'field' => 'title_tags']]], 'Style 1: “title.title_tags” does not take the operator “is_not_null”.', 'The column was left out.'],
        ];
    }

    /** @param array<string, mixed> $part */
    #[DataProvider('unusableParts')]
    public function testASaveRefusesAndAnImportGoesOnWithout(array $part, string $problem, string $outcome): void
    {
        $config = ['styles' => [$part + self::STYLE]];
        $saved = StylePresetCheck::forSave($config);
        self::assertTrue($saved->isInvalidArgumentFailure());
        self::assertSame($problem, $saved->getMessage());

        $imported = self::assertSucceeded(StylePresetCheck::forImport($config));
        self::assertSame([$problem . ' ' . $outcome], PresetNote::sentences($imported['notes']));
        self::assertTrue(StylePresetCheck::forSave($imported['config'])->isSuccess(), 'What an import keeps can be saved.');

        $shown = StylePresetCheck::forBuilder($config);
        self::assertSame([$problem . ' ' . $outcome], PresetNote::sentences($shown['notes']));
        self::assertTrue(StylePresetCheck::forSave(['styles' => $shown['styles']])->isSuccess(), 'What the builder shows can be saved.');
    }

    /**
     * A column that cannot read a style's value refuses a save, and an import goes on without it. The
     * builder keeps it, so the value can be fixed.
     */
    public function testAColumnThatCannotReadTheValue(): void
    {
        $size = ['source' => 'file', 'field' => 'file_size'];
        $name = ['source' => 'file', 'field' => 'filename'];
        $config = ['styles' => [['columns' => [$size, $name], 'operator' => 'neq', 'values' => ['garbage']] + self::STYLE]];
        $problem = 'Style 1: “file.file_size” cannot read its value, because “garbage” is not a size.';
        self::assertSame($problem, StylePresetCheck::forSave($config)->getMessage());

        $imported = self::assertSucceeded(StylePresetCheck::forImport($config));
        self::assertSame([$problem . ' The column was left out.'], PresetNote::sentences($imported['notes']));
        self::assertSame([[$name]], array_column($imported['config']['styles'], 'columns'));

        $shown = StylePresetCheck::forBuilder($config);
        self::assertSame([[], [[$size, $name]]], [$shown['notes'], array_column($shown['styles'], 'columns')]);
    }

    public function testANameOfAStyleIsCheckedAgainstWhatIsHere(): void
    {
        $here = new FilterValueChoices(static fn(): array => ['video' => ['mkv']], ['movies' => 1]);
        $style = ['columns' => [['source' => 'file', 'field' => 'file_extension']], 'operator' => 'eq', 'values' => ['@nope']] + self::STYLE;
        self::assertSame('No style of this preset can be used. Style 1: “file.file_extension” cannot read its value, because “@nope” is not an extension group.', StylePresetCheck::forSave(['styles' => [$style]], $here)->getMessage());
        self::assertSucceeded(StylePresetCheck::forSave(['styles' => [$style]]));
        $when = ['source' => 'file', 'field' => 'library_id', 'operator' => 'neq', 'values' => ['Gone']];
        self::assertSame('No style of this preset can be used. Style 1, Only When: Rule 1: “file.library_id” cannot read its value, because “Gone” is not a library.', StylePresetCheck::forSave(['styles' => [['when' => [$when]] + self::STYLE]], $here)->getMessage());
    }

    /** @return array<string, array{mixed, string}> */
    public static function unusableStyles(): array
    {
        $rule = ['source' => 'file', 'field' => 'nope', 'operator' => 'eq', 'values' => ['x']];

        return [
            'not a style' => ['junk', 'Style 2 is not a style.'],
            'no column' => [['columns' => []] + ['values' => ['x']] + self::STYLE, 'Style 2 has no column to decorate.'],
            'a column that is text' => [['columns' => 'file.file_size'] + self::STYLE, 'Style 2 has no column to decorate.'],
            'an earlier version' => [['source' => 'file', 'field' => 'file_size', 'operator' => 'eq'], 'Style 2 has no column to decorate.'],
            'no value' => [['operator' => 'gt'] + self::STYLE, 'Style 2 has no value.'],
            'a value of nothing' => [['operator' => 'gt', 'values' => ['']] + self::STYLE, 'Style 2 has no value.'],
            'a disabled one with no value' => [['operator' => 'gt', 'enabled' => false] + self::STYLE, 'Style 2 has no value.'],
            'Only When with no value' => [['when' => [['field' => 'file_size', 'values' => []] + $rule]] + self::STYLE, 'Style 2, Only When: Rule 1: “file.file_size” has no value.'],
            'Only When on an unknown field' => [['when' => [$rule]] + self::STYLE, 'Style 2, Only When: Rule 1: “file.nope” is not a field this version knows.'],
            'Only When on an unknown comparison' => [['when' => [['field' => 'file_size', 'values' => [], 'compare_to' => ['source' => 'x', 'field' => 'y']] + $rule]] + self::STYLE, 'Style 2, Only When: Rule 1: Choose compatible comparison fields.'],
            'Only When that is text' => [['when' => 'x'] + self::STYLE, 'Style 2 has an Only When that cannot be read.'],
            'a decoration that is text' => [['decoration' => 'x'] + self::STYLE, 'Style 2 has a decoration that cannot be read.'],
            'values that are text' => [['values' => 'x'] + self::STYLE, 'Style 2 has values that are not a list of texts.'],
            'no track' => [['columns' => [['source' => 'audio', 'field' => 'format']], 'track' => 'frist'] + self::STYLE, 'Style 2: “frist” is not a track.'],
            'neither on nor off' => [['enabled' => 'yes'] + self::STYLE, 'Style 2 is neither turned on nor off.'],
            'too many columns' => [['columns' => array_fill(0, 201, ['source' => 'file', 'field' => 'file_size'])] + self::STYLE, 'Style 2 takes at most 200 columns and has 201.'],
            'too many values' => [['values' => array_fill(0, 201, 'x')] + self::STYLE, 'Style 2 takes at most 200 values and has 201.'],
        ];
    }

    /** A style whose condition is lost would mark more than it was written to, so all of it goes. */
    #[DataProvider('unusableStyles')]
    public function testAStyleThatCannotBeUsedIsLeftOutWhole(mixed $style, string $problem): void
    {
        $config = ['styles' => [self::STYLE, $style]];
        self::assertSame($problem, StylePresetCheck::forSave($config)->getMessage());

        $imported = self::assertSucceeded(StylePresetCheck::forImport($config));
        self::assertSame([$problem . ' The style was left out.'], PresetNote::sentences($imported['notes']));
        self::assertSame(['s'], array_column($imported['config']['styles'], 'id'));
    }

    public function testAPresetWithNothingLeftFails(): void
    {
        foreach (['forSave', 'forImport'] as $method) {
            self::assertSame(
                'No style of this preset can be used. Style 1: “new.thing” is not a column this version knows.',
                StylePresetCheck::$method(['styles' => [['columns' => [['source' => 'new', 'field' => 'thing']]] + self::STYLE]])->getMessage(),
            );
            $blank = ['id' => 'b', 'enabled' => true, 'columns' => [], 'operator' => 'eq', 'values' => [], 'when' => [], 'decoration' => ['icon' => '', 'fillColor' => '', 'fillSoft' => true]];
            self::assertSame('None of the styles has a column to decorate.', StylePresetCheck::$method(['styles' => [$blank, []]])->getMessage());
            self::assertSame('The preset has no list of styles.', StylePresetCheck::$method([])->getMessage());
            self::assertSame(['version' => UiPreset::STYLE_VERSION, 'styles' => []], $method === 'forSave'
                ? self::assertSucceeded(StylePresetCheck::forSave(['styles' => []]))
                : self::assertSucceeded(StylePresetCheck::forImport(['styles' => []]))['config']);
        }
    }

    /** The builder finds a style by its id, so a repeated one is given a new id. A refusal counts what it does not name. */
    public function testARepeatedIdIsNewAndARefusalCountsTheRest(): void
    {
        $styles = self::assertSucceeded(StylePresetCheck::forSave(['styles' => [self::STYLE, self::STYLE]]))['styles'];
        self::assertSame('s', $styles[0]['id']);
        self::assertNotSame('s', $styles[1]['id']);

        $bad = ['decoration' => ['icon' => 'x']] + self::STYLE;
        self::assertStringEndsWith(' 2 more problems were found.', StylePresetCheck::forSave(['styles' => array_fill(0, 5, $bad)])->getMessage());
    }

    public function testTheNumberOfStylesIsLimited(): void
    {
        self::assertTrue(StylePresetCheck::forSave(['styles' => array_fill(0, PresetLimits::STYLES, self::STYLE)])->isSuccess());
        self::assertSame('A preset takes at most 500 styles. This one has 3,000.', StylePresetCheck::forImport(['styles' => array_fill(0, 3000, self::STYLE)])->getMessage());
    }

    /** A stored preset keeps every style, with its rules as they were, and what was changed is counted. */
    public function testTheBuilderIsGivenEveryStoredStyle(): void
    {
        $when = [['source' => 'file', 'field' => 'nope', 'operator' => 'eq', 'values' => ['x']]];
        $shown = StylePresetCheck::forBuilder(['version' => 2, 'styles' => [
            ['when' => $when, 'decoration' => ['icon' => 'utf:AB', 'fillSoft' => true]] + self::STYLE,
            ['columns' => [['source' => 'new', 'field' => 'thing']]] + self::STYLE,
        ]]);

        self::assertCount(2, $shown['styles']);
        self::assertIsArray($shown['styles'][0]);
        self::assertSame($when, $shown['styles'][0]['when']);
        self::assertSame('', Cast::toString(is_array($shown['styles'][0]['decoration']) ? $shown['styles'][0]['decoration']['icon'] : null));
        self::assertIsArray($shown['styles'][1]);
        self::assertSame([], $shown['styles'][1]['columns']);
        self::assertCount(2, $shown['notes']);

        $many = StylePresetCheck::forBuilder(['styles' => array_fill(0, 14, ['decoration' => ['icon' => 'x']] + self::STYLE)]);
        $sentences = PresetNote::sentences($many['notes']);
        self::assertCount(11, $sentences);
        self::assertSame('4 more parts were changed.', $sentences[10]);
    }

    /** A message quotes a part's text without the characters that do not show, and not all of it. */
    public function testAQuoteIsShortAndVisible(): void
    {
        self::assertSame('“ab”', PresetNote::quote("a\u{202E}b"));
        self::assertSame('“' . str_repeat('x', 40) . '…”', PresetNote::quote(str_repeat('x', 5000)));
        self::assertSame('“a?”', PresetNote::quote("a\xFF"));
        self::assertSame("“a\u{0335}\u{0335}\u{0335}”", PresetNote::quote('a' . str_repeat("\u{0335}", 150)));
    }

    public function testTheBuilderReadsAStoredPresetThroughTheCheck(): void
    {
        $row = ['id' => 4, 'kind' => 'style', 'name' => 'Old', 'is_system' => 0, 'is_hidden' => 0, 'created_at' => '', 'updated_at' => ''];
        $json = static fn(array $decoration): array => self::assertSucceeded(UiPreset::fromRow($row + ['config_json' => json_encode(['styles' => [['decoration' => $decoration] + self::STYLE]], JSON_THROW_ON_ERROR)]))->jsonSerialize();

        $changed = $json(['textColor' => '#fff"><a href="/x">']);
        self::assertIsArray($changed['styles']);
        self::assertStringNotContainsString('href', json_encode($changed['styles'], JSON_THROW_ON_ERROR));
        self::assertSame(['Style 1: “#fff"><a href="/x">” is not a color. Its text color was removed.'], $changed['notes']);
        self::assertArrayNotHasKey('notes', $json(['textColor' => '#fff']));
    }
}
