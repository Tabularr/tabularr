<?php
declare(strict_types=1);

use App\Core\Progress\StageSnapshot;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatter;
use App\Library\References\ReferenceIndex;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Jobs\TaskJob;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StagedCopyNames;
use App\Web\Presenters\TaskMonitorSidePanel;
use App\Web\Presenters\TaskPathsDisclosure;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The task monitor's Run Info panel: the stages of a file-mode run that declared them, the
 * options the run used, what it ran over, who started it, and Undo for a finished rename.
 *
 * The Run Info button hides this panel.
 *
 * Each block is a card, and the options are grouped the way the Run Task panel groups
 * them. A value the run changed carries a marker the legend names, and every value's
 * tooltip says where it came from, so no row repeats its source in words.
 *
 * @param TaskJob|null $job
 * @param array<string, mixed> $definition The task definition's `toArray()`, or [].
 * @param array<string, array{value: mixed, source: RunSettingSource}> $recordedSettings The
 *        run's settings record, or [].
 * @param array<string, mixed> $presetOptions The run's preset as frozen at launch, or [].
 * @param array<string, array{value: mixed, source: RunSettingSource}> $currentDefaults
 *        Today's defaults, for a key the record lacks.
 * @param ReferenceIndex|null $references What the row ids of an option name, or null to show the ids.
 * @param array<string, list<string>> $recordNames The names of the rows of this installation the run's options hold, by option key, or [].
 * @param StageSnapshot|null $sideStages A checklist to show here, or null for none.
 * @param bool $runOver
 * @param \App\Web\Presenters\FinishedAfterStop|null $finishedAfter The files Tabularr finished after the run stopped.
 * @param int $undoCount The renames Undo would put back, or 0.
 * @param bool $undoMoves Whether Undo moves files back to the folders they came from rather than renaming them.
 * @param bool $undoPruned Whether the move list went with the pruned task history.
 * @param \App\MediaServer\MetadataLocks\LockedCounts|null $undoLocks What Undo Lock would unlock.
 * @param string $staysOpen What the run does not hold, '' for nothing to say.
 * @param DateFormatter|null $dateFormatter The per-request template global.
 * @param bool $libraryReadOnly The per-request template global.
 */
$job = ($job ?? null) instanceof TaskJob ? $job : null;
/** @var array<string, mixed> $definition */
$definition = is_array($definition ?? null) ? $definition : [];
/** @var array<string, array{value: mixed, source: RunSettingSource}> $recordedSettings */
$recordedSettings = is_array($recordedSettings ?? null) ? $recordedSettings : [];
/** @var array<string, mixed> $presetOptions */
$presetOptions = is_array($presetOptions ?? null) ? $presetOptions : [];
/** @var array<string, array{value: mixed, source: RunSettingSource}> $currentDefaults */
$currentDefaults = is_array($currentDefaults ?? null) ? $currentDefaults : [];
$sideStages = ($sideStages ?? null) instanceof StageSnapshot ? $sideStages : null;
$runOver = (bool) ($runOver ?? false);
/** @var DateFormatter|null $dateFormatter */
$dateFormatter = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;


$panel = $job !== null
        ? TaskMonitorSidePanel::build($job, $definition, $recordedSettings, $presetOptions, $currentDefaults, Cast::toString($scanScope ?? ''), ($references ?? null) instanceof ReferenceIndex ? $references : null, ($stagedCopyNames ?? null) instanceof StagedCopyNames ? $stagedCopyNames : null, TaskMonitorSidePanel::recordNamesOf($recordNames ?? null))
        : null;

