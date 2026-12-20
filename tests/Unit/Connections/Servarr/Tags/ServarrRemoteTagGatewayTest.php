<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Tags;

use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Tags\ServarrRemoteTagGateway;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Library\TitleTags\Remote\RemoteAutoTagRule;
use App\Library\TitleTags\Remote\RemoteTagApplyOutcome;
use App\Library\TitleTags\Remote\RemoteTagConnection;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagItem;
use App\Library\TitleTags\Remote\RemoteTagItemState;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * The Sonarr, Radarr and Lidarr write path: which tag it addresses, and what it does
 * with a chunk the instance refuses.
 *
 * The tag client is a double because the behavior under test is the gateway's, not the
 * HTTP shape, which the contract fixtures cover.
 */
final class ServarrRemoteTagGatewayTest extends TestCase
{
    private const array CATALOG = ['id' => [208 => 'anime'], 'full' => []];
    private const string COPY = '/local/ANIME-DUB/Show';
    private const string ORIGINAL = '/local/ANIME/Show';
    private const string ELSEWHERE = 'Sonarr holds series 53 at "/remote/ANIME/Show", which is another folder than "/local/ANIME-DUB/Show".';

    /**
     * A copy sends nothing, so a release profile or indexer tied to the tag never reaches the
     * series of the other folder. The original and the lone title are sent in one request,
     * and only the shared id is read, with the connection's path mappings.
     */
    public function testACopyIsNotSentAndTheOriginalIs(): void
    {
        $holder = $this->createMock(ServarrTitleHolder::class);
        $holder->expects(self::once())->method('whereHeld')
            ->with(
                self::callback(static fn(ServarrContext $context): bool => $context->getPathMappings() === [['remote' => '/remote', 'local' => '/local']]),
                53,
                [10 => self::COPY, 11 => self::ORIGINAL],
            )
            ->willReturn(Result::successWithArray([10 => self::ELSEWHERE, 11 => null]));
        $client = $this->createMock(ServarrTagClient::class);
        $client->expects(self::once())->method('applyTag')
            ->with(self::isInstanceOf(ServarrContext::class), 208, [53, 60], 'add')
            ->willReturn(Result::successWithArray([], 'Added.'));

        $outcome = $this->applied($this->gateway($client, $holder), self::copyAndOriginal());

        self::assertSame([11, 12], $outcome->acceptedTitleIds);
        self::assertSame([10 => self::ELSEWHERE], $outcome->heldElsewhere);
        self::assertNull($outcome->error);
    }

    /** A push that reaches only copies sends no request at all. */
    public function testAPushOfOnlyCopiesSendsNothing(): void
    {
        $holder = self::createStub(ServarrTitleHolder::class);
        $holder->method('whereHeld')->willReturn(Result::successWithArray([10 => self::ELSEWHERE]));
        $client = $this->createMock(ServarrTagClient::class);
        $client->expects(self::never())->method('applyTag');

        $outcome = $this->applied($this->gateway($client, $holder), [self::copyAndOriginal()[0]]);

        self::assertSame([], $outcome->acceptedTitleIds);
        self::assertSame([10 => self::ELSEWHERE], $outcome->heldElsewhere);
    }

    /** An unanswered read sends neither title of the shared id and keeps both owed. */
    public function testAnUnansweredReadKeepsBothTitlesOfTheSharedIdOwed(): void
    {
        $holder = self::createStub(ServarrTitleHolder::class);
        $holder->method('whereHeld')->willReturn(Result::dependencyFailure('Sonarr did not answer series 53: timed out'));
        $client = $this->createMock(ServarrTagClient::class);
        $client->expects(self::once())->method('applyTag')
            ->with(self::isInstanceOf(ServarrContext::class), 208, [60], 'add')
            ->willReturn(Result::successWithArray([], 'Added.'));

        $outcome = $this->applied($this->gateway($client, $holder), self::copyAndOriginal());

        self::assertSame([12], $outcome->acceptedTitleIds);
        self::assertSame([], $outcome->heldElsewhere);
        self::assertSame('Sonarr did not answer series 53: timed out', $outcome->error);
    }

