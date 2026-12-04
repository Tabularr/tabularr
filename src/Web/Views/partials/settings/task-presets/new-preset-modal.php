<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\ModalChrome;

/**
 * The New Preset dialog of the Task Presets page (#task-preset-new-modal), which asks for
 * the task a new preset belongs to on the kind picker: its type, then the task.
 *
 * A task closes it and opens the preset editor for that task, whose Back reopens this dialog
 * on the task's type with the task focused.
 *
 * @param list<array<string, mixed>> $taskKinds the task types as `TaskChoiceOptions::kinds()` builds them
 */

/** @var list<array{key: string, name: string, singular: string, title: string, line: string, icon?: string, services: list<array{value: string, label: string, note: string, logo: string, icon?: string, description?: string}>}> $taskKinds */
$taskKinds ??= [];
?>
<div id="task-preset-new-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true"
         aria-labelledby="task-preset-new-modal-title">
        <div class="modal-header">
            <div class="modal-header__main modal-header__main--icon">
                <?php // The bookmark on the task types, and the type's icon on its tasks.?>
                <div id="task-preset-new-mark"><?= ModalChrome::titleIcon(Icon::TaskPresetsPage) ?></div>
                <?= ModalChrome::title('New Preset', id: 'task-preset-new-modal-title') ?>
                <p class="modal-header__subtitle" id="task-preset-new-subtitle" hidden></p>
            </div>
            <?= ModalChrome::help(HelpDialog::NewTaskPreset, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'task-presets.close-new']) ?>
        </div>
        <div class="modal-body">
            <?php
            $kindPickerId = 'task-preset-new-picker';
            $kindPickerLead = 'Choose the task the preset holds options for.';
            $kindPickerKinds = $taskKinds;
            $kindPickerRows = true;
            $kindPickerNouns = ['task', 'tasks'];
            include __DIR__ . '/../../kind-picker.php';
            ?>
        </div>
        <div class="modal-footer modal-footer--split">
            <button class="btn btn--ghost" id="task-preset-new-back" type="button" data-action="task-presets.back-new" hidden>
                <i class="<?= Icon::Back->classes() ?>" aria-hidden="true"></i> Back
            </button>
            <div class="modal-footer__actions">
                <button class="btn btn--ghost" type="button" data-action="task-presets.close-new">Cancel</button>
            </div>
        </div>
    </div>
</div><?php // /#task-preset-new-modal
