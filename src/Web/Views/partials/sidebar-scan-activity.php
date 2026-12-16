<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Progress;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The sidebar's live task activity stack.
 *
 * A self-refreshing widget that polls `/partials/scan-activity` through HTMX
 * `refresh` events, each patched in place by `data-live-morph`. Shows a stack of task cards, each with a system or user scope
 * icon, a status label, a progress bar, and a set of label and value detail lines.
 *
 * Variables injected by the controller:
 *
 * @param array<int, array{
 *     id?:      int|string,
 *     title?:   string,
 *     scope?:   string,      // "system" | "user"
 *     status?:  string,      // "running" | "queued" | "completed" | …
 *     percent?: int,         // 0–100
 *     lines?:   array<int, array{label?: string, value?: string}>
 * }> $cards
 *     Active task cards. An empty list hides the widget. A queued run that waits for its start
 *     time has none, because it is not supposed to run yet.
 * @param int $nextStartMs How long until the first run that waits for its start time starts, or 0
 *     when none waits, which app/task-activity-refresh reads the widget again after.
 */

$cards = is_array($cards ?? null) ? array_values($cards) : [];
$show = count($cards) > 0;
$nextStartMs = max(0, Cast::toInt($nextStartMs ?? 0));
?>
<div class="sidebar-scan-activity"
     id="sidebar-scan-activity"
     hx-get="/partials/scan-activity"
     hx-target="this" hx-disinherit="hx-target" hx-trigger="refresh, run-start-time-came"
     hx-swap="outerHTML"
     data-live-morph
        <?= $nextStartMs > 0 ? 'data-next-start-ms="' . $nextStartMs . '"' : '' ?>
        <?= $show ? '' : 'style="display:none"' ?>>
    <?php if ($show): ?>
        <div class="sidebar-scan-activity-header">
            <?= Icon::Tasks->html('sidebar-scan-icon'); ?>
            <span class="sidebar-scan-activity-label">Task Activity</span>
        </div>
        <div class="sidebar-task-stack">
            <?php foreach ($cards as $card):
                /** @var array{scope: string, status: string, percent: int, id: string, title: string, lines: mixed} $card */
                $scope = (string) ($card['scope'] ?? 'user');
                $status = (string) ($card['status'] ?? 'running');
                $percent = max(0, min(100, (int) ($card['percent'] ?? 0)));
                $lines = is_array($card['lines'] ?? null) ? $card['lines'] : [];
                $scopeIcon = $scope === 'system' ? 'fa-server' : 'fa-user-gear';
                $scopeClass = $scope === 'system' ? 'is-system' : 'is-user';
                $statusClass = 'is-' . preg_replace('/[^a-z0-9\-]/i', '', strtolower($status));
                ?>
                <?php // The id pairs a patched card with its job, not with whatever card was in its place.?>
                <div id="sidebar-task-<?= ViewEscape::escape((string) ($card['id'] ?? '')) ?>"
                     class="card card--xs card--stripe sidebar-task <?= ViewEscape::escape($scopeClass) ?> <?= ViewEscape::escape($statusClass) ?>"
                     data-job-id="<?= ViewEscape::escape((string) ($card['id'] ?? '')) ?>">
                    <div class="sidebar-task-header">
                        <i class="fa-solid <?= ViewEscape::escape($scopeIcon) ?> sidebar-task-scope-dot" aria-hidden="true"></i>
                        <span class="sidebar-task-title"
                             <?= ValueTitle::attribute((string) ($card['title'] ?? 'Task')) ?>><?= ViewEscape::escape((string) ($card['title'] ?? 'Task')) ?></span>
                        <span class="sidebar-task-status"><?= ViewEscape::escape(strtoupper($status)) ?></span>
                    </div>
                    <?= Progress::html((float) $percent, small: true, extra: 'sidebar-task-bar') ?>
                    <div class="sidebar-scan-activity-lines">
                        <?php foreach ($lines as $line): /** @var array{label: string, value: string} $line */ ?>
                            <div class="sidebar-scan-line">
                                <strong><?= ViewEscape::escape((string) ($line['label'] ?? '')) ?>:</strong>
                                <?= ViewEscape::escape((string) ($line['value'] ?? '')) ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

