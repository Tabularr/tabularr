<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaManager\Models\MediaManagerFileRecord;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\Streaming\VideoCopyCheck;
use App\Tasks\Staging\StagedOutputLocator;
use App\Web\Controllers\FileMediaInfoController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\CliViewerTurn;
use App\Web\Services\Files\MediaFormatClassifier;
use App\Web\Services\Files\MediaInfoResponsePresenter;
use App\Web\Services\Files\MediaInfoVersionReader;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * Read-only mediainfo endpoints. Two things carry security weight and are pinned
 * here: trashFileMediaInfo() only accepts a bare basename (no traversal, no
 * separators) before it walks the trash tree, and cliViewerPartial() shells out to
 * mediainfo/mkvmerge/ffprobe only after confirming the stored path collapses inside a
 * configured library path. The rest cover the shape guards and the XML dump's
 * column exclusion + attribute escaping.
 *
 * Every collaborator is mockable except the `final` MediaInfoResponsePresenter,
 * which is constructed real but never reached (all asserted paths return before the
 * presenter is called). CommandRunner is mocked so no external tool is ever spawned.
 */
#[AllowMockObjectsWithoutExpectations]
final class FileMediaInfoControllerTest extends TestCase
{
    use UnreadableMediaFiles;
    use \Tests\Support\StubsTrashCopies;

    use \Tests\Support\AssertsResults;

    use CreatesTemporaryDirectories;
    use \Tests\Support\Temp\CreatesDirectoryLinks;
    /**
     * A file whose earliest track starts half a second or more from 0, as an MKV cut out of a
     * longer recording or an MP4 whose edit list starts late does, is not one to play directly.
     * The few frames B-frames or a sound track's priming leave are not.
     */
    public function testAFileWhoseClockStartsFarFrom0IsSaidToStartThere(): void
    {
        $record = static function (array $video, array $sound): \App\MediaInfo\Models\MediaInfoRecord {
            $videoTracks = [];
            foreach ($video as $delay) {
                $videoTracks[] = new \App\MediaInfo\Models\MediaInfoVideo(mediaFileId: 1, format: 'AVC', delay: is_float($delay) ? $delay : null);
            }
            $audioTracks = [];
            foreach ($sound as $delay) {
                $audioTracks[] = new \App\MediaInfo\Models\MediaInfoAudio(mediaFileId: 1, format: 'AAC', delay: is_float($delay) ? $delay : null);
            }

            return new \App\MediaInfo\Models\MediaInfoRecord(general: new \App\MediaInfo\Models\MediaInfoGeneral(mediaFileId: 1), videoTracks: $videoTracks, audioTracks: $audioTracks);
        };

        self::assertTrue(FileMediaInfoController::startsFarFromZero($record([600.0], [600.0])));
        self::assertTrue(FileMediaInfoController::startsFarFromZero($record([10.0], [9.978])));
        self::assertTrue(FileMediaInfoController::startsFarFromZero($record([-21.6], [])));
        self::assertFalse(FileMediaInfoController::startsFarFromZero($record([0.083], [0.0])));
        self::assertFalse(FileMediaInfoController::startsFarFromZero($record([5.0], [0.0])), 'a video that starts after its sound');
        self::assertFalse(FileMediaInfoController::startsFarFromZero($record([null], [null])));
        self::assertFalse(FileMediaInfoController::startsFarFromZero(null));
    }

