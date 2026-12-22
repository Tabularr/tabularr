<?php

declare(strict_types=1);

/**
 * Writes site/data/tasks.json, the facts every built-in task declares, for the manual's task pages.
 *
 * A task page places a block such as `<!-- task:options dca621c0 -->`, and the site renders it
 * from this file, so an option's label, default or range cannot drift from the code. Run this
 * after changing a task's declaration, and commit the result. `TaskCatalogExportTest` builds
 * the file in memory and compares it, so a stale copy fails the build.
 *
 *     php tools/export-task-catalog.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Cli\RunOptions;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Process\ExternalTool;
use App\Core\Utils\NameMark;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskCategories;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Web\Presenters\TaskLabels;
use App\Web\Presenters\TaskOptionNames;

/**
 * The catalog: the run options and engine skips tasks share, then every built-in task by key.
 *
 * A task names the shared rows it takes by key, so the file states each once. A `when`
 * sentence is Markdown, because the page renders it as written. Script tasks are left out,
 * because a script's author documents their own task.
 *
 * @return array{run_options: array<string, array<string, mixed>>, skips: array<string, array{reason: string, when: string}>, tasks: array<string, array<string, mixed>>}
 */
function site_task_catalog(string $repository): array
{
    $root   = (string) realpath($repository);
    $tasks  = [];
    $shared = [];
    foreach ((new TaskRegistry())->builtIn() as $key => $definition) {
        $tasks[$key] = site_task_entry($definition, $root);
        foreach ($definition->getMasterOptionsSchema() as $field) {
            $shared[(string) $field['key']] ??= site_task_run_option($field);
        }
    }
    ksort($tasks);
    // In the order of their keys, rather than the order the first task to declare each gives them,
    // so a new task changes the list only by the options it adds.
    ksort($shared);

    // The order of the categories is one list for all tasks, so a change to it changes no task's
    // entry and lists no task page as one to review.
    return ['category_order' => TaskCategories::ORDER, 'run_options' => $shared, 'skips' => site_task_engine_skip_reasons(), 'tasks' => $tasks];
}

/**
 * One task's entry. `own_skips` is present only on a task that declares its own reasons.
 *
 * @return array<string, mixed>
 */
function site_task_entry(TaskDefinition $definition, string $root): array
{
    $attribute = site_task_attribute($definition->getClassName());
    $defaults  = $definition->getDefaultOptions();
    $batch     = !$definition->isSystemTask();
    // The run options a panel draws, which are the ones the manual lists.
    $master    = array_values(array_filter(
        $definition->getMasterOptionsSchema(),
        static fn(array $field): bool => ($field['showInTaskPicker'] ?? true) !== false,
    ));

    $changes = [
        'writes_files'                  => $definition->writesFiles(),
        'mutates_files'                 => $definition->mutatesFiles(),
        'stages_output'                 => $definition->stagesOutput(),
        'reversible'                    => $definition->offersUndo(),
        'leaves_disc_trees_whole'       => $attribute?->leavesDiscTreesWhole ?? false,
        'resolves_sidecars'             => $definition->resolvesSidecars(),
        'accepts_outside_library_paths' => $definition->acceptsOutsideLibraryPaths(),
        'result_profile'                => $definition->getResultProfile()->value,
    ];

    $ownSkips = site_task_own_skips($definition->getClassName());
    $connections = TaskConnectionPreflight::servingLabels($definition);

    return [
        'label'       => $definition->getLabel(),
        'description' => $definition->getDescription(),
        'notice'      => $definition->getNotice()['message'] ?? '',
        'category'    => $definition->getCategory(),
        'labels'      => TaskLabels::of($definition),
        // Only a task that declares search terms carries them, so a task without any keeps its entry.
        ...($definition->searchTerms() === [] ? [] : ['search_terms' => $definition->searchTerms()]),
        'scope'       => $definition->getScope(),
        'class_file'  => site_task_class_file($definition->getClassName(), $root),
        'launch'      => [
            'picker'        => $definition->isTaskPickerEligible(),
            'requires_plan' => $definition->requiresPlan(),
        ],
        'changes'     => $changes,
        'needs'       => [
            'required_tools' => array_map(
                static fn(ExternalTool $tool): array => ['name' => $tool->label(), 'setting' => $tool->settingKey()],
                $definition->getRequiredTools(),
            ),
            'tools_for'      => site_task_tools_for($definition),
            'file_types'     => $batch ? array_values(array_map('strval', (array) ($defaults['include_extensions'] ?? []))) : [],
            ...($connections !== [] ? ['required_connections' => $connections] : []),
        ],
        'options'         => site_task_options($definition->getOptionsSchema(), $defaults),
        'run_options'     => array_map(static fn(array $field): string => (string) $field['key'], $master),
        'run_defaults'    => site_task_run_defaults($master, $defaults),
        'presets'         => site_task_presets($definition, $defaults),
        'requires_one_of' => $definition->getRequiresOneOf(),
        'skips'           => $batch ? site_task_engine_skips($changes, $master, $definition->getToolsFor() !== [], $definition->getClassName() === AcceptStagedOutput::class) : [],
        ...($ownSkips !== [] ? ['own_skips' => $ownSkips] : []),
    ];
}

