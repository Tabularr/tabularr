<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Connections\Jellyfin\Support\JellyfinFamilyItemMapper;
use App\Core\Utils\DateFormatter;
use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\OrderPreview;
use PHPUnit\Framework\TestCase;

/** What the Set Episode Order in Plex dialog says of a series. */
final class OrderPreviewTest extends TestCase
{
    public function testEachResultHasItsBadgeAndWhatTurnsWrongIsRed(): void
    {
        $preview = $this->preview([
            self::planned('1', 'A', 'A', 'A'), self::planned('2', 'B', 'X', 'B'), self::planned('3', 'C', 'C', null),
        ]);

        self::assertSame(
            [['1 stays right', BadgeTone::Neutral], ['1 becomes right', BadgeTone::Success], ['1 becomes unmatched', BadgeTone::Danger]],
            array_map(static fn(array $badge): array => [$badge['text'], $badge['tone']], $preview->badges()),
        );
        self::assertSame([['text' => 'No watch marks can move', 'tone' => BadgeTone::Neutral]], $preview->markBadges());
        self::assertTrue($preview->canBeSet());
        self::assertSame('order:tvdbDvd', $preview->wish());
    }

    /** The list of several series sums a series up in one chip, which holds the whole count, the files not right of every file first. */
    public function testTheEpisodesLineCountsTheFilesNotRightThenNotKnownThenSaysAllAreRight(): void
    {
        $notRight = $this->preview([self::planned('1', 'A', 'A', 'A'), self::planned('2', 'B', 'X', 'B'), self::planned('3', 'C', 'C', null)]);
        self::assertSame(['text' => '1 of 3 not right', 'tone' => BadgeTone::Danger], $notRight->episodesLine());

        $right = $this->preview([self::planned('1', 'A', 'A', 'A'), self::planned('2', 'B', 'X', 'B')]);
        self::assertSame(['text' => 'All 2 right', 'tone' => BadgeTone::Success], $right->episodesLine());
        self::assertSame('The file is right', $this->preview([self::planned('1', 'A', 'A', 'A')])->episodesLine()['text'] ?? null);

        $same = new EpisodeOrderPlan(1, [self::show('900', '1', 'tvdbDvd')], 'tvdbDvd', []);
        self::assertSame('No Change', new OrderPreview(1, 'Some Show', $same->shows, 'tvdbDvd', '', $same)->episodesLine()['text'] ?? null);
        self::assertNull(new OrderPreview(1, 'Some Show', [], 'tvdbDvd', 'Plex did not answer.', null)->episodesLine());
    }

    /** No account's history is read, so the files whose marks would mix if an account had watched them are counted from the plan. */
    public function testTheFilesWhoseMarksWouldMixAreCountedFromThePlanAlone(): void
    {
        $preview = $this->preview([self::planned('1', 'A', 'A', 'B', season: 1, origins: []), self::planned('2', 'B', 'B', 'C', season: 2, origins: ['2', '1']), self::planned('3', 'C', 'C', 'C', season: 3)]);
        [$first, $second, $third] = $preview->plan?->of() ?? [];

        self::assertTrue($preview->marksCanMoveOn($first));
        self::assertTrue($preview->marksCanMoveOn($second));
        self::assertFalse($preview->marksCanMoveOn($third));
        self::assertSame(2, $preview->mixes());
        self::assertSame(2, $preview->marksCanMove());
        self::assertSame(['900' => 2], $preview->filterCounts()['mix']);
        self::assertSame([['text' => '2 files would mix their watch marks if an account watched them', 'tone' => BadgeTone::Warning]], $preview->markBadges());
        self::assertSame(2, $preview->summary()->mixes);
        self::assertSame('1 file would mix its watch marks if an account watched it', $this->preview([self::planned('1', 'A', 'A', 'B', origins: ['1', '2']), self::planned('2', 'B', 'B', 'B')])->markBadges()[0]['text']);
    }

    public function testAnOrderThatKeepsEveryEpisodeInItsSeasonLeavesWatchHistoryAlone(): void
    {
        // Two episodes of one season change places, and each file keeps its own marks, as WatchMarkMoves says.
        $preview = $this->preview([self::planned('1', 'A', 'A', 'B'), self::planned('2', 'B', 'B', 'A')]);

        self::assertTrue($preview->canBeSet());
        self::assertFalse($preview->preservesWatchHistory());
        self::assertSame([['text' => 'No watch marks can move', 'tone' => BadgeTone::Neutral]], $preview->markBadges());
    }

