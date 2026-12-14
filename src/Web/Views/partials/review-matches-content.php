<?php

declare(strict_types=1);

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Database\TitleSearch;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\TitleYear;
use App\Library\EpisodeGuard\ShownEpisodeRow;
use App\MediaServer\EpisodeOrders\OrderChange;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\CompareSide;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesNote;
use App\Web\Presenters\MatchesViewName;
use App\Web\Presenters\MovedTitleRow;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\ReviewMatchRow;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\SiteIdLink;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TopbarPagesNotifier;

/**
 * One page of a Metadata Matches view: its name and count, what it lists, the toggles and the
 * search, each title with what its files say and the ids it holds, its candidates, Search Match
 * and its action, and the pager.
 *
 * No Match lists the titles Tabularr could not match by itself on a provider their kind needs, with
 * a switch before the kind toggle between the titles a provider's search found more than one
 * candidate for, With Candidates, and those it found nothing for, No Candidates. Its heading counts
 * both halves, as the Matches list does, the switch counts each half, and a half that lists nothing
 * says when the other half holds titles, from `elsewhere`. Moved lists the pairs of titles a copy
 * then a delete left, each with Keep as One Title and Keep Both. A Missing view lists every title
 * one provider lacks, each with a badge saying why, and a Matched view every title one provider
 * holds, with the same candidates, Search Match, and decisions, and no Hide, because hiding is
 * about what is missing. Set by You lists each title match a person decided, with Clear Decision,
 * through a partial of its own. Hidden lists the titles a person put out of the
 * way, which no other view lists until they are unhidden, and under its Files switch the files a
 * person hid on Media Server Matching, which the files' table draws with Unhide. Episode Orders and
 * Media Server: No Match share the partial of the series' cards, and the views of Compare Providers
 * have partials of their own. Episode: No Match and Media Server: No Match each have a switch
 * between their halves, Wrong Order and No Perfect Match, each with its count, at the start of
 * the toolbar before the comparison picker, where Title: No Match has its switch, so the three
 * pages leave the same space above it and keep the search at the right of the same line. Export
 * Table as CSV stands beside the heading of an Episode Matching view, under Set Episode Order.
 *
 * A decision or a scan raises the events the top bar count follows, and the view's heading fetches
 * the page again on them for its count, the line above the rows, and the pager, while the rows a
 * person has not reached stay where they are. The Matches list follows the same events on its own.
 *
 * The heading counts the whole view, whatever kind or search narrows its rows, and the kind toggle counts each kind of it, so a Missing view
 * that starts on the kind that needs its provider still says how many titles it holds, and its
 * empty state says which kind holds them.
 *
 * The toolbar has the toggles on the left, the kind of title before Details, and the search on the
 * right, as the task dashboard has them. The search field narrows the view to the titles it finds
 * by name, year, folder, or TMDB, TVDB, or IMDb ID, which the server applies, so the count, the line above the
 * rows, and the pager count what it finds while the Matches list keeps each view's whole count.
 * The field carries hx-preserve, so the text a person types while a search is fetched is never
 * replaced, and it sends the view, type, group, series, and page size from
 * `#review-matches-params`, which every swap draws again, so the field asks about the view shown.
 * `app/review-matches-search` puts the address's text back in the field after Back or Forward.
 *
 * A Missing view carries Search Missing, which queues that provider's Missing pass over every
 * library with no disk walk.
 *
 * Details opens what each candidate was scored on, for the whole page from the switch or for
 * one title from its button. `app/review-matches-details` keeps both in the browser, so neither
 * asks the server, and the switch's choice is remembered in this browser for each view alone. A
 * Matched view starts with Details on and every other view of Title Matching with it off, which
 * the page draws itself, so a view whose default is on never opens a moment after it shows, and
 * the script applies only a remembered choice that differs.
 *
 * @param array{rows: list<ReviewMatchRow>, pairs: list<MovedTitleRow>, orders: list<EpisodeOrderReviewRow>, changes: list<OrderChange>, wrong: list<array{row: ShownEpisodeRow, link: string}>, yours?: list<\App\Web\Presenters\YourMatchRow>, seriesFiles?: array<int, int>, groups: array<string, int>, kinds?: array<string, int>, whole?: int, series: string, total: int, page: int, pages: int, label?: string, episodes?: bool, absent?: string, elsewhere?: int, error: string} $review
 * @param ReviewMatchesQuery $query The view, type, page and page size shown.
 *
 * While Match Titles by Name is off, `matching` is false and No Match says why it lists
 * nothing, with a link to the setting, because no search fills it then.
 *
 * When the address names a view that is not there, `absent` says which view it named and why,
 * in one line above No Match's heading, so a kept link to a view that is gone does not look as
 * if it worked. The heading's refresh leaves the line where it is.
 *
 * Media Server: No Match narrowed to one series counts the series alone on its switch.
 *
 * While no TMDB connection is usable, `episodes` is false, and a group of Episode Matching lists no
 * series and says only that Episode Matching needs TMDB, with the link to the Connections page of
 * Settings, as Compare Providers says what it needs.
 */

