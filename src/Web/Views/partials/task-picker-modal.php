<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\SearchField;

/**
 * The Task Picker modal shell, included by the Media Table and the task dashboard.
 *
 * No variables are injected. task-picker.js populates the modal client-side from
 * the catalog fetched when the modal opens.
 */
?>
<?php /* Task Picker Modal */ ?>
<div id="task-picker-modal" class="modal-backdrop task-picker-modal" data-modal-dismiss="closeTaskPicker" hidden
     aria-hidden="true">
    <div class="modal-content modal-size--lg modal-size--tall task-picker-dialog" role="dialog"
         aria-modal="true" aria-labelledby="task-picker-title">

        <div class="modal-header task-picker-header">
            <div class="modal-header__main modal-header__main--wrap task-picker-header-left">
                <?= ModalChrome::title('Run Task', id: 'task-picker-title') ?>
                <span id="task-picker-subtitle" class="task-picker-subtitle"></span>
            </div>
            <div class="modal-header__actions task-picker-header-right">
                <?= ModalChrome::help(HelpDialog::RunTask, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close task picker', ['data-action' => 'task-picker.close']) ?>
            </div>
        </div>

        <div id="task-picker-catalog-status" class="modal-body" role="status" hidden></div>

        <?php /* Browse panel */ ?>
        <div id="task-picker-browse" class="modal-body modal-body--flush task-picker-browse-layout">
            <?php /* Left: category sidebar */ ?>
            <nav id="task-picker-sidebar" class="task-picker-sidebar" aria-label="Task categories">
                <ul id="task-picker-cat-list" class="task-picker-cat-list"></ul>
            </nav>
            <?php /* Right: search + tiles */ ?>
            <div class="task-picker-main">
                <?= SearchField::open(fill: true, extra: 'task-picker-search-wrap') ?>
                    <input type="search" id="task-picker-search" class="search-field-input"
                           placeholder="Search tasks…" autocomplete="off"
                           data-action-input="task-picker.filter">
                <?= SearchField::close() ?>
                <div id="task-picker-tiles" class="task-picker-tiles"></div>

                <?php /*
                     Folder-selection step: shown instead of the tiles when the
                     picker is opened from the dashboard with no media-table
                     selection to run against (see task-picker.js showTaskPickerFolders()).
                */ ?>
                <div id="task-picker-folders" class="task-picker-folders" hidden>
                    <?php /*
                         Libraries or a folder outside them. The switch shows only while
                         "Tasks outside libraries" is Allowed, which task-picker.js asks
                         /ui/work-folders/check each time the step opens.
                    */ ?>
                    <div id="task-picker-folders-scope" class="segmented-control task-picker-folders-scope" role="group" aria-label="Folders" hidden>
                        <button type="button" class="segmented-control__item" data-action="task-picker.folders-scope"
                                data-folders-scope="libraries" aria-pressed="true">Libraries</button>
                        <button type="button" class="segmented-control__item" data-action="task-picker.folders-scope"
                                data-folders-scope="outside" aria-pressed="false">Outside Libraries</button>
                    </div>
                    <p class="task-picker-folders-intro" id="task-picker-folders-intro">
                        Choose one or more folders to run a task against.
                    </p>
                    <div id="task-picker-folders-picker" class="task-picker-folders-picker"></div>
                    <div id="task-picker-folders-outside" class="field task-picker-folders-outside" hidden>
                        <label for="task-picker-outside-path">Folder</label>
                        <span class="field-help">Each folder directly inside it becomes one title. Choose the folder that holds the releases.</span>
                        <div class="control-join task-picker-outside-control" data-directory-control>
                            <input type="text" dir="auto" id="task-picker-outside-path" class="control control--mono task-picker-outside-input"
                                   autocomplete="off" spellcheck="false"
                                   data-action-input="task-picker.outside-path">
                            <button type="button" class="btn btn--icon control-join__end" data-directory-picker hidden
                                    aria-label="Choose folder" data-tooltip="Choose a folder">
                                <i class="<?= Icon::BrowseFolder->classes() ?>" aria-hidden="true"></i>
                            </button>
                        </div>
                        <?= InlineStatus::html('', attributes: ['id' => 'task-picker-outside-check', 'role' => 'status', 'aria-live' => 'polite'], tag: 'p') ?>
                    </div>
                </div>
            </div>
        </div>
        <?php /* The folder step's footer, which task-picker.js shows with the step. Back returns to the tasks. */ ?>
        <div id="task-picker-folders-actions" class="modal-footer modal-footer--split task-picker-folders-actions" hidden>
            <button type="button" class="btn btn--ghost" data-action="task-picker.folders-back">
                <i class="<?= Icon::Back->classes() ?> button-icon" aria-hidden="true"></i>Back
            </button>
            <div class="modal-footer__actions">
                <button type="button" class="btn btn--primary" id="task-picker-folders-continue-btn" disabled
                        data-action="task-picker.use-folders">
                    <i class="<?= Icon::Forward->classes() ?> button-icon" aria-hidden="true"></i>Continue
                </button>
            </div>
        </div>

        <?php /*
             Configure panel: a flex column so the launch footer stays pinned below the
             scroll region, and the Run buttons never scroll out of view.
        */ ?>
        <div id="task-picker-configure" class="task-picker-body" hidden>
            <div class="task-picker-configure-scroll">
                <?php /* The target, fixed here. Change returns to the folder step that set it. */ ?>
                <div id="task-picker-target" class="task-picker-target-row">
                    <div class="task-picker-scope-bar">
                        <span class="task-picker-target" data-target-chip></span>
                        <button id="task-picker-change-folders" type="button" class="btn btn--sm" hidden
                                data-action="task-picker.change-folders" aria-label="Change folders">
                            <i class="<?= Icon::EditItem->classes() ?> button-icon" aria-hidden="true"></i>Change
                        </button>
                    </div>
                    <ul class="task-picker-target-list" data-target-paths hidden></ul>
                </div>
                <div id="task-picker-notices" class="task-picker-notices"></div>
                <?php /*
                     Everything inside the frame, and the Live and Dry Run switch in the footer, is
                     what a preset keeps. JS populates the preset bar and shows the chip when
                     remembered options fill the form.
                */ ?>
                <div class="task-picker-frame">
                    <div class="task-picker-preset-row">
                        <?php // The label stands alone until `app/task-options-editor` loads the task's presets,
                              // so the row never shows as an empty band while the request runs.?>
                        <div id="task-picker-preset-bar" class="task-picker-preset-bar"><span class="task-picker-preset-label-text">Presets</span></div>
                        <?= Badge::html('', BadgeTone::Accent, attributes: ['id' => 'task-picker-saved-banner', 'hidden' => true], tag: 'div') ?>
                        <div class="task-picker-preset-end">
                            <button type="button" class="btn btn--link" id="task-picker-reset-all" data-action="task-picker.reset-saved" hidden>Reset All</button>
                        </div>
                        <span class="task-picker-preset-says" data-preset-says hidden></span>
                    </div>
                    <?php /* The tabs and their panels, rendered by task-picker-fields.js. */ ?>
                    <div id="task-picker-option-fields" class="task-picker-option-fields"></div>
                </div>
            </div>
            <p class="task-picker-summary-bar"><i class="<?= Icon::RunTask->classes() ?>" aria-hidden="true"></i><span id="task-picker-summary" class="task-picker-summary"></span></p>
            <div class="modal-footer modal-footer--split">
                <?php // Back returns to the task tiles, and leads the footer of the configure step it belongs to.?>
                <button id="task-picker-back-btn" type="button" class="btn btn--ghost task-picker-back-btn" hidden
                        data-action="task-picker.back">
                    <i class="<?= Icon::Back->classes() ?> button-icon" aria-hidden="true"></i>Back
                </button>
                <div class="modal-footer__actions">
                    <?= InlineStatus::html('', attributes: ['id' => 'task-picker-launch-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
                    <?php // The Live and Dry Run switch, which `app/task-options-editor` moves here, because whether to
                          // dry run is decided at the moment of running, beside the buttons that run.?>
                    <div class="task-picker-footer-run-mode" id="task-picker-run-mode-host"></div>
                    <button type="button" class="btn btn--ghost" data-action="task-picker.close">Cancel</button>
                    <button type="button" class="btn btn--secondary task-picker-launch-btn" id="task-picker-launch-btn"
                            data-action="task-picker.launch">
                        <i class="<?= Icon::RunTask->classes() ?> button-icon" aria-hidden="true"></i><span
                                class="task-picker-when-live">Run</span><span class="task-picker-when-dry">Dry Run</span>
                    </button>
                    <button type="button" class="btn btn--primary task-picker-launch-monitor-btn" id="task-picker-launch-monitor-btn"
                            data-action="task-picker.launch-monitor">
                        <?= Icon::TaskMonitor->html('button-icon'); ?><span class="task-picker-when-live">Run &amp; Monitor</span><span
                                class="task-picker-when-dry">Dry Run &amp; Monitor</span>
                    </button>
                </div>
            </div>
        </div>

    </div>
</div>
