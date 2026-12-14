<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\MediaServerShowOrders;
use App\MediaServer\EpisodeOrders\MediaServerShowOrdersRegistry;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupSnapshot;
use App\Web\Presenters\CompareFigures;
use App\Web\Presenters\CompareSide;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Services\CompareProviders;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\MatchesOverview;
use App\Web\Services\ProviderMatchReview;
use App\Web\Services\WrongEpisodeReview;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * The top bar reads the cheap counts of Title Matching first and stops there while something waits in
 * Titles, and reads every area only when nothing does. The files a media server shows wrong are
 * split by whether their series waits under Episode Matching, and all of them are shown wrong while
 * Episodes is off.
 */
final class MatchesOverviewTest extends TestCase
{
    public function testWhileTitlesWaitsTheTopBarCountsItWithoutReadingTheOtherAreas(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->expects(self::never())->method('counts');
        $wrong = $this->createMock(WrongEpisodeReview::class);
        $wrong->method('hiddenCount')->willReturn(Result::successWithInt(0));
        $wrong->expects(self::never())->method('servers');
        $titles = $this->createMock(ProviderMatchReview::class);
        $titles->expects(self::once())->method('titleFigures')->with(false)->willReturn(self::titleFigures(toDecide: 3));
        $titles->method('matchingIsOn')->willReturn(true);

        self::assertSame(['count' => 3, 'name' => 'Metadata Matches, 3 titles wait under Title Matching'], self::overview($titles, $orders, $wrong)->waiting());
    }

    public function testMediaServerMatchingCountsTheSeriesOfEachHalfOfItsNoMatchPage(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('available')->willReturn(true);
        $orders->method('snapshot')->willReturn(Result::successWithObject(new EpisodeOrderGroupSnapshot()));
        $orders->method('counts')->willReturn(Result::successWithArray([]));
        $orders->method('serverGroups')->willReturn(Result::successWithArray([4 => 'switch', 9 => 'needs', 12 => 'switch']));
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('hiddenCount')->willReturn(Result::successWithInt(6));
        $wrong->method('servers')->willReturn(Result::successWithArray([['connectionId' => 1, 'name' => 'Plex Main', 'shown' => 500, 'wrong' => 15]]));
        // Review 542, F8: the lists count only the kinds Settings turns on and leave a hidden file out, while the servers step says what the servers show.
        $wrong->method('counts')->willReturn(Result::successWithArray(['another' => 10]));

        $overview = self::overview(self::titlesWithNothingWaiting(), $orders, $wrong);
        $figures = $overview->figures()->getValue();

        self::assertSame([['switch' => 2, 'needs' => 1], 15, [['name' => 'Plex Main', 'shown' => 500, 'wrong' => 15]]], [$figures->serverGroups, $figures->wrongFiles, $figures->servers], 'The files shown wrong are the servers\' own counts.');
        self::assertSame(6, $figures->hidden, 'Hidden counts the files a person hid beside the titles.');
        self::assertSame(['count' => 3, 'name' => 'Metadata Matches, 3 series wait under Media Server Matching'], $overview->waiting());
    }

    /**
     * The figures count the media server connections that are turned on, so the overview tells a
     * server that is connected but not read yet from no server at all. Sonarr and a media server
     * that is turned off are not counted.
     */
    public function testTheFiguresCountTheMediaServersThatAreTurnedOn(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('available')->willReturn(false);
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('hiddenCount')->willReturn(Result::successWithInt(0));
        $wrong->method('servers')->willReturn(Result::successWithArray([]));
        $wrong->method('counts')->willReturn(Result::successWithArray([]));
        $connections = StubConnectionRegistry::of([
            StubConnectionRegistry::connection('plex'),
            StubConnectionRegistry::connection('jellyfin'),
            StubConnectionRegistry::connection('emby', enabled: false),
            StubConnectionRegistry::connection('sonarr'),
        ]);

        $figures = self::overview(self::titlesWithNothingWaiting(), $orders, $wrong, connections: $connections)->figures()->getValue();

        self::assertSame([false, 2], [$figures->serversOn, $figures->serversConnected]);
    }

    /**
     * The overview's line about moving Plex libraries needs a Plex connection turned on, which is
     * the media server whose show orders Tabularr reads and sets, and a Plex turned off is none.
     */
    public function testTheFiguresSayWhetherAPlexConnectionIsTurnedOn(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('available')->willReturn(false);
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('hiddenCount')->willReturn(Result::successWithInt(0));
        $wrong->method('servers')->willReturn(Result::successWithArray([]));
        $wrong->method('counts')->willReturn(Result::successWithArray([]));
        $figures = static fn(StubConnectionRegistry $connections): bool => (new MatchesOverview(self::titlesWithNothingWaiting(), $orders, $wrong, self::noCompare(), new ResultHandler(self::createStub(LoggerInterface::class)), $connections, new MediaServerShowOrdersRegistry(['plex' => self::createStub(MediaServerShowOrders::class)]), $connections->providers()))->figures()->getValue()->plexConnected;

        self::assertTrue($figures(StubConnectionRegistry::of([StubConnectionRegistry::connection('plex'), StubConnectionRegistry::connection('jellyfin')])));
        self::assertFalse($figures(StubConnectionRegistry::of([StubConnectionRegistry::connection('jellyfin')])), 'Jellyfin alone is no Plex.');
        self::assertFalse($figures(StubConnectionRegistry::of([StubConnectionRegistry::connection('plex', enabled: false)])), 'A Plex turned off is none.');
    }

