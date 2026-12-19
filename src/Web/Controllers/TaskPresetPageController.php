<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\References\ReferenceDirectory;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\Models\TaskPresetImport;
use App\Tasks\Execution\Models\TaskPresetUsage;
use App\Tasks\Execution\TaskOptionReferences;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskPresetTransfer;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\TaskChoiceOptions;
use App\Web\Presenters\TaskDefinitionPresenter;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;

/**
 * The Task Presets settings page, which lists every task preset grouped by its task.
 *
 * The page holds no form. Its row actions and the New Preset dialog write through the
 * `/ui/tasks/presets/*` endpoints, and `app/settings-task-presets` then asks
 * {@see listPartial()} for the list again. The Import Preset dialog previews a pasted JSON
 * string through {@see importPreview()} and saves it through {@see import()}.
 */
final class TaskPresetPageController
{
    public function __construct(
        private readonly TaskPresetRepository    $taskPresetRepository,
        private readonly TaskRegistry            $taskRegistry,
        private readonly TaskDefinitionPresenter $taskDefinitionPresenter,
        private readonly ViewRenderer            $viewRenderer,
        private readonly CsrfService             $csrfService,
        private readonly ResultHandler           $resultHandler,
        private readonly MercureSettings         $mercureSettings,
        private readonly TaskPresetTransfer      $taskPresetTransfer,
        private readonly TaskOptionReferences    $optionReferences,
        private readonly ReferenceDirectory      $references,
        private readonly LoggerInterface         $logger,
    ) {}

