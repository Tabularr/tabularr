<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\EpisodeOrders;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\EpisodeOrders\JellyfinFamilyShowOrders;
use App\Connections\Jellyfin\MetadataLocks\JellyfinFamilyItemEditor;
use App\Connections\Registry\Connection;
use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;

/**
 * The requests the episode orders of Jellyfin and Emby take and give. An order is the series'
 * Display order, set by posting the whole item back and read back after, because Emby drops a value
 * it does not know while it answers 204, as the lab measured on Emby 4.9.5.0.
 */
final class JellyfinFamilyShowOrdersTest extends TestCase
{
    use AssertsResults;

    private const string BASE = 'http://jf:8096';

    /** @var list<string> every request, as "METHOD url" */
    private array $requests = [];

    /** @var array<array-key, string> the body of every post, by the item's id */
    private array $posted = [];

    /** The Display order the server keeps, which a post changes unless the server drops the value. */
    private string $displayOrder = '';

    /** Whether the server keeps a value it is sent, which Emby does only for one it knows. */
    private bool $keeps = true;

    /**
     * Whether the server matched another folder to the same show, so it answers the series' episodes
     * with that folder's episodes too, each naming its own series.
     */
    private bool $folded = false;

    public function testASeriesIsReadWithTheOrdersItsServerOffersAndItsOwnIdAsItsGuid(): void
    {
        $this->displayOrder = 'absolute';

        $shows = self::assertSucceeded($this->orders()->shows($this->connection('jellyfin'), self::BASE, ['s1', 'gone']));

        self::assertCount(1, $shows);
        $show = $shows[0];
        self::assertSame(['s1', 's1', 'Lanternfish', 2019, 'lib-1', 'Series', 'absolute', 24], [$show->remoteId, $show->guid, $show->title, $show->year, $show->libraryId, $show->libraryName, $show->orderId, $show->episodes]);
        self::assertTrue($show->numbersByFile);
        self::assertFalse($show->marksFollowEpisode, 'Jellyfin keeps a watched mark on the file.');
        self::assertTrue($show->matched());
        self::assertSame(['', 'originalAirDate', 'absolute', 'dvd', 'digital', 'storyArc', 'production', 'tv', 'alternate', 'regional', 'altdvd'], array_map(static fn($order): string => $order->id, $show->orders));
        self::assertSame('Aired', $show->orderText(''), 'The empty order is named as the server names it, not as a library default.');
        self::assertStringContainsString('Fields=DisplayOrder', $this->requests[1]);
    }

    public function testEmbysAiredIsTheEmptyOrder(): void
    {
        $this->displayOrder = 'Aired';

        $show = self::assertSucceeded($this->orders()->shows($this->connection('emby'), self::BASE, ['s1']))[0];

        self::assertSame('', $show->orderId);
        self::assertSame(['', 'Absolute', 'Dvd'], array_map(static fn($order): string => $order->id, $show->orders));
        self::assertTrue($show->marksFollowEpisode, 'Emby keeps a watched mark on the episode number, so a change can move it to another file.');
    }

    public function testAnOrderIsSetByPostingTheWholeSeriesAndReadingItBack(): void
    {
        $orders = $this->orders();
        $show = self::assertSucceeded($orders->shows($this->connection('jellyfin'), self::BASE, ['s1']))[0];
        $this->requests = [];

        self::assertNotFailed($orders->setOrder($this->connection('jellyfin'), self::BASE, $show, 'storyArc'));

        self::assertSame([
            'GET ' . self::BASE . '/Users',
            'GET ' . self::BASE . '/Items/s1?userId=admin',
            'POST ' . self::BASE . '/Items/s1',
            'GET ' . self::BASE . '/Items?Ids=s1&Fields=DisplayOrder&UserId=admin',
            // Jellyfin refreshes the series by itself only about 100 seconds later, so the set asks for it at once.
            'POST ' . self::BASE . '/Items/s1/Refresh?Recursive=true&MetadataRefreshMode=FullRefresh&ImageRefreshMode=Default&ReplaceAllMetadata=false&ReplaceAllImages=false',
        ], $this->requests);
        self::assertStringContainsString('"DisplayOrder":"storyArc"', $this->posted['s1']);
        self::assertStringContainsString('"Overview":"About fish."', $this->posted['s1'], 'Every other field goes back as it was read.');
    }

    public function testEmbysAiredIsPostedByItsName(): void
    {
        $this->displayOrder = 'Dvd';
        $orders = $this->orders();
        $show = self::assertSucceeded($orders->shows($this->connection('emby'), self::BASE, ['s1']))[0];

        self::assertNotFailed($orders->setOrder($this->connection('emby'), self::BASE, $show, ''));

        self::assertStringContainsString('"DisplayOrder":"Aired"', $this->posted['s1']);
        self::assertSame('GET ' . self::BASE . '/Users/admin/Items/s1', $this->requests[array_key_last($this->requests) - 3]);
    }

