<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\MediaServer\Plexmatch\PlexmatchFacts;
use App\MediaServer\Plexmatch\PlexmatchRefusal;
use App\MediaServer\Plexmatch\PlexmatchRule;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReach;
use App\Web\Presenters\EpisodeOrderReaches;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeOrderWayAction;
use App\Web\Presenters\EpisodeServerShows;
use PHPUnit\Framework\TestCase;

/**
 * OWNER-ORDER-CARD-ONE-ORDER: an Episode Matching card opens with no order chosen and says in a
 * sentence only what its season table cannot show, and the order a person clicks gets one panel
 * for each place it has to reach, each saying only Done, a button, Not needed, or Not possible
 * with its reason, naming no other order.
 */
final class EpisodeOrderReachesTest extends TestCase
{
    private const string BEFORE_TVDB_STOP = '2026-11-01';

    private const string AFTER_TVDB_STOP = '2026-12-07';

    /**
     * The reason says what keeps the closest order from having every file at its number, each kind
     * of file counted apart, and the files to review in an order that has every other file at its
     * number. An order that has every file at its number gets no sentence, TMDB's or TheTVDB's,
     * because the card's season table shows it by its count and its Closest tag.
     */
    public function testTheReasonSaysWhatKeepsTheClosestFromEveryFileAndNothingOfAnOrderThatFits(): void
    {
        self::assertSame('', (string) self::row([self::dvd(), self::aired(), self::tvdb()])->reason(), 'A TMDB order that fits gets no sentence.');
        self::assertSame(
            'No order has every file at the same episode number. In the closest, TMDB Aired, 3 files are at another number.',
            (string) self::row([self::aired(best: true), self::tvdb(new EpisodeOrderScore(6, 4, 0, 0, null))])->reason(),
        );
        self::assertSame('', (string) self::row([self::aired(best: true), self::tvdb()])->reason(), 'TheTVDB\'s order that fits where no TMDB order does gets no sentence either.');
        self::assertSame('', (string) self::row([])->reason(), 'A series with no counted order says nothing.');
        self::assertSame(
            'No order has every file at the same episode number. In the closest, TVDB Aired, 5 files are at another number, 2 are to review, and 1 matches no episode.',
            (string) self::row([self::tvdb(new EpisodeOrderScore(2, 5, 2, 1, null))])->reason(),
            'Each kind of file that keeps the closest order from fitting is counted apart.',
        );
        self::assertSame(
            'No order has every file at the same episode number. In the closest, TVDB Aired, 1 file matches no episode.',
            (string) self::row([self::tvdb(new EpisodeOrderScore(9, 0, 0, 1, null))])->reason(),
        );
        self::assertSame(
            '4 files are to review in TVDB Aired, which has every other file at its number.',
            (string) self::row([self::tvdb(new EpisodeOrderScore(8, 0, 2, 0, null, 2))])->reason(),
            'A file to review at its own number is one to review too.',
        );
        self::assertSame(
            '1 file is to review in TVDB Aired, which has every other file at its number.',
            (string) self::row([self::tvdb(new EpisodeOrderScore(9, 0, 1, 0, null))])->reason(),
        );
    }

