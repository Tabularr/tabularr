<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Updates\ServarrTitleRemovalProcessor;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Connections\Servarr\NoOwedPathSender;
use Tests\Support\Logging\SpyLogger;

/**
 * Covers {@see ServarrTitleRemovalProcessor}, the plan and the removal
 * {@see \App\Tasks\User\Manage\DeleteTitle} branches on.
 *
 * The distinctions that matter are a no-op against a failure, and a kept title against a
 * removed one. A no-op means there is nothing to remove and the files still go. A failure
 * means the title stays, so the task puts its files back. A removal whose exclusion did not
 * appear still removed the title, so its files stay in the trash.
 */
final class ServarrTitleRemovalProcessorTest extends TestCase
{
    /** A mismatched satellite cannot authorize a remote title removal. */
    public function testRemovalRefusesARowFromAnotherConnection(): void
    {
        $client = $this->createMock(ServarrItemClient::class);
        $client->expects(self::never())->method('deleteItem');
        $processor = $this->processor(
            context: $this->context('sonarr'),
            itemClient: $client,
            repository: $this->repositoryReturning(Result::successWithArray([
                'id' => 1, 'servarr_title_id' => 314, 'connection_id' => 2,
            ])),
        );
        self::assertTrue(self::planAndRemove($processor, '/media/Series/Show')->isFailure());
    }

    /** Lidarr deletes the album id from the satellite row, never the artist id. */
    public function testALidarrAlbumIsDeletedWithoutSendingAnArtistDelete(): void
    {
        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::never())->method('deleteItem');
        $albumClient = $this->createMock(LidarrAlbumClient::class);
        $albumClient->expects(self::once())
            ->method('deleteAlbum')
            ->with(self::anything(), 9, 'album-mbid', true)
            ->willReturn(Result::successWithBool(true, 'Lidarr album removed and its import-list exclusion was verified.'));

        $processor = $this->processor(
            context: $this->context('lidarr'),
            itemClient: $itemClient,
            albumClient: $albumClient,
            repository: $this->repositoryReturning(Result::successWithArray([
                'id' => 1,
                'servarr_title_id' => 9,
                'servarr_artist_id' => 77,
                'foreign_album_id' => 'album-mbid',
                'connection_id' => 1,
            ])),
        );

