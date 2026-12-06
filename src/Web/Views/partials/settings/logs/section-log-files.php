<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

/**
 * Log Files section of the Logs settings page: Open Viewer in the section header, the
 * scope filter and the name search in the table toolbar, and the inventory table in the
 * flush card, grouped by what wrote each file. The toolbar and the pager fetch
 * `/partials/logs/files` into `#logs-file-inventory`, which stays on the page so the
 * View-button listener `app/settings-logs` binds to it survives a swap. Every fetch
 * includes `#logs-file-toolbar`, so the scope and the search travel with each page. With
 * no directory configured, or no file in it, the card says so in the table's place. The
 * card holds no field of the page form. All variables and closures below are inherited
 * from the page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var callable(string): string $showHostPath Renders a path on the machine running the app.
 * @var bool $logDirConfigured
 * @var string $logDir
 * @var int $logFileTotal
 * @var bool $viewerAvailable Whether a live log exists for the viewer to tail.
 * @var string $fileScope
 * @var string $fileSearch
 * @var list<array{value: string, label: string}> $fileScopeOptions
 * @var array{fileRows: list<array{name: string, isArchive: bool, isCompressed: bool, sizeLabel: string, mtime: int, origin?: string}>, page: int, perPage: int, total: int, totalPages: int, rangeStart: int, rangeEnd: int} $fileInventory
 */

$logFilesActionsHtml = $viewerAvailable
    ? '<button type="button" id="logs-open-viewer" class="btn btn--sm btn--primary">'
        . '<i class="' . ViewEscape::escape(Icon::LogsPage->classes()) . '" aria-hidden="true"></i> Open Viewer</button>'
    : '';
?>
<section class="settings-section" id="log-files" data-setting-key="logs.files">
    <?= $sectionHead('log-files', $logFilesActionsHtml) ?>
    <div class="card card--flush card--clip" data-settings-form-exclude>
        <?php if (!$logDirConfigured): ?>
            <p class="data-table-caption">No log folder is configured. Set a data folder, or <code>global_config.log_dir</code> in config.json, and restart.</p>
        <?php elseif ($logFileTotal === 0): ?>
            <p class="data-table-caption">No log files found in <code data-visual-nondeterministic="text"><?= ViewEscape::shownPath($showHostPath($logDir)) ?></code>.</p>
        <?php else: ?>
            <div id="logs-file-toolbar" class="list-toolbar list-toolbar--inset list-toolbar--pinned">
                <div id="logs-file-scope" data-tooltip="Files"
                     data-combo="<?= ViewEscape::jsonAttribute(['name' => 'state', 'options' => $fileScopeOptions, 'value' => $fileScope, 'className' => 'combobox--sm']) ?>"
                     hx-get="/partials/logs/files" hx-target="#logs-file-inventory" hx-swap="innerHTML"
                     hx-include="#logs-file-toolbar, #logs-page-size" hx-trigger="change"></div>
                <?= SearchField::open(small: true) ?>
                <input id="logs-file-search" class="search-field-input" type="search" name="q" value="<?= ViewEscape::escape($fileSearch) ?>" placeholder="Search log files…"
                       aria-label="Search log files by name" autocomplete="off"
                       hx-get="/partials/logs/files" hx-target="#logs-file-inventory" hx-swap="innerHTML"
                       hx-include="#logs-file-toolbar, #logs-page-size" hx-trigger="input changed delay:300ms, search">
                <?= SearchField::close() ?>
            </div>
            <div id="logs-file-inventory">
                <?php
                $fileRows = $fileInventory['fileRows'];
                $page = $fileInventory['page'];
                $perPage = $fileInventory['perPage'];
                $total = $fileInventory['total'];
                $totalPages = $fileInventory['totalPages'];
                $rangeStart = $fileInventory['rangeStart'];
                $rangeEnd = $fileInventory['rangeEnd'];
                include __DIR__ . '/../../logs-file-inventory.php';
                ?>
            </div>
        <?php endif; ?>
    </div>
</section>
