<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Tmdb\TmdbModule;
use App\Core\Files\NfoWriteGate;
use App\Core\Models\Result;
use App\Core\Process\ToolAvailability;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\SpokenLanguage\SpokenLanguageListener;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskNeeds;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\Tasks\User\Manage\DeleteTitle;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Metadata\ExportArtwork;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Tasks\User\Rename\RenameFromTemplate;
use App\Tasks\User\Subtitles\AddSrtTrackFromImageBasedSubtitles;
use App\Tasks\User\Subtitles\ConvertEmbeddedPictureSubtitlesToSrtFiles;
use App\Tasks\User\Subtitles\SetLanguagesOfUndeterminedSubtitleTracks;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;
use App\Web\Presenters\TaskDefinitionPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\NfoWriteGates;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/**
 * The panel payload: a task's own fields, then the shared master section.
 *
 * {@see \Tests\Unit\Tasks\Execution\TaskOptionSchemaContractTest} keeps every real task from restating a master
 * field. These tests cover what happens if one ever does anyway. The presenter drops
 * the restatement rather than emitting the same key twice, which is what made ticking
 * a visible checkbox a no-op for 34 tasks.
 */
final class TaskDefinitionPresenterTest extends TestCase
{
    public function testSummaryOptionsFlagUsesThePresentedSchema(): void
    {
        $presenter = $this->presenter();
        $definitions = [
            $this->definition([], sharedOptions: false),
            $this->definition([['key' => 'hidden', 'showInTaskPicker' => false]], sharedOptions: false),
            $this->definition([], sharedOptions: true),
            $this->definition([['key' => 'visible']], sharedOptions: false),
        ];
        self::assertSame([false, false, true, true], array_column($presenter->presentSummaries($definitions), 'has_options'));
    }

    /**
     * A task that runs without the shared options but accepts a dry run shows the Live and Dry
     * Run switch, and no other shared option, so Add Titles Back to Media Manager can list what it
     * would add from the Run Task dialog and a preset.
     */
    public function testATaskThatAcceptsOnlyADryRunOffersTheRunModeSwitch(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(\App\Tasks\User\Manage\AddToMediaManager::class));
        self::assertNotNull($definition);
        $payload = $this->presenter()->present($definition);

