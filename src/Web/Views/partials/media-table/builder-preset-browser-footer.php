<?php
declare(strict_types=1);

use App\MediaTable\OnlinePresets\OnlinePresetClient;
use App\Web\Config\Icon;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The footer of a preset builder's Templates view. Back leaves a review for its preset, a preset for the
 * browser, and the browser for the builder. `app/preset-browser` shows the buttons each moment has.
 *
 * Beside Back, a link opens the page of presets.tabularr.com where a person shares a preset, in a new
 * tab as the app's other links to its websites open. It shows whatever Online Presets is set to,
 * because sharing asks nothing of that feature: the person pastes a preset there, or Share… in a
 * preset's menu fills it in.
 *
 * @var 'column'|'filter'|'style' $builderKind
 */
$kindId = ViewEscape::escape($builderKind);
?>
<div class="modal-footer modal-footer--split shared-builder-templates-only">
    <button class="btn btn--ghost" type="button" id="<?= $kindId ?>-builder-templates-back" data-action="builder.leave-templates">
        <i class="<?= Icon::Back->classes() ?> button-icon" aria-hidden="true"></i>Back
    </button>
    <a class="reference-link preset-browser-share" href="<?= ViewEscape::escape(OnlinePresetClient::SHARE_PAGE) ?>" target="_blank" rel="noopener noreferrer"
       data-tooltip="Opens the page of presets.tabularr.com where you share a preset with everyone who uses Tabularr">
        <?= Icon::Website->html('button-icon') ?>Share a Preset on presets.tabularr.com</a>
    <div class="modal-footer__actions shared-builder-templates-actions">
        <?= InlineStatus::html('', small: true, attributes: ['id' => $builderKind . '-builder-templates-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
        <span id="<?= $kindId ?>-builder-templates-count" class="modal-statusbar" aria-live="polite" hidden>0 selected</span>
        <span id="<?= $kindId ?>-builder-templates-kept" class="modal-statusbar" hidden></span>
        <span id="<?= $kindId ?>-builder-templates-selection-control" class="preset-browser-multiple">
            <?= ToggleSwitch::html(false, [
                'id' => $builderKind . '-builder-templates-selection-mode',
                'data-action-change' => 'builder.template-selection-mode',
            ], caption: 'Select Multiple', small: true) ?>
        </span>
        <button class="btn btn--ghost" type="button" id="<?= $kindId ?>-builder-templates-customize"
                disabled hidden data-action="builder.customize-template">
            <i class="<?= Icon::EditItem->classes() ?> button-icon" aria-hidden="true"></i>Customize
        </button>
        <?php include __DIR__ . '/builder-add-template.php'; ?>
        <button class="btn btn--primary" type="button"
                id="<?= $kindId ?>-builder-templates-import" disabled hidden data-action="builder.import-template"
                data-tooltip="Saves templates as presets.">
            <i class="<?= Icon::Download->classes() ?> button-icon" aria-hidden="true"></i><span id="<?= $kindId ?>-builder-templates-import-label">Import Template</span>
        </button>
    </div>
</div>
