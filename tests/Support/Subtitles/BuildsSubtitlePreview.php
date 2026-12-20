<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Config\Config;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\PgsTimingReader;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Inventory\EpisodeEvidenceParser;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFolderLister;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryRepository;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Inventory\VideoMatcher;
use App\MediaProcessing\Subtitles\Inventory\VobSubLanguages;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\Web\Services\Files\PlayableFileLocator;
use App\Web\Services\Subtitles\SubtitlePreviewReader;
use App\Web\Services\Subtitles\SubtitleSourceLocator;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * One episode of the mockup's show on disk and in a real library database, with the real
 * inventory, embedded text cache and preview reader around it.
 *
 * The episode has an external `.en.srt`, `.fr.srt`, `.en.sup` and `.idx` beside it, and
 * stored SRT, PGS and VobSub tracks. Nothing is extracted until a test writes a manifest,
 * and an extraction the cache starts only records its entry.
 */
trait BuildsSubtitlePreview
{
    use AssertsResults;
    use CreatesTemporaryDirectories;
    use ProvidesDefaultExtensionGroups;
    use SeedsSubtitleLibrary;

    private const string SRT_TEXT = "1\n00:00:01,000 --> 00:00:02,500\n<i>The tide table says</i>\n\n2\n00:00:03,000 --> 00:00:04,000\n[bell ringing]\n";
    private const string PGS_STREAM = "PG\x00\x01\x5F\x90\x00\x00\x00\x00\x16\x00\x13\x07\x80\x04\x38\x10\x00\x01\x80\x00\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00"
        . "PG\x00\x02\xBF\x20\x00\x00\x00\x00\x16\x00\x0B\x07\x80\x04\x38\x10\x00\x02\x00\x00\x00\x00";

    private SqliteConnection $db;
    private string $library;
    private string $season;
    private string $video;
    private int $videoId;
    private EmbeddedTextStore $embeddedStore;

    /** @var list<string> embedded text entries the cache asked to extract */
    private array $extractionsStarted = [];

    /** Runs once when the locator first reads the library roots, after the disk answered for a file. */
    private ?\Closure $onRoots = null;

    private function buildLibrary(): void
    {
        $root = $this->createTemporaryDirectory('subtitle-preview');
        $this->db = $this->libraryDatabase($root . '/db')->getDb();
        $this->library = $root . '/library';
        $this->season = $this->library . '/Harbor Lights (2024)/Season 01';
        mkdir($this->season, 0777, true);
        $this->embeddedStore = new EmbeddedTextStore($root . '/embedded-text');

        $show = $this->seedShow($this->db, 'Harbor Lights', $this->library . '/Harbor Lights (2024)');
        $this->video = $this->season . '/Harbor Lights - S01E04 - The Tide Table.mkv';
        file_put_contents($this->video, 'video bytes');
        $this->videoId = $this->seedVideo($this->db, $show, $this->video, [4], 'The Tide Table');
        $this->seedRuntime($this->db, $this->videoId, 10.0);
        $this->seedTextTrack($this->db, $this->videoId, ['stream_order' => 2, 'track_id' => 3, 'unique_id' => '333', 'format' => 'UTF-8', 'codec_id' => 'S_TEXT/UTF8', 'element_count' => 2, 'title' => 'English', 'language' => 'en', 'language_normalized' => 'EN']);
        $this->seedTextTrack($this->db, $this->videoId, ['stream_order' => 4, 'track_id' => 5, 'unique_id' => '555', 'format' => 'PGS', 'codec_id' => 'S_HDMV/PGS', 'element_count' => 1, 'title' => '', 'language' => 'en', 'language_normalized' => 'EN']);
        $this->seedTextTrack($this->db, $this->videoId, ['stream_order' => 5, 'track_id' => 6, 'unique_id' => '666', 'format' => 'VobSub', 'codec_id' => 'S_VOBSUB', 'element_count' => 3, 'title' => 'DVD', 'language' => 'en', 'language_normalized' => 'EN']);

        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt', self::SRT_TEXT);
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.fr.srt', "\xEF\xBB\xBF1\n00:00:01,000 --> 00:00:02,000\nLa mar\xE9e\n");
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.sup', self::PGS_STREAM);
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.idx', "# VobSub index file, v7\n");
    }

    private function externalKey(string $suffix): string
    {
        return 'external:' . $this->videoId . ':' . $this->season . '/Harbor Lights - S01E04 - The Tide Table' . $suffix;
    }