/** @var array{rows: list<ReviewMatchRow>, pairs: list<MovedTitleRow>, orders: list<EpisodeOrderReviewRow>, changes: list<OrderChange>, wrong: list<array{row: ShownEpisodeRow, link: string}>, yours?: list<\App\Web\Presenters\YourMatchRow>, seriesFiles?: array<int, int>, groups: array<string, int>, kinds?: array<string, int>, whole?: int, series: string, total: int, page: int, pages: int, label?: string, episodes?: bool, absent?: string, elsewhere?: int, error: string} $review */
/** @var ReviewMatchesQuery $query */
if ($query->isCompare()) {
    // Compare Providers has a page of its own, with its side switch, tables, and season tables.
    require __DIR__ . '/review-matches-compare.php';

    return;
}
$total = Cast::toInt($review['total']);
$page = Cast::toInt($review['page']);
$missing = $query->missingProvider();
$matchedView = $query->matchedProvider();
$hidden = $query->isHidden();
$hiddenFiles = $query->isHiddenFiles();
$moved = $query->isMoved();
$orders = $query->isOrders();
$wrong = $query->isWrong();
$notFound = $query->isNotFound();
$yoursView = $query->isYours();
$matchingOff = ($review['matching'] ?? true) === false;
$searchText = $query->search;
$found = match (true) {
    $hiddenFiles => CountFormatter::withNoun($total, 'file matches', 'files match'),
    $orders || $wrong => CountFormatter::withNoun($total, 'series matches', 'series match'),
    default => CountFormatter::withNoun($total, 'title matches', 'titles match'),
};
// Hidden's own heading is above, so its view heading names the group it lists, with that group's count.
$viewLabel = $hidden ? ($hiddenFiles ? 'Hidden Files' : 'Hidden Titles') : $review['label'] ?? MatchesViewName::label(ReviewMatchesQuery::NOT_FOUND);
$types = [ReviewMatchesQuery::ALL => 'All', 'movie' => 'Movies', 'series' => 'Series'];
$kindCounts = $review['kinds'] ?? [];
$kindCounts = $kindCounts === [] ? [] : [ReviewMatchesQuery::ALL => array_sum($kindCounts)] + $kindCounts;
// The count beside the name is the whole view's: every kind of Title Matching, both halves of No Match, and every kind of wrong episode of every series of Media Server Matching. Hidden's is the count of the group it lists.
$viewCount = match (true) {
    $hidden => $review['groups'][$hiddenFiles ? ReviewMatchesQuery::HIDDEN_FILES : ReviewMatchesQuery::HIDDEN_TITLES] ?? $total,
    $notFound && ($review['groups'] ?? []) !== [] => array_sum($review['groups']),
    default => $kindCounts[ReviewMatchesQuery::ALL] ?? ($wrong ? $review['whole'] ?? array_sum($review['groups']) : $total),
};
// No Match's two halves, each with its name, and the half not on screen, which an empty half points to.
$noMatchHalves = [ReviewMatchesQuery::NO_MATCH_CANDIDATES => 'With Candidates', ReviewMatchesQuery::NO_MATCH_NONE => 'No Candidates'];
$withCandidates = $query->hasCandidates();
$otherHalf = $withCandidates ? ReviewMatchesQuery::NO_MATCH_NONE : ReviewMatchesQuery::NO_MATCH_CANDIDATES;
$elsewhere = $review['elsewhere'] ?? $review['groups'][$otherHalf] ?? 0;
$absent = $review['absent'] ?? '';
// The sentence under a view's name says one fact, and what the view lists, which its rows show,
// or how it works is that sentence's tooltip.
[$viewText, $viewTip] = match (true) {
    $hiddenFiles => ['A file you hid stays hidden while the media server shows it wrong in the same way.', 'Each file listed here is one a media server shows as the wrong episode, or as no episode, that you hid on Media Server: No Match.'],
    $hidden => ['A title you unhide goes back to Title: No Match or its Title: Missing view.', 'Each title listed here is one you hid, with why it still has no match.'],
    $orders, $wrong => ['Each season table marks where the second order chosen above differs from the first.', 'Specials are not counted in how many episodes are at the same episode number.'],
    $moved => ['Keep as One Title moves the title to the new folder with its tags, matches, and file history.', 'Each pair listed here is a title whose files are all gone and a title with the same folder name and ID at another folder, as a move that copies and then deletes leaves them.'],
    $matchedView !== null => ['Each title listed here has a ' . substr($viewLabel, strlen('Matched ')) . ' match.', ''],
    $notFound && $matchingOff => ['Match Titles by Name is off, so no title waits here to be matched.', ''],
    $notFound && $withCandidates => ['Each title here has more than one candidate on a provider it needs, and Tabularr could not decide between them.', ''],
    $notFound => ['Each title here was searched for by its folder name on a provider it needs, and the search found nothing.', ''],
    $yoursView => ['Clear Decision gives a title back to automatic matching on its provider.', 'Each title listed here has a match you decided on one provider, a record you confirmed or that the provider does not hold the title, newest first.'],
    default => ['The mark above each title says why it has no ' . substr($viewLabel, strlen('Missing ')) . ' match.', ''],
};
$titlesView = !$orders && !$wrong && !$moved && !$hiddenFiles;
// No Match leads with the settings that choose what it lists, and the other views of Title Matching end with them.
$toDecide = $notFound;
// A Matched view starts with Details on, because a matched title's row has room for the comparison.
$detailsDefault = $matchedView !== null;
$matchingSettings = OptionName::html('Movie Matching') . ' and ' . OptionName::html('Series Matching') . ', under ' . AppLink::html(SettingsDestination::Metadata, setting: 'metadata.required_movie_providers', section: 'title-matching') . ', choose the providers each movie and each series must be matched on.';
?>
<?php if ($absent !== ''): ?>
    <?= InlineStatus::html($absent, StatusTone::Warning, attributes: ['id' => 'review-matches-absent', 'role' => 'status']) ?>
