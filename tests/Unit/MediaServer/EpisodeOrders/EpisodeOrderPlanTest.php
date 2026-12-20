<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Connections\Jellyfin\Support\JellyfinFamilyItemMapper;
use App\Core\Utils\NameMark;
use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlanner;
use App\MediaServer\EpisodeOrders\EpisodeOrderRunner;
use App\MediaServer\EpisodeOrders\OrderOutcome;
use App\MediaServer\EpisodeOrders\OrderResult;
use App\MediaServer\EpisodeOrders\OrderShown;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShownAs;
use App\MediaServer\EpisodeOrders\ShowOrder;
use PHPUnit\Framework\TestCase;

/**
 * 491-REVIEW-OWNER-BATCH m491e item 1: a series in two Plex libraries over one folder, as Foster's
 * Home for Imaginary Friends is in Series KIDS and TV Shows, counts each file once, so the counts
 * agree with the list's filters, which show one library at a time. Libraries that hold files of
 * their own are counted apart, each under its library's name.
 */
final class EpisodeOrderPlanTest extends TestCase
{
    public function testTwoLibrariesOverTheSameFilesCountEachFileOnce(): void
    {
        $plan = self::plan([
            '900' => [self::file('1', '/tv/Show/S01E01.mkv', 'A', 'A', 'A'), self::file('2', '/tv/Show/S01E02.mkv', 'B', 'X', 'B'), self::file('3', '/tv/Show/S01E03.mkv', 'C', 'X', 'C')],
            '901' => [self::file('11', '/tv/Show/S01E01.mkv', 'A', 'A', 'A'), self::file('12', '/tv/Show/S01E02.mkv', 'B', 'X', 'B'), self::file('13', '/tv/Show/S01E03.mkv', 'C', 'X', 'C')],
        ]);

        self::assertSame(['' => ['stays_right' => 1, 'becomes_right' => 2]], $plan->countsByLibrary());
        self::assertSame(3, $plan->files());
        self::assertSame('1 stays right, 2 become right.', EpisodeOrderRunner::countsText($plan));
    }

    public function testLibrariesThatHoldFilesOfTheirOwnAreCountedEachUnderItsName(): void
    {
        $plan = self::plan([
            '900' => [self::file('1', '/tv/Show/S01E01.mkv', 'A', 'A', 'A'), self::file('2', '/tv/Show/S01E02.mkv', 'B', 'X', 'B')],
            '901' => [self::file('11', '/kids/Show/S01E01.mkv', 'A', 'X', 'A')],
        ]);

        self::assertSame(['Library 1' => ['stays_right' => 1, 'becomes_right' => 1], 'Library 2' => ['becomes_right' => 1]], $plan->countsByLibrary());
        self::assertSame(3, $plan->files());
        self::assertSame('In Library 1, 1 stays right, 1 becomes right. In Library 2, 1 becomes right.', EpisodeOrderRunner::countsText($plan));
    }

    public function testOneFileThatEndsApartInTwoLibrariesIsCountedInEach(): void
    {
        $plan = self::plan([
            '900' => [self::file('1', '/tv/Show/S01E01.mkv', 'A', 'A', 'A')],
            '901' => [self::file('11', '/tv/Show/S01E01.mkv', 'A', 'X', 'A')],
        ]);

        self::assertSame(['Library 1' => ['stays_right' => 1], 'Library 2' => ['becomes_right' => 1]], $plan->countsByLibrary());
        self::assertSame(1, $plan->files(), 'It is one file.');
    }

    public function testTheFilesNotRightAreCountedOnce(): void
    {
        $plan = self::plan([
            '900' => [self::file('1', '/tv/Show/S01E01.mkv', 'A', 'A', 'B'), self::file('2', '/tv/Show/S01E02.mkv', 'B', 'B', 'B')],
            '901' => [self::file('11', '/tv/Show/S01E01.mkv', 'A', 'A', 'B'), self::file('12', '/tv/Show/S01E02.mkv', 'B', 'B', 'B')],
        ]);

        self::assertSame(1, $plan->notRight());
    }

