<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagViewDefinitionRow;

/**
 * One rule or policy row of `pane-definitions.php`, and the whole answer of its On switch,
 * which replaces this row alone so nothing else in the table moves.
 *
 * @param TagViewDefinitionRow $row
 * @param string $view `rules` or `policies`
 * @param DateFormatter $dateFormatter template global
 */

/** @var TagViewDefinitionRow $row */
/** @var string $view */
$dates = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;
$isRules = $view === 'rules';
$modeLabels = ['add_only' => 'Add only', 'maintain' => 'Maintain'];
$effectLabels = [
    'protect_destructive' => 'Block move to trash',
    'block_mutation' => 'Block all file mutations',
    'require_dry_run' => 'Require dry run for mutations',
];
/** The menu's options, as the shared combobox reads them. */
$menuOptions = $isRules
    ? [
        ['value' => 'edit', 'label' => 'Edit Rule', 'icon' => Icon::EditItem->classes()],
        ['value' => 'preview', 'label' => 'Preview', 'icon' => Icon::Preview->classes()],
        ['value' => 'run', 'label' => 'Run Now', 'icon' => Icon::RunTask->classes(), 'separator' => true],
        ['value' => 'delete', 'label' => 'Delete Rule', 'icon' => Icon::DeleteItem->classes(), 'optClass' => 'menu-item--danger'],
    ]
    : [
        ['value' => 'edit', 'label' => 'Edit Policy', 'icon' => Icon::EditItem->classes(), 'separator' => true],
        ['value' => 'delete', 'label' => 'Delete Policy', 'icon' => Icon::DeleteItem->classes(), 'optClass' => 'menu-item--danger'],
    ];
$menuConfig = [
    'icon' => Icon::MoreActions->classes(),
    'placeholder' => '',
    'closeOnSelect' => true,
    'checkmark' => false,
    'options' => $menuOptions,
];
$rule = $row->rule;
$prefix = $isRules ? 'data-ttag-rule-' : 'data-ttag-policy-';
$data = [
    $prefix . 'id' => (string) $row->id,
    $prefix . 'name' => $row->name,
    $prefix . 'enabled' => $row->enabled ? '1' : '0',
    $prefix . 'tag-ids' => implode(',', $row->tagIds()),
];
if ($rule !== null) {
    $data['data-ttag-rule-assignment'] = $rule->assignmentMode;
    $data['data-ttag-rule-file-match'] = $rule->fileMatchMode;
    $data['data-ttag-rule-file-extensions'] = $rule->fileExtensions;
} else {
    $data['data-ttag-policy-type'] = $row->policyType;
}
$switchVals = ['enabled' => $row->enabled ? '0' : '1'];
$switchUrl = ($isRules ? '/ui/tags/rules/' : '/ui/tags/policies/') . $row->id . '/enabled';
?>
<tr class="ttag-row<?= $row->enabled ? '' : ' is-disabled' ?>"<?php foreach ($data as $attribute => $value): ?> <?= ViewEscape::escape($attribute) ?>="<?= ViewEscape::escape($value) ?>"<?php endforeach; ?><?php if ($rule !== null): ?> data-ttag-rule-conditions="<?= ViewEscape::jsonAttribute($rule->conditions, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?>"<?php endif; ?>>
    <td class="data-table__fill data-table__main ttag-col-name"><span class="parts"><?= LineParts::htmlOf(['<span class="ttag-name">' . ViewEscape::name($row->name) . '</span>', $row->stoppedSends === [] ? '' : Badge::html('Send Stopped', BadgeTone::Warning, attributes: ['data-tooltip' => implode(' ', $row->stoppedSends)])]) ?></span></td>
    <?php if ($rule !== null): ?>
        <td data-label="Assigns">
            <div class="ttag-chips">
                <?php foreach ($row->tags as $tag): ?><?= TitleTagChip::render($tag) ?><?php endforeach; ?>
                <?php if ($row->tags === []): ?><span class="data-table__none">None</span><?php endif; ?>
            </div>
        </td>
        <td class="data-table__fit data-table__muted" data-label="Mode"><?= ViewEscape::escape($modeLabels[$rule->assignmentMode] ?? $rule->assignmentMode) ?></td>
        <?php if ($rule->lastRunStatus === null || $rule->lastRunStatus === ''): ?>
            <?php // A rule that never ran says what runs it, and offers Run Now beside the line.?>
            <td class="data-table__num data-table__control" data-label="Matches">
                <span class="ttag-not-run">
                    <span class="data-table__none" data-tooltip="<?= $row->enabled ? 'The next Sync Title Tags run applies it.' : 'It is off, so nothing runs it until it is on.' ?>">Not run yet</span>
                    <button type="button" class="btn btn--ghost btn--xs" data-ttag-run-now><?= Icon::RunTask->html() ?> Run Now</button>
                </span>
            </td>
        <?php elseif ($rule->lastRunStatus === 'failed'): ?>
            <td class="data-table__num" data-label="Matches"><?= Badge::html('Run failed', BadgeTone::Danger, attributes: ['data-tooltip' => $rule->lastRunMessage ?? '']) ?></td>
        <?php else: ?>
            <?php
            $ranAt = $dates !== null && $rule->lastReconciledAt !== null ? $dates->event($rule->lastReconciledAt, '') : '';
            $runNote = ($ranAt !== '' ? 'Last run ' . $ranAt . ': ' : 'Last run: ')
                . CountFormatter::format($rule->lastAddedCount) . ' added, ' . CountFormatter::format($rule->lastRemovedCount) . ' removed'
                . ($rule->lastUnknownCount > 0 ? ', ' . CountFormatter::format($rule->lastUnknownCount) . ' unknown' : '') . '.';
            ?>
            <td class="data-table__num" data-label="Matches" data-tooltip="<?= ViewEscape::escape($runNote) ?>"><?= ViewEscape::escape(CountFormatter::format($rule->lastMatchCount)) ?></td>
        <?php endif; ?>
    <?php else: ?>
        <td class="data-table__fit data-table__muted" data-label="Effect"><?= ViewEscape::escape($effectLabels[$row->policyType] ?? str_replace('_', ' ', $row->policyType)) ?></td>
        <td data-label="Protected Tags">
            <div class="ttag-chips">
                <?php foreach ($row->tags as $tag): ?><?= TitleTagChip::render($tag) ?><?php endforeach; ?>
                <?php if ($row->tags === []): ?><span class="data-table__none">No tags, so this policy guards nothing</span><?php endif; ?>
            </div>
        </td>
    <?php endif; ?>
    <td class="data-table__fit data-table__end"
        hx-post="<?= ViewEscape::escape($switchUrl) ?>" hx-trigger="change" hx-vals="<?= ViewEscape::jsonAttribute($switchVals) ?>"
        hx-include="#ttag-pane-state, #ttag-pane-search" hx-target="closest tr" hx-swap="outerHTML">
        <?= ToggleSwitch::html($row->enabled, ['aria-label' => $row->name], small: true) ?>
    </td>
    <td class="data-table__actions">
        <div id="ttag-<?= $isRules ? 'rule' : 'policy' ?>-menu-<?= (int) $row->id ?>" class="ttag-actions-combo"
             data-ttag-menu="<?= $isRules ? 'rule' : 'policy' ?>" data-ttag-combo="<?= ViewEscape::jsonAttribute($menuConfig) ?>"></div>
    </td>
</tr>
