<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\HiddenLine;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The per-file version timeline.
 *
 * Loaded inside `#history-modal-body` when the user views history for one media
 * file. Renders every known version, live and deleted, newest first as a vertical
 * timeline, with the tasks that touched each version inline underneath it.
 *
 * Variables injected by the controller (snake_case aliases also accepted):
 *
 * @param array<int, array{
 *     id?:              int,
 *     is_live?:         bool,
 *     is_newest?:       bool,
 *     version_number?:  int,
 *     status_key?:      string,
 *     status_label?:    string,
 *     status_icon?:     string,
 *     filename?:        string,
 *     clean_title?:     string,
 *     episode_code?:    string,
 *     tags?:            list<string>,
 *     file_extension?:  string,
 *     file_size_label?: string,
 *     file_mtime_label?:string,
 *     deleted_at_label?:string,
 *     deleted_at_raw?:  string,
 *     deleted_reason?:  string,
 *     deleted_reason_text?: string,
 *     fate_label?:      string,
 *     fate_detail?:     string,
 *     replaced_by_job?: int,
 *     preview_kind?:    string,  // '' | 'live' | 'trashed'; which serve endpoint to use
 *     preview_icon?:    string,  // full class list, from Icon::previewControl()
 *     preview_title?:   string,
 *     show_restore?:    bool,    // this fate kept a copy, so Restore is a meaningful offer
 *     can_restore?:     bool,    // and that copy is still on disk
 *     restore_title?:   string,
 *     compare_after?:   int,     // the newer version a Compare on this row opens against
 *     compare_title?:   string,
 *     tasks?:           list<array<string, mixed>>
 * }> $historyRows
 *     Version entries for the file. An empty list renders the empty-state placeholder.
 *
 * @param list<array{key: string, heading: string, note: string, rows: list<array<string, mixed>>}> $historySections
 *     The same rows in the sections drawn: the file's own versions, then the other files of each
 *     episode, track, film, or extra the file holds or held, each under its heading.
 * @param string $scopePath Full Path of the selected file (drives the breadcrumb).
 * @param int $fileCount The number of the file's own versions.
 * @param int $otherFileCount The number of other files listed under the episodes, film, or extra.
 * @param string $emptyMessage Custom empty-state message.
 */

/** @var array<int, array<string, mixed>> $historyRows */
$historyRows = $history_rows ?? $historyRows ?? [];
$scopePath = Cast::toString($scope_path ?? $scopePath ?? '');
$fileCount = Cast::toInt($file_count ?? $fileCount ?? count($historyRows));
$otherFileCount = Cast::toInt($other_file_count ?? $otherFileCount ?? 0);
/** @var list<array<string, mixed>> $historySections */
$historySections = $history_sections ?? $historySections ?? [['key' => 'own', 'heading' => '', 'note' => '', 'rows' => $historyRows]];
$emptyMessage = Cast::toString($empty_message ?? $emptyMessage ?? 'No linked versions were found for this file.');
$hasNoImpactTasks = (bool) ($has_no_impact_tasks ?? $hasNoImpactTasks ?? false);

/** @var \App\Core\Utils\DateFormatter|null $dateFormatter Template global. */
$dateFormatter = $dateFormatter ?? null;
$eventTime = static fn(string $value): string => $dateFormatter !== null ? $dateFormatter->event($value) : ($value !== '' ? $value : '—');

$normalizedPath = PathNormalizer::toUnix($scopePath);
$slash = strrpos($normalizedPath, '/');
$dir = $slash !== false ? rtrim(substr($normalizedPath, 0, $slash), '/') : '';
$segments = array_values(array_filter(explode('/', $dir), static fn(string $s): bool => $s !== ''));
$crumbSegments = array_slice($segments, -4);
$crumbCount = count($crumbSegments);

// Defines $showPath(), the user's chosen path form, for visible text and tooltips
// only. Every data-* path attribute below stays in server form.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */

// Compare opens the two versions it sits between in the compare dialog, over this one.
$compareButton = static fn(int $beforeId, int $afterId, string $title): string => '<button type="button" class="btn btn--xs btn--quiet"'
    . ' data-tooltip="' . ViewEscape::escape($title) . '"'
    . ' hx-get="/partials/files/' . (int) $beforeId . '/compare/' . (int) $afterId . '"'
    . ' hx-target="#task-log-modal-anchor" hx-swap="innerHTML">'
    . Icon::CompareVersions->html() . '<span>Compare</span></button>';
