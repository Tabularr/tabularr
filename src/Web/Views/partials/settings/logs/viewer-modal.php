<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

/**
 * The log viewer modal of the Logs settings page, in the workstation style
 * (docs/SETTINGS_UI.md): the file, level and filter controls in the header
 * beside the title, Pause Updates and Download on the right, the tail as the body and the
 * tail's cadence in the footer. `app/settings-logs` drives it through the ids below,
 * which `dom.js` names, and it polls only while the modal is open and updates are on.
 *
 * It is wide rather than standard, because log lines are long and every column the
 * dialog gives back is a wrapped line it does not have to fold. All variables below are
 * inherited from the page.
 *
 * @var list<array{value: string, label: string}> $fileOptions
 * @var list<array{value: string, label: string, disabled: bool, title: string}> $levelOptions
 * @var string $defaultFile
 * @var string $defaultLevel
 */

?>
<div id="logs-viewer-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--wide modal-size--tall"
         role="dialog" aria-modal="true" aria-labelledby="logs-viewer-title">
        <div class="modal-header modal-header--sm modal-header--wrap">
            <?= ModalChrome::title('Log Viewer', Icon::LogsPage, 'logs-viewer-title') ?>
            <div class="logs-viewer-filters">
                <div id="logs-file-combo" class="logs-viewer-file" data-tooltip="File"
                     data-combo="<?= ViewEscape::jsonAttribute([
                         'options' => $fileOptions,
                         'value' => $defaultFile,
                         'className' => 'combobox--sm',
                     ]) ?>"></div>
                <div id="logs-level-combo" class="logs-viewer-level" data-tooltip="Minimum level"
                     data-combo="<?= ViewEscape::jsonAttribute([
                         'options' => $levelOptions,
                         'value' => $defaultLevel,
                         'className' => 'combobox--sm',
                     ]) ?>"></div>
                <?= SearchField::open(small: true) ?>
                    <input type="search" id="logs-text-filter" class="search-field-input" placeholder="Filter lines…" aria-label="Filter lines" autocomplete="off">
                <?= SearchField::close() ?>
                <span class="logs-legend" aria-hidden="true">
                    <i class="logs-legend-swatch logs-legend-swatch--debug"></i>Debug
                    <i class="logs-legend-swatch logs-legend-swatch--info"></i>Info
                    <i class="logs-legend-swatch logs-legend-swatch--warning"></i>Warning
                    <i class="logs-legend-swatch logs-legend-swatch--error"></i>Error
                </span>
            </div>
            <div class="modal-header__actions">
                <button type="button" id="logs-follow-toggle" class="btn btn--sm btn--primary">
                    <i class="<?= Icon::TransportPause->classes() ?>" aria-hidden="true"></i> Pause Updates
                </button>
                <a id="logs-download-current" class="btn btn--sm btn--ghost"
                   href="/ui/logs/download?file=<?= ViewEscape::escape(rawurlencode($defaultFile)) ?>" download>
                    <i class="<?= Icon::Download->classes() ?>" aria-hidden="true"></i> Download
                </a>
                <?= ModalChrome::help(HelpDialog::LogViewer, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close log viewer', ['id' => 'logs-close-viewer']) ?>
            </div>
        </div>
        <div class="modal-body modal-body--flush logs-viewer-modal-body">
            <div class="logs-viewer-wrap">
                <div id="logs-viewer" class="log-pane log-pane--fill logs-viewer" tabindex="0" role="log"
                     data-tail-url="/ui/logs/tail"
                     data-download-url="/ui/logs/download"
                     data-state-url="/ui/logs/state"
                     data-default-file="<?= ViewEscape::escape($defaultFile) ?>"></div>
                <button type="button" id="logs-jump-bottom" class="btn btn--sm logs-jump-bottom" hidden>
                    <i class="fa-solid fa-arrow-down" aria-hidden="true"></i> Jump Down
                </button>
            </div>
        </div>
        <div class="modal-footer modal-footer--split">
            <span class="logs-viewer-note">New lines appear every 2 seconds until you pause updates. Lines below the chosen level are hidden, and an archive can only be downloaded.</span>
        </div>
    </div>
</div>
