<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\WatchHistory;

use App\MediaServer\WatchHistory\WatchRestoreAction;
use App\MediaServer\WatchHistory\WatchRestoreDecision;
use App\MediaServer\WatchHistory\WatchState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a restore writes for one item, when it adds and when it is exact. */
final class WatchRestoreDecisionTest extends TestCase
{
    private const int SAVED_AT = 1_000_000;

    /** @return array<string, array{WatchState, WatchState, bool, WatchRestoreAction, WatchState|null}> */
    public static function cases(): array
    {
        $once = new WatchState(true, 1, 500);
        $twice = new WatchState(true, 2, 500);
        $none = new WatchState();
        $stopped = new WatchState(positionMs: 300_000);

        return [
            'a lost mark comes back'                     => [$once, $none, false, WatchRestoreAction::Change, $once],
            'what is so is left alone'                   => [$once, new WatchState(true, 1, 900), false, WatchRestoreAction::Same, null],
            'a count goes up'                            => [$twice, $once, false, WatchRestoreAction::Change, $twice],
            'a higher count stays'                       => [$once, $twice, false, WatchRestoreAction::AlreadyMore, null],
            'a higher count goes down when exact'        => [$once, $twice, true, WatchRestoreAction::Change, $once],
            'a mark the save lacks stays'                => [$none, $once, false, WatchRestoreAction::AlreadyMore, null],
            'a mark the save lacks goes when exact'      => [$none, $once, true, WatchRestoreAction::Change, $none],
            'a lost position comes back'                 => [$stopped, $none, false, WatchRestoreAction::Change, $stopped],
            'a position moved on since is left alone'    => [$stopped, new WatchState(positionMs: 900_000), false, WatchRestoreAction::AlreadyMore, null],
            'a position that rounds differently is same' => [$stopped, new WatchState(positionMs: 299_000), false, WatchRestoreAction::Same, null],
            'a position no server keeps is none'         => [new WatchState(positionMs: 20_000), $none, true, WatchRestoreAction::Same, null],
            'a short position is not taken away by a rating' => [new WatchState(true, 1, 500, 0, 8.0), new WatchState(true, 1, 500, 30_000), false, WatchRestoreAction::Change, new WatchState(true, 1, 500, 30_000, 8.0)],
            'an empty rating is filled'                  => [new WatchState(rating: 8.0), $none, false, WatchRestoreAction::Change, new WatchState(rating: 8.0)],
            'a rating given since stays'                 => [new WatchState(rating: 8.0), new WatchState(rating: 6.0), false, WatchRestoreAction::AlreadyMore, null],
            'a play after the save stays, exact too'     => [$none, new WatchState(true, 1, self::SAVED_AT + 1), true, WatchRestoreAction::PlayedSince, null],
            'a play after the save keeps its position'   => [$once, new WatchState(positionMs: 300_000, lastPlayedAt: self::SAVED_AT + 1), false, WatchRestoreAction::PlayedSince, null],
        ];
    }

    #[DataProvider('cases')]
    public function testDecides(WatchState $saved, WatchState $now, bool $exact, WatchRestoreAction $action, ?WatchState $want): void
    {
        $decision = WatchRestoreDecision::of($saved, $now, self::SAVED_AT, $exact);

        self::assertSame($action, $decision->action);
        self::assertEquals($want ?? $now, $decision->want);
    }

    public function testARatingGivenAfterTheSaveStaysAndOneTheAppWroteDoesNot(): void
    {
        $saved = new WatchState(true, 1, 500, rating: 8.0);
        $now = new WatchState(true, 2, 500, rating: 6.0, ratedAt: self::SAVED_AT + 1);

        self::assertEquals(new WatchState(true, 1, 500, rating: 6.0), WatchRestoreDecision::of($saved, $now, self::SAVED_AT, true)->want);
        self::assertSame(8.0, WatchRestoreDecision::of($saved, $now, self::SAVED_AT, true, ownRating: true)->want->rating);
        self::assertSame(8.0, WatchRestoreDecision::of($saved, new WatchState(true, 1, 500, rating: 6.0, ratedAt: self::SAVED_AT - 1), self::SAVED_AT, true)->want->rating);
    }

    public function testAPlayTheAppWroteIsNoPlaySince(): void
    {
        $now = new WatchState(true, 1, self::SAVED_AT + 1);

        self::assertSame(WatchRestoreAction::Change, WatchRestoreDecision::of(new WatchState(true, 3, 500), $now, self::SAVED_AT, false, ownPlay: true)->action);
    }

    public function testWhatTakesSomethingAway(): void
    {
        $now = new WatchState(true, 2, 500, 300_000, 8.0);

        self::assertTrue(WatchRestoreDecision::takesAway($now, new WatchState(true, 1, 500, 300_000, 8.0)));
        self::assertTrue(WatchRestoreDecision::takesAway($now, new WatchState(false, 2, 500, 300_000, 8.0)));
        self::assertTrue(WatchRestoreDecision::takesAway($now, new WatchState(true, 2, 500, 0, 8.0)));
        self::assertTrue(WatchRestoreDecision::takesAway($now, new WatchState(true, 2, 500, 300_000)));
        self::assertTrue(WatchRestoreDecision::takesAway($now, new WatchState(true, 2, 500, 100_000, 8.0)), 'An earlier position lowers.');
        self::assertTrue(WatchRestoreDecision::takesAway($now, new WatchState(true, 2, 500, 300_000, 2.0)), 'A lower rating lowers.');
        self::assertFalse(WatchRestoreDecision::takesAway($now, new WatchState(true, 3, 500, 400_000, 9.0)));
    }

    public function testADateThatKeepsIsTheSavedOneWhereTheSaveHasMore(): void
    {
        self::assertSame(500, WatchRestoreDecision::of(new WatchState(true, 2, 500), new WatchState(true, 1, 400), self::SAVED_AT, false)->want->lastPlayedAt);
    }
}
