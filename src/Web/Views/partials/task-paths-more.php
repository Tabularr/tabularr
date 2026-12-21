<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StagedCopyNames;
use App\Web\Presenters\TaskPathsDisclosure;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The "extra target paths" disclosure on the task dashboard.
 *
 * One partial renders both states, and each state's button swaps the whole
 * `.td-path-extra` container for the other one, so expanding is reversible.
 *
 * Used two ways, both rendering this same file:
 *   - inline `include` from task-dashboard-content.php for the initial collapsed
 *     state of every job row and Active Now card;
 *   - `GET /partials/task-paths/{id}[?expanded=1]` over HTMX for each subsequent
 *     toggle.
 *
 * Targeting uses `closest .td-path-extra` rather than an id, because a job can
 * appear twice on the dashboard, as an active card and as a history row, so an id
 * would not be unique and the swap could hit the wrong copy.
 *
 * @param int          $pathsJobId    Job id, for the toggle's endpoint.
 * @param bool         $pathsExpanded Whether the extra paths are currently shown.
 * @param list<string> $paths         Paths beyond the 3-path preview. The expanded list shows
 *                                    them up to the run's listed limit and counts the rest.
 * @param StagedCopyNames $stagedCopyNames The video of each copy that waits in Staged Files, which a
 *                                    line names in the copy's place.
 */

$pathsJobId = Cast::toInt($pathsJobId ?? 0);
$pathsExpanded = (bool) ($pathsExpanded ?? false);
/** @var list<string> $paths */
$paths = is_array($paths ?? null) ? array_values($paths) : [];
// Defined here rather than inherited from task-dashboard-content.php, because this
// partial is also served on its own over HTMX, where there is no parent scope to
// inherit from.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */
$pathsListed = array_slice($paths, 0, max(0, SettingsRegistry::TASK_TARGET_PATHS_LISTED - 3));
$stagedCopyNames = ($stagedCopyNames ?? null) instanceof StagedCopyNames ? $stagedCopyNames : StagedCopyNames::none();
$pathsUnlisted = count($paths) - count($pathsListed);
?>
<span class="td-path-extra">
    <?php if ($pathsExpanded): ?>
        <?php foreach ($pathsListed as $pathsExtra): ?>
            <?php $copyLabel = $stagedCopyNames->label($pathsJobId, $pathsExtra); ?>
            <?php if ($copyLabel !== null): ?>
                <span class="td-path-line is-staged-copy"<?= ValueTitle::attribute(NameMark::plain($copyLabel)) ?>><?= OptionName::marked($copyLabel) ?></span>
            <?php else: ?>
                <span class="td-path-line"<?= ValueTitle::attribute($showPath($pathsExtra)) ?>><?= ViewEscape::shownPath($showPath($pathsExtra)) ?></span>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if ($pathsUnlisted > 0): ?>
            <span class="td-path-line"><?= OptionName::marked(TaskPathsDisclosure::unlistedNote($pathsUnlisted)) ?></span>
        <?php endif; ?>
        <button class="td-path-more" type="button"
                hx-get="/partials/task-paths/<?= $pathsJobId ?>"
                hx-target="closest .td-path-extra"
                hx-swap="outerHTML">
            <?= ViewEscape::escape(TaskPathsDisclosure::hideLabel()), "\n" ?>
        </button>
    <?php elseif ($pathsListed !== []): ?>
        <button class="td-path-more" type="button"
                hx-get="/partials/task-paths/<?= $pathsJobId ?>?expanded=1"
                hx-target="closest .td-path-extra"
                hx-swap="outerHTML">
            <?= ViewEscape::escape(TaskPathsDisclosure::showLabel(count($pathsListed), $pathsUnlisted)), "\n" ?>
        </button>
    <?php endif; ?>
</span>