    /** Puts a link to `$target` beside the episode, named with `$suffix`, or skips the test. */
    private function linkSubtitle(string $target, string $suffix): void
    {
        if (!@symlink($target, $this->season . '/Harbor Lights - S01E04 - The Tide Table' . $suffix)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
    }

    private function embeddedKey(string $uniqueId): string
    {
        return 'embedded:' . $this->videoId . ':uid:' . $uniqueId;
    }

    /**
     * Writes a finished extraction of the video, as the worker would.
     *
     * @param array<string, string> $files file name to contents
     * @param list<EmbeddedTextTrack> $tracks
     */
    private function extracted(array $tracks, array $files): void
    {
        $key = EmbeddedTextKey::forFile($this->videoId, (string) realpath($this->video));
        self::assertNotNull($key);
        $this->embeddedStore->ensureEntryDirectory($key);
        foreach ($files as $name => $contents) {
            file_put_contents($this->embeddedStore->entryDirectory($key) . DIRECTORY_SEPARATOR . $name, $contents);
        }
        self::assertSucceeded($this->embeddedStore->writeManifest(EmbeddedTextManifest::fromExtraction($key, $tracks, time())));
    }

    private function locator(): SubtitleSourceLocator
    {
        $logger = self::createStub(LoggerInterface::class);

        return new SubtitleSourceLocator($this->inventoryService(), new ResultHandler($logger));
    }

    private function inventoryService(): SubtitleInventoryService
    {
        $logger = self::createStub(LoggerInterface::class);
        $parser = new EpisodeEvidenceParser();

        return new SubtitleInventoryService(
            new SubtitleInventoryRepository($this->openLibraryDatabase(), $logger, new SqliteRunnerFactory(), resultHandler: new \App\Core\Utils\ResultHandler($logger), ),
            new SubtitleFolderLister(ProbeGuardFactory::probesEverything(), $logger),
            new VideoMatcher($parser),
            $parser,
            new SubtitleNameParser(new LanguageUtils()),
            new SubtitleInventoryFactory(),
            $this->extensionGroups(),
            new ResultHandler($logger),
            $logger,
            new VobSubLanguages(new LanguageUtils()),
            new \Tests\Support\Subtitles\WaitingFiles(),
            new \Tests\Support\Subtitles\WaitingTracks(),
            \Tests\Support\Subtitles\ReplacedVideosFactory::over($this->openLibraryDatabase(), self::createStub(\App\Config\Config::class)),
        );
    }

    private function reader(): SubtitlePreviewReader
    {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);

        return new SubtitlePreviewReader(
            new ExternalSubtitleReader(ProbeGuardFactory::probesEverything(), CueListLoaderFactory::real(), new SubtitleInventoryFactory(), $resultHandler),
            CueListLoaderFactory::real(),
            new SubtitleTextNormalizer($logger),
            new PgsTimingReader(),
            new CueFactory(new CueAnalyzer()),
            new \App\Web\Services\Subtitles\SubtitleFileLocator($this->playableFileLocator(), new WaitingFiles(), self::createStub(\App\Tasks\Staging\StagedOutputLocator::class)),
            new EmbeddedTextCache($this->embeddedStore, $this->launcher(), $resultHandler, $logger),
            EmbeddedTextCueReaderFactory::real(),
            self::createStub(\App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText::class),
            $resultHandler,
            $logger,
        );
    }

    private function playableFileLocator(): PlayableFileLocator
    {
        $logger = self::createStub(LoggerInterface::class);
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFileById')->willReturnCallback(FileLookup::answering(fn(int $id): ?MediaFile => $id !== $this->videoId ? null : new MediaFile(
            id: $id,
            mediaItemId: 1,
            libraryId: 1,
            filePath: $this->video,
            filename: basename($this->video),
            fileExtension: 'mkv',
            fileSize: 11,
            edgeHash: null,
            fileMtime: 0,
            deletedAt: null,
            deletedReason: null,
            createdAt: '',
        )));
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturnCallback(function (): Result {
            $onRoots = $this->onRoots;
            $this->onRoots = null;
            if ($onRoots !== null) {
                $onRoots();
            }

            return Result::successWithArray([$this->library]);
        });

        return new PlayableFileLocator($files, new \App\Library\Access\LinkedFileRule($libraries, new \App\Core\Utils\ResultHandler($logger)), new TrashSourceResolver($logger, \Tests\Support\TrashLocationsFactory::forConfig(self::createStub(Config::class))), $logger, \Tests\Support\Files\ProbeGuardFactory::probesEverything(), \Tests\Support\Files\InMemoryMountPointRecord::noSharesAnywhere(), new \App\Core\Utils\ResultHandler($logger));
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
}
