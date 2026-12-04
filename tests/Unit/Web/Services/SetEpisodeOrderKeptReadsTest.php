<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\Web\Presenters\OrderPreview;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\SetEpisodeOrderPreview;
use Tests\Support\EpisodeOrderDatabaseTest;

/**
 * The Set Episode Order in Plex dialog keeps what it read of a series in runtime.db. A later open
 * draws the series from the kept read and asks Plex for nothing but the fingerprints of the shown
 * page and the accounts, and reads a series again only when Plex's answer about it changed, another
 * server answers at the address, an account came or went, or a person asked to read it again. The
 * accounts are listed anew at each open and kept for a short time, so the requests of one open share
 * one list.
 */
final class SetEpisodeOrderKeptReadsTest extends EpisodeOrderDatabaseTest
{
    public function testAFirstOpenReadsPlexAndKeepsWhatItRead(): void
    {
        $preview = $this->read('order:tvdbDvd');

        self::assertSame(['shows', 'inOrder 900 tvdbDvd', 'episodes 900'], $this->orders->reads);
        self::assertSame(['accounts', 'readSeries 1', 'readSeries 2'], $this->server->reads);
        self::assertFalse($preview->kept);
        self::assertNotNull($preview->readAt);
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'));
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_listings'));
    }

    public function testALaterOpenAsksNothingButTheFingerprintsAndTheAccountsWhileTheKeptReadHolds(): void
    {
        $first = $this->read('order:tvdbDvd');
        $this->forgetReads();

        $this->open();
        self::assertSame([], $this->service()->check($this->plex(), [1])->getValue());
        $again = $this->read('order:tvdbDvd');

        self::assertSame(['fingerprints 900'], $this->orders->reads, 'One request answers the page, and nothing reads the shows, episodes, or the metadata service.');
        self::assertSame(['accounts'], $this->server->reads, 'The open lists the accounts, the check uses that list, and no account\'s marks are read.');
        self::assertTrue($again->kept);
        self::assertSame($first->readAt, $again->readAt);
        self::assertEquals($first->plan, $again->plan, 'The kept read draws the same plan.');
        self::assertEquals($first->badges(), $again->badges());
    }

    public function testASeriesThatChangedInPlexIsReadAgain(): void
    {
        $this->read('order:tvdbDvd');
        $this->orders->refreshedAt++;
        $this->forgetReads();

        self::assertSame([1], $this->service()->check($this->plex(), [1])->getValue());
        $again = $this->read('order:tvdbDvd');

        self::assertSame(['fingerprints 900', 'shows', 'inOrder 900 tvdbDvd', 'episodes 900'], $this->orders->reads);
        self::assertFalse($again->kept);
    }

