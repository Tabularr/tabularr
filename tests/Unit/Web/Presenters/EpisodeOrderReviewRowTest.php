<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Web\Config\Icon;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesViewName;
use PHPUnit\Framework\TestCase;

/**
 * The words of the Episode Matching area: each group's name, description, and place, a row's label and
 * marks, its season table, the panels of the order it is open on, and what each media server shows.
 */
final class EpisodeOrderReviewRowTest extends TestCase
{
    public function testEveryGroupSaysWhatItListsFirst(): void
    {
        foreach (EpisodeOrderGroup::cases() as $group) {
            self::assertStringStartsWith('Each series listed here ', $group->description(), $group->name);
        }
    }

    /** The three groups that wait come first, the one a click finishes before the one that needs a choice and the one that needs a file renamed. */
    public function testTheGroupsHaveTheirNamesInTheirOrder(): void
    {
        self::assertSame(
            ['Wrong Order', 'No Perfect Match', 'No Episode Number', 'Missing a Match', 'Not Fetched', 'No Episodes', 'Matched', 'Hidden', 'Set by You', 'Set in Media Servers'],
            array_map(static fn(EpisodeOrderGroup $group): string => $group->label(), EpisodeOrderGroup::cases()),
        );
        self::assertSame([EpisodeOrderGroup::Switch, EpisodeOrderGroup::Needs], array_values(array_filter(EpisodeOrderGroup::cases(), static fn(EpisodeOrderGroup $group): bool => $group->offersWays())));
    }

    public function testNeedsYouSaysWhatItListsAndThatAnOrdersNameShowsWhatItWouldDo(): void
    {
        self::assertSame(
            'Each series listed here has some episodes at another episode number in every order of TMDB and of TVDB. Click an order\'s name on a card to see what the order would do in Tabularr, on each media server, in your files, and on its provider.',
            EpisodeOrderGroup::Needs->description(),
        );
    }

    /** The tooltips of Wrong Order and Matched count episodes, as the line under a card's title does. */
    public function testWrongOrderAndMatchedSayEpisodes(): void
    {
        self::assertSame(
            'Each series listed here has an order, of TMDB or of TVDB, with every episode at the same episode number, but Tabularr numbers it by another order. Click that order\'s name on a card to see what the order would do in Tabularr, on each media server, and in your files.',
            EpisodeOrderGroup::Switch->description(),
        );
        self::assertSame(
            'Each series listed here has every episode at the same episode number in the order Tabularr numbers it by, of TMDB or of TVDB, so nothing needs to be done in Tabularr. What each media server shows is under Media Server Matching.',
            EpisodeOrderGroup::Fits->description(),
        );
        $legend = array_column(MatchesViewName::legend(MatchesArea::Episodes), 'meaning', 'term');
        self::assertSame('Another order of TMDB or of TVDB matches every episode of the series at its episode number.', $legend[EpisodeOrderGroup::Switch->label()]);
        self::assertSame('No order of TMDB or of TVDB matches every episode of the series at its episode number.', $legend[EpisodeOrderGroup::Needs->label()]);
        self::assertSame('The order Tabularr numbers the series by, of TMDB or of TVDB, matches every episode at its episode number, whatever a media server shows.', $legend[EpisodeOrderGroup::Fits->label()]);
        self::assertSame('The order Tabularr numbers the series by does not match every episode of the series at its episode number. The page has two halves, Wrong Order and No Perfect Match.', $legend[MatchesViewName::NO_MATCH]);
    }

    /**
     * The line over a card is its group's term, the Order tab names the group with its area, and
     * what the term leaves unsaid about the series leads its facts.
     */
    public function testTheLabelIsTheGroupsTermAndTheFactsSayWhatItLeavesOut(): void
    {
        self::assertSame(['No Perfect Match', 'Episode: No Match (No Perfect Match)', ''], [self::hours()->label(), self::hours()->standing(), self::hours()->detail()]);
        self::assertSame(['Wrong Order', 'Episode: No Match (Wrong Order)', 'TMDB DVD matches every episode'], [self::fitting(EpisodeOrderLine::NOT_OFFERED)->label(), self::fitting(EpisodeOrderLine::NOT_OFFERED)->standing(), self::fitting(EpisodeOrderLine::NOT_OFFERED)->detail()]);
        self::assertSame('TMDB DVD matches every episode', self::fitting(EpisodeOrderLine::NOT_OFFERED)->facts()[0]);
        self::assertSame('TMDB DVD matches every episode', self::fitting(EpisodeOrderLine::OFFERED)->detail(), 'Whether Plex offers the order is said by its Plex panel, so the facts name the order that matches.');
        self::assertSame('TMDB Aired matches every episode once one episode is checked', self::row(EpisodeOrderGroup::Needs, [1 => 10], [self::line('Aired', 'aired:', [1 => 10], new EpisodeOrderScore(9, 0, 1, 0, null), best: true)])->detail());
    }

