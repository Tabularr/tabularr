<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\GrowthChart;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The folder's history chart and its table of periods.
 *
 * Loaded inside `#history-modal-body` when the user opens history for a folder. The chart is
 * the library panel's, one per measure, with the period and the date as switches that load it
 * again. The table lists each period's file count, size, arrivals, removals, and net change.
 *
 * Variables injected by the controller (snake_case aliases also accepted):
 *
 * @param string $path Canonical folder path.
 * @param string $displayPath Display path (may differ from `$path`).
 * @param string $granularity Active granularity ("week", "month", etc.).
 * @param string $requestedGranularity Original requested granularity.
 *
 * @param array<int, array{
 *     value: string,
 *     label: string
 * }> $granularityOptions
 *     Available granularity levels for the toggle bar.
 *
 * @param string $basis Active date basis ("file" or "found").
 *
 * @param array<int, array{
 *     value: string,
 *     label: string,
 *     title: string
 * }> $basisOptions
 *     The dates a file can be charted by, for the second toggle bar.
 *
 * @param array<int, array{
 *     label?:            string,
 *     file_count?:       int,
 *     total_size_label?: string,
 *     added_label?:      string,
 *     added_title?:      string,
 *     removed_label?:    string,
 *     removed_title?:    string,
 *     change_tone?:      string,
 *     change_label?:     string,
 *     change_percent_label?: string
 * }> $buckets
 *     Time-bucketed data rows. An empty list shows `$emptyMessage`.
 *
 * @param array<string, string> $measureNames Each measure's name, keyed by measure.
 * @param string $measure The measure shown first.
 * @param string $chartsHtml Pre-built markup: one chart per measure, rendered by GrowthChart
 *     from measured buckets and written out as-is.
 * @param bool $hasEvents Whether the folder is a title's or a season's, which has an Events tab.
 * @param int $bucketCount Display count for the header.
 * @param string $emptyMessage Non-empty message when no data is available.
 */

$path = Cast::toString($path ?? '');
$displayPath = Cast::toString($display_path ?? $path);
$granularity = Cast::toString($granularity ?? 'week');
$requestedGranularity = Cast::toString($requested_granularity ?? $granularity);
$granularityOptions = $granularity_options ?? [];
/** @var array<int, array{value: string, label: string}> $granularityOptions */
$basis = Cast::toString($basis ?? 'file');
$basisOptions = $basis_options ?? [];
/** @var array<int, array{value: string, label: string, title: string}> $basisOptions */
$buckets = $buckets ?? [];
/** @var array<int, array{label?: string, file_count?: int, total_size_label?: string, added_label?: string, added_title?: string, removed_label?: string, removed_title?: string, change_tone?: string, change_label?: string}> $buckets */
$measureNames = $measure_names ?? [];
/** @var array<string, string> $measureNames */
$measure = Cast::toString($measure ?? '');
$chartsHtml = Cast::toString($charts_html ?? '');
$hasEvents = (bool) ($has_events ?? false);
$bucketCount = Cast::toInt($bucket_count ?? count($buckets));
$emptyMessage = trim(Cast::toString($empty_message ?? ''));

// Defines $showPath(), the user's chosen path form, for visible text and tooltips
// only. $displayPath above is a different thing: the folder path this chart is about,
// already resolved by the controller.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */

// Breadcrumb from the folder path, mirroring the file-history header so the two
// history views read the same. The last segment is the folder itself.
$normalizedPath = PathNormalizer::toUnix($displayPath);
$segments = array_values(array_filter(explode('/', $normalizedPath), static fn(string $s): bool => $s !== ''));
$crumbSegments = array_slice($segments, -4);
$crumbCount = count($crumbSegments);
?>
    <div class="history-file-head">
        <?php // Tooltip only: the crumbs are the last 4 segments, below any mount root.?>
        <div class="history-file-crumb"<?= ValueTitle::attribute($showPath($displayPath)) ?>>
            <i class="<?= Icon::FolderOpen->classes() ?>" aria-hidden="true"></i>
            <?php if ($crumbCount === 0): ?>
                <span class="history-crumb-part history-crumb-part--current">Folder history</span>
            <?php else: ?>
                <?php foreach ($crumbSegments as $i => $seg): ?>
                    <?php if ($i > 0): ?><span class="history-crumb-sep">/</span><?php endif; ?>
                    <span class="history-crumb-part<?= $i === $crumbCount - 1 ? ' history-crumb-part--current' : ''; ?>"><?= ViewEscape::escape($seg); ?></span>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div class="history-file-head-meta" data-history-panel="chart">
            <span class="history-file-count"><i class="fa-solid fa-chart-column"
                                                aria-hidden="true"></i><?= ViewEscape::escape(CountFormatter::withNoun($bucketCount, 'period', 'periods')) ?></span>
            <span class="history-file-order"><i class="<?= Icon::GroupedItems->classes() ?>"
                                                aria-hidden="true"></i><?= ViewEscape::escape(ucfirst($granularity)); ?></span>
        </div>
    </div>

<?php if ($hasEvents): ?>
    <div class="tabs" role="tablist" aria-label="Folder history">
        <button type="button" class="tabs__tab" role="tab" id="history-tab-chart" aria-selected="true" aria-controls="history-chart-panel"
                data-action="history.show-panel" data-panel="chart">Chart</button>
        <button type="button" class="tabs__tab" role="tab" id="history-tab-events" aria-selected="false" aria-controls="history-events-panel"
                data-action="history.show-panel" data-panel="events"
                hx-get="/partials/history/folder/events?path=<?= rawurlencode($path); ?>"
                hx-trigger="click once"
                hx-target="#history-events-panel"
                hx-swap="innerHTML">Events</button>
    </div>
    <div class="history-events" id="history-events-panel" role="tabpanel" aria-labelledby="history-tab-events" data-history-panel="events" hidden>
        <?= EmptyState::loading('Loading events…'); ?>
    </div>