    /**
     * Jellyfin and Emby number each file by its name and read the episode at that number from the
     * provider, so a file whose number the provider's order lists no episode at may still show right
     * there. Tabularr cannot tell, and says so rather than that the file leaves the order (lab guest
     * 1159, 2026-12-11: TVDB's DVD order of 19-2 lists season 4 alone, the run said 30 files move,
     * and Jellyfin showed every file right).
     */
    public function testAFileTheProvidersOrderListsNoEpisodeForIsNotKnownOnAServerThatNumbersByFile(): void
    {
        $listed = self::file('1', '/tv/Show/S04E01.mkv', 'A', 'A', 'A', byFile: true);
        $unlisted = [self::unlisted('2', '/tv/Show/S01E01.mkv'), self::unlisted('3', '/tv/Show/S01E02.mkv')];
        $plan = new EpisodeOrderPlan(1, [self::jellyfin()], 'dvd', ['j1' => [$listed, ...$unlisted]], 'TVDB');

        self::assertSame([OrderResult::StaysRight, OrderResult::Unknown, OrderResult::Unknown], array_map(static fn(PlannedEpisode $episode): OrderResult => $episode->result, $plan->all()));
        self::assertSame(0, $plan->notRight(), 'No file is said to move or to leave the order.');
        self::assertSame(2, $plan->unlisted());
        self::assertFalse($unlisted[0]->changes(), 'Whether the server shows another episode for it is not known.');
        self::assertSame("Tabularr cannot tell where 2 files go in TVDB's DVD order, because TVDB lists no episode for them in that order.", $plan->unlistedText());

        $shown = OrderShown::of('Jellyfin', $plan->all(), [$listed->now, ...array_map(static fn(PlannedEpisode $episode): \App\MediaServer\EpisodeOrders\ServerEpisode => $episode->now, $unlisted)], $plan->unlistedText());
        $outcome = OrderOutcome::of(null, false)->withShown($shown);
        self::assertSame("Tabularr cannot tell where 2 files go in TVDB's DVD order, because TVDB lists no episode for them in that order.", $outcome->text, 'The run says the same, and never that the files move.');
        self::assertSame($outcome->text, $outcome->briefText);
        self::assertSame($outcome->text, $outcome->kept(), 'A later read keeps it beside what it finds.');
        self::assertSame('', $outcome->rowKind(), 'It is no warning, because the server may show every file right.');

        $one = new EpisodeOrderPlan(1, [self::jellyfin()], 'dvd', ['j1' => [$unlisted[0]]], 'TVDB', 'TVDB did not answer.');
        self::assertSame("Tabularr cannot tell where 1 file goes in TVDB's DVD order, because Tabularr could not fetch that order from TVDB. TVDB did not answer.", $one->unlistedText());
    }

    /**
     * A file whose number the order lists an episode at, but whose episode Tabularr cannot match to
     * the one listed, is not known too, and the note says so beside the files the order lists no
     * episode for, so it counts what the chip of not known files counts (lab guest 1165,
     * 2026-12-11: 12 Monkeys in TVDB's DVD order said 1 file and the chip said 2).
     */
    public function testTheNoteCountsEveryFileThatIsNotKnown(): void
    {
        $unmatched = new PlannedEpisode(
            new ServerEpisode('4', 4, 10, 'tvdb://4', 'Deep Water', '2019-01-02', ['tvdb' => ['4']], ['/tv/Show/S04E10.mkv']),
            null,
            new ServerEpisode('', 4, 10, 'tvdb://8799175', 'Landfall', '2019-01-03', ['tvdb' => ['8799175']]),
            ['4'],
            true,
        );
        $plan = new EpisodeOrderPlan(1, [self::jellyfin()], 'dvd', ['j1' => [self::unlisted('2', '/tv/Show/S01E01.mkv'), $unmatched]], 'TVDB');

        self::assertSame(OrderResult::Unknown, $unmatched->result);
        self::assertSame(2, $plan->files(static fn(PlannedEpisode $episode): bool => $episode->result === OrderResult::Unknown), 'The chip counts 2.');
        self::assertSame(
            "Tabularr cannot tell where 1 file goes in TVDB's DVD order, because TVDB lists no episode for it in that order. "
            . "Tabularr cannot tell whether 1 file shows the right episode in TVDB's DVD order, because Tabularr cannot match the episode at its number in that order to the episode the file holds.",
            $plan->unlistedText(),
        );

        $alone = new EpisodeOrderPlan(1, [self::jellyfin()], 'dvd', ['j1' => [$unmatched]], 'TVDB');
        self::assertSame("Tabularr cannot tell whether 1 file shows the right episode in TVDB's DVD order, because Tabularr cannot match the episode at its number in that order to the episode the file holds.", $alone->unlistedText());
    }