/**
 * The tools a task runs for some files only, each with the files that need it, in the order the
 * task declares them.
 *
 * @return list<array{files: string, tools: list<array{name: string, setting: string}>}>
 */
function site_task_tools_for(TaskDefinition $definition): array
{
    $uses = [];
    foreach ($definition->getToolsFor() as $files => $tools) {
        $uses[] = [
            'files' => $files,
            'tools' => array_map(static fn(ExternalTool $tool): array => ['name' => $tool->label(), 'setting' => $tool->settingKey()], $tools),
        ];
    }

    return $uses;
}

/** The `#[Task]` attribute of a user task, or null for a system task, which has none. */
function site_task_attribute(string $class): ?Task
{
    if (!class_exists($class)) {
        return null;
    }
    $attributes = (new ReflectionClass($class))->getAttributes(Task::class);

    return $attributes === [] ? null : $attributes[0]->newInstance();
}

/** The class's file, relative to the repository, with forward slashes. */
function site_task_class_file(string $class, string $root): string
{
    $file = class_exists($class) ? (new ReflectionClass($class))->getFileName() : false;
    if ($file === false) {
        return '';
    }
    $file = str_replace('\\', '/', (string) realpath($file));
    $root = str_replace('\\', '/', $root) . '/';

    return str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
}

/**
 * The task's own options in panel order, each with its default. A field states `heading`,
 * `folded` and `in_picker` only where it departs from no heading, unfolded and listed, and `names`
 * only where its description or warning mentions another option, a choice, or its own choice,
 * which the task page marks as Run Task does through TaskOptionNames. A number states
 * `zero_label` when its 0 has a name of its own, such as No Limit, which the task page gives as
 * the default in place of the 0, as Run Task does. A field states `filled_by_page` when its default is below its minimum, because the option then names a row
 * that the page starting the task always fills in, such as the file a restore puts back, and
 * the task page shows that rather than a default the option refuses.
 *
 * @param array<int|string, mixed> $schema
 * @param array<int|string, mixed> $defaults
 * @return list<array<string, mixed>>
 */
