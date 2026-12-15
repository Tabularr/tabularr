<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\ImportLimit;
use App\MediaTable\Presets\PresetLimits;
use App\Tasks\Execution\Models\TaskPreset;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackPresetFormMapper;

/**
 * The Tracks Preset Builder: the preset picker and its menu, the menu of track types, the
 * settings form, the result panel and the footer. The Result button shows only in a window too
 * narrow for the panel beside the settings, and `data-result` on the body says it is pressed.
 *
 * Export and Import replace the body and the footer with their own, as the column builder's
 * do, and Templates replaces the menu and the settings. `data-view` on the root names the view,
 * and each region names its views in `data-tpb-view`.
 *
 * The form posts to the form endpoint on every change and after a pause in typing, which
 * redraws the menu badges and the result panel, and a structural edit redraws its section. The menu sits outside the form, so choosing a
 * track type posts nothing. The save, the menu and the preset picker are
 * driven by app/track-preset-builder. `data-checked` on the body, a setting, the If None Match row
 * and the result panel names the checked radio inside it, which CSS reads. `data-tpb-suggestions` holds the base languages and
 * the library's languages and formats, which app/track-preset-tokens offers.
 *
 * @var \App\Tasks\Execution\Models\TaskPreset|null $preset
 * @var string $presetName
 * @var string $presetDescription
 * @var int $descriptionLength
 * @var array<string, mixed> $state
 * @var array{audio: int, text: int, video: int, custom: int} $counts
 * @var array<string, string> $languageNames
 * @var list<array{value: string, label: string, aliases: list<string>}> $languageEntries
 * @var array{languages: array<string, list<string>>, formats: array<string, list<array{value: string, label: string}>>} $suggestions
 * @var list<array<string, string>> $presetOptions
 * @var string $csrfToken
 * @var bool $standalone
 * @var bool $removesTracks
 * @var int $nameLength
 * @var list<array{id: int, name: string}> $sampleFiles
 * @var array{id: int, name: string}|null $sampleFile
 * @var string $handEdits The hand edits Edit Tracks holds, which every post of the form carries
 *     so the result shows them.
 */

