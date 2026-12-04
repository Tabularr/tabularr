<?php

declare(strict_types=1);

use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\ReviewMatchesQuery;

/**
 * One area of Metadata Matches, at its own address: the Matches list as tabs below 960 pixels, the
 * area's heading with the sentence that says what it is for and its Suggested box, and the view
 * the query names.
 *
 * Each view lists one kind of decision. A view, a type, or a page is fetched into the view's box,
 * and a decision replaces its own row with a line saying what it did, so the rows a person has
 * not reached stay where they are. The Matches list and its tabs move between views, so each view
 * has its own address and a reload or Back returns to it.
 *
 * @param array<string, mixed> $review The {@see \App\Web\Services\ProviderMatchReview::page()} view model.
 * @param ReviewMatchesQuery $query The view, type, page and page size shown.
 * @param MatchesMenu|null $menu The Matches list, or null when its counts cannot be read.
 * @param string $suggestionHtml The area's Suggested line as HTML, or '' when nothing waits in the area.
 */
?>
<div class="pm-page">
    <?php require __DIR__ . '/../../partials/review-matches-tabs.php'; ?>
    <?php require __DIR__ . '/../../partials/review-matches-area-head.php'; ?>
    <div class="pm-view" id="review-matches" data-candidates-scope data-details-scope>
        <?php include __DIR__ . '/../../partials/review-matches-content.php'; ?>
    </div>
</div>
