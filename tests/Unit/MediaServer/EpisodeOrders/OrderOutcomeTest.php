<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\MediaServer\EpisodeOrders\OrderOutcome;
use App\MediaServer\WatchHistory\WatchRestoreAction;
use App\MediaServer\WatchHistory\WatchRestoreLine;
use App\MediaServer\WatchHistory\WatchRestoreReport;
use App\MediaServer\WatchHistory\WatchState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** What Set Order says of a series' marks, and whether any is still owed to the server. */
#[CoversClass(OrderOutcome::class)]
final class OrderOutcomeTest extends TestCase
{
    /**
     * A mark the server refused to take is still where the order change left it, so the save stays
     * owed and Restore Watch History After Renames puts it back, while a mark played since the save
     * is left alone on purpose and owes nothing.
     */
    public function testAMarkTheServerRefusedIsStillOwed(): void
    {
        $refused = new WatchRestoreReport();
        $refused->add(new WatchRestoreLine('1', 'Robin', 'S01E01', new WatchState(true, 1), new WatchState(), WatchRestoreAction::Change, 'Plex answered 500.'));
        $playedSince = new WatchRestoreReport();
        $playedSince->add(new WatchRestoreLine('1', 'Robin', 'S01E01', new WatchState(true, 1), new WatchState(true, 2), WatchRestoreAction::PlayedSince));

        $owed = OrderOutcome::of(0, $refused, true);
        $left = OrderOutcome::of(0, $playedSince, true);

        self::assertSame(['1 mark not put back', OrderOutcome::WARNING, false], [$owed->text, $owed->kind, $owed->settled]);
        self::assertSame(['1 mark not put back', OrderOutcome::WARNING, true], [$left->text, $left->kind, $left->settled]);
        self::assertTrue(OrderOutcome::of(0, $refused, false)->settled, 'A comparison alone owes nothing.');
    }
}
