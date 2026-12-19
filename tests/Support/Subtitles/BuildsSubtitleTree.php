<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Inventory\EpisodeEvidenceParser;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFolderLister;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryRepository;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Inventory\VideoMatcher;
use App\MediaProcessing\Subtitles\Inventory\VobSubLanguages;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Web\Services\SubtitleManager\SubtitleActionRules;
use App\Web\Services\SubtitleManager\SubtitleSourceDetailsReader;
use App\Web\Services\SubtitleManager\SubtitleTreePresenter;
use App\Web\Services\SubtitleManager\SubtitleTreeService;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Files\SidecarLocatorFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\Tasks\TaskKeys;

/**
 * A two-episode season on disk and in a library database, and a real
 * {@see SubtitleTreeService} over it, for the subtitle manager's service and controller tests.
 *
 * S01E01 has one external `.en.srt` of two cues. S01E02 has one embedded English track. The
 * using test calls {@see seedSubtitleSeason()} in `setUp` and `closeLibraryDatabases()` in
 * `tearDown`, and also uses `CreatesTemporaryDirectories`.
 */
trait BuildsSubtitleTree
{
    use ProvidesDefaultExtensionGroups;
    use SeedsSubtitleLibrary;

    private string $treeRoot;
    private string $season;
    /** @var array<int, int> episode number to media_files id */
    private array $episodes = [];

    private function seedSubtitleSeason(string $root): void
    {
        $this->treeRoot = $root;
        $db = $this->libraryDatabase($root . '/db')->getDb();
        $show = $root . '/Harbor Lights (2024)';
        $this->season = $show . '/Season 01';
        mkdir($this->season, 0777, true);

        $title = $this->seedShow($db, 'Harbor Lights', $show);
        foreach ([1 => 'Pilot Light', 2 => 'Low Water'] as $number => $name) {
            $path = sprintf('%s/Harbor Lights - S01E%02d - %s.mkv', $this->season, $number, $name);
            touch($path);
            $this->episodes[$number] = $this->seedVideo($db, $title, $path, [$number], $name);
        }
        $this->seedTextTrack($db, $this->episodes[2], ['stream_order' => 2, 'track_id' => 3, 'unique_id' => '333', 'format' => 'UTF-8', 'element_count' => 611, 'title' => 'English', 'language' => 'en', 'language_normalized' => 'EN']);
        file_put_contents($this->season . '/Harbor Lights - S01E01 - Pilot Light.en.srt', "1\n00:00:01,000 --> 00:00:02,000\nOne\n\n2\n00:00:03,000 --> 00:00:04,000\nTwo\n");
    }

    private function treeService(bool $titleScope = true): SubtitleTreeService
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $guard = ProbeGuardFactory::probesEverything();
        $factory = new SubtitleInventoryFactory();
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('isTitleOrBelowPath')->willReturn($titleScope);

        $database = $this->openLibraryDatabase();

        return new SubtitleTreeService(
            $this->inventoryService(),
            $titlePaths,
            new SubtitleTreePresenter(new SubtitleActionRules(), FixedWritePolicy::readAndWrite(), new LanguageUtils(), $factory),
            new SubtitleSourceDetailsReader(
                new ExternalSubtitleReader($guard, CueListLoaderFactory::real(), $factory, $resultHandler),
                $guard,
                SidecarLocatorFactory::forRoots($this, [$this->treeRoot], $guard),
                CueListLoaderFactory::real(),
                new EmbeddedTextStore($this->treeRoot . '/cache'),
                EmbeddedTextCueReaderFactory::real(),
                new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()),
                new LanguageUtils(),
                $resultHandler,
                $logger,
            ),
            new MediaFileEventRepository($database, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
            new MediaFileScopeRepository($database, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()),
            $resultHandler,
        );
    }

    /** The real inventory over the seeded season. */
    private function inventoryService(): SubtitleInventoryService
    {
        $logger = new SpyLogger();
        $parser = new EpisodeEvidenceParser();

        return new SubtitleInventoryService(
            new SubtitleInventoryRepository($this->openLibraryDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), resultHandler: new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)), ),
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
        );
    }

    /**
     * Replaces S01E02 as a task that rewrites a video does: the old row is retired, a new row
     * holds the same path and track, and an event links the two. Returns the new id.
     */
    private function replaceSecondEpisode(): int
    {
        $db = $this->libraryDatabase($this->treeRoot . '/db')->getDb();
        $old = $this->episodes[2];
        $row = $db->querySingle('SELECT media_item_id, file_path FROM media_files WHERE id = ' . $old, true);
        self::assertIsArray($row);
        $db->exec("UPDATE media_files SET deleted_at = '2026-09-27 12:00:00', deleted_reason = 'processed' WHERE id = " . $old);
        $new = $this->seedFile($db, Cast::toString($row['file_path']), RowCast::int($row['media_item_id']), 2000);
        $this->seedTextTrack($db, $new, ['stream_order' => 2, 'track_id' => 3, 'unique_id' => '333', 'format' => 'UTF-8', 'element_count' => 609, 'title' => 'English', 'language' => 'en', 'language_normalized' => 'EN']);
        $this->insert($db, 'media_file_events', [
            'media_file_id' => $old,
            'new_media_file_id' => $new,
            'task_key' => TaskKeys::of(CleanEmbeddedSubtitles::class),
            'kind' => 'evaluated',
            'created_at' => '2026-09-27 12:00:00',
        ]);

        return $new;
    }
}