<?php endif; ?>
<?php if ($orders && ($review['episodes'] ?? true) === false): ?>
    <?php $episodesNote = MatchesNote::EpisodesNeedTmdb; ?>
    <?= Callout::html($episodesNote->matchesNoteHtml() . ' <a href="' . ViewEscape::escape($episodesNote->linkUrl()) . '">' . ViewEscape::escape($episodesNote->linkText()) . '</a>.', CalloutTone::Info) ?>
    <?php return; ?>
<?php endif; ?>
<?php
// The half of Episode: No Match or Media Server: No Match on screen, whose switch leads the toolbar, or null.
$switchHalf = null;
$halfTips = [];
?>
<?php if ($orders || $wrong): ?>
    <?php
    $orderGroup = $query->orderGroup();
    // Episode: No Match and Media Server: No Match are one page each, with a switch between Wrong Order and No Perfect Match.
    $half = $wrong ? $query->serverHalf() : ($orderGroup->offersWays() ? $orderGroup : null);
    $switchHalf = $half;
    $pageSentence = match (true) {
        $wrong => 'Each series listed here has files that a media server shows as the wrong episode, or as no episode.',
        $half !== null => 'Each series listed here has some files at another episode number in the order Tabularr numbers it by, of TMDB or of TVDB.',
        default => $orderGroup->description(),
    };
    // Media Server: No Match says one fact and where its kinds turn on, and how its cards work goes to the sentence's tooltip.
    $wrongTip = 'The column of each media server on a card counts them, and a click on the count opens Set Episode Order with those files marked. ' . $viewText . ' ' . $viewTip;
    $halfTips = $wrong
        ? [EpisodeOrderGroup::Switch->value => 'Each series here is shown by a media server in an order that does not match every file, and the server offers another order that matches every file.', EpisodeOrderGroup::Needs->value => 'Each series here is shown in an order that matches every file already, no other order the server offers matches every file, or only specials are shown wrong.']
        : [EpisodeOrderGroup::Switch->value => EpisodeOrderGroup::Switch->description(), EpisodeOrderGroup::Needs->value => EpisodeOrderGroup::Needs->description()];
    ?>
    <?php // The heading fetches the page again when a decision or a scan changes the counts, as the Matches list does, and takes only the heading, the switch of the halves with their counts, and the pager from it, never the cards.?>
    <div class="pm-view-head" id="review-matches-head"
         hx-get="<?= ViewEscape::escape($query->refreshUrl()) ?>"
         hx-trigger="<?= ViewEscape::escape(AppDestination::ReviewMatches->countEvents() . ', ' . TopbarPagesNotifier::TRIGGER) ?>"
         hx-select="#review-matches-head" hx-select-oob="#review-matches-found,#review-matches-groups,#review-matches-kinds,#review-matches-pager"
         hx-target="this" hx-swap="outerHTML" hx-sync="this:replace" hx-disinherit="*" data-live-morph>
        <div>
            <h2 class="pm-view-name"><?= ViewEscape::escape($half !== null ? MatchesViewName::NO_MATCH : $orderGroup->label()) ?> <span class="pm-view-count" id="review-matches-total"><?= ViewEscape::escape(CountFormatter::format($half !== null ? ($wrong ? $review['whole'] ?? null : null) ?? ($review['groups'][EpisodeOrderGroup::Switch->value] ?? 0) + ($review['groups'][EpisodeOrderGroup::Needs->value] ?? 0) : $review['groups'][$orderGroup->value] ?? $total)) ?></span></h2>
            <?php if ($wrong): ?>
            <p class="pm-view-sub" id="review-matches-view-sub" role="note" tabindex="0" data-tooltip="<?= ViewEscape::escape($wrongTip) ?>"><?= MatchesArea::sentenceHtml($pageSentence) ?>
            <?php else: ?>
            <p class="pm-view-sub" id="review-matches-view-sub"><?= MatchesArea::sentenceHtml($pageSentence) ?><?php if (!$orderGroup->listsWhatWasSet()): ?> <?= MatchesArea::sentenceHtml($viewText . ' ' . $viewTip) ?><?php endif; ?>
            <?php endif; ?>
                <?php if ($wrong): ?><?= AppLink::html(SettingsDestination::Metadata, setting: 'episode_guard.another_episode', section: 'title-matching') ?> turns each kind of wrong file on or off.<?php endif; ?></p>
        </div>
        <?php
        $undoAll = $orderGroup === EpisodeOrderGroup::Changed && $review['changes'] !== [];
        $setAll = !$wrong && $review['orders'] !== [] && $orderGroup === EpisodeOrderGroup::Switch;
        ?>
        <?php if ($undoAll || $setAll || $review['orders'] !== []): ?>
            <?php // The buttons that act on the whole view stand beside its name, Export Table as CSV under the one that changes something.?>
            <div class="pm-view-actions">
                <?php if ($undoAll): ?>
                    <button type="button" class="btn btn--sm" data-action="set-episode-order.open-dialog" data-set-order-mode="undo" data-set-order-group="changed">Undo All…</button>
                <?php elseif ($setAll): ?>
                    <button type="button" class="btn btn--sm btn--primary" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-group="<?= ViewEscape::escape($orderGroup->value) ?>"><?= Icon::EpisodeOrder->html() ?> Set Episode Order…</button>
                <?php endif; ?>
                <?php if ($wrong && $review['orders'] !== []): ?>
                    <a class="btn btn--sm" href="<?= ViewEscape::escape((string) $query->csvUrl()) ?>" download data-tooltip="Saves each file a media server shows as the wrong episode in the series of this half"><?= Icon::Export->html() ?> Export Table as CSV</a>
                <?php elseif ($review['orders'] !== []): ?>
                    <a class="btn btn--sm" href="<?= ViewEscape::escape((string) $query->csvUrl()) ?>" download><?= Icon::Export->html() ?> Export Table as CSV</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="pm-view-head" id="review-matches-head"
         hx-get="<?= ViewEscape::escape($query->refreshUrl()) ?>"
         hx-trigger="<?= ViewEscape::escape(AppDestination::ReviewMatches->countEvents() . ', ' . TopbarPagesNotifier::TRIGGER) ?>"
         hx-select="#review-matches-head" hx-select-oob="#review-matches-found,#review-matches-groups,#review-matches-kinds,#review-matches-pager"
         hx-target="this" hx-swap="outerHTML" hx-sync="this:replace" hx-disinherit="*" data-live-morph>
        <div>
            <h2 class="pm-view-name"><?= $toDecide ? Icon::MatchesToDecide->html('pm-view-icon') . ' ' : ($matchedView !== null ? Icon::MatchesMatched->html('pm-view-icon') . ' ' : '') ?><?= ViewEscape::escape($viewLabel) ?> <span class="pm-view-count" id="review-matches-total"><?= ViewEscape::escape(CountFormatter::format($viewCount)) ?></span></h2>
            <p class="pm-view-sub" id="review-matches-view-sub"<?= $viewTip === '' ? '' : ' role="note" tabindex="0" data-tooltip="' . ViewEscape::escape($viewTip) . '"' ?>><?= MatchesArea::sentenceHtml($viewText) ?>
                <?php if ($toDecide && !$matchingOff): ?><?= $matchingSettings ?>
                <?php elseif ($toDecide && $matchingOff): ?>Turn it on in the <?= OptionName::html('Title Matching') ?> section of <?= AppLink::html(SettingsDestination::Metadata, setting: 'metadata.match_titles', section: 'title-matching') ?> to list them here again.
                <?php elseif ($titlesView && !$toDecide && !$yoursView): ?><?= $matchingSettings ?><?php endif; ?>
            </p>
            <?php
            $listedTypes = array_values(array_unique(array_map(static fn(ReviewMatchRow $row): string => $row->service, array_filter($review['rows'], static fn(ReviewMatchRow $row): bool => $row->candidates !== []))));
            require __DIR__ . '/provider-match-credits.php';
            ?>
        </div>
    </div>
