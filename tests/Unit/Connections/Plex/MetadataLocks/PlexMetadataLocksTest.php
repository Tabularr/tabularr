<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\MetadataLocks;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\MetadataLocks\PlexMetadataLocks;
use App\Connections\Registry\Connection;
use App\Core\Http\HttpClient;
use App\MediaServer\MetadataLocks\LockField;
use App\MediaServer\MetadataLocks\LockItem;
use App\MediaServer\MetadataLocks\LockItemKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;

/** The requests Plex's metadata locks take and give, in the shapes measured on 1.43.3. */
final class PlexMetadataLocksTest extends TestCase
{
    use AssertsResults;

    private const string BASE = 'http://plex:32400';

    /** @var list<string> every request, as "METHOD url" */
    private array $requests = [];

    private int $status = 200;

    private int $identityStatus = 200;

    /** What a read in the second language answers. */
    private int $secondStatus = 200;

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
    }

    public function testManyPagesAreReadInOneRequestThatHasPlexFetchNothing(): void
    {
        $items = $this->service()->items($this->connection(), self::BASE, ['77', '91', '900', '99', '77', 'x'])->getValue();

        self::assertCount(2, $this->requests);
        self::assertStringStartsWith('GET ' . self::BASE . '/library/metadata/77,91,900,99?skipRefresh=1&X-Plex-Language=en&excludeElements=', $this->requests[0]);
        self::assertEquals([
            77  => new LockItem('77', LockItemKind::Episode, '7', 'plex://episode/a', 'One', 'About one', [LockField::Title], '91', '900', ['/data/a.mkv', '/data/b.mkv'], 1, 2),
            91  => new LockItem('91', LockItemKind::Season, '7', 'plex://season/a', '', '', [], '', '900', [], 0, 1, 12),
            900 => new LockItem('900', LockItemKind::Show, '7', 'plex://show/a', 'Some Show', 'About it', [LockField::Title, LockField::Summary], '', '900', [], 0, 1, 24),
            99  => new LockItem('99', LockItemKind::Movie, '7', 'plex://movie/a', 'Film', 'About the film', [LockField::Summary], '', '99', ['/data/Film.mkv']),
        ], $items, 'A field Plex names without a lock and a field of no interest count for nothing, and a movie holds its own locks.');
    }

    /** Measured on 1.43.3: Plex makes up the title of an item that has none, in the language that is asked for. */
    public function testATitlePlexMakesUpIsNone(): void
    {
        $items = $this->service()->items($this->connection(), self::BASE, ['81', '82', '91', '92', '93'])->getValue();

        self::assertSame(['', 'Episode 4', '', 'Season 7', ''], array_map(static fn(string $key): string => $items[$key]->title, ['81', '82', '91', '92', '93']));
        self::assertCount(2, $this->requests);
        self::assertStringStartsWith('GET ' . self::BASE . '/library/metadata/81,82,92,93,91?skipRefresh=1&X-Plex-Language=ja&', $this->requests[1]);
    }

    public function testTitlesThatCannotBeToldApartEndTheRead(): void
    {
        $this->secondStatus = 500;

        self::assertFailed($this->service()->items($this->connection(), self::BASE, ['81']));
    }

    public function testPagesAreReadALimitedNumberAtATime(): void
    {
        $ids = array_map(strval(...), range(1001, 1001 + SettingsRegistry::METADATA_LOCK_BATCH_SIZE));

        self::assertTrue($this->service()->items($this->connection(), self::BASE, $ids)->isSuccess());

        self::assertCount(2, $this->requests);
        self::assertStringContainsString('/library/metadata/1101?', $this->requests[1]);
    }

    public function testPlexHoldsNoneWhereItAnswers404AndIsPlex(): void
    {
        $this->status = 404;
        self::assertSame([], $this->service()->items($this->connection(), self::BASE, ['77'])->getValue());

        $this->identityStatus = 404;
        self::assertFailed($this->service()->items($this->connection(), self::BASE, ['77']));
        $this->status = 500;
        self::assertFailed($this->service()->items($this->connection(), self::BASE, ['77']));
    }

    public function testALockNamesItsLibraryKindItemsAndFields(): void
    {
        $service = $this->service();

        self::assertTrue($service->set($this->connection(), self::BASE, '7', LockItemKind::Episode, ['77', '78'], [LockField::Title, LockField::Summary], true)->isSuccess());
        self::assertTrue($service->set($this->connection(), self::BASE, '7', LockItemKind::Season, ['91'], [LockField::Summary], false)->isSuccess());
        self::assertTrue($service->set($this->connection(), self::BASE, '7', LockItemKind::Show, ['900'], [LockField::Title], true)->isSuccess());
        self::assertTrue($service->set($this->connection(), self::BASE, '8', LockItemKind::Movie, ['99'], [LockField::Title, LockField::Summary], true)->isSuccess());

        self::assertSame([
            'PUT ' . self::BASE . '/library/sections/7/all?type=4&id=77%2C78&title.locked=1&summary.locked=1',
            'PUT ' . self::BASE . '/library/sections/7/all?type=3&id=91&summary.locked=0',
            'PUT ' . self::BASE . '/library/sections/7/all?type=2&id=900&title.locked=1',
            'PUT ' . self::BASE . '/library/sections/8/all?type=1&id=99&title.locked=1&summary.locked=1',
        ], $this->requests);
    }

    /** Plex edits the whole library when a request names no item. */
    public function testARequestThatNamesNoItemIsNeverSent(): void
    {
        $service = $this->service();

        self::assertTrue($service->set($this->connection(), self::BASE, '7', LockItemKind::Episode, ['x'], [LockField::Title], true)->isFailure());
        self::assertTrue($service->set($this->connection(), self::BASE, '7', LockItemKind::Episode, ['77', ''], [LockField::Title], true)->isFailure());
        self::assertTrue($service->set($this->connection(), self::BASE, '', LockItemKind::Episode, ['77'], [LockField::Title], true)->isFailure());
        self::assertTrue($this->client()->putFieldLocks(self::BASE, 'owner-token', '7', 4, [], ['title'], true)->isFailure());
        self::assertTrue($this->client()->putFieldLocks(self::BASE, 'owner-token', '7', 4, [77], [], true)->isFailure());
        self::assertSame([], $this->requests);
    }

    public function testAServerIsToldByItsOwnId(): void
    {
        self::assertSame('machine-1', $this->service()->serverId($this->connection(), self::BASE)->getValue());
        $this->identityStatus = 500;
        self::assertSame('Plex answered with an error of its own.', $this->service()->serverId($this->connection(), self::BASE)->getMessage());
        self::assertSame(['plex'], $this->service()->types());
    }
    private function service(): PlexMetadataLocks
    {
        return new PlexMetadataLocks($this->client());
    }

    private function client(): PlexApiClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url): array {
            $this->requests[] = 'GET ' . $url;
            if (str_ends_with($url, '/identity')) {
                return self::container(['machineIdentifier' => 'machine-1'], $this->identityStatus);
            }

            $second = str_contains($url, 'X-Plex-Language=ja');
            $made = static fn(string $title, string $other): string => $second ? $other : $title;
            preg_match('#/library/metadata/([0-9,]+)#', $url, $named);

            return self::container(['Metadata' => array_values(array_filter([
                ['ratingKey' => '81', 'type' => 'episode', 'title' => $made('Episode 3', 'エピソード 3'), 'index' => 3],
                ['ratingKey' => '82', 'type' => 'episode', 'title' => 'Episode 4', 'index' => 4],
                ['ratingKey' => '92', 'type' => 'season', 'title' => 'Season 7', 'index' => 7],
                ['ratingKey' => '93', 'type' => 'season', 'title' => $made('Specials', 'スペシャル'), 'index' => 0],
                ['ratingKey' => '77', 'type' => 'episode', 'librarySectionID' => 7, 'guid' => 'plex://episode/a', 'title' => 'One', 'summary' => 'About one', 'parentRatingKey' => '91', 'grandparentRatingKey' => '900', 'parentIndex' => 1, 'index' => 2,
                    'Field' => [['name' => 'title', 'locked' => true], ['name' => 'summary', 'locked' => false], ['name' => 'thumb', 'locked' => true]],
                    'Media' => [['Part' => [['file' => '/data/a.mkv'], ['file' => '/data/b.mkv']]]]],
                ['ratingKey' => '91', 'type' => 'season', 'librarySectionID' => 7, 'guid' => 'plex://season/a', 'title' => $made('Season 1', 'シーズン 1'), 'parentRatingKey' => '900', 'index' => 1, 'leafCount' => 12],
                ['ratingKey' => '900', 'type' => 'show', 'librarySectionID' => 7, 'guid' => 'plex://show/a', 'title' => 'Some Show', 'summary' => 'About it', 'index' => 1, 'leafCount' => 24, 'Field' => [['name' => 'title', 'locked' => true], ['name' => 'summary', 'locked' => true]]],
                ['ratingKey' => '99', 'type' => 'movie', 'librarySectionID' => 7, 'guid' => 'plex://movie/a', 'title' => 'Film', 'summary' => 'About the film',
                    'Field' => [['name' => 'summary', 'locked' => true]], 'Media' => [['Part' => [['file' => '/data/Film.mkv']]]]],
            ], static fn(array $one): bool => in_array($one['ratingKey'], explode(',', $named[1] ?? ''), true)))], $second ? $this->secondStatus : $this->status);
        });
        $http->method('request')->willReturnCallback(function (string $method, string $url): array {
            $this->requests[] = $method . ' ' . $url;

            return self::container([], $this->status);
        });

        return new PlexApiClient($this->logger, $http);
    }

    /**
     * @param array<string, mixed> $container
     * @return array{ok: bool, status: int, body: string, error: string|null}
     */
    private static function container(array $container, int $status): array
    {
        return ['ok' => $status < 300, 'status' => $status, 'body' => (string) json_encode(['MediaContainer' => $container]), 'error' => null];
    }

    private function connection(): Connection
    {
        return new Connection('plex-1', 'Plex', 'plex', true, 'plex', 32400, false, '', 'owner-token', '');
    }
}
