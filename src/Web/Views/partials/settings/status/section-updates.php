<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\Callout;

/**
 * The Updates section of Settings → Status: the update island, each row's control under its text.
 *
 * The update island is the only place the app mentions updates: no modal, no banner,
 * nothing to dismiss. `#update-status` sits outside `#update-card`, because the banner
 * is the swap target of the two POSTs and re-rendering the card must not replace the
 * banner narrating the run that triggered the re-render.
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
    <div class="card settings-stack">
        <?= Callout::open(attributes: ['id' => 'update-status', 'role' => 'status', 'aria-live' => 'polite']) ?><?= Callout::close() ?>
        <div id="update-card"
             hx-get="/partials/settings/update"
             hx-trigger="refresh"
             hx-swap="innerHTML">
            <?= Cast::toString($updateCardHtml ?? '') ?>
        </div>
    </div>
</section>
