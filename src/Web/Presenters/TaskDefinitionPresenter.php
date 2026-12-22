<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\NfoWriteGate;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Batch\Models\MissingNeed;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskNeeds;
use App\Tasks\Execution\TaskNfoPreflight;
use App\Tasks\User\Rename\RenameFromTemplate;
use App\Web\Config\SettingsDestination;
use App\Web\Services\TaskLiveNotices;

/**
 * Serializes {@see TaskDefinition}s for the Run Task panel, folding in the shared
 * master-options section.
 *
 * The master section is a presentation concern, and keeping it here is what makes it
 * safe. `TaskRegistry::all()` also feeds `CliTaskCatalog`, whose `defaults` become tier 3
 * of the option precedence chain, applied through `setScriptDefaults()`. Merging
 * Config-resolved master values into those defaults would make tier 3 carry tier-1 and
 * tier-2 values, which is a precedence inversion the moment Config is not hydrated,
 * because a baseline captured into tier 3 overrides the settings tier that hydration
 * applies. The runtime needs no such merge: every master key is an `OptionSpecRegistry`
 * overrideKey, so a posted master option reaches Config through `BatchTaskAdapter`'s
 * `setScriptDefaults($runOptions)` call.
 *
 * The registry stays the authority on what a task is, and this class answers the narrower
 * question of what the panel shows.
 */
final class TaskDefinitionPresenter
{
    public function __construct(
        private readonly RunOptions          $runOptions,
        private readonly ?UiPresetRepository $uiPresetRepository = null,
        private readonly ?ResultHandler      $resultHandler = null,
        private readonly ?TaskConnectionPreflight $connectionPreflight = null,
        private readonly ?Config $config = null,
        private readonly ?TaskNeeds $taskNeeds = null,
    ) {}

    /**
     * @param iterable<TaskDefinition> $definitions
     * @return list<array<string, mixed>>
     */
    public function presentAll(iterable $definitions): array
    {
        $payload = [];
        foreach ($definitions as $definition) {
            $payload[] = $this->present($definition);
        }

        return $payload;
    }

    /**
     * The fields the pages read before Run Task opens, for the pinned tasks and the row labels.
     *
     * `has_options` tells a pinned click whether it launches at once or opens the configure step.
     *
     * @param iterable<TaskDefinition> $definitions
     * @return list<array<string, mixed>>
     */
    public function presentSummaries(iterable $definitions): array
    {
        $summaries = [];
        foreach ($definitions as $definition) {
            $payload = $this->present($definition);
            $summary = array_intersect_key($payload, array_flip([
                'key', 'label', 'icon', 'task_picker_eligible', 'requires_plan',
                'supports_multi_select', 'writes_files', 'labels', 'connection_refusal', 'connection_fix', 'setting_refusal', 'setting_refusal_link', 'tool_refusal', 'tool_fix', 'needs_notice',
                'targets_table_view', 'fixed_target',
            ]));
            $summary['has_options'] = $payload['options_schema'] !== [];
            $summaries[] = $summary;
        }

        return $summaries;
    }

    /**
     * The API's catalog, which also lists the fields a launch accepts and the panel skips.
     *
     * @param iterable<TaskDefinition> $definitions
     * @return list<array<string, mixed>>
     */
    public function presentAllForApi(iterable $definitions): array
    {
        $payload = [];
        foreach ($definitions as $definition) {
            $payload[] = $this->presentForApi($definition);
        }

        return $payload;
    }

