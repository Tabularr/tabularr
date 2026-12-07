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
use App\Web\Presenters\EpisodeOrderWay;
use App\Web\Presenters\EpisodeOrderWayAction;
use App\Web\Presenters\EpisodeOrderWayState;
use App\Web\Presenters\EpisodeServerShows;
use PHPUnit\Framework\TestCase;

/**
 * The words of the Episode Matching area: each group's name, description, and place, a row's label and
 * marks, its season table, its ways out, and what each media server shows.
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
            ['Order Found', 'No Match', 'No Episode Number', 'Kept on TVDB', 'Missing TMDB', 'Not Fetched', 'No Episodes', 'Matched', 'Hidden', 'Set by You', 'Set in Plex'],
            array_map(static fn(EpisodeOrderGroup $group): string => $group->label(), EpisodeOrderGroup::cases()),
        );
        self::assertSame([EpisodeOrderGroup::Switch, EpisodeOrderGroup::Needs], array_values(array_filter(EpisodeOrderGroup::cases(), static fn(EpisodeOrderGroup $group): bool => $group->offersWays())));
    }

    public function testNeedsYouSaysWhatItListsAndThatTheRowsListTheWaysOut(): void
    {
        self::assertSame(
            'Each series listed here has some files at another episode number in every TMDB order. A media server that numbers it by TMDB shows some of its files as the wrong episode. Each row lists the ways out in the order to try them.',
            EpisodeOrderGroup::Needs->description(),
        );
    }

    /**
     * The line over a card is its group's term, the Order tab names the group with its area, and
     * what the term leaves unsaid about the series leads its facts.
     */
    public function testTheLabelIsTheGroupsTermAndTheFactsSayWhatItLeavesOut(): void
    {
        self::assertSame(['No Match', 'Episode: No Match', ''], [self::hours()->label(), self::hours()->standing(), self::hours()->detail()]);
        self::assertSame(['Order Found', 'Episode: Order Found', 'Plex does not offer TMDB DVD'], [self::fitting(EpisodeOrderLine::NOT_OFFERED)->label(), self::fitting(EpisodeOrderLine::NOT_OFFERED)->standing(), self::fitting(EpisodeOrderLine::NOT_OFFERED)->detail()]);
        self::assertSame('Plex does not offer TMDB DVD', self::fitting(EpisodeOrderLine::NOT_OFFERED)->facts()[0]);
        self::assertSame('', self::fitting(EpisodeOrderLine::OFFERED)->detail());
        self::assertSame('TMDB Aired matches every file once one file is checked', self::row(EpisodeOrderGroup::Needs, [1 => 10], [self::line('Aired', 'aired:', [1 => 10], new EpisodeOrderScore(9, 0, 1, 0, null), best: true)])->detail());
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
     * OWNER-SAME-NUMBER-AS-ON-DISK: On Disk's cell under Same Number as on Disk says how many files
     * on disk each order's count is out of, as "1 file" for one, and nothing while no order is counted.
     */
    public function testOnDiskSaysHowManyFilesEachOrdersCountIsOutOf(): void
    {
        $lines = [
            self::line('Aired', 'aired:', [1 => 60], new EpisodeOrderScore(48, 12, 0, 0, null), best: true),
            self::line('Absolute', 'absolute:', [1 => 60], new EpisodeOrderScore(60, 0, 0, 0, null)),
        ];
        self::assertSame(['60 files', '48 of 60', '60 of 60'], array_column(self::row(EpisodeOrderGroup::Switch, [1 => 60], $lines)->seasonTable()['rows'], 'fit'));
        self::assertSame('1 file', self::row(EpisodeOrderGroup::Switch, [1 => 1], [self::line('Aired', 'aired:', [1 => 1], new EpisodeOrderScore(1, 0, 0, 0, null), best: true)])->seasonTable()['rows'][0]['fit']);
        self::assertSame('', self::row(EpisodeOrderGroup::Needs, [1 => 1], [new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 1], null, false, '', true)])->seasonTable()['rows'][0]['fit']);
    }

    /**
     * 48 Hours fits no order and Sonarr manages it: the .plexmatch hints fit it best, TMDB's
     * episode groups are open, and the rename is not offered.
     */
    public function testASeriesThatFitsNoOrderIsBestServedByPlexmatchFiles(): void
    {
        $ways = self::hours()->ways();

        self::assertSame(['Set a TMDB Order With Every File at the Same Episode Number', 'Write .plexmatch Files', 'Add an order on TMDB', 'Rename Files to Episode Order'], array_map(static fn(EpisodeOrderWay $way): string => $way->name, $ways));
        self::assertSame([EpisodeOrderWayState::Out, EpisodeOrderWayState::Best, EpisodeOrderWayState::Open, EpisodeOrderWayState::Out], array_map(static fn(EpisodeOrderWay $way): EpisodeOrderWayState => $way->state, $ways));
        self::assertSame('Every TMDB order numbers some of this series\' files differently. TMDB Aired, the only TMDB order, has 153 of the 187 files at the same episode number.', $ways[0]->why());
        self::assertSame('Tabularr is sure of the episode in 185 of the 187 files, and the hints cover only those. The hints tell Plex the right episode, whatever order Plex uses. Jellyfin does not read these hints. The Remove button beside the .plexmatch line on the series\' Order tab takes them out again.', $ways[1]->why());
        self::assertSame([EpisodeOrderWayAction::WritePlexmatch], $ways[1]->actions);
        self::assertSame('TMDB Aired counts 15 seasons differently from TVDB. Those seasons hold 65 of your files. Add an episode group on TMDB with the seasons of TVDB. The next scan then offers it here as an order.', $ways[2]->why());
        self::assertSame([EpisodeOrderWayAction::EpisodeGroups], $ways[2]->actions);
        self::assertSame('Sonarr manages this series, so it would rename the files back to the numbers of TVDB.', $ways[3]->why());
        self::assertSame('Not offered', $ways[3]->mark);
    }

    /** A few seasons that differ are named one by one, and a series no manager names can be renamed. */
    public function testFewSeasonsAreNamedAndAnUnmanagedSeriesCanBeRenamed(): void
    {
        $disk = [1 => 25, 2 => 25, 3 => 28];
        $tmdb = self::line('Aired', 'aired:', [1 => 26, 2 => 24, 3 => 31], new EpisodeOrderScore(31, 45, 2, 0, null), best: true, inUse: true);
        $ways = self::row(EpisodeOrderGroup::Needs, $disk, [$tmdb, self::tvdb([1 => 25, 2 => 25, 3 => 29])])->ways();

        self::assertSame('TMDB Aired counts seasons 1, 2, and 3 differently from TVDB. Those seasons hold 78 of your files. Add an episode group on TMDB with the seasons of TVDB. The next scan then offers it here as an order.', $ways[2]->why());
        self::assertSame(EpisodeOrderWayState::Open, $ways[3]->state);
        self::assertSame('Offered, because no media manager manages this series, so a rename lasts. It gives 45 files the numbers of TMDB Aired, the order Tabularr uses for this series. Every media server then shows the files as the right episodes.', $ways[3]->why());
        self::assertSame([EpisodeOrderWayAction::Rename], $ways[3]->actions);
    }

    /** An order with the same seasons as TheTVDB but other numbers inside them says so. */
    public function testAnOrderWithTheSameSeasonsSaysTheNumbersDiffer(): void
    {
        $tmdb = self::line('Aired', 'aired:', [0 => 4, 1 => 48, 2 => 68, 3 => 33], new EpisodeOrderScore(139, 10, 0, 0, null), best: true);
        $ways = self::row(EpisodeOrderGroup::Needs, [1 => 48, 2 => 68, 3 => 33], [$tmdb, self::tvdb([0 => 4, 1 => 48, 2 => 68, 3 => 33])], managedBy: 'Sonarr')->ways();

        self::assertSame('Every TMDB order numbers some of this series\' files differently. TMDB Aired has the same seasons as TVDB, but numbers 10 episodes inside them differently, and Compare Episodes lists them.', $ways[0]->why());
        self::assertSame('Correct the numbers of the 10 episodes on TMDB that Compare Episodes lists. TMDB Aired then has every file at the same episode number.', $ways[2]->why());
    }

    /**
     * An order that fits and that Plex offers is the way, set in Plex, and the others are not
     * needed. Each says so in a mark beside its name, and the ways that can still run keep their
     * buttons, so a person who wants the hints or an episode group anyway is not stopped.
     */
    public function testAnOrderPlexOffersIsTheWayAndTheOthersAreNotNeeded(): void
    {
        $ways = self::fitting(EpisodeOrderLine::OFFERED)->ways();

        self::assertSame(['Set Episode Order in Tabularr and Plex', 'TMDB DVD'], [$ways[0]->name, $ways[0]->order]);
        self::assertSame(EpisodeOrderWayState::Best, $ways[0]->state);
        self::assertSame([EpisodeOrderWayAction::UseOrder, EpisodeOrderWayAction::SetInPlex], $ways[0]->actions);
        self::assertSame('TMDB DVD has all 10 files at the same episode number. Plex then shows every file as the right episode.', $ways[0]->why());
        self::assertSame([
            'Plex shows the right episodes once it uses TMDB DVD, so the hints would change nothing. They still help while Plex stays on another order.',
            'A TMDB order already has every file at the same episode number.',
            'Sonarr manages this series, so it would rename the files back to the numbers of TVDB.',
        ], array_map(static fn(EpisodeOrderWay $way): string => $way->why(), array_slice($ways, 1)));
        self::assertSame(['Not needed', 'Not needed', 'Not offered'], array_map(static fn(EpisodeOrderWay $way): string => $way->mark, array_slice($ways, 1)));
        self::assertSame([EpisodeOrderWayState::Out, EpisodeOrderWayState::Out, EpisodeOrderWayState::Out], array_map(static fn(EpisodeOrderWay $way): EpisodeOrderWayState => $way->state, array_slice($ways, 1)));
        self::assertSame([[EpisodeOrderWayAction::WritePlexmatch], [EpisodeOrderWayAction::EpisodeGroups], []], array_map(static fn(EpisodeOrderWay $way): array => $way->actions, array_slice($ways, 1)));
        self::assertSame('', $ways[0]->mark, 'The best way needs no mark.');
    }

    /**
     * Orders that fit as well as the best one but that Plex does not offer are named in the best
     * way, so a person sees that Tabularr weighed them and that each can still be picked by its
     * name in the season table.
     */
    public function testTheOrdersThatFitAsWellButPlexDoesNotOfferAreNamed(): void
    {
        $score = static fn(): EpisodeOrderScore => new EpisodeOrderScore(89, 0, 0, 0, null);
        $lines = [
            self::line('Original Production by Seasons', 'alternate:a1', [1 => 89], $score(), best: true, offered: EpisodeOrderLine::OFFERED),
            self::line('Order for mediaserver', 'alternate:a2', [1 => 89], $score(), offered: EpisodeOrderLine::NOT_OFFERED),
            self::line('Seasons', 'alternate:a3', [1 => 89], $score(), offered: EpisodeOrderLine::OFFERED),
            self::line('Absolute', 'alternate:a4', [1 => 89], new EpisodeOrderScore(40, 49, 0, 0, null), offered: EpisodeOrderLine::NOT_OFFERED),
        ];
        $one = self::row(EpisodeOrderGroup::Switch, [1 => 89], [...$lines, self::tvdb([1 => 89])])->ways()[0];

        self::assertSame('TMDB Order for mediaserver has every file at the same episode number as well, but Plex does not offer it. Click its name in the table to set it in Tabularr instead.', (string) $one->sentences[1]);

        $lines[2] = self::line('Netflix', 'alternate:a3', [1 => 89], $score(), offered: EpisodeOrderLine::NOT_OFFERED);
        $two = self::row(EpisodeOrderGroup::Switch, [1 => 89], [...$lines, self::tvdb([1 => 89])])->ways()[0];

        self::assertSame('TMDB Order for mediaserver and TMDB Netflix have every file at the same episode number as well, but Plex does not offer them. Click a name in the table to set one of them in Tabularr instead.', (string) $two->sentences[1]);
        self::assertSame(2, count(self::fitting(EpisodeOrderLine::OFFERED)->ways()[0]->sentences), 'No other order fits as well, so nothing more is said.');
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

        self::assertSame(['3 files', '3 of 3', '1 of 3', '0 of 3', ''], array_column($rows, 'fit'));
        self::assertSame([false, true, false, false, false], array_column($rows, 'fits'));
        self::assertSame(['', 'Offered', 'After a refresh', 'Not offered', ''], array_column($rows, 'inPlex'));
        self::assertSame([false, false, false, false, true], array_column($rows, 'tvdb'));
        self::assertSame([false, false, true, false, true], array_column($rows, 'inUse'));
        self::assertSame(['', 'alternate:5eb730', 'aired:', 'absolute:', 'aired:'], array_column($rows, 'value'));
        self::assertSame(['', 'themoviedb', 'themoviedb', 'themoviedb', 'thetvdb'], array_column($rows, 'service'));
        self::assertSame(['', '', '', '', ''], array_column(self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines, serverOrder: '')->seasonTable()['rows'], 'inPlex'), 'No Plex offers orders for the series.');
    }

    /**
     * OWNER-TVDB-SAME-NUMBER-BLANK: TheTVDB's row says how many files it holds at their own numbers
     * from its own stored counts, as Aikatsu Stars! holds 100 of 100 in TVDB Aired, and marks it as
     * every file, but it never takes part in Closest, which names a TMDB order. Its cell stays empty
     * only while its counts are not stored, and On Disk counts its files while no TMDB order is counted.
     */
    public function testTheTvdbRowSaysHowManyFilesItHoldsAtTheSameNumber(): void
    {
        $lines = [
            self::line('Year Season', 'alternate:g1', [1 => 100], new EpisodeOrderScore(100, 0, 0, 0, null), best: true),
            self::line('Aired', 'aired:', [1 => 100], new EpisodeOrderScore(50, 50, 0, 0, null), inUse: true),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 100], new EpisodeOrderScore(100, 0, 0, 0, null), true),
        ];
        $rows = self::row(EpisodeOrderGroup::Switch, [1 => 100], $lines)->seasonTable()['rows'];

        self::assertSame(['100 files', '100 of 100', '50 of 100', '100 of 100'], array_column($rows, 'fit'));
        self::assertSame([false, true, false, true], array_column($rows, 'fits'));
        self::assertSame([false, true, false, false], array_column($rows, 'best'), 'Closest names a TMDB order alone.');
        self::assertSame([['disk'], ['best'], ['tmdb'], ['tvdb']], array_column($rows, 'keys'));

        $lines[2] = new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 100], new EpisodeOrderScore(96, 3, 0, 1, null), true);
        $rows = self::row(EpisodeOrderGroup::Switch, [1 => 100], $lines)->seasonTable()['rows'];
        self::assertSame(['96 of 100', false], [$rows[3]['fit'], $rows[3]['fits']]);

        $lines[2] = self::tvdb([1 => 100]);
        self::assertSame(['', false], array_values(array_intersect_key(self::row(EpisodeOrderGroup::Switch, [1 => 100], $lines)->seasonTable()['rows'][3], ['fit' => 0, 'fits' => 0])), 'TheTVDB\'s counts are not stored yet.');

        $only = [new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 100], new EpisodeOrderScore(100, 0, 0, 0, null), true)];
        self::assertSame(['100 files', '100 of 100'], array_column(self::row(EpisodeOrderGroup::Needs, [1 => 100], $only)->seasonTable()['rows'], 'fit'), 'On Disk counts the files TheTVDB counted while no TMDB order is counted.');
    }

    /**
     * OWNER-ORDER-USED-BY-ICONS: In Plex says only whether Plex offers an order, because the Plex
     * icon in Used By says which order Plex shows the series in, and each app's icon keeps one slot
     * on every row, so the icons of apps that agree stand in one row. An app whose order has no row
     * keeps no slot and is listed apart, and the row Tabularr numbers the series by is the used one.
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
        self::assertSame([[null, null, null], [null, null, $plex], [$tabularr, null, null], [null, $sonarr, null]], array_column($table['rows'], 'usedBy'));
        self::assertSame([$jellyfin], $table['elsewhere']);
        self::assertSame([false, false, true, false], array_column($table['rows'], 'used'), 'The row in bold is the one under Tabularr\'s icon.');

        $all = self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines, usedBy: [new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 2), new EpisodeOrderUser('sonarr', 'Sonarr', '', 2)])->seasonTable();
        self::assertSame([[false, false], [false, false], [false, false], [true, true]], array_map(static fn(array $slots): array => array_map(static fn(?EpisodeOrderUser $user): bool => $user !== null, $slots), array_column($all['rows'], 'usedBy')), 'Apps that agree stand in one row.');
        self::assertSame([], self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines)->seasonTable()['rows'][1]['usedBy'], 'A series no app uses an order of has no slots.');

        // The facts leave out what the table shows: the order Plex shows, the order Tabularr uses, and who manages the files.
        $row = new EpisodeOrderReviewRow(1, 'Dark', 2017, '/tv/Dark', 'ended', EpisodeOrderGroup::Switch, [1 => 3], $lines, "Plex: the library's default, The Movie Database (Aired)", '', '', false, true, managedBy: 'Sonarr', orderSource: 'matches Sonarr');
        self::assertSame(['Ended', '1 season, 3 episodes'], $row->facts());
        self::assertSame('matches Sonarr', $row->orderSource, 'The tooltip of Tabularr\'s icon says where its order came from.');
    }

    /**
     * OWNER-ORDER-MARKS-LAG-SET: while an app is being moved to an order the row says it waits, so
     * the Order tab draws itself again when a task ends, and the bold row is the one Tabularr is to
     * number the series by, or none while its fetch has failed.
     */
    public function testARowWaitsWhileAnAppIsBeingMovedToAnOrder(): void
    {
        $lines = [
            self::line('Seasons', 'alternate:5eb730', [1 => 3], new EpisodeOrderScore(3, 0, 0, 0, null), best: true),
            self::line('Aired', 'aired:', [1 => 3], new EpisodeOrderScore(1, 2, 0, 0, null), inUse: true),
        ];
        $waits = static fn(EpisodeOrderUser ...$usedBy): bool => self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines, usedBy: array_values($usedBy))->waits();
        $bold = static fn(EpisodeOrderUser ...$usedBy): array => array_column(self::row(EpisodeOrderGroup::Switch, [1 => 3], $lines, usedBy: array_values($usedBy))->seasonTable()['rows'], 'used');

        self::assertFalse($waits(new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 1)));
        self::assertTrue($waits(new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 1), new EpisodeOrderUser('plex', 'Plex', '', 0, EpisodeOrderUser::WAITING)));
        self::assertTrue($waits(new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', null, EpisodeOrderUser::WAITING)), 'A wait on an order the table has no row for waits too.');
        self::assertFalse($waits(new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 0, EpisodeOrderUser::FAILED)), 'A failure waits for nothing.');

        self::assertSame([false, true, false], $bold(new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 0, EpisodeOrderUser::WAITING)), 'The bold row moves with Tabularr\'s spinner.');
        self::assertSame([false, false, false], $bold(new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', '', 0, EpisodeOrderUser::FAILED)));
    }

    /**
     * TheTVDB's In Plex cell says Offered until the day Plex stops offering TheTVDB's orders and No
     * longer offered from that day on, as short as a TMDB order's, and its tooltip names the day.
     */
    public function testTheTvdbCellSaysPlexStoppedOfferingItOnceTheDayHasCome(): void
    {
        $dates = new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC');

        self::assertSame('Until 2026-12-03', EpisodeOrderLine::offeredUntil($dates, '2026-12-02'));
        self::assertSame('Plex stopped offering it on 2026-12-03', EpisodeOrderLine::offeredUntil($dates, '2026-12-03'));
        self::assertSame('Offered', EpisodeOrderLine::tvdbInPlexText($dates, '2026-12-02'));
        self::assertSame('No longer offered', EpisodeOrderLine::tvdbInPlexText($dates, '2026-12-05'));
        self::assertSame('No longer offered', EpisodeOrderLine::tvdbInPlexText($dates, '2027-01-10'));
        self::assertSame("Plex stopped offering TVDB's orders on 2026-12-03.", EpisodeOrderLine::tvdbInPlexTooltip($dates, '2026-12-05'));
        self::assertSame("Plex offers TVDB's orders until 2026-12-03.", EpisodeOrderLine::tvdbInPlexTooltip($dates, '2026-12-02'));
        if (class_exists(\IntlDateFormatter::class)) {
            self::assertSame('Plex stopped offering it on Dec 3, 2026', EpisodeOrderLine::offeredUntil(new DateFormatter(DateFormatter::FORMAT_LOCALE, 'UTC', 'en_US'), '2026-12-05'));
        }
        self::assertSame('Plex stopped offering it on December 3, 2026', EpisodeOrderLine::offeredUntil(new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC'), '2027-01-10'));

        // The warning of Set Episode Order in Plex follows the same day.
        self::assertSame('Plex offers TVDB data until 2026-12-03, and said that the TVDB data a series already has stays after that day. What Plex does with a pinned series after that day has not been seen yet.', EpisodeOrderLine::tvdbDataWarning($dates, '2026-12-02'));
        self::assertSame('Plex stopped offering TVDB data on 2026-12-03, and said that the TVDB data a series already has stays. What Plex does with a pinned series since then has not been seen yet.', EpisodeOrderLine::tvdbDataWarning($dates, '2026-12-05'));
    }

    /**
     * A series ready to switch that Plex shows right today says why it should switch anyway: Plex
     * stopped offering TVDB's orders, so a person who sees no wrong episode is not left asking.
     */
    public function testASeriesPlexShowsRightSaysWhyToSwitch(): void
    {
        $dates = new DateFormatter();
        $right = [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 0, 0, true, 'Plex')];
        $row = self::row(EpisodeOrderGroup::Switch, [1 => 10], [self::line('DVD', 'dvd:', [1 => 10], new EpisodeOrderScore(10, 0, 0, 0, null), best: true, offered: EpisodeOrderLine::OFFERED), self::tvdb([1 => 10])], $right);

        self::assertSame('Plex stopped offering TVDB\'s orders ' . $dates->onDay(EpisodeOrderLine::OFFERED_UNTIL_DAY) . ', so set this series to a TMDB order while Plex still shows every file as the right episode.', $row->switchReason($dates));
        self::assertSame('', self::row(EpisodeOrderGroup::Switch, [1 => 10], $row->lines, [new EpisodeServerShows(2, 'Plex Main', 'plex', 10, 3, 0, true, 'Plex')])->switchReason($dates), 'A Plex that shows files wrong is reason enough.');
        self::assertSame('', self::row(EpisodeOrderGroup::Needs, [1 => 10], $row->lines, $right)->switchReason($dates), 'Only a series ready to switch says it.');
    }

    /** What Plex cannot do with an order it does not list, and what Tabularr still does with it, and the hints are the way out meanwhile. */
    public function testAnOrderPlexDoesNotListLeavesThePlexmatchFilesAsTheWay(): void
    {
        $ways = self::fitting(EpisodeOrderLine::NOT_OFFERED)->ways();

        self::assertSame(EpisodeOrderWayState::Out, $ways[0]->state);
        self::assertSame('TMDB DVD has all 10 files at the same episode number. Plex does not list this order for the series, so Set in Plex cannot set it. Set in Tabularr still makes Tabularr number TMDB\'s episodes by it, so your files take their episode names and dates from it.', $ways[0]->why());
        self::assertSame([EpisodeOrderWayAction::UseOrder], $ways[0]->actions);
        self::assertSame(EpisodeOrderWayState::Best, $ways[1]->state);
        self::assertSame('Tabularr is sure of the episode in each of the 10 files. The hints tell Plex the right episode, whatever order Plex uses. They are the way out while Plex does not offer TMDB DVD. Jellyfin does not read these hints. The Remove button beside the .plexmatch line on the series\' Order tab takes them out again.', $ways[1]->why());
        // OWNER-ORDER-NAMES-WEIGHT: Write .plexmatch Files names the order as an element of its own.
        self::assertStringContainsString('They are the way out while Plex does not offer <span class="order-name">TMDB DVD</span>.', $ways[1]->whyText()->namedHtml());
        self::assertSame('Plex lists TMDB\'s orders for a series only after it refreshes the series, so refresh it in Plex and sync to see whether Plex offers this one.', (string) self::fitting(EpisodeOrderLine::OFFERED_UNKNOWN)->ways()[0]->sentences[1]);
    }

    /** A series no media server offers TMDB's orders for is only used in Tabularr, which its name says. */
    public function testAnOrderNoServerOffersIsUsedInTabularr(): void
    {
        $row = self::row(EpisodeOrderGroup::Switch, [1 => 10], [self::line('DVD', 'dvd:', [1 => 10], new EpisodeOrderScore(10, 0, 0, 0, null), best: true), self::tvdb([1 => 10])], serverOrder: '');

        self::assertSame(['Set Episode Order in Tabularr', 'TMDB DVD'], [$row->ways()[0]->name, $row->ways()[0]->order]);
    }

    /** Each way out has an icon of its own, which stands where its number stood, so the heading says the order to try them in. */
    public function testEachWayHasAnIconOfItsOwn(): void
    {
        $icons = array_map(static fn(EpisodeOrderWay $way): Icon => $way->icon, self::hours()->ways());

        self::assertSame([Icon::EpisodeWayUseOrder, Icon::EpisodeWayPlexmatch, Icon::EpisodeWayAddOrder, Icon::EpisodeWayRename], $icons);
        self::assertCount(4, array_unique(array_map(static fn(Icon $icon): string => $icon->classes(), $icons)), 'No two ways look alike.');
    }

    /**
     * Each order of the season table that Plex can set opens Set Episode Order in Plex with that
     * order chosen, so a person can pick an order other than the best fit. On Disk, an order Plex
     * does not list, and every order of a series no Plex offers orders for open nothing.
     */
    public function testEachOrderOfTheSeasonTableThatPlexCanSetOpensTheDialogInIt(): void
    {
        $lines = [
            self::line('Seasons', 'alternate:5eb730', [1 => 10], new EpisodeOrderScore(10, 0, 0, 0, null), best: true, offered: EpisodeOrderLine::OFFERED),
            self::line('Aired', 'aired:', [1 => 10], new EpisodeOrderScore(8, 2, 0, 0, null), offered: EpisodeOrderLine::OFFERED_UNKNOWN),
            self::line('Netflix', 'alternate:61c0f2', [1 => 10], new EpisodeOrderScore(5, 5, 0, 0, null), offered: EpisodeOrderLine::NOT_OFFERED),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 10], null, true),
        ];

        self::assertSame(['', 'order:tmdbGroup-5eb730', 'order:tmdbAiring', '', 'order:tvdbDvd'], array_column(self::row(EpisodeOrderGroup::Switch, [1 => 10], $lines)->seasonTable()['rows'], 'wish'));
        self::assertSame(['', '', '', '', ''], array_column(self::row(EpisodeOrderGroup::Switch, [1 => 10], $lines, serverOrder: '')->seasonTable()['rows'], 'wish'));
    }

    /** A group with nothing to do lists no ways. */
    public function testAGroupWithNothingToDoListsNoWays(): void
    {
        foreach ([EpisodeOrderGroup::Fits, EpisodeOrderGroup::Ended, EpisodeOrderGroup::Hidden] as $group) {
            self::assertSame([], self::row($group, [1 => 10], [self::line('DVD', 'dvd:', [1 => 10], new EpisodeOrderScore(10, 0, 0, 0, null), best: true)])->ways(), $group->name);
        }
    }

    /** A server that shows files wrong says how many, by kind, and Jellyfin's says where its display order is chosen. */
    public function testEachServerSaysWhatItShowsAndJellyfinSaysWhereToChooseItsOrder(): void
    {
        self::assertSame('shows all 187 files as the right episode', self::server('Plex', 0, 0)->sentence());
        self::assertSame('shows 6 files as the wrong episode', self::server('Plex', 6, 0)->sentence());
        self::assertSame('shows 1 file as no episode', self::server('Plex', 0, 1)->sentence());
        self::assertSame('shows 16 files as the wrong episode and 74 files as no episode', self::server('Jellyfin', 16, 74)->sentence());

        self::assertSame('Jellyfin numbers the episodes of a series by the display order of the series. To change it, open the series in Jellyfin, choose Edit metadata in its menu, and choose the order under Display order.', self::hours()->serverNote());
        self::assertSame('', self::fitting(EpisodeOrderLine::OFFERED)->serverNote(), 'Jellyfin shows every file right.');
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
     * A continuing series whose newest episode does not fit the order in use says so in one plain
     * sentence in the card's note, after any order that could not be fetched, and a series whose
     * newest episode fits says nothing of it.
     */
    public function testTheNoteSaysWhenTheNewestEpisodeDoesNotFitTheOrderInUse(): void
    {
        $sentence = 'The newest episode of this series has another episode number in the episode order Tabularr uses.';
        $doesNotFit = new EpisodeOrderReviewRow(1, 'Dark', 2017, '/tv/Dark', 'continuing', EpisodeOrderGroup::Needs, [1 => 3], [], '', '', '', true, true, newestFits: false);
        $failed = new EpisodeOrderReviewRow(1, 'Dark', 2017, '/tv/Dark', 'continuing', EpisodeOrderGroup::Needs, [1 => 3], [], '', '', '', true, true, newestFits: false, orderFailures: ['TMDB Seasons could not be fetched.']);
        $fits = new EpisodeOrderReviewRow(1, 'Dark', 2017, '/tv/Dark', 'continuing', EpisodeOrderGroup::Needs, [1 => 3], [], '', '', '', false, true, newestFits: true);

        self::assertSame($sentence, $doesNotFit->note());
        self::assertSame('TMDB Seasons could not be fetched. ' . $sentence, $failed->note());
        self::assertSame('', $fits->note());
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
            false,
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
