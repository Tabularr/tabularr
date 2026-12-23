<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbClient;
use App\Connections\Tmdb\TmdbCredential;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tmdb\TmdbTitles;
use App\Core\Http\HttpClient;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiter;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;

/**
 * The batch path of the TMDB client, the stop after a run of rate-limited requests, and the
 * change feed read one day and every page at a time.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class TmdbBatchAndFeedTest extends TestCase
{
    private const string V3_KEY = '0123456789abcdef0123456789abcdef';

    private RecordingSleeper $clock;

    protected function setUp(): void
    {
        $this->clock = new RecordingSleeper();
    }

    public function testABatchTakesOneLimiterSlotPerRequestAndKeepsItsKeys(): void
    {
        $http = TmdbFixtures::client(array_fill(0, 4, TmdbFixtures::response('authentication')));
        $client = $this->client($http);
        $requests = [7 => ['path' => '/a', 'query' => []], 9 => ['path' => '/b', 'query' => []]];

        $first = $client->getMany(TmdbCredential::forConnectionKey(self::V3_KEY), $requests, new MetadataProviderPass());
        $second = $client->getMany(TmdbCredential::forConnectionKey(self::V3_KEY), $requests, new MetadataProviderPass());

        self::assertSame([7, 9], array_keys($first));
        self::assertTrue($first[7]->isSuccess() && $second[9]->isSuccess());
        self::assertSame([2 * intdiv(1_000_000, MetadataProviderRateLimiter::REQUESTS_PER_SECOND)], $this->clock->sleeps, 'The second batch waits out both slots of the first.');
    }

    public function testThe429sOfABatchWaitTheLongestRetryAfterAndGoAgainTogether(): void
    {
        $http = TmdbFixtures::client([
            TmdbFixtures::response('rate-limited-429', ['retry-after' => '2']),
            TmdbFixtures::response('rate-limited-429', ['retry-after' => '5']),
            TmdbFixtures::response('authentication'),
            TmdbFixtures::response('authentication'),
        ]);

        $answers = $this->client($http)->getMany(TmdbCredential::forConnectionKey(self::V3_KEY), [['path' => '/a', 'query' => []], ['path' => '/b', 'query' => []]], new MetadataProviderPass());

        self::assertTrue($answers[0]->isSuccess() && $answers[1]->isSuccess());
        self::assertContains(5_000_000, $this->clock->sleeps);
        self::assertNotContains(2_000_000, $this->clock->sleeps);
    }

    public function testThreeRequestsInARowStillRateLimitedEndThePass(): void
    {
        $limit = SettingsRegistry::METADATA_PROVIDER_RATE_LIMITED_REQUEST_LIMIT;
        $perRequest = 1 + SettingsRegistry::METADATA_PROVIDER_RATE_LIMIT_RETRIES;
        $http = TmdbFixtures::client(array_fill(0, $limit * $perRequest, TmdbFixtures::response('rate-limited-429', ['retry-after' => '1'])));
        $client = $this->client($http);
        $pass = new MetadataProviderPass();

        for ($i = 1; $i <= $limit; $i++) {
            self::assertFalse($pass->isOver(), 'Request ' . $i . ' starts on a running pass.');
            $result = $client->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/movie/' . $i, [], $pass);
            self::assertSame(MetadataProviderFailure::RateLimited, $result->getFailureReason());
        }

        self::assertSame(MetadataProviderFailure::RateLimited, $pass->endedBy());
        $after = $client->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/movie/9', [], $pass);
        self::assertSame(MetadataProviderFailure::PassEnded, $after->getFailureReason());
        self::assertCount($limit * $perRequest, $http->sent);
    }

    public function testAnAnsweredRequestBreaksARunOfRateLimitedOnes(): void
    {
        $pass = new MetadataProviderPass();
        $pass->recordRateLimited();
        $pass->recordRateLimited();
        $pass->recordAnswer(200);
        $pass->recordRateLimited();
        $pass->recordRateLimited();

        self::assertFalse($pass->isOver());
    }

    public function testTheFeedReadsEveryPageOfADayOnce(): void
    {
        $http = TmdbFixtures::client([
            self::page(['1', '2'], 3),
            self::page(['3'], 3),
            self::page(['2', '4'], 3),
        ]);

        $result = $this->titles($http)->changedIds($this->connection(), MediaKind::Series, '2026-11-12', new MetadataProviderPass());

        self::assertTrue($result->isSuccess());
        self::assertSame(['1', '2', '3', '4'], $result->getValue());
        self::assertStringContainsString('/tv/changes?start_date=2026-11-12&end_date=2026-11-12&page=1', $http->sent[0]['url'], 'TMDB counts the end date in, so a day is asked with itself as both ends.');
        self::assertStringContainsString('page=3', $http->sent[2]['url']);
    }

    public function testTheOldestDayARefreshReadsIsAskedAsOneDay(): void
    {
        $day = gmdate('Y-m-d', strtotime('-' . SettingsRegistry::METADATA_PROVIDER_CHANGE_FEED_WINDOW_DAYS . ' days'));
        $http = TmdbFixtures::client([self::page(['550'], 1)]);

        $result = $this->titles($http)->changedIds($this->connection(), MediaKind::Movie, $day, new MetadataProviderPass());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['550'], $result->getValue());
        self::assertStringContainsString('/movie/changes?start_date=' . $day . '&end_date=' . $day . '&page=1', $http->sent[0]['url'], 'TMDB takes a range of 14 days at most, so each day is its own read.');
    }

    public function testADayPastThePageLimitIsRefusedAfterItsFirstPage(): void
    {
        $http = TmdbFixtures::client([self::page(['1'], SettingsRegistry::TMDB_CHANGE_LIST_PAGE_LIMIT + 1)]);

        $result = $this->titles($http)->changedIds($this->connection(), MediaKind::Movie, '2026-11-12', new MetadataProviderPass());

        self::assertTrue($result->isFailure());
        self::assertSame(MetadataProviderFailure::FeedDayUnlisted, $result->getFailureReason());
        self::assertCount(1, $http->sent);
        // The day reads in the form the refresh's warning gives it, so the warning names it once.
        self::assertSame('TMDB lists 5,001 pages of movie changes on Nov 12, 2026, past the 5,000 pages Tabularr reads.', $result->getMessage());
    }

    /** A day of as many pages as Tabularr reads is read whole, its last page included. */
    public function testADayOfAsManyPagesAsTheLimitIsReadToItsLastPage(): void
    {
        $limit = SettingsRegistry::TMDB_CHANGE_LIST_PAGE_LIMIT;
        $pages = [];
        for ($page = 1; $page <= $limit; $page++) {
            $pages[] = self::page([(string) $page], $limit);
        }
        $http = TmdbFixtures::client($pages);

        $result = $this->titles($http)->changedIds($this->connection(), MediaKind::Movie, '2026-12-20', new MetadataProviderPass());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount($limit, $result->getValue());
        self::assertCount($limit, $http->sent);
        self::assertStringContainsString('&page=' . $limit, $http->sent[$limit - 1]['url']);
    }

    /**
     * The longest day Tabularr reads names up to 500,000 titles, and a task worker has 128 MB for it and
     * for all it holds beside it, for which this leaves 48 MB. A day of one page more costs one request.
     */
    public function testTheLongestDayIsReadInTheMemoryOfATaskWorker(): void
    {
        $read = self::longDay(5_000);
        $refused = self::longDay(5_001);

        self::assertSame([true, 500_000, 5_000], [$read['read'] ?? null, $read['titles'] ?? null, $read['asked'] ?? null]);
        self::assertSame([false, 0, 1], [$refused['read'] ?? null, $refused['titles'] ?? null, $refused['asked'] ?? null]);
    }

    /** @return array<mixed> What a child process with a task worker's memory limit read of a day of `$pages` pages. */
    private static function longDay(int $pages): array
    {
        $command = [PHP_BINARY, '-d', 'memory_limit=128M', dirname(__DIR__, 3) . '/Support/MetadataProvider/run_tmdb_long_day.php', (string) $pages, '48'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), 'The day ran out of memory or failed: ' . $out . $err);
        $result = json_decode(trim($out), true);
        self::assertIsArray($result);

        return $result;
    }

    /** A page TMDB listed and then refuses as past its limit makes the day one Tabularr cannot list in full. */
    public function testAPageTmdbRefusesMakesADayItCannotListInFull(): void
    {
        $refused = [
            'ok' => false, 'status' => 400, 'error' => null, 'errno' => 0, 'content_type' => 'application/json',
            'body' => '{"success":false,"status_code":22,"status_message":"Invalid page: Pages start at 1 and max at 20000. They are expected to be an integer."}',
            'headers' => ['content-type' => 'application/json'],
        ];
        $http = TmdbFixtures::client([self::page(['1'], 2), $refused]);

        $result = $this->titles($http)->changedIds($this->connection(), MediaKind::Movie, '2026-12-20', new MetadataProviderPass());

        self::assertTrue($result->isFailure());
        self::assertSame(MetadataProviderFailure::FeedDayUnlisted, $result->getFailureReason(), $result->getMessage());
        self::assertSame('TMDB listed 2 pages of movie changes on Dec 20, 2026 and refused page 2.', $result->getMessage());
    }

    /**
     * A title's own change list is asked for the day, one request a title, and says whether the title
     * changed that day. TMDB counts a title's end date out, unlike a day's list, so the day is asked up
     * to the next: on 2026-12-22 four movies TMDB's list of 2026-12-21 named answered no change asked
     * 2026-12-21 to 2026-12-21, and their changes of that day asked 2026-12-21 to 2026-12-22.
     */
    public function testEachTitleIsAskedWhetherItChangedOnTheDay(): void
    {
        $changed = [
            'ok' => true, 'status' => 200, 'error' => null, 'errno' => 0, 'content_type' => 'application/json',
            'body' => '{"changes":[{"key":"overview","items":[{"id":"a","action":"updated","time":"2026-12-20 04:11:00 UTC"}]}]}',
            'headers' => ['content-type' => 'application/json'],
        ];
        $unchanged = ['body' => '{"changes":[]}'] + $changed;
        $gone = ['ok' => false, 'status' => 404, 'body' => '{"success":false,"status_code":34}'] + $changed;
        $http = TmdbFixtures::client([$changed, $unchanged, $gone]);

        $answers = $this->titles($http)->changedBetween($this->connection(), MediaKind::Movie, [7 => '550', 8 => '551', 9 => '552'], '2026-12-20', '2026-12-20', new MetadataProviderPass());

        self::assertSame([7, 8, 9], array_keys($answers));
        self::assertTrue($answers[7]->getValue());
        self::assertFalse($answers[8]->getValue());
        self::assertSame(MetadataProviderFailure::NotFound, $answers[9]->getFailureReason());
        self::assertStringContainsString('/movie/550/changes?start_date=2026-12-20&end_date=2026-12-21', $http->sent[0]['url']);
        self::assertCount(3, $http->sent);
    }

    /**
     * A series is asked over up to 14 days in one request, its end counted out as TMDB counts a
     * title's change list, so the query ends on the day after the last. A span past 14 days is asked
     * nothing, and a movie is asked over no window, because its fetch costs what an ask does.
     */
    public function testASeriesIsAskedAtItsOwnChangeListOverUpToFourteenDays(): void
    {
        $http = TmdbFixtures::client([['ok' => true, 'status' => 200, 'error' => null, 'errno' => 0, 'content_type' => 'application/json', 'body' => '{"changes":[]}', 'headers' => []]]);
        $titles = $this->titles($http);

        $answers = $titles->changedBetween($this->connection(), MediaKind::Series, [1 => '1399'], '2026-12-01', '2026-12-14', new MetadataProviderPass());
        $tooLong = $titles->changedBetween($this->connection(), MediaKind::Series, [1 => '1399'], '2026-12-01', '2026-12-15', new MetadataProviderPass());

        self::assertFalse($answers[1]->getValue());
        self::assertStringContainsString('/tv/1399/changes?start_date=2026-12-01&end_date=2026-12-15', $http->sent[0]['url']);
        self::assertCount(1, $http->sent, 'A span past 14 days sends nothing.');
        self::assertSame(MetadataProviderFailure::NotFound, $tooLong[1]->getFailureReason());
        self::assertSame(14, $titles->titleChangeWindowDays(MediaKind::Series));
        self::assertNull($titles->titleChangeWindowDays(MediaKind::Movie));
    }

    public function testAProviderThatAnswersOnlyServerErrorsIsAskedNoMoreAfterTheLimit(): void
    {
        $error = ['ok' => false, 'status' => 503, 'error' => null, 'errno' => 0, 'content_type' => 'text/html', 'body' => '<html>Service Unavailable</html>', 'headers' => []];
        $limit = SettingsRegistry::METADATA_PROVIDER_SERVER_ERROR_LIMIT;
        $http = TmdbFixtures::client(array_fill(0, 10 * $limit, $error));
        $requests = [];
        for ($id = 1; $id <= 10 * $limit; $id++) {
            $requests[$id] = ['path' => '/movie/' . $id, 'query' => []];
        }
        $pass = new MetadataProviderPass();

        $results = $this->client($http)->getMany(TmdbCredential::forConnectionKey(self::V3_KEY), $requests, $pass);

        self::assertSame(MetadataProviderFailure::Unreachable, $pass->endedBy());
        self::assertLessThan($limit + SettingsRegistry::METADATA_PROVIDER_CONCURRENCY, count($http->sent), 'The batch that reaches the limit is the last one sent.');
        self::assertSame(MetadataProviderFailure::BadAnswer, $results[1]->getFailureReason());
        self::assertSame(MetadataProviderFailure::PassEnded, $results[10 * $limit]->getFailureReason(), 'A title asked after the end counts no failure and stays owed.');
    }

    public function testAFeedPageAnsweredWithAnErrorIsAFailedReadAndNotADayTooLongToList(): void
    {
        $error = ['ok' => false, 'status' => 502, 'error' => null, 'errno' => 0, 'content_type' => 'text/html', 'body' => '<html>Bad Gateway</html>', 'headers' => []];
        $http = TmdbFixtures::client([self::page(['1'], 2), $error]);

        $result = $this->titles($http)->changedIds($this->connection(), MediaKind::Movie, '2026-11-12', new MetadataProviderPass());

        self::assertTrue($result->isFailure());
        self::assertSame(MetadataProviderFailure::BadAnswer, $result->getFailureReason(), 'A refresh reads the day again, and fetches no title again for it.');
    }

    /** A TMDB title page names its id first in the path, for the kind asked, without a request. */
    public function testATitlePageAddressNamesItsIdWithoutARequest(): void
    {
        $http = new ScriptedHttpClient([]);
        $titles = $this->titles($http);
        $pass = new MetadataProviderPass();

        self::assertSame('949', $titles->addressId($this->connection(), MediaKind::Movie, 'https://www.themoviedb.org/movie/949-heat', $pass)->getValue());
        self::assertSame('2316', $titles->addressId($this->connection(), MediaKind::Series, 'themoviedb.org/tv/2316', $pass)->getValue());
        self::assertSame('', $titles->addressId($this->connection(), MediaKind::Movie, 'themoviedb.org/tv/2316', $pass)->getValue());
        self::assertSame('', $titles->addressId($this->connection(), MediaKind::Series, 'https://thetvdb.com/series/the-office', $pass)->getValue());
        self::assertSame([], $http->sent);
    }

    public function testTheLimiterSpacesABatchByItsSize(): void
    {
        $limiter = (new MetadataProviderRateLimiters($this->clock->now(...), $this->clock->sleep(...)))->for(TmdbModule::TYPE);
        $gap = intdiv(1_000_000, MetadataProviderRateLimiter::REQUESTS_PER_SECOND);

        $limiter->waitTurns(6);
        $limiter->waitTurn();

        self::assertSame([6 * $gap], $this->clock->sleeps);
    }

    /**
     * @param list<string> $ids
     * @return HttpResponse
     */
    private static function page(array $ids, int $pages): array
    {
        return [
            'ok' => true, 'status' => 200, 'error' => null, 'errno' => 0, 'content_type' => 'application/json',
            'body' => (string) json_encode(['results' => array_map(static fn(string $id): array => ['id' => (int) $id], $ids), 'page' => 1, 'total_pages' => $pages]),
            'headers' => ['content-type' => 'application/json'],
        ];
    }

    private function client(ScriptedHttpClient $http): TmdbClient
    {
        return new TmdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters($this->clock->now(...), $this->clock->sleep(...)), new SpyLogger()));
    }

    private function titles(ScriptedHttpClient $http): TmdbTitles
    {
        return new TmdbTitles($this->client($http));
    }

    private function connection(): Connection
    {
        return new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, true, '', self::V3_KEY, '');
    }
}