    /**
     * The panel payload, with the task's labels and `connection_refusal`, the reason a task
     * whose connection is missing cannot run or "". `connection_fix` is how its reader starts,
     * such as "Add one". `setting_refusal` is the sentence that refuses a task a setting keeps from
     * running, as Allow Tabularr to Write NFO Files keeps Write NFO Files, or "", and
     * `setting_refusal_link` names the settings page it names, with the address of the setting, so the
     * tile links it. `tool_refusal` names each tool the task's every file needs that cannot run, which
     * keeps the task from launching, and `tool_fix` where to install it, or both are "".
     * `needs_notice` names each tool some files need and each model the task needs that is not
     * installed, with the step that installs it, while the task stays launchable, or "". A field declaring
     * `'showInTaskPicker' => false` is left out, because another step of the launch
     * already sets it.
     *
     * @return array<string, mixed>
     */
    public function present(TaskDefinition $definition): array
    {
        $payload = $this->presentForApi($definition);
        $payload['live_notices'] = TaskLiveNotices::has($definition->getClassName());
        $payload['labels'] = TaskLabels::of($definition, $this->connectionPreflight?->connectedServices($definition) ?? []);
        // Words Run Task's search matches beside the name and the description, which nobody sees.
        $payload['search_terms'] = $definition->searchTerms();
        $payload['connection_refusal'] = $this->connectionPreflight?->missing($definition) ?? '';
        $payload['connection_fix'] = $payload['connection_refusal'] !== '' ? $this->connectionPreflight?->fix($definition) ?? '' : '';
        $payload['setting_refusal'] = $this->config === null ? '' : TaskNfoPreflight::refusal($definition, $this->config) ?? '';
        $payload['setting_refusal_link'] = $payload['setting_refusal'] === '' ? null : [
            'page' => SettingsDestination::Scanning->label(),
            'href' => AppLink::url(SettingsDestination::Scanning, NfoWriteGate::SETTING, NfoWriteGate::SECTION),
        ];
        $required = $this->taskNeeds?->requiredMissing($definition) ?? [];
        $payload['tool_refusal'] = implode('. ', array_map(static fn(MissingNeed $need): string => $need->cause, $required));
        $payload['tool_fix'] = implode(' ', array_values(array_unique(array_map(static fn(MissingNeed $need): string => $need->step, $required))));
        // The other needs are named beside a tool that keeps the task from launching, which they
        // never repeat, so one visit to Media Tools mends every one of them.
        $payload['needs_notice'] = self::needsNotice($this->taskNeeds?->missing($definition) ?? []);
        $schema = $payload['options_schema'] ?? [];
        $payload['options_schema'] = TaskOptionNames::marked(array_map($this->withConnectedChoices(...), array_values(array_filter(
            is_array($schema) ? $schema : [],
            static fn(mixed $field): bool => !is_array($field) || ($field['showInTaskPicker'] ?? true) !== false,
        ))));

        return $payload;
    }

    /**
     * The sentences that name each missing tool or model with the step that installs it, or "" when
     * nothing is missing. See {@see MissingNeed::sentences()}.
     *
     * @param list<MissingNeed> $needs
     */
    private static function needsNotice(array $needs): string
    {
        return MissingNeed::sentences($needs);
    }

    /** @return array<string, mixed> */
    public function presentForApi(TaskDefinition $definition): array
    {
        $payload = $definition->toArray();
        $payload['has_master_options'] = $definition->hasMasterOptions();

        if (!$definition->hasMasterOptions()) {
            // A task without the shared options that still accepts a dry run gets the Live and
            // Dry Run switch, which reads the `mode` field, and none of the other shared options.
            $mode = array_values(array_filter(
                $definition->getMasterOptionsSchema(),
                static fn(array $field): bool => ($field['section'] ?? '') === MasterOptions::MODE_SECTION,
            ));
            $own = $payload['options_schema'] ?? [];
            $payload['options_schema'] = $this->withTemplatePresetChoices(
                $definition,
                $mode === [] ? $own : array_merge(is_array($own) ? array_values($own) : [], $mode),
            );
            if ($mode !== []) {
                $defaults = is_array($payload['default_options'] ?? null) ? $payload['default_options'] : [];
                $payload['default_options'] = $defaults + ['dry_run' => $this->runOptions->isDryRun()];
            }

            return $payload;
        }

        $hidden = $definition->getHiddenMasterOptions();

        // Master fields are appended, so a task's own options render first and the
        // shared section sits below them. The picker splits on `group` and places the
        // master fields by `section`, titled from this ordered map.
        $payload['options_schema'] = $this->withTemplatePresetChoices(
            $definition,
            array_merge(
                $this->taskOwnedFields($definition, $hidden),
                $definition->getMasterOptionsSchema(),
            ),
        );
        $payload['master_sections'] = MasterOptions::SECTIONS;

        // The effective values, resolving the baseline, then the settings, then the
        // task's own defaults, so the panel opens showing what the run does. The task's
        // declared defaults win where it states one, which is why this merges under them
        // rather than over.
        $payload['default_options'] = array_merge(
            MasterOptions::resolveDefaults($definition->getDefaultOptions(), $this->runOptions, $hidden),
            $definition->getDefaultOptions(),
        );

        return $payload;
    }

