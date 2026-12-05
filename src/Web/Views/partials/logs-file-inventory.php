<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;

/**
 * The log file table plus its pager, GET /partials/logs/files.
 *
 * Rendered two ways from one file so the inventory has a single owner: included by the
 * Log Files section for the first paint, and served standalone for the pager, which
 * swaps it into `#logs-file-inventory`. It emits the table and its foot only, never the
 * wrapping element, which stays on the page so the View-button click listener bound to
 * it survives a swap. It is the shell's table (docs/SETTINGS_UI.md) with a
 * group row where the origin changes, and Modified leaves below 1200px.
 *
 * Variables injected by SettingsLogsController:
 * @param list<array{name: string, isArchive: bool, isCompressed: bool,
 *                   sizeLabel: string, mtime: int, origin?: string}> $fileRows
 * @param int $page
 * @param int $perPage
 * @param int $total
 * @param int $totalPages
 * @param int $rangeStart
 * @param int $rangeEnd
 */

/** @var list<array{name: string, isArchive: bool, isCompressed: bool, sizeLabel: string, mtime: int, origin?: string}> $fileRows */
$fileRows = $fileRows ?? [];
$page = max(1, Cast::toInt($page ?? 1));
$perPage = Cast::toInt($perPage ?? SettingsRegistry::LOG_FILES_PAGE_SIZE);
$total = Cast::toInt($total ?? count($fileRows));
$totalPages = max(1, Cast::toInt($totalPages ?? 1));
$rangeStart = Cast::toInt($rangeStart ?? ($fileRows === [] ? 0 : 1));
$rangeEnd = Cast::toInt($rangeEnd ?? count($fileRows));
?>
<?php if ($fileRows === []): ?>
    <p class="data-table-caption">No log file matches this filter.</p>
<?php endif; ?>
<table id="logs-file-table" class="data-table data-table--share data-table--log data-table--inset data-table--grouped data-table--sticky"<?= $fileRows === [] ? ' hidden' : '' ?>>
    <thead>
    <tr>
        <th>Name</th>
        <th class="data-table__num">Size</th>
        <th class="data-table__num settings-col-wide">Modified</th>
        <th class="data-table__fit"></th>
    </tr>
    </thead>
    <tbody id="logs-file-table-body">
    <?php include __DIR__ . '/logs-file-table.php'; ?>
    </tbody>
</table>
<?php
$pagination = [
    'id' => 'logs-pagination',
    'ariaLabel' => 'Log file pages',
    'page' => $page,
    'perPage' => $perPage,
    'total' => $total,
    'totalPages' => $totalPages,
    'rangeStart' => $rangeStart,
    'rangeEnd' => $rangeEnd,
    'itemSingular' => 'log file',
    'itemPlural' => 'log files',
    'pageSizeOptions' => array_map(static fn(int $size): array => ['value' => (string) $size, 'label' => (string) $size], SettingsRegistry::LOG_FILES_PAGE_SIZES),
    'pageSizeName' => 'per_page',
    'pageSizeComboId' => 'logs-page-size',
    'pageSizeAttributes' => [
        'hx-get' => '/partials/logs/files',
        'hx-target' => '#logs-file-inventory',
        'hx-swap' => 'innerHTML',
        'hx-trigger' => 'change',
        'hx-vals' => '{"page":"1"}',
        'hx-include' => '#logs-file-toolbar',
    ],
    'pageAttributes' => [
        'hx-get' => '/partials/logs/files?page={page}&per_page=' . $perPage,
        'hx-target' => '#logs-file-inventory',
        'hx-swap' => 'innerHTML',
        'hx-include' => '#logs-file-toolbar',
    ],
];
require __DIR__ . '/pagination.php';
?>
