<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use PHPUnit\Framework\TestCase;

/**
 * The style-preset-select partial, a multi-select combobox.
 */
final class StylePresetSelectTest extends TestCase
{
    private const string PARTIAL = __DIR__ . '/../../../../../src/Web/Views/partials/style-preset-select.php';

    /**
     * @param array<mixed> $stylePresets
     * @param list<string> $activeStylePresetIds
     * @return array{config: array{options: list<array{value: string, label: string, optClass: string}>, value: list<string>, multiSelect: bool, checkmark: bool, clearValue: string, separators: list<string>, footerButton: array{label: string, icon: string, action: string}, icon: string, title: string, className: string}, html: string}
     */
    private function renderPartial(array $stylePresets = [], array $activeStylePresetIds = []): array
    {
        $render = static function (array $stylePresets, array $activeStylePresetIds): string {
            ob_start();
            include self::PARTIAL;
            return ob_get_clean() ?: '';
        };

        $html = $render($stylePresets, $activeStylePresetIds);

        $config = [];
        if (preg_match('/data-combo="([^"]*)"/', $html, $m)) {
            /** @var array<string, mixed>|null $decoded */
            $decoded = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);
            if (is_array($decoded)) {
                /** @var array{options: list<array{value: string, label: string, optClass: string}>, value: list<string>, multiSelect: bool, checkmark: bool, clearValue: string, separators: list<string>, footerButton: array{label: string, icon: string, action: string}, icon: string, title: string, className: string} $config */
                $config = $decoded;
            }
        }