    /** Plex lists its own order, so a file its list holds no episode for is shown as none, as Plex shows it. */
    public function testAFileThePlexListHoldsNoEpisodeForBecomesUnmatched(): void
    {
        $file = self::unlisted('1', '/tv/Show/S01E01.mkv', byFile: false);
        $plan = new EpisodeOrderPlan(1, [self::show('900', '1')], 'tvdbDvd', ['900' => [$file]]);

        self::assertSame(OrderResult::BecomesUnmatched, $file->result);
        self::assertSame('', $plan->unlistedText());
    }

    /**
     * Review 542, F1 in Set Episode Order: the dialog says a file stays or becomes right only where
     * the order shows it by the ID a proved match of that provider names, as the card's cell counts
     * it, and otherwise says Not known with a sentence of why, never Stays right on an agreeing title
     * alone. A file known only by the number in its file name, or shown under an ID no proved match
     * names, was counted right in the dialog while the card's cell counted it Not known.
     */
    public function testSetEpisodeOrderCountsAFileRightOnlyWhereTheOrderShowsTheIdItsProvedMatchNames(): void
    {
        $now = new ServerEpisode('1', 1, 1, 'plex://1', 'Deep Water', '2019-01-02', ['tmdb' => ['1']], ['/tv/Show/S01E01.mkv']);
        $proved = new HeldEpisode('Deep Water', ['Deep Water'], ['2019-01-02'], ['tmdb' => ['1']], 1, provedIds: ['tmdb' => ['1']]);
        $byNumber = new HeldEpisode('Deep Water', ['Deep Water'], ['2019-01-02'], ['tmdb' => ['1']], 1, unproved: HeldEpisode::BY_NUMBER);
        $shownAs = static fn(PlannedEpisode $episode): array => [$episode->result, $episode->uncheckedThen];

        self::assertSame([OrderResult::StaysRight, null], $shownAs(new PlannedEpisode($now, $proved, $now, ['1'])));
        $tvdbOnly = new ServerEpisode('', 1, 1, 'plex://1', 'Deep Water', '2019-01-02', ['tvdb' => ['901']]);
        self::assertSame([OrderResult::Unknown, HeldEpisode::UNCOMPARED], $shownAs(new PlannedEpisode($now, $proved, $tvdbOnly, ['1'])));
        $known = new PlannedEpisode($now, $byNumber, $now, ['1']);
        self::assertSame([OrderResult::Unknown, HeldEpisode::BY_NUMBER], $shownAs($known));
        self::assertSame(ShownAs::Unknown, $known->shownNow, 'The file is not known now either, as the card counts it.');

        $plan = new EpisodeOrderPlan(1, [self::show('900', '1')], 'tvdbDvd', ['900' => [new PlannedEpisode($now, $proved, $tvdbOnly, ['1']), $known]]);
        self::assertSame('2 are not known.', EpisodeOrderRunner::countsText($plan));
        self::assertSame(
            'Tabularr cannot check whether 2 files show the right episode in TheTVDB (DVD): Tabularr knows 1 file only by the episode number in its file name,'
            . ' and 1 file is shown under an episode ID that no match of Tabularr names.',
            $plan->unlistedText(),
        );
    }

