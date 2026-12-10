<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\TitleTagService;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ViewEscape;

/**
 * Sets color, icon and media panel visibility independently for the selected tags.
 *
 * @param list<int> $tagIds
 * @param string $colorAction
 * @param string $iconAction
 * @param string $panelAction
 * @param string $color
 * @param string $icon
 * @param string $error
 * @param string $csrfToken
 */

/** @var list<int> $tagIds */
/** @var string $colorAction */
/** @var string $iconAction */
/** @var string $panelAction */
/** @var string $color */
/** @var string $icon */
/** @var string $error */
/** @var string $csrfToken */
// Every action opens on Keep Current, which changes nothing, so Apply waits for a choice. The
// actions a refused apply posted are a choice already.
$holdCommit = $error === '';
$color = TitleTagService::isValidColor($color) ? $color : '';
$actions = ['keep' => 'Keep Current', 'set' => 'Choose', 'group' => 'Follow Group', 'clear' => 'Clear'];
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--md ttag-appearance-dialog" role="dialog" aria-modal="true" aria-labelledby="ttag-appearance-title">
        <div class="modal-header">
            <?= ModalChrome::title('Set Appearance for ' . CountFormatter::withNoun(count($tagIds), 'tag', 'tags'), id: 'ttag-appearance-title') ?>
            <?= ModalChrome::help(HelpDialog::TagAppearance, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <div class="modal-body">
            <form id="ttag-appearance-form" class="modal-form-grid modal-form-grid--described modal-form-grid--balanced"
                  hx-post="/ui/tags/appearance" hx-target="#ttag-pane" hx-swap="outerHTML"
                  hx-include="#ttag-pane-state, #ttag-pane-search" data-on-mount="ttag-editor.mount"<?= $holdCommit ? ' data-commit-when-changed' : '' ?> method="post">
                <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
                <input type="hidden" name="color" value="<?= ViewEscape::escape($color) ?>" data-ttag-editor-color>
                <input type="hidden" name="icon" value="<?= ViewEscape::escape($icon) ?>" data-ttag-editor-icon>
                <?php foreach ($tagIds as $tagId): ?>
                    <input type="hidden" name="tag_ids[]" value="<?= (int) $tagId ?>">
                <?php endforeach; ?>
                <div class="modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="ttag-appearance-color-action">Color</label>
                        <p class="modal-form-desc"><span class="option-name">Follow Group</span> uses the group's color and updates when it changes. Ungrouped tags use the default.</p>
                    </div>
                    <div class="modal-form-control">
                        <div id="ttag-appearance-color-action" class="ttag-editor-combo"
                             data-combo="<?= ViewEscape::jsonAttribute(['name' => 'color_action', 'value' => $colorAction,
                                 'ariaLabel' => 'Color action', 'options' => array_map(
                                     static fn(string $value, string $label): array => ['value' => $value, 'label' => $label],
                                     array_keys($actions), array_values($actions),
                                 )]) ?>" data-action-change="ttag-editor.bulk-appearance"></div>
                        <div class="ttag-appearance-colors" data-ttag-bulk-appearance-picker="color" hidden><?php require __DIR__ . '/_color-grid.php'; ?></div>
                    </div>
                </div>
                <div class="modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="ttag-appearance-icon-action">Icon</label>
                        <p class="modal-form-desc"><span class="option-name">Follow Group</span> uses the group's icon and updates when it changes. Ungrouped tags use the default.</p>
                    </div>
                    <div class="modal-form-control">
                        <div id="ttag-appearance-icon-action" class="ttag-editor-combo"
                             data-combo="<?= ViewEscape::jsonAttribute(['name' => 'icon_action', 'value' => $iconAction,
                                 'ariaLabel' => 'Icon action', 'options' => array_map(
                                     static fn(string $value, string $label): array => ['value' => $value, 'label' => $label],
                                     array_keys($actions), array_values($actions),
                                 )]) ?>" data-action-change="ttag-editor.bulk-appearance"></div>
                        <div data-ttag-bulk-appearance-picker="icon" hidden>
                            <div class="icon-picker-quick-grid icon-picker-quick-grid--capped" data-ttag-editor-icon-grid role="group" aria-label="Common tag icons"></div>
                            <div class="icon-picker-actions">
                                <button type="button" class="btn btn--ghost btn--sm icon-picker-more" data-ttag-editor-icon-more>
                                    <span class="icon-picker-more-preview is-empty" data-icon-picker-preview aria-hidden="true"></span>
                                    <span>More Icons&hellip;</span>
                                </button>
                                <button type="button" class="btn btn--ghost btn--sm icon-picker-clear" data-icon-picker-clear hidden>
                                    <span aria-hidden="true">&times;</span> No Icon
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-form-row">
                    <div class="modal-form-key"><label class="modal-form-label" for="ttag-appearance-panel-action-input">Media Panel</label></div>
                    <div class="modal-form-control">
                        <div id="ttag-appearance-panel-action" class="ttag-editor-combo"
                             data-combo="<?= ViewEscape::jsonAttribute(['name' => 'panel_action', 'value' => $panelAction,
                                 'ariaLabel' => 'Media Panel', 'options' => [
                                     ['value' => 'keep', 'label' => 'Keep Current'],
                                     ['value' => 'shown', 'label' => 'Shown'],
                                     ['value' => 'hidden', 'label' => 'Hidden'],
                                 ]]) ?>"></div>
                    </div>
                </div>
            </form>
        </div>
        <div class="modal-footer">
            <?php if ($error !== ''): ?><?= InlineStatus::error($error) ?><?php endif; ?>
            <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
            <button type="submit" class="btn btn--primary" form="ttag-appearance-form"<?= $holdCommit ? ' disabled' : '' ?>>Apply</button>
        </div>
    </div>
</div>
