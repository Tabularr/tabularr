<?php

declare(strict_types=1);

use App\MediaServer\EpisodeOrders\OrderChange;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\ReviewMatchesQuery;

/**
 * The series of one group of Metadata Matches' Episode Matching area, each drawn by
 * `review-matches-order-card.php`. The view's head, the comparison picker, and the group's
 * buttons are in the toolbar the content partial draws.
 *
 * @var array{orders: list<EpisodeOrderReviewRow>, changes: list<OrderChange>, groups: array<string, int>} $review
 * @var ReviewMatchesQuery $query
 */

$group = $query->orderGroup();
?>
<?php if ($query->search !== '' && $review['changes'] === [] && $review['orders'] === []): ?>
    <?= EmptyState::html('No series in this group matches “' . $query->search . '”.', 'The search looks in each series\' name, year, and folder name. Clear the search field to list every series in this group.', icon: Icon::Search) ?>
<?php elseif ($group === EpisodeOrderGroup::Changed && $review['changes'] === []): ?>
    <?= EmptyState::html('Tabularr set no order in Plex.', 'Set in Plex sets the order of a series, and it is listed here with its undo.', icon: Icon::ReviewMatches) ?>
<?php elseif ($group === EpisodeOrderGroup::Changed): ?>
    <?php $changes = $review['changes']; require __DIR__ . '/review-matches-order-changes.php'; ?>
<?php elseif ($review['orders'] === [] && $group === EpisodeOrderGroup::Hidden): ?>
    <?= EmptyState::html('No series is hidden.', 'Hide a series in its group to put it out of the way.', icon: Icon::ReviewMatches) ?>
<?php elseif ($review['orders'] === []): ?>
    <?= EmptyState::html('No series is in this group.', 'A scan counts how the files of each series fit TMDB\'s orders, and lists here the series of the group.', icon: Icon::ReviewMatches) ?>
<?php else: ?>
    <div class="pm-list">
        <?php foreach ($review['orders'] as $row): ?>
            <?php $done = null; require __DIR__ . '/review-matches-order-card.php'; ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
