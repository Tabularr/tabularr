<?php
declare(strict_types=1);

/**
 * Schedule section of the Backups settings page: the seeded backup schedule as one row,
 * its cadence as a pill and Edit Schedule beside it. The header renders on the page and
 * the flush card is the swap target: it fetches `/settings/schedules/backup-card` on
 * load, and the schedule editor's save answers into the same card. The card holds no
 * field of the page form.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="schedule">
    <?= $sectionHead('schedule') ?>
    <div id="backup-schedule-card" class="card card--flush" data-settings-form-exclude
         hx-get="/settings/schedules/backup-card" hx-trigger="load" hx-target="this" hx-swap="innerHTML">
        <p class="data-table-caption">Loading schedule…</p>
    </div>
</section>