        // @phpstan-ignore-next-line (regex always matches in tests; empty fallback never reached)
        return ['config' => $config, 'html' => $html];
    }

    public function testRendersWithNoneAsDefaultWhenNoActiveIds(): void
    {
        $result = $this->renderPartial();

        $this->assertSame([], $result['config']['value']);
        $this->assertCount(2, $result['config']['options'], 'All Styles + None sentinels when no presets');
        $this->assertSame('__all__', $result['config']['options'][0]['value']);
        $this->assertSame('All Styles', $result['config']['options'][0]['label']);
    }

    /** A hidden style in use stays on the menu, outside All Styles, and any other hidden one leaves it. */
    public function testAHiddenPresetIsListedOnlyWhileItIsActive(): void
    {
        $presets = [
            ['id' => '10', 'name' => 'Style A'],
            ['id' => '20', 'name' => 'Style B', 'is_hidden' => true],
            ['id' => '30', 'name' => 'Style C', 'is_hidden' => true],
        ];

        $options = $this->renderPartial($presets, ['30'])['config']['options'];

        $this->assertSame(['__all__', '__none__', '10', '30'], array_column($options, 'value'));
        $this->assertSame([3 => true], array_filter(array_map(static fn(array $option): bool => ($option['outsideAll'] ?? false) === true, $options)));
        $this->assertSame(['30' => 'Hidden'], array_column($options, 'badge', 'value'));
        $this->assertSame(['__all__', '__none__', '10'], array_column($this->renderPartial($presets, ['__all__'])['config']['options'], 'value'));
    }

    public function testMultiSelectAndCheckmarkAreTrue(): void
    {
        $result = $this->renderPartial();

        $this->assertTrue($result['config']['multiSelect']);
        $this->assertTrue($result['config']['checkmark']);
    }

    public function testClearValueIsNoneSentinel(): void
    {
        $result = $this->renderPartial();

        $this->assertSame('__none__', $result['config']['clearValue']);
    }

    public function testActiveIdsArePassedAsValue(): void
    {
        $presets = [
            ['id' => '10', 'name' => 'Style A'],
            ['id' => '20', 'name' => 'Style B'],
            ['id' => '30', 'name' => 'Style C'],
        ];

        $result = $this->renderPartial($presets, ['10', '30']);

        $this->assertSame(['10', '30'], $result['config']['value']);
    }

    public function testOptionsAreSortedByName(): void
    {
        $presets = [
            ['id' => '3', 'name' => 'Zebra'],
            ['id' => '1', 'name' => 'Alpha'],
            ['id' => '4', 'name' => 'Beta'],
        ];

        $result = $this->renderPartial($presets, ['1']);

        $labels = array_column($result['config']['options'], 'label');
        $this->assertSame('All Styles', $labels[0]);
        $this->assertSame('None', $labels[1]);
        $this->assertSame('Alpha', $labels[2]);
        $this->assertSame('Beta', $labels[3]);
        $this->assertSame('Zebra', $labels[4]);
        $this->assertCount(5, $result['config']['options']);
    }

    public function testHiddenInputContainsCommaSeparatedIds(): void
    {
        $result = $this->renderPartial([['id' => '10', 'name' => 'A']], ['10']);

        $this->assertStringContainsString('name="style_preset_ids"', $result['html']);
        $this->assertStringContainsString('value="10"', $result['html']);
        $this->assertStringContainsString('id="style-preset-ids"', $result['html']);
    }

    public function testHiddenInputEmptyWhenNoActiveIds(): void
    {
        $result = $this->renderPartial();

        $this->assertStringContainsString('name="style_preset_ids"', $result['html']);
        $this->assertStringContainsString('value=""', $result['html']);
    }

    public function testHiddenInputMultipleIdsCommaSeparated(): void
    {
        $result = $this->renderPartial(
            [['id' => '1', 'name' => 'A'], ['id' => '2', 'name' => 'B']],
            ['1', '2'],
        );

        $this->assertStringContainsString('value="1,2"', $result['html']);
    }

    public function testFooterButtonConfig(): void
    {
        $result = $this->renderPartial();

        $this->assertSame('Edit Style Presets…', $result['config']['footerButton']['label']);
        $this->assertSame('fa-solid fa-sliders', $result['config']['footerButton']['icon']);
        $this->assertSame('builder.open-style-from-select', $result['config']['footerButton']['action']);
    }

    public function testSeparatorsIncludeNoneValue(): void
    {
        $result = $this->renderPartial();

        $this->assertContains('__none__', $result['config']['separators']);
    }

    public function testIconAndTitle(): void
    {
        $result = $this->renderPartial();

        $this->assertSame('fa-solid fa-paintbrush', $result['config']['icon']);
        $this->assertSame('Styles', $result['config']['title']);
    }

    public function testFlatClassName(): void
    {
        $result = $this->renderPartial();

        $this->assertStringContainsString('combobox--flat', $result['config']['className']);
    }

    public function testSkipsPresetsWithEmptyId(): void
    {
        $presets = [
            ['id' => '', 'name' => 'Empty'],
            ['id' => '0', 'name' => 'Zero'],
            ['id' => '42', 'name' => 'Valid'],
        ];

        $result = $this->renderPartial($presets);

        $values = array_column($result['config']['options'], 'value');
        $this->assertContains('0', $values);
        $this->assertContains('42', $values);
        $this->assertNotContains('', $values);
    }

    public function testHandlesObjectPresets(): void
    {
        $preset = new class {
            public int $id = 7;
            public string $name = 'Object Style';
        };

        $result = $this->renderPartial([$preset], ['7']);

        $this->assertCount(3, $result['config']['options']);
        $this->assertSame('7', $result['config']['options'][2]['value']);
        $this->assertSame('Object Style', $result['config']['options'][2]['label']);
    }

    /** A preset's description is the second line of its option, and a preset without one gets no second line. */
    public function testAPresetsDescriptionIsTheSecondLineOfItsOption(): void
    {
        $presets = [
            ['id' => '10', 'name' => 'Described', 'description' => 'Shows what the style preset is for.'],
            ['id' => '20', 'name' => 'Plain'],
        ];

        $descriptions = array_column($this->renderPartial($presets)['config']['options'], 'description', 'value');

        self::assertSame(['10' => 'Shows what the style preset is for.'], $descriptions);
    }

    /**
     * The box's text field is named Styles, as the Filters box is named Filters, because the field
     * shows only the chosen preset's name and no label points at it, so a screen reader would read
     * the name alone.
     */
    public function testTheBoxIsNamedForWhatItChooses(): void
    {
        $this->assertSame('Styles', $this->renderPartial()['config']['ariaLabel'] ?? null);
    }
}
