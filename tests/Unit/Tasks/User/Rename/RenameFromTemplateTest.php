<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\SonarrSeriesType;
use App\Core\Files\EpisodeTitles;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\FileUse\FileUseVerdict;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\NamingFormats;
use App\Library\Rename\RenameRuleEngine;
use App\Library\Rename\TemplateContext;
use App\Library\Rename\TemplateContextSource;
use App\MediaManager\SeriesTypes\SeriesTypes;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Rename\RenameFromTemplate;
use App\Tasks\User\Rename\RenameMoveList;
use App\Tasks\User\Rename\TitleFolderTemplatePlan;
use App\Tasks\User\Rename\TitleFolderTemplateRename;
use App\Tasks\User\Rename\TitleFolderTemplateState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\FileTransferFactory;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\Tasks\HoldsFolderClaims;
use Tests\Support\Tasks\RecordedUndoList;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Rename From Template drives RenameFiles in template mode. These pin the launch options,
 * skip reasons, collision accounting and the live rename outcome.
 */
final class RenameFromTemplateTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;
    use HoldsFolderClaims;
    use RecordedUndoList;

    /** @var list<list<string>|null> the fields each load of the run's contexts asked for */
    private array $askedFields = [];

    private string $tmp = '';

    private const array EPISODE_FORMATS = [
        'library.sonarr_episode_filename_layout' => '{Series Title} - S{season:00}E{episode:00}',
        'library.sonarr_daily_episode_format'    => '{Series Title} - {Air-Date}',
        'library.sonarr_anime_episode_format'    => '{Series Title} - {absolute:000}',
    ];

    /** @var Result<SonarrSeriesType>|null The type Sonarr gives every series, Standard when null. */
    private ?Result $seriesType = null;

    /** How many times the run asked for the type of a series. */
    private int $typesAsked = 0;

    protected function setUp(): void
    {
        $this->tmp = $this->createTemporaryDirectory('renamefromtemplate');
    }

    /**
     * With no preset and no template, an episode takes the Standard Episode Format and a movie the
     * Standard Movie Format, as the File Naming page holds them, and the report names the format.
     */
    public function testWithNoPresetAndNoTemplateEachFileTakesTheNamingFormatOfItsKind(): void
    {
        $episode = $this->taskRunFile($this->makeFile('episode.mkv'), 13);
        $movie = $this->taskRunFile($this->makeFile('movie.mkv'), 14);
        $task = $this->prepared(
            ['preset_id' => '', 'template' => ''],
            [
                13 => TemplateContext::fromArray(['seriestitle' => 'Show', 'season' => 1, 'episode' => 2], MediaKind::Series),
                14 => TemplateContext::fromArray(['movietitle' => 'Film', 'releaseyear' => 1999], MediaKind::Movie),
            ],
            [$episode, $movie],
            formats: [
                'library.sonarr_episode_filename_layout' => '{Series Title} - S{season:00}E{episode:00}',
                'library.radarr_movie_filename_layout'   => '{Movie Title} ({Release Year})',
            ],
        );

        $renamed = $task->processItem($episode)->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $renamed);
        self::assertTrue($renamed->changed);
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Show - S01E02.mkv');
        self::assertSame('Naming format', $renamed->report?->details[0]->label);
        self::assertSame('Standard Episode Format', $renamed->report->details[0]->items[0]['text']);

        $renamedMovie = $task->processItem($movie)->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $renamedMovie);
        self::assertTrue($renamedMovie->changed);
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Film (1999).mkv');
        self::assertSame('Standard Movie Format', $renamedMovie->report?->details[0]->items[0]['text']);
    }

    /** @return iterable<string, array{SonarrSeriesType, array<string, bool|int>, string, string}> */
    public static function typedEpisodes(): iterable
    {
        $numbered = [FilenameTemplateEngine::ABSOLUTE_NUMBERS_KEY => true, 'absolute' => 14];
        yield 'a daily episode' => [SonarrSeriesType::Daily, ['season' => 2024], 'Show - 2024-03-15.mkv', 'Daily Episode Format'];
        yield 'a special of a daily series' => [SonarrSeriesType::Daily, ['season' => 0], 'Show - S00E02.mkv', 'Standard Episode Format'];
        yield 'an anime episode' => [SonarrSeriesType::Anime, ['season' => 1, ...$numbered], 'Show - 014.mkv', 'Anime Episode Format'];
        yield 'an anime episode without an absolute number' => [SonarrSeriesType::Anime, ['season' => 1], 'Show - S01E02.mkv', 'Standard Episode Format'];
        yield 'a standard episode with an absolute number' => [SonarrSeriesType::Standard, ['season' => 1, ...$numbered], 'Show - S01E02.mkv', 'Standard Episode Format'];
    }

    /**
     * With the Naming Formats, an episode takes the format of the type Sonarr gives its series.
     *
     * @param array<string, bool|int> $values
     */
    #[DataProvider('typedEpisodes')]
    public function testAnEpisodeTakesTheFormatOfItsSeriesType(SonarrSeriesType $type, array $values, string $name, string $format): void
    {
        $episode = $this->taskRunFile($this->makeFile('episode.mkv'), 13);
        $this->seriesType = Result::successWithObject($type);
        $task = $this->prepared(
            ['preset_id' => '', 'template' => ''],
            [13 => TemplateContext::fromArray(['seriestitle' => 'Show', 'episode' => 2, 'airdate' => '2024 03 15', ...$values], MediaKind::Series)],
            [$episode],
            formats: self::EPISODE_FORMATS,
        );

        $renamed = $task->processItem($episode)->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $renamed);
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . $name);
        self::assertSame($format, $renamed->report?->details[0]->items[0]['text'] ?? null);
    }

    /** While Sonarr does not say the type, the file keeps its name with that reason, and Sonarr is asked once for the series. */
    public function testAFileWhoseSeriesTypeIsNotKnownKeepsItsName(): void
    {
        $files = [$this->taskRunFile($this->makeFile('a.mkv'), 13), $this->taskRunFile($this->makeFile('b.mkv'), 14)];
        $this->seriesType = Result::dependencyFailure('Lab Sonarr did not answer.');
        $context = TemplateContext::fromArray(['seriestitle' => 'Show', 'season' => 1, 'episode' => 2], MediaKind::Series);
        $task = $this->prepared(['preset_id' => '', 'template' => ''], [13 => $context, 14 => $context], $files, formats: self::EPISODE_FORMATS);

        foreach ($files as $file) {
            $outcome = $task->processItem($file)->getValue();
            self::assertInstanceOf(ProcessOutcome::class, $outcome);
            self::assertTrue($outcome->isSkipped());
            self::assertSame('Sonarr did not say whether the series is Standard, Daily, or Anime', $outcome->report?->summary);
            self::assertSame('Lab Sonarr did not answer.', $outcome->report->details[0]->text);
        }
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'a.mkv');
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'b.mkv');
        self::assertSame(1, $this->typesAsked);
    }

    /** A run with a template of its own names every file with it and asks for no type. */
    public function testARunWithItsOwnTemplateAsksForNoType(): void
    {
        $file = $this->taskRunFile($this->makeFile('a.mkv'), 13);
        $this->seriesType = Result::dependencyFailure('Lab Sonarr did not answer.');
        $task = $this->prepared(['template' => '{Series Title}'], [13 => TemplateContext::fromArray(['seriestitle' => 'Show'], MediaKind::Series)], [$file]);

        self::assertTrue($task->processItem($file)->isSuccess());
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Show.mkv');
        self::assertSame(0, $this->typesAsked);
    }

    /**
     * With Rename Title Folders on, the run takes a title at a time, a file of the title in use
     * defers every file of the batch before any is renamed, and nothing moves.
     */
    public function testWithTitleFoldersOnAFileInUseDefersTheWholeTitle(): void
    {
        $item = $this->taskRunFile($this->makeFile('old.mkv'), 13);
        $folders = $this->createMock(TitleFolderTemplateRename::class);
        $folders->method('titlePathOf')->willReturn($this->tmp);
        $folders->method('plan')->willReturn(new TitleFolderTemplatePlan($this->tmp, TitleFolderTemplateState::Changes, 'Show (2020)'));
        $folders->method('holdIfInUse')->willReturnCallback(static function (TitleFolderTemplatePlan $plan): bool {
            $plan->state = TitleFolderTemplateState::InUse;
            $plan->inUsePath = '/media/Show/held.mkv';
            $plan->inUseVerdict = FileUseVerdict::inUse('lsof', 'open for writing');

            return true;
        });
        $folders->expects(self::never())->method('move');
        $task = $this->task(['template' => '{Series Title}', RenameFromTemplate::OPTION_RENAME_TITLE_FOLDERS => true], [13 => TemplateContext::fromArray(['seriestitle' => 'Show'], MediaKind::Series)], folders: $folders);
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        self::assertSame(BatchMode::TITLE, $task->getDefaultBatchMode());
        $batch = new BatchContext([$item]);

        $task->processBatch($batch);

        self::assertTrue($batch->getOutcome($item)?->isDeferred());
        self::assertStringContainsString('the file held.mkv is in use', $batch->getOutcome($item)->deferredReason);
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'old.mkv');
    }

    /** The folder moves after its files have their new names, and each file's report says so. */
    public function testWithTitleFoldersOnTheFolderMovesAfterItsFiles(): void
    {
        $item = $this->taskRunFile($this->makeFile('old.mkv'), 13);
        $plan = new TitleFolderTemplatePlan($this->tmp, TitleFolderTemplateState::Changes, 'Show (2020)');
        $folders = $this->createMock(TitleFolderTemplateRename::class);
        $folders->method('titlePathOf')->willReturn($this->tmp);
        $folders->method('plan')->willReturn($plan);
        $folders->method('holdIfInUse')->willReturn(false);
        $folders->expects(self::once())->method('move')->willReturnCallback(function (TitleFolderTemplatePlan $moving): Result {
            self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Show.mkv', 'The files have their new names before the folder moves.');
            $moving->moved = true;

            return Result::successWithObject($moving, 'moved');
        });
        $task = $this->task(['template' => '{Series Title}', RenameFromTemplate::OPTION_RENAME_TITLE_FOLDERS => true], [13 => TemplateContext::fromArray(['seriestitle' => 'Show'], MediaKind::Series)], folders: $folders);
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        $batch = new BatchContext([$item]);

        $task->processBatch($batch);

        $outcome = $batch->getOutcome($item);
        self::assertTrue($outcome?->changed);
        $details = $outcome->report->details ?? [];
        self::assertSame('Renamed the title folder to Show (2020).', end($details)->text ?? null);
    }

    /**
     * The run writes the title folder's move down for Undo before the folder moves, as it writes each file's
     * move down before the file moves, so a worker killed after the folder moved leaves the folder in the
     * run's list, and Finish Stopped Renames has the library follow it.
     */
    public function testWithTitleFoldersOnAWorkerKilledAfterTheFolderMovedLeavesTheFolderInTheList(): void
    {
        $item = $this->taskRunFile($this->makeFile('old.mkv'), 13);
        $plan = new TitleFolderTemplatePlan($this->tmp, TitleFolderTemplateState::Changes, 'Show (2020)');
        $folders = $this->createMock(TitleFolderTemplateRename::class);
        $folders->method('titlePathOf')->willReturn($this->tmp);
        $folders->method('plan')->willReturn($plan);
        $folders->method('holdIfInUse')->willReturn(false);
        $folders->expects(self::once())->method('move')->willReturnCallback(static function (TitleFolderTemplatePlan $moving): never {
            $moving->moved = true;

            // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a worker that is killed after the folder moved)
            throw new \RuntimeException('The worker is killed after the folder moved.');
        });
        $task = $this->task(['template' => '{Series Title}', RenameFromTemplate::OPTION_RENAME_TITLE_FOLDERS => true], [13 => TemplateContext::fromArray(['seriestitle' => 'Show'], MediaKind::Series)], folders: $folders);
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        $batch = new BatchContext([$item]);
        $batch->setResultRecorder($this->undoListRecorder());

        try {
            $task->processBatch($batch);
            self::fail('The run ends with its worker.');
            // @phpstan-ignore catch.swallowedException (the throw is the kill under test, and the list is what it checks)
        } catch (\RuntimeException) {
            // The run ends here, as its worker does.
        }

        self::assertSame([['old_path' => $this->tmp, 'new_path' => $plan->newTitlePath()]], $this->undoListItems(RenameMoveList::GROUP_KEY, RenameMoveList::FOLDERS_KEY));
    }

    /**
     * A worker killed after the run wrote the title folder's move down and before the folder moved leaves the
     * move in the list until Finish Stopped Renames takes it back. Undo Rename reads only the folder moves the
     * disk shows made, so an Undo launched before then looks for the renamed file in the folder it is in.
     */
    public function testWithTitleFoldersOnAWorkerKilledBeforeTheFolderMovedLeavesUndoTheFilesWhereTheyAre(): void
    {
        $item = $this->taskRunFile($this->makeFile('old.mkv'), 13);
        $plan = new TitleFolderTemplatePlan($this->tmp, TitleFolderTemplateState::Changes, 'Show (2020)');
        $folders = $this->createMock(TitleFolderTemplateRename::class);
        $folders->method('titlePathOf')->willReturn($this->tmp);
        $folders->method('plan')->willReturn($plan);
        $folders->method('holdIfInUse')->willReturn(false);
        $folders->expects(self::once())->method('move')->willReturnCallback(static function (): never {
            // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a worker that is killed before the folder moved)
            throw new \RuntimeException('The worker is killed before the folder moved.');
        });
        $task = $this->task(['template' => '{Series Title}', RenameFromTemplate::OPTION_RENAME_TITLE_FOLDERS => true], [13 => TemplateContext::fromArray(['seriestitle' => 'Show'], MediaKind::Series)], folders: $folders);
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        $batch = new BatchContext([$item]);
        $batch->setResultRecorder($this->undoListRecorder());

        try {
            $task->processBatch($batch);
            self::fail('The run ends with its worker.');
            // @phpstan-ignore catch.swallowedException (the throw is the kill under test, and the list is what it checks)
        } catch (\RuntimeException) {
            // The run ends here, as its worker does.
        }

        self::assertDirectoryDoesNotExist($plan->newTitlePath());
        self::assertSame([['old_path' => $this->tmp, 'new_path' => $plan->newTitlePath()]], $this->undoListItems(RenameMoveList::GROUP_KEY, RenameMoveList::FOLDERS_KEY), 'the move is in the list');
        $values = [RenameMoveList::LIST_KEY => $this->undoListItems(RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY), RenameMoveList::FOLDERS_KEY => $this->undoListItems(RenameMoveList::GROUP_KEY, RenameMoveList::FOLDERS_KEY)];
        self::assertSame([], RenameMoveList::foldersMadeFromGroupValues($values), 'Undo follows no folder move the disk does not show made');
        $moves = RenameMoveList::followingFolders(RenameMoveList::fromGroupValues($values), RenameMoveList::foldersMadeFromGroupValues($values));
        self::assertNotSame([], $moves);
        foreach ($moves as $move) {
            self::assertSame($this->tmp, dirname($move['new_path']), 'Undo looks for the renamed file in the folder it is in');
        }
    }

    /** A title folder that did not move is taken back out of the list, so Undo looks for the files where they are. */
    public function testWithTitleFoldersOnAFolderThatDidNotMoveIsNotInTheList(): void
    {
        $item = $this->taskRunFile($this->makeFile('old.mkv'), 13);
        $folders = $this->createMock(TitleFolderTemplateRename::class);
        $folders->method('titlePathOf')->willReturn($this->tmp);
        $folders->method('plan')->willReturn(new TitleFolderTemplatePlan($this->tmp, TitleFolderTemplateState::Changes, 'Show (2020)'));
        $folders->method('holdIfInUse')->willReturn(false);
        $folders->expects(self::once())->method('move')->willReturn(Result::fileSystemFailure('The title folder was not renamed.'));
        $task = $this->task(['template' => '{Series Title}', RenameFromTemplate::OPTION_RENAME_TITLE_FOLDERS => true], [13 => TemplateContext::fromArray(['seriestitle' => 'Show'], MediaKind::Series)], folders: $folders);
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        $batch = new BatchContext([$item]);
        $batch->setResultRecorder($this->undoListRecorder());

        $task->processBatch($batch);

        self::assertSame([], $this->undoListItems(RenameMoveList::GROUP_KEY, RenameMoveList::FOLDERS_KEY));
        self::assertCount(1, $this->undoListItems(RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY), 'the file\'s rename stays in the list');
    }

    /** A file beside the run's own that another run keeps in work leaves the folder where it is, and the files keep their new names. */
    public function testTheTitleFolderStaysWhileAnotherRunWorksOnAFileInIt(): void
    {
        $item = $this->taskRunFile($this->makeFile('old.mkv'), 13);
        $this->makeFile('other.mkv');
        $this->inWork = ['other.mkv'];
        $folders = $this->createMock(TitleFolderTemplateRename::class);
        $folders->method('titlePathOf')->willReturn($this->tmp);
        $folders->method('plan')->willReturn(new TitleFolderTemplatePlan($this->tmp, TitleFolderTemplateState::Changes, 'Show (2020)'));
        $folders->method('holdIfInUse')->willReturn(false);
        $folders->expects(self::never())->method('move');
        $task = $this->task(['template' => '{Series Title}', RenameFromTemplate::OPTION_RENAME_TITLE_FOLDERS => true], [13 => TemplateContext::fromArray(['seriestitle' => 'Show'], MediaKind::Series)], folders: $folders);
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        $batch = $this->claimsFiles(new BatchContext([$item]));

        $task->processBatch($batch);

        $details = $batch->getOutcome($item)->report->details ?? [];
        self::assertStringStartsWith('The title folder keeps its name. The title folder moves only when no other task works on a file in it, and another task still worked on the file other.mkv', end($details)->text ?? '');
        self::assertSame([], $this->claimed);
    }

    /** An empty format gives its built-in format, and a file of a kind no format names keeps its name. */
    public function testAnEmptyFormatGivesTheBuiltInOneAndOtherKindsKeepTheirNames(): void
    {
        $episode = $this->taskRunFile($this->makeFile('episode.mkv'), 13);
        $song = $this->taskRunFile($this->makeFile('song.flac'), 15);
        $task = $this->prepared(
            [],
            [
                13 => TemplateContext::fromArray(['seriescleantitlewithoutyear' => 'Show', 'season' => 1, 'episode' => 2, 'episodecleantitle' => 'Pilot'], MediaKind::Series),
                15 => TemplateContext::fromArray(['seriestitle' => 'Album'], MediaKind::Music),
            ],
            [$episode, $song],
        );

        $renamed = $task->processItem($episode)->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $renamed);
        self::assertTrue($renamed->changed);
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Show - S01E02 - Pilot.mkv');

        $kept = $task->processItem($song)->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $kept);
        self::assertFalse($kept->changed);
        self::assertSame('No Naming Format names this kind of file', $kept->report?->summary);
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'song.flac');
    }

    public function testBothOptionsFailPrepareDiscovery(): void
    {
        $result = $this->task([
            'preset_id' => '3',
            'template'  => '{Series Title}',
        ])->prepareDiscovery();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('cannot be set together', $result->getMessage());
    }

    public function testACurrentNamePresetIsRejected(): void
    {
        $preset = $this->preset(3, 'current_name', '{Series Title}');
        $result = $this->task(['preset_id' => '3'], preset: $preset)->prepareDiscovery();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString(NameMark::fromStars('*Rules* preset'), $result->getMessage());
    }

    public function testAnUnknownPresetIsRejected(): void
    {
        $repo = self::createStub(UiPresetRepository::class);
        $repo->method('getRenamePresetById')->willReturn(
            Result::invalidArgumentFailure('Unknown rename preset.'),
        );
        $result = $this->task(['preset_id' => '9'], presets: $repo)->prepareDiscovery();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Unknown rename preset', $result->getMessage());
    }

    public function testASeriesFileMissingSeasonIsSkipped(): void
    {
        $src = $this->makeFile('missing.mkv');
        $item = $this->taskRunFile($src, 11);
        $task = $this->prepared(
            ['template' => '{Series Title} - S{season:00}E{episode:00}'],
            [11 => TemplateContext::fromArray(['seriestitle' => 'Show'], MediaKind::Series)],
            [$item],
        );

        $result = $task->processItem($item);
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($src);
        self::assertStringContainsString('Season is missing', $result->getMessage());
    }

    /** The task's Long Name Handling option reaches the RenameFiles run it drives. */
    public function testTheLongNamesOptionDecidesALongTemplateName(): void
    {
        $title = 'Show ' . trim(str_repeat('Long Title ', 24));
        $context = [13 => TemplateContext::fromArray(['seriestitle' => $title], MediaKind::Series)];
        $src = $this->makeFile('old.mkv');
        $item = $this->taskRunFile($src, 13);

        $refused = $this->prepared(['template' => '{Series Title}', 'long_names' => 'refuse'], $context, [$item])->processItem($item)->getValue();
        $shortened = $this->prepared(['template' => '{Series Title}', 'long_names' => 'fit_file_names'], $context, [$item])->processItem($item)->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $refused);
        self::assertSame('The new name is too long', $refused->report?->summary);
        self::assertInstanceOf(ProcessOutcome::class, $shortened);
        self::assertTrue($shortened->changed);
        self::assertStringEndsWith('....mkv', $shortened->outputs[0]->path);
        self::assertFileExists($shortened->outputs[0]->path);
    }

    /**
     * A template that writes the titles of two episodes, the first holding " and ", is cut where the
     * first title ends, as Sonarr cuts it, because the run knows the titles it wrote.
     */
    public function testAJoinedTitleHoldingTheJoinerIsCutWhereTheFirstTitleEnds(): void
    {
        $first = 'Pride and Prejudice ' . str_repeat('a', 100);
        $second = 'Second ' . str_repeat('b', 120);
        $context = [13 => TemplateContext::fromArray(
            ['seriestitle' => 'Show', 'season' => 1, 'episode' => 1, 'lastepisode' => 2, 'episodecleantitle' => $first . ' and ' . $second],
            MediaKind::Series,
            new EpisodeTitles([], [$first, $second]),
        )];
        $src = $this->makeFile('old.mkv');
        $item = $this->taskRunFile($src, 13);

        $outcome = $this->prepared(['template' => '{Series Title} - {Episode CleanTitle}', 'long_names' => 'fit_file_names'], $context, [$item])->processItem($item)->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('Show - ' . $first . '....mkv', basename($outcome->outputs[0]->path));
    }

    public function testACollisionSkipsThatFile(): void
    {
        $src = $this->makeFile('old.mkv');
        file_put_contents($this->tmp . DIRECTORY_SEPARATOR . 'Show.mkv', 'taken');
        $item = $this->taskRunFile($src, 12);
        $task = $this->prepared(
            ['template' => '{Series Title}'],
            [12 => TemplateContext::fromArray(['seriestitle' => 'Show'], MediaKind::Series)],
            [$item],
        );

        $result = $task->processItem($item);
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($src);
        self::assertSame('taken', file_get_contents($this->tmp . DIRECTORY_SEPARATOR . 'Show.mkv'));
    }

    public function testAReadyFileIsRenamedAndNeedsUpdate(): void
    {
        $src = $this->makeFile('old.mkv');
        $item = $this->taskRunFile($src, 13);
        $task = $this->prepared(
            ['template' => '{Series Title} - S{season:00}E{episode:00}'],
            [13 => TemplateContext::fromArray([
                'seriestitle' => 'Show',
                'season'      => 1,
                'episode'     => 2,
            ], MediaKind::Series)],
            [$item],
        );

        $result = $task->processItem($item);
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
        self::assertSame(OutputKind::Move, $outcome->outputs[0]->kind);
        self::assertFileDoesNotExist($src);
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Show - S01E02.mkv');
        self::assertSame('Renamed from a template', $outcome->report?->summary);
        self::assertSame('Template', $outcome->report->details[0]->label);
        self::assertSame('{Series Title} - S{season:00}E{episode:00}', $outcome->report->details[0]->items[0]['text']);
    }

    /** A run reads only the library fields its template names, because reading all of them takes seconds. */
    public function testARunReadsOnlyTheFieldsItsTemplateNames(): void
    {
        $item = $this->taskRunFile($this->makeFile('old.mkv'), 13);
        $task = $this->prepared(
            ['template' => '{Series Title} {themoviedb_title.title} - S{season:00}E{episode:00}'],
            [13 => TemplateContext::fromArray(['seriestitle' => 'Show', 'season' => 1, 'episode' => 2], MediaKind::Series)],
            [$item],
        );

        self::assertTrue($task->processItem($item)->isSuccess());
        self::assertSame([['themoviedb_title.title'], ['themoviedb_title.title']], $this->askedFields, 'The run, and the one file again right before its rename.');
    }

    public function testAVideosSubtitlesTakeItsNewName(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->makeFile('old.en.srt');
        $this->makeFile('old.en.forced.ass');
        $item = $this->taskRunFile($src, 13);
        $task = $this->prepared(
            ['template' => '{Series Title} - S{season:00}E{episode:00}'],
            [13 => TemplateContext::fromArray(['seriestitle' => 'Show', 'season' => 1, 'episode' => 2], MediaKind::Series)],
            [$item],
        );

        self::assertTrue($task->processItem($item)->isSuccess());

        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Show - S01E02.mkv');
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Show - S01E02.en.srt');
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Show - S01E02.en.forced.ass');
        self::assertFileDoesNotExist($this->tmp . DIRECTORY_SEPARATOR . 'old.en.srt');
    }

    public function testAFileWithNoMediaKindSkipsATemplateNamingItsMissingNumbers(): void
    {
        $src = $this->makeFile('Bluey.S01E09.mkv');
        $item = $this->taskRunFile($src, 13);
        $task = $this->prepared(
            ['template' => '{Series Title} - S{season:00}E{episode:00}'],
            [13 => TemplateContext::fromArray(['seriestitle' => 'Bluey'], null)],
            [$item],
        );

        $outcome = $task->processItem($item)->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('Season is missing', $outcome->report?->summary);
        self::assertFileExists($src);
    }

    public function testAFileWithNoLibraryRecordSaysSo(): void
    {
        $src = $this->makeFile('old.mkv');
        $item = new TaskRunFile($src);
        $task = $this->prepared(['template' => '{Series Title}'], [], [$item]);

        $result = $task->processItem($item);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('The file is not in the library', $outcome->report?->summary);
        self::assertFileExists($src);
    }

    public function testAPresetSuppliesTheTemplateString(): void
    {
        $src = $this->makeFile('old.mkv');
        $item = $this->taskRunFile($src, 14);
        $preset = $this->preset(8, 'template', '{Series Title}');
        $task = $this->prepared(
            ['preset_id' => '8'],
            [14 => TemplateContext::fromArray(['seriestitle' => 'Show'], MediaKind::Series)],
            [$item],
            $preset,
        );

        $result = $task->processItem($item);
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Show.mkv');
        // The report names the preset, with its template on hover.
        self::assertSame('Template preset', $outcome->report?->details[0]->label);
        self::assertSame([['text' => 'Fixture', 'title' => '{Series Title}']], $outcome->report->details[0]->items);
    }

    public function testACollisionDoesNotBlockASiblingFile(): void
    {
        $blocked = $this->makeFile('blocked.mkv');
        $ready = $this->makeFile('ready.mkv');
        file_put_contents($this->tmp . DIRECTORY_SEPARATOR . 'Taken.mkv', 'other');
        $blockedItem = $this->taskRunFile($blocked, 21);
        $readyItem = $this->taskRunFile($ready, 22);
        $task = $this->prepared(
            ['template' => '{Series Title}'],
            [
                21 => TemplateContext::fromArray(['seriestitle' => 'Taken'], MediaKind::Series),
                22 => TemplateContext::fromArray(['seriestitle' => 'KeepGoing'], MediaKind::Series),
            ],
            [$blockedItem, $readyItem],
        );

        $blockedOutcome = $task->processItem($blockedItem)->getValue();
        $readyOutcome = $task->processItem($readyItem)->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $blockedOutcome);
        self::assertInstanceOf(ProcessOutcome::class, $readyOutcome);
        self::assertTrue($blockedOutcome->isSkipped());
        self::assertTrue($readyOutcome->changed);
        self::assertFileExists($blocked);
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'KeepGoing.mkv');
    }

    /**
     * A template that moves names along, such as episode 1 to 2, 2 to 3, and 3 to 4, renames
     * every file, because the run takes each file after the one that holds its new name. The
     * engine gives each file a batch of its own, as it does here.
     */
    public function testATemplateThatMovesNamesAlongRenamesEveryFile(): void
    {
        $paths = [];
        $contexts = [];
        foreach ([1, 2, 3] as $number) {
            $paths[$number] = $this->tmp . '/Show - E0' . $number . '.mkv';
            file_put_contents($paths[$number], 'episode ' . $number);
            $contexts[$number] = TemplateContext::fromArray(['seriestitle' => 'Show', 'season' => 1, 'episode' => $number + 1], MediaKind::Series);
        }
        $task = $this->task(['template' => '{Series Title} - E{episode:00}'], $contexts, ids: array_flip($paths));
        self::assertTrue($task->prepareDiscovery()->isSuccess());

        $order = $task->orderFoundFiles(array_values($paths));

        self::assertSame([$paths[3], $paths[2], $paths[1]], $order);
        foreach ($order as $path) {
            $item = $this->taskRunFile($path, (int) array_search($path, $paths, true));
            $task->beforeBatch(new BatchContext([$item]));
            $outcome = $task->processItem($item)->getValue();
            self::assertInstanceOf(ProcessOutcome::class, $outcome);
            self::assertTrue($outcome->changed, basename($path) . ': ' . $outcome->report?->summary);
        }
        self::assertFileDoesNotExist($paths[1]);
        foreach ([2, 3, 4] as $number) {
            self::assertSame('episode ' . ($number - 1), file_get_contents($this->tmp . '/Show - E0' . $number . '.mkv'));
        }
    }

    /**
     * The files keep the order they were found in when the database does not answer about one of
     * them, because an order planned without that file could give a file's new name before the
     * file that holds it has moved.
     */
    public function testAFileTheDatabaseDoesNotAnswerAboutLeavesTheFoundOrder(): void
    {
        $paths = [];
        $contexts = [];
        foreach ([1, 2, 3] as $number) {
            $paths[$number] = $this->tmp . '/Show - E0' . $number . '.mkv';
            file_put_contents($paths[$number], 'episode ' . $number);
            $contexts[$number] = TemplateContext::fromArray(['seriestitle' => 'Show', 'season' => 1, 'episode' => $number + 1], MediaKind::Series);
        }
        $ids = array_flip($paths);
        $ids[$paths[2]] = -1;
        $task = $this->task(['template' => '{Series Title} - E{episode:00}'], $contexts, ids: $ids);
        self::assertTrue($task->prepareDiscovery()->isSuccess());

        self::assertSame(array_values($paths), $task->orderFoundFiles(array_values($paths)));
    }

    /** The template gives each of two files the name of the other, so both go in one batch and trade names. */
    public function testFilesThatTradeNamesGoInOneBatchAndGetThem(): void
    {
        $paths = [1 => $this->tmp . '/Show - E01.mkv', 2 => $this->tmp . '/Show - E02.mkv'];
        file_put_contents($paths[1], 'one');
        file_put_contents($paths[2], 'two');
        $contexts = [
            1 => TemplateContext::fromArray(['seriestitle' => 'Show', 'season' => 1, 'episode' => 2], MediaKind::Series),
            2 => TemplateContext::fromArray(['seriestitle' => 'Show', 'season' => 1, 'episode' => 1], MediaKind::Series),
        ];
        $task = $this->task(['template' => '{Series Title} - E{episode:00}'], $contexts, ids: array_flip($paths));
        self::assertTrue($task->prepareDiscovery()->isSuccess());

        $order = $task->orderFoundFiles(array_values($paths));
        self::assertEqualsCanonicalizing(array_values($paths), $task->filesKeptTogether()[0]);
        $batch = new BatchContext(array_map(fn(string $path): TaskRunFile => $this->taskRunFile($path, (int) array_search($path, $paths, true)), $order));

        $task->processBatch($batch);

        foreach ($batch->getTaskRunFiles() as $item) {
            $outcome = $batch->getOutcome($item);
            self::assertTrue($outcome?->changed, (string) $outcome?->report?->summary);
            self::assertTrue($outcome->needsUpdate);
        }
        self::assertSame(['two', 'one'], [file_get_contents($paths[1]), file_get_contents($paths[2])]);
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        self::assertSame([], $task->filesKeptTogether(), 'The next run begins with no ring.');
    }

    /** A file of the ring that a filter leaves out keeps the others at their names, and they say which one and why. */
    public function testAFileLeftOutOfTheRunStopsTheTrade(): void
    {
        $paths = [];
        $contexts = [];
        foreach ([1, 2, 3] as $number) {
            $paths[$number] = $this->tmp . '/Show - E0' . $number . '.mkv';
            file_put_contents($paths[$number], 'episode ' . $number);
            $contexts[$number] = TemplateContext::fromArray(['seriestitle' => 'Show', 'season' => 1, 'episode' => $number % 3 + 1], MediaKind::Series);
        }
        $task = $this->task(['template' => '{Series Title} - E{episode:00}'], $contexts, ids: array_flip($paths));
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        $task->orderFoundFiles(array_values($paths));
        $batch = new BatchContext([$this->taskRunFile($paths[1], 1), $this->taskRunFile($paths[3], 3)]);
        $batch->setLeftOut([$paths[2] => 'It was processed before']);

        $task->processBatch($batch);

        foreach ($batch->getTaskRunFiles() as $item) {
            $report = $batch->getOutcome($item)?->report;
            self::assertSame('It would trade file names with Show - E02.mkv, which cannot be renamed', $report?->summary);
            self::assertSame('It was processed before', $report->details[0]->text);
        }
        foreach ($paths as $number => $path) {
            self::assertSame('episode ' . $number, file_get_contents($path));
        }
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, string> $formats The Naming Formats by their setting.
     * @param array<int, TemplateContext> $contexts
     * @param list<TaskRunFile> $items
     */
    private function prepared(
        array $options,
        array $contexts,
        array $items,
        ?UiPreset $preset = null,
        array $formats = [],
    ): RenameFromTemplate {
        $task = $this->task($options, $contexts, $preset, formats: $formats);
        $prepared = $task->prepareDiscovery();
        self::assertTrue($prepared->isSuccess(), $prepared->getMessage());
        $task->beforeBatch(new BatchContext($items));

        return $task;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, string> $formats The Naming Formats by their setting.
     * @param array<int, TemplateContext> $contexts
     * @param array<string, int> $ids The library id of each path.
     */
    private function task(
        array $options,
        array $contexts = [],
        ?UiPreset $preset = null,
        ?UiPresetRepository $presets = null,
        bool $dryRun = false,
        bool $refuseRename = false,
        array $ids = [],
        array $formats = [],
        ?TitleFolderTemplateRename $folders = null,
    ): RenameFromTemplate {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => $formats[$key] ?? '');
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('isCheckFileUse')->willReturn(true);

        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);

        $loader = new class ($contexts, function (?array $fieldKeys): void {
            $this->askedFields[] = $fieldKeys;
        }) implements TemplateContextSource {
            /**
             * @param array<int, TemplateContext> $contexts
             * @param \Closure(list<string>|null): void $asked
             */
            public function __construct(private array $contexts, private \Closure $asked) {}

            public function load(array $mediaFileIds, ?array $fieldKeys = null): Result
            {
                ($this->asked)($fieldKeys);

                return Result::successWithArray($this->contexts, 'ok');
            }
        };

        $registry = new TaskPlanRegistry();
        $renameFiles = new RenameFiles(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $registry,
            self::createStub(LibraryChangeBroadcaster::class),
            $this->temporaryTransfer($refuseRename ? FileTransferFactory::readOnlyUnder($this->tmp) : FileTransferFactory::sameDevice()),
            $loader,
            new \App\Library\Rename\SubtitleRenamePolicy(new \App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser(new \App\Core\Utils\LanguageUtils()), new RenameRuleEngine()),
            new \App\Library\Rename\RenameEditEngine(new \App\Library\Rename\SubtitleRenamePolicy(new \App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser(new \App\Core\Utils\LanguageUtils()), new RenameRuleEngine()), new RenameRuleEngine()),
            FileTransferFactory::sidecarFiles(),
            FileTransferFactory::renamedNameFitter(),
            $taskOptions,
            self::createStub(\App\Tasks\User\Rename\EpisodeRenameRunFactory::class),
            self::createStub(\App\Library\Paths\TitlePathResolver::class),
            new \App\Tasks\User\Manage\FollowingSidecars(FileTransferFactory::sidecarFiles(), FileTransferFactory::sameDevice(), new ResultHandler(FileTransferFactory::silentLogger()), \Tests\Support\Config\FixedLongNameConfig::policy()),
            \Tests\Support\MetadataProvider\FixedSearchMatchHolds::none(),
            self::shortenedNamesThatPutBack(),
            (new \Tests\Support\Library\OwedNameTradesFactory())->recorded(),
            new RecordingFileRecords(),
        );

        if ($presets === null) {
            $presets = self::createStub(UiPresetRepository::class);
            if ($preset !== null) {
                $presets->method('getRenamePresetById')->willReturn(
                    Result::successWithObject($preset, 'ok'),
                );
            }
        }

        $types = self::createStub(SeriesTypes::class);
        $types->method('of')->willReturnCallback(function (): Result {
            $this->typesAsked++;

            return $this->seriesType ?? Result::successWithObject(SonarrSeriesType::Standard);
        });
        if ($folders === null) {
            $folders = self::createStub(TitleFolderTemplateRename::class);
            $folders->method('titlePathOf')->willReturn($this->tmp);
        }

        return new RenameFromTemplate(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $taskOptions,
            $presets,
            $registry,
            $renameFiles,
            $this->files($ids),
            new NamingFormats($config),
            $folders,
            $types,
        );
    }

    /** @param array<string, int> $ids The library id of each path. */
    private function files(array $ids): MediaFileRepository
    {
        $files = self::createStub(MediaFileRepository::class);
        // An id of -1 is a path the database does not answer about.
        $files->method('findLiveFileByPath')->willReturnCallback(
            static fn(string $path): mixed => ($ids[$path] ?? 0) === -1 ? FileRowLookup::failed() : FileRowLookup::found(isset($ids[$path]) ? ['media_file_id' => $ids[$path]] : null),
        );

        return $files;
    }


    /** @return iterable<string, array{string, string}> */
    public static function reportPaths(): iterable
    {
        yield 'same name' => ['same', 'Already named Show.mkv'];
        yield 'renamed' => ['changed', 'Renamed from a template'];
        yield 'dry' => ['dry', 'Would rename from a template'];
        yield 'collision' => ['collision', 'A file with that name already exists'];
        yield 'season missing' => ['season', 'Season is missing'];
        yield 'air date missing' => ['air date', 'Air date is missing'];
        yield 'two episodes and one date' => ['two episodes', 'The file holds more than one episode, and this template would name it by the first air date alone'];
        yield 'record missing' => ['record', 'No library record for this file'];
        yield 'rename refused' => ['failed', 'Could not rename the file'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary): void
    {
        $source = $this->makeFile($path === 'same' ? 'Show.mkv' : 'old.mkv');
        $item = $this->taskRunFile($source, 1);
        if ($path === 'collision') {
            $this->makeFile('Show.mkv');
        }
        $template = match ($path) {
            'season'   => '{Series Title} - S{season:00}',
            'air date', 'two episodes' => '{Series Title} - {Air-Date}',
            default    => '{Series Title}',
        };
        $values = ['seriestitle' => 'Show', ...($path === 'two episodes' ? ['airdate' => '2016 03 28', 'episode' => 7, 'lastepisode' => 8, 'entry.count' => 2] : [])];
        $task = $this->task(['template' => $template], $path === 'record' ? [] : [1 => TemplateContext::fromArray($values, MediaKind::Series)], dryRun: $path === 'dry', refuseRename: $path === 'failed');
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        $task->beforeBatch(new BatchContext([$item]));
        $result = $task->processItem($item);
        if ($path === 'failed') {
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString($this->tmp, $report->summary);
            self::assertStringContainsString(str_replace('\\', '/', $this->tmp), str_replace('\\', '/', $report->details[0]->text));
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        $skip = in_array($path, ['collision', 'season', 'air date', 'two episodes', 'record'], true);
        self::assertSame(!$skip, $outcome->isEvaluated());
        self::assertSame($skip, $outcome->isSkipped());
        self::assertSame([$path === 'changed', $path === 'dry', false], [$outcome->changed, $outcome->wouldChange, $outcome->matched]);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        $tags = array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === 'tags'));
        self::assertSame(match ($path) {
            'changed' => ['Template'], 'dry' => ['Template', 'New name'], default => [],
        }, array_column($tags, 'label'));
        foreach ($tags as $tag) {
            self::assertSame($tag->label === 'Template' ? \App\Tasks\Batch\Results\FileReportTagTone::Fact : \App\Tasks\Batch\Results\FileReportTagTone::Changed, $tag->tone);
        }
    }

    private function preset(int $id, string $mode, string $template): UiPreset
    {
        return new UiPreset(
            $id,
            'rename',
            'Fixture',
            true,
            false,
            [
                'version'  => 1,
                'mode'     => $mode,
                'template' => $template,
                'rules'    => [],
            ],
            '2026-01-01 00:00:00',
            '2026-01-01 00:00:00',
        );
    }

    private function taskRunFile(string $path, int $mediaFileId): TaskRunFile
    {
        $item = new TaskRunFile($path);
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => $mediaFileId]);

        return $item;
    }

    private function makeFile(string $name): string
    {
        $path = $this->tmp . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, 'content');

        return $path;
    }

    public function testAnEmptyBatchClearsThePreviousTemplatePlan(): void
    {
        $source = $this->makeFile('original.mkv');
        $file = $this->taskRunFile($source, 77);
        $task = $this->prepared(['template' => '{Series Title}'], [77 => TemplateContext::fromArray(['seriestitle' => 'Renamed'], MediaKind::Series)], [$file]);
        $task->beforeBatch(new BatchContext([]));
        $result = $task->processItem($file);
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, false, false], [$outcome->isSkipped(), $outcome->changed, $outcome->wouldChange]);
        self::assertSame('content', file_get_contents($source));
    }

    public function testPresetRulesApplyToTheRenderedTemplateName(): void
    {
        $preset = $this->preset(3, 'template', '{Series Title}');
        $config = $preset->config;
        $config['rules'] = ['prefix' => 'Prefix-'];
        $preset = new UiPreset(3, 'rename', 'Fixture', true, false, $config, '2026-01-01', '2026-01-01');
        $source = $this->makeFile('original.mkv');
        $file = $this->taskRunFile($source, 77);
        $task = $this->prepared(['preset_id' => 3], [77 => TemplateContext::fromArray(['seriestitle' => 'Renamed'], MediaKind::Series)], [$file], $preset);
        $result = $task->processItem($file);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($this->tmp . '/Prefix-Renamed.mkv');
        self::assertFileDoesNotExist($source);
    }

    public function testTemplatePresetBuildsNoDirectEdits(): void
    {
        $preset = $this->preset(3, 'template', '{Series Title}');
        $config = $preset->config;
        $config['edits'] = [
            'items'             => [
                ['anchor' => 'start', 'offset' => 0, 'remove' => 4, 'insert' => ''],
                ['anchor' => 'end', 'offset' => 0, 'remove' => 0, 'insert' => ' v2'],
            ],
            'include_extension' => false,
        ];
        $preset = new UiPreset(3, 'rename', 'Fixture', true, false, $config, '2026-01-01', '2026-01-01');
        $source = $this->makeFile('original.mkv');
        $file = $this->taskRunFile($source, 77);
        $task = $this->prepared(['preset_id' => 3], [77 => TemplateContext::fromArray(['seriestitle' => 'The Show'], MediaKind::Series)], [$file], $preset);
        $result = $task->processItem($file);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($this->tmp . '/The Show.mkv');
        self::assertFileDoesNotExist($source);
    }

    /**
     * A template names the MediaInfo fields its tokens render from, so a rename by an audio
     * codec token can wait for a file's Detailed MediaInfo and a rename by the title never does.
     */
    public function testTheTemplatesTokensAreTheDetailedMediaInfoItNeeds(): void
    {
        $codec = $this->task(['template' => '{Series Title} - {MediaInfo AudioCodec}']);
        self::assertTrue($codec->prepareDiscovery()->isSuccess());
        $need = $codec->detailedMediaInfoNeed(new TaskRunFile($this->tmp . '/a.mkv'));
        self::assertSame([\App\MediaInfo\DetailedMediaInfoField::AudioFormat], $need->fields);
        self::assertTrue($need->firstTracksOnly, 'A naming token reads the first audio track.');

        $title = $this->task(['template' => '{Series Title} - E{episode:00}']);
        self::assertTrue($title->prepareDiscovery()->isSuccess());
        self::assertTrue($title->detailedMediaInfoNeed(new TaskRunFile($this->tmp . '/a.mkv'))->isEmpty());
    }

    /** The record of shortened names, which an Undo hands on to each name it puts back. */
    private static function shortenedNamesThatPutBack(): \App\Library\Rename\ShortenedFileNameRepository
    {
        $names = self::createStub(\App\Library\Rename\ShortenedFileNameRepository::class);
        $names->method('putBack')->willReturn(\App\Core\Models\Result::success());

        return $names;
    }
}