    public function testAnEpisodeThatChangesSeasonIsAReasonToPreserveWatchHistory(): void
    {
        // The episode the file of season 2 shows now is shown afterward by a file of season 1.
        $preview = $this->preview([self::planned('1', 'A', 'A', 'B', season: 1), self::planned('2', 'B', 'B', 'C', season: 2)]);

        self::assertSame(0, $preview->mixes());
        self::assertTrue($preview->preservesWatchHistory());
    }

    public function testAMixOrASecondLibraryIsAReasonToPreserveWatchHistory(): void
    {
        $mixed = $this->preview([self::planned('1', 'A', 'A', 'B', origins: []), self::planned('2', 'B', 'B', 'B', origins: ['2', '1'])]);
        $plan = new EpisodeOrderPlan(1, [self::show('900', '1'), self::show('901', '2')], 'tvdbDvd', [
            '900' => [self::planned('1', 'A', 'A', 'A')],
            '901' => [self::planned('5', 'A', 'A', 'A')],
        ]);
        $twoLibraries = new OrderPreview(1, 'Some Show', $plan->shows, 'tvdbDvd', '', $plan);

        self::assertSame(2, $mixed->mixes());
        self::assertTrue($mixed->preservesWatchHistory());
        self::assertTrue($twoLibraries->preservesWatchHistory());
        self::assertFalse((new OrderPreview(1, 'Some Show', [], null, 'Plex no longer holds this series.', null))->preservesWatchHistory(), 'Nothing is set, so nothing is saved.');
    }

    /** Pin to TVDB keeps the order a series follows, so no episode moves and nothing is saved, unless the series is in a second library. */
    public function testAPinThatMovesNoEpisodeSavesNothingInOneLibrary(): void
    {
        $pin = $this->preview([self::planned('1', 'A', 'A', 'A'), self::planned('2', 'B', 'B', 'B')]);
        $plan = new EpisodeOrderPlan(1, [self::show('900', '1'), self::show('901', '2')], 'tvdbAiring', [
            '900' => [self::planned('1', 'A', 'A', 'A')],
            '901' => [self::planned('5', 'A', 'A', 'A')],
        ]);

        self::assertTrue($pin->canBeSet());
        self::assertFalse($pin->preservesWatchHistory());
        self::assertSame(0, $pin->marksCanMove());
        self::assertTrue((new OrderPreview(1, 'Some Show', $plan->shows, 'tvdbAiring', '', $plan))->preservesWatchHistory());
    }

    public function testAFileInAnotherLibraryMovesUntilTheRefresh(): void
    {
        $show = self::show('901', '2');
        $plan = new EpisodeOrderPlan(1, [self::show('900', '1'), $show], 'tvdbDvd', [
            '900' => [self::planned('1', 'A', 'A', 'B')],
            '901' => [self::planned('5', 'A', 'A', 'B'), self::planned('6', 'B', 'B', 'A', number: 7)],
        ]);
        $preview = new OrderPreview(1, 'Some Show', $plan->shows, 'tvdbDvd', '', $plan);

        self::assertTrue($preview->marksCanMoveOn($preview->episodesOf($show)[0]));
        self::assertFalse($preview->marksCanMoveOn($plan->of()[0]), 'The marks of the library the order is set through stay.');
        self::assertSame(2, $preview->moves());
        self::assertSame(0, $preview->mixes(), 'A file that moves until the refresh is counted once.');
        self::assertSame('2 files would move their watch marks until the refresh if an account watched them', $preview->markBadges()[0]['text']);
    }

    public function testAFileMatchedToNothingInAnotherLibraryHasMarksOfItsOwn(): void
    {
        $unmatched = new PlannedEpisode(new ServerEpisode('5', 1, 5, 'local://5', 'Episode 5'), null, new ServerEpisode('', 1, 5, 'plex://B', 'Home Port'), ['5']);
        $plan = new EpisodeOrderPlan(1, [self::show('900', '1'), self::show('901', '2')], 'tvdbDvd', ['900' => [], '901' => [$unmatched]]);
        $preview = new OrderPreview(1, 'Some Show', $plan->shows, 'tvdbDvd', '', $plan);

        self::assertFalse($preview->marksCanMoveOn($unmatched));
        self::assertSame('No watch marks can move', $preview->markBadges()[0]['text']);
    }

