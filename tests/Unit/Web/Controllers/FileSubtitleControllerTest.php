<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ToolInputFormats;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Web\Controllers\FileSubtitleController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\Files\PlayableFileLocator;
use App\Web\Services\Files\PlaybackSource;
use App\Web\Services\Files\SubtitleVttConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\BuildsPlaybackSubjects;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Subtitles\EmbeddedSubtitleReaderFactory;
use Tests\Support\Subtitles\EmbeddedTextCueReaderFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\UnreadableTemporaryFile;
use Tests\Support\ToolPaths;
use Tests\Support\Web\CapturesResponseBytes;

/**
 * The read-only subtitle endpoints. The security-critical one is
 * embeddedSubtitle(), which shells out to ffmpeg. It must refuse any media file
 * that resolves outside every configured library path before building a command,
 * exactly like the file-serving proxy. The rest cover the shape guards (bad id /
 * deleted / not-on-disk) and the subtitle-conversion dispatch, run through the REAL
 * SubtitleVttConverter + LanguageUtils so the format branches and label parsing are
 * exercised for real. Repositories are mocked; on-disk paths are real temp files.
 */
final class FileSubtitleControllerTest extends TestCase
{
    use UnreadableMediaFiles;
    use AssertsResults;
    use CreatesTemporaryDirectories;
    use CapturesResponseBytes;
    use BuildsPlaybackSubjects;

    /** What the staged output locator answers for every output. */
    private string|false|null $stagedPath = null;

    /** The staged row the Subs menu of a staged video reads. */
    private ?StagedOutput $stagedRow = null;

    /** @var Result<string>|null What the trash copy locator answers, or no copy. */
    private ?Result $trashCopyPath = null;

    private MediaFileRepository&Stub $mediaFileRepository;
    private LibraryRepository&Stub $libraryRepository;

    private string $lib;
    private string $outside;
    private EmbeddedTextStore $embeddedTextStore;

    /** @var list<string> embedded text entries the cache asked to extract */
    private array $extractionsStarted = [];

    protected function setUp(): void
    {
        $this->mediaFileRepository = self::createStub(MediaFileRepository::class);
        $this->libraryRepository = self::createStub(LibraryRepository::class);

        $sep = DIRECTORY_SEPARATOR;
        $base = str_replace('/', $sep, $this->createTemporaryDirectory('filesub'));
        $this->lib = $base . $sep . 'library';
        $this->outside = $base . $sep . 'outside';
        mkdir($this->lib, 0777, true);
        mkdir($this->outside, 0777, true);
        $this->embeddedTextStore = new EmbeddedTextStore($base . $sep . 'embedded-text');
    }

    protected function tearDown(): void
    {
        @rmdir(dirname($this->lib));
    }

    private function controller(?ToolPathResolver $toolPaths = null, ?LoggerInterface $readerLogger = null): FileSubtitleController
    {
        $logger = self::createStub(LoggerInterface::class);

        $resultHandler = self::createStub(ResultHandler::class);
        $locator = new PlayableFileLocator(
            $this->mediaFileRepository,
            new \App\Library\Access\LinkedFileRule($this->libraryRepository, new \App\Core\Utils\ResultHandler($logger)),
            new TrashSourceResolver($logger, \Tests\Support\TrashLocationsFactory::forConfig(self::createStub(Config::class))),
            $logger,
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            \Tests\Support\Files\InMemoryMountPointRecord::noSharesAnywhere(),
            new \App\Core\Utils\ResultHandler($logger),
        );

        return new FileSubtitleController(
            $this->mediaFileRepository,
            $logger,
            new SubtitleVttConverter(),
            new SubtitleTextNormalizer($logger),
            new LanguageUtils(),
            $locator,
            $this->playbackSubjects($locator, self::createStub(MediaInfoRepository::class), $this->stagedPath, $this->stagedRow, $this->trashCopyPath),
            $this->stagedRows(),
            EmbeddedSubtitleReaderFactory::with(self::createStub(CommandRunner::class), $readerLogger ?? $logger, toolPaths: $toolPaths ?? ToolPaths::offPath()),
            new EmbeddedTextCache($this->embeddedTextStore, $this->launcher(), $resultHandler, $logger),
            EmbeddedTextCueReaderFactory::real(),
            new \App\Core\Utils\ResultHandler($logger),
        );
    }

    private function stagedRows(): StagedOutputRepository
    {
        $rows = self::createStub(StagedOutputRepository::class);
        $rows->method('find')->willReturn(Result::successWithNullableObject($this->stagedRow, StagedOutput::class));

        return $rows;
    }

    /** @param array<string, mixed> $query */
    private function stagedRequest(int $stagedId, int $index, array $query = []): Request
    {
        return new Request('GET', '/ui/staged/x', $query, [], [], ['id' => (string) $stagedId, 'index' => (string) $index]);
    }

    /** A fake ffmpeg that prints the arguments it was given, so a test reads which file it opened. */
    /**
     * The argument the tool was given right after `$flag`.
     *
     * @param array<mixed> $argv
     */
    private static function argumentAfter(array $argv, string $flag): mixed
    {
        $at = array_search($flag, $argv, true);
        self::assertIsInt($at, $flag . ' was not passed to the tool.');

        return $argv[$at + 1] ?? null;
    }

