<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LiveFileSnapshotRepository;
use App\MediaInfo\Filter\FilterSqlCompiler;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Utils\QueryPathFilter;
use App\MediaServer\NfoReads\NfoReadLedgers;
use App\MediaServer\NfoReads\NfoReadRun;
use App\MediaServer\NfoReads\NfoReadServers;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Facts\ScopedLiveFiles;
use App\Tasks\User\Find\FindInterlacedVideos;
use App\Tasks\User\Manage\AskConnectionsToRescan;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Tasks\User\Rename\ShortenClosingNote;
use App\Tasks\User\Rename\TitleFolderPlan;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A run's closing sentence stays short however many things the run names. Each sentence a task
 * adds to the end of its run, through `ClosingNoteInterface` or a settled folder's closing
 * sentence, is fed a run of 500 names here, and fails when it passes {@see self::LONGEST}
 * characters, because the Task Dashboard row, the toast, the Events page, and a notification show
 * the sentence, and Run Info lists each name.
 */
final class ClosingNoteLengthTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The most characters a closing sentence of a run with 500 names may have. Shorten Long Paths
     * for Windows writes the longest, with four lists of three names of about 50 characters each.
     */
    private const int LONGEST = 1_500;

    /** How many names each run holds. */
    private const int NAMES = 500;

    /**
     * Each class that adds a sentence to the end of a run, with the test below that feeds it 500
     * names. A new one fails {@see testEveryClosingSentenceIsFedFiveHundredNames()} until it has a test here.
     */
    private const array FED = [
        'ShortenFilenames'       => 'testShortenLongPathsForWindows',
        'RenameToEpisodeOrder'   => 'testRenameToEpisodeOrder',
        'WriteNfoFiles'          => 'testWriteNfoFiles',
        'AskConnectionsToRescan' => 'testAskConnectionsToRescan',
        'CleanSubtitleFiles'     => 'testTheSubtitleTasksOfEditSubtitles',
        'EditEmbeddedSubtitles'  => 'testTheSubtitleTasksOfEditSubtitles',
        'EditSubtitleFiles'      => 'testTheSubtitleTasksOfEditSubtitles',
        'EditSubtitleTracksInStagedFiles' => 'testTheSubtitleTasksOfEditSubtitles',
        'FixSubtitleFiles'       => 'testTheSubtitleTasksOfEditSubtitles',
        'FindInterlacedVideos'   => 'testFindInterlacedVideos',
    ];

    public function testShortenLongPathsForWindows(): void
    {
        $folders = [];
        $plans = [];
        foreach ($this->names() as $index => $name) {
            $folders[$name] = ['loss' => $index % 40, 'enough' => $index % 2 === 0];
            $moved = new TitleFolderPlan('/media/Series/' . $name, TitleFolderPlan::MOVED, 'Short ' . $index, 'Sonarr ' . $index);
            $moved->fitted = ['file.mkv'];
            $plans[] = $moved;
            $plans[] = TitleFolderPlan::kept('/media/Series/Kept ' . $name, 'reason number ' . $index . ' of the many reasons a folder keeps its name');
        }

        foreach ([true, false] as $dryRun) {
            self::assertShort(ShortenClosingNote::of($dryRun, self::NAMES * 4, $folders, $plans));
        }
    }

    public function testRenameToEpisodeOrder(): void
    {
        self::assertShort(RenameToEpisodeOrder::plexmatchNote($this->names()));
    }

    public function testWriteNfoFiles(): void
    {
        $connections = array_map(static fn(string $name): Connection => new Connection(md5($name), $name, 'jellyfin', true, 'localhost', 8096, false, '', 'key', ''), $this->names());
        $servers = self::createStub(NfoReadServers::class);
        $servers->method('covering')->willReturn($connections);
        $run = new NfoReadRun(new NfoReadLedgers($this->createTemporaryDirectory('closing-note'), new SpyLogger()), $servers);
        $run->begin();
        foreach ($this->names() as $index => $name) {
            $run->wrote($index + 1, MediaKind::Series, '/media/Series/' . $name, '/media/Series/' . $name, 'tvshow.nfo');
        }

        self::assertShort($run->end());
    }

    public function testAskConnectionsToRescan(): void
    {
        $notAsked = array_map(static fn(string $name): string => $name . ' is moving titles, so it was not asked.', $this->names());
        foreach ([true, false] as $dryRun) {
            self::assertShort((string) AskConnectionsToRescan::closingSentenceOf($dryRun, $this->names(), $notAsked));
        }
    }

    /** Find Interlaced Videos counts the HEVC videos it did not check and names none of them. */
    public function testFindInterlacedVideos(): void
    {
        $paths = array_map(static fn(string $name): string => '/media/Series/' . $name . '/' . $name . ' - S01E01.mkv', $this->names());
        $repository = self::createStub(LiveFileSnapshotRepository::class);
        $repository->method('getLiveFilePathsFromQuery')->willReturn(Result::successWithArray($paths));
        $runOptions = RunOptionsFactory::with(['run_all' => true]);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $liveFileQuery = new LiveFileQuery($runOptions, new QueryPathFilter());
        $task = new FindInterlacedVideos(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            self::createStub(MediaInfoService::class),
            new TaskRunOptions(),
            $liveFileQuery,
            new ScopedLiveFiles($liveFileQuery, $repository, new FilterSqlCompiler(new LanguageMatcher(new LanguageUtils())), $runOptions),
        );

        self::assertShort($task->closingNote());
    }

    /** Edit, Clean, and Fix Subtitle Files name the files that changed after Edit Subtitles read them. */
    public function testTheSubtitleTasksOfEditSubtitles(): void
    {
        self::assertShort(\App\Tasks\SubtitleApply\ChangedFilesNote::of(array_map(static fn(string $name): string => $name . '.en.srt', $this->names())));
    }

    /**
     * Each class in `src/` that writes a closing note, or a settled folder's closing sentence,
     * has a test above that feeds it 500 names.
     */
    public function testEveryClosingSentenceIsFedFiveHundredNames(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $source = (string) file_get_contents($file->getPathname());
                if (preg_match('/^(?:final |abstract |readonly )*class (\w+)[^{]*\bimplements\b[^{]*\b(?:ClosingNoteInterface|SettlesFoldersInterface)\b/m', $source, $match) === 1) {
                    $found[] = $match[1];
                }
            }
        }
        sort($found);
        $fed = array_keys(self::FED);
        sort($fed);

        self::assertSame($fed, $found, 'Each class that ends a run with its own sentence has a test here that feeds it 500 names.');
        foreach (self::FED as $test) {
            self::assertTrue(method_exists($this, $test), $test);
        }
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_map(static fn(int $index): string => sprintf('A Title of an Ordinary Length Number %03d (2019)', $index), range(1, self::NAMES));
    }

    private static function assertShort(string $note): void
    {
        self::assertNotSame('', $note);
        self::assertLessThanOrEqual(self::LONGEST, mb_strlen($note), $note);
    }
}