    public function testAProblemOrNoChangeCannotBeSet(): void
    {
        self::assertFalse((new OrderPreview(1, 'Some Show', [], null, 'Plex no longer holds this series.', null))->canBeSet());
        $same = new EpisodeOrderPlan(1, [self::show('900', '1', 'tvdbDvd')], 'tvdbDvd', []);
        $preview = new OrderPreview(1, 'Some Show', $same->shows, 'tvdbDvd', '', $same);
        self::assertFalse($preview->canBeSet());
        self::assertSame('No Change', $preview->badges()[0]['text']);
        self::assertSame([], $preview->markBadges());
    }

    public function testTheChoicesAreThePlexListWithLibraryDefaultLast(): void
    {
        self::assertSame([
            ['value' => 'order:tvdbDvd', 'label' => 'TheTVDB (DVD)', 'selected' => true],
            ['value' => 'library', 'label' => 'Library Default', 'selected' => false],
        ], $this->preview([])->choices());
    }

    /**
     * The New Order list is a combobox, which opens on the series' order and, while Tabularr knows
     * no order of the series, on Choose… ahead of the orders, as the select it replaces did.
     */
    public function testTheNewOrderListOpensOnTheOrderOrOnChoose(): void
    {
        self::assertSame([['value' => 'order:tvdbDvd', 'label' => 'TheTVDB (DVD)'], ['value' => 'library', 'label' => 'Library Default']], $this->preview([])->comboOptions());
        self::assertSame('order:tvdbDvd', $this->preview([])->comboValue());

        $unknown = new OrderPreview(1, 'Some Show', [self::show('900', '1', 'tvdbDvd')], null, '', null);
        self::assertSame(['', 'order:tvdbDvd', 'library'], array_column($unknown->comboOptions(), 'value'));
        self::assertSame('Choose…', $unknown->comboOptions()[0]['label']);
        self::assertSame('', $unknown->comboValue());
    }

    /**
     * Jellyfin and Emby list their Aired order under the empty ID, which on Plex means Library
     * Default, and they have no library order. So Closest Order on Aired selects Aired, the one
     * choice of the menu with that ID, and the menu offers no Library Default.
     */
    public function testAJellyfinSeriesOnAiredSelectsAiredAndOffersNoLibraryDefault(): void
    {
        $show = new ServerShow('j1', 'j1', 'Some Show', 2019, 'lib', 'Series', '', JellyfinFamilyItemMapper::offeredOrders(false), '', null, 3, numbersByFile: true);
        $preview = new OrderPreview(1, 'Some Show', [$show], '', '', null, server: 'Jellyfin');

        self::assertSame([['value' => 'library', 'label' => 'Aired']], array_values(array_map(
            static fn(array $choice): array => ['value' => $choice['value'], 'label' => $choice['label']],
            array_filter($preview->choices(), static fn(array $choice): bool => $choice['selected']),
        )));
        self::assertNotContains('Library Default', array_column($preview->choices(), 'label'));
        self::assertSame('library', $preview->wish(), 'The wish that sets the empty ID, which is Aired on Jellyfin.');
    }

