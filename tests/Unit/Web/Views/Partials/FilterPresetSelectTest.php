<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\MediaTable\Presets\AdditionalFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The filter-preset-select partial: data-combo JSON config, HTML structure, and
 * edge cases for the toolbar filter preset combobox.
 */
final class FilterPresetSelectTest extends TestCase
{
    private const string PARTIAL = __DIR__ . '/../../../../../src/Web/Views/partials/filter-preset-select.php';

    /**
     * @param array<string, mixed> $state
     * @param array<mixed> $filterPresets
     * @return array{config: array{options: list<array{value: string, label: string, optClass: string}>, value: string, checkmark: bool, neutralValue: string, buttonLabel: array{primary: string, secondary: string}, separators: list<string>, footerButton: array{label: string, icon: string, action: string}, icon: string, title: string, className: string}, html: string}
     */
    private function renderPartial(array $state = [], array $filterPresets = []): array
    {
        // Variables are extracted by the including scope. The partial reads from local scope.
        // They are passed as local variables via a closure.
        $render = static function (array $state, array $filterPresets): string {
            ob_start();
            include self::PARTIAL;
            return ob_get_clean() ?: '';
        };

        $html = $render($state, $filterPresets);

        // Extract the data-combo JSON
        $config = [];
        if (preg_match('/data-combo="([^"]*)"/', $html, $m)) {
            /** @var array<string, mixed>|null $decoded */
            $decoded = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);
            if (is_array($decoded)) {
                /** @var array{options: list<array{value: string, label: string, optClass: string}>, value: string, checkmark: bool, neutralValue: string, buttonLabel: array{primary: string, secondary: string}, separators: list<string>, footerButton: array{label: string, icon: string, action: string}, icon: string, title: string, className: string} $config */
                $config = $decoded;
            }
        }

