<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DbClock;
use App\Tasks\Jobs\TaskJob;
use App\Web\Presenters\ActiveNowCards;
use PHPUnit\Framework\TestCase;

/**
 * Which runs Active Now shows a card for, and when that changes next.
 *
 * A run shows its card once it has existed for {@see ActiveNowCards::SHOW_AFTER_SECONDS}, so a
 * run that ends sooner never shows one, and a run that showed a card keeps it for
 * {@see ActiveNowCards::LEAVE_AFTER_SECONDS} after it ends, so the cards and the history under
 * them do not jump at every short run.
 */
final class ActiveNowCardsTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private const int NOW = 1_800_000_000;

    public function testARunYoungerThanTheDelayHasAHiddenCardThatShowsWhenTheDelayIsOver(): void
    {
        $cards = ActiveNowCards::of([$this->job(1, 'running', created: self::NOW - 2)], [], self::NOW);

        self::assertCount(1, $cards->cards);
        self::assertFalse($cards->cards[0]['shown']);
        self::assertSame(0, $cards->shownUnfinished());
        self::assertSame((ActiveNowCards::SHOW_AFTER_SECONDS - 2) * 1000, $cards->nextChangeMs);
    }

    public function testARunOlderThanTheDelayShowsItsCard(): void
    {
        $cards = ActiveNowCards::of([$this->job(1, 'queued', created: self::NOW - ActiveNowCards::SHOW_AFTER_SECONDS)], [], self::NOW);

        self::assertTrue($cards->cards[0]['shown']);
        self::assertSame(1, $cards->shownUnfinished());
        self::assertSame(0, $cards->nextChangeMs);
    }

    public function testARunThatEndedBeforeTheDelayNeverShowsACard(): void
    {
        $short = $this->job(1, 'completed', created: self::NOW - 3, finished: self::NOW - 1);

        $cards = ActiveNowCards::of([], [$short], self::NOW);

        self::assertSame([], $cards->cards);
        self::assertSame(0, $cards->nextChangeMs);
    }

    public function testARunThatShowedACardKeepsItForTheWaitAfterItEnds(): void
    {
        $ended = $this->job(1, 'completed', created: self::NOW - 30, finished: self::NOW - 4);

        $cards = ActiveNowCards::of([], [$ended], self::NOW);

        self::assertCount(1, $cards->cards);
        self::assertTrue($cards->cards[0]['shown']);
        self::assertSame(0, $cards->shownUnfinished());
        self::assertSame((ActiveNowCards::LEAVE_AFTER_SECONDS - 4) * 1000, $cards->nextChangeMs);
    }

    public function testAFinishedCardLeavesOnceTheWaitIsOver(): void
    {
        $ended = $this->job(1, 'failed', created: self::NOW - 60, finished: self::NOW - ActiveNowCards::LEAVE_AFTER_SECONDS);

        self::assertSame([], ActiveNowCards::of([], [$ended], self::NOW)->cards);
    }

    /** A finished card keeps its place among the running ones, newest first, so nothing moves when a run ends. */
    public function testCardsKeepTheirPlaceNewestFirstAndTheNextChangeIsTheSoonest(): void
    {
        $cards = ActiveNowCards::of(
            [$this->job(9, 'running', created: self::NOW - 1), $this->job(5, 'running', created: self::NOW - 100)],
            [$this->job(7, 'completed', created: self::NOW - 50, finished: self::NOW - 2)],
            self::NOW,
        );

        self::assertSame([9, 7, 5], array_map(static fn(array $card): int => $card['job']->id, $cards->cards));
        self::assertSame([false, true, true], array_column($cards->cards, 'shown'));
        self::assertSame(1, $cards->shownUnfinished());
        self::assertSame((ActiveNowCards::SHOW_AFTER_SECONDS - 1) * 1000, $cards->nextChangeMs);
    }

    /** A run whose start Tabularr cannot read shows its card at once, rather than never. */
    public function testARunWithNoReadableCreationTimeShowsItsCard(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 3, 'task_key' => 'abcd1234', 'status' => 'running']));

        self::assertTrue(ActiveNowCards::of([$job], [], self::NOW)->cards[0]['shown']);
    }

    /** Turned off, Active Now shows no card and waits for no change, whatever runs. */
    public function testTurnedOffItShowsNothing(): void
    {
        $cards = ActiveNowCards::of([$this->job(1, 'running', created: self::NOW - 600)], [], self::NOW, on: false);

        self::assertFalse($cards->on);
        self::assertSame([], $cards->cards);
        self::assertSame(0, $cards->nextChangeMs);
    }

    private function job(int $id, string $status, int $created, ?int $finished = null): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => $id,
            'task_key' => 'abcd1234',
            'status' => $status,
            'created_at' => DbClock::fromTimestamp($created),
            'started_at' => DbClock::fromTimestamp($created),
            'finished_at' => $finished === null ? null : DbClock::fromTimestamp($finished),
        ]));
    }

    /** The query of the runs that ended reads from the stored time the leave delay goes back to. */
    public function testTheRunsThatEndedAreReadFromTheLeaveDelayBack(): void
    {
        self::assertSame(DbClock::fromTimestamp(1_800_000_000 - ActiveNowCards::LEAVE_AFTER_SECONDS), ActiveNowCards::endedSince(1_800_000_000));
    }
}
