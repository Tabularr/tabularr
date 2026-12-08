<?php

declare(strict_types=1);

use App\MediaServer\EpisodeOrders\OrderChange;
use App\MetadataProvider\Models\PersonOrderChoice;
use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderReaches;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\ViewEscape;

/**
 * The series of one group of Metadata Matches' Episode Matching area, each drawn by
 * `review-matches-order-card.php`. The view's head, the comparison picker, and the group's
 * buttons are in the toolbar the content partial draws. A small Guide callout before the first
 * card says that a click on an order's name shows what the order would do, once for the page
 * rather than in each card, where a card lists orders, until a person closes it for good through
 * its help tip.
 *
 * @var array{orders: list<EpisodeOrderReviewRow>, changes: list<OrderChange>, chosen?: list<array{choice: PersonOrderChoice, provider: string, poster: string}>, groups: array<string, int>} $review
 * @var ReviewMatchesQuery $query
 */

$group = $query->orderGroup();
?>
<?php if ($query->search !== '' && $review['changes'] === [] && $review['orders'] === [] && ($review['chosen'] ?? []) === []): ?>
    <?= EmptyState::html('No series in this group matches “' . $query->search . '”.', 'The search looks in each series\' name, year, and folder name, and finds a series by its TMDB, TVDB, or IMDb ID. Clear the search field to list every series in this group.', icon: Icon::Search) ?>
<?php elseif ($group === EpisodeOrderGroup::Chosen && ($review['chosen'] ?? []) === []): ?>
    <?= EmptyState::html('You have set no episode order in Tabularr.', 'Set in Tabularr on a series\' card under Episode Matching sets the order Tabularr numbers its episodes by, and the series is listed here with its Undo.', icon: Icon::ReviewMatches) ?>
<?php elseif ($group === EpisodeOrderGroup::Chosen): ?>
    <?php $chosen = $review['chosen'] ?? []; require __DIR__ . '/review-matches-order-chosen.php'; ?>
<?php elseif ($group === EpisodeOrderGroup::Changed && $review['changes'] === []): ?>
    <?= EmptyState::html('Tabularr set no order on a media server.', 'Set in Plex, Set in Jellyfin, and Set in Emby on a series\' card set the order a media server shows it in, and the series is listed here with its Undo.', icon: Icon::ReviewMatches) ?>
<?php elseif ($group === EpisodeOrderGroup::Changed): ?>
    <?php $changes = $review['changes']; require __DIR__ . '/review-matches-order-changes.php'; ?>
<?php elseif ($review['orders'] === [] && $group === EpisodeOrderGroup::Hidden): ?>
    <?= EmptyState::html('No series is hidden.', 'Hide a series in its group to put it out of the way.', icon: Icon::ReviewMatches) ?>
<?php elseif ($review['orders'] === []): ?>
    <?= EmptyState::html('No series is in this group.', 'A scan counts how many files of each series every order of TMDB and TVDB has at the same episode number, and lists here the series of the group.', icon: Icon::ReviewMatches) ?>
<?php else: ?>
    <?php $tipRows = array_values(array_filter($review['orders'], static fn(EpisodeOrderReviewRow $row): bool => $row->lines !== [])); ?>
    <?php if ($tipRows !== [] && HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::EpisodeOrderNames)): ?>
        <?= Callout::html(ViewEscape::escape(EpisodeOrderReaches::hint($tipRows)), CalloutTone::Guide, Icon::Guide, small: true, extra: 'pm-order-tip', tip: HelpTip::EpisodeOrderNames) ?>
    <?php endif; ?>
    <div class="pm-list">
        <?php foreach ($review['orders'] as $row): ?>
            <?php // The card names its own series' group `$group`, so the view's group is read from the query for each card, and the list says no move.?>
            <?php $done = null; $viewGroup = $query->orderGroup()->value; $inList = true; require __DIR__ . '/review-matches-order-card.php'; ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