<?php endif; ?>
<div class="history-chart-panel" id="history-chart-panel"<?= $hasEvents ? ' role="tabpanel" aria-labelledby="history-tab-chart"' : ''; ?> data-history-panel="chart">
    <section data-growth="folder" data-on-mount="growth-chart.mount">
        <div class="growth-chart-head">
            <h4 class="growth-chart-head__title"><span>The Folder Over Time</span></h4>
            <span class="growth-chart-head__switches">
                <?php if ($emptyMessage === ''): ?>
                    <?= GrowthChart::switchHtml('Measure', 'measure', $measureNames, $measure); ?>
                <?php endif; ?>
                <span class="segmented-control segmented-control--sm" id="history-granularity-toggle" role="group" aria-label="Period">
                    <?php foreach ($granularityOptions as $option): ?>
                        <?php
                        $value = (string) ($option['value'] ?? 'week');
                        $label = (string) ($option['label'] ?? ucfirst($value));
                        $isActive = $value === $granularity;
                        ?>
                        <button class="segmented-control__item<?= $isActive ? ' is-active' : ''; ?>"
                                type="button"
                                aria-pressed="<?= $isActive ? 'true' : 'false'; ?>"
                                hx-get="/partials/history/folder?path=<?= rawurlencode($path); ?>&granularity=<?= rawurlencode($value); ?>&basis=<?= rawurlencode($basis); ?>"
                                hx-target="#history-modal-body"
                                hx-swap="innerHTML"
                                data-granularity="<?= ViewEscape::escape($value); ?>"><?= ViewEscape::escape($label); ?></button>
                    <?php endforeach; ?>
                </span>
                <span class="segmented-control segmented-control--sm" id="history-basis-toggle" role="group" aria-label="Dated by">
                    <?php foreach ($basisOptions as $option): ?>
                        <?php
                        $value = (string) ($option['value'] ?? 'file');
                        $isActive = $value === $basis;
                        ?>
                        <button class="segmented-control__item<?= $isActive ? ' is-active' : ''; ?>"
                                type="button"
                                aria-pressed="<?= $isActive ? 'true' : 'false'; ?>"
                                data-tooltip="<?= ViewEscape::escape((string) ($option['title'] ?? '')) ?>"
                                hx-get="/partials/history/folder?path=<?= rawurlencode($path); ?>&granularity=<?= rawurlencode($granularity); ?>&basis=<?= rawurlencode($value); ?>"
                                hx-target="#history-modal-body"
                                hx-swap="innerHTML"
                                data-basis="<?= ViewEscape::escape($value); ?>"><?= ViewEscape::escape((string) ($option['label'] ?? $value)); ?></button>
                    <?php endforeach; ?>
                </span>
            </span>
        </div>
        <?= $chartsHtml; ?>
    </section>

<?php if ($emptyMessage !== ''): ?>
    <?= EmptyState::html($emptyMessage, icon: Icon::TimeOutline) ?>
<?php else: ?>
    <div class="history-table-scroll">
        <table class="data-table data-table--sm data-table--hover history-folder-table">
            <thead>
            <tr>
                <th>Period</th>
                <th class="data-table__num" data-tooltip="Files still present at the end of this period">Files</th>
                <th class="data-table__num" data-tooltip="Total size of files present at the end of this period">Size</th>
                <th class="data-table__num" data-tooltip="Files that arrived during this period and were still present at its end">Added</th>
                <th class="data-table__num" data-tooltip="Files present at the start of this period and gone by its end">Removed</th>
                <th class="data-table__fit" data-tooltip="Net size change, the added size minus the removed size">Change</th>
                <th class="data-table__num" data-tooltip="Size change relative to the previous period">Percent</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($buckets as $bucket): ?>
                <?php
                $changeTone = BadgeTone::tryFrom($bucket['change_tone'] ?? '') ?? BadgeTone::Neutral;
                $changeLabel = (string) ($bucket['change_label'] ?? '—');
                $changePercentLabel = (string) ($bucket['change_percent_label'] ?? '—');
                ?>
                <tr>
                    <td class="data-table__fit"><?= ViewEscape::escape((string) ($bucket['label'] ?? '—')); ?></td>
                    <td class="data-table__num"><?= ViewEscape::escape(CountFormatter::format((int) ($bucket['file_count'] ?? 0))); ?></td>
                    <td class="data-table__num"><?= ViewEscape::escape((string) ($bucket['total_size_label'] ?? '0 B')); ?></td>
                    <td class="data-table__num" data-tooltip="<?= ViewEscape::escape((string) ($bucket['added_title'] ?? '')) ?>"><?= ViewEscape::escape((string) ($bucket['added_label'] ?? '—')); ?></td>
                    <td class="data-table__num" data-tooltip="<?= ViewEscape::escape((string) ($bucket['removed_title'] ?? '')) ?>"><?= ViewEscape::escape((string) ($bucket['removed_label'] ?? '—')); ?></td>
                    <td class="data-table__fit">
                        <?= Badge::html($changeLabel, $changeTone); ?>
                    </td>
                    <td class="data-table__num"><?= ViewEscape::escape($changePercentLabel); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</div>