        $result = self::planAndRemove($processor, '/media/Music/Artist/Album');

        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('album-level import-list exclusion', $result->getMessage());
    }

    public function testALidarrArtistRootIsStillDeclinedAsANoOp(): void
    {
        $albumClient = $this->createMock(LidarrAlbumClient::class);
        $albumClient->expects(self::never())->method('deleteAlbum');
        $processor = $this->processor(
            context: $this->context('lidarr'),
            albumClient: $albumClient,
            repository: $this->repositoryReturning(Result::success('No album title.')),
        );

        $result = self::planAndRemove($processor, '/media/Music/Artist');

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('every album by that artist', $result->getMessage());
    }

    public function testALidarrExclusionVerificationFailureStopsTheDeleteTask(): void
    {
        $albumClient = self::createStub(LidarrAlbumClient::class);
        $albumClient->method('deleteAlbum')->willReturn(
            Result::runtimeFailure('No album-level exclusion appeared.'),
        );
        $processor = $this->processor(
            context: $this->context('lidarr'),
            albumClient: $albumClient,
            repository: $this->repositoryReturning(Result::successWithArray([
                'id' => 1,
                'servarr_title_id' => 9,
                'servarr_artist_id' => 77,
                'foreign_album_id' => 'album-mbid',
                'connection_id' => 1,
            ])),
        );

        self::assertTrue(self::planAndRemove($processor, '/media/Music/Artist/Album')->isFailure());
    }

    /**
     * A Lidarr whose database was restored or rebuilt gives its ids to other albums, and the row
     * Tabularr holds names the earlier one until the next Scan & Update. The removal is refused
     * with every file in place, because it would delete and exclude an album nobody chose.
     */
    public function testAnAlbumIdThatNowNamesAnotherAlbumIsNotRemoved(): void
    {
        $albumClient = $this->createMock(LidarrAlbumClient::class);
        $albumClient->expects(self::never())->method('deleteAlbum');
        $processor = $this->processor(
            context: $this->context('lidarr'),
            albumClient: $albumClient,
            repository: $this->repositoryReturning(Result::successWithArray([
                'id' => 1, 'servarr_title_id' => 9, 'servarr_artist_id' => 77, 'foreign_album_id' => 'album-mbid', 'connection_id' => 1,
            ])),
            album: Result::successWithArray(['id' => 9, 'foreignAlbumId' => 'another-mbid', 'title' => 'Another Album']),
        );

        $plan = $processor->plan('/media/Music/Artist/Album', false);

        self::assertTrue($plan->isFailure());
        self::assertSame(
            NameMark::fromStars('Lidarr holds another album under ID 9 than the one Tabularr read there, so nothing was removed and the files stay in place. Run *Scan & Update* to read Lidarr again.'),
            $plan->getMessage(),
        );
    }

    /** An album read that goes unanswered stops the plan, and an album Lidarr no longer holds leaves nothing to remove. */
    public function testAnAlbumThatCannotBeReadStopsThePlanAndOneThatIsGoneIsANoOp(): void
    {
        $row = Result::successWithArray(['id' => 1, 'servarr_title_id' => 9, 'servarr_artist_id' => 77, 'foreign_album_id' => 'album-mbid', 'connection_id' => 1]);

        $unanswered = $this->processor(context: $this->context('lidarr'), repository: $this->repositoryReturning($row), album: Result::dependencyFailure('Lidarr did not answer album 9: timed out'))
            ->plan('/media/Music/Artist/Album', true);
        $gone = $this->processor(context: $this->context('lidarr'), repository: $this->repositoryReturning($row), album: Result::noOp('Lidarr no longer holds album 9.'))
            ->plan('/media/Music/Artist/Album', true);

        self::assertTrue($unanswered->isFailure());
        self::assertTrue($gone->isNoOp());
        self::assertSame('Lidarr no longer holds album 9. Nothing to remove.', $gone->getMessage());
    }

    /** An album the row holds no MusicBrainz id of cannot be told from another, so it is not removed. */
    public function testAnAlbumWithNoStoredMusicBrainzIdIsNotRemoved(): void
    {
        $albumClient = $this->createMock(LidarrAlbumClient::class);
        $albumClient->expects(self::never())->method('deleteAlbum');
        $processor = $this->processor(
            context: $this->context('lidarr'),
            albumClient: $albumClient,
            repository: $this->repositoryReturning(Result::successWithArray([
                'id' => 1, 'servarr_title_id' => 9, 'servarr_artist_id' => 77, 'foreign_album_id' => null, 'connection_id' => 1,
            ])),
        );

        self::assertTrue($processor->plan('/media/Music/Artist/Album', false)->isFailure());
    }

    /** No connection covers the path. Nothing to remove, and that is fine. */
    public function testAPathWithNoServarrConnectionIsANoOp(): void
    {
        $processor = $this->processor(context: null);

        $result = self::planAndRemove($processor, '/media/Home Videos/Birthday');

        self::assertTrue($result->isNoOp());
    }

    /**
     * A title the app knows but Servarr never synced has no id to delete. Still a no-op:
     * a missing link is not a reason to keep the user's files.
     */
    public function testATitleThatWasNeverSyncedIsANoOp(): void
    {
        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::never())->method('deleteItem');

        $processor = $this->processor(
            context: $this->context('sonarr'),
            itemClient: $itemClient,
            repository: $this->repositoryReturning(Result::successWithArray(['id' => 1, 'servarr_title_id' => 0, 'connection_id' => null])),
        );

        $result = self::planAndRemove($processor, '/media/Series/Show (2020)');

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('never synced', $result->getMessage());
    }

    /** The happy path: the id from `mediamanager_titles` is what gets deleted. */
    public function testASyncedSeriesIsDeletedByItsServarrTitleId(): void
    {
        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::once())
            ->method('deleteItem')
            ->with(self::anything(), 314, true, false)
            ->willReturn(true);

        $processor = $this->processor(
            context: $this->context('sonarr'),
            itemClient: $itemClient,
            repository: $this->repositoryReturning(Result::successWithArray(['id' => 1, 'servarr_title_id' => 314, 'connection_id' => 1])),
            read: self::itemAt('/media/Series/Show (2020)'),
        );

        $result = self::planAndRemove($processor, '/media/Series/Show (2020)');

        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('excluded it from import lists', $result->getMessage());
    }

    /** The exclusion is a separate choice. A delete without it must not send the flag. */
    public function testADeleteWithoutExclusionForwardsFalseToTheItemClient(): void
    {
        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::once())
            ->method('deleteItem')
            ->with(self::anything(), 314, false, false)
            ->willReturn(true);

        $processor = $this->processor(
            context: $this->context('sonarr'),
            itemClient: $itemClient,
            repository: $this->repositoryReturning(Result::successWithArray(['id' => 1, 'servarr_title_id' => 314, 'connection_id' => 1])),
            read: self::itemAt('/media/Series/Show (2020)'),
        );

        $result = self::planAndRemove($processor, '/media/Series/Show (2020)', false);

        self::assertTrue($result->isSuccess());
        self::assertStringNotContainsString('excluded', $result->getMessage());
    }

    /**
     * The one case that must be a FAILURE, not a no-op. The caller's whole promise is
     * "this will not come back"; if the *arr refused, that promise is void and the task
     * has to stop before it moves anything.
     */
    public function testARefusedDeleteIsAFailureSoTheCallerCanRefuseToTouchTheFiles(): void
    {
        $itemClient = self::createStub(ServarrItemClient::class);
        $itemClient->method('deleteItem')->willReturn(false);

        $processor = $this->processor(
            context: $this->context('sonarr'),
            itemClient: $itemClient,
            repository: $this->repositoryReturning(Result::successWithArray(['id' => 1, 'servarr_title_id' => 314, 'connection_id' => 1])),
            read: self::itemAt('/media/Series/Show (2020)'),
        );

        $result = self::planAndRemove($processor, '/media/Series/Show (2020)');

        // A failure, NOT a no-op. The caller branches on exactly this difference, and
        // reading a refused delete as "nothing to do" is what would let it trash the
        // files anyway. Asserted on the status so the two are compared directly.
        self::assertSame(ResultStatus::Failure, $result->getStatus());
        self::assertStringContainsString('Could not remove series ID 314 from Sonarr', $result->getMessage());
    }

    /**
     * The id to delete is looked up against the connection the path resolved to.
     *
     * Servarr ids are per-instance. On a two-*arr setup the unscoped lookup answers with
     * whichever connection synced the title first, and sending that id to the instance
     * this context points at deletes whatever happens to hold that id there. A
     * different show, silently. Scoping is the difference between "wrong title removed"
     * and "nothing to remove".
     */
    public function testTheIdIsLookedUpAgainstTheConnectionThatOwnsThePath(): void
    {
        $capturedConnectionId = -1;
        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $repository->method('findTitleByPath')->willReturnCallback(
            function (string $path, ?int $connectionId) use (&$capturedConnectionId): Result {
                $capturedConnectionId = $connectionId;

                // What a scoped miss looks like: the title is real, but no mediamanager_titles
                // row for THIS connection.
                return Result::successWithArray(['id' => 1, 'servarr_title_id' => 0, 'connection_id' => null]);
            },
        );

        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::never())->method('deleteItem');

        $processor = $this->processor(
            context: $this->context('sonarr', dbId: 4),
            itemClient: $itemClient,
            repository: $repository,
        );

        $result = self::planAndRemove($processor, '/media/Series/Show (2020)');

        self::assertSame(4, $capturedConnectionId, 'The lookup must be scoped to this connection.');
        self::assertTrue($result->isNoOp(), 'A title synced only elsewhere is nothing to remove here.');
    }

    public function testAConnectionWithoutDatabaseIdentityNeverUsesAnUnscopedDeleteId(): void
    {
        $repository = $this->createMock(MediaManagerSatelliteRepository::class);
        $repository->expects(self::never())->method('findTitleByPath');
        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::never())->method('deleteItem');
        $albumClient = $this->createMock(LidarrAlbumClient::class);
        $albumClient->expects(self::never())->method('deleteAlbum');

        $processor = $this->processor(
            context: $this->context('lidarr', dbId: null),
            itemClient: $itemClient,
            albumClient: $albumClient,
            repository: $repository,
        );

        $result = self::planAndRemove($processor, '/media/Music/Artist/Album');

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('Unscoped title removal is refused.', $result->getMessage());
    }

    /** The plan resolves the album and sends nothing. Only the removal deletes. */
    public function testThePlanResolvesTheAlbumWithoutDeletingAnything(): void
    {
        $albumClient = $this->createMock(LidarrAlbumClient::class);
        $albumClient->expects(self::never())->method('deleteAlbum');
        $processor = $this->processor(
            context: $this->context('lidarr'),
            albumClient: $albumClient,
            repository: $this->repositoryReturning(Result::successWithArray([
                'id' => 1, 'servarr_title_id' => 9, 'servarr_artist_id' => 77, 'foreign_album_id' => 'album-mbid', 'connection_id' => 1,
            ])),
        );

        $plan = $processor->plan('/media/Music/Artist/Album', true);

        self::assertTrue($plan->isSuccess());
        $value = $plan->getValue();
        self::assertSame([9, 'album-mbid', true], [$value->itemId, $value->foreignAlbumId, $value->addExclusion]);
    }

    /** An album with no foreign id cannot prove its exclusion, so the plan refuses before any file moves. */
    public function testAnExclusionForAnAlbumWithNoForeignIdIsRefusedByThePlan(): void
    {
        $processor = $this->processor(
            context: $this->context('lidarr'),
            repository: $this->repositoryReturning(Result::successWithArray([
                'id' => 1, 'servarr_title_id' => 9, 'servarr_artist_id' => 77, 'foreign_album_id' => null, 'connection_id' => 1,
            ])),
        );

        $plan = $processor->plan('/media/Music/Artist/Album', true);

        self::assertTrue($plan->isRuntimeFailure());
        self::assertStringContainsString('no foreignAlbumId', $plan->getMessage());
    }

    /** An album Lidarr removed without its exclusion is removed, and the answer says the exclusion is missing. */
    public function testARemovedAlbumWithoutItsExclusionIsAFalseSuccessRatherThanAFailure(): void
    {
        $albumClient = self::createStub(LidarrAlbumClient::class);
        $albumClient->method('deleteAlbum')->willReturn(
            Result::successWithBool(false, 'Lidarr removed album ID 9, but no album-level import-list exclusion appeared.'),
        );
        $processor = $this->processor(
            context: $this->context('lidarr'),
            albumClient: $albumClient,
            repository: $this->repositoryReturning(Result::successWithArray([
                'id' => 1, 'servarr_title_id' => 9, 'servarr_artist_id' => 77, 'foreign_album_id' => 'album-mbid', 'connection_id' => 1,
            ])),
        );

        $result = self::planAndRemove($processor, '/media/Music/Artist/Album');

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        self::assertStringContainsString('no album-level import-list exclusion appeared', $result->getMessage());
    }

    /**
     * A title left behind when Sonarr moved the series to another root keeps the series id it
     * synced. Removing that title must not remove the series Sonarr holds at the other folder.
     * Measured on the reference library on 2026-11-11: 45 Sonarr ids are held by two titles.
     */
    public function testATitleTheServiceHoldsAtAnotherFolderStaysInTheService(): void
    {
        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::never())->method('deleteItem');
        $processor = $this->processor(
            context: $this->context('sonarr'),
            itemClient: $itemClient,
            repository: $this->repositoryReturning(Result::successWithArray(['id' => 1, 'servarr_title_id' => 314, 'connection_id' => 1])),
            read: self::itemAt('/media/Series/ANIME-DUB/Show (2023)'),
        );

        $result = self::planAndRemove($processor, '/media/Series/ANIME/Show (2023)');

        self::assertTrue($result->isNoOp());
        self::assertSame(
            'Sonarr holds series 314 at "/media/Series/ANIME-DUB/Show (2023)", which is another folder than'
            . ' "/media/Series/ANIME/Show (2023)". It stays in Sonarr.',
            $result->getMessage(),
        );
    }

    /**
     * A copy in decomposed form beside the composed folder Sonarr holds is another folder on
     * Linux and Windows, so it leaves the series to the title at Sonarr's spelling. Alone, it
     * is the series' own folder, and the removal goes ahead.
     */
    #[DataProvider('titleAtTheServiceSpelling')]
    public function testACopyInAnotherUnicodeFormLeavesTheSeriesToTheTitleAtTheServiceSpelling(bool $titleStandsThere): void
    {
        if (HostPlatform::current() === HostPlatform::MacOs) {
            self::markTestSkipped('APFS holds one folder for both forms.');
        }
        $composed = "/tv/Pok\u{e9}mon Concierge (2023)";
        $decomposed = "/tv/Poke\u{301}mon Concierge (2023)";
        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::exactly($titleStandsThere ? 0 : 1))->method('deleteItem')->willReturn(true);
        $asked = [];
        $processor = $this->processor(
            context: $this->context('sonarr'),
            itemClient: $itemClient,
            repository: $this->repositoryReturning(
                Result::successWithArray(['id' => 1, 'servarr_title_id' => 314, 'connection_id' => 1]),
                static function (array $paths) use (&$asked, $titleStandsThere): Result {
                    $asked[] = $paths;

                    return Result::successWithBool($titleStandsThere);
                },
            ),
            read: self::itemAt($composed),
        );

        $result = self::planAndRemove($processor, $decomposed);

        self::assertSame($titleStandsThere, $result->isNoOp());
        self::assertSame([[$composed]], $asked);
    }

    /** @return iterable<string, array{bool}> */
    public static function titleAtTheServiceSpelling(): iterable
    {
        yield 'a title stands at the composed folder' => [true];
        yield 'only the decomposed folder exists' => [false];
    }

    /** The service holding the item at this title's folder is the ordinary removal. */
    public function testATitleTheServiceHoldsHereIsRemoved(): void
    {
        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::once())->method('deleteItem')->willReturn(true);
        $processor = $this->processor(
            context: $this->context('sonarr'),
            itemClient: $itemClient,
            repository: $this->repositoryReturning(Result::successWithArray(['id' => 1, 'servarr_title_id' => 314, 'connection_id' => 1])),
            read: self::itemAt('/media/Series/Show (2020)'),
        );

        self::assertTrue(self::planAndRemove($processor, '/media/Series/Show (2020)')->isSuccess());
    }

    /**
     * A read that goes unanswered cannot say which folder Sonarr holds, so the plan fails and
     * DeleteTitle moves no file. A removal sent anyway could delete a series held elsewhere.
     */
    public function testAnUnansweredReadStopsThePlan(): void
    {
        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::never())->method('deleteItem');
        $processor = $this->processor(
            context: $this->context('sonarr'),
            itemClient: $itemClient,
            repository: $this->repositoryReturning(Result::successWithArray(['id' => 1, 'servarr_title_id' => 314, 'connection_id' => 1])),
            read: Result::dependencyFailure('Sonarr did not answer series 314: timed out'),
        );

        $result = self::planAndRemove($processor, '/media/Series/ANIME/Show (2023)');

        self::assertSame(ResultStatus::Failure, $result->getStatus());
        self::assertSame('Sonarr did not answer series 314: timed out', $result->getMessage());
    }

    /** A series Sonarr no longer holds leaves nothing to remove, and the files still go. */
    public function testASeriesTheServiceNoLongerHoldsIsANoOp(): void
    {
        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::never())->method('deleteItem');
        $processor = $this->processor(
            context: $this->context('sonarr'),
            itemClient: $itemClient,
            repository: $this->repositoryReturning(Result::successWithArray(['id' => 1, 'servarr_title_id' => 314, 'connection_id' => 1])),
            read: Result::noOp('Sonarr no longer holds series 314.'),
        );

        $result = self::planAndRemove($processor, '/media/Series/Show (2020)');

        self::assertTrue($result->isNoOp());
        self::assertSame('Sonarr no longer holds series 314. Nothing to remove.', $result->getMessage());
    }

    /** An answer that names no folder cannot prove where Sonarr holds the series, so no file moves. */
    public function testAnItemWithoutAPathStopsThePlan(): void
    {
        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::never())->method('deleteItem');
        $processor = $this->processor(
            context: $this->context('sonarr'),
            itemClient: $itemClient,
            repository: $this->repositoryReturning(Result::successWithArray(['id' => 1, 'servarr_title_id' => 314, 'connection_id' => 1])),
            read: Result::successWithArray(['id' => 314, 'title' => 'Show']),
        );

        $result = self::planAndRemove($processor, '/media/Series/Show (2020)');

        self::assertSame(ResultStatus::Failure, $result->getStatus());
        self::assertSame('Sonarr did not say which folder holds series 314.', $result->getMessage());
    }

    /** The removal for Radarr asks the same question, and a movie in another folder stays. */
    public function testAMovieTheServiceHoldsAtAnotherFolderStaysInRadarr(): void
    {
        $itemClient = $this->createMock(ServarrItemClient::class);
        $itemClient->expects(self::never())->method('deleteItem');
        $processor = $this->processor(
            context: $this->context('radarr'),
            itemClient: $itemClient,
            repository: $this->repositoryReturning(Result::successWithArray(['id' => 1, 'servarr_title_id' => 314, 'connection_id' => 1])),
            read: self::itemAt('/media/Movies-4K/Film (2020)'),
        );

        $result = self::planAndRemove($processor, '/media/Movies/Film (2020)');

        self::assertTrue($result->isNoOp());
        self::assertStringEndsWith('It stays in Radarr.', $result->getMessage());
    }

    /** @return Result<array<string, mixed>> */
    private static function itemAt(string $path, int $id = 314): Result
    {
        return Result::successWithArray(['id' => $id, 'title' => 'Show', 'path' => $path]);
    }

    /**
     * What DeleteTitle sees for one title: the plan's no-op or failure, or else the removal.
     *
     * @return Result<mixed>
     */
    private static function planAndRemove(ServarrTitleRemovalProcessor $processor, string $titlePath, bool $addExclusion = true): Result
    {
        $plan = $processor->plan($titlePath, $addExclusion);
        if (!$plan->isSuccess()) {
            return $plan;
        }

        return $processor->remove($plan->getValue());
    }

    // Helpers

    /**
     * @param Result<array<string, mixed>>|null $read what the service says of the item; null = a 404
     * @param Result<array<string, mixed>>|null $album what Lidarr says of the album; null = the album the row was read from
     */
    private function processor(
        ?ServarrContext         $context,
        ?ServarrItemClient      $itemClient = null,
        (LidarrAlbumClient&Stub)|null $albumClient = null,
        ?MediaManagerSatelliteRepository $repository = null,
        ?Result                 $read = null,
        ?Result                 $album = null,
    ): ServarrTitleRemovalProcessor {
        $albumClient ??= self::createStub(LidarrAlbumClient::class);
        $albumClient->method('findAlbum')->willReturn($album ?? Result::successWithArray(['id' => 9, 'foreignAlbumId' => 'ALBUM-mbid']));
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);
        $itemClient ??= self::createStub(ServarrItemClient::class);
        if ($itemClient instanceof Stub) {
            // The plan reads where the service holds the item. A 404 says nothing about it.
            $itemClient->method('findItem')->willReturn($read ?? Result::noOp('Sonarr no longer holds series 314.'));
        }

        $repository ??= self::createStub(MediaManagerSatelliteRepository::class);
        $resultHandler = self::createStub(ResultHandler::class);

        return new ServarrTitleRemovalProcessor(
            new SpyLogger(),
            $resultHandler,
            $contextProcessor,
            $itemClient,
            $albumClient,
            $repository,
            new ServarrTitleHolder($itemClient, $contextProcessor, $repository, $resultHandler, new NoOwedPathSender()),
        );
    }

    /**
     * @param Result<mixed> $result
     * @param (callable(list<string>): Result<bool>)|null $titlesAt whether a title stands at the paths
     */
    private function repositoryReturning(Result $result, ?callable $titlesAt = null): MediaManagerSatelliteRepository
    {
        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $repository->method('findTitleByPath')->willReturn($result);
        $repository->method('holdsTitleAmongPaths')->willReturnCallback($titlesAt ?? static fn(): Result => Result::successWithBool(false));

        return $repository;
    }

    private function context(string $type, ?int $dbId = 1): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media', 'http://' . $type, 'api-key', $dbId);
    }

    /** The first remote title id is removable without deleting its files remotely. */
    public function testRemoteTitleIdOneIsRemoved(): void
    {
        $client = $this->createMock(ServarrItemClient::class);
        $client->expects(self::once())->method('deleteItem')->with(self::isInstanceOf(ServarrContext::class), 1, true, false)->willReturn(true);
        $processor = $this->processor(
            context: $this->context('sonarr', dbId: 1),
            itemClient: $client,
            repository: $this->repositoryReturning(Result::successWithArray(['id' => 10, 'servarr_title_id' => 1, 'connection_id' => 1])),
            read: self::itemAt('/tv/Show', 1),
        );
        self::assertTrue(self::planAndRemove($processor, '/tv/Show')->isSuccess());
    }

    public function testMissingIdentityMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $result = $this->processor(context: $this->context('sonarr', dbId: null))->plan('/tv/Show', false);
            self::assertTrue($result->isNoOp());
            self::assertSame('Fake Server has no synchronized connection identity for "/tv/Show". Unscoped title removal is refused.', $result->getMessage());
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testUnsyncedTitleMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $result = $this->processor(
                context: $this->context('sonarr'),
                repository: $this->repositoryReturning(Result::successWithArray(['id' => 1, 'servarr_title_id' => 0, 'connection_id' => 1])),
            )->plan('/tv/Show', false);
            self::assertTrue($result->isNoOp());
            self::assertSame('"/tv/Show" was never synced to Fake Server. Nothing to remove.', $result->getMessage());
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testResolvedTitleMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $result = $this->processor(
                context: $this->context('sonarr'),
                repository: $this->repositoryReturning(Result::successWithArray(['id' => 1, 'servarr_title_id' => 7, 'connection_id' => 1])),
                read: self::itemAt('/tv/Show', 7),
            )->plan('/tv/Show', false);
            self::assertTrue($result->isSuccess());
            self::assertSame('Resolved Fake Server ID 7 for "/tv/Show".', $result->getMessage());
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

}
