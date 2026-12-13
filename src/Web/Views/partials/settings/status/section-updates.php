<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\Callout;

/**
 * The Updates section of Settings → Status: the update island, each row's control under its text.
 *
 * The update island is where an update is installed or its steps are given, and the
 * reminder in the top bar's health badge sends a person here. `#update-status` sits outside
 * `#update-card`, because the banner is the swap target of the two POSTs and re-rendering
 * the card must not replace the banner narrating the run that triggered the re-render.
 *
 * Expects from pages/settings/status.php: `$sectionHead`.
 *
 * @param string $updateCardHtml Pre-rendered partials/settings/status/update-card.php, the
 *     one argument this partial prints raw.
 */

/** @var callable(string, string=): string $sectionHead */
?>
<section class="settings-section" id="updates">
    <?= $sectionHead('updates') ?>
    <div class="card settings-stack status-updates-card">
        <?= Callout::open(attributes: ['id' => 'update-status', 'role' => 'status', 'aria-live' => 'polite']) ?><?= Callout::close() ?>
        <div id="update-card" data-live-morph
             hx-get="/partials/settings/update"
             hx-target="this" hx-disinherit="hx-target" hx-trigger="refresh"
             hx-swap="innerHTML">
            <?= Cast::toString($updateCardHtml ?? '') ?>
        </div>
    </div>
</section>
