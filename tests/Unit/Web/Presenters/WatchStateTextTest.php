<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MediaServer\WatchHistory\WatchRestoreAction;
use App\MediaServer\WatchHistory\WatchRestoreLine;
use App\MediaServer\WatchHistory\WatchState;
use App\Web\Presenters\WatchStateText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The words of a watch state and of what a restore does with it. */
final class WatchStateTextTest extends TestCase
{
    /** @return iterable<string, array{WatchState|null, string}> */
    public static function states(): iterable
    {
        yield 'none' => [null, 'Not found'];
        yield 'empty' => [new WatchState(), 'Unwatched'];
        yield 'watched' => [new WatchState(true, 1), 'Watched'];
        yield 'watched, no count' => [new WatchState(true), 'Watched'];
        yield 'several times' => [new WatchState(true, 3), 'Watched 3 times'];
        yield 'played, not watched' => [new WatchState(false, 4), 'Played 4 times'];
        yield 'once' => [new WatchState(false, 1), 'Played once'];
        yield 'position' => [new WatchState(positionMs: 1_300_000), 'Stopped at 21:40'];
        yield 'a long position' => [new WatchState(true, 1, null, 3_725_000), 'Watched, Stopped at 1:02:05'];
        yield 'a position that is none' => [new WatchState(positionMs: 59_000), 'Unwatched'];
        yield 'rating' => [new WatchState(rating: 8.0), 'Rated 8 of 10'];
        yield 'half a star' => [new WatchState(true, 1, null, 0, 7.5), 'Watched, Rated 7.5 of 10'];
    }

    #[DataProvider('states')]
    public function testAStateInWords(?WatchState $state, string $expected): void
    {
        self::assertSame($expected, WatchStateText::of($state));
    }

    /** @return iterable<string, array{WatchState, WatchState|null, WatchRestoreAction|null, string, string}> */
    public static function lines(): iterable
    {
        yield 'watched' => [new WatchState(true, 1), new WatchState(), WatchRestoreAction::Change, '', 'Mark as watched'];
        yield 'watched twice' => [new WatchState(true, 2), new WatchState(), WatchRestoreAction::Change, '', 'Mark as watched, set the count to 2'];
        yield 'a higher count' => [new WatchState(true, 3), new WatchState(true, 1), WatchRestoreAction::Change, '', 'Set the count to 3'];
        yield 'a position' => [new WatchState(positionMs: 90_000), new WatchState(), WatchRestoreAction::Change, '', 'Set the position'];
        yield 'a rating' => [new WatchState(rating: 3.0), new WatchState(), WatchRestoreAction::Change, '', 'Set the rating'];
        yield 'cleared' => [new WatchState(), new WatchState(true, 2, 5, 0, 8.0), WatchRestoreAction::Change, '', 'Mark as unwatched, clear the rating'];
        yield 'a position cleared' => [new WatchState(), new WatchState(positionMs: 90_000), WatchRestoreAction::Change, '', 'Clear the position'];
        yield 'a mark taken away, its count kept' => [new WatchState(false, 1), new WatchState(true, 1), WatchRestoreAction::Change, '', 'Mark as unwatched'];
        yield 'a count taken away' => [new WatchState(), new WatchState(false, 3), WatchRestoreAction::Change, '', 'Clear the count'];
        yield 'a mark taken away and a count left' => [new WatchState(false, 1), new WatchState(true, 3), WatchRestoreAction::Change, '', 'Mark as unwatched, set the count to 1'];
        yield 'since' => [new WatchState(), new WatchState(true, 1), WatchRestoreAction::PlayedSince, '', 'Left alone, played since the save'];
        yield 'more' => [new WatchState(true, 1), new WatchState(true, 2), WatchRestoreAction::AlreadyMore, '', 'Left alone, already more'];
        yield 'outside' => [new WatchState(), new WatchState(true, 1), WatchRestoreAction::OutsideTheSave, '', 'Left alone, a library the save does not hold shares it'];
        yield 'same' => [new WatchState(true, 1), new WatchState(true, 1), WatchRestoreAction::Same, '', 'Already so'];
        yield 'missing' => [new WatchState(true, 1), null, null, 'The file is not on the server.', 'Left out. The file is not on the server.'];
        yield 'failed' => [new WatchState(true, 1), new WatchState(), WatchRestoreAction::Change, 'The server did not keep it.', 'The server did not keep it.'];
    }

    /** A restore that only adds leaves a rating the save has none of, and says nothing of it. */
    public function testALineSaysWhatTheRunDoesAndNotHowTheSaveDiffers(): void
    {
        $line = new WatchRestoreLine('1', 'Robin', 'Some Show', new WatchState(true, 2), new WatchState(true, 1, rating: 6.0), WatchRestoreAction::Change, '', new WatchState(true, 2, rating: 6.0));

        self::assertSame('Set the count to 2', WatchStateText::happens(WatchRestoreLine::fromArray($line->toArray())));
    }

    #[DataProvider('lines')]
    public function testWhatARestoreDoes(WatchState $saved, ?WatchState $now, ?WatchRestoreAction $action, string $problem, string $expected): void
    {
        self::assertSame($expected, WatchStateText::happens(new WatchRestoreLine('1', 'Robin', 'Some Show', $saved, $now, $action, $problem)));
    }
}
