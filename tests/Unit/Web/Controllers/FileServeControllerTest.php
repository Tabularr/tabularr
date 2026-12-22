<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Tasks\Staging\StagedOutputLocator;
use App\Web\Controllers\FileServeController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\UnreadableTemporaryFile;
use Tests\Support\Web\CapturesResponseBytes;

/**
 * FileServeController streams raw files to the browser, so its guards are the
 * security surface: serve() must refuse a stored path that collapses outside every
 * configured library root, and serveTrashCompanion() must reject any filename that
 * isn't a bare basename before it touches the disk.
 *
 * The path checks call the real filesystem (is_file/realpath/str_starts_with),
 * so setUp() lays down real sibling directories. An allowed library, a
 * confusable sibling that shares the library's name as a prefix, a loose file
 * outside every root, and a trash dir. Rather than mocking the disk away.
 */
#[AllowMockObjectsWithoutExpectations]
final class FileServeControllerTest extends TestCase
{
    use UnreadableMediaFiles;
    use \Tests\Support\StubsTrashCopies;

    use CreatesTemporaryDirectories;
    use \Tests\Support\Temp\CreatesDirectoryLinks;
    use CapturesResponseBytes;

    private MediaFileRepository&MockObject $mediaFileRepository;
    private LibraryRepository&Stub $libraryRepository;
    private MediaInfoRepository&Stub $mediainfoRepository;
    private Config&Stub $config;

    private string $base;
    private string $libDir;
    private string $siblingDir;
    private string $trashDir;
    private string $insideFile;
    private string $siblingFile;
    private string $looseFile;
    private string $trashFile;
    private string $insideAudioFile;
    private string $trashAudioFile;

    protected function setUp(): void
    {
        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $this->libraryRepository = self::createStub(LibraryRepository::class);
        $this->mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $this->config = self::createStub(Config::class);

        $sep = DIRECTORY_SEPARATOR;
        $this->base = str_replace('/', $sep, $this->createTemporaryDirectory('fileserve'));
        $this->libDir = $this->base . $sep . 'library';
        // Shares "library" as a string prefix but is NOT inside it. The
        // trailing-separator guard is the only thing that keeps it out.
        $this->siblingDir = $this->base . $sep . 'library-extra';
        $this->trashDir = $this->base . $sep . 'trash';
        mkdir($this->libDir, 0777, true);
        mkdir($this->siblingDir, 0777, true);
        mkdir($this->trashDir, 0777, true);

        $this->insideFile = $this->libDir . $sep . 'clip.txt';
        $this->siblingFile = $this->siblingDir . $sep . 'clip.txt';
        $this->looseFile = $this->base . $sep . 'loose.txt';
        $this->trashFile = $this->trashDir . $sep . 'kept.txt';
        $this->insideAudioFile = $this->libDir . $sep . 'song.mp3';
        $this->trashAudioFile = $this->trashDir . $sep . 'song.mp3';
        file_put_contents($this->insideFile, 'hello');
        file_put_contents($this->siblingFile, 'hello');
        file_put_contents($this->looseFile, 'hello');
        file_put_contents($this->trashFile, 'hello');
        file_put_contents($this->insideAudioFile, str_repeat('a', 100));
        file_put_contents($this->trashAudioFile, str_repeat('a', 100));

        $this->config->method('getTrashDir')->willReturn($this->trashDir);
    }

