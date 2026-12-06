<?php

declare(strict_types=1);

use App\Web\Config\AppDestination;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesOverviewModel;
use App\Web\Presenters\ViewEscape;

/**
 * The Metadata Matches overview, the first item of the Matches list and the page the top bar's
 * Matches link opens: one card for each area, stacked in the order Tabularr suggests, under a line
 * that says where to start. Every area stays open whatever is suggested.
 *
 * @var array{figures: MatchesFigures, overview: MatchesOverviewModel, menu: MatchesMenu}|null $matches
 */

$menu = $matches['menu'] ?? null;
?>
<div class="pm-page">
    <?php require __DIR__ . '/../../partials/review-matches-tabs.php'; ?>
    <header class="pm-area-head" data-page-head>
        <h1 class="pm-title"><?= ViewEscape::escape(AppDestination::ReviewMatches->label()) ?></h1>
        <p class="pm-purpose">These steps check that each movie and series has its right match, and that each episode plays as the right one.</p>
        <p class="pm-purpose">You can open them in any order. Work on an earlier step often clears work on a later one, so Tabularr suggests where to start.</p>
    </header>
    <?php require __DIR__ . '/../../partials/review-matches-overview.php'; ?>
</div>
