<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrHistoryClient;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrHistoryFeed;
use App\Core\Http\HttpClient;
use App\Library\RecentChanges\ConnectionChange;
use App\Library\RecentChanges\ConnectionChangeQuery;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Each history record is a change keyed by its id, naming the file an import or rename left and
 * the one a rename or deletion took away. The records follow the shapes Sonarr 4 wrote in the lab.
 * The feed reads a history of any length, because it can only ask a media manager for everything
 * since a moment, and a read that fails keeps that moment for every later run.
 */
final class ServarrHistoryFeedTest extends TestCase
{
    /** The most memory a read may hold above the answer itself, which the fake server holds. */
    private const int MOST_BYTES = 64 * 1024 * 1024;

    /** @var list<array<array-key, mixed>> the options of each request the feed sent */
    private array $requestOptions = [];

    public function testEachRecordNamesTheFilesItLeftAndTookAway(): void
    {
        $feed = $this->feed(json_encode([
            ['id' => 1, 'eventType' => 'episodeFileDeleted', 'date' => '2026-11-21T07:20:05Z', 'sourceTitle' => '/media/Show/S00E01.mkv', 'data' => ['reason' => 'MissingFromDisk']],
            ['id' => 2, 'eventType' => 'downloadFolderImported', 'date' => '2026-11-21T07:20:19Z', 'sourceTitle' => 'Show - S00E01 - Release',
                'data' => ['droppedPath' => '/media/incoming/S00E01.mkv', 'importedPath' => '/media/Show/S00E01.mkv']],
            ['id' => 3, 'eventType' => 'episodeFileRenamed', 'date' => '2026-11-21T07:21:00Z', 'sourceTitle' => '/media/Show/old.mkv',
                'data' => ['sourcePath' => '/media/Show/old.mkv', 'path' => '/media/Show/new.mkv']],
            ['id' => 4, 'eventType' => 'trackFileRetagged', 'date' => '2026-11-21T07:22:00Z', 'sourceTitle' => 'D:\\Music\\Artist\\Album\\01.flac'],
            ['id' => 5, 'eventType' => 'grabbed', 'date' => '2026-11-21T07:23:00Z', 'sourceTitle' => 'Show.S01E02.1080p'],
            ['id' => 0, 'eventType' => 'grabbed'],
            'junk',
        ], JSON_THROW_ON_ERROR));

        $page = $feed->changesSince(self::connection(), new ConnectionChangeQuery(1795245000));

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertEquals([
            new ConnectionChange('1', 1795245605, [], ['/media/Show/S00E01.mkv']),
            new ConnectionChange('2', 1795245619, ['/media/Show/S00E01.mkv'], []),
            new ConnectionChange('3', 1795245660, ['/media/Show/new.mkv'], ['/media/Show/old.mkv']),
            new ConnectionChange('4', 1795245720, ['D:\\Music\\Artist\\Album\\01.flac'], []),
            new ConnectionChange('5', 1795245780, [], []),
        ], $page->getValue()->changes);
        self::assertNull($page->getValue()->through, 'the newest record moves the cursor');
        self::assertSame(['radarr', 'sonarr', 'lidarr'], $feed->types());
    }

    /**
     * The history since the last read has no upper size, so its read is not held to the size of
     * an answer kept in memory, and it may take as long as one connection's read may.
     */
    public function testTheReadIsNotHeldToTheSizeOfAnAnswerKeptInMemory(): void
    {
        $page = $this->feed('[]')->changesSince(self::connection(), new ConnectionChangeQuery(1795245000));

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertCount(1, $this->requestOptions);
        self::assertGreaterThan(
            SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES,
            $this->requestOptions[0]['max_bytes'] ?? SettingsRegistry::HTTP_STREAM_MAX_BYTES,
            'A history longer than the largest answer kept in memory is still read.',
        );
        self::assertSame(SettingsRegistry::RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS, $this->requestOptions[0]['timeout'] ?? null);
    }

