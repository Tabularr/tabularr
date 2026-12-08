<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\OrderFollowUps;
use App\MediaServer\EpisodeOrders\OrderRequest;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use Tests\Support\EpisodeOrderDatabaseTest;

/**
 * OWNER-SET-ORDER-NO-WAIT: a series whose new order the server had not shown yet when the run read it
 * right after the change is read again by Finish Media Server Reads at the owed reads' times. A file
 * the server shows as its list of the order gives it leaves the wait, and only a file the server
 * still shows otherwise after the last read is reported, as a warning.
 */
final class OrderFollowUpsTest extends EpisodeOrderDatabaseTest
{
    /** @var list<list<string>> the folders each follow-up read had the app read again */
    private array $synced = [];

    public function testAServerThatShowsTheOrderByTheNextReadEndsTheWaitWithNoWarning(): void
    {
        $this->setLagging();
        $this->orders->catchUp();

        self::assertSame(1, $this->service()->run());

        self::assertSame(0, $this->owed(), 'Nothing waits any more.');
        $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        self::assertSame(['', ''], [$change?->outcome, $change?->outcomeKind]);
        self::assertSame([['/tv/Some Show']], $this->synced, 'The app reads what the server shows, so the card follows.');
    }

    public function testAFileTheServerStillShowsOtherwiseAfterTheLastReadIsAWarningThatNamesIt(): void
    {
        $this->setLagging();

        foreach ([1, 2] as $read) {
            self::assertSame(1, $this->service()->run());
            self::assertSame(1, $this->owed(), 'The files still wait after read ' . $read . '.');
            self::assertSame(
                '3 files wait for Plex to show them in the new order, and Tabularr reads the series again after 1, 5, and 15 minutes',
                $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue()?->outcome,
            );
            $this->due();
        }
        self::assertSame(1, $this->service()->run());

        self::assertSame(0, $this->owed());
        $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        self::assertNotNull($change);
        self::assertSame('Plex still shows 3 files otherwise than its list of the order gives them: S01E02 Two, S02E01 Three, and S02E02 Four', $change->outcome);
        self::assertSame('warning', $change->outcomeKind);
    }

    public function testNothingIsReadBeforeItsTime(): void
    {
        $this->setLagging(due: false);

        self::assertSame(0, $this->service()->run(), 'The first read falls due a minute after the change.');
        self::assertSame(1, $this->owed());
    }

    /** Sets the order on a server that has not moved the episodes when the run reads them, and makes its first read due. */
    private function setLagging(bool $due = true): void
    {
        $this->orders->lags = true;
        $ran = $this->runner()->run($this->connection(), new OrderRequest([1 => self::wish('order:tvdbDvd')], false, false), static function (): void {}, static fn(): bool => false);
        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(1, $this->owed());
        if ($due) {
            $this->due();
        }
    }

    private function due(): void
    {
        $this->exec("UPDATE runtime.mediaserver_order_follow_ups SET next_read_at = '2000-01-01 00:00:00'");
    }

    private function owed(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_follow_ups');
    }

    private function service(): OrderFollowUps
    {
        $sync = self::createStub(MediaServerSync::class);
        $sync->method('syncScopedForPaths')->willReturnCallback(function (mixed $service, array $paths, MediaServerSyncRequest $request): array {
            $this->synced[] = $request->pendingTitlePaths['plex-1'] ?? [];

            return [];
        });

        return new OrderFollowUps(
            parent::followUps(),
            $this->orderServers(),
            $this->targets(),
            $this->planner(),
            $this->changes(),
            $this->connectionRows(),
            $sync,
            new ResultHandler($this->logger),
        );
    }

    private static function wish(string $text): OrderWish
    {
        $wish = OrderWish::of($text);
        self::assertNotNull($wish);

        return $wish;
    }
}