function site_task_options(array $schema, array $defaults): array
{
    $options = [];
    foreach (TaskOptionNames::marked(array_values($schema)) as $field) {
        if (!is_array($field) || !is_string($field['key'] ?? null)) {
            continue;
        }
        $key    = $field['key'];
        $option = [
            'key'         => $key,
            'label'       => (string) ($field['label'] ?? $key),
            'type'        => (string) ($field['type'] ?? 'text'),
            'description' => (string) ($field['description'] ?? ''),
            'default'     => $defaults[$key] ?? null,
        ];
        if (is_string($field['warning'] ?? null) && $field['warning'] !== '') {
            $option['warning'] = $field['warning'];
        }
        if (is_string($field['heading'] ?? null) && $field['heading'] !== '') {
            $option['heading'] = $field['heading'];
        }
        if (is_array($field['names'] ?? null) && $field['names'] !== []) {
            $option['names'] = array_values(array_filter($field['names'], 'is_string'));
        }
        if (($field['folded'] ?? false) === true) {
            $option['folded'] = true;
        }
        if (($field['showInTaskPicker'] ?? true) === false) {
            $option['in_picker'] = false;
        }
        foreach (['min', 'max', 'step'] as $bound) {
            if (is_int($field[$bound] ?? null) || is_float($field[$bound] ?? null)) {
                $option[$bound] = $field[$bound];
            }
        }
        if (is_string($field['unit'] ?? null)) {
            $option['unit'] = $field['unit'];
        }
        if (is_string($field['zero_label'] ?? null) && $field['zero_label'] !== '') {
            $option['zero_label'] = $field['zero_label'];
        }
        if (site_task_option_filled_by_page($option)) {
            $option['filled_by_page'] = true;
        }
        if (is_array($field['options'] ?? null)) {
            $option['choices'] = site_task_choices($field['options']);
        }
        $options[] = $option;
    }

    return $options;
}

/**
 * Whether the page that starts the task fills the option in, which a number default below the
 * option's minimum shows, since a run on that default would be refused.
 *
 * @param array<string, mixed> $option
 */
function site_task_option_filled_by_page(array $option): bool
{
    $default = $option['default'] ?? null;
    $min     = $option['min'] ?? null;

    return (is_int($default) || is_float($default)) && (is_int($min) || is_float($min)) && $default < $min;
}

/**
 * A select field's choices, as value and label, whether declared as pairs or as plain values.
 *
 * @param array<int|string, mixed> $choices
 * @return list<array{value: string, label: string}>
 */
function site_task_choices(array $choices): array
{
    $list = [];
    foreach ($choices as $choice) {
        if (is_array($choice)) {
            $value  = (string) ($choice['value'] ?? '');
            $list[] = ['value' => $value, 'label' => (string) ($choice['label'] ?? $value)];
        } elseif (is_scalar($choice)) {
            $list[] = ['value' => (string) $choice, 'label' => (string) $choice];
        }
    }

    return $list;
}

/**
 * One run option as every task that shows it shares it, with the Settings, Tasks row that sets
 * its default when one does, from `RunOptions::MASTER_DEFAULT_SETTINGS`.
 *
 * @param array<string, mixed> $field
 * @return array{label: string, type: string, section: string, folded: bool, unit: string, setting: string}
 */
function site_task_run_option(array $field): array
{
    $key      = (string) $field['key'];
    $settings = array_flip(RunOptions::MASTER_DEFAULT_SETTINGS);

    return [
        'label'   => (string) ($field['label'] ?? $key),
        'type'    => (string) ($field['type'] ?? 'text'),
        'section' => (string) ($field['section'] ?? ''),
        'folded'  => ($field['folded'] ?? false) === true,
        'unit'    => is_string($field['unit'] ?? null) ? $field['unit'] : '',
        'setting' => $settings[$key] ?? '',
    ];
}

/**
 * The defaults the task itself gives the run options it shows, which outrank Settings, Tasks.
 *
 * @param list<array<string, mixed>> $master
 * @param array<int|string, mixed> $defaults
 * @return array<string, mixed>
 */
function site_task_run_defaults(array $master, array $defaults): array
{
    $own = [];
    foreach ($master as $field) {
        $key = (string) ($field['key'] ?? '');
        if ($key !== '' && array_key_exists($key, $defaults)) {
            $own[$key] = $defaults[$key];
        }
    }

    return $own;
}

/**
 * Each built-in preset, with the options it sets to something other than the task's default.
 *
 * @param array<int|string, mixed> $defaults
 * @return list<array{key: string, name: string, description: string, changes: array<string, mixed>}>
 */