    /** A series Sonarr no longer holds is sent as before, and a refused chunk reports it. */
    public function testAnItemTheServiceNoLongerHoldsIsSentAsBefore(): void
    {
        $holder = self::createStub(ServarrTitleHolder::class);
        $holder->method('whereHeld')->willReturn(Result::noOp('Sonarr no longer holds series 53.'));
        $client = $this->createMock(ServarrTagClient::class);
        $client->expects(self::once())->method('applyTag')
            ->with(self::isInstanceOf(ServarrContext::class), 208, [53, 60], 'add')
            ->willReturn(Result::successWithArray([], 'Added.'));

        $outcome = $this->applied($this->gateway($client, $holder), self::copyAndOriginal());

        self::assertSame([10, 11, 12], $outcome->acceptedTitleIds);
        self::assertSame([], $outcome->heldElsewhere);
    }

    /** A Lidarr artist is shared by its albums by design, so none is read by its folder. */
    public function testALidarrArtistIsNotRead(): void
    {
        $holder = $this->createMock(ServarrTitleHolder::class);
        $holder->expects(self::never())->method('whereHeld');
        $client = self::createStub(ServarrTagClient::class);
        $client->method('applyTag')->willReturn(Result::successWithArray([], 'Added.'));

        $outcome = $this->applied($this->gateway($client, $holder), self::copyAndOriginal(), 'lidarr');

        self::assertSame([10, 11, 12], $outcome->acceptedTitleIds);
    }

    /**
     * A Radarr whose database was restored or rebuilt gives its ids to other movies, and the rows
     * Tabularr holds name the earlier ones until the next Scan & Update. The tag goes only to an
     * id that still names the title, which the id of the title at its provider tells.
     */
    public function testAnIdThatNowNamesAnotherTitleIsNotSent(): void
    {
        $items = $this->createMock(ServarrItemClient::class);
        $items->expects(self::once())->method('readItems')
            ->with(self::isInstanceOf(ServarrContext::class), [3, 4])
            ->willReturn([3 => ['id' => 3, 'tmdbId' => 999, 'title' => 'Another Movie'], 4 => ['id' => 4, 'tmdbId' => 604]]);
        $client = $this->createMock(ServarrTagClient::class);
        $client->expects(self::once())->method('applyTag')
            ->with(self::isInstanceOf(ServarrContext::class), 208, [4], 'add')
            ->willReturn(Result::successWithArray([], 'Added.'));

        $outcome = $this->applied($this->gateway($client, items: $items), [
            new RemoteTagItem(20, '3', titlePath: '/local/Movies/First (2001)', externalId: '603'),
            new RemoteTagItem(21, '4', titlePath: '/local/Movies/Second (2002)', externalId: '604'),
        ], 'radarr');

        self::assertSame([21], $outcome->acceptedTitleIds);
        self::assertSame([], $outcome->heldElsewhere);
        self::assertSame(
            NameMark::fromStars('Sonarr holds another movie under ID 3 than the one Tabularr read there, so the tag was not sent to it. Run *Scan & Update* to read Sonarr again.'),
            $outcome->error,
        );
    }

    /** A push whose every id names another title sends no request, and says how many. */
    public function testAPushOfOnlyIdsThatNameOtherTitlesSendsNothing(): void
    {
        $items = self::createStub(ServarrItemClient::class);
        $items->method('readItems')->willReturn([3 => ['id' => 3, 'tvdbId' => 1], 4 => ['id' => 4, 'tvdbId' => 2]]);
        $client = $this->createMock(ServarrTagClient::class);
        $client->expects(self::never())->method('applyTag');

        $outcome = $this->applied($this->gateway($client, items: $items), [
            new RemoteTagItem(20, '3', externalId: '603'),
            new RemoteTagItem(21, '4', externalId: '604'),
        ]);

        self::assertSame([], $outcome->acceptedTitleIds);
        self::assertSame(
            NameMark::fromStars('Sonarr holds other series under 2 of the IDs Tabularr read there, so the tag was not sent to them. Run *Scan & Update* to read Sonarr again.'),
            $outcome->error,
        );
    }

