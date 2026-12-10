<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\MetadataLocks;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\MetadataLocks\JellyfinFamilyItemEditor;
use App\Connections\Jellyfin\MetadataLocks\JellyfinFamilyMetadataLocks;
use App\Connections\Registry\Connection;
use App\Core\Http\HttpClient;
use App\MediaServer\MetadataLocks\LockField;
use App\MediaServer\MetadataLocks\LockItem;
use App\MediaServer\MetadataLocks\LockItemKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;

/**
 * The requests the metadata locks of Jellyfin and Emby take and give. A lock is set by posting the
 * whole item back, because `POST /Items/{id}` empties every field the request leaves out.
 */
final class JellyfinFamilyMetadataLocksTest extends TestCase
{
    use AssertsResults;

    private const string BASE = 'http://jf:8096';

    /** @var list<string> every request, as "METHOD url" */
    private array $requests = [];

    /** @var array<array-key, string> the body of every post, by the item's id */
    private array $posted = [];

    /** @var array<array-key, string> each whole item as the server answers it, by id */
    private array $whole = [];

    private int $postStatus = 204;

    protected function setUp(): void
    {
        $this->whole['e1'] = <<<'JSON'
            {"Name":"Deep Water","Id":"e1","Overview":"They dive.","Type":"Episode","SeriesId":"s1","SeasonId":"n1","IndexNumber":1,"ParentIndexNumber":2,"CommunityRating":7.0,"ProviderIds":{},"People":[],"UserData":{"Played":true,"PlayCount":2},"LockedFields":["Genres"],"LockData":false,"Path":"/media/Show/S02E01.mkv"}
            JSON;
        $this->whole['s1'] = <<<'JSON'
            {"Name":"Lanternfish","Id":"s1","Overview":"About fish.","Type":"Series","DisplayOrder":"absolute","ProviderIds":{"Tvdb":"123"},"LockedFields":["Name","Genres","overview"],"LockData":false}
            JSON;
        $this->whole['218242'] = <<<'JSON'
            {"Name":"Deep Water","Id":"218242","Overview":"They dive.","Type":"Episode","ProviderIds":{"Tvdb":"9"},"LockedFields":[],"LockData":false}
            JSON;
    }

    public function testALockOnJellyfinPostsTheWholeItemWithNameAndOverviewAdded(): void
    {
        self::assertNotFailed($this->locks()->set($this->connection('jellyfin'), self::BASE, '', LockItemKind::Episode, ['e1'], [LockField::Title, LockField::Summary], true));

        self::assertSame([
            'GET ' . self::BASE . '/Users',
            'GET ' . self::BASE . '/Items/e1?userId=admin',
            'POST ' . self::BASE . '/Items/e1',
        ], $this->requests);
        $expected = str_replace('"LockedFields":["Genres"]', '"LockedFields":["Genres","Name","Overview"]', $this->whole['e1']);
        self::assertSame(trim($expected), $this->posted['e1'], 'Every field goes back as the server answered it, an empty object and a rating of 7.0 included, and only the list of locks changes.');
    }

    public function testEmbyIsReadAsItsUserAndANumericIdStaysText(): void
    {
        self::assertNotFailed($this->locks()->set($this->connection('emby'), self::BASE, '', LockItemKind::Episode, ['218242'], [LockField::Title], true));

        self::assertSame('GET ' . self::BASE . '/Users/admin/Items/218242', $this->requests[1]);
        self::assertStringContainsString('"LockedFields":["Name"]', $this->posted['218242'] ?? '');
    }

    public function testAnUnlockTakesOutOnlyTheNamedFieldsWhateverTheirCase(): void
    {
        self::assertNotFailed($this->locks()->set($this->connection('jellyfin'), self::BASE, '', LockItemKind::Show, ['s1'], [LockField::Title, LockField::Summary], false));

        self::assertStringContainsString('"LockedFields":["Genres"]', $this->posted['s1']);
        self::assertStringContainsString('"DisplayOrder":"absolute"', $this->posted['s1'], 'The order goes back as it was read.');
    }

    public function testAnItemThatHoldsTheChangeAlreadyIsNotPosted(): void
    {
        self::assertNotFailed($this->locks()->set($this->connection('jellyfin'), self::BASE, '', LockItemKind::Show, ['s1'], [LockField::Title], true));

        self::assertSame([], $this->posted);
    }

    public function testAPostTheServerRefusesFailsTheRequest(): void
    {
        $this->postStatus = 400;

        $set = $this->locks()->set($this->connection('emby'), self::BASE, '', LockItemKind::Episode, ['218242'], [LockField::Title], true);

        self::assertFailed($set);
        self::assertSame('Emby answered with an error of its own.', $set->getMessage(), 'A refused post is an answer, so the line says so rather than that the server was silent.');
    }

    public function testARequestThatNamesNoItemIsNeverSent(): void
    {
        self::assertFailed($this->locks()->set($this->connection('jellyfin'), self::BASE, '', LockItemKind::Episode, ['e1', ' '], [LockField::Title], true));
        self::assertSame([], $this->requests);
    }

