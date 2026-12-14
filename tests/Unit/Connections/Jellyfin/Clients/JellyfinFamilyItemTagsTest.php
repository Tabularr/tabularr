<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Clients;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The tag catalog and the item update of Jellyfin and Emby, in the shapes Jellyfin 10.11.11 and
 * Emby 4.9.5.0 answered on lab guests 1075 and 1076 on 2026-12-08.
 *
 * The item update replaces the whole item, so the client reads it whole, changes only its tags,
 * and posts every other field back as it read it, an empty object as an object.
 */
final class JellyfinFamilyItemTagsTest extends TestCase
{
    public function testJellyfinReadsItsCatalogFromTheFilters(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')
            ->with(self::stringStartsWith('http://jf:8096/Items/Filters?Recursive=true&IncludeItemTypes=Movie%2CSeries%2CMusicAlbum&UserId=u1'))
            ->willReturn(self::json(['Genres' => ['Drama'], 'Tags' => ['family', ' Family Night ', 'family'], 'Years' => [2020]]));

        $names = (new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http))->getTagNames('http://jf:8096', 'key', false, 'u1');
        self::assertTrue($names->isSuccess(), $names->getMessage());

        self::assertSame(['family', 'Family Night'], $names->getValue());
    }

    public function testEmbyReadsItsCatalogFromTags(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')
            ->with(self::stringStartsWith('http://emby:8097/emby/Tags?Recursive=true&IncludeItemTypes=Movie%2CSeries%2CMusicAlbum&UserId=u2'))
            ->willReturn(self::json(['Items' => [['Name' => 'Tabularr Probe', 'Id' => '7707']], 'TotalRecordCount' => 1]));

        $names = (new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http))->getTagNames('http://emby:8097/emby', 'key', true, 'u2');
        self::assertTrue($names->isSuccess(), $names->getMessage());

        self::assertSame(['Tabularr Probe'], $names->getValue());
    }

    /**
     * Jellyfin's item is read with `?userId=`, its `Tags` list gains the tag, every other field
     * goes back as read, `ImageBlurHashes: {}` as an object, and the answer is the read back.
     */
    public function testAJellyfinWriteChangesOnlyTheTagsAndAnswersWhatItReadsBack(): void
    {
        $item = '{"Name":"Show","Id":"abc","Tags":["family"],"LockedFields":[],"ImageBlurHashes":{},"CommunityRating":7.0,"People":[{"Name":"Ava"}]}';
        $after = '{"Name":"Show","Id":"abc","Tags":["family","Kids"]}';
        $posted = null;
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::exactly(2))->method('get')
            ->with('http://jf:8096/Items/abc?userId=u1')
            ->willReturnOnConsecutiveCalls(self::raw($item), self::raw($after));
        $http->expects(self::once())->method('request')
            ->with('POST', 'http://jf:8096/Items/abc')
            ->willReturnCallback(static function (string $method, string $url, array $headers, string $body) use (&$posted): array {
                $posted = $body;

                return ['body' => '', 'status' => 204, 'error' => ''];
            });

        $tags = (new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http))->updateItemTags('http://jf:8096', 'key', false, 'u1', 'abc', 'Kids', true);
        self::assertTrue($tags->isSuccess(), $tags->getMessage());

        self::assertSame(['family', 'Kids'], $tags->getValue());
        self::assertSame('{"Name":"Show","Id":"abc","Tags":["family","Kids"],"LockedFields":[],"ImageBlurHashes":{},"CommunityRating":7.0,"People":[{"Name":"Ava"}]}', $posted);
    }

    /** Emby's item is read for the user, and its `TagItems` lose the tag without letter case, the others kept whole. */
    public function testAnEmbyRemovalReadsTheUsersItemAndKeepsTheOtherTagItems(): void
    {
        $item = '{"Name":"Show","Id":"4844","TagItems":[{"Name":"Tabularr Probe","Id":7707},{"Name":"Kids","Id":7710}]}';
        $posted = null;
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::exactly(2))->method('get')
            ->with('http://emby:8097/emby/Users/u2/Items/4844')
            ->willReturnOnConsecutiveCalls(self::raw($item), self::raw('{"Id":"4844","TagItems":[{"Name":"Kids","Id":7710}]}'));
        $http->expects(self::once())->method('request')
            ->with('POST', 'http://emby:8097/emby/Items/4844')
            ->willReturnCallback(static function (string $method, string $url, array $headers, string $body) use (&$posted): array {
                $posted = $body;

                return ['body' => '', 'status' => 204, 'error' => ''];
            });

        $tags = (new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http))->updateItemTags('http://emby:8097/emby', 'key', true, 'u2', '4844', 'tabularr probe', false);
        self::assertTrue($tags->isSuccess(), $tags->getMessage());

        self::assertSame(['Kids'], $tags->getValue());
        self::assertSame('{"Name":"Show","Id":"4844","TagItems":[{"Name":"Kids","Id":7710}]}', $posted);
    }

    /** An item that carries the tag already, in any letter case, is not written. */
    public function testAnItemThatCarriesTheTagIsNotWritten(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->willReturn(self::raw('{"Id":"abc","Tags":["KIDS"]}'));
        $http->expects(self::never())->method('request');

        $tags = (new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http))->updateItemTags('http://jf:8096', 'key', false, 'u1', 'abc', 'Kids', true);
        self::assertTrue($tags->isSuccess(), $tags->getMessage());

        self::assertSame(['KIDS'], $tags->getValue());
    }

    /** A write the server refuses is a failure, and nothing is read back. */
    public function testARefusedWriteFails(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->willReturn(self::raw('{"Id":"abc","Tags":[]}'));
        $http->expects(self::once())->method('request')->willReturn(['body' => 'bad', 'status' => 400, 'error' => '']);

        $tags = (new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http))->updateItemTags('http://jf:8096', 'key', false, 'u1', 'abc', 'Kids', true);

        self::assertTrue($tags->isFailure());
        self::assertStringContainsString('HTTP 400', $tags->getMessage());
    }

    /**
     * @param array<string, mixed> $body
     * @return array{body: string, status: int, error: string, headers: array<string, string>, ok: bool, content_type: string}
     */
    private static function json(array $body): array
    {
        return self::raw((string) json_encode($body));
    }

    /** @return array{body: string, status: int, error: string, headers: array<string, string>, ok: bool, content_type: string} */
    private static function raw(string $body): array
    {
        return ['body' => $body, 'status' => 200, 'error' => '', 'headers' => [], 'ok' => true, 'content_type' => 'application/json'];
    }
}