    /** A read that goes unanswered, and an id the app no longer holds, send nothing for that id and keep it owed. */
    public function testAnIdThatCannotBeReadOrIsGoneIsNotSent(): void
    {
        $items = self::createStub(ServarrItemClient::class);
        $items->method('readItems')->willReturn([3 => null, 4 => false, 5 => ['id' => 5, 'tvdbId' => 605]]);
        $client = $this->createMock(ServarrTagClient::class);
        $client->expects(self::once())->method('applyTag')
            ->with(self::isInstanceOf(ServarrContext::class), 208, [5], 'add')
            ->willReturn(Result::successWithArray([], 'Added.'));

        $outcome = $this->applied($this->gateway($client, items: $items), [
            new RemoteTagItem(20, '3', externalId: '603'),
            new RemoteTagItem(21, '4', externalId: '604'),
            new RemoteTagItem(22, '5', externalId: '605'),
        ]);

        self::assertSame([22], $outcome->acceptedTitleIds);
        self::assertSame('Sonarr did not answer 1 of the series the tag goes to. Sonarr no longer holds series 4.', $outcome->error);
    }

    /** A Lidarr artist is told by its MusicBrainz id, whatever its case, and every album of the artist goes with it. */
    public function testALidarrArtistIsToldByItsMusicBrainzId(): void
    {
        $items = self::createStub(ServarrItemClient::class);
        $items->method('readItems')->willReturn([
            7 => ['id' => 7, 'foreignArtistId' => 'AAAA-1111'],
            8 => ['id' => 8, 'foreignArtistId' => 'cccc-3333'],
        ]);
        $client = $this->createMock(ServarrTagClient::class);
        $client->expects(self::once())->method('applyTag')
            ->with(self::isInstanceOf(ServarrContext::class), 208, [7], 'add')
            ->willReturn(Result::successWithArray([], 'Added.'));

        $outcome = $this->applied($this->gateway($client, items: $items), [
            new RemoteTagItem(30, '7', externalId: 'aaaa-1111'),
            new RemoteTagItem(31, '7', externalId: 'aaaa-1111'),
            new RemoteTagItem(32, '8', externalId: 'bbbb-2222'),
        ], 'lidarr');

        self::assertSame([30, 31], $outcome->acceptedTitleIds);
        self::assertStringContainsString('holds another artist under ID 8', (string) $outcome->error);
    }

    /** A title with no id of its provider is told by its folder, as a copy is. */
    public function testATitleWithNoProviderIdIsReadByItsFolder(): void
    {
        $holder = $this->createMock(ServarrTitleHolder::class);
        $holder->expects(self::once())->method('whereHeld')
            ->with(self::isInstanceOf(ServarrContext::class), 60, [12 => '/local/TV/Lone'])
            ->willReturn(Result::successWithArray([12 => 'Sonarr holds series 60 at "/remote/TV/Other", which is another folder than "/local/TV/Lone".']));
        $client = $this->createMock(ServarrTagClient::class);
        $client->expects(self::never())->method('applyTag');

        $outcome = $this->applied($this->gateway($client, $holder), [new RemoteTagItem(12, '60', titlePath: '/local/TV/Lone')]);

        self::assertSame([], $outcome->acceptedTitleIds);
        self::assertArrayHasKey(12, $outcome->heldElsewhere);
    }

    /** @param list<RemoteTagItem> $items */
    private function applied(ServarrRemoteTagGateway $gateway, array $items, string $type = 'sonarr'): RemoteTagApplyOutcome
    {
        $target = new RemoteTagConnection(1, $type, 'Sonarr', $type, 'http://localhost:8989', 'key', [['remote' => '/remote', 'local' => '/local']]);
        $applied = $gateway->apply($target, new RemoteTagIdentity('208', 'anime'), $items, RemoteTagOperation::Add);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        $outcome = $applied->getValue();
        self::assertInstanceOf(RemoteTagApplyOutcome::class, $outcome);

        return $outcome;
    }

    public function testMembershipDoesNotRequireTheLibrarySync(): void
    {
        self::assertFalse($this->gateway($this->client())->membershipComesFromLibrarySync());
    }

    public function testItServesTheTypesItsModuleDeclares(): void
    {
        self::assertSame(
            array_column(\App\Connections\Servarr\ServarrModule::descriptors(), 'type'),
            $this->gateway($this->client())->types(),
        );
    }

