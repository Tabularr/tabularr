<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrHistoryClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Services\ServarrHistoryLookup;
use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * A scan reads a media manager's history newest first, one page at a time, only as far as a new
 * folder it looks for is not named yet, because Sonarr 4 builds a whole day of 100,000 imports for
 * about 75 seconds before it sends a byte while a page of its 5,000 newest records arrives in
 * about 5 seconds. It keeps the folders the records name and never the records.
 */
final class ServarrHistoryLookupTest extends TestCase
{
    /** The most memory the read may hold above the answer itself, which the fake server holds. */
    private const int MOST_BYTES = 32 * 1024 * 1024;

    /** @var list<array<string, string>> each request the fake server answered, as the URL's query */
    private array $asked = [];

    public function testAFolderOnTheNewestPageIsNamedAfterOnePage(): void
    {
        $imports = $this->lookup(self::importsOf(40000))->recentImports(self::context());

        self::assertSame(2000, $imports->soleItemUnder(['/tv/Show 2000 (2020)']), 'The newest series is named on the first page.');
        self::assertSame(1999, $imports->soleItemUnder(['/tv/Show 1999 (2020)']));
        self::assertSame([['page' => '1', 'pageSize' => '5000', 'sortKey' => 'date', 'sortDirection' => 'descending']], $this->asked);
    }

    /**
     * The read stops after 25,000 records, so a folder those records do not name is looked up in
     * the catalog, and a later title asks for no more pages.
     */
    public function testAFolderTheNewest25000RecordsDoNotNameIsLeftToTheCatalog(): void
    {
        $imports = $this->lookup(self::importsOf(40000))->recentImports(self::context());

        self::assertSame(0, $imports->soleItemUnder(['/tv/Show 3 (2020)']), 'A series imported before the newest 25,000 records is not named.');
        self::assertSame(['1', '2', '3', '4', '5'], array_column($this->asked, 'page'));
        self::assertSame(0, $imports->soleItemUnder(['/tv/Show 2 (2020)']));
        self::assertCount(5, $this->asked, 'A title after the limit reads no more history.');
        self::assertSame(25000, SettingsRegistry::SERVARR_HISTORY_LOOKUP_MAX_RECORDS);
        self::assertSame(5000, SettingsRegistry::SERVARR_HISTORY_LOOKUP_PAGE_SIZE);
    }

    /** A folder on the third page is named after three, and the pages before it are not read again. */
    public function testAFolderFurtherBackReadsOnlyThePagesBeforeIt(): void
    {
        $imports = $this->lookup(self::importsOf(40000))->recentImports(self::context());

        self::assertSame(1500, $imports->soleItemUnder(['/tv/Show 1500 (2020)']));
        self::assertSame(1990, $imports->soleItemUnder(['/tv/Show 1990 (2020)']));
        self::assertSame(['1', '2', '3'], array_column($this->asked, 'page'));
    }

    /** A record older than a day ends the read, as the history since a day ago did. */
    public function testARecordOlderThanADayEndsTheRead(): void
    {
        $imports = $this->lookup(self::importsOf(12000, oldFrom: 100))->recentImports(self::context());

        self::assertSame(0, $imports->soleItemUnder(['/tv/Show 4 (2020)']), 'A series imported before the day is not named.');
        self::assertSame(['1'], array_column($this->asked, 'page'), 'The page that reached past the day was the last one read.');
        self::assertSame(600, $imports->soleItemUnder(['/tv/Show 600 (2020)']));
    }

    /** A page shorter than the page size is the end of the history. */
    public function testAShortPageEndsTheRead(): void
    {
        $imports = $this->lookup(self::importsOf(30))->recentImports(self::context());

        self::assertSame(0, $imports->soleItemUnder(['/tv/Show 9 (2020)']));
        self::assertSame(0, $imports->soleItemUnder(['/tv/Show 8 (2020)']));
        self::assertCount(1, $this->asked);
        self::assertSame(2, $imports->soleItemUnder(['/tv/Show 2 (2020)']));
    }

    public function testAPageOfManyThousandRecordsIsIndexedWithoutHoldingThem(): void
    {
        $lookup = $this->lookup(self::importsOf(40000));
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $imports = $lookup->recentImports(self::context());
        $named = $imports->soleItemUnder(['/tv/Show 3 (2020)']);

        $held = memory_get_peak_usage() - $before;
        self::assertSame(0, $named);
        self::assertSame(0, $imports->soleItemUnder(['/tv']), 'The folder that holds every series names no single one.');
        self::assertLessThan(self::MOST_BYTES, $held, sprintf('Reading five pages held %.1f MB above them.', $held / 1048576));
    }

    /**
     * A page that ends in the middle of a record adds nothing and ends the read, and the pages
     * read whole before it still name their folders.
     */
    public function testAPageCutShortEndsTheReadAndKeepsThePagesBeforeIt(): void
    {
        $failures = new ServarrFetchFailureTracker();
        $imports = $this->lookup(self::importsOf(40000), $failures, cutPage: 2)->recentImports(self::context());

        self::assertSame(0, $imports->soleItemUnder(['/tv/Show 1700 (2020)']), 'The page cut short named nothing.');
        self::assertSame(1999, $imports->soleItemUnder(['/tv/Show 1999 (2020)']));
        self::assertSame(['1', '2'], array_column($this->asked, 'page'));
        self::assertSame(1, $failures->count());
    }

