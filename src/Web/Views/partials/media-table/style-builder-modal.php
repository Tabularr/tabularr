<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;

/**
 * Style Preset Builder modal. Static markup.
 */
?>
<?php /* Style Builder Modal */ ?>
<div id="style-builder-modal" class="modal-backdrop shared-builder-modal" data-view="default" data-builder="style" data-builder-keys
     data-modal-dismiss="closeStyleBuilder" hidden>
    <div class="modal-content modal-size--builder shared-builder-modal-dialog style-builder-panel"
         aria-modal="true" role="dialog" aria-labelledby="style-builder-modal-title">
        <div class="modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::title('Style Preset Builder', Icon::BuilderStyle, 'style-builder-modal-title') ?>
            </div>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::StylePresetBuilder, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close style preset builder', ['data-action' => 'builder.close']) ?>
            </div>
        </div>

        <div class="modal-body modal-body--scrollable shared-builder-body style-builder-body">
            <div class="shared-builder-default-only style-builder-view">
                <input type="hidden" id="style-builder-preset-id" value="">

                <div class="field-group shared-builder-header-panel">
                    <div class="shared-builder-header-row shared-builder-header-row--preset">
                        <div class="shared-builder-header-main">
                            <label class="shared-builder-field-label" for="style-builder-preset-combo-input">Preset</label>
                            <div id="style-builder-preset-combo"
                                 data-combo='{"options":[],"value":"","className":"shared-builder-preset-select","searchable":true,"searchAbove":10,"searchPlaceholder":"Search presets"}'></div>
                            <div class="shared-builder-hamburger-wrap">
                                <button class="btn shared-builder-hamburger-btn" type="button"
                                        data-action="builder.toggle-hamburger"
                                        aria-label="Preset menu" aria-haspopup="true" aria-expanded="false">
                                    <i class="fa-solid fa-bars" aria-hidden="true"></i>
                                </button>
                                <div id="style-builder-hamburger-menu" class="menu" hidden
                                     role="menu" aria-label="Preset actions">
                                    <button class="menu-item" type="button" role="menuitem"
                                            data-action="builder.new-preset">
                                        <i class="<?= Icon::AddItem->classes() ?> menu-item-icon" aria-hidden="true"></i>New Preset
                                    </button>
                                    <button class="menu-item" type="button" role="menuitem"
                                            data-action="builder.duplicate-preset">
                                        <i class="<?= Icon::CopyAction->classes() ?> menu-item-icon" aria-hidden="true"></i>Duplicate Preset
                                    </button>
                                    <?php $builderKind = 'style'; include __DIR__ . '/builder-merge-entry.php'; ?>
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
                            <label class="shared-builder-field-label" for="style-builder-name">Name</label>
                            <input type="text" id="style-builder-name" class="control control--sm"
                                   autocomplete="off" maxlength="100">
                            <?php $builderKind = 'style'; include __DIR__ . '/builder-description.php'; ?>
                        </div>
                    </div>
                    <?php $builderKind = 'style'; include __DIR__ . '/builder-source.php'; ?>
                </div>
                <?= Callout::open(CalloutTone::Warning, small: true, attributes: ['id' => 'style-builder-source-warning', 'role' => 'status', 'hidden' => true]) ?><?= Callout::close() ?>
                <?= Callout::open(CalloutTone::Warning, small: true, attributes: ['id' => 'style-builder-notes', 'role' => 'status', 'hidden' => true]) ?><?= Callout::close() ?>

                <div class="shared-builder-fold">
                    <div class="style-builder-col-headers shared-builder-col-headers">
                        <span class="sbh-ctl"></span>
                        <span class="sbh-columns">Columns</span>
                        <span class="sbh-track">Track</span>
                        <span class="sbh-operator">Operator</span>
                        <span class="sbh-value">Value</span>
                        <span class="sbh-when">When</span>
                        <span class="sbh-style">Style</span>
                        <span class="sbh-preview"></span>
                        <span class="sbh-actions"></span>
                    </div>
                    <div id="style-builder-rows" class="style-builder-rows shared-builder-rows"></div>
                </div>

                <?php /* Icon spec reference (collapsible help table) */ ?>
                <details class="reference-disclosure">
                    <summary>Icon Prefix Reference</summary>
                    <p class="field-help">The icon color is set with its own control, so a name takes no
                        <code>-#hex</code> at its end.</p>
                    <table class="data-table data-table--sm data-table--flush">
                        <thead>
                        <tr>
                            <th>Prefix</th>
                            <th>Example</th>
                            <th>Icon Collection</th>
                            <th>Website</th>
                        </tr>
                        </thead>
                        <tbody>
                        <tr>
                            <td><code class="code-token">fa-</code> <code class="code-token">fa-solid-</code></td>
                            <td><code class="code-token"><?= Icon::FavoriteSelected->glyph() ?></code></td>
                            <td>Font Awesome Solid</td>
                            <td><a href="https://fontawesome.com/icons" target="_blank"
                                   rel="noopener">fontawesome.com</a>
                            </td>
                        </tr>
                        <tr>
                            <td><code class="code-token">md-</code> <code class="code-token">mdi-</code></td>
                            <td><code class="code-token">md-home</code></td>
                            <td>Material Design Icons</td>
                            <td><a href="https://icon-sets.iconify.design/mdi/" target="_blank" rel="noopener">Iconify:
                                    Material Design Icons</a></td>
                        </tr>
                        <tr>
                            <td><code class="code-token">si-</code> <code class="code-token">simple-icons-</code></td>
                            <td><code class="code-token">si-github</code></td>
                            <td>Simple Icons</td>
                            <td><a href="https://icon-sets.iconify.design/simple-icons/" target="_blank" rel="noopener">Iconify:
                                    Simple Icons</a></td>
                        </tr>
                        <tr>
                            <td><code class="code-token">so-</code> <code class="code-token">solar-</code></td>
                            <td><code class="code-token">so-sun</code></td>
                            <td>Solar Icons</td>
                            <td><a href="https://icon-sets.iconify.design/solar/" target="_blank" rel="noopener">Iconify:
                                    Solar</a></td>
                        </tr>
                        <tr>
                            <td><code class="code-token">ti-</code> <code class="code-token">tabler-</code></td>
                            <td><code class="code-token">ti-cube</code></td>
                            <td>Tabler Icons</td>
                            <td><a href="https://icon-sets.iconify.design/tabler/" target="_blank" rel="noopener">Iconify:
                                    Tabler</a></td>
                        </tr>
                        <tr>
                            <td><code class="code-token">ph-</code> <code class="code-token">phosphor-</code></td>
                            <td><code class="code-token">ph-star</code></td>
                            <td>Phosphor Icons</td>
                            <td><a href="https://icon-sets.iconify.design/phosphor/" target="_blank" rel="noopener">Iconify:
                                    Phosphor</a></td>
                        </tr>
                        <tr>
                            <td><code class="code-token">sh-&lt;name&gt;</code></td>
                            <td><code class="code-token">sh-lidarr</code></td>
                            <td>selfh.st/icons (PNG)</td>
                            <td><a href="https://selfh.st/icons/" target="_blank" rel="noopener">selfh.st/icons</a></td>
                        </tr>
                        <tr>
                            <td><code class="code-token">auto:</code></td>
                            <td><code class="code-token">auto:language-flag</code></td>
                            <td>Automatic icons, which the value picks</td>
                            <td>—</td>
                        </tr>
                        <tr>
                            <td><code class="code-token">utf:&lt;glyph&gt;</code></td>
                            <td><code class="code-token">utf:★</code></td>
                            <td>One character, with no collection</td>
                            <td>—</td>
                        </tr>
                        </tbody>
                    </table>
                </details>
            </div>

            <?php /* Export region (full-modal mode) */ ?>
            <div class="shared-builder-export">
                <div class="shared-builder-io-region-header">
                    <strong><i class="<?= Icon::Export->classes() ?>" aria-hidden="true"></i> Export preset</strong>
                </div>
                <div class="shared-builder-io-region-body">
                    <?= Callout::open(CalloutTone::Accent, small: true, icon: Icon::StatusInfo, attributes: ['id' => 'style-builder-export-note', 'hidden' => true]) ?>The file also holds what the preset came with: its description, category, search words, author, license, and the link to its page. A preset you change keeps them and says it was changed.<?= Callout::close() ?>
                    <textarea id="style-builder-export-textarea" class="shared-builder-io-textarea" readonly
                              placeholder="Generating JSON…" rows="12"></textarea>
                </div>
            </div>

            <?php /* Import region (full-modal mode) */ ?>
            <?php $builderKind = 'style'; include __DIR__ . '/builder-import-view.php'; ?>

            <?php /* Review region (full-modal mode) */ ?>
            <?php include __DIR__ . '/builder-review-view.php'; ?>

            <?php /* Merge region (full-modal mode) */ ?>
            <?php include __DIR__ . '/builder-merge-view.php'; ?>

            <?php /* Templates region (full-modal mode) */ ?>
            <?php $builderKind = 'style'; include __DIR__ . '/builder-preset-browser.php'; ?>

        </div>

        <?php
        // The default view's footer is a flex sibling of the scrolling .shared-builder-body,
        // so the scrollbar gutter does not run through its buttons. The status line is
        // empty and takes no room until a save writes to it.
        ?>
        <div class="modal-footer modal-footer--split shared-builder-default-only">
            <button class="btn btn--danger" type="button" id="style-builder-delete-btn"
                    data-action="builder.delete-preset">
                <i class="<?= Icon::DeleteItem->classes() ?> button-icon" aria-hidden="true"></i>Delete Preset
            </button>
            <div class="modal-footer__actions">
                <?= InlineStatus::html('', small: true, attributes: ['id' => 'style-builder-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" type="button" data-action="builder.close">Close</button>
                <button class="btn btn--secondary" type="button" id="style-builder-save-btn"
                        data-action="builder.save-preset" data-builder-command="save"
                        data-tooltip="Saves the preset and keeps the builder open.">Save</button>
                <button class="btn btn--primary" type="button" id="style-builder-save-close-btn"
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
                <button class="btn btn--ghost" type="button" id="style-builder-export-copy"
                        data-action="builder.copy-export">
                    <i class="fa-solid fa-clipboard button-icon" aria-hidden="true"></i>Copy to Clipboard
                </button>
                <button class="btn btn--primary" type="button" id="style-builder-export-download"
                        data-action="builder.download-export">
                    <i class="<?= Icon::Download->classes() ?> button-icon" aria-hidden="true"></i>Download
                </button>
            </div>
        </div>
        <?php $builderKind = 'style'; include __DIR__ . '/builder-import-footer.php'; ?>
        <?php include __DIR__ . '/builder-review-footer.php'; ?>
        <?php include __DIR__ . '/builder-merge-footer.php'; ?>
        <?php $builderKind = 'style'; include __DIR__ . '/builder-preset-browser-footer.php'; ?>
    </div>
</div>