    public function testAKeyNamingATagTheInstanceNoLongerHasIsRefused(): void
    {
        // The bulk editor stores a nonexistent id and answers 202, so a mapping whose
        // remote tag was deleted would write a dangling id onto every title it reaches.
        $client = $this->createMock(ServarrTagClient::class);
        $client->method('getAllTagsMap')->willReturn(self::CATALOG);
        $client->method('hasCachedTags')->willReturn(true);
        $client->expects(self::once())->method('invalidate');

        $identity = $this->gateway($client)->ensureRemoteTag($this->target(), '999', 'anime');

        self::assertTrue($identity->isFailure());
        self::assertStringContainsString('999', $identity->getMessage());
        self::assertStringContainsString('Sonarr', $identity->getMessage());
    }

    public function testAKeyNamingAKnownIdResolvesToTheStoredLabel(): void
    {
        $client = $this->client();
        $client->method('getAllTagsMap')->willReturn(self::CATALOG);

        $identity = $this->gateway($client)->ensureRemoteTag($this->target(), '208', 'Anime');

        self::assertTrue($identity->isSuccess(), $identity->getMessage());
        /** @var RemoteTagIdentity $tag */
        $tag = $identity->getValue();
        self::assertSame('208', $tag->key);
        // The remote lowercases a label on create, so the stored one is reported.
        self::assertSame('anime', $tag->label);
    }

    /**
     * A tag id resolves against a fresh tag list, so the name a push compares is the one the app
     * answers now. A list cached before another instance took the address still says `anime`.
     */
    public function testAKeyResolvesAgainstAFreshTagList(): void
    {
        $fresh = false;
        $client = self::createStub(ServarrTagClient::class);
        $client->method('hasCachedTags')->willReturn(true);
        $client->method('invalidate')->willReturnCallback(static function () use (&$fresh): void {
            $fresh = true;
        });
        $client->method('getAllTagsMap')->willReturnCallback(static function () use (&$fresh): array {
            return $fresh ? ['id' => [208 => 'decoy'], 'full' => []] : self::CATALOG;
        });

        $identity = $this->gateway($client)->ensureRemoteTag($this->target(), '208', 'anime');

        self::assertTrue($identity->isSuccess(), $identity->getMessage());
        self::assertSame('decoy', $identity->getValue()->label);
    }

    public function testALabelKeyResolvesThroughTheCatalogRatherThanCreating(): void
    {
        $client = $this->createMock(ServarrTagClient::class);
        $client->method('findTagIdByLabel')->willReturn(208);
        $client->expects(self::never())->method('createTag');

        $identity = $this->gateway($client)->ensureRemoteTag($this->target(), 'anime', '');

        self::assertTrue($identity->isSuccess(), $identity->getMessage());
        self::assertSame('208', $identity->getValue()->key);
    }

    public function testAMappingNamingNoRemoteTagAtAllIsRefused(): void
    {
        $identity = $this->gateway($this->client())->ensureRemoteTag($this->target(), '', '');

        self::assertTrue($identity->isFailure());
    }

    public function testAnAcceptedChunkReportsEveryTitle(): void
    {
        $client = $this->client();
        $client->method('applyTag')->willReturn(Result::successWithArray([], 'Added.'));

        $applied = $this->gateway($client)->apply(
            $this->target(),
            new RemoteTagIdentity('208', 'anime'),
            [new RemoteTagItem(10, '101', null, null), new RemoteTagItem(11, '102', null, null)],
            RemoteTagOperation::Add,
        );

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        /** @var RemoteTagApplyOutcome $outcome */
        $outcome = $applied->getValue();
        self::assertSame([10, 11], $outcome->acceptedTitleIds);
        self::assertNull($outcome->error);
    }

