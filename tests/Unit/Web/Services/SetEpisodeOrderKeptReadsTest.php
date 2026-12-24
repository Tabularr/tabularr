<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\Web\Presenters\OrderPreview;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\SetEpisodeOrderPreview;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\Logging\SpyLogger;

/**
 * The Set Episode Order in Plex dialog keeps what it read of a series in runtime.db. A later open
 * draws the series from the kept read and asks Plex for nothing but the fingerprints of the shown
 * page, and reads a series again only when Plex's answer about it changed, another server answers at
 * the address, or a person asked to read it again. No open lists the server's accounts or reads an
 * account's watch history, because a server with dozens of accounts takes a request for each.
 */
final class SetEpisodeOrderKeptReadsTest extends EpisodeOrderDatabaseTest
{
    public function testAFirstOpenReadsPlexAndKeepsWhatItRead(): void
    {
        $preview = $this->read('order:tvdbDvd');

        self::assertSame(['shows', 'inOrder 900 tvdbDvd', 'episodes 900'], $this->orders->reads);
        self::assertSame([], $this->server->reads, 'No account is listed and no account\'s history is read.');
        self::assertFalse($preview->kept);
        self::assertNotNull($preview->readAt);
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'));
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_listings'));
    }

    public function testALaterOpenAsksNothingButTheFingerprintsWhileTheKeptReadHolds(): void
    {
        $first = $this->read('order:tvdbDvd');
        $this->forgetReads();

        self::assertSame([], $this->service()->check($this->plex(), [1])->getValue());
        $again = $this->read('order:tvdbDvd');

        self::assertSame(['fingerprints 900'], $this->orders->reads, 'One request answers the page, and nothing reads the shows, episodes, or the metadata service.');
        self::assertSame([], $this->server->reads, 'The check lists no account.');
        self::assertTrue($again->kept);
        self::assertSame($first->readAt, $again->readAt);
        self::assertEquals($first->plan, $again->plan, 'The kept read draws the same plan.');
        self::assertEquals($first->badges(), $again->badges());
    }

    /**
     * MEDIA-SERVER-MATCHING-KEEPS-ITS-MARKS-WHILE-A-SERVER-IS-OFF: the dialog's own read stores nothing the
     * lists read, so a server that gave no answer after a rename and answers the dialog is read for the
     * series right away, also once the wait had ended. A kept read asks the server nothing and moves nothing.
     */
    public function testAReadOfAServerThatGaveNoAnswerAfterARenameMakesItsOwedReadDue(): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (901, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (908, 901, '/tv/new.mkv', 'new.mkv', 'mkv', 1, 1, '2026-11-24 12:00:00')");
        $owed = "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, due_at, written_at, written_seq) VALUES ('media-server-unanswered', '2', 908, '/tv/Some Show', '{\"app_change\":1,\"remote_library_id\":null,\"unanswered\":1}', 0, NULL, '2026-11-24 12:00:00', 1)";
        $this->exec($owed);

        $this->read('order:tvdbDvd');
        self::assertSame(['media-server-read', true], $this->owedRow(), 'Read again now.');

        $this->exec('DELETE FROM scan_owed_work_items');
        $this->exec($owed);
        $this->read('order:tvdbDvd');
        self::assertSame(['media-server-unanswered', false], $this->owedRow(), 'A kept read is no answer of the server.');
    }

    /** @return array{string, bool} the owed row's reason, and whether it is due */
    private function owedRow(): array
    {
        $row = $this->rows('SELECT reason, due_at FROM scan_owed_work_items')[0] ?? [];

        return [\App\Core\Utils\RowCast::string($row['reason'] ?? null), ($row['due_at'] ?? null) !== null];
    }

