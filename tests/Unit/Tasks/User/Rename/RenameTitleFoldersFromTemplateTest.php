<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\OwedRefreshes\ConnectionVersion;
use App\Library\OwedRefreshes\ConnectionVersionRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\NamingFormats;
use App\Library\Rename\TemplateContext;
use App\Library\Rename\TemplateContextSource;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\MediaServerFolderIds;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ListedRunTitles;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Processors\ReportUnits;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Rename\EpisodeRenameRunFactory;
use App\Tasks\User\Rename\MovedTitleFolder;
use App\Tasks\User\Rename\RenameTitleFoldersFromTemplate;
use App\Tasks\User\Rename\SpecialCharacterOptions;
use App\Tasks\User\Rename\TitleFolderFileUse;
use App\Tasks\User\Rename\TitleFolderNameOptions;
use App\Tasks\User\Rename\TitleFolderTemplateRename;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\FileTransferFactory;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\HoldsFolderClaims;
use Tests\Support\Tasks\KeepsWatchHistoryInRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Rename Title Folders from Template renames the folders of the series and movies no Sonarr or
 * Radarr manages with the Naming Formats, on real folders: it skips a managed title with a reason
 * that names Rename Title Folders to Match Media Manager, fails a title whose new name is taken,
 * defers a whole title while any of its files is in use, renames season folders only when asked,
 * and never gives a folder a new name that drops the ID it is matched by.
 */