    protected function tearDown(): void
    {
        foreach ([
            $this->insideFile,
            $this->siblingFile,
            $this->looseFile,
            $this->trashFile,
            $this->insideAudioFile,
            $this->trashAudioFile,
        ] as $file) {
        }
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

    private function controller(?LoggerInterface $logger = null): FileServeController
    {
        return new FileServeController(
            $this->mediaFileRepository,
            $this->locator(),
            self::createStub(ResultHandler::class),
            $logger ?? self::createStub(LoggerInterface::class),
            $this->mediainfoRepository,
            self::createStub(StagedOutputLocator::class),
            new \App\Tasks\Execution\History\TrashCompanionLocator($this->copies(), \Tests\Support\TrashLocationsFactory::forConfig($this->config), \Tests\Support\Files\ProbeGuardFactory::probesEverything()),
            $this->downloadLocator(),
            self::playedFile(),
        );
    }

    /** A player's answers as they are on a server that is not Windows, where a file that plays can be moved. */
    private static function playedFile(): \App\Web\Http\PlayedFile
    {
        return new \App\Web\Http\PlayedFile(\App\Core\Platform\HostPlatform::Linux);
    }

    private function downloadLocator(): \App\Web\Services\Files\DownloadFileLocator
    {
        $logger = self::createStub(LoggerInterface::class);

        return new \App\Web\Services\Files\DownloadFileLocator(
            $this->mediaFileRepository,
            new \App\Library\Access\LibraryPathGuard($this->libraryRepository, $logger, self::createStub(ResultHandler::class)),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            $logger,
            new \App\Core\Utils\ResultHandler($logger),
        );
    }

    private function mediaFile(string $filePath, ?string $deletedAt = null, string $ext = 'txt'): MediaFile
    {
        return new MediaFile(
            id: 5,
            mediaItemId: 1,
            libraryId: 1,
            filePath: $filePath,
            filename: basename($filePath),
            fileExtension: $ext,
            fileSize: 5,
            edgeHash: null,
            fileMtime: 0,
            deletedAt: $deletedAt,
            deletedReason: null,
            createdAt: '',
        );
    }

    /** A file the database did not answer about is refused as unavailable, not as not found. */
    public function testAFileReadThatFailsAnswersUnavailableOnEveryServeRoute(): void
    {
        $unreadable = $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable'));
        $this->mediaFileRepository->method('findFileById')->willReturnCallback(static fn(int $id): mixed => $unreadable->findFileById($id));

        $this->assertApiError($this->controller()->serve($this->serveRequest(5)), 503, 'db_error');
        $this->assertApiError($this->controller()->serveTrashedVersion($this->serveRequest(5)), 503, 'db_error');
    }

    private function serveRequest(int $mediaFileId): Request
    {
        return new Request('GET', '/ui/files/' . $mediaFileId . '/serve', [], [], [], ['mediaFileId' => $mediaFileId]);
    }

    // serve(): guards before the disk

    public function testServeRejectsNonPositiveId(): void
    {
        $this->mediaFileRepository->expects(self::never())->method('findFileById');

        $this->assertApiError($this->controller()->serve($this->serveRequest(0)), 400, 'validation_error');
    }

    public function testServeReturnsNotFoundWhenFileMissing(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));