    /** One Lidarr artist is one editor operand, and its answer reports on every title it covers. */
    public function testAnArtistSharedByTwoTitlesReportsBoth(): void
    {
        $client = $this->createMock(ServarrTagClient::class);
        $client->expects(self::once())->method('applyTag')
            ->with(self::isInstanceOf(ServarrContext::class), 208, [7], 'remove')
            ->willReturn(Result::successWithArray([7 => [208]], 'Removed.'));

        $applied = $this->gateway($client)->apply(
            $this->target(),
            new RemoteTagIdentity('208', 'anime'),
            [new RemoteTagItem(10, '7', null, null), new RemoteTagItem(11, '7', null, null)],
            RemoteTagOperation::Remove,
        );

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        /** @var RemoteTagApplyOutcome $outcome */
        $outcome = $applied->getValue();
        self::assertSame([10, 11], $outcome->acceptedTitleIds);
        self::assertSame([10, 11], $outcome->revertedTitleIds);
        self::assertSame([[10, '7'], [11, '7']], array_map(
            static fn(RemoteTagItemState $state): array => [$state->mediaTitleId, $state->remoteId],
            $outcome->reported,
        ));
    }

    public function testARefusedChunkIsRetriedOneIdAtATimeAndOnlyTheFailingIdIsKept(): void
    {
        // One unknown item id fails the whole editor request with a 500 and applies
        // nothing, so a stale servarr_title_id would otherwise cost its whole chunk.
        $client = $this->client();
        $client->method('applyTag')->willReturnCallback(
            static function (ServarrContext $context, int $tagId, array $itemIds, string $applyTags): Result {
                if ($itemIds === [101]) {
                    return Result::successWithArray([], 'Added.');
                }
                if ($itemIds === [999]) {
                    return Result::commandFailure('HTTP 500');
                }

                return Result::commandFailure('Expected query to return 2 rows but returned 1');
            },
        );

        $applied = $this->gateway($client)->apply(
            $this->target(),
            new RemoteTagIdentity('208', 'anime'),
            [new RemoteTagItem(10, '101', null, null), new RemoteTagItem(12, '999', null, null)],
            RemoteTagOperation::Add,
        );

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        /** @var RemoteTagApplyOutcome $outcome */
        $outcome = $applied->getValue();
        self::assertSame([10], $outcome->acceptedTitleIds);
        self::assertNotNull($outcome->error);
        self::assertStringContainsString('1 of 2', $outcome->error);
    }

    public function testAChunkRetriedOneByOneThatAllLandsReportsNoError(): void
    {
        $calls = 0;
        $client = $this->client();
        $client->method('applyTag')->willReturnCallback(
            static function (ServarrContext $context, int $tagId, array $itemIds) use (&$calls): Result {
                $calls++;

                return $calls === 1 ? Result::commandFailure('HTTP 500') : Result::successWithArray([], 'Added.');
            },
        );

        $applied = $this->gateway($client)->apply(
            $this->target(),
            new RemoteTagIdentity('208', 'anime'),
            [new RemoteTagItem(10, '101', null, null), new RemoteTagItem(11, '102', null, null)],
            RemoteTagOperation::Add,
        );

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame([\App\Core\Models\LogLevel::Verbose, 'Pushed one item at a time after a refused chunk.'], [$applied->getLogLevel(), $applied->getMessage()]);
        /** @var RemoteTagApplyOutcome $outcome */
        $outcome = $applied->getValue();
        self::assertSame([10, 11], $outcome->acceptedTitleIds);
        self::assertNull($outcome->error);
    }

    public function testATagAddressedByANonNumericKeyIsRefusedByApply(): void
    {
        $applied = $this->gateway($this->client())->apply(
            $this->target(),
            new RemoteTagIdentity('anime', 'anime'),
            [new RemoteTagItem(10, '101', null, null)],
            RemoteTagOperation::Add,
        );

        self::assertTrue($applied->isFailure());
    }

    /**
     * A tag client that answers but is never asserted on. The one test that does set an
     * expectation builds its own mock.
     *
     * @return ServarrTagClient&Stub
     */
    private function client(): ServarrTagClient
    {
        return self::createStub(ServarrTagClient::class);
    }