?>
<div class="history-file-head">
    <?php // Only the tooltip carries the full path; the crumbs are the last 4 segments,
    // which sit below any mount root and so read the same either way.?>
    <div class="history-file-crumb"<?= ValueTitle::attribute($showPath($dir)) ?>>
        <i class="<?= Icon::FolderOpen->classes() ?>" aria-hidden="true"></i>
        <?php if ($crumbCount === 0): ?>
            <span class="history-crumb-part history-crumb-part--current">File history</span>
        <?php else: ?>
            <?php foreach ($crumbSegments as $i => $seg): ?>
                <?php if ($i > 0): ?><span class="history-crumb-sep">/</span><?php endif; ?>
                <span class="history-crumb-part<?= $i === $crumbCount - 1 ? ' history-crumb-part--current' : ''; ?>"><?= ViewEscape::escape($seg); ?></span>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <div class="history-file-head-meta">
        <span class="history-file-count"><i class="<?= Icon::GroupedItems->classes() ?>" aria-hidden="true"></i><?= ViewEscape::escape(CountFormatter::withNoun($fileCount, 'version', 'versions')) ?></span>
        <?php if ($otherFileCount > 0): ?>
            <span class="history-file-count"><i class="<?= Icon::FileHistory->classes() ?>" aria-hidden="true"></i><?= ViewEscape::escape(CountFormatter::withNoun($otherFileCount, 'other file', 'other files')) ?></span>
        <?php endif; ?>
        <span class="history-file-order"><i class="fa-solid fa-arrow-down-wide-short" aria-hidden="true"></i>Newest first</span>
        <?php // Reveals rows that ran without touching the file (skipped /
              // no-change). Hidden on load; toggles a class on the modal body so
              // CSS un-hides the .history-noimpact task rows. Only offered when
              // there is at least one such row to reveal.?>
        <?php if ($hasNoImpactTasks): ?>
            <button type="button" class="btn btn--xs" aria-pressed="false"
                    data-tooltip="Show skipped tasks and tasks that made no change"
                    data-action="history.toggle-rows" data-reveal-class="history-show-noimpact">
                <?= Icon::Tasks->html(); ?>Skipped
            </button>
        <?php endif; ?>
        <?php // Reveals the extras (IDs, job ids, task descriptions, release tags)
              // that are hidden on load to keep the timeline uncluttered. Toggles a
              // class on the modal body so CSS shows the .history-extra elements.?>
        <button type="button" class="btn btn--xs" aria-pressed="false"
                data-tooltip="Show details (IDs, task descriptions, release tags)"
                data-action="history.toggle-rows" data-reveal-class="history-show-extra">
            <i class="<?= Icon::Options->classes() ?>" aria-hidden="true"></i>Details
        </button>
    </div>
</div>
<?php if ($hasNoImpactTasks): ?>
    <?= HiddenLine::open(strip: true, attributes: ['data-history-hidden' => true, 'data-on-mount' => 'history.paint-hidden']) ?>
        <button type="button" class="btn btn--xs btn--ghost" data-tooltip="Show skipped tasks and tasks that made no change" data-action="history.show-all">Show All</button>
    <?= HiddenLine::close() ?>
<?php endif; ?>

<?php
// Read Only turns Restore off, and the dialog says so once, above the versions that offer it.
$restoreShown = array_filter($historyRows, static fn(array $row): bool => (bool) ($row['show_restore'] ?? false)) !== [];
?>
<?= ($libraryReadOnly ?? false) && $restoreShown ? LibraryAccessLink::callout('Restore is off', extra: 'history-access-notice') : '' ?>

<?php if ($historyRows === []): ?>
    <?= EmptyState::html($emptyMessage, icon: Icon::FileHistory) ?>