    /**
     * Review 544: Plex names its orders itself, such as "The Movie Database (Aired)", so the sentence
     * names the order as Plex does, and never "the The Movie Database (Aired) order", and one reason
     * stays one sentence with "because".
     */
    public function testTheSentenceNamesAPlexOrderAsPlexDoesWithOneReason(): void
    {
        $now = new ServerEpisode('1', 1, 1, 'plex://1', 'Deep Water', '2019-01-02', ['tmdb' => ['1']], ['/tv/Show/S01E01.mkv']);
        $toCheck = new HeldEpisode('Deep Water', ['Deep Water'], ['2019-01-02'], ['tmdb' => ['1']], 1, whyNot: ['tmdb' => HeldEpisode::TO_CHECK]);
        $show = new ServerShow('900', 'plex://show/5d9c', 'Some Show', 2019, '1', 'Library 1', '', [new ShowOrder('tmdbAiring', 'The Movie Database (Aired)')], 'tvdbAiring', null, 3);
        $plan = new EpisodeOrderPlan(1, [$show], 'tmdbAiring', ['900' => [new PlannedEpisode($now, $toCheck, $now, ['1'])]]);

        self::assertSame(
            'Tabularr cannot check whether 1 file shows the right episode in The Movie Database (Aired), because Tabularr is not sure which episode it holds.'
            . NameMark::fromStars(" The *Choose Episodes* button on the series' card under Episode Matching opens such files."),
            $plan->unlistedText(),
        );
    }

    /**
     * A Plex item matched again to another show of the same title and the same
     * year keeps its IDs and gets a new GUID, so a sync cannot tell the two shows apart. The list of
     * an order Plex reads for the item is the new show's, though, and holds none of the episode IDs
     * Tabularr keeps of the series, while a list of the same show in another order always holds some.
     */
    public function testAnOrderListThatHoldsNoEpisodeOfTheSeriesIsAnotherShow(): void
    {
        $series = ['tvdb' => ['101', '102', '103', '104', '105']];

        self::assertTrue(EpisodeOrderPlanner::listsAnotherShow($series, self::listed(['901', '902', '903', '904'])), 'The new show lists other episodes.');
        self::assertFalse(EpisodeOrderPlanner::listsAnotherShow($series, self::listed(['103', '101', '102', '104'])), 'The same show in another order lists the same episodes at other numbers.');
        self::assertFalse(EpisodeOrderPlanner::listsAnotherShow($series, self::listed(['105'])), 'A short list of the same show holds an episode of the series that no file holds.');
        self::assertFalse(EpisodeOrderPlanner::listsAnotherShow($series, [new ServerEpisode('', 1, 1, 'plex://x', 'Listed', null, ['tmdb' => ['55']])]), 'A list of another provider\'s IDs compares nothing.');
        self::assertFalse(EpisodeOrderPlanner::listsAnotherShow(['tvdb' => ['101', '102']], self::listed(['901'])), 'Two episodes of the series are too few to tell.');
        self::assertFalse(EpisodeOrderPlanner::listsAnotherShow([], self::listed(['901'])), 'A series of which Tabularr keeps no episode tells nothing.');
    }

