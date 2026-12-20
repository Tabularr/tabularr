<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\Models\TaskPresetUsage;
use App\Web\Config\Icon;
use App\Web\Help\HelpTopic;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackPresetLabels;

/**
 * The Presets section of the Task Presets settings page, rendered into
 * `#task-presets-list` and again after every row action.
 *
 * One `.data-table` in a flush card, with a group row per task. A row is
 * `.task-presets-row` with `data-preset-*` attributes, which `app/settings-task-presets`
 * reads for its kebab: Edit, Rename, Duplicate, Copy JSON and Delete. A built-in preset comes
 * first, with a lock, and is read-only, so its kebab holds View, Duplicate and Copy JSON. The preset's
 * description sits under its name, and a track preset that removes tracks has a badge beside it. A group row holds Learn More once a help page claims its task. Used By names the schedules and triggers that hold the
 * preset, because those are what refuse its delete, and for a preset of a task that nothing can
 * start with a preset, such as Empty Trash, it says that nothing can use the preset.
 *
 * Variables injected by TaskPresetPageController:
 * @var list<array{taskKey: string, label: string, icon: string, unused: string, rows: list<array{preset: TaskPreset, usage: TaskPresetUsage}>}> $groups
 * @var string $error
 */

/** @var list<array{taskKey: string, label: string, icon: string, unused: string, rows: list<array{preset: TaskPreset, usage: TaskPresetUsage}>}> $groups */
$groups = is_array($groups ?? null) ? $groups : [];
$error = Cast::toString($error ?? '');
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;

require __DIR__ . '/_sections.php';
/** @var callable(string, string=): string $sectionHead */

/** @return list<array{value: string, label: string, optClass?: string, icon: string}> */
$rowActions = static fn(bool $builtIn): array => $builtIn ? [
    ['value' => 'edit', 'label' => 'View', 'icon' => Icon::Preview->classes()],
    ['value' => 'duplicate', 'label' => 'Duplicate', 'icon' => Icon::CopyAction->classes()],
    ['value' => 'copy-json', 'label' => 'Copy JSON', 'icon' => Icon::Export->classes()],
] : [
    ['value' => 'edit', 'label' => 'Edit', 'icon' => Icon::EditItem->classes()],
    ['value' => 'rename', 'label' => 'Rename', 'icon' => Icon::EditItem->classes()],
    ['value' => 'duplicate', 'label' => 'Duplicate', 'icon' => Icon::CopyAction->classes()],
    ['value' => 'copy-json', 'label' => 'Copy JSON', 'icon' => Icon::Export->classes()],
    ['value' => 'delete', 'label' => 'Delete', 'optClass' => 'menu-item--danger', 'icon' => Icon::DeleteItem->classes()],
];

/** The schedules, then the triggers, each on its own line, or why nothing can use the preset. */
$usedBy = static function (TaskPresetUsage $usage, string $unused): string {
    if ($unused !== '') {
        return '<span role="note">' . ViewEscape::escape($unused) . '</span>';
    }
    if (!$usage->isInUse()) {
        return '<span class="data-table__none">—</span>';
    }
    $lines = '';
    foreach (['Schedules' => $usage->schedules, 'Triggers' => $usage->triggers] as $kind => $names) {
        if ($names !== []) {
            $lines .= '<span class="data-table__line">' . ViewEscape::escape($kind . ': ' . implode(', ', $names)) . '</span>';
        }
    }

    return $lines;
};

$comboJson = static fn(bool $builtIn): string => ViewEscape::jsonAttribute([
    'icon'    => Icon::MoreActions->classes(),
    'options' => $rowActions($builtIn),
]);
?>
<?php if ($error !== ''): ?>
    <?= Callout::open(CalloutTone::Danger, Icon::StatusError, small: true, attributes: ['role' => 'alert']) ?>
        <span><?= OptionName::marked($error) ?></span>
    <?= Callout::close() ?>
<?php endif; ?>

<section class="settings-section" id="task-presets">
    <?= $sectionHead('task-presets') ?>
    <div class="card card--flush">
        <?php if ($groups === []): ?>
            <p class="data-table-caption">No task presets yet. <?= OptionName::html('New Preset') ?> starts one.</p>
        <?php else: ?>
            <table class="data-table data-table--share data-table--lg data-table--inset data-table--grouped">
                <thead>
                <tr>
                    <th>Preset</th>
                    <th class="settings-col-wide">Used By</th>
                    <th class="data-table__fit settings-col-standard">Changed</th>
                    <th class="data-table__actions"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($groups as $group): ?>
                    <tr id="task-presets-group-<?= ViewEscape::escape($group['taskKey']) ?>" class="data-table__group">
                        <th scope="colgroup" colspan="4"><?php if ($group['icon'] !== ''): ?><i class="fa-solid <?= ViewEscape::escape($group['icon']) ?>" aria-hidden="true"></i> <?php endif; ?><?= ViewEscape::escape($group['label']) ?> <?= LearnMore::html(HelpTopic::task($group['taskKey']), $helpTopics ?? null) ?></th>
                    </tr>
                    <?php foreach ($group['rows'] as $row): ?>
                        <?php $preset = $row['preset']; ?>
                        <?php $description = trim($preset->description ?? ''); ?>
                        <tr id="task-preset-<?= ViewEscape::escape($preset->id) ?>" class="task-presets-row"
                            data-preset-id="<?= ViewEscape::escape($preset->id) ?>"
                            data-preset-name="<?= ViewEscape::escape($preset->presetName) ?>"
                            data-task-key="<?= ViewEscape::escape($preset->taskKey) ?>"
                            data-built-in="<?= $preset->isBuiltIn() ? '1' : '0' ?>"<?= RowMenu::row('actions', $preset->presetName) ?>>
                            <td class="data-table__fill task-presets-preset">
                                <span class="data-table__line"><span class="parts parts--cut"><?= LineParts::htmlOf([($preset->isBuiltIn() ? '<i class="' . Icon::Locked->classes() . ' task-presets-lock" role="img" aria-label="Built-in preset" data-tooltip="Built-in preset"></i> ' : '') . '<span class="task-presets-name">' . ViewEscape::name($preset->presetName) . '</span>', $preset->removesTracks() ? Badge::html(TrackPresetLabels::REMOVES_TRACKS, BadgeTone::Warning, small: true, attributes: ['data-tooltip' => TrackPresetLabels::REMOVES_TRACKS_TIP]) : '']) ?></span></span>
                                <?php if ($description !== ''): ?>
                                    <span class="data-table__line data-table__muted"<?= ValueTitle::attribute($description) ?>><?= OptionName::marked($description) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="data-table__muted settings-col-wide"><?= $usedBy($row['usage'], $group['unused']) ?></td>
                            <td class="data-table__fit data-table__muted settings-col-standard"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($preset->updatedAt) : ViewEscape::escape($preset->updatedAt) ?></td>
                            <td class="data-table__actions"><div id="task-preset-actions-<?= ViewEscape::escape($preset->id) ?>" class="task-presets-actions-combo" data-script-filled data-menu-name="<?= ViewEscape::escape($preset->presetName) ?>" data-preset-combo="<?= $comboJson($preset->isBuiltIn()) ?>"></div></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>
