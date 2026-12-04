<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

/**
 * Single source of truth for every Media Table control's identity,
 * scope, persistence, and URL behavior.
 *
 * Each control declares:
 *  - scope (ephemeral | persistent)
 *  - gate (the /settings toggle that governs whether it is remembered, or null for one that is always remembered)
 *  - DOM id, query param, setting key, multi-value flag, shareable-URL flag, and default.
 *
 * Adding or renaming a control = one descriptor entry.  Nothing else changes.
 */
final class MediaControlRegistry
{
    /**
     * The views of the Media Table, the values of the `view` control, each with the name of its
     * button. Settings → Media Table, a tag workspace, and the request reader offer and accept
     * these and no other.
     *
     * @var array<string, string>
     */
    public const array VIEWS = ['flat' => 'Flat View', 'folder' => 'Folder View', 'tree' => 'Tree View', 'posters' => 'Posters View'];

    /**
     * @return list<array{
     *     key: string,
     *     domId: string,
     *     queryParam: string,
     *     settingKey: ?string,
     *     scope: 'ephemeral'|'persistent',
     *     gate: ?string,
     *     multiValue: bool,
     *     inShareableUrl: bool,
     *     default: string
     * }>
     */
    public static function descriptors(): array
    {
        return [
            // Persistent controls
            [
                'key'            => 'detail_visible',
                'domId'          => 'media-panel-shell',
                'queryParam'     => 'detail_shell_visible',
                'settingKey'     => 'media_table.detail_shell_visible',
                'scope'          => 'persistent',
                'gate'           => 'ui.default_header_visibility',
                'multiValue'     => false,
                'inShareableUrl' => false,
                'default'        => '1',
            ],
            [
                // 'folder', not '': this is what a first visit lands on. The gate defaults
                // to "Last Used", and on a fresh install there is no last use, so an empty
                // default made applyUiSettingsToState() apply nothing at all, so the state
                // kept MediaQueryState's request-shaped 'flat' and every new install opened
                // on the flat file list. Folder view is the intended first impression.
                'key'            => 'view',
                'domId'          => 'view-mode',
                'queryParam'     => 'view',
                'settingKey'     => 'media_table.last_view',
                'scope'          => 'persistent',
                'gate'           => 'ui.default_view_mode',
                'multiValue'     => false,
                'inShareableUrl' => false,
                'default'        => 'folder',
            ],
            [
                'key'            => 'column_preset',
                'domId'          => 'filter-column-preset-id',
                'queryParam'     => 'column_preset_id',
                'settingKey'     => 'media_table.last_column_preset_id',
                'scope'          => 'persistent',
                'gate'           => 'ui.default_column_preset',
                'multiValue'     => false,
                'inShareableUrl' => false,
                'default'        => '',
            ],
            [
                // The column preset of the Posters view, whose columns follow the view's fixed ones.
                // It is remembered apart from the other views', and with none it opens with the
                // Default Column Preset.
                'key'            => 'posters_column_preset',
                'domId'          => 'filter-posters-column-preset-id',
                'queryParam'     => 'posters_column_preset_id',
                'settingKey'     => 'media_table.last_posters_column_preset_id',
                'scope'          => 'persistent',
                'gate'           => null,
                'multiValue'     => false,
                'inShareableUrl' => false,
                'default'        => '',
            ],
            [
                'key'            => 'filter_preset',
                'domId'          => 'filter-preset-id',
                'queryParam'     => 'filter_preset_id',
                'settingKey'     => 'media_table.last_filter_preset_id',
                'scope'          => 'persistent',
                'gate'           => 'ui.default_filter_preset',
                'multiValue'     => false,
                'inShareableUrl' => false,
                'default'        => '__none__',
            ],
            [
                'key'            => 'library',
                'domId'          => 'filter-library-ids',
                'queryParam'     => 'library_ids',
                'settingKey'     => 'media_table.last_library_ids',
                'scope'          => 'persistent',
                'gate'           => 'ui.default_library',
                'multiValue'     => true,
                'inShareableUrl' => false,
                'default'        => '__all__',
            ],
            [
                'key'            => 'styles',
                'domId'          => 'style-preset-ids',
                'queryParam'     => 'style_preset_ids',
                'settingKey'     => 'media_table.last_style_preset_ids',
                'scope'          => 'persistent',
                'gate'           => 'ui.default_style_presets',
                'multiValue'     => true,
                'inShareableUrl' => false,
                'default'        => '',
            ],

            // Ephemeral controls
            [
                // The tab's unsaved change to the column preset, in the form ColumnDraft
                // reads. Every request carries it, and it is no part of the URL, because it
                // belongs to the tab. app/column-draft keeps it across a reload of the tab.
                'key'            => 'column_draft',
                'domId'          => 'column-draft',
                'queryParam'     => 'column_draft',
                'settingKey'     => null,
                'scope'          => 'ephemeral',
                'gate'           => null,
                'multiValue'     => false,
                'inShareableUrl' => false,
                'default'        => '',
            ],
            [
                'key'            => 'q',
                'domId'          => 'filter-q',
                'queryParam'     => 'q',
                'settingKey'     => null,
                'scope'          => 'ephemeral',
                'gate'           => null,
                'multiValue'     => false,
                'inShareableUrl' => true,
                'default'        => '',
            ],
            [
                'key'            => 'path',
                'domId'          => 'filter-path',
                'queryParam'     => 'path',
                'settingKey'     => null,
                'scope'          => 'ephemeral',
                'gate'           => null,
                'multiValue'     => false,
                'inShareableUrl' => true,
                'default'        => '',
            ],
            [
                // A title shares the path's place. The path then holds the title's folder,
                // and the browser URL names the title as `/media/title/{id}/{name}` in place of
                // both, which app/core `mediaTableUrl()` writes.
                'key'            => 'title',
                'domId'          => 'filter-title-id',
                'queryParam'     => 'title_id',
                'settingKey'     => null,
                'scope'          => 'ephemeral',
                'gate'           => null,
                'multiValue'     => false,
                'inShareableUrl' => true,
                'default'        => '',
            ],
            [
                'key'            => 'page',
                'domId'          => 'filter-page',
                'queryParam'     => 'page',
                'settingKey'     => null,
                'scope'          => 'ephemeral',
                'gate'           => null,
                'multiValue'     => false,
                'inShareableUrl' => true,
                'default'        => '1',
            ],
            [
                // Task-results view: when set to a completed job id, the table
                // restricts to that job's result-bearing files and force-shows the
                // task's result columns. Ephemeral + shareable (never a persisted
                // "last used" default), so a copied URL reproduces the view but a
                // fresh visit is the normal table.
                'key'            => 'task_results',
                'domId'          => 'task-result-job-id',
                'queryParam'     => 'task_result_job_id',
                'settingKey'     => null,
                'scope'          => 'ephemeral',
                'gate'           => null,
                'multiValue'     => false,
                'inShareableUrl' => true,
                'default'        => '',
            ],

            [
                // One work folder's files, which the table hides otherwise. It replaces the
                // library scope. Ephemeral and shareable like task_results, so a link from
                // the work folder list reproduces the view and a fresh visit is the normal
                // table.
                'key'            => 'work_folder',
                'domId'          => 'filter-work-folder-id',
                'queryParam'     => 'work_folder_id',
                'settingKey'     => null,
                'scope'          => 'ephemeral',
                'gate'           => null,
                'multiValue'     => false,
                'inShareableUrl' => true,
                'default'        => '',
            ],

            [
                // Ad-hoc "temporary filter": a JSON array of filter rules in the same shape
                // a preset stores, AND-merged with the active preset server-side. Ephemeral +
                // shareable like task_results, because the URL reproduces the view, but it is never
                // a persisted "last used" default, so a fresh visit is the normal table.
                // Saving one is not persistence: it is graduating it into a real preset.
                'key'            => 'temp_filters',
                'domId'          => 'filter-temp-filters',
                'queryParam'     => 'temp_filters',
                'settingKey'     => null,
                'scope'          => 'ephemeral',
                'gate'           => null,
                'multiValue'     => false,
                'inShareableUrl' => true,
                'default'        => '',
            ],
            [
                // Additional files: the files shown around a filter's matches, `folder` or
                // `title`. Ephemeral and shareable, so a copied link and a new tab keep the
                // view. Absent means the filter preset's default, and `matches` names
                // Matching files while that default is another mode.
                'key'            => 'additional_files',
                'domId'          => 'additional-files',
                'queryParam'     => 'additional_files',
                'settingKey'     => null,
                'scope'          => 'ephemeral',
                'gate'           => null,
                'multiValue'     => false,
                'inShareableUrl' => true,
                'default'        => '',
            ],
            [
                'key'            => 'comparison_columns',
                'domId'          => 'show-comparison-columns',
                'queryParam'     => 'show_comparison_columns',
                'settingKey'     => null,
                'scope'          => 'ephemeral',
                'gate'           => null,
                'multiValue'     => false,
                'inShareableUrl' => true,
                'default'        => '',
            ],
            [
                // Task result layouts show live catalog values by default. This inverse
                // flag keeps the ordinary URL clean and records only a view-local hide.
                'key'            => 'task_context_columns',
                'domId'          => 'hide-task-context-columns',
                'queryParam'     => 'hide_task_context',
                'settingKey'     => null,
                'scope'          => 'ephemeral',
                'gate'           => null,
                'multiValue'     => false,
                'inShareableUrl' => true,
                'default'        => '',
            ],
        ];
    }

    /**
     * @return array{key: string, domId: string, queryParam: string, settingKey: ?string, scope: string, gate: ?string, multiValue: bool, inShareableUrl: bool, default: string}|null
     */
    public static function descriptor(string $key): ?array
    {
        foreach (self::descriptors() as $d) {
            if ($d['key'] === $key) {
                return $d;
            }
        }

        return null;
    }
}