    /**
     * A stand-in ffmpeg that writes its arguments, or, given `$output`, writes them to
     * arguments.json beside it and writes that file's bytes instead.
     */
    private function argumentEcho(?string $output = null): ToolPathResolver
    {
        $script = $this->lib . '/arguments.php';
        file_put_contents($script, $output === null
            ? '<?php echo json_encode(array_slice($argv, 1), JSON_UNESCAPED_SLASHES);'
            : '<?php file_put_contents(' . var_export(dirname($output) . '/arguments.json', true) . ', json_encode(array_slice($argv, 1), JSON_UNESCAPED_SLASHES));'
                . ' echo file_get_contents(' . var_export($output, true) . ');');
        $tool = $this->lib . (PHP_OS_FAMILY === 'Windows' ? '/ffmpeg.cmd' : '/ffmpeg');
        file_put_contents($tool, PHP_OS_FAMILY === 'Windows'
            ? '@echo off' . "\n" . '"' . PHP_BINARY . '" "' . $script . '" %*' . "\n"
            : '#!/bin/sh' . "\n" . 'exec "' . PHP_BINARY . '" "' . $script . '" "$@"' . "\n");
        chmod($tool, 0700);

        return ToolPaths::configured(['ffmpeg' => $tool]);
    }

    private function launcher(): EmbeddedTextExtractionLauncher
    {
        $launcher = self::createStub(EmbeddedTextExtractionLauncher::class);
        $launcher->method('launch')->willReturnCallback(function (EmbeddedTextKey $key): Result {
            $this->extractionsStarted[] = $key->directoryName();

            return Result::success();
        });

        return $launcher;
    }

    private function file(int $id, string $path, string $ext = 'srt', ?string $deletedAt = null): MediaFile
    {
        return new MediaFile(
            id: $id,
            mediaItemId: 1,
            libraryId: 1,
            filePath: $path,
            filename: $path === '' ? '' : basename($path),
            fileExtension: $ext,
            fileSize: 1,
            edgeHash: null,
            fileMtime: 0,
            deletedAt: $deletedAt,
            deletedReason: null,
            createdAt: '',
        );
    }

    /** A file the database did not answer about is refused as unavailable, not as not found. */
    public function testAFileReadThatFailsAnswersUnavailable(): void
    {
        $unreadable = $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable'));
        $this->mediaFileRepository->method('findFileById')->willReturnCallback(static fn(int $id): mixed => $unreadable->findFileById($id));

        self::assertSame([503, 503], [$this->controller()->subtitles($this->get(5))->getStatusCode(), $this->controller()->subtitleVtt($this->get(5))->getStatusCode()]);
    }

    /** @param array<string, mixed> $query */
    private function get(int $mediaFileId, array $query = []): Request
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

    // subtitles()

    public function testSubtitlesRejectsAnInvalidId(): void
    {
        self::assertSame(400, $this->controller()->subtitles($this->get(0))->getStatusCode());
    }

    public function testSubtitlesReturnsNotFoundForADeletedFile(): void
    {
        $this->mediaFileRepository->method('findFileById')
            ->willReturn(FileLookup::found($this->file(5, $this->lib . '/x.mkv', deletedAt: '2026-01-01')));

        self::assertSame(404, $this->controller()->subtitles($this->get(5))->getStatusCode());
    }

