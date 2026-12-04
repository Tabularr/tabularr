<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ViewEscape;

/**
 * The create-tag dialog of the media page's title tag editor. A tag saved here joins the
 * open editor already selected. Settings → Title Tags edits tags in its own editor.
 *
 * Laid out with the `.modal-form-grid` label-left recipe from modals.css. The
 * label sits in a fixed left column and the control and its help text on the
 * right. Icon owns a row and carries the same 9x2 quick grid as the favorites
 * form. Color and the live chip share the Appearance row.
 *
 * @param string $csrfToken Raw CSRF token; this file escapes it.
 *
 * $previewChipHtml below is pre-built markup: the resting chip, from
 * App\Web\Presenters\TitleTagChip, which escapes everything it is given.
 */

/** @var string $csrfToken */
$csrfEsc = ViewEscape::escape(Cast::toString($csrfToken ?? ''));
?>
<div id="ttag-tag-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--sm" role="dialog" aria-modal="true" aria-labelledby="ttag-tag-modal-title">
        <div class="modal-header">
            <?php
            // Icon, title and subtitle are siblings of one grid rather than an icon
            // beside a nested text block. `.modal-header` centers its children, so a
            // subtitle that wraps onto a second line would center the icon against
            // the whole two-line block and float it beside the gap between the lines.
            // The grid pins the icon to the title's row and runs the subtitle
            // full-width underneath.
            ?>
            <div class="modal-header__main modal-header__main--icon">
                <?= ModalChrome::titleIcon(Icon::Tag) ?>
                <?= ModalChrome::title('New Tag', id: 'ttag-tag-modal-title') ?>
            </div>
            <?= ModalChrome::help(HelpDialog::NewTitleTag, $helpTopics ?? null) ?>
            <?= ModalChrome::close('Close tag editor', ['data-ttag-close' => true]) ?>
        </div>

        <form id="ttag-tag-form" class="modal-form"
              action="/ui/tags/save" method="post" data-ttag-media-tag-form>
            <div class="modal-body modal-form-grid">
                <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">
                <input type="hidden" name="id" id="ttag-tag-id" value="">
                <input type="hidden" name="sort_order" id="ttag-tag-sort-order" value="0">

                <div class="field modal-form-row">
                    <label for="ttag-tag-label">Label</label>
                    <div class="modal-form-control">
                        <input type="text" id="ttag-tag-label" name="label" maxlength="80" required
                               autocomplete="off">
                    </div>
                </div>

                <div class="field modal-form-row">
                    <label for="ttag-tag-description">Description</label>
                    <div class="modal-form-control">
                        <textarea id="ttag-tag-description" class="ttag-tag-description" name="description" maxlength="500" rows="2"></textarea>
                    </div>
                </div>

                <div class="field modal-form-row title-tag-icon-row">
                    <span class="modal-form-label">Icon</span>
                    <div class="modal-form-control">
                        <div class="title-tag-icon-controls">
                            <div class="icon-picker-quick-grid" id="ttag-icon-quick-picks"
                                 role="group" aria-label="Common tag icons"></div>
                            <div class="icon-picker-actions">
                                <button type="button" class="btn btn--ghost icon-picker-more" id="ttag-icon-more">
                                    <span class="icon-picker-more-preview is-empty" data-icon-picker-preview
                                          aria-hidden="true"></span>
                                    <span>More Icons&hellip;</span>
                                </button>
                                <button type="button" class="btn btn--ghost icon-picker-clear" data-icon-picker-clear hidden>
                                    <span aria-hidden="true">&times;</span> No Icon
                                </button>
                            </div>
                            <input type="hidden" id="ttag-tag-icon" name="icon" value="">
                        </div>
                    </div>
                </div>

                <div class="field modal-form-row">
                    <span class="modal-form-label">Appearance</span>
                    <div class="modal-form-control title-tag-appearance-controls">
                        <button type="button" class="btn btn--icon color-trigger" id="ttag-color-trigger"
                                data-tooltip="Pick a color" aria-label="Pick a tag color">
                            <span class="color-trigger-symbol" id="ttag-color-trigger-symbol">
                            <?= Icon::StyleColor->html() ?>
                            </span>
                        </button>
                        <input type="hidden" name="color" id="ttag-tag-color" value="">
                        <?php /* The same renderer every other chip goes through, so what the
                                 user sees while creating the tag is what renders everywhere.
                                 title-tag-modal.js replaces it as the form is typed in. */ ?>
                        <?php $previewChipHtml = TitleTagChip::plain(
                            'Preview',
                            extraClass: 'ttag-tag-preview',
                            attributes: ['id' => 'ttag-tag-preview'],
                        ); ?>
                        <?= $previewChipHtml ?>
                        <div class="popover popover--sm popover--fixed color-popover" id="ttag-color-popover"
                             data-color-trigger="#ttag-color-trigger" hidden></div>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <?= InlineStatus::html('', attributes: ['data-ttag-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" type="button" data-ttag-close>Cancel</button>
                <button class="btn btn--primary" type="submit">
                    <i class="<?= Icon::Save->classes() ?>"></i>
                    Save Tag
                </button>
            </div>
        </form>
    </div>
</div>
