<?php
declare(strict_types=1);

use App\Core\Utils\Cast;

/**
 * Watch History section of the Backups settings page: Save Watch History in the section header and
 * the table of saves, each with Restore and Delete. The table fetches
 * `/partials/settings/watch-history` on load and again on the `refresh` event `app/settings-watch-history`
 * fires when a save or a restore ends. The card holds no field of the page form. The closure
 * below is inherited from the page.
 *
 * Save Watch History is the partial `watch-history-save-button.php`, which the table sends again
 * out of band, and `app/settings-watch-history` reads the table again when the page comes back
 * into view, so a media server added or turned on in another tab lights the button up.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var string $watchHistoryUnavailable Why no watch history can be saved, or '' when it can.
 */
$watchHistoryUnavailable = Cast::toString($watchHistoryUnavailable ?? '');
ob_start();
include __DIR__ . '/watch-history-save-button.php';
$watchHistoryActionsHtml = Cast::toString(ob_get_clean());
?>
<section class="settings-section" id="watch-history">
    <?= $sectionHead('watch-history', $watchHistoryActionsHtml) ?>
    <div class="card card--flush" data-settings-form-exclude>
        <div id="watch-history-table" data-live-morph hx-get="/partials/settings/watch-history" hx-trigger="load, refresh"
             hx-target="this" hx-swap="innerHTML">
            <p class="data-table-caption">Loading watch history…</p>
        </div>
    </div>
</section>