        $this->assertApiError($this->controller()->serve($this->serveRequest(5)), 404, 'not_found');
    }

    public function testServeReturnsNotFoundForSoftDeletedFile(): void
    {
        $this->mediaFileRepository->method('findFileById')
            ->willReturn(FileLookup::found($this->mediaFile($this->insideFile, deletedAt: '2026-01-01 00:00:00')));

        $this->assertApiError($this->controller()->serve($this->serveRequest(5)), 404, 'not_found');
    }

    /** A task replaced the video while it played, so the player that opened it goes on from the copy in the trash. */
    public function testAPlayerGetsTheFileItOpenedFromTheTrash(): void
    {
        file_put_contents($this->trashAudioFile, '0123456789');
        $this->mediaFileRepository->method('findFileById')
            ->willReturn(FileLookup::found($this->mediaFile($this->insideAudioFile, deletedAt: '2026-01-01 00:00:00', ext: '')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::success());

        $response = $this->controller()->serve(new Request('GET', '/ui/files/5/serve', ['play' => '1'], ['range' => 'bytes=4-6'], [], ['mediaFileId' => 5]));

        self::assertSame([206, '456'], [$response->getStatusCode(), $this->responseBytes($response)]);
    }

    public function testServeReturnsNotFoundWhenPathNotOnDisk(): void
    {
        $this->mediaFileRepository->method('findFileById')
            ->willReturn(FileLookup::found($this->mediaFile($this->libDir . DIRECTORY_SEPARATOR . 'gone.txt')));

        $this->assertApiError($this->controller()->serve($this->serveRequest(5)), 404, 'not_found');
    }

    // serve(): the library-scope security boundary

    public function testServeReturnsServerErrorWhenPathListLookupFails(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::databaseFailure('db down'));

        $this->assertApiError($this->controller()->serve($this->serveRequest(5)), 500, 'server_error');
    }

    public function testServeDeniesFileOutsideEveryLibraryPath(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->looseFile)));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));

        $this->assertApiError($this->controller()->serve($this->serveRequest(5)), 403, 'access_denied');
    }

    public function testServeDeniesSiblingDirectoryThatSharesTheLibraryPrefix(): void
    {
        // library-extra/clip.txt is NOT inside library/. It only shares the
        // "library" text prefix. Dropping the trailing separator on the guard
        // would wrongly admit it; this pins that boundary.
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->siblingFile)));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));

        $this->assertApiError($this->controller()->serve($this->serveRequest(5)), 403, 'access_denied');
    }

    public function testServeStreamsFileInsideALibraryPath(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        // MediaInfo is decorative here; a failure just skips the audio-codec log line.
        $this->mediainfoRepository->method('findRecordByMediaFileId')
            ->willReturn(Result::databaseFailure('n/a'));

        $response = $this->controller()->serve($this->serveRequest(5));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('text/', (string) $response->getHeaders()['Content-Type']);
    }

    #[DataProvider('directoryLinkKinds')]
    public function testServeStreamsAFileBehindALinkToOutsideTheLibrary(string $kind): void
    {
        $this->createDirectoryLink($kind, $this->siblingDir, $this->libDir . '/linked');
        $this->mediaFileRepository->expects(self::once())->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->libDir . '/linked/clip.txt')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::success());

        $response = $this->controller()->serve($this->serveRequest(5));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('hello', $this->responseBytes($response));
    }

    public function testServeDeniesAStoredPathWhoseTraversalEscapes(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->libDir . '/../library-extra/clip.txt')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));

        $this->assertApiError($this->controller()->serve($this->serveRequest(5)), 403, 'access_denied');
    }

    /** A work folder's file plays like a library file. `library-extra` is the work folder here. */
    public function testServeStreamsFileInsideAWorkFolder(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->siblingFile)));
        $this->libraryRepository->method('listPathStrings')->willReturnCallback(
            fn(?array $libraryIds = null, bool $includeWorkFolders = false): Result => Result::successWithArray(
                $includeWorkFolders ? [$this->libDir, $this->siblingDir] : [$this->libDir],
            ),
        );
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::databaseFailure('n/a'));

        self::assertSame(200, $this->controller()->serve($this->serveRequest(5))->getStatusCode());
    }

    public function testServeSendsCompleteAssSubtitleBeyondTextPreviewLimit(): void
    {
        $path = $this->libDir . DIRECTORY_SEPARATOR . 'episode.ass';
        $content = "[Script Info]\n[Fonts]\n" . str_repeat('A', 600000) . "\n[Events]\nDialogue: end";
        file_put_contents($path, $content);
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($path, ext: 'ass')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::databaseFailure('n/a'));

        $response = $this->controller()->serve($this->serveRequest(5));

        self::assertSame((string) strlen($content), $response->getHeaders()['Content-Length'] ?? null);
        self::assertSame('bytes', $response->getHeaders()['Accept-Ranges'] ?? null);
    }

    public function testServeKeepsThePreviewLimitForOtherTextFiles(): void
    {
        $path = $this->libDir . DIRECTORY_SEPARATOR . 'large.txt';
        file_put_contents($path, str_repeat('A', 600000));
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($path)));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::databaseFailure('n/a'));

        $response = $this->controller()->serve($this->serveRequest(5));

        self::assertSame('524288', $response->getHeaders()['Content-Length'] ?? null);
        self::assertArrayNotHasKey('Accept-Ranges', $response->getHeaders());
    }

    // serve(): seekability

    /**
     * The preview player can only scrub what the server lets it ask for. This
     * controller used to hand `Response::serveFile` a "supports ranges" flag
     * computed as `str_starts_with($contentType, 'video/')`, so an mp3 came
     * back as a plain 200 with no `Accept-Ranges` and the browser's scrubber
     * was limited to already-buffered audio. Asserted here rather than only on
     * Response, because the wrong argument was the controller's to pass.
     */
    public function testServeAdvertisesRangeSupportForAudio(): void
    {
        $response = $this->serveAudio();

        self::assertSame('audio/mpeg', $response->getHeaders()['Content-Type'] ?? null);
        self::assertSame('bytes', $response->getHeaders()['Accept-Ranges'] ?? null);
    }

    public function testServeAnswersAByteRangeForAudio(): void
    {
        $response = $this->serveAudio('bytes=20-39');

        self::assertSame(206, $response->getStatusCode());
        self::assertSame('bytes 20-39/100', $response->getHeaders()['Content-Range'] ?? null);
        self::assertSame('20', $response->getHeaders()['Content-Length'] ?? null);
    }

    public function testTrashServeAlsoAnswersAByteRangeForAudio(): void
    {
        $request = new Request(
            'GET',
            '/companion',
            [],
            ['range' => 'bytes=20-39'],
            [],
            ['id' => 7],
        );

        $response = $this->controller()->serveTrashCompanion($request);

        self::assertSame(206, $response->getStatusCode());
        self::assertSame('bytes 20-39/100', $response->getHeaders()['Content-Range'] ?? null);
    }

    private function serveAudio(?string $range = null): Response
    {
        $this->mediaFileRepository->method('findFileById')
            ->willReturn(FileLookup::found($this->mediaFile($this->insideAudioFile, ext: 'mp3')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        $this->mediainfoRepository->method('findRecordByMediaFileId')
            ->willReturn(Result::databaseFailure('n/a'));

        $request = new Request(
            'GET',
            '/ui/files/5/serve',
            [],
            $range === null ? [] : ['range' => $range],
            [],
            ['mediaFileId' => 5],
        );

        return $this->controller()->serve($request);
    }

    // download(): a library file offered to save

    private function downloadRequest(?string $range = null, string $method = 'GET'): Request
    {
        return new Request($method, '/ui/files/5/download', [], $range === null ? [] : ['range' => $range], [], ['mediaFileId' => 5]);
    }

    public function testDownloadOffersALibraryFileToSaveUnderItsName(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideAudioFile, ext: 'mp3')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));

        $response = $this->controller()->download($this->downloadRequest());

        self::assertSame(200, $response->getStatusCode());
        $headers = $response->getHeaders();
        self::assertSame("attachment; filename=\"song.mp3\"; filename*=UTF-8''song.mp3", $headers['Content-Disposition'] ?? null);
        self::assertSame('application/octet-stream', $headers['Content-Type'] ?? null);
        self::assertSame('bytes', $headers['Accept-Ranges'] ?? null);
        self::assertSame('100', $headers['Content-Length'] ?? null);
        self::assertSame(str_repeat('a', 100), $this->responseBytes($response));
    }

    /** A large file resumes where a broken download stopped, so the range is honored. */
    public function testDownloadAnswersAByteRange(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideAudioFile, ext: 'mp3')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));

        $response = $this->controller()->download($this->downloadRequest('bytes=90-'));

        self::assertSame(206, $response->getStatusCode());
        self::assertSame('bytes 90-99/100', $response->getHeaders()['Content-Range'] ?? null);
        self::assertSame(str_repeat('a', 10), $this->responseBytes($response));
    }

    public function testDownloadRefusesAFileOutsideEveryLibrary(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->looseFile)));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));

        $response = $this->controller()->download($this->downloadRequest());

        $this->assertApiError($response, 403, 'access_denied');
        self::assertStringNotContainsString('hello', $this->responseBytes($response));
    }

    /** Play follows a linked folder out of the library, and Download, like Upload, does not. */
    #[DataProvider('directoryLinkKinds')]
    public function testDownloadRefusesAFileThroughALinkToOutsideTheLibrary(string $kind): void
    {
        $this->createDirectoryLink($kind, $this->siblingDir, $this->libDir . '/linked');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->libDir . '/linked/clip.txt')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));

        $response = $this->controller()->download($this->downloadRequest());

        $this->assertApiError($response, 403, 'access_denied');
        self::assertStringNotContainsString('hello', $this->responseBytes($response));
    }

    public function testDownloadAnswersAHeadWithTheHeadersAlone(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideAudioFile, ext: 'mp3')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));

        $response = $this->controller()->download($this->downloadRequest(method: 'HEAD'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('100', $response->getHeaders()['Content-Length'] ?? null);
        self::assertSame('', $this->responseBytes($response));
    }

    /** The menu asks with a HEAD before each download, so only the GET that follows is one. */
    #[DataProvider('downloadMethods')]
    public function testOnlyAGetIsLoggedAsADownload(string $method, int $lines): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideAudioFile, ext: 'mp3')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly($lines))->method('info');

        self::assertSame(200, $this->controller($logger)->download($this->downloadRequest(method: $method))->getStatusCode());
    }

    /** @return iterable<string, array{string, int}> */
    public static function downloadMethods(): iterable
    {
        yield 'HEAD' => ['HEAD', 0];
        yield 'GET' => ['GET', 1];
    }

    // serveTrashCompanion(): the basename-traversal guard

    /**
     * Play serves a staged output the row names, as the type its own extension names before the waiting
     * ending, and a row that is gone is a 404.
     */
    public function testAStagedOutputIsServedByRowAndIndex(): void
    {
        $path = $this->createTemporaryDirectory('staged-serve') . '/.part.a1b2c3d4.mkv.tabularr-part';
        file_put_contents($path, 'matroska bytes');
        $locator = self::createStub(StagedOutputLocator::class);
        $locator->method('playablePath')->willReturnMap([[7, 0, $path], [7, 1, null]]);
        $controller = new FileServeController(
            $this->mediaFileRepository,
            $this->locator(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            $this->mediainfoRepository,
            $locator,
            new \App\Tasks\Execution\History\TrashCompanionLocator($this->copies(), \Tests\Support\TrashLocationsFactory::forConfig($this->config), \Tests\Support\Files\ProbeGuardFactory::probesEverything()),
            $this->downloadLocator(),
            self::playedFile(),
        );

        $served = $controller->serveStagedOutput(new Request('GET', '/ui/staged/7/outputs/0/serve', [], [], [], ['id' => 7, 'index' => 0]));
        $gone = $controller->serveStagedOutput(new Request('GET', '/ui/staged/7/outputs/1/serve', [], [], [], ['id' => 7, 'index' => 1]));

        self::assertSame(200, $served->getStatusCode());
        self::assertSame('video/x-matroska', $served->getHeaders()['Content-Type'] ?? null);
        $this->assertApiError($gone, 404, 'not_found');
    }

    /**
     * A staged output or a trash companion whose resolved path became a link to a file outside
     * the libraries after its locator checked it sends nothing of that file.
     */
    public function testAResolvedPathThatBecameALinkSendsNothing(): void
    {
        $swapped = $this->libDir . DIRECTORY_SEPARATOR . 'swapped.mkv';
        if (!@symlink($this->looseFile, $swapped)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
        $staged = self::createStub(StagedOutputLocator::class);
        $staged->method('playablePath')->willReturn($swapped);
        $companions = self::createStub(\App\Tasks\Execution\History\TrashCompanionLocator::class);
        $companions->method('path')->willReturn(Result::successWithString($swapped));
        $controller = new FileServeController(
            $this->mediaFileRepository,
            $this->locator(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            $this->mediainfoRepository,
            $staged,
            $companions,
            $this->downloadLocator(),
            self::playedFile(),
        );

        $output = $controller->serveStagedOutput(new Request('GET', '/ui/staged/7/outputs/0/serve', [], [], [], ['id' => 7, 'index' => 0]));
        $companion = $controller->serveTrashCompanion($this->trashRequest(2));

        self::assertSame(404, $output->getStatusCode());
        self::assertSame(404, $companion->getStatusCode());
        self::assertStringNotContainsString('hello', $this->responseBytes($output) . $this->responseBytes($companion));
    }

    private function trashRequest(int $id): Request
    {
        return new Request('GET', '/companion', [], [], [], ['id' => $id]);
    }

    public function testTrashStreamsARecordedTextCompanion(): void
    {
        $response = $this->controller()->serveTrashCompanion($this->trashRequest(2));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('text/', (string) $response->getHeaders()['Content-Type']);
    }

    #[DataProvider('missingCompanions')]
    public function testCompanionMissesAnswerNotFound(int $id): void
    {
        $request = new Request('GET', '/companion', [], [], [], ['id' => $id]);
        $this->assertApiError($this->controller()->serveTrashCompanion($request), 404, 'not_found');
    }

    /** @return list<array{int}> */
    public static function missingCompanions(): array
    {
        return [[0], [-1], [99]];
    }

    /** Copy 7 is the audio backup and copy 2 the text one. */
    private function copies(): \App\Library\Files\TrashCopyRepository
    {
        return self::trashCopies([7 => $this->trashAudioFile, 2 => $this->trashFile]);
    }

    // Helpers

    private function assertApiError(Response $response, int $status, string $code): void
    {
        self::assertSame($status, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        self::assertFalse($decoded['ok']);
        $error = $decoded['error'];
        self::assertIsArray($error);
        self::assertSame($code, $error['code']);
    }

    /** @return iterable<string, array{string, string, ?string, int, array<string, string>, string}> */
    public static function byteRequests(): iterable
    {
        foreach (['serve', 'serveTrashCompanion', 'serveTrashedVersion', 'serveStagedOutput'] as $action) {
            foreach (['GET', 'HEAD'] as $method) {
                foreach ([
                    'full' => [null, 200, ['Content-Length' => '10'], '0123456789'],
                    'range' => ['bytes=2-4', 206, ['Content-Range' => 'bytes 2-4/10', 'Content-Length' => '3'], '234'],
                    'suffix' => ['bytes=-2', 206, ['Content-Range' => 'bytes 8-9/10', 'Content-Length' => '2'], '89'],
                    'open end' => ['bytes=8-', 206, ['Content-Range' => 'bytes 8-9/10', 'Content-Length' => '2'], '89'],
                    'unsatisfiable' => ['bytes=10-', 416, ['Content-Range' => 'bytes */10', 'Content-Length' => '0'], ''],
                    'malformed' => ['garbage', 200, ['Content-Length' => '10'], '0123456789'],
                ] as $label => [$range, $status, $headers, $body]) {
                    yield $action . ' ' . $method . ' ' . $label => [$action, $method, $range, $status, $headers, $method === 'HEAD' ? '' : $body];
                }
            }
        }
    }

    /**
     * Byte actions preserve the requested range and omit the body for HEAD.
     * @param array<string, string> $headers
     */
    #[DataProvider('byteRequests')]
    public function testAllByteActionsPinHeadersAndStreamedBytes(string $action, string $method, ?string $range, int $status, array $headers, string $body): void
    {
        file_put_contents($this->insideAudioFile, '0123456789');
        file_put_contents($this->trashAudioFile, '0123456789');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile(
            $this->insideAudioFile,
            deletedAt: $action === 'serveTrashedVersion' ? '2026-01-01' : null,
            ext: '',
        )));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->base . '/missing', $this->libDir]));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::success());
        $staged = self::createStub(StagedOutputLocator::class);
        $staged->method('playablePath')->willReturn($this->insideAudioFile);
        $controller = new FileServeController(
            $this->mediaFileRepository,
            $this->locator(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            $this->mediainfoRepository,
            $staged,
            new \App\Tasks\Execution\History\TrashCompanionLocator($this->copies(), \Tests\Support\TrashLocationsFactory::forConfig($this->config), \Tests\Support\Files\ProbeGuardFactory::probesEverything()),
            $this->downloadLocator(),
            self::playedFile(),
        );
        $request = new Request($method, '/bytes', ['filename' => 'song.mp3'], $range === null ? [] : ['range' => $range], [], ['mediaFileId' => 5, 'id' => 7, 'index' => 0]);
        $response = match ($action) {
            'serve' => $controller->serve($request),
            'serveTrashCompanion' => $controller->serveTrashCompanion($request),
            'serveTrashedVersion' => $controller->serveTrashedVersion($request),
            default => $controller->serveStagedOutput($request),
        };

        self::assertSame(
            [$status, ['Content-Type' => 'audio/mpeg', 'Accept-Ranges' => 'bytes', ...$headers], $body],
            [$response->getStatusCode(), $response->getHeaders(), $this->responseBytes($response)],
        );
    }

    /** @return array<string, array{int, ?string, string}> */
    public static function unavailableTrashVersions(): array
    {
        return [
            'invalid id' => [0, null, 'Invalid media_file_id'],
            'live row' => [5, null, 'No trashed copy for this file'],
            'missing trash copy' => [5, '2026-01-01', 'The trashed copy is no longer available'],
        ];
    }

    /** A trashed version needs a deleted row and an available copy. */
    #[DataProvider('unavailableTrashVersions')]
    public function testUnavailableTrashedVersionsHaveCompleteErrors(int $id, ?string $deleted, string $message): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->libDir . '/gone.mp3', $deleted, 'mp3')));
        $response = $this->controller()->serveTrashedVersion($this->serveRequest($id));

        self::assertSame(
            [$id === 0 ? 400 : 404, ['Content-Type' => 'application/json; charset=UTF-8'],
                ['ok' => false, 'error' => ['code' => $id === 0 ? 'validation_error' : 'not_found', 'message' => $message, 'meta' => []]]],
            [$response->getStatusCode(), $response->getHeaders(), json_decode($response->getBody(), true)],
        );
    }

    /** The text preview ignores ranges and sends only the configured excerpt. */
    public function testTextPreviewPinsTheTruncatedBytesAndHeaders(): void
    {
        file_put_contents($this->insideFile, str_repeat('a', 524288) . 'excluded');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::databaseFailure('unavailable'));
        $response = $this->controller()->serve(new Request('GET', '/bytes', [], ['range' => 'bytes=2-4'], [], ['mediaFileId' => 5]));

        self::assertSame(
            [200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Content-Length' => '524288'], str_repeat('a', 524288)],
            [$response->getStatusCode(), $response->getHeaders(), $this->responseBytes($response)],
        );
    }

    /** @return array<string, array{string, int, string, string}> */
    public static function refusedFileRequests(): array
    {
        return [
            'missing row' => ['missing', 404, 'not_found', 'File not found'],
            'deleted row' => ['deleted', 404, 'not_found', 'File not found'],
            'missing disk file' => ['disk', 404, 'not_found', 'File not accessible on disk'],
            'outside library' => ['outside', 403, 'access_denied', 'Access denied: file is outside all library paths'],
            'library lookup failure' => ['database', 500, 'server_error', 'Unable to verify file path security'],
        ];
    }

    /** Live file serving refuses missing files and paths outside the library scope. */
    #[DataProvider('refusedFileRequests')]
    public function testFileRefusalsPinTheCompleteError(string $case, int $status, string $code, string $message): void
    {
        $file = $case === 'missing' ? null : $this->mediaFile(
            match ($case) {
                'disk' => $this->libDir . '/gone.txt', 'outside' => $this->siblingFile, default => $this->insideFile,
            },
            deletedAt: $case === 'deleted' ? '2026-01-01' : null,
        );
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($file));
        $this->libraryRepository->method('listPathStrings')->willReturn($case === 'database'
            ? Result::databaseFailure('unavailable') : Result::successWithArray([$this->libDir]));
        $response = $this->controller()->serve($this->serveRequest(5));

        self::assertSame(
            [$status, ['Content-Type' => 'application/json; charset=UTF-8'],
                ['ok' => false, 'error' => ['code' => $code, 'message' => $message, 'meta' => []]]],
            [$response->getStatusCode(), $response->getHeaders(), json_decode($response->getBody(), true)],
        );
    }

    /** A file without read permission returns an accessibility error before streaming. */
    public function testUnreadableFileHasACompleteAccessibilityError(): void
    {
        if (!stream_wrapper_register('unreadabletest', UnreadableTemporaryFile::class)) {
            self::fail('The unreadable file fixture cannot register its stream wrapper.');
        }
        try {
            $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile('unreadabletest://' . $this->insideFile)));
            $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libDir]));
            $response = $this->controller()->serve($this->serveRequest(5));

            self::assertSame(
                [404, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => false,
                    'error' => ['code' => 'not_found', 'message' => 'File not accessible on disk', 'meta' => []]]],
                [$response->getStatusCode(), $response->getHeaders(), json_decode($response->getBody(), true)],
            );
        } finally {
            stream_wrapper_unregister('unreadabletest');
        }
    }
    public function testSuffixedDefaultSubtitleServesAsTextAndForeignEntriesAreRejected(): void
    {
        $root = $this->createTemporaryDirectory('companion') . '/.trash';
        mkdir($root);
        $path = $root . '/a.srt.trashed';
        file_put_contents($path, '1\n00:00:01,000 --> 00:00:02,000\nHello');
        $history = self::trashCopies([1 => $path, 2 => $this->insideFile]);
        $config = self::createStub(Config::class);
        $controller = new FileServeController(
            $this->mediaFileRepository,
            $this->locator(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            $this->mediainfoRepository,
            self::createStub(StagedOutputLocator::class),
            new \App\Tasks\Execution\History\TrashCompanionLocator($history, \Tests\Support\TrashLocationsFactory::forConfig($config), \Tests\Support\Files\ProbeGuardFactory::probesEverything()),
            $this->downloadLocator(),
            self::playedFile(),
        );
        $response = $controller->serveTrashCompanion(new Request('GET', '/', [], [], [], ['id' => 1]));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('text/', $response->getHeaders()['Content-Type']);
        self::assertStringContainsString('Hello', $this->responseBytes($response));
        self::assertSame(404, $controller->serveTrashCompanion(new Request('GET', '/', [], [], [], ['id' => 2]))->getStatusCode());
    }
}