/** The marker class of a value's source, or '' for a default. */
$markerClass = static fn(RunSettingSource $source): string => match ($source) {
    RunSettingSource::Run => 'is-run',
    RunSettingSource::Preset => 'is-preset',
    default => '',
};
?>
<aside class="tm-side" id="tm-side" aria-label="Run info" tabindex="-1">
    <?php
    $oob = false;
    require __DIR__ . '/task-monitor-side-stages.php';
    ?>

    <?php if ($job !== null && $panel !== null): ?>
        <?php
        $oob = false;
        require __DIR__ . '/task-monitor-side-run.php';
        ?>

        <?php
        $oob = false;
        require __DIR__ . '/task-monitor-finished-after.php';
        require __DIR__ . '/task-monitor-renumbered-side.php';
        require __DIR__ . '/task-monitor-undo.php';
        require __DIR__ . '/task-monitor-undo-lock.php';
        ?>
        <?php if (Cast::toString($staysOpen ?? '') !== ''): ?>
            <section class="card card--sm tm-side-section">
                <h3 class="tm-side-heading">What Stays Open</h3>
                <p class="tm-side-note"><?= ViewEscape::escape(Cast::toString($staysOpen ?? '')) ?></p>
            </section>
        <?php endif; ?>

        <?php if ((bool) ($libraryReadOnly ?? false) && (bool) ($definition['writes_files'] ?? false) && ($job->finishedAt ?? '') !== ''): ?>
            <?= LibraryAccessLink::callout(Cast::toInt($undoCount ?? 0) > 0 ? 'Retry and Undo are off for this task' : 'Retry is off for this task') ?>
        <?php endif; ?>

        <section class="card card--sm tm-side-section">
            <div class="tm-side-section-head">
                <h3 class="tm-side-heading">Settings</h3>
                <?php if ($panel['markers'] !== []): ?>
                    <span class="tm-side-legend">
                        <?php foreach ($panel['markers'] as $marker): ?>
                            <span class="tm-side-legend-item <?= ViewEscape::escape($markerClass($marker)) ?>"><?= ViewEscape::escape($marker->label()) ?></span>
                        <?php endforeach; ?>
                    </span>
                <?php endif; ?>
            </div>

            <?php if ($panel['presets'] !== []): ?>
                <div class="tm-side-option tm-side-option--tags">
                    <span class="tm-side-key">Preset</span>
                    <span class="tm-side-tags">
                        <?php foreach ($panel['presets'] as $preset): ?>
                            <?= Badge::html($preset, mono: true, wrap: true) ?>
                        <?php endforeach; ?>
                    </span>
                </div>
            <?php endif; ?>

            <?php
            $foldedGroups = [];
            foreach ($panel['groups'] as $group):
                $visibleRows = array_values(array_filter($group['rows'], static fn(array $row): bool => !$row['folded']));
                $foldedRows = array_values(array_filter($group['rows'], static fn(array $row): bool => $row['folded']));
                if ($foldedRows !== []) {
                    $foldedGroups[] = ['title' => $group['title'], 'rows' => $foldedRows];
                }
                if ($visibleRows === []) {
                    continue;
                }
            ?>
                <div class="tm-side-group">
                    <h4 class="tm-side-subheading"><?= ViewEscape::name($group['title']) ?></h4>
                    <?php foreach ($visibleRows as $row): ?>
                        <?php require __DIR__ . '/task-monitor-option-row.php'; ?>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>

            <?php if ($foldedGroups !== []): ?>
                <details class="tm-side-more">
                    <summary>More Options</summary>
                    <?php foreach ($foldedGroups as $group): ?>
                        <div class="tm-side-group">
                            <h4 class="tm-side-subheading"><?= ViewEscape::name($group['title']) ?></h4>
                            <?php foreach ($group['rows'] as $row): ?>
                                <?php require __DIR__ . '/task-monitor-option-row.php'; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </details>
            <?php endif; ?>

            <?php if ($panel['groups'] === []): ?>
                <p class="tm-side-note">Every option used its default.</p>
            <?php elseif ($panel['unlisted']): ?>
                <p class="tm-side-note">The rest used their defaults from <?= AppLink::html(SettingsDestination::Tasks, setting: 'tasks.defaults', section: 'run-options') ?>.
                </p>
            <?php endif; ?>
        </section>

        <?php if ($panel['scope'] !== []): ?>
            <section class="card card--sm tm-side-section">
                <h3 class="tm-side-heading">Scope</h3>
                <?php foreach ($panel['scope'] as $entry): ?>
                    <div class="tm-side-path"<?= ValueTitle::attribute($entry['path']) ?>><?= $entry['marked'] ? OptionName::marked($entry['label']) : ViewEscape::escape($entry['label']) ?></div>
                <?php endforeach; ?>
                <?php if ($panel['scopeFolded'] !== []): ?>
                    <?php // The folded paths continue the list above them, and the toggle under them reads as the dashboard's does.?>
                    <div class="tm-side-scope-list" id="tm-side-scope-more" hidden>
                        <?php foreach ($panel['scopeFolded'] as $entry): ?>
                            <div class="tm-side-path"<?= ValueTitle::attribute($entry['path']) ?>><?= $entry['marked'] ? OptionName::marked($entry['label']) : ViewEscape::escape($entry['label']) ?></div>
                        <?php endforeach; ?>
                        <?php if ($panel['scopeUnlisted'] > 0): ?>
                            <div class="tm-side-note"><?= OptionName::marked(TaskPathsDisclosure::unlistedNote($panel['scopeUnlisted'])) ?></div>
                        <?php endif; ?>
                    </div>
                    <button type="button" class="tm-side-scope-toggle"
                            aria-expanded="false" aria-controls="tm-side-scope-more"
                            data-action="task-monitor.toggle-scope"
                            data-show-label="<?= ViewEscape::escape(TaskPathsDisclosure::showLabel(count($panel['scopeFolded']), $panel['scopeUnlisted'])) ?>"
                            data-hide-label="<?= ViewEscape::escape(TaskPathsDisclosure::hideLabel()) ?>"><?= ViewEscape::escape(TaskPathsDisclosure::showLabel(count($panel['scopeFolded']), $panel['scopeUnlisted'])) ?></button>
                <?php endif; ?>
            </section>
        <?php endif; ?>

    <?php endif; ?>
</aside>