function site_task_presets(TaskDefinition $definition, array $defaults): array
{
    $presets = [];
    foreach ($definition->getBuiltInPresets() as $preset) {
        $changes = [];
        foreach ($preset->options as $key => $value) {
            if (json_encode($value) !== json_encode($defaults[$key] ?? null)) {
                $changes[(string) $key] = $value;
            }
        }
        $presets[] = ['key' => $preset->key, 'name' => $preset->name, 'description' => $preset->description, 'changes' => $changes];
    }

    return $presets;
}

/**
 * The reasons the task engine passes over a file before the task sees it, by id. Each
 * `reason` is the text the task monitor shows.
 *
 * @return array<string, array{reason: string, when: string}>
 */
function site_task_engine_skip_reasons(): array
{
    return [
        'not-found'       => ['reason' => FileReport::REASON_NOT_FOUND, 'when' => 'The file is gone by the time the task reaches it.'],
        'disc-tree'       => ['reason' => FileReport::REASON_DISC_TREE, 'when' => "The file is part of a film's BDMV or VIDEO_TS folder, which plays only as a whole."],
        'hidden'          => ['reason' => FileReport::REASON_HIDDEN, 'when' => 'The file name starts with a dot.'],
        'staged'          => ['reason' => FileReport::REASON_STAGED, 'when' => "This task's earlier output for the file waits in [Staged Files](/manual/tasks/staged-files)."],
        'staged-by-other-task' => ['reason' => sprintf(FileReport::REASON_STAGED_BY_OTHER_TASK, '(task)'), 'when' => "Another task's output for the file waits in [Staged Files](/manual/tasks/staged-files), and a change to the file would leave that output with nothing to replace."],
        'rejected'        => ['reason' => 'Rejected on (date), so this task skips it', 'when' => "You rejected this task's output for the file and chose to skip it on later runs."],
        'in-use'          => ['reason' => FileReport::REASON_IN_USE, 'when' => '*Skip Files in Use* is on and another program is writing, encoding or playing the file. The next run tries it again.'],
        'processed'       => ['reason' => FileReport::REASON_PROCESSED, 'when' => '*Skip Processed Files* is on and this task already handled the file.'],
        'filtered'        => ['reason' => FileReport::REASON_FILTERED, 'when' => "A file filter of the run leaves the file out, such as the task's default extensions."],
        'outside-library' => ['reason' => FileReport::REASON_OUTSIDE_LIBRARY, 'when' => 'The file is outside every library.'],
        'protected'       => ['reason' => 'Protected by the safety policy (name)', 'when' => "A [safety policy](/manual/settings/title-tags#safety-policies) protects the file's title from this run."],
        'read-only'       => ['reason' => 'Library access is read only', 'when' => "{setting:library_read_only} is Read Only, the file's library is read only, or Tabularr cannot write to it."],
        'gone'            => ['reason' => FileReport::REASON_GONE_BEFORE_CHANGE, 'when' => 'Another program moved or deleted the file after the task looked at it and before it changed it.'],
        'run-time-limit'  => ['reason' => FileReport::REASON_RUN_TIME_LIMIT, 'when' => '*Time Limit Per Run* ran out before the task reached the file.'],
        'tool'            => ['reason' => sprintf(FileReport::REASON_TOOL_CANNOT_RUN, '(tool)'), 'when' => 'The file needs a tool from What it needs that cannot run on this machine. A tool that is not installed reads as such, and the line below says where to install it or set its location. The file is blocked, so Retry Blocked runs it again once the tool runs.'],
    ];
}

/**
 * The ids of the engine's reasons this task's declarations make possible, in the order the
 * engine checks them.
 *
 * @param array<string, mixed> $changes
 * @param list<array<string, mixed>> $master
 * @return list<string>
 */