        self::assertSame(['search', 'skip_unmonitored', 'skip_without_files', 'dry_run'], $this->schemaKeys($payload));
        $dryRun = array_values(array_filter($this->schemaOf($payload), static fn(array $field): bool => $field['key'] === 'dry_run'))[0];
        self::assertSame([MasterOptions::GROUP, MasterOptions::MODE_SECTION], [$dryRun['group'] ?? null, $dryRun['section'] ?? null]);
        $defaults = $payload['default_options'] ?? null;
        self::assertIsArray($defaults);
        self::assertFalse($defaults['dry_run'] ?? null);
    }

    /** A task that accepts shared options other than a dry run keeps the form it had. */
    public function testATaskThatAcceptsOtherSharedOptionsGetsNoRunModeSwitch(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(\App\Tasks\User\Manage\CopyFiles::class));
        self::assertNotNull($definition);

        self::assertNotContains('dry_run', $this->schemaKeys($this->presenter()->present($definition)));
        self::assertNotContains('check_file_use', $this->schemaKeys($this->presenter()->present($definition)));
    }

    public function testAudioNoticeReachesTheOptionsModalThroughTheRegistry(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(RemoveNonEnglishAudio::class));
        self::assertNotNull($definition);
        $payload = $this->presenter()->present($definition);

        self::assertSame([
            'message' => 'A video is never left without audio. A run on a library or a folder leaves out a video whose every audio track would be removed, and a run that names the video skips it.',
            'type' => 'info',
        ], $payload['notice']);
        self::assertSame($definition->getNotice(), $payload['notice']);
        self::assertSame($definition->getDescription(), $payload['description']);
        self::assertNotContains('notice', $this->schemaKeys($payload));
        $defaults = $payload['default_options'];
        self::assertIsArray($defaults);
        self::assertArrayNotHasKey('notice', $defaults);
    }

    public function testTasksWithoutANoticeHaveNoCalloutMetadata(): void
    {
        $definition = $this->definition([]);

        self::assertNull($this->presenter()->present($definition)['notice']);
    }

    public function testDeletionTasksStayRegisteredForDedicatedActionsButAreHiddenFromThePicker(): void
    {
        $registry = new TaskRegistry();

        foreach ([TaskKeys::of(DeleteTitle::class), TaskKeys::of(MoveToTrash::class)] as $id) {
            $definition = $registry->get($id);
            self::assertNotNull($definition);
            $payload = $this->presenter()->present($definition);

            self::assertFalse($payload['task_picker_eligible']);
            self::assertNotNull($payload['notice']);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $schema
     * @param array<string, mixed> $defaults
     * @param list<string> $hidden
     */
    private function definition(
        array $schema,
        array $defaults = [],
        bool $sharedOptions = true,
        array $hidden = [],
    ): TaskDefinition {
        return new TaskDefinition(
            'test-task',
            'Tests\\Fake',
            'Test Task',
            'A task.',
            true,
            false,
            1,
            'file',
            $schema,
            $defaults,
            sharedOptions: $sharedOptions,
            hiddenSharedOptions: $hidden,
        );
    }

    /**
     * While Allow Tabularr to Write NFO Files is off, Run Task shows the refusal of Write NFO Files on its
     * tile, with the page that holds the setting, before a person presses Run. Every other task has none.
     */
    public function testRunTaskShowsWhyWriteNfoFilesIsRefusedWhileTheSwitchIsOff(): void
    {
        $registry = new TaskRegistry();
        $nfo = $registry->get($registry->keyFor(WriteNfoFiles::class));
        $other = $registry->get($registry->keyFor(MoveToTrash::class));
        self::assertNotNull($nfo);
        self::assertNotNull($other);
        $off = new TaskDefinitionPresenter(RunOptionsFactory::with([]), config: NfoWriteGates::off());
        $on = new TaskDefinitionPresenter(RunOptionsFactory::with([]), config: NfoWriteGates::on());

        self::assertSame(NfoWriteGate::taskRefusal('Write NFO Files'), $off->present($nfo)['setting_refusal']);
        self::assertSame(['page' => 'Scanning', 'href' => '/settings/scanning?setting=library.allow_nfo_writing#nfo-writing'], $off->present($nfo)['setting_refusal_link']);
        self::assertSame('', $off->present($other)['setting_refusal']);
        self::assertSame('', $on->present($nfo)['setting_refusal']);
        self::assertNull($on->present($nfo)['setting_refusal_link']);
    }

    /**
     * Run Task names on a task's row a tool every file needs that cannot run, which keeps the task
     * from launching, and says where to install it, as it names a connection that is missing.
     */
    public function testRunTaskNamesAToolEveryFileNeedsThatIsNotInstalled(): void
    {
        $registry = new TaskRegistry();
        $convert = $registry->get($registry->keyFor(ConvertEmbeddedPictureSubtitlesToSrtFiles::class));
        $other = $registry->get($registry->keyFor(MoveToTrash::class));
        self::assertNotNull($convert);
        self::assertNotNull($other);
        $missingPath = sys_get_temp_dir() . '/no-such-folder-' . bin2hex(random_bytes(4)) . '/tesseract';
        $presenter = $this->presenterWithNeeds(['tesseract' => $missingPath]);

        $payload = $presenter->present($convert);
        self::assertSame('No executable exists at the path configured for Tesseract (' . $missingPath . ')', $payload['tool_refusal']);
        self::assertSame(ToolAvailability::FIX_HINT, $payload['tool_fix'], 'A path set to nothing is mended where it is set.');
        self::assertSame(
            "Tesseract's English model is not installed. " . OcrModelSet::English->installStep(),
            $payload['needs_notice'],
            'The model is named beside the tool that keeps the task from launching, so one visit to Media Tools mends both, and the tool is not named twice.',
        );
        self::assertSame('', $presenter->present($other)['tool_refusal']);
        self::assertContains('tool_refusal', array_keys($presenter->presentSummaries([$convert])[0]));
    }

    /**
     * Run Task names on a task's row a model the task needs that is not installed, with the button
     * that installs it, while the task stays launchable, because a run may hold no file that needs it.
     */
    public function testRunTaskNamesAModelTheTaskNeedsThatIsNotInstalled(): void
    {
        $registry = new TaskRegistry();
        $setLanguages = $registry->get($registry->keyFor(SetLanguagesOfUndeterminedSubtitleTracks::class));
        $other = $registry->get($registry->keyFor(MoveToTrash::class));
        self::assertNotNull($setLanguages);
        self::assertNotNull($other);
        $presenter = $this->presenterWithNeeds(['tesseract' => PHP_BINARY]);

        $payload = $presenter->present($setLanguages);
        self::assertSame('', $payload['tool_refusal']);
        self::assertSame("Tesseract's English model is not installed. " . OcrModelSet::English->installStep(), $payload['needs_notice']);
        self::assertSame('', $presenter->present($other)['needs_notice']);
        self::assertContains('needs_notice', array_keys($presenter->presentSummaries([$setLanguages])[0]));

        $addSrt = $registry->get($registry->keyFor(AddSrtTrackFromImageBasedSubtitles::class));
        self::assertNotNull($addSrt);
        self::assertSame("Tesseract's English model is not installed. " . OcrModelSet::English->installStep(), $presenter->present($addSrt)['needs_notice'], 'Add SRT Track from Image-Based Subtitles names the model too.');
    }

    /**
     * A tile that names a missing tool and a missing model gives each its own step right after it,
     * so "Set its location" follows the tool it is about and never the model.
     */
    public function testEachStepFollowsTheToolOrModelItInstalls(): void
    {
        $registry = new TaskRegistry();
        $setLanguages = $registry->get($registry->keyFor(SetLanguagesOfUndeterminedSubtitleTracks::class));
        self::assertNotNull($setLanguages);
        $missingPath = sys_get_temp_dir() . '/no-such-folder-' . bin2hex(random_bytes(4)) . '/mkvmerge';
        $presenter = $this->presenterWithNeeds(['tesseract' => PHP_BINARY, 'mkvmerge' => $missingPath]);

        self::assertSame(
            'No executable exists at the path configured for mkvmerge (' . $missingPath . '). ' . ToolAvailability::FIX_HINT
                . " Tesseract's English model is not installed. " . OcrModelSet::English->installStep(),
            $presenter->present($setLanguages)['needs_notice'],
        );
    }

    /** @param array<string, string> $toolPaths */
    private function presenterWithNeeds(array $toolPaths): TaskDefinitionPresenter
    {
        $speech = self::createStub(SpokenLanguageListener::class);
        $speech->method('isInstalled')->willReturn(false);
        $catalog = new OcrModelCatalog(['eng' => ['English', hash('sha256', 'model'), 5, OcrModelSet::English]]);

        return new TaskDefinitionPresenter(
            RunOptionsFactory::with([]),
            taskNeeds: new TaskNeeds(ToolAvailabilityFactory::configured($toolPaths), new OcrModels($catalog), $speech),
        );
    }

    /**
     * Write Artwork Files' Artwork Source offers Automatic and each source that is connected, so
     * with only TMDB it offers TMDB and no Plex, no media manager, and no TheTVDB, while the API's
     * catalog, which a schedule's stored choice is checked against, keeps every source.
     */
    public function testArtworkSourceOffersOnlyTheConnectedSources(): void
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '')]);
        $presenter = new TaskDefinitionPresenter(RunOptionsFactory::with([]), connectionPreflight: new TaskConnectionPreflight(new ProviderAvailability($registry)));
        $definition = TaskRegistry::fromAttribute(ExportArtwork::class, new \ReflectionClass(ExportArtwork::class)->getAttributes(Task::class)[0]->newInstance());

        self::assertSame(['automatic', TmdbModule::TYPE], $this->artworkSources($presenter->present($definition)));
        self::assertContains('plex', $this->artworkSources($presenter->presentForApi($definition)));
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<mixed>
     */
    private function artworkSources(array $payload): array
    {
        $field = array_column($this->schemaOf($payload), null, 'key')['artwork_source'] ?? [];
        $options = $field['options'] ?? [];

        return is_array($options) ? array_column($options, 'value') : [];
    }

    private function presenter(): TaskDefinitionPresenter
    {
        return new TaskDefinitionPresenter(RunOptionsFactory::with([]));
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    private function schemaKeys(array $payload): array
    {
        $keys = [];
        foreach ($this->schemaOf($payload) as $field) {
            $keys[] = (string) $field['key'];
        }
        return $keys;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array{key: string, group?: string, label?: string}>
     */
    private function schemaOf(array $payload): array
    {
        $schema = $payload['options_schema'] ?? [];
        self::assertIsArray($schema);

        $rows = [];
        foreach ($schema as $field) {
            self::assertIsArray($field);
            self::assertArrayHasKey('key', $field);
            self::assertIsString($field['key']);
            /** @var array{key: string, group?: string, label?: string} $field */
            $rows[] = $field;
        }
        return $rows;
    }

    /**
     * The regression: a task restating `skip_processed` used to emit it twice, and the
     * picker's collector. Which walks inputs in document order assigning options[key].
     * let the master copy, rendered last, silently win.
     */
    public function testATaskRestatingAMasterFieldEmitsThatKeyOnlyOnce(): void
    {
        $payload = $this->presenter()->present($this->definition([
            ['key' => 'skip_processed', 'type' => 'checkbox', 'label' => 'Skip processed'],
            ['key' => 'languages', 'type' => 'tag-input', 'label' => 'Languages'],
        ], ['languages' => ['en']]));

        $keys = $this->schemaKeys($payload);
        $counts = array_count_values($keys);

        self::assertSame(1, $counts['skip_processed'] ?? 0, 'a duplicate field would render twice and the master copy would win');
        self::assertContains('languages', $keys, 'the task keeps its own fields');
    }

    /** The surviving copy must be the master one. That is the section it belongs in. */
    public function testTheSurvivingCopyIsTheMasterOwnedField(): void
    {
        $payload = $this->presenter()->present($this->definition([
            ['key' => 'skip_processed', 'type' => 'checkbox', 'label' => 'Task wording'],
        ]));

        $found = array_values(array_filter(
            $this->schemaOf($payload),
            static fn(array $f): bool => $f['key'] === 'skip_processed',
        ));

        self::assertCount(1, $found);
        self::assertSame(MasterOptions::GROUP, $found[0]['group'] ?? null);
        self::assertNotSame('Task wording', $found[0]['label'] ?? null, 'master owns the wording for its own fields');
    }

    /**
     * A hidden master field is not rendered by the master section, so a task that
     * declares it itself is the only copy and must be kept.
     */
    public function testATaskMayOwnAFieldItHidesFromTheMasterSection(): void
    {
        $payload = $this->presenter()->present($this->definition(
            [['key' => 'update_version_tag', 'type' => 'checkbox', 'label' => 'Rename (task rules)']],
            [],
            true,
            ['update_version_tag'],
        ));

        $found = array_values(array_filter(
            $this->schemaOf($payload),
            static fn(array $f): bool => $f['key'] === 'update_version_tag',
        ));

        self::assertCount(1, $found, 'hidden from master, so the task-owned copy is the only one');
        self::assertSame('Rename (task rules)', $found[0]['label'] ?? null);
    }

    /** A task opting out of the master section keeps its own fields verbatim. */
    public function testATaskWithoutMasterOptionsIsUntouched(): void
    {
        $schema = [['key' => 'skip_processed', 'type' => 'checkbox', 'label' => 'Skip processed']];
        $payload = $this->presenter()->present($this->definition($schema, [], false));

        self::assertSame($schema, $payload['options_schema']);
        self::assertFalse($payload['has_master_options']);
        self::assertArrayNotHasKey('master_sections', $payload, 'no master fields, so nothing to group');
    }

    /**
     * Run Task always sends folders, which win over a scan's scope fields, so the panel
     * leaves them out. The API keeps them, because a launch there may name libraries.
     */
    public function testTheScanFamilyScopeFieldsStayOutOfThePanelAndInTheApi(): void
    {
        $registry = new TaskRegistry();

        foreach ($registry->scanFamily() as $definition) {
            $taskKey = $definition->getLabel();

            $panelKeys = $this->schemaKeys($this->presenter()->present($definition));
            self::assertNotContains('run_all', $panelKeys, $taskKey);
            self::assertNotContains('library_ids', $panelKeys, $taskKey);
            self::assertContains('memory_limit_mb', $panelKeys, $taskKey . ' keeps the fields the panel can set');

            $apiKeys = $this->schemaKeys($this->presenter()->presentForApi($definition));
            self::assertContains('run_all', $apiKeys, $taskKey);
            self::assertContains('library_ids', $apiKeys, $taskKey);
            self::assertContains('memory_limit_mb', $apiKeys, $taskKey);
        }
    }

    /** The flag drops a field with or without the master section, and true keeps it. */
    public function testAFieldDeclaringItIsNotShownInTheTaskPickerIsLeftOutOfThePanel(): void
    {
        $schema = [
            ['key' => 'scope', 'type' => 'tag-input', 'label' => 'Scope', 'showInTaskPicker' => false],
            ['key' => 'shown', 'type' => 'checkbox', 'label' => 'Shown', 'showInTaskPicker' => true],
            ['key' => 'plain', 'type' => 'checkbox', 'label' => 'Plain'],
        ];
        $own = ['scope', 'shown', 'plain'];

        foreach ([true, false] as $sharedOptions) {
            $definition = $this->definition($schema, [], $sharedOptions);
            $panel = $this->presenter()->present($definition);
            $panelKeys = $this->schemaKeys($panel);
            $apiKeys = $this->schemaKeys($this->presenter()->presentForApi($definition));

            self::assertSame(['shown', 'plain'], array_values(array_intersect($panelKeys, $own)));
            self::assertSame($own, array_values(array_intersect($apiKeys, $own)));
            self::assertIsArray($panel['options_schema']);
            self::assertTrue(array_is_list($panel['options_schema']), 'the panel schema stays a list');
        }
    }

    public function testTheApiCatalogPresentsEveryDefinitionWithItsLaunchOnlyFields(): void
    {
        $definitions = [
            $this->definition([['key' => 'scope', 'type' => 'tag-input', 'label' => 'Scope', 'showInTaskPicker' => false]], [], false),
        ];

        $api = $this->presenter()->presentAllForApi($definitions);
        $panel = $this->presenter()->presentAll($definitions);

        self::assertCount(1, $api);
        self::assertSame(['scope'], $this->schemaKeys($api[0]));
        self::assertSame([], $this->schemaKeys($panel[0]));
    }

    /** The panel groups master fields into cards titled from MasterOptions::SECTIONS. */
    public function testMasterSectionTitlesShipWithThePayload(): void
    {
        $payload = $this->presenter()->present($this->definition([]));

        self::assertSame(MasterOptions::SECTIONS, $payload['master_sections'] ?? null);
    }

    public function testPushSwitchBaselinesIgnoreRetiredSettings(): void
    {
        $runOptions = RunOptionsFactory::with([]);
        $runOptions->applyMasterDefaults([
            'tasks.default_ask_connections_to_rescan' => '0',
        ]);
        $payload = (new TaskDefinitionPresenter($runOptions))->present($this->definition([]));

        $defaults = $payload['default_options'];
        self::assertIsArray($defaults);
        self::assertTrue($defaults['ask_connections_to_rescan']);
    }

    public function testRenameFromTemplateSelectListsTemplatePresetsOnly(): void
    {
        $template = new UiPreset(4, 'rename', 'TRaSH Standard', true, false, [
            'version'  => 1,
            'mode'     => 'template',
            'template' => '{Series Title}',
        ], '2026-01-01 00:00:00', '2026-01-01 00:00:00');
        $currentName = new UiPreset(5, 'rename', 'Scene cleanup', true, false, [
            'version' => 1,
            'mode'    => 'current_name',
            'rules'   => [],
        ], '2026-01-01 00:00:00', '2026-01-01 00:00:00');

        $repo = self::createStub(UiPresetRepository::class);
        $repo->method('getRenamePresets')->willReturn(Result::successWithArray([
            'presets'           => [$currentName, $template],
        ], 'ok'));

        $definition = (new TaskRegistry())->get(TaskKeys::of(RenameFromTemplate::class));
        self::assertNotNull($definition);

        $payload = (new TaskDefinitionPresenter(
            RunOptionsFactory::with([]),
            $repo,
            self::createStub(ResultHandler::class),
        ))->present($definition);

        $field = null;
        foreach ($this->schemaOf($payload) as $row) {
            if ($row['key'] === 'preset_id') {
                $field = $row;
                break;
            }
        }
        self::assertIsArray($field);
        $options = $field['options'] ?? null;
        self::assertIsArray($options);
        $values = [];
        foreach ($options as $option) {
            self::assertIsArray($option);
            $value = $option['value'] ?? '';
            self::assertIsString($value);
            $values[] = $value;
        }
        self::assertContains('', $values);
        self::assertContains('4', $values);
        self::assertNotContains('5', $values);
    }

    public function testCatalogsPreserveEveryDefinitionAndTaskSpecificDefaults(): void
    {
        $first = $this->definition([], ['custom' => 'declared']);
        $second = $this->definition([], [], false);
        $panel = $this->presenter()->presentAll([$first, $second]);
        $api = $this->presenter()->presentAllForApi([$first, $second]);
        self::assertCount(2, $panel);
        self::assertCount(2, $api);
        self::assertIsArray($panel[0]['default_options']);
        self::assertSame('declared', $panel[0]['default_options']['custom']);
    }

    public function testTemplatePresetOptionsKeepLabelsAndLeaveOtherFieldsAlone(): void
    {
        $definition = new TaskDefinition(TaskKeys::of(RenameFromTemplate::class), RenameFromTemplate::class, 'Rename', '', false, false, 1, 'file', [
            ['key' => 'preset_id', 'type' => 'select'],
            ['key' => 'other', 'type' => 'select', 'options' => [['value' => 'own', 'label' => 'Own']]],
        ], [], sharedOptions: false);
        $preset = new UiPreset(4, 'rename', 'Template name', false, false, ['mode' => 'template'], '', '');
        $repository = self::createStub(UiPresetRepository::class);
        $repository->method('getRenamePresets')->willReturn(Result::successWithArray(['presets' => [$preset]]));
        $presenter = new TaskDefinitionPresenter(RunOptionsFactory::with([]), $repository, self::createStub(ResultHandler::class));
        $payload = $presenter->presentForApi($definition);
        self::assertSame([
            ['key' => 'preset_id', 'type' => 'select', 'options' => [['value' => '', 'label' => 'Choose…'], ['value' => '4', 'label' => 'Template name']]],
            ['key' => 'other', 'type' => 'select', 'options' => [['value' => 'own', 'label' => 'Own']]],
        ], $payload['options_schema']);
        self::assertSame($this->definition([['key' => 'other']])->getOptionsSchema(), $this->presenter()->presentForApi($this->definition([['key' => 'other']], sharedOptions: false))['options_schema']);
    }
}