    /**
     * A file whose MediaInfo gives no track delays, as after a fast read, takes the start of its
     * clock from ffprobe, so the player streams it from 0 when it starts far from 0 and plays it
     * directly when it does not.
     */
    public function testAFileWhoseTracksGiveNoDelayTakesItsStartFromFfprobe(): void
    {
        $movie = $this->lib . DIRECTORY_SEPARATOR . 'movie.mp4';
        file_put_contents($movie, 'x');
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $movie)));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(mediaFileId: 5, format: 'AVC')],
            audioTracks: [new \App\MediaInfo\Models\MediaInfoAudio(mediaFileId: 5, format: 'AAC')],
        )));
        $answers = [];
        foreach (['10.000000', '0.083000'] as $start) {
            $this->sourceCommands = self::createConfiguredStub(CommandRunner::class, [
                'run' => Result::success(),
                'output' => '{"format":{"start_time":"' . $start . '"},"streams":[{"codec_type":"video","codec_name":"h264"}]}',
            ]);
            $data = $this->json($this->controller()->mediainfo($this->routeRequest(5)))['data'];
            self::assertIsArray($data);
            $answers[] = $data['starts_far_from_zero'] ?? null;
        }

        self::assertSame([true, false], $answers);
    }

    /** A file whose MediaInfo gives a track delay is judged by it, and ffprobe is not asked. */
    public function testAFileWhoseTracksGiveADelayIsNotProbed(): void
    {
        $movie = $this->lib . DIRECTORY_SEPARATOR . 'movie.mp4';
        file_put_contents($movie, 'x');
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $commands = $this->createMock(CommandRunner::class);
        $commands->expects(self::never())->method('run');
        $this->sourceCommands = $commands;
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $movie)));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(mediaFileId: 5, format: 'AVC', delay: 0.0)],
        )));

        $data = $this->json($this->controller()->mediainfo($this->routeRequest(5)))['data'];

        self::assertIsArray($data);
        self::assertFalse($data['starts_far_from_zero'] ?? null);
    }

    private MediaFileRepository&Stub $mediaFileRepository;
    private MediaIdentityRepository&Stub $mediaIdentityRepository;
    private LibraryRepository&Stub $libraryRepository;
    private MediaInfoRepository&Stub $mediainfoRepository;
    private MediaInfoJsonParser&Stub $jsonParser;
    private MediaManagerSatelliteRepository&Stub $mediaManagerSatelliteRepository;
    private Config&Stub $config;
    private CommandRunner&MockObject $execCommand;
    /** What answers the copy check of an AVI, or null for an ffprobe that says nothing. */
    private (CommandRunner&Stub)|null $copyCheckCommands = null;
    /** What answers the read of where a file's clock starts, or null for an ffprobe that says nothing. */
    private (CommandRunner&Stub)|(CommandRunner&MockObject)|null $sourceCommands = null;

    private string $lib;
    private string $outside;
    private string $trash;

    protected function setUp(): void
    {
        $this->mediaFileRepository = self::createStub(MediaFileRepository::class);
        $this->mediaIdentityRepository = self::createStub(MediaIdentityRepository::class);
        $this->libraryRepository = self::createStub(LibraryRepository::class);
        $this->mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $this->jsonParser = self::createStub(MediaInfoJsonParser::class);
        $this->mediaManagerSatelliteRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $this->config = self::createStub(Config::class);
        $this->execCommand = $this->createMock(CommandRunner::class);

        $sep = DIRECTORY_SEPARATOR;
        $base = str_replace('/', $sep, $this->createTemporaryDirectory('filemi'));
        $this->lib = $base . $sep . 'library';
        $this->outside = $base . $sep . 'outside';
        $this->trash = $base . $sep . 'trash';
        mkdir($this->lib, 0777, true);
        mkdir($this->outside, 0777, true);
        mkdir($this->trash, 0777, true);
    }

    protected function tearDown(): void
    {
        @rmdir(dirname($this->lib));
    }

    private function locator(): \App\Web\Services\Files\PlayableFileLocator
    {
        $logger = self::createStub(LoggerInterface::class);
        return new \App\Web\Services\Files\PlayableFileLocator(
            $this->mediaFileRepository,
            new \App\Library\Access\LinkedFileRule($this->libraryRepository, new \App\Core\Utils\ResultHandler($logger)),
            new TrashSourceResolver($logger, \Tests\Support\TrashLocationsFactory::forConfig($this->config)),
            $logger,
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            \Tests\Support\Files\InMemoryMountPointRecord::noSharesAnywhere(),
            new \App\Core\Utils\ResultHandler($logger),
        );
    }

    private function controller(): FileMediaInfoController
    {
        $presenter = new MediaInfoResponsePresenter(new LanguageUtils(), new MediaFormatClassifier());

        return new FileMediaInfoController(
            $this->mediaFileRepository,
            $this->mediaIdentityRepository,
            $this->locator(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediainfoRepository,
            $presenter,
            $this->mediaManagerSatelliteRepository,
            $this->config,
            $this->execCommand,
            new MediaInfoVersionReader(
                $this->mediaFileRepository,
                $this->mediainfoRepository,
                self::createStub(MediaInfoHistory::class),
                new TrashSourceResolver(self::createStub(LoggerInterface::class), \Tests\Support\TrashLocationsFactory::forConfig($this->config)),
                $this->jsonParser,
                $this->execCommand,
                ToolPaths::offPath(),
                self::createStub(ResultHandler::class),
                \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            ),
            ToolPaths::offPath(),
            self::createStub(StagedOutputLocator::class),
            new \App\Tasks\Execution\History\TrashCompanionLocator($this->copies(), \Tests\Support\TrashLocationsFactory::forConfig($this->config), \Tests\Support\Files\ProbeGuardFactory::probesEverything()),
            self::createConfiguredStub(CliViewerTurn::class, ['take' => true]),
            new VideoCopyCheck($this->copyCheckCommands ?? self::createStub(CommandRunner::class), ToolPaths::offPath(), self::createStub(LoggerInterface::class)),
            new \App\Streaming\SourceProbe(self::createStub(LoggerInterface::class), ToolPaths::offPath(), $this->sourceCommands ?? self::createStub(CommandRunner::class)),
        );
    }

    private function file(int $id, string $path, int $mediaItemId = 0, ?string $edgeHash = null): MediaFile
    {
        return new MediaFile(
            id: $id,
            mediaItemId: $mediaItemId,
            libraryId: 1,
            filePath: $path,
            filename: $path === '' ? '' : basename($path),
            fileExtension: $path === '' ? 'mkv' : pathinfo($path, PATHINFO_EXTENSION),
            fileSize: 1,
            edgeHash: $edgeHash,
            fileMtime: 0,
            deletedAt: null,
            deletedReason: null,
            createdAt: '',
        );
    }

    /**
     * A file the database did not answer about is a database error, never an empty MediaInfo
     * or a missing file.
     */
    public function testAFileReadThatFailsAnswersADatabaseError(): void
    {
        $unreadable = $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable'));
        $this->mediaFileRepository->method('findFileById')->willReturnCallback(static fn(int $id): mixed => $unreadable->findFileById($id));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::successWithNullableObject(null, \App\MediaInfo\Models\MediaInfoRecord::class));

        self::assertSame(
            [500, 500, 503],
            [
                $this->controller()->mediainfo($this->routeRequest(5))->getStatusCode(),
                $this->controller()->trashedVersionMediaInfo($this->routeRequest(5))->getStatusCode(),
                $this->controller()->internalXmlPartial($this->routeRequest(5))->getStatusCode(),
            ],
        );
    }

    /** @param array<string, mixed> $query */
    private function routeRequest(int $mediaFileId, array $query = []): Request
    {
        return new Request('GET', '/ui/files/x', $query, [], [], ['mediaFileId' => (string) $mediaFileId]);
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    // mediainfo()

    public function testMediaInfoRejectsAnInvalidId(): void
    {
        self::assertSame(400, $this->controller()->mediainfo($this->routeRequest(0))->getStatusCode());
    }

    public function testMediaInfoSurfacesARepositoryFailure(): void
    {
        $this->mediainfoRepository->method('findRecordByMediaFileId')
            ->willReturn(Result::databaseFailure('db down'));

        self::assertSame(500, $this->controller()->mediainfo($this->routeRequest(5))->getStatusCode());
    }

    public function testMediaInfoReturnsAnEmptyShapeWhenNoRecordExists(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        // success() carries a null value to the "no record yet" default response.
        $this->mediainfoRepository->method('findRecordByMediaFileId')
            ->willReturn(Result::success());

        $data = $this->json($this->controller()->mediainfo($this->routeRequest(5)))['data'];
        self::assertIsArray($data);
        self::assertFalse($data['needs_transcode']);
        self::assertSame([], $data['audio_tracks']);
        self::assertNull($data['video_codec']);
    }

    public function testMediaInfoAppliesFriendlyFormatsToPreviewTracks(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $this->config->method('settingBool')->willReturn(true);
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(
            Result::successWithObject(new MediaInfoRecord(textTracks: [new MediaInfoText(format: 'UTF-8')])),
        );

        $data = $this->json($this->controller()->mediainfo($this->routeRequest(5)))['data'];
        self::assertIsArray($data);
        self::assertIsArray($data['text_tracks']);
        $track = $data['text_tracks'][0];
        self::assertIsArray($track);
        self::assertSame('SRT', $track['display_format']);
    }

    public function testMediaInfoNamesTheContainerTypeTheServeRouteAnswersWith(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $this->lib . '/movie.mkv')));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturnOnConsecutiveCalls(
            Result::successWithObject(new MediaInfoRecord()),
            Result::success(),
        );

        $recorded = $this->json($this->controller()->mediainfo($this->routeRequest(5)))['data'];
        $unprobed = $this->json($this->controller()->mediainfo($this->routeRequest(5)))['data'];

        self::assertIsArray($recorded);
        self::assertIsArray($unprobed);
        self::assertSame('video/x-matroska', $recorded['container_mime']);
        self::assertSame('video/x-matroska', $unprobed['container_mime']);
    }

    /** The player asks for the conversion of an AVI whose video cannot be copied, recorded or not. */
    public function testMediaInfoSaysWhetherTheVideoHasToBeEncoded(): void
    {
        $this->copyCheckCommands = self::createConfiguredStub(CommandRunner::class, [
            'run' => Result::success(),
            'output' => '{"streams":[{"codec_name":"hevc","has_b_frames":2}]}',
        ]);
        $this->mediaFileRepository->method('findFileById')->willReturnOnConsecutiveCalls(
            FileLookup::found($this->file(5, $this->lib . '/movie.avi')),
            FileLookup::found($this->file(5, $this->lib . '/movie.avi')),
            FileLookup::found($this->file(5, $this->lib . '/movie.mkv')),
        );
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturnOnConsecutiveCalls(
            Result::successWithObject(new MediaInfoRecord()),
            Result::success(),
            Result::successWithObject(new MediaInfoRecord()),
        );

        $answers = [];
        for ($i = 0; $i < 3; $i++) {
            $data = $this->json($this->controller()->mediainfo($this->routeRequest(5)))['data'];
            self::assertIsArray($data);
            $answers[] = $data['needs_video_encode'] ?? null;
        }

        self::assertSame([true, true, false], $answers);
    }

    /** The stored format answers for most AVI files, so their preview does not wait for a read of the file. */
    public function testAStoredFormatNoBrowserPlaysAnswersWithoutReadingTheFile(): void
    {
        $commands = $this->createMock(CommandRunner::class);
        $commands->expects(self::never())->method('run');
        $this->copyCheckCommands = $commands;
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $this->lib . '/movie.avi')));
        $this->mediainfoRepository->method('findRecordByMediaFileId')
            ->willReturn(Result::successWithObject(new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'MPEG-4 Visual')])));

        $data = $this->json($this->controller()->mediainfo($this->routeRequest(5)))['data'];

        self::assertIsArray($data);
        self::assertTrue($data['needs_video_encode'] ?? null);
    }

    public function testMediaInfoHasNoContainerOpinionForAnUnknownFile(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::success());

        $data = $this->json($this->controller()->mediainfo($this->routeRequest(5)))['data'];

        self::assertIsArray($data);
        self::assertArrayHasKey('container_mime', $data);
        self::assertNull($data['container_mime']);
    }

    /**
     * An extension MimeTypes does not know answers application/octet-stream, which names no
     * container, so the player keeps to the codec question as it did before it asked.
     */
    public function testAnExtensionWithNoVideoTypeHasNoContainerOpinion(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $this->lib . '/movie.xyz')));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::success());

        $data = $this->json($this->controller()->mediainfo($this->routeRequest(5)))['data'];

        self::assertIsArray($data);
        self::assertNull($data['container_mime']);
    }

    public function testAProbedPathTakesItsContainerTypeFromTheNameWithoutTheTrashSuffix(): void
    {
        $this->execCommand->method('run')->willReturn(Result::commandFailure('no tool'));
        $method = new \ReflectionMethod(FileMediaInfoController::class, 'mediainfoForPath');

        $trashed = $method->invoke($this->controller(), '/media/.trash/Film (2020).mkv.trashed', 'test');
        $named = $method->invoke($this->controller(), '/media/.trash/Film (2020).bin.trashed', 'test', 'mp4');

        self::assertInstanceOf(Response::class, $trashed);
        self::assertInstanceOf(Response::class, $named);
        $trashedData = $this->json($trashed)['data'];
        $namedData = $this->json($named)['data'];
        self::assertIsArray($trashedData);
        self::assertIsArray($namedData);
        self::assertSame('video/x-matroska', $trashedData['container_mime']);
        self::assertSame('video/mp4', $namedData['container_mime']);
    }

    // trashFileMediaInfo(). Filename must be a bare basename

    public function testMissingTrashCompanionAnswersNotFound(): void
    {
        $this->execCommand->expects(self::never())->method('run');
        $response = $this->controller()->trashCompanionMediaInfo(new Request('GET', '/companion', [], [], [], ['id' => 99]));
        self::assertSame(404, $response->getStatusCode());
    }

    // cliViewerPartial(). The shell-out security boundary

    public function testCliViewerRejectsAnUnknownTool(): void
    {
        $this->execCommand->expects(self::never())->method('run');

        $response = $this->controller()->cliViewerPartial($this->routeRequest(5, ['tool' => 'rm-rf']));

        self::assertStringContainsString('Unknown tool', $response->getBody());
    }

    public function testCliViewerRejectsAFileThatIsNotReadable(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $this->lib . '/ghost.mkv')));
        $this->execCommand->expects(self::never())->method('run');

        $response = $this->controller()->cliViewerPartial($this->routeRequest(5));

        // A refusal answers 200, because htmx swaps no 4xx or 5xx answer into the viewer.
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('File not accessible on disk', $response->getBody());
    }

    public function testCliViewerRefusesAFileOutsideEveryLibraryPath(): void
    {
        $path = $this->outside . '/movie.mkv';
        file_put_contents($path, 'x');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path)));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $this->execCommand->expects(self::never())->method('run');

        $response = $this->controller()->cliViewerPartial($this->routeRequest(5));

        self::assertStringContainsString('Access denied', $response->getBody());
    }

    public function testCliViewerRunsTheToolForAFileInsideAWorkFolder(): void
    {
        $path = $this->outside . '/movie.mkv';
        file_put_contents($path, 'x');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path)));
        $this->libraryRepository->method('listPathStrings')->willReturnCallback(
            fn(?array $libraryIds = null, bool $includeWorkFolders = false): Result => Result::successWithArray(
                $includeWorkFolders ? [$this->lib, $this->outside] : [$this->lib],
            ),
        );
        $this->execCommand->expects(self::once())->method('run')->willReturn(Result::success());
        $this->execCommand->method('output')->willReturn('Format: Matroska');

        $response = $this->controller()->cliViewerPartial($this->routeRequest(5, ['tool' => 'mediainfo']));

        self::assertStringContainsString('Format: Matroska', $response->getBody());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testCliViewerOpensAFileBehindALinkToOutsideTheLibrary(string $kind): void
    {
        file_put_contents($this->outside . '/movie.mkv', 'video');
        $this->createDirectoryLink($kind, $this->outside, $this->lib . '/linked');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $this->lib . '/linked/movie.mkv')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $this->execCommand->expects(self::once())->method('run')->with(self::callback(
            fn(CommandLine $command): bool => in_array(realpath($this->outside . '/movie.mkv'), $command->argv(), true),
        ), null, true)->willReturn(Result::success());
        $this->execCommand->method('output')->willReturn('Format: Matroska');

        $response = $this->controller()->cliViewerPartial($this->routeRequest(5));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Format: Matroska', $response->getBody());
    }

    public function testCliViewerDeniesAStoredPathWhoseTraversalEscapes(): void
    {
        file_put_contents($this->outside . '/movie.mkv', 'video');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $this->lib . '/../outside/movie.mkv')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $this->execCommand->expects(self::never())->method('run');

        $response = $this->controller()->cliViewerPartial($this->routeRequest(5));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Access denied', $response->getBody());
        self::assertStringStartsWith('text/html', $response->getHeaders()['Content-Type']);
    }

    public function testCliViewerRefusesADirectoryStoredAsAFile(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $this->lib)));
        $this->execCommand->expects(self::never())->method('run');

        $response = $this->controller()->cliViewerPartial($this->routeRequest(5));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('File not accessible on disk', $response->getBody());
    }

    public function testCliViewerRunsTheToolForAFileInsideALibraryAndEscapesOutput(): void
    {
        $path = $this->lib . '/movie.mkv';
        file_put_contents($path, 'x');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path)));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));

        $captured = '';
        $this->execCommand->expects(self::once())->method('run')
            ->willReturnCallback(function (CommandLine $command) use (&$captured): Result {
                $captured = $command->render();
                return Result::success();
            });
        // Output carries markup that must be HTML-escaped before it lands in the <pre>.
        $this->execCommand->method('output')->willReturn('Format: <Matroska> & more');

        $response = $this->controller()->cliViewerPartial($this->routeRequest(5, ['tool' => 'mediainfo']));

        $body = $response->getBody();
        // A <pre> carrying the cli-viewer-pre class wraps the output. Tolerant of additional
        // utility classes on the element (e.g. a modal layout class) so a CSS-only change does
        // not falsely fail this behavioral assertion.
        self::assertMatchesRegularExpression('/<pre class="[^"]*\bcli-viewer-pre\b[^"]*">/', $body);
        self::assertStringContainsString('Format: &lt;Matroska&gt; &amp; more', $body);
        // The default (text) mediainfo command was built for the real, resolved path.
        self::assertStringStartsWith('mediainfo ', $captured);
        self::assertStringContainsString('movie.mkv', $captured);
    }

    public function testCliViewerDisplaysMkvmergeJsonWithoutDebugLogging(): void
    {
        $path = $this->lib . '/movie.mkv';
        file_put_contents($path, 'x');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path)));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $this->execCommand->expects(self::once())->method('run')
            ->with(self::callback(static fn(CommandLine $command): bool => $command->argv() === ['mkvmerge', '-J', realpath($path)]), null, false)
            ->willReturn(Result::success());
        $this->execCommand->method('output')->willReturn('{"tracks":[]}');

        $response = $this->controller()->cliViewerPartial($this->routeRequest(5, ['tool' => 'mkvmerge', 'format' => 'json', 'pretty' => '0']));

        self::assertStringContainsString('{&quot;tracks&quot;:[]}', $response->getBody());
    }

    // internalXmlPartial(). XML dump

    public function testInternalXmlRejectsAnInvalidId(): void
    {
        self::assertSame(400, $this->controller()->internalXmlPartial($this->routeRequest(0))->getStatusCode());
    }

    public function testInternalXmlReturnsNotFoundForAMissingFile(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));

        self::assertSame(404, $this->controller()->internalXmlPartial($this->routeRequest(5))->getStatusCode());
    }

    public function testInternalXmlDumpsTheFileRowExcludingEdgeHashAndEscapingAttributes(): void
    {
        // mediaItemId 0 to no identity walk; the satellite repos contribute nothing.
        $this->mediaFileRepository->method('findFileById')
            ->willReturn(FileLookup::found($this->file(5, $this->lib . '/Tom & Jerry.mkv', mediaItemId: 0, edgeHash: 'SECRET-HASH')));
        $this->mediaManagerSatelliteRepository->method('findFileByMediaFileId')->willReturn(null);
        $this->mediainfoRepository->method('findGeneralRowByMediaFileId')->willReturn(null);
        $this->mediainfoRepository->method('findVideoTrackRowsByMediaFileId')->willReturn([]);
        $this->mediainfoRepository->method('findAudioTrackRowsByMediaFileId')->willReturn([]);
        $this->mediainfoRepository->method('findTextTrackRowsByMediaFileId')->willReturn([]);

        $response = $this->controller()->internalXmlPartial($this->routeRequest(5));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/xml; charset=UTF-8', $response->getHeaders()['Content-Type'] ?? null);
        $body = $response->getBody();
        self::assertStringContainsString('<media_file', $body);
        // edge_hash is in the exclusion list. Its value must not leak into the dump.
        self::assertStringNotContainsString('SECRET-HASH', $body);
        self::assertStringNotContainsString('edge_hash', $body);
        // The ampersand in the filename is XML-attribute escaped.
        self::assertStringContainsString('Tom &amp; Jerry.mkv', $body);
    }

    /**
     * The mediamanager_file element, pinned attribute-for-attribute.
     *
     * The row is a real one from the live mediamanager_files table (id 330966). This is the
     * byte-identity check for wiring MediaManagerFileRecord into the read path: the dump used
     * to serialize the raw `SELECT *` map, and must still produce exactly these
     * attributes, in exactly this order, now that it serializes the typed model.
     */
    public function testInternalXmlDumpsTheServarrFileRowWithEveryColumnInTableOrder(): void
    {
        $this->mediaFileRepository->method('findFileById')
            ->willReturn(FileLookup::found($this->file(649938, $this->lib . '/movie.mkv', mediaItemId: 0)));
        $this->mediaManagerSatelliteRepository->method('findFileByMediaFileId')
            ->willReturn(self::assertSucceeded(MediaManagerFileRecord::fromRow([
                'id'                     => 330966,
                'media_file_id'          => 649938,
                'connection_id'          => 2,
                'service'                => 'radarr',
                'remote_file_id'         => '65824',
                'remote_added_at'        => '2024-08-12 05:02:19',
                'release_group'          => 'FraMeSToR',
                'languages_json'         => '["English"]',
                'quality_name'           => 'Remux-1080p',
                'quality_source'         => 'bluray',
                'quality_resolution'     => 1080,
                'custom_formats_json'    => '[38,53,7]',
                'custom_format_score'    => 627,
                'quality_cutoff_not_met' => 0,
                'edition'                => "Director's Cut",
                'created_at'             => '2026-08-13 05:38:02',
                'updated_at'             => '2026-08-13 05:38:02',
            ])));
        $this->mediainfoRepository->method('findGeneralRowByMediaFileId')->willReturn(null);
        $this->mediainfoRepository->method('findVideoTrackRowsByMediaFileId')->willReturn([]);
        $this->mediainfoRepository->method('findAudioTrackRowsByMediaFileId')->willReturn([]);
        $this->mediainfoRepository->method('findTextTrackRowsByMediaFileId')->willReturn([]);

        $body = $this->controller()->internalXmlPartial($this->routeRequest(649938))->getBody();

        self::assertStringContainsString(
            '  <mediamanager_file id="330966" media_file_id="649938" connection_id="2"'
            . ' service="radarr" remote_file_id="65824"'
            . ' remote_added_at="2024-08-12 05:02:19" release_group="FraMeSToR"'
            . ' languages_json="[&quot;English&quot;]" quality_name="Remux-1080p"'
            . ' quality_source="bluray" quality_resolution="1080"'
            . ' custom_formats_json="[38,53,7]" custom_format_score="627"'
            . ' quality_cutoff_not_met="0" edition="Director&apos;s Cut"'
            . ' created_at="2026-08-13 05:38:02" updated_at="2026-08-13 05:38:02"/>' . "
",
            $body,
        );
    }

    /**
     * Null columns are omitted from the dump entirely - the overwhelmingly common case
     * (of 630,000 live rows all but about 700 have no edition, and 359,000 no release_group).
     */
    public function testInternalXmlOmitsNullServarrColumns(): void
    {
        $this->mediaFileRepository->method('findFileById')
            ->willReturn(FileLookup::found($this->file(91, $this->lib . '/track.mp3', mediaItemId: 0)));
        $this->mediaManagerSatelliteRepository->method('findFileByMediaFileId')
            ->willReturn(self::assertSucceeded(MediaManagerFileRecord::fromRow([
                'id'                     => 366225,
                'media_file_id'          => 91,
                'connection_id'          => 5,
                'service'                => 'lidarr',
                'remote_file_id'         => '930980',
                'remote_added_at'        => '2025-09-04 03:45:31',
                'release_group'          => null,
                'languages_json'         => '[]',
                'quality_name'           => 'MP3-320',
                'quality_source'         => null,
                'quality_resolution'     => null,
                'custom_formats_json'    => '[]',
                'custom_format_score'    => 0,
                'quality_cutoff_not_met' => 0,
                'edition'                => null,
                'created_at'             => '2026-08-13 19:43:53',
                'updated_at'             => '2026-08-13 19:43:53',
            ])));
        $this->mediainfoRepository->method('findGeneralRowByMediaFileId')->willReturn(null);
        $this->mediainfoRepository->method('findVideoTrackRowsByMediaFileId')->willReturn([]);
        $this->mediainfoRepository->method('findAudioTrackRowsByMediaFileId')->willReturn([]);
        $this->mediainfoRepository->method('findTextTrackRowsByMediaFileId')->willReturn([]);

        $body = $this->controller()->internalXmlPartial($this->routeRequest(91))->getBody();

        self::assertStringContainsString(
            '  <mediamanager_file id="366225" media_file_id="91" connection_id="5"'
            . ' service="lidarr" remote_file_id="930980"'
            . ' remote_added_at="2025-09-04 03:45:31" languages_json="[]" quality_name="MP3-320"'
            . ' custom_formats_json="[]" custom_format_score="0" quality_cutoff_not_met="0"'
            . ' created_at="2026-08-13 19:43:53" updated_at="2026-08-13 19:43:53"/>' . "
",
            $body,
        );
        self::assertStringNotContainsString('release_group', $body);
        self::assertStringNotContainsString('edition', $body);
        self::assertStringNotContainsString('quality_source', $body);
        self::assertStringNotContainsString('quality_resolution', $body);
    }
    private function copies(): \App\Library\Files\TrashCopyRepository
    {
        return self::trashCopies([]);
    }

    public function testMalformedToolJsonKeepsThePreviewEnvelopeAndRawViewerText(): void
    {
        $this->execCommand->expects(self::exactly(2))->method('run')->willReturn(Result::success());
        $this->execCommand->method('output')->willReturn('{broken');
        $controller = $this->controller();
        $path = $this->lib . '/movie.mkv';
        file_put_contents($path, 'x');
        $method = new \ReflectionMethod(FileMediaInfoController::class, 'mediainfoForPath');
        $response = $method->invoke($controller, $path, 'test');
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('video', $response->getBody());
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path)));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $viewer = $controller->cliViewerPartial($this->routeRequest(5, ['tool' => 'mkvmerge', 'format' => 'json', 'pretty' => '1']));
        self::assertStringContainsString('{broken', $viewer->getBody());
    }

}