function site_task_engine_skips(array $changes, array $master, bool $toolsForSomeFiles = false, bool $installsStagedOutputs = false): array
{
    $shown = array_flip(array_map(static fn(array $field): string => (string) ($field['key'] ?? ''), $master));

    return array_values(array_filter([
        'not-found',
        $changes['leaves_disc_trees_whole'] === true ? 'disc-tree' : null,
        'hidden',
        $changes['stages_output'] === true ? 'staged' : null,
        $changes['mutates_files'] === true && !$installsStagedOutputs ? 'staged-by-other-task' : null,
        $changes['stages_output'] === true ? 'rejected' : null,
        isset($shown['check_file_use']) ? 'in-use' : null,
        isset($shown['skip_processed']) ? 'processed' : null,
        isset($shown['include_extensions']) ? 'filtered' : null,
        $changes['accepts_outside_library_paths'] !== true ? 'outside-library' : null,
        $changes['writes_files'] === true && $changes['mutates_files'] === true ? 'protected' : null,
        $changes['writes_files'] === true ? 'read-only' : null,
        $changes['mutates_files'] === true ? 'gone' : null,
        'run-time-limit',
        $toolsForSomeFiles ? 'tool' : null,
    ], static fn(?string $id): bool => $id !== null));
}

/**
 * The task's own reasons for leaving a file as it was: each string constant carrying
 * `#[SkipReason]` on its class, a parent or a trait either uses, the class's own first. A
 * reason keeps its `{name}` placeholders, and the page shows each in parentheses.
 *
 * @return list<array{reason: string, when: string}>
 */
function site_task_own_skips(string $class): array
{
    if (!class_exists($class)) {
        return [];
    }
    $skips = [];
    $seen  = [];
    for ($reflection = new ReflectionClass($class); $reflection !== false; $reflection = $reflection->getParentClass()) {
        foreach ($reflection->getReflectionConstants() as $constant) {
            $attributes = $constant->getAttributes(SkipReason::class);
            $reason     = $constant->getValue();
            if ($attributes === [] || isset($seen[$constant->getName()]) || !is_string($reason)) {
                continue;
            }
            $seen[$constant->getName()] = true;
            $skips[] = ['reason' => $reason, 'when' => $attributes[0]->newInstance()->when];
        }
    }

    return $skips;
}

/**
 * The catalog with each name the app marks for its pages written between asterisks, as a manual
 * page writes it, and a `title`, which the site shows as a tooltip, with its words alone. A mark is
 * a character a font draws as nothing, so the site would show the name plain.
 */
function site_task_catalog_marks(mixed $value, string|int $key = ''): mixed
{
    if (is_string($value)) {
        return $key === 'title' ? NameMark::plain($value) : NameMark::stars($value);
    }
    if (!is_array($value)) {
        return $value;
    }
    foreach ($value as $inner => $item) {
        $value[$inner] = site_task_catalog_marks($item, $inner);
    }

    return $value;
}

/**
 * The file's bytes: JSON with LF endings and a final newline, one task to a block of lines so
 * a change to one task reads as a change to its lines alone.
 */
function site_task_catalog_json(string $repository): string
{
    return json_encode(
        site_task_catalog_marks(site_task_catalog($repository)),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
    ) . "\n";
}

$invokedAs = $_SERVER['argv'] ?? [];
$isDirectRun = PHP_SAPI === 'cli'
    && is_array($invokedAs)
    && isset($invokedAs[0])
    && is_string($invokedAs[0])
    && realpath($invokedAs[0]) === realpath(__FILE__);

if ($isDirectRun) {
    // This script boots no container, so it installs the connection types Bootstrap would.
    ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    $repository = dirname(__DIR__);
    $target     = $repository . '/site/data/tasks.json';

    $bytes = file_put_contents($target, site_task_catalog_json($repository));
    if ($bytes === false) {
        fwrite(STDERR, "Failed to write {$target}\n");
        exit(1);
    }

    printf("Wrote %d tasks to site/data/tasks.json (%d bytes)\n", count(site_task_catalog($repository)['tasks']), $bytes);
}
