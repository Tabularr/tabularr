<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\EditTracks;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * The Run Task Preset bar. Edit Tracks applies several presets in order, so its bar holds an
 * orderable token field that offers the presets by name and posts their ids.
 */
final class TaskPickerPresetBarViewTest extends TestCase
{
    private const string PARTIAL = __DIR__ . '/../../../../src/Web/Views/partials/task-picker-preset-bar.php';

    public function testEditTracksOffersItsPresetsByNameInAnOrderableTokenField(): void
    {
        $html = $this->render(TaskKeys::of(EditTracks::class), [
            ['id' => 3, 'preset_name' => 'Anime <dual audio>'],
            ['id' => 7, 'preset_name' => 'Movies'],
        ]);

        self::assertSame(1, preg_match('/<div id="task-picker-preset-ids" class="task-picker-preset-ids-field" data-token-field="([^"]*)"><\/div>/', $html, $match));
        $options = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'orderable'   => true,
            'values'      => [],
            'label'       => 'Active track presets',
            'placeholder' => 'Choose a preset…',
            'source'      => [
                'entries' => [
                    ['value' => '3', 'label' => 'Anime <dual audio>'],
                    ['value' => '7', 'label' => 'Movies'],
                ],
                'library'    => null,
                'hideValues' => true,
            ],
        ], $options);
        self::assertStringNotContainsString('tpol', $html);
        self::assertStringNotContainsString('<datalist', $html);
    }

    /**
     * Edit Options opens Edit Tracks' bar with the presets the dry run used chosen, in the dry
     * run's order, and leaves out an id the task has no preset for.
     */
    public function testEditTracksOpensWithTheChosenPresetsInTheirOrder(): void
    {
        $html = $this->render(TaskKeys::of(EditTracks::class), [
            ['id' => 3, 'preset_name' => 'Anime'],
            ['id' => 7, 'preset_name' => 'Movies'],
        ], selectedPresetIds: [7, 12, 3]);

        self::assertSame(1, preg_match('/data-token-field="([^"]*)"/', $html, $match));
        $options = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($options);
        self::assertSame(['7', '3'], $options['values']);
    }

    /**
     * Edit Tracks' bar lines its label, presets field and Edit Presets button up on the field's
     * first line, because the note under the field would otherwise push the label and the
     * button below the field's middle.
     */
    public function testEditTracksBarLinesItsControlsUpOnTheFieldsFirstLine(): void
    {
        $html = $this->render(TaskKeys::of(EditTracks::class), [['id' => 3, 'preset_name' => 'Movies']]);

        self::assertStringContainsString('class="task-picker-preset-bar-inner task-picker-preset-bar-inner--tracks"', $html);
        self::assertStringContainsString('class="task-picker-preset-ids-field"', $html);
        self::assertStringNotContainsString('--tracks', $this->render('other-task', [['id' => 3, 'preset_name' => 'Movies']]));
    }

    /** A preset that removes tracks is marked in the menu and on its token, and the bar holds the note a run shows. */
    public function testAPresetThatRemovesTracksIsMarked(): void
    {
        $html = $this->render(TaskKeys::of(EditTracks::class), [['id' => 3, 'preset_name' => 'Keeps English', 'removes_tracks' => true], ['id' => 7, 'preset_name' => 'Movies', 'removes_tracks' => false]]);

        self::assertStringContainsString('&quot;label&quot;:&quot;Keeps English&quot;,&quot;badge&quot;:&quot;Removes Tracks&quot;', $html);
        self::assertSame(1, substr_count($html, '&quot;badge&quot;'));
        self::assertMatchesRegularExpression('/<div[^>]*data-removes-tracks-note[^>]*hidden/', $html);
    }

    public function testAnotherTaskKeepsItsSinglePresetMenu(): void
    {
        $html = $this->render(TaskKeys::of(ConvertToMkv::class), [['id' => 3, 'preset_name' => 'Default']]);

        self::assertStringContainsString('id="task-picker-preset-combo"', $html);
        self::assertStringNotContainsString('data-token-field', $html);
    }

    public function testNoPresetIsSelectedUntilTheRequestNamesOne(): void
    {
        $html = $this->render(TaskKeys::scan('scan'), [
            ['id' => 13, 'preset_name' => 'Default'],
            ['id' => 16, 'preset_name' => 'Movies'],
        ]);

        self::assertSame('', $this->combo($html)['value']);
        self::assertSame('Choose a preset…', $this->combo($html)['placeholder']);
        self::assertStringContainsString('data-selected-preset-id=""', $html);
        self::assertStringNotContainsString('task-options.delete-preset', $html);
    }

    public function testTheRequestedPresetIsSelectedAndDeletable(): void
    {
        $html = $this->render(TaskKeys::scan('scan'), [
            ['id' => 13, 'preset_name' => 'Default'],
            ['id' => 16, 'preset_name' => 'Movies'],
        ], 16);

        self::assertSame('16', $this->combo($html)['value']);
        self::assertStringContainsString('data-selected-preset-id="16"', $html);
        self::assertStringContainsString('task-options.delete-preset', $html);
    }

    public function testABuiltInPresetHasNoDeleteButton(): void
    {
        $html = $this->render(TaskKeys::scan('scan'), [['id' => 13, 'preset_name' => 'Default', 'is_built_in' => true]], 13);

        self::assertSame('13', $this->combo($html)['value']);
        self::assertStringNotContainsString('task-options.delete-preset', $html);
    }

    public function testAnUnknownRequestedPresetSelectsNone(): void
    {
        $html = $this->render(TaskKeys::scan('scan'), [['id' => 13, 'preset_name' => 'Default']], 99);

        self::assertSame('', $this->combo($html)['value']);
        self::assertStringNotContainsString('task-options.delete-preset', $html);
    }

    public function testABuiltInPresetOffersDuplicateInPlaceOfSaveRenameAndDelete(): void
    {
        $menuOptions = [
            ['value' => '4', 'label' => 'Standard', 'description' => 'Repairs only.', 'group' => 'Built-in', 'icon' => 'fa-solid fa-lock', 'iconTitle' => 'Built-in preset'],
            ['value' => '9', 'label' => 'Mine'],
        ];
        $presets = [
            ['id' => 4, 'preset_name' => 'Standard', 'is_built_in' => true],
            ['id' => 9, 'preset_name' => 'Mine', 'is_built_in' => false],
        ];

        $html = $this->render(TaskKeys::of(ConvertToMkv::class), $presets, 4, $menuOptions);

        self::assertSame($menuOptions, $this->combo($html)['options']);
        self::assertStringContainsString('data-action="task-options.duplicate-preset"', $html);
        self::assertStringContainsString('data-tooltip="A built-in preset is read-only. Duplicate makes a copy to change."', $html);
        self::assertStringNotContainsString('title="A built-in preset', $html, 'The help is a hover, never a native title.');
        foreach (['save-preset', 'rename-preset', 'delete-preset'] as $action) {
            self::assertStringNotContainsString('task-options.' . $action, $html);
        }

        $own = $this->render(TaskKeys::of(ConvertToMkv::class), $presets, 9, $menuOptions);
        self::assertStringNotContainsString('task-options.duplicate-preset', $own);
        foreach (['save-preset', 'rename-preset', 'delete-preset'] as $action) {
            self::assertStringContainsString('task-options.' . $action, $own);
        }
    }

    public function testSaveAsPresetStartsANewPresetWithAndWithoutPresets(): void
    {
        foreach ([[], [['id' => 3, 'preset_name' => 'Default']]] as $presets) {
            $html = $this->render(TaskKeys::of(ConvertToMkv::class), $presets);

            self::assertSame(1, preg_match('/<button[^>]*data-action="task-options\.new-preset">(.*?)<\/button>/s', $html, $match));
            self::assertSame('Save as Preset', trim(strip_tags($match[1] ?? '')));
        }
    }

    /** @return array<string, mixed> */
    private function combo(string $html): array
    {
        self::assertSame(1, preg_match("/<div id=\"task-picker-preset-combo\" data-combo=\"([^\"]*)\"><\/div>/", $html, $match));
        $combo = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($combo);

        /** @var array<string, mixed> $combo */
        return $combo;
    }

    /**
     * @param list<array{id: int, preset_name: string, is_built_in?: bool}> $presets
     * @param list<array<string, string>> $menuOptions
     * @param list<int> $selectedPresetIds
     */
    private function render(string $taskKey, array $presets, ?int $selectedPresetId = null, array $menuOptions = [], array $selectedPresetIds = []): string
    {
        $isEditTracks = $taskKey === TaskKeys::of(EditTracks::class);
        $csrfToken = 'token';
        ob_start();
        try {
            include self::PARTIAL;
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
