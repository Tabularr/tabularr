<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\ViewEscape;

/** Edits a favorite's persisted path, label, group and icon inside its panel. */

$path = Cast::toString($path ?? '');
$label = Cast::toString($label ?? '');
$group = Cast::toString($group ?? '');
$icon = Cast::toString($icon ?? 'fa-folder');
$editId = Cast::toString($editId ?? '');


?>
<div class="jump-list-form" data-path-list-form>
    <input type="hidden" data-path-list-field="edit-id" value="<?= ViewEscape::escape($editId) ?>">

    <div class="jump-list-form-row">
        <span class="jump-list-form-label">Path</span>
        <input class="control control--sm" data-path-list-field="path"
               aria-label="Favorite path"
               value="<?= ViewEscape::path($path) ?>">
    </div>
    <div class="jump-list-form-row">
        <span class="jump-list-form-label">Label</span>
        <input class="control control--sm" data-path-list-field="label"
               aria-label="Favorite label"
               value="<?= ViewEscape::escape($label) ?>">
    </div>
    <div class="jump-list-form-row">
        <span class="jump-list-form-label">Group</span>
        <input class="control control--sm" data-path-list-field="group"
               aria-label="Favorite group"
               value="<?= ViewEscape::escape($group) ?>">
    </div>
    <div class="jump-list-form-row jump-list-form-row--picker">
        <span class="jump-list-form-label">Icon</span>
        <div class="jump-list-icon-picker">
            <div class="icon-picker-quick-grid icon-picker-quick-grid--wrap" data-path-list-icon-grid
                 role="group" aria-label="Common favorite icons"></div>
            <div class="icon-picker-actions">
                <button type="button" class="btn btn--sm icon-picker-more" data-path-list-icon-more>
                    <span class="icon-picker-more-preview" data-icon-picker-preview aria-hidden="true"></span>
                    <span>More Icons&hellip;</span>
                </button>
            </div>
        </div>
        <input type="hidden" data-path-list-field="icon" value="<?= ViewEscape::escape($icon) ?>">
    </div>
    <div class="jump-list-form-actions">
        <button type="button" class="btn btn--sm btn--ghost"
                data-path-list-action="cancel">Cancel
        </button>
        <button type="button" class="btn btn--sm btn--primary"
                data-path-list-action="save">
            <?= $editId !== '' ? 'Save' : 'Add Favorite' ?>
        </button>
    </div>
</div>