    public function testSubtitlesLabelsEachSiblingByLanguageForcedFlagAndExtension(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $this->lib . '/Movie.mkv')));
        $this->mediaFileRepository->method('findSubtitleSiblings')->willReturn([
            ['id' => 11, 'file_path' => $this->lib . '/Movie.en.forced.srt', 'file_extension' => 'srt', 'filename' => 'Movie.en.forced.srt'],
            ['id' => 12, 'file_path' => $this->lib . '/Movie.srt', 'file_extension' => 'srt', 'filename' => 'Movie.srt'],
        ]);

        $data = $this->json($this->controller()->subtitles($this->get(5)))['data'];
        self::assertIsArray($data);
        $subs = $data['subtitles'];
        self::assertIsArray($subs);
        self::assertCount(2, $subs);
        self::assertIsArray($subs[0]);
        self::assertIsArray($subs[1]);
        // Language name resolved, forced flag surfaced, extension appended.
        self::assertSame('English [Forced] [SRT]', $subs[0]['label']);
        // No language token in the name to the base name is used verbatim.
        self::assertSame('Movie [SRT]', $subs[1]['label']);
    }

    // subtitleVtt()

    public function testSubtitleVttReturnsNotAccessibleWhenTheFileIsMissingOnDisk(): void
    {
        $this->mediaFileRepository->method('findFileById')
            ->willReturn(FileLookup::found($this->file(5, $this->lib . '/ghost.srt')));

        $response = $this->controller()->subtitleVtt($this->get(5));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testSubtitleVttPassesThroughAnExistingVttUnchanged(): void
    {
        $path = $this->lib . '/clip.vtt';
        file_put_contents($path, "WEBVTT\n\n00:00.000 --> 00:01.000\nhi\n");
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'vtt')));

        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $response = $this->controller()->subtitleVtt($this->get(5));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/vtt; charset=UTF-8', $response->getHeaders()['Content-Type'] ?? null);
        self::assertStringContainsString('WEBVTT', $response->getBody());
    }

    /**
     * A file that changes after the locator checked it is refused with 404, as a serve refuses
     * it, rather than answered as an empty track.
     */
    public function testSubtitleVttRefusesAFileThatChangedAfterItsCheck(): void
    {
        $path = $this->lib . '/clip.srt';
        file_put_contents($path, "1\n00:00:00,000 --> 00:00:01,000\nhi\n");
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path)));
        // The locator reads the roots after the disk answered for the file, so the file goes then.
        $this->libraryRepository->method('listPathStrings')->willReturnCallback(function () use ($path): Result {
            @unlink($path);

            return Result::successWithArray([$this->lib]);
        });

        $response = $this->controller()->subtitleVtt($this->get(5));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            ['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'The subtitle file changed or cannot be read, so it was not sent.', 'meta' => []]],
            $this->json($response),
        );
    }

    public function testSubtitleVttRefusesAFileOutsideEveryLibrary(): void
    {
        $path = $this->outside . '/private.vtt';
        file_put_contents($path, "WEBVTT

00:00.000 --> 00:01.000
private
");
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'vtt')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));

        $response = $this->controller()->subtitleVtt($this->get(5));

        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('private', $response->getBody());
    }

    public function testSubtitleVttConvertsAnSrtToVtt(): void
    {
        $path = $this->lib . '/clip.srt';
        file_put_contents($path, "1\r\n00:00:01,000 --> 00:00:02,000\r\nHello\r\n");
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'srt')));

        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $response = $this->controller()->subtitleVtt($this->get(5));

        self::assertSame(200, $response->getStatusCode());
        $body = $response->getBody();
        // Real converter output: a VTT header and the comma to dot timestamp rewrite.
        self::assertStringContainsString('WEBVTT', $body);
        self::assertStringContainsString('00:00:01.000 --> 00:00:02.000', $body);
    }

    public function testSubtitleVttConvertsWindows1252SrtTextToUtf8(): void
    {
        $path = $this->lib . '/legacy.srt';
        $windows1252 = "1\r\n00:00:01,000 --> 00:00:02,000\r\nIt\x92s a caf\xE9\r\n";
        file_put_contents($path, $windows1252);
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'srt')));

        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $response = $this->controller()->subtitleVtt($this->get(5));

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(mb_check_encoding($response->getBody(), 'UTF-8'));
        self::assertStringContainsString('It’s a café', $response->getBody());
    }

    public function testSubtitleVttConvertsWindows1252VttTextToUtf8(): void
    {
        $path = $this->lib . '/legacy.vtt';
        $windows1252 = "WEBVTT\r\n\r\n00:01.000 --> 00:02.000\r\n\x93Cr\xE8me br\xFBl\xE9e\x94\r\n";
        file_put_contents($path, $windows1252);
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'vtt')));

        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $response = $this->controller()->subtitleVtt($this->get(5));

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(mb_check_encoding($response->getBody(), 'UTF-8'));
        self::assertStringContainsString('“Crème brûlée”', $response->getBody());
    }

    // embeddedSubtitle(). The ffmpeg security boundary

    public function testEmbeddedRejectsAFileMissingOnDisk(): void
    {
        $this->mediaFileRepository->method('findFileById')
            ->willReturn(FileLookup::found($this->file(5, $this->lib . '/ghost.mkv')));

        self::assertSame(404, $this->controller()->embeddedSubtitle($this->get(5))->getStatusCode());
    }

    public function testEmbeddedReturnsServerErrorWhenLibraryPathsCannotBeListed(): void
    {
        $path = $this->lib . '/movie.mkv';
        file_put_contents($path, 'x');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'mkv')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::databaseFailure('db down'));

        self::assertSame(500, $this->controller()->embeddedSubtitle($this->get(5))->getStatusCode());
    }

    public function testEmbeddedRefusesAFileOutsideEveryLibraryPath(): void
    {
        // A real, readable file that sits outside the one configured library root
        // must never reach an ffmpeg command line.
        $path = $this->outside . '/secret.mkv';
        file_put_contents($path, 'x');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'mkv')));
        $this->libraryRepository->method('listPathStrings')
            ->willReturn(Result::successWithArray([$this->lib]));

        $response = $this->controller()->embeddedSubtitle($this->get(5));

        self::assertSame(403, $response->getStatusCode());
        $error = $this->json($response)['error'];
        self::assertIsArray($error);
        self::assertSame('access_denied', $error['code']);
    }

    public function testEmbeddedStreamsAFileInsideALibraryPath(): void
    {
        $path = $this->lib . '/movie.mkv';
        file_put_contents($path, 'x');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'mkv')));
        $this->libraryRepository->method('listPathStrings')
            ->willReturn(Result::successWithArray([$this->lib]));

        // The allowed path returns a streaming response; the ffmpeg callback is not
        // invoked here (the body is never consumed), so no process is spawned.
        $response = $this->controller()->embeddedSubtitle($this->get(5, ['format' => 'vtt']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/vtt; charset=UTF-8', $response->getHeaders()['Content-Type'] ?? null);
    }

    /**
     * A bitmap track's packets are copied into the container its reader takes. FFmpeg's sup
     * muxer refuses every codec but PGS, so a VobSub track asked for as sup came back empty,
     * and Matroska carries VobSub and every other bitmap codec.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function bitmapContainers(): iterable
    {
        yield 'PGS as sup' => ['sup', 'sup'];
        yield 'any other bitmap codec as Matroska' => ['mks', 'matroska'];
    }

    #[DataProvider('bitmapContainers')]
    public function testABitmapTrackIsCopiedIntoTheContainerItsFormatNames(string $format, string $muxer): void
    {
        $path = $this->lib . '/movie.mkv';
        file_put_contents($path, 'x');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'mkv')));
        $this->libraryRepository->method('listPathStrings')
            ->willReturn(Result::successWithArray([$this->lib]));

        $response = $this->controller($this->argumentEcho())->embeddedSubtitle($this->get(5, ['track' => '2', 'format' => $format]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/octet-stream', $response->getHeaders()['Content-Type'] ?? null);
        $argv = json_decode($this->responseBytes($response), true);
        self::assertIsArray($argv);
        self::assertSame('0:s:2', self::argumentAfter($argv, '-map'));
        self::assertSame('copy', self::argumentAfter($argv, '-c:s'));
        self::assertSame($muxer, self::argumentAfter($argv, '-f'));
    }

    /** The viewer's stream is the command the reader builds, whose log line says ffmpeg reads the whole file. */
    public function testTheStreamComesFromTheReader(): void
    {
        $path = $this->lib . '/movie.mkv';
        file_put_contents($path, 'x');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'mkv')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $logger = new SpyLogger();

        $response = $this->controller($this->argumentEcho(), $logger)->embeddedSubtitle($this->get(5, ['track' => '2', 'format' => 'sup']));

        self::assertSame(200, $response->getStatusCode());
        $message = $logger->entries[0]['message'] ?? '';
        self::assertIsString($message);
        self::assertStringContainsString('Streaming subtitle 3 of', $message);
        self::assertStringContainsString('as sup with ffmpeg over the whole file', $message);
    }

    /**
     * libbitsub reads DVB only from MPEG PES packets. FFmpeg has no muxer that writes bare PES
     * packets, so the track is copied into MPEG-TS with no mux delay, which would move every
     * cue 1.4 s later, and the response carries the PES packets the transport packets hold.
     */
    public function testADvbTrackIsSentAsThePesPacketsOfAnMpegTsCopy(): void
    {
        $path = $this->lib . '/movie.mkv';
        file_put_contents($path, 'x');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'mkv')));
        $this->libraryRepository->method('listPathStrings')
            ->willReturn(Result::successWithArray([$this->lib]));
        $pes = "\x00\x00\x01\xbd\x00\x0c\x80\x80\x05\x21\x00\x01\x00\x01\x20\x00\x0f\xff";
        $packet = "\x47\x41\x00\x30" . chr(183 - strlen($pes)) . "\x00" . str_repeat("\xff", 182 - strlen($pes)) . $pes;
        file_put_contents($this->lib . '/transport.ts', $packet);

        $response = $this->controller($this->argumentEcho($this->lib . '/transport.ts'))
            ->embeddedSubtitle($this->get(5, ['track' => '1', 'format' => 'pes']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/octet-stream', $response->getHeaders()['Content-Type'] ?? null);
        self::assertSame($pes, $this->responseBytes($response));
        $argv = json_decode((string) file_get_contents($this->lib . '/arguments.json'), true);
        self::assertIsArray($argv);
        self::assertSame('0:s:1', self::argumentAfter($argv, '-map'));
        self::assertSame('copy', self::argumentAfter($argv, '-c:s'));
        self::assertSame('0', self::argumentAfter($argv, '-muxdelay'));
        self::assertSame('0', self::argumentAfter($argv, '-muxpreload'));
        self::assertSame('mpegts', self::argumentAfter($argv, '-f'));
    }

    // A staged output and a trash copy, whose embedded subtitles the player reads through their own routes

    public function testAStagedOutputsEmbeddedSubtitleIsReadFromTheOutputItself(): void
    {
        $output = $this->lib . '/.tmp/movie.out.mkv';
        mkdir(dirname($output));
        file_put_contents($output, 'staged video');
        $this->stagedPath = (string) realpath($output);

        $response = $this->controller($this->argumentEcho())->embeddedSubtitle($this->stagedRequest(5, 0, ['track' => '1']), PlaybackSource::StagedOutput);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/vtt; charset=UTF-8', $response->getHeaders()['Content-Type'] ?? null);
        $argv = json_decode($this->responseBytes($response), true);
        self::assertIsArray($argv);
        self::assertSame(realpath($output), self::argumentAfter($argv, '-i'));
        self::assertSame('0:s:1', self::argumentAfter($argv, '-map'));
    }

    public function testAStagedOutputOnADriveThatDoesNotAnswerHasNoEmbeddedSubtitle(): void
    {
        $this->stagedPath = false;

        $response = $this->controller()->embeddedSubtitle($this->stagedRequest(5, 0), PlaybackSource::StagedOutput);

        self::assertSame(503, $response->getStatusCode());
    }

    public function testAStagedOutputThatIsNoLongerWaitingHasNoEmbeddedSubtitle(): void
    {
        $response = $this->controller()->embeddedSubtitle($this->stagedRequest(5, 0), PlaybackSource::StagedOutput);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testATrashCopysEmbeddedSubtitleIsReadFromTheCopy(): void
    {
        $copy = $this->lib . '/movie.mkv.trashed';
        file_put_contents($copy, 'trashed video');
        $this->trashCopyPath = Result::successWithString((string) realpath($copy), '', LogLevel::Debug);

        $response = $this->controller($this->argumentEcho())->embeddedSubtitle(
            new Request('GET', '/ui/trash-copies/x', ['format' => 'ass'], [], [], ['id' => '9']),
            PlaybackSource::TrashCopy,
        );

        self::assertSame(200, $response->getStatusCode());
        $argv = json_decode($this->responseBytes($response), true);
        self::assertIsArray($argv);
        self::assertSame(realpath($copy), self::argumentAfter($argv, '-i'));
    }

    /** A split's part offers its own subtitle, which the run cut beside it, and not another part's. */
    public function testAStagedPartOffersTheSubtitleOutputBesideIt(): void
    {
        $this->stagedRow = $this->splitRow();

        $response = $this->controller()->stagedSubtitles($this->stagedRequest(5, 2));

        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame([[
            'filename' => 'Movie - pt2.en.srt',
            'ext'      => 'srt',
            'label'    => 'English [SRT]',
            'vtt_url'  => '/ui/staged/5/outputs/3/subtitle-vtt',
            'raw_url'  => '/ui/staged/5/outputs/3/serve',
        ]], $data['subtitles'] ?? null);
    }

    public function testAStagedSubtitleOffersNoSubtitles(): void
    {
        $this->stagedRow = $this->splitRow();

        $data = $this->json($this->controller()->stagedSubtitles($this->stagedRequest(5, 1)))['data'] ?? null;

        self::assertIsArray($data);
        self::assertSame([], $data['subtitles'] ?? null);
    }

    public function testAStagedSubtitleOutputIsSentAsVtt(): void
    {
        $path = $this->lib . '/part.en.srt';
        file_put_contents($path, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $this->stagedPath = (string) realpath($path);

        $response = $this->controller()->stagedSubtitleVtt($this->stagedRequest(5, 3));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/vtt; charset=UTF-8', $response->getHeaders()['Content-Type'] ?? null);
        self::assertStringStartsWith('WEBVTT', $response->getBody());
        self::assertStringContainsString('00:00:01.000 --> 00:00:02.000', $response->getBody());
    }

    public function testAStagedVideoIsNotSentAsASubtitle(): void
    {
        $path = $this->lib . '/part.mkv';
        file_put_contents($path, 'video');
        $this->stagedPath = (string) realpath($path);

        self::assertSame(404, $this->controller()->stagedSubtitleVtt($this->stagedRequest(5, 2))->getStatusCode());
    }

    private function splitRow(): StagedOutput
    {
        $dir = '/lib/Movie';

        return new StagedOutput(5, 9, 'split', 3, $dir . '/Movie.mkv', 10, 0, [
            new StagedFile($dir . '/.tmp/a.mkv', $dir . '/Movie - pt1.mkv', StagedFileRole::Part),
            new StagedFile($dir . '/.tmp/a.srt', $dir . '/Movie - pt1.en.srt', StagedFileRole::PartSidecar),
            new StagedFile($dir . '/.tmp/b.mkv', $dir . '/Movie - pt2.mkv', StagedFileRole::Part),
            new StagedFile($dir . '/.tmp/b.srt', $dir . '/Movie - pt2.en.srt', StagedFileRole::PartSidecar),
            new StagedFile($dir . '/Movie.en.srt', $dir . '/archive/Movie.en.srt', StagedFileRole::Archive),
            new StagedFile($dir . '/Movie.mkv', $dir . '/archive/Movie.mkv', StagedFileRole::Archive),
        ], 10, 'now');
    }

    // cues(). Embedded tracks through the embedded text cache

    public function testCuesRequiresAVideoAndATrack(): void
    {
        self::assertSame(400, $this->controller()->cues($this->cuesRequest(['stream_order' => '2']))->getStatusCode());
        self::assertSame(400, $this->controller()->cues($this->cuesRequest(['media_file_id' => '5']))->getStatusCode());
        self::assertSame(400, $this->controller()->cues($this->cuesRequest(['media_file_id' => '5', 'stream_order' => '-1']))->getStatusCode());
    }

    public function testCuesRefusesAVideoOutsideEveryLibraryPath(): void
    {
        $path = $this->outside . '/secret.mkv';
        file_put_contents($path, 'x');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'mkv')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));

        $response = $this->controller()->cues($this->cuesRequest(['media_file_id' => '5', 'stream_order' => '2']));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->extractionsStarted);
    }

    public function testCuesStartsAnExtractionAndAnswersPendingWithTheTopic(): void
    {
        $this->libraryVideo();

        $response = $this->controller()->cues($this->cuesRequest(['media_file_id' => '5', 'unique_id' => '17362043294275834054']));

        self::assertSame(202, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);
        self::assertSame('pending', $data['state']);
        self::assertSame('/subtitles/embedded/5', $data['topic']);
        self::assertCount(1, $this->extractionsStarted);
    }

    public function testCuesServesAFinishedTrackByItsUid(): void
    {
        $key = $this->libraryVideo();
        self::assertSucceeded($this->embeddedTextStore->writeManifest(EmbeddedTextManifest::fromExtraction($key, [
            new EmbeddedTextTrack(2, '17362043294275834054', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't2.srt', 'srt'),
        ], 1)));
        file_put_contents($this->embeddedTextStore->entryDirectory($key) . '/t2.srt', "1\n00:00:01,000 --> 00:00:02,500\nHello there\n\n");

        $response = $this->controller()->cues($this->cuesRequest(['media_file_id' => '5', 'unique_id' => '17362043294275834054']));

        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);
        self::assertSame('ready', $data['state']);
        self::assertSame(['stream_order' => 2, 'unique_id' => '17362043294275834054', 'codec' => 'S_TEXT/UTF8', 'kind' => 'text', 'format' => 'srt'], $data['track']);
        self::assertSame([[
            'index'             => 1,
            'start_ms'          => 1000,
            'end_ms'            => 2500,
            'text'              => 'Hello there',
            'markup'            => 'Hello there',
            'italic'            => false,
            'sound_description' => false,
            'lyrics'            => false,
        ]], $data['cues']);
        self::assertSame([], $this->extractionsStarted);
    }

    public function testCuesAnswersNotFoundForATrackTheVideoDoesNotHave(): void
    {
        $key = $this->libraryVideo();
        self::assertSucceeded($this->embeddedTextStore->writeManifest(EmbeddedTextManifest::fromExtraction($key, [], 1)));

        self::assertSame(404, $this->controller()->cues($this->cuesRequest(['media_file_id' => '5', 'stream_order' => '3']))->getStatusCode());
    }

    public function testCuesListsATrackTheCacheCannotReadWithNoCues(): void
    {
        $key = $this->libraryVideo();
        self::assertSucceeded($this->embeddedTextStore->writeManifest(EmbeddedTextManifest::fromExtraction($key, [
            new EmbeddedTextTrack(3, null, 'S_VOBSUB', EmbeddedTextTrackKind::Unsupported),
        ], 1)));

        $data = $this->json($this->controller()->cues($this->cuesRequest(['media_file_id' => '5', 'stream_order' => '3'])))['data'];

        self::assertIsArray($data);
        self::assertSame('ready', $data['state']);
        self::assertSame([], $data['cues']);
        self::assertIsArray($data['track']);
        self::assertSame('unsupported', $data['track']['kind']);
    }

    public function testCuesReportsAFailedExtractionWithItsReason(): void
    {
        $key = $this->libraryVideo();
        self::assertSucceeded($this->embeddedTextStore->recordFailure($key, 'The subtitles could not be read from the video.'));

        $data = $this->json($this->controller()->cues($this->cuesRequest(['media_file_id' => '5', 'stream_order' => '2'])))['data'];

        self::assertIsArray($data);
        self::assertSame('failed', $data['state']);
        self::assertSame('The subtitles could not be read from the video.', $data['reason']);
    }

    /** A video inside the library, and the cache key its bytes produce. */
    private function libraryVideo(): EmbeddedTextKey
    {
        $path = $this->lib . '/movie.mkv';
        file_put_contents($path, 'video bytes');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'mkv')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));

        $real = realpath($path);
        self::assertIsString($real);
        $key = EmbeddedTextKey::forFile(5, $real);
        self::assertNotNull($key);

        return $key;
    }

    /** @param array<string, string> $query */
    private function cuesRequest(array $query): Request
    {
        return new Request('GET', '/ui/subtitles/cues', $query);
    }

    /** @return array<string, array{string, int, string, string}> */
    public static function subtitleFailures(): array
    {
        return [
            'invalid list id' => ['subtitles', 0, 'validation_error', 'Invalid media_file_id'],
            'missing list file' => ['subtitles', 5, 'not_found', 'File not found'],
            'invalid VTT id' => ['subtitleVtt', 0, 'validation_error', 'Invalid media_file_id'],
            'missing VTT file' => ['subtitleVtt', 5, 'not_found', 'File not found'],
            'invalid embedded id' => ['embeddedSubtitle', 0, 'validation_error', 'Invalid media_file_id'],
            'missing embedded file' => ['embeddedSubtitle', 5, 'not_found', 'File not found'],
        ];
    }

    /** Missing and invalid requests return the endpoint's complete refusal. */
    #[DataProvider('subtitleFailures')]
    public function testMissingAndInvalidSubtitleRequestsHaveCompleteErrors(string $action, int $id, string $code, string $message): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $controller = $this->controller();
        $response = match ($action) {
            'subtitles' => $controller->subtitles($this->get($id)),
            'subtitleVtt' => $controller->subtitleVtt($this->get($id)),
            default => $controller->embeddedSubtitle($this->get($id)),
        };

        self::assertSame(
            [$id === 0 ? 400 : 404, ['Content-Type' => 'application/json; charset=UTF-8'],
                ['ok' => false, 'error' => ['code' => $code, 'message' => $message, 'meta' => []]]],
            [$response->getStatusCode(), $response->getHeaders(), json_decode($response->getBody(), true)],
        );
    }

    /** @return array<string, array{string}> */
    public static function liveSubtitleActions(): array
    {
        return ['list' => ['subtitles'], 'VTT' => ['subtitleVtt']];
    }

    /** Live subtitle endpoints refuse a deleted row before reading its path. */
    #[DataProvider('liveSubtitleActions')]
    public function testDeletedSubtitleFilesHaveCompleteNotFoundErrors(string $action): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $this->lib . '/gone.srt', deletedAt: '2026-01-01')));
        $controller = $this->controller();
        $response = $action === 'subtitles' ? $controller->subtitles($this->get(5)) : $controller->subtitleVtt($this->get(5));

        self::assertSame(
            [404, ['Content-Type' => 'application/json; charset=UTF-8'],
                ['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'File not found', 'meta' => []]]],
            [$response->getStatusCode(), $response->getHeaders(), json_decode($response->getBody(), true)],
        );
    }

    /** @return array<string, array{string, string, string}> */
    public static function convertedFormats(): array
    {
        return [
            'ASS' => ['ass', "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,{\\i1}Hello\\Nthere", "WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.000\nHello\nthere"],
            'unknown extension' => ['txt', "Hello\n", "WEBVTT\n\nHello\n"],
            'VTT' => ['vtt', "WEBVTT\n\nHello\n", "WEBVTT\n\nHello\n"],
            'SRT' => ['srt', "1\n00:00:01,000 --> 00:00:02,000\nHello\n", "WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.000\nHello\n"],
        ];
    }

    /** Conversion selects the format from the file path and returns the complete VTT. */
    #[DataProvider('convertedFormats')]
    public function testConversionPinsTheCompleteVttBodyAndHeaders(string $ext, string $raw, string $expected): void
    {
        $path = $this->lib . '/subtitle.' . $ext;
        file_put_contents($path, $raw);
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, '')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $response = $this->controller()->subtitleVtt($this->get(5));

        self::assertSame(
            [200, ['Content-Type' => 'text/vtt; charset=UTF-8', 'Cache-Control' => 'no-store'], $expected],
            [$response->getStatusCode(), $response->getHeaders(), $response->getBody()],
        );
    }

    /** @return array<string, array{string, string, string, list<string>}> */
    public static function embeddedFormats(): array
    {
        return [
            'ASS' => ['ass', 'ass', 'text/x-ssa; charset=UTF-8', []],
            'PGS' => ['sup', 'sup', 'application/octet-stream', ['-c:s', 'copy']],
            'VTT' => ['vtt', 'webvtt', 'text/vtt; charset=UTF-8', []],
            'invalid format' => ['unknown', 'webvtt', 'text/vtt; charset=UTF-8', []],
        ];
    }

    /**
     * Extraction passes its format and track arguments to the process and streams its bytes.
     * @param list<string> $codec
     */
    #[DataProvider('embeddedFormats')]
    public function testEmbeddedExtractionStreamsTheRequestedFormat(string $format, string $muxer, string $mime, array $codec): void
    {
        $path = $this->lib . '/video.mkv';
        file_put_contents($path, 'temporary video');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'mkv')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $script = $this->lib . '/arguments.php';
        file_put_contents($script, '<?php echo json_encode(array_slice($argv, 1), JSON_UNESCAPED_SLASHES);');
        $tool = $this->lib . (PHP_OS_FAMILY === 'Windows' ? '/ffmpeg.cmd' : '/ffmpeg');
        file_put_contents($tool, PHP_OS_FAMILY === 'Windows'
            ? '@echo off' . "\n" . '"' . PHP_BINARY . '" "' . $script . '" %*' . "\n"
            : '#!/bin/sh' . "\n" . 'exec "' . PHP_BINARY . '" "' . $script . '" "$@"' . "\n");
        chmod($tool, 0700);
        $response = $this->controller(ToolPaths::configured(['ffmpeg' => $tool]))->embeddedSubtitle($this->get(5, ['format' => $format, 'track' => -2]));

        self::assertSame(
            [200, ['Content-Type' => $mime, 'Cache-Control' => 'no-store'],
                ['-nostdin', '-format_whitelist', ToolInputFormats::MEDIA . ',image2', '-i', realpath($path), '-map', '0:s:0', ...$codec, '-fs', (string) SettingsRegistry::EMBEDDED_SUBTITLE_STREAM_MAX_BYTES, '-f', $muxer, 'pipe:1']],
            [$response->getStatusCode(), $response->getHeaders(), json_decode($this->responseBytes($response), true)],
        );
    }

    /** A missing cache track produces the reader's server error. */
    public function testCuesReportsAnUnreadableCachedSubtitle(): void
    {
        $key = $this->libraryVideo();
        self::assertSucceeded($this->embeddedTextStore->writeManifest(EmbeddedTextManifest::fromExtraction($key, [
            new EmbeddedTextTrack(2, '333', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 'missing.srt', 'srt'),
        ], 1)));
        $response = $this->controller()->cues($this->cuesRequest(['media_file_id' => '5', 'unique_id' => '333']));

        self::assertSame(
            [500, ['Content-Type' => 'application/json; charset=UTF-8'],
                ['ok' => false, 'error' => ['code' => 'server_error', 'message' => 'The subtitle track cannot be read', 'meta' => []]]],
            [$response->getStatusCode(), $response->getHeaders(), json_decode($response->getBody(), true)],
        );
    }

    /** A missing path yields an empty list while sibling rows keep their full identity. */
    public function testSubtitleListsPinTheirCompleteJsonBodies(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturnOnConsecutiveCalls(
            FileLookup::found($this->file(5, '')),
            FileLookup::found($this->file(5, $this->lib . '/video.mkv')),
        );
        $this->mediaFileRepository->method('findSubtitleSiblings')->willReturn([
            ['id' => 9, 'file_path' => $this->lib . '/video.zz_forced.srt', 'file_extension' => 'srt', 'filename' => 'video.zz_forced.srt'],
        ]);
        $controller = $this->controller();
        $empty = $controller->subtitles($this->get(5));
        $listed = $controller->subtitles($this->get(5));

        self::assertSame(
            [200, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => true, 'data' => ['subtitles' => []], 'error' => null],
                200, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => true, 'data' => ['subtitles' => [[
                    'media_file_id' => 9, 'filename' => 'video.zz_forced.srt', 'ext' => 'srt', 'label' => 'ZZ [Forced] [SRT]',
                ]]], 'error' => null]],
            [$empty->getStatusCode(), $empty->getHeaders(), json_decode($empty->getBody(), true), $listed->getStatusCode(), $listed->getHeaders(), json_decode($listed->getBody(), true)],
        );
    }

    /** Both extraction endpoints forward the library guard's complete refusal. */
    public function testEmbeddedReadersForwardTheCompleteAccessDenial(): void
    {
        $path = $this->outside . '/video.mkv';
        file_put_contents($path, 'private video');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, $path, 'mkv')));
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
        $controller = $this->controller();
        $embedded = $controller->embeddedSubtitle($this->get(5));
        $cues = $controller->cues($this->cuesRequest(['media_file_id' => '5', 'stream_order' => '2']));
        $expected = [403, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => false,
            'error' => ['code' => 'access_denied', 'message' => 'Access denied: file is outside all library paths', 'meta' => []]]];

        self::assertSame([$expected, $expected], [
            [$embedded->getStatusCode(), $embedded->getHeaders(), json_decode($embedded->getBody(), true)],
            [$cues->getStatusCode(), $cues->getHeaders(), json_decode($cues->getBody(), true)],
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function unreadableSubtitleActions(): array
    {
        return [
            'VTT' => ['subtitleVtt', 'File not accessible on disk'],
            'embedded stream' => ['embeddedSubtitle', 'File not accessible on disk'],
            'embedded cues' => ['cues', 'File not accessible on disk'],
        ];
    }

    /** Unreadable subtitle files return an accessibility error before conversion or extraction. */
    #[DataProvider('unreadableSubtitleActions')]
    public function testUnreadableSubtitlesHaveCompleteAccessibilityErrors(string $action, string $message): void
    {
        $path = $this->lib . '/unreadable.srt';
        file_put_contents($path, 'private subtitle');
        if (!stream_wrapper_register('unreadabletest', UnreadableTemporaryFile::class)) {
            self::fail('The unreadable file fixture cannot register its stream wrapper.');
        }
        try {
            $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->file(5, 'unreadabletest://' . $path)));
            $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->lib]));
            $controller = $this->controller();
            $response = match ($action) {
                'subtitleVtt' => $controller->subtitleVtt($this->get(5)),
                'embeddedSubtitle' => $controller->embeddedSubtitle($this->get(5)),
                default => $controller->cues($this->cuesRequest(['media_file_id' => '5', 'stream_order' => '2'])),
            };

            self::assertSame(
                [404, ['Content-Type' => 'application/json; charset=UTF-8'], ['ok' => false,
                    'error' => ['code' => 'not_found', 'message' => $message, 'meta' => []]]],
                [$response->getStatusCode(), $response->getHeaders(), json_decode($response->getBody(), true)],
            );
        } finally {
            stream_wrapper_unregister('unreadabletest');
        }
    }
}
