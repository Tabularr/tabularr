<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\MediaServer\EpisodeOrders\OrderOutcome;
use App\MediaServer\EpisodeOrders\OrderShown;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchRestoreAction;
use App\MediaServer\WatchHistory\WatchRestoreLine;
use App\MediaServer\WatchHistory\WatchRestoreReport;
use App\MediaServer\WatchHistory\WatchState;
use PHPUnit\Framework\TestCase;

/** The order a person asks for, what a show offers, and what became of the marks. */
final class OrderWishTest extends TestCase
{
    public function testAWishIsReadBackAsItWasWritten(): void
    {
        foreach (['order:tmdbGroup-62e393ec62f335005fc0a23c', 'library', 'best', 'pin', 'undo', 'now'] as $text) {
            self::assertSame($text, OrderWish::of($text)?->toString());
        }
        foreach (['', 'order', 'order:', 'library:x', 'now:x', 'nonsense'] as $text) {
            self::assertNull(OrderWish::of($text), $text);
        }
    }

    public function testAShowNamesItsOrdersAndItsLibrarys(): void
    {
        $show = self::show('', 'tvdbAiring');

        self::assertSame('The library\'s, TheTVDB (Aired)', $show->orderText(''));
        self::assertSame('The Movie Database (Intended Order)', $show->orderText('tmdbGroup-1'));
        self::assertSame('TheTVDB (Aired), the library\'s default', $show->orderNameFirst(''), 'A column that cuts it keeps the name.');
        self::assertSame('The Movie Database (Intended Order)', $show->orderNameFirst('tmdbGroup-1'));
        self::assertSame('The library\'s default', self::show('', '')->orderNameFirst(''));
        self::assertSame('TheTVDB (Aired)', $show->orderName(''), 'A strip that has a line under the name keeps the name alone.');
        self::assertTrue($show->namedByLibrary(''));
        self::assertSame('The Movie Database (Intended Order)', $show->orderName('tmdbGroup-1'));
        self::assertFalse($show->namedByLibrary('tmdbGroup-1'));
        self::assertSame('Library Default', self::show('', '')->orderName(''), 'As the New Order menu names it.');
        self::assertFalse(self::show('', '')->namedByLibrary(''), 'The name says it already.');
        self::assertSame('tvdbAiring', $show->effectiveOrderId());
        self::assertSame('tmdbGroup-1', $show->effectiveOrderId('tmdbGroup-1'));
        self::assertTrue($show->offers(''));
        self::assertTrue($show->offers('tmdbGroup-1'));
        self::assertFalse($show->offers('nonsense'));
        self::assertTrue($show->offersGroups());
        self::assertSame('5d9c0874705e7a001e6ddd35', $show->metadataId());
        self::assertSame('', self::show('', 'tmdbAiring', 'local://12')->metadataId());
        self::assertTrue(ServerShow::isTvdb('tvdbDvd'));
        self::assertTrue(ServerShow::isTvdb('aired'));
        self::assertFalse(ServerShow::isTvdb('tmdbAiring'));
    }

    public function testAnOutcomeNamesWhatWasPutBackAndWhatWasNot(): void
    {
        self::assertEquals(new OrderOutcome('', ''), OrderOutcome::of(null, false));
        self::assertEquals(new OrderOutcome('All as saved', 'good'), OrderOutcome::of(self::report([WatchRestoreAction::Same]), true));
        self::assertEquals(new OrderOutcome('2 marks put back', 'good'), OrderOutcome::of(self::report([WatchRestoreAction::Change, WatchRestoreAction::Change]), true));
        self::assertEquals(new OrderOutcome('1 mark moved', 'warning'), OrderOutcome::of(self::report([WatchRestoreAction::Change]), false));
        self::assertEquals(new OrderOutcome('1 mark put back, 1 mark not put back', 'warning'), OrderOutcome::of(self::report([WatchRestoreAction::Change, WatchRestoreAction::PlayedSince]), true));
        $shown = OrderOutcome::of(self::report([WatchRestoreAction::Change, WatchRestoreAction::Change]), true)->withShown(new OrderShown('Plex', ['S01E11 Secrets and Lies']));
        self::assertSame(["2 marks put back. Plex's list of this order puts 1 file at another episode or leaves it out: S01E11 Secrets and Lies", 'good', '2 marks put back'], [$shown->text, $shown->kind, $shown->marks], 'What the list of the order gives a file is no warning.');
        $unread = self::report([WatchRestoreAction::Same]);
        $unread->addUnread(new UnreadWatchAccount('Morgan', 'Gone.', '4', true));
        self::assertEquals(new OrderOutcome('Morgan could not be read', 'warning', false), OrderOutcome::of($unread, true));
    }

    /** @param list<WatchRestoreAction> $actions */
    private static function report(array $actions): WatchRestoreReport
    {
        $report = new WatchRestoreReport();
        foreach ($actions as $action) {
            $report->add(new WatchRestoreLine('1', 'Robin', 'S01E01', new WatchState(), new WatchState(), $action));
        }

        return $report;
    }

    private static function show(string $order, string $library, string $guid = 'plex://show/5d9c0874705e7a001e6ddd35'): ServerShow
    {
        return new ServerShow('900', $guid, 'Some Show', 2019, '1', 'Anime', $order, [new ShowOrder('tvdbAiring', 'TheTVDB (Aired)'), new ShowOrder('tmdbGroup-1', 'The Movie Database (Intended Order)')], $library, null, 4);
    }
}