    private function gateway(ServarrTagClient $client, ?ServarrTitleHolder $holder = null, ?ServarrItemClient $items = null): ServarrRemoteTagGateway
    {
        if ($items === null) {
            // Every id still names its title: the app answers the provider id the lone title was read with.
            $items = self::createStub(ServarrItemClient::class);
            $items->method('readItems')->willReturnCallback(static function (ServarrContext $context, array $ids): array {
                $records = [];
                foreach ($ids as $id) {
                    self::assertIsInt($id);
                    $records[$id] = ['id' => $id, 'tvdbId' => 1000 + $id, 'foreignArtistId' => (string) (1000 + $id)];
                }

                return $records;
            });
        }

        return new ServarrRemoteTagGateway(
            new ServarrConnectionContextFactory(StubConnectionRegistry::empty()),
            $client,
            $holder ?? self::createStub(ServarrTitleHolder::class),
            $items,
            new \App\Connections\Servarr\Clients\ServarrFetchFailureTracker(),
        );
    }

    /**
     * A copy and its original as a database keeps them: two titles in two root folders
     * with Sonarr series 53, and a lone title with series 60.
     *
     * @return list<RemoteTagItem>
     */
    private static function copyAndOriginal(): array
    {
        return [
            new RemoteTagItem(10, '53', titlePath: self::COPY, sharesRemoteItem: true),
            new RemoteTagItem(11, '53', titlePath: self::ORIGINAL, sharesRemoteItem: true),
            new RemoteTagItem(12, '60', titlePath: '/local/TV/Lone', externalId: '1060'),
        ];
    }

    private function target(): RemoteTagConnection
    {
        return new RemoteTagConnection(1, 'sonarr', 'Sonarr', 'sonarr', 'http://localhost:8989', 'key');
    }

    /** Numeric keys ignore surrounding spaces without creating another tag. */
    public function testNumericKeyIsTrimmedBeforeLookup(): void
    {
        $client = $this->createMock(ServarrTagClient::class);
        $client->method('getAllTagsMap')->willReturn(self::CATALOG);
        $client->expects(self::never())->method('createTag');
        $result = $this->gateway($client)->ensureRemoteTag($this->target(), ' 208 ', 'ignored');
        self::assertTrue($result->isSuccess());
        self::assertSame(['208', 'anime'], [$result->getValue()->key, $result->getValue()->label]);
    }

    /** Tag id one is valid and duplicate remote ids produce one editor operand. */
    public function testFirstTagIdAppliesToUniqueRemoteIds(): void
    {
        $client = $this->createMock(ServarrTagClient::class);
        $client->expects(self::once())->method('applyTag')->with(self::isInstanceOf(ServarrContext::class), 1, [101, 102], 'remove')
            ->willReturn(Result::successWithArray([], 'Removed.'));
        $result = $this->gateway($client)->apply($this->target(), new RemoteTagIdentity('1', 'first'), [
            new RemoteTagItem(10, '101', null, null), new RemoteTagItem(10, '101', null, null), new RemoteTagItem(11, '102', null, null),
        ], RemoteTagOperation::Remove);
        self::assertTrue($result->isSuccess());
        self::assertSame([10, 11], $result->getValue()->acceptedTitleIds);
    }

    /** Invalid catalog rows leave later valid tags and their membership intact. */
    public function testSnapshotContinuesPastInvalidRowsAndAcceptsIdOne(): void
    {
        $client = $this->client();
        $client->method('getTagDetail')->willReturn(Result::successWithArray([
            ['id' => 0, 'label' => 'invalid'], ['id' => 1, 'label' => 'first', 'seriesIds' => [101]],
            ['id' => 2, 'label' => 'second', 'seriesIds' => [102]],
        ]));
        $client->method('getAutoTaggingRules')->willReturn(Result::successWithArray([]));
        $result = $this->gateway($client)->readSnapshot($this->target());
        self::assertTrue($result->isSuccess());
        self::assertSame(['1', '2'], array_map(static fn(RemoteTagIdentity $tag): string => $tag->key, $result->getValue()->catalog));
        self::assertSame([1 => ['101'], 2 => ['102']], $result->getValue()->membership);
    }

