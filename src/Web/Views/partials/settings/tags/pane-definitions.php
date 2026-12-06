<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagViewDefinitionRow;
use App\Web\Query\TagViewPage;

/**
 * The body of the Auto Tagging and Safety policies panes, included by `pane.php`.
 *
 * Each row is `definition-row.php`. A rule row has under it a slot that Preview fills with the
 * dry run, which starts under the rule's tags on the row's own background. The On switch
 * posts at once and answers with its row alone. The menu and the rule and policy
 * dialogs belong to `settings-title-tags-definitions.js`, which reads the row's
 * `data-ttag-rule-*` or `data-ttag-policy-*` attributes.
 *
 * @param string $view `rules` or `policies`
 * @param string $q
 * @param TagViewPage<TagViewDefinitionRow> $rows
 * @param array<string, string> $query
 * @param string $activeSort
 * @param string $activeDir
 * @param bool $sortChanged
 * @param DateFormatter $dateFormatter template global
 * @param string $headerCellsHtml built here: the sort buttons of `_pane-sort.php` and literal labels
 */

/** @var TagViewPage<TagViewDefinitionRow> $rows */
/** @var string $view */
$search = is_string($q ?? null) ? $q : '';
$isRules = $view === 'rules';
require __DIR__ . '/_pane-sort.php';
/** @var callable(string, string, string, string=): string $sortHeader */

// The header row's cells, documented in the docblock above.
$headerCellsHtml = $isRules
    ? $sortHeader('Rule', 'name', 'asc', 'data-table__fill ttag-col-name') . '<th>Assigns</th><th class="data-table__fit">Mode</th>'
        . $sortHeader('Titles', 'titles', 'desc', 'data-table__num')
    : $sortHeader('Policy', 'name', 'asc', 'data-table__fill ttag-col-name') . '<th class="data-table__fit">Effect</th><th>Protected Tags</th>';
$headerCellsHtml .= $sortHeader('On', 'enabled', 'desc', 'data-table__fit') . '<th class="data-table__actions"></th>';
$columnCount = $isRules ? 6 : 5;

?>
<div class="ttag-table-wrap" data-table-scroll>
    <?php if ($rows->rows === [] && $isRules && $search === ''): ?>
        <?= EmptyState::open(attributes: ['id' => 'ttag-rules-empty']) ?>
            <?= Icon::AutomaticRule->html('empty-state__icon') ?>
            <?= EmptyState::textOpen() ?>
                <p class="empty-state__title">No Auto Tagging rule yet</p>
                <p class="empty-state__hint">A rule tags every title that matches it, by file name or anything the <?= OptionName::html('Media Table') ?> filters on, and can send its tags to Sonarr, Radarr, and Lidarr.</p>
            <?= EmptyState::textClose() ?>
            <div class="empty-state__actions">
                <button type="button" class="btn btn--ghost btn--sm" hx-get="/partials/tags/rules/starters" hx-target="#ctx-dialog-anchor" hx-swap="innerHTML"><?= Icon::AutomaticRule->html() ?> Starter Rules</button>
                <button type="button" class="btn btn--primary btn--sm" data-ttag-new-rule><?= Icon::AddItem->html() ?> New Rule</button>
            </div>
        <?= EmptyState::close() ?>
    <?php elseif ($rows->rows === []): ?>
        <?= Callout::open(icon: Icon::StatusInfo, small: true) ?>
            <span><?= ViewEscape::escape(match (true) {
            $search !== '' => ($isRules ? 'No rule matches “' : 'No policy matches “') . $search . '”.',
            default => 'No safety policy yet. A policy keeps tasks from changing the files of titles that carry its tags.',
            }) ?></span>
        <?= Callout::close() ?>
    <?php else: ?>
        <div class="data-table-stack"><table class="data-table data-table--share data-table--lg data-table--inset data-table--stack ttag-list">
            <thead>
            <tr><?= $headerCellsHtml ?></tr>
            </thead>
            <tbody>
            <?php foreach ($rows->rows as $row): ?>
                <?php require __DIR__ . '/definition-row.php'; ?>
                <?php if ($isRules): ?>
                    <?php // Preview's dry run lands in this row's slot, under the rule's tags. The row shows only while the slot holds one.?>
                    <tr class="data-table__detail data-table__detail--inline" hidden><td></td><td colspan="<?= (int) ($columnCount - 1) ?>" class="ttag-row-slot" id="title-tag-rule-preview-<?= (int) $row->id ?>"></td></tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>
