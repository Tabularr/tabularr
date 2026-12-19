<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerReceipt;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackPresetLabels;

/**
 * The Triggers section of the Triggers settings page, rendered into `#triggers-list` and
 * again after every write.
 *
 * One `.data-table` in a flush card. A row is `.triggers-row` with `data-trigger-*`
 * attributes, which `app/settings-triggers` reads for its switch and its kebab: Activity,
 * Edit, Copy URL and Delete. A trigger whose URL changed says so under its name until Copy URL
 * copies the new one. A trigger whose task a trigger can no longer start shows as off, with its
 * switch turned off and disabled and the reason under its name. Last Request is the newest
 * receipt, or the newest request the token check
 * refused when that came later. A cell holds two lines, so why a trigger cannot run is one
 * line under its name, whose title holds the whole of it. The note of a changed URL is the
 * one exception, which wraps, because its end names the old address a person has to find
 * in the other app.
 *
 * Variables injected by TriggerController:
 * @var list<array{trigger: Trigger, sourceLabel: string, taskLabel: string, presetNames: list<string>, removesTracks: bool, offReason: string, tokenProblem: string, optionProblem: string, latest: ?TriggerReceipt}> $rows
 * @var string $error
 */

/** @var list<array{trigger: Trigger, sourceLabel: string, taskLabel: string, presetNames: list<string>, removesTracks: bool, offReason: string, tokenProblem: string, optionProblem: string, latest: ?TriggerReceipt}> $rows */
$rows = is_array($rows ?? null) ? $rows : [];
$error = Cast::toString($error ?? '');
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;

require __DIR__ . '/_sections.php';
/** @var callable(string, string=): string $sectionHead */

$rowActions = [
    'icon'    => Icon::MoreActions->classes(),
    'options' => [
        ['value' => 'activity', 'label' => 'Activity', 'icon' => Icon::History->classes()],
        ['value' => 'edit', 'label' => 'Edit', 'icon' => Icon::EditItem->classes()],
        ['value' => 'copy-url', 'label' => 'Copy URL', 'icon' => Icon::CopyExternalLink->classes()],
        ['value' => 'delete', 'label' => 'Delete', 'optClass' => 'menu-item--danger', 'icon' => Icon::DeleteItem->classes()],
    ],
];

/** The presets a trigger runs with, or the task's defaults when it names none. */
$presetLine = static function (string ...$names): string {
    if ($names === []) {
        return 'Task Defaults';
    }

    return CountFormatter::noun(count($names), 'Preset: ', 'Presets: ') . implode(', ', $names);
};
?>
<?php if ($error !== ''): ?>
    <?= Callout::open(CalloutTone::Danger, Icon::StatusError, small: true, attributes: ['role' => 'alert']) ?>
        <span><?= OptionName::marked($error) ?></span>
    <?= Callout::close() ?>
<?php endif; ?>