    /**
     * 496-PLEX-TVDB-ORDERS-STAY-SETTABLE: an order Plex marks Deprecated is offered in the menu by
     * Plex's own name, and choosing it for a series that goes on says what it costs, which a series
     * that ended or another order does not.
     */
    public function testAnOrderPlexMarksDeprecatedIsOfferedByPlexsNameAndSaysItsCost(): void
    {
        $show = new ServerShow('900', 'plex://show/5d9c', 'Some Show', 2019, '1', 'Library 1', 'tvdbAiring', [
            ShowOrder::of('tvdbAiring', 'Deprecated - TheTVDB (Aired)'),
            ShowOrder::of('tvdbDvd', 'Deprecated - TheTVDB (DVD)'),
            ShowOrder::of('tmdbAiring', 'The Movie Database (Aired)'),
        ], 'tmdbAiring', null, 3);

        self::assertSame([
            'Deprecated - TheTVDB (Aired)',
            'Deprecated - TheTVDB (DVD)',
            'The Movie Database (Aired)',
            'Library Default',
        ], array_column((new OrderPreview(1, 'Some Show', [$show], 'tvdbDvd', '', null))->choices(), 'label'));

        $dates = new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC');
        self::assertSame(
            'This series has not ended, and Plex has gotten no new data from TVDB since 2026-12-03, so new episodes and changes at TVDB do not reach Plex in this order.',
            (new OrderPreview(1, 'Some Show', [$show], 'tvdbDvd', '', null, goesOn: true))->deprecatedCost($dates),
        );
        self::assertSame('', (new OrderPreview(1, 'Some Show', [$show], 'tvdbDvd', '', null))->deprecatedCost($dates), 'A series that ended gets no new episodes anywhere.');
        self::assertSame('', (new OrderPreview(1, 'Some Show', [$show], 'tmdbAiring', '', null, goesOn: true))->deprecatedCost($dates));
    }

    /**
     * K2: Emby keeps a watched mark on the episode number, and in its Absolute order the files of a
     * later season take the numbers of season one's, so the dialog warns before Absolute is set on a
     * series whose files carry more than one season, and only there.
     */
    public function testEmbysAbsoluteOnFilesOfSeveralSeasonsIsWarnedOf(): void
    {
        $emby = static fn(string $orderId, array $episodes, string $server = 'Emby'): OrderPreview => new OrderPreview(
            1,
            'Some Show',
            [$show = new ServerShow('s1', 's1', 'Some Show', 2019, 'lib', 'Series', '', [new ShowOrder('', 'Aired', 'aired', tvdb: 'aired'), new ShowOrder('Absolute', 'Absolute', tvdb: 'absolute')], '', null, 3, numbersByFile: true)],
            $orderId,
            '',
            new EpisodeOrderPlan(1, [$show], $orderId, ['s1' => array_values(array_filter($episodes, static fn(mixed $one): bool => $one instanceof PlannedEpisode))]),
            server: $server,
        );
        $seasons = [self::planned('1', 'A', 'A', 'B'), self::planned('2', 'B', 'B', 'C', season: 2, number: 1)];

        self::assertTrue($emby('Absolute', $seasons)->absoluteMovesMarks());
        self::assertFalse($emby('Absolute', [self::planned('1', 'A', 'A', 'B')])->absoluteMovesMarks(), 'Files of one season keep their numbers.');
        self::assertFalse($emby('', $seasons)->absoluteMovesMarks(), 'Aired is not Absolute.');
        self::assertFalse($emby('Absolute', $seasons, 'Jellyfin')->absoluteMovesMarks(), 'Jellyfin keeps a mark on the file.');
    }

    /**
     * EPISODE-MATCHING-DIALOG-ROWS 2: where Jellyfin matched several folders to one show, its series
     * item counts the episodes of every folder, so the strip over the list counts the episodes the
     * dialog read of the series' own files, as the list does. A Plex series counts only its own
     * episodes, so it keeps the server's figure, and a series the dialog has read no plan for keeps
     * it too.
     */
    public function testAFoldedJellyfinSeriesCountsTheEpisodesTheDialogRead(): void
    {
        $folded = new ServerShow('s1', 's1', '007: Road to a Million', 2023, 'lib', 'Series', '', JellyfinFamilyItemMapper::offeredOrders(false), '', null, 38, numbersByFile: true);
        $own = [self::planned('1', 'A', 'A', 'A'), self::planned('2', 'B', 'B', 'B'), self::planned('3', 'C', 'C', 'C')];
        $jellyfin = new OrderPreview(1, '007: Road to a Million', [$folded], '', '', new EpisodeOrderPlan(1, [$folded], '', ['s1' => $own]), server: 'Jellyfin');

        self::assertSame(3, $jellyfin->episodeCount($folded), 'The strip counts the series\' own files, not the 38 of every folder.');
        self::assertSame(38, (new OrderPreview(1, '007: Road to a Million', [$folded], null, '', null, server: 'Jellyfin'))->episodeCount($folded), 'With no list read, the server\'s figure stands.');

        $plex = self::show('900', '1');
        self::assertSame(3, $this->preview([self::planned('1', 'A', 'A', 'B')])->episodeCount($plex), 'A Plex series counts its own episodes, as the server does.');
    }