    /**
     * The dialog of the files a server shows wrong says what the server shows now. It drew a read kept 100
     * seconds before, and listed 16 files as wrong that both servers showed right by then (lab, 2026-12-23).
     */
    public function testAFreshReadAsksTheServerWhateverIsKept(): void
    {
        $this->read('order:tvdbDvd');
        $this->forgetReads();

        $fresh = $this->service()->read($this->plex(), 1, OrderWish::of('order:tvdbDvd'), fresh: true);
        self::assertTrue($fresh->isSuccess(), $fresh->getMessage());
        self::assertFalse($fresh->getValue()->kept);
        self::assertContains('episodes 900', $this->orders->reads);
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

    /** An account that comes or goes changes nothing the dialog shows, so the kept read holds. */
    public function testAnAccountThatCameKeepsTheKeptRead(): void
    {
        $this->read('order:tvdbDvd');
        $this->server->names['3'] = 'Kim';
        $this->forgetReads();

        self::assertSame([], $this->service()->check($this->plex(), [1])->getValue());
        self::assertSame([], $this->server->reads);
    }

    public function testReadAgainReadsNoAccount(): void
    {
        $this->read('order:tvdbDvd');
        $this->forgetReads();

        self::assertSame(1, $this->service()->forget($this->plex(), [1])->getValue());
        $this->read('order:tvdbDvd');

        self::assertSame([], $this->server->reads);
    }

    /** Each read of a series writes the time of each of its steps to the debug log, so a slow read says where its time went. */
    public function testAReadWritesTheTimeOfEachStepToTheDebugLog(): void
    {
        $spy = new SpyLogger();
        $this->logger = $spy;
        $this->read('order:tvdbDvd');

        $lines = array_values(array_filter(array_map(static fn(array $entry): string => is_string($entry['message']) ? NameMark::plain($entry['message']) : '', $spy->entries), static fn(string $line): bool => str_starts_with($line, 'Set Episode Order in Media Servers read ')));
        self::assertCount(1, $lines);
        self::assertMatchesRegularExpression('/^Set Episode Order in Media Servers read Some Show in \d+ ms: the series \d+ ms, its episodes \d+ ms, the order \d+ ms for 2 seasons, the rest of the plan -?\d+ ms\.$/', $lines[0]);
        self::assertSame(LogLevel::Debug, array_values(array_filter($spy->entries, static fn(array $entry): bool => is_string($entry['message']) && NameMark::plain($entry['message']) === $lines[0]))[0]['level']);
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
        self::assertSame([], $this->server->reads, 'No account is read for any order.');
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

    public function testSeveralSeriesReadNoAccount(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Zebra', '/tv/Zebra', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (2, 2, 'plex', '950', 'plex://show/ffff', '" . self::NOW . "', '" . self::NOW . "')");
        $this->orders->shown['950'] = [$this->shows('9501', 1, 1, 'plex://a', 'Zebra S01E01.mkv'), $this->shows('9502', 1, 2, 'plex://b', 'Zebra S01E02.mkv')];

        $read = $this->service()->readMany($this->plex(), [1 => OrderWish::of('order:tvdbDvd'), 2 => OrderWish::of('order:tvdbDvd')])->getValue();

        self::assertCount(2, $read);
        self::assertSame([], $this->server->reads);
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

    public function testARefreshInPlexForgetsTheKeptRead(): void
    {
        $this->read('order:tvdbDvd');

        self::assertTrue($this->service()->refresh($this->plex(), 1)->isSuccess());

        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'));
    }

    /**
     * The dialog's read of a series on a server that did not answer names the connection and why,
     * as Look for New Orders does from the same dialog, rather than only the type.
     */
    public function testAServerThatDidNotAnswerIsNamedWithWhy(): void
    {
        $this->orders->away = true;
        $this->orders->awayAs = \App\Connections\Registry\ConnectionFailure::Refused;

        self::assertSame(
            'Plex did not answer, so Tabularr could not read the series there. Nothing is accepting connections at 127.0.0.1:32400.',
            $this->read('order:tvdbDvd')->problem,
        );
    }

    /** A server the connection monitor holds unavailable is asked nothing, and the dialog says since when and why. */
    public function testAServerTheMonitorHoldsUnavailableIsAskedNothing(): void
    {
        $this->outages = ['plex-1' => new \App\Connections\Registry\ConnectionOutage('2026-12-10 09:00:00', 'Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there.')];
        $this->orders->away = true;
        $this->orders->awayAs = \App\Connections\Registry\ConnectionFailure::TimedOut;

        $preview = $this->read('order:tvdbDvd');

        self::assertSame([], $this->orders->reads);
        self::assertSame(
            UnbrokenTimes::in('Plex was left out, so Tabularr could not read the series there, because it has been unavailable since 2026-12-10 09:00:00. Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there.'),
            $preview->problem,
        );
    }

    private function read(string $wish): OrderPreview
    {
        $read = $this->service()->read($this->plex(), 1, OrderWish::of($wish));
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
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