    /**
     * A tag the app lists without the items that carry it says nothing about them, so the
     * snapshot is not read, and no title loses the tag here as one the app took off.
     */
    public function testATagListedWithoutItsItemsIsNotReadAsATagNoItemCarries(): void
    {
        foreach ([['id' => 1, 'label' => 'first'], ['id' => 1, 'label' => 'first', 'seriesIds' => null], ['id' => 1, 'label' => 'first', 'seriesIds' => 'none']] as $row) {
            $client = $this->client();
            $client->method('getTagDetail')->willReturn(Result::successWithArray([$row, ['id' => 2, 'label' => 'second', 'seriesIds' => [102]]]));
            $client->method('getAutoTaggingRules')->willReturn(Result::successWithArray([]));

            $result = $this->gateway($client)->readSnapshot($this->target());

            self::assertTrue($result->isFailure(), 'A tag list without its items was read.');
            self::assertSame('Sonarr answered its tag list without the series that carry the tag “first”, so Tabularr left what it knew of its tags as it was.', $result->getMessage());
        }
    }

    /**
     * Roles come out in role order with ids ascending and once each, so an unchanged app
     * stores the same JSON. Both release profile spellings land on one role.
     */
    public function testSnapshotRolesAreCanonicalWhateverTheAppsOrder(): void
    {
        $client = $this->client();
        $client->method('getTagDetail')->willReturn(Result::successWithArray([
            ['id' => 3, 'label' => 'roles', 'importListIds' => [1], 'indexerIds' => [9, 2, 9],
                'restrictionIds' => [5], 'releaseProfileIds' => [4, 5], 'autoTagIds' => [], 'delayProfileIds' => 'bad',
                'downloadClientIds' => [0, -1, '7'], 'notificationIds' => [6], 'seriesIds' => []],
            ['id' => 4, 'label' => 'plain', 'seriesIds' => []],
        ]));
        $client->method('getAutoTaggingRules')->willReturn(Result::successWithArray([]));

        $snapshot = $this->gateway($client)->readSnapshot($this->target());

        self::assertTrue($snapshot->isSuccess());
        self::assertSame([
            3 => ['release_profile' => [['id' => 4, 'name' => ''], ['id' => 5, 'name' => '']],
                'indexer' => [['id' => 2, 'name' => ''], ['id' => 9, 'name' => '']],
                'download_client' => [['id' => 7, 'name' => '']], 'notification' => [['id' => 6, 'name' => '']],
                'import_list' => [['id' => 1, 'name' => '']]],
            4 => [],
        ], $snapshot->getValue()->roles);
    }

    /** A rules read that fails leaves the snapshot whole and says nothing about rules. */
    public function testARulesReadThatFailsLeavesTheSnapshotWithoutRules(): void
    {
        $client = $this->client();
        $client->method('getTagDetail')->willReturn(Result::successWithArray([['id' => 1, 'label' => 'first', 'seriesIds' => [101]]]));
        $client->method('getAutoTaggingRules')->willReturn(Result::commandFailure('HTTP 500'));

        $snapshot = $this->gateway($client)->readSnapshot($this->target());

        self::assertTrue($snapshot->isSuccess(), $snapshot->getMessage());
        self::assertNull($snapshot->getValue()->rules);
        self::assertSame([1 => ['101']], $snapshot->getValue()->membership);
        self::assertSame('1 remote tag(s) and no auto tagging rules read from Sonarr.', $snapshot->getMessage());
    }

    /** A rule needs an id and a name, and its tag ids come out ascending and once each. */
    public function testRulesKeepTheirFlagAndSortedTags(): void
    {
        $client = $this->client();
        $client->method('getTagDetail')->willReturn(Result::successWithArray([]));
        $client->method('getAutoTaggingRules')->willReturn(Result::successWithArray([
            ['id' => 2, 'name' => ' NOT X265 ', 'removeTagsAutomatically' => true, 'tags' => [8, 3, 8], 'specifications' => []],
            ['id' => 5, 'name' => 'Kids', 'tags' => [4]],
            ['id' => 0, 'name' => 'no id', 'tags' => [1]],
            ['id' => 6, 'name' => ' ', 'tags' => [1]],
        ]));

        $snapshot = $this->gateway($client)->readSnapshot($this->target());

        self::assertTrue($snapshot->isSuccess());
        self::assertEquals([
            new RemoteAutoTagRule(2, 'NOT X265', true, [3, 8]),
            new RemoteAutoTagRule(5, 'Kids', false, [4]),
        ], $snapshot->getValue()->rules);
        self::assertSame('0 remote tag(s) and 2 auto tagging rule(s) read from Sonarr.', $snapshot->getMessage());
    }

}