<?php endif; ?>
<?php if ($review['error'] === ''): ?>
    <?php $showsPicker = $wrong || ($orders && !$query->orderGroup()->listsWhatWasSet()); ?>
    <div class="list-toolbar list-toolbar--pinned pm-toolbar<?= $showsPicker ? ' list-toolbar--top' : '' ?>">
        <?php if ($titlesView || $hiddenFiles): ?>
            <div class="pm-toolbar__start">
                <?php if ($hidden): ?>
                    <div class="segmented-control" id="review-matches-groups" role="group" aria-label="What is hidden">
                        <?php foreach ([ReviewMatchesQuery::HIDDEN_TITLES => 'Titles', ReviewMatchesQuery::HIDDEN_FILES => 'Files'] as $hiddenGroup => $hiddenLabel): ?>
                            <button type="button" class="segmented-control__item" aria-pressed="<?= $hiddenGroup === $query->group ? 'true' : 'false' ?>"
                                    hx-get="<?= ViewEscape::escape($query->url(['group' => $hiddenGroup], partial: true)) ?>" hx-target="#review-matches" hx-swap="innerHTML"><?= ViewEscape::escape($hiddenLabel) ?> <span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($review['groups'][$hiddenGroup] ?? 0)) ?></span></button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($notFound): ?>
                    <div class="segmented-control" id="review-matches-groups" role="group" aria-label="Whether a title has candidates">
                        <?php foreach ($noMatchHalves as $half => $halfLabel): ?>
                            <button type="button" class="segmented-control__item" aria-pressed="<?= ($half === ReviewMatchesQuery::NO_MATCH_CANDIDATES) === $withCandidates ? 'true' : 'false' ?>"
                                    hx-get="<?= ViewEscape::escape($query->url(['group' => $half], partial: true)) ?>" hx-target="#review-matches" hx-swap="innerHTML"><?= ViewEscape::escape($halfLabel) ?> <span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($review['groups'][$half] ?? 0)) ?></span></button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($titlesView): ?>
                    <div class="segmented-control" id="review-matches-kinds" role="group" aria-label="Kind of title">
                        <?php foreach ($types as $type => $typeLabel): ?>
                            <button type="button" class="segmented-control__item" aria-pressed="<?= $type === $query->type() ? 'true' : 'false' ?>"
                                    hx-get="<?= ViewEscape::escape($query->url(['type' => $type], partial: true)) ?>" hx-target="#review-matches" hx-swap="innerHTML"><?= ViewEscape::escape($typeLabel) ?><?php if (isset($kindCounts[$type])): ?> <span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($kindCounts[$type])) ?></span><?php endif; ?></button>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!$yoursView): ?>
                    <?= ToggleSwitch::html(
                        $detailsDefault,
                        ['data-action-change' => 'review-matches.details', 'data-on-mount' => 'review-matches.details-mount', 'aria-label' => 'Details for every title', 'data-details-view' => $query->view, 'data-details-default' => $detailsDefault ? 'on' : 'off'],
                        'Details',
                        small: true,
                        label: ['data-tooltip' => 'What each candidate was scored on'],
                    ) ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php elseif ($showsPicker): ?>
            <div class="pm-toolbar__start pm-toolbar__start--top">
                <?php if ($switchHalf !== null): ?>
                    <div class="segmented-control" id="review-matches-groups" role="group" aria-label="<?= $wrong ? 'Whether a media server offers an order that matches every file' : 'Whether another order matches every file' ?>">
                        <?php foreach ([EpisodeOrderGroup::Switch, EpisodeOrderGroup::Needs] as $one): ?>
                            <button type="button" class="segmented-control__item" aria-pressed="<?= $one === $switchHalf ? 'true' : 'false' ?>" data-tooltip="<?= ViewEscape::escape($halfTips[$one->value] ?? '') ?>"
                                    hx-get="<?= ViewEscape::escape($query->url(['group' => $one->value], partial: true)) ?>" hx-target="#review-matches" hx-swap="innerHTML"><?= ViewEscape::escape($one->label()) ?> <span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($review['groups'][$one->value] ?? 0)) ?></span></button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php require __DIR__ . '/review-matches-season-picker.php'; ?>
            </div>
        <?php endif; ?>
        <div class="list-toolbar__end">
            <?= SearchField::open(small: true, extra: 'pm-search') ?>
                <input type="search" id="review-matches-search" class="search-field-input" name="q" value="<?= ViewEscape::escape($searchText) ?>"
                       placeholder="Search names, years, folders, and IDs" aria-label="Search this view by name, year, folder, or TMDB, TVDB, or IMDb ID" maxlength="<?= ViewEscape::escape((string) TitleSearch::MAX_LENGTH) ?>"
                       hx-get="<?= ViewEscape::escape(ReviewMatchesQuery::PARTIAL_PATH) ?>" hx-trigger="input changed delay:300ms, search"
                       hx-include="#review-matches-params" hx-target="#review-matches" hx-swap="innerHTML" hx-sync="this:replace" hx-preserve>
            <?= SearchField::close() ?>
            <?php if ($missing !== null): ?>
                <?php
                $service = $missing;
                $label = substr($viewLabel, strlen('Missing '));
                $notice = '';
                require __DIR__ . '/review-matches-search.php';
                ?>
            <?php endif; ?>
        </div>
        <div id="review-matches-params" hidden data-refill-url="<?= ViewEscape::escape($query->refreshUrl()) ?>" data-page-url="<?= ViewEscape::escape($query->url()) ?>">
            <input type="hidden" name="view" value="<?= ViewEscape::escape($query->view) ?>">
            <input type="hidden" name="type" value="<?= ViewEscape::escape($query->type()) ?>">
            <input type="hidden" name="group" value="<?= ViewEscape::escape($query->group) ?>">
            <input type="hidden" name="title" value="<?= (int) $query->titleId ?>">
            <input type="hidden" name="page_size" value="<?= (int) $query->pageSize ?>">
        </div>
    </div>