$preset = $preset ?? null;
$standalone = (bool) ($standalone ?? false);
$handEdits = (string) ($handEdits ?? '');
$name = (string) ($presetName ?? '');
$description = (string) ($presetDescription ?? '');
$id = $preset instanceof TaskPreset ? $preset->id : 0;
$focus = '';
$openSection = 'audio';
$presetCombo = ViewEscape::jsonAttribute([
    'name' => 'track_preset_id',
    'value' => (string) $id,
    'options' => $presetOptions ?? [],
    // The class the Column, Filter, and Style Preset Builders name, so the list is as wide as theirs.
    'className' => 'shared-builder-preset-select',
]);
$suggestionData = ViewEscape::jsonAttribute(['entries' => $languageEntries ?? []] + ($suggestions ?? ['languages' => [], 'formats' => []]));
?>
<section class="tpb" id="track-preset-builder" data-toast-host data-view="default" data-builder-keys
         data-preset-id="<?= (int) $id ?>" data-standalone="<?= $standalone ? '1' : '0' ?>"
         data-tpb-suggestions="<?= $suggestionData ?>">
    <div class="modal-header modal-header--toolbar">
        <div class="modal-header__main">
            <?= ModalChrome::title('Tracks Preset Builder', Icon::EditTracks, 'track-preset-builder-title') ?>
        </div>
        <div class="modal-header__toolbar modal-header__toolbar--wrap" data-tpb-view="default export import">
            <label class="shared-builder-field-label" for="track-preset-selector-input">Preset</label>
            <div id="track-preset-selector" class="tpb-preset-select" data-combo="<?= $presetCombo ?>"></div>
            <div class="shared-builder-hamburger-wrap">
                <button class="shared-builder-hamburger-btn" type="button" data-track-preset-menu-toggle
                        aria-label="Preset menu" aria-expanded="false" aria-haspopup="menu">
                    <i class="fa-solid fa-bars" aria-hidden="true"></i>
                </button>
                <div class="menu" data-track-preset-menu role="menu" aria-label="Preset menu" hidden>
                    <button type="button" class="menu-item" role="menuitem" data-track-preset-action="new">
                        <i class="<?= Icon::AddItem->classes() ?> menu-item-icon" aria-hidden="true"></i>New Preset
                    </button>
                    <button type="button" class="menu-item" role="menuitem" data-track-preset-action="duplicate">
                        <i class="<?= Icon::CopyAction->classes() ?> menu-item-icon" aria-hidden="true"></i>Duplicate Preset
                    </button>
                    <button type="button" class="menu-item" role="menuitem" data-track-preset-action="rename">
                        <i class="<?= Icon::EditItem->classes() ?> menu-item-icon" aria-hidden="true"></i>Rename Preset
                    </button>
                    <div class="menu-sep" role="presentation"></div>
                    <button type="button" class="menu-item" role="menuitem" data-track-preset-action="export">
                        <i class="<?= Icon::Export->classes() ?> menu-item-icon" aria-hidden="true"></i>Export…
                    </button>
                    <button type="button" class="menu-item" role="menuitem" data-track-preset-action="import">
                        <i class="<?= Icon::Import->classes() ?> menu-item-icon" aria-hidden="true"></i>Import…
                    </button>
                    <div class="menu-sep" role="presentation"></div>
                    <button type="button" class="menu-item" role="menuitem" data-track-preset-action="templates">
                        <i class="<?= Icon::BuilderTemplate->classes() ?> menu-item-icon" aria-hidden="true"></i>Templates…
                    </button>
                    <div class="menu-sep" role="presentation"></div>
                    <button type="button" class="menu-item menu-item--danger" role="menuitem" data-track-preset-action="delete">
                        <i class="<?= Icon::DeleteItem->classes() ?> menu-item-icon" aria-hidden="true"></i>Delete Preset
                    </button>
                </div>
            </div>
            <?php require __DIR__ . '/_removal.php'; ?>
            <span class="tpb-header-field tpb-header-field--name">
                <label class="shared-builder-field-label" for="track-preset-name">Name</label>
                <input id="track-preset-name" type="text" class="control control--sm control--fit tpb-name" maxlength="<?= (int) $nameLength ?>"
                       required value="<?= ViewEscape::escape($name) ?>" autocomplete="off">
            </span>
            <span class="tpb-header-field tpb-header-field--description">
                <label class="shared-builder-field-label" for="track-preset-description">Description</label>
                <input id="track-preset-description" type="text" class="control control--sm tpb-description" maxlength="<?= (int) $descriptionLength ?>"
                       placeholder="<?= PresetLimits::DESCRIPTION_PLACEHOLDER ?>" value="<?= ViewEscape::escape($description) ?>" autocomplete="off">
            </span>
        </div>
        <div class="modal-header__actions">
            <?= ModalChrome::help(HelpDialog::TracksPresetBuilder, $helpTopics ?? null) ?>
            <?= ModalChrome::close($standalone ? 'Close tracks preset builder' : 'Back to tracks', ['data-track-preset-close' => true]) ?>
        </div>
    </div>

    <div class="tpb-body" data-tpb-view="default templates" data-checked="<?= ViewEscape::escape($openSection) ?>">
        <?php require __DIR__ . '/_nav.php'; ?>
        <?php // Below Narrow the result has no column of its own, and this shows it in place of the settings.?>
        <div class="tpb-result-toggle" data-tpb-view="default templates">
            <button type="button" class="btn btn--sm" data-track-preset-result aria-pressed="false" aria-controls="tpb-result">
                <?= Icon::Preview->html('button-icon') ?>Result
            </button>
        </div>
        <?php require __DIR__ . '/_templates.php'; ?>
        <form id="track-preset-form" class="tpb-main" data-tpb-view="default" novalidate
              hx-post="/partials/ctx-dialog/edit-tracks/preset-builder/form" hx-trigger="change, tpb-input-pause" hx-swap="none">
            <?php if (!$standalone): ?>
                <input type="hidden" name="_hand_edits" value="<?= ViewEscape::escape($handEdits) ?>" data-tpb-hand-edits>
            <?php endif; ?>
            <?php foreach (TrackPresetFormMapper::KINDS as $kind): ?>
                <?php require __DIR__ . '/_section.php'; ?>
            <?php endforeach; ?>
            <?php require __DIR__ . '/_custom-rules.php'; ?>
            <?php require __DIR__ . '/_convert.php'; ?>
        </form>
        <?php require __DIR__ . '/_result.php'; ?>
    </div>

    <div class="tpb-io" data-tpb-view="export">
        <div class="shared-builder-io-region-header">
            <strong><i class="<?= Icon::Export->classes() ?>" aria-hidden="true"></i> Export preset</strong>
        </div>
        <div class="shared-builder-io-region-body">
            <textarea id="track-builder-export-textarea" class="shared-builder-io-textarea" readonly
                      aria-label="Preset JSON" rows="12"></textarea>
        </div>
    </div>

    <div class="tpb-io" data-tpb-view="import">
        <div class="shared-builder-io-region-header">
            <strong><i class="<?= Icon::Import->classes() ?>" aria-hidden="true"></i> Import preset</strong>
        </div>
        <div class="shared-builder-io-region-body">
            <div class="shared-builder-io-file-tools">
                <button class="btn btn--sm" type="button" data-track-preset-action="choose-import-file">
                    <i class="<?= Icon::BrowseFolder->classes() ?> button-icon" aria-hidden="true"></i>Load from File…
                </button>
                <span class="shared-builder-io-file-name" id="track-builder-import-file-name"></span>
            </div>
            <input type="file" id="track-builder-import-file" accept="application/json,.json" data-most-bytes="<?= ImportLimit::MOST_BYTES ?>" hidden>
            <textarea id="track-builder-import-textarea" class="shared-builder-io-textarea" aria-label="Preset JSON"
                      rows="12"></textarea>
            <?= InlineStatus::html('', attributes: ['id' => 'track-builder-import-status', 'role' => 'status', 'aria-live' => 'polite'], extra: 'shared-builder-io-status') ?>
        </div>
    </div>

    <div class="modal-footer modal-footer--split" data-tpb-view="default">
        <?php if (!$standalone): ?>
            <button class="btn btn--ghost" type="button" data-track-preset-back>
                <i class="<?= Icon::Back->classes() ?> button-icon" aria-hidden="true"></i>Back to Tracks
            </button>
            <span class="field-help tpb-back-note">Unsaved changes stay here while you go back.</span>
        <?php endif; ?>
        <div class="modal-footer__actions">
            <?= InlineStatus::html('', small: true, attributes: ['id' => 'track-preset-builder-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
            <?php if ($standalone): ?>
                <button class="btn btn--ghost" type="button" data-track-preset-close>Close</button>
            <?php else: ?>
                <button class="btn btn--secondary" type="button" data-track-preset-apply data-tooltip="Runs this preset on the tracks in Edit Tracks without saving it.">
                    <i class="<?= Icon::ActionApply->classes() ?> button-icon" aria-hidden="true"></i>Apply to These Tracks
                </button>
            <?php endif; ?>
            <button class="btn btn--secondary" type="button" data-track-preset-save data-builder-command="save"
                    data-tooltip="Saves the preset and keeps the builder open.">Save</button>
            <button class="btn btn--primary" type="button" data-track-preset-save-close data-builder-command="save-close"
                    data-tooltip="<?= $standalone ? 'Saves the preset and closes the builder.' : 'Saves the preset and goes back to the tracks.' ?>">
                <i class="<?= Icon::Save->classes() ?> button-icon" aria-hidden="true"></i>Save &amp; Close
            </button>
        </div>
    </div>
    <div class="modal-footer modal-footer--split" data-tpb-view="templates">
        <button class="btn btn--ghost" type="button" id="tracks-builder-templates-back" data-action="track-templates.leave">
            <i class="<?= Icon::Back->classes() ?> button-icon" aria-hidden="true"></i>Back
        </button>
        <span id="tracks-builder-templates-count" class="modal-statusbar" aria-live="polite" hidden>0 selected</span>
        <div class="modal-footer__actions">
            <?= InlineStatus::html('', small: true, attributes: ['id' => 'tracks-builder-templates-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
            <button class="btn btn--ghost" type="button" id="tracks-builder-templates-customize" disabled data-action="track-templates.customize"
                    data-tooltip="Opens the template as a new preset to change before saving.">
                <i class="<?= Icon::EditItem->classes() ?> button-icon" aria-hidden="true"></i>Customize
            </button>
            <button class="btn btn--primary" type="button" id="tracks-builder-templates-import" disabled data-action="track-templates.import"
                    data-tooltip="Saves templates as presets.">
                <i class="<?= Icon::Download->classes() ?> button-icon" aria-hidden="true"></i><span id="tracks-builder-templates-import-label">Import Template</span>
            </button>
        </div>
    </div>
    <div class="modal-footer modal-footer--split" data-tpb-view="export">
        <button class="btn btn--ghost" type="button" data-track-preset-action="view-default">
            <i class="<?= Icon::Back->classes() ?> button-icon" aria-hidden="true"></i>Back
        </button>
        <div class="modal-footer__actions">
            <button class="btn btn--ghost" type="button" id="track-builder-export-copy" data-track-preset-action="copy-export">
                <i class="fa-solid fa-clipboard button-icon" aria-hidden="true"></i>Copy to Clipboard
            </button>
            <button class="btn btn--primary" type="button" data-track-preset-action="download-export">
                <i class="<?= Icon::Download->classes() ?> button-icon" aria-hidden="true"></i>Download
            </button>
        </div>
    </div>
    <div class="modal-footer modal-footer--split" data-tpb-view="import">
        <button class="btn btn--ghost" type="button" data-track-preset-action="view-default">
            <i class="<?= Icon::Back->classes() ?> button-icon" aria-hidden="true"></i>Back
        </button>
        <div class="modal-footer__actions">
            <button class="btn btn--primary" type="button" data-track-preset-action="import-preset">
                <i class="<?= Icon::ActionApply->classes() ?> button-icon" aria-hidden="true"></i>Import
            </button>
        </div>
    </div>
    <input type="hidden" id="track-preset-csrf" value="<?= ViewEscape::escape(Cast::toString($csrfToken ?? '')) ?>">
</section>