    /**
     * The facts of a series name the order that matches whichever provider it is of, and a series
     * that has only TVDB's orders is counted by them rather than read as not counted.
     */
    public function testTheFactsNameATvdbOrderThatMatchesAsATmdbOne(): void
    {
        $tvdb = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 10], new EpisodeOrderScore(10, 0, 0, 0, null), true);
        $aired = self::line('Aired', 'aired:', [1 => 10], new EpisodeOrderScore(7, 3, 0, 0, null), best: true);

        self::assertSame('TVDB Aired matches every episode', self::row(EpisodeOrderGroup::Switch, [1 => 10], [$aired, $tvdb])->detail());
        self::assertSame('TVDB Aired matches every episode', self::row(EpisodeOrderGroup::Switch, [1 => 10], [$tvdb])->detail());
        $unfetched = new EpisodeOrderReviewRow(1, 'Dark', 2017, '/tv/Dark', 'ended', EpisodeOrderGroup::Needs, [1 => 10], [$aired], '', '', '', false, tmdbService: 'themoviedb');
        self::assertSame('The next scan fetches the other episode orders', $unfetched->detail());
    }

    /**
     * Every season has a column of its own, however many there are, and each row names the keys
     * the comparison picker finds it by.
     */
    public function testTheSeasonTableHasEverySeasonAndTheKeysOfEachRow(): void
    {
        $table = self::hours()->seasonTable();

        self::assertSame(range(0, 40), $table['seasons'], 'Nothing is folded.');
        self::assertSame(['On Disk', 'TMDB Aired', 'TVDB Aired'], array_column($table['rows'], 'label'));
        self::assertSame([['disk'], ['tmdb', 'best'], ['tvdb']], array_column($table['rows'], 'keys'));
        self::assertSame([false, true, false], array_column($table['rows'], 'best'));
        self::assertSame(30, $table['rows'][0]['cells'][34]);
        self::assertSame(0, $table['rows'][0]['cells'][1], 'A season with no file holds none.');
        self::assertSame(33, $table['rows'][1]['cells'][37]);
        self::assertSame(31, $table['rows'][2]['cells'][37]);
        self::assertSame(['Specials', '1', '40'], [EpisodeOrderReviewRow::seasonName(0), EpisodeOrderReviewRow::seasonName(1), EpisodeOrderReviewRow::seasonName(40)]);
    }

    /**
     * OWNER-MATCHES-ON-DISK: On Disk's cell under Matches on Disk says how many files
     * on disk each order's count is out of, as "1 file" for one, and nothing while no order is counted.
     */
    public function testOnDiskSaysHowManyFilesEachOrdersCountIsOutOf(): void
    {
        $lines = [
            self::line('Aired', 'aired:', [1 => 60], new EpisodeOrderScore(48, 12, 0, 0, null), best: true),
            self::line('Absolute', 'absolute:', [1 => 60], new EpisodeOrderScore(60, 0, 0, 0, null)),
        ];
        self::assertSame(['60 episodes', '48 of 60', '60 of 60'], array_column(self::row(EpisodeOrderGroup::Switch, [1 => 60], $lines)->seasonTable()['rows'], 'fit'));
        self::assertSame('1 episode', self::row(EpisodeOrderGroup::Switch, [1 => 1], [self::line('Aired', 'aired:', [1 => 1], new EpisodeOrderScore(1, 0, 0, 0, null), best: true)])->seasonTable()['rows'][0]['fit']);
        self::assertSame('', self::row(EpisodeOrderGroup::Needs, [1 => 1], [new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 1], null, false, '', true)])->seasonTable()['rows'][0]['fit']);
    }

    /**
     * The season table of the Episode Matching card says how many files each order holds at their
     * own numbers and whether Plex offers it, so a person sees why the best one wins.
     */
    public function testEachOrderOfTheSeasonTableSaysHowManyFilesItHoldsAndWhetherPlexOffersIt(): void
    {
        $lines = [
            self::line('Seasons', 'alternate:5eb730', [1 => 3], new EpisodeOrderScore(3, 0, 0, 0, null), best: true, offered: EpisodeOrderLine::OFFERED),
            self::line('Aired', 'aired:', [1 => 3], new EpisodeOrderScore(1, 2, 0, 0, null), inUse: true, offered: EpisodeOrderLine::OFFERED_UNKNOWN),
            self::line('Absolute', 'absolute:', [1 => 3], new EpisodeOrderScore(0, 3, 0, 0, null), offered: EpisodeOrderLine::NOT_OFFERED),
            self::tvdb([1 => 3]),
        ];
        $rows = self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines)->seasonTable()['rows'];

        self::assertSame(['3 episodes', '3 of 3', '1 of 3', '0 of 3', ''], array_column($rows, 'fit'));
        self::assertSame([false, true, false, false, false], array_column($rows, 'fits'));
        self::assertSame(['', 'Offered', 'After a refresh', 'Not offered', ''], array_column($rows, 'inPlex'));
        self::assertSame([false, false, false, false, true], array_column($rows, 'tvdb'));
        self::assertSame([false, false, true, false, true], array_column($rows, 'inUse'));
        self::assertSame(['', 'alternate:5eb730', 'aired:', 'absolute:', 'aired:'], array_column($rows, 'value'));
        self::assertSame(['', 'themoviedb', 'themoviedb', 'themoviedb', 'thetvdb'], array_column($rows, 'service'));
        self::assertSame(['', '', '', '', ''], array_column(self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines, serverOrder: '')->seasonTable()['rows'], 'inPlex'), 'No Plex offers orders for the series.');
    }

    /**
     * L3: each Jellyfin or Emby server that holds the series gets a column of its own, headed In
     * Jellyfin or In Emby by its type, saying whether that server offers each order, and the name
     * of an order only such a server can set opens that server's Set.
     */
    public function testEachJellyfinOrEmbyServerHasAColumnSayingWhetherItOffersEachOrder(): void
    {
        $lines = [
            self::line('Aired', 'aired:', [1 => 3], new EpisodeOrderScore(3, 0, 0, 0, null), best: true),
            self::line('Absolute', 'absolute:', [1 => 3], new EpisodeOrderScore(0, 3, 0, 0, null)),
            self::tvdb([1 => 3]),
        ];
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 6, 'Jellyfin', [0, 2], true, wishes: [0 => 'library', 2 => 'order:absolute'], connectionKey: 'jellyfin_den');
        $emby = (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Emby');
        $table = self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines, serverOrder: '', usedBy: [$jellyfin, $emby])->seasonTable();

        self::assertSame([['label' => 'In Jellyfin', 'name' => 'Den', 'tip' => 'Whether Den offers each order under Display order'], ['label' => 'In Emby', 'name' => 'Attic', 'tip' => 'Whether Attic offers each order under Display order']], $table['displayServers']);
        self::assertSame([['', ''], ['Offered', ''], ['Not offered', ''], ['Offered', '']], array_column($table['rows'], 'inDisplay'), 'Emby has stored no orders yet, so its cells stay empty.');
    }

    /**
     * ORDER-TAB-NOTES-FOR-513: with two Plex servers holding the series, each Plex server gets a
     * column of its own, headed with its name, saying whether it lists each order for the series from
     * its own list, because two servers can list different orders, and one In Plex column would
     * speak for the first server alone. One of TVDB's orders a server lists says Not updated, as In
     * Plex does, and each server's cell on the row of the order it shows says what it shows wrong.
     */
    public function testEachOfTwoPlexServersHasAColumnOfItsOwn(): void
    {
        $lines = [
            self::line('Aired', 'aired:', [1 => 3], new EpisodeOrderScore(3, 0, 0, 0, null), best: true, offered: EpisodeOrderLine::OFFERED),
            self::line('Absolute', 'absolute:', [1 => 3], new EpisodeOrderScore(0, 3, 0, 0, null), offered: EpisodeOrderLine::OFFERED),
            self::tvdb([1 => 3]),
        ];
        $den = (new EpisodeOrderUser('plex', 'Den', 'Den shows this series.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 4, 'Plex', [0, 1, 2], true, connectionKey: 'plex_den');
        $attic = (new EpisodeOrderUser('plex', 'Attic & <b>Co</b>', 'Attic shows this series.', 1))->asServer(EpisodeOrderUser::SHOW_ORDER, 5, 'Plex', [0], true, connectionKey: 'plex_attic');
        $table = self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines, usedBy: [$den, $attic])->seasonTable();

        self::assertFalse($table['plexColumn'], 'No one In Plex column speaks for both servers.');
        self::assertSame(['', '', '', ''], array_column($table['rows'], 'inPlex'));
        self::assertSame(['In Den', 'In Attic & <b>Co</b>'], array_column($table['displayServers'], 'label'));
        self::assertSame([['', ''], ['Offered', 'Offered'], ['Offered', 'Not offered'], ['Not updated', 'Not offered']], array_column($table['rows'], 'inDisplay'));
        self::assertSame([false, true, true, false], array_map(static fn(array $row): bool => ($row['displayShows'][0] ?? null) !== null || ($row['displayShows'][1] ?? null) !== null, $table['rows']), 'Each server has a cell on the row of the order it shows.');
    }

    /**
     * OWNER-TVDB-SAME-NUMBER-BLANK: TheTVDB's row says how many files it holds at their own numbers
     * from its own stored counts, as Aikatsu Stars! holds 100 of 100 in TVDB Aired, and marks it as
     * every file. Its cell stays empty only while its counts are not stored, and On Disk counts its
     * files while no TMDB order is counted. Closest can be one of TVDB's orders, which the row's
     * Closest tag follows, but the picker's `best` key stays on the closest TMDB order, because the
     * picker names it Closest TMDB Order.
     */
    public function testTheTvdbRowSaysHowManyFilesItHoldsAtTheSameNumber(): void
    {
        $lines = [
            self::line('Year Season', 'alternate:g1', [1 => 100], new EpisodeOrderScore(100, 0, 0, 0, null), best: true),
            self::line('Aired', 'aired:', [1 => 100], new EpisodeOrderScore(50, 50, 0, 0, null), inUse: true),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 100], new EpisodeOrderScore(100, 0, 0, 0, null), true),
        ];
        $rows = self::row(EpisodeOrderGroup::Switch, [1 => 100], $lines)->seasonTable()['rows'];

        self::assertSame(['100 episodes', '100 of 100', '50 of 100', '100 of 100'], array_column($rows, 'fit'));
        self::assertSame([false, true, false, true], array_column($rows, 'fits'));
        self::assertSame([false, true, false, false], array_column($rows, 'best'));
        self::assertSame([['disk'], ['best'], ['tmdb'], ['tvdb']], array_column($rows, 'keys'));

        $tvdbClosest = [$lines[0]->withBest(false), $lines[1], $lines[2]->withBest(true)];
        $rows = self::row(EpisodeOrderGroup::Switch, [1 => 100], $tvdbClosest)->seasonTable()['rows'];
        self::assertSame([false, false, false, true], array_column($rows, 'best'), "Closest can be one of TVDB's orders.");
        self::assertSame([['disk'], ['best'], ['tmdb'], ['tvdb']], array_column($rows, 'keys'), "The picker's Closest TMDB Order stays on a TMDB order.");

        $lines[2] = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 100], new EpisodeOrderScore(96, 3, 0, 1, null), true);
        $rows = self::row(EpisodeOrderGroup::Switch, [1 => 100], $lines)->seasonTable()['rows'];
        self::assertSame(['96 of 100', false], [$rows[3]['fit'], $rows[3]['fits']]);

        $lines[2] = self::tvdb([1 => 100]);
        self::assertSame(['', false], array_values(array_intersect_key(self::row(EpisodeOrderGroup::Switch, [1 => 100], $lines)->seasonTable()['rows'][3], ['fit' => 0, 'fits' => 0])), 'TheTVDB\'s counts are not stored yet.');

        $only = [new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 100], new EpisodeOrderScore(100, 0, 0, 0, null), true)];
        self::assertSame(['100 episodes', '100 of 100'], array_column(self::row(EpisodeOrderGroup::Needs, [1 => 100], $only)->seasonTable()['rows'], 'fit'), 'On Disk counts the episodes TheTVDB counted while no TMDB order is counted.');
    }

    /**
     * Closest is the order of either provider with the most files at their own number. Among
     * orders with as many, it is first one that Tabularr or the media manager already uses, then
     * one that every media server holding the series can show, and only then the one with fewer
     * files to review or without a match and the aired order before the others. A Plex server can
     * show an order it lists for the series, and a Jellyfin or Emby server an aired, DVD, or
     * absolute order of the provider it reads the series' episodes from, so Plex decides only for a
     * series a Plex server holds.
     */
    public function testClosestRanksTheOrdersOfBothProviders(): void
    {
        $tvdb = static fn(string $label, string $value, int $same): EpisodeOrderLine => new EpisodeOrderLine('thetvdb', 'TVDB', $label, $value, [1 => 10], new EpisodeOrderScore($same, 10 - $same, 0, 0, null), false);
        $lines = [
            self::line('Aired', 'aired:', [1 => 10], new EpisodeOrderScore(5, 5, 0, 0, null)),
            self::line('Seasons', 'alternate:g1', [1 => 10], new EpisodeOrderScore(8, 2, 0, 0, null)),
            $tvdb('Aired', 'aired:', 8),
            $tvdb('DVD', 'dvd:', 9),
        ];
        self::assertSame(3, EpisodeOrderReviewRow::closestOf($lines, []), 'The most files at their number win, whichever provider has them.');

        $lines[3] = $tvdb('DVD', 'dvd:', 8);
        self::assertSame(2, EpisodeOrderReviewRow::closestOf($lines, []), 'Of a tie the aired order comes first.');
        self::assertSame(3, EpisodeOrderReviewRow::closestOf($lines, [new EpisodeOrderUser('sonarr', 'Sonarr', '', 3)]), 'The order Sonarr uses wins the tie.');
        self::assertSame(1, EpisodeOrderReviewRow::closestOf($lines, [new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 1)]), 'The order Tabularr uses wins the tie.');
        self::assertSame(2, EpisodeOrderReviewRow::closestOf($lines, [new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 1, EpisodeOrderUser::WAITING)]), 'An order Tabularr only waits to use is not used yet.');
        self::assertSame(2, EpisodeOrderReviewRow::closestOf($lines, [new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 0)]), 'Use decides only among orders with as many files at their number.');

        $plex = static fn(int ...$lists): EpisodeOrderUser => new EpisodeOrderUser('plex', 'Plex', '', null, kind: EpisodeOrderUser::SHOW_ORDER, connectionId: 2, typeLabel: 'Plex', lists: array_values($lists), listsRead: true);
        $jellyfin = static fn(string $readsFrom): EpisodeOrderUser => new EpisodeOrderUser('jellyfin', 'Jellyfin', '', null, kind: EpisodeOrderUser::DISPLAY_ORDER, connectionId: 5, typeLabel: 'Jellyfin', readsFrom: $readsFrom);
        self::assertSame(1, EpisodeOrderReviewRow::closestOf($lines, [$plex(1)]), 'The order Plex lists wins the tie.');
        self::assertSame(3, EpisodeOrderReviewRow::closestOf($lines, [$plex(1, 3), $jellyfin('TVDB')]), 'Only TVDB DVD can be shown on both servers.');
        self::assertSame(3, EpisodeOrderReviewRow::closestOf($lines, [new EpisodeOrderUser('sonarr', 'Sonarr', '', 3), $plex(1)]), 'An order in use comes before one every server can show.');

        $tie = [self::line('Aired', 'aired:', [1 => 10], new EpisodeOrderScore(9, 1, 0, 0, null)), $tvdb('DVD', 'dvd:', 9)];
        self::assertSame(0, EpisodeOrderReviewRow::closestOf($tie, []));
        self::assertSame(1, EpisodeOrderReviewRow::closestOf($tie, [$jellyfin('TVDB')]), 'Without a Plex server, Jellyfin decides.');
        self::assertSame(0, EpisodeOrderReviewRow::closestOf($tie, [$jellyfin('TVDB'), $plex()]), 'A Plex server that lists neither leaves the tie to the aired order.');
        self::assertNull(EpisodeOrderReviewRow::closestOf([new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 10], null, false)], []), 'An order not counted yet is no Closest.');
    }

    /**
     * OWNER-ORDER-USED-BY-ICONS: In Plex says only whether Plex offers an order, because the Plex
     * icon in Used By says which order Plex shows the series in. OWNER-USED-BY-NO-BLANK-SLOTS: each
     * row lists only the apps that use its order, side by side in the order of the apps, Tabularr,
     * then the media manager, then the media servers, so no row keeps a gap for an app that uses
     * another order. An app whose order has no row is listed apart.
     */
    public function testTheSeasonTableSaysWhichOrderPlexShowsAndWhichTabularrUses(): void
    {
        $lines = [
            self::line('Seasons', 'alternate:5eb730', [1 => 3], new EpisodeOrderScore(3, 0, 0, 0, null), best: true, offered: EpisodeOrderLine::OFFERED)->withInPlexNow(EpisodeOrderLine::PLEX_CURRENT),
            self::line('Aired', 'aired:', [1 => 3], new EpisodeOrderScore(1, 2, 0, 0, null), inUse: true, offered: EpisodeOrderLine::OFFERED)->withInPlexNow(EpisodeOrderLine::PLEX_LIBRARY),
            self::tvdb([1 => 3]),
        ];
        $tabularr = new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by TMDB Aired (matches Sonarr).', 1);
        $sonarr = new EpisodeOrderUser('sonarr', 'Sonarr', 'Sonarr numbers the files of this series in TVDB Aired, the episode order the series has in Sonarr.', 2);
        $plex = new EpisodeOrderUser('plex', 'Plex', 'Plex shows this series in TMDB Seasons, the order the series is set to.', 0);
        $jellyfin = new EpisodeOrderUser('jellyfin', 'Jellyfin', 'Jellyfin shows this series in its Story Arc order, the display order the series sets, which this table has no row for.', null);
        $table = self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines, usedBy: [$tabularr, $sonarr, $jellyfin, $plex])->seasonTable();

        self::assertSame(['', 'Offered', 'Offered', ''], array_column($table['rows'], 'inPlex'), 'Current and Library Default are the Plex icon\'s.');
        self::assertSame([[], [$plex], [$tabularr], [$sonarr]], array_column($table['rows'], 'usedBy'), 'A row lists only the apps that use its order, with no gap kept for the others.');
        self::assertSame([$jellyfin], $table['elsewhere']);
        self::assertArrayNotHasKey('used', $table['rows'][2], 'No row is bold: the washed row is the order a card is open on.');

        $all = self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines, usedBy: [new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 2), new EpisodeOrderUser('sonarr', 'Sonarr', '', 2)])->seasonTable();
        self::assertSame([[], [], [], ['Tabularr', 'Sonarr']], array_map(static fn(array $users): array => array_map(static fn(EpisodeOrderUser $user): string => $user->name, $users), array_column($all['rows'], 'usedBy')), 'Apps that agree stand side by side on one row, Tabularr first.');
        self::assertSame([[], [], [], []], array_column(self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines)->seasonTable()['rows'], 'usedBy'), 'A series no app uses an order of has no icons.');

        // The facts leave out what the table shows: the order Plex shows, the order Tabularr uses, and who manages the files.
        $row = new EpisodeOrderReviewRow(1, 'Dark', 2017, '/tv/Dark', 'ended', EpisodeOrderGroup::Switch, [1 => 3], $lines, "Plex: the library's default, The Movie Database (Aired)", '', '', true, managedBy: 'Sonarr', orderSource: 'matches Sonarr');
        self::assertSame(['TMDB Seasons matches every episode', 'Ended', '1 season, 3 episodes'], $row->facts());
        self::assertSame(['Ended', '1 season, 3 episodes'], array_map(strval(...), $row->factTexts(withFit: false)), 'An Episode Matching card says the order that matches every file in its callout, not among its facts.');
        self::assertSame('matches Sonarr', $row->orderSource, 'The tooltip of Tabularr\'s icon says where its order came from.');
    }

    /**
     * OWNER-ORDER-MARKS-LAG-SET: while an app is being moved to an order the row says it waits, so
     * the Order tab draws itself again when a task ends.
     */
    public function testARowWaitsWhileAnAppIsBeingMovedToAnOrder(): void
    {
        $lines = [
            self::line('Seasons', 'alternate:5eb730', [1 => 3], new EpisodeOrderScore(3, 0, 0, 0, null), best: true),
            self::line('Aired', 'aired:', [1 => 3], new EpisodeOrderScore(1, 2, 0, 0, null), inUse: true),
        ];
        $waits = static fn(EpisodeOrderUser ...$usedBy): bool => self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines, usedBy: array_values($usedBy))->waits();

        self::assertFalse($waits(new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 1)));
        self::assertTrue($waits(new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 1), new EpisodeOrderUser('plex', 'Plex', '', 0, EpisodeOrderUser::WAITING)));
        self::assertTrue($waits(new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', null, EpisodeOrderUser::WAITING)), 'A wait on an order the table has no row for waits too.');
        self::assertFalse($waits(new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 0, EpisodeOrderUser::FAILED)), 'A failure waits for nothing.');
    }

    /**
     * Plex still lists TheTVDB's orders, so the In Plex cell of
     * one it lists says Not updated whatever the day, and Not offered where
     * Plex lists it no longer, and its tooltip says since when and why.
     */
    public function testTheTvdbCellSaysNoLongerUpdatedWhilePlexListsTheOrder(): void
    {
        $listed = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 3], new EpisodeOrderScore(3, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED);
        $gone = new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 3], new EpisodeOrderScore(3, 0, 0, 0, null), false, EpisodeOrderLine::NOT_OFFERED);
        $rows = self::row(EpisodeOrderGroup::Switch, [1 => 3], [$listed, $gone])->seasonTable()['rows'];

        self::assertSame(['', 'Not updated', 'Not offered'], array_column($rows, 'inPlex'));

        $dates = new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC');
        self::assertSame('Plex still offers this order but has gotten no new data from TVDB since 2026-12-03, so episodes added and changes made at TVDB after that day do not reach Plex in this order.', EpisodeOrderLine::tvdbInPlexTooltip($dates));
        self::assertStringContainsString('since December 3, 2026,', EpisodeOrderLine::tvdbInPlexTooltip(new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC')));
        self::assertSame('Plex has gotten no new data from TVDB since 2026-12-03. What a series already has stays, but episodes added and changes made at TVDB after that day do not reach a series pinned to TVDB\'s order.', EpisodeOrderLine::tvdbDataWarning($dates));
    }

    /**
     * No row of the season table names an order a media server could be set to, because a series'
     * order is changed only by clicking its name on the card and choosing an action in a panel
     * below, which the card's own panels and EpisodeOrderReaches decide.
     */
    public function testNoRowOfTheSeasonTableNamesAnOrderToSetOnAServer(): void
    {
        $lines = [
            self::line('Seasons', 'alternate:5eb730', [1 => 10], new EpisodeOrderScore(10, 0, 0, 0, null), best: true, offered: EpisodeOrderLine::OFFERED),
            self::line('Aired', 'aired:', [1 => 10], new EpisodeOrderScore(8, 2, 0, 0, null), offered: EpisodeOrderLine::OFFERED_UNKNOWN),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 10], null, true),
        ];
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 6, 'Jellyfin', [0, 1], true, wishes: [0 => 'library', 1 => 'order:absolute'], connectionKey: 'jellyfin_den');

        foreach (self::row(EpisodeOrderGroup::Switch, [1 => 10], $lines, usedBy: [$jellyfin])->seasonTable()['rows'] as $row) {
            self::assertSame([], array_intersect(['wish', 'wishConnection', 'wishServer'], array_keys($row)), $row['label']);
        }
    }

    /** A server that shows files wrong says how many, by kind. */
    public function testEachServerSaysWhatItShows(): void
    {
        self::assertSame('shows all 187 files as the right episode', self::server('Plex', 0, 0)->sentence());
        self::assertSame('shows 6 files as the wrong episode', self::server('Plex', 6, 0)->sentence());
        self::assertSame('shows 1 file as no episode', self::server('Plex', 0, 1)->sentence());
        self::assertSame('shows 16 files as the wrong episode and 74 files as no episode', self::server('Jellyfin', 16, 74)->sentence());
    }

    /**
     * EPISODE-MATCHING-DIALOG-ROWS 6: a server whose only wrong files are specials gets a sentence of
     * its own, because Tabularr counts no special in an order, so no order puts them right. It names how
     * many and the server's own control that matches the series again, and opens no Set. A server
     * with other wrong files keeps its line.
     */
    public function testAServerThatShowsOnlySpecialsWrongSaysTheyAreMatchedAgainInIt(): void
    {
        $plex = (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0], true, connectionKey: 'plex_main');
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', [0], true, connectionKey: 'jellyfin_1');
        $emby = (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 8, 'Emby', [0], true, connectionKey: 'emby_1');
        $row = self::row(EpisodeOrderGroup::Switch, [1 => 10], [self::line('DVD', 'dvd:', [1 => 10], new EpisodeOrderScore(10, 0, 0, 0, null), best: true)], [
            new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex', specials: 2),
            new EpisodeServerShows(7, 'Den', 'jellyfin', 10, 0, 0, false, 'Jellyfin', specials: 1),
            new EpisodeServerShows(8, 'Attic', 'emby', 10, 3, 0, false, 'Emby', specials: 1),
        ], usedBy: [$plex, $jellyfin, $emby]);

        self::assertSame([
            ['text' => 'Plex Main shows 2 specials as the wrong episode. Tabularr counts no special in an episode order, so no order puts them right, and Fix Match on the series in Plex matches them again', 'connection' => '', 'type' => 'Plex'],
            ['text' => 'Den shows 1 special as the wrong episode. Tabularr counts no special in an episode order, so no order puts it right, and Identify on the series in Jellyfin matches it again', 'connection' => '', 'type' => 'Jellyfin'],
        ], $row->wrongOnServers(), 'Attic says its 3 wrong files in its own cell.');
    }

    /**
     * EPISODE-MATCHING-DIALOG-ROWS m458i: each media server says what it shows in its own column, on
     * the row of the order it uses: how many files it shows as the wrong episode and as none, each
     * value on a line of its own and the cell opening the dialog of the files it shows wrong, All correct where it shows
     * every file right, and Not read yet where Tabularr holds no read of its episodes. Every other
     * cell keeps whether the server offers the order, and a server so placed has no line in the note.
     */
    public function testEachServerSaysWhatItShowsInItsColumnOnTheRowOfItsOrder(): void
    {
        $lines = [
            self::line('Aired', 'aired:', [1 => 30], new EpisodeOrderScore(9, 21, 0, 0, null), offered: EpisodeOrderLine::OFFERED),
            self::line('DVD', 'dvd:', [1 => 30], new EpisodeOrderScore(30, 0, 0, 0, null), best: true, offered: EpisodeOrderLine::OFFERED),
            self::tvdb([1 => 30]),
        ];
        $plex = (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0, 1], true, connectionKey: 'plex_main');
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series.', 2))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', [0, 2], true, connectionKey: 'jellyfin_den');
        $emby = (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 8, 'Emby', [0, 1], true, connectionKey: 'emby_attic');
        $loft = (new EpisodeOrderUser('jellyfin', 'Loft', 'Loft shows this series.', 1))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 9, 'Jellyfin', [1], true, connectionKey: 'jellyfin_loft');
        $row = self::row(EpisodeOrderGroup::Switch, [1 => 30], $lines, [
            new EpisodeServerShows(2, 'Plex Main', 'plex', 30, 20, 1, true, 'Plex'),
            new EpisodeServerShows(7, 'Den', 'jellyfin', 30, 0, 0, false, 'Jellyfin'),
            new EpisodeServerShows(8, 'Attic', 'emby', 30, 21, 0, false, 'Emby'),
        ], usedBy: [$plex, $jellyfin, $emby, $loft]);
        $table = $row->seasonTable();
        $wrong = static fn(array $values, string $connection, string $type): array => ['values' => $values, 'connection' => $connection, 'type' => $type, 'wrong' => true];
        $plain = static fn(string $value): array => ['values' => [$value], 'connection' => '', 'type' => '', 'wrong' => false];

        self::assertSame([null, $wrong(["20\u{a0}wrong", "1\u{a0}not\u{a0}matched"], 'plex_main', 'Plex'), null, null], array_column($table['rows'], 'plexShows'));
        self::assertSame([
            [null, null, null],
            [null, $wrong(["21\u{a0}wrong"], 'emby_attic', 'Emby'), null],
            [null, null, $plain("Not\u{a0}read\u{a0}yet")],
            [$plain("All\u{a0}correct"), null, null],
        ], array_column($table['rows'], 'displayShows'));
        self::assertSame(['', 'Offered', 'Offered', ''], array_column($table['rows'], 'inPlex'), 'The cells the counts leave keep what they say.');
        self::assertSame([], $row->wrongOnServers(), 'Every server says what it shows in its own cell.');
    }

    /**
     * m519j item 2: a server's cell said All correct while the server showed files wrong, on 24 after
     * Plex unmatched 180 episodes and on 19-2's TVDB DVD row, whose Jellyfin cell said All correct
     * while 30 of its 38 files were Not known in Set Episode Order. The cell says All correct only
     * where the server shows every file on disk as the right episode. It counts the files it shows as
     * no episode as not matched, the files it holds no episode of as missing, and the files whose episode
     * Tabularr cannot tell as not known, as the dialog says Not known, on Plex, Jellyfin, and Emby alike.
     */
    public function testACellSaysAllCorrectOnlyWhereTheServerShowsEveryFileRight(): void
    {
        $lines = [self::line('DVD', 'dvd:', [1 => 38], new EpisodeOrderScore(38, 0, 0, 0, null), best: true, offered: EpisodeOrderLine::OFFERED)];
        $plex = (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0], true, connectionKey: 'plex_main');
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', [0], true, connectionKey: 'jellyfin_den');
        $emby = (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 8, 'Emby', [0], true, connectionKey: 'emby_attic');
        $row = self::row(EpisodeOrderGroup::Switch, [1 => 38], $lines, [
            new EpisodeServerShows(2, 'Plex Main', 'plex', 20, 0, 2, true, 'Plex', notHeld: 18),
            new EpisodeServerShows(7, 'Den', 'jellyfin', 38, 0, 0, false, 'Jellyfin', unknown: 30),
            new EpisodeServerShows(8, 'Attic', 'emby', 38, 3, 0, false, 'Emby', unknown: 1),
        ], usedBy: [$plex, $jellyfin, $emby]);
        $table = $row->seasonTable();
        $wrong = static fn(array $values, string $connection, string $type): array => ['values' => $values, 'connection' => $connection, 'type' => $type, 'wrong' => true];

        $dvd = array_values(array_filter($table['rows'], static fn(array $line): bool => ($line['plexShows'] ?? null) !== null))[0] ?? self::fail('no row of the order the servers use');
        self::assertSame($wrong(["2\u{a0}not\u{a0}matched", "18\u{a0}missing"], 'plex_main', 'Plex'), $dvd['plexShows'], 'Plex shows 2 files as no episode and holds no episode of 18 others.');
        self::assertSame([$wrong(["30\u{a0}not\u{a0}known"], 'jellyfin_den', 'Jellyfin'), $wrong(["3\u{a0}wrong", "1\u{a0}not\u{a0}known"], 'emby_attic', 'Emby')], $dvd['displayShows']);
        self::assertSame("Den shows 8 files as the right episode, and Tabularr cannot tell which episode it shows for the other 30", 'Den ' . $row->servers[1]->sentence());
        self::assertSame('Plex Main shows 2 files as no episode and holds no episode of 18 files', 'Plex Main ' . $row->servers[0]->sentence());
    }

    /** A cell with every kind says each on a line of its own, from the files shown wrong to those Tabularr cannot tell. */
    public function testACellSaysEachKindOfFileNotShownRightApart(): void
    {
        $shows = new EpisodeServerShows(2, 'Plex Main', 'plex', 30, 2, 7, true, 'Plex', unknown: 3, notHeld: 1);

        self::assertSame(["2\u{a0}wrong", "7\u{a0}not\u{a0}matched", "1\u{a0}missing", "3\u{a0}not\u{a0}known"], $shows->problemValues());
        self::assertFalse((new EpisodeServerShows(2, 'Plex Main', 'plex', 30, 0, 1))->allCorrect(), 'A file that is not matched is not right.');
        self::assertFalse((new EpisodeServerShows(2, 'Plex Main', 'plex', 30, 0, 0, notHeld: 1))->allCorrect(), 'Neither is one that is missing.');
    }

    /**
     * 519 13: what a sync stored of a server that shows every file by its file name alone, with no
     * episode ID, counts each file as one Tabularr cannot tell, so the cell says not known and never
     * All correct, on Emby as on Plex and Jellyfin.
     */
    public function testAStoredServerThatShowsFilesByNameAloneIsNotKnownNeverAllCorrect(): void
    {
        foreach (['emby' => 'Emby', 'jellyfin' => 'Jellyfin', 'plex' => 'Plex'] as $service => $label) {
            $shows = EpisodeServerShows::of(['connectionId' => 8, 'name' => 'Attic', 'service' => $service, 'files' => 38, 'another' => 0, 'unmatched' => 0, 'specials' => 0, 'unknown' => 38], false, $label);

            self::assertFalse($shows->allCorrect(), $label);
            self::assertSame(['values' => ["38\u{a0}not\u{a0}known"], 'connection' => 'attic', 'type' => $label, 'wrong' => true], EpisodeOrderReviewRow::shownCell($shows, 'attic', $label), $label);
        }
    }

    /**
     * A server whose only wrong files are specials says how many in its cell, and the words after
     * the count wrap at their space, because the column is narrow and "1 special wrong" kept whole
     * by non-breaking spaces would break inside a word. The number still never stands apart from
     * its noun.
     */
    public function testAServerThatShowsOnlySpecialsWrongSaysSoInAValueThatWrapsAtItsWords(): void
    {
        $lines = [self::line('Aired', 'aired:', [1 => 30], new EpisodeOrderScore(30, 0, 0, 0, null), best: true, offered: EpisodeOrderLine::OFFERED)];
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', [0], true, connectionKey: 'jellyfin_den');
        $row = self::row(EpisodeOrderGroup::Fits, [1 => 30], $lines, [
            new EpisodeServerShows(7, 'Den', 'jellyfin', 30, 0, 0, false, 'Jellyfin', specials: 1),
        ], usedBy: [$jellyfin]);

        self::assertSame(
            [[['values' => ["1\u{a0}special wrong"], 'connection' => '', 'type' => '', 'wrong' => false]]],
            array_values(array_filter(array_column($row->seasonTable()['rows'], 'displayShows'), static fn(array $cells): bool => array_filter($cells) !== [])),
        );
    }

    /**
     * A server that holds only the specials of a series and shows none of them wrong says All correct
     * in its cell, and its sentence says it holds only specials rather than that it shows all 0
     * files as the right episode.
     */
    public function testAServerThatHoldsOnlySpecialsSaysAllRight(): void
    {
        $lines = [self::line('Aired', 'aired:', [1 => 30], new EpisodeOrderScore(30, 0, 0, 0, null), best: true, offered: EpisodeOrderLine::OFFERED)];
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', [0], true, connectionKey: 'jellyfin_den');
        $shows = new EpisodeServerShows(7, 'Den', 'jellyfin', 0, 0, 0, false, 'Jellyfin');
        $row = self::row(EpisodeOrderGroup::Fits, [1 => 30], $lines, [$shows], usedBy: [$jellyfin]);

        self::assertSame(
            [[['values' => ["All\u{a0}correct"], 'connection' => '', 'type' => '', 'wrong' => false]]],
            array_values(array_filter(array_column($row->seasonTable()['rows'], 'displayShows'), static fn(array $cells): bool => array_filter($cells) !== [])),
        );
        self::assertSame('holds only specials of this series', $shows->sentence());
    }

    /**
     * EPISODE-MATCHING-DIALOG-ROWS m458i: a server whose order has no row in the table, or whose
     * column the table does not draw because its sync stored no orders, keeps its line in the note,
     * with its link to the dialog of the files it shows wrong, because the table has no cell for it.
     */
    public function testAServerTheTableHasNoCellForKeepsItsLineInTheNote(): void
    {
        $lines = [self::line('Aired', 'aired:', [1 => 16], new EpisodeOrderScore(16, 0, 0, 0, null), best: true)];
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series in an order this table has no row for.', null))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', [], true, connectionKey: 'jellyfin_den');
        $emby = (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', 0))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 8, 'Emby', connectionKey: 'emby_attic');
        $row = self::row(EpisodeOrderGroup::Switch, [1 => 16], $lines, [
            new EpisodeServerShows(7, 'Den', 'jellyfin', 16, 8, 0, false, 'Jellyfin'),
            new EpisodeServerShows(8, 'Attic', 'emby', 16, 2, 0, false, 'Emby'),
        ], serverOrder: '', usedBy: [$jellyfin, $emby]);

        self::assertSame([
            ['text' => 'Den shows 8 files as the wrong episode', 'connection' => 'jellyfin_den', 'type' => 'Jellyfin'],
            ['text' => 'Attic shows 2 files as the wrong episode', 'connection' => 'emby_attic', 'type' => 'Emby'],
        ], $row->wrongOnServers());
    }

    /**
     * EPISODE-MATCHING-DIALOG-ROWS m458i: the card's note says nothing the table shows, so an order
     * that has every file at its number, which the table shows by its count, its Closest tag, and
     * Tabularr's icon, gets no sentence, while what the table cannot show stays: why no order has
     * every file at its number, the files to review, and a random order.
     */
    public function testTheReasonLeavesOutWhatTheTableShows(): void
    {
        $fits = self::row(EpisodeOrderGroup::Switch, [1 => 3], [self::line('Aired', 'aired:', [1 => 3], new EpisodeOrderScore(3, 0, 0, 0, null), best: true)], usedBy: [new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 0)]);
        $short = self::row(EpisodeOrderGroup::Needs, [1 => 3], [self::line('Aired', 'aired:', [1 => 3], new EpisodeOrderScore(1, 2, 0, 0, null), best: true)]);

        self::assertSame('', (string) $fits->reason());
        self::assertSame('No order has every episode at the same episode number. In the closest, TMDB Aired, 2 episodes are at another number.', (string) $short->reason());
    }

    /**
     * Reorder Files lists the episodes of the order Tabularr numbers the series by, which
     * Rename Files to Episode Order renames by. Each provider's line marks the order it is set to, so
     * that is the line Tabularr's icon stands on, TVDB's here, and never simply the first marked line.
     */
    public function testTheNumberingLineIsTheOneTabularrsIconStandsOn(): void
    {
        $tmdb = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 9], null, true);
        $tvdb = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 9], null, true);
        $row = new EpisodeOrderReviewRow(
            1,
            'Dark',
            2017,
            '/tv/Dark',
            'ended',
            EpisodeOrderGroup::Fits,
            [1 => 9],
            [$tmdb, $tvdb],
            '',
            '',
            '',
            true,
            usedBy: [new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by TVDB Aired.', 1)],
        );

        self::assertSame($tvdb, $row->numberingLine());
        self::assertNull((new EpisodeOrderReviewRow(1, 'Dark', 2017, '/tv/Dark', 'ended', EpisodeOrderGroup::Fits, [1 => 9], [$tmdb, $tvdb], '', '', '', true))->numberingLine());
    }

    /**
     * For a series no media manager manages, the card's notice counts the files named for other
     * episodes than the ones Tabularr has them on, worded like the Sonarr warning, and says nothing
     * while there are none.
     */
    public function testTheNoticeCountsTheFilesNamedForOtherEpisodesThanTabularrHasThemOn(): void
    {
        $row = new EpisodeOrderReviewRow(1, 'Happy Endings', 2011, '/tv/Happy Endings', 'ended', EpisodeOrderGroup::Fits, [1 => 13], [], '', '', '', true);

        self::assertSame('', $row->namedInTabularrNotice());
        self::assertSame('1 file is named for another episode than the one Tabularr has it on.', $row->withNamedInTabularr(1)->namedInTabularrNotice());
        self::assertSame('12 files are named for other episodes than the ones Tabularr has them on.', $row->withNamedInTabularr(12)->namedInTabularrNotice());
        self::assertSame('', $row->withNamedInTabularr(12)->namedOtherwiseWarning(), 'the Sonarr warning stays for the files Sonarr manages');
    }

    private static function server(string $type, int $another, int $unmatched): EpisodeServerShows
    {
        return new EpisodeServerShows(1, $type . ' Main', strtolower($type), 187, $another, $unmatched, $type === 'Plex', $type);
    }

    /** 48 Hours as the reference library holds it: 7 seasons of files in a series of 40, which fits no TMDB order. */
    private static function hours(): EpisodeOrderReviewRow
    {
        $tmdb = [0 => 46, 1 => 29, 2 => 61, 3 => 1, 4 => 1, 5 => 1, 6 => 1, 7 => 1, 8 => 1, 9 => 30, 10 => 52, 11 => 16, 12 => 53, 13 => 43, 14 => 42, 15 => 45, 16 => 43, 17 => 35, 18 => 30, 19 => 30, 20 => 29,
            21 => 27, 22 => 26, 23 => 26, 24 => 27, 25 => 27, 26 => 27, 27 => 34, 28 => 68, 29 => 38, 30 => 33, 31 => 32, 32 => 30, 33 => 33, 34 => 37, 35 => 31, 36 => 31, 37 => 33, 38 => 33, 39 => 30, 40 => 7];
        $tvdb = [0 => 46, 1 => 26, 2 => 47, 3 => 50, 4 => 41, 5 => 46, 6 => 44, 7 => 46, 8 => 37, 9 => 41, 10 => 44, 11 => 16, 12 => 53, 13 => 42, 14 => 42, 15 => 45, 16 => 43, 17 => 35, 18 => 31, 19 => 30, 20 => 29,
            21 => 27, 22 => 26, 23 => 26, 24 => 27, 25 => 27, 26 => 27, 27 => 34, 28 => 33, 29 => 38, 30 => 33, 31 => 32, 32 => 30, 33 => 33, 34 => 37, 35 => 31, 36 => 31, 37 => 31, 38 => 35, 39 => 30, 40 => 7];
        $disk = [34 => 30, 35 => 31, 36 => 27, 37 => 33, 38 => 32, 39 => 28, 40 => 6];

        return self::row(EpisodeOrderGroup::Needs, $disk, [
            self::line('Aired', 'aired:', $tmdb, new EpisodeOrderScore(153, 32, 0, 2, null), best: true),
            self::tvdb($tvdb),
        ], [
            new EpisodeServerShows(2, 'Plex Main', 'plex', 187, 6, 0, true, 'Plex'),
            new EpisodeServerShows(7, 'Jellyfin', 'jellyfin', 187, 3, 0, false, 'Jellyfin'),
        ], 'Sonarr');
    }

    /** A series whose files all fit TMDB's DVD order, in a Plex that offers it as given. */
    private static function fitting(string $offered): EpisodeOrderReviewRow
    {
        return self::row(EpisodeOrderGroup::Switch, [1 => 10], [
            self::line('DVD', 'dvd:', [1 => 10], new EpisodeOrderScore(10, 0, 0, 0, null), best: true, offered: $offered),
            self::tvdb([1 => 10]),
        ], [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex'), new EpisodeServerShows(7, 'Jellyfin', 'jellyfin', 10, 0, 0, false, 'Jellyfin')], 'Sonarr');
    }

    /**
     * @param array<int, int> $seasons
     */
    private static function line(string $label, string $value, array $seasons, EpisodeOrderScore $score, bool $best = false, bool $inUse = false, string $offered = ''): EpisodeOrderLine
    {
        return new EpisodeOrderLine('themoviedb', 'TMDB', $label, $value, $seasons, $score, $inUse, $offered, $best);
    }

    /** @param array<int, int> $seasons */
    private static function tvdb(array $seasons): EpisodeOrderLine
    {
        return new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', $seasons, null, true);
    }

    /**
     * The card's note says nothing of a continuing series' newest episode, because the card leaves
     * the newest episode out, and only an order that could not be fetched stays in the note.
     */
    public function testTheNoteSaysNothingOfTheNewestEpisode(): void
    {
        $doesNotFit = new EpisodeOrderReviewRow(1, 'Dark', 2017, '/tv/Dark', 'continuing', EpisodeOrderGroup::Needs, [1 => 3], [], '', '', '', true, newestFits: false);
        $failed = new EpisodeOrderReviewRow(1, 'Dark', 2017, '/tv/Dark', 'continuing', EpisodeOrderGroup::Needs, [1 => 3], [], '', '', '', true, newestFits: false, orderFailures: ['TMDB Seasons could not be fetched.']);

        self::assertSame('', $doesNotFit->note());
        self::assertSame('TMDB Seasons could not be fetched.', $failed->note());
    }

    /**
     * Every series holds every order its providers offer, so an order that could not be fetched
     * says why in the note of a card in every view, not only on a card none of whose orders fits.
     */
    public function testTheNoteSaysWhyAnOrderCouldNotBeFetchedInEveryView(): void
    {
        foreach ([EpisodeOrderGroup::Needs, EpisodeOrderGroup::Switch, EpisodeOrderGroup::Fits] as $group) {
            $failed = new EpisodeOrderReviewRow(1, 'Dark', 2017, '/tv/Dark', 'ended', $group, [1 => 3], [], '', '', '', true, newestFits: true, orderFailures: ['TVDB DVD could not be fetched.']);

            self::assertSame('TVDB DVD could not be fetched.', $failed->note(), $group->name);
        }
    }

    /**
     * @param array<int, int> $onDisk
     * @param list<EpisodeOrderLine> $lines
     * @param list<EpisodeServerShows> $servers
     * @param list<EpisodeOrderUser> $usedBy
     */
    private static function row(EpisodeOrderGroup $group, array $onDisk, array $lines, array $servers = [], string $managedBy = '', string $serverOrder = 'Plex: the library\'s default order', array $usedBy = []): EpisodeOrderReviewRow
    {
        return new EpisodeOrderReviewRow(
            1,
            'Dark',
            2017,
            '/tv/Dark',
            'ended',
            $group,
            $onDisk,
            $lines,
            $serverOrder,
            '',
            '',
            true,
            tmdbService: 'themoviedb',
            tmdbId: '1396',
            serverReadsHints: true,
            servers: $servers,
            managedBy: $managedBy,
            usedBy: $usedBy,
        );
    }
}