<?php endif; ?>
<?php if ($searchText !== ''): ?>
    <p class="pm-found<?= $total > 0 ? '' : ' pm-found--unseen' ?>" id="review-matches-found" role="status"><?= ViewEscape::escape($total > 0 ? $found . ' “' . $searchText . '”.' : match (true) { $hiddenFiles => 'No file matches “', $orders || $wrong => 'No series matches “', default => 'No title matches “' } . $searchText . '”.') ?></p>
<?php endif; ?>

<?php if ($review['error'] !== ''): ?>
    <?= InlineStatus::error($review['error']) ?>
<?php elseif ($orders || $wrong): ?>
    <?php require __DIR__ . '/review-matches-orders.php'; ?>
<?php elseif ($hiddenFiles): ?>
    <?php require __DIR__ . '/review-matches-wrong.php'; ?>
<?php elseif ($yoursView): ?>
    <?php
    $yours = $review['yours'] ?? [];
    require __DIR__ . '/review-matches-yours.php';
    ?>
<?php elseif ($searchText !== '' && $review['pairs'] === [] && $review['rows'] === []): ?>
    <?= EmptyState::html('No title in this view matches “' . $searchText . '”.', $notFound && $elsewhere > 0
        ? 'Choose ' . $noMatchHalves[$otherHalf] . ' to list the ' . CountFormatter::withNoun($elsewhere, 'title there that matches it.', 'titles there that match it.')
        : 'The search looks in each series or movie title, year, folder name, and TMDB, TVDB, or IMDb ID.', icon: Icon::Search) ?>
<?php elseif ($moved && $review['pairs'] === []): ?>
    <?= EmptyState::html('No title is waiting at a new folder.', 'A scan lists a title here when all its files are gone and a title with the same folder name and ID holds files at another folder.', icon: Icon::ReviewMatches) ?>
