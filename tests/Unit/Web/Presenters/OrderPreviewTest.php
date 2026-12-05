<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\OrderMarks;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchState;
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
        self::assertSame([['text' => 'No watch marks mix', 'tone' => BadgeTone::Neutral]], $preview->markBadges());
        self::assertTrue($preview->canBeSet());
        self::assertSame('order:tvdbDvd', $preview->wish());
    }

    /** The list of several series sums a series up on one line, the files not right of every file first. */
    public function testTheEpisodesLineCountsTheFilesNotRightThenNotKnownThenSaysAllAreRight(): void
    {
        $notRight = $this->preview([self::planned('1', 'A', 'A', 'A'), self::planned('2', 'B', 'X', 'B'), self::planned('3', 'C', 'C', null)]);
        self::assertSame(['text' => '1 not right', 'tone' => BadgeTone::Danger, 'of' => 'of 3'], $notRight->episodesLine());

        $right = $this->preview([self::planned('1', 'A', 'A', 'A'), self::planned('2', 'B', 'X', 'B')]);
        self::assertSame(['text' => 'All 2 right', 'tone' => BadgeTone::Success, 'of' => ''], $right->episodesLine());
        self::assertSame('The file is right', $this->preview([self::planned('1', 'A', 'A', 'A')])->episodesLine()['text'] ?? null);

        $same = new EpisodeOrderPlan(1, [self::show('900', '1', 'tvdbDvd')], 'tvdbDvd', []);
        self::assertSame('No Change', new OrderPreview(1, 'Some Show', $same->shows, 'tvdbDvd', '', $same, null)->episodesLine()['text'] ?? null);
        self::assertNull(new OrderPreview(1, 'Some Show', [], 'tvdbDvd', 'Plex did not answer.', null, null)->episodesLine());
    }

    public function testAFileNamesTheAccountsAndWhereItsMarksGo(): void
    {
        $preview = $this->preview(
            [self::planned('1', 'A', 'A', 'B', season: 1, origins: []), self::planned('2', 'B', 'B', 'C', season: 2, origins: ['2', '1']), self::planned('3', 'C', 'C', 'C', season: 3)],
            ['1' => ['9' => new WatchState(true, 1)], '3' => ['9' => new WatchState(true, 1), '8' => new WatchState(true, 1)]],
        );
        [$first, $second, $third] = $preview->plan?->of() ?? [];

        self::assertSame('Robin', $preview->accountsOn($first));
        self::assertSame(['Moves to S02E02'], $preview->markNotes($first));
        self::assertSame(['Joins the mark of S01E01'], $preview->markNotes($second));
        self::assertSame([], $preview->markNotes($third));
        self::assertSame('', $preview->markNote($third));
        self::assertSame('2 watch marks would mix', $preview->markBadges()[0]['text']);
    }

    public function testAnOrderThatKeepsEveryEpisodeInItsSeasonLeavesWatchHistoryAlone(): void
    {
        // Two episodes of one season change places, and each file keeps its own marks, as WatchMarkMoves says.
        $preview = $this->preview(
            [self::planned('1', 'A', 'A', 'B'), self::planned('2', 'B', 'B', 'A')],
            ['1' => ['9' => new WatchState(true, 1)]],
        );

        self::assertTrue($preview->canBeSet());
        self::assertFalse($preview->preservesWatchHistory());
    }

    public function testAnEpisodeThatChangesSeasonIsAReasonToPreserveWatchHistory(): void
    {
        // The episode the file of season 2 shows now is shown afterward by a file of season 1, and nobody watched either.
        $preview = $this->preview([self::planned('1', 'A', 'A', 'B', season: 1), self::planned('2', 'B', 'B', 'C', season: 2)]);

        self::assertSame(0, $preview->mixes());
        self::assertTrue($preview->preservesWatchHistory());
    }

    public function testAMixOrASecondLibraryIsAReasonToPreserveWatchHistory(): void
    {
        $mixed = $this->preview(
            [self::planned('1', 'A', 'A', 'B', origins: []), self::planned('2', 'B', 'B', 'B', origins: ['2', '1'])],
            ['1' => ['9' => new WatchState(true, 1)]],
        );
        $plan = new EpisodeOrderPlan(1, [self::show('900', '1'), self::show('901', '2')], 'tvdbDvd', [
            '900' => [self::planned('1', 'A', 'A', 'A')],
            '901' => [self::planned('5', 'A', 'A', 'A')],
        ]);
        $twoLibraries = new OrderPreview(1, 'Some Show', $plan->shows, 'tvdbDvd', '', $plan, null);

        self::assertSame(2, $mixed->mixes());
        self::assertTrue($mixed->preservesWatchHistory());
        self::assertTrue($twoLibraries->preservesWatchHistory());
        self::assertFalse((new OrderPreview(1, 'Some Show', [], null, 'Plex no longer holds this series.', null, null))->preservesWatchHistory(), 'Nothing is set, so nothing is saved.');
    }

    public function testAFileInAnotherLibraryMovesUntilTheRefresh(): void
    {
        $show = self::show('901', '2');
        $plan = new EpisodeOrderPlan(1, [self::show('900', '1'), $show], 'tvdbDvd', [
            '900' => [self::planned('1', 'A', 'A', 'B')],
            '901' => [self::planned('5', 'A', 'A', 'B'), self::planned('6', 'B', 'B', 'A', number: 7)],
        ]);
        $preview = new OrderPreview(1, 'Some Show', $plan->shows, 'tvdbDvd', '', $plan, new OrderMarks(['9' => 'Robin'], ['5' => ['9' => new WatchState(true, 1)], '1' => ['9' => new WatchState(true, 1)]], []));

        self::assertSame(['Moves to S01E07 until the refresh'], $preview->markNotes($preview->episodesOf($show)[0]));
        self::assertSame('', $preview->markNote($plan->of()[0]), 'The marks of the library the order is set through stay.');
        self::assertSame('1 moves until the refresh', $preview->markBadges()[0]['text']);
    }

    public function testAFileMatchedToNothingInAnotherLibraryHasMarksOfItsOwn(): void
    {
        $unmatched = new PlannedEpisode(new ServerEpisode('5', 1, 5, 'local://5', 'Episode 5'), null, new ServerEpisode('', 1, 5, 'plex://B', 'Home Port'), ['5']);
        $plan = new EpisodeOrderPlan(1, [self::show('900', '1'), self::show('901', '2')], 'tvdbDvd', ['900' => [], '901' => [$unmatched]]);
        $preview = new OrderPreview(1, 'Some Show', $plan->shows, 'tvdbDvd', '', $plan, new OrderMarks(['9' => 'Robin'], ['5' => ['9' => new WatchState(true, 1)]], []));

        self::assertSame('', $preview->markNote($unmatched));
        self::assertSame('No watch marks mix', $preview->markBadges()[0]['text']);
    }

    public function testAProblemOrNoChangeCannotBeSet(): void
    {
        self::assertFalse((new OrderPreview(1, 'Some Show', [], null, 'Plex no longer holds this series.', null, null))->canBeSet());
        $same = new EpisodeOrderPlan(1, [self::show('900', '1', 'tvdbDvd')], 'tvdbDvd', []);
        $preview = new OrderPreview(1, 'Some Show', $same->shows, 'tvdbDvd', '', $same, null);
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

    public function testUnreadAccountsAreNamed(): void
    {
        $preview = $this->preview([], [], [new UnreadWatchAccount('Alex', 'No access.')]);

        self::assertSame(['Alex'], $preview->unread());
        self::assertSame('Watch history not read', (new OrderPreview(1, '', $preview->shows, 'tvdbDvd', '', $preview->plan, null))->markBadges()[0]['text']);
    }

    /**
     * @param list<PlannedEpisode> $episodes
     * @param array<array-key, array<array-key, WatchState>> $states
     * @param list<UnreadWatchAccount> $unread
     */
    private function preview(array $episodes, array $states = [], array $unread = []): OrderPreview
    {
        $plan = new EpisodeOrderPlan(1, [self::show('900', '1')], 'tvdbDvd', ['900' => $episodes]);

        return new OrderPreview(1, 'Some Show', $plan->shows, 'tvdbDvd', '', $plan, new OrderMarks(['9' => 'Robin', '8' => 'Sam'], $states, $unread));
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