    public function testASeriesThatGainedAShowInAnotherLibraryIsReadAgain(): void
    {
        $this->read('order:tvdbDvd');
        $this->orders->items['901'] = '2';
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (1, 2, 'plex', '901', '" . $this->orders->guid . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->forgetReads();

        self::assertSame([1], $this->service()->check($this->plex(), [1])->getValue(), 'The kept read holds one library, and the series is now in two.');
        $again = $this->read('order:tvdbDvd');

        self::assertFalse($again->kept);
        self::assertContains('shows', $this->orders->reads);
    }

    public function testASeriesThatLostAShowThatPlexStillHoldsIsReadAgain(): void
    {
        $this->orders->items['901'] = '2';
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (1, 2, 'plex', '901', '" . $this->orders->guid . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->read('order:tvdbDvd');
        $this->exec("DELETE FROM mediaserver_titles WHERE remote_id = '901'");
        $this->forgetReads();

        self::assertSame([1], $this->service()->check($this->plex(), [1])->getValue(), 'Tabularr no longer counts the show in the second library as this series.');
    }

    public function testAShowTheTitleNamesThatPlexNoLongerHoldsKeepsTheKeptRead(): void
    {
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (1, 2, 'plex', '777', '" . $this->orders->guid . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->read('order:tvdbDvd');
        $this->forgetReads();

        self::assertSame([], $this->service()->check($this->plex(), [1])->getValue(), 'Plex answered nothing for 777 when the series was read, and answers nothing now.');
    }

    public function testABestFitSummaryIsLeftOutOnceTabularrCountsAnotherOrderAsTheBestFit(): void
    {
        $read = $this->service()->read($this->plex(), 1, OrderWish::of('best'));
        self::assertTrue($read->isSuccess(), $read->getMessage());
        $before = new OrderTarget(1, 'Some Show', ['900'], '');
        $after = new OrderTarget(1, 'Some Show', ['900'], 'aired');

        self::assertCount(1, $this->service()->keptSummaries($this->plex(), [$before], 'best'), 'The summary drawn under the best fit of the read is kept.');
        self::assertSame([], $this->service()->keptSummaries($this->plex(), [$after], 'best'), 'A summary drawn under another best fit would send the order that fitted best then.');
        $this->read('order:tvdbDvd');
        self::assertCount(1, $this->service()->keptSummaries($this->plex(), [$after], 'order:tvdbDvd'), 'A named order does not follow the best fit.');
    }

    public function testAnotherServerAtTheAddressIsReadAgain(): void
    {
        $this->read('order:tvdbDvd');
        $this->orders->id = 'server-b';

        self::assertSame([1], $this->service()->check($this->plex(), [1])->getValue());
    }

    public function testAnAccountThatCameIsReadAgainAtTheNextOpen(): void
    {
        $this->read('order:tvdbDvd');
        $this->server->names['3'] = 'Kim';
        self::assertSame([], $this->service()->check($this->plex(), [1])->getValue(), 'The open that read the series keeps its list of accounts for a short time.');

        $this->open();
        self::assertSame([1], $this->service()->check($this->plex(), [1])->getValue());
    }

    public function testAnAccountThatCameIsSeenWhenTheListOfAccountsIsOld(): void
    {
        $this->read('order:tvdbDvd');
        $this->server->names['3'] = 'Kim';
        $this->monotonic?->advance(SettingsRegistry::SET_EPISODE_ORDER_ACCOUNTS_SECONDS);

        self::assertSame([1], $this->service()->check($this->plex(), [1])->getValue());
    }

    public function testReadAgainListsTheAccountsAgain(): void
    {
        $this->read('order:tvdbDvd');
        $this->forgetReads();

        self::assertSame(1, $this->service()->forget($this->plex(), [1])->getValue());
        $this->read('order:tvdbDvd');

        self::assertSame(['accounts', 'readSeries 1', 'readSeries 2'], $this->server->reads);
    }

    public function testASeriesThatWasNeverReadAsksPlexNothingAtTheCheck(): void
    {
        self::assertSame([], $this->service()->check($this->plex(), [1])->getValue());

        self::assertSame([], $this->orders->reads);
        self::assertSame([], $this->server->reads);
    }

    public function testAnotherOrderAsksOnlyForItsListing(): void
    {
        $this->read('order:tvdbDvd');
        $this->forgetReads();

        $this->read('order:tvdbAiring');

        self::assertSame(['inOrder 900 tvdbAiring'], $this->orders->reads);
        self::assertSame([], $this->server->reads, 'The kept marks serve every order.');
    }

    public function testReadAgainForgetsTheKeptRead(): void
    {
        $this->read('order:tvdbDvd');
        $this->forgetReads();

        self::assertSame(1, $this->service()->forget($this->plex(), [1])->getValue());
        $this->read('order:tvdbDvd');

        self::assertSame(['shows', 'inOrder 900 tvdbDvd', 'episodes 900'], $this->orders->reads);
    }

    public function testAKeptReadOlderThanAWeekIsStale(): void
    {
        $this->read('order:tvdbDvd');
        $this->exec('UPDATE runtime.mediaserver_order_reads SET read_at = read_at - 8 * 86400');
        $this->exec('UPDATE runtime.mediaserver_order_listings SET read_at = read_at - 8 * 86400');

        $kept = $this->read('order:tvdbDvd');

        self::assertTrue($kept->kept);
        self::assertTrue($kept->isStale(time()));
        self::assertFalse($kept->isStale((int) $kept->readAt + 86400));
    }

    public function testSeveralSeriesShareOneListOfAccounts(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Zebra', '/tv/Zebra', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (2, 2, 'plex', '950', 'plex://show/ffff', '" . self::NOW . "', '" . self::NOW . "')");
        $this->orders->shown['950'] = [$this->shows('9501', 1, 1, 'plex://a', 'Zebra S01E01.mkv'), $this->shows('9502', 1, 2, 'plex://b', 'Zebra S01E02.mkv')];

        $read = $this->service()->readMany($this->plex(), [1 => OrderWish::of('order:tvdbDvd'), 2 => OrderWish::of('order:tvdbDvd')])->getValue();

        self::assertCount(2, $read);
        self::assertSame(1, count(array_filter($this->server->reads, static fn(string $read): bool => $read === 'accounts')), 'One list of accounts for both series.');
    }

    public function testKeptOnlyLeavesOutASeriesThatWasNeverRead(): void
    {
        self::assertSame([], $this->service()->readMany($this->plex(), [1 => OrderWish::of('order:tvdbDvd')], keptOnly: true)->getValue());
        self::assertSame([], $this->orders->reads);
    }

    /**
     * The kept rows of a page are drawn from what was kept alone, so a series whose kept read
     * holds no listing of the order asked for is left out, and the dialog reads it with the others
     * it reads a few at a time, where its progress shows.
     */
    public function testKeptOnlyLeavesOutASeriesWhoseKeptReadLacksTheListingOfTheOrderAsked(): void
    {
        $this->read('order:tvdbDvd');
        $this->forgetReads();

        self::assertSame([], $this->service()->readMany($this->plex(), [1 => OrderWish::of('order:tvdbAiring')], keptOnly: true)->getValue());
        self::assertSame([], $this->orders->reads, 'Plex\'s metadata service is not asked.');
        self::assertSame([], $this->server->reads);
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM runtime.mediaserver_order_listings WHERE order_id = 'tvdbAiring'"));

        self::assertCount(1, $this->service()->readMany($this->plex(), [1 => OrderWish::of('order:tvdbDvd')], keptOnly: true)->getValue(), 'The order it holds is drawn.');
        self::assertSame([], $this->orders->reads);
    }

    public function testKeptOnlyLeavesOutASeriesWhoseKeptReadLacksTheWatchMarksTheOrderNeeds(): void
    {
        // A series first read with no order chosen keeps no marks, which this stands for.
        $this->read('order:tvdbDvd');
        $this->exec('UPDATE runtime.mediaserver_order_reads SET marks_json = NULL, accounts = NULL');
        $this->forgetReads();

        self::assertSame([], $this->service()->readMany($this->plex(), [1 => OrderWish::of('order:tvdbDvd')], keptOnly: true)->getValue());
        self::assertSame([], $this->server->reads, 'No account\'s marks are read.');
        self::assertSame([], $this->orders->reads);
    }

    public function testARefreshInPlexForgetsTheKeptRead(): void
    {
        $this->read('order:tvdbDvd');

        self::assertTrue($this->service()->refresh($this->plex(), 1)->isSuccess());

        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'));
    }

    private function read(string $wish): OrderPreview
    {
        $read = $this->service()->read($this->plex(), 1, OrderWish::of($wish));
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    /** What the dialog asks at each open beside its first page: the server's accounts. */
    private function open(): void
    {
        self::assertTrue($this->service()->accounts($this->plex())->isSuccess());
    }

    private function forgetReads(): void
    {
        $this->orders->reads = [];
        $this->server->reads = [];
    }

    private function plex(): Connection
    {
        $connection = $this->service()->connection('plex-1');
        self::assertNotNull($connection);

        return $connection;
    }

    private function service(): SetEpisodeOrderPreview
    {
        $review = self::createStub(EpisodeOrderReview::class);
        $review->method('linesFor')->willReturn(Result::successWithArray([]));

        return $this->preview($review);
    }
}