<?php elseif ($moved): ?>
    <div class="pm-list">
        <?php foreach ($review['pairs'] as $pairRow): ?>
            <?php
            $pair = $pairRow->pair;
            $pairVals = Json::encodeValue(['from' => 'review']) ?? '{}';
            ?>
            <article class="card card--sm pm-row" data-match-target>
                <p class="pm-row-bar">Found at a new folder</p>
                <header class="pm-row-head"<?= RowMenu::row('review-title', TitleYear::name($pair->title, $pair->year)) ?><?= RowMenu::paths([['path' => $pair->titlePath, 'folder' => true], ['path' => $pair->newTitlePath, 'folder' => true]]) ?>>
                    <span class="media-panel-poster pm-poster"<?= $pair->kind === MediaKind::Music ? ' data-album' : '' ?>>
                        <?php if ($pairRow->poster !== ''): ?>
                            <img src="<?= ViewEscape::escape($pairRow->poster) ?>" alt="" loading="lazy" width="60" height="90" data-action-error="detail-panel.poster-fallback">
                        <?php else: ?>
                            <?= Icon::ofNoPoster($pair->kind === MediaKind::Music)->html() ?>
                        <?php endif; ?>
                    </span>
                    <div class="pm-row-id">
                        <h2 class="pm-row-title"><?= ViewEscape::escape(TitleYear::name($pair->title, $pair->year)) ?></h2>
                        <p class="pm-row-folder"><span><?= ViewEscape::escape($pairRow->kindLabel()) ?></span><span data-tooltip="The folder whose files went missing"><?= ViewEscape::shownPath($pair->titlePath) ?></span></p>
                        <p class="pm-row-folder"><span>Now at <span data-tooltip="The folder that holds the files now"><?= ViewEscape::shownPath($pair->newTitlePath) ?></span></span></p>
                        <p class="pm-row-facts">
                            <?php foreach ($pairRow->facts() as $fact): ?>
                                <span><?= ViewEscape::escape($fact) ?></span>
                            <?php endforeach; ?>
                        </p>
                    </div>
                    <div class="pm-row-actions">
                        <button type="button" class="btn btn--sm btn--primary" data-row-action="keep-one" hx-post="/ui/moved-titles/<?= (int) $pair->pairId ?>/keep-one" hx-vals="<?= ViewEscape::escape($pairVals) ?>"
                                hx-target="closest [data-match-target]" hx-swap="outerHTML"
                                hx-confirm="<?= ViewEscape::escape($pairRow->keepOneConfirmation()) ?>"
                                data-confirm-title="Keep as One Title" data-confirm-ok="Keep as One Title">Keep as One Title</button>
                        <button type="button" class="btn btn--sm" data-row-action="keep-both" hx-post="/ui/moved-titles/<?= (int) $pair->pairId ?>/keep-both" hx-vals="<?= ViewEscape::escape($pairVals) ?>"
                                hx-target="closest [data-match-target]" hx-swap="outerHTML"
                                data-tooltip="Keep both titles and stop offering this pair">Keep Both</button>
                    </div>
                </header>
            </article>
        <?php endforeach; ?>
    </div>
<?php elseif ($review['rows'] === [] && $hidden): ?>
    <?php $filesHidden = $review['groups'][ReviewMatchesQuery::HIDDEN_FILES] ?? 0; ?>
    <?= EmptyState::html('No titles are hidden.', $filesHidden > 0
        ? 'Choose Files above to list the ' . ($filesHidden === 1 ? 'hidden file.' : CountFormatter::format($filesHidden) . ' hidden files.')
        : 'A title you hide in Title: No Match or a Title: Missing view is listed here.', icon: Icon::ReviewMatches) ?>
<?php elseif ($review['rows'] === [] && $matchedView !== null): ?>
    <?php $provider = substr($viewLabel, strlen('Matched ')); ?>
    <?= EmptyState::html('No title of this type has a ' . $provider . ' match yet.', 'A title is listed here once ' . $provider . ' holds its record.', icon: Icon::ReviewMatches) ?>
<?php elseif ($review['rows'] === [] && $notFound && $matchingOff): ?>
    <?= EmptyState::html('No titles are waiting to be matched.', 'Match Titles by Name is off, so no scan searches a provider by title.', icon: Icon::ReviewMatches) ?>
<?php elseif ($review['rows'] === [] && $notFound): ?>
    <?= EmptyState::html(
        $withCandidates ? 'No title here has candidates to choose from.' : 'No title waits because a search found nothing.',
        match (true) {
            $elsewhere > 0 && $withCandidates => 'Choose No Candidates to list the ' . CountFormatter::withNoun($elsewhere, 'title that has none.', 'titles that have none.'),
            $elsewhere > 0 => 'Choose With Candidates to list the ' . CountFormatter::withNoun($elsewhere, 'title that has candidates.', 'titles that have candidates.'),
            $withCandidates => 'A title is listed here when a scan finds more than one candidate for it on a provider it needs.',
            default => 'A title is listed here when a scan searches a provider it needs by its title and finds nothing.',
        },
        icon: Icon::ReviewMatches,
    ) ?>
<?php elseif ($review['rows'] === [] && $query->kind !== null && ($kindCounts[$query->kind === MediaKind::Movie ? 'series' : 'movie'] ?? 0) > 0): ?>
    <?php
    $shownMovies = $query->kind === MediaKind::Movie;
    $elsewhere = $kindCounts[$shownMovies ? 'series' : 'movie'] ?? 0;
    $provider = substr($viewLabel, strlen('Missing '));
    $compareSide = array_find(CompareSide::cases(), static fn(CompareSide $side): bool => $side->lacksLabel() === $provider);
    ?>
    <?= EmptyState::html(
        'Every ' . ($shownMovies ? 'movie' : 'series') . ' has its ' . $provider . ' match.',
        'Choose ' . ($shownMovies ? 'Series' : 'Movies') . ' to list the ' . CountFormatter::withNoun($elsewhere, $shownMovies ? 'series' : 'movie', $shownMovies ? 'series' : 'movies') . ' with no ' . $provider . ' match.',
        icon: Icon::ReviewMatches,
    ) ?>
    <?php if ($compareSide !== null): ?>
        <p class="pm-aside"><?= Icon::StatusInfo->html() ?> <a href="<?= ViewEscape::escape(MatchesMenu::viewUrl(ReviewMatchesQuery::COMPARE_TITLES, has: $compareSide === CompareSide::FIRST ? '' : $compareSide->value)) ?>"><?= ViewEscape::escape(MatchesViewName::qualified(ReviewMatchesQuery::COMPARE_TITLES, side: $compareSide)) ?></a> lists the titles that <?= ViewEscape::escape($compareSide->hasLabel()) ?> has and <?= ViewEscape::escape($provider) ?> lacks, for users who add them to <?= ViewEscape::escape($provider) ?>.</p>
    <?php endif; ?>