    public function testItemsAreReadInOneListingWithTheirLocksFilesAndParents(): void
    {
        $items = self::assertSucceeded($this->locks()->items($this->connection('jellyfin'), self::BASE, ['e1', 's1', 'n1', 'm1', 'gone']));

        self::assertCount(2, $this->requests);
        self::assertStringStartsWith('GET ' . self::BASE . '/Items?Ids=e1%2Cs1%2Cn1%2Cm1%2Cgone&Fields=', $this->requests[1]);
        self::assertStringContainsString('Settings', $this->requests[1], 'Neither server answers the locks of a listing without it.');
        self::assertStringContainsString('UserId=admin', $this->requests[1]);
        self::assertEquals([
            'e1' => new LockItem('e1', LockItemKind::Episode, '', 'key-e1', 'Deep Water', 'They dive.', [LockField::Summary], 'n1', 's1', ['/media/Show/S02E01.mkv', '/media/Show/S02E01 - 4K.mkv'], 2, 1, 0, false),
            's1' => new LockItem('s1', LockItemKind::Show, '', 'key-s1', 'Lanternfish', 'About fish.', [LockField::Title, LockField::Summary], '', 's1', [], 0, 0, 24, true),
            'n1' => new LockItem('n1', LockItemKind::Season, '', 'key-n1', 'Season 2', '', [], '', 's1', [], 0, 2, 12, true),
            'm1' => new LockItem('m1', LockItemKind::Movie, '', 'key-m1', 'Film', 'About the film', [LockField::Title, LockField::Summary], '', 'm1', ['/media/Film.mkv'], 0, 0, 0, true),
        ], $items, 'An episode with no ID of a provider is not known, a season with none is, and a lock of the whole item holds both fields.');
    }

    public function testAServerIsToldByItsOwnIdAndBothTypesAreServed(): void
    {
        self::assertSame('server-1', self::assertSucceeded($this->locks()->serverId($this->connection('jellyfin'), self::BASE)));
        self::assertSame(['jellyfin', 'emby'], $this->locks()->types());
    }

    private function locks(): JellyfinFamilyMetadataLocks
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(fn(string $url): array => $this->answer('GET', $url, null));
        $http->method('request')->willReturnCallback(fn(string $method, string $url, array $headers = [], array|string|null $body = null): array => $this->answer($method, $url, is_string($body) ? $body : null));

        return new JellyfinFamilyMetadataLocks(new JellyfinFamilyApiClient(new SpyLogger(), $http), new JellyfinFamilyItemEditor($http));
    }

    /** @return array{ok: bool, status: int, body: string, error: string|null, errno: int, content_type: string} */
    private function answer(string $method, string $url, ?string $body): array
    {
        $this->requests[] = $method . ' ' . $url;
        $path = substr($url, strlen(self::BASE));
        if ($method === 'POST') {
            $this->posted[basename($path)] = $body ?? '';

            return self::response('', $this->postStatus);
        }

        return match (true) {
            $path === '/System/Info/Public' => self::response('{"Id":"server-1"}'),
            $path === '/Users'              => self::response('[{"Id":"admin","Policy":{"IsAdministrator":true,"IsDisabled":false}}]'),
            str_starts_with($path, '/Items?') => self::response(self::listing()),
            default                         => self::response($this->whole[(string) preg_replace('#^.*/Items/([^?]+).*$#', '$1', $path)] ?? '', isset($this->whole[(string) preg_replace('#^.*/Items/([^?]+).*$#', '$1', $path)]) ? 200 : 404),
        };
    }

    private static function listing(): string
    {
        return (string) json_encode(['Items' => [
            ['Id' => 'e1', 'Type' => 'Episode', 'Name' => 'Deep Water', 'Overview' => 'They dive.', 'PresentationUniqueKey' => 'key-e1', 'SeriesId' => 's1', 'SeasonId' => 'n1', 'ParentIndexNumber' => 2, 'IndexNumber' => 1,
                'ProviderIds' => ['Tvdb' => ''], 'LockedFields' => ['Overview', 'Genres'], 'LockData' => false, 'Path' => '/media/Show/S02E01.mkv',
                'MediaSources' => [['Path' => '/media/Show/S02E01.mkv'], ['Path' => '/media/Show/S02E01 - 4K.mkv']]],
            ['Id' => 's1', 'Type' => 'Series', 'Name' => 'Lanternfish', 'Overview' => 'About fish.', 'PresentationUniqueKey' => 'key-s1', 'RecursiveItemCount' => 24, 'ProviderIds' => ['Tvdb' => '123'], 'LockedFields' => ['name', 'Overview']],
            ['Id' => 'n1', 'Type' => 'Season', 'Name' => 'Season 2', 'PresentationUniqueKey' => 'key-n1', 'SeriesId' => 's1', 'IndexNumber' => 2, 'ChildCount' => 12],
            ['Id' => 'm1', 'Type' => 'Movie', 'Name' => 'Film', 'Overview' => 'About the film', 'PresentationUniqueKey' => 'key-m1', 'ProviderIds' => ['Tmdb' => '5'], 'LockedFields' => [], 'LockData' => true, 'Path' => '/media/Film.mkv'],
            ['Id' => 'f1', 'Type' => 'Folder', 'Name' => 'Not an item with locks'],
        ]]);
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
