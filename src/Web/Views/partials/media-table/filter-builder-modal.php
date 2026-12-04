<?php
declare(strict_types=1);

use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ViewEscape;

/**
 * Filter Preset Builder modal. Static markup.
 */
$additionalFilesComboConfig = [
    'options'   => AdditionalFiles::menuOptions(),
    'value'     => AdditionalFiles::MatchingFiles->menuValue(),
    'className' => 'filter-builder-additional-files-select',
    'checkmark' => true,
];
?>
<?php /* Filter Builder Modal */ ?>
<div id="filter-builder-modal" class="modal-backdrop shared-builder-modal" data-view="default" data-builder="filter" data-builder-keys
     data-modal-dismiss="closeFilterBuilder" hidden>
    <div class="modal-content modal-size--builder shared-builder-modal-dialog filter-builder-panel"
         aria-modal="true" role="dialog" aria-labelledby="filter-builder-modal-title">
        <div class="modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::title('Filter Preset Builder', Icon::BuilderFilter, 'filter-builder-modal-title') ?>
            </div>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::FilterPresetBuilder, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close filter preset builder', ['data-action' => 'builder.close']) ?>
            </div>
        </div>

        <div class="modal-body modal-body--scrollable shared-builder-body filter-builder-body">
            <div class="shared-builder-default-only">
                <input type="hidden" id="filter-builder-preset-id" value="">

                <div class="field-group shared-builder-header-panel">
                    <div class="shared-builder-header-row shared-builder-header-row--preset">
                        <div class="shared-builder-header-main">
                            <label class="shared-builder-field-label" for="filter-builder-preset-combo-input">Preset</label>
                            <?php
                            // The placeholder is what a draft with no preset identity shows: a
                            // new preset, or a temporary filter opened through the chip's pencil.
                            ?>
                            <div id="filter-builder-preset-combo"
                                 data-combo='{"options":[],"value":"","placeholder":"Unsaved filter","className":"shared-builder-preset-select","searchable":true,"searchAbove":10,"searchPlaceholder":"Search presets"}'></div>
                            <div class="shared-builder-hamburger-wrap">
                                <button class="btn shared-builder-hamburger-btn" type="button"
                                        data-action="builder.toggle-hamburger"
                                        aria-label="Preset menu" aria-haspopup="true" aria-expanded="false">
                                    <i class="fa-solid fa-bars" aria-hidden="true"></i>
                                </button>
                                <div id="filter-builder-hamburger-menu" class="menu" hidden
                                     role="menu" aria-label="Preset actions">
                                    <button class="menu-item" type="button" role="menuitem"
                                            data-action="builder.new-preset">
                                        <i class="<?= Icon::AddItem->classes() ?> menu-item-icon" aria-hidden="true"></i>New Preset
                                    </button>
                                    <button class="menu-item" type="button" role="menuitem"
                                            data-action="builder.duplicate-preset">
                                        <i class="<?= Icon::CopyAction->classes() ?> menu-item-icon" aria-hidden="true"></i>Duplicate Preset
                                    </button>
                                    <?php $builderKind = 'filter'; include __DIR__ . '/builder-hide-entries.php'; ?>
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
                            <label class="shared-builder-field-label" for="filter-builder-name">Name</label>
                            <input type="text" id="filter-builder-name" class="control control--sm"
                                   autocomplete="off" maxlength="100">
                            <?php $builderKind = 'filter'; include __DIR__ . '/builder-description.php'; ?>
                        </div>
                        <div class="shared-builder-header-field">
                            <?php
                            // The preset's default Also Show mode, which app/filters applies when
                            // the preset is chosen. The options are the toolbar menu's.
                            ?>
                            <label class="shared-builder-field-label" for="filter-builder-additional-files-combo-input"
                                   data-tooltip="Includes these files alongside the matches when this preset is selected.">Also Show</label>
                            <div id="filter-builder-additional-files-combo"
                                 data-combo="<?= ViewEscape::jsonAttribute($additionalFilesComboConfig) ?>"></div>
                        </div>
                    </div>

                    <?php $builderKind = 'filter'; include __DIR__ . '/builder-source.php'; ?>
                </div>
                <?= Callout::open(CalloutTone::Warning, small: true, attributes: ['id' => 'filter-builder-source-warning', 'role' => 'status', 'hidden' => true]) ?><?= Callout::close() ?>
                <?= Callout::open(CalloutTone::Warning, small: true, attributes: ['id' => 'filter-builder-notes', 'role' => 'status', 'hidden' => true]) ?><?= Callout::close() ?>

                <div class="shared-builder-fold">
                    <div class="condition-col-headers shared-builder-col-headers">
                        <span class="fbh-ctl"></span>
                        <span class="fbh-column">Column</span>
                        <span class="fbh-track">Track</span>
                        <span class="fbh-operator">Operator</span>
                        <span class="fbh-value">Value</span>
                        <span class="fbh-connector">And/Or</span>
                        <span class="fbh-actions"></span>
                    </div>
                    <div id="filter-builder-rows" class="condition-rows shared-builder-rows"></div>
                </div>
                <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::FilterBuilderGroups)): ?>
                    <?= Callout::open(CalloutTone::Guide, Icon::Guide, small: true, attributes: ['id' => 'filter-builder-condition-guide', 'hidden' => true], extra: 'filter-builder-condition-guide', tip: HelpTip::FilterBuilderGroups) ?>
                        <span>AND joins conditions in a group. OR starts another group. A file is shown when it matches every condition of at least one group.</span>
                    <?= Callout::close() ?>
                <?php endif; ?>
            </div>

            <?php /* Export region (full-modal mode) */ ?>
            <div class="shared-builder-export">
                <div class="shared-builder-io-region-header">
                    <strong><i class="<?= Icon::Export->classes() ?>" aria-hidden="true"></i> Export preset</strong>
                </div>
                <div class="shared-builder-io-region-body">
                    <?= Callout::open(CalloutTone::Accent, small: true, icon: Icon::StatusInfo, attributes: ['id' => 'filter-builder-export-note', 'hidden' => true]) ?>The file also holds what the preset came with: its description, category, search words, author, license, and the link to its page. A preset you change keeps them and says it was changed.<?= Callout::close() ?>
                    <textarea id="filter-builder-export-textarea" class="shared-builder-io-textarea" readonly
                              placeholder="Generating JSON…" rows="12"></textarea>
                </div>
            </div>

            <?php /* Import region (full-modal mode) */ ?>
            <?php $builderKind = 'filter'; include __DIR__ . '/builder-import-view.php'; ?>

            <?php /* Review region (full-modal mode) */ ?>
            <?php include __DIR__ . '/builder-review-view.php'; ?>

            <?php /* Templates region (full-modal mode) */ ?>
            <?php $builderKind = 'filter'; include __DIR__ . '/builder-preset-browser.php'; ?>

        </div>

        <?php
        // The default view's footer is a flex sibling of the scrolling .shared-builder-body,
        // so the scrollbar gutter does not run through its buttons. The status line is
        // empty and takes no room until a save writes to it.
        ?>
        <div class="modal-footer modal-footer--split shared-builder-default-only">
            <button class="btn btn--danger" type="button" id="filter-builder-delete-btn"
                    data-action="builder.delete-preset">
                <i class="<?= Icon::DeleteItem->classes() ?> button-icon" aria-hidden="true"></i>Delete Preset
            </button>
            <div class="modal-footer__actions">
                <?= InlineStatus::html('', small: true, attributes: ['id' => 'filter-builder-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" type="button" data-action="builder.close">Close</button>
                <?php
                // Shown only while editing a temporary filter, which temp-filter.js reveals.
                // It re-applies the edited rules as a temporary filter without saving them.
                ?>
                <button class="btn btn--secondary" type="button" id="filter-builder-apply-btn"
                        data-action="builder.apply-temp-filter" hidden>
                    <i class="<?= Icon::ActionApply->classes() ?> button-icon" aria-hidden="true"></i>Apply
                </button>
                <button class="btn btn--secondary" type="button" id="filter-builder-save-btn"
                        data-action="builder.save-preset" data-builder-command="save"
                        data-tooltip="Saves the preset and keeps the builder open.">Save</button>
                <button class="btn btn--primary" type="button" id="filter-builder-save-close-btn"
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
                <button class="btn btn--ghost" type="button" id="filter-builder-export-copy"
                        data-action="builder.copy-export">
                    <i class="fa-solid fa-clipboard button-icon" aria-hidden="true"></i>Copy to Clipboard
                </button>
                <button class="btn btn--primary" type="button" id="filter-builder-export-download"
                        data-action="builder.download-export">
                    <i class="<?= Icon::Download->classes() ?> button-icon" aria-hidden="true"></i>Download
                </button>
            </div>
        </div>
        <?php $builderKind = 'filter'; include __DIR__ . '/builder-import-footer.php'; ?>
        <?php include __DIR__ . '/builder-review-footer.php'; ?>
        <?php $builderKind = 'filter'; include __DIR__ . '/builder-preset-browser-footer.php'; ?>
    </div>
</div>