    /**
     * Whether Tabularr numbers the series by the order that fits, and whether every media server
     * shows it right, the reason says nothing of it, because the Used By icons and each server's
     * column of the season table show it. A server the table has no cell for, such as a Plex server
     * while no In Plex column stands, keeps its own line through wrongOnServers().
     */
    public function testTheReasonSaysNothingOfAnOrderThatFitsWhereverTabularrAndTheServersStand(): void
    {
        $right = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(0), self::plex(0, [0, 1])], [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex')]);
        $wrong = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(0), self::plex(1, [0, 1])], [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex')]);
        $elsewhere = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(1)]);

        self::assertSame('', (string) $right->reason(), 'A series that shows right everywhere needs no sentence.');
        self::assertSame([], $right->wrongOnServers());
        self::assertSame('', (string) $wrong->reason(), 'What a server shows wrong is no part of the reason.');
        self::assertSame(['Plex Main shows 3 files as the wrong episode'], array_column($wrong->wrongOnServers(), 'text'), 'A server with no cell in the table keeps its own line.');
        self::assertSame('', (string) $elsewhere->reason(), 'The Used By icons show that Tabularr numbers the series by another order.');
    }

    public function testTheReasonSaysWhenTvdbListsTheSeriesInARandomOrder(): void
    {
        $row = self::row([self::tvdb(new EpisodeOrderScore(10, 0, 0, 0, null, 10))], randomized: true);

        self::assertSame(
            'TVDB lists this series in a random order, so Tabularr asks a person to check each file. All 10 files are to review in TVDB Aired.',
            (string) $row->reason(),
        );
    }

    public function testThePanelsStandInTheOrderOfThePlacesTheOrderHasToReach(): void
    {
        $row = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(1), self::sonarr(2), self::plex(1, [0, 1]), self::jellyfin(1)]);

        self::assertSame(
            ['Tabularr', 'Plex Main', 'Jellyfin', '.plexmatch Files', 'Files on Disk', 'TMDB'],
            array_map(static fn(EpisodeOrderReach $panel): string => $panel->name, $row->reaches(0, new DateFormatter(), self::AFTER_TVDB_STOP)),
        );
        self::assertSame(
            ['Tabularr', 'Jellyfin', 'Files on Disk', 'TMDB'],
            array_map(static fn(EpisodeOrderReach $panel): string => $panel->name, self::row([self::dvd(), self::aired()], [self::tabularr(1), self::jellyfin(1)])->reaches(0, new DateFormatter())),
            'Only a series Plex shows has a .plexmatch panel.',
        );
        self::assertSame([], self::row([self::dvd()])->reaches(4, new DateFormatter()), 'An order the series no longer has has no panels.');
    }

    public function testTabularrIsDoneOnItsOrderAndOffersSetInTabularrOnAnother(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];

        self::assertSame([EpisodeOrderReach::DONE, null], self::state(self::row($lines, [self::tabularr(0)]), 0, 0));
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::UseOrder], self::state(self::row($lines, [self::tabularr(1)]), 0, 0));
        self::assertSame([EpisodeOrderReach::WORKING, null], self::state(self::row($lines, [self::tabularr(0, EpisodeOrderUser::WAITING)]), 0, 0));
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::UseOrder], self::state(self::row($lines, [self::tabularr(0, EpisodeOrderUser::FAILED)]), 0, 0), 'A fetch that failed offers Set in Tabularr again.');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::UseOrder], self::state(self::row($lines, [self::tabularr(0)]), 2, 0), 'A TVDB order is set in Tabularr as a TMDB order is.');
        $tvdb = self::row($lines, [self::tabularr(0)])->reaches(2, new DateFormatter())[0];
        self::assertSame('Tabularr would number this series by this order, which has all 10 files at the same episode number.', $tvdb->why);
        self::assertSame([EpisodeOrderReach::DONE, null], self::state(self::row($lines, [self::tabularr(2)]), 2, 0));
        self::assertSame([EpisodeOrderReach::WORKING, null], self::state(self::row($lines, [self::tabularr(2, EpisodeOrderUser::WAITING)]), 2, 0));
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::UseOrder], self::state(self::row($lines, [self::tabularr(2, EpisodeOrderUser::FAILED)]), 2, 0), 'A failed fetch of a TVDB order offers Set in Tabularr again.');
    }

    public function testEachPlexIsDoneSetOrNotPossibleWithWhy(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $panel = static fn(EpisodeOrderUser $plex, int $card, string $today = self::AFTER_TVDB_STOP): EpisodeOrderReach => self::row($lines, [self::tabularr(1), $plex])->reaches($card, new DateFormatter(), $today)[1];

        self::assertSame(EpisodeOrderReach::DONE, $panel(self::plex(0, [0, 1]), 0)->state);
        $set = $panel(self::plex(1, [0, 1]), 0);
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::SetInPlex], [$set->state, $set->action]);
        self::assertNotSame('', $set->wish, 'Set in Plex opens with the card\'s order chosen.');
        self::assertSame('Plex does not list this order for this series. Choose an order Plex lists to set it in Plex.', $panel(self::plex(1, [1]), 0)->why);
        self::assertSame(EpisodeOrderReach::NOT_POSSIBLE, $panel(self::plex(1, [1]), 0)->state);
        self::assertSame(EpisodeOrderReach::WORKING, $panel(self::plex(0, [0, 1], EpisodeOrderUser::WAITING), 0)->state);
        self::assertStringStartsWith('Plex lists TMDB\'s orders for a series only after it refreshes the series', $panel(self::plex(1, [], listsRead: false), 0)->why);
        self::assertSame('Plex stopped offering TVDB\'s orders on December 3, 2026.', $panel(self::plex(1, [0, 1, 2]), 2)->why);
        self::assertSame(EpisodeOrderReach::ACTION, $panel(self::plex(1, [0, 1, 2]), 2, self::BEFORE_TVDB_STOP)->state, 'Before the day Plex still offers TVDB\'s orders.');
    }

    /**
     * A server that Tabularr sets the series to one order on is busy on every other order's line too,
     * so neither the card nor Compare Episodes offers a second Set there while the first runs.
     */
    public function testAServerBeingSetIsBusyOnEveryOtherOrder(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Jellyfin', 'Jellyfin is being set to show this series.', 1, EpisodeOrderUser::WAITING))
            ->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', [0, 1], true, wishes: [0 => 'order:dvd', 1 => 'order:aired'], connectionKey: 'jellyfin_1');
        $panels = self::row($lines, [self::tabularr(1), self::plex(0, [0, 1], EpisodeOrderUser::WAITING), $jellyfin])->reaches(1, new DateFormatter(), self::BEFORE_TVDB_STOP);

        $plex = self::named($panels, 'Plex Main');
        self::assertSame([EpisodeOrderReach::WORKING, 'Plex Main is being set to show this series in TMDB DVD, so it can be set to this order once that run ends.'], [$plex->state, $plex->why]);
        $other = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1]), $jellyfin])->reaches(0, new DateFormatter()), 'Jellyfin');
        self::assertSame([EpisodeOrderReach::WORKING, 'Jellyfin is being set to show this series in TMDB Aired, so it can be set to this order once that run ends.'], [$other->state, $other->why]);
        self::assertSame('Tabularr sets this order in Jellyfin.', self::named($panels, 'Jellyfin')->why, 'The order being set says so as before.');
    }

    /**
     * OWNER-ORDER-CARD-ONE-ORDER 4: nothing about the series stands under the panels, so what each
     * server shows of the series stands in that server's panel.
     */
    public function testEachServerPanelSaysWhatTheServerShows(): void
    {
        $servers = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex'), new EpisodeServerShows(7, 'Jellyfin', 'jellyfin', 10, 3, 0, false, 'Jellyfin')];
        $panels = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(1), self::plex(0, [0, 1]), self::jellyfin(1)], $servers)->reaches(0, new DateFormatter());

        self::assertSame(['Plex Main shows all 10 files as the right episode.', false], [self::named($panels, 'Plex Main')->fact, self::named($panels, 'Plex Main')->factWrong]);
        self::assertSame(['Jellyfin shows 3 files as the wrong episode.', true], [self::named($panels, 'Jellyfin')->fact, self::named($panels, 'Jellyfin')->factWrong]);
        self::assertSame('', self::named($panels, 'Tabularr')->fact, 'Only a server has a fact.');
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG: the .plexmatch panel says Not needed only while Plex shows
     * every file right. Where the order Plex shows has every file at its own number and Plex still
     * shows files wrong, it offers Write Files, with the hints for exactly those files.
     */
    public function testThePlexmatchPanelOffersHintsWherePlexShowsFilesWrongInAnOrderThatFits(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $right = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex')];
        $wrong = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 2, 0, true, 'Plex')];

        $notNeeded = self::named(self::row($lines, [self::tabularr(0), self::plex(0, [0, 1])], $right)->reaches(0, new DateFormatter()), '.plexmatch Files');
        self::assertSame(EpisodeOrderReach::NOT_NEEDED, $notNeeded->state);

        $hints = self::named(self::row($lines, [self::tabularr(0), self::plex(0, [0, 1])], $wrong)->reaches(0, new DateFormatter()), '.plexmatch Files');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::WritePlexmatch], [$hints->state, $hints->action]);
        self::assertSame('Every file has its own episode number in this order, but Plex lists the episodes of the 2 files it shows as the wrong episode at other numbers, so no order Plex lists places them right. The hints tell Plex the episode of each of those files alone.', $hints->why);

        $nfo = self::named(self::row($lines, [self::tabularr(0), self::plex(0, [0, 1], readsNfo: true)], $wrong)->reaches(0, new DateFormatter()), '.plexmatch Files');
        self::assertSame(EpisodeOrderReach::NOT_POSSIBLE, $nfo->state);
        $elsewhere = self::named(self::row($lines, [self::tabularr(0), self::plex(1, [0, 1])], $wrong)->reaches(0, new DateFormatter()), '.plexmatch Files');
        self::assertSame(EpisodeOrderReach::NOT_POSSIBLE, $elsewhere->state, 'The hints use the order Plex shows, which is another one than the order of the card.');
        self::assertSame(2, EpisodeOrderReaches::plexmatchFacts(self::row($lines, [self::tabularr(0), self::plex(0, [0, 1])], $wrong), self::BEFORE_TVDB_STOP)->shownWrong);
    }

    /**
     * OWNER-ORDER-CARD-ONE-ORDER 5: Set in Plex says what Plex would show in the card's order,
     * counted as the table counts it, and says before the button when that is fewer files than
     * Plex shows right now. Where Plex shows TheTVDB's order and the card's order has every file,
     * the panel says why to set it now, which a line under the panels said before.
     */
    public function testSetInPlexSaysWhatPlexWouldShowAndWarnsWhenItIsFewer(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $right = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex')];

        $fewer = self::named(self::row($lines, [self::tabularr(1), self::plex(0, [0, 1])], $right)->reaches(1, new DateFormatter()), 'Plex Main');
        self::assertSame([EpisodeOrderReach::ACTION, 'Plex Main would show 7 of the 10 files as the right episode.'], [$fewer->state, $fewer->why]);
        self::assertSame('Plex Main would show fewer files as the right episode in this order than it shows now.', $fewer->warn);

        $switch = self::named(self::row($lines, [self::tabularr(1), self::plex(2, [0, 1, 2])], $right)->reaches(0, new DateFormatter(), self::AFTER_TVDB_STOP), 'Plex Main');
        self::assertSame(
            ['Plex Main would show all 10 files as the right episode.', 'Plex stopped offering TVDB\'s orders on December 3, 2026, so set this order while Plex still shows every file as the right episode.'],
            [$switch->why, $switch->after],
            'The count from Plex\'s own list replaces the first sentence alone.',
        );
        self::assertSame('', $switch->warn);

        $wrongNow = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 4, 0, true, 'Plex')];
        $better = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1])], $wrongNow)->reaches(0, new DateFormatter()), 'Plex Main');
        self::assertSame(['Plex Main would show all 10 files as the right episode.', ''], [$better->why, $better->warn]);
    }

    /**
     * Plex keeps the numbers of a .plexmatch Tabularr wrote after another order is set, so Set in
     * Plex says before its button that it empties those hints, and says nothing of them on the
     * order the hints hold.
     */
    public function testSetInPlexSaysBeforeTheSetThatItEmptiesTheHintsOfAnotherOrder(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $right = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex')];
        $hinted = self::row($lines, [self::tabularr(1), self::plex(1, [0, 1])], $right, hintsOrder: 'tmdbAiring');

        $dvd = self::named($hinted->reaches(0, new DateFormatter()), 'Plex Main');
        self::assertSame(EpisodeOrderReach::ACTION, $dvd->state);
        self::assertSame(
            'Tabularr wrote a .plexmatch file that gives the files of this series their episodes in TMDB Aired, and Plex keeps those episodes in another order, so Set in Plex empties that file and has Plex scan the series\' folder again.',
            $dvd->warn,
        );

        $tvdb = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1])], $right, hintsOrder: 'tvdbDvd')->reaches(0, new DateFormatter()), 'Plex Main');
        self::assertStringContainsString('in another order, and Plex keeps', $tvdb->warn, 'An order no line of the card holds is named as another order.');

        $same = self::named(self::row($lines, [self::tabularr(1), self::plex(0, [0, 1])], $right, hintsOrder: 'tmdbAiring')->reaches(1, new DateFormatter()), 'Plex Main');
        self::assertStringNotContainsString('.plexmatch', $same->warn, 'The order the hints hold keeps them.');
        $none = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1])], $right)->reaches(0, new DateFormatter()), 'Plex Main');
        self::assertSame('', $none->warn);
    }

    /** OWNER-ORDER-CARD-ONE-ORDER 5: Set in Tabularr says what it does for the card's order. */
    public function testSetInTabularrSaysWhatTheOrderWouldDo(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];

        self::assertSame('Tabularr would number this series by this order, which has all 10 files at the same episode number.', self::row($lines, [self::tabularr(1)])->reaches(0, new DateFormatter())[0]->why);
        self::assertSame('Tabularr would number this series by this order, which has 7 of the 10 files at the same episode number, and 3 at another number.', self::row($lines, [self::tabularr(0)])->reaches(1, new DateFormatter())[0]->why);
        self::assertSame('Tabularr numbers this series by this order, which has 7 of the 10 files at the same episode number, and 3 at another number.', self::row($lines, [self::tabularr(1)])->reaches(1, new DateFormatter())[0]->why, 'Done says how good the order is for the series too.');
    }

    /**
     * OWNER-ORDER-CARD-ONE-ORDER 3: while Tabularr has not read the order Plex shows the series in,
     * the .plexmatch panel says so rather than calling it another order.
     */
    public function testThePlexmatchPanelSaysWhenTabularrHasNotReadThePlexOrder(): void
    {
        $unread = (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series in its library\'s default order, which Tabularr has not read yet.', null, orderUnread: true))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0, 1], true);
        $panel = self::named(self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(1), $unread])->reaches(1, new DateFormatter()), '.plexmatch Files');

        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, null], [$panel->state, $panel->action]);
        self::assertSame('Tabularr has not read the order Plex shows this series in yet, so it cannot tell whether hints would help. Get Latest from Plex reads it.', $panel->why);
    }

    /**
     * OWNER-ORDER-CARD-ONE-ORDER 5: a Jellyfin or Emby server that reads the series' episodes from
     * TheTVDB offers none of TMDB's orders under Display order, so its panel says where the choice is.
     */
    public function testADisplayOrderServerThatReadsAnotherProviderSaysSo(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $row = self::row($lines, [self::tabularr(1), self::jellyfin(2, 'TVDB')]);

        $tmdb = self::named($row->reaches(1, new DateFormatter()), 'Jellyfin');
        self::assertSame(EpisodeOrderReach::NOT_POSSIBLE, $tmdb->state);
        self::assertSame('Jellyfin reads the episodes of this series from TVDB, so its display orders are TVDB\'s. To show it in a TMDB order, put TMDB first among the episode metadata downloaders of its library in Jellyfin, and refresh the series. Tabularr can then set this order in Jellyfin.', $tmdb->why);
        self::assertSame(EpisodeOrderReach::DONE, self::named($row->reaches(2, new DateFormatter(), self::AFTER_TVDB_STOP), 'Jellyfin')->state);
    }

    /**
     * K2: Set in Jellyfin and Set in Emby set a series' Display order to the card's order wherever
     * the server lists it, and the panel says why not where it does not.
     */
    public function testJellyfinIsDoneOnItsDisplayOrderAndOffersItsSetForAnOrderItLists(): void
    {
        $lines = [self::dvd(), self::aired()];

        self::assertSame(EpisodeOrderReach::DONE, self::named(self::row($lines, [self::jellyfin(0)])->reaches(0, new DateFormatter()), 'Jellyfin')->state);

        $set = self::named(self::row($lines, [self::jellyfin(0, lists: [0, 1], wishes: [1 => 'library'])])->reaches(1, new DateFormatter()), 'Jellyfin');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::SetInPlex, 'library', 'jellyfin_1', 'Set in Jellyfin…'], [$set->state, $set->action, $set->wish, $set->connection, $set->setLabel()]);
        self::assertSame('Jellyfin would show 7 of the 10 files as the right episode.', $set->why);

        $unread = self::named(self::row($lines, [self::jellyfin(1)])->reaches(0, new DateFormatter()), 'Jellyfin');
        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, 'Tabularr has not read the orders Jellyfin offers for this series yet, and the next sync of Jellyfin reads them.'], [$unread->state, $unread->why]);

        $group = self::named(self::row($lines, [self::jellyfin(1, lists: [1])])->reaches(0, new DateFormatter()), 'Jellyfin');
        self::assertSame(
            [EpisodeOrderReach::NOT_POSSIBLE, 'Jellyfin\'s Display order names a kind of order, such as DVD, and shows TMDB\'s group of that kind, so Tabularr sets one of TMDB\'s groups there only when it is the one DVD or Absolute group TMDB has for this series.'],
            [$group->state, $group->why],
        );
        $emby = (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', 1))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 8, 'Emby', [1], true);
        self::assertSame(
            'Emby\'s Display order names a kind of order, such as DVD, and not one of TMDB\'s episode groups, and nothing Emby answers says which group of the kind it shows, so Tabularr does not set this order in Emby.',
            self::named(self::row($lines, [$emby])->reaches(0, new DateFormatter()), 'Attic')->why,
        );

        $unlisted = self::named(self::row($lines, [self::jellyfin(0, lists: [0])])->reaches(1, new DateFormatter()), 'Jellyfin');
        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, 'Jellyfin does not list this order under Display order for this series.'], [$unlisted->state, $unlisted->why]);

        // TMDB's and TVDB's aired orders are both the Aired display order, so a Set on TVDB Aired while Jellyfin shows TMDB Aired would change nothing.
        $same = self::named(self::row([self::aired(), self::tvdb()], [self::jellyfin(0, lists: [0, 1], wishes: [0 => 'library', 1 => 'library'])])->reaches(1, new DateFormatter()), 'Jellyfin');
        self::assertSame(
            [EpisodeOrderReach::NOT_POSSIBLE, null, 'Jellyfin already shows this series in the display order this order needs, and in that display order it shows the order of the provider it reads the series\' episodes from. To show it in a TVDB order, put TVDB first among the episode metadata downloaders of its library in Jellyfin, and refresh the series.'],
            [$same->state, $same->action, $same->why],
        );
    }

    /**
     * K2: Emby keeps a watched mark on the episode number, so Set in Emby on Absolute warns where
     * the files carry more than one season, and nowhere else.
     */
    public function testSetInEmbyWarnsBeforeAbsoluteOnFilesOfSeveralSeasons(): void
    {
        $lines = [self::aired(best: true), self::line('Absolute', 'absolute:', new EpisodeOrderScore(4, 6, 0, 0, null))];
        $emby = (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 8, 'Emby', [0, 1], true, wishes: [1 => 'order:Absolute'], connectionKey: 'emby_1');
        $warning = 'Emby keeps a watched mark on the episode number, and in Absolute the files of later seasons take the numbers of season one, so their marks move to other files and Emby hides some of the files as duplicates.';

        self::assertSame($warning, self::named(self::row($lines, [$emby], onDisk: [1 => 5, 2 => 5])->reaches(1, new DateFormatter()), 'Attic')->warn);
        self::assertSame('', self::named(self::row($lines, [$emby], onDisk: [1 => 10])->reaches(1, new DateFormatter()), 'Attic')->warn, 'Files of one season keep their numbers.');
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', [0, 1], true, wishes: [1 => 'order:absolute'], connectionKey: 'jellyfin_1');
        self::assertSame('', self::named(self::row($lines, [$jellyfin], onDisk: [1 => 5, 2 => 5])->reaches(1, new DateFormatter()), 'Den')->warn, 'Jellyfin keeps a mark on the file.');
    }

    /**
     * Write Them Anyway queued a run that wrote nothing where Plex lists an order that fits
     * (PlexmatchRefusal::AnotherOrderFits). The panel says Not needed there with no button.
     */
    public function testThePlexmatchPanelSaysNotNeededWherePlexListsAnOrderThatFits(): void
    {
        $row = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(1), self::plex(1, [0, 1])]);
        $panel = self::named($row->reaches(1, new DateFormatter()), '.plexmatch Files');

        self::assertSame(PlexmatchRefusal::AnotherOrderFits, PlexmatchRule::refusal(self::facts($row))?->refusal);
        self::assertSame([EpisodeOrderReach::NOT_NEEDED, null], [$panel->state, $panel->action]);
        self::assertSame('Plex lists an order that has every file at its own episode number, so Tabularr writes no .plexmatch file.', $panel->why);
    }

    public function testThePlexmatchPanelOffersItsButtonOnlyOnTheOrderPlexShows(): void
    {
        $row = self::row([self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null))], [self::tabularr(0), self::plex(0, [0, 1])]);

        $shown = self::named($row->reaches(0, new DateFormatter()), '.plexmatch Files');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::WritePlexmatch], [$shown->state, $shown->action]);
        $other = self::named($row->reaches(1, new DateFormatter()), '.plexmatch Files');
        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, 'The hints use the order Plex shows the series in, and that is not this order.'], [$other->state, $other->why]);
    }

    /**
     * The proof of the panel's promise: over every mix of the orders Plex shows and lists, their
     * counts, and the libraries' NFO reading, the panel offers Write .plexmatch Files only where
     * {@see PlexmatchRule}, which the decider asks too, plans a file.
     */
    public function testThePlexmatchPanelNeverOffersAButtonWhereTheDeciderWouldRefuse(): void
    {
        $scores = [new EpisodeOrderScore(10, 0, 0, 0, null), new EpisodeOrderScore(7, 3, 0, 0, null), new EpisodeOrderScore(4, 6, 0, 0, null), null];
        $offered = 0;
        foreach ($scores as $first) {
            foreach ($scores as $second) {
                foreach ([0, 1, 2] as $shown) {
                    foreach ([[0], [1], [0, 1], [0, 1, null]] as $lists) {
                        foreach ([false, true] as $readsNfo) {
                            $lines = [self::line('Aired', 'aired:', $first, best: true), self::line('DVD', 'dvd:', $second), self::tvdb()];
                            $row = self::row($lines, [self::tabularr(0), self::plex($shown, $lists, readsNfo: $readsNfo)]);
                            foreach ([0, 1, 2] as $card) {
                                $panel = self::named($row->reaches($card, new DateFormatter()), '.plexmatch Files');
                                if ($panel->action === null) {
                                    continue;
                                }
                                $offered++;
                                self::assertNull(PlexmatchRule::refusal(self::facts($row)), 'A button where the decider refuses.');
                                self::assertSame($shown, $card, 'A button for an order Plex does not show.');
                            }
                        }
                    }
                }
            }
        }
        self::assertGreaterThan(0, $offered, 'Some mix offers the button.');
    }

    public function testTheFilesAreRenamedOnlyToTheOrderTabularrUses(): void
    {
        $lines = [self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null))];

        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::Rename], self::state(self::row($lines, [self::tabularr(0)]), 0, 1));
        self::assertSame('Set this order in Tabularr first, because a rename gives the files the numbers of the order Tabularr uses.', self::row($lines, [self::tabularr(1)])->reaches(0, new DateFormatter())[1]->why);
        self::assertSame('Sonarr manages this series and would rename the files back.', self::row($lines, [self::tabularr(0)], managedBy: 'Sonarr')->reaches(0, new DateFormatter())[1]->why);
        self::assertSame([EpisodeOrderReach::NOT_NEEDED, null], self::state(self::row([self::dvd()], [self::tabularr(0)]), 0, 1));
    }

    public function testTheFilesAreRenamedToATvdbOrderTabularrUsesAsToATmdbOne(): void
    {
        $lines = [self::aired(best: true), self::tvdb(new EpisodeOrderScore(5, 5, 0, 0, null))];
        $files = static fn(EpisodeOrderReviewRow $row): EpisodeOrderReach => self::named($row->reaches(1, new DateFormatter()), 'Files on Disk');

        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::Rename, 'It gives 5 files the numbers of this order.'], [$files(self::row($lines, [self::tabularr(1)]))->state, $files(self::row($lines, [self::tabularr(1)]))->action, $files(self::row($lines, [self::tabularr(1)]))->why]);
        self::assertSame('Set this order in Tabularr first, because a rename gives the files the numbers of the order Tabularr uses.', $files(self::row($lines, [self::tabularr(0)]))->why);
    }

    /**
     * Every one of TVDB's orders, such as TVDB DVD beside TVDB Aired, gets the panels of a TVDB
     * order: Plex cannot be set to it once Plex stopped offering TVDB's orders, and its provider
     * panel opens the series on TVDB.
     */
    public function testEveryTvdbOrderGetsThePanelsOfATvdbOrder(): void
    {
        $dvd = new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 10], new EpisodeOrderScore(5, 5, 0, 0, null), false);
        $row = self::row([self::aired(best: true), self::tvdb(), $dvd], [self::tabularr(0), self::plex(0, [0])]);
        $panels = $row->reaches(2, new DateFormatter(), self::AFTER_TVDB_STOP);

        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, EpisodeOrderLine::tvdbInPlexTooltip(new DateFormatter(), self::AFTER_TVDB_STOP)], [self::named($panels, 'Plex Main')->state, self::named($panels, 'Plex Main')->why]);
        self::assertSame(['TVDB', 'https://thetvdb.com/series/dark'], [self::named($panels, 'TVDB')->name, self::named($panels, 'TVDB')->url]);
    }

    public function testTheProviderPanelLinksToWhereTheOrderIsCorrected(): void
    {
        $lines = [self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null)), self::tvdb(new EpisodeOrderScore(5, 5, 0, 0, null))];
        $row = self::row($lines, [self::tabularr(0)]);
        $at = static fn(int $card): EpisodeOrderReach => $row->reaches($card, new DateFormatter())[2];

        self::assertSame('https://www.themoviedb.org/tv/1396/seasons', $at(0)->url);
        self::assertSame('https://www.themoviedb.org/tv/1396/episode_group/5eb730', $at(1)->url);
        self::assertSame(['TVDB', 'https://thetvdb.com/series/dark'], [$at(2)->name, $at(2)->url]);
        self::assertSame(EpisodeOrderReach::NOT_NEEDED, self::row([self::dvd()], [self::tabularr(0)])->reaches(0, new DateFormatter())[2]->state);
    }

    public function testNoPanelNamesAnOrderButTheCards(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb(new EpisodeOrderScore(5, 5, 0, 0, null))];
        $row = self::row($lines, [self::tabularr(1), self::sonarr(2), self::plex(2, [0, 1, 2]), self::jellyfin(1)]);
        foreach ([0, 1, 2] as $card) {
            foreach ($row->reaches($card, new DateFormatter(), self::AFTER_TVDB_STOP) as $panel) {
                foreach ($lines as $index => $line) {
                    if ($index !== $card) {
                        self::assertStringNotContainsString($line->name(), $panel->why . ' ' . $panel->warn . ' ' . $panel->fact, $panel->name . ' on ' . $lines[$card]->name());
                    }
                }
            }
        }
    }

    /**
     * OWNER-ORDER-FOUND-PLEX-DONE-WITH-WRONG-FILES 1: a server that shows the series in the card's
     * order but shows some of its files as the wrong episode is not done. Its panel points to an
     * order the server lists that has every file at its number, with that order's Set, and where the
     * server lists none, says what a person does in the server.
     */
    public function testAServerThatShowsFilesWrongInTheCardsOrderIsNeverDone(): void
    {
        $lines = [self::line('Aired', 'aired:', new EpisodeOrderScore(10, 0, 0, 0, null)), self::tvdb()];
        $wrong = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 2, 0, true, 'Plex')];

        $plex = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0])], $wrong)->reaches(1, new DateFormatter(), self::AFTER_TVDB_STOP), 'Plex Main');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::SetInPlex], [$plex->state, $plex->action]);
        self::assertSame($lines[0]->plexWish(\App\MetadataProvider\Models\ExternalIdScheme::Tmdb), $plex->wish, 'Its Set opens on the order that has every file.');
        self::assertSame('Plex Main shows this series in this order, which Plex no longer offers, and shows 2 files as the wrong episode in it. Plex Main lists TMDB Aired, which has all 10 files at the same episode number, so set TMDB Aired in Plex.', $plex->why);

        $none = self::named(self::row([self::tvdb()], [self::tabularr(0), self::plex(0, [])], $wrong)->reaches(0, new DateFormatter(), self::AFTER_TVDB_STOP), 'Plex Main');
        self::assertSame([EpisodeOrderReach::CHECK, null, 'Check in Plex'], [$none->state, $none->action, $none->stateWords()]);
        self::assertSame('Plex Main shows this series in this order, which Plex no longer offers, and shows 2 files as the wrong episode in it, and Plex Main lists no other order that has every file at its number. Choose Refresh Metadata from the series\' menu in Plex, which reads its episodes again.', $none->why);

        $jellyfinWrong = [new EpisodeServerShows(7, 'Jellyfin', 'jellyfin', 10, 3, 0, false, 'Jellyfin')];
        $jellyfin = self::named(self::row([self::dvd(), self::aired()], [self::jellyfin(0, lists: [0], wishes: [0 => 'order:dvd'])], $jellyfinWrong)->reaches(0, new DateFormatter()), 'Jellyfin');
        self::assertSame([EpisodeOrderReach::CHECK, 'Check in Jellyfin'], [$jellyfin->state, $jellyfin->stateWords()]);
        self::assertSame('Jellyfin shows this series in this order and shows 3 files as the wrong episode in it, and Jellyfin lists no other order that has every file at its number. Refresh the series\' metadata in Jellyfin and choose to replace all of it, which reads its episodes again.', $jellyfin->why);
    }

    public function testEverythingIsDoneWhereTheOrderShowsRightEverywhere(): void
    {
        $row = self::row([self::dvd(), self::aired()], [self::tabularr(0), self::plex(0, [0, 1]), self::jellyfin(0)]);

        self::assertSame(
            [EpisodeOrderReach::DONE, EpisodeOrderReach::DONE, EpisodeOrderReach::DONE, EpisodeOrderReach::NOT_NEEDED, EpisodeOrderReach::NOT_NEEDED, EpisodeOrderReach::NOT_NEEDED],
            array_map(static fn(EpisodeOrderReach $panel): string => $panel->state, $row->reaches(0, new DateFormatter())),
        );
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG 8.1: an order whose files are not counted yet says so in
     * every panel, and Tabularr's panel offers Fetch Other Orders, which counts them. No panel
     * advises a Set, a rename, or a correction from counts the order does not have, and none says
     * "all 0 files".
     */
    public function testAnOrderNotCountedYetSaysSoInEveryPanelAndOffersFetchOtherOrders(): void
    {
        $lines = [self::aired(best: true), self::line('DVD', 'dvd:5eb730', null)];
        $servers = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex'), new EpisodeServerShows(7, 'Jellyfin', 'jellyfin', 10, 0, 0, false, 'Jellyfin')];
        $panels = self::row($lines, [self::tabularr(0), self::plex(0, [0, 1]), self::jellyfin(0, lists: [0, 1], wishes: [0 => 'order:aired', 1 => 'order:dvd'])], $servers)->reaches(1, new DateFormatter());

        $tabularr = self::named($panels, 'Tabularr');
        self::assertSame([EpisodeOrderReach::NOT_COUNTED, EpisodeOrderWayAction::FetchOrders, 'Not counted'], [$tabularr->state, $tabularr->action, $tabularr->stateWords()]);
        self::assertSame('Tabularr has not counted your files in this order yet, so it cannot tell what this order would do. Fetch Other Orders counts them.', $tabularr->why);
        foreach ($panels as $panel) {
            self::assertSame(EpisodeOrderReach::NOT_COUNTED, $panel->state, $panel->name . ' says the order is not counted.');
            self::assertStringNotContainsString('0 files', $panel->why . $panel->warn . $panel->after, $panel->name);
            if ($panel->name !== 'Tabularr') {
                self::assertNull($panel->action, $panel->name . ' advises nothing from counts it does not have.');
            }
        }
        self::assertSame('Tabularr has not counted your files in this order yet, so it cannot tell what Plex Main would show in it.', self::named($panels, 'Plex Main')->why);
        self::assertSame('Tabularr has not counted your files in this order yet, so it cannot tell what Jellyfin would show in it.', self::named($panels, 'Jellyfin')->why);
        self::assertSame('Tabularr has not counted your files in this order yet, so it cannot tell whether Plex needs hints for it.', self::named($panels, '.plexmatch Files')->why);
        self::assertSame('Tabularr has not counted your files in this order yet, so it cannot tell whether a rename would help.', self::named($panels, 'Files on Disk')->why);
        self::assertSame('Tabularr has not counted your files in this order yet, so it cannot tell whether TMDB needs a correction.', self::named($panels, 'TMDB')->why);

        $done = self::row($lines, [self::tabularr(1)])->reaches(1, new DateFormatter())[0];
        self::assertSame([EpisodeOrderReach::DONE, 'Tabularr numbers this series by this order.'], [$done->state, $done->why], 'Done names no count it does not have.');
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG 8.1: a series with only specials on disk has a total of 0 in
     * every order, which no fetch changes, so every panel says so and none offers an action.
     */
    public function testASeriesWithOnlySpecialsOnDiskGetsNoAdviceFromItsCounts(): void
    {
        $empty = new EpisodeOrderScore(0, 0, 0, 0, null);
        $lines = [self::line('Aired', 'aired:', $empty, best: true), self::line('DVD', 'dvd:5eb730', $empty)];
        $panels = self::row($lines, [self::tabularr(0), self::plex(0, [0, 1])], onDisk: [0 => 3])->reaches(1, new DateFormatter());

        foreach ($panels as $panel) {
            self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, null], [$panel->state, $panel->action], $panel->name);
            self::assertStringNotContainsString('0 files', $panel->why, $panel->name);
        }
        self::assertSame('Every file of this series on disk is a special, and Tabularr counts no special in an order, so it cannot tell what this order would do.', self::named($panels, 'Tabularr')->why);
        self::assertSame('Every file of this series on disk is a special, and Tabularr counts no special in an order, so it cannot tell whether TMDB needs a correction.', self::named($panels, 'TMDB')->why);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG 8.2: while Tabularr fetches the episodes of the order a
     * person set, the Files on Disk panel says the rename is offered once Tabularr has them, rather
     * than to set the order in Tabularr first.
     */
    public function testTheFilesPanelSaysTheRenameWaitsWhileTabularrFetchesTheOrder(): void
    {
        $lines = [self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null))];
        $files = self::named(self::row($lines, [self::tabularr(1, EpisodeOrderUser::WAITING)])->reaches(1, new DateFormatter()), 'Files on Disk');

        self::assertSame([EpisodeOrderReach::NOT_YET, null, 'Not yet'], [$files->state, $files->action, $files->stateWords()]);
        self::assertSame('Tabularr fetches the episodes of this series in this order, and Rename Files is offered once it has them.', $files->why);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG 8.3: Rename Files gives the files the numbers of Tabularr's
     * order, so before its button the panel names each media server that shows the series in
     * another order and would show fewer files as the right episode after the rename, as Set in
     * Plex's warning does.
     */
    public function testRenameFilesNamesEachServerThatWouldShowFewerFilesRight(): void
    {
        $lines = [self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null))];
        $servers = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex'), new EpisodeServerShows(7, 'Jellyfin', 'jellyfin', 10, 1, 0, false, 'Jellyfin')];
        $users = [self::tabularr(1), self::plex(0, [0, 1]), self::jellyfin(0, lists: [0, 1], wishes: [0 => 'order:aired', 1 => 'order:dvd'])];

        $files = self::named(self::row($lines, $users, $servers)->reaches(1, new DateFormatter()), 'Files on Disk');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::Rename], [$files->state, $files->action]);
        self::assertSame('Plex Main and Jellyfin show this series in another order, so they would show fewer files as the right episode after the rename than they show now. Set this order in them too.', $files->warn);

        $same = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1])], [$servers[0]])->reaches(1, new DateFormatter()), 'Files on Disk');
        self::assertSame('', $same->warn, 'A server that shows the series in this order shows more files right after the rename.');
        $one = self::named(self::row($lines, [self::tabularr(1), self::plex(0, [0, 1])], [$servers[0]])->reaches(1, new DateFormatter()), 'Files on Disk');
        self::assertSame('Plex Main shows this series in another order, so it would show fewer files as the right episode after the rename than it shows now. Set this order in it too.', $one->warn);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG 8.4: where Plex has not listed TMDB's orders for the series
     * yet, its panel offers Tabularr's own refresh of the series in Plex, and says what a person
     * does in Plex only where Tabularr cannot ask, because it knows no connection for the server.
     */
    public function testPlexOffersTabularrsRefreshWhereItHasNotListedTmdbsOrders(): void
    {
        $lines = [self::dvd(), self::aired()];

        $refresh = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [], listsRead: false, connectionKey: 'plex_main')])->reaches(0, new DateFormatter()), 'Plex Main');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::RefreshInPlex, 'plex_main'], [$refresh->state, $refresh->action, $refresh->connection]);
        self::assertSame('Plex lists TMDB\'s orders for a series only after it refreshes the series. Refresh in Plex asks Plex to do that, and the next sync of Plex Main reads the orders it lists.', $refresh->why);

        $byHand = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [], listsRead: false)])->reaches(0, new DateFormatter()), 'Plex Main');
        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, null], [$byHand->state, $byHand->action]);
        self::assertSame('Plex lists TMDB\'s orders for a series only after it refreshes the series, so choose Refresh Metadata from the series\' menu in Plex, and the next sync of Plex Main reads the orders it lists.', $byHand->why);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG 8.5: where Plex shows the series in an order with files
     * wrong and lists another order that has every file at its number, the .plexmatch panel names
     * that order and leads to its Set in Plex. Not needed stays only where Plex shows every file right.
     */
    public function testThePlexmatchPanelLeadsToTheSetOfTheOrderPlexListsThatFits(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $wrong = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex')];
        $row = self::row($lines, [self::tabularr(1), self::plex(1, [0, 1], connectionKey: 'plex_main')], $wrong);
        $panel = self::named($row->reaches(1, new DateFormatter()), '.plexmatch Files');

        self::assertSame(PlexmatchRefusal::AnotherOrderFits, PlexmatchRule::refusal(self::facts($row))?->refusal);
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::SetInPlex, 'plex_main'], [$panel->state, $panel->action, $panel->connection]);
        self::assertSame($lines[0]->plexWish(\App\MetadataProvider\Models\ExternalIdScheme::Tmdb), $panel->wish, 'Its Set opens on the order that has every file.');
        self::assertSame('Plex lists TMDB DVD, which has all 10 files at the same episode number, so set TMDB DVD in Plex rather than write hints.', $panel->why);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG: where the order Plex shows has every file at its number,
     * Plex shows files of it wrong, and Plex lists another order that has every file at its number
     * too, the .plexmatch panel names that order first, as the Plex panel does, and offers the hints
     * for where Plex still shows the files wrong there, rather than say no order places them right.
     */
    public function testThePlexmatchPanelNamesAnotherFittingOrderBeforeItsHints(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $wrong = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 2, 0, true, 'Plex')];
        $panel = self::named(self::row($lines, [self::tabularr(2), self::plex(2, [0, 1, 2])], $wrong)->reaches(2, new DateFormatter(), self::AFTER_TVDB_STOP), '.plexmatch Files');

        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::WritePlexmatch], [$panel->state, $panel->action]);
        self::assertSame('Every file has its own episode number in this order, but Plex shows 2 files as the wrong episode. Plex lists TMDB DVD, which has every file at its number too, so set TMDB DVD in Plex first. Where Plex still shows the files wrong there, the hints tell Plex the episode of each of those files alone.', $panel->why);
    }

    /**
     * EPISODE-MATCHING-DIALOG-ROWS 4: a TVDB order Plex still lists counts as one that fits only
     * before the day Plex stopped offering TheTVDB's orders, as the Plex panel says, so from that day
     * on the .plexmatch panel offers the hints that Write .plexmatch Files then writes.
     */
    public function testATvdbOrderPlexListsFitsOnlyBeforeTheDayPlexStoppedOfferingIt(): void
    {
        $row = self::row([self::aired(best: true), self::tvdb()], [self::tabularr(0), self::plex(0, [0, 1], connectionKey: 'plex_main')], [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex')]);

        self::assertSame('TVDB Aired', EpisodeOrderReaches::plexmatchFacts($row, self::BEFORE_TVDB_STOP)->fittingListed);
        self::assertSame('', EpisodeOrderReaches::plexmatchFacts($row, self::AFTER_TVDB_STOP)->fittingListed);
        $panel = self::named($row->reaches(0, new DateFormatter(), self::AFTER_TVDB_STOP), '.plexmatch Files');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderWayAction::WritePlexmatch], [$panel->state, $panel->action]);
    }

    private static function facts(EpisodeOrderReviewRow $row): PlexmatchFacts
    {
        return EpisodeOrderReaches::plexmatchFacts($row, self::BEFORE_TVDB_STOP);
    }

    /** @return array{string, EpisodeOrderWayAction|null} */
    private static function state(EpisodeOrderReviewRow $row, int $card, int $index): array
    {
        $panel = $row->reaches($card, new DateFormatter())[$index];

        return [$panel->state, $panel->action];
    }

    /** @param list<EpisodeOrderReach> $panels */
    private static function named(array $panels, string $name): EpisodeOrderReach
    {
        $panel = array_find($panels, static fn(EpisodeOrderReach $one): bool => $one->name === $name);
        self::assertNotNull($panel, $name);

        return $panel;
    }

    private static function dvd(?EpisodeOrderScore $score = null): EpisodeOrderLine
    {
        return self::line('DVD', 'dvd:5eb730', $score ?? new EpisodeOrderScore(10, 0, 0, 0, null), best: true);
    }

    private static function aired(bool $best = false): EpisodeOrderLine
    {
        return self::line('Aired', 'aired:', new EpisodeOrderScore(7, 3, 0, 0, null), best: $best);
    }

    private static function tvdb(?EpisodeOrderScore $score = null): EpisodeOrderLine
    {
        return new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 10], $score ?? new EpisodeOrderScore(10, 0, 0, 0, null), true);
    }

    private static function line(string $label, string $value, ?EpisodeOrderScore $score, bool $best = false): EpisodeOrderLine
    {
        return new EpisodeOrderLine('themoviedb', 'TMDB', $label, $value, [1 => 10], $score, false, best: $best);
    }

    private static function tabularr(int $line, string $state = ''): EpisodeOrderUser
    {
        return new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by it.', $line, $state);
    }

    private static function sonarr(int $line): EpisodeOrderUser
    {
        return new EpisodeOrderUser('sonarr', 'Sonarr', 'Sonarr numbers the files.', $line);
    }

    /** @param list<int|null> $lists */
    private static function plex(int $line, array $lists, string $state = '', bool $listsRead = true, bool $readsNfo = false, string $connectionKey = ''): EpisodeOrderUser
    {
        return (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series.', $line, $state))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', $lists, $listsRead, $readsNfo, connectionKey: $connectionKey);
    }

    /**
     * @param list<int>|null $lists the orders the server lists, or null while no sync read them
     * @param array<int, string> $wishes
     */
    private static function jellyfin(int $line, string $readsFrom = '', ?array $lists = null, array $wishes = []): EpisodeOrderUser
    {
        return (new EpisodeOrderUser('jellyfin', 'Jellyfin', 'Jellyfin shows this series.', $line, readsFrom: $readsFrom))
            ->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', $lists ?? [], $lists !== null, wishes: $wishes, connectionKey: 'jellyfin_1');
    }

    /**
     * @param list<EpisodeOrderLine> $lines
     * @param list<EpisodeOrderUser> $usedBy
     * @param list<EpisodeServerShows> $servers
     * @param array<int, int> $onDisk
     */
    private static function row(array $lines, array $usedBy = [], array $servers = [], string $managedBy = '', array $onDisk = [1 => 10], bool $randomized = false, string $hintsOrder = ''): EpisodeOrderReviewRow
    {
        return new EpisodeOrderReviewRow(
            1,
            'Dark',
            2017,
            '/tv/Dark',
            'ended',
            EpisodeOrderGroup::Needs,
            $onDisk,
            $lines,
            '',
            '',
            '',
            false,
            true,
            orderRandomized: $randomized,
            tmdbService: 'themoviedb',
            tmdbId: '1396',
            servers: $servers,
            managedBy: $managedBy,
            tvdbUrl: 'https://thetvdb.com/series/dark',
            tvdbId: '121361',
            usedBy: $usedBy,
            hintsOrder: $hintsOrder,
        );
    }
}
