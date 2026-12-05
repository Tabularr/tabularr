<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HelpIcon;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;

/**
 * Column Preset Builder modal.
 *
 * Column metadata loads when the builder first opens.
 */
?>
<div id="column-builder-modal" class="modal-backdrop shared-builder-modal" data-view="default" data-builder="column" data-builder-keys
     data-modal-dismiss="closeColumnBuilder" hidden>
    <div id="column-builder-panel"
         class="modal-content modal-size--builder shared-builder-modal-dialog"
         aria-modal="true" role="dialog" aria-labelledby="column-builder-modal-title">
        <div class="modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::title('Column Preset Builder', Icon::BuilderColumns, 'column-builder-modal-title') ?>
            </div>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::ColumnPresetBuilder, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close column preset builder', ['data-action' => 'builder.close']) ?>
            </div>
        </div>
        <div class="modal-body modal-body--scrollable shared-builder-body">
            <div class="shared-builder-default-only">
                <input type="hidden" id="column-builder-preset-id" value="">

                <div class="field-group shared-builder-header-panel">
                    <div class="shared-builder-header-row shared-builder-header-row--preset">
                        <div class="shared-builder-header-main">
                            <label class="shared-builder-field-label" for="column-builder-preset-combo-input">Preset</label>
                            <div id="column-builder-preset-combo"
                                 data-combo='{"options":[],"value":"","className":"shared-builder-preset-select","searchable":true,"searchAbove":10,"searchPlaceholder":"Search presets"}'></div>
                            <div class="shared-builder-hamburger-wrap">
                                <button class="btn shared-builder-hamburger-btn" type="button"
                                        data-action="builder.toggle-hamburger"
                                        aria-label="Preset menu" aria-haspopup="true" aria-expanded="false">
                                    <i class="fa-solid fa-bars" aria-hidden="true"></i>
                                </button>
                                <div id="column-builder-hamburger-menu" class="menu" hidden
                                     role="menu" aria-label="Preset actions">
                                    <button class="menu-item" type="button" role="menuitem"
                                            data-action="builder.new-preset">
                                        <i class="<?= Icon::AddItem->classes() ?> menu-item-icon" aria-hidden="true"></i>New Preset
                                    </button>
                                    <button class="menu-item" type="button" role="menuitem"
                                            data-action="builder.duplicate-preset">
                                        <i class="<?= Icon::CopyAction->classes() ?> menu-item-icon" aria-hidden="true"></i>Duplicate Preset
                                    </button>
                                    <button class="menu-item" type="button" role="menuitem"
                                            data-action="builder.save-as-new">
                                        <i class="<?= Icon::Save->classes() ?> menu-item-icon" aria-hidden="true"></i>Save as New…
                                    </button>
                                    <button class="menu-item" type="button" role="menuitem" id="column-builder-revert" disabled
                                            data-action="builder.revert">
                                        <i class="<?= Icon::Undo->classes() ?> menu-item-icon" aria-hidden="true"></i>Revert Changes
                                    </button>
                                    <?php $builderKind = 'column'; include __DIR__ . '/builder-merge-entry.php'; ?>
                                    <?php include __DIR__ . '/builder-hide-entries.php'; ?>
                                    <div class="menu-sep" role="presentation" aria-hidden="true"></div>
                                    <button class="menu-item" type="button" role="menuitem"
                                            data-action="builder.open-export">
                                        <i class="<?= Icon::Export->classes() ?> menu-item-icon"
                                           aria-hidden="true"></i>Export…
                                    </button>
                                    <button class="menu-item" type="button" role="menuitem"
                                            data-action="builder.open-import">
                                        <i class="<?= Icon::Import->classes() ?> menu-item-icon"
                                           aria-hidden="true"></i>Import…
                                    </button>
                                    <button class="menu-item" type="button" role="menuitem"
                                            data-action="builder.share-preset">
                                        <i class="<?= Icon::SharePreset->classes() ?> menu-item-icon"
                                           aria-hidden="true"></i>Share…
                                    </button>
                                    <div class="menu-sep" role="presentation" aria-hidden="true"></div>
                                    <button class="menu-item" type="button" role="menuitem"
                                            data-action="builder.enter-templates">
                                        <i class="<?= Icon::BuilderTemplate->classes() ?> menu-item-icon"
                                           aria-hidden="true"></i>Templates…
                                    </button>
                                </div>
                            </div>
                            <label class="shared-builder-field-label" for="column-builder-name">Name</label>
                            <input type="text" id="column-builder-name" class="control control--sm"
                                   autocomplete="off" maxlength="100">
                            <?php $builderKind = 'column'; include __DIR__ . '/builder-description.php'; ?>
                        </div>
                    </div>
                    <?php $builderKind = 'column'; include __DIR__ . '/builder-source.php'; ?>
                </div>
                <?= Callout::open(CalloutTone::Warning, small: true, attributes: ['id' => 'column-builder-source-warning', 'role' => 'status', 'hidden' => true]) ?><?= Callout::close() ?>
                <?= Callout::open(CalloutTone::Warning, small: true, attributes: ['id' => 'column-builder-notes', 'role' => 'status', 'hidden' => true]) ?><?= Callout::close() ?>

                <div class="shared-builder-fold shared-builder-fold--contained">
                    <div class="column-builder-headers shared-builder-col-headers">
                        <span class="shared-builder-head-cell"></span>
                        <span class="shared-builder-head-cell">Column</span>
                        <span class="shared-builder-head-cell">Format</span>
                        <span class="shared-builder-head-cell">Width</span>
                        <span class="shared-builder-head-cell">Name</span>
                        <span class="shared-builder-head-cell shared-builder-head-cell-icon"></span>
                        <span class="shared-builder-head-cell shared-builder-head-cell-icon"></span>
                        <?php // Over each row's sort button, the help says what a sort does in Folder View.?>
                        <span class="shared-builder-head-cell shared-builder-head-cell-icon"><?= HelpIcon::popover('Sorting', 'The sort button of a row, under this icon, sorts the files by its column, first in ascending order, then in descending order, then not at all, and a preset sorts by one column. In Folder View it sorts the files within each folder, and a click on a table header sorts the folders.') ?></span>
                        <span class="shared-builder-head-cell shared-builder-head-cell-icon"></span>
                    </div>
                    <div id="column-builder-rows" class="column-builder-rows shared-builder-rows">
                    </div>
                </div>
            </div>

            <?php /* Export region (full-modal mode) */ ?>
            <div class="shared-builder-export">
                <div class="shared-builder-io-region-header">
                    <strong><i class="<?= Icon::Export->classes() ?>" aria-hidden="true"></i> Export preset</strong>
                </div>
                <div class="shared-builder-io-region-body">
                    <?= Callout::open(CalloutTone::Accent, small: true, icon: Icon::StatusInfo, attributes: ['id' => 'column-builder-export-note', 'hidden' => true]) ?>The file also holds what the preset came with: its description, category, search words, author, license, and the link to its page. A preset you change keeps them and says it was changed.<?= Callout::close() ?>
                    <textarea id="column-builder-export-textarea" class="shared-builder-io-textarea" readonly
                              placeholder="Generating JSON…" rows="12"></textarea>
                </div>
            </div>

            <?php /* Import region (full-modal mode) */ ?>
            <?php $builderKind = 'column'; include __DIR__ . '/builder-import-view.php'; ?>

            <?php /* Review region (full-modal mode) */ ?>
            <?php include __DIR__ . '/builder-review-view.php'; ?>

            <?php /* Merge region (full-modal mode) */ ?>
            <?php include __DIR__ . '/builder-merge-view.php'; ?>

            <?php /* Templates region (full-modal mode) */ ?>
            <?php $builderKind = 'column'; include __DIR__ . '/builder-preset-browser.php'; ?>
        </div>

        <?php
        // The default view's footer is a flex sibling of the scrolling .shared-builder-body,
        // so the scrollbar gutter does not run through its buttons. The status line is
        // empty and takes no room until a save writes to it.
        ?>
        <div class="modal-footer modal-footer--split shared-builder-default-only">
            <button class="btn btn--danger" type="button" id="column-builder-delete-btn"
                    data-action="builder.delete-preset">
                <i class="<?= Icon::DeleteItem->classes() ?> button-icon" aria-hidden="true"></i>Delete Preset
            </button>
            <div class="modal-footer__actions">
                <?= InlineStatus::html('', small: true, attributes: ['id' => 'column-builder-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" type="button" data-action="builder.close">Close</button>
                <button class="btn btn--secondary" type="button" id="column-builder-save-btn"
                        data-action="builder.save-preset" data-builder-command="save"
                        data-tooltip="Saves the preset and keeps the builder open.">Save</button>
                <button class="btn btn--primary" type="button" id="column-builder-save-close-btn"
                        data-action="builder.save-close" data-builder-command="save-close"
                        data-tooltip="Saves the preset and closes the builder.">
                    <i class="<?= Icon::Save->classes() ?> button-icon" aria-hidden="true"></i>Save &amp; Close
                </button>
            </div>
        </div>
        <?php /* The export, import and templates views each pin their own footer, shown by the same data-view rule. */ ?>
        <div class="modal-footer modal-footer--split shared-builder-export-only">
            <button class="btn btn--ghost" type="button" data-action="builder.view-default">
                <i class="<?= Icon::Back->classes() ?> button-icon" aria-hidden="true"></i>Back
            </button>
            <div class="modal-footer__actions">
                <button class="btn btn--ghost" type="button" id="column-builder-export-copy"
                        data-action="builder.copy-export">
                    <i class="fa-solid fa-clipboard button-icon" aria-hidden="true"></i>Copy to Clipboard
                </button>
                <button class="btn btn--primary" type="button" id="column-builder-export-download"
                        data-action="builder.download-export">
                    <i class="<?= Icon::Download->classes() ?> button-icon" aria-hidden="true"></i>Download
                </button>
            </div>
        </div>
        <?php $builderKind = 'column'; include __DIR__ . '/builder-import-footer.php'; ?>
        <?php include __DIR__ . '/builder-review-footer.php'; ?>
        <?php include __DIR__ . '/builder-merge-footer.php'; ?>
        <?php $builderKind = 'column'; include __DIR__ . '/builder-preset-browser-footer.php'; ?>
    </div>
</div>