    /** A history that names no file reads one page and is empty. */
    public function testAnEmptyHistoryIsEmpty(): void
    {
        $imports = $this->lookup(self::importsOf(0))->recentImports(self::context());

        self::assertTrue($imports->isEmpty());
        self::assertCount(1, $this->asked);
    }

    /**
     * A page larger than the read's limit is refused as the lookup planned, so it names nothing
     * and is neither a failed fetch nor an error on the Events page.
     */
    public function testAPagePastTheLimitIsLeftToTheCatalogQuietly(): void
    {
        $failures = new ServarrFetchFailureTracker();
        $logger = new SpyLogger();
        $refused = ['ok' => false, 'status' => 200, 'body' => '', 'error' => 'The answer was larger than 32 MB, the most Tabularr reads from this address, so it was not read.', 'errno' => CURLE_ABORTED_BY_CALLBACK, 'content_type' => 'application/json'];

        $imports = $this->lookup(self::importsOf(2), $failures, answer: $refused, logger: $logger)->recentImports(self::context());

        self::assertTrue($imports->isEmpty());
        self::assertSame(0, $failures->count());
        self::assertSame([], $logger->messagesAt(LogLevel::Error));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    /**
     * One import record for each of `$files` episode files, twenty to a series, newest first as
     * the paged history answers, each as Sonarr 4 writes it. The records from position
     * `$oldFrom` on, counted from the newest, are two days old.
     *
     * @return list<string> each record's JSON
     */
    private static function importsOf(int $files, ?int $oldFrom = null): array
    {
        $records = [];
        $recent = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
        $old = gmdate('Y-m-d\TH:i:s\Z', time() - 2 * 86400);
        for ($file = $files; $file >= 1; $file--) {
            $series = intdiv($file - 1, 20) + 1;
            $episode = ($file - 1) % 20 + 1;
            $release = sprintf('Show.%d.S01E%02d.1080p.WEB-DL.DDP5.1.H.264-GROUP', $series, $episode);
            $records[] = json_encode([
                'episodeId' => $file,
                'seriesId' => $series,
                'sourceTitle' => $release,
                'languages' => [['id' => 1, 'name' => 'English']],
                'quality' => ['quality' => ['id' => 3, 'name' => 'WEBDL-1080p', 'source' => 'web', 'resolution' => 1080], 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]],
                'customFormats' => [],
                'customFormatScore' => 0,
                'qualityCutoffNotMet' => false,
                'date' => $oldFrom !== null && count($records) >= $oldFrom ? $old : $recent,
                'downloadId' => 'ABCDEF0123456789ABCDEF0123456789ABCDEF01',
                'eventType' => 'downloadFolderImported',
                'data' => [
                    'fileId' => (string) $file,
                    'droppedPath' => '/downloads/complete/' . $release . '/' . strtolower($release) . '.mkv',
                    'importedPath' => sprintf('/tv/Show %1$d (2020)/Season 01/Show %1$d (2020) - S01E%2$02d - Episode Title [WEBDL-1080p][EAC3 5.1][h264]-GROUP.mkv', $series, $episode),
                    'downloadClient' => 'qBittorrent',
                    'downloadClientName' => 'qBittorrent',
                    'releaseGroup' => 'GROUP',
                    'size' => '2147483648',
                ],
                'id' => $file,
            ], JSON_THROW_ON_ERROR);
        }

        return $records;
    }

    /**
     * A lookup whose server answers each page of `$records` as Sonarr's paged history does.
     *
     * @param list<string> $records each record's JSON, newest first
     * @param array<string, mixed>|null $answer what the server answers every request, or null for the page asked
     * @param int|null $cutPage the page whose answer ends halfway
     */
    private function lookup(array $records, ?ServarrFetchFailureTracker $failures = null, ?array $answer = null, ?SpyLogger $logger = null, ?int $cutPage = null): ServarrHistoryLookup
    {
        $http = self::createStub(HttpClient::class);
        $http->method('getToStream')->willReturnCallback(function (string $url, $sink) use ($records, $answer, $cutPage): array {
            if (!is_resource($sink)) {
                self::fail('The streaming client supplies a writable resource.');
            }
            self::assertStringStartsWith('http://host.test/api/v3/history?', $url);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            /** @var array<string, string> $query */
            $this->asked[] = $query;
            if ($answer !== null) {
                fwrite($sink, is_string($answer['body']) ? $answer['body'] : '');

                return ['body' => ''] + $answer;
            }
            $page = (int) $query['page'];
            $size = (int) $query['pageSize'];
            $body = sprintf(
                '{"page": %d, "pageSize": %d, "sortKey": "date", "sortDirection": "descending", "totalRecords": %d, "records": [%s]}',
                $page,
                $size,
                count($records),
                implode(',', array_slice($records, ($page - 1) * $size, $size)),
            );
            fwrite($sink, $page === $cutPage ? substr($body, 0, intdiv(strlen($body), 2)) : $body);

            return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'errno' => 0, 'content_type' => 'application/json'];
        });
        $logger ??= new SpyLogger();

        return new ServarrHistoryLookup(new ServarrHistoryClient($logger, $http, $failures ?? new ServarrFetchFailureTracker()), $logger);
    }

    private static function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        if ($meta === null) {
            self::fail('The fixture requires a supported Servarr type.');
        }

        return new ServarrContext($meta, '', 'http://host.test', 'history-key', connectionName: 'Series');
    }
}
