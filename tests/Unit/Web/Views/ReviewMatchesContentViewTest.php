<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Model\MediaKind;
use App\Core\Utils\DateFormatter;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRow;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchCandidateFacts;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchSignal;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\PersonDecision;
use App\MetadataProvider\Models\PersonOrderChoice;
use App\MetadataProvider\Models\ProviderRecordFacts;
use App\Web\Config\Icon;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Presenters\MatchesNote;
use App\Web\Presenters\ReviewMatchDetails;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\ReviewMatchRow;
use App\Web\Presenters\ViewEscape;
use App\Web\Presenters\YourMatchRow;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;
use Tests\Support\Web\ComboHosts;

/**
 * Metadata Matches as drawn: each view names and describes itself over its rows, each title's status
 * stands with its name, and each candidate's Signal table compares this title with the provider
 * row by row.
 */
final class ReviewMatchesContentViewTest extends TestCase
{
    private const array PROVIDERS = ['themoviedb', 'thetvdb'];

    /**
     * Each view of Title Matching and of Media Server Matching names itself with its count and describes
     * itself over its toolbar, because the Matches list holds the views. Episodes draws its own
     * heading.
     */
    public function testEveryViewNamesAndDescribesItselfOverItsToolbar(): void
    {
        $views = [
            ReviewMatchesQuery::NOT_FOUND => ['No Match', 'Each title here has more than one candidate'],
            ReviewMatchesQuery::MISSING_PREFIX . 'themoviedb' => ['Missing TMDB', 'The mark above each title says why it has no TMDB match'],
            ReviewMatchesQuery::MISSING_PREFIX . 'thetvdb' => ['Missing TVDB', 'The mark above each title says why it has no TVDB match'],
            ReviewMatchesQuery::WRONG => ['No Match', 'Each series listed here has files that a media server shows as the wrong episode'],
            ReviewMatchesQuery::HIDDEN => ['Hidden Titles', 'A title you unhide goes back to'],
        ];
        foreach ($views as $view => [$label, $opening]) {
            // A view of Media Server Matching counts its kinds, which its page model always holds.
            $html = $this->render(new ReviewMatchesQuery($view, providers: self::PROVIDERS), [], 3, $label, groups: $view === ReviewMatchesQuery::WRONG ? ['switch' => 2, 'needs' => 1] : []);
            $head = strpos($html, '<div class="pm-view-head" id="review-matches-head"');
            self::assertNotFalse($head, $view);
            $icon = $view === ReviewMatchesQuery::NOT_FOUND ? '<i class="fa-solid fa-user-check pm-view-icon" aria-hidden="true"></i> ' : '';
            self::assertStringContainsString('<h2 class="pm-view-name">' . $icon . $label . ' <span class="pm-view-count" id="review-matches-total">3</span></h2>', $html, $view);
            // A view whose sentence leaves out what it lists carries that in the sentence's tooltip.
            self::assertSame(1, preg_match('~<p class="pm-view-sub" id="review-matches-view-sub"(?: role="note" tabindex="0" data-tooltip="[^"]+")?>' . preg_quote($opening, '~') . '~', $html, $match, PREG_OFFSET_CAPTURE), $view . ' describes itself as "' . $opening . '".');
            // No match leaves the description past every line, so the check below fails.
            $description = $match === [] ? PHP_INT_MAX : $match[0][1];
            self::assertLessThan((int) strpos($html, 'class="list-toolbar list-toolbar--pinned pm-toolbar'), $description, $view . "'s description sits over the toolbar.");
            self::assertStringNotContainsString('tabs__count', $html, $view . ': the views are the Matches list\'s, never tabs over the rows.');
        }
    }

    /**
     * Title: No Match is one page with a switch inside between the titles that have candidates and
     * the titles that have none, each half with its count. Its heading counts both halves, as the
     * Matches list does, and each title with candidates shows them on its card, while a title with
     * none shows only the search. A search that finds nothing in one half says when the other half
     * holds what it finds.
     */
    public function testNoMatchSwitchesBetweenTheTitlesWithCandidatesAndThoseWithNone(): void
    {
        $groups = [ReviewMatchesQuery::NO_MATCH_CANDIDATES => 11, ReviewMatchesQuery::NO_MATCH_NONE => 19];
        $query = new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, providers: self::PROVIDERS, group: ReviewMatchesQuery::NO_MATCH_CANDIDATES);
        $candidates = $this->render($query, [self::row('review')], 11, 'No Match', ['movie' => 11, 'series' => 0], $groups);
        $none = $this->render($query->withGroup(ReviewMatchesQuery::NO_MATCH_NONE), [self::row('not_found')], 19, 'No Match', ['movie' => 19, 'series' => 0], $groups);

