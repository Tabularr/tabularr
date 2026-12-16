<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Files\DirectoryWriteAccess;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Streaming\FfmpegCapabilities;
use App\Streaming\HlsFfmpegCommandBuilder;
use App\Streaming\HlsFirstSegment;
use App\Streaming\HlsPlaylistBuilder;
use App\Streaming\HlsProcessSupervisor;
use App\Streaming\HlsSegmentLayout;
use App\Streaming\HlsSessionManager;
use App\Streaming\HlsSessionStopper;
use App\Streaming\HlsVideoMode;
use App\Streaming\KeyframeProber;
use App\Streaming\MatroskaKeyframeIndex;
use App\Streaming\Mp4KeyframeIndex;
use App\Streaming\Mp4Keyframes;
use App\Web\Controllers\FileStreamController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\Files\PlayableFileLocator;
use App\Web\Services\Files\PlaybackSource;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\BuildsPlaybackSubjects;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\Streaming\FakeHlsProcessSupervisor;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/**
 * The HLS/stream endpoints. Every one of these gates ffmpeg behind the same guard
 * chain, and that chain. Not the transcode. Is what is pinned here: a bad
 * media_file_id/asset name is a 400, a missing/deleted DB row or an inaccessible
 * on-disk file is a 404, a library-path lookup failure is a 500, and. The
 * security-critical one. A real file that resolves OUTSIDE every configured library
 * root is a 403, including the confusable-sibling case where the errant path merely
 * shares the library's name as a string prefix (`/lib` vs `/lib-extra`). The
 * allowed branch launches ffmpeg and blocks, so the HLS tests deliberately stop at
 * the guards; `stream()` is taken one step further with a HEAD request, which the
 * controller answers 200 before spawning anything.
 *
 * The HLS service collaborators are `final` (unmockable) but are only reached PAST
 * the guards, so they are constructed real and simply never invoked.
 */
#[AllowMockObjectsWithoutExpectations]
final class FileStreamControllerTest extends TestCase
{
    use BuildsPlaybackSubjects;

    /** What the staged output locator answers for every output. */
    private string|false|null $stagedPath = null;

    /** @var Result<string>|null What the trash copy locator answers, or no copy. */
    private ?Result $trashCopyPath = null;
    private MediaFileRepository&MockObject $mediaFileRepository;
    private LibraryRepository&Stub $libraryRepository;
    private MediaInfoRepository&Stub $mediainfoRepository;
    private Config&Stub $config;

    private string $libDir = '';
    private string $insideFile = '';
    private string $outsideDir = '';
    private string $outsideFile = '';
    private string $siblingDir = '';
    private string $siblingFile = '';
    private string $hlsTmp = '';

    protected function setUp(): void
    {
        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $this->libraryRepository = self::createStub(LibraryRepository::class);
        $this->mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $this->config = self::createStub(Config::class);

        $base = sys_get_temp_dir();
        $uid = uniqid();
        $this->libDir = $base . '/fs_lib_' . $uid;
        $this->outsideDir = $base . '/fs_out_' . $uid;
        // A sibling whose path shares the library dir's full name as a prefix. The
        // trailing-separator boundary is the only thing that keeps it out.
        $this->siblingDir = $this->libDir . '-extra';
        $this->hlsTmp = $base . '/fs_hls_' . $uid;
        mkdir($this->libDir);
        mkdir($this->outsideDir);
        mkdir($this->siblingDir);
        mkdir($this->hlsTmp);
        $this->insideFile = $this->libDir . '/media.mkv';
        $this->outsideFile = $this->outsideDir . '/media.mkv';
        $this->siblingFile = $this->siblingDir . '/media.mkv';
        file_put_contents($this->insideFile, 'x');
        file_put_contents($this->outsideFile, 'x');
        file_put_contents($this->siblingFile, 'x');

        // Default: the one configured library is $libDir.
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        // Config's transcode dir points at a scratch dir for the stop/stop-all cleanup paths.
        $this->config->method('getTranscodeHlsDir')->willReturn($this->hlsTmp);
        // The parent of the session directories, which is what the write probe measures and
        // what the refusal below asks about.
        $this->config->method('getTranscodeDir')->willReturn($this->hlsTmp);
    }