    /** @param list<PlannedEpisode> $episodes */
    private function preview(array $episodes): OrderPreview
    {
        $plan = new EpisodeOrderPlan(1, [self::show('900', '1')], 'tvdbDvd', ['900' => $episodes]);

        return new OrderPreview(1, 'Some Show', $plan->shows, 'tvdbDvd', '', $plan);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG item 1: on the order the server shows the series in now,
     * the dialog counts the files the server shows as another episode or as none, in the words an
     * Episode Matching card counts them with, and a chosen order that changes something does not.
     */
    public function testTheOrderShownNowCountsTheFilesTheServerShowsWrong(): void
    {
        $show = self::show('900', '1', 'tvdbDvd');
        $wrong = self::planned('1', 'A', 'B', 'B');
        $right = self::planned('2', 'B', 'B', 'B');
        $none = new PlannedEpisode(new ServerEpisode('3', 1, 3, '', '', null, []), $right->held, null, ['3']);

        self::assertTrue(self::shownNow($show, [$wrong])->showsOrderNow());
        self::assertSame(1, self::shownNow($show, [$wrong, $right])->shownWrongCount());
        self::assertSame(2, self::shownNow($show, [$wrong, $right, $none])->shownWrongCount());
        self::assertSame(0, self::shownNow($show, [$right])->shownWrongCount());
        $counts = self::shownNow($show, [$wrong, $right, $none])->filterCounts();
        self::assertSame([['900' => 3], ['900' => 2]], [$counts[''], $counts['shown']], 'The Shown as Wrong filter counts the files shown wrong now.');
        self::assertFalse((new OrderPreview(7, 'Some Show', [$show], 'tvdbAiring', '', new EpisodeOrderPlan(7, [$show], 'tvdbAiring', ['900' => [$wrong]])))->showsOrderNow());
        self::assertFalse((new OrderPreview(7, 'Some Show', [$show], 'tvdbDvd', 'Gone.', new EpisodeOrderPlan(7, [$show], 'tvdbDvd', ['900' => [$wrong]])))->showsOrderNow(), 'A problem says why instead.');
    }

    /**
     * 487-EPISODE-ORDER-DIALOG-AND-TEXT 1 (a): a series in two Plex libraries that hold the same
     * two files counts each file once, by its path, as the Episode Matching card counts them, and
     * a file only one library holds counts once too.
     */
    public function testAFileInTwoLibrariesIsCountedOnceByItsPath(): void
    {
        $first = self::show('900', '1', 'tvdbDvd');
        $second = self::show('901', '2', 'tvdbDvd');
        $file = static function (string $id, string $path, string $holds, string $now): PlannedEpisode {
            $planned = self::planned($id, $holds, $now, $now);

            return new PlannedEpisode(new ServerEpisode($id, 1, (int) $id, $planned->now->guid, $planned->now->title, $planned->now->date, $planned->now->ids, [$path]), $planned->held, $planned->then, [$id]);
        };
        $same = new OrderPreview(7, 'Some Show', [$first, $second], 'tvdbDvd', '', new EpisodeOrderPlan(7, [$first, $second], 'tvdbDvd', [
            '900' => [$file('1', '/tv/Show/S01E01.mkv', 'A', 'B'), $file('2', '/tv/Show/S01E02.mkv', 'B', 'A'), $file('3', '/tv/Show/S01E03.mkv', 'C', 'C')],
            '901' => [$file('11', '/tv/Show/S01E01.mkv', 'A', 'B'), $file('12', '/tv/Show/S01E02.mkv', 'B', 'A'), $file('13', '/tv/Show/S01E03.mkv', 'C', 'C')],
        ]));
        self::assertSame(2, $same->shownWrongCount(), 'The two libraries hold the same two wrong files.');

        $apart = new OrderPreview(7, 'Some Show', [$first, $second], 'tvdbDvd', '', new EpisodeOrderPlan(7, [$first, $second], 'tvdbDvd', [
            '900' => [$file('1', '/tv/Show/S01E01.mkv', 'A', 'B')],
            '901' => [$file('11', '/kids/Show/S01E01.mkv', 'A', 'B')],
        ]));
        self::assertSame(2, $apart->shownWrongCount(), 'Each library holds a file of its own.');
    }

    /**
     * 491-REVIEW-OWNER-BATCH m491e item 1: the summary over the list counts a file two libraries
     * hold once, so it agrees with the filters, which count one library, and libraries that hold
     * files of their own say which library each count covers.
     */
    public function testTheSummaryCountsAFileTwoLibrariesHoldOnce(): void
    {
        $first = self::show('900', '1');
        $second = self::show('901', '2');
        $file = static function (string $id, string $path, string $holds, string $now, string $then): PlannedEpisode {
            $planned = self::planned($id, $holds, $now, $then);

            return new PlannedEpisode(new ServerEpisode($id, 1, (int) $id, $planned->now->guid, $planned->now->title, $planned->now->date, $planned->now->ids, [$path]), $planned->held, $planned->then, [$id]);
        };
        $badges = static fn(OrderPreview $preview): array => array_column($preview->badges(), 'text');
        $same = new EpisodeOrderPlan(7, [$first, $second], 'tvdbDvd', [
            '900' => [$file('1', '/tv/Show/S01E01.mkv', 'A', 'A', 'A'), $file('2', '/tv/Show/S01E02.mkv', 'B', 'X', 'B'), $file('3', '/tv/Show/S01E03.mkv', 'C', 'X', 'C')],
            '901' => [$file('11', '/tv/Show/S01E01.mkv', 'A', 'A', 'A'), $file('12', '/tv/Show/S01E02.mkv', 'B', 'X', 'B'), $file('13', '/tv/Show/S01E03.mkv', 'C', 'X', 'C')],
        ]);
        $preview = new OrderPreview(7, 'Some Show', $same->shows, 'tvdbDvd', '', $same);
        self::assertSame(['1 stays right', '2 become right'], $badges($preview));
        self::assertSame(['900' => 3, '901' => 3], $preview->filterCounts()['']);
        self::assertSame('All 3 right', $preview->episodesLine()['text'] ?? null);

        $apart = new EpisodeOrderPlan(7, [$first, $second], 'tvdbDvd', [
            '900' => [$file('1', '/tv/Show/S01E01.mkv', 'A', 'A', 'A'), $file('2', '/tv/Show/S01E02.mkv', 'B', 'X', 'B')],
            '901' => [$file('11', '/kids/Show/S01E01.mkv', 'A', 'X', 'A')],
        ]);
        self::assertSame(['1 stays right in Library 1', '1 becomes right in Library 1', '1 becomes right in Library 2'], $badges(new OrderPreview(7, 'Some Show', $apart->shows, 'tvdbDvd', '', $apart)));
    }

    /**
     * The preview of series 900 on the order the server shows it in now, with these files.
     *
     * @param list<PlannedEpisode> $episodes
     */
    private static function shownNow(ServerShow $show, array $episodes): OrderPreview
    {
        return new OrderPreview(7, 'Some Show', [$show], 'tvdbDvd', '', new EpisodeOrderPlan(7, [$show], 'tvdbDvd', ['900' => $episodes]));
    }

    /** @param list<string>|null $origins */
    private static function planned(string $id, string $holds, string $now, ?string $then, int $season = 1, ?int $number = null, ?array $origins = null): PlannedEpisode
    {
        $names = ['A' => 'Deep Water', 'B' => 'Home Port', 'C' => 'Landfall', 'X' => 'Something Else'];
        $number ??= (int) $id;

        return new PlannedEpisode(
            new ServerEpisode($id, $season, $number, 'plex://' . $now, $names[$now], '2019-01-0' . (ord($now) % 9 + 1), ['tmdb' => [$now]]),
            new HeldEpisode($names[$holds], [$names[$holds]], ['2021-06-01'], ['tmdb' => [$holds]]),
            $then === null ? null : new ServerEpisode('', $season, $number, 'plex://' . $then, $names[$then], null, ['tmdb' => [$then]]),
            $origins ?? [$id],
        );
    }

    private static function show(string $remoteId, string $library, string $order = ''): ServerShow
    {
        return new ServerShow($remoteId, 'plex://show/5d9c', 'Some Show', 2019, $library, 'Library ' . $library, $order, [new ShowOrder('tvdbDvd', 'TheTVDB (DVD)')], 'tmdbAiring', null, 3);
    }
}
