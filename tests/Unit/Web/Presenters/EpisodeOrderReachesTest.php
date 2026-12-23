<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\MediaServer\Plexmatch\PlexmatchFacts;
use App\MediaServer\Plexmatch\PlexmatchRule;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderPanelAction;
use App\Web\Presenters\EpisodeOrderReach;
use App\Web\Presenters\EpisodeOrderReaches;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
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
    /**
     * The reason says what keeps the closest order from having every episode at its number, each kind
     * of episode counted apart, and the episodes to review in an order that has every other episode at
     * its number, so every form of it counts episodes, one and many alike.
     * An order that has every file at its number gets no sentence, TMDB's or TheTVDB's,
     * because the card's season table shows it by its count and its Closest tag.
     */
    public function testTheReasonSaysWhatKeepsTheClosestFromEveryFileAndNothingOfAnOrderThatFits(): void
    {
        self::assertSame('', (string) self::row([self::dvd(), self::aired(), self::tvdb()])->reason(), 'A TMDB order that fits gets no sentence.');
        self::assertSame(
            'No order has every episode at the same episode number. In the closest, TMDB Aired, 3 episodes are at another number.',
            (string) self::row([self::aired(best: true), self::tvdb(new EpisodeOrderScore(6, 4, 0, 0, null))])->reason(),
        );
        self::assertSame('', (string) self::row([self::aired(best: true), self::tvdb()])->reason(), 'TheTVDB\'s order that fits where no TMDB order does gets no sentence either.');
        self::assertSame('', (string) self::row([])->reason(), 'A series with no counted order says nothing.');
        self::assertSame(
            'No order has every episode at the same episode number. In the closest, TVDB Aired, 5 episodes are at another number, 2 are to review, and 1 is not in this order.',
            (string) self::row([self::tvdb(new EpisodeOrderScore(2, 5, 2, 1, null))])->reason(),
            'Each kind of episode that keeps the closest order from fitting is counted apart.',
        );
        self::assertSame(
            'No order has every episode at the same episode number. In the closest, TVDB Aired, 1 episode is not in this order.',
            (string) self::row([self::tvdb(new EpisodeOrderScore(9, 0, 0, 1, null))])->reason(),
        );
        self::assertSame(
            'No order has every episode at the same episode number. In the closest, TVDB Aired, 1 episode is at another number, 1 is to review, and 2 are not in this order.',
            (string) self::row([self::tvdb(new EpisodeOrderScore(6, 1, 1, 2, null))])->reason(),
            'One episode and many are counted as episodes alike.',
        );
        self::assertSame(
            '4 episodes are to review in TVDB Aired, which has every other episode at its number.',
            (string) self::row([self::tvdb(new EpisodeOrderScore(8, 0, 2, 0, null, 2))])->reason(),
            'A file to review at its own number is one to review too.',
        );
        self::assertSame(
            '1 episode is to review in TVDB Aired, which has every other episode at its number.',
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
            'TVDB lists this series in a random order, so Tabularr is not sure of the episode of a file in TVDB\'s orders when only its episode number matches. All 10 episodes are to review in TVDB Aired.',
            (string) $row->reason(),
        );
        $counted = self::row([self::tvdb(new EpisodeOrderScore(10, 0, 0, 0, null, 10))], servers: [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex', unknown: 10)], randomized: true);
        self::assertSame(
            (string) $row->reason(),
            (string) $counted->reason(),
            'The note points at no server\'s count, because Choose Episodes stands beside Compare Episodes above it.',
        );
    }

    /**
     * The mark alone makes no file wait, because a file whose name or date proves it is sure on a
     * randomized order too, so while no file is known by its number alone the note says nothing of
     * the mark and the panels say why their files wait themselves.
     */
    public function testTheReasonSaysNothingOfTheRandomOrderWhileNoFileIsKnownByItsNumberAlone(): void
    {
        $line = self::tvdb(new EpisodeOrderScore(10, 0, 0, 0, null, 2))->withSeriesToReview(2);
        $row = self::row([$line], randomized: true, byNumberAlone: 0);

        self::assertSame(['', false, ''], [$row->orderDoubt(), $row->randomOrderWaits(), (string) self::row([self::tvdb()], randomized: true, byNumberAlone: 0)->reason()]);
        self::assertStringNotContainsString('random order', (string) $row->reason());
        self::assertSame('2 episodes are to review in TVDB Aired, which has every other episode at its number.', (string) $row->reason(), 'The count stays while files wait for another reason.');
        self::assertTrue($row->noteSaysFilesWait($line), 'The note counts the files to review.');
    }

    public function testThePanelsStandInTheOrderOfThePlacesTheOrderHasToReach(): void
    {
        $row = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(1), self::sonarr(2), self::plex(1, [0, 1]), self::jellyfin(1)]);

        self::assertSame(
            ['Tabularr', 'Plex Main', 'Jellyfin', '.plexmatch Files', 'Files on Disk', 'TMDB'],
            array_map(static fn(EpisodeOrderReach $panel): string => $panel->name, $row->reaches(0, new DateFormatter())),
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
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::UseOrder], self::state(self::row($lines, [self::tabularr(1)]), 0, 0));
        self::assertSame([EpisodeOrderReach::WORKING, null], self::state(self::row($lines, [self::tabularr(0, EpisodeOrderUser::WAITING)]), 0, 0));
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::UseOrder], self::state(self::row($lines, [self::tabularr(0, EpisodeOrderUser::FAILED)]), 0, 0), 'A fetch that failed offers Set in Tabularr again.');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::UseOrder], self::state(self::row($lines, [self::tabularr(0)]), 2, 0), 'A TVDB order is set in Tabularr as a TMDB order is.');
        $tvdb = self::row($lines, [self::tabularr(0)])->reaches(2, new DateFormatter())[0];
        self::assertSame('Tabularr would number this series by this order.', $tvdb->why);
        self::assertSame([EpisodeOrderReach::DONE, null], self::state(self::row($lines, [self::tabularr(2)]), 2, 0));
        self::assertSame([EpisodeOrderReach::WORKING, null], self::state(self::row($lines, [self::tabularr(2, EpisodeOrderUser::WAITING)]), 2, 0));
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::UseOrder], self::state(self::row($lines, [self::tabularr(2, EpisodeOrderUser::FAILED)]), 2, 0), 'A failed fetch of a TVDB order offers Set in Tabularr again.');
    }

    public function testEachPlexIsDoneSetOrNotPossibleWithWhy(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $panel = static fn(EpisodeOrderUser $plex, int $card): EpisodeOrderReach => self::row($lines, [self::tabularr(1), $plex], self::allRight())->reaches($card, new DateFormatter())[1];

        self::assertSame(EpisodeOrderReach::DONE, $panel(self::plex(0, [0, 1]), 0)->state);
        $set = $panel(self::plex(1, [0, 1]), 0);
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::SetInPlex], [$set->state, $set->action]);
        self::assertNotSame('', $set->wish, 'Set in Plex opens with the card\'s order chosen.');
        self::assertSame('Plex does not list this order for this series.', $panel(self::plex(1, [1]), 0)->why);
        self::assertSame(EpisodeOrderReach::NOT_POSSIBLE, $panel(self::plex(1, [1]), 0)->state);
        self::assertSame(EpisodeOrderReach::WORKING, $panel(self::plex(0, [0, 1], EpisodeOrderUser::WAITING), 0)->state);
        self::assertStringStartsWith('Plex has not listed TMDB\'s orders for this series yet.', $panel(self::plex(1, [], listsRead: false), 0)->why);
        // 496-PLEX-TVDB-ORDERS-STAY-SETTABLE: Plex lists TVDB's orders as Deprecated and can still be set to them, so Plex's list alone decides.
        $tvdb = $panel(self::plex(1, [0, 1, 2]), 2);
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::SetInPlex], [$tvdb->state, $tvdb->action], 'Plex lists TVDB Aired, so Set in Plex sets it.');
        self::assertNotSame('', $tvdb->wish);
        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, 'Plex does not list this order for this series.'], [$panel(self::plex(1, [0, 1]), 2)->state, $panel(self::plex(1, [0, 1]), 2)->why], 'Once Plex lists it no longer, it cannot be set.');
    }

    /**
     * A server that Tabularr sets the series to one order on is busy on every other order's line too,
     * so neither the card nor Compare Episodes offers a second Set there while the first runs. The
     * panel names no other order (m507a item 5).
     */
    public function testAServerBeingSetIsBusyOnEveryOtherOrder(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Jellyfin', 'Jellyfin is being set to show this series.', 1, EpisodeOrderUser::WAITING))
            ->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', [0, 1], true, wishes: [0 => 'order:dvd', 1 => 'order:aired'], connectionKey: 'jellyfin_1');
        $panels = self::row($lines, [self::tabularr(1), self::plex(0, [0, 1], EpisodeOrderUser::WAITING), $jellyfin])->reaches(1, new DateFormatter());

        $plex = self::named($panels, 'Plex Main');
        self::assertSame([EpisodeOrderReach::WORKING, 'Plex Main is being set to another order.'], [$plex->state, $plex->why]);
        $other = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1]), $jellyfin])->reaches(0, new DateFormatter()), 'Jellyfin');
        self::assertSame([EpisodeOrderReach::WORKING, 'Jellyfin is being set to another order.'], [$other->state, $other->why]);
        self::assertSame('Tabularr sets this order in Jellyfin.', self::named($panels, 'Jellyfin')->why, 'The order being set says so as before.');
    }

    /**
     * m507a item 4: a server's panel said how many files the server shows right or wrong, which the
     * server's cell in the season table already says, so no panel says it, on any order's card. The
     * In use panel says only that the server shows the series in this order (m510a).
     */
    public function testNoServerPanelRepeatsWhatTheServerShows(): void
    {
        $servers = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex'), new EpisodeServerShows(7, 'Jellyfin', 'jellyfin', 10, 3, 0, false, 'Jellyfin')];
        $row = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(1), self::plex(0, [0, 1]), self::jellyfin(1)], $servers);

        foreach ([0, 1, 2] as $card) {
            foreach ($row->reaches($card, new DateFormatter()) as $panel) {
                $words = implode(' ', array_filter(get_object_vars($panel), is_string(...)));
                self::assertDoesNotMatchRegularExpression('~\b(?:Plex Main|Jellyfin) shows (?!this series in this order\.)~', $words, $panel->name . ' on line ' . $card);
            }
        }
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
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::WritePlexmatch], [$hints->state, $hints->action]);
        self::assertSame('The hints tell Plex the episode of each file it shows wrong.', $hints->why);

        $nfo = self::named(self::row($lines, [self::tabularr(0), self::plex(0, [0, 1], readsNfo: true)], $wrong)->reaches(0, new DateFormatter()), '.plexmatch Files');
        self::assertSame(EpisodeOrderReach::NOT_POSSIBLE, $nfo->state);
        $elsewhere = self::named(self::row($lines, [self::tabularr(0), self::plex(1, [0, 1])], $wrong)->reaches(0, new DateFormatter()), '.plexmatch Files');
        self::assertSame(EpisodeOrderReach::NOT_POSSIBLE, $elsewhere->state, 'The hints use the order Plex shows, which is another one than the order of the card.');
        self::assertSame(2, EpisodeOrderReaches::plexmatchFacts(self::row($lines, [self::tabularr(0), self::plex(0, [0, 1])], $wrong))->shownWrong);
    }

    /**
     * OWNER-ORDER-CARD-ONE-ORDER 5: Set in Plex says what Plex would show in the card's order,
     * without the count the table shows. Where Plex shows TheTVDB's order, what Plex gets of that
     * order is said only on the card of that order, so the card of another order says nothing of it
     * (508 item 3).
     *
     * Round 2 item 7 (owner, 2026-12-12): the panel no longer warns that Plex would show fewer files
     * right, because Plex numbers a TMDB order by its own list of it, which only the Set dialog's
     * read counts. Black Clover's TMDB Aired panel warned so beside "Tabularr has not read Plex's own
     * list of this order yet", while the set's preview read that list, said 180 stay right, and the
     * set ended All correct. The panel's line from the kept read says what Plex would show.
     */
    public function testSetInPlexSaysWhatPlexWouldShowAndNoCountOfTabularrsOwn(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $right = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex')];

        $fewer = self::named(self::row($lines, [self::tabularr(1), self::plex(0, [0, 1], connectionKey: 'plex-2')], $right)->reaches(1, new DateFormatter()), 'Plex Main');
        self::assertSame([EpisodeOrderReach::ACTION, 'Plex Main would show each file that matches this order at its own episode number.'], [$fewer->state, $fewer->why]);
        self::assertSame('', $fewer->warn, 'Nothing read Plex\'s list of this order, so nothing says it would show fewer files right.');
        self::assertTrue($fewer->predicts, 'The line from the Set dialog\'s read of Plex\'s list says what Plex would show.');

        $switch = self::named(self::row($lines, [self::tabularr(1), self::plex(2, [0, 1, 2])], $right)->reaches(0, new DateFormatter()), 'Plex Main');
        self::assertSame(['Plex Main would show every file at its own episode number.', ''], [$switch->why, $switch->warn], 'What Plex gets of the TVDB order it uses now stays on that order\'s card.');

        $wrongNow = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 4, 0, true, 'Plex')];
        $better = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1])], $wrongNow)->reaches(0, new DateFormatter()), 'Plex Main');
        self::assertSame(['Plex Main would show every file at its own episode number.', ''], [$better->why, $better->warn]);
    }

    /**
     * Round 2 item 7 (owner, 2026-12-12): the warning of the next episode named Emby, Jellyfin, and
     * Plex as servers that would not match it by its number in TMDB Arcs, Tabularr's own order, while
     * none of them showed Black Clover in that order. It names only the servers that show the series
     * in the order the sentence speaks of.
     */
    public function testTheNextEpisodeWarningNamesOnlyTheServersInTabularrsOrder(): void
    {
        $next = new \App\MetadataProvider\NextEpisode\NextEpisode('S02E11', '2026-12-12', \App\MetadataProvider\NextEpisode\NextEpisodeFit::Missing, '', 'TMDB Arcs');
        $dates = new DateFormatter('iso');

        self::assertStringEndsWith('TMDB Arcs does not list it.', self::nextEpisodeRow($next, [self::tabularr(0), self::plex(1, [0, 1])])->nextEpisodeWarning($dates), 'Plex shows the series in another order.');
        self::assertStringEndsWith('TMDB Arcs does not list it, so Plex will not match it by that number.', self::nextEpisodeRow($next, [self::tabularr(0), self::plex(0, [0, 1])])->nextEpisodeWarning($dates));
    }

    /**
     * m498b item 3: the panel of the TVDB order Plex shows the series in said Done and nothing more,
     * while the panels of the other orders said Plex gets no new data from TVDB, so the one card
     * where it matters carried no reminder. Done says the order is no longer updated, and a TMDB
     * order Plex shows says nothing of TVDB.
     */
    public function testThePanelOfTheTvdbOrderPlexShowsSaysItIsNoLongerUpdated(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $right = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex')];
        $note = 'Plex shows this series in one of TVDB\'s orders, and Plex has gotten no new data from TVDB since December 3, 2026, so episodes added and changes made at TVDB after that day do not reach Plex in it.';

        $tvdb = self::named(self::row($lines, [self::tabularr(1), self::plex(2, [0, 1, 2])], $right)->reaches(2, new DateFormatter()), 'Plex Main');
        self::assertSame([EpisodeOrderReach::DONE, $note], [$tvdb->state, $tvdb->why]);

        $tmdb = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1, 2])], $right)->reaches(1, new DateFormatter()), 'Plex Main');
        self::assertSame([EpisodeOrderReach::DONE, ''], [$tmdb->state, $tmdb->why], 'A TMDB order Plex shows says nothing of TVDB.');
    }

    /**
     * Plex keeps the numbers of a .plexmatch Tabularr wrote after another order is set, so Set in
     * Plex says before its button that it empties those hints, and says nothing of them on the
     * order the hints hold. The sentence names no other order (m507a item 5).
     */
    public function testSetInPlexSaysBeforeTheSetThatItEmptiesTheHintsOfAnotherOrder(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $right = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex')];
        $hinted = self::row($lines, [self::tabularr(1), self::plex(1, [0, 1])], $right, hintsOrder: 'tmdbAiring');

        $dvd = self::named($hinted->reaches(0, new DateFormatter()), 'Plex Main');
        self::assertSame(EpisodeOrderReach::ACTION, $dvd->state);
        self::assertSame(
            'Set in Plex empties the .plexmatch file Tabularr wrote for this series.',
            $dvd->warn,
        );

        $tvdb = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1])], $right, hintsOrder: 'tvdbDvd')->reaches(0, new DateFormatter()), 'Plex Main');
        self::assertSame('Set in Plex empties the .plexmatch file Tabularr wrote for this series.', $tvdb->warn, 'An order no line of the card holds says the same.');

        $same = self::named(self::row($lines, [self::tabularr(1), self::plex(0, [0, 1])], $right, hintsOrder: 'tmdbAiring')->reaches(1, new DateFormatter()), 'Plex Main');
        self::assertStringNotContainsString('.plexmatch', $same->warn, 'The order the hints hold keeps them.');
        $none = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1])], $right)->reaches(0, new DateFormatter()), 'Plex Main');
        self::assertSame('', $none->warn);
    }

    /** OWNER-ORDER-CARD-ONE-ORDER 5: Set in Tabularr says what it does for the card's order. */
    public function testSetInTabularrSaysWhatTheOrderWouldDo(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];

        self::assertSame('Tabularr would number this series by this order.', self::row($lines, [self::tabularr(1)])->reaches(0, new DateFormatter())[0]->why);
        self::assertSame('Tabularr would number this series by this order.', self::row($lines, [self::tabularr(0)])->reaches(1, new DateFormatter())[0]->why);
        self::assertSame('Tabularr numbers this series by this order.', self::row($lines, [self::tabularr(1)])->reaches(1, new DateFormatter())[0]->why, 'Done says how good the order is for the series too.');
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
        self::assertSame('Tabularr has not read the order Plex shows this series in yet.', $panel->why);
    }

    /**
     * OWNER-ORDER-CARD-ONE-ORDER 5: a Jellyfin or Emby server that reads the series' episodes from
     * TheTVDB offers none of TMDB's orders under Display order, so its panel says where the choice is.
     */
    public function testADisplayOrderServerThatReadsAnotherProviderSaysSo(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $row = self::row($lines, [self::tabularr(1), self::jellyfin(2, 'TVDB')], self::allRight());

        $tmdb = self::named($row->reaches(1, new DateFormatter()), 'Jellyfin');
        self::assertSame([EpisodeOrderReach::CHANGE, 'Change in Jellyfin'], [$tmdb->state, $tmdb->stateWords()], 'The sentence says how, so the chip says where it is done.');
        self::assertSame('Jellyfin reads the episodes of this series from TVDB. Put TMDB first among the episode metadata downloaders of its library in Jellyfin, and refresh the series.', $tmdb->why);
        self::assertSame(EpisodeOrderReach::DONE, self::named($row->reaches(2, new DateFormatter()), 'Jellyfin')->state);

        $emby = (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', 2, readsFrom: 'TVDB'))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 8, 'Emby', [], false);
        $attic = self::named(self::row($lines, [self::tabularr(1), $emby])->reaches(1, new DateFormatter()), 'Attic');
        self::assertSame([EpisodeOrderReach::CHANGE, 'Change in Emby'], [$attic->state, $attic->stateWords()]);
    }

    /**
     * K2: Set in Jellyfin and Set in Emby set a series' Display order to the card's order wherever
     * the server lists it, and the panel says why not where it does not.
     */
    public function testJellyfinIsDoneOnItsDisplayOrderAndOffersItsSetForAnOrderItLists(): void
    {
        $lines = [self::dvd(), self::aired()];

        self::assertSame(EpisodeOrderReach::DONE, self::named(self::row($lines, [self::jellyfin(0)], self::allRight())->reaches(0, new DateFormatter()), 'Jellyfin')->state);

        $set = self::named(self::row($lines, [self::jellyfin(0, lists: [0, 1], wishes: [1 => 'library'])])->reaches(1, new DateFormatter()), 'Jellyfin');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::SetInPlex, 'library', 'jellyfin_1', 'Set in Jellyfin…'], [$set->state, $set->action, $set->wish, $set->connection, $set->setLabel()]);
        self::assertSame('Jellyfin would show each file that matches this order at its own episode number.', $set->why);

        $unread = self::named(self::row($lines, [self::jellyfin(1)])->reaches(0, new DateFormatter()), 'Jellyfin');
        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, 'Tabularr has not read the orders Jellyfin offers for this series yet.'], [$unread->state, $unread->why]);

        $group = self::named(self::row($lines, [self::jellyfin(1, lists: [1])])->reaches(0, new DateFormatter()), 'Jellyfin');
        self::assertSame(
            [EpisodeOrderReach::NOT_POSSIBLE, NameMark::fromStars('Tabularr sets a TMDB episode group in Jellyfin only when it is the series\' one DVD or one *Absolute* group.')],
            [$group->state, $group->why],
        );
        $emby = (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', 1))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 8, 'Emby', [1], true);
        self::assertSame(
            'Emby cannot be set to one of TMDB\'s episode groups.',
            self::named(self::row($lines, [$emby])->reaches(0, new DateFormatter()), 'Attic')->why,
        );

        $unlisted = self::named(self::row($lines, [self::jellyfin(0, lists: [0])])->reaches(1, new DateFormatter()), 'Jellyfin');
        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, 'Jellyfin does not list this order under Display order for this series.'], [$unlisted->state, $unlisted->why]);

        // TMDB's and TVDB's aired orders are both the Aired display order, so a Set on TVDB Aired while Jellyfin shows TMDB Aired would change nothing.
        $same = self::named(self::row([self::aired(), self::tvdb()], [self::jellyfin(0, lists: [0, 1], wishes: [0 => 'library', 1 => 'library'])])->reaches(1, new DateFormatter()), 'Jellyfin');
        self::assertSame(
            [EpisodeOrderReach::CHANGE, null, 'Jellyfin already shows this display order, with the episodes of the provider it reads this series from. Put TVDB first among the episode metadata downloaders of its library in Jellyfin, and refresh the series.'],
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
        $warning = NameMark::fromStars('In *Absolute*, Emby moves the watched marks of later seasons to other files and hides some files as duplicates.');

        self::assertSame($warning, self::named(self::row($lines, [$emby], onDisk: [1 => 5, 2 => 5])->reaches(1, new DateFormatter()), 'Attic')->warn);
        self::assertSame('', self::named(self::row($lines, [$emby], onDisk: [1 => 10])->reaches(1, new DateFormatter()), 'Attic')->warn, 'Files of one season keep their numbers.');
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', [0, 1], true, wishes: [1 => 'order:absolute'], connectionKey: 'jellyfin_1');
        self::assertSame('', self::named(self::row($lines, [$jellyfin], onDisk: [1 => 5, 2 => 5])->reaches(1, new DateFormatter()), 'Den')->warn, 'Jellyfin keeps a mark on the file.');
    }

    /**
     * m507a items 3 and 6: where Plex shows the series in the card's order and lists another order
     * that has every file at its number, the panel said Not needed, because the decider refused the
     * series for that other order. The decider writes the hints of the order Plex shows now, so the
     * panel offers Write .plexmatch Files for the card's order and names no other order.
     */
    public function testThePlexmatchPanelOffersTheHintsOfTheCardsOrderWherePlexListsAnotherThatFits(): void
    {
        $row = self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(1), self::plex(1, [0, 1])]);
        $panel = self::named($row->reaches(1, new DateFormatter()), '.plexmatch Files');

        self::assertNull(PlexmatchRule::refusal(self::facts($row)));
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::WritePlexmatch], [$panel->state, $panel->action]);
        self::assertSame('The hints give Plex the episode of every file.', $panel->why);
    }

    public function testThePlexmatchPanelOffersItsButtonOnlyOnTheOrderPlexShows(): void
    {
        $row = self::row([self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null))], [self::tabularr(0), self::plex(0, [0, 1])]);

        $shown = self::named($row->reaches(0, new DateFormatter()), '.plexmatch Files');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::WritePlexmatch], [$shown->state, $shown->action]);
        $other = self::named($row->reaches(1, new DateFormatter()), '.plexmatch Files');
        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, 'Plex does not show this series in this order.'], [$other->state, $other->why]);
    }

    /**
     * 510 item 1: on Last Resort with TMDB Aired chosen, an order that has every file at its own
     * number while Plex shows the series in another order, the panel said Not needed, and on A
     * Million Little Things, whose TMDB Aired has files at other numbers, it said Not possible. The
     * panel is about the card's order, which Plex does not show in either, so both say Not possible.
     */
    public function testThePlexmatchPanelOfAnOrderPlexDoesNotShowIsNotPossibleWhetherOrNotItFits(): void
    {
        $right = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex')];
        $notShown = [EpisodeOrderReach::NOT_POSSIBLE, 'Plex does not show this series in this order.'];

        foreach ([self::dvd(), self::aired()] as $card) {
            $panel = self::named(self::row([$card, self::tvdb()], [self::tabularr(1), self::plex(1, [0, 1])], $right)->reaches(0, new DateFormatter()), '.plexmatch Files');
            self::assertSame($notShown, [$panel->state, $panel->why], $card->label);
        }
        $shown = self::named(self::row([self::dvd(), self::tvdb()], [self::tabularr(0), self::plex(0, [0, 1])], $right)->reaches(0, new DateFormatter()), '.plexmatch Files');
        self::assertSame([EpisodeOrderReach::NOT_NEEDED, 'Every file has its own episode number in this order.'], [$shown->state, $shown->why], 'Plex shows the order and every file right.');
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

        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::Rename], self::state(self::row($lines, [self::tabularr(0)]), 0, 1));
        self::assertSame('Set this order in Tabularr first.', self::row($lines, [self::tabularr(1)])->reaches(0, new DateFormatter())[1]->why);
        self::assertSame([EpisodeOrderReach::NOT_NEEDED, null], self::state(self::row([self::dvd()], [self::tabularr(0)]), 0, 1));
    }

    /**
     * 523 3 FILES-ON-DISK-OFFERS-A-RENAME-THE-TASK-STOPS: on the lab, Jellystone! on TMDB Aired
     * offered Rename Files to Episode Order for 2 files, and the run stopped the series with "Two
     * files would both be S01E09" and renamed nothing. The panel says what the task will do: where
     * the run would stop the series, it is Not possible with the reason and offers no rename, and
     * otherwise it counts the files the run renames.
     */
    public function testTheFilesPanelOffersTheRenameOnlyWhereTheTaskWouldRename(): void
    {
        $lines = [self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null))];

        $stopped = self::named(self::row($lines, [self::tabularr(1)], renameStop: 'Two files would both be S01E09 in this order.')->reaches(1, new DateFormatter()), 'Files on Disk');
        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, null, 'Two files would both be S01E09 in this order.'], [$stopped->state, $stopped->action, $stopped->why]);

        $runs = self::named(self::row($lines, [self::tabularr(1)], renameFiles: 3)->reaches(1, new DateFormatter()), 'Files on Disk');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::Rename, 'The rename gives 3 files the episode numbers of this order.'], [$runs->state, $runs->action, $runs->why]);
    }

    /**
     * On a series Sonarr manages, Files on Disk keeps Rename Files to Episode Order in view, turned
     * off with when it turns on, and says how to take the series out of Sonarr while keeping its
     * files, which Tabularr never does itself. Once Sonarr no longer manages the series, the button
     * is on, and Set Episode Order's dialog offers the rename only then.
     */
    public function testOnASeriesSonarrManagesTheRenameStaysInViewTurnedOffWithWhatToDoInSonarr(): void
    {
        $lines = [self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null))];
        $files = self::row($lines, [self::tabularr(0)], managedBy: 'Sonarr')->reaches(0, new DateFormatter())[1];

        self::assertSame(
            [EpisodeOrderReach::NOT_POSSIBLE, EpisodeOrderPanelAction::Rename, 'Sonarr manages this series and would rename the files back to its own episode numbers.', 'Available once Sonarr no longer manages this series.', 'To keep the files in this order, delete the series in Sonarr and leave Delete Series Folder unchecked, so its files stay.'],
            [$files->state, $files->action, $files->why, $files->off, $files->instruction],
        );
        $released = self::row($lines, [self::tabularr(0)])->reaches(0, new DateFormatter())[1];
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::Rename, ''], [$released->state, $released->action, $released->off]);
    }

    /**
     * The Sonarr panel stands under the order Sonarr numbers the series by while files are named for
     * other episodes than Sonarr has them under, headed by the connection's name, and offers Open in
     * Sonarr alone, because the warning above the table opens Rename in Sonarr and a panel never
     * repeats what a warning above it shows. It stands under no other order, on no series with no
     * such file, and where Sonarr has no address to open, because it would offer nothing.
     */
    public function testTheSonarrPanelOffersOpenInSonarrAloneUnderSonarrsOrder(): void
    {
        $lines = [self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null))];
        $sonarr = static fn(string $url): EpisodeOrderUser => new EpisodeOrderUser('sonarr', 'Sonarr', 'Sonarr numbers the files.', 0, typeLabel: 'Sonarr', url: $url, opens: 'Sonarr', connectionName: 'Sonarr 4K');
        $row = static fn(int $toRename, string $url = 'http://sonarr.local/series/dark'): EpisodeOrderReviewRow => self::row($lines, [self::tabularr(0), $sonarr($url)], managedBy: 'Sonarr', toRename: $toRename);
        $manager = static fn(EpisodeOrderReviewRow $one, int $card): ?EpisodeOrderReach => array_find($one->reaches($card, new DateFormatter()), static fn(EpisodeOrderReach $panel): bool => $panel->place === EpisodeOrderReach::MANAGER);

        $panel = $manager($row(12), 0);
        self::assertNotNull($panel);
        self::assertSame(['Sonarr 4K', EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::OpenInManager, '', 'http://sonarr.local/series/dark', 'sonarr'], [$panel->name, $panel->state, $panel->action, $panel->why, $panel->url, $panel->logo]);
        self::assertNull($manager($row(12), 1), 'The panel stands under no other order.');
        self::assertNull($manager($row(0), 0), 'No file is named for another episode.');
        self::assertNull($manager($row(12, ''), 0), 'With no address to open, the panel would offer nothing.');
    }

    public function testTheFilesAreRenamedToATvdbOrderTabularrUsesAsToATmdbOne(): void
    {
        $lines = [self::aired(best: true), self::tvdb(new EpisodeOrderScore(5, 5, 0, 0, null))];
        $files = static fn(EpisodeOrderReviewRow $row): EpisodeOrderReach => self::named($row->reaches(1, new DateFormatter()), 'Files on Disk');

        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::Rename, 'The rename gives 5 files the episode numbers of this order.'], [$files(self::row($lines, [self::tabularr(1)]))->state, $files(self::row($lines, [self::tabularr(1)]))->action, $files(self::row($lines, [self::tabularr(1)]))->why]);
        self::assertSame('Set this order in Tabularr first.', $files(self::row($lines, [self::tabularr(0)]))->why);
    }

    /**
     * Every one of TVDB's orders, such as TVDB DVD beside TVDB Aired, gets the panels of a TVDB
     * order: Plex can be set to it while Plex lists it for the series, and its provider panel opens
     * the series on TVDB.
     */
    public function testEveryTvdbOrderGetsThePanelsOfATvdbOrder(): void
    {
        $dvd = new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 10], new EpisodeOrderScore(5, 5, 0, 0, null), false);
        $row = self::row([self::aired(best: true), self::tvdb(), $dvd], [self::tabularr(0), self::plex(0, [0])]);
        $panels = $row->reaches(2, new DateFormatter());

        self::assertSame([EpisodeOrderReach::NOT_POSSIBLE, 'Plex does not list this order for this series.'], [self::named($panels, 'Plex Main')->state, self::named($panels, 'Plex Main')->why]);
        $listed = self::named(self::row([self::aired(best: true), self::tvdb(), $dvd], [self::tabularr(0), self::plex(0, [0, 2])])->reaches(2, new DateFormatter()), 'Plex Main');
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::SetInPlex], [$listed->state, $listed->action], 'Plex lists TVDB DVD, so Set in Plex sets it.');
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
        // Each sentence counts episodes, as the line under the card's title does.
        self::assertSame('Correct the episodes of this series on TMDB, so this order has every episode at its own number.', $at(0)->why);
        self::assertSame('Correct this episode group on TMDB, so it has every episode at its own number.', $at(1)->why);
        self::assertSame('Correct the episodes of this order on TVDB, so it has every episode at its own number.', $at(2)->why);
        $fits = self::row([self::dvd()], [self::tabularr(0)])->reaches(0, new DateFormatter());
        self::assertSame(['Every episode is at its own episode number in this order.', 'Every episode is at its own episode number in this order.'], [$fits[1]->why, $fits[2]->why], 'The Files on Disk and provider panels say alike that no episode is at another number.');
    }

    /**
     * 507-CARD-PANELS-FOLLOW-THE-CARD-ORDER item 1: every panel's words and buttons are about the
     * card's order only. Over servers that show files right and wrong, a server being set, and a
     * .plexmatch file of another order, no panel names another order, and no button carries a wish
     * other than the card's order's.
     */
    public function testNoPanelNamesAnOrderButTheCards(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb(new EpisodeOrderScore(5, 5, 0, 0, null)), self::line('Absolute', 'absolute:', new EpisodeOrderScore(10, 0, 0, 0, null))];
        $wishes = [0 => 'order:dvd', 1 => 'order:aired', 3 => 'order:absolute'];
        $checked = 0;
        foreach ([0, 1, 2, 3] as $shown) {
            foreach ([0, 2, 3] as $wrong) {
                foreach (['', EpisodeOrderUser::WAITING] as $state) {
                    foreach (['', 'tmdbAiring', 'tvdbDvd'] as $hints) {
                        $servers = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, $wrong, 0, true, 'Plex'), new EpisodeServerShows(7, 'Jellyfin', 'jellyfin', 10, $wrong, 0, false, 'Jellyfin')];
                        $users = [self::tabularr(1), self::sonarr(2), self::plex($shown, [0, 1, 2, 3], $state, connectionKey: 'plex_main'), self::jellyfin($shown, lists: [0, 1, 3], wishes: $wishes, state: $state)];
                        $row = self::row($lines, $users, $servers, hintsOrder: $hints);
                        foreach (array_keys($lines) as $card) {
                            $own = array_filter([$lines[$card]->plexWish($card === 2 ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb), $wishes[$card] ?? '']);
                            foreach ($row->reaches($card, new DateFormatter()) as $panel) {
                                $words = implode(' ', array_filter(get_object_vars($panel), is_string(...)));
                                foreach ($lines as $index => $line) {
                                    if ($index !== $card) {
                                        self::assertStringNotContainsString($line->name(), $words, $panel->name . ' on ' . $lines[$card]->name());
                                    }
                                }
                                // A panel opens Set Episode Order only on the card's own order, never on the order a server shows now.
                                self::assertTrue($panel->wish === '' || in_array($panel->wish, $own, true), $panel->name . ' on ' . $lines[$card]->name() . ' carries ' . $panel->wish);
                                $checked++;
                            }
                        }
                    }
                }
            }
        }
        self::assertGreaterThan(0, $checked);
    }

    /**
     * OWNER-ORDER-FOUND-PLEX-DONE-WITH-WRONG-FILES 1: a server that shows the series in the card's
     * order but shows some of its files as the wrong episode is not done. m519j item 3: its panel
     * said In use beside a cell that counted 37 wrong files on Slam Dunk, and 20 wrong and 1 missing
     * on 2 Broke Girls. The panel repeats no count the season table's cell shows, so it has no
     * sentence with a count, and never says Done or In use beside the cell's count. Round 2 item 9
     * (owner, 2026-12-12): its chip says Set, with the icon of an episode order and not Done's check,
     * because the order is set on the server, and so does a server still applying the order. It keeps
     * its sentence about the order and offers no button, because the order is set on the server, on
     * Plex, Jellyfin, and Emby alike. The panel of a TVDB
     * order Plex uses keeps what Plex gets from TVDB.
     */
    public function testAServerThatShowsFilesWrongInTheCardsOrderSaysSoAndOffersNoButton(): void
    {
        $lines = [self::line('Aired', 'aired:', new EpisodeOrderScore(10, 0, 0, 0, null)), self::tvdb()];
        $wrong = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 2, 0, true, 'Plex')];
        $inPlex = 'Plex Main shows this series in this order.';
        $dates = new DateFormatter();

        $plex = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1], connectionKey: 'plex_main')], $wrong)->reaches(1, $dates), 'Plex Main');
        $fromTvdb = EpisodeOrderLine::tvdbNoNewData($dates);
        self::assertSame([EpisodeOrderReach::IN_USE, null, '', 'Set', $inPlex . ' ' . $fromTvdb, ''], [$plex->state, $plex->action, $plex->wish, $plex->stateWords(), $plex->why, $plex->warn]);

        $tmdb = self::named(self::row($lines, [self::tabularr(0), self::plex(0, [0, 1], connectionKey: 'plex_main')], [new EpisodeServerShows(2, 'Plex Main', 'plex', 21, 20, 1, true, 'Plex')])->reaches(0, $dates), 'Plex Main');
        self::assertSame([EpisodeOrderReach::IN_USE, null, 'Set', 'Plex Main shows this series in this order.'], [$tmdb->state, $tmdb->action, $tmdb->stateWords(), $tmdb->why], 'The panel of a TMDB order Plex uses says nothing of TVDB.');

        $none = self::named(self::row([self::tvdb()], [self::tabularr(0), self::plex(0, [])], $wrong)->reaches(0, $dates), 'Plex Main');
        self::assertSame([EpisodeOrderReach::IN_USE, null, 'Set', $inPlex . ' ' . $fromTvdb], [$none->state, $none->action, $none->stateWords(), $none->why], 'Without a connection, the panel says the same.');
        self::assertStringContainsString('Plex has gotten no new data from TVDB since December 3, 2026', $none->why);

        $jellyfinWrong = [new EpisodeServerShows(7, 'Jellyfin', 'jellyfin', 38, 0, 0, false, 'Jellyfin', unknown: 30)];
        $jellyfin = self::named(self::row([self::dvd(), self::aired()], [self::jellyfin(0, lists: [0], wishes: [0 => 'order:dvd'])], $jellyfinWrong)->reaches(0, $dates), 'Jellyfin');
        self::assertSame([EpisodeOrderReach::IN_USE, null, '', 'Set', 'Jellyfin shows this series in this order.'], [$jellyfin->state, $jellyfin->action, $jellyfin->wish, $jellyfin->stateWords(), $jellyfin->why]);

        $emby = (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 8, 'Emby', [0, 1], true, wishes: [0 => 'order:aired', 1 => 'order:dvd'], connectionKey: 'emby_1');
        $attic = self::named(self::row([self::aired(), self::dvd()], [$emby], [new EpisodeServerShows(8, 'Attic', 'emby', 7, 3, 0, false, 'Emby', notHeld: 3)])->reaches(0, $dates), 'Attic');
        self::assertSame([EpisodeOrderReach::IN_USE, null, 'Set', 'Attic shows this series in this order.'], [$attic->state, $attic->action, $attic->stateWords(), $attic->why]);

        $right = self::named(self::row($lines, [self::tabularr(0), self::plex(0, [0, 1], connectionKey: 'plex_main')], [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex')])->reaches(0, $dates), 'Plex Main');
        self::assertSame([EpisodeOrderReach::DONE, null], [$right->state, $right->action], 'Done only where the cell says All correct.');

        $updating = self::named(self::row($lines, [self::tabularr(0), self::plex(0, [0, 1], connectionKey: 'plex_main')], [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex', applyingAt: '10:58 AM')])->reaches(0, $dates), 'Plex Main');
        self::assertSame([EpisodeOrderReach::IN_USE, 'Set'], [$updating->state, $updating->stateWords()], 'While Plex is still applying the order its count says nothing, so the order is Set and not Done.');

        $unread = self::named(self::row($lines, [self::tabularr(0), self::plex(0, [0, 1], connectionKey: 'plex_main')])->reaches(0, $dates), 'Plex Main');
        self::assertSame([EpisodeOrderReach::NOT_READ, null, 'Not read yet', 'Plex Main shows this series in this order. Tabularr has not read which episode it shows for each file yet.'], [$unread->state, $unread->action, $unread->stateWords(), $unread->why], 'Where the cell says Not read yet, so does the panel.');
        $unreadJellyfin = self::named(self::row([self::dvd(), self::aired()], [self::jellyfin(0, lists: [0], wishes: [0 => 'order:dvd'])])->reaches(0, $dates), 'Jellyfin');
        self::assertSame([EpisodeOrderReach::NOT_READ, 'Not read yet'], [$unreadJellyfin->state, $unreadJellyfin->stateWords()]);
        $silent = self::named(self::row($lines, [self::tabularr(0), self::plex(0, [0, 1], connectionKey: 'plex_main')], [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex', unreadAt: 'at 10:58 AM')])->reaches(0, $dates), 'Plex Main');
        self::assertSame([EpisodeOrderReach::NOT_READ, null, 'Plex Main shows this series in this order. Tabularr has not read which episode it shows for each file since files were renamed.'], [$silent->state, $silent->action, $silent->why], 'A server that gave no answer after a rename is not Done, whatever its last read counted.');
        foreach ([$plex, $tmdb, $none, $jellyfin, $attic, $unread, $silent] as $panel) {
            self::assertStringNotContainsString('Refresh', $panel->why . $panel->warn, 'The panel of the order a server uses says nothing of a refresh.');
        }
    }

    public function testEverythingIsDoneWhereTheOrderShowsRightEverywhere(): void
    {
        $row = self::row([self::dvd(), self::aired()], [self::tabularr(0), self::plex(0, [0, 1]), self::jellyfin(0)], self::allRight());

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
        self::assertSame([EpisodeOrderReach::NOT_COUNTED, EpisodeOrderPanelAction::FetchOrders, 'Not counted'], [$tabularr->state, $tabularr->action, $tabularr->stateWords()]);
        self::assertSame('Tabularr has not counted the files in this order yet.', $tabularr->why);
        foreach ($panels as $panel) {
            self::assertSame(EpisodeOrderReach::NOT_COUNTED, $panel->state, $panel->name . ' says the order is not counted.');
            self::assertStringNotContainsString('0 files', $panel->why . $panel->warn, $panel->name);
            if ($panel->name !== 'Tabularr') {
                self::assertNull($panel->action, $panel->name . ' advises nothing from counts it does not have.');
            }
        }
        self::assertSame('Tabularr has not counted the files in this order yet.', self::named($panels, 'Plex Main')->why);
        self::assertSame('Tabularr has not counted the files in this order yet.', self::named($panels, 'Jellyfin')->why);
        self::assertSame('Tabularr has not counted the files in this order yet.', self::named($panels, '.plexmatch Files')->why);
        self::assertSame('Tabularr has not counted the files in this order yet.', self::named($panels, 'Files on Disk')->why);
        self::assertSame('Tabularr has not counted the files in this order yet.', self::named($panels, 'TMDB')->why);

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
        self::assertSame('Every file of this series on disk is a special, which no order counts.', self::named($panels, 'Tabularr')->why);
        self::assertSame('Every file of this series on disk is a special, which no order counts.', self::named($panels, 'TMDB')->why);
    }

    /**
     * Claims audit 2026-12-12, finding 2: while files of the card's order wait for a person, the
     * Files on Disk, .plexmatch Files, and provider panels say Not known with why, about their own
     * order and with no count, never Not needed, and say Not needed once none waits. The why is the
     * plain reason, and never that files wait for a person or that Compare Episodes chooses (the
     * owner, 2026-12-12). Where a media server counts files as not known, the sentence still says
     * only what the panel's own order would do and never points at that count, because a panel never
     * points at what the card above it shows (LAW 2).
     */
    public function testThePanelsSayNotKnownWhileFilesOfTheOrderWaitForAPerson(): void
    {
        $waiting = [self::dvd()->withSeriesToReview(2)];
        $panels = self::row($waiting, [self::tabularr(0), self::plex(0, [0])], self::allRight())->reaches(0, new DateFormatter());
        foreach (self::WAITING_SENTENCES as $name => $sentence) {
            $panel = self::named($panels, $name);
            self::assertSame([EpisodeOrderReach::NOT_KNOWN, 'Not known', $sentence . ', because Tabularr is not sure which episode some files hold.', null], [$panel->state, $panel->stateWords(), $panel->why, $panel->action], $name);
            self::assertDoesNotMatchRegularExpression('~\\d~', $panel->why, $name . ' repeats no count.');
        }
        $notKnown = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex', unknown: 2)];
        $panels = self::row($waiting, [self::tabularr(0), self::plex(0, [0])], $notKnown)->reaches(0, new DateFormatter());
        foreach (self::WAITING_SENTENCES as $name => $sentence) {
            self::assertSame($sentence . ', because Tabularr is not sure which episode some files hold.', self::named($panels, $name)->why, $name);
            self::assertStringNotContainsString('not known count', self::named($panels, $name)->why, $name);
            self::assertStringNotContainsString('Compare Episodes', self::named($panels, $name)->why, $name);
            self::assertNull(self::named($panels, $name)->action, $name . ' gets no new button.');
        }

        $panels = self::row([self::dvd()], [self::tabularr(0), self::plex(0, [0])], self::allRight())->reaches(0, new DateFormatter());
        foreach (['Files on Disk', '.plexmatch Files', 'TMDB'] as $name) {
            self::assertSame(EpisodeOrderReach::NOT_NEEDED, self::named($panels, $name)->state, $name);
        }
    }

    /**
     * LAW 2: a panel never repeats what a note above the table says. Where the card's note says the
     * files of the clicked order wait for a person, because TVDB lists the series in a random order
     * or the note counts the files to review in that order, the Files on Disk, .plexmatch Files, and
     * provider panels say Not known with one sentence of what each cannot tell yet about the
     * clicked order, and leave out why, which the note says. Review 542 found Great Pretender's
     * three panels holding only the Not known badge.
     */
    public function testThePanelsRepeatNoNoteThatSaysTheFilesWaitForAPerson(): void
    {
        $waiting = [self::dvd(new EpisodeOrderScore(10, 0, 0, 0, null, reviewAtNumber: 2))->withSeriesToReview(2)];
        $row = self::row($waiting, [self::tabularr(0), self::plex(0, [0])], self::allRight());
        self::assertStringContainsString('to review in', (string) $row->reason(), 'The note counts the files to review in TMDB DVD.');
        $panels = $row->reaches(0, new DateFormatter());
        foreach (self::WAITING_SENTENCES as $name => $sentence) {
            $panel = self::named($panels, $name);
            self::assertSame([EpisodeOrderReach::NOT_KNOWN, $sentence . '.'], [$panel->state, $panel->why], $name);
        }

        $tvdb = [new EpisodeOrderLine('thetvdb', 'TVDB', 'Netflix', 'alternate:9', [1 => 10], new EpisodeOrderScore(0, 0, 10, 0, null), false, best: true, seriesToReview: 10)];
        $random = self::row($tvdb, [self::tabularr(0), self::plex(0, [0])], self::allRight(), randomized: true);
        self::assertStringContainsString('TVDB lists this series in a random order', (string) $random->reason());
        foreach (['Files on Disk' => self::WAITING_SENTENCES['Files on Disk'], '.plexmatch Files' => self::WAITING_SENTENCES['.plexmatch Files'], 'TVDB' => 'Tabularr cannot tell yet whether this order needs a correction on TVDB'] as $name => $sentence) {
            self::assertSame($sentence . '.', self::named($random->reaches(0, new DateFormatter()), $name)->why, $name);
        }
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
        self::assertSame('Tabularr fetches the episodes of this series in this order.', $files->why);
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
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::Rename], [$files->state, $files->action]);
        self::assertSame('Plex Main and Jellyfin would show fewer files as the right episode after the rename. Set this order in them too.', $files->warn);

        $same = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1])], [$servers[0]])->reaches(1, new DateFormatter()), 'Files on Disk');
        self::assertSame('', $same->warn, 'A server that shows the series in this order shows more files right after the rename.');
        $one = self::named(self::row($lines, [self::tabularr(1), self::plex(0, [0, 1])], [$servers[0]])->reaches(1, new DateFormatter()), 'Files on Disk');
        self::assertSame('Plex Main would show fewer files as the right episode after the rename. Set this order in it too.', $one->warn);
    }

    /**
     * A server's files Tabularr cannot check are neither right nor wrong, so where only they could
     * make the server show fewer files right after a set or a rename, the warning says that it may,
     * and why, rather than saying nothing, because nothing checked that it would not.
     */
    public function testAWarningSaysAServerMayShowFewerFilesRightWhereTabularrCannotCheckThem(): void
    {
        $lines = [self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null))];
        $notKnown = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex', unknown: 10)];

        $files = self::named(self::row($lines, [self::tabularr(1), self::plex(0, [0, 1])], $notKnown)->reaches(1, new DateFormatter()), 'Files on Disk');
        self::assertSame('Plex Main may show fewer files as the right episode after the rename, because Tabularr cannot tell which episode it shows for some files. Set this order in it too.', $files->warn);

        $plex = self::named(self::row([self::dvd(), self::aired(), self::tvdb()], [self::tabularr(1), self::plex(0, [0, 1])], $notKnown)->reaches(1, new DateFormatter()), 'Plex Main');
        self::assertSame('', $plex->warn, 'Round 2 item 7: Plex numbers the order by its own list of it, which only the Set dialog\'s read counts, so the panel holds no count of Tabularr\'s own against it.');
    }

    /**
     * Review 542: the Files on Disk panel never tells a person to set the card's order in a server
     * whose own panel says that order is Not possible there, as Foster's Home's said "Set this order
     * in them too." of a Plex and an Emby that do not list it. The warning that a server would show
     * fewer files right stays, and only the servers whose panel offers a Set are told to set it.
     */
    public function testTheFilesPanelTellsToSetTheOrderOnlyInAServerWhosePanelOffersASet(): void
    {
        $lines = [self::aired(best: true), self::dvd(new EpisodeOrderScore(5, 5, 0, 0, null))];
        $servers = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex'), new EpisodeServerShows(7, 'Jellyfin', 'jellyfin', 10, 1, 0, false, 'Jellyfin')];
        $jellyfin = self::jellyfin(0, lists: [0], wishes: [0 => 'order:aired']);

        $panels = self::row($lines, [self::tabularr(1), self::plex(0, [0]), $jellyfin], $servers)->reaches(1, new DateFormatter());
        self::assertSame(EpisodeOrderReach::NOT_POSSIBLE, self::named($panels, 'Plex Main')->state);
        self::assertSame(EpisodeOrderReach::NOT_POSSIBLE, self::named($panels, 'Jellyfin')->state);
        self::assertSame('Plex Main and Jellyfin would show fewer files as the right episode after the rename.', self::named($panels, 'Files on Disk')->warn);

        $panels = self::row($lines, [self::tabularr(1), self::plex(0, [0, 1]), $jellyfin], $servers)->reaches(1, new DateFormatter());
        self::assertSame(EpisodeOrderPanelAction::SetInPlex, self::named($panels, 'Plex Main')->action);
        self::assertSame('Plex Main and Jellyfin would show fewer files as the right episode after the rename. Set this order in Plex Main too.', self::named($panels, 'Files on Disk')->warn);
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
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::RefreshInPlex, 'plex_main'], [$refresh->state, $refresh->action, $refresh->connection]);
        self::assertSame('Plex has not listed TMDB\'s orders for this series yet.', $refresh->why);

        $byHand = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [], listsRead: false)])->reaches(0, new DateFormatter()), 'Plex Main');
        self::assertSame([EpisodeOrderReach::REFRESH, null, 'Refresh in Plex'], [$byHand->state, $byHand->action, $byHand->stateWords()], 'The sentence says how, so the chip says what to do in Plex (m508a 3).');
        self::assertSame('Plex has not listed TMDB\'s orders for this series yet. Choose Refresh Metadata from the series\' menu in Plex.', $byHand->why);
    }

    /**
     * m507a item 3: where Plex shows the series in the card's order with files wrong and lists
     * another order that has every file at its number, the .plexmatch panel offered that order's Set
     * in Plex. It offers Write .plexmatch Files for the card's order, whose hints give Plex the right
     * episode, and names no other order. Not needed stays only where Plex shows every file right.
     */
    public function testThePlexmatchPanelOffersTheHintsOfTheCardsOrderWherePlexShowsFilesWrong(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $wrong = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex')];
        $row = self::row($lines, [self::tabularr(1), self::plex(1, [0, 1], connectionKey: 'plex_main')], $wrong);
        $panel = self::named($row->reaches(1, new DateFormatter()), '.plexmatch Files');

        self::assertNull(PlexmatchRule::refusal(self::facts($row)));
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::WritePlexmatch, ''], [$panel->state, $panel->action, $panel->wish]);
        self::assertSame('The hints give Plex the episode of every file.', $panel->why);
    }

    /**
     * While Plex is still applying the order Set Episode Order set, the count of the files it shows
     * wrong is the one from before the change, which the cell shows no longer, so the .plexmatch panel
     * of that order offers no hints from it and says Not yet with the reason, whether every file has
     * its own number in the order or not. It offers its action again with the first count after it.
     */
    public function testThePlexmatchPanelWaitsWhilePlexIsStillApplyingTheOrder(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        foreach ([1 => 3, 2 => 2] as $card => $another) {
            $users = [self::tabularr($card), self::plex($card, [0, 1, 2], connectionKey: 'plex_main')];
            $shows = new EpisodeServerShows(2, 'Plex Main', 'plex', 10, $another, 0, true, 'Plex');
            $panel = static fn(EpisodeServerShows $now, int $of): EpisodeOrderReach => self::named(self::row($lines, $users, [$now])->reaches($of, new DateFormatter()), '.plexmatch Files');

            $updating = $panel($shows->withApplying('at 10:58 AM'), $card);
            self::assertSame(
                [EpisodeOrderReach::NOT_YET, 'Not yet', null, 'Plex Main is still applying this order, so Tabularr cannot tell yet which files it shows wrong.'],
                [$updating->state, $updating->stateWords(), $updating->action, $updating->why],
            );
            self::assertSame(EpisodeOrderPanelAction::WritePlexmatch, $panel($shows, $card)->action, 'The cell says no longer Updating.');
            self::assertSame(EpisodeOrderReach::NOT_POSSIBLE, $panel($shows->withApplying('at 10:58 AM'), 0)->state, 'An order Plex does not show says so still.');
        }
        $none = new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex', applyingAt: 'at 10:58 AM');
        self::assertSame(EpisodeOrderReach::NOT_YET, self::named(self::row($lines, [self::tabularr(2), self::plex(2, [0, 1, 2])], [$none])->reaches(2, new DateFormatter()), '.plexmatch Files')->state, 'A count from before the change does not say that no hint is needed.');
    }

    /**
     * m519g: a run of Write .plexmatch Files that found no line for the series is remembered, and the
     * panel keeps its button but shows it off, with the run's reason as its tooltip, on the order
     * whose files Plex shows wrong and on an order with files at other numbers alike.
     */
    public function testThePlexmatchButtonIsOffWithTheReasonARunFoundNoLine(): void
    {
        $off = 'No .plexmatch file was written, because each line would give a file an episode number that another file already has.';
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $wrong = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 2, 0, true, 'Plex')];
        $fits = self::named(self::row($lines, [self::tabularr(2), self::plex(2, [0, 1, 2])], $wrong, plexmatchOff: $off)->reaches(2, new DateFormatter()), '.plexmatch Files');
        $other = self::named(self::row($lines, [self::tabularr(1), self::plex(1, [0, 1])], plexmatchOff: $off)->reaches(1, new DateFormatter()), '.plexmatch Files');

        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::WritePlexmatch, $off], [$fits->state, $fits->action, $fits->off]);
        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::WritePlexmatch, $off], [$other->state, $other->action, $other->off]);
        self::assertSame('', self::named(self::row($lines, [self::tabularr(2), self::plex(2, [0, 1, 2])], $wrong)->reaches(2, new DateFormatter()), '.plexmatch Files')->off, 'With nothing remembered, the button is on.');
    }

    /**
     * m507a item 3: where the card's order has every file at its number and Plex, which shows the
     * series in it, still shows files wrong, the .plexmatch panel said "Set <order> in Plex first"
     * where Plex lists another order that has every file at its number too. It offers the hints for
     * the files Plex shows wrong, as it does where Plex lists no such order, as on A Million Little
     * Things with TVDB Aired chosen.
     */
    public function testThePlexmatchPanelOffersTheHintsForTheFilesPlexShowsWrongInTheCardsOrder(): void
    {
        $lines = [self::dvd(), self::aired(), self::tvdb()];
        $wrong = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 2, 0, true, 'Plex')];
        $panel = self::named(self::row($lines, [self::tabularr(2), self::plex(2, [0, 1, 2])], $wrong)->reaches(2, new DateFormatter()), '.plexmatch Files');

        self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::WritePlexmatch], [$panel->state, $panel->action]);
        self::assertSame('The hints tell Plex the episode of each file it shows wrong.', $panel->why);
    }

    /**
     * m507a items 3 and 6: a TVDB order Plex lists that has every file at its number, such as TVDB
     * Aired of a series that ended, led the .plexmatch panel to that order's Set in Plex. The panel
     * offers the hints of the card's order whether the series ended or goes on.
     */
    public function testATvdbOrderPlexListsThatFitsLeavesTheHintsOfTheCardsOrder(): void
    {
        $users = [self::tabularr(0), self::plex(0, [0, 1], connectionKey: 'plex_main')];
        $shows = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex')];

        foreach (['ended', 'continuing'] as $status) {
            $row = self::row([self::aired(best: true), self::tvdb()], $users, $shows, status: $status);
            $panel = self::named($row->reaches(0, new DateFormatter()), '.plexmatch Files');
            self::assertNull(PlexmatchRule::refusal(self::facts($row)), $status);
            self::assertSame([EpisodeOrderReach::ACTION, EpisodeOrderPanelAction::WritePlexmatch, 'The hints give Plex the episode of every file.'], [$panel->state, $panel->action, $panel->why], $status);
        }
    }

    /**
     * Set in Plex on one of TVDB's orders of a series that has not ended says before its button what
     * the order costs: Plex gets no new data from TVDB, so new episodes do not reach Plex in it.
     */
    public function testSetInPlexOfATvdbOrderSaysWhatItCostsASeriesThatGoesOn(): void
    {
        $lines = [self::aired(best: true), self::tvdb()];
        $users = [self::tabularr(0), self::plex(0, [0, 1])];
        $cost = 'This series has not ended, and Plex has gotten no new data from TVDB since December 3, 2026, so new episodes and changes at TVDB do not reach Plex in this order.';

        self::assertSame($cost, self::named(self::row($lines, $users, status: 'continuing')->reaches(1, new DateFormatter()), 'Plex Main')->warn);
        self::assertSame('', self::named(self::row($lines, $users)->reaches(1, new DateFormatter()), 'Plex Main')->warn, 'A series that ended gets no new episodes anywhere.');
    }

    /** What each panel says it cannot tell yet while files of the card's order wait for a person, before why. */
    private const array WAITING_SENTENCES = [
        'Files on Disk'    => 'Tabularr cannot tell yet whether the files need a rename to this order',
        '.plexmatch Files' => 'Tabularr cannot tell yet whether Plex needs .plexmatch hints for this order',
        'TMDB'             => 'Tabularr cannot tell yet whether this order needs a correction on TMDB',
    ];

    private static function facts(EpisodeOrderReviewRow $row): PlexmatchFacts
    {
        return EpisodeOrderReaches::plexmatchFacts($row);
    }

    /** @return array{string, EpisodeOrderPanelAction|null} */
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
     * What Plex Main and Jellyfin show where every file of the series is right, because a panel says
     * Done only where its server's count says so, as the season table's cell says All correct.
     *
     * @return list<EpisodeServerShows>
     */
    private static function allRight(): array
    {
        return [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex'), new EpisodeServerShows(7, 'Jellyfin', 'jellyfin', 10, 0, 0, false, 'Jellyfin')];
    }

    /**
     * @param list<int>|null $lists the orders the server lists, or null while no sync read them
     * @param array<int, string> $wishes
     */
    private static function jellyfin(int $line, string $readsFrom = '', ?array $lists = null, array $wishes = [], string $state = ''): EpisodeOrderUser
    {
        return (new EpisodeOrderUser('jellyfin', 'Jellyfin', 'Jellyfin shows this series.', $line, $state, readsFrom: $readsFrom))
            ->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', $lists ?? [], $lists !== null, wishes: $wishes, connectionKey: 'jellyfin_1');
    }

    /**
     * @param list<EpisodeOrderLine> $lines
     * @param list<EpisodeOrderUser> $usedBy
     * @param list<EpisodeServerShows> $servers
     * @param array<int, int> $onDisk
     */
    private static function row(array $lines, array $usedBy = [], array $servers = [], string $managedBy = '', array $onDisk = [1 => 10], bool $randomized = false, string $hintsOrder = '', string $status = 'ended', string $plexmatchOff = '', int $toRename = 0, string $renameStop = '', ?int $renameFiles = null, int $byNumberAlone = 10): EpisodeOrderReviewRow
    {
        return new EpisodeOrderReviewRow(
            1,
            'Dark',
            2017,
            '/tv/Dark',
            $status,
            EpisodeOrderGroup::Needs,
            $onDisk,
            $lines,
            '',
            '',
            '',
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
            plexmatchOff: $plexmatchOff,
            toRename: $toRename,
            renameStop: $renameStop,
            renameFiles: $renameFiles,
            tvdbByNumberAlone: $randomized ? $byNumberAlone : 0,
        );
    }

    /** @param list<EpisodeOrderUser> $usedBy */
    private static function nextEpisodeRow(\App\MetadataProvider\NextEpisode\NextEpisode $next, array $usedBy): EpisodeOrderReviewRow
    {
        return new EpisodeOrderReviewRow(
            1,
            'Black Clover',
            2017,
            '/tv/Black Clover',
            'continuing',
            EpisodeOrderGroup::Needs,
            [1 => 10],
            [self::dvd(), self::aired()],
            '',
            '',
            '',
            true,
            nextEpisode: $next,
            nextEpisodeServers: ['Plex'],
            usedBy: $usedBy,
        );
    }

}