    public function testAnOrderTheServerDidNotKeepFails(): void
    {
        $this->displayOrder = 'Dvd';
        $this->keeps = false;
        $orders = $this->orders();
        $show = self::assertSucceeded($orders->shows($this->connection('emby'), self::BASE, ['s1']))[0];

        $set = $orders->setOrder($this->connection('emby'), self::BASE, $show, 'Absolute');

        self::assertFailed($set);
        self::assertSame('Emby kept DVD for Lanternfish (2019) rather than Absolute.', $set->getMessage());
    }

    public function testAnOrderTheServerDoesNotOfferIsNeverSent(): void
    {
        $orders = $this->orders();
        $show = self::assertSucceeded($orders->shows($this->connection('emby'), self::BASE, ['s1']))[0];
        $this->requests = [];

        $refused = $orders->setOrder($this->connection('emby'), self::BASE, $show, 'storyArc');
        self::assertFailed($refused);
        self::assertSame([], $this->requests);
        self::assertSame('Emby no longer lists this order for Lanternfish (2019).', $refused->getMessage(), 'The refusal speaks of the orders the server lists, in the words Set in Plex uses.');
    }

    public function testEachEpisodeIsNamedByTheProvidersEpisodeItShowsAndKeepsItsFiles(): void
    {
        $show = new ServerShow('s1', 's1', 'Lanternfish', 2019, 'lib-1', 'Series', '', [], '', null, 3, numbersByFile: true);

        $episodes = self::assertSucceeded($this->orders()->episodes($this->connection('jellyfin'), self::BASE, $show));

        self::assertEquals([
            new ServerEpisode('e1', 1, 1, 'tmdb://501', 'Pilot', '2019-04-02', ['tmdb' => ['501'], 'tvdb' => ['701']], ['/media/Lanternfish/S01E01.mkv'], true),
            new ServerEpisode('e2', 1, 2, 'tvdb://702', 'Deep Water', null, ['tvdb' => ['702']], ['/media/Lanternfish/S01E02.mkv', '/media/Lanternfish/S01E02 - 4K.mkv'], true),
            new ServerEpisode('e3', 1, 3, 'local://e3', 'Episode 3', null, [], [], true),
        ], $episodes);
        self::assertStringStartsWith('GET ' . self::BASE . '/Shows/s1/Episodes?UserId=admin&Fields=ProviderIds', $this->requests[1]);
        self::assertTrue($episodes[0]->matched());
        self::assertFalse($episodes[2]->matched());
    }

    /**
     * Emby answers a user one item of an episode that has two files, and that item names only its own
     * file, as Emby 4.9.5.0 does on the lab, so the second file would read as one Emby does not hold.
     * Asked as no user, it answers an item for each file.
     */
    public function testEmbyIsAskedAsNoUserSoEachVersionOfAnEpisodeIsListed(): void
    {
        $show = self::assertSucceeded($this->orders()->shows($this->connection('emby'), self::BASE, ['s1']))[0];
        $this->requests = [];

        self::assertSucceeded($this->orders()->episodes($this->connection('emby'), self::BASE, $show));

        self::assertSame(['GET ' . self::BASE . '/Shows/s1/Episodes?Fields=ProviderIds%2CPath%2CMediaSources%2CPremiereDate&EnableImages=false&EnableUserData=false'], $this->requests);
    }

    public function testTheEpisodesOfAnotherFolderMatchedToTheSameShowAreLeftOut(): void
    {
        $this->folded = true;
        $show = new ServerShow('s1', 's1', 'Lanternfish', 2019, 'lib-1', 'Series', '', [], '', null, 3, numbersByFile: true);

        $episodes = self::assertSucceeded($this->orders()->episodes($this->connection('jellyfin'), self::BASE, $show));

        self::assertSame(['e1', 'e2', 'e3'], array_map(static fn(ServerEpisode $episode): string => $episode->remoteId, $episodes));
    }

    public function testTheServerListsNoOrderAndNumbersByFile(): void
    {
        $orders = $this->orders();
        $show = new ServerShow('s1', 's1', 'Lanternfish', 2019, 'lib-1', 'Series', '', [], '', null, 3, numbersByFile: true);

        self::assertTrue($orders->numbersEpisodesByFile());
        self::assertSame(['jellyfin', 'emby'], $orders->types());
        self::assertFailed($orders->inOrder($this->connection('jellyfin'), self::BASE, $show, ''));
        self::assertSame([], $this->requests);
        self::assertSame('server-1', self::assertSucceeded($orders->serverId($this->connection('jellyfin'), self::BASE)));
    }

    public function testARefreshKeepsWhatTheServerHolds(): void
    {
        $show = new ServerShow('s1', 's1', 'Lanternfish', 2019, 'lib-1', 'Series', '', [], '', null, 3, numbersByFile: true);

        self::assertNotFailed($this->orders()->refresh($this->connection('emby'), self::BASE, $show));

        self::assertSame(['POST ' . self::BASE . '/Items/s1/Refresh?Recursive=true&MetadataRefreshMode=FullRefresh&ImageRefreshMode=Default&ReplaceAllMetadata=false&ReplaceAllImages=false'], $this->requests);
    }

