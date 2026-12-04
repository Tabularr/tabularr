<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\LibraryStatsFilterLinks;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ViewEscape;

/**
 * Live library-statistics breakdown modal.
 *
 * @param string $dimensionTitle
 * @param string $dimension Breakdown dimension ("audio.languages"), the filter target's key.
 * @param int|null $libraryId Panel scope carried into the value links, or null for all libraries.
 * @param string $scopeName
 * @param list<array{label: string, value: string, count: int}> $rows
 * @param int $uniqueValues
 * @param int $baseTotal
 */

$dimensionTitle = Cast::toString($dimensionTitle ?? 'Library Statistics');
$dimension = Cast::toString($dimension ?? '');
$libraryId = Cast::toPositiveIntOrNull($libraryId ?? null);
$scopeName = Cast::toString($scopeName ?? 'All Libraries');
$rows = is_array($rows ?? null) ? $rows : [];
$uniqueValues = Cast::toInt($uniqueValues ?? 0);
$baseTotal = Cast::toInt($baseTotal ?? 0);

// Null for a dimension whose labels are not a filter's currency. Those rows stay
// plain text rather than linking to a filter that would not match them.
$filter = LibraryStatsFilterLinks::forDimension($dimension);
?>
<div class="modal-backdrop"
     data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--sm" role="dialog" aria-modal="true" aria-label="<?= ViewEscape::escape($dimensionTitle) ?>">
        <div class="modal-header">
            <?= ModalChrome::title($dimensionTitle, 'fa-solid fa-chart-bar') ?>
            <?= ModalChrome::help(HelpDialog::LibraryStatsBreakdown, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <div class="modal-body breakdown-body">
            <div class="breakdown-meta">
                <span><?= ViewEscape::escape($scopeName) ?></span>
                <span><?= ViewEscape::escape(CountFormatter::withNoun($uniqueValues, 'unique value', 'unique values')) ?></span>
            </div>
            <?php if ($rows === []): ?>
                <?= EmptyState::open() ?>No values found.<?= EmptyState::close() ?>
            <?php else: ?>
                <div class="breakdown-scroll">
                    <table class="data-table data-table--sm data-table--sticky data-table--fixed">
                        <thead>
                        <tr>
                            <th>Value</th>
                            <th class="data-table__num breakdown-num">Count</th>
                            <th class="data-table__num breakdown-pct">Percent</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $row):
                            if (!is_array($row)) {
                                continue;
                            }
                            $label = Cast::toString($row['label'] ?? '');
                            $count = Cast::toInt($row['count'] ?? 0);
                            $percent = $baseTotal > 0 ? Cast::toInt(round(($count / $baseTotal) * 100)) : 0;
                            // Same contract as the panel tooltip: a real <a href> so
                            // middle-click and new-tab work, with temp-filter.js
                            // intercepting the plain click to apply it in place.
                            $rules = $filter !== null
                                ? LibraryStatsFilterLinks::rulesForValue($filter, Cast::toString($row['value'] ?? ''))
                                : null;
                            ?>
                            <tr>
                                <?php /* The tooltip on the cell, not only on the link: the column ellipsizes a
                                         long value, and a row whose label is plain text has no other way to
                                         show what was cut. */ ?>
                                <td class="data-table__fill" data-tooltip="<?= ViewEscape::escape($label) ?>">
                                    <?php if ($rules !== null): ?>
                                        <a class="breakdown-filter-link" data-temp-filter
                                           href="<?= ViewEscape::escape(LibraryStatsFilterLinks::href($rules, $libraryId)) ?>"
                                           data-tooltip="Show files where <?= ViewEscape::escape($dimensionTitle) ?> is <?= ViewEscape::escape($label) ?>"><?= ViewEscape::escape($label) ?></a>
                                    <?php else: ?>
                                        <?= ViewEscape::escape($label) ?>
                                    <?php endif; ?>
                                </td>
                                <td class="data-table__num"><?= ViewEscape::escape(CountFormatter::format($count)) ?></td>
                                <td class="data-table__num"><?= $percent ?>%</td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($uniqueValues > count($rows)): ?>
                            <tr class="breakdown-limit-row">
                                <td colspan="3">Showing top <?= ViewEscape::escape(CountFormatter::format(count($rows))) ?> of <?= ViewEscape::escape(CountFormatter::format($uniqueValues)) ?> values.</td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
