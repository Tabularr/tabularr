<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Connections\Servarr\Clients\ServarrCommandClient;
use App\Connections\Servarr\Clients\ServarrCommandWaiter;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrRenamePreviewClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Repositories\MediaManagerArtistFolderRepository;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Updates\LidarrUpdateProcessor;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFolderRenameProcessor;
use App\Connections\Servarr\Updates\TitlesKeptFromTheirFolder;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins Lidarr's album-rescan path and conservative artist.path PUT gate. */
#[AllowMockObjectsWithoutExpectations]
final class LidarrUpdateProcessorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private ServarrCommandProcessor&MockObject $commands;
    private ServarrContextProcessor&Stub $contexts;
    private ServarrFolderRenameProcessor&MockObject $folderRename;
    private ServarrItemClient&MockObject $items;
    private MediaManagerSatelliteRepository&MockObject $media;
    private MediaManagerArtistFolderRepository&Stub $folders;
    private ServarrContext $context;

    protected function setUp(): void
    {
        $this->commands = $this->createMock(ServarrCommandProcessor::class);
        $this->contexts = self::createStub(ServarrContextProcessor::class);
        $this->folderRename = $this->createMock(ServarrFolderRenameProcessor::class);
        $this->items = $this->createMock(ServarrItemClient::class);
        $this->media = $this->createMock(MediaManagerSatelliteRepository::class);
        $this->folders = self::createStub(MediaManagerArtistFolderRepository::class);

        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $this->context = new ServarrContext(
            $meta,
            '/music',
            'http://lidarr',
            'key',
            7,
        );
    }

    private ?TitlesKeptFromTheirFolder $keptTitles = null;

    private function processor(?ConnectionHttpFixture $fixture = null): LidarrUpdateProcessor
    {
        return new LidarrUpdateProcessor(
            new SpyLogger(),
            self::createStub(ResultHandler::class),
            $this->contexts,
            $fixture === null ? $this->commands : new ServarrCommandProcessor(
                $fixture->logger,
                $fixture->http,
                self::createStub(ResultHandler::class),
                self::createStub(ServarrCommandClient::class),
                self::createStub(ServarrCommandWaiter::class),
                self::createStub(ServarrRenamePreviewClient::class),
                self::createStub(ServarrFilesClient::class),
            ),
            $this->folderRename,
            $this->items,
            $this->media,
            $this->folders,
            $this->keptTitles,
        );
    }

    public function testAlbumFolderMoveUpdatesLocalTitleAndRescansOldParentAndNewAlbum(): void
    {
        $this->media->method('findTitleByPath')->willReturn(Result::successWithArray([
            'id' => 10,
            'servarr_title_id' => 88,
            'servarr_artist_id' => 42,
            'foreign_album_id' => 'album-mbid',
            'connection_id' => 7,
        ]));
        $this->media->expects(self::once())
            ->method('updateTitlePathById')
            ->with(10, '/music/Artist/New Album', self::isString())
            ->willReturn(Result::successWithInt(1));
        $this->folderRename->expects(self::never())->method('updateItemPath');
        $this->commands->expects(self::once())
            ->method('sendFolderRescanCommand')
            ->with($this->context, ['/music/Artist', '/music/Artist/New Album'])
            ->willReturn(true);

        self::assertTrue($this->processor()->syncFolderPath(
            $this->context,
            '/music/Artist/Old Album',
            '/music/Artist/New Album',
            true,
        ));
    }

    /** The tracks are in the new folder, so Lidarr is told of it although another title holds it here. */
    public function testAnAlbumThatCannotTakeItsNewFolderHereIsStillMovedInLidarr(): void
    {
        $this->media->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 10, 'servarr_title_id' => 88, 'servarr_artist_id' => 42, 'foreign_album_id' => 'album-mbid', 'connection_id' => 7]));
        $this->media->method('updateTitlePathById')->willReturn(Result::databaseFailure('UNIQUE constraint failed: media_titles.title_path'));
        $this->commands->expects(self::once())->method('sendFolderRescanCommand')->with($this->context, ['/music/Artist', '/music/Artist/New Album'])->willReturn(true);
        $this->keptTitles = $this->createMock(TitlesKeptFromTheirFolder::class);
        $this->keptTitles->expects(self::once())->method('note')->with('/music/Artist/Old Album', '/music/Artist/New Album', self::stringContains('UNIQUE'));

        self::assertTrue($this->processor()->syncFolderPath($this->context, '/music/Artist/Old Album', '/music/Artist/New Album', true));
    }

    /** One album of the artist whose new folder another title holds keeps neither the others nor Lidarr from the move. */
    public function testOneAlbumThatStaysIsNotedAndTheArtistStillMoves(): void
    {
        $this->prepareArtistFolderMove([42], '/music/Artist');
        $this->folderRename->method('updateItemPath')->willReturn(true);
        $this->commands->expects(self::once())->method('sendFolderRescanCommand')->willReturn(true);
        $this->keptTitles = $this->createMock(TitlesKeptFromTheirFolder::class);
        $this->keptTitles->expects(self::once())->method('note')->with('/music/Artist/Album', '/music/New Artist/Album', self::anything());

        self::assertTrue($this->processor()->syncFolderPath($this->context, '/music/Artist', '/music/New Artist', true));
    }

    public function testCleanArtistFolderMoveUsesPathPutWithMoveFilesFalse(): void
    {
        $this->prepareArtistFolderMove([42], '/music/Artist');
        $this->folderRename->expects(self::once())
            ->method('updateItemPath')
            ->with($this->context, 42, '/music/New Artist', false)
            ->willReturn(true);
        $this->commands->expects(self::once())
            ->method('sendFolderRescanCommand')
            ->with($this->context, ['/music/Artist', '/music/New Artist'])
            ->willReturn(true);

        self::assertTrue($this->processor()->syncFolderPath(
            $this->context,
            '/music/Artist',
            '/music/New Artist',
            true,
        ));
    }

    public function testCrossLibraryAlbumMoveRescansEachLidarrEndpoint(): void
    {
        $this->media->method('findTitleByPath')->willReturn(Result::successWithArray([
            'id' => 10,
            'servarr_title_id' => 88,
            'servarr_artist_id' => 42,
            'foreign_album_id' => 'album-mbid',
            'connection_id' => 7,
        ]));
        $this->media->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $destination = new ServarrContext($meta, '/other', 'http://other-lidarr', 'key', 8);
        $this->contexts->method('create')->willReturn($destination);

        $sent = [];
        $this->commands->expects(self::exactly(2))
            ->method('sendFolderRescanCommand')
            ->willReturnCallback(
                static function (ServarrContext $context, array $folders) use (&$sent): bool {
                    $sent[] = [$context->getBaseUrl(), $folders];
                    return true;
                },
            );

        self::assertTrue($this->processor()->syncFolderPath(
            $this->context,
            '/music/Artist/Album',
            '/other/Artist/Album',
            true,
        ));
        self::assertSame([
            ['http://lidarr', ['/music/Artist']],
            ['http://other-lidarr', ['/other/Artist/Album']],
        ], $sent);
    }

    public function testTwoCandidateArtistsFallBackToRescanningBothEnds(): void
    {
        $this->prepareArtistFolderMove([42, 43], '/music/Artist');
        $this->items->expects(self::never())->method('getItem');
        $this->folderRename->expects(self::never())->method('updateItemPath');
        $this->commands->expects(self::once())
            ->method('sendFolderRescanCommand')
            ->with($this->context, ['/music/Artist', '/music/New Artist'])
            ->willReturn(true);

        self::assertTrue($this->processor()->syncFolderPath(
            $this->context,
            '/music/Artist',
            '/music/New Artist',
            true,
        ));
    }

    public function testArtistPathDisagreementFallsBackToRescanningBothEnds(): void
    {
        $this->prepareArtistFolderMove([42], '/different/intent');
        $this->folderRename->expects(self::never())->method('updateItemPath');
        $this->commands->expects(self::once())
            ->method('sendFolderRescanCommand')
            ->with($this->context, ['/music/Artist', '/music/New Artist'])
            ->willReturn(true);

        self::assertTrue($this->processor()->syncFolderPath(
            $this->context,
            '/music/Artist',
            '/music/New Artist',
            true,
        ));
    }

    /** @param list<int> $artistIds */
    private function prepareArtistFolderMove(array $artistIds, string $artistPath): void
    {
        $this->media->method('findTitleByPath')->willReturn(Result::success('No exact title.'));
        $this->media->method('findAlbumTitlePathsUnderFolder')->willReturn(
            Result::successWithArray(['/music/Artist/Album']),
        );
        $this->media->expects(self::once())
            ->method('updateAlbumTitlePathsUnderFolder')
            ->with('/music/Artist', '/music/New Artist', self::isString())
            ->willReturn(Result::successWithInt(1));
        $this->folders->method('findArtistIdsUnderFolder')->willReturn($artistIds);
        $this->items->method('getItem')->willReturn(['id' => 42, 'path' => $artistPath]);
    }

    /** A library that could not be read has nothing to send. */
    #[DataProvider('localFailureStages')]
    public function testLocalFailureStopsRemoteWrites(string $stage): void
    {
        $read = static fn(string $name, Result $answer): Result => $stage === $name ? Result::databaseFailure('The read failed.') : $answer;
        $this->media->method('findTitleByPath')->willReturnOnConsecutiveCalls($read('old title', Result::success('No title.')), $read('new title', Result::success('No title.')));
        $this->media->method('findAlbumTitlePathsUnderFolder')->willReturnOnConsecutiveCalls(
            $read('old children', Result::successWithArray([])),
            $read('new children', Result::successWithArray([])),
        );
        $fixture = new ConnectionHttpFixture(self::createStub(HttpClient::class), [ConnectionHttpFixture::response()]);

        self::assertSame([false, []], [$this->processor($fixture)->syncFolderPath($this->context, '/music/Artist', '/music/New Artist', true), $fixture->requests]);
    }

    /** @return array<string, array{string}> */
    public static function localFailureStages(): array
    {
        return array_combine(
            ['old title', 'new title', 'old children', 'new children'],
            [['old title'], ['new title'], ['old children'], ['new children']],
        );
    }

    /** A failed rescan is reported through the real command processor. */
    #[DataProvider('remoteRescanFailures')]
    public function testRemoteRescanFailureReturnsFalse(bool $timeout): void
    {
        $fixture = new ConnectionHttpFixture(self::createStub(HttpClient::class), [
            $timeout ? ConnectionHttpFixture::response('', 0, 'Operation timed out') : ConnectionHttpFixture::response('', 403),
        ]);
        $result = $this->processor($fixture)->rescanPath($this->context, '/music/Artist/Album/track.flac');

        self::assertSame(
            [false, 'post', 'http://lidarr/api/v1/command', ['name' => 'RescanFolders', 'folders' => ['/music/Artist/Album'], 'addNewArtists' => false]],
            [$result, $fixture->requests[0][0], $fixture->requests[0][1], $fixture->requests[0][3]],
        );
    }

    /** @return array<string, array{bool}> */
    public static function remoteRescanFailures(): array
    {
        return ['refusal' => [false], 'timeout' => [true]];
    }

    /** A move already stored locally still rescans both ends without rewriting the title. */
    public function testAlreadyMovedAlbumDoesNotRepeatTheLocalWrite(): void
    {
        $this->media->method('findTitleByPath')->willReturnOnConsecutiveCalls(
            Result::success('No old title.'),
            Result::successWithArray(['id' => 10, 'servarr_title_id' => 88, 'connection_id' => 7]),
        );
        $this->media->expects(self::never())->method('updateTitlePathById');
        $this->commands->expects(self::once())->method('sendFolderRescanCommand')
            ->with($this->context, ['/music/Artist', '/music/Artist/New Album'])->willReturn(true);

        self::assertTrue($this->processor()->syncFolderPath($this->context, '/music/Artist/Old Album', '/music/Artist/New Album', true));
    }

    /** Mapped artist moves use the remote folder and preserve the connection's first id. */
    public function testMappedArtistMoveUsesRemotePathsAndConnectionOne(): void
    {
        $this->context = new ServarrContext(
            $this->context->getMeta(),
            '/music',
            'http://lidarr',
            'key',
            1,
            pathMappings: [['remote' => '/remote/music', 'local' => '/music']],
        );
        $this->prepareArtistFolderMove([1], '/remote/music/Artist');
        $this->folderRename->expects(self::once())->method('updateItemPath')
            ->with($this->context, 1, '/remote/music/New Artist', false)->willReturn(true);
        $this->commands->expects(self::once())->method('sendFolderRescanCommand')
            ->with($this->context, ['/remote/music/Artist', '/remote/music/New Artist'])->willReturn(true);

        self::assertTrue($this->processor()->syncFolderPath($this->context, '/music/Artist', '/music/New Artist', true));
    }

    /** Ambiguous inverse mappings rescan each remote candidate without changing artist intent. */
    public function testAmbiguousRemoteRootsRefuseTheArtistPut(): void
    {
        $this->context = new ServarrContext(
            $this->context->getMeta(),
            '/music',
            'http://lidarr',
            'key',
            7,
            pathMappings: [['remote' => '/one', 'local' => '/music'], ['remote' => '/two', 'local' => '/music']],
        );
        $this->prepareArtistFolderMove([42], '/one/Artist');
        $this->folderRename->expects(self::never())->method('updateItemPath');
        $this->commands->expects(self::once())->method('sendFolderRescanCommand')
            ->with($this->context, ['/one/Artist', '/two/Artist', '/one/New Artist', '/two/New Artist'])->willReturn(true);

        self::assertTrue($this->processor()->syncFolderPath($this->context, '/music/Artist', '/music/New Artist', true));
    }

    /** Either endpoint's refusal makes a cross-library rescan fail after both requests. */
    #[DataProvider('crossEndpointAnswers')]
    public function testCrossLibraryRescanRequiresBothEndpoints(bool $source, bool $destination): void
    {
        $this->media->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 10, 'servarr_title_id' => 88, 'connection_id' => 7]));
        $this->media->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $other = new ServarrContext($this->context->getMeta(), '/other', 'http://other', 'key', 8);
        $this->contexts->method('create')->willReturn($other);
        $this->commands->expects(self::exactly(2))->method('sendFolderRescanCommand')->willReturnOnConsecutiveCalls($source, $destination);

        self::assertFalse($this->processor()->syncFolderPath($this->context, '/music/Artist/Album', '/other/Artist/Album', true));
    }

    /** @return array<string, array{bool, bool}> */
    public static function crossEndpointAnswers(): array
    {
        return ['source refused' => [false, true], 'destination refused' => [true, false]];
    }

    /**
     * A track loose in a root folder makes Lidarr rescan that whole root folder, so in a run the
     * rescan waits for the run's end and is sent once however many loose tracks the run changed,
     * while an album folder is rescanned at once. Outside a run it is sent at once.
     */
    public function testARunRescansARootFolderOnceAtItsEndForEveryLooseTrack(): void
    {
        $this->contexts->method('assignedLibraryPaths')->willReturn(['/music']);
        $sent = [];
        $this->commands->method('sendFolderRescanCommand')->willReturnCallback(static function (ServarrContext $context, array $folders) use (&$sent): bool {
            $sent[] = $folders;

            return true;
        });
        $processor = $this->processor();

        $processor->beginRun();
        self::assertTrue($processor->rescanPath($this->context, '/music/one.flac'));
        self::assertTrue($processor->rescanPath($this->context, '/music/two.flac'));
        self::assertTrue($processor->rescanPath($this->context, '/music/Artist/Album/three.flac'));
        self::assertSame([['/music/Artist/Album']], $sent, 'Only the album folder is rescanned during the run.');
        $processor->endRun();
        self::assertSame([['/music/Artist/Album'], ['/music']], $sent, 'The root folder once, at the run\'s end.');

        $processor->rescanPath($this->context, '/music/four.flac');
        self::assertSame([['/music/Artist/Album'], ['/music'], ['/music']], $sent, 'Outside a run it is sent at once.');
    }

    /** The rescan a run waits for after its own change is Tabularr's, so Lidarr adds no artist by it. */
    public function testTheRescanAfterAChangeAddsNoArtist(): void
    {
        $this->commands->expects(self::once())->method('rescanFoldersAndWait')
            ->with($this->context, ['/music/Artist'], false)->willReturn(Result::success());

        self::assertTrue($this->processor()->rescanAndWait($this->context, '/music/Artist'));
    }

    /** A directory with a dot retains its own rescan scope. */
    public function testExistingDottedDirectoryIsNotTreatedAsAFile(): void
    {
        $folder = $this->createTemporaryDirectory('lidarr') . '/artist.folder';
        self::assertTrue(mkdir($folder));
        $this->commands->expects(self::once())->method('sendFolderRescanCommand')
            ->with($this->context, [str_replace('\\', '/', $folder)])->willReturn(true);
        self::assertTrue($this->processor()->rescanPath($this->context, $folder));
    }


    /** A missing database identity falls back to rescans without changing artist intent. */
    public function testZeroConnectionFallsBackBeforeReadingAnArtist(): void
    {
        $this->context = new ServarrContext($this->context->getMeta(), '/music', 'http://lidarr', 'key', 0);
        $this->prepareArtistFolderMove([42], '/music/Artist');
        $this->items->expects(self::never())->method('getItem');
        $this->folderRename->expects(self::never())->method('updateItemPath');
        $this->commands->expects(self::once())->method('sendFolderRescanCommand')
            ->with($this->context, ['/music/Artist', '/music/New Artist'])->willReturn(true);
        self::assertTrue($this->processor()->syncFolderPath($this->context, '/music/Artist', '/music/New Artist', true));
    }

    /** A rejected artist PUT stops reconciliation before any rescan. */
    public function testArtistPutFailureIsReportedWithoutARescan(): void
    {
        $this->prepareArtistFolderMove([42], '/music/Artist');
        $this->folderRename->expects(self::once())->method('updateItemPath')->willReturn(false);
        $this->commands->expects(self::never())->method('sendFolderRescanCommand');
        self::assertFalse($this->processor()->syncFolderPath($this->context, '/music/Artist', '/music/New Artist', true));
    }
}
