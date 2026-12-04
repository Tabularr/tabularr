<?php
declare(strict_types=1);

use App\Web\Presenters\EmptyState;

/**
 * Extension Groups section of the Scanning settings page. The card fetches
 * `/partials/settings/extension-groups` on load and swaps itself for the answer, which
 * is `partials/extension-groups-settings.php` rendering the same card with its table, so
 * the header has one owner. The card saves itself row by row, so it carries
 * `data-settings-form-exclude` and stays out of the page form's baseline.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="extension-groups">
    <?= $sectionHead('extension-groups') ?>
    <div id="extension-groups-settings" class="card card--flush" data-settings-form-exclude
         hx-get="/partials/settings/extension-groups" hx-trigger="load" hx-target="this" hx-swap="outerHTML">
        <?= EmptyState::loading() ?>
    </div>
</section>
