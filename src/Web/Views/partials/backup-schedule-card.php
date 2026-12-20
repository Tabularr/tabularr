<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Scheduling\Models\Schedule;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The backup schedule row, GET /settings/schedules/backup-card.
 *
 * It fills the flush card of the Schedule section on Settings → Backups, and the save
 * endpoint of the schedule editor answers with it again. One settings row: the cadence
 * as a pill with the next run beside it, and Edit Schedule in the value column. The row
 * carries the seeded schedule's fields as `data-sched-*` attributes, which
 * `app/settings-database` reads to fill the shared schedule editor, so cadence can be
 * changed without leaving Backups.
 *
 * Variables injected by ScheduleController:
 * @param Schedule|null $schedule the seeded backup schedule
 * @param string $error
 */

/** @var Schedule|null $schedule */
$schedule = $schedule ?? null;
$error = Cast::toString($error ?? '');
$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
?>

<?php if ($error !== ''): ?>
    <div class="settings-section-rows">
        <?= Callout::html(OptionName::marked($error), CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?>
    </div>
<?php endif; ?>

<?php if ($schedule === null): ?>
    <p class="data-table-caption">The backup schedule is unavailable, so no recurring backup runs.</p>
<?php else: ?>
    <div class="settings-section-rows">
        <div class="settings-row backup-schedule" data-setting-key="backups.recurring" data-setting-section="schedule"
             data-sched-id="<?= (int) $schedule->id ?>"
             data-sched-name="<?= ViewEscape::escape($schedule->scheduleName) ?>"
             data-sched-task-key="<?= ViewEscape::escape($schedule->taskKey) ?>"
             data-sched-interval-value="<?= (int) $schedule->intervalValue ?>"
             data-sched-interval-unit="<?= ViewEscape::escape($schedule->intervalUnit) ?>"
             data-sched-anchor-time="<?= ViewEscape::escape($schedule->anchorTime) ?>"
             data-sched-run-days="<?= ViewEscape::escape($schedule->runDays ?? '') ?>"
             data-sched-start-date="<?= ViewEscape::escape($schedule->startDate ?? '') ?>"
             data-sched-next-date="<?= ViewEscape::escape($dateFormatter?->localDate($schedule->nextDueAt) ?? '') ?>"
             data-sched-enabled="<?= $schedule->enabled ? '1' : '0' ?>"
             data-sched-is-system="1">
            <div class="settings-row-key">
                <strong>Recurring Backup</strong>
                <span class="settings-row-desc">The Database Backups schedule runs a backup this often. The <?= AppLink::html(SettingsDestination::SystemSchedules, setting: 'schedules.database_backup', section: 'system-schedules') ?> page shows the same schedule with Tabularr's other ones.</span>
                <div class="settings-row-extra">
                    <?php if ($schedule->enabled): ?>
                        <?= Badge::html($schedule->cadence()->describe(), BadgeTone::Accent, dot: true) ?>
                        <span class="settings-row-desc">Next run: <?= $dateFormatter !== null
                            ? $dateFormatter->weekdayDateHtml($schedule->nextDueAt)
                            : ViewEscape::escape($schedule->nextDueAt) . ' UTC' ?></span>
                    <?php else: ?>
                        <?= Badge::html($schedule->cadence()->describe(), BadgeTone::Muted) ?>
                        <span class="settings-row-desc">Disabled, so no backup is scheduled.</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="settings-row-value">
                <button type="button" class="btn" data-backup-schedule-edit>
                    <i class="<?= Icon::EditItem->classes() ?>" aria-hidden="true"></i>
                    Edit Schedule
                </button>
            </div>
        </div>
    </div>
<?php endif; ?>
