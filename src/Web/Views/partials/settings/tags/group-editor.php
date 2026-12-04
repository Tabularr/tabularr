<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Models\TagGroup;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\DeletedTagGroup;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ViewEscape;

/**
 * The group dialog of the Title Tags page, rendered into `#ctx-dialog-anchor`.
 *
 * A group has a name, a color and join filters. The sync checks the filters once, when it
 * creates a tag, so a tag moved out by hand stays out, as TITLE_TAG_SYNC.md "Filters and
 * groups" says. Each filter row is a field, an operator and a value, and `title-tag-editor.js`
 * adds and removes rows from the template below. Deleting a group leaves its tags in no group.
 *
 * @param TagGroup|null $group the group, or null for a new one
 * @param int $tagCount the tags in the group
 * @param array{name?: string, color?: string, icon?: string, filters?: array<int|string, mixed>} $posted
 *        the values a refused save posted, which win over the stored ones
 * @param string $error why the last save was refused
 * @param array<string, string>|null $returnFields the unsaved fields of the tag editor whose New Group opened this
 * @param string $csrfToken
 */

/** @var TagGroup|null $group */
/** @var int $tagCount */
/** @var array{name?: string, color?: string, icon?: string, filters?: array<int|string, mixed>} $posted */
/** @var string $error */
/** @var string $csrfToken */
$isNew = $group === null;
// An edit opened on the stored group holds Save until a field changes. A new group, or the
// values a refused save posted, are something to save already.
$holdCommit = !$isNew && $error === '';
$name = $posted['name'] ?? ($group === null ? '' : $group->name);
$color = $posted['color'] ?? ($group === null ? 'style-slate' : (string) $group->color);
$icon = $posted['icon'] ?? (string) $group?->icon;
/** @var array<int|string, mixed> $storedFilters */
$storedFilters = $storedFilters ?? [];
$filters = $posted['filters'] ?? ($group === null ? [] : $storedFilters);
$rows = [];
$selectedTagIds = is_array($selectedTagIds ?? null) ? $selectedTagIds : [];
$returnFields = is_array($returnFields ?? null) ? array_map(Cast::toString(...), $returnFields) : null;
foreach ($filters as $filter) {
    if (!is_array($filter)) {
        continue;
    }
    $field = ($filter['field'] ?? '') === 'titles' ? 'titles' : 'name';
    $value = $filter['value'] ?? '';
    $rows[] = [
        'field' => $field,
        'operator' => is_string($filter['operator'] ?? null) ? $filter['operator'] : '',
        'value' => is_scalar($value) ? (string) $value : '',
    ];
}
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--md ttag-group-editor" role="dialog" aria-modal="true" aria-labelledby="ttag-group-editor-title">
        <div class="modal-header">
            <?= ModalChrome::title($isNew ? 'New Group' : 'Edit Group', id: 'ttag-group-editor-title') ?>
            <?= ModalChrome::help(HelpDialog::TagGroup, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <div class="modal-body">
            <form id="ttag-group-form" class="modal-form-grid modal-form-grid--described"
                  hx-post="/ui/tags/groups/save" hx-target="#ctx-dialog-anchor" hx-swap="innerHTML"
                  data-on-mount="ttag-editor.mount"<?= $holdCommit ? ' data-commit-when-changed' : '' ?> method="post">
                <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
                <input type="hidden" name="id" value="<?= $group === null ? '' : (int) $group->id ?>">
                <input type="hidden" name="color" value="<?= ViewEscape::escape($color) ?>" data-ttag-editor-color>
                <input type="hidden" name="icon" value="<?= ViewEscape::escape($icon) ?>" data-ttag-editor-icon>
                <?php foreach ($returnFields ?? [] as $returnKey => $returnValue): ?>
                    <input type="hidden" name="return[<?= ViewEscape::escape((string) $returnKey) ?>]" value="<?= ViewEscape::escape($returnValue) ?>">
                <?php endforeach; ?>
                <?php foreach ($selectedTagIds as $selectedTagId): ?>
                    <?php if (is_int($selectedTagId) && $selectedTagId > 0): ?>
                        <input type="hidden" name="tag_ids[]" value="<?= (int) $selectedTagId ?>">
                    <?php endif; ?>
                <?php endforeach; ?>

                <div class="modal-form-section">Group</div>
                <div class="field modal-form-row">
                    <div class="modal-form-key"><label class="modal-form-label" for="ttag-group-name">Name</label></div>
                    <div class="modal-form-control">
                        <input type="text" id="ttag-group-name" name="name" maxlength="<?= SettingsRegistry::TITLE_TAG_GROUP_NAME_MAX_LENGTH ?>" required autocomplete="off"
                               value="<?= ViewEscape::escape($name) ?>">
                    </div>
                </div>
                <div class="modal-form-row ttag-editor-tile-row">
                    <div class="modal-form-key"><span class="modal-form-label">Color</span></div>
                    <div class="modal-form-control">
                        <?php require __DIR__ . '/_color-grid.php'; ?>
                    </div>
                </div>
                <div class="modal-form-row ttag-editor-tile-row">
                    <div class="modal-form-key"><span class="modal-form-label">Icon</span></div>
                    <div class="modal-form-control">
                        <div class="icon-picker-quick-grid icon-picker-quick-grid--capped" data-ttag-editor-icon-grid role="group" aria-label="Common group icons"></div>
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

                <div class="modal-form-section">New tags join automatically
                    <span class="modal-form-section-note">Checked once, when the sync creates a tag. A tag you move out by hand stays out.</span>
                </div>
                <div class="modal-form-wide">
                    <div class="ttag-filter-rows" data-ttag-filter-rows data-next-index="<?= count($rows) ?>">
                        <?php foreach ($rows as $index => $row): ?>
                            <?php
                            [$filterIndex, $filterField, $filterOperator, $filterValue] = [$index, $row['field'], $row['operator'], $row['value']];
                            require __DIR__ . '/_filter-row.php';
                            ?>
                        <?php endforeach; ?>
                    </div>
                    <template data-ttag-filter-template>
                        <?php
                        [$filterIndex, $filterField, $filterOperator, $filterValue] = ['__index__', 'name', 'starts_with', ''];
                        require __DIR__ . '/_filter-row.php';
                        ?>
                    </template>
                    <button type="button" class="btn btn--ghost btn--sm" data-action="ttag-editor.add-filter"><?= Icon::AddItem->html() ?> Filter</button>
                </div>

                <?php if ($group !== null): ?>
                    <div class="modal-form-section">Tags
                        <span class="modal-form-section-note">Deleting the group leaves its tags in no group, with the colors and icons they show now.</span>
                    </div>
                    <div class="modal-form-wide ttag-editor-titles">
                        <span><b><?= ViewEscape::escape(CountFormatter::format($tagCount)) ?></b> <?= $tagCount === 1 ? 'tag' : 'tags' ?></span>
                        <a class="ttag-editor-link" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Tags, query: ['view' => 'group:' . $group->id])) ?>">Show them</a>
                    </div>
                <?php endif; ?>
            </form>
        </div>
        <div class="modal-footer modal-footer--split">
            <?php if ($returnFields !== null): ?>
                <button type="button" class="btn btn--ghost" hx-post="/ui/tags/groups/back" hx-include="#ttag-group-form"
                        hx-target="#ctx-dialog-anchor" hx-swap="innerHTML">Back to Tag</button>
            <?php endif; ?>
            <?php if ($group !== null): ?>
                <button type="button" class="btn btn--danger" hx-post="/ui/tags/groups/delete"
                        hx-vals="<?= ViewEscape::jsonAttribute(['id' => $group->id]) ?>"
                        hx-target="#ctx-dialog-anchor" hx-swap="innerHTML"
                        hx-confirm="<?= ViewEscape::escape('This deletes the group “' . $group->name . '”. '
                            . match ($tagCount) {
                                0 => 'It holds no tags.',
                                1 => 'Its tag stays, with the color and icon it shows now.',
                                default => 'Its ' . CountFormatter::format($tagCount) . ' tags stay, with the colors and icons they show now.',
                            }) ?>"
                        data-confirm-title="Delete Group"
                        data-confirm-variant="danger"
                        data-confirm-ok="Delete Group"
                        data-confirm-list-label="What it deletes:"
                        data-confirm-list="<?= ViewEscape::jsonAttribute(ConfirmLines::of(DeletedTagGroup::cases())) ?>"><?= Icon::DeleteItem->html() ?> Delete Group</button>
            <?php endif; ?>
            <div class="modal-footer__actions">
                <?php if ($error !== ''): ?><?= InlineStatus::error($error) ?><?php endif; ?>
                <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                <button type="submit" class="btn btn--primary" form="ttag-group-form"<?= $holdCommit ? ' disabled' : '' ?>><?= $isNew ? 'Create Group' : 'Save' ?></button>
            </div>
        </div>
    </div>
</div>