    public function testManyThousandRecordsAreReadWithoutHoldingTheAnswer(): void
    {
        $records = [];
        for ($id = 1; $id <= 40000; $id++) {
            $records[] = json_encode([
                'id' => $id,
                'seriesId' => intdiv($id, 20) + 1,
                'eventType' => 'downloadFolderImported',
                'date' => '2026-11-21T07:20:19Z',
                'sourceTitle' => 'Show.' . $id . '.S01E01.1080p.WEB-DL.DDP5.1.H.264-GROUP',
                'languages' => [['id' => 1, 'name' => 'English']],
                'quality' => ['quality' => ['id' => 3, 'name' => 'WEBDL-1080p', 'source' => 'web', 'resolution' => 1080], 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]],
                'customFormats' => [],
                'downloadId' => 'ABCDEF0123456789ABCDEF0123456789ABCDEF01',
                'data' => [
                    'droppedPath' => '/downloads/complete/Show.' . $id . '.S01E01.1080p.WEB-DL.DDP5.1.H.264-GROUP/show.mkv',
                    'importedPath' => '/media/Show ' . $id . '/Season 01/Show ' . $id . ' - S01E01 - Episode Title [WEBDL-1080p][EAC3 5.1][h264]-GROUP.mkv',
                    'downloadClient' => 'qBittorrent',
                    'releaseGroup' => 'GROUP',
                    'size' => '2147483648',
                ],
            ], JSON_THROW_ON_ERROR);
        }
        $body = '[' . implode(',', $records) . ']';
        unset($records);
        $feed = $this->feed($body);
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $page = $feed->changesSince(self::connection(), new ConnectionChangeQuery(1795245000));

        $held = memory_get_peak_usage() - $before;
        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertCount(40000, $page->getValue()->changes);
        self::assertLessThan(self::MOST_BYTES, $held, sprintf(
            'Reading an answer of %.1f MB held %.1f MB above it.',
            strlen($body) / 1048576,
            $held / 1048576,
        ));
    }

    /** An answer that ends in the middle of a record is a failed read, so the cursor stays. */
    public function testAnAnswerCutShortIsAFailedRead(): void
    {
        $whole = json_encode([
            ['id' => 1, 'eventType' => 'grabbed', 'date' => '2026-11-21T07:20:05Z', 'sourceTitle' => 'Show.S01E01.1080p'],
            ['id' => 2, 'eventType' => 'grabbed', 'date' => '2026-11-21T07:23:00Z', 'sourceTitle' => 'Show.S01E02.1080p'],
        ], JSON_THROW_ON_ERROR);

        $page = $this->feed(substr($whole, 0, strlen($whole) - 20))->changesSince(self::connection(), new ConnectionChangeQuery(1795245000));

        self::assertTrue($page->isFailure());
    }

    private function feed(string $body): ServarrHistoryFeed
    {
        $answer = ['ok' => true, 'status' => 200, 'body' => $body, 'error' => null, 'content_type' => 'application/json'];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url, array $headers = [], array $options = []) use ($answer): array {
            $this->requestOptions[] = $options;

            return $answer;
        });
        $http->method('getToStream')->willReturnCallback(function (string $url, $sink, array $headers = [], array $options = []) use ($answer): array {
            if (!is_resource($sink)) {
                self::fail('The streaming client supplies a writable resource.');
            }
            $this->requestOptions[] = $options;
            fwrite($sink, $answer['body']);

            return ['body' => ''] + $answer;
        });
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://sonarr.test:8989');

        return new ServarrHistoryFeed(
            new ServarrConnectionContextFactory($registry),
            new ServarrHistoryClient(new SpyLogger(), $http, new ServarrFetchFailureTracker()),
        );
    }

    private static function connection(): Connection
    {
        return new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'sonarr.test', 8989, false, '', 'key-for-a-test', '');
    }
}