    /**
     * The task's own fields, minus any that restate a master field.
     *
     * A task that declares `skip_processed` itself would otherwise render it twice, once
     * in its own section and once in the shared one. The picker collects by iterating
     * inputs in document order, assigning `options[key]` as it goes, and the master copy
     * renders last, so it wins and checking the visible task-section box does nothing. The
     * master section is the one authority for these keys, so the task's restatement is the
     * copy that goes.
     *
     * A task keeps its `defaults` entry for a master key, which is its baseline filter
     * such as `include_extensions`, and only the duplicate field is dropped.
     * `TaskOptionSchemaContractTest` fails the build on a restatement, so this should have
     * no work to do. It is here so a task added without reading that test still renders a
     * correct panel.
     *
     * @param list<string> $hidden
     * @return list<mixed> Schema rows, passed through as declared (the registry types
     *                     them as mixed, and this is not the place to reinterpret them).
     */
    private function taskOwnedFields(TaskDefinition $definition, array $hidden): array
    {
        $rendered = array_diff(MasterOptions::keys(), $hidden);

        $fields = [];
        foreach ($definition->getOptionsSchema() as $field) {
            $key = is_array($field) ? Cast::toString($field['key'] ?? '') : '';
            if ($key !== '' && in_array($key, $rendered, true)) {
                continue;
            }
            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * A field without the choices whose `connections` names no connected type, as Write Artwork
     * Files' Artwork Source names each source, so Run Task offers only a source that can answer.
     */
    private function withConnectedChoices(mixed $field): mixed
    {
        if (!is_array($field) || !is_array($field['options'] ?? null) || $this->connectionPreflight === null) {
            return $field;
        }
        $kept = [];
        foreach ($field['options'] as $option) {
            $types = is_array($option) ? $option['connections'] ?? null : null;
            if (is_array($types) && !$this->connectionPreflight->anyConnected(array_values(array_map(Cast::toString(...), $types)))) {
                continue;
            }
            $kept[] = $option;
        }
        $field['options'] = $kept;

        return $field;
    }

    /**
     * Fills the Template Preset select with live Template rename presets.
     *
     * @param mixed $schema
     * @return mixed
     */
    private function withTemplatePresetChoices(TaskDefinition $definition, mixed $schema): mixed
    {
        if ($definition->getClassName() !== RenameFromTemplate::class || !is_array($schema) || $this->uiPresetRepository === null) {
            return $schema;
        }

        $loaded = $this->uiPresetRepository->getRenamePresets();
        if ($this->resultHandler !== null) {
            $loaded->log($this->resultHandler, __METHOD__);
        }
        if ($loaded->isFailure()) {
            return $schema;
        }

        $state = $loaded->getValue();
        $presets = is_array($state) ? ($state['presets'] ?? []) : [];
        if (!is_array($presets)) {
            return $schema;
        }

        $choices = [['value' => '', 'label' => 'Choose…']];
        foreach ($presets as $preset) {
            if (!$preset instanceof UiPreset) {
                continue;
            }
            if (Cast::toString($preset->config['mode'] ?? '') !== 'template') {
                continue;
            }
            $choices[] = ['value' => (string) $preset->id, 'label' => $preset->name];
        }

        $out = [];
        foreach ($schema as $field) {
            if (is_array($field) && Cast::toString($field['key'] ?? '') === 'preset_id') {
                $field['options'] = $choices;
            }
            $out[] = $field;
        }

        return $out;
    }
}
