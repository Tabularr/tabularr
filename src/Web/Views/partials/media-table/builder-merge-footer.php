<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\InlineStatus;

/**
 * The footer of a preset builder's Merge Presets view.
 *
 * @var 'column'|'style' $builderKind
 */
$mergeId = $builderKind . '-builder-merge';
?>
<div class="modal-footer modal-footer--split shared-builder-merge-only">
    <button class="btn btn--ghost" type="button" id="<?= $mergeId ?>-back" data-action="builder.leave-merge">
        <i class="<?= Icon::Back->classes() ?> button-icon" aria-hidden="true"></i>Back
    </button>
    <span id="<?= $mergeId ?>-count" class="modal-statusbar" aria-live="polite"></span>
    <div class="modal-footer__actions">
        <?= InlineStatus::html('', small: true, attributes: ['id' => $mergeId . '-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
        <button class="btn btn--primary" type="button" id="<?= $mergeId ?>-save" disabled
                data-action="builder.merge-presets" data-tooltip="Saves the result as a new preset.">
            <i class="<?= Icon::PresetMerge->classes() ?> button-icon" aria-hidden="true"></i>Merge Presets
        </button>
    </div>
</div>
