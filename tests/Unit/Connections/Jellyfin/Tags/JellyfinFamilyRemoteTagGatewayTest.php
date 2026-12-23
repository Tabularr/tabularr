<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Tags;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Tags\JellyfinFamilyRemoteTagGateway;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\TitleTags\Remote\RemoteTagApplyOutcome;
use App\Library\TitleTags\Remote\RemoteTagConnection;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagItem;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\RemoteTagSnapshot;
use PHPUnit\Framework\TestCase;

/**
 * Sync Title Tags reaches Jellyfin and Emby through this gateway, as it reaches Plex through its
 * own: a tag is keyed by its name, written into each movie or series item on its own, and what
 * the server holds afterwards is reported, so a tag the server did not keep is no change.
 */
final class JellyfinFamilyRemoteTagGatewayTest extends TestCase
{
    public function testItServesJellyfinAndEmbyAndItsMembershipComesFromTheLibrarySync(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('u1'));
        $api->method('getTagNames')->willReturn(Result::successWithArray(['family']));
        $gateway = new JellyfinFamilyRemoteTagGateway($api);

        self::assertSame(['jellyfin', 'emby'], $gateway->types());
        self::assertTrue($gateway->membershipComesFromLibrarySync());
        $tag = $gateway->ensureRemoteTag(self::target('emby'), '', ' Kids ')->getValue();
        self::assertSame(['Kids', 'Kids'], [$tag->key, $tag->label], 'a tag the server does not have yet keeps the spelling it was given');
    }

    /**
     * The title editor names a media server's tag by its name in lowercase, and Jellyfin and Emby
     * store the spelling an update sends, so a tag the server holds already is written as the
     * server spells it, and what the server holds afterwards still reads under the key it was
     * asked by. Measured on the lab on 2026-12-08, where "Lab From Jellyfin" came back as
     * "lab from jellyfin" before this.
     */
    public function testATagTheServerHoldsAlreadyIsWrittenInItsSpelling(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('u1'));
        $api->expects(self::once())->method('getTagNames')->with('http://jf:8096', 'key', false, 'u1')->willReturn(Result::successWithArray(['family', 'Lab From Jellyfin']));
        $api->expects(self::once())->method('updateItemTags')
            ->with('http://jf:8096', 'key', false, 'u1', 'abc', 'Lab From Jellyfin', true)
            ->willReturn(Result::successWithArray(['family', 'Lab From Jellyfin']));
        $gateway = new JellyfinFamilyRemoteTagGateway($api);

        $tag = $gateway->ensureRemoteTag(self::target('jellyfin'), 'lab from jellyfin', '')->getValue();
        self::assertInstanceOf(RemoteTagIdentity::class, $tag);
        self::assertSame(['lab from jellyfin', 'Lab From Jellyfin'], [$tag->key, $tag->label]);

        $outcome = $gateway->apply(self::target('jellyfin'), $tag, [new RemoteTagItem(1, 'abc', 'lib', 'series')], RemoteTagOperation::Add)->getValue();
        self::assertSame([1], $outcome->keptTitleIds());
        self::assertSame(['family', 'lab from jellyfin'], $outcome->reported[0]->tagKeys);
    }

    /**
     * The first read of the server after the update reads the items by their ids, 200 a request,
     * and says for each item it answered whether it holds the tag, in any letter case. An item the
     * answer leaves out is unread, and a request that fails fails the read.
     */
    public function testAReadBackReadsTheItemsByTheirIdsAndLeavesOutAnItemNotAnswered(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('u1'));
        $asked = [];
        $api->method('getItemsByIds')->willReturnCallback(static function (string $b, string $t, array $ids) use (&$asked): Result {
            $asked[] = count($ids);

            return Result::successWithArray(array_values(array_filter([
                in_array('a', $ids, true) ? ['Id' => 'a', 'Tags' => ['Road Trip']] : null,
                in_array('b', $ids, true) ? ['Id' => 'b', 'TagItems' => [['Name' => 'road trip']]] : null,
                in_array('c', $ids, true) ? ['Id' => 'c', 'Tags' => ['Other']] : null,
            ])));
        });
        $items = [new RemoteTagItem(1, 'a', 'lib', 'movie'), new RemoteTagItem(2, 'b', 'lib', 'movie'), new RemoteTagItem(3, 'c', 'lib', 'movie'), new RemoteTagItem(4, 'gone', 'lib', 'movie')];
        foreach (range(1, 200) as $n) {
            $items[] = new RemoteTagItem(10 + $n, 'x' . $n, 'lib', 'movie');
        }

        $holds = (new JellyfinFamilyRemoteTagGateway($api))->readBack(self::target('jellyfin'), new RemoteTagIdentity('Road Trip', 'Road Trip'), $items);

        self::assertTrue($holds->isSuccess(), $holds->getMessage());
        self::assertSame(['a' => true, 'b' => true, 'c' => false], $holds->getValue());
        self::assertSame([200, 4], $asked);

        $failing = self::createStub(JellyfinFamilyApiClient::class);
        $failing->method('getAdministratorUserId')->willReturn(Result::successWithString('u1'));
        $failing->method('getItemsByIds')->willReturn(Result::runtimeFailure('HTTP 503 from the server', LogLevel::Warning));
        self::assertTrue((new JellyfinFamilyRemoteTagGateway($failing))->readBack(self::target('emby'), new RemoteTagIdentity('Road Trip', 'Road Trip'), $items)->isFailure());
    }

    /**
     * A read-back of several tags reads each item once and answers every tag from what it holds,
     * and each request's items are handed on before the next request.
     */
    public function testAReadBackOfSeveralTagsReadsEachItemOnce(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('u1'));
        $asked = [];
        $api->method('getItemsByIds')->willReturnCallback(static function (string $b, string $t, array $ids) use (&$asked): Result {
            $asked[] = count($ids);

            return Result::successWithArray(in_array('a', $ids, true)
                ? [['Id' => 'a', 'Tags' => ['Road Trip', 'Kids']], ['Id' => 'b', 'Tags' => ['kids']]]
                : [['Id' => 'last', 'Tags' => []]]);
        });
        $items = [new RemoteTagItem(1, 'a', 'lib', 'movie'), new RemoteTagItem(2, 'b', 'lib', 'movie')];
        foreach (range(1, 198) as $n) {
            $items[] = new RemoteTagItem(10 + $n, 'x' . $n, 'lib', 'movie');
        }
        $items[] = new RemoteTagItem(3, 'last', 'lib', 'movie');

        $answers = [];
        $read = (new JellyfinFamilyRemoteTagGateway($api))->readBackTags(
            self::target('emby'),
            [new RemoteTagIdentity('Road Trip', 'Road Trip'), new RemoteTagIdentity('Kids', 'Kids')],
            $items,
            static function (array $answer) use (&$answers, &$asked): Result {
                $answers[] = [count($asked), $answer];

                return Result::success();
            },
        );

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame([
            [1, ['Road Trip' => ['a' => true, 'b' => false], 'Kids' => ['a' => true, 'b' => true]]],
            [2, ['Road Trip' => ['last' => false], 'Kids' => ['last' => false]]],
        ], $answers);
        self::assertSame([200, 1], $asked);
    }

    public function testATagIsNotResolvedWhenTheCatalogCannotBeRead(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('u1'));
        $api->method('getTagNames')->willReturn(Result::runtimeFailure('HTTP 503 from the server', LogLevel::Warning));

        self::assertStringContainsString('HTTP 503', (new JellyfinFamilyRemoteTagGateway($api))->ensureRemoteTag(self::target('emby'), 'kids', '')->getMessage());
    }

    public function testAnAddWritesEachMovieAndSeriesAndReportsWhatTheServerHolds(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('u2'));
        $written = [];
        $api->method('updateItemTags')->willReturnCallback(static function (string $b, string $t, bool $emby, string $user, string $itemId, string $tag, bool $add) use (&$written): Result {
            $written[] = [$emby, $user, $itemId, $tag, $add];

            return match ($itemId) {
                // Another program can have written the tag in another spelling, which reads back under the key.
                '10' => Result::successWithArray(['family', 'KIDS']),
                // A server plugin that takes the tag straight off again.
                '11' => Result::successWithArray(['family']),
                default => Result::runtimeFailure('HTTP 500 from the server', LogLevel::Warning),
            };
        });
        $gateway = new JellyfinFamilyRemoteTagGateway($api);

        $outcome = $gateway->apply(self::target('emby'), new RemoteTagIdentity('Kids', 'Kids'), [
            new RemoteTagItem(1, '10', 'lib', 'series'),
            new RemoteTagItem(2, '11', 'lib', 'movie'),
            new RemoteTagItem(3, '12', 'lib', 'movie'),
            new RemoteTagItem(4, '13', 'lib', 'artist'),
        ], RemoteTagOperation::Add);

        self::assertSame([[true, 'u2', '10', 'Kids', true], [true, 'u2', '11', 'Kids', true], [true, 'u2', '12', 'Kids', true]], $written, 'a row of no known kind takes no tag');
        $value = $outcome->getValue();
        self::assertInstanceOf(RemoteTagApplyOutcome::class, $value);
        self::assertSame([1, 2], $value->acceptedTitleIds);
        self::assertSame([2], $value->revertedTitleIds);
        self::assertSame([1], $value->keptTitleIds());
        self::assertSame(['family', 'Kids'], $value->reported[0]->tagKeys);
        self::assertStringContainsString('HTTP 500', (string) $value->error);
        self::assertStringContainsString('1 title got no tag, because Tabularr sends a tag only to a movie, a series, or an album with an item ID.', (string) $value->error);
    }

    /** A music title here is an album, so its tag is written into the MusicAlbum item, as a movie's is. */
    public function testAnAlbumTakesItsTagOnTheAlbumItem(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('u1'));
        $api->expects(self::once())->method('updateItemTags')
            ->with('http://emby:8097/emby', 'key', true, 'u1', 'album-1', 'Road Trip', true)
            ->willReturn(Result::successWithArray(['Road Trip']));

        $outcome = (new JellyfinFamilyRemoteTagGateway($api))
            ->apply(self::target('emby'), new RemoteTagIdentity('Road Trip', 'Road Trip'), [new RemoteTagItem(7, 'album-1', 'music', 'album')], RemoteTagOperation::Add)
            ->getValue();

        self::assertSame([[7], null], [$outcome->keptTitleIds(), $outcome->error]);
    }

    public function testARemovalThatTheServerKeptIsNoRevert(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('u1'));
        $api->method('updateItemTags')->willReturn(Result::successWithArray(['family']));

        $outcome = (new JellyfinFamilyRemoteTagGateway($api))->apply(self::target('jellyfin'), new RemoteTagIdentity('Kids', 'Kids'), [new RemoteTagItem(1, 'abc', 'lib', 'movie')], RemoteTagOperation::Remove);
        self::assertTrue($outcome->isSuccess());

        self::assertSame([1], $outcome->getValue()->keptTitleIds());
        self::assertNull($outcome->getValue()->error);
    }

    public function testASnapshotIsTheCatalogAloneKeyedByName(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getAdministratorUserId')->willReturn(Result::successWithString('u1'));
        $api->expects(self::once())->method('getTagNames')->with('http://jf:8096', 'key', false, 'u1')->willReturn(Result::successWithArray(['family', 'Kids']));

        $snapshot = (new JellyfinFamilyRemoteTagGateway($api))->readSnapshot(self::target('jellyfin'))->getValue();

        self::assertInstanceOf(RemoteTagSnapshot::class, $snapshot);
        self::assertFalse($snapshot->complete);
        self::assertSame([['family', 'family', 'family'], ['Kids', 'Kids', 'Kids']], array_map(static fn(RemoteTagIdentity $tag): array => [$tag->key, $tag->label, $tag->catalogId()], $snapshot->catalog));
    }

    /** A server with no administrator that is on cannot be read for every title, so nothing is sent or read. */
    public function testAServerWithNoAdministratorFails(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getAdministratorUserId')->willReturn(Result::success('none'));
        $api->expects(self::never())->method('updateItemTags');

        $gateway = new JellyfinFamilyRemoteTagGateway($api);

        self::assertTrue($gateway->readSnapshot(self::target('jellyfin'))->isFailure());
        self::assertStringContainsString('has no administrator', $gateway->apply(self::target('jellyfin'), new RemoteTagIdentity('Kids', 'Kids'), [new RemoteTagItem(1, 'abc', 'lib', 'movie')], RemoteTagOperation::Add)->getMessage());
    }

    private static function target(string $type): RemoteTagConnection
    {
        return new RemoteTagConnection(9, $type, 'My ' . ucfirst($type), $type, $type === 'emby' ? 'http://emby:8097/emby' : 'http://jf:8096', 'key');
    }
}