    /** Media Server Matching judges each media server alone, so it counts its series while Episode Matching is off. */
    public function testWhileEpisodesIsOffMediaServerMatchingStillCountsItsSeries(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('available')->willReturn(false);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([4 => 'needs']));
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('hiddenCount')->willReturn(Result::successWithInt(0));
        $wrong->method('servers')->willReturn(Result::successWithArray([['connectionId' => 1, 'name' => 'Plex Main', 'shown' => 500, 'wrong' => 15]]));
        $wrong->method('counts')->willReturn(Result::successWithArray(['another' => 10, 'unmatched' => 5]));

        $figures = self::overview(self::titlesWithNothingWaiting(), $orders, $wrong)->figures()->getValue();

        self::assertSame([false, ['switch' => 0, 'needs' => 1], 15], [$figures->episodesOn, $figures->serverGroups, $figures->wrongFiles]);
    }

    public function testWhileNothingWaitsTheTopBarCountsNothingAndSaysSo(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('available')->willReturn(true);
        $orders->method('snapshot')->willReturn(Result::successWithObject(new EpisodeOrderGroupSnapshot()));
        $orders->method('counts')->willReturn(Result::successWithArray([]));
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('hiddenCount')->willReturn(Result::successWithInt(0));
        $wrong->method('servers')->willReturn(Result::successWithArray([]));
        $wrong->method('counts')->willReturn(Result::successWithArray([]));

        self::assertSame(['count' => 0, 'name' => 'Metadata Matches, nothing waits'], self::overview(self::titlesWithNothingWaiting(), $orders, $wrong)->waiting());
    }

    /**
     * Compare Providers is for people who add data to TMDB or TheTVDB, so its counts reach the
     * Matches list and the overview but never the top bar, and the top bar reads none of them
     * while Titles has something waiting.
     */
    public function testCompareProvidersIsCountedButNeverWaits(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('available')->willReturn(true);
        $orders->method('snapshot')->willReturn(Result::successWithObject(new EpisodeOrderGroupSnapshot()));
        $orders->method('counts')->willReturn(Result::successWithArray([]));
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('hiddenCount')->willReturn(Result::successWithInt(0));
        $wrong->method('servers')->willReturn(Result::successWithArray([]));
        $wrong->method('counts')->willReturn(Result::successWithArray([]));
        $compare = self::createStub(CompareProviders::class);
        $compare->method('figures')->willReturn(Result::successWithObject(new CompareFigures(['tvdb' => [ReviewMatchesQuery::COMPARE_TITLES => 15], 'tmdb' => [ReviewMatchesQuery::COMPARE_TITLES => 2717]])));
        $overview = self::overview(self::titlesWithNothingWaiting(), $orders, $wrong, $compare);

        self::assertSame(2717, $overview->figures()->getValue()->compare?->count(CompareSide::Tmdb, ReviewMatchesQuery::COMPARE_TITLES));
        self::assertSame(['count' => 0, 'name' => 'Metadata Matches, nothing waits'], $overview->waiting());

        $unread = $this->createMock(CompareProviders::class);
        $unread->expects(self::never())->method('figures');
        $titles = self::createStub(ProviderMatchReview::class);
        $titles->method('titleFigures')->willReturn(self::titleFigures(toDecide: 3));
        $titles->method('matchingIsOn')->willReturn(true);
        self::assertSame(3, self::overview($titles, $orders, $wrong, $unread)->waiting()['count']);
    }

    /**
     * Past Title Matching, the top bar reads only the counts that can wait: the few counts of Title Matching,
     * one snapshot of the stored Episodes groups, and Media Server Matching. It never reads Compare
     * Providers or the counts of the titles that need nothing, and it counts what the whole
     * figures count.
     */
    public function testTheTopBarReadsOnlyTheCountsThatCanWait(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->method('available')->willReturn(true);
        $orders->expects(self::exactly(2))->method('snapshot')->willReturn(Result::successWithObject(new EpisodeOrderGroupSnapshot()));
        $orders->method('counts')->willReturn(Result::successWithArray(['switch' => 2, 'needs' => 5, 'fits' => 900]));
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('hiddenCount')->willReturn(Result::successWithInt(0));
        $wrong->method('servers')->willReturn(Result::successWithArray([['connectionId' => 1, 'name' => 'Plex Main', 'shown' => 500, 'wrong' => 15]]));
        $wrong->method('counts')->willReturn(Result::successWithArray(['another' => 4]));
        $unread = $this->createMock(CompareProviders::class);
        $unread->expects(self::never())->method('figures');
        $titles = $this->createMock(ProviderMatchReview::class);
        $titles->expects(self::once())->method('titleFigures')->with(false)->willReturn(self::titleFigures());
        $titles->method('matchingIsOn')->willReturn(true);

        $waiting = self::overview($titles, $orders, $wrong, $unread)->waiting();

        self::assertSame(['count' => 7, 'name' => 'Metadata Matches, 7 series wait under Episode Matching'], $waiting);
        self::assertSame($waiting, self::overview(self::titlesWithNothingWaiting(), $orders, $wrong)->waiting(self::overview(self::titlesWithNothingWaiting(), $orders, $wrong)->figures()->getValue()));
    }

    /** A Metadata Matches page hands the top bar the figures it read, and the bar reads nothing more. */
    public function testTheTopBarOfAMetadataMatchesPageCountsFromTheFiguresThePageRead(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->expects(self::never())->method('snapshot');
        $orders->expects(self::never())->method('counts');
        $wrong = $this->createMock(WrongEpisodeReview::class);
        $wrong->method('hiddenCount')->willReturn(Result::successWithInt(0));
        $wrong->expects(self::never())->method('counts');
        $titles = $this->createMock(ProviderMatchReview::class);
        $titles->expects(self::never())->method('titleFigures');
        $unread = $this->createMock(CompareProviders::class);
        $unread->expects(self::never())->method('figures');

        $waiting = self::overview($titles, $orders, $wrong, $unread)->waiting(new MatchesFigures(orderGroups: ['switch' => 1, 'needs' => 2]));

        self::assertSame(['count' => 3, 'name' => 'Metadata Matches, 3 series wait under Episode Matching'], $waiting);
    }

    /**
     * The refresher that runs as a task run ends, or after a request whose own writes moved a
     * change count, has the overview read every count it and the top bar read, the whole figures
     * and the few counts that can wait, so each one a write left stale is counted again and stored
     * for every worker before any page asks for it.
     */
    public function testTheRefresherReadsTheFiguresAndTheCountsTheTopBarReads(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('available')->willReturn(false);
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('hiddenCount')->willReturn(Result::successWithInt(0));
        $wrong->method('servers')->willReturn(Result::successWithArray([]));
        $wrong->method('counts')->willReturn(Result::successWithArray([]));
        $compare = $this->createMock(CompareProviders::class);
        $compare->expects(self::once())->method('figures')->willReturn(Result::successWithNullableObject(null, CompareFigures::class));
        $asked = [];
        $titles = self::createStub(ProviderMatchReview::class);
        $titles->method('titleFigures')->willReturnCallback(static function (bool $full = true) use (&$asked): Result {
            $asked[] = $full;

            return self::titleFigures();
        });
        $titles->method('matchingIsOn')->willReturn(true);
        $overview = self::overview($titles, $orders, $wrong, $compare);

        self::assertInstanceOf(\App\Core\Database\Changes\SharedCountSource::class, $overview);
        $overview->refreshSharedCounts();

        self::assertSame([true, false], $asked, 'The whole figures and the top bar\'s counts are read.');
    }

    private static function overview(ProviderMatchReview $titles, EpisodeOrderReview $orders, WrongEpisodeReview $wrong, ?CompareProviders $compare = null, ?ConnectionRegistry $connections = null): MatchesOverview
    {
        $compare ??= self::noCompare();

        $connections ??= StubConnectionRegistry::empty();

        return new MatchesOverview($titles, $orders, $wrong, $compare, new ResultHandler(self::createStub(LoggerInterface::class)), $connections, new MediaServerShowOrdersRegistry([]), new \App\Config\Registry\ProviderAvailability($connections));
    }

    private static function noCompare(): CompareProviders
    {
        $compare = self::createStub(CompareProviders::class);
        $compare->method('figures')->willReturn(Result::successWithNullableObject(null, CompareFigures::class));

        return $compare;
    }

    private static function titlesWithNothingWaiting(): ProviderMatchReview
    {
        $titles = self::createStub(ProviderMatchReview::class);
        $titles->method('titleFigures')->willReturn(self::titleFigures());
        $titles->method('matchingIsOn')->willReturn(true);

        return $titles;
    }

    /** @return Result<array{toDecide: int, notFound: array<string, int>, moved: int, hidden: int, missing: list<array{service: string, label: string, count: int, needed: int, unneeded: array<string, int>, fetchFailed: int}>, titles: int, lacking: int}> */
    private static function titleFigures(int $toDecide = 0): Result
    {
        return Result::successWithArray(['toDecide' => $toDecide, 'notFound' => [], 'moved' => 0, 'hidden' => 0, 'missing' => [], 'titles' => 100, 'lacking' => $toDecide, 'matched' => [], 'yours' => 0]);
    }
}
