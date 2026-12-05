<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Library\TitleTags\Models\TagGroup;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagEditorTag;

/**
 * The tag editor of the Title Tags page, rendered into `#ctx-dialog-anchor`.
 *
 * Name, color, icon, group and description save with Save. The linked app tags are the
 * island `tag-editor-links.php`, whose actions apply at once. The color and icon grids stay
 * open, and Custom color and More icons open the shared pickers. `title-tag-editor.js`
 * wires them and keeps the chip in the header in step with the fields.
 *
 * @param TagEditorTag|null $editor the tag, or null for a new one
 * @param list<TagGroup> $groups every group, for the Group field
 * @param array{label?: string, color?: string, icon?: string, description?: string, group_id?: int, follow_group_color?: bool, follow_group_icon?: bool, show_in_media_panel?: bool} $posted
 *        the values a refused save posted, which win over the stored ones
 * @param string $error why the last save was refused
 * @param string $linksHtml the link section, rendered by `tag-editor-links.php`
 * @param string $csrfToken
 */

/** @var TagEditorTag|null $editor */
/** @var list<TagGroup> $groups */
/** @var array{label?: string, color?: string, icon?: string, description?: string, group_id?: int, follow_group_color?: bool, follow_group_icon?: bool, show_in_media_panel?: bool} $posted */
/** @var string $error */
/** @var string $linksHtml */
/** @var string $csrfToken */
$tag = $editor?->tag;
$isNew = $tag === null;
// An edit opened on the stored tag holds Save until a field changes. A new tag, or the values a
// refused save posted, are something to save already.
$holdCommit = !$isNew && $error === '' && $posted === [];
$label = $posted['label'] ?? ($tag === null ? '' : $tag->label);
$color = $posted['color'] ?? ($tag === null ? 'style-violet' : (string) $tag->color);
$icon = $posted['icon'] ?? (string) $tag?->icon;
$description = $posted['description'] ?? ($tag === null ? '' : $tag->description);
$showInMediaPanel = $posted['show_in_media_panel'] ?? ($tag === null ? true : $tag->showInMediaPanel);
$groupId = $posted['group_id'] ?? ($tag === null ? 0 : ($tag->groupId ?? 0));
$followGroupColor = $groupId > 0 && ($posted['follow_group_color'] ?? ($tag === null ? false : $tag->followGroupColor));
$followGroupIcon = $groupId > 0 && ($posted['follow_group_icon'] ?? ($tag === null ? false : $tag->followGroupIcon));
// New Group… sits under a rule after the groups, and opens the group dialog.
$groupOptions = array_merge(
    [['value' => '0', 'label' => 'None']],
    array_map(static fn(TagGroup $group): array => ['value' => (string) $group->id, 'label' => $group->name], $groups),
);
$groupOptions[array_key_last($groupOptions)]['separator'] = true;
$groupCombo = [
    'name' => 'group_id',
    'value' => (string) $groupId,
    'options' => [...$groupOptions, ['value' => 'new', 'label' => 'New Group…', 'icon' => Icon::AddItem->classes()]],
];
$panelCombo = [
    'name' => 'show_in_media_panel',
    'value' => $showInMediaPanel ? '1' : '0',
    'options' => [['value' => '1', 'label' => 'Shown'], ['value' => '0', 'label' => 'Hidden']],
];
/** @var string $chipHtml the header's live chip, from TitleTagChip, which escapes what it is given */
$chipHtml = trim($label) === '' ? '' : TitleTagChip::render(['label' => $label, 'color' => $color, 'icon' => $icon]);
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--md ttag-editor" role="dialog" aria-modal="true" aria-labelledby="ttag-editor-title">
        <div class="modal-header">
            <?= ModalChrome::titleHtml('<span class="ttag-editor-tag" data-ttag-editor-tag>' . $chipHtml . '</span>' . ($isNew ? 'New Tag' : 'Edit Tag'), id: 'ttag-editor-title') ?>
            <?= ModalChrome::help(HelpDialog::TagEditor, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <div class="modal-body modal-body--flush-block">
            <form id="ttag-editor-form" class="modal-form-grid modal-form-grid--described ttag-editor-form"
                  hx-post="/ui/tags/editor/save" hx-target="#ctx-dialog-anchor" hx-swap="innerHTML"
                  data-on-mount="ttag-editor.mount"<?= $holdCommit ? ' data-commit-when-changed' : '' ?> method="post">
                <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
                <input type="hidden" name="id" value="<?= $tag === null ? '' : (int) $tag->id ?>">
                <input type="hidden" name="color" value="<?= ViewEscape::escape($color) ?>" data-ttag-editor-color>
                <input type="hidden" name="icon" value="<?= ViewEscape::escape($icon) ?>" data-ttag-editor-icon>

                <div class="field modal-form-row">
                    <div class="modal-form-key"><label class="modal-form-label" for="ttag-editor-label">Name</label></div>
                    <div class="modal-form-control">
                        <input type="text" id="ttag-editor-label" name="label" maxlength="<?= SettingsRegistry::TITLE_TAG_LABEL_MAX_LENGTH ?>" required autocomplete="off"
                               value="<?= ViewEscape::escape($label) ?>" data-ttag-editor-label
                               data-action-input="ttag-editor.label">
                    </div>
                </div>
                <div class="field modal-form-row">
                    <div class="modal-form-key"><label class="modal-form-label" for="ttag-editor-description">Description</label></div>
                    <div class="modal-form-control">
                        <input type="text" id="ttag-editor-description" name="description" maxlength="500" autocomplete="off"
                               value="<?= ViewEscape::escape($description) ?>">
                    </div>
                </div>
                <div class="modal-form-row">
                    <div class="modal-form-key"><span class="modal-form-label">Group</span></div>
                    <div class="modal-form-control">
                        <div class="ttag-editor-combo" data-action-change="ttag-editor.group" data-combo="<?= ViewEscape::jsonAttribute($groupCombo) ?>"></div>
                    </div>
                </div>
                <div class="modal-form-row">
                    <div class="modal-form-key">
                        <span class="modal-form-label">Media Panel</span>
                        <p class="modal-form-desc">Hidden tags stay available in filters, rules, and the tag editor.</p>
                    </div>
                    <div class="modal-form-control">
                        <div class="ttag-editor-combo" data-combo="<?= ViewEscape::jsonAttribute($panelCombo) ?>"></div>
                    </div>
                </div>
                <div class="modal-form-section" aria-hidden="true"></div>
                <div class="modal-form-row ttag-editor-tile-row">
                    <div class="modal-form-key">
                        <span class="modal-form-label">Color</span>
                    </div>
                    <div class="modal-form-control">
                        <div class="ttag-editor-appearance-choice" data-ttag-appearance-choice>
                            <?php require __DIR__ . '/_color-grid.php'; ?>
                        </div>
                        <label class="ttag-sync-check"<?= $groupId > 0 ? '' : ' hidden' ?>><input type="checkbox" name="follow_group_color" value="1" data-action-change="ttag-editor.follow-group"<?= $groupId > 0 ? '' : ' disabled' ?><?= $followGroupColor ? ' checked' : '' ?>> Follow Group Color</label>
                    </div>
                </div>
                <div class="modal-form-row ttag-editor-tile-row">
                    <div class="modal-form-key"><span class="modal-form-label">Icon</span></div>
                    <div class="modal-form-control">
                        <div class="ttag-editor-appearance-choice" data-ttag-appearance-choice>
                        <div class="icon-picker-quick-grid icon-picker-quick-grid--capped" data-ttag-editor-icon-grid
                             role="group" aria-label="Common tag icons"></div>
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
                        <label class="ttag-sync-check"<?= $groupId > 0 ? '' : ' hidden' ?>><input type="checkbox" name="follow_group_icon" value="1" data-action-change="ttag-editor.follow-group"<?= $groupId > 0 ? '' : ' disabled' ?><?= $followGroupIcon ? ' checked' : '' ?>> Follow Group Icon</label>
                    </div>
                </div>
            </form>

            <?php if ($editor !== null): ?>
                <div class="modal-form-grid modal-form-grid--described ttag-editor-links-section">
                    <div class="modal-form-section">Linked connection tags</div>
                    <div class="modal-form-wide"><?= $linksHtml ?></div>
                    <?php $outOfBand = false; ?>
                    <?php require __DIR__ . '/_tag-editor-titles.php'; ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="modal-footer modal-footer--split">
            <?php if ($tag !== null && !$tag->isArchived): ?>
                <button type="button" class="btn btn--ghost" hx-post="/ui/tags/editor/<?= (int) $tag->id ?>/archive"
                        hx-target="#ctx-dialog-anchor" hx-swap="innerHTML"><?= Icon::Archive->html() ?> Archive</button>
                <button type="button" class="btn btn--ghost" hx-get="/partials/tags/editor/<?= (int) $tag->id ?>/merge"
                        hx-target="#ctx-dialog-anchor" hx-swap="innerHTML">Merge Into&hellip;</button>
            <?php endif; ?>
            <?php if ($tag !== null): ?>
                <button type="button" class="btn btn--danger" data-action="ttag.delete-tag" data-tag-id="<?= (int) $tag->id ?>"><?= Icon::DeleteItem->html() ?> Delete Tag&hellip;</button>
            <?php endif; ?>
            <div class="modal-footer__actions">
                <?php if ($error !== ''): ?><?= InlineStatus::error($error) ?><?php endif; ?>
                <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                <button type="submit" class="btn btn--primary" form="ttag-editor-form"<?= $holdCommit ? ' disabled' : '' ?>><?= $isNew ? 'Create Tag' : 'Save' ?></button>
            </div>
        </div>
    </div>
</div>
