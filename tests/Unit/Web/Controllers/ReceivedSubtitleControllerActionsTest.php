<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppDataRoot;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\UploadStaging;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Inventory\EpisodeEvidenceParser;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFolderLister;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryRepository;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Inventory\VideoMatcher;
use App\MediaProcessing\Subtitles\Inventory\VobSubLanguages;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleAnalysis;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleFile;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use App\Web\Controllers\ReceivedSubtitleController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Subtitles\SeedsSubtitleLibrary;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/** Pins subtitle receipt errors, chunk replies, and scoped analysis. */
final class ReceivedSubtitleControllerActionsTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use SeedsSubtitleLibrary;
    use ProvidesDefaultExtensionGroups;
    use AssertsResults;

    private string|false $previousDataDir;
    private string $previousSessionId;
    private string $root;
    private SqliteConnection $db;
    private ReceivedSubtitleStaging $staging;
    private ReceivedSubtitleController $controller;
    private int $videoId;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        $this->previousSessionId = session_id() ?: '';
        $this->root = $this->createTemporaryDirectory('received-actions');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        session_id('received-actions');
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $main = $this->libraryDatabase($this->root . '/db');
        $this->db = $main->getDb();
        mkdir($this->root . '/library');
        $show = $this->seedShow($this->db, 'Harbor', $this->root . '/library');
        $this->videoId = $this->seedVideo($this->db, $show, $this->root . '/library/Harbor - S01E04.mkv', [4]);
        touch($this->root . '/library/Harbor - S01E04.mkv');
        $episode = new EpisodeEvidenceParser();
        $matcher = new VideoMatcher($episode);
        $language = new LanguageUtils();
        $names = new SubtitleNameParser($language);
        $this->staging = new ReceivedSubtitleStaging(new UploadStaging($logger, \Tests\Support\FileTransferFactory::sameDevice()), $logger);
        $inventory = new SubtitleInventoryService(
            new SubtitleInventoryRepository($main, $logger, new SqliteRunnerFactory(), resultHandler: new \App\Core\Utils\ResultHandler($logger), ),
            new SubtitleFolderLister(ProbeGuardFactory::probesEverything(), $logger),
            $matcher,
            $episode,
            $names,
            new SubtitleInventoryFactory(),
            $this->extensionGroups(),
            $handler,
            $logger,
            new VobSubLanguages(new LanguageUtils()),
            new \Tests\Support\Subtitles\WaitingFiles(),
            new \Tests\Support\Subtitles\WaitingTracks(),
            \Tests\Support\Subtitles\ReplacedVideosFactory::over($main, self::createStub(\App\Config\Config::class)),
        );
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(\App\Core\Models\Result::successWithArray([$this->root . '/library']));
        $this->controller = new ReceivedSubtitleController(
            $this->staging,
            new ReceivedSubtitleAnalysis(
                $this->staging,
                $matcher,
                $names,
                CueListLoaderFactory::real(),
                new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()),
                $handler,
                \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            ),
            $inventory,
            new LibraryPathGuard($libraries, $logger, $handler),
            $language,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            $handler,
            $logger,
        );
    }

    protected function tearDown(): void
    {
        unset($this->controller, $this->staging);
        $this->closeLibraryDatabases();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_id($this->previousSessionId);
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
    }

    public function testInvalidReceiptReturnsTheStagingReason(): void
    {
        self::assertSame(
            [400, ['ok' => false, 'error' => 'Choose an SRT, ASS, SSA, or VTT subtitle.']],
            $this->reply($this->controller->receive(new Request('POST', '/receive', body: ['name' => 'movie.mkv', 'size' => 10]))),
        );
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function invalidChunks(): iterable
    {
        yield 'missing offset' => [null, '00000000'];
        yield 'negative offset' => [-1, '00000000'];
        yield 'bad checksum' => [0, 'not-crc'];
    }

    #[DataProvider('invalidChunks')]
    public function testInvalidChunkMetadataIsRejected(mixed $offset, string $checksum): void
    {
        self::assertSame(
            [400, ['ok' => false, 'error' => 'The chunk has an invalid offset or checksum.']],
            $this->reply($this->controller->chunk(new Request(
                'POST',
                '/chunk',
                query: ['offset' => $offset],
                headers: ['X-Upload-Checksum' => $checksum],
                routeParams: ['id' => 'invalid'],
            ))),
        );
    }

    /** @return iterable<string, array{string, int, string, int, bool}> */
    public static function chunks(): iterable
    {
        yield 'accepted empty body' => ['fresh', 0, '00000000', 200, false];
        yield 'offset mismatch' => ['fresh', 1, '00000000', 409, false];
        yield 'checksum mismatch' => ['fresh', 0, ' FFFFFFFF ', 422, false];
        yield 'already complete' => ['complete', 0, '00000000', 409, true];
    }

    #[DataProvider('chunks')]
    public function testChunkReplyCarriesVerifiedProgress(string $mode, int $offset, string $checksum, int $status, bool $complete): void
    {
        $file = $this->file($mode === 'complete');
        $response = $this->controller->chunk(new Request(
            'POST',
            '/chunk',
            query: ['offset' => $offset],
            headers: ['X-Upload-Checksum' => $checksum, 'Content-Length' => '0'],
            routeParams: ['id' => $file->id],
        ));
        self::assertSame([$status, ['ok' => $status === 200, 'data' => ['received' => $complete ? $file->size : 0, 'complete' => $complete]]], $this->reply($response));
    }

    public function testExpiredChunkReturnsGone(): void
    {
        self::assertSame(
            [410, ['ok' => false, 'error' => 'The received subtitle has expired.']],
            $this->reply($this->controller->chunk(new Request(
                'POST',
                '/chunk',
                query: ['offset' => 0],
                headers: ['X-Upload-Checksum' => '00000000'],
                routeParams: ['id' => str_repeat('a', 32)],
            ))),
        );
    }

    public function testInvalidChunkIdReturnsBadRequest(): void
    {
        self::assertSame(
            [400, ['ok' => false, 'error' => 'The received subtitle ID is invalid.']],
            $this->reply($this->controller->chunk(new Request(
                'POST',
                '/chunk',
                query: ['offset' => 0],
                headers: ['X-Upload-Checksum' => '00000000'],
                routeParams: ['id' => 'bad'],
            ))),
        );
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function refusals(): iterable
    {
        yield 'missing file' => ['missing', 404, 'The received subtitle has expired.'];
        yield 'missing scope' => ['scope', 400, 'Choose a video or a folder.'];
        yield 'outside library' => ['outside', 400, 'Choose a folder inside a library.'];
        yield 'unfinished' => ['unfinished', 422, 'The received subtitle is still transferring.'];
        yield 'inventory unavailable' => ['inventory', 500, 'The video list could not be read.'];
    }

    #[DataProvider('refusals')]
    public function testAnalysisRefusalsCarryTheRightStatus(string $mode, int $status, string $message): void
    {
        $file = $this->file(false);
        $body = $mode === 'scope' ? [] : ($mode === 'outside' ? ['folder_path' => $this->root . '/outside'] : ['video_ids' => [$this->videoId]]);
        if ($mode === 'inventory') {
            $this->db->exec('DROP TABLE mediainfo_general_tracks');
        }
        self::assertSame([$status, ['ok' => false, 'error' => $message]], $this->reply($this->controller->analyze(
            new Request('POST', '/analyze', body: $body, routeParams: ['id' => $mode === 'missing' ? str_repeat('a', 32) : $file->id]),
        )));
    }

    /** @return iterable<string, array{string}> */
    public static function scopes(): iterable
    {
        yield 'video scope' => ['videos'];
        yield 'folder scope' => ['folder'];
        yield 'placed video' => ['placed'];
    }

    #[DataProvider('scopes')]
    public function testAnalysisAddsTheLanguageNameAndRenderedRow(string $scope): void
    {
        $file = $this->file(true);
        $body = $scope === 'folder' ? ['folder_path' => $this->root . '/library'] : ['video_ids' => [-1, 0, (string) $this->videoId]];
        if ($scope === 'placed') {
            $body['placed_video_id'] = (string) $this->videoId;
        }
        $response = $this->controller->analyze(new Request('POST', '/analyze', body: $body, routeParams: ['id' => $file->id]));
        $payload = json_decode($response->getBody(), true);
        if (!is_array($payload) || !is_array($payload['data'] ?? null)) {
            self::fail('Analysis returns an object with row data.');
        }
        $data = $payload['data'];
        $row = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/subtitle-received-row.php', ['analysis' => $data]);
        self::assertSame(
            [200, true, $file->id, $this->videoId, 'English', $row],
            [$response->getStatusCode(), $payload['ok'], $data['id'], $data['video_id'], $data['text_language_name'], $data['row_html']],
        );
    }

    public function testDiscardSelectedRejectsANonArray(): void
    {
        self::assertSame(
            [400, ['ok' => false, 'error' => 'Choose received subtitles to discard.']],
            $this->reply($this->controller->discardSelected(new Request('POST', '/discard', body: ['ids' => 'bad']))),
        );
    }

    public function testDiscardSelectedSkipsInvalidAndExpiredIds(): void
    {
        $file = $this->file(false);
        $response = $this->controller->discardSelected(new Request('POST', '/discard', body: ['ids' => [12, str_repeat('a', 32), $file->id]]));
        self::assertSame([200, ['ok' => true], false], [...$this->reply($response), is_file($this->staging->pathFor($file))]);
    }

    /** Creates a staged fixture and optionally appends its verified bytes. */
    private function file(bool $complete): ReceivedSubtitleFile
    {
        $text = "1\n00:00:01,000 --> 00:00:02,000\nThe tide table says we have until six and we should go to the harbor.\n";
        $created = $this->staging->create(session_id() ?: '', 'Harbor.S01E04.en.srt', strlen($text), null);
        self::assertSucceeded($created);
        if ($created->isFailure()) {
            self::fail($created->getMessage());
        }
        $file = $created->getValue();
        if ($complete) {
            $stream = fopen('php://temp', 'w+b');
            if ($stream === false) {
                self::fail('The fixture stream opens.');
            }
            fwrite($stream, $text);
            rewind($stream);
            try {
                self::assertSucceeded($this->staging->append(session_id() ?: '', $file->id, 0, $stream, hash('crc32b', $text), strlen($text)));
            } finally {
                fclose($stream);
            }
        }
        return $file;
    }

    /** @return array{int, mixed} */
    private function reply(Response $response): array
    {
        return [$response->getStatusCode(), json_decode($response->getBody(), true)];
    }
}