#[AllowMockObjectsWithoutExpectations]
final class RenameTitleFoldersFromTemplateTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use HoldsFolderClaims;
    use KeepsWatchHistoryInRuns;
    /** Whether the run starts the task with its title folders, as a run by pages does, or with its whole list. */
    private bool $byTitles = false;

    /** The titles the test holds back as matched only by search, or null for none. */
    private ?\Tests\Support\MetadataProvider\FixedSearchMatchHolds $searchMatchHolds = null;

    private string $root = '';

    private string $title = '';

    /** @var array<string, string> The Naming Formats by their setting, empty for the built-in ones. */
    private array $formats = [];

    /** Whether the episode file is held open by another program. */
    private bool $held = false;

    /** @var list<array{string, string}> Each stored-path move, old then new. */
    private array $storedMoves = [];

    /** @var array<string, array{live_files: int, titles: int, library_paths: int}> The rows the library holds at a path for a move from a folder, as "<path> from <folder>". */
    private array $merged = [];

    /** @var array<string, array{live_files: int, titles: int, library_paths: int}> The rows the library holds at a path, by that path. */
    private array $standing = [];

    /** @var array<string, int|string> What the library holds of the title, for its folder format. */
    private array $values = ['seriestitleyear' => 'Show (2020)', 'tvdbid' => 81189];

    /** @var array<string, int|string> The same of the second title, whose file has the ID 14. */
    private array $otherValues = [];

    /** @var list<string> Each folder name kept or no longer kept for an option. */
    private array $marks = [];

    /** The version the Jellyfin that shows the library was last seen at, '' for none, or null when no media server shows it. */
    private ?string $jellyfinVersion = null;

    protected function setUp(): void
    {
        $this->root = PathNormalizer::normalize($this->createTemporaryDirectory('title-folders-from-template'));
        $this->title = $this->root . '/show';
        mkdir($this->title . '/Season 1', 0777, true);
        mkdir($this->title . '/Specials', 0777, true);
        file_put_contents($this->title . '/Season 1/Show - S01E01.mkv', 'a');
        file_put_contents($this->title . '/Specials/Show - S00E01.mkv', 'b');
    }

    public function testTheTaskReportsByTitleAndKeepsItsExtrasInTheAdvancedSection(): void
    {
        $definition = new TaskRegistry()->get(TaskKeys::of(RenameTitleFoldersFromTemplate::class));
        self::assertNotNull($definition);
        self::assertSame(ReportUnit::Title, ReportUnits::of($this->task()));
        self::assertSame(BatchMode::TITLE, $this->task()->getDefaultBatchMode());
        $folded = array_column($definition->getOptionsSchema(), 'folded', 'key');
        foreach ([RenameTitleFoldersFromTemplate::OPTION_RENAME_SEASONS, RenameTitleFoldersFromTemplate::OPTION_RENAME_KEPT] as $key) {
            self::assertTrue($folded[$key] ?? false, $key);
            self::assertFalse($definition->getDefaultOptions()[$key] ?? null, $key);
        }
    }

    public function testAnUnmanagedSeriesFolderTakesTheSeriesFolderFormat(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->method('mediaServerTakesChanges')->willReturn(true);
        $broadcaster->expects(self::once())->method('afterTitleFolderRenamed')->with($this->title, $this->root . '/Show (2020) {tvdb-81189}');
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(broadcaster: $broadcaster, ask: true)->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertTrue($outcome?->changed);
        self::assertSame('Moves with the title folder', $outcome->report?->summary);
        self::assertSame(MetadataChangeKind::TitleFolderRenamed, $outcome->metadataChanges[0]->kind ?? null);
        self::assertDirectoryExists($this->root . '/Show (2020) {tvdb-81189}/Season 1');
        self::assertDirectoryDoesNotExist($this->title);
        self::assertSame([[$this->title, $this->root . '/Show (2020) {tvdb-81189}']], $this->storedMoves);
    }

    /**
     * The folder of a title whose only match is one TMDB found by searching its name keeps its name,
     * because no format names it from that guess, and every file says that the match must be
     * confirmed first and where.
     */
    public function testATitleMatchedOnlyBySearchKeepsItsFolderName(): void
    {
        $this->searchMatchHolds = new \Tests\Support\MetadataProvider\FixedSearchMatchHolds([5 => ['TMDB']], [13 => 5]);
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task()->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertFalse($outcome?->changed);
        self::assertSame('The title\'s TMDB match must be confirmed first', $outcome->report?->summary);
        self::assertSame(\App\MetadataProvider\SearchMatchHolds::CONFIRM_WHERE, ($outcome->report->details[0] ?? null)?->text);
        self::assertDirectoryExists($this->title . '/Season 1');
        self::assertSame([], $this->storedMoves);
    }

    public function testADryRunSaysWhatWouldChangeAndMovesNothing(): void
    {
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(dryRun: true)->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->wouldChange);
        self::assertDirectoryExists($this->title);
        self::assertSame([], $this->storedMoves);
    }

    /**
     * A file directly in a library's folder sits in no title folder, so the dry run and the real run
     * both leave it with the same reason, and the dry run promises no rename the run cannot make.
     */
    public function testAFileDirectlyInTheLibraryFolderIsLeftInTheDryRunAndTheRealRun(): void
    {
        $loose = $this->root . '/Loose Root Show - S01E01 - Pilot.mkv';
        file_put_contents($loose, 'c');
        foreach ([true, false] as $dryRun) {
            $file = self::file($loose);
            $batch = new BatchContext([$file]);

            $this->task(dryRun: $dryRun, title: $loose)->processBatch($batch);

            $outcome = $batch->getOutcome($file);
            self::assertTrue($outcome?->isSkipped(), $dryRun ? 'dry run' : 'real run');
            self::assertFalse($outcome->wouldChange);
            self::assertSame('The file sits directly in the library\'s folder, in no title folder', $outcome->report?->summary);
            self::assertFileExists($loose);
            self::assertSame([], $this->storedMoves);
        }
    }

    public function testATitleSonarrManagesKeepsItsFolderAndNamesTheTaskThatRenamesIt(): void
    {
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(managedBy: 'sonarr')->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertFalse($outcome?->changed);
        self::assertSame(NameMark::fromStars('Main manages this title, so *Rename Title Folders to Match Media Manager* renames its folder'), $outcome->report?->summary);
        self::assertDirectoryExists($this->title);
    }

    public function testATargetFolderThatExistsFailsTheTitle(): void
    {
        mkdir($this->root . '/Show (2020) {tvdb-81189}');
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task()->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertTrue($outcome?->isFailed());
        self::assertSame('The new folder name is taken', $outcome->report?->summary);
        self::assertDirectoryExists($this->title . '/Season 1');
    }

    /**
     * A title the library still holds at the new folder name, though its folder is gone from the
     * disk, fails the title before the folder moves, because the stored paths could not follow the
     * folder there, and the next library scan would find the moved files missing and new.
     */
    public function testATitleTheLibraryHoldsAtTheNewNameFailsTheTitleBeforeTheFolderMoves(): void
    {
        $this->standing[$this->root . '/Show (2020) {tvdb-81189}'] = ['live_files' => 0, 'titles' => 1, 'library_paths' => 0];
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task()->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertTrue($outcome?->isFailed());
        self::assertSame('The new folder name is taken', $outcome->report?->summary);
        self::assertStringContainsString('The library already holds a title at the folder name Show (2020) {tvdb-81189} from a folder that is gone from the disk', $outcome->report->details[0]->text ?? '');
        self::assertDirectoryExists($this->title . '/Season 1');
        self::assertDirectoryDoesNotExist($this->root . '/Show (2020) {tvdb-81189}');
        self::assertSame([], $this->storedMoves);
    }

    /**
     * The library is asked what stands at the new name for a move of this folder, so a title merged
     * into this one that still has the name does not hold the folder up, for the title folder and for
     * a season folder.
     */
    public function testANameOnlyAMergedTitleOfTheSameTitleHoldsIsFree(): void
    {
        $new = $this->root . '/Show (2020) {tvdb-81189}';
        $none = ['live_files' => 0, 'titles' => 0, 'library_paths' => 0];
        $this->standing = [$new => ['titles' => 1] + $none, $this->title . '/Season 01' => ['titles' => 1] + $none];
        $this->merged = [$new . ' from ' . $this->title => $none, $this->title . '/Season 01 from ' . $this->title . '/Season 1' => $none];
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(seasons: true)->processBatch($batch);

        self::assertFalse($batch->getOutcome($file)?->isFailed());
        self::assertDirectoryExists($new . '/Season 01');
    }

    /** A season folder name the library still holds files under fails the title the same way. */
    public function testASeasonFolderTheLibraryHoldsFilesUnderFailsTheTitleBeforeAnyFolderMoves(): void
    {
        $this->standing[$this->title . '/Season 01'] = ['live_files' => 2, 'titles' => 0, 'library_paths' => 0];
        $this->formats = ['library.sonarr_series_folder_format' => 'show'];
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(seasons: true)->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->isFailed());
        self::assertDirectoryExists($this->title . '/Season 1');
        self::assertSame([], $this->storedMoves);
    }

    public function testSeasonFoldersChangeOnlyWhenAskedAndSpecialsKeepTheirName(): void
    {
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $this->task()->processBatch(new BatchContext([$file]));
        self::assertDirectoryExists($this->root . '/Show (2020) {tvdb-81189}/Season 1');

        $renamed = self::file($this->root . '/Show (2020) {tvdb-81189}/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$renamed]);
        $this->task(seasons: true)->processBatch($batch);

        self::assertTrue($batch->getOutcome($renamed)?->changed);
        self::assertDirectoryExists($this->root . '/Show (2020) {tvdb-81189}/Season 01');
        self::assertDirectoryExists($this->root . '/Show (2020) {tvdb-81189}/Specials');
    }

    /**
     * A file in use anywhere in the title, though the run did not pick it, defers the whole title
     * with a reason that names it, and a retry once it is free renames the folder.
     */
    public function testAFileInUseDefersTheWholeTitleUntilItIsFree(): void
    {
        $this->held = true;
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task()->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertTrue($outcome?->isDeferred());
        self::assertSame('The title folder moves only when every file in it is free, and the file Show - S00E01.mkv is in use: open for writing (lsof).', $outcome->deferredReason);
        self::assertDirectoryExists($this->title);

        $this->held = false;
        $retry = new BatchContext([$file]);
        $this->task()->processBatch($retry);
        self::assertTrue($retry->getOutcome($file)?->changed);
        self::assertDirectoryExists($this->root . '/Show (2020) {tvdb-81189}');
    }

    /** A folder matched by its ID keeps its name when the format would drop the ID, and the details say how to add it. */
    /** A file another run keeps in work leaves the folder where it is, and a run that holds every file moves it and lets go. */
    public function testTheFolderMovesOnlyOnceTheRunHoldsEveryFile(): void
    {
        $file = self::file($this->title . '/Specials/Show - S00E01.mkv');
        $this->inWork = ['Show - S00E01.mkv'];
        $batch = $this->claimsFiles(new BatchContext([$file]));
        $this->task()->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->isDeferred());
        self::assertStringContainsString('another task still worked on the file Show - S00E01.mkv', $batch->getOutcome($file)->deferredReason);
        self::assertDirectoryExists($this->title);
        self::assertSame([], $this->storedMoves);
        self::assertSame([], $this->claimed);

        $this->inWork = [];
        $retry = $this->claimsFiles(new BatchContext([$file]));
        $this->task()->processBatch($retry);
        self::assertTrue($retry->getOutcome($file)?->changed);
        self::assertDirectoryDoesNotExist($this->title);
        self::assertSame([], $this->claimed);
    }

    public function testANameThatDropsTheIdIsRefused(): void
    {
        rename($this->title, $this->root . '/Show {tvdb-81189}');
        $this->formats = ['library.sonarr_series_folder_format' => '{Series TitleYear}'];
        $file = self::file($this->root . '/Show {tvdb-81189}/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(title: $this->root . '/Show {tvdb-81189}')->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertSame('The new folder name drops the ID a media server reads', $outcome?->report?->summary);
        self::assertStringContainsString('Add the ID to the Series Folder Format on the File Naming settings page, such as {tvdb-{TvdbId}}.', $outcome->report->details[0]->text ?? '');
        self::assertDirectoryExists($this->root . '/Show {tvdb-81189}');
    }

    /**
     * Whether a new spelling of the ID drops it depends on the Jellyfin that shows the library:
     * 12.0 and later read it in braces, and 10.11 reads it only in brackets.
     */
    #[DataProvider('jellyfinVersions')]
    public function testANewSpellingOfTheIdDropsItOnlyWhereJellyfinDoesNotReadIt(string $version, bool $drops): void
    {
        rename($this->title, $this->root . '/Show [tvdbid-81189]');
        $this->formats = ['library.sonarr_series_folder_format' => '{Series TitleYear} {tvdb-{TvdbId}}'];
        $this->values = ['seriestitleyear' => 'Show', 'tvdbid' => 81189];
        $this->jellyfinVersion = $version;
        $file = self::file($this->root . '/Show [tvdbid-81189]/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(title: $this->root . '/Show [tvdbid-81189]')->processBatch($batch);

        $report = $batch->getOutcome($file)?->report;
        self::assertSame($drops, is_dir($this->root . '/Show [tvdbid-81189]'), (string) $report?->summary);
        self::assertSame(!$drops, is_dir($this->root . '/Show {tvdb-81189}'));
        self::assertSame($drops ? 'The new folder name holds no ID that Den reads, and the folder name now holds one, so Den could match the new folder name to another work. Add the ID to the Series Folder Format on the File Naming settings page, such as [tvdbid-{TvdbId}].' : null, $drops ? $report?->details[0]->text : null);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function jellyfinVersions(): iterable
    {
        yield '12.4' => ['12.4.0', false];
        yield '12.0' => ['12.0.0', false];
        yield '10.11' => ['10.11.11', true];
        yield 'no version seen yet, which counts as the newest' => ['', false];
    }

    public function testAFolderThatHasItsNameAlreadyIsLeftAsItIs(): void
    {
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $this->formats = ['library.sonarr_series_folder_format' => 'show'];
        $batch = new BatchContext([$file]);

        $this->task()->processBatch($batch);

        self::assertSame('The folder already has the name of its folder format', $batch->getOutcome($file)?->report?->summary);
    }

    public function testAFolderNameKeptOnPurposeIsLeftUnlessKeptNamesAreRenamed(): void
    {
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(keep: 'show')->processBatch($batch);

        self::assertSame('The folder name is kept on purpose', $batch->getOutcome($file)?->report?->summary);
        self::assertDirectoryExists($this->title);
    }

    /** A title that already ends in its year gets a folder name that holds the year once, with no option on. */
    public function testAYearThatStandsTwiceIsKeptOnce(): void
    {
        $this->values = ['seriestitleyear' => 'Titanic (2002) (2002)', 'tvdbid' => 81189];

        $this->task()->processBatch(new BatchContext([self::file($this->title . '/Season 1/Show - S01E01.mkv')]));

        self::assertDirectoryExists($this->root . '/Titanic (2002) {tvdb-81189}/Season 1');
        self::assertSame([], $this->marks);
    }

    /** An ID tag the library has no ID for is left out, in a spelling the format writes as plain text too. */
    public function testAnEmptyIdTagIsLeftOut(): void
    {
        $this->formats = ['library.sonarr_series_folder_format' => '{Series TitleYear} [tvdbid-{TvdbId}] [tmdbid-{TmdbId}]'];
        $this->values = ['seriestitleyear' => 'Hunter x Hunter (1999)', 'tvdbid' => 79076];

        $this->task()->processBatch(new BatchContext([self::file($this->title . '/Season 1/Show - S01E01.mkv')]));

        self::assertDirectoryExists($this->root . '/Hunter x Hunter (1999) [tvdbid-79076]/Season 1');
    }

    /** With an option on, the folder gets the name the option makes of the format's, and the name is kept on purpose. */
    public function testAnOptionChangesTheNameTheFormatGivesAndKeepsIt(): void
    {
        $this->values = ['seriestitleyear' => 'Café ☆ Alpha Beta Gamma Delta (2020) (2020)', 'tvdbid' => 81189];
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(options: ['replace_special_characters' => true, 'shorten_long_titles' => true, 'most_title_characters' => 20])->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertDirectoryExists($this->root . '/Café _ Alpha Beta... (2020) {tvdb-81189}/Season 1');
        self::assertSame(['keep Café _ Alpha Beta... (2020) {tvdb-81189} characters_and_title_length'], $this->marks);
    }

    /** A person who turns Shorten Long Titles on gets the shorter name, also in a folder name with no ID. */
    public function testATitleIsCutInANameWithNoId(): void
    {
        $this->values = ['seriestitleyear' => 'Garden Stories from the Old Farm House (2019)'];
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(options: ['shorten_long_titles' => true, 'most_title_characters' => 12])->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertDirectoryExists($this->root . '/Garden... (2019)/Season 1');
        self::assertSame(['keep Garden... (2019) title_length'], $this->marks);
    }

    /** A dry run shows the option's name, moves nothing, and keeps nothing. */
    public function testADryRunWithAnOptionKeepsNoName(): void
    {
        $this->values = ['seriestitleyear' => 'A ☆ B (2020)', 'tvdbid' => 81189];
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(dryRun: true, options: ['replace_special_characters' => true])->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->wouldChange);
        self::assertSame([], $this->marks);
        self::assertDirectoryExists($this->title);
    }

    /** A later run with the option off leaves the name an option gave and says which, and one with it on works it out again. */
    public function testALaterRunKeepsTheOptionsNameUntilTheOptionIsOnAgain(): void
    {
        $this->values = ['seriestitleyear' => 'New ☆ Name (2020)', 'tvdbid' => 81189];
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');

        $this->task(keep: 'show', reason: MediaTitleFolderChoice::REASON_CHARACTERS)->processBatch($batch = new BatchContext([$file]));
        self::assertSame('Replace Special Characters gave the folder name, which is kept on purpose', $batch->getOutcome($file)?->report?->summary);
        self::assertDirectoryExists($this->title);

        $this->task(keep: 'show', reason: MediaTitleFolderChoice::REASON_CHARACTERS, options: ['replace_special_characters' => true])->processBatch($batch = new BatchContext([$file]));
        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertDirectoryExists($this->root . '/New _ Name (2020) {tvdb-81189}');
    }

    /** A folder that has the option's name already is left as it is, and the name is kept. */
    public function testAFolderThatHasTheOptionsNameIsKept(): void
    {
        $this->formats = ['library.sonarr_series_folder_format' => 'sh☆ow'];
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(options: ['replace_special_characters' => true, 'replacement_character' => ''])->processBatch($batch);

        self::assertSame('The folder already has the name of its folder format', $batch->getOutcome($file)?->report?->summary);
        self::assertSame(['keep show characters'], $this->marks);
    }

    /** Two titles of one run that the cut would give one name both keep their own, and each names the other. */
    /** A run started with its title folders, as a run by pages starts it, leaves both titles as the whole list does. */
    public function testARunStartedWithItsTitleFoldersLeavesBothTitles(): void
    {
        $this->byTitles = true;
        $this->testTwoTitlesThatWouldGetOneNameAreBothLeft();
    }

    /**
     * Keep Watch History saves the series' marks before the first folder moves and writes each
     * folder down before it moves, so the task that puts watch history back finds every file the
     * server listed at its new path, and the run leaves the ledger to that task.
     */
    public function testKeepWatchHistorySavesFirstAndWritesDownEachFolderBeforeItMoves(): void
    {
        $this->keepWatchHistory($this->root, [$this->title . '/Season 1/Show - S01E01.mkv', $this->title . '/Specials/Show - S00E01.mkv']);
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $task = $this->task(seasons: true);

        $task->beforeRunOfTitles(ListedRunTitles::of([$file->getRealPath()], fn(): string => $this->title));
        $task->processBatch($batch = new BatchContext([$file]));

        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertSame([[$this->title]], $this->saved);
        $part = $this->ledger?->contents()->parts[0];
        self::assertNotNull($part);
        $new = $this->root . '/Show (2020) {tvdb-81189}';
        self::assertSame([$new . '/Season 01/Show - S01E01.mkv', $new . '/Specials/Show - S00E01.mkv'], $part->expected());
        self::assertTrue($part->owes());
        $task->afterRun();
        // The run leaves the ledger, which names the new folder, so a library scan of the series asks about it.
        self::assertSame(1, $this->ledgersLeftFor($this->root, $new));
    }

    public function testKeepWatchHistoryOffSavesNothing(): void
    {
        $this->keepWatchHistory($this->root, [$this->title . '/Season 1/Show - S01E01.mkv']);
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $task = $this->task(options: [RenameTitleFoldersFromTemplate::SAVE_WATCH_HISTORY => false]);

        $task->beforeRunOfTitles(ListedRunTitles::of([$file->getRealPath()], fn(): string => $this->title));
        $task->processBatch($batch = new BatchContext([$file]));

        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertSame([], $this->saved);
    }

    /** A run whose watch history could not be saved moves no folder, and says why. */
    public function testAFolderStaysWhereWatchHistoryCouldNotBeSaved(): void
    {
        $this->keepWatchHistory($this->root, [], Result::dependencyFailure('Plex did not answer.'));
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $task = $this->task();

        $task->beforeRunOfTitles(ListedRunTitles::of([$file->getRealPath()], fn(): string => $this->title));
        $task->processBatch($batch = new BatchContext([$file]));

        self::assertSame('Watch history could not be saved', $batch->getOutcome($file)?->report?->summary);
        self::assertDirectoryExists($this->title);
    }

    public function testTwoTitlesThatWouldGetOneNameAreBothLeft(): void
    {
        mkdir($this->root . '/other');
        file_put_contents($this->root . '/other/Other.mkv', 'c');
        $this->values = ['seriestitleyear' => 'Alpha Beta Gamma First (2002)', 'tvdbid' => 81189];
        $this->otherValues = ['seriestitleyear' => 'Alpha Beta Gamma Second (2002)', 'tvdbid' => 81189];
        $files = [self::file($this->title . '/Season 1/Show - S01E01.mkv'), self::file($this->root . '/other/Other.mkv', 14)];
        $task = $this->task(byFolder: true, options: ['shorten_long_titles' => true, 'most_title_characters' => 19]);

        $lines = [];
        $paths = array_map(static fn(TaskRunFile $file): string => $file->getRealPath(), $files);
        $report = static function (string $line) use (&$lines): void {
            $lines[] = $line;
        };
        if ($this->byTitles) {
            $task->beforeRunOfTitles(ListedRunTitles::of($paths, fn(string $path): string => str_starts_with($path, $this->title . '/') ? $this->title : dirname($path)), $report);
        } else {
            $task->beforeRun($paths, $report);
        }
        self::assertSame(['Working out the new folder name of title 1 of 2…', 'Working out the new folder name of title 2 of 2…'], $lines);
        $details = [];
        foreach ($files as $file) {
            $task->processBatch($batch = new BatchContext([$file]));
            self::assertSame('Another title of this run would get the same folder name', $batch->getOutcome($file)?->report?->summary);
            $details[] = $batch->getOutcome($file)->report->details[0]->text ?? '';
        }

        self::assertSame([
            'This folder and the folder other would both be named Alpha Beta Gamma... (2002) {tvdb-81189}.',
            'This folder and the folder show would both be named Alpha Beta Gamma... (2002) {tvdb-81189}.',
        ], $details);
        self::assertDirectoryExists($this->title);
        self::assertDirectoryExists($this->root . '/other');
        self::assertSame([], $this->marks);
    }

    /** The media servers that show the library: none, or a Jellyfin last seen at the version the test sets. */
    private function folderIds(): MediaServerFolderIds
    {
        $jellyfin = new Connection('jf', 'Den', 'jellyfin', true, 'localhost', 8096, false, '', 'key', '');
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('findLibraryPathForPath')->willReturn($this->jellyfinVersion === null ? null : new LibraryPath($this->root, 'series', 1, null, false, ['jf']));
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([$jellyfin]);
        $versions = self::createStub(ConnectionVersionRepository::class);
        $versions->method('find')->willReturn(Result::successWithNullableObject(in_array($this->jellyfinVersion, [null, ''], true) ? null : new ConnectionVersion($this->jellyfinVersion, []), ConnectionVersion::class));

        return new MediaServerFolderIds($libraries, $registry, $versions, new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    private static function file(string $path, int $id = 13): TaskRunFile
    {
        $file = new TaskRunFile($path);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => $id]);

        return $file;
    }

    /** @param array<string, mixed> $options The options of the run that change a folder name. */
    private function task(
        ?LibraryChangeBroadcaster $broadcaster = null,
        bool $dryRun = false,
        bool $ask = false,
        ?string $managedBy = null,
        bool $seasons = false,
        ?string $keep = null,
        ?string $title = null,
        string $reason = '',
        bool $byFolder = false,
        array $options = [],
    ): RenameTitleFoldersFromTemplate {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun, 'ask_connections_to_rescan' => $ask, 'check_file_use' => true]));
        $config->method('settingString')->willReturnCallback(fn(string $key): string => $this->formats[$key] ?? '');
        $runOptions = new TaskRunOptions();
        $runOptions->initialize([...TitleFolderNameOptions::DEFAULTS, RenameTitleFoldersFromTemplate::OPTION_RENAME_SEASONS => $seasons, RenameTitleFoldersFromTemplate::SAVE_WATCH_HISTORY => $this->runs !== null, ...$options]);

        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturnCallback(fn(string $path): string => $byFolder
            ? $this->root . '/' . explode('/', substr(PathNormalizer::normalize($path), strlen($this->root) + 1))[0]
            : $title ?? (is_dir($this->title) ? $this->title : $this->root . '/Show (2020) {tvdb-81189}'));
        $keeps = self::createStub(MediaTitleFolderChoiceRepository::class);
        $keeps->method('findForTitlePath')->willReturn(Result::successWithNullableObject(
            $keep === null ? null : new MediaTitleFolderChoice(7, $keep, '', '2026-12-13 00:00:00', $reason),
            MediaTitleFolderChoice::class,
        ));
        $keeps->method('keepGivenName')->willReturnCallback(function (string $titlePath, string $name, string $managerId, string $reason): Result {
            $this->marks[] = 'keep ' . $name . ' ' . $reason;

            return Result::successWithInt(1);
        });
        $keeps->method('forgetGivenName')->willReturnCallback(function (string $titlePath, string $name, string $reason): Result {
            $this->marks[] = 'forget ' . $name . ' ' . $reason;

            return Result::successWithInt(1);
        });
        $contexts = new class ([13 => $this->values, 14 => $this->otherValues]) implements TemplateContextSource {
            /** @param array<int, array<string, int|string>> $values */
            public function __construct(private array $values) {}

            public function load(array $mediaFileIds, ?array $fieldKeys = null): Result
            {
                return Result::successWithArray(array_map(static fn(array $values): TemplateContext => TemplateContext::fromArray($values, MediaKind::Series), $this->values), 'ok');
            }
        };
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findLiveFileByPath')->willReturnCallback(static fn(string $path): Result => Result::successWithArray(['media_file_id' => str_contains($path, '/other/') ? 14 : 13], 'found'));
        $held = fn(): bool => $this->held;
        $probe = new class ($held) implements FileUseProbe {
            /** @param \Closure(): bool $held */
            public function __construct(private \Closure $held) {}

            public function probe(string $path): FileUseVerdict
            {
                return ($this->held)() && str_ends_with($path, 'S00E01.mkv') ? FileUseVerdict::inUse('lsof', 'open for writing') : FileUseVerdict::free('lsof');
            }
        };
        $stored = $this->createStub(MediaLocationMoveRepository::class);
        $stored->method('conflictsUnder')->willReturnCallback(fn(string $prefix, string $movingFrom = ''): Result => Result::successWithArray($this->merged[$prefix . ' from ' . $movingFrom] ?? $this->standing[$prefix] ?? ['titles' => 0, 'live_files' => 0, 'library_paths' => 0], 'counted'));
        $stored->method('rewrite')->willReturnCallback(function (MediaLocationMove $move): Result {
            $this->storedMoves[] = [$move->oldPrefix, $move->newPrefix];

            return Result::success('moved');
        });
        $transaction = $this->createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $handler = self::createStub(ResultHandler::class);
        $handler->method('log')->willReturnArgument(0);

        $folders = new TitleFolderTemplateRename(
            $paths,
            MediaManagerPorts::pathContexts($managedBy),
            $keeps,
            new NamingFormats($config),
            $contexts,
            $this->folderIds(),
            FileTransferFactory::sameDevice(),
            new TitleFolderFileUse(new FileUseInspector([$probe])),
            $stored,
            new MovedTitleFolder($stored, $transaction, self::createStub(\App\Core\Files\RemoteRenameWait::class), $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class), $handler, self::createStub(LoggerInterface::class)),
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
            $handler,
            self::createStub(LoggerInterface::class),
            $this->searchMatchHolds ?? \Tests\Support\MetadataProvider\FixedSearchMatchHolds::none(),
        );

        return new RenameTitleFoldersFromTemplate($config, self::createStub(LoggerInterface::class), $handler, $folders, $runOptions, new TitleFolderNameOptions($runOptions, new SpecialCharacterOptions($runOptions, new StringUtils(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class))), $mediaFiles, new TaskDeadline(new SettableMonotonicClock()), $this->runs ?? self::createStub(EpisodeRenameRunFactory::class));
    }
}