    /**
     * A sync writes a new GUID Plex gives a series only where the list of its order holds episodes of
     * the series, by the same test that refuses a list of another show, so the two never disagree.
     * The test says three things: the list holds some, it holds none, or it cannot tell, and only the
     * first lets the GUID in. A short list of the same show holds some of the series' episodes even
     * where it holds none that a file holds.
     */
    public function testAListHoldsEpisodesOfTheSeriesHoldsNoneOfThemOrCannotTell(): void
    {
        $series = ['tvdb' => ['101', '102', '103', '104', '105']];

        self::assertTrue(EpisodeOrderPlanner::listsSeriesEpisodes($series, self::listed(['103', '101', '102', '104'])), 'The same show in another order.');
        self::assertTrue(EpisodeOrderPlanner::listsSeriesEpisodes($series, self::listed(['105'])), 'A short list of the same show.');
        self::assertFalse(EpisodeOrderPlanner::listsSeriesEpisodes($series, self::listed(['901', '902', '903'])), 'Another show.');
        self::assertNull(EpisodeOrderPlanner::listsSeriesEpisodes(['tvdb' => ['101', '102']], self::listed(['101', '102'])), 'Two episodes of the series are too few to tell.');
        self::assertNull(EpisodeOrderPlanner::listsSeriesEpisodes($series, [new ServerEpisode('', 1, 1, 'plex://x', 'Listed', null, ['tmdb' => ['55']])]), 'A list of another provider\'s IDs compares nothing.');
        self::assertNull(EpisodeOrderPlanner::listsSeriesEpisodes([], self::listed(['101'])), 'A series of which Tabularr keeps no episode tells nothing.');
        self::assertTrue(EpisodeOrderPlanner::tellsAShow($series), 'Five episodes of a provider can tell a show.');
        self::assertFalse(EpisodeOrderPlanner::tellsAShow(['tvdb' => ['101', '102', '102']]), 'Two episodes cannot.');
    }

    /**
     * The episodes of an order's list, each with only its TVDB ID.
     *
     * @param list<string> $ids
     * @return list<ServerEpisode>
     */
    private static function listed(array $ids): array
    {
        return array_map(static fn(string $id): ServerEpisode => new ServerEpisode('', 1, (int) $id % 100, 'plex://' . $id, 'Listed', null, ['tvdb' => [$id]]), $ids);
    }

    /** A file the server shows right now whose number the order lists no episode at. */
    private static function unlisted(string $id, string $path, bool $byFile = true): PlannedEpisode
    {
        return new PlannedEpisode(
            new ServerEpisode($id, 1, (int) $id, 'tvdb://' . $id, 'Deep Water', '2019-01-02', ['tvdb' => [$id]], [$path]),
            new HeldEpisode('Deep Water', ['Deep Water'], ['2019-01-02'], ['tvdb' => [$id]], provedIds: ['tvdb' => [$id]]),
            null,
            [$id],
            $byFile,
        );
    }

    private static function jellyfin(): ServerShow
    {
        return new ServerShow('j1', 'j1', 'Some Show', 2014, 'lib', 'Series', '', JellyfinFamilyItemMapper::offeredOrders(false), '', null, 3, numbersByFile: true);
    }

    /** @param array<array-key, list<PlannedEpisode>> $episodes */
    private static function plan(array $episodes): EpisodeOrderPlan
    {
        return new EpisodeOrderPlan(1, [self::show('900', '1'), self::show('901', '2')], 'tvdbDvd', $episodes);
    }

    /** A file at $path that holds $holds, which the server shows as $now and would show as $then. */
    private static function file(string $id, string $path, string $holds, string $now, string $then, bool $byFile = false): PlannedEpisode
    {
        $names = ['A' => 'Deep Water', 'B' => 'Home Port', 'C' => 'Landfall', 'X' => 'Something Else'];

        return new PlannedEpisode(
            new ServerEpisode($id, 1, (int) $id, 'plex://' . $now, $names[$now], '2019-01-0' . (ord($now) % 9 + 1), ['tmdb' => [$now]], [$path]),
            new HeldEpisode($names[$holds], [$names[$holds]], ['2021-06-01'], ['tmdb' => [$holds]], provedIds: ['tmdb' => [$holds]]),
            new ServerEpisode('', 1, (int) $id, 'plex://' . $then, $names[$then], '2019-01-0' . (ord($then) % 9 + 1), ['tmdb' => [$then]]),
            [$id],
            $byFile,
        );
    }

    private static function show(string $remoteId, string $library): ServerShow
    {
        return new ServerShow($remoteId, 'plex://show/5d9c', 'Some Show', 2019, $library, 'Library ' . $library, '', [new ShowOrder('tvdbDvd', 'TheTVDB (DVD)')], 'tmdbAiring', null, 3);
    }
}
