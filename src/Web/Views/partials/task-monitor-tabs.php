<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Web\Presenters\ViewEscape;

/**
 * The task monitor's outcome filter, a chip per outcome with its count and the color its
 * segment has in the progress bar above.
 *
 * The shell renders them once, and every pull of `/files` sends them again out of band
 * with fresh counts and the tab that pull was for. A tab that does not apply to the task,
 * such as Changed on a read-only inspection, is left out, and so are Staged, Deferred, and
 * Blocked for a run that has no such file. In a narrow window every other tab with no file is hidden too.
 *
 * @param TaskMonitorTab|null $tab The tab the list shows.
 * @param array<string, int> $tabCounts Keyed by TaskMonitorTab value.
 * @param array{result_profile?: string, change_verb?: string, processed_verb?: string, result_words?: array<string, string>} $definition
 * @param bool $dryRun Whether the run changed nothing by design.
 * @param bool $oob Whether this renders as an out-of-band swap.
 */
$tab = ($tab ?? null) instanceof TaskMonitorTab ? $tab : TaskMonitorTab::All;
/** @var array<string, int> $tabCounts */
$tabCounts = is_array($tabCounts ?? null) ? $tabCounts : [];
$definition = is_array($definition ?? null) ? $definition : [];
$dryRun = (bool) ($dryRun ?? false);
$oob = (bool) ($oob ?? false);


$profile = TaskResultProfile::tryFrom(strtolower(Cast::toString($definition['result_profile'] ?? 'mutation')))
    ?? TaskResultProfile::Mutation;
$wording = TaskResultWording::fromDefinitionArray($definition);
?>
<div class="tm-filters" id="tm-tabs" role="tablist" aria-label="Outcome"<?= $oob ? ' hx-swap-oob="true"' : '' ?>>
    <?php foreach (TaskMonitorTab::cases() as $candidate): ?>
        <?php
        $label = $candidate->label($profile, $wording, $dryRun);
        $isCurrent = $candidate === $tab;
        $isEmpty = !$isCurrent && $candidate !== TaskMonitorTab::All && ($tabCounts[$candidate->value] ?? 0) === 0;
        if ($label === null || ($isEmpty && in_array($candidate, [TaskMonitorTab::Staged, TaskMonitorTab::Deferred, TaskMonitorTab::Blocked], true))) {
            continue;
        }
        ?>
        <button type="button"
                class="chip<?= $isCurrent ? ' is-active' : '' ?><?= $isEmpty ? ' is-empty' : '' ?>"
                role="tab"
                aria-selected="<?= $isCurrent ? 'true' : 'false' ?>"
                data-action="task-monitor.set-tab"
                data-tab="<?= ViewEscape::escape($candidate->value) ?>">
            <?php if ($candidate !== TaskMonitorTab::All): ?>
                <span class="tm-outcome-square tm-outcome--<?= ViewEscape::escape($candidate->value) ?>" aria-hidden="true"></span>
            <?php endif; ?>
            <?= ViewEscape::escape($label) ?>
            <b class="chip__count"><?= ViewEscape::escape(CountFormatter::format($tabCounts[$candidate->value] ?? 0)) ?></b>
        </button>
    <?php endforeach; ?>
</div>
