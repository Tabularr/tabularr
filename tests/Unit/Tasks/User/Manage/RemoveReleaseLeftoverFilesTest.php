<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\UniquePathBuilder;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Extensions\ExtensionGroups;
use App\Library\Files\ReleaseSampleRule;
use App\Library\Files\SampleVideoFacts;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Manage\RemoveReleaseLeftoverFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\FileTransferFactory;
use Tests\Support\Tasks\GuardsTemporaryTransfers;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashPathProviderFactory;

final class RemoveReleaseLeftoverFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use GuardsTemporaryTransfers;

    private string $root;
    private string $movies;
    private string $music;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory(TaskKeys::of(RemoveReleaseLeftoverFiles::class)));
        $this->movies = $this->root . '/movies';
        $this->music = $this->root . '/music';
        mkdir($this->movies, 0777, true);
        mkdir($this->music, 0777, true);
        mkdir($this->root . '/trash', 0777, true);
    }

    /**
     * A run over a library counts every file of a kind it takes that is not a video, and of the
     * videos only a sample by its name or its folder, so it does not count every episode.
     */
    public function testTwoBuffersTakeTheFilesOfOneCall(): void
    {
        $found = [
            $this->movies . '/Heat (1995)/Heat (1995).mkv',
            $this->movies . '/Heat (1995)/RARBG.txt',
            $this->movies . '/Heat (1995)/Sample-heat.mkv',
            $this->movies . '/Heat (1995)/Samples/heat.mp4',
            $this->movies . '/Sample (2016)/Sample (2016).mkv',
        ];
        $task = $this->task();
        $task->beginNarrowing();
        $buffers = [...$task->narrowBuffer(array_slice($found, 0, 3)), ...$task->narrowBuffer(array_slice($found, 3)), ...$task->filesAfterNarrowing()];

        self::assertSame($this->task()->narrowFoundFiles($found), $buffers);
    }

    public function testARunCountsOnlyTheVideosNamedOrFiledAsSamples(): void
    {
        $found = [
            $this->movies . '/Heat (1995)/Heat (1995).mkv',
            $this->movies . '/Heat (1995)/RARBG.txt',
            $this->movies . '/Heat (1995)/heat.1995.1080p-grp-sample.mkv',
            $this->movies . '/Heat (1995)/Sample-heat.mkv',
            $this->movies . '/Heat (1995)/Sample/heat.mkv',
            $this->movies . '/Heat (1995)/Samples/heat.mp4',
            $this->movies . '/Heat (1995)/The Sampler Cut.mkv',
            $this->movies . '/Sample (2016)/Sample (2016).mkv',
        ];

        self::assertSame([
            $this->movies . '/Heat (1995)/RARBG.txt',
            $this->movies . '/Heat (1995)/heat.1995.1080p-grp-sample.mkv',
            $this->movies . '/Heat (1995)/Sample-heat.mkv',
            $this->movies . '/Heat (1995)/Sample/heat.mkv',
            $this->movies . '/Heat (1995)/Samples/heat.mp4',
        ], $this->task()->narrowFoundFiles($found));
    }

    public function testALeftoverGoesToTheTrash(): void
    {
        $path = $this->file('/movies/Heat (1995)/Downloaded From example.url');

        $outcome = $this->runOn($path);

        self::assertTrue($outcome->changed);
        self::assertFileDoesNotExist($path);
        self::assertFileExists($this->root . '/trash/RemoveReleaseLeftoverFiles/Heat (1995)/Downloaded From example.url.trashed');
    }

    /** A run on a library's own folder, which holds every title, is what the task is for, so the trash takes its leftovers. */
    public function testALeftoverGoesToTheTrashFromARunOnTheWholeLibrary(): void
    {
        $path = $this->file('/movies/Heat (1995)/RARBG.txt');

        $outcome = $this->runOn($path, directories: [$this->movies]);

        self::assertTrue($outcome->changed, (string) $outcome->report?->summary);
        self::assertFileDoesNotExist($path);
    }

    public function testADryRunMovesNothing(): void
    {
        $path = $this->file('/movies/Heat (1995)/RARBG.txt');

        $outcome = $this->runOn($path, dryRun: true);

        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertFileExists($path);
    }

    /** Plex and Jellyfin read a track's lyrics from a .txt of its name, so the text stays. */
    public function testATextFileNamedAfterASongBesideItStays(): void
    {
        $this->file('/music/Artist/Album/01 - Song.flac');
        $lyrics = $this->file('/music/Artist/Album/01 - Song.txt');

        $outcome = $this->runOn($lyrics);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The file is named after a video or an audio file beside it', $outcome->report?->summary);
        self::assertFileExists($lyrics);
    }

    /** A kind a player or a media manager reads stays whatever Required Extensions says. */
    public function testAnNfoFileStaysWhenAPersonAddsItsKind(): void
    {
        $nfo = $this->file('/movies/Heat (1995)/heat.1995.1080p-grp.nfo');

        $outcome = $this->runOn($nfo);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('Players and media managers read this kind of file', $outcome->report?->summary);
        self::assertFileExists($nfo);
    }

    /**
     * The `.ignore` file that keeps a folder a file waits in out of Emby is never a leftover. A
     * library scan lists no file in such a folder, so a run never meets it, and were it handed one,
     * its kind is one Jellyfin and Emby read.
     *
     * @return iterable<string, array{string}>
     */
    public static function waitingFolderIgnoreFiles(): iterable
    {
        yield 'the .tmp folder' => ['/movies/Heat (1995)/.tmp/.ignore'];
        yield 'a folder files trade names in' => ['/movies/Heat (1995)/.0123abcd.trading-names/.ignore'];
    }

    #[DataProvider('waitingFolderIgnoreFiles')]
    public function testTheIgnoreFileOfAFolderAFileWaitsInStays(string $below): void
    {
        $ignore = $this->file($below);

        $outcome = $this->runOn($ignore);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('Players and media managers read this kind of file', $outcome->report?->summary);
        self::assertFileExists($ignore);
    }

    public function testAShortSampleNoAppListsGoesToTheTrash(): void
    {
        $sample = $this->file('/movies/Heat (1995)/Sample/heat.1995.1080p-grp.mkv');

        $outcome = $this->runOn($sample, facts: ['seconds' => 58.0, 'listed' => false]);

        self::assertTrue($outcome->changed);
        self::assertFileDoesNotExist($sample);
        self::assertDirectoryDoesNotExist(dirname($sample), 'The Sample folder the run emptied goes too.');
        self::assertDirectoryExists($this->root . '/movies/Heat (1995)');
    }

    /** A video Sonarr, Radarr, or a media server lists is one they use, whatever its name says. */
    public function testASampleAConnectedAppListsStays(): void
    {
        $sample = $this->file('/movies/Heat (1995)/heat-sample.mkv');

        $outcome = $this->runOn($sample, facts: ['seconds' => 58.0, 'listed' => true]);

        self::assertSame('A media manager or a media server lists this video', $outcome->report?->summary);
        self::assertFileExists($sample);
    }

    /** An episode titled "The Sample" runs longer than a sample, so it stays, and Longest Sample decides where that is. */
    public function testAVideoLongerThanLongestSampleStays(): void
    {
        $episode = $this->file('/movies/Heat (1995)/Heat (1995) - The Sample.mkv');

        $kept = $this->runOn($episode, facts: ['seconds' => 1200.0, 'listed' => false]);
        self::assertSame(NameMark::fromStars('The video is longer than *Longest Sample*'), $kept->report?->summary);
        self::assertFileExists($episode);

        $moved = $this->runOn($episode, facts: ['seconds' => 1200.0, 'listed' => false], options: [RemoveReleaseLeftoverFiles::OPTION_LONGEST_SAMPLE => 30]);
        self::assertTrue($moved->changed);
        self::assertFileDoesNotExist($episode);
    }

    public function testASampleWhoseLengthIsNotReadStays(): void
    {
        $sample = $this->file('/movies/Heat (1995)/heat-sample.mkv');

        $outcome = $this->runOn($sample, facts: ['seconds' => null, 'listed' => false]);

        self::assertSame('The video\'s length is not read yet', $outcome->report?->summary);
        self::assertFileExists($sample);
    }

    /**
     * @param array{seconds: ?float, listed: bool} $facts
     * @param array<string, mixed> $options
     * @param list<string> $directories
     */
    private function runOn(string $path, bool $dryRun = false, array $facts = ['seconds' => null, 'listed' => false], array $options = [], array $directories = []): ProcessOutcome
    {
        $file = new TaskRunFile($path);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 7, 'media_entry_ids' => [], 'library_id' => null, 'title_path' => null]);
        $batch = new BatchContext([$file]);
        $this->task($dryRun, $facts, $options, $directories)->processBatch($batch);
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);

        return $outcome;
    }

    /**
     * @param array{seconds: ?float, listed: bool} $facts
     * @param array<string, mixed> $options
     * @param list<string> $directories
     */
    private function task(bool $dryRun = false, array $facts = ['seconds' => null, 'listed' => false], array $options = [], array $directories = []): RemoveReleaseLeftoverFiles
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('getDirectories')->willReturn($directories);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('getTrashDir')->willReturn($this->root . '/trash');
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $registry = FixedLibraryRegistry::withPaths([
            new LibraryPath($this->movies, 'movie', 1, null, false),
            new LibraryPath($this->music, 'music', 2, null, false),
        ]);
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = self::createStub(ResultHandler::class);
        $titles = new TitlePathResolver($registry, new MountMapResolver($config, $logger));
        $types = new MediaTypeClassifier($registry);
        $context = new RuntimeProcessContext();
        $context->setMainProcessName('RemoveReleaseLeftoverFiles');
        $trash = TrashPathProviderFactory::create($config, $context, $titles, new UniquePathBuilder(), new DirectoryMaker(), FixedDirectoryWriteAccess::allWritable(), $types, $registry);
        $mover = new TrashFileMover($runOptions, $logger, $resultHandler, $trash, $titles, $types, $registry, $this->guardedTransfer($this->root, FileTransferFactory::sameDevice()));
        $sampleFacts = self::createStub(SampleVideoFacts::class);
        $sampleFacts->method('of')->willReturn(Result::successWithArray($facts));
        $groups = self::createStub(ExtensionGroups::class);
        $groups->method('getMergedGroups')->willReturn(ExtensionGroupDefaults::BUILT_IN_GROUPS);
        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($options);

        return new RemoveReleaseLeftoverFiles($config, $logger, $resultHandler, $mover, new ReleaseSampleRule($titles, $sampleFacts), $groups, $taskRunOptions);
    }

    private function file(string $below): string
    {
        $path = $this->root . $below;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'x');

        return $path;
    }
}
