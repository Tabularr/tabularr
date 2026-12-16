<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Tasks\Jobs\TaskJob;
use App\Web\Presenters\ActiveNowCards;
use PHPUnit\Framework\TestCase;

/**
 * Which runs Active Now shows a card for, in which order, and when that changes next.
 *
 * A run shows its card once it has existed for {@see ActiveNowCards::SHOW_AFTER_SECONDS}, so a
 * run that ends sooner never shows one, and a run that showed a card keeps it for
 * {@see ActiveNowCards::LEAVE_AFTER_SECONDS} after it ends, so the cards and the history under
 * them do not jump at every short run. The cards go oldest first, so a new card is added at the end
 * and the cards after one that leaves move left.
 */
final class ActiveNowCardsTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private const int NOW = 1_800_000_000;

    /** The decision of 2026-12-05: a card shows after 2 seconds and stays 3 seconds after its run ends. */
    public function testACardShowsAfterTwoSecondsAndStaysThreeSecondsAfterItsRunEnds(): void
    {
        self::assertSame(2, ActiveNowCards::SHOW_AFTER_SECONDS);
        self::assertSame(3, ActiveNowCards::LEAVE_AFTER_SECONDS);
    }

    public function testARunYoungerThanTheDelayHasAHiddenCardThatShowsWhenTheDelayIsOver(): void
    {
        $cards = ActiveNowCards::of([$this->job(1, 'running', created: self::NOW - 1)], [], self::NOW);

        self::assertCount(1, $cards->cards);
        self::assertFalse($cards->cards[0]['shown']);
        self::assertSame(0, $cards->shownUnfinished());
        self::assertSame((ActiveNowCards::SHOW_AFTER_SECONDS - 1) * 1000, $cards->nextChangeMs);
    }

    /**
     * The stored times are whole seconds, the creation time and the time the page reads alike, so a
     * run created late in one second and read early in a later one looks almost a second older than
     * it is. Every pair of real times a tenth of a second apart shows a card only for a run that has
     * existed for at least a second.
     */
    public function testARunNeverShowsACardBeforeItHasExistedForASecond(): void
    {
        $youngest = PHP_FLOAT_MAX;
        for ($createdTenths = 0; $createdTenths < 10; $createdTenths++) {
            $created = self::NOW + $createdTenths / 10;
            for ($ageTenths = 0; $ageTenths <= 10 * (ActiveNowCards::SHOW_AFTER_SECONDS + 1); $ageTenths++) {
                $now = $created + $ageTenths / 10;
                $cards = ActiveNowCards::of([$this->job(1, 'running', created: (int) floor($created))], [], (int) floor($now));
                if ($cards->cards[0]['shown']) {
                    $youngest = min($youngest, $now - $created);
                }
            }
        }

        self::assertGreaterThanOrEqual(1.0, round($youngest, 6), 'the youngest run that showed a card');
        self::assertLessThan(ActiveNowCards::SHOW_AFTER_SECONDS + 0.05, $youngest, 'and a run shows its card within the wait');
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
        $short = $this->job(1, 'completed', created: self::NOW - 2, finished: self::NOW - 1);

        $cards = ActiveNowCards::of([], [$short], self::NOW);

        self::assertSame([], $cards->cards);
        self::assertSame(0, $cards->nextChangeMs);
    }

    public function testARunThatShowedACardKeepsItForTheWaitAfterItEnds(): void
    {
        $ended = $this->job(1, 'completed', created: self::NOW - 30, finished: self::NOW - 2);

        $cards = ActiveNowCards::of([], [$ended], self::NOW);

        self::assertCount(1, $cards->cards);
        self::assertTrue($cards->cards[0]['shown']);
        self::assertSame(0, $cards->shownUnfinished());
        self::assertSame((ActiveNowCards::LEAVE_AFTER_SECONDS - 2) * 1000, $cards->nextChangeMs);
    }

    public function testAFinishedCardLeavesOnceTheWaitIsOver(): void
    {
        $ended = $this->job(1, 'failed', created: self::NOW - 60, finished: self::NOW - ActiveNowCards::LEAVE_AFTER_SECONDS);

        self::assertSame([], ActiveNowCards::of([], [$ended], self::NOW)->cards);
    }

    /**
     * The cards go oldest first, so the run that has existed longest has the first place, a new
     * run's card is added at the end, and a finished card stays where it was until it leaves, and
     * the next change is the soonest.
     */
    public function testTheCardsGoOldestFirstAndTheNextChangeIsTheSoonest(): void
    {
        $cards = ActiveNowCards::of(
            [$this->job(9, 'running', created: self::NOW - 1), $this->job(5, 'running', created: self::NOW - 100)],
            [$this->job(7, 'completed', created: self::NOW - 50, finished: self::NOW - 2)],
            self::NOW,
        );

        self::assertSame([5, 7, 9], array_map(static fn(array $card): int => $card['job']->id, $cards->cards));
        self::assertSame([true, true, false], array_column($cards->cards, 'shown'));
        self::assertSame(1, $cards->shownUnfinished());
        self::assertSame(1000, $cards->nextChangeMs);
    }

    /** When a card leaves, the cards after it move left, and a new run's card joins at the end. */
    public function testWhenACardLeavesTheCardsAfterItMoveLeftAndANewCardJoinsAtTheEnd(): void
    {
        $first = $this->job(3, 'running', created: self::NOW - 60);
        $leaving = $this->job(4, 'completed', created: self::NOW - 40, finished: self::NOW - ActiveNowCards::LEAVE_AFTER_SECONDS);
        $third = $this->job(6, 'running', created: self::NOW - 20);
        $new = $this->job(8, 'queued', created: self::NOW - ActiveNowCards::SHOW_AFTER_SECONDS);

        $cards = ActiveNowCards::of([$new, $third, $first], [$leaving], self::NOW);

        self::assertSame([3, 6, 8], array_map(static fn(array $card): int => $card['job']->id, $cards->cards));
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

    /**
     * The owner's rule of 2026-12-16: a run that waits for a start time set on it, such as a
     * schedule queued for 12:55 AM, is not supposed to run yet, so it has no card and is not
     * counted until that time, when its card shows by itself.
     */
    public function testARunThatWaitsForItsStartTimeHasNoCardAndIsNotCountedUntilThatTime(): void
    {
        $waiting = $this->job(1, 'queued', created: self::NOW - 3600, notBefore: self::NOW + 600);

        $cards = ActiveNowCards::of([$waiting], [], self::NOW);

        self::assertCount(1, $cards->cards, 'Its card is drawn, hidden, so its events find it.');
        self::assertFalse($cards->cards[0]['shown']);
        self::assertTrue($cards->cards[0]['waitsForStart']);
        self::assertSame(0, $cards->shownUnfinished(), 'Active Now does not count it.');
        self::assertFalse($cards->anyShown(), 'Active Now shows nothing for it.');
        self::assertSame(600_000, $cards->nextChangeMs, 'The region is read again when the run starts.');

        $atItsStart = ActiveNowCards::of([$waiting], [], self::NOW + 600);
        self::assertTrue($atItsStart->cards[0]['shown'], 'Its card shows when its start time comes.');
        self::assertFalse($atItsStart->cards[0]['waitsForStart']);
        self::assertSame(1, $atItsStart->shownUnfinished());
    }

    /** A run that waits only for a concurrency limit or another run is really waiting to run, so it keeps its card. */
    public function testARunThatWaitsForAConcurrencyLimitKeepsItsCard(): void
    {
        $cards = ActiveNowCards::of([
            $this->job(1, 'running', created: self::NOW - 60),
            $this->job(2, 'queued', created: self::NOW - 30),
        ], [], self::NOW);

        self::assertSame([true, true], array_column($cards->cards, 'shown'));
        self::assertSame(2, $cards->shownUnfinished());
    }

    /** A start time the clock left farther ahead than any launch waits is started by the queue at once, so it shows as any run does. */
    public function testAStartTimeFartherAheadThanAnyLaunchWaitsShowsItsCard(): void
    {
        $cards = ActiveNowCards::of([$this->job(1, 'queued', created: self::NOW - 30, notBefore: self::NOW + SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS + 60)], [], self::NOW);

        self::assertTrue($cards->cards[0]['shown']);
        self::assertSame(1, $cards->shownUnfinished());
    }

    /** A run brought forward to now, such as one that writes "Starts now, because ...", shows its card at once. */
    public function testARunBroughtForwardToNowShowsItsCardAtOnce(): void
    {
        $cards = ActiveNowCards::of([$this->job(1, 'queued', created: self::NOW - 3600, notBefore: self::NOW)], [], self::NOW);

        self::assertTrue($cards->cards[0]['shown']);
        self::assertSame(1, $cards->shownUnfinished());
    }

    private function job(int $id, string $status, int $created, ?int $finished = null, ?int $notBefore = null): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => $id,
            'task_key' => 'abcd1234',
            'status' => $status,
            'not_before' => $notBefore === null ? null : DbClock::fromTimestamp($notBefore),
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
