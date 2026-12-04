<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\MediaServerShowOrders;
use App\MediaServer\EpisodeOrders\OrderMarkReader;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\WatchHistory\MediaServerWatchHistories;
use App\MediaServer\WatchHistory\WatchAccount;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\FakeWatchHistory;
use Tests\Support\Logging\SpyLogger;

/**
 * The watch accounts the Set Episode Order in Plex dialog reads, which Plex lists through plex.tv in
 * about a second. They are kept for a short time, so the requests of one open share one listing, and
 * listed again when that time is over, when the dialog opens, or when a person reads a series again.
 */
final class OrderMarkReaderTest extends TestCase
{
    private FakeWatchHistory $history;

    private SettableMonotonicClock $clock;

    private OrderMarkReader $reader;

    protected function setUp(): void
    {
        $this->history = new FakeWatchHistory();
        $this->clock = new SettableMonotonicClock();
        $this->reader = new OrderMarkReader(new MediaServerWatchHistories(['plex' => $this->history]), new ResultHandler(new SpyLogger()), $this->clock);
    }

    public function testTheAccountsAreListedOnceWhileTheListIsYoung(): void
    {
        self::assertSame(['Robin', 'Sam'], $this->names($this->server()));
        $this->clock->advance(SettingsRegistry::SET_EPISODE_ORDER_ACCOUNTS_SECONDS - 1);
        self::assertSame(['Robin', 'Sam'], $this->names($this->server()));

        self::assertSame(['accounts'], $this->history->reads);
    }

    public function testAnAccountThatCameIsSeenOnceTheListIsOld(): void
    {
        $this->names($this->server());
        $this->history->names['3'] = 'Kim';
        $this->clock->advance(SettingsRegistry::SET_EPISODE_ORDER_ACCOUNTS_SECONDS);

        self::assertSame(['Robin', 'Sam', 'Kim'], $this->names($this->server()));
        self::assertSame(['accounts', 'accounts'], $this->history->reads);
    }

    public function testAFreshListingSeesAnAccountThatWentAndIsKeptForTheNextRequests(): void
    {
        $this->names($this->server());
        unset($this->history->names['2']);

        self::assertSame(['Robin'], $this->names($this->server(), fresh: true));
        self::assertSame(['Robin'], $this->names($this->server()));
        self::assertSame(['accounts', 'accounts'], $this->history->reads);
    }

    public function testAReadAgainListsTheAccountsAgain(): void
    {
        $this->names($this->server());
        $this->reader->forgetAccounts($this->server()->connection);
        $this->names($this->server());

        self::assertSame(['accounts', 'accounts'], $this->history->reads);
    }

    public function testAListingThatFailedIsNotKept(): void
    {
        $this->history->away = true;
        self::assertTrue($this->reader->accounts($this->server())->isFailure());
        $this->history->away = false;

        self::assertSame(['Robin', 'Sam'], $this->names($this->server()));
        self::assertSame(['accounts', 'accounts'], $this->history->reads);
    }

    public function testAnotherAddressOrKeyOfTheConnectionListsTheAccountsAgain(): void
    {
        $this->names($this->server());
        $this->names($this->server(baseUrl: 'http://10.0.0.9:32400'));
        $this->names($this->server(baseUrl: 'http://10.0.0.9:32400', key: 'new-token'));

        self::assertSame(['accounts', 'accounts', 'accounts'], $this->history->reads);
    }

    /** @return list<string> */
    private function names(OrderServer $server, bool $fresh = false): array
    {
        $accounts = $this->reader->accounts($server, $fresh);
        self::assertTrue($accounts->isSuccess(), $accounts->getMessage());

        return array_map(static fn(WatchAccount $account): string => $account->name, $accounts->getValue()->accounts);
    }

    private function server(string $baseUrl = 'http://127.0.0.1:32400', string $key = 'owner-token'): OrderServer
    {
        $connection = new Connection('plex-1', 'Plex', 'plex', true, '127.0.0.1', 32400, false, '', $key, '');

        return new OrderServer(self::createStub(MediaServerShowOrders::class), $connection, $baseUrl);
    }
}
