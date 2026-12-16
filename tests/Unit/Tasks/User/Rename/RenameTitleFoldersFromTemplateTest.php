<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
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
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Processors\ReportUnits;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Rename\MovedTitleFolder;
use App\Tasks\User\Rename\RenameTitleFoldersFromTemplate;
use App\Tasks\User\Rename\TitleFolderFileUse;
use App\Tasks\User\Rename\TitleFolderTemplateRename;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\HoldsFolderClaims;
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

    /** @var array<string, array{live_files: int, titles: int, library_paths: int}> The rows the library holds at a path, by that path. */
    private array $standing = [];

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

    public function testATitleSonarrManagesKeepsItsFolderAndNamesTheTaskThatRenamesIt(): void
    {
        $file = self::file($this->title . '/Season 1/Show - S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(managedBy: 'sonarr')->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertFalse($outcome?->changed);
        self::assertSame('Main manages this title, so Rename Title Folders to Match Media Manager renames its folder', $outcome->report?->summary);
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

    private static function file(string $path): TaskRunFile
    {
        $file = new TaskRunFile($path);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 13]);

        return $file;
    }

    private function task(
        ?LibraryChangeBroadcaster $broadcaster = null,
        bool $dryRun = false,
        bool $ask = false,
        ?string $managedBy = null,
        bool $seasons = false,
        ?string $keep = null,
        ?string $title = null,
    ): RenameTitleFoldersFromTemplate {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun, 'ask_connections_to_rescan' => $ask, 'check_file_use' => true]));
        $config->method('settingString')->willReturnCallback(fn(string $key): string => $this->formats[$key] ?? '');
        $options = new TaskRunOptions();
        $options->initialize([RenameTitleFoldersFromTemplate::OPTION_RENAME_SEASONS => $seasons]);

        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturn($title ?? (is_dir($this->title) ? $this->title : $this->root . '/Show (2020) {tvdb-81189}'));
        $keeps = self::createStub(MediaTitleFolderChoiceRepository::class);
        $keeps->method('findForTitlePath')->willReturn(Result::successWithNullableObject(
            $keep === null ? null : new MediaTitleFolderChoice(7, $keep, '', '2026-12-13 00:00:00'),
            MediaTitleFolderChoice::class,
        ));
        $contexts = new class implements TemplateContextSource {
            public function load(array $mediaFileIds, ?array $fieldKeys = null): Result
            {
                return Result::successWithArray([13 => TemplateContext::fromArray(['seriestitleyear' => 'Show (2020)', 'tvdbid' => 81189], MediaKind::Series)], 'ok');
            }
        };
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
        $stored->method('conflictsUnder')->willReturnCallback(fn(string $prefix): Result => Result::successWithArray($this->standing[$prefix] ?? ['titles' => 0, 'live_files' => 0, 'library_paths' => 0], 'counted'));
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
            new MediaServerFolderIds(self::createStub(LibraryRegistry::class), self::createStub(ConnectionRegistry::class)),
            FileTransferFactory::sameDevice(),
            new TitleFolderFileUse(new FileUseInspector([$probe])),
            $stored,
            new MovedTitleFolder($stored, $transaction, $handler, self::createStub(LoggerInterface::class)),
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
            $handler,
            self::createStub(LoggerInterface::class),
            $this->searchMatchHolds ?? \Tests\Support\MetadataProvider\FixedSearchMatchHolds::none(),
        );

        return new RenameTitleFoldersFromTemplate($config, self::createStub(LoggerInterface::class), $handler, $folders, $options);
    }
}