    private function orders(): JellyfinFamilyShowOrders
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(fn(string $url): array => $this->answer('GET', $url, null));
        $http->method('request')->willReturnCallback(fn(string $method, string $url, array $headers = [], array|string|null $body = null): array => $this->answer($method, $url, is_string($body) ? $body : null));

        return new JellyfinFamilyShowOrders(new JellyfinFamilyApiClient(new SpyLogger(), $http), new JellyfinFamilyItemEditor($http));
    }

    /** @return array{ok: bool, status: int, body: string, error: string|null, errno: int, content_type: string} */
    private function answer(string $method, string $url, ?string $body): array
    {
        $this->requests[] = $method . ' ' . $url;
        $path = substr($url, strlen(self::BASE));
        if ($method === 'POST') {
            if (str_ends_with(parse_url($path, PHP_URL_PATH) ?: '', '/Refresh')) {
                return self::response('', 204);
            }
            $this->posted[basename($path)] = $body ?? '';
            $sent = json_decode($body ?? '', true);
            if ($this->keeps && is_array($sent)) {
                $this->displayOrder = Cast::toString($sent['DisplayOrder'] ?? '');
            }

            return self::response('', 204);
        }
        $whole = (string) json_encode(['Name' => 'Lanternfish', 'Id' => 's1', 'Overview' => 'About fish.', 'Type' => 'Series', 'ProviderIds' => ['Tvdb' => '123'], 'People' => []] + ($this->displayOrder === '' ? [] : ['DisplayOrder' => $this->displayOrder]));

        return match (true) {
            $path === '/System/Info/Public'           => self::response('{"Id":"server-1"}'),
            $path === '/Users'                        => self::response('[{"Id":"admin","Policy":{"IsAdministrator":true,"IsDisabled":false}}]'),
            $path === '/Library/VirtualFolders'       => self::response('[{"ItemId":"lib-1","Name":"Series"}]'),
            str_starts_with($path, '/Items/s1/Ancestors') => self::response('[{"Id":"f1","Type":"Folder"},{"Id":"lib-1","Type":"CollectionFolder"}]'),
            str_starts_with($path, '/Items?')         => self::response((string) json_encode(['Items' => [
                ['Id' => 's1', 'Type' => 'Series', 'Name' => 'Lanternfish', 'ProductionYear' => 2019, 'RecursiveItemCount' => 24, 'Etag' => 'e', 'ProviderIds' => ['Tvdb' => '123']] + ($this->displayOrder === '' ? [] : ['DisplayOrder' => $this->displayOrder]),
            ]])),
            str_starts_with($path, '/Shows/s1/Episodes') => self::response((string) json_encode(['Items' => [
                ['Id' => 'e1', 'Name' => 'Pilot', 'ParentIndexNumber' => 1, 'IndexNumber' => 1, 'PremiereDate' => '2019-04-02T00:00:00.0000000Z', 'ProviderIds' => ['Tmdb' => '501', 'Tvdb' => '701'], 'Path' => '/media/Lanternfish/S01E01.mkv'],
                ['Id' => 'e2', 'Name' => 'Deep Water', 'ParentIndexNumber' => 1, 'IndexNumber' => 2, 'ProviderIds' => ['Tvdb' => '702'], 'Path' => '/media/Lanternfish/S01E02.mkv',
                    'MediaSources' => [['Path' => '/media/Lanternfish/S01E02.mkv'], ['Path' => '/media/Lanternfish/S01E02 - 4K.mkv']]],
                ['Id' => 'e3', 'Name' => 'Episode 3', 'ParentIndexNumber' => 1, 'IndexNumber' => 3, 'ProviderIds' => []],
                ...($this->folded ? [
                    ['Id' => 'e9', 'SeriesId' => 's2', 'Name' => 'Pilot', 'ParentIndexNumber' => 1, 'IndexNumber' => 1, 'ProviderIds' => ['Tvdb' => '701'], 'Path' => '/media/Lanternfish (2021)/S01E01.mkv'],
                ] : []),
            ]])),
            str_starts_with($path, '/Items/s1'), str_starts_with($path, '/Users/admin/Items/s1') => self::response($whole),
            default                                   => self::response('', 404),
        };
    }

    /** @return array{ok: bool, status: int, body: string, error: string|null, errno: int, content_type: string} */
    private static function response(string $body, int $status = 200): array
    {
        return ['ok' => $status < 300, 'status' => $status, 'body' => $body, 'error' => null, 'errno' => 0, 'content_type' => 'application/json'];
    }

    private function connection(string $type): Connection
    {
        return new Connection($type . '-1', ucfirst($type), $type, true, 'jf', 8096, false, '', 'owner-key', '');
    }
}
