<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskCategories;
use App\Web\Config\Icon;

/**
 * The task choices of a dialog that picks a task, as the kind picker's task types.
 *
 * The schedule dialog and the New Preset dialog both ask for the type first and then one of
 * its tasks, because one list of every task is a list nobody reads.
 */
final class TaskChoiceOptions
{
    /**
     * What each type's tasks do, on its card and as the lead of its page. A category no task
     * has declared before shows no line until it gets one here. Move, copy, rename, and trash
     * start from their own dialogs and never from a type, so no line names them.
     */
    private const array LINES = [
        'audio'       => 'Add, extract, remove, and repair the audio tracks in video files, and mark what they are.',
        'check'       => 'List video files that fail to decode, subtitles tagged with the wrong language, and files whose bytes changed since their checksums were recorded.',
        'connections' => 'Tag titles, set their audio languages, and add lost titles back in your media managers, or ask your connections to rescan them.',
        'convert'     => 'Remux files, change their container, convert or remove their Dolby Vision, or pull their video into a file of its own.',
        'edit'        => 'Reorder, remove, and retag the tracks inside video files.',
        'export'      => 'Save the media table as a CSV file.',
        'find'        => 'List files and seasons that match a condition, such as a high bitrate or mixed resolutions.',
        'fix'         => 'Repair containers, durations, and track statistics that players stumble on.',
        'general'     => 'Run the tasks that belong to no other type.',
        'manage'      => 'Join and split video files, move episodes into season folders, and remove release leftovers and empty folders.',
        'metadata'    => 'Tell media servers and players what your videos and music are, and keep the titles and summaries a media server shows.',
        'rename'      => 'Rebuild filenames and folder names from metadata, templates, or the media manager.',
        'report'      => "List what the library holds and what it has lost, with each title's IDs.",
        'subtitles'   => 'Clean, fix, convert, embed, extract, and remove subtitles.',
        'system'      => "Scan libraries, sync metadata from connections, and maintain Tabularr's own data.",
    ];

    /**
     * The lines of the schedule dialog, whose types hold only the tasks a schedule may run, so a
     * type whose usual line names a task a schedule cannot run, such as Move Files, says what its
     * scheduled tasks do instead.
     */
    public const array SCHEDULE_LINES = [
        ...self::LINES,
        'audio'       => 'Add, remove, and repair the audio tracks in video files, and mark what they are.',
        'convert'     => 'Change the container of video files to MKV or MP4, and convert or remove their Dolby Vision.',
        'connections' => 'Tag titles and set their audio languages in your media managers, and ask your connections to rescan them.',
        'manage'      => 'Move episodes into season folders, and remove empty folders.',
    ];

    /**
     * Each task's label, category, icon classes, description, and search terms, by task key. The
     * search terms are words the task list's search matches beside the name, which nobody sees.
     *
     * @param iterable<TaskDefinition> $definitions
     * @return array<string, array{label: string, category: string, icon: string, description: string, search: string}>
     */
    public static function tasks(iterable $definitions): array
    {
        $options = [];
        foreach ($definitions as $definition) {
            $glyph = $definition->getIcon();
            $options[$definition->getKey()] = [
                'label'       => $definition->getLabel(),
                'category'    => $definition->getCategory(),
                'icon'        => $glyph === '' ? Icon::TaskFallback->classes() : 'fa-solid ' . $glyph,
                'description' => $definition->getDescription(),
                'search'      => implode(' ', $definition->searchTerms()),
            ];
        }
        return $options;
    }

    /**
     * $tasks as the kind picker's kinds: one per category in the order of TaskCategories, each
     * with its catalog icon and line, holding its tasks in label order as rows.
     *
     * The categories are the ones the tasks declare, so a new category appears the moment a
     * task uses it. Its name is the category with a capital letter, because categories are
     * single words by convention. Every type's page keeps the dialog's own title.
     *
     * @param array<string, array{label: string, category: string, icon: string, description: string, search?: string}> $tasks
     * @param array<string, string> $lines Each type's line by category, {@see LINES} or {@see SCHEDULE_LINES}.
     * @return list<array{key: string, name: string, singular: string, title: string, line: string, icon: string, services: list<array{value: string, label: string, note: string, logo: string, icon: string, description: string, search: string}>}>
     */
    public static function kinds(array $tasks, string $title, array $lines = self::LINES): array
    {
        $byCategory = [];
        foreach ($tasks as $key => $task) {
            $byCategory[$task['category']][] = [
                'value'       => $key,
                'label'       => $task['label'],
                'note'        => '',
                'logo'        => '',
                'icon'        => $task['icon'],
                'description' => $task['description'],
                'search'      => $task['search'] ?? '',
            ];
        }
        uksort($byCategory, TaskCategories::compare(...));

        $kinds = [];
        foreach ($byCategory as $category => $services) {
            usort($services, static fn(array $a, array $b): int => strcasecmp($a['label'], $b['label']));
            $name = ucfirst($category);
            $kinds[] = [
                'key'      => $category,
                'name'     => $name,
                'singular' => $name,
                'title'    => $title,
                'line'     => $lines[$category] ?? '',
                'icon'     => (Icon::tryFrom('task-category-' . $category) ?? Icon::Tag)->classes(),
                'services' => $services,
            ];
        }

        return $kinds;
    }
}
