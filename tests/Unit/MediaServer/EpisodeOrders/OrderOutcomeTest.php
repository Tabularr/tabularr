<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\MediaServer\EpisodeOrders\OrderOutcome;
use App\MediaServer\EpisodeOrders\OrderShown;
use App\MediaServer\EpisodeOrders\OrderWaitingFile;
use App\MediaServer\EpisodeOrders\ServerEpisode;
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

        $owed = OrderOutcome::of($refused, true);
        $left = OrderOutcome::of($playedSince, true);

        self::assertSame(['1 mark not put back', OrderOutcome::WARNING, false], [$owed->text, $owed->kind, $owed->settled]);
        self::assertSame(['1 mark not put back', OrderOutcome::WARNING, true], [$left->text, $left->kind, $left->settled]);
        self::assertTrue(OrderOutcome::of($refused, false)->settled, 'A comparison alone owes nothing.');
    }

    /**
     * Once a read soon after the change finds the server showing every file that waited, the outcome
     * says nothing of the wait, and keeps the rest, a warning added later included.
     */
    public function testTheOutcomeOnceTheServerShowsEveryFileNamesNoWait(): void
    {
        $waiting = [new OrderWaitingFile('5101', new ServerEpisode('', 1, 2, 'plex://b', 'Two'), 'S01E02 Two')];
        $outcome = new OrderOutcome('All as saved', OrderOutcome::GOOD)->withShown(new OrderShown('Plex', ['S06E06 One'], $waiting));
        self::assertStringContainsString('Plex is still applying the new order', $outcome->text);

        $shown = $outcome->withWarning('Tabularr could not empty the .plexmatch file it wrote for the series')->shownAtLast();

        self::assertSame([], $shown->waiting);
        self::assertStringNotContainsString('still applying', $shown->text . $shown->briefText . $shown->logText());
        self::assertStringContainsString("Plex's list of this order puts 1 file at another episode", $shown->text);
        self::assertStringContainsString('.plexmatch file', $shown->text, 'A warning added after the read stays.');
        self::assertSame(OrderOutcome::WARNING, $shown->kind);
        self::assertSame($shown, $shown->shownAtLast(), 'An outcome with no wait stays as it is.');
    }
}
