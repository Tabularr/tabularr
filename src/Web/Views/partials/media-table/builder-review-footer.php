<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ViewEscape;

/**
 * The footer of a preset builder's review: Back, and the actions `app/preset-review` draws, which are Save
 * for an import and Save as a New Preset and Update for a newer version.
 *
 * @var 'column'|'filter'|'style' $builderKind
 */
$reviewId = ViewEscape::escape($builderKind) . '-builder-review';
?>
<div class="modal-footer modal-footer--split preset-review-only">
    <button class="btn btn--ghost" type="button" data-action="builder.review-back">
        <i class="<?= Icon::Back->classes() ?> button-icon" aria-hidden="true"></i>Back
    </button>
    <div class="modal-footer__actions">
        <?= InlineStatus::html('', small: true, attributes: ['id' => $reviewId . '-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
        <div id="<?= $reviewId ?>-actions" class="preset-review-actions"></div>
    </div>
</div>
