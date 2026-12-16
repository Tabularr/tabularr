<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Presenters\ViewEscape;

/**
 * The active-task count inside the topbar Tasks link.
 *
 * The layout renders it with the count already read, and the partial endpoint renders it again
 * when an event says task lifecycle changes may affect the count. It stays hidden at zero so a
 * swap always has a node to replace.
 *
 * A queued run that waits for its start time is not counted, because it is not supposed to run
 * yet, so the count names when the first such run starts and app/task-activity-refresh reads it again
 * then, because no event announces a run that cannot start at once when its time comes.
 *
 * @param int $activeTaskCount Queued, starting and running tasks, without the runs that wait for their start time.
 * @param int $activeTaskNextStartMs How long until the first run that waits for its start time starts, or 0 when none waits.
 */

$activeTaskCount = max(0, Cast::toInt($activeTaskCount ?? 0));
$activeTaskNextStartMs = max(0, Cast::toInt($activeTaskNextStartMs ?? 0));
$label = CountFormatter::withNoun($activeTaskCount, 'active task', 'active tasks');
?>
<span id="topbar-task-count"
      class="btn-count-badge topbar-task-count"
      hx-get="/partials/topbar-task-count"
      hx-trigger="active-task-count-changed from:body delay:150ms, live-updates-opened from:body, run-start-time-came"
      <?= $activeTaskNextStartMs > 0 ? 'data-next-start-ms="' . $activeTaskNextStartMs . '"' : '' ?>
      hx-target="this"
      hx-swap="outerHTML"
      hx-sync="this:replace"
      data-live-morph
      data-tooltip="<?= ViewEscape::escape($label) ?>"
      aria-label="<?= ViewEscape::escape($label) ?>"
      <?= $activeTaskCount === 0 ? 'hidden' : '' ?>><?= $activeTaskCount > 0 ? ViewEscape::escape(CountFormatter::format($activeTaskCount)) : '' ?></span>
