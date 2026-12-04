<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * The footer of a preset builder's Import: Back, Load File…, and Review…, which reads the file or asks for
 * the linked preset and opens the review. Nothing is saved before the review's Save.
 *
 * @var 'column'|'filter'|'style' $builderKind
 */
?>
<div class="modal-footer modal-footer--split shared-builder-import-only">
    <button class="btn btn--ghost" type="button" data-action="builder.view-default">
        <i class="<?= Icon::Back->classes() ?> button-icon" aria-hidden="true"></i>Back
    </button>
    <div class="modal-footer__actions">
        <button class="btn btn--ghost" type="button" id="<?= ViewEscape::escape($builderKind) ?>-builder-import-choose-file"
                data-action="builder.choose-import-file">
            <i class="<?= Icon::Import->classes() ?> button-icon" aria-hidden="true"></i>Load from File…
        </button>
        <button class="btn btn--primary" type="button" id="<?= ViewEscape::escape($builderKind) ?>-builder-import-review"
                data-action="builder.import-preset">
            <i class="<?= Icon::Forward->classes() ?> button-icon" aria-hidden="true"></i>Review…
        </button>
    </div>
</div>
