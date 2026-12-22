<?php
declare(strict_types=1);

/**
 * Tool Status section of the Media Tools settings page: the card that lists the
 * installable tools and installs them. It fetches `/partials/settings/managed-tools` on
 * load and refreshes itself after an install, which `data-live-morph` patches in place, and it
 * holds no field of the page form.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="external-tools">
    <?= $sectionHead('external-tools') ?>
    <div class="card" data-settings-form-exclude>
        <div id="managed-tools-status" class="card__status"></div>
        <div id="managed-tools-list" class="managed-tools-list card__island" data-live-morph hx-get="/partials/settings/managed-tools"
             hx-trigger="load, refresh" hx-target="this" hx-swap="innerHTML">
            <p class="settings-row-desc">Checking installed tools…</p>
        </div>
    </div>
</section>