    public function index(Request $request): Response
    {
        $content = $this->viewRenderer->render('pages/settings/task-presets.php', [
            ...$this->listData(),
            'taskKinds' => TaskChoiceOptions::kinds($this->presetTaskOptions(), 'New Preset'),
        ]);

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'   => 'Task Presets',
            'activeNav'   => 'task-presets',
            'contentHtml' => $content,
            'csrfToken'   => $this->csrfService->ensureSessionToken(),
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]));
    }

    public function listPartial(Request $request): Response
    {
        return Response::html($this->renderList());
    }

    /**
     * The Import Preset dialog's preview of the pasted JSON: the preset it would save, under
     * its final name, with the options left out, or why the JSON is refused.
     */
    public function importPreview(Request $request): Response
    {
        $json = trim($request->getStringInput('preset_json'));
        if ($json === '') {
            return Response::html('');
        }
        $read = $this->taskPresetTransfer->read($json)->log($this->resultHandler, __METHOD__);

        $preview = $read->isSuccess() ? $read->getValue() : null;

        return Response::html($this->viewRenderer->render('partials/settings/task-presets/import-preview.php', [
            'preview'    => $preview,
            'optionRows' => $preview !== null ? $this->optionRows($preview) : [],
            'error'      => $read->isFailure() ? ReaderMessage::of($read) : '',
        ]));
    }

    /**
     * Each option the import keeps, as its field label and its value in words. An option of row
     * ids shows what they name. An option no field declares, such as the Edit Tracks recipe, is
     * named from its key.
     *
     * @return list<array{label: string, value: string}>
     */
    private function optionRows(TaskPresetImport $preview): array
    {
        $definition = $this->taskRegistry->get($preview->taskKey);
        $fields = $definition !== null ? LaunchOptionSanitizer::fieldsByKey($definition) : [];
        $index = $this->references->index()->log($this->resultHandler, __METHOD__);
        $names = $index->isSuccess() ? $this->optionReferences->names($preview->taskKey, $preview->options, $index->getValue()) : [];
        $rows = [];
        foreach ($preview->options as $key => $value) {
            $value = $names[$key] ?? $value;
            $label = $fields[$key]['label'] ?? null;
            $rows[] = [
                'label' => is_string($label) && trim($label) !== '' ? trim($label) : ucwords(str_replace('_', ' ', $key)),
                'value' => match (true) {
                    is_bool($value) => $value ? 'On' : 'Off',
                    is_array($value) && array_is_list($value) && array_filter($value, 'is_string') === $value => $value === [] ? 'None' : implode(', ', $value),
                    is_scalar($value) => (string) $value,
                    default => mb_strimwidth(Json::encodeValue($value) ?? '', 0, 120, '…'),
                },
            ];
        }

        return $rows;
    }

    /** Saves the pasted JSON as a new user preset and answers with its final name. */
    public function import(Request $request): Response
    {
        $imported = $this->taskPresetTransfer->import($request->getStringInput('preset_json'))->log($this->resultHandler, __METHOD__);
        if ($imported->isInvalidArgumentFailure()) {
            $this->logger->notice('import refused the preset JSON error=' . $imported->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($imported)], 400);
        }
        if ($imported->isFailure()) {
            $this->logger->error('import failed error=' . $imported->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($imported)], 500);
        }
        $preset = $imported->getValue();

        return Response::json(['ok' => true, 'data' => [
            'preset_id'   => $preset->presetId,
            'preset_name' => $preset->finalName,
            'problems'    => $preset->problems,
        ]], 201);
    }

    /** The preset table, grouped by task, or the read failure above an empty list. */
    private function renderList(): string
    {
        return $this->viewRenderer->render('partials/settings/task-presets/preset-list.php', $this->listData());
    }

    /**
     * The list partial's groups and read failure, which the page includes it with too.
     *
     * @return array{groups: list<array{taskKey: string, label: string, icon: string, unused: string, rows: list<array{preset: TaskPreset, usage: TaskPresetUsage}>}>, error: string}
     */
    private function listData(): array
    {
        $presets = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        $usage = $this->taskPresetRepository->usageByPreset()->log($this->resultHandler, __METHOD__);

        return [
            'groups' => $presets->isSuccess() ? $this->groups($presets->getValue(), $usage->isSuccess() ? $usage->getValue() : []) : [],
            'error'  => $presets->isFailure() ? ReaderMessage::of($presets) : ($usage->isFailure() ? ReaderMessage::of($usage) : ''),
        ];
    }

    /**
     * The presets of each task, the tasks in label order and the presets in name order, as
     * `listAll()` returns them. A preset of a retired task is grouped under the task's name,
     * which says it is no longer a task, and a key no task ever had is its own label. A preset
     * of a task that nothing can start with a preset stays in the list, because a person made
     * it, and `unused` says that nothing can use it.
     *
     * @param list<TaskPreset> $presets
     * @param array<int, TaskPresetUsage> $usage
     * @return list<array{taskKey: string, label: string, icon: string, unused: string, rows: list<array{preset: TaskPreset, usage: TaskPresetUsage}>}>
     */
    private function groups(array $presets, array $usage): array
    {
        $groups = [];
        foreach ($presets as $preset) {
            $definition = $this->taskRegistry->get($preset->taskKey);
            $groups[$preset->taskKey] ??= [
                'taskKey' => $preset->taskKey,
                'label'   => $definition?->getLabel() ?? $this->taskRegistry->nameOf($preset->taskKey) . ($this->taskRegistry->isRetired($preset->taskKey) ? ', no longer a task' : ''),
                'icon'    => $definition?->getIcon() ?? '',
                'unused'  => $definition !== null && !$definition->takesPresets()
                    ? NameMark::fromStars('Nothing can use this preset, because *Run Task*, a schedule, and a trigger cannot start ') . $definition->getLabel() . ' with a preset.'
                    : '',
                'rows'    => [],
            ];
            $groups[$preset->taskKey]['rows'][] = ['preset' => $preset, 'usage' => $usage[$preset->id] ?? new TaskPresetUsage()];
        }
        uasort($groups, static fn(array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return array_values($groups);
    }

    /**
     * The tasks the New Preset dialog offers: every task that something can start with a
     * preset, {@see \App\Tasks\Execution\Models\TaskDefinition::takesPresets()}, and whose
     * preset dialog shows at least one option, because a preset of a task with none would
     * store nothing.
     *
     * @return array<string, array{label: string, category: string, icon: string, description: string}>
     */
    private function presetTaskOptions(): array
    {
        return TaskChoiceOptions::tasks(array_filter(
            $this->taskRegistry->all(),
            fn($definition): bool => $definition->takesPresets()
                && ($this->taskDefinitionPresenter->present($definition)['options_schema'] ?? []) !== [],
        ));
    }
}