<?php elseif ($review['rows'] === []): ?>
    <?= EmptyState::html('No title is missing from this provider.', 'Every title of this type has a match on it or is hidden.', icon: Icon::ReviewMatches) ?>
<?php else: ?>
    <div class="pm-list">
        <?php foreach ($review['rows'] as $row): ?>
            <?php
            $vals = Json::encodeValue(['service' => $row->service, 'from' => 'review']) ?? '{}';
            $names = $row->otherNames;
            $facts = $row->facts();
            $idLinks = $row->idLinks();
            // A Matched view keeps the candidates, Search Match, and Mark as Not on behind Rematch, because its titles are matched already.
            $rematch = $matchedView !== null;
            $showCandidates = $row->state === 'review' || ($rematch && $row->candidates !== []);
            $barIcon = match (true) {
                $row->state === 'review' => Icon::MatchesToDecide->html('pm-row-bar__icon') . ' ',
                in_array($row->state, ['matched', 'confirmed'], true) => Icon::MatchesMatched->html('pm-row-bar__icon') . ' ',
                default => '',
            };
            $rematchId = 'pm-rematch-panel-' . (int) $row->titleId . '-' . $row->service;
            ?>
            <article class="card card--sm pm-row<?= $rematch ? ' pm-row--matched' : '' ?><?= $detailsDefault ? ' is-details' : '' ?>" data-match-target data-match-title="<?= (int) $row->titleId ?>" data-morph-key="title-<?= (int) $row->titleId ?>">
                <p class="pm-row-bar"><?= $barIcon ?><?= ViewEscape::escape($row->needsMatch() ? 'Needs a match' : $row->stateLabel()) ?></p>
                <header class="pm-row-head"<?= RowMenu::row('review-title', TitleYear::name($row->title, $row->year)) ?><?= RowMenu::paths([['path' => $row->titlePath, 'folder' => true]]) ?>>
                    <span class="media-panel-poster pm-poster">
                        <?php if ($row->poster !== ''): ?>
                            <img src="<?= ViewEscape::escape($row->poster) ?>" alt="" loading="lazy" width="60" height="90" data-action-error="detail-panel.poster-fallback">
                        <?php else: ?>
                            <?= Icon::Title->html() ?>
                        <?php endif; ?>
                    </span>
                    <div class="pm-row-id">
                        <?php // The bar says what a decided or matched title holds, and the badge says why a title that needs a match has none.?>
                        <?php $pill = ($missing !== null || $hidden) && $row->needsMatch(); ?>
                        <?php if ($pill): ?>
                            <p class="pm-row-status"><?= Badge::html($row->stateLabel(), $row->state === 'review' ? BadgeTone::Info : BadgeTone::Muted, small: true) ?></p>
                        <?php endif; ?>
                        <h2 class="pm-row-title"><?= ViewEscape::escape(TitleYear::name($row->title, $row->year)) ?></h2>
                        <p class="pm-row-folder"><span><?= ViewEscape::escape($row->kindLabel()) ?></span><span><?= ViewEscape::escape($row->label) ?></span><span data-tooltip="The title's folder"><?= ViewEscape::name($row->folder) ?></span></p>
                        <?php if ($facts !== [] || $idLinks !== [] || $row->managerLink !== null): ?>
                            <p class="pm-row-facts">
                                <?php foreach ($facts as $fact): ?>
                                    <span><?= ViewEscape::escape($fact) ?></span>
                                <?php endforeach; ?>
                                <?php // The manager goes before the IDs, whose number differs from title to title, so it stands in one place on every row.?>
                                <?php if ($row->managerLink !== null): ?>
                                    <span><a class="pm-manager-link" href="<?= ViewEscape::escape($row->managerLink['url']) ?>" target="_blank" rel="noreferrer noopener"
                                       style="--pm-manager: var(--<?= ViewEscape::escape($row->managerLink['type']) ?>, var(--accent))"
                                       data-tooltip="<?= ViewEscape::escape('Open ' . TitleYear::name($row->title, $row->year) . ' in ' . $row->managerLink['label']) ?>"><?= ViewEscape::escape($row->managerLink['label']) ?></a></span>
                                <?php endif; ?>
                                <?php foreach ($idLinks as $link): ?>
                                    <span><?= SiteIdLink::withCopy($link['label'], $link['id'], $link['url'], $link['gone']) ?></span>
                                <?php endforeach; ?>
                            </p>
                        <?php endif; ?>
                        <?php if ($row->goneText() !== ''): ?>
                            <?= InlineStatus::markupHtml(ViewEscape::escape($row->goneText()), StatusTone::Warning, small: true, advice: $row->goneAdvice()) ?>
                        <?php endif; ?>
                        <?php if ($names !== []): ?>
                            <p class="pm-row-names"<?= ValueTitle::attribute(implode("\n", $names)) ?>>Also known as <?= ViewEscape::escape(implode(', ', array_map(static fn(string $name): string => count($names) > 1 || str_contains($name, ',') ? '“' . $name . '”' : $name, array_slice($names, 0, 4)))) ?><?= count($names) > 4 ? ViewEscape::escape(', and ' . CountFormatter::withNoun(count($names) - 4, 'other', 'others')) : '' ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="pm-row-actions">
                        <?php if ($showCandidates || $rematch): ?>
                            <button type="button" class="btn btn--sm" aria-pressed="<?= $detailsDefault ? 'true' : 'false' ?>" data-row-action="details" data-action="review-matches.title-details" data-on-mount="review-matches.title-details-mount"
                                    data-tooltip="<?= ViewEscape::escape($rematch ? 'What Tabularr, TVDB, and TMDB each say of this title' : 'What this title\'s candidates were scored on') ?>">Details</button>
                        <?php endif; ?>
                        <?php if ($rematch): ?>
                            <button type="button" class="btn btn--sm" aria-expanded="false" aria-controls="<?= ViewEscape::escape($rematchId) ?>" data-row-action="rematch" data-action="review-matches.rematch"
                                    data-tooltip="<?= ViewEscape::escape('Choose another ' . $row->label . ' match for this title') ?>"><?= Icon::SearchMatch->html() ?> Rematch</button>
                        <?php endif; ?>
                        <?php if ($row->decided()): ?>
                            <button type="button" class="btn btn--sm" data-row-action="clear-decision" hx-post="/ui/title/<?= (int) $row->titleId ?>/provider-match/clear" hx-vals="<?= ViewEscape::escape($vals) ?>"
                                    hx-target="closest [data-match-target]" hx-swap="outerHTML">Clear Decision</button>
                        <?php elseif (!$rematch): ?>
                            <?php require __DIR__ . '/review-matches-not-on.php'; ?>
                        <?php endif; ?>
                        <?php if ($matchedView === null): ?>
                            <?php $hideTip = $hidden ? 'Lists this title on Title: No Match and Title: Missing ' . $row->label . ' again' : 'Keeps this title off Title: No Match and Title: Missing ' . $row->label; ?>
                            <button type="button" class="btn btn--sm" data-row-action="hide" data-row-icon="<?= $hidden ? 'preview' : 'hide-hidden' ?>" hx-post="/ui/title/<?= (int) $row->titleId ?>/provider-match/<?= $hidden ? 'unhide' : 'hide' ?>" hx-vals="<?= ViewEscape::escape($vals) ?>"
                                    hx-target="closest [data-match-target]" hx-swap="outerHTML"
                                    data-tooltip="<?= ViewEscape::escape($hideTip) ?>"><?= $hidden ? 'Unhide' : 'Hide' ?></button>
                        <?php endif; ?>
                    </div>
                </header>
                <?php
                $titleId = $row->titleId;
                $service = $row->service;
                $titleKind = $row->kind->value;
                $posters = $row->posters;
                $candidates = $row->candidates;
                $from = 'review';
                $details = $row->details();
                $detailsOpen = $detailsDefault;
                ?>
                <?php if ($rematch): ?>
                    <?php $comparison = $row->comparison(); ?>
                    <?php require __DIR__ . '/review-matches-comparison.php'; ?>
                    <div class="pm-rematch-panel" id="<?= ViewEscape::escape($rematchId) ?>" hidden>
                        <div class="pm-rematch-panel__head">
                            <h3 class="pm-label"><?= ViewEscape::escape($showCandidates ? 'Possible Matches' : 'Search for Another Match') ?></h3>
                            <?php if (!$row->decided()): ?>
                                <?php require __DIR__ . '/review-matches-not-on.php'; ?>
                            <?php endif; ?>
                        </div>
                        <?php
                        if ($showCandidates) {
                            $empty = 'No candidates are kept for this title. Search again below.';
                            require __DIR__ . '/provider-match-candidates.php';
                        }
                        $details = null;
                        $label = $row->label;
                        $names = $row->otherNames;
                        require __DIR__ . '/provider-match-rematch.php';
                        ?>
                    </div>
                <?php else: ?>
                    <?php if ($showCandidates): ?>
                        <h3 class="pm-label">Possible Matches</h3>
                    <?php endif; ?>
                    <?php
                    if ($showCandidates) {
                        $empty = 'No candidates are kept for this title. Search again below.';
                        require __DIR__ . '/provider-match-candidates.php';
                    }
                    $details = null;
                    $label = $row->label;
                    $names = $row->otherNames;
                    require __DIR__ . '/provider-match-rematch.php';
                    ?>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php