        // @phpstan-ignore-next-line (regex always matches in tests; empty fallback never reached)
        return ['config' => $config, 'html' => $html];
    }

    public function testAHiddenPresetIsListedOnlyWhileTheTableShowsIt(): void
    {
        $presets = [
            ['id' => '10', 'name' => 'Recent', 'is_hidden' => true],
            ['id' => '20', 'name' => 'Big'],
        ];

        $showing = $this->renderPartial(['filter_preset_id' => '10'], $presets)['config'];
        $this->assertSame(['__none__', '20', '10'], array_column($showing['options'], 'value'));
        $this->assertSame('10', $showing['value']);
        $this->assertSame('Recent', $showing['buttonLabel']['primary']);

        $other = $this->renderPartial(['filter_preset_id' => '__none__'], $presets)['config'];
        $this->assertSame(['__none__', '20'], array_column($other['options'], 'value'));
    }

    public function testRendersWithShowAllAsDefaultWhenNoState(): void
    {
        $result = $this->renderPartial();

        $this->assertArrayHasKey('options', $result['config']);
        $this->assertSame('__none__', $result['config']['value']);
        $this->assertCount(1, $result['config']['options'], 'Only Show All sentinel when no presets');
        $this->assertSame('__none__', $result['config']['options'][0]['value']);
        $this->assertSame('No Preset', $result['config']['options'][0]['label']);
        $this->assertSame('combobox-option--system', $result['config']['options'][0]['optClass']);
    }

    /** @param array<string, mixed> $state */
    #[DataProvider('narrowingStates')]
    public function testNoPresetOptionStopsReadingShowAllWhileAnotherFilterNarrowsTheTable(array $state): void
    {
        $result = $this->renderPartial($state + ['filter_preset_id' => '__none__']);

        $this->assertSame('__none__', $result['config']['options'][0]['value']);
        $this->assertSame('No Preset', $result['config']['options'][0]['label']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function narrowingStates(): array
    {
        return [
            'search' => [['q' => 'kingdom']],
            'temporary filter' => [['temp_filters' => '[{"source":"title","field":"title_tags","operator":"has_any","values":["4k"]}]']],
            'task results' => [['task_result_job_id' => 12]],
            'work folder' => [['work_folder_id' => 3]],
        ];
    }

    public function testUnsetNarrowingFiltersKeepShowAll(): void
    {
        $result = $this->renderPartial(['q' => '', 'temp_filters' => '', 'task_result_job_id' => null, 'work_folder_id' => null]);

        $this->assertSame('No Preset', $result['config']['options'][0]['label']);
    }

    /** @param array<string, mixed> $state */
    #[DataProvider('buttonStates')]
    public function testButtonNamesItsSources(array $state, string $primary, string $secondary): void
    {
        $config = $this->renderPartial($state, [['id' => '7', 'name' => 'Hide extras']])['config'];

        self::assertSame(['primary' => $primary, 'secondary' => $secondary], $config['buttonLabel']);
        self::assertSame('No Preset', $config['options'][0]['label']);
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function buttonStates(): array
    {
        return [
            'no source' => [[], 'Show All', ''],
            'preset' => [['filter_preset_id' => '7'], 'Hide extras', ''],
            'search' => [['q' => 'kingdom'], '', 'Search'],
            'temporary filter' => [['temp_filters' => '[{}]'], '', 'Temporary Filters'],
            'results' => [['task_result_job_id' => 12], '', 'Task Results'],
            'work folder' => [['work_folder_id' => 3], '', 'Work Folder'],
            'preset and two sources' => [['filter_preset_id' => '7', 'q' => 'kingdom', 'task_result_job_id' => 12], 'Hide extras', 'Search · Task Results'],
            'all sources' => [['q' => 'kingdom', 'temp_filters' => '[{}]', 'task_result_job_id' => 12, 'work_folder_id' => 3], '', 'Search · Temporary Filters · Task Results · Work Folder'],
            'path and library' => [['path' => '/TV', 'library_ids' => '4'], 'Show All', ''],
            'unset ids' => [['task_result_job_id' => 0, 'work_folder_id' => 0], 'Show All', ''],
            'unknown preset' => [['filter_preset_id' => '42'], 'Show All', ''],
        ];
    }

    public function testAnUnknownPresetSelectsNone(): void
    {
        $config = $this->renderPartial(['filter_preset_id' => '42'], [['id' => '7', 'name' => 'Hide extras']])['config'];

        self::assertSame('__none__', $config['value']);
        self::assertSame(['primary' => 'Show All', 'secondary' => ''], $config['buttonLabel']);
    }

    public function testRendersWithProvidedStateFilterPresetId(): void
    {
        $presets = [
            ['id' => '10', 'name' => 'Movies'],
            ['id' => '20', 'name' => 'TV Shows'],
        ];

        $result = $this->renderPartial(
            ['filter_preset_id' => '10'],
            $presets,
        );

        $this->assertSame('10', $result['config']['value']);

        // Should have Show All + 2 presets = 3 options
        $this->assertCount(3, $result['config']['options']);
    }

    public function testOptionsSortedAlphabetically(): void
    {
        $presets = [
            ['id' => '3', 'name' => 'Zebra'],
            ['id' => '1', 'name' => 'Alpha'],
            ['id' => '2', 'name' => 'Beta'],
        ];

        $result = $this->renderPartial([], $presets);

        $labels = array_column($result['config']['options'], 'label');
        $this->assertSame('No Preset', $labels[0], 'No Preset sentinel first');
        $this->assertSame('Alpha', $labels[1]);
        $this->assertSame('Beta', $labels[2]);
        $this->assertSame('Zebra', $labels[3]);
    }

    public function testSystemOptionHasCorrectClass(): void
    {
        $presets = [['id' => '1', 'name' => 'Test']];
        $result = $this->renderPartial([], $presets);

        $showAll = $result['config']['options'][0];
        $this->assertSame('combobox-option--system', $showAll['optClass']);

        $userPreset = $result['config']['options'][1];
        $this->assertArrayNotHasKey('optClass', $userPreset, 'User preset should not have system class');
    }

    public function testHiddenInputReflectsValue(): void
    {
        $result = $this->renderPartial(['filter_preset_id' => '42'], [['id' => '42', 'name' => 'Hide extras']]);

        $this->assertStringContainsString('name="filter_preset_id"', $result['html']);
        $this->assertStringContainsString('value="42"', $result['html']);
        $this->assertStringContainsString('id="preset-id"', $result['html']);
    }

    /** Show All leaves the list whole, so any preset marks the field as narrowing it. */
    public function testShowAllIsTheNeutralValue(): void
    {
        $this->assertSame('__none__', $this->renderPartial()['config']['neutralValue']);
    }

    public function testSeparatorsIncludeShowAllValue(): void
    {
        $result = $this->renderPartial();

        $this->assertIsArray($result['config']['separators']);
        $this->assertContains('__none__', $result['config']['separators']);
    }

    public function testFooterButtonConfig(): void
    {
        $result = $this->renderPartial();

        $this->assertArrayHasKey('footerButton', $result['config']);
        $this->assertSame('Edit Filter Presets…', $result['config']['footerButton']['label']);
        $this->assertSame('fa-solid fa-sliders', $result['config']['footerButton']['icon']);
        $this->assertSame('builder.open-filter-from-select', $result['config']['footerButton']['action']);
    }

    public function testFlatClassName(): void
    {
        $result = $this->renderPartial();

        $this->assertStringContainsString('combobox--flat', $result['config']['className']);
    }

    public function testIconAndTitle(): void
    {
        $result = $this->renderPartial();

        $this->assertSame('fa-solid fa-filter', $result['config']['icon']);
        $this->assertSame('Filters', $result['config']['title']);
    }

    public function testCheckmarkEnabled(): void
    {
        $result = $this->renderPartial();

        $this->assertTrue($result['config']['checkmark'], 'Single-select presets should show a checkmark on the selected item');
    }

    public function testLibraryScopeWarningElementExists(): void
    {
        $result = $this->renderPartial();

        $this->assertStringContainsString('id="filter-preset-library-warning"', $result['html']);
        $this->assertStringContainsString('hidden', $result['html']);
    }

    /** @return array<string, mixed> */
    private function contextMenuConfig(string $html): array
    {
        $found = preg_match('/<div id="additional-files-combo" class="filter-preset-additional-files" hidden\s+data-combo="([^"]*)"/', $html, $m);
        self::assertSame(1, $found, $html);
        $decoded = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** The Also Show mode menu starts hidden, and app/filters shows it while a filter narrows. */
    public function testTheAdditionalFilesMenuListsTheThreeModes(): void
    {
        $config = $this->contextMenuConfig($this->renderPartial()['html']);

        $this->assertSame([
            ['value' => 'matches', 'label' => 'Only Matching Files'],
            ['value' => 'folder', 'label' => 'Files in the Same Folder'],
            ['value' => 'title', 'label' => 'Files for the Same Title'],
        ], $config['options']);
        $this->assertSame('matches', $config['value']);
        $this->assertSame('combobox--icon-menu', $config['className']);
        $this->assertSame('fa-solid fa-expand', $config['icon']);
        $this->assertSame('Also Show', $config['ariaLabel']);
    }

    /** The menu is attached to the dropdown's right edge, so the two share one wrapper. */
    public function testTheAdditionalFilesMenuIsAttachedToTheDropdown(): void
    {
        $html = $this->renderPartial()['html'];

        $this->assertMatchesRegularExpression(
            '/<div class="filter-preset-group">\s*<div id="filter-preset-combo"[^>]*><\/div>\s*<div id="additional-files-combo" class="filter-preset-additional-files"[^>]*><\/div>\s*<\/div>/',
            $html,
        );
    }

    public function testTheAdditionalFilesMenuOpensOnTheModeInTheState(): void
    {
        $this->assertSame('title', $this->contextMenuConfig($this->renderPartial(['additional_files' => 'title'])['html'])['value']);
        $this->assertSame('matches', $this->contextMenuConfig($this->renderPartial(['additional_files' => 'season'])['html'])['value']);
    }

    /** The path bar's chip names a mode with the words the menu lists it by. */
    public function testTheAdditionalFilesChipUsesTheMenuNames(): void
    {
        $script = file_get_contents(__DIR__ . '/../../../../../web/assets/js/app/filter-chips.js');
        self::assertIsString($script);

        $this->assertStringContainsString(sprintf(
            '{folder: "%s", title: "%s"}',
            AdditionalFiles::WholeFolder->label(),
            AdditionalFiles::WholeTitle->label(),
        ), $script);
    }

    /** The browser turns the menu's Matching files value back into the empty request value. */
    public function testTheBrowserKnowsTheMatchingFilesMenuValue(): void
    {
        $script = file_get_contents(__DIR__ . '/../../../../../web/assets/js/app/filters.js');
        self::assertIsString($script);

        $this->assertStringContainsString(
            'const MATCHING_FILES_OPTION = "' . AdditionalFiles::MatchingFiles->menuValue() . '";',
            $script,
        );
    }

    public function testSkipsPresetsWithEmptyId(): void
    {
        $presets = [
            ['id' => '', 'name' => 'Empty'],
            ['id' => '0', 'name' => 'Zero'],   // '0' should not be skipped
            ['id' => '42', 'name' => 'Valid'],
        ];

        $result = $this->renderPartial([], $presets);

        $values = array_column($result['config']['options'], 'value');
        $this->assertContains('0', $values, 'Zero-string ID should not be skipped');
        $this->assertContains('42', $values);
        $this->assertNotContains('', $values, 'Empty ID should be skipped');
    }

    public function testHandlesObjectPresets(): void
    {
        $preset = new class {
            public int $id = 7;
            public string $name = 'Object Preset';
        };

        $result = $this->renderPartial([], [$preset]);

        $this->assertCount(2, $result['config']['options']);
        $this->assertSame('7', $result['config']['options'][1]['value']);
        $this->assertSame('Object Preset', $result['config']['options'][1]['label']);
    }

    /** Settings, Media Table names the default preset, and the page states it, so a state that names none selects none. */
    public function testAStateThatNamesNoPresetSelectsNone(): void
    {
        $presets = [
            ['id' => '100', 'name' => 'Default Preset'],
            ['id' => '200', 'name' => 'Other'],
        ];

        $result = $this->renderPartial([], $presets);

        $this->assertSame('__none__', $result['config']['value']);
    }

    public function testStateOverridesDefaultFilterPresetId(): void
    {
        $presets = [
            ['id' => '100', 'name' => 'Default Preset'],
            ['id' => '200', 'name' => 'Other'],
        ];

        $result = $this->renderPartial(
            ['filter_preset_id' => '200'],
            $presets,
        );

        $this->assertSame('200', $result['config']['value']);
    }
    /** The warning says the preset matches no file in the libraries shown, which may be several. */
    /** The warning shows when the preset's libraries differ from the ones shown, which may be several. */
    public function testLibraryScopeWarningSpeaksOfEveryLibraryShown(): void
    {
        $result = $this->renderPartial();

        $this->assertStringContainsString('This filter preset matches no file in the libraries shown.', $result['html']);
    }

    /** A preset's description is the second line of its option, and a preset without one gets no second line. */
    public function testAPresetsDescriptionIsTheSecondLineOfItsOption(): void
    {
        $presets = [
            ['id' => '10', 'name' => 'Described', 'description' => 'Shows what the filter preset is for.'],
            ['id' => '20', 'name' => 'Plain'],
        ];

        $descriptions = array_column($this->renderPartial([], $presets)['config']['options'], 'description', 'value');

        self::assertSame(['10' => 'Shows what the filter preset is for.'], $descriptions);
    }
}