<?php else: ?>
    <?php foreach ($historySections as $section): ?>
    <?php
    $sectionHeading = Cast::toString($section['heading'] ?? '');
    $sectionNote = Cast::toString($section['note'] ?? '');
    /** @var list<array<string, mixed>> $sectionRows */
    $sectionRows = is_array($section['rows'] ?? null) ? $section['rows'] : [];
    ?>
    <?php if ($sectionHeading !== ''): ?>
        <h3 class="history-identity-head"><?= ViewEscape::escape($sectionHeading) ?></h3>
        <?php if ($sectionNote !== ''): ?>
            <p class="history-identity-note"><?= OptionName::marked($sectionNote) ?></p>
        <?php endif; ?>
    <?php endif; ?>
    <ol class="history-timeline">
        <?php foreach ($sectionRows as $row): ?>
            <?php
            $statusKey = Cast::toString($row['status_key'] ?? 'removed');
            $statusLabel = Cast::toString($row['status_label'] ?? '');
            $statusIcon = Cast::toString($row['status_icon'] ?? 'fa-solid fa-circle');
            $isLive = (bool) ($row['is_live'] ?? false);
            $fileId = Cast::toInt($row['id'] ?? 0);
            $filename = Cast::toString($row['filename'] ?? '');
            $title = Cast::toString($row['clean_title'] ?? '');
            $displayTitle = $title !== '' ? $title : $filename;
            $tags = is_array($row['tags'] ?? null) ? $row['tags'] : [];
            $tasks = is_array($row['tasks'] ?? null) ? $row['tasks'] : [];
            $versionNumber = Cast::toInt($row['version_number'] ?? 0);
            $ext = Cast::toString($row['file_extension'] ?? '');
            $sizeLabel = Cast::toString($row['file_size_label'] ?? '');
            $mtimeAbs = Cast::toString($row['file_mtime_label'] ?? '');
            $createdRel = $eventTime(Cast::toString($row['created_at_raw'] ?? ''));
            $createdAbs = Cast::toString($row['created_at_label'] ?? '');
            $deletedRel = $eventTime(Cast::toString($row['deleted_at_raw'] ?? ''));
            $deletedAbs = Cast::toString($row['deleted_at_label'] ?? '');
            $deletedReason = Cast::toString($row['deleted_reason'] ?? '');
            $deletedReasonText = Cast::toString($row['deleted_reason_text'] ?? '');
            $fateLabel = Cast::toString($row['fate_label'] ?? '');
            $fateDetail = Cast::toString($row['fate_detail'] ?? '');
            $replacedByJob = Cast::toInt($row['replaced_by_job'] ?? 0);
            $previewKind = Cast::toString($row['preview_kind'] ?? '');
            $previewIcon = Cast::toString($row['preview_icon'] ?? Icon::PreviewOutline->classes());
            $previewTitle = Cast::toString($row['preview_title'] ?? '');
            $showRestore = (bool) ($row['show_restore'] ?? false);
            $canRestore = (bool) ($row['can_restore'] ?? false);
            $restoreTitle = Cast::toString($row['restore_title'] ?? '');
            $restoreDetail = Cast::toString($row['restore_detail'] ?? '');
            $noCopyKept = (bool) ($row['no_copy_kept'] ?? false);
            $compareAfter = Cast::toInt($row['compare_after'] ?? 0);
            $compareTitle = Cast::toString($row['compare_title'] ?? '');
            // Top-right timestamp for a version: when it became live for the current one, and
            // when it was superseded for the rest.
            $verTimeRel = $isLive ? $createdRel : $deletedRel;
            $verTimeAbs = $isLive ? $createdAbs : $deletedAbs;
            ?>
            <li class="history-v history-v--<?= ViewEscape::escape($statusKey); ?><?= $isLive ? ' history-v--current' : ''; ?>">
                <span class="history-v-node" aria-hidden="true"><i class="<?= ViewEscape::escape($statusIcon); ?>"></i></span>
                <div class="history-v-body">
                    <div class="history-v-top">
                        <?php // Status badge sits immediately beside the timeline node. Its
                              // icon is on the node, so it carries the label alone.?>
                        <?= Badge::html($statusLabel, BadgeTone::Data); ?>
                        <?php if ($fileId > 0): ?>
                            <span class="history-v-id history-extra" data-tooltip="media_files.id">ID: <?= $fileId; ?></span>
                        <?php endif; ?>
                        <?php if ($verTimeRel !== '' && $verTimeRel !== '—'): ?>
                            <span class="history-v-time" data-tooltip="<?= ViewEscape::escape($verTimeAbs) ?>"><?= ViewEscape::escape($verTimeRel); ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="history-v-name">
                        <?php // Version number as a dimmed lead badge, always visible, so
                              // "which is newer" reads without opening Details.?>
                        <?php if ($versionNumber > 0): ?>
                            <?= Badge::html('v' . number_format($versionNumber)); ?>
                        <?php endif; ?>
                        <span class="history-v-title<?= $isLive ? '' : ' history-v-title--gone'; ?>"<?= ValueTitle::attribute($filename) ?>><?= ViewEscape::name($displayTitle); ?></span>
                    </div>

                    <div class="history-v-filename"<?= ValueTitle::attribute($filename) ?>><?= ViewEscape::name($filename); ?></div>

                    <?php if ($tags !== []): ?>
                        <div class="history-v-tags history-extra">
                            <?php foreach ($tags as $tag): ?>
                                <?= Badge::html(Cast::toString($tag)); ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div class="history-v-meta">
                        <span><i class="fa-regular fa-hard-drive" aria-hidden="true"></i><?= ViewEscape::escape($sizeLabel); ?></span>
                        <?php if ($ext !== ''): ?>
                            <?= Badge::html(strtoupper($ext), BadgeTone::Muted, small: true); ?>
                        <?php endif; ?>
                        <?php if ($mtimeAbs !== '' && $mtimeAbs !== '—'): ?>
                            <span data-tooltip="Modified <?= ViewEscape::escape($mtimeAbs); ?>"><i class="<?= Icon::TimeOutline->classes() ?>" aria-hidden="true"></i><?= ViewEscape::escape($mtimeAbs); ?></span>
                        <?php endif; ?>
                        <?php // Why this version ended, and who ended it. It reads "Replaced by
                              // Remove Subtitles in Other Languages", rather than a ucfirst()'d
                              // `deleted_reason` enum whose wording ("Processed") means the
                              // opposite on the task dashboard. The full sentence is the
                              // tooltip and the relative time lives top-right, so the two
                              // do not read as a duplicated "Moved 8 hours ago".?>
                        <?php // Per-version controls. Preview streams by row id. It reads the live
                              // version from its library path, and a superseded one from
                              // the trashed copy the app recorded, so neither breaks when
                              // the trash directory setting changes. Restore is offered on any
                              // version whose bytes were kept, and stays visible-but-disabled
                              // when they are gone so the timeline can say why.?>
                        <?php if ($previewKind !== '' || $showRestore || $compareAfter > 0): ?>
                            <span class="history-v-actions">
                                <?php if ($previewKind === 'live'): ?>
                                    <button type="button" class="btn btn--xs btn--quiet btn--icon" data-tooltip="<?= ViewEscape::escape($previewTitle) ?>" aria-label="<?= ViewEscape::escape($previewTitle); ?>"
                                            data-action="preview.open"
                                            data-file-id="<?= $fileId; ?>"
                                            data-ext="<?= ViewEscape::escape($ext); ?>"
                                            data-label="<?= ViewEscape::escape($filename); ?>">
                                        <i class="<?= ViewEscape::escape($previewIcon); ?>" aria-hidden="true"></i>
                                    </button>
                                <?php elseif ($previewKind === 'trashed'): ?>
                                    <button type="button" class="btn btn--xs btn--quiet btn--icon" data-tooltip="<?= ViewEscape::escape($previewTitle) ?>" aria-label="<?= ViewEscape::escape($previewTitle); ?>"
                                            data-action="preview.open-trashed-version"
                                            data-file-id="<?= $fileId; ?>"
                                            data-ext="<?= ViewEscape::escape($ext); ?>"
                                            data-label="<?= ViewEscape::escape($filename); ?>">
                                        <i class="<?= ViewEscape::escape($previewIcon); ?>" aria-hidden="true"></i>
                                    </button>
                                <?php endif; ?>
                                <?php if ($showRestore && $canRestore): ?>
                                    <button type="button" class="btn btn--xs btn--quiet"
                                            data-tooltip="<?= ViewEscape::escape($restoreTitle) ?>"
                                            hx-post="/ui/files/<?= $fileId; ?>/restore"
                                            hx-swap="none"
                                            hx-confirm="Restore this version of <?= ViewEscape::escape($filename); ?>?"
                                            data-confirm-title="Restore This Version"
                                            data-confirm-variant="warning"
                                            data-confirm-ok="Restore"
                                            data-confirm-detail="<?= ViewEscape::escape($restoreDetail); ?>"
                                            data-hx-after-request="history.restored"
                                            data-file-id="<?= $fileId; ?>">
                                        <i class="<?= Icon::RestoreVersion->classes() ?>" aria-hidden="true"></i>
                                        <span>Restore</span>
                                    </button>
                                <?php elseif ($showRestore): ?>
                                    <?php // aria-disabled, not `disabled`: Chrome drops pointer
                                          // events on a disabled control, and with them the native
                                          // tooltip that is the only thing this button is here to
                                          // say. No hx-post, so pressing it does nothing.?>
                                    <button type="button" class="btn btn--xs btn--quiet" aria-disabled="true"
                                            data-tooltip="<?= ViewEscape::escape($restoreTitle) ?>">
                                        <i class="<?= Icon::RestoreVersion->classes() ?>" aria-hidden="true"></i>
                                        <span>Restore</span>
                                    </button>
                                <?php endif; ?>
                                <?php if ($compareAfter > 0): ?>
                                    <?= $compareButton($fileId, $compareAfter, $compareTitle) ?>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                        <?php if (!$isLive && ($fateLabel !== '' || $deletedRel !== '—')): ?>
                            <span class="history-v-reason" data-tooltip="<?= ViewEscape::escape($fateDetail !== '' ? $fateDetail : $deletedAbs) ?>">
                                <i class="<?= ViewEscape::escape($statusIcon); ?>" aria-hidden="true"></i>
                                <?= ViewEscape::escape($fateLabel !== '' ? $fateLabel : 'Removed'); ?>
                            </span>
                            <?php if ($noCopyKept): ?>
                                <span class="history-v-reason">No copy was kept</span>
                            <?php endif; ?>
                            <?php if ($replacedByJob > 0): ?>
                                <span class="history-v-num history-extra" data-tooltip="task_job_id">Job: <?= $replacedByJob; ?></span>
                            <?php endif; ?>
                            <?php // Details words the stored reason, and its tooltip keeps the raw value for debugging.?>
                            <?php if ($deletedReasonText !== ''): ?>
                                <span class="history-v-num history-extra" data-tooltip="media_files.deleted_reason: <?= ViewEscape::escape($deletedReason); ?>">Reason: <?= OptionName::marked($deletedReasonText); ?></span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </li>

            <?php // Tasks are their own timeline dots, emitted right after the
                  // version they produced, so a "Convert to mp4" sits between
                  // the live result and the version it replaced.?>
            <?php foreach ($tasks as $task): ?>
                <?php
                /** @var array<string, mixed> $task */
                $tLabel = Cast::toString($task['task_label'] ?? 'Unknown task');
                $tStatusClass = Cast::toString($task['status_class'] ?? 'history-task-row--unknown');
                $tResultLabel = Cast::toString($task['result_label'] ?? '');
                $tSummary = Cast::toString($task['result_summary'] ?? '');
                $tNoImpact = (bool) ($task['is_no_impact'] ?? false);
                $tJobId = Cast::toInt($task['task_job_id'] ?? 0);
                $tCreatedRel = $eventTime(Cast::toString($task['created_at_raw'] ?? ''));
                $tCreatedAbs = Cast::toString($task['created_at_label'] ?? '');
                        $tIcon = Cast::toString($task['task_icon'] ?? Icon::TaskFallback->classes());
                $tDescription = Cast::toString($task['task_description'] ?? '');
                $tCompareBefore = Cast::toInt($task['compare_before'] ?? 0);
                ?>
                <li class="history-v history-v--task <?= ViewEscape::escape($tStatusClass); ?><?= $tNoImpact ? ' history-noimpact' : ''; ?>">
                    <span class="history-v-node" aria-hidden="true"><i class="<?= ViewEscape::escape($tIcon); ?>"></i></span>
                    <div class="history-v-body">
                        <div class="history-v-top">
                            <?php // Task label badge sits directly beside the node (icon lives on
                                  // the node), and the result word states the outcome so a dimmed
                                  // "no change" row is never an unexplained blank.?>
                            <?= Badge::html($tLabel, BadgeTone::Data); ?>
                            <?php if ($tResultLabel !== ''): ?>
                                <span class="history-v-result"><?= ViewEscape::escape($tResultLabel); ?></span>
                            <?php endif; ?>
                            <?php if ($tCompareBefore > 0): ?>
                                <?= $compareButton($tCompareBefore, Cast::toInt($task['compare_after'] ?? 0) ?: $fileId, Cast::toString($task['compare_title'] ?? '')) ?>
                            <?php endif; ?>
                            <?php if ($tJobId > 0): ?>
                                <span class="history-v-num history-extra" data-tooltip="task_job_id">Job: <?= $tJobId; ?></span>
                            <?php endif; ?>
                            <?php if ($tCreatedRel !== '' && $tCreatedRel !== '—'): ?>
                                <span class="history-v-time" data-tooltip="<?= ViewEscape::escape($tCreatedAbs) ?>"><?= ViewEscape::escape($tCreatedRel); ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($tSummary !== ''): ?>
                            <div class="history-v-summary"<?= ValueTitle::attribute($tSummary) ?>><?= OptionName::marked($tSummary); ?></div>
                        <?php endif; ?>
                        <?php if ($tDescription !== ''): ?>
                            <div class="history-v-task-desc history-extra"><?= OptionName::marked($tDescription); ?></div>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </ol>
    <?php endforeach; ?>
<?php endif; ?>
