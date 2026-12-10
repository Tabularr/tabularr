<?php
declare(strict_types=1);

use App\Web\Config\Icon;

/**
 * The Task Presets settings page: every task preset as a table grouped by task.
 *
 * It is a wide page on the settings shell (docs/SETTINGS_UI.md), with Refresh,
 * Import Preset and New Preset in the header and no rail and no page form. The section is
 * `partials/settings/task-presets/preset-list.php`, included here with this page's
 * `$groups` and `$error`, and asked for again by `app/settings-task-presets` after every
 * row action. New Preset opens the task dialog beside it, Import Preset opens the import
 * dialog, and Edit opens the shared preset editor of `app/task-preset-dialog`.
 *
 * Variables injected by TaskPresetPageController:
 * @var list<array<string, mixed>> $groups the list partial's preset groups
 * @var string $error the list partial's read failure, or ''
 * @var list<array<string, mixed>> $taskKinds the task types New Preset offers, each holding its tasks
 */

/** @var list<array{key: string, name: string, singular: string, title: string, line: string, icon?: string, services: list<array{value: string, label: string, note: string, logo: string, icon?: string, description?: string}>}> $taskKinds */
$taskKinds = is_array($taskKinds ?? null) ? $taskKinds : [];
?>
<div class="settings-page settings-page--wide">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Task Presets</h1>
            <p class="settings-header-sub">Saved options for a task, chosen when it runs, on a schedule, or from a trigger.</p>
        </div>
        <div class="settings-action-bar-actions">
            <button type="button" class="btn btn--ghost" data-recheck="task-presets-list"
                    hx-get="/settings/task-presets/list" hx-target="#task-presets-list" hx-swap="innerHTML">
                <i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh
            </button>
            <button data-setting-key="task_presets.import" type="button" class="btn btn--ghost" data-action="task-presets.import">
                <?= Icon::Import->html() ?> Import Preset
            </button>
            <button data-setting-key="task_presets.new" type="button" class="btn btn--primary" data-action="task-presets.new">
                <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> New Preset
            </button>
        </div>
    </header>

    <div class="settings-page-main">
        <?php // app/settings-task-presets fires task-presets-refresh after a row action, and data-live-morph
        // patches each answer in place, so only the rows that changed are drawn again.?>
        <div id="task-presets-list" data-live-morph
             hx-get="/settings/task-presets/list"
             hx-target="this" hx-disinherit="hx-target" hx-trigger="task-presets-refresh"
             hx-swap="innerHTML">
            <?php include __DIR__ . '/../../partials/settings/task-presets/preset-list.php'; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../partials/settings/task-presets/new-preset-modal.php'; ?>
<?php include __DIR__ . '/../../partials/settings/task-presets/import-preset-modal.php'; ?>
