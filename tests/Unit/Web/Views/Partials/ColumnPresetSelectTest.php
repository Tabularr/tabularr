<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use PHPUnit\Framework\TestCase;

/**
 * The column-preset-select partial.
 */
final class ColumnPresetSelectTest extends TestCase
{
    private const string PARTIAL = __DIR__ . '/../../../../../src/Web/Views/partials/column-preset-select.php';

    /**
     * @param array<string, mixed> $state
     * @param array<mixed> $columnPresets
     * @return array{config: array{options: list<array{value: string, label: string, optClass: string}>, value: string, checkmark: bool, separators: list<string>, footerButton: array{label: string, icon: string, action: string}, icon: string, title: string, className: string}, html: string}
     */
    private function renderPartial(array $state = [], array $columnPresets = []): array
    {
        $render = static function (array $state, array $columnPresets): string {
            ob_start();
            include self::PARTIAL;
            return ob_get_clean() ?: '';
        };

        $html = $render($state, $columnPresets);

        $config = [];
        if (preg_match('/data-combo="([^"]*)"/', $html, $m)) {
            /** @var array<string, mixed>|null $decoded */
            $decoded = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);
            if (is_array($decoded)) {
                /** @var array{options: list<array{value: string, label: string, optClass: string}>, value: string, checkmark: bool, separators: list<string>, footerButton: array{label: string, icon: string, action: string}, icon: string, title: string, className: string} $config */
                $config = $decoded;
            }
        }

        // @phpstan-ignore-next-line (regex always matches in tests; empty fallback never reached)
        return ['config' => $config, 'html' => $html];
    }

    /**
     * With no presets saved the entry is Built-In Columns, which no row of ui_presets stands for.
     * A fresh install has none seeded, and the Posters view has no preset of its own.
     */
    public function testRendersWithTheBuiltInDefaultWhenNoState(): void
    {
        $result = $this->renderPartial();

        $this->assertSame('__none__', $result['config']['value']);
        $this->assertSame(['__none__'], array_column($result['config']['options'], 'value'));
        $this->assertSame('Built-In Columns', $result['config']['options'][0]['label']);
        $this->assertSame('combobox-option--system', $result['config']['options'][0]['optClass']);
    }

    public function testAHiddenPresetIsListedOnlyWhileTheTableShowsIt(): void
    {
        $presets = [
            ['id' => '10', 'name' => 'Compact', 'is_hidden' => true],
            ['id' => '20', 'name' => 'Full'],
        ];

        $showing = $this->renderPartial(['column_preset_id' => '10'], $presets)['config'];
        $this->assertSame(['__none__', '10', '20'], array_column($showing['options'], 'value'));
        $this->assertSame('10', $showing['value']);

        $other = $this->renderPartial(['column_preset_id' => '20'], $presets)['config'];
        $this->assertSame(['__none__', '20'], array_column($other['options'], 'value'));
    }

    public function testRendersWithProvidedColumnPresetId(): void
    {
        $presets = [
            ['id' => '10', 'name' => 'Compact'],
            ['id' => '20', 'name' => 'Full'],
        ];

        $result = $this->renderPartial(['column_preset_id' => '20'], $presets);

        $this->assertSame('20', $result['config']['value']);
        $this->assertCount(3, $result['config']['options']);
    }

    public function testOptionsSortedAlphabetically(): void
    {
        $presets = [
            ['id' => '2', 'name' => 'Z Columns'],
            ['id' => '1', 'name' => 'A Columns'],
        ];

        $result = $this->renderPartial([], $presets);

        $labels = array_column($result['config']['options'], 'label');
        $this->assertSame('Built-In Columns', $labels[0]);
        $this->assertSame('A Columns', $labels[1]);
        $this->assertSame('Z Columns', $labels[2]);
    }

    public function testHiddenInputReflectsValue(): void
    {
        $result = $this->renderPartial(['column_preset_id' => '42']);

        $this->assertStringContainsString('name="column_preset_id"', $result['html']);
        $this->assertStringContainsString('value="42"', $result['html']);
        $this->assertStringContainsString('id="column-preset-id"', $result['html']);
    }

    public function testCheckmarkEnabled(): void
    {
        $result = $this->renderPartial();

        $this->assertTrue($result['config']['checkmark'], 'Single-select presets should show a checkmark on the selected item');
    }

    public function testTheSeparatorFollowsTheBuiltIns(): void
    {
        $result = $this->renderPartial();

        $this->assertSame(['__none__'], $result['config']['separators']);
    }

    public function testFooterButtonConfig(): void
    {
        $result = $this->renderPartial();

        $this->assertSame('Edit Column Presets…', $result['config']['footerButton']['label']);
        $this->assertSame('fa-solid fa-sliders', $result['config']['footerButton']['icon']);
        $this->assertSame('builder.open-column-from-select', $result['config']['footerButton']['action']);
    }

    public function testIconAndTitle(): void
    {
        $result = $this->renderPartial();

        $this->assertSame('fa-solid fa-table-columns', $result['config']['icon']);
        $this->assertSame('Columns', $result['config']['title']);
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

        $result = $this->renderPartial([], $presets);

        $values = array_column($result['config']['options'], 'value');
        $this->assertContains('0', $values);
        $this->assertContains('42', $values);
        $this->assertNotContains('', $values);
    }

    public function testHandlesObjectPresets(): void
    {
        $preset = new class {
            public int $id = 7;
            public string $name = 'Object Columns';
        };

        $result = $this->renderPartial([], [$preset]);

        $this->assertCount(2, $result['config']['options']);
        $this->assertSame('7', $result['config']['options'][1]['value']);
        $this->assertSame('Object Columns', $result['config']['options'][1]['label']);
    }

    /** Settings, Media Table names the default preset, and the page states it, so a state that names none selects none. */
    public function testAStateThatNamesNoPresetSelectsNone(): void
    {
        $presets = [
            ['id' => '100', 'name' => 'Default'],
            ['id' => '200', 'name' => 'Other'],
        ];

        $result = $this->renderPartial([], $presets);

        $this->assertSame('__none__', $result['config']['value']);
    }

    public function testStateOverridesDefault(): void
    {
        $presets = [
            ['id' => '100', 'name' => 'Default'],
            ['id' => '200', 'name' => 'Other'],
        ];

        $result = $this->renderPartial(
            ['column_preset_id' => '200'],
            $presets,
        );

        $this->assertSame('200', $result['config']['value']);
    }

    /** A preset's description is the second line of its option, and a preset without one gets no second line. */
    public function testAPresetsDescriptionIsTheSecondLineOfItsOption(): void
    {
        $presets = [
            ['id' => '10', 'name' => 'Described', 'description' => 'Shows what the column preset is for.'],
            ['id' => '20', 'name' => 'Plain'],
        ];

        $descriptions = array_column($this->renderPartial([], $presets)['config']['options'], 'description', 'value');

        self::assertSame(['10' => 'Shows what the column preset is for.'], $descriptions);
    }

    /**
     * The box's text field is named Columns, as the Filters box is named Filters, because the field
     * shows only the chosen preset's name and no label points at it, so a screen reader would read
     * the name alone.
     */
    public function testTheBoxIsNamedForWhatItChooses(): void
    {
        $this->assertSame('Columns', $this->renderPartial()['config']['ariaLabel'] ?? null);
    }
}
