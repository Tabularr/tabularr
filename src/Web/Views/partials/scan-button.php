<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * The scan button, returned by GET /partials/scan-button.
 *
 * Re-fetched by the button wrapper on every `scan-state-changed` push, so the
 * button reflects whether any scan-family job is active whoever started it: a UI
 * click, the CLI, another user, or a schedule.
 *
 * It shows state and never gates it. A `disabled` button would block queueing a
 * different scan action behind a running one, which is what the split button
 * exists for. The queue already serializes scans through per-path locking in
 * TaskHandler::launch, and an exact repeat of a launch that is already waiting is
 * collapsed there too, so there is nothing left for a disabled attribute to
 * protect. `hx-sync` covers the remaining case, a double-click firing two
 * requests before either lands.
 *
 * Variables:
 * A queued scan that waits for its start time is not active, because it is not supposed to run
 * yet, so the button names when the first such scan starts in `data-next-start-ms`, and
 * app/task-activity-refresh has the wrapper read it again then.
 *
 * @param bool  $scanActive       true when any scan-family job is queued, running or starting,
 *        without the scans that wait for their start time
 * @param int   $scanCount        how many scan-family jobs are active, including queued jobs
 * @param int   $scanQueuedCount  how many scan-family jobs are waiting, at status 'queued'
 * @param array<string, string> $scanPresetState  preset name to 'running' or 'queued',
 *        consumed by the caret menu (media-table-scan.js) to badge its own entries.
 * @param int   $scanLastCompletedId       job id of the last scan that ran to completion,
 *        or 0 when none ever has. Read by the media table's empty overlay (table-layout.js)
 *        to tell "no scan has run" apart from "a scan ran and indexed nothing", which are
 *        the same empty table.
 * @param bool  $scanSmall        true for the compact button of a detail head
 * @param int   $scanNextStartMs  how long until the first scan that waits for its start time
 *        starts, or 0 when none waits
 * @param int   $scanLastCompletedSkipped  that job's `result_skipped`: files the scan
 *        refused because no configured library owned them.
 */

$scanActive = (bool) ($scanActive ?? false);
$scanCount = max(0, Cast::toInt($scanCount ?? 0));
$scanQueuedCount = max(0, Cast::toInt($scanQueuedCount ?? 0));
$scanPresetState = is_array($scanPresetState ?? null) ? $scanPresetState : [];
$scanLastCompletedId = max(0, Cast::toInt($scanLastCompletedId ?? 0));
$scanSmall = (bool) ($scanSmall ?? false);
$scanLastCompletedSkipped = max(0, Cast::toInt($scanLastCompletedSkipped ?? 0));
$scanNextStartMs = max(0, Cast::toInt($scanNextStartMs ?? 0));

$queueLabel = CountFormatter::withNoun($scanQueuedCount, 'scan queued', 'scans queued');
$countLabel = CountFormatter::withNoun($scanCount, 'scan active', 'scans active');
$title = $scanActive
    ? ($scanQueuedCount > 0
        ? 'A scan is running; ' . $queueLabel . '. Starting another queues it behind them.'
        : 'A scan is running. Starting another queues it behind this one.')
    : 'Scan every library for new and changed files';
?>
<button class="btn<?= $scanSmall ? ' btn--sm' : '' ?> btn--primary" id="scan-libraries-btn"
        hx-post="/ui/libraries/scan-all"
        hx-vals='{"scan_gates":"scan"}'
        hx-swap="none"
        hx-sync="this:drop"
        data-hx-before-request="dom.mark-busy"
        data-tooltip="<?= ViewEscape::escape($title) ?>"
        aria-busy="<?= $scanActive ? 'true' : 'false' ?>"
        data-scan-active="<?= $scanActive ? '1' : '0' ?>"
        data-scan-count="<?= $scanCount ?>"
        data-scan-queued-count="<?= $scanQueuedCount ?>"
        data-scan-last-completed-id="<?= $scanLastCompletedId ?>"
        data-scan-last-completed-skipped="<?= $scanLastCompletedSkipped ?>"
        <?= $scanNextStartMs > 0 ? 'data-next-start-ms="' . $scanNextStartMs . '"' : '' ?>
        data-scan-preset-state="<?= ViewEscape::jsonAttribute(
            // Cast to object so "nothing active" reaches the client as `{}` and not as
            // PHP's `[]` for an empty map, which the reader has to reject as not-a-map.
            (object) $scanPresetState) ?>">
    <i class="<?= Icon::Rescan->classes() ?><?= $scanActive ? ' fa-spin' : '' ?>" aria-hidden="true"></i>
    <?php /*
         The label stays at a narrow width. This one partial is the button on both the
         Media Table and Settings > Libraries, and both have room for it. Shedding a
         label is only worth it when the width is actually contested.
    */ ?>
    <span>Scan Libraries</span>
    <?php if ($scanCount > 0): ?>
        <span class="btn-count-badge" aria-label="<?= ViewEscape::escape($countLabel) ?>"><?= ViewEscape::escape(CountFormatter::format($scanCount)) ?></span>
    <?php endif; ?>
</button>