    protected function tearDown(): void
    {
        foreach ([$this->insideFile, $this->outsideFile, $this->siblingFile] as $f) {
            @unlink($f);
        }
        foreach ((array) glob($this->hlsTmp . '/*') as $sessionDir) {
            if ($sessionDir === false) {
                continue;
            }
            foreach ((array) glob($sessionDir . '/*') as $sessionFile) {
                if ($sessionFile !== false) {
                    @unlink($sessionFile);
                }
            }
            @unlink($sessionDir . '/' . HlsProcessSupervisor::CANCELLATION_FILE);
            @unlink($sessionDir . '/' . HlsSessionManager::ALIVE_FILE);
            @rmdir($sessionDir);
        }
        foreach ([$this->libDir, $this->outsideDir, $this->siblingDir, $this->hlsTmp] as $d) {
            @rmdir($d);
        }
    }

    private function controller(
        bool                  $csrfValid = true,
        ?DirectoryWriteAccess $directoryWriteAccess = null,
        ?\App\Core\Utils\MonotonicClock $clock = null,
        ?HlsProcessSupervisor $processSupervisor = null,
    ): FileStreamController {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = self::createStub(ResultHandler::class);

        $playlistBuilder = new HlsPlaylistBuilder();
        $ffmpegCommandBuilder = new HlsFfmpegCommandBuilder(self::createStub(FfmpegCapabilities::class), ToolPaths::offPath());
        $processSupervisor ??= new HlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));
        // Real session manager (final). Its pure param parsers run; ffmpeg launch is never reached.
        $sessionManager = new HlsSessionManager(
            $logger,
            $resultHandler,
            $playlistBuilder,
            $ffmpegCommandBuilder,
            $processSupervisor,
            new MatroskaKeyframeIndex($logger),
            new Mp4KeyframeIndex($logger),
        );

        $locator = new PlayableFileLocator(
            $this->mediaFileRepository,
            new \App\Library\Access\LinkedFileRule($this->libraryRepository, new \App\Core\Utils\ResultHandler($logger)),
            new TrashSourceResolver($logger, \Tests\Support\TrashLocationsFactory::forConfig($this->config)),
            $logger,
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            \Tests\Support\Files\InMemoryMountPointRecord::noSharesAnywhere(),
            new \App\Core\Utils\ResultHandler($logger),
        );

        return new FileStreamController(
            $clock ?? new \App\Core\Utils\SystemMonotonicClock(),
            $logger,
            $resultHandler,
            $this->mediainfoRepository,
            $sessionManager,
            $playlistBuilder,
            $ffmpegCommandBuilder,
            $processSupervisor,
            new KeyframeProber($logger, ToolPaths::offPath(), self::createStub(CommandRunner::class)),
            $this->config,
            $locator,
            $this->playbackSubjects($locator, $this->mediainfoRepository, $this->stagedPath, null, $this->trashCopyPath),
            new HlsSessionStopper($this->config, $processSupervisor),
            ToolPaths::offPath(),
            // ffmpeg reported as present: the HLS and stream routes now refuse outright
            // when it is missing, and these cases are about what they do when it is
            // there. PHP's own binary is a file that certainly exists on any machine
            // running this suite, and nothing here spawns it.
            ToolAvailabilityFactory::configured(['ffmpeg' => PHP_BINARY]),
            $directoryWriteAccess ?? FixedDirectoryWriteAccess::allWritable(),
            new HlsFirstSegment($processSupervisor),
        );
    }

    /**
     * @param array<string, string> $route
     * @param array<string, mixed> $query
     */
    private function request(string $method, array $route, array $query = []): Request
    {
        return new Request($method, '/ui/files', $query, [], [], $route);
    }

    private function mediaFile(string $path, ?string $deletedAt = null): MediaFile
    {
        return new MediaFile(
            id: 1,
            mediaItemId: 1,
            libraryId: 1,
            filePath: $path,
            filename: basename($path),
            fileExtension: 'mkv',
            fileSize: 1,
            edgeHash: null,
            fileMtime: 0,
            deletedAt: $deletedAt,
            deletedReason: null,
            createdAt: 'now',
        );
    }

    /** @return array{code: string, status: int} */
    private function errorEnvelope(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['error'] ?? null);
        $code = $decoded['error']['code'] ?? null;
        self::assertIsString($code);
        return ['code' => $code, 'status' => $response->getStatusCode()];
    }

    // hlsAsset guard chain

    public function testHlsAssetRejectsAnInvalidMediaFileId(): void
    {
        $this->mediaFileRepository->expects(self::never())->method('findFileById');

        $response = $this->controller()->hlsAsset($this->request('GET', ['mediaFileId' => '0', 'asset' => 'seg_0.ts']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('validation_error', $this->errorEnvelope($response)['code']);
    }

    public function testHlsAssetRejectsAnAssetNameWithPathCharacters(): void
    {
        // A slash in the asset name (path traversal) fails the allow-list regex.
        $response = $this->controller()->hlsAsset($this->request('GET', ['mediaFileId' => '1', 'asset' => '../secret.ts']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('validation_error', $this->errorEnvelope($response)['code']);
    }

    /**
     * A transcode directory the boot probe could not write refuses the session before it
     * starts, with the directory, the reason and the setting in the message.
     *
     * Without it the request fails the way it fails without ffmpeg, which is that it does not
     * fail at all: no process writes segments, the player polls for them forever, and the
     * only trace is a mkdir failure whose message names none of the three.
     */
    public function testHlsAssetRefusesAnUnwritableTranscodeDirectoryBeforeTouchingTheRow(): void
    {
        $this->mediaFileRepository->expects(self::never())->method('findFileById');

        $response = $this->controller(
            directoryWriteAccess: FixedDirectoryWriteAccess::refusing([$this->hlsTmp => 'Permission denied']),
        )->hlsAsset($this->request('GET', ['mediaFileId' => '1', 'asset' => 'seg_0.ts']));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('directory_not_writable', $this->errorEnvelope($response)['code']);
        self::assertStringContainsString('Permission denied', (string) $response->getBody());
        self::assertStringContainsString(SettingsPath::MediaTable->value, (string) $response->getBody());
    }

    /** A directory nothing has probed does not refuse playback, which is every fresh install. */
    public function testHlsAssetIsNotRefusedByATranscodeDirectoryWithNoProbe(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));

        $response = $this->controller()->hlsAsset($this->request('GET', ['mediaFileId' => '1', 'asset' => 'seg_0.ts']));

        self::assertSame(404, $response->getStatusCode(), 'the guard chain carried on past the writability check');
    }

    public function testHlsAssetReturns404WhenTheRowIsMissing(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));

        $response = $this->controller()->hlsAsset($this->request('GET', ['mediaFileId' => '1', 'asset' => 'seg_0.ts']));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('not_found', $this->errorEnvelope($response)['code']);
    }

    public function testHlsAssetReturns404WhenASoftDeletedRowHasNoTrashedCopy(): void
    {
        // Soft-deleted is no longer a refusal in itself. The refusal is that nothing
        // was kept. `trashedPath` is null and the mocked Config names no trash dir, so
        // TrashSourceResolver finds nothing to play.
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile, '2026-01-01 00:00:00')));

        $response = $this->controller()->hlsAsset($this->request('GET', ['mediaFileId' => '1', 'asset' => 'seg_0.ts']));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('not_found', $this->errorEnvelope($response)['code']);
    }

    // The admitted trashed-copy branch is covered in PlayableFileLocatorTest: reaching
    // it here would launch ffmpeg, which is exactly what this class avoids.

    public function testHlsAssetReturns404WhenTheFileIsMissingOnDisk(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->libDir . '/gone.mkv')));

        $response = $this->controller()->hlsAsset($this->request('GET', ['mediaFileId' => '1', 'asset' => 'seg_0.ts']));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testHlsAssetReturns500WhenLibraryPathsCannotBeVerified(): void
    {
        $ctrl = $this->controllerWithPaths(Result::databaseFailure('paths down'));
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));

        $response = $ctrl->hlsAsset($this->request('GET', ['mediaFileId' => '1', 'asset' => 'seg_0.ts']));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('server_error', $this->errorEnvelope($response)['code']);
    }

    public function testHlsAssetDeniesAFileOutsideEveryLibraryRoot(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->outsideFile)));

        $response = $this->controller()->hlsAsset($this->request('GET', ['mediaFileId' => '1', 'asset' => 'seg_0.ts']));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('access_denied', $this->errorEnvelope($response)['code']);
    }

    public function testHlsAssetDeniesAConfusableSiblingSharingTheLibraryPrefix(): void
    {
        // /lib-extra/media.mkv must NOT be admitted by a str_starts_with('/lib') that
        // forgot its trailing separator. The boundary is the whole guard.
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->siblingFile)));

        $response = $this->controller()->hlsAsset($this->request('GET', ['mediaFileId' => '1', 'asset' => 'seg_0.ts']));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('access_denied', $this->errorEnvelope($response)['code']);
    }

    // hlsProbe. Same chain, representative subset

    public function testHlsProbeRejectsAnInvalidMediaFileId(): void
    {
        $response = $this->controller()->hlsProbe($this->request('GET', ['mediaFileId' => '0']));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testHlsProbeReturns404WhenTheRowIsMissing(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));

        $response = $this->controller()->hlsProbe($this->request('GET', ['mediaFileId' => '1']));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testHlsProbeDeniesAFileOutsideEveryLibraryRoot(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->outsideFile)));

        $response = $this->controller()->hlsProbe($this->request('GET', ['mediaFileId' => '1']));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('access_denied', $this->errorEnvelope($response)['code']);
    }

    /**
     * A copy that ended at its first picture is answered with a sentence the player shows, and a
     * stream with a picture plays.
     */
    public function testHlsProbeRefusesAStreamWhoseFirstSegmentHoldsNoPicture(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));
        $controller = $this->controller();
        $manager = (new \ReflectionProperty($controller, 'hlsSessionManager'))->getValue($controller);
        self::assertInstanceOf(HlsSessionManager::class, $manager);
        $fixtures = dirname(__DIR__, 3) . '/Fixtures/Hls/';
        $probe = function (string $session, string $segment) use ($controller, $manager, $fixtures): Response {
            $directory = (new \ReflectionMethod($controller, 'resolveHlsDir'))->invoke($controller, 1, 0, $session, null, $manager->parseSubtitleBurnProfile(null));
            self::assertIsString($directory);
            mkdir($directory);
            file_put_contents($directory . '/playlist.m3u8', "#EXTM3U\n");
            file_put_contents($directory . '/.hls.lock', 'stopped:1790000000');
            copy($fixtures . $segment . '.mpegts', $directory . '/' . HlsFirstSegment::FILE);

            return $controller->hlsProbe($this->request('GET', ['mediaFileId' => '1', 'audioTrack' => '0'], ['sid' => $session]));
        };

        $refused = $probe('nopicture', 'no-picture');
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame('no_picture', $this->errorEnvelope($refused)['code']);
        self::assertStringContainsString(FileStreamController::NO_PICTURE, $refused->getBody());
        self::assertSame(200, $probe('picture', 'picture')->getStatusCode());
    }

    /** Closing the player stops its ffmpeg, so a session that ended that way is canceled and not a file that cannot play. */
    public function testHlsProbeSaysASessionThePlayerClosedWasCanceled(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));
        $cancel = new class implements \App\Core\Utils\MonotonicClock {
            public string $file = '';

            // The probe asks the time first when its wait begins, which is when the player closes here.
            public function now(): float
            {
                touch($this->file);

                return 0.0;
            }
        };
        $controller = $this->controller(clock: $cancel);
        $manager = (new \ReflectionProperty($controller, 'hlsSessionManager'))->getValue($controller);
        self::assertInstanceOf(HlsSessionManager::class, $manager);
        $directory = (new \ReflectionMethod($controller, 'resolveHlsDir'))->invoke($controller, 1, 0, 'closing', null, $manager->parseSubtitleBurnProfile(null));
        self::assertIsString($directory);
        mkdir($directory);
        file_put_contents($directory . '/playlist.m3u8', "#EXTM3U\n");
        file_put_contents($directory . '/.hls.lock', 'stopped:1790000000');
        $cancel->file = $directory . '/' . HlsProcessSupervisor::CANCELLATION_FILE;

        $response = $controller->hlsProbe($this->request('GET', ['mediaFileId' => '1', 'audioTrack' => '0'], ['sid' => 'closing']));

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('hls_canceled', $this->errorEnvelope($response)['code']);
    }

    // stream. Guard chain + a HEAD that returns before ffmpeg

    public function testStreamRejectsAnInvalidMediaFileId(): void
    {
        $response = $this->controller()->stream($this->request('GET', ['mediaFileId' => '0']));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testStreamReturns404WhenTheFileIsMissingOnDisk(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->libDir . '/gone.mkv')));

        $response = $this->controller()->stream($this->request('GET', ['mediaFileId' => '1']));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testStreamDeniesAFileOutsideEveryLibraryRoot(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->outsideFile)));

        $response = $this->controller()->stream($this->request('GET', ['mediaFileId' => '1']));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('access_denied', $this->errorEnvelope($response)['code']);
    }

    public function testStreamAnswersHeadWith200BeforeSpawningFfmpeg(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));
        // mediainfo lookup runs before the HEAD short-circuit; a null-value success is enough.
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::success());

        $response = $this->controller()->stream($this->request('HEAD', ['mediaFileId' => '1']));

        self::assertSame(200, $response->getStatusCode());
        $headers = $response->getHeaders();
        self::assertSame('video/mp4', $headers['Content-Type'] ?? null);
    }

    // hlsStop / hlsStopAll. Cleanup, no running process

    public function testHlsStopRejectsAnInvalidMediaFileId(): void
    {
        $response = $this->controller()->hlsStop($this->request('POST', ['mediaFileId' => '0']));

        self::assertSame(400, $response->getStatusCode());
    }

    /** A missing file ID cannot cancel the first file's session. */
    public function testHlsStopRejectsAMissingMediaFileId(): void
    {
        $response = $this->controller()->hlsStop($this->request('POST', []));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('validation_error', $this->errorEnvelope($response)['code']);
        self::assertSame([], glob($this->hlsTmp . '/*', GLOB_ONLYDIR));
    }

    /** Negative audio tracks cancel the same session as audio track zero. */
    public function testHlsStopClampsNegativeAudioTracksToTheFirstTrack(): void
    {
        $controller = $this->controller();
        foreach (['-7', '0'] as $track) {
            $response = $controller->hlsStop($this->request(
                'POST',
                ['mediaFileId' => '1', 'audioTrack' => $track],
                ['sid' => 'clamped-audio'],
            ));
            self::assertSame(200, $response->getStatusCode());
        }

        $directories = glob($this->hlsTmp . '/*', GLOB_ONLYDIR);
        self::assertIsArray($directories);
        self::assertCount(1, $directories);
        self::assertFileExists($directories[0] . '/' . HlsProcessSupervisor::CANCELLATION_FILE);
    }

    public function testHlsStopReportsNothingStoppedWhenNoSessionExists(): void
    {
        $response = $this->controller()->hlsStop($this->request('POST', ['mediaFileId' => '1'], ['sid' => 'abc']));

        self::assertSame(200, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['data'] ?? null);
        self::assertFalse($decoded['data']['stopped']);
    }

    /** An absent HLS asset times out when its monotonic wait budget expires. */
    public function testMissingAssetWaitUsesTheMonotonicDeadline(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));
        $clock = $this->createMock(\App\Core\Utils\MonotonicClock::class);
        $clock->expects(self::exactly(2))->method('now')->willReturnOnConsecutiveCalls(1_000.0, 1_002.0);
        $controller = $this->controller(clock: $clock);
        $manager = (new \ReflectionProperty($controller, 'hlsSessionManager'))->getValue($controller);
        self::assertInstanceOf(HlsSessionManager::class, $manager);
        $directory = (new \ReflectionMethod($controller, 'resolveHlsDir'))->invoke(
            $controller,
            1,
            0,
            'default',
            null,
            $manager->parseSubtitleBurnProfile(null),
        );
        self::assertIsString($directory);
        mkdir($directory);
        file_put_contents($directory . '/playlist.m3u8', "#EXTM3U\n");
        $response = $controller->hlsAsset($this->request('GET', [
            'mediaFileId' => '1', 'audioTrack' => '0', 'asset' => 'absent.bin',
        ]));
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('hls_pending', $this->errorEnvelope($response)['code']);
    }

    /**
     * A layout session restarts one lead-in segment early at that segment's own keyframe,
     * so the restart's first segment number names the content it holds.
     */
    public function testARestartInALayoutSessionStartsAtALayoutKeyframe(): void
    {
        $layout = HlsSegmentLayout::fromKeyframes([0.0, 6.632, 17.059, 25.692, 28.0, 40.0], 50.0);
        self::assertNotNull($layout);
        $restartPoint = new \ReflectionMethod(FileStreamController::class, 'restartPoint');
        $controller = $this->controller();
        $pointFor = static fn(int $segment): mixed => $restartPoint->invoke($controller, $layout, $segment, '/no/playlist', '/no/source.mkv', null, HlsVideoMode::Copy);

        self::assertSame(['idx' => 2, 'seek' => 17.059], $pointFor(3));
        self::assertSame(['idx' => 2, 'seek' => 17.059], $pointFor(4));
        self::assertSame(['idx' => 4, 'seek' => 28.0], $pointFor(5));
        self::assertSame(['idx' => 0, 'seek' => 0.0], $pointFor(1));
        self::assertSame(['idx' => 0, 'seek' => 0.0], $pointFor(0));
    }

    /**
     * A restart on an MP4 seeks where its reader finds the keyframe, with the true times a first
     * run has, so its segments go on from the ones before it.
     */
    public function testARestartInAnMp4SessionSeeksToTheKeyframesOwnPosition(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));
        $supervisor = new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));
        $controller = $this->controller(processSupervisor: $supervisor);
        $directory = (new \ReflectionMethod($controller, 'resolveHlsDir'))->invoke($controller, 1, 0, 'default', null, 'full');
        self::assertIsString($directory);
        mkdir($directory);
        $layout = HlsSegmentLayout::fromMp4(new Mp4Keyframes([0.0, 10.0, 30.0, 50.0], [0.05, 10.09, 30.12, 50.07], 0.0, null, 24000), 60.0);
        self::assertNotNull($layout);
        file_put_contents($directory . '/playlist.m3u8', (new HlsPlaylistBuilder())->buildLayoutPlaylist($layout, '?sid=default'));
        file_put_contents($directory . '/' . HlsSessionManager::LAYOUT_FILE, $layout->serialize());
        $supervisor->duringSpawn = static function () use ($directory): void {
            file_put_contents($directory . '/seg_00003.ts', 'ts');
        };

        $response = $controller->hlsAsset($this->request('GET', ['mediaFileId' => '1', 'audioTrack' => '0', 'asset' => 'seg_00003.ts']));
        foreach ([HlsSessionManager::LAYOUT_FILE, '.restart_anchor', '.hls.lock'] as $name) {
            @unlink($directory . '/' . $name);
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $supervisor->commands);
        $argv = $supervisor->commands[0]->argv();
        self::assertSame('30.120000', $argv[array_search('-ss', $argv, true) + 1]);
        self::assertSame('2', $argv[array_search('-start_number', $argv, true) + 1]);
        self::assertContains('noise=drop=lt(pts*tb\,30.000000)', $argv);
    }

    /** The layout playlist is final, so a segment request never rewrites it from ffmpeg's sidecar. */
    public function testALayoutSessionServesItsPlaylistUnchanged(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));
        $controller = $this->controller();
        $manager = (new \ReflectionProperty($controller, 'hlsSessionManager'))->getValue($controller);
        self::assertInstanceOf(HlsSessionManager::class, $manager);
        $directory = (new \ReflectionMethod($controller, 'resolveHlsDir'))->invoke($controller, 1, 0, 'default', null, $manager->parseSubtitleBurnProfile(null));
        self::assertIsString($directory);
        mkdir($directory);
        $layout = HlsSegmentLayout::fromKeyframes([0.0, 6.632], 10.0);
        self::assertNotNull($layout);
        $playlist = (new HlsPlaylistBuilder())->buildLayoutPlaylist($layout, '?sid=default');
        file_put_contents($directory . '/playlist.m3u8', $playlist);
        file_put_contents($directory . '/' . HlsSessionManager::LAYOUT_FILE, $layout->serialize());
        file_put_contents($directory . '/.ffmpeg_out.m3u8', "#EXTM3U\n#EXTINF:4.000000,\nseg_00000.ts\n");
        file_put_contents($directory . '/seg_00000.ts', 'ts');

        $response = $controller->hlsAsset($this->request('GET', ['mediaFileId' => '1', 'audioTrack' => '0', 'asset' => 'seg_00000.ts']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($playlist, file_get_contents($directory . '/playlist.m3u8'));
        @unlink($directory . '/' . HlsSessionManager::LAYOUT_FILE);
        @unlink($directory . '/.ffmpeg_out.m3u8');
    }

    /**
     * The playlist is served with the request's token on every segment, so each segment request
     * passes the token check, and the file on disk keeps no token.
     */
    public function testThePlaylistIsServedWithTheTokenOnEverySegment(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));
        $controller = $this->controller();
        $manager = (new \ReflectionProperty($controller, 'hlsSessionManager'))->getValue($controller);
        self::assertInstanceOf(HlsSessionManager::class, $manager);
        $directory = (new \ReflectionMethod($controller, 'resolveHlsDir'))->invoke($controller, 1, 0, 'default', null, $manager->parseSubtitleBurnProfile(null));
        self::assertIsString($directory);
        mkdir($directory);
        $layout = HlsSegmentLayout::fromKeyframes([0.0, 6.632], 10.0);
        self::assertNotNull($layout);
        $playlist = (new HlsPlaylistBuilder())->buildLayoutPlaylist($layout, '?sid=default');
        file_put_contents($directory . '/playlist.m3u8', $playlist);
        file_put_contents($directory . '/' . HlsSessionManager::LAYOUT_FILE, $layout->serialize());

        $response = $controller->hlsAsset($this->request('GET', ['mediaFileId' => '1', 'audioTrack' => '0', 'asset' => 'playlist.m3u8'], ['sid' => 'default', '_csrf' => 'page-token']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/vnd.apple.mpegurl', $response->getHeaders()['Content-Type'] ?? null);
        self::assertStringContainsString("seg_00000.ts?sid=default&_csrf=page-token\n", $response->getBody());
        self::assertStringContainsString("seg_00001.ts?sid=default&_csrf=page-token\n", $response->getBody());
        self::assertSame($playlist, file_get_contents($directory . '/playlist.m3u8'));
        @unlink($directory . '/' . HlsSessionManager::LAYOUT_FILE);
    }

    public function testHlsStopCancelsAProbeThatArrivesAfterThePlayerClosed(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));
        $route = ['mediaFileId' => '1', 'audioTrack' => '0'];
        $query = ['sid' => 'closing-player'];
        $controller = $this->controller();

        $stopResponse = $controller->hlsStop($this->request('POST', $route, $query));
        $probeResponse = $controller->hlsProbe($this->request('GET', $route, $query));

        self::assertSame(200, $stopResponse->getStatusCode());
        self::assertSame(409, $probeResponse->getStatusCode());
        self::assertSame('hls_canceled', $this->errorEnvelope($probeResponse)['code']);
    }

    // A staged output and a trash copy, which play converted through their own routes

    public function testAStagedOutputThatIsNoLongerWaitingIsNotConverted(): void
    {
        $this->stagedPath = null;

        $response = $this->controller()->hlsProbe($this->request('GET', ['id' => '5', 'index' => '0', 'audioTrack' => '0']), PlaybackSource::StagedOutput);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('not_found', $this->errorEnvelope($response)['code']);
    }

    public function testATrashCopyThatIsGoneIsNotConverted(): void
    {
        $response = $this->controller()->hlsAsset($this->request('GET', ['id' => '9', 'audioTrack' => '0', 'asset' => 'playlist.m3u8']), PlaybackSource::TrashCopy);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('not_found', $this->errorEnvelope($response)['code']);
    }

    public function testAStagedOutputOnADriveThatDoesNotAnswerIsNotConverted(): void
    {
        $this->stagedPath = false;

        $response = $this->controller()->hlsProbe($this->request('GET', ['id' => '5', 'index' => '0', 'audioTrack' => '0']), PlaybackSource::StagedOutput);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('unavailable', $this->errorEnvelope($response)['code']);
    }

    public function testATrashCopyOnADriveThatDoesNotAnswerIsNotConverted(): void
    {
        $this->trashCopyPath = Result::fileSystemFailure('The trash folder did not answer.', LogLevel::Debug);

        $response = $this->controller()->hlsProbe($this->request('GET', ['id' => '9', 'audioTrack' => '0']), PlaybackSource::TrashCopy);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('unavailable', $this->errorEnvelope($response)['code']);
    }

    /** A staged output's playlist is served from its own session folder, under its own key. */
    public function testAStagedOutputsPlaylistComesFromItsOwnSession(): void
    {
        $this->stagedPath = $this->insideFile;
        $directory = $this->hlsTmp . '/st5o1_0_default_snone_bfull';
        mkdir($directory);
        $layout = HlsSegmentLayout::fromKeyframes([0.0, 6.632], 10.0);
        self::assertNotNull($layout);
        file_put_contents($directory . '/playlist.m3u8', (new HlsPlaylistBuilder())->buildLayoutPlaylist($layout, '?sid=default'));
        file_put_contents($directory . '/' . HlsSessionManager::LAYOUT_FILE, $layout->serialize());

        $response = $this->controller()->hlsAsset(
            $this->request('GET', ['id' => '5', 'index' => '1', 'audioTrack' => '0', 'asset' => 'playlist.m3u8'], ['sid' => 'default']),
            PlaybackSource::StagedOutput,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/vnd.apple.mpegurl', $response->getHeaders()['Content-Type'] ?? null);
        @unlink($directory . '/' . HlsSessionManager::LAYOUT_FILE);
    }

    /** Closing the Staged Files player ends that output's session and no library file's. */
    public function testStoppingAStagedOutputEndsOnlyItsOwnSession(): void
    {
        foreach (['st5o0_0_closing_snone_bfull', '5_0_closing_snone_bfull'] as $folder) {
            mkdir($this->hlsTmp . '/' . $folder);
            file_put_contents($this->hlsTmp . '/' . $folder . '/seg_00000.ts', 'x');
        }

        $response = $this->controller()->hlsStop(
            $this->request('POST', ['id' => '5', 'index' => '0', 'audioTrack' => '0'], ['sid' => 'closing']),
            PlaybackSource::StagedOutput,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertFileDoesNotExist($this->hlsTmp . '/st5o0_0_closing_snone_bfull/seg_00000.ts');
        self::assertFileExists($this->hlsTmp . '/st5o0_0_closing_snone_bfull/' . HlsProcessSupervisor::CANCELLATION_FILE);
        self::assertFileExists($this->hlsTmp . '/5_0_closing_snone_bfull/seg_00000.ts');
    }

    public function testStoppingATrashCopyWithoutAnIdIsRefused(): void
    {
        $response = $this->controller()->hlsStop($this->request('POST', ['id' => '0']), PlaybackSource::TrashCopy);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], glob($this->hlsTmp . '/*', GLOB_ONLYDIR));
    }

    /** A player's "still here" request keeps its session from being ended as idle. */
    public function testAStillHereRequestMarksTheSessionAsWatched(): void
    {
        $directory = $this->hlsTmp . '/1_0_watching_snone_bfull';
        mkdir($directory);
        touch($directory . '/' . HlsSessionManager::ALIVE_FILE, time() - 3600);

        $response = $this->controller()->hlsAlive($this->request('POST', ['mediaFileId' => '1', 'audioTrack' => '0'], ['sid' => 'watching']));

        self::assertSame(200, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['data'] ?? null);
        self::assertTrue($decoded['data']['alive']);
        clearstatcache();
        self::assertGreaterThan(time() - 60, filemtime($directory . '/' . HlsSessionManager::ALIVE_FILE));
    }

    /** A session that was ended stays ended, so the request creates no folder. */
    public function testAStillHereRequestForAnEndedSessionStartsNothing(): void
    {
        $response = $this->controller()->hlsAlive(
            $this->request('POST', ['id' => '5', 'index' => '0', 'audioTrack' => '0'], ['sid' => 'ended']),
            PlaybackSource::StagedOutput,
        );

        self::assertSame(200, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['data'] ?? null);
        self::assertFalse($decoded['data']['alive']);
        self::assertSame([], glob($this->hlsTmp . '/*', GLOB_ONLYDIR));
    }

    public function testAStillHereRequestForATrashCopyWithoutAnIdIsRefused(): void
    {
        $response = $this->controller()->hlsAlive($this->request('POST', ['id' => '0']), PlaybackSource::TrashCopy);

        self::assertSame(400, $response->getStatusCode());
    }

    /** Every request for a playlist or a segment counts as the player being there. */
    public function testAPlaylistRequestMarksTheSessionAsWatched(): void
    {
        $this->stagedPath = $this->insideFile;
        $directory = $this->hlsTmp . '/st5o1_0_default_snone_bfull';
        mkdir($directory);
        $layout = HlsSegmentLayout::fromKeyframes([0.0, 6.632], 10.0);
        self::assertNotNull($layout);
        file_put_contents($directory . '/playlist.m3u8', (new HlsPlaylistBuilder())->buildLayoutPlaylist($layout, '?sid=default'));
        file_put_contents($directory . '/' . HlsSessionManager::LAYOUT_FILE, $layout->serialize());

        $this->controller()->hlsAsset(
            $this->request('GET', ['id' => '5', 'index' => '1', 'audioTrack' => '0', 'asset' => 'playlist.m3u8'], ['sid' => 'default']),
            PlaybackSource::StagedOutput,
        );

        self::assertFileExists($directory . '/' . HlsSessionManager::ALIVE_FILE);
        @unlink($directory . '/' . HlsSessionManager::LAYOUT_FILE);
    }

    public function testHlsStopAllReportsZeroKilledWhenIdle(): void
    {
        $response = $this->controller()->hlsStopAll($this->request('POST', []));

        self::assertSame(200, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['data'] ?? null);
        self::assertSame(0, $decoded['data']['killed']);
    }

    /** The Transcode Directory can be a folder people use too, and a folder no session is named as is theirs. */
    public function testHlsStopAllLeavesAFolderNoSessionIsNamedAs(): void
    {
        foreach (['Heat (1995)' => 'Heat.mkv', '12_0_abc_snone_bfull' => 'seg_00000.ts'] as $folder => $file) {
            mkdir($this->hlsTmp . '/' . $folder, 0777, true);
            file_put_contents($this->hlsTmp . '/' . $folder . '/' . $file, 'x');
        }

        self::assertSame(200, $this->controller()->hlsStopAll($this->request('POST', []))->getStatusCode());

        self::assertFileExists($this->hlsTmp . '/Heat (1995)/Heat.mkv');
        self::assertFileDoesNotExist($this->hlsTmp . '/Heat (1995)/' . HlsProcessSupervisor::CANCELLATION_FILE);
        self::assertFileDoesNotExist($this->hlsTmp . '/12_0_abc_snone_bfull/seg_00000.ts');
    }

    /**
     * Rebuilds the controller with a specific listPathStrings result (for the 500 path).
     *
     * @param Result<mixed> $pathsResult
     */
    private function controllerWithPaths(Result $pathsResult): FileStreamController
    {
        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn($pathsResult);
        $this->libraryRepository = $libraryRepository;
        return $this->controller();
    }
}
