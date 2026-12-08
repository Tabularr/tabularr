<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ViewEscape;

/**
 * The Script Tasks settings page: every file of the data root's tasks folder, with its check
 * and its switch.
 *
 * It is a wide page on the settings shell (docs/SETTINGS_UI.md), with Check Again and
 * New Task Key in the header and no rail and no page form. The callout says what a script may
 * do and names the folder on a line of its own, with a copy button. The section is
 * `partials/settings/script-tasks/script-task-list.php`, asked for again by `app/settings-script-tasks` after every write and on every
 * `script_tasks.updated` event.
 *
 * Variables injected by ScriptTaskController:
 * @var list<array<string, mixed>> $rows the list partial's rows
 * @var string $folderPath the tasks folder, as the user reads it
 * @var bool $isContainer whether that path is inside a container
 * @var string $error the list partial's read failure, or ''
 */

$folderPath = Cast::toString($folderPath ?? '');
$isContainer = (bool) ($isContainer ?? false);
?>
<div class="settings-page settings-page--wide">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Script Tasks</h1>
            <p class="settings-header-sub">Tasks added as PHP files, which run like any other task once switched on.</p>
        </div>
        <div class="settings-action-bar-actions">
            <button data-setting-key="script_tasks.check_again" data-setting-section="script-tasks" type="button" class="btn btn--ghost" data-recheck="script-tasks" data-action="script-tasks.check-again">
                <i class="fa-solid fa-rotate" aria-hidden="true"></i> Check Again
            </button>
            <button data-setting-key="script_tasks.new_key" data-setting-section="script-tasks" type="button" class="btn btn--ghost" data-action="script-tasks.new-key">
                <?= Icon::NewTaskKey->html() ?> New Task Key
            </button>
        </div>
    </header>

    <div class="settings-page-main">
        <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning) ?>
            <span>A script task runs as Tabularr's own account and can read, change, or delete anything Tabularr can. Add only files you trust to the tasks folder.
                <span class="script-tasks-folder"><code class="script-tasks-key"><?= ViewEscape::shownPath($folderPath) ?></code>
                    <button type="button" class="btn btn--icon btn--xs btn--quiet" data-tooltip="Copy folder" aria-label="Copy folder"
                            data-action="clipboard.copy" data-copy-text="<?= ViewEscape::escape($folderPath) ?>">
                        <i class="<?= Icon::CopyOutline->classes() ?>" aria-hidden="true"></i>
                    </button></span>
                <?php if ($isContainer): ?>
                    <span class="script-tasks-folder-note">This path is inside the container. Outside it, the folder is <code class="script-tasks-key">tasks</code> in the folder or volume mounted at <code class="script-tasks-key"><?= ViewEscape::shownPath(dirname($folderPath)) ?></code>.</span>
                <?php endif; ?></span>
        <?= Callout::close() ?>
        <?= Callout::open(CalloutTone::Info, Icon::NewTaskKey, small: true, attributes: ['id' => 'script-tasks-new-key', 'hidden' => true]) ?>
            <span>Declare this key in the new script's <code>#[Task]</code> attribute: <code class="script-tasks-key" id="script-tasks-new-key-value"></code></span>
            <button type="button" class="btn btn--icon btn--xs btn--quiet" id="script-tasks-new-key-copy" data-tooltip="Copy key" aria-label="Copy key"
                    data-action="clipboard.copy" data-copy-text="">
                <i class="<?= Icon::CopyOutline->classes() ?>" aria-hidden="true"></i>
            </button>
        <?= Callout::close() ?>
        <?php // app/settings-script-tasks fires script-tasks-refresh after a write and on each script_tasks.updated event,
        // and data-live-morph patches each answer in place, so only the rows that changed are drawn again.?>
        <div id="script-tasks-list" data-live-morph
             hx-get="/settings/script-tasks/list"
             hx-target="this" hx-disinherit="hx-target" hx-trigger="script-tasks-refresh"
             hx-swap="innerHTML">
            <?php include __DIR__ . '/../../partials/settings/script-tasks/script-task-list.php'; ?>
        </div>
    </div>
</div>
