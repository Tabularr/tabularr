<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;

/**
 * The Import Preset dialog of the Task Presets page (#task-preset-import-modal), which saves
 * a task preset from the JSON string a Copy JSON action gave.
 *
 * Each edit of the text posts it to `/settings/task-presets/import/preview`, which renders
 * the preset the import would save into `#task-preset-import-preview`. Import posts the text
 * to `/settings/task-presets/import` through `app/settings-task-presets`, which then closes
 * the dialog and asks for the list again.
 */
?>
<div id="task-preset-import-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true"
         aria-labelledby="task-preset-import-modal-title">
        <div class="modal-header">
            <div class="modal-header__main modal-header__main--icon">
                <?= ModalChrome::titleIcon(Icon::Import) ?>
                <?= ModalChrome::title('Import Preset', id: 'task-preset-import-modal-title') ?>
            </div>
            <?= ModalChrome::help(HelpDialog::ImportTaskPreset, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'task-presets.close-import']) ?>
        </div>
        <div class="modal-body">
            <div class="field">
                <label for="task-preset-import-json">Preset JSON</label>
                <small class="field-help">The import always saves a new preset, and options this version of Tabularr does not have are left out.</small>
                <textarea id="task-preset-import-json" class="control control--mono" name="preset_json" rows="6"
                          spellcheck="false" autocomplete="off"
                          hx-post="/settings/task-presets/import/preview"
                          hx-trigger="input changed delay:300ms"
                          hx-target="#task-preset-import-preview"
                          hx-swap="innerHTML"></textarea>
            </div>
            <div id="task-preset-import-preview" aria-live="polite"></div>
        </div>
        <div class="modal-footer">
            <?= InlineStatus::html('', attributes: ['id' => 'task-preset-import-message', 'role' => 'status', 'aria-live' => 'polite'], tag: 'span') ?>
            <button class="btn btn--ghost" type="button" data-action="task-presets.close-import">Cancel</button>
            <button class="btn btn--primary" type="button" id="task-preset-import-save" data-action="task-presets.import-save" disabled>
                <?= Icon::Import->html() ?> Import
            </button>
        </div>
    </div>
</div><?php // /#task-preset-import-modal