$pagination = [
    'id'              => 'review-matches-pagination',
    'ariaLabel'       => 'Metadata Matches pages',
    'page'            => $page,
    'perPage'         => $query->pageSize,
    'total'           => $total,
    'totalPages'      => Cast::toInt($review['pages']),
    'rangeStart'      => ($page - 1) * $query->pageSize + 1,
    'rangeEnd'        => min($total, $page * $query->pageSize),
    'itemSingular'    => match (true) { $hiddenFiles => 'file', $orders || $wrong => 'series', default => 'title' },
    'itemPlural'      => match (true) { $hiddenFiles => 'files', $orders || $wrong => 'series', default => 'titles' },
    'pageSizeOptions' => array_map(static fn(int $size): array => ['value' => (string) $size, 'label' => (string) $size], SettingsRegistry::METADATA_PROVIDER_REVIEW_PAGE_SIZES),
    'pageSizeName'    => 'page_size',
    'pageSizeComboId' => 'review-matches-page-size',
    'pageSizeAttributes' => [
        'hx-get'     => $query->url(['page' => 1, 'page_size' => null], partial: true),
        'hx-target'  => '#review-matches',
        'hx-swap'    => 'innerHTML',
        'hx-include' => "#review-matches-page-size input[name='page_size']",
        'hx-trigger' => 'change',
    ],
    'pageAttributes' => [
        'hx-get'    => $query->url(['page' => '{page}'], partial: true),
        'hx-target' => '#review-matches',
        'hx-swap'   => 'innerHTML',
    ],
];
?>
<div id="review-matches-pager"><?php require __DIR__ . '/pagination.php'; ?></div>
