<?php

declare(strict_types=1);

use App\Core\Utils\SettingsPath;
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
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\ViewEscape;

/**
 * The series of one group of Metadata Matches' Episode Matching area, or of one half of Media Server:
 * No Match, each drawn by `review-matches-order-card.php`, because fixing what a media server shows
 * means finding the order it should show the series in, which the card's server columns and panels
 * do. A card on Media Server: No Match names the half over its title, which `view_group` carries as
 * `server-switch` or `server-needs`, and its Hide hides the files the media servers show wrong. The view's head, the comparison picker, and the group's
 * buttons are in the toolbar the content partial draws. A small Guide callout before the first
 * card says that a click on an order's name shows what the order would do, once for the page
 * rather than in each card, where a card lists orders, until a person closes it for good through
 * its help tip.
 *
 * @var array{orders: list<EpisodeOrderReviewRow>, changes: list<OrderChange>, chosen?: list<array{choice: PersonOrderChoice, provider: string, poster: string}>, groups: array<string, int>, series?: string} $review
 * @var ReviewMatchesQuery $query
 */

$serverHalf = $query->isWrong() ? $query->serverHalf() : null;
$group = $query->orderGroup();
?>
<?php if ($serverHalf !== null && ($review['series'] ?? '') !== ''): ?>
    <p class="pm-narrowed" id="review-matches-narrowed">
        <button type="button" class="chip" hx-get="<?= ViewEscape::escape($query->url(['title' => 0], partial: true)) ?>" hx-target="#review-matches" hx-swap="innerHTML" aria-label="<?= ViewEscape::escape('Show every series, not ' . ($review['series'] ?? '') . ' alone') ?>">Series: <?= ViewEscape::escape($review['series'] ?? '') ?> <?= Icon::Close->html() ?></button>
    </p>
<?php endif; ?>
<?php if ($serverHalf !== null && $review['groups'] === []): ?>
    <?= EmptyState::html('Shows Another Episode and Not Matched are turned off.', 'Turn one on in the Title Matching section of ' . SettingsPath::Metadata->value . ' to list its series here.', icon: Icon::ReviewMatches) ?>
<?php elseif ($serverHalf !== null && ($review['series'] ?? '') !== '' && $review['orders'] === []): ?>
    <?= EmptyState::html('No media server shows a wrong episode of ' . ($review['series'] ?? '') . ' under ' . $serverHalf->label() . '.', 'Remove the filter to list every series under ' . $serverHalf->label() . '.', icon: Icon::ReviewMatches) ?>
<?php elseif ($serverHalf !== null && $query->search !== '' && $review['orders'] === []): ?>
    <?= EmptyState::html('No series under ' . $serverHalf->label() . ' matches “' . $query->search . '”.', 'The search looks in each series title, year, and folder name, and finds a series by its TMDB, TVDB, or IMDb ID. Clear the search field to list every series under ' . $serverHalf->label() . '.', icon: Icon::Search) ?>
<?php elseif ($serverHalf !== null && $review['orders'] === []): ?>
    <?= EmptyState::html('No series is listed under ' . $serverHalf->label() . '.', 'A series is listed on this page when a media server shows one of its files as the wrong episode, or as no episode, after a sync.', icon: Icon::ReviewMatches) ?>
<?php elseif ($query->search !== '' && $review['changes'] === [] && $review['orders'] === [] && ($review['chosen'] ?? []) === []): ?>
    <?= EmptyState::html('No series in this group matches “' . $query->search . '”.', 'The search looks in each series title, year, and folder name, and finds a series by its TMDB, TVDB, or IMDb ID. Clear the search field to list every series in this group.', icon: Icon::Search) ?>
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
        <?= Callout::html(OptionName::marked(EpisodeOrderReaches::hint($tipRows)), CalloutTone::Guide, Icon::Guide, small: true, extra: 'pm-order-tip', tip: HelpTip::EpisodeOrderNames) ?>
    <?php endif; ?>
    <div class="pm-list">
        <?php foreach ($review['orders'] as $row): ?>
            <?php // The card names its own series' group `$group`, so the view's group is read from the query for each card, and the list says no move.?>
            <?php $done = null; $viewGroup = $serverHalf === null ? $query->orderGroup()->value : 'server-' . $serverHalf->value; $inList = true; require __DIR__ . '/review-matches-order-card.php'; ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