<section class="settings-section" id="triggers">
    <?= $sectionHead('triggers') ?>
    <div class="card card--flush">
        <?php if ($rows === []): ?>
            <p class="data-table-caption">No triggers yet. <?= OptionName::html('Add Trigger') ?> sets one up for Sonarr, Radarr, Lidarr, Bazarr, or any app or script that can send a web request.</p>
        <?php else: ?>
            <table class="data-table data-table--share data-table--lg data-table--inset">
                <thead>
                <tr>
                    <th class="triggers-trigger">Trigger</th>
                    <th class="data-table__fit">Source</th>
                    <th class="triggers-task settings-col-wide">Task</th>
                    <th class="data-table__fit settings-col-standard">Last Request</th>
                    <th class="data-table__fit">Enabled</th>
                    <th class="data-table__actions"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php
                    $trigger = $row['trigger'];
                    $latest = $row['latest'];
                    $presets = $presetLine(...$row['presetNames']);
                    $offReason = $row['offReason'];
                    $enabled = $trigger->isEnabled && $offReason === '';
                    ?>
                    <tr id="trigger-<?= ViewEscape::escape($trigger->id) ?>" class="triggers-row<?= $enabled ? '' : ' is-disabled' ?>"
                        data-trigger-id="<?= ViewEscape::escape($trigger->id) ?>"
                        data-trigger-uid="<?= ViewEscape::escape($trigger->uid) ?>"
                        <?= $trigger->retiredHookPath !== null ? 'data-retired-hook-path="' . ViewEscape::escape($trigger->retiredHookPath) . '"' : '' ?>
                        data-trigger-name="<?= ViewEscape::escape($trigger->name) ?>"
                        data-trigger-source="<?= ViewEscape::escape($trigger->source) ?>"
                        data-task-key="<?= ViewEscape::escape($trigger->taskKey) ?>"
                        data-preset-ids="<?= ViewEscape::escape(implode(',', $trigger->presetIds)) ?>"
                        data-token-id="<?= ViewEscape::escape($trigger->tokenId ?? '') ?>"<?= RowMenu::row('actions', $trigger->name) ?>>
                        <td class="data-table__fill triggers-trigger">
                            <span class="data-table__line"<?= ValueTitle::attribute($trigger->name) ?>><span class="triggers-name"><?= ViewEscape::name($trigger->name) ?></span></span>
                            <?php if ($offReason !== ''): ?>
                                <span class="data-table__line" role="note" tabindex="0" data-tooltip="<?= ViewEscape::escape($offReason) ?>"><span class="triggers-problem"><?= StateDot::html(StateDotTone::Warning) ?> <?= OptionName::marked($offReason) ?></span></span>
                            <?php elseif (!$trigger->isEnabled && trim($trigger->offReason ?? '') !== ''): ?>
                                <?php $stayedOff = trim($trigger->offReason ?? ''); ?>
                                <span class="data-table__line" role="note" tabindex="0" data-turned-off-note data-tooltip="<?= ViewEscape::escape($stayedOff) ?>"><span class="triggers-problem"><?= StateDot::html(StateDotTone::Warning) ?> <?= ViewEscape::escape($stayedOff) ?></span></span>
                            <?php elseif ($trigger->retiredHookPath !== null): ?>
                                <?php $urlNote = 'Its URL changed. Copy URL, then paste it into ' . $row['sourceLabel'] . ' in place of ' . $trigger->retiredHookPath . '.'; ?>
                                <span class="data-table__whole" role="note" tabindex="0" data-tooltip="<?= ViewEscape::escape($urlNote) ?>"><span class="triggers-problem"><?= StateDot::html(StateDotTone::Warning) ?> <?= OptionName::marked($urlNote) ?></span></span>
                            <?php elseif ($row['tokenProblem'] !== '' || $row['optionProblem'] !== ''): ?>
                                <span class="data-table__line" role="note" tabindex="0" data-tooltip="<?= ViewEscape::escape(trim($row['tokenProblem'] . ' ' . $row['optionProblem'])) ?>"><span class="triggers-problem"><?= StateDot::html(StateDotTone::Warning) ?> <?= ViewEscape::escape(trim($row['tokenProblem'] . ' ' . $row['optionProblem'])) ?></span></span>
                            <?php endif; ?>
                        </td>
                        <td class="data-table__fit data-table__muted"><span class="triggers-source"><?= ServiceMark::html($trigger->source, 'sm') ?><span class="triggers-source-name"><?= ViewEscape::escape($row['sourceLabel']) ?></span></span></td>
                        <td class="data-table__fill triggers-task settings-col-wide">
                            <span class="data-table__line"<?= ValueTitle::attribute($row['taskLabel']) ?>><?= ViewEscape::escape($row['taskLabel']) ?></span>
                            <span class="data-table__line data-table__muted" data-tooltip="<?= ViewEscape::escape($presets . ($row['removesTracks'] ? '. ' . TrackPresetLabels::REMOVES_TRACKS_TIP : '')) ?>"><span class="parts parts--cut"><?= LineParts::htmlOf([ViewEscape::escape($presets), $row['removesTracks'] ? Badge::html(TrackPresetLabels::REMOVES_TRACKS, BadgeTone::Warning, small: true) : '']) ?></span></span>
                        </td>
                        <td class="data-table__fit settings-col-standard">
                            <?php if ($latest === null): ?>
                                <span class="data-table__none">Never</span>
                            <?php else: ?>
                                <span class="data-table__line"<?= $latest->reason !== null ? ' data-tooltip="' . ViewEscape::escape($latest->reason) . '"' : '' ?>><span class="triggers-outcome"><?= StateDot::html(StateDotTone::forTriggerOutcome($latest->outcome)) ?><?= ViewEscape::escape($latest->outcome->label()) ?></span></span>
                                <span class="data-table__line data-table__muted"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($latest->receivedAt) : ViewEscape::escape($latest->receivedAt) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="data-table__fit">
                            <?= ToggleSwitch::html($enabled, [
                                'data-action-change' => 'triggers.toggle',
                                'aria-label'         => 'Enable ' . $trigger->name,
                            ] + ($offReason !== '' ? ['disabled' => true] : []), small: true) ?>
                        </td>
                        <td class="data-table__actions"><div id="trigger-actions-<?= ViewEscape::escape($trigger->id) ?>" class="triggers-actions-combo" data-script-filled data-menu-name="<?= ViewEscape::escape($trigger->name) ?>" data-trigger-combo="<?= ViewEscape::jsonAttribute($rowActions) ?>"></div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>