        self::assertStringContainsString('<h2 class="pm-view-name"><i class="fa-solid fa-user-check pm-view-icon" aria-hidden="true"></i> No Match <span class="pm-view-count" id="review-matches-total">30</span></h2>', $candidates);
        self::assertStringContainsString('<h2 class="pm-view-name"><i class="fa-solid fa-user-check pm-view-icon" aria-hidden="true"></i> No Match <span class="pm-view-count" id="review-matches-total">30</span></h2>', $none);
        foreach ([[$candidates, 'true', 'false'], [$none, 'false', 'true']] as [$html, $with, $without]) {
            self::assertMatchesRegularExpression('~<div class="segmented-control" id="review-matches-groups" role="group" aria-label="Whether a title has candidates">\s*<button type="button" class="segmented-control__item" aria-pressed="' . $with . '"\s+hx-get="/partials/metadata-matches\?view=notfound&amp;group=candidates"[^>]*>With Candidates <span class="segmented-control__count">11</span></button>\s*<button type="button" class="segmented-control__item" aria-pressed="' . $without . '"\s+hx-get="/partials/metadata-matches\?view=notfound&amp;group=none"[^>]*>No Candidates <span class="segmented-control__count">19</span></button>~', $html);
        }
        self::assertStringContainsString('Each title here has more than one candidate on a provider it needs', $candidates);
        self::assertStringContainsString('<h3 class="pm-label">Possible Matches</h3>', $candidates, 'A title with candidates shows them.');
        self::assertStringContainsString('Each title here was searched for by its folder name on a provider it needs, and the search found nothing.', $none);
        self::assertStringNotContainsString('<h3 class="pm-label">Possible Matches</h3>', $none, 'A title with none shows only the search.');
        $empty = $this->render($query, [], 0, 'No Match', [], [ReviewMatchesQuery::NO_MATCH_CANDIDATES => 0, ReviewMatchesQuery::NO_MATCH_NONE => 19]);
        self::assertStringContainsString('Choose No Candidates to list the 19 titles that have none.', $empty, 'An empty half points to the other.');
    }

    /**
     * A group of Episode Matching names itself with its count and description, with the buttons that act
     * on the whole group beside them, Export Table as CSV under Set Episode Order, over the toolbar,
     * which holds the comparison picker on the left with its swap button and the search on the right.
     */
    public function testAnEpisodesGroupNamesItselfOverThePickerAndItsButtons(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $row = new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], '', '', '', true, null);
        $html = $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS, search: 'star & co'), [$row], ['switch' => 133]);

        self::assertStringContainsString('<h2 class="pm-view-name">No Match <span class="pm-view-count" id="review-matches-total">133</span></h2>', $html);
        $whole = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [$row], 'changes' => [], 'chosen' => [], 'wrong' => [], 'groups' => ['switch' => 7, 'needs' => 32], 'whole' => 0, 'series' => '', 'total' => 1, 'page' => 1, 'pages' => 1, 'error' => ''],
            'query' => new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS),
        ]);
        self::assertStringContainsString('No Match <span class="pm-view-count" id="review-matches-total">39</span>', $whole, 'Episode: No Match counts both halves, whatever the page model holds as the whole of Media Server: No Match.');
        self::assertStringContainsString('aria-pressed="true" data-tooltip="' . htmlspecialchars(EpisodeOrderGroup::Switch->description(), ENT_QUOTES) . '"', $html, 'The half the page shows says what it lists on its switch.');
        $toolbar = (int) strpos($html, 'class="list-toolbar list-toolbar--pinned pm-toolbar list-toolbar--top"');
        self::assertGreaterThan($toolbar, (int) strpos($html, 'data-season-picker'), 'The picker is in the toolbar.');
        self::assertLessThan((int) strpos($html, 'id="review-matches-search"'), (int) strpos($html, 'data-season-picker'), 'The picker is on the left of the search.');
        self::assertStringContainsString('data-action="review-matches.season-swap"', $html);
        self::assertStringContainsString('fa-right-left', $html);
        $lists = array_values(array_filter(ComboHosts::all($html), static fn(array $host): bool => isset($host['changeEvent'])));
        self::assertCount(2, $lists, 'The picker holds two lists.');
        foreach ($lists as $list) {
            self::assertSame('', $list['value'] ?? null, 'Both lists start on a choice that compares nothing.');
            self::assertSame('Choose an Order', ComboHosts::pickedLabel($list));
        }
        self::assertStringNotContainsString('<select', $html);
        self::assertStringContainsString('data-season-swap disabled', $html, 'The swap waits for two choices.');
        self::assertSame(2, substr_count($html, '<span class="pm-picker__note" data-season-note hidden>Shown as <span class="pm-picker__word pm-picker__word--'), 'The notes show once both are chosen, with only the tag\'s word in its color.');
        self::assertStringContainsString('Shown as <span class="pm-picker__word pm-picker__word--baseline">Baseline</span> in each table', $html);
        self::assertStringContainsString('Shown as <span class="pm-picker__word pm-picker__word--compared">Compared</span> in each table', $html);
        self::assertLessThan($toolbar, (int) strpos($html, 'data-set-order-group="switch"'), 'The button that acts on the group is beside its name.');
        self::assertGreaterThan((int) strpos($html, 'data-set-order-group="switch"'), (int) strpos($html, 'episode-orders.csv'), 'Export Table as CSV is under Set Episode Order.');
        self::assertLessThan($toolbar, (int) strpos($html, 'episode-orders.csv'), 'Export Table as CSV is beside the heading, not in the toolbar.');
        self::assertStringContainsString('href="/ui/metadata-matches/episode-orders.csv?group=switch&amp;q=star%20%26%20co" download', $html, 'The CSV keeps the search.');
    }

    /**
     * While neither TMDB nor TVDB has a usable connection, every group of Episode Matching lists no
     * series, as the Matches list counts none in it, and says that Episode Matching needs TMDB or
     * TVDB with the link to the Connections page of Settings, the way Compare Providers says what it
     * needs. With a provider usable the group lists its series as before.
     */
    public function testWhileNeitherProviderIsUsableAnEpisodeMatchingGroupSaysWhyAndListsNoSeries(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $row = new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], '', '', '', true, null);
        $note = '<span class="option-name">Episode Matching</span> needs TMDB or TVDB, and both are turned off. <a href="' . MatchesNote::EpisodesNeedTmdb->linkUrl() . '">';
        foreach (EpisodeOrderGroup::cases() as $group) {
            $off = $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: $group->value, providers: self::PROVIDERS), [], [], episodes: false);

            self::assertStringContainsString($note, $off, $group->value . ' says that Episode Matching needs TMDB or TVDB and links to the Connections page.');
            self::assertStringContainsString('TVDB on the Connections page of Settings</a>.</span></div>', $off, $group->value . ' names the page its link opens.');
            self::assertStringNotContainsString('class="pm-list"', $off, $group->value . ' lists no series.');
            self::assertStringNotContainsString('class="empty-state', $off, $group->value . ' does not say the group is empty, because the note says why.');
            self::assertStringNotContainsString('id="review-matches-search"', $off, $group->value . ' has no search, because it lists nothing to search.');
        }

        $on = $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS), [$row], ['switch' => 1]);

        self::assertStringContainsString('Each series listed here has some episodes at another episode number in the order Tabularr numbers it by, of TMDB or of TVDB.', $on, 'The page counts episodes, as the line under a card\'s title does.');
        self::assertStringNotContainsString('needs TMDB', $on);
        self::assertStringContainsString('class="pm-list"', $on);
        self::assertStringContainsString('Star Harbor', $on);
    }

    /**
     * Every panel of an open card has one layout: its first line holds the place's icon and name and,
     * beside them, its state as a badge or its button, and its sentences stand under that line. Done
     * is a success badge and Not needed a neutral one, so no state looks like a button
     * (OWNER-ORDER-PANEL-LAYOUT).
     */
    public function testEveryPanelHoldsItsStateOrItsButtonOnItsFirstLine(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $plex = new EpisodeServerShows(4, 'Plex Main', 'plex', 2, 0, 0, true, 'Plex');
        $user = (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in TMDB Seasons.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0], true);
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], '', '', '', true, null, servers: [$plex], tmdbService: 'themoviedb', usedBy: [$user]);
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => 'themoviedb|alternate:g1']);

        preg_match_all('~<li class="pm-reach__panel[^"]*" data-reach="(\w+)">\s*<div class="pm-reach__head">\s*<p class="pm-reach__place">.*?</p>\s*<div class="pm-reach__state">\s*(.*?)\s*</div>\s*</div>~s', $html, $heads, PREG_SET_ORDER);
        $states = [];
        foreach ($heads as [, $place, $state]) {
            $states[] = [$place, trim(strip_tags($state)), preg_match('~^<(?:span|button|a)\b[^>]*? class="([^"]*)"~', $state, $tag) === 1 ? $tag[1] : ''];
        }

        self::assertSame([
            ['tabularr', 'Set in Tabularr', 'btn btn--sm btn--holds-press btn--primary'],
            ['server', 'Done', 'badge badge--success'],
            ['plexmatch', 'Not needed', 'badge'],
            ['files', 'Not needed', 'badge'],
            ['provider', 'Not needed', 'badge'],
        ], $states, 'Each panel holds its state or its button on its first line.');
        self::assertSame(5, substr_count($html, 'class="pm-reach__panel'));
    }

    /**
     * m519g: after a run of Write .plexmatch Files found no line for the series, the .plexmatch panel
     * shows its button off, `aria-disabled` so the keyboard still reaches it and a screen reader reads
     * the reason, with the run's reason as its tooltip, and it starts nothing.
     */
    public function testThePlexmatchButtonIsOffWithTheReasonOfTheRunThatFoundNoLine(): void
    {
        $off = 'No .plexmatch file was written, because each line would give a file an episode number that another file already has.';
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $plex = new EpisodeServerShows(4, 'Plex Main', 'plex', 2, 1, 0, true, 'Plex');
        $user = (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in TMDB Seasons.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0], true);
        $render = static fn(string $plexmatchOff): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', [
            'row'       => new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], '', '', '', true, null, servers: [$plex], tmdbService: 'themoviedb', usedBy: [$user], plexmatchOff: $plexmatchOff),
            'cardOrder' => 'themoviedb|alternate:g1',
        ]);

        $html = $render($off);
        self::assertMatchesRegularExpression('~data-reach="plexmatch">.*?<button type="button" class="btn btn--sm" aria-disabled="true" data-tooltip="No \.plexmatch file was written, because each line would give a file an episode number that another file already has\.">Write \.plexmatch Files</button>~s', $html);
        self::assertStringNotContainsString('episode-panels/write-plexmatch', $html, 'The button that is off starts nothing.');
        self::assertStringContainsString('hx-post="/ui/title/5/episode-panels/write-plexmatch"', $render(''), 'With nothing remembered, the button starts the task.');
    }

    /**
     * m519i: a server that no sync read the series' episodes of, but whose series Set Episode Order
     * read and kept, asks for its cell from that read as the card is drawn, for Plex and for Jellyfin
     * alike. Not read yet stays only where Tabularr holds no read of the series on that server.
     */
    public function testAServersCellAsksForTheCountOfTheDialogsReadWhereNoSyncCountedIt(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $plex = (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in TMDB Seasons.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0], true, connectionKey: 'plex_main');
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series in TMDB Seasons.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 6, 'Jellyfin', [0], true, connectionKey: 'jellyfin_den');
        $render = static fn(bool $kept): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', [
            'row'       => new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], 'Plex: TMDB Seasons', '', '', true, null, tmdbService: 'themoviedb', usedBy: [$plex, $jellyfin], keptReads: $kept ? [4, 6] : []),
            'cardOrder' => 'themoviedb|alternate:g1',
        ]);

        $unread = $render(false);
        self::assertSame(2, substr_count($unread, "Not\u{a0}read\u{a0}yet"), 'Without a read, both cells say so.');
        self::assertStringNotContainsString('shows-now', $unread);

        $read = $render(true);
        self::assertSame(2, substr_count($read, "Not\u{a0}read\u{a0}yet"), 'Each cell shows what a sync stored, here nothing, until the count of the kept read takes its place.');
        self::assertStringContainsString(substr(self::following(5, 'plex_main', '', kept: true), 0, -7), $read);
        self::assertStringContainsString(substr(self::following(5, 'jellyfin_den', '', kept: true), 0, -7), $read);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG 8.1 and 8.4: an open card on an order not counted yet offers
     * Fetch Other Orders in Tabularr's panel, which draws the card again once it counted them, and
     * marks every other panel Not counted. A Plex server that has not listed TMDB's orders offers
     * Refresh in Plex, whose answer stands beside its button.
     */
    public function testAnOpenCardOffersFetchOtherOrdersAndRefreshInPlexInItsPanels(): void
    {
        $lines = [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(1, 1, 0, 0, null), false, EpisodeOrderLine::OFFERED, true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], null, false, EpisodeOrderLine::OFFERED),
        ];
        $user = (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series.', null))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [], false, connectionKey: 'plex_main');
        $tabularr = new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by it.', 0);
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Needs, [1 => 2], $lines, '', '', '', true, null, tmdbService: 'themoviedb', usedBy: [$tabularr, $user]);
        $render = static fn(string $order): string => str_replace('&nbsp;', ' ', (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => $order]));

        $uncounted = $render('themoviedb|alternate:g1');
        self::assertMatchesRegularExpression('~<li class="pm-reach__panel is-not-counted" data-reach="tabularr">.*?<button type="button" class="btn btn--sm btn--holds-press" data-row-action="fetch-orders" hx-post="/ui/title/5/episode-orders/fetch"\s+hx-target="closest \[data-match-target\]" hx-swap="outerHTML"[^>]*>.*?Fetch Other Orders</button>~s', $uncounted);
        self::assertSame(3, substr_count($uncounted, '>Not counted</span>'), 'The .plexmatch, files, and provider panels say Not counted, Tabularr\'s holds its button, and Plex\'s offers its refresh first.');
        self::assertStringNotContainsString('0 files', $uncounted);

        $refresh = $render('themoviedb|aired:');
        self::assertMatchesRegularExpression('~<button type="button" class="btn btn--sm btn--holds-press" data-row-action="refresh-in-plex" hx-post="/ui/title/5/set-episode-order/refresh" hx-vals="[^"]*plex_main[^"]*"\s+hx-target="next \.pm-reach__status" hx-swap="innerHTML"[^>]*>.*?Refresh in Plex</button>~s', $refresh);
        self::assertStringContainsString('&quot;from&quot;:&quot;card&quot;', $refresh, 'The answer says what reads the orders after a refresh from a card.');
    }

    /**
     * The warning of the files named for other episodes keeps a place beside its Rename in Sonarr for
     * what that started, as the panels that start a task have, so the queued line the dialog's answer
     * puts there marks the card as waiting and the card is drawn again when the task ends. The Sonarr
     * panel below the table offers Open in Sonarr alone and keeps no such place.
     */
    public function testTheWarningKeepsAPlaceForTheRenameItsRenameInSonarrStarted(): void
    {
        $aired = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), true, EpisodeOrderLine::OFFERED, true);
        $sonarr = new EpisodeOrderUser('sonarr', 'Sonarr', 'Sonarr numbers the files.', 0, typeLabel: 'Sonarr', url: 'http://sonarr.local/series/star-harbor', opens: 'Sonarr', connectionName: 'Sonarr 4K');
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Fits, [1 => 2], [$aired], '', '', '', true, null, managedBy: 'Sonarr', toRename: 1, usedBy: [$sonarr], namedOtherwise: 1);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => 'thetvdb|aired:']);

        self::assertMatchesRegularExpression('~<div class="pm-named-otherwise" data-named-otherwise>.*?Rename in Sonarr…</button>\s*<button[^>]*>Reorder Files…</button>\s*<span class="pm-reach__status" data-reach-status></span>\s*<span class="pm-reach__status" data-reorder-files-status></span>\s*</div>~s', $html);
        self::assertMatchesRegularExpression('~<li class="pm-reach__panel is-action" data-reach="manager">(?:(?!</li>).)*Open in Sonarr</a>\s*</div>\s*</div>\s*</li>~s', $html);
    }

    /**
     * OWNER-SET-ORDER-NO-WAIT: Plex shows a series as its own list of an order gives it, which can
     * differ from TMDB's episodes, so the Set in Plex panel of an open card asks for the count from
     * that list as soon as the card is drawn, and it names the files Plex would still show wrong
     * before the press. A card asks a server nothing, so the count comes only from the read the
     * dialog kept, and until it arrives the panel says plainly that Tabularr has not read the list.
     */
    public function testTheSetPanelAsksForTheCountFromTheServersOwnList(): void
    {
        $lines = [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(1, 1, 0, 0, null), false, EpisodeOrderLine::OFFERED),
        ];
        $user = (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in TMDB Seasons.', 1))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0, 1], true, connectionKey: 'plex_main');
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], $lines, '', '', '', true, null, tmdbService: 'themoviedb', usedBy: [$user]);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => 'themoviedb|aired:']);

        self::assertMatchesRegularExpression(
            '~<p class="pm-reach__why" hx-get="/partials/title/5/set-episode-order/would-show\?connection=plex_main&amp;wish=[^"&]+&amp;server=Plex%20Main" hx-trigger="load, order-list-read-5-plex_main from:body" hx-target="this" hx-swap="outerHTML" data-live-morph>Tabularr has not read Plex Main&\#039;s own list of this order yet\.</p>~',
            $html,
        );
    }

    /**
     * Review 544 row 8: the Set dialog reads the server's list when a person opens it, so the Set
     * panel's sentence asks for its count again each time the dialog read the series, and the
     * sentence it gets back keeps listening, rather than say it has not read the list until the
     * card is drawn again.
     */
    public function testTheSetPanelsSentenceKeepsAskingAfterEachReadOfTheDialog(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-would-show.php', [
            'sentence'   => 'Plex would show each file that matches this order at its own episode number.',
            'titleId'    => 5,
            'connection' => 'plex_main',
            'wish'       => 'order:tmdbAiring',
            'server'     => 'Plex Main',
        ]);

        self::assertSame(
            '<p class="pm-reach__why" hx-get="/partials/title/5/set-episode-order/would-show?connection=plex_main&amp;wish=order%3AtmdbAiring&amp;server=Plex%20Main" hx-trigger="order-list-read-5-plex_main from:body" hx-target="this" hx-swap="outerHTML" data-live-morph>'
            . 'Plex would show each file that matches this order at its own episode number.</p>',
            trim($html),
        );
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG items 1 and 2: a media server that shows files of a series
     * wrong says so in its panel of an open card and in its own column of the season table, on the
     * row of the order it uses, open or closed, and each is a button that opens the dialog of the
     * files that server shows wrong over the page, which changes nothing. It no longer
     * leaves the page for Media Server Matching, which showed an episode number and nothing to do
     * and lost the person's place. Each server that shows files wrong gets a cell of its own, Plex,
     * Jellyfin, and Emby alike, which puts each count on a line of its own, and the callout under the
     * title repeats none of them.
     */
    public function testAServerThatShowsFilesWrongOpensTheDialogOfThoseFilesInPlace(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $servers = [new EpisodeServerShows(4, 'Plex Main', 'plex', 10, 1, 0, true, 'Plex'), new EpisodeServerShows(6, 'Jellyfin Den', 'jellyfin', 10, 2, 1, false, 'Jellyfin')];
        $users = [
            (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in TMDB Seasons.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0], true, connectionKey: 'plex_main'),
            (new EpisodeOrderUser('jellyfin', 'Jellyfin Den', 'Jellyfin Den shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 6, 'Jellyfin', [0], true, connectionKey: 'jellyfin_den'),
        ];
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], 'Plex: TMDB Seasons', '', '', true, null, servers: $servers, tmdbService: 'themoviedb', usedBy: $users);
        $card = static fn(string $order): string => str_replace('&nbsp;', ' ', (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => $order]));
        $button = static fn(string $connection, string $type, string $text, string $mark = ''): string => '<button type="button" id="server-shows-cell-5-' . $connection . '" class="btn btn--link btn--inline" hx-get="/partials/title/5/server-shows-wrong?connection=' . $connection . '" hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="Shows the files ' . $type . ' shows wrong, and what puts them right."' . $mark . '><span class="pm-reach__wrong">' . $text . '</span></button>';
        $plexCell = '<td class="pm-seasons__plex">' . self::following(5, 'plex_main', $button('plex_main', 'Plex', "1\u{a0}wrong", ' data-server-shows')) . '</td>';
        $jellyfinCell = '<td class="pm-seasons__plex">' . self::following(5, 'jellyfin_den', $button('jellyfin_den', 'Jellyfin', "2\u{a0}wrong<br>1\u{a0}not\u{a0}matched", ' data-server-shows')) . '</td>';

        $open = $card('themoviedb|alternate:g1');
        self::assertStringNotContainsString('pm-reach__fact', $open, 'No panel repeats the count the table shows (m507a item 4).');
        self::assertStringContainsString('Plex Main shows this series in this order.', $open);
        self::assertMatchesRegularExpression('~<div class="pm-reach__state">\s*<span class="badge[^"]*"[^>]*><i class="fa-solid fa-list-ol[^"]*" aria-hidden="true"></i>\s*Set</span>~', $open, 'Round 2 item 9: the order is set on Plex, so its panel\'s chip says Set with an episode order\'s icon, and no count.');
        self::assertStringNotContainsString('as the wrong episode.', $open, 'The panel repeats no count the table shows, in its sentence either.');
        self::assertMatchesRegularExpression('~data-season-name="TMDB Seasons">.*?' . preg_quote($plexCell . "\n", '~') . '\s*' . preg_quote($jellyfinCell, '~') . '~s', $open, 'Each server says what it shows in its own column, on the row of the order it uses.');
        $closed = $card('');
        self::assertStringNotContainsString('pm-reach__fact', $closed, 'A closed card has no panels.');
        self::assertStringContainsString($plexCell, $closed, 'A closed card shows each server\'s count in its table.');
        self::assertStringContainsString($jellyfinCell, $closed);
        self::assertStringNotContainsString('data-card-wrong', $open . $closed, 'The callout under the title repeats no count the table shows.');
        self::assertStringNotContainsString('data-card-reason', $closed, 'A card with nothing the table cannot show has no callout.');
        self::assertStringNotContainsString('/metadata-matches/servers', $open . $closed, 'Nothing on the card leaves the page for Media Server Matching.');
    }

    /**
     * A media server whose order has no row in the season table, such as a Plex server whose order
     * Tabularr has not counted, has no cell to say what it shows, so its line stays in the callout
     * under the card's title as a button that opens the dialog of the files it shows wrong, while a server whose order
     * has a row says its count in its own column and nothing in the callout.
     */
    public function testAServerWhoseOrderHasNoRowKeepsItsLineInTheCallout(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $servers = [new EpisodeServerShows(4, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex'), new EpisodeServerShows(6, 'Jellyfin Den', 'jellyfin', 10, 2, 0, false, 'Jellyfin')];
        $users = [
            (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in an order this table has no row for.', null))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0], true, connectionKey: 'plex_main'),
            (new EpisodeOrderUser('jellyfin', 'Jellyfin Den', 'Jellyfin Den shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 6, 'Jellyfin', [0], true, connectionKey: 'jellyfin_den'),
        ];
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], 'Plex: TMDB Seasons', '', '', true, null, servers: $servers, tmdbService: 'themoviedb', usedBy: $users);
        $button = static fn(string $connection, string $type, string $text, string $mark = ''): string => '<button type="button" id="server-shows-cell-5-' . $connection . '" class="btn btn--link btn--inline" hx-get="/partials/title/5/server-shows-wrong?connection=' . $connection . '" hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="Shows the files ' . $type . ' shows wrong, and what puts them right."' . $mark . '><span class="pm-reach__wrong">' . $text . '</span></button>';

        $html = str_replace('&nbsp;', ' ', (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => '']));

        preg_match('~data-card-reason>(.*?)</div>~s', $html, $reason);
        self::assertStringContainsString('<span data-card-wrong>' . str_replace(' id="server-shows-cell-5-plex_main"', '', $button('plex_main', 'Plex', 'Plex Main shows 3 files as the wrong episode')) . '</span>.', $reason[1] ?? '', 'The server the table has no cell for keeps its line in the callout.');
        self::assertSame(1, substr_count($html, 'data-card-wrong'), 'Only that server has a line in the callout.');
        self::assertStringNotContainsString('Jellyfin Den shows', $reason[1] ?? '', 'The server with a cell says nothing in the callout.');
        self::assertStringContainsString('<td class="pm-seasons__plex">' . self::following(5, 'jellyfin_den', $button('jellyfin_den', 'Jellyfin', "2\u{a0}wrong", ' data-server-shows')) . '</td>', $html, 'The server with a cell says its count in its column.');
        self::assertStringNotContainsString("3\u{a0}wrong", $html, 'The server without a row has no cell.');
    }

    /**
     * A card whose only finding is an order that has every file at its number, which every media
     * server shows right, has no callout under its title, because the season table shows that order
     * by its count and its Closest tag and each server's column says All right.
     */
    public function testACardWhoseOrderFitsAndWhoseServersShowEveryFileRightHasNoCallout(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $users = [
            new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by it.', 0),
            (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in TMDB Seasons.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0], true, connectionKey: 'plex_main'),
        ];
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Fits, [1 => 2], [$line], 'Plex: TMDB Seasons', '', '', true, null, servers: [new EpisodeServerShows(4, 'Plex Main', 'plex', 2, 0, 0, true, 'Plex')], tmdbService: 'themoviedb', usedBy: $users);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => '']);

        self::assertStringNotContainsString('data-card-reason', $html, 'Nothing is left for a callout to say.');
        self::assertStringNotContainsString('files at the same episode number,', str_replace('&nbsp;', ' ', $html), 'No sentence repeats what the table shows.');
        self::assertStringContainsString('<td class="pm-seasons__fit is-all">2 of 2</td>', $html, 'The table shows the order that has every file at its number.');
        self::assertStringContainsString("<td class=\"pm-seasons__plex\">All\u{a0}correct</td>", $html, 'The server\'s column says it shows every file right.');
    }

    /**
     * m498b item 3: the In Plex cell of the TVDB order Plex shows the series in said All right and
     * nothing more, while the other TVDB rows said No longer updated, so the one row where it
     * matters carried no reminder. The cell says both, each on a line of its own, with the tooltip
     * that says since when and why.
     */
    public function testTheInPlexCellOfTheTvdbOrderPlexShowsSaysAllRightAndNoLongerUpdated(): void
    {
        $tvdb = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $other = new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED);
        $users = [(new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in TVDB Aired.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0, 1], true, connectionKey: 'plex_main')];
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Fits, [1 => 2], [$tvdb, $other], 'Plex: TVDB Aired', '', '', true, null, servers: [new EpisodeServerShows(4, 'Plex Main', 'plex', 2, 0, 0, true, 'Plex')], tmdbService: 'themoviedb', usedBy: $users);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => '']);
        $tip = ViewEscape::escape(EpisodeOrderLine::tvdbInPlexTooltip(new DateFormatter()));

        self::assertStringContainsString("<td class=\"pm-seasons__plex\">All\u{a0}correct<br><span data-tooltip=\"{$tip}\">Not updated</span></td>", $html, 'The order Plex shows says both.');
        self::assertStringContainsString("<td class=\"pm-seasons__plex\" data-tooltip=\"{$tip}\">Not updated</td>", $html, 'Another TVDB order keeps its words.');
    }

    /**
     * While Plex is still applying the TVDB order it shows the series in, the
     * In Plex cell of that order says Updating alone, because Not updated under the busy icon read as
     * though the change had stalled. Another TVDB order's cell keeps Not updated and its tooltip.
     */
    public function testTheInPlexCellOfTheTvdbOrderPlexIsStillApplyingSaysUpdatingAlone(): void
    {
        $tvdb = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $other = new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED);
        $users = [(new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in TVDB Aired.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0, 1], true, connectionKey: 'plex_main')];
        $shows = new EpisodeServerShows(4, 'Plex Main', 'plex', 2, 0, 0, true, 'Plex', applyingAt: 'at 10:58 AM');
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Fits, [1 => 2], [$tvdb, $other], 'Plex: TVDB Aired', '', '', true, null, servers: [$shows], tmdbService: 'themoviedb', usedBy: $users);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => '']);
        $tip = ViewEscape::escape(EpisodeOrderLine::tvdbInPlexTooltip(new DateFormatter()));

        self::assertMatchesRegularExpression('#<td class="pm-seasons__plex">(?:(?!</td>).)*Updating</button></span></td>#s', $html, 'The order Plex is applying says Updating and nothing after it.');
        self::assertSame(1, substr_count($html, ">Not updated<"), 'Only the other TVDB order says Not updated.');
        self::assertStringContainsString("<td class=\"pm-seasons__plex\" data-tooltip=\"{$tip}\">Not updated</td>", $html, 'Another TVDB order keeps its words.');
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG m446g: under its title every card says why the series is in
     * its group in the info callout the app uses for notes, through its component, before the season
     * table: what keeps the closest order from fitting, by kind, on a No Match card, and that TVDB
     * lists a series in a random order where it does. A Wrong Order card whose order fits says
     * nothing of it in a callout, because its table shows the order by its count and its Closest tag
     * and Tabularr's icon on the row of the order it uses. The card says each thing once, so no other
     * line repeats it.
     */
    public function testEveryCardSaysWhyTheSeriesIsInItsGroupInAnInfoCallout(): void
    {
        $render = static fn(EpisodeOrderReviewRow $row, string $order = ''): string => str_replace('&nbsp;', ' ', (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => $order]));
        $callout = '<div class="callout callout--info callout--sm" data-card-reason>';
        $closest = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 10], new EpisodeOrderScore(2, 5, 2, 1, null), true, best: true);
        $noMatch = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Needs, [1 => 10], [$closest], '', '', '', true, null, tmdbService: 'themoviedb');

        $html = $render($noMatch);
        self::assertStringContainsString($callout, $html);
        self::assertStringContainsString('No order has every episode at the same episode number. In the closest, <span class="order-name">TVDB Aired</span>, 5 episodes are at another number, 2 are to review, and 1 is not in this order.', $html);
        self::assertLessThan(strpos($html, 'class="pm-seasons-box"'), strpos($html, 'data-card-reason'), 'The callout stands under the title, before the season table.');
        self::assertStringContainsString($callout, $render($noMatch, 'thetvdb|aired:'), 'A card open on an order keeps it.');

        $fits = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 10], new EpisodeOrderScore(10, 0, 0, 0, null), false, best: true);
        $tabularr = new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by it.', 1);
        $found = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 10], [$fits, $closest], '', '', '', true, null, tmdbService: 'themoviedb', usedBy: [$tabularr]);
        $html = $render($found);
        self::assertStringNotContainsString('has all 10 files at the same episode number', $html, 'No sentence says what the table shows.');
        self::assertStringNotContainsString('data-card-reason', $html, 'A Wrong Order card with nothing else to say has no callout.');
        self::assertMatchesRegularExpression('~data-season-name="TMDB Aired">.*?<small[^>]*>Closest</small>.*?<td class="pm-seasons__fit is-all">10 of 10</td>~s', $html, 'The table shows the order that fits by its count and its Closest tag.');
        self::assertMatchesRegularExpression('~data-season-name="TVDB Aired">.*?pm-users__logo--tabularr~s', $html, 'Tabularr\'s icon stands on the row of the order it uses.');

        $random = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 10], new EpisodeOrderScore(10, 0, 0, 0, null, 10), true, best: true);
        $randomized = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Needs, [1 => 10], [$random], '', '', '', true, null, orderRandomized: true, tmdbService: 'themoviedb', tvdbByNumberAlone: 10);
        $html = $render($randomized);
        self::assertStringContainsString('TVDB lists this series in a random order, so Tabularr is not sure of the episode of a file in TVDB&#039;s orders when only its episode number matches. All 10 episodes are to review in <span class="order-name">TVDB Aired</span>.', $html);
        self::assertStringNotContainsString('TVDB marks the episode order of this series as randomized', $html, 'The card says it once.');
    }

    /**
     * Every card of a view carries the view's group, whatever group its own series is in now, so a
     * card drawn again later says where its series moved from that view. The list itself says no
     * move, because the stored grouping it is drawn from places each series.
     */
    public function testEveryCardOfAViewCarriesTheViewsGroup(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, best: true);
        $fits = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Fits, [1 => 2], [$line], '', '', '', true, null, tmdbService: 'themoviedb');
        $found = new EpisodeOrderReviewRow(6, 'Moon Harbor', 2024, '/tv/Moon Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], '', '', '', true, null, tmdbService: 'themoviedb');

        $html = str_replace('&nbsp;', ' ', $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS), [$fits, $found], ['switch' => 2]));

        self::assertSame(2, substr_count($html, '&quot;view_group&quot;:&quot;switch&quot;'), 'The second card carries the view\'s group too.');
        self::assertStringNotContainsString('data-card-moved', $html);
    }

    /** A card whose media servers show every file right gives no reason beside its facts. */
    public function testACardWhoseServersShowEveryFileRightGivesNoReason(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $user = (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in TMDB Seasons.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0], true, connectionKey: 'plex_main');
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Fits, [1 => 2], [$line], '', '', '', true, null, servers: [new EpisodeServerShows(4, 'Plex Main', 'plex', 2, 0, 0, true, 'Plex')], tmdbService: 'themoviedb', usedBy: [$user]);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => 'themoviedb|alternate:g1']);

        self::assertStringNotContainsString('data-card-wrong', $html);
        self::assertStringNotContainsString('Plex Main shows all 2 files as the right episode.', $html, 'The table\'s cell says All correct, and no panel repeats it.');
    }

    /**
     * A server that shows the series in the card's order and shows files wrong in it is never Done:
     * its panel says In use in a gray badge and that the server shows the series in this order, with
     * no Check badge and no refresh note, because the table's cell counts the files shown wrong.
     */
    public function testAServerThatShowsFilesWrongInTheCardsOrderSaysInUse(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $plex = new EpisodeServerShows(4, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex');
        $user = (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in TMDB Seasons.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0], true);
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Fits, [1 => 2], [$line], '', '', '', true, null, servers: [$plex], tmdbService: 'themoviedb', usedBy: [$user]);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => 'themoviedb|alternate:g1']);

        self::assertDoesNotMatchRegularExpression("~<span class=\"badge[^\"]*\"[^>]*>3\u{a0}wrong</span>~", $html, 'The panel shows no badge with the count the cell shows.');
        self::assertStringNotContainsString('>In use<', $html, 'Nor does it say In use beside the count.');
        self::assertStringContainsString('Plex Main shows this series in this order.', $html);
        self::assertStringNotContainsString('It shows 3 files', $html);
        self::assertStringNotContainsString('Check in Plex', $html);
        self::assertStringNotContainsString('Refresh Metadata', $html);
        self::assertStringNotContainsString('>Done<', $html);
    }

    /**
     * An order's own name in a card's table stands in its own isolating element apart from its
     * provider's, because the element takes the name's direction, and the stylesheet ends the name
     * in an ellipsis inside it. A long right-to-left name, such as a TMDB group named in Hebrew,
     * then loses its last words rather than its first, which a cut at the end of the whole line
     * would take away.
     */
    public function testAnOrdersOwnNameStandsApartFromItsProviderSoALongRightToLeftNameKeepsItsStart(): void
    {
        $hebrew = 'סדר הצפייה המומלץ לפי תאריכי השידור המקוריים ביפן ובארצות הברית';
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', $hebrew, 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], '', '', '', true, null, tmdbService: 'themoviedb', tmdbId: '7');

        $html = $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS), [$row], ['switch' => 1]);

        self::assertStringContainsString('<span class="pm-seasons__pick-name"><span class="logo pm-seasons__mark" data-logo="tmdb" aria-hidden="true"></span>TMDB <bdi>' . $hebrew . '</bdi></span>', $html, 'TMDB\'s mark stands before the name, inside the button.');
        self::assertStringContainsString('data-tooltip="Shows what TMDB ' . $hebrew . ' would do"', $html, 'A name cut with an ellipsis is whole in its tooltip.');
        self::assertMatchesRegularExpression('~<span class="pm-seasons__name-line">\s*<button[^>]*pm-seasons__pick--card[^>]*>.*?</button>\s*<small[^>]*>Closest</small> <small class="pm-seasons__tag" data-season-tag></small></span>~s', $html, 'The name and its tags stand on one line together.');
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/provider-match.css');
        self::assertMatchesRegularExpression('/\.pm-seasons__pick-name > bdi \{[^}]*text-overflow: ellipsis;/', $css, 'The own name ends in an ellipsis in its own direction.');
    }

    /**
     * An order's name, a server's name, and a series' name holding every character HTML gives a
     * meaning to, a backtick, right-to-left text, and 300 characters are each escaped exactly once
     * wherever the open card shows them: in the table, the finding, the panel heading, the panels,
     * and the buttons' tooltips and confirms.
     */
    public function testAnOpenCardEscapesEveryNameExactlyOnce(): void
    {
        $odd = '<b>&"\'`' . "\u{202E}" . 'שם' . str_repeat('x', 288);
        $escaped = htmlspecialchars($odd, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', $odd, 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $tvdb = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], null, true);
        $plex = new EpisodeServerShows(4, $odd, 'plex', 2, 0, 0, true, 'Plex');
        $row = new EpisodeOrderReviewRow(5, $odd, 2024, '/tv/' . $odd, 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line, $tvdb], '', '', '', true, null, servers: [$plex], tmdbService: 'themoviedb', tmdbId: '7');

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', [
            'row' => $row,
            'done' => null,
            'cardOrder' => 'themoviedb|alternate:g1',
        ]);

        self::assertStringContainsString('data-card-panels', $html, 'probe: the card is open');
        self::assertStringNotContainsString('<b>', $html, 'No name is left unescaped.');
        self::assertStringNotContainsString('&amp;amp;', $html, 'No name is escaped twice.');
        self::assertStringNotContainsString('&amp;lt;', $html, 'No name is escaped twice.');
        self::assertStringNotContainsString('&amp;quot;', $html, 'No name is escaped twice.');
        self::assertStringNotContainsString('&amp;#039;', $html, 'No name is escaped twice.');
        self::assertStringContainsString($escaped, $html, 'The whole name is kept.');
        $texts = (string) preg_replace('/<[^>]*>/', '', $html);
        self::assertStringNotContainsString('<', html_entity_decode((string) preg_replace('/' . preg_quote($escaped, '/') . '/', '', $texts), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'No other text holds a bracket once the names are taken out.');
    }

    /**
     * A series no Plex server shows has no In Plex column, and its heading of the fit column wraps
     * rather than run into Specials, which stands next to it without In Plex.
     */
    public function testASeriesNoPlexShowsHasNoInPlexColumn(): void
    {
        $seasons = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$seasons], '', '', '', true, null, tmdbService: 'themoviedb', tmdbId: '7');

        $html = $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS), [$row], ['switch' => 1]);

        self::assertStringNotContainsString('pm-seasons__plex', $html);
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/provider-match.css');
        self::assertMatchesRegularExpression('/\.pm-seasons th\.pm-seasons__fit \{[^}]*white-space: normal;/', $css);
    }

    /**
     * A series Plex holds whose only orders are TVDB's, because it has no TMDB match, still has the
     * In Plex column, which says whether Plex offers TVDB's order, as it does beside In Jellyfin and
     * In Emby, rather than leave Plex out of the table while its icon stands under Used By.
     */
    public function testASeriesPlexHoldsWithOnlyTvdbOrdersHasTheInPlexColumn(): void
    {
        $tvdb = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 6], new EpisodeOrderScore(6, 0, 0, 0, null), true, EpisodeOrderLine::OFFERED, best: true);
        $plex = new EpisodeServerShows(4, 'Plex Main', 'plex', 6, 0, 0, true, 'Plex');
        $row = new EpisodeOrderReviewRow(5, 'Towa no Quon', 2011, '/tv/Towa no Quon', 'ended', EpisodeOrderGroup::NotMatched, [1 => 6], [$tvdb], 'Plex: the library\'s default order', '', '', true, null, servers: [$plex], tmdbService: 'themoviedb');

        $html = $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::NotMatched->value, providers: self::PROVIDERS), [$row], ['unmatched' => 1]);

        self::assertStringContainsString('<th scope="col" class="pm-seasons__plex">In Plex</th>', $html);
        self::assertMatchesRegularExpression('/<td class="pm-seasons__plex" data-tooltip="Plex still offers this order but has gotten no new data from TVDB since [^"]*">Not updated<\/td>/', $html);
    }

    /**
     * OWNER-ORDER-CARD-ONE-ORDER: a card of Episode Matching opens closed in the list. Each order's
     * name is a button that opens the card on it, with no menu and no tip, no row is washed or
     * bold, and the card shows its finding in its table, where the order that fits has all its files,
     * rather than in a sentence, and the page's tip says that a click on a name shows what the order
     * would do.
     */
    public function testAnEpisodeMatchingCardOpensClosedWithItsFinding(): void
    {
        $seasons = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $tvdb = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], null, true);
        $plex = new EpisodeServerShows(4, 'Plex Main', 'plex', 2, 0, 0, true, 'Plex');
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$seasons, $tvdb], 'Plex: the library\'s default order', '', '', true, null, servers: [$plex], tmdbService: 'themoviedb', tmdbId: '7');

        $html = $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS), [$row], ['switch' => 1]);

        self::assertStringContainsString('<button type="button" class="pm-seasons__label pm-seasons__pick pm-seasons__pick--card" aria-pressed="false" hx-get="/partials/title/5/episode-order-card" hx-vals="{&quot;card_order&quot;:&quot;themoviedb|alternate:g1&quot;}"', $html, 'An order\'s name opens the card on it.');
        self::assertStringContainsString('data-card-order-pick="themoviedb|alternate:g1"', $html, 'The wash follows the click at once, and the click sends the order its wash shows.');
        self::assertStringNotContainsString('role="menu"', $html);
        self::assertStringContainsString('data-help-tip="review-matches.order-names"', $html, 'A tip a person can close for good says what a click on a name does.');
        self::assertLessThan(strpos($html, 'data-episode-card'), strpos($html, 'pm-order-tip'), 'The tip stands before the first card.');
        self::assertStringNotContainsString('is-card-order', $html, 'A card in the list opens closed.');
        self::assertStringNotContainsString('is-used', $html, 'No row is bold.');
        self::assertStringContainsString('<td class="pm-seasons__fit is-all">2 of 2</td>', $html, 'The table says how many files each order holds at their own numbers.');
        self::assertStringContainsString('<td class="pm-seasons__plex">Offered</td>', $html);
        self::assertStringNotContainsString('files at the same episode number,', str_replace('&nbsp;', ' ', $html), 'No sentence repeats the finding the table shows.');
        self::assertStringNotContainsString('data-card-reason', $html, 'A card with nothing the table cannot show has no callout.');
        self::assertSame(1, substr_count($html, 'Click an order&#039;s name on a card to see what it would do in Tabularr, Plex, your files, TMDB, and TVDB.'), 'Only the tip says it, naming the server that holds the series and the providers of its orders, and no line under the table.');
        self::assertStringNotContainsString('pm-finding', $html, 'No line under the table states the finding.');
        self::assertStringNotContainsString('data-card-panels', $html);
        self::assertStringContainsString('<span class="pm-seasons__label"><bdi>On Disk</bdi></span>', $html, 'On Disk is no order to choose.');
        self::assertStringNotContainsString('pm-season-marks', $html, 'The card draws no chips under its header, because its table shows what they said.');
        self::assertStringNotContainsString('class="pm-badges"', $html);
        self::assertStringNotContainsString('What Each Media Server Shows', $html, 'Nothing about the series stands outside the panels.');
        self::assertStringNotContainsString('while Plex still shows every file', $html, 'The reason to switch now stands in the Plex panel.');
        self::assertStringContainsString('<tr class="pm-seasons__disk"', $html, 'On Disk is the row every order is compared to.');
    }

    /**
     * REVIEW-SET-ORDER-WAIT-AND-WALK-ONCE 2, the chosen pick: the tip stands once, before the first
     * card, rather than before the table of each of a page's 25 cards, and names the places the
     * orders of the page's cards reach: Tabularr, the media servers that hold one of them, the
     * files, and the providers of their orders, so a page on which no Plex holds a series never
     * reads of Plex.
     */
    public function testThePageSaysOnceBeforeTheFirstCardWhatAClickOnAnOrderShows(): void
    {
        $aired = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, best: true);
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Jellyfin', 'Jellyfin shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin');
        $onJellyfin = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$aired], '', '', '', true, null, servers: [new EpisodeServerShows(7, 'Jellyfin', 'jellyfin', 2, 0, 0, false, 'Jellyfin')], tmdbService: 'themoviedb', tmdbId: '7', usedBy: [$jellyfin]);
        $onNone = new EpisodeOrderReviewRow(6, 'Moon Harbor', 2024, '/tv/Moon Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$aired], '', '', '', true, null, tmdbService: 'themoviedb', tmdbId: '8');

        $html = $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS), [$onJellyfin, $onNone], ['switch' => 2]);

        self::assertSame(1, substr_count($html, 'pm-order-tip'), 'One tip stands on the page.');
        self::assertSame(1, substr_count($html, 'Click an order&#039;s name on a card to see what it would do in Tabularr, Jellyfin, your files, and TMDB.'));
        self::assertLessThan(strpos($html, 'data-episode-card'), strpos($html, 'pm-order-tip'), 'The tip stands before the first card.');
        self::assertStringNotContainsString('in Tabularr, Plex', $html, 'No line names Plex when no Plex holds a series of the page.');
    }

    /**
     * An Episode Matching card names its series, so a run of Set Episode Order in Plex that set the
     * series, and a Hide made in another tab, find the card in every open tab, and carries the
     * order it is open on, which a closed card names as ''.
     */
    public function testAnEpisodeMatchingCardNamesItsSeriesForTheOtherTabs(): void
    {
        $line = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], null, true);
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], '', '', '', true, null, tmdbService: 'themoviedb', tmdbId: '7');

        $html = $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS), [$row], ['switch' => 1]);

        self::assertStringContainsString('<article id="episode-card-5" class="card card--sm pm-row pm-row--episodes" data-live-morph data-match-target data-match-title="5" data-episode-card hx-vals="{&quot;card_order&quot;:&quot;&quot;,&quot;view_group&quot;:&quot;switch&quot;}">', $html);
    }

    /**
     * The TMDB and TVDB links of an Episode Matching row name their IDs to a screen reader, and the
     * line shows each ID with its number and its copy button, as the other rows of the page do.
     */
    public function testAnEpisodeMatchingRowsSiteLinksNameTheirIds(): void
    {
        $line = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], null, true);
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], '', '', 'https://www.themoviedb.org/tv/7', true, null, tmdbService: 'themoviedb', tmdbId: '7', tvdbUrl: 'https://thetvdb.com/dereferrer/series/312964', tvdbId: '312964');

        $html = $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS), [$row], ['switch' => 1]);

        self::assertStringContainsString('<a class="pm-link" href="https://www.themoviedb.org/tv/7" target="_blank" rel="noreferrer noopener" aria-label="Open TMDB 7" data-tooltip="Opens TMDB 7 in a new tab">TMDB</a>', $html);
        self::assertStringContainsString('<a class="pm-link" href="https://thetvdb.com/dereferrer/series/312964" target="_blank" rel="noreferrer noopener" aria-label="Open TVDB 312964" data-tooltip="Opens TVDB 312964 in a new tab">TVDB</a>', $html);
        self::assertStringContainsString('data-tooltip="Opens TMDB 7 in a new tab">TMDB</a> 7</span>', $html);
        self::assertStringContainsString('data-tooltip="Opens TVDB 312964 in a new tab">TVDB</a> 312964</span>', $html);
        self::assertStringContainsString('data-copy-text="312964"', $html);
    }

    /**
     * Tabularr's icon stands on the row of the TMDB order Tabularr uses, whose tooltip says where
     * the order came from, the row is not bold, and the facts under the folder leave out what the
     * table shows.
     */
    public function testTheOrderTabularrUsesHasItsIconAndSaysWhereItCameFrom(): void
    {
        $seasons = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), true, EpisodeOrderLine::OFFERED, true);
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$seasons], 'Plex: the library\'s default order', '', '', true, null, tmdbService: 'themoviedb', managedBy: 'Sonarr', orderSource: 'matches Sonarr', usedBy: [new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by TMDB Seasons (matches Sonarr).', 0)]);

        $html = $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS), [$row], ['switch' => 1]);

        self::assertMatchesRegularExpression('~<tr data-season-row="best"[^>]*>.*?<small data-tooltip="The order of TMDB or TVDB with the most episodes at the same episode number\. Of orders with as many, Closest is the one Tabularr or the media manager already uses, and then one that every media server holding the series can show\.">Closest</small> <small class="pm-seasons__tag" data-season-tag></small></span>\s*</th>\s*<td class="pm-seasons__users"><span class="pm-users"><span class="pm-users__app" data-tooltip="Tabularr numbers this series by TMDB Seasons \(matches Sonarr\).">~s', $html);
        self::assertSame(1, preg_match('~<p class="pm-row-facts">(.*?)</p>~s', $html, $facts));
        self::assertStringNotContainsString('Plex:', $facts[1] ?? '');
        self::assertStringNotContainsString('manages it', $facts[1] ?? '');
        self::assertStringNotContainsString('Tabularr:', $facts[1] ?? '');
    }

    /**
     * OWNER-USED-BY-NO-BLANK-SLOTS: a row lists its apps side by side in the order Tabularr, the
     * media manager, then the media servers, and the table tells Used By how many icons its widest
     * row holds, so the column is wide enough for every app on one order and no row's icons reach
     * the next column.
     */
    public function testUsedByIsAsWideAsTheRowWithTheMostApps(): void
    {
        $seasons = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), true, EpisodeOrderLine::OFFERED, true);
        $aired = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(1, 1, 0, 0, null), false, EpisodeOrderLine::OFFERED);
        $users = [];
        foreach ([[EpisodeOrderUser::TABULARR, 'Tabularr'], ['sonarr', 'Sonarr'], ['plex', 'Plex'], ['jellyfin', 'Jellyfin'], ['emby', 'Emby']] as [$logo, $name]) {
            $users[] = new EpisodeOrderUser($logo, $name, $name . ' uses TMDB Seasons.', 0);
        }
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$seasons, $aired], 'Plex: the library\'s default order', '', '', true, null, tmdbService: 'themoviedb', usedBy: $users);

        $html = $this->renderOrders(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS), [$row], ['switch' => 1]);

        self::assertStringContainsString('<table class="pm-seasons pm-seasons--orders" style="--pm-users-icons: 5">', $html);
        self::assertSame(1, preg_match('~<tr data-season-row="best"[^>]*>.*?<td class="pm-seasons__users">(.*?)</td>~s', $html, $cell));
        self::assertSame(['Tabularr', 'Sonarr', 'Plex', 'Jellyfin', 'Emby'], preg_match_all('~data-tooltip="(\w+) uses TMDB Seasons\."~', $cell[1] ?? '', $names) > 0 ? $names[1] : []);
        self::assertMatchesRegularExpression('~<tr data-season-row="tmdb"[^>]*>.*?<td class="pm-seasons__users"><span class="pm-users"></span></td>~s', $html, 'A row no app uses keeps no place for the apps.');
    }

    /**
     * The count beside a view's name is the whole view's, whatever kind or search narrows the
     * rows, and the empty state of Media Server Matching names the page that turns its kinds on.
     */
    public function testEpisodesOnServersCountsItsWholeViewAndNamesWhereItsKindsAreTurnedOn(): void
    {
        $view = static fn(ReviewMatchesQuery $query, array $groups, int $total): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => [], 'groups' => $groups, 'series' => '', 'total' => $total, 'page' => 1, 'pages' => 1, 'label' => 'No Match', 'error' => ''],
            'query' => $query,
        ]);

        $narrowed = $view(new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, group: 'needs', providers: self::PROVIDERS, search: 'star'), ['switch' => 346, 'needs' => 254], 3);
        $off = $view(new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, providers: self::PROVIDERS), [], 0);

        self::assertStringContainsString('No Match <span class="pm-view-count" id="review-matches-total">600</span>', $narrowed);
        self::assertStringContainsString('Shows Another Episode and Not Matched are turned off.', $off);
        self::assertStringContainsString("Turn one on in the Title Matching section of Settings\u{00A0}→\u{00A0}Metadata to list its series here.", $off);
        self::assertStringNotContainsString("Settings\u{00A0}→\u{00A0}Connections", $off);
    }

    /**
     * The heading of Episode: No Match and of Media Server: No Match fetches its page again when a
     * decision or a scan changes the counts, as the Matches list does, and takes from it only the
     * heading with its count and the switch between the halves with theirs, never the cards.
     */
    public function testTheNoMatchHeadingsFollowTheCountEventsWithTheSwitchOfTheHalves(): void
    {
        $view = static fn(ReviewMatchesQuery $query): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'chosen' => [], 'wrong' => [], 'groups' => ['switch' => 2, 'needs' => 1], 'series' => '', 'total' => 0, 'page' => 1, 'pages' => 1, 'label' => 'No Match', 'error' => ''],
            'query' => $query,
        ]);

        foreach ([new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, providers: self::PROVIDERS), new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS)] as $query) {
            $html = $view($query);
            self::assertSame(1, preg_match('~<div class="pm-view-head" id="review-matches-head"[^>]*>~', $html, $island), $query->view);
            $head = $island[0] ?? '';
            self::assertStringContainsString('hx-get="' . htmlspecialchars($query->refreshUrl(), ENT_QUOTES) . '"', $head, $query->view);
            self::assertStringContainsString('provider-matches-changed from:body', $head, $query->view);
            self::assertStringContainsString('scan-state-changed from:body', $head, $query->view);
            self::assertStringContainsString('hx-select="#review-matches-head" hx-select-oob="#review-matches-found,#review-matches-groups,#review-matches-kinds,#review-matches-pager"', $head, 'Only the heading, the switch of the halves, and the pager are taken, never the cards.');
        }
    }

    /**
     * Hidden lists the files a person hid on Media Server Matching under its Files switch, each
     * with Unhide, and names the list it shows, Hidden Files or Hidden Titles, with that list's own
     * count. Each file's row names the episode the file holds over the file's name, which stays on
     * one line, cut in the middle so its end shows, with its whole name in the tooltip, and the
     * series' heading has no Hide All, because its files are hidden already.
     */
    public function testHiddenListsTheHiddenFilesWithUnhideAndCountsThemWithTheTitles(): void
    {
        $name = 'Star Harbor - S01E02 - Salt and Copper [WEBDL-1080p][EAC3 5.1][x264]-GROUP.mkv';
        $file = new ShownEpisodeRow(41, 5, 'Star Harbor', 2024, 'plex', 'Plex Main', 4, '7', '702', ShownEpisodeKind::Unmatched, 1, 2, 'Salt and Copper', '', null, '2026-11-24 12:00:00', $name);
        $view = static fn(ReviewMatchesQuery $query, array $wrong): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => $wrong, 'groups' => ['titles' => 0, 'files' => 3], 'whole' => 3, 'series' => '', 'total' => count($wrong), 'page' => 1, 'pages' => 1, 'label' => 'Hidden', 'error' => ''],
            'query' => $query,
        ]);

        $files = $view(new ReviewMatchesQuery(ReviewMatchesQuery::HIDDEN, group: ReviewMatchesQuery::HIDDEN_FILES, providers: self::PROVIDERS), [['row' => $file, 'link' => '']]);
        $titles = $view(new ReviewMatchesQuery(ReviewMatchesQuery::HIDDEN, group: ReviewMatchesQuery::HIDDEN_TITLES, providers: self::PROVIDERS), []);

        self::assertStringContainsString('<h2 class="pm-view-name">Hidden Files <span class="pm-view-count" id="review-matches-total">3</span></h2>', $files);
        self::assertStringContainsString('<h2 class="pm-view-name">Hidden Titles <span class="pm-view-count" id="review-matches-total">0</span></h2>', $titles);
        self::assertStringContainsString('hx-post="/ui/wrong-episodes/41/unhide"', $files);
        self::assertStringNotContainsString('/ui/wrong-episodes/41/hide"', $files);
        self::assertStringNotContainsString('/wrong-episodes/hide"', $files, 'Hidden offers no Hide All.');
        self::assertStringContainsString('<span class="pm-wrong-holds" data-tooltip="Salt and Copper">Salt and Copper</span>', $files);
        self::assertStringContainsString('<span class="pm-wrong-file" data-tooltip="' . htmlspecialchars($name, ENT_QUOTES) . '">', $files);
        self::assertMatchesRegularExpression('~<span class="pm-wrong-file"[^>]*><span class="data-table__cut"><span class="data-table__cut-head">Star Harbor[^<]*</span><span class="data-table__cut-tail">[^<]*\]-GROUP\.mkv</span>~', $files, 'Two files of one episode differ near the end, as a release group does, so the name is cut in the middle and its end shows.');
        self::assertStringNotContainsString('Status</th>', $files, 'The kind is in the color of what the server shows, not in a column of badges.');
        self::assertMatchesRegularExpression('~<span class="pm-wrong-shows pm-wrong-shows--none" data-tooltip="Plex Main matches the file to no episode\. Found [^"]+\.">~', $files);
        self::assertStringContainsString('<table class="data-table data-table--inset data-table--fixed pm-wrong-table">', $files);
        self::assertStringNotContainsString('sure match', $files, 'The sentence over the table names no state.');
        self::assertStringNotContainsString('id="review-matches-kinds"', $files, 'Files have no kind of title.');
        self::assertMatchesRegularExpression('~aria-pressed="true"[^>]*>Files <span class="segmented-control__count">3</span>~', $files);
        self::assertStringContainsString('Choose Files above to list the 3 hidden files.', $titles);
    }

    /**
     * Emby names an episode it could not match after its file, so what the server shows would be
     * the file's whole name. When the name the server shows is the file's own name, the cell says
     * No episode, muted, and its hover says the server shows the file's name, and a name the server
     * gave of its own, such as Plex's "Episode 43", stays as it is, in the warning color, after the
     * server's logo.
     */
    public function testItShowsSaysWhenTheServerShowsTheFilesOwnName(): void
    {
        $name = 'Pokemon (1997) - S25E43 - [HDTV-1080p][8bit][x265][AAC 2.0] - The Road Most Traveled';
        $emby = new ShownEpisodeRow(41, 5, 'Pokemon', 1997, 'emby', 'Emby Main', 4, '7', '702', ShownEpisodeKind::Unmatched, 25, 43, 'The Road Most Traveled', $name, null, '2026-11-24 12:00:00', $name . '.mkv');
        $plex = new ShownEpisodeRow(42, 5, 'Pokemon', 1997, 'plex', 'Plex Main', 3, '7', '703', ShownEpisodeKind::Another, 25, 43, 'The Road Most Traveled', 'Episode 43', null, '2026-11-24 12:00:00', $name . '.mkv');
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => [['row' => $emby, 'link' => ''], ['row' => $plex, 'link' => '']], 'groups' => ['titles' => 0, 'files' => 2], 'whole' => 2, 'series' => '', 'total' => 2, 'page' => 1, 'pages' => 1, 'label' => 'Hidden', 'error' => ''],
            'query' => new ReviewMatchesQuery(ReviewMatchesQuery::HIDDEN, group: ReviewMatchesQuery::HIDDEN_FILES, providers: self::PROVIDERS),
        ]);

        self::assertMatchesRegularExpression('~<span class="pm-wrong-shows pm-wrong-shows--none" data-tooltip="' . preg_quote(htmlspecialchars("Emby shows the file's name rather than an episode. Found ", ENT_QUOTES), '~') . '[^"]*">\s*<span class="settings-mark[^"]*"[^>]*><span class="logo settings-mark__logo" data-logo="emby"[^>]*></span></span>\s*<span class="pm-wrong-shows__text">No episode</span>~', $html);
        self::assertMatchesRegularExpression('~<span class="pm-wrong-shows" data-tooltip="Plex Main shows Episode 43\. Found [^"]+\.">\s*<span class="settings-mark[^"]*"[^>]*><span class="logo settings-mark__logo" data-logo="plex"[^>]*></span></span>\s*<span class="pm-wrong-shows__text">Episode 43</span>~', $html);
    }

    /**
     * The table of Hidden Files names each series once, in a heading row over its files, with how
     * many hidden files of it the whole view holds, read across every page. A series whose files
     * the page's order parts has a heading over each run.
     */
    public function testEachSeriesHasAHeadingWithItsWholeCount(): void
    {
        $row = static fn(int $id, int $titleId, string $title, int $number): ShownEpisodeRow => new ShownEpisodeRow($id, $titleId, $title, 2020, 'plex', 'Plex', 3, '7', 'r' . $id, ShownEpisodeKind::Unmatched, 1, $number, 'Episode ' . $number, '', null, '2026-11-24 12:00:00', $title . ' S01E0' . $number . '.mkv');
        $wrong = [['row' => $row(1, 5, 'Harbor Lights', 1), 'link' => ''], ['row' => $row(2, 5, 'Harbor Lights', 2), 'link' => ''], ['row' => $row(3, 6, 'Cold Water', 1), 'link' => ''], ['row' => $row(4, 5, 'Harbor Lights', 3), 'link' => '']];
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => $wrong, 'seriesFiles' => [5 => 40, 6 => 1], 'groups' => ['titles' => 0, 'files' => 41], 'whole' => 41, 'series' => '', 'total' => 41, 'page' => 1, 'pages' => 2, 'label' => 'Hidden', 'error' => ''],
            'query' => new ReviewMatchesQuery(ReviewMatchesQuery::HIDDEN, group: ReviewMatchesQuery::HIDDEN_FILES, providers: self::PROVIDERS),
        ]);

        self::assertSame(3, substr_count($html, '<tr class="pm-wrong-head">'), 'Harbor Lights, Cold Water, then Harbor Lights again.');
        self::assertSame(2, substr_count($html, '><bdi>Harbor Lights (2020)</bdi></a>'));
        self::assertSame(2, substr_count($html, '<span class="pm-wrong-head__count">40 files</span>'), 'The count is the whole view\'s, not the page\'s run.');
        self::assertStringContainsString('<span class="pm-wrong-head__count">1 file</span>', $html);
        self::assertStringNotContainsString('/wrong-episodes/hide"', $html, 'The files are hidden already, so a heading has no Hide All.');
        self::assertStringContainsString('<code class="code-token code-token--clip"><span class="pm-wrong-code">S01E02</span></code>', $html);
        $table = substr($html, (int) strpos($html, '<table class="data-table data-table--inset data-table--fixed pm-wrong-table">'));
        self::assertStringNotContainsString(' title="', substr($table, 0, (int) strpos($table, '</table>')), 'Every hover in the table is the tooltip of Tabularr, never a title of the browser.');
    }

    /**
     * The view's params hold the address that draws its page again without moving the address bar,
     * and the page's own address, which `app/review-matches-refill` fetches and puts in the address
     * bar after a Hide, a Hide All, or an Unhide took rows off the page.
     */
    public function testTheParamsHoldTheAddressesThatDrawThePageAgainInPlace(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => [], 'seriesFiles' => [], 'groups' => ['switch' => 0, 'needs' => 41], 'series' => '', 'total' => 41, 'page' => 3, 'pages' => 3, 'label' => 'No Match', 'error' => ''],
            'query' => new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, page: 3, group: 'needs', providers: self::PROVIDERS),
        ]);

        self::assertMatchesRegularExpression('~<div id="review-matches-params" hidden data-refill-url="/partials/metadata-matches/refresh\?view=wrong[^"]*&amp;page=3[^"]*" data-page-url="/metadata-matches/[a-z-]+\?view=wrong[^"]*&amp;page=3~', $html);
    }

    /**
     * A view of Title Matching counts the whole view in its heading and each kind on its toggle, so a
     * Missing view that starts on the kind that needs its provider still says how many it holds,
     * and its empty state says where they are.
     */
    public function testATitlesViewCountsEachKindAndSaysWhereItsTitlesAre(): void
    {
        $query = new ReviewMatchesQuery('missing-thetvdb', providers: self::PROVIDERS, startTypes: ['missing-thetvdb' => 'series']);
        $html = $this->render($query, [], 0, 'Missing TVDB', ['movie' => 2738, 'series' => 0]);

        self::assertStringContainsString('<h2 class="pm-view-name">Missing TVDB <span class="pm-view-count" id="review-matches-total">2,738</span></h2>', $html);
        self::assertMatchesRegularExpression('~aria-pressed="false"\s+hx-get="[^"]*type=all"[^>]*>All <span class="segmented-control__count">2,738</span></button>~', $html);
        self::assertMatchesRegularExpression('~aria-pressed="false"\s+hx-get="[^"]*type=movie"[^>]*>Movies <span class="segmented-control__count">2,738</span></button>~', $html);
        self::assertMatchesRegularExpression('~aria-pressed="true"\s+hx-get="[^"]*"[^>]*>Series <span class="segmented-control__count">0</span></button>~', $html);
        self::assertStringContainsString('Every series has its TVDB match.', $html);
        self::assertStringContainsString('Choose Movies to list the 2,738 movies with no TVDB match.', $html);
    }

    /**
     * A Matched view draws each title as matched, with a check on the view's heading and on each
     * title's bar. Its titles are matched already, so the kept candidates with their Confirm,
     * Search Match, and Mark as Not on the provider wait behind Rematch, which opens them, and
     * Clear Decision stands beside Rematch wherever a person's decision stands. Hide, which is about
     * what is missing, is not offered.
     */
    public function testAMatchedViewDrawsEachMatchWithTheMatchTools(): void
    {
        $query = new ReviewMatchesQuery(ReviewMatchesQuery::MATCHED_PREFIX . 'themoviedb', providers: self::PROVIDERS);
        $html = $this->render($query, [self::row('matched'), self::row('confirmed', title: 'Alien', year: 1979)], 2, 'Matched TMDB', ['movie' => 2, 'series' => 0]);
        $check = '<i class="fa-solid fa-check pm-row-bar__icon" aria-hidden="true"></i> ';

        self::assertStringContainsString('<h2 class="pm-view-name"><i class="fa-solid fa-check pm-view-icon" aria-hidden="true"></i> Matched TMDB <span class="pm-view-count" id="review-matches-total">2</span></h2>', $html);
        self::assertStringContainsString('<p class="pm-view-sub" id="review-matches-view-sub">Each title listed here has a TMDB match.', $html);
        self::assertStringNotContainsString('Needs a match', $html, 'A matched title needs nothing.');
        self::assertSame(1, substr_count($html, '<p class="pm-row-bar">' . $check . 'Matched</p>'), 'The bar over the title says what it holds.');
        self::assertSame(1, substr_count($html, '<p class="pm-row-bar">' . $check . 'Confirmed</p>'));
        self::assertStringNotContainsString('pm-row-status', $html, 'No badge repeats the bar.');
        self::assertSame(2, preg_match_all('~<button type="button" class="btn btn--sm" aria-expanded="false" aria-controls="pm-rematch-panel-7-themoviedb" data-row-action="rematch" data-action="review-matches.rematch"~', $html), 'Each title has its Rematch.');
        self::assertSame(2, preg_match_all('~<div class="pm-rematch-panel" id="pm-rematch-panel-7-themoviedb" hidden>.*?class="pm-candidates".*?hx-post="/ui/title/7/provider-match".*?<form class="pm-rematch"~s', $html), 'The kept candidates with their Confirm and Search Match wait behind Rematch.');
        self::assertSame(1, preg_match_all('~<div class="pm-rematch-panel"[^>]*hidden>\s*<div class="pm-rematch-panel__head">\s*<h3 class="pm-label">Possible Matches</h3>\s*<button type="button" class="btn btn--sm" data-row-action="not-on-provider"~', $html), 'The automatic match can be marked as not on TMDB from behind Rematch.');
        self::assertSame(1, preg_match_all('~data-row-action="rematch"[^>]*>.*?Rematch</button>\s*<button type="button" class="btn btn--sm" data-row-action="clear-decision"~s', $html), 'The confirmed one can be cleared, beside Rematch.');
        self::assertSame(1, substr_count($html, 'data-row-action="not-on-provider"'), 'A decided title is not marked again.');
        self::assertStringNotContainsString('data-row-action="hide"', $html);
        self::assertStringNotContainsString('Search Missing', $html);

        $empty = $this->render($query, [], 0, 'Matched TMDB', ['movie' => 0, 'series' => 3]);
        self::assertStringContainsString('No title of this type has a TMDB match yet.', $empty);
        self::assertStringNotContainsString('Every ', $empty, 'The Missing view\'s line about the other kind is not this view\'s.');
    }

    /**
     * A Matched TVDB title's comparison has a column for each provider, TheTVDB's and then TMDB's,
     * and the candidates behind Rematch are still TheTVDB's, so their table is headed with
     * TheTVDB's mark, whatever provider the comparison names last.
     */
    public function testTheCandidatesBehindRematchKeepTheirOwnProviderAfterTheComparison(): void
    {
        $query = new ReviewMatchesQuery(ReviewMatchesQuery::MATCHED_PREFIX . 'thetvdb', providers: self::PROVIDERS);
        $base = self::row('matched');
        $row = new ReviewMatchRow(7, 'thetvdb', 'TVDB', 'Heat', 'Heat (1995)', MediaKind::Movie, 1995, '', new MatchEvidence(), [], [], 'matched', true, $base->candidates, ['tvdb_id' => 'TheTVDB'], 'tvdb_id', '/movies/Heat (1995)', ['thetvdb' => null, 'themoviedb' => null]);
        $html = $this->render($query, [$row], 1, 'Matched TVDB', ['movie' => 1, 'series' => 0]);

        self::assertSame(1, preg_match('~<div class="pm-rematch-panel" id="pm-rematch-panel-7-thetvdb" hidden>(.*?)<form class="pm-rematch"~s', $html, $panel), 'The row has its Rematch panel.');
        self::assertSame(1, preg_match('~<table class="pm-details pm-details--signals pm-details-only">.*?<thead>(.*?)</thead>~s', $panel[1] ?? '', $head), 'The candidate has its table.');
        self::assertStringContainsString('data-logo="tvdb"', $head[1] ?? '', 'The candidates are TheTVDB\'s.');
        self::assertStringNotContainsString('data-logo="tmdb"', $head[1] ?? '');
    }

    public function testTheStatusPillStandsWithTheTitleAndNotAmongTheButtons(): void
    {
        $html = $this->render(new ReviewMatchesQuery(ReviewMatchesQuery::MISSING_PREFIX . 'themoviedb', providers: self::PROVIDERS), [self::row('review')], 1);

        self::assertSame(1, preg_match('~<div class="pm-row-actions">(.*?)</div>~s', $html, $actions));
        self::assertStringNotContainsString('badge', $actions[1] ?? 'badge', 'No pill sits between the buttons.');
        self::assertSame(1, preg_match('~<p class="pm-row-status">(.*?)</p>\s*<h2 class="pm-row-title">~s', $html, $status));
        self::assertStringContainsString('With Candidates', $status[1] ?? '', 'The badge of a title waiting for a decision says the half of Title: No Match that lists it.');
        self::assertStringNotContainsString('Needs Review', $html);
    }

    /**
     * An address that names a view that is not there opens No Match, and one line above its
     * heading says which view the address named and why it is not there.
     */
    public function testToDecideSaysWhenTheAddressNamedAViewThatIsNotThere(): void
    {
        $line = 'The address names the Missing TVDB view, which is not there while TVDB is turned off, so No Match is shown in its place.';
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => [], 'groups' => [], 'series' => '', 'total' => 0, 'page' => 1, 'pages' => 1, 'label' => 'No Match', 'absent' => $line, 'error' => ''],
            'query' => new ReviewMatchesQuery('missing-thetvdb', providers: ['themoviedb']),
        ]);
        $plain = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [], 0);

        $at = strpos($html, 'id="review-matches-absent"');
        self::assertNotFalse($at);
        self::assertStringContainsString($line, $html);
        self::assertLessThan((int) strpos($html, 'id="review-matches-head"'), $at, 'The line stands above the view\'s heading.');
        self::assertStringNotContainsString('review-matches-absent', $plain, 'A view the address names says nothing more.');
    }

    /**
     * The line under a group of Episode Matching counts series, because every row of it is a series, and
     * the views of Title Matching and of Media Server Matching count titles and files.
     */
    public function testThePagerOfEpisodesCountsSeries(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $row = new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Needs, [1 => 2], [$line], '', '', '', true, null);
        $orders = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [$row], 'changes' => [], 'wrong' => [], 'groups' => ['needs' => 318], 'series' => '', 'total' => 318, 'page' => 1, 'pages' => 13, 'error' => ''],
            'query' => new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Needs->value, providers: self::PROVIDERS),
        ]);
        $titles = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [], 318);

        self::assertMatchesRegularExpression('~1–25 of 318 series\s*</span>~', $orders);
        self::assertMatchesRegularExpression('~1–25 of 318 titles\s*</span>~', $titles);
    }

    /**
     * A card whose callout names the files a media server shows wrong, such as the specials of a
     * series Plex shows as other specials, leaves the page's own names alone, so the pager under it
     * still counts series and not files.
     */
    public function testThePagerUnderACardThatNamesAServersWrongFilesStillCountsSeries(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $servers = [new EpisodeServerShows(4, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex')];
        $users = [(new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in an order this table has no row for.', null))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0], true, connectionKey: 'plex_main')];
        $row = new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Fits, [1 => 2], [$line], '', '', '', true, null, servers: $servers, tmdbService: 'themoviedb', usedBy: $users);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [$row], 'changes' => [], 'wrong' => [], 'groups' => ['fits' => 1], 'series' => '', 'total' => 1, 'page' => 1, 'pages' => 1, 'error' => ''],
            'query' => new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Fits->value, providers: self::PROVIDERS),
        ]);

        self::assertStringContainsString('data-card-wrong', $html, 'The card names the wrong files of a server.');
        self::assertMatchesRegularExpression('~1–1 of 1 series\s*</span>~', $html);
    }

    /**
     * Media Server: No Match narrowed to one series counts the whole page beside its name, as the
     * Matches list does, and the switch counts that series on its half.
     */
    public function testAViewNarrowedToOneSeriesCountsTheWholeViewBesideItsNameAndTheSeriesOnItsKinds(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => [], 'groups' => ['switch' => 0, 'needs' => 1], 'whole' => 7631, 'series' => '2 Broke Girls (2011)', 'total' => 0, 'page' => 1, 'pages' => 1, 'label' => 'No Match', 'error' => ''],
            'query' => new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, group: 'needs', providers: self::PROVIDERS, titleId: 5),
        ]);

        self::assertStringContainsString('No Match <span class="pm-view-count" id="review-matches-total">7,631</span>', $html);
        self::assertMatchesRegularExpression('~>No Perfect Match <span class="segmented-control__count">1</span></button>~', $html);
        self::assertStringContainsString('No media server shows a wrong episode of 2 Broke Girls (2011) under No Perfect Match.', $html, 'A series whose card is not drawn says so.');
        self::assertMatchesRegularExpression('~<p class="pm-narrowed" id="review-matches-narrowed">\s*<button type="button" class="chip" hx-get="/partials/metadata-matches\?view=wrong&amp;group=needs"[^>]*>Series: 2 Broke Girls \(2011\) <i~', $html, 'The chip of the series takes the filter off.');
    }

    /**
     * The switch of Episode: No Match and of Media Server: No Match leads the pinned toolbar, as
     * Title: No Match's switch does, so the three pages leave the same space above it, with the
     * comparison picker after it and the search at the right of the same line. Export Table as
     * CSV stands beside the heading, under Set Episode Order on Episode: No Match.
     */
    public function testTheEpisodeAndServerSwitchesLeadTheToolbarAsTitleNoMatchsDoes(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $row = new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], '', '', '', true, null);
        $review = ['rows' => [], 'pairs' => [], 'orders' => [$row], 'changes' => [], 'chosen' => [], 'wrong' => [], 'groups' => ['switch' => 7, 'needs' => 32], 'whole' => 39, 'series' => '', 'total' => 1, 'page' => 1, 'pages' => 1, 'label' => 'No Match', 'error' => ''];
        foreach ([ReviewMatchesQuery::ORDERS, ReviewMatchesQuery::WRONG] as $view) {
            $html = $renderer->render('partials/review-matches-content.php', ['review' => $review, 'query' => new ReviewMatchesQuery($view, group: EpisodeOrderGroup::Switch->value, providers: self::PROVIDERS)]);
            $toolbar = (int) strpos($html, '<div class="pm-toolbar__start pm-toolbar__start--top">');
            $switch = (int) strpos($html, '<div class="segmented-control" id="review-matches-groups"');
            self::assertGreaterThan(0, $toolbar, $view);
            self::assertGreaterThan($toolbar, $switch, $view . ' puts its switch in the toolbar.');
            self::assertLessThan((int) strpos($html, 'data-season-picker'), $switch, $view . ' puts its switch before the comparison picker.');
            self::assertLessThan((int) strpos($html, 'id="review-matches-search"'), (int) strpos($html, 'data-season-picker'), $view . ' keeps the search on the right.');
            self::assertLessThan($toolbar, (int) strpos($html, 'Export Table as CSV'), $view . ' puts Export Table as CSV beside the heading.');
            self::assertStringContainsString('<div class="pm-view-actions">', $html, $view);
        }
        self::assertStringNotContainsString('pm-view-switch', (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/provider-match.css'), 'No page sets its own space above the switch.');
    }

    public function testSearchMatchNamesTheSearchWherePeopleMeetIt(): void
    {
        $html = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [self::row('review')], 1);

        self::assertStringContainsString('Search Match</button>', $html);
        self::assertStringNotContainsString('Rematch', $html);
    }

    public function testSeveralOtherNamesAreQuotedAndSoIsOneThatHoldsAComma(): void
    {
        $several = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [self::row('review', ['Covenant, Prologue', 'Covenant'])], 1);
        $comma = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [self::row('review', ['Covenant, Prologue'])], 1);
        $one = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [self::row('review', ['Covenant'])], 1);

        self::assertStringContainsString('Also known as “Covenant, Prologue”, “Covenant”</p>', $several);
        self::assertStringContainsString('Also known as “Covenant, Prologue”</p>', $comma, 'One name that holds a comma does not read as two.');
        self::assertStringContainsString('Also known as Covenant</p>', $one);
    }

    public function testATitleWhoseNameEndsWithItsYearShowsTheYearOnce(): void
    {
        $html = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [self::row('review', [], 'Mommy Dearest (2025)', 2025)], 1);

        self::assertStringContainsString('<h2 class="pm-row-title">Mommy Dearest (2025)</h2>', $html);
        self::assertStringNotContainsString('(2025) (2025)', $html, 'Neither the heading nor the row menu repeats the year.');
    }

    public function testTheSignalTableComparesEachRowAndMarksWhatDiffers(): void
    {
        $html = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [self::row('review')], 1);

        self::assertSame(1, preg_match('~<table class="pm-details pm-details--signals pm-details-only">(.*?)</table>~s', $html, $matched));
        $table = $matched[1] ?? '';
        self::assertSame(1, preg_match('~<thead>(.*?)</thead>~s', $table, $headMatch));
        $head = $headMatch[1] ?? '';
        self::assertStringContainsString('<th scope="col"><span class="logo pm-details-mark" data-logo="tmdb" role="img" aria-label="TMDB"></span></th>', $head, 'The logo names the provider, so no word stands beside it.');
        self::assertSame(6, substr_count($head, '<th'), 'Signal, This Title, the arrow, the provider, the sign, and Match.');
        self::assertStringNotContainsString('fa-', $head, 'The heading carries no arrow or sign.');
        $bodyRows = substr_count($table, '<tr', (int) strpos($table, '<tbody>'));
        self::assertSame($bodyRows, substr_count($table, 'pm-details-arrow'), 'Every row reads left to right.');
        self::assertSame($bodyRows, substr_count($table, 'pm-details-sign'));
        self::assertStringContainsString('<tr class="is-same"><th scope="row">Title</th>', $table);
        self::assertStringContainsString('<tr class="is-differs"><th scope="row">Year</th>', $table);
        self::assertStringNotContainsString('“', $table);
    }

    /**
     * Every view draws the search field with its text, and the fields it sends beside it name
     * the view shown, so a search asks about the view on screen and keeps its type and group.
     */
    public function testEveryViewDrawsTheSearchFieldWithTheViewItAsksAbout(): void
    {
        foreach ([ReviewMatchesQuery::NOT_FOUND, 'missing-themoviedb', 'missing-thetvdb', ReviewMatchesQuery::ORDERS, ReviewMatchesQuery::WRONG, ReviewMatchesQuery::HIDDEN] as $view) {
            $html = $this->render(new ReviewMatchesQuery($view, 'all', 1, 50, self::PROVIDERS, search: 'Alien & "Co"'), [], 0);

            self::assertSame(1, preg_match('~<input type="search" id="review-matches-search"[^>]*>~', $html, $field), $view);
            self::assertStringContainsString('name="q" value="Alien &amp; &quot;Co&quot;"', $field[0] ?? '', $view);
            self::assertStringContainsString('hx-include="#review-matches-params"', $field[0] ?? '', $view);
            self::assertStringContainsString('hx-preserve', $field[0] ?? '', $view);
            self::assertStringContainsString('<input type="hidden" name="view" value="' . $view . '">', $html, $view);
            self::assertStringContainsString('<input type="hidden" name="page_size" value="50">', $html, $view);
            if ($view !== ReviewMatchesQuery::ORDERS) {
                self::assertStringContainsString('q=Alien%20%26%20%22Co%22', $html, $view . ': the refresh of the heading keeps the search.');
            }
        }
    }

    public function testTheLineAboveTheRowsSaysHowManyTheSearchFinds(): void
    {
        $found = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS, search: 'heat'), [self::row('review')], 1);
        $many = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS, search: 'heat'), [self::row('review')], 1284);
        $none = $this->render(new ReviewMatchesQuery(ReviewMatchesQuery::HIDDEN, providers: self::PROVIDERS, search: 'zz'), [], 0);
        $whole = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [self::row('review')], 1);

        self::assertStringContainsString('<p class="pm-found" id="review-matches-found" role="status">1 title matches “heat”.</p>', $found);
        self::assertStringContainsString('1,284 titles match “heat”.</p>', $many);
        self::assertStringContainsString('<p class="pm-found pm-found--unseen" id="review-matches-found" role="status">No title matches “zz”.</p>', $none, 'The empty state says it on screen, so the line is read aloud alone.');
        self::assertStringContainsString('No title in this view matches “zz”.', $none, 'The empty view says the search found nothing, not that nothing is hidden.');
        self::assertStringNotContainsString('No titles are hidden.', $none);
        self::assertStringNotContainsString('pm-found', $whole);

        $series = $this->render(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, providers: self::PROVIDERS, search: 'star'), [], 5);
        $oneSeries = $this->render(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, providers: self::PROVIDERS, search: 'star'), [], 1);
        self::assertStringContainsString('5 series match “star”.</p>', $series, 'Episode Orders lists series, so its line counts series.');
        self::assertStringContainsString('1 series matches “star”.</p>', $oneSeries);
    }

    /** The Export Table View as CSV button of Episode Orders takes the page's search, so the file holds the series on screen. */
    /**
     * A series whose matches TheTVDB's randomized mark sent to review says so on its row while a file
     * is known by its number alone, and a series without the mark, or whose files a name or a date
     * proves, says nothing of it.
     */
    public function testARowSaysWhenTheTvdbMarksTheOrderAsRandomized(): void
    {
        $line = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(0, 0, 2, 0, null), true);
        $render = static fn(bool $randomized, int $byNumberAlone = 2): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-orders.php', [
            'review' => ['orders' => [new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Needs, [1 => 2], [$line], '', '', '', true, orderRandomized: $randomized, tvdbByNumberAlone: $byNumberAlone)], 'changes' => [], 'groups' => ['needs' => 1]],
            'query' => new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, providers: self::PROVIDERS),
        ]);

        self::assertStringContainsString('TVDB lists this series in a random order, so Tabularr is not sure of the episode of a file in TVDB&#039;s orders when only its episode number matches.', str_replace('&nbsp;', ' ', $render(true)));
        self::assertStringNotContainsString('random order', str_replace('&nbsp;', ' ', $render(false)));
        self::assertStringNotContainsString('random order', str_replace('&nbsp;', ' ', $render(true, 0)), 'No file waits because of the mark.');
    }

    /**
     * No Match opens with the settings that choose what it lists, linked, and says no more of
     * its buttons, which a person sees under each title. It says nothing of a series matched on TVDB
     * needing a TMDB match, because Episode Matching reads the orders of either provider.
     */
    public function testToDecideLeadsWithTheSettingsThatChooseWhatItLists(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => [], 'groups' => [], 'series' => '', 'total' => 0, 'page' => 1, 'pages' => 1, 'label' => 'No Match', 'episodes' => true, 'error' => ''],
            'query' => new ReviewMatchesQuery(providers: self::PROVIDERS),
        ]);

        self::assertSame(1, preg_match('~<p class="pm-view-sub" id="review-matches-view-sub">(.*?)</p>~s', $html, $lead));
        $text = trim((string) preg_replace('~\s+~u', ' ', strip_tags($lead[1] ?? '')));
        self::assertSame('Each title here has more than one candidate on a provider it needs, and Tabularr could not decide between them. Movie Matching and Series Matching, under Settings → Metadata, choose the providers each movie and each series must be matched on.', $text);
        self::assertSame(1, substr_count($text, 'here'), 'The description says "here" once.');
        self::assertStringNotContainsString('listed here', $text);
        self::assertStringNotContainsString('Episode Matching', $text, 'A series needs no TMDB match for Episode Matching.');
        self::assertStringContainsString('href="/settings/metadata?setting=metadata.required_movie_providers#title-matching"', $lead[1] ?? '');
        self::assertStringNotContainsString('Confirm the right candidate', $text);
        self::assertSame(1, substr_count($text, 'Movie Matching'), 'The settings are named once.');
    }

    /** No view of Title Matching lists in its lead the buttons that each title shows. */
    public function testNoTitlesViewListsItsButtonsInItsLead(): void
    {
        foreach ([ReviewMatchesQuery::NOT_FOUND => 'No Match', ReviewMatchesQuery::MISSING_PREFIX . 'themoviedb' => 'Missing TMDB', ReviewMatchesQuery::MATCHED_PREFIX . 'themoviedb' => 'Matched TMDB'] as $view => $label) {
            $html = $this->render(new ReviewMatchesQuery($view, providers: self::PROVIDERS), [], 0, $label);

            self::assertSame(1, preg_match('~<p class="pm-view-sub" id="review-matches-view-sub">(.*?)</p>~s', $html, $lead), $view);
            foreach (['Search again', 'Confirm another', 'mark the title as not on the provider', 'or hide it'] as $words) {
                self::assertStringNotContainsString($words, $lead[1] ?? '', $view);
            }
        }
    }

    /**
     * The comparison of a Matched title puts its columns where a possible match's signal table puts
     * them: a gap as wide as the arrow's column between the sides, so each record's column stands
     * under the provider's column of the table above it. A title, an other name, or an ID wraps, and
     * any other value is cut with its whole text in the tooltip.
     */
    public function testTheComparisonSharesTheColumnsOfTheSignalTable(): void
    {
        $record = new ProviderRecordFacts('949', 'Heat', 1995, 6000.0, 'en', [], []);
        $row = new ReviewMatchRow(7, 'themoviedb', 'TMDB', 'Heat', 'Heat (1995)', MediaKind::Movie, 1995, '', new MatchEvidence(runtimeSeconds: 6000.0), [], [], 'matched', true, [], records: ['thetvdb' => $record, 'themoviedb' => $record]);
        $comparison = [
            ['what' => 'Title', 'cells' => [['text' => 'Heat', 'links' => [], 'state' => ''], ['text' => 'Heat', 'links' => [], 'state' => 'same'], ['text' => 'Heat', 'links' => [], 'state' => 'same']]],
            ['what' => 'Runtime', 'cells' => [['text' => '1h 40m', 'links' => [], 'state' => ''], ['text' => '1h 40m, the median of its episodes', 'links' => [], 'state' => 'same'], ['text' => 'Unknown', 'links' => [], 'state' => '']]],
        ];
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-comparison.php', ['row' => $row, 'comparison' => $comparison]);

        self::assertStringContainsString('<table class="pm-details pm-comparison pm-comparison--three pm-details-only">', $html);
        self::assertSame(2, substr_count($html, '<col class="pm-details-col--mark">'), 'A gap stands between each two sides.');
        self::assertMatchesRegularExpression('~<tr><th scope="row">Title</th>\s*<td class="pm-details-side">\s*Heat\s*</td>\s*<td class="pm-details-gap" aria-hidden="true"></td>~', $html);
        self::assertStringContainsString('<td class="pm-details-side is-same pm-details-cut">', $html);
        self::assertStringContainsString('<span title="1h 40m, the median of its episodes" data-title-value>1h 40m, the median of its episodes</span>', $html);
    }

    /**
     * OWNER-IN-TABULARR-NAMES-SOURCE: the column of what Tabularr knows names the source that gave
     * the most of the title's details, "In Tabularr (from Sonarr)", with every source's count in
     * its tooltip, and the heading of a row read from the files names the files in its tooltip. A title
     * whose sources were never counted keeps "In Tabularr". The candidates' Details and the
     * confirmed match's differences head the column the same way.
     */
    public function testTheColumnOfWhatTabularrKnowsNamesWhereItCameFrom(): void
    {
        $record = new ProviderRecordFacts('251622', 'Towa no Quon', 2011, 2700.0, 'ja', [], [1 => 6]);
        $row = new ReviewMatchRow(7, 'thetvdb', 'TVDB', 'Towa no Quon', 'Towa no Quon (2011)', MediaKind::Series, 2011, '', new MatchEvidence(runtimeSeconds: 2940.0), [], [], 'matched', true, [], records: ['thetvdb' => $record], sources: ['sonarr' => 14, 'themoviedb' => 6, 'plex' => 2]);
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/review-matches-comparison.php', ['row' => $row, 'comparison' => $row->comparison()]);

        self::assertStringContainsString('<th scope="col" data-tooltip="Sonarr gave 14 of this title&#039;s details, TMDB 6, and Plex 2. The seasons, the runtime, and the languages come from your files.">In Tabularr (from Sonarr)</th>', $html);
        self::assertStringContainsString('<tr><th scope="row" data-tooltip="Tabularr reads this from your files.">Runtime</th>', $html);
        self::assertStringContainsString('<tr><th scope="row">Title</th>', $html, 'A merged value names no source of its own, because the merge counts sources and not the source of each field.');

        $unknown = new ReviewMatchRow(7, 'thetvdb', 'TVDB', 'Towa no Quon', 'Towa no Quon (2011)', MediaKind::Series, 2011, '', new MatchEvidence(), [], [], 'matched', true, [], records: ['thetvdb' => $record]);
        self::assertStringContainsString('<th scope="col">In Tabularr</th>', $renderer->render('partials/review-matches-comparison.php', ['row' => $unknown, 'comparison' => $unknown->comparison()]));

        $candidates = $renderer->render('partials/provider-match-candidates.php', [
            'titleId' => 7, 'service' => 'themoviedb', 'titleKind' => 'movie', 'posters' => false, 'candidates' => self::row('review')->candidates, 'from' => 'review', 'empty' => '',
            'details' => new ReviewMatchDetails('themoviedb', 'TMDB', MediaKind::Movie, new MatchEvidence(), [], [], 'tmdb_id', sources: ['radarr' => 9]),
        ]);
        self::assertStringContainsString('>In Tabularr (from Radarr)</th>', $candidates);
    }

    /**
     * A title that only one provider's record covers is compared with that record alone: the
     * table draws one record column, at the place of a possible match's provider column, and a
     * line under it says which provider Tabularr holds no record from, rather than a column of
     * Not matched. A title with both records draws both and no line.
     */
    public function testAComparisonDrawsOnlyTheRecordsTabularrHolds(): void
    {
        $record = new ProviderRecordFacts('251622', 'Towa no Quon', 2011, 2700.0, 'ja', [], [1 => 6]);
        $render = self::renderComparisonOf(...);

        $onlyTvdb = $render(['thetvdb' => $record, 'themoviedb' => null]);
        self::assertStringContainsString('<table class="pm-details pm-comparison pm-comparison--two pm-details-only">', $onlyTvdb);
        self::assertSame(1, substr_count($onlyTvdb, '<col class="pm-details-col--mark">'), 'One record column, with its gap.');
        self::assertStringContainsString('aria-label="TVDB"', $onlyTvdb);
        self::assertStringNotContainsString('aria-label="TMDB"', $onlyTvdb, 'The provider with no record has no column.');
        self::assertStringNotContainsString('Not matched', $onlyTvdb);
        self::assertSame(1, preg_match('~<tfoot>\s*<tr><td class="pm-comparison-note" colspan="4">(.*?)</td></tr>\s*</tfoot>~s', $onlyTvdb, $note));
        self::assertSame('Tabularr holds no TMDB record of this title.', trim($note[1] ?? ''));

        $onlyTmdb = $render(['thetvdb' => null, 'themoviedb' => $record]);
        self::assertStringContainsString('aria-label="TMDB"', $onlyTmdb);
        self::assertStringNotContainsString('aria-label="TVDB"', $onlyTmdb);
        self::assertStringContainsString('Tabularr holds no TVDB record of this title.', $onlyTmdb);

        $both = $render(['thetvdb' => $record, 'themoviedb' => $record]);
        self::assertStringContainsString('pm-comparison--three', $both);
        self::assertStringNotContainsString('<tfoot>', $both);

        $neither = $render(['thetvdb' => null, 'themoviedb' => null]);
        self::assertStringContainsString('pm-comparison--one', $neither);
        self::assertSame(0, substr_count($neither, '<col class="pm-details-col--mark">'));
        self::assertStringContainsString('<td class="pm-comparison-note" colspan="2">Tabularr holds no TVDB or TMDB record of this title.</td>', $neither);
    }

    /**
     * Renders the comparison of a Matched series that holds the records given, keyed by service.
     *
     * @param array<string, ProviderRecordFacts|null> $records
     */
    private static function renderComparisonOf(array $records): string
    {
        $row = new ReviewMatchRow(7, 'thetvdb', 'TVDB', 'Towa no Quon', 'Towa no Quon (2011)', MediaKind::Series, 2011, '', new MatchEvidence(runtimeSeconds: 2940.0), [], [], 'matched', true, [], records: $records);

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-comparison.php', ['row' => $row, 'comparison' => $row->comparison()]);
    }

    /**
     * A link among a row's facts takes its own text only, and the dot before it stays outside it.
     * Each ID carries its copy slot, whose button copies the ID alone, and an ID its own provider
     * answered it no longer holds says so beside it.
     */
    public function testALinkAmongARowsFactsTakesOnlyItsText(): void
    {
        $row = new ReviewMatchRow(7, 'themoviedb', 'TMDB', 'Heat', 'Heat (1995)', MediaKind::Movie, 1995, '', new MatchEvidence(runtimeSeconds: 6000.0), ['tvdb_id' => '415849', 'imdb_id' => 'tt0113277'], [], 'review', true, [], ['tvdb_id' => 'TVDB'], 'tmdb_id', goneIds: ['tvdb_id' => '415849']);
        $html = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [$row], 1);

        self::assertSame(1, preg_match('~<p class="pm-row-facts">(.*?)</p>~s', $html, $facts));
        self::assertSame(2, preg_match_all('~<span><span class="copy-slot copy-slot--room"><span><a class="pm-link" href="[^"]+" target="_blank" rel="noreferrer noopener" aria-label="Open [^"]+" data-tooltip="Opens [^"]+">[^<]+</a> ([^< ]+)(?: <span class="pm-id-gone"[^>]*>No longer exists</span>)?</span><button type="button" class="copy-slot__button" data-action="clipboard.copy" data-copy-text="\1"~', $facts[1] ?? ''), 'Each link sits in a span of its own, which takes the dot, with the copy slot of its ID.');
        self::assertSame(0, preg_match('~(?<!<span class="copy-slot copy-slot--room"><span>)<a ~', $facts[1] ?? ''), 'No link is itself an item of the row, because the dot would be part of it.');
        self::assertSame(1, substr_count($facts[1] ?? '', '>No longer exists</span>'), 'Only the TVDB ID that TheTVDB no longer holds says so.');
    }

    /**
     * A title a media manager holds has a link to its page there on the facts line, after the
     * files' facts and before the IDs, whose number differs from title to title, so the manager
     * stands in one place on every row. A title no manager holds has none.
     */
    public function testATitleAManagerHoldsLinksToItBeforeItsIds(): void
    {
        $base = ['themoviedb', 'TMDB', 'Heat', 'Heat (1995)', MediaKind::Movie, 1995, '', new MatchEvidence(runtimeSeconds: 6000.0), ['tvdb_id' => '415849', 'imdb_id' => 'tt0113277'], [], 'review', true, [], ['tvdb_id' => 'TVDB'], 'tmdb_id'];
        $held = new ReviewMatchRow(7, ...$base, managerLink: ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'http://radarr.test/movie/heat-949']);
        $html = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [$held, new ReviewMatchRow(8, ...$base)], 2);

        self::assertSame(2, preg_match_all('~<p class="pm-row-facts">(.*?)</p>~s', $html, $facts));
        self::assertMatchesRegularExpression(
            '~<span>1h 40m</span>\s*<span><a class="pm-manager-link" href="http://radarr.test/movie/heat-949" target="_blank" rel="noreferrer noopener"\s+'
            . 'style="--pm-manager: var\(--radarr, var\(--accent\)\)"\s+data-tooltip="Open Heat \(1995\) in Radarr">Radarr</a></span>\s*<span><span class="copy-slot~',
            $facts[1][0] ?? '',
        );
        self::assertStringNotContainsString('pm-manager-link', $facts[1][1] ?? '', 'A title no manager holds has no link.');
    }

    /** A title with no poster keeps the empty frame's look, which centers its icon, and one with a poster has the plain frame around it. */
    public function testATitleWithNoPosterDrawsTheEmptyFrame(): void
    {
        $base = ['themoviedb', 'TMDB', 'Heat', 'Heat (1995)', MediaKind::Movie, 1995];
        $rest = [new MatchEvidence(), [], [], 'review', true, []];
        $html = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [new ReviewMatchRow(7, ...$base, ...['', ...$rest]), new ReviewMatchRow(8, ...$base, ...['/poster/8', ...$rest])], 2);

        self::assertEmptyFrameThenPoster($html);
    }

    /** Asserts that the first of two frames is the empty one around the title icon, and the second the plain one around a poster. */
    private static function assertEmptyFrameThenPoster(string $html): void
    {
        self::assertSame(2, preg_match_all('~<span class="(media-panel-poster[^"]*pm-poster)">\s*<(\w+)~', $html, $frames));
        self::assertSame(['media-panel-poster media-panel-poster--empty pm-poster', 'media-panel-poster pm-poster'], $frames[1]);
        self::assertSame(['i', 'img'], $frames[2]);
    }

    /** An Episode Matching card of a series with no poster draws the empty frame too, and nothing else of the card differs. */
    public function testAnEpisodeMatchingCardWithNoPosterDrawsTheEmptyFrame(): void
    {
        $line = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], null, true);
        $row = static fn(string $poster): EpisodeOrderReviewRow => new EpisodeOrderReviewRow(5, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [$line], '', $poster, '', true, null, tmdbService: 'themoviedb', tmdbId: '7');
        $render = static fn(string $poster): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-order-card.php', ['row' => $row($poster)]);
        [$without, $with] = [$render(''), $render('/poster/5')];

        self::assertEmptyFrameThenPoster($without . $with);
        $rest = static fn(string $html): string => (string) preg_replace('~<span class="media-panel-poster.*?</span>~s', '', $html);
        self::assertSame($rest($with), $rest($without));
    }

    /** Each title's box opens with a bar that says it needs a match, and a matched title's bar says what it holds. */
    public function testEachTitleBoxOpensWithABarThatSaysWhatItWaitsFor(): void
    {
        $toDecide = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [self::row('review'), self::row('review', title: 'Alien')], 2);
        $matched = $this->render(new ReviewMatchesQuery(ReviewMatchesQuery::MATCHED_PREFIX . 'themoviedb', providers: self::PROVIDERS), [self::row('matched')], 1, 'Matched TMDB');

        self::assertSame(2, preg_match_all('~<article class="card card--sm pm-row" data-match-target data-match-title="(\d+)" data-morph-key="title-\1">\s*<p class="pm-row-bar"><i class="fa-solid fa-user-check pm-row-bar__icon" aria-hidden="true"></i> Needs a match</p>~', $toDecide), 'A title to decide shows a person with a check mark, because a person decides it, not the magnifying glass of Search Match.');
        self::assertStringNotContainsString('pm-label--needs', $toDecide, 'The bar says it once, not the label over the name too.');
        self::assertMatchesRegularExpression('~<article class="card card--sm pm-row pm-row--matched is-details" data-match-target data-match-title="(\d+)" data-morph-key="title-\1">\s*<p class="pm-row-bar"><i class="fa-solid fa-check pm-row-bar__icon" aria-hidden="true"></i> Matched</p>~', $matched);
    }

    /**
     * A Matched view is drawn with Details on, its switch on, and each title's comparison and
     * candidates open, and every other view of Title Matching with Details off, so the script
     * that applies a choice remembered for the view moves nothing on a view shown as it starts.
     * The switch names its view and that default for the script.
     */
    public function testAMatchedViewIsDrawnWithDetailsOnAndEveryOtherViewWithItOff(): void
    {
        $toDecide = $this->render(new ReviewMatchesQuery(providers: self::PROVIDERS), [self::row('review')], 1);
        $matched = $this->render(new ReviewMatchesQuery(ReviewMatchesQuery::MATCHED_PREFIX . 'themoviedb', providers: self::PROVIDERS), [self::row('matched')], 1, 'Matched TMDB');

        self::assertMatchesRegularExpression('~<input type="checkbox"[^>]*data-details-view="matched-themoviedb" data-details-default="on" checked>~', $matched);
        self::assertStringContainsString('aria-pressed="true" data-row-action="details"', $matched);
        self::assertStringContainsString('<li class="pm-candidate is-details">', $matched);
        self::assertDoesNotMatchRegularExpression('~<input type="checkbox"[^>]* checked~', $toDecide);
        self::assertStringContainsString('data-details-view="notfound" data-details-default="off"', $toDecide);
        self::assertStringContainsString('<li class="pm-candidate">', $toDecide);
        self::assertStringNotContainsString('is-details', $toDecide);
    }

    /**
     * A confirmed match whose record the provider no longer holds says so under the title in the
     * warning color, and the advice follows inline in the same paragraph in the text color.
     */
    public function testRecordGoneColorsOnlyWhatHappenedAndTheAdviceFollowsInline(): void
    {
        $html = $this->render(new ReviewMatchesQuery(ReviewMatchesQuery::MISSING_PREFIX . 'themoviedb', providers: self::PROVIDERS), [self::row('record_gone')], 1, 'Missing TMDB');

        self::assertMatchesRegularExpression(
            '~<div class="inline-status inline-status--sm inline-status--warning">.*?<span class="inline-status__text">TMDB no longer has this record\. <span class="inline-status__advice">Use Search Match to choose another\.</span></span></div>~s',
            $html,
        );
    }

    /** @param list<string> $names */
    private static function row(string $state, array $names = [], string $title = 'Heat', int $year = 1995): ReviewMatchRow
    {
        $facts = new MatchCandidateFacts('Heat', 1995, ['Heat'], false);
        $candidate = new MatchCandidate('949', 'Heat', 1994, 'en', 0, [MatchSignal::Title->value => 1.0, MatchSignal::Year->value => 0.5], 0.8, true, facts: $facts);

        return new ReviewMatchRow(7, 'themoviedb', 'TMDB', $title, 'Heat (1995)', MediaKind::Movie, $year, '', new MatchEvidence(), [], $names, $state, true, [$candidate], ['tmdb_id' => 'TMDB'], 'tmdb_id', '/movies/Heat (1995)');
    }

    /**
     * @param list<EpisodeOrderReviewRow> $orders
     * @param array<string, int> $groups
     */
    private function renderOrders(ReviewMatchesQuery $query, array $orders, array $groups, bool $episodes = true): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => $orders, 'changes' => [], 'chosen' => [], 'wrong' => [], 'groups' => $groups, 'series' => '', 'total' => count($orders), 'page' => 1, 'pages' => 1, 'episodes' => $episodes, 'error' => ''],
            'query' => $query,
        ]);
    }

    /**
     * Set by You names itself with its count and lists each decision with its provider, the record
     * confirmed or that the provider does not hold the title, and when, with Clear Decision, which
     * draws the page again once it answers. A long or right-to-left name is isolated and breaks
     * inside the row, and the view offers no Details, because a decision holds no candidates.
     */
    public function testYourMatchesListsEachDecisionWithClearDecision(): void
    {
        $long = str_repeat('Supercalifragilistic', 15);
        $rows = [
            new YourMatchRow(new PersonDecision(2, 'thetvdb', 'series', 'שעת נעילה', '/tv/Neilah', 2022, '', true, '2026-12-03 09:00:00'), 'TVDB', ''),
            new YourMatchRow(new PersonDecision(1, 'themoviedb', 'movie', $long, '/movies/Long', 1995, '949', false, '2026-12-01 10:00:00', 'Heat'), 'TMDB', '/poster/1'),
        ];

        $html = $this->renderYours($rows, 2);

        self::assertStringContainsString('<h2 class="pm-view-name">Set by You <span class="pm-view-count" id="review-matches-total">2</span></h2>', $html);
        self::assertStringContainsString('Each title listed here has a match you decided on one provider', $html);
        self::assertStringNotContainsString('Details for every title', $html);
        self::assertSame(2, substr_count($html, 'data-row-action="clear-decision"'));
        self::assertStringContainsString('hx-post="/ui/title/2/provider-match/clear" hx-vals="{&quot;service&quot;:&quot;thetvdb&quot;,&quot;from&quot;:&quot;review&quot;,&quot;refill&quot;:&quot;1&quot;}"', $html);
        self::assertStringContainsString('Not on TVDB', $html);
        self::assertStringContainsString('You chose that TVDB does not hold this title', $html);
        self::assertStringContainsString('<bdi>שעת נעילה (2022)</bdi>', $html);
        self::assertStringContainsString('Matched on TMDB', $html);
        self::assertStringContainsString('You confirmed', $html);
        self::assertStringContainsString('949', $html);
        self::assertStringContainsString('<span class="pm-decision__record"><bdi>Heat</bdi></span>', $html);
        self::assertStringContainsString('<bdi>' . $long . ' (1995)</bdi>', $html);
        self::assertLessThan((int) strpos($html, 'Heat</bdi>'), (int) strpos($html, 'שעת נעילה'), 'The newest decision comes first, as the page lists them.');
        self::assertSame(2, substr_count($html, 'Decided <'));
        self::assertEmptyFrameThenPoster($html);
    }

    /** With no decision, Set by You says in a sentence where a decision is made that it lists. */
    public function testYourMatchesWithNoDecisionSaysWhereOneIsMade(): void
    {
        $html = $this->renderYours([], 0);

        self::assertStringContainsString('You have decided no title match yet.', $html);
        self::assertStringContainsString('A match you confirm, or a Mark as Not on you choose, in Title: No Match or in the Metadata Matches dialog of a title is listed here.', $html);
    }

    /**
     * Set in Tabularr lists each series whose episode order a person set in Tabularr, newest
     * first, naming the order and when it was set, with Undo on each row, which hands the series
     * back to the order Tabularr chooses itself and draws the page again once it answers. A long or
     * right-to-left name is isolated and breaks inside the row.
     */
    public function testSetInTabularrListsEachOrderAPersonSetWithUndo(): void
    {
        $long = str_repeat('Supercalifragilistic', 15);
        $chosen = [
            ['choice' => new PersonOrderChoice(2, 'themoviedb', 'שעת נעילה', '/tv/Neilah', 2022, EpisodeOrder::Alternate, '62e3', 'Seasons', '2026-12-03 09:00:00'), 'provider' => 'TMDB', 'poster' => ''],
            ['choice' => new PersonOrderChoice(1, 'themoviedb', $long, '/tv/Long', 1995, EpisodeOrder::Aired, '', '', '2026-12-01 10:00:00'), 'provider' => 'TMDB', 'poster' => '/poster/1'],
        ];

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'chosen' => $chosen, 'wrong' => [], 'groups' => ['chosen' => 2], 'series' => '', 'total' => 2, 'page' => 1, 'pages' => 1, 'error' => ''],
            'query' => new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Chosen->value, providers: self::PROVIDERS),
        ]);

        self::assertStringContainsString('<h2 class="pm-view-name">Set by You <span class="pm-view-count" id="review-matches-total">2</span></h2>', $html);
        self::assertStringContainsString('Each series listed here has an episode order that you set in Tabularr', $html);
        self::assertSame(2, substr_count($html, 'data-row-action="undo-set-in-tabularr"'));
        self::assertStringContainsString('hx-post="/ui/title/2/episode-orders/undo-use" hx-vals="{&quot;service&quot;:&quot;themoviedb&quot;,&quot;order&quot;:&quot;auto&quot;,&quot;from&quot;:&quot;review&quot;,&quot;refill&quot;:&quot;1&quot;}"', $html);
        self::assertStringContainsString('<bdi>שעת נעילה (2022)</bdi>', $html);
        self::assertStringContainsString('<bdi>' . $long . ' (1995)</bdi>', $html);
        self::assertStringContainsString('You set <span class="pm-chosen__order"><bdi>TMDB Seasons</bdi></span>', $html);
        self::assertStringContainsString('You set <span class="pm-chosen__order"><bdi>TMDB Aired</bdi></span>', $html);
        self::assertSame(2, substr_count($html, '<span>Set <'));
        self::assertEmptyFrameThenPoster($html);
        self::assertLessThan((int) strpos($html, $long), (int) strpos($html, 'שעת נעילה'), 'The newest order set comes first, as the page lists them.');
        self::assertStringNotContainsString('Export Table as CSV', $html, 'The view has no CSV file, as Set in Plex has none.');
    }

    /**
     * OWNER-ORDER-MARKS-LAG-SET: a row of Set by You says while Tabularr fetches the episodes in the
     * order set, with the spinner that draws the page again when a task ends, and says why the fetch
     * failed when it did.
     */
    public function testSetByYouSaysWhileTheEpisodesAreFetchedAndWhyTheFetchFailed(): void
    {
        $chosen = [
            ['choice' => new PersonOrderChoice(2, 'themoviedb', 'Dark', '/tv/Dark', 2017, EpisodeOrder::Alternate, '62e3', 'Seasons', '2026-12-03 09:00:00', 'aired'), 'provider' => 'TMDB', 'poster' => ''],
            ['choice' => new PersonOrderChoice(1, 'themoviedb', 'Ozark', '/tv/Ozark', 2017, EpisodeOrder::Dvd, '', '', '2026-12-01 10:00:00', null, 'TMDB did not answer.', '2026-12-01 10:01:00'), 'provider' => 'TMDB', 'poster' => ''],
            ['choice' => new PersonOrderChoice(3, 'themoviedb', 'Heat', '/tv/Heat', 1995, EpisodeOrder::Aired, '', '', '2026-12-01 09:00:00', 'aired'), 'provider' => 'TMDB', 'poster' => ''],
        ];

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'chosen' => $chosen, 'wrong' => [], 'groups' => ['chosen' => 3], 'series' => '', 'total' => 3, 'page' => 1, 'pages' => 1, 'error' => ''],
            'query' => new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Chosen->value, providers: self::PROVIDERS),
        ]);

        self::assertSame(1, substr_count($html, 'data-order-waiting'), 'Only the order whose episodes are being fetched waits.');
        self::assertMatchesRegularExpression('~<span data-order-waiting><i class="[^"]*fa-spin spinner" aria-hidden="true"></i> Tabularr fetches the episodes of this series in this order</span>~', $html);
        self::assertStringContainsString('<span class="inline-status inline-status--sm inline-status--error">', $html);
        self::assertStringContainsString('<span class="inline-status__text">Tabularr could not fetch the episodes of this series in this order: TMDB did not answer.</span>', $html);
    }

    /** With no order set, Set in Tabularr says in a sentence where an order is set that it lists. */
    public function testSetInTabularrWithNoOrderSaysWhereOneIsSet(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'chosen' => [], 'wrong' => [], 'groups' => [], 'series' => '', 'total' => 0, 'page' => 1, 'pages' => 1, 'error' => ''],
            'query' => new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Chosen->value, providers: self::PROVIDERS),
        ]);

        self::assertStringContainsString('You have set no episode order in Tabularr.', $html);
        self::assertStringContainsString(htmlspecialchars("Set in Tabularr on a series' card under Episode Matching sets the order Tabularr numbers its episodes by, and the series is listed here with its Undo."), $html);
    }

    /**
     * Every line of Title Matching and Media Server Matching that says what a view lists says one
     * fact, as the say-only-what-is-needed rule asks: the sentence under the view's name, an empty
     * view's line, and a note. What a view lists, which its rows show, and how it works go to the
     * tooltip of the sentence under its name. A series or movie is never a bare name there.
     */
    public function testEveryLineOfAViewSaysOneFactAndNeverABareName(): void
    {
        $views = [
            'with candidates' => [ReviewMatchesQuery::NOT_FOUND, ReviewMatchesQuery::NO_MATCH_CANDIDATES, []],
            'matching off' => [ReviewMatchesQuery::NOT_FOUND, '', ['matching' => false]],
            'no candidates' => [ReviewMatchesQuery::NOT_FOUND, ReviewMatchesQuery::NO_MATCH_NONE, []],
            'no candidates with some elsewhere' => [ReviewMatchesQuery::NOT_FOUND, ReviewMatchesQuery::NO_MATCH_NONE, ['elsewhere' => 4]],
            'missing' => [ReviewMatchesQuery::MISSING_PREFIX . 'themoviedb', '', []],
            'matched' => [ReviewMatchesQuery::MATCHED_PREFIX . 'themoviedb', '', []],
            'hidden titles' => [ReviewMatchesQuery::HIDDEN, ReviewMatchesQuery::HIDDEN_TITLES, ['groups' => [ReviewMatchesQuery::HIDDEN_FILES => 3]]],
            'hidden files' => [ReviewMatchesQuery::HIDDEN, ReviewMatchesQuery::HIDDEN_FILES, []],
            'wrong' => [ReviewMatchesQuery::WRONG, '', []],
            'wrong needs' => [ReviewMatchesQuery::WRONG, 'needs', ['groups' => ['switch' => 0, 'needs' => 0]]],
            'yours' => [ReviewMatchesQuery::YOURS, '', []],
            'search' => [ReviewMatchesQuery::NOT_FOUND, '', [], 'heat'],
            'search with some elsewhere' => [ReviewMatchesQuery::NOT_FOUND, '', ['elsewhere' => 2], 'heat'],
        ];
        foreach ($views as $case => $view) {
            [$name, $group, $extra] = $view;
            $query = new ReviewMatchesQuery($name, providers: self::PROVIDERS, group: $group, search: $view[3] ?? '');
            $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
                'review' => $extra + ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => [], 'yours' => [], 'groups' => [], 'series' => '', 'total' => 0, 'page' => 1, 'pages' => 1, 'label' => 'A View', 'kinds' => [], 'error' => ''],
                'query' => $query,
            ]);
            $document = new \DOMDocument();
            @$document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
            $lines = (new \DOMXPath($document))->query('//p[contains(@class, "pm-view-sub") or contains(@class, "empty-state__hint") or contains(@class, "pm-aside")]');
            self::assertNotFalse($lines);
            foreach ($lines as $line) {
                self::assertInstanceOf(\DOMElement::class, $line);
                $text = trim((string) preg_replace('/\s+/u', ' ', $line->textContent));
                // A fact may be followed by one short instruction that leads to the setting it names.
                $most = $line->getElementsByTagName('a')->length > 0 ? 2 : 1;
                self::assertLessThanOrEqual($most, preg_match_all('/[.?!](?=\s|$)/u', $text), $case . ': one fact in “' . $text . '”');
                self::assertDoesNotMatchRegularExpression('/\b(?:its|by|the) name\b/u', $text, $case . ': a title is never a bare name in “' . $text . '”');
            }
        }
    }

    /** @param list<YourMatchRow> $rows */
    private function renderYours(array $rows, int $total): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => [], 'yours' => $rows, 'groups' => [], 'series' => '', 'total' => $total, 'page' => 1, 'pages' => 1, 'label' => 'Set by You', 'kinds' => [], 'error' => ''],
            'query' => new ReviewMatchesQuery(ReviewMatchesQuery::YOURS, providers: self::PROVIDERS),
        ]);
    }

    /**
     * @param list<ReviewMatchRow> $rows
     * @param array<string, int> $kinds
     * @param array<string, int> $groups The kinds of wrong episode of a view of Media Server Matching.
     */
    private function render(ReviewMatchesQuery $query, array $rows, int $total, string $label = 'No Match', array $kinds = [], array $groups = []): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-content.php', [
            'review' => ['rows' => $rows, 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => [], 'groups' => $groups, 'series' => '', 'total' => $total, 'page' => 1, 'pages' => 1, 'label' => $label, 'kinds' => $kinds, 'error' => ''],
            'query' => $query,
        ]);
    }

    /**
     * A server still applying a new order shows
     * the app's busy icon and Updating in place of any count, its tooltip says why and when Tabularr
     * reads the series again, and the cell opens the dialog, which says the same, in no warning color.
     */
    public function testAServerStillApplyingANewOrderShowsTheBusyIconAndUpdating(): void
    {
        $shows = new \App\Web\Presenters\EpisodeServerShows(2, 'Plex Main', 'plex', 10, 4, 0, true, 'Plex', applyingAt: 'at 10:58 AM');
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-server-cell.php', [
            'serverShows'   => \App\Web\Presenters\EpisodeOrderReviewRow::shownCell($shows, 'plex_main', 'Plex'),
            'serverOpens'   => true,
            'seasonTitleId' => 5,
        ]);

        self::assertStringContainsString('fa-circle-notch fa-spin', $html, 'The busy icon, which Font Awesome stills where the person asked for reduced motion.');
        self::assertStringContainsString('</i> Updating</button>', $html);
        self::assertStringContainsString('data-tooltip="Plex Main is still applying the new order. Tabularr reads this series again at 10:58 AM."', $html);
        self::assertStringContainsString('hx-get="/partials/title/5/server-shows-wrong?connection=plex_main"', $html);
        self::assertStringNotContainsString('pm-reach__wrong', $html);
        self::assertStringNotContainsString('wrong<', $html, 'No count of the files on their way.');
    }

    /**
     * The span a card's server cell stands in, which asks for the cell again when the dialog of the
     * files that server shows wrong read the server, so the cell shows the dialog's own read (round 2
     * item 6), and on `load` too where the server holds a read the Set dialog kept.
     */
    private static function following(int $titleId, string $connection, string $cell, bool $kept = false): string
    {
        $trigger = ($kept ? 'load, ' : '') . 'server-shows-read-' . $titleId . '-' . $connection . ' from:body';

        return '<span hx-get="/partials/title/' . $titleId . '/set-episode-order/shows-now?connection=' . $connection . '&amp;opens=1" hx-trigger="' . $trigger . '" hx-target="this" hx-swap="outerHTML" data-live-morph>' . $cell . '</span>';
    }

}
