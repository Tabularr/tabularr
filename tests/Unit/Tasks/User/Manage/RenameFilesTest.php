<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Identity\RenumberedItems;
use App\Library\Merge\MetadataMergeService;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\RenameRuleEngine;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\TemplateContext;
use App\Library\Rename\TemplateContextLoader;
use App\Library\Rename\TemplateContextSource;
use App\Library\Scanner\FilmFileRoleParser;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\Plexmatch\PlexmatchNumbers;
use App\MediaServer\SeriesWriters\SeriesTwins;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedger;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackStart;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Plans\RenamePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Manage\FollowingSidecars;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Rename\EpisodeRenameRunFactory;
use App\Tasks\User\Rename\RenameMoveList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\ChecksKeptFileRecords;
use Tests\Support\SeriesWritersFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;

final class RenameFilesTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;
    use ChecksKeptFileRecords;

    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;
    /** The titles the test holds back as matched only by search, or null for none. */
    private ?\Tests\Support\MetadataProvider\FixedSearchMatchHolds $searchMatchHolds = null;

    private string $tmp;
    private TaskPlanRegistry $registry;

    /** @var array<int, TemplateContext>|null Contexts a template-mode test hands the task. */
    private ?array $contexts = null;

    private bool $dryRun = false;
    private bool $checksFileUse = false;
    private ?\Tests\Support\Library\OwedNameTradesFactory $trades = null;

    /** The stored `library.long_names` value the run's policy reads. */
    private string $longNamesSetting = 'fit_file_names';

    /** The stored `library.windows_path_limit` value the run's fitter reads. */
    private int $windowsPathLimit = 259;

    /** The run's Long Name Handling option, or null for a run that leaves it at its default. */
    private ?string $longNamesOption = null;

    private ?EpisodeRenameRunFactory $episodeRenameRuns = null;

    /** The records of the files Shorten Long Paths for Windows shortened, a stub unless a test watches them. */
    private ?\App\Library\Rename\ShortenedFileNameRepository $shortenedNames = null;

    /** @var array{places: array<string, string>, foreign: bool} */
    private array $plexmatch = ['places' => [], 'foreign' => false];

    protected function setUp(): void
    {
        $this->tmp = $this->createTemporaryDirectory('rename-files');
        $this->registry = new TaskPlanRegistry();
        $this->contexts = null;
        $this->dryRun = false;
        $this->checksFileUse = false;
        $this->longNamesSetting = 'fit_file_names';
        $this->windowsPathLimit = 259;
        $this->longNamesOption = null;
    }

    /** An episode name of 302 bytes, whose title carries the excess. */
    private static function longEpisodeName(string $extension = 'mkv'): string
    {
        return 'Show (2020) - S01E01 - ' . trim(str_repeat('Long Title ', 24)) . ' [WEBDL-1080p][x264]-GRP.' . $extension;
    }

    public function testANewNamePastTheLimitIsShortenedUnderTheAppSetting(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => self::longEpisodeName()],
        ]], $src);

        $outcome = $this->runTask($src);

        $written = basename($outcome->outputs[0]->path);
        self::assertTrue($outcome->changed);
        self::assertLessThanOrEqual(255 - strlen('.en.forced'), strlen($written), 'room stays for a forced subtitle');
        self::assertStringStartsWith('Show (2020) - S01E01 - Long Title', $written);
        self::assertStringEndsWith('... [WEBDL-1080p][x264]-GRP.mkv', $written);
        self::assertFileExists($this->tmp . '/' . $written);
        self::assertSame(
            'Name shortened to fit ' . NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')) . ': ' . self::longEpisodeName() . ' became ' . $written,
            $outcome->report?->details[0]->text,
        );
    }

    public function testTheLongNamesOptionRefusesWhatTheSettingWouldShorten(): void
    {
        $this->longNamesOption = 'refuse';
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => self::longEpisodeName()],
        ]], $src);

        $result = $this->task()->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();

        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($src);
        self::assertSame('The new name is too long', $outcome->report?->summary);
        self::assertSame('Skipped: ' . $outcome->report->details[0]->text, $result->getMessage());
        self::assertSame(\App\Core\Models\LogLevel::Info, $result->getLogLevel());
        self::assertSame('RenameFiles', $result->getCategory());
        self::assertStringEndsWith('the ' . NameMark::of('Long Name Handling') . ' option of this task.', (string) $outcome->report->details[0]->text);
    }

    public function testTheLongNamesOptionShortensWhatTheSettingWouldRefuse(): void
    {
        $this->longNamesSetting = 'refuse';
        $this->longNamesOption = 'fit_file_names';
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => self::longEpisodeName()],
        ]], $src);

        $outcome = $this->runTask($src);

        self::assertTrue($outcome->changed);
        self::assertStringContainsString('the ' . NameMark::of('Long Name Handling') . ' option of this task', (string) $outcome->report?->details[0]->text);
    }

    public function testAppSettingLeavesTheSettingInCharge(): void
    {
        $this->longNamesSetting = 'refuse';
        $this->longNamesOption = 'app_setting';
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => self::longEpisodeName()],
        ]], $src);

        $outcome = $this->runTask($src);

        self::assertTrue($outcome->isSkipped());
        self::assertStringEndsWith(NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')) . '.', (string) $outcome->report?->details[0]->text);
    }

    /**
     * Rename Files keeps fitting a long name by characters under Long Name Handling, cutting
     * the episode title to its few characters and then the show's title, because the whole
     * word rules of Shorten Long Paths for Windows belong to that task alone. The name is an episode of a
     * show with a long title, whose folder leaves 130 characters for the name.
     */
    public function testTheWholeWordRulesOfShortenLongFilenamesLeaveRenameFilesAlone(): void
    {
        $this->dryRun = true;
        $this->longNamesSetting = 'fit_windows_paths';
        $src = $this->makeFile('old.mkv');
        $name = 'The Laid-Off Cheat-Granting Mage Enjoys a Leisurely Life of Adventure in Another World (2026) - S01E02 - 002 - [CR][WEBDL-1080p][8bit][x264][EAC3 2.0][JA+EN] - When I Was Laid Off I Never Thought That I Would Find a New Home Here -ToonsHub.mkv';
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => $name],
        ]], $src);
        $this->windowsPathLimit = strlen($this->tmp . '/') + 130 + strlen('.en.forced');

        $result = $this->task()->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(
            'The Laid-Off Cheat-Granting Ma... (2026) - S01E02 - 002 - [CR][WEBDL-1080p][8bit][x264][EAC3 2.0][JA+EN] - When I... -ToonsHub.mkv',
            $outcome->report?->details[0]->items[0]['text'] ?? '',
        );
    }

    public function testADryRunReportsTheShortenedName(): void
    {
        $this->dryRun = true;
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => self::longEpisodeName()],
        ]], $src);

        $outcome = $this->runTask($src);

        self::assertTrue($outcome->wouldChange);
        self::assertFileExists($src);
        $newName = $outcome->report?->details[0]->items[0]['text'] ?? '';
        self::assertSame('New name', $outcome->report?->details[0]->label);
        self::assertStringEndsWith('... [WEBDL-1080p][x264]-GRP.mkv', $newName);
        self::assertStringContainsString(' became ' . $newName, (string) $outcome->report->details[1]->text);
    }

    public function testASidecarFollowsTheShortenedName(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->makeFile('old.en.forced.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => self::longEpisodeName()],
        ]], $src);

        $outcome = $this->runTask($src);

        $written = basename($outcome->outputs[0]->path);
        $sidecar = substr($written, 0, -strlen('.mkv')) . '.en.forced.srt';
        self::assertSame(OutputKind::MoveAuxiliary, $outcome->outputs[1]->kind);
        self::assertSame($this->tmp . '/' . $sidecar, $outcome->outputs[1]->path);
        self::assertFileExists($this->tmp . '/' . $sidecar);
        self::assertLessThanOrEqual(255, strlen($sidecar));
    }

    /** A name the fit leaves as the file's own is no rename, so a second run changes nothing. */
    public function testAFileAlreadyAtItsShortenedNameIsNotRenamedAgain(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => self::longEpisodeName()],
        ]], $src);
        $shortened = $this->runTask($src)->outputs[0]->path;
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $shortened, 'new_name' => self::longEpisodeName()],
        ]], $shortened);

        $outcome = $this->runTask($shortened);

        self::assertFalse($outcome->changed);
        self::assertSame('Already named ' . basename($shortened), $outcome->report?->summary);
    }

    /**
     * An undo restores the name exactly, so it is never fitted, and a name past the limit a file
     * name can hold is skipped with the name and its length, the file keeping the name it has.
     */
    public function testAnUndoIsNeverFitted(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 7, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => self::longEpisodeName()],
        ]], $src);

        $result = $this->task()->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringStartsWith('Skipped: The name ' . self::longEpisodeName() . ' is ', $result->getMessage());
        self::assertFileExists($src);
    }

    /** Completion announces the name the file was written under, which the plan alone cannot give. */
    public function testCompletionAnnouncesTheShortenedPath(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'ask_connections_to_rescan' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => self::longEpisodeName()],
        ]], $src);
        /** @var list<array{kind: string, oldPath: string, newPath: string}> $announced */
        $announced = [];
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->willReturnCallback(
            static function (array $changes) use (&$announced): void {
                $announced = $changes;
            },
        );
        $task = $this->task($broadcaster);
        $written = $this->runTaskWith($task, $src)->outputs[0]->path;

        $task->afterRun();

        self::assertSame([['kind' => 'file', 'oldPath' => $src, 'newPath' => $written]], $announced);
    }

    /** A numbered name is fitted too, and its file report names the numbered name it came from. */
    public function testANumberedNameIsFitted(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => self::longEpisodeName()],
        ]], $src);
        $taken = $this->dryRunName($src);
        $this->makeFile($taken);
        $this->seed(['version' => 1, 'mode' => 'explicit', 'number_conflicts' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => self::longEpisodeName()],
        ]], $src);

        $outcome = $this->runTask($src);

        $written = basename($outcome->outputs[0]->path);
        self::assertNotSame($taken, $written);
        self::assertLessThanOrEqual(255, strlen($written));
        self::assertFileExists($this->tmp . '/' . $taken);
        self::assertFileExists($this->tmp . '/' . $written);
    }

    /**
     * A name with no tokens after its title is cut at the end of the title, in front of the
     * number, so the numbered name keeps its number and the file is renamed.
     */
    public function testANumberedNameThatIsShortenedKeepsItsNumber(): void
    {
        $long = 'Show - S01E01 - ' . trim(str_repeat('Long Title ', 24)) . '.mkv';
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => $long],
        ]], $src);
        $taken = $this->dryRunName($src);
        $this->makeFile($taken);
        $this->seed(['version' => 1, 'mode' => 'explicit', 'number_conflicts' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => $long],
        ]], $src);

        $outcome = $this->runTask($src);

        self::assertTrue($outcome->changed);
        $names = $this->names();
        self::assertCount(2, $names);
        self::assertContains($taken, $names);
        $numbered = array_values(array_diff($names, [$taken]))[0];
        self::assertStringStartsWith('Show - S01E01 - Long Title', $numbered);
        self::assertStringEndsWith('....1.mkv', $numbered);
        self::assertLessThanOrEqual(strlen($taken), strlen($numbered), 'the numbered name is no longer than the name without a number');
    }

    /**
     * A name whose title is already as short as it may be has nothing left to cut, so its
     * numbered name cannot fit and the file is skipped with the limit.
     */
    public function testANumberedNameThatCannotBeShortenedSkipsTheFile(): void
    {
        // 245 bytes is the longest name a video takes, because ten more are kept for `.en.forced.srt`.
        $fixed = 'Show - S01E01 - Title [].mkv';
        $full = 'Show - S01E01 - Title [' . str_repeat('x', 245 - strlen($fixed)) . '].mkv';
        self::assertSame(245, strlen($full));
        $src = $this->makeFile('old.mkv');
        $this->makeFile($full);
        $this->seed(['version' => 1, 'mode' => 'explicit', 'number_conflicts' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => $full],
        ]], $src);

        $message = $this->skipMessage($this->task(), $src);

        self::assertStringContainsString('cannot be written', $message);
        self::assertStringContainsString('cannot fit', $message);
        self::assertSame([$full, 'old.mkv'], $this->names());
    }

    /** The name a dry run of the seeded plan would give `$src`. */
    private function dryRunName(string $src): string
    {
        $this->dryRun = true;
        $name = (string) ($this->runTask($src)->report?->details[0]->items[0]['text'] ?? '');
        $this->dryRun = false;

        return $name;
    }

    public function testExplicitRenameDeclaresMoveOutput(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'new.mkv'],
        ]], $src);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->changed);
        self::assertFalse($outcome->needsUpdate);
        self::assertSame(OutputKind::Move, $outcome->outputs[0]->kind);
        self::assertFileDoesNotExist($src);
        self::assertFileExists($this->tmp . '/' . 'new.mkv');
        self::assertSame('Renamed to the entered name', $outcome->report?->summary);
        self::assertSame([], $outcome->report->details, 'a real run leaves the new name to the diff');
    }

    /** A file whose share path passes MAX_PATH is renamed, because each check opens the device spelling. */
    #[Group('long-share-path')]
    public function testAFileOnALongSharePathIsRenamed(): void
    {
        $long = self::longFolderName('r') . '/' . self::longFolderName('n');
        $this->requireLongShareSpelling($this->tmp);
        $local = $this->tmp . '/' . $long;
        $this->tmp = $this->longShareFolder($this->tmp, $long);
        file_put_contents($local . '/old.mkv', 'content');
        $src = $this->tmp . '/old.mkv';
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'new.mkv'],
        ]], $src);

        $outcome = $this->runTaskWith($this->task(transfer: FileTransferFactory::measuringDevices()), $src);

        self::assertTrue($outcome->changed);
        self::assertSame(['content', false], [(string) file_get_contents($local . '/new.mkv'), is_file($local . '/old.mkv')]);
    }

    /** A dry run renames nothing, so its report carries the name a real run would give. */
    public function testADryRunReportsTheNameARealRunWouldGive(): void
    {
        $this->dryRun = true;
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'new.mkv'],
        ]], $src);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertSame([], $outcome->outputs);
        self::assertFileExists($src);
        self::assertSame('Would rename to the entered name', $outcome->report?->summary);
        self::assertSame('New name', $outcome->report->details[0]->label);
        self::assertSame([['text' => 'new.mkv', 'title' => '']], $outcome->report->details[0]->items);
    }

    public function testRulesRenameRecomputesName(): void
    {
        $src = $this->makeFile('a.mkv');
        $this->seed(['version' => 1, 'mode' => 'rules', 'rules' => ['prefix' => 'X-'], 'entries' => [
            ['media_file_id' => 1, 'path' => $src],
        ]], $src);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->changed);
        self::assertFileExists($this->tmp . '/' . 'X-a.mkv');
        self::assertSame('Renamed by rename rules', $outcome->report?->summary);
        self::assertSame('Rules', $outcome->report->details[0]->label);
        self::assertSame([['text' => 'Prefix', 'title' => 'Adds "X-" before the name']], $outcome->report->details[0]->items);
    }

    /** @return array<string, array{array<int|string, mixed>}> */
    public static function editVectors(): array
    {
        $json = file_get_contents(dirname(__DIR__, 4) . '/Fixtures/rename-edit-vectors.json');
        self::assertIsString($json);
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['cases']);
        $vectors = [];
        foreach ($data['cases'] as $case) {
            self::assertIsArray($case);
            self::assertIsString($case['label']);
            $vectors[$case['label']] = [$case];
        }
        return $vectors;
    }

    /** @param array<int|string, mixed> $case */
    #[DataProvider('editVectors')]
    public function testEditModeReplaysSharedVector(array $case): void
    {
        self::assertIsArray($case['edits']);
        self::assertIsString($case['name']);
        self::assertIsString($case['expected']);
        if ($case['edits']['items'] === []) {
            $result = RenamePlan::fromArray(['version' => 1, 'mode' => 'edit', 'entries' => [['media_file_id' => 1, 'path' => '/old.mkv']], 'edits' => $case['edits']]);
            self::assertTrue($result->isFailure());
            return;
        }
        $src = $this->makeFile($case['name']);
        $this->seed(['version' => 1, 'mode' => 'edit', 'preserve_subtitle_tags' => $case['preserve'],
            'entries' => [['media_file_id' => 1, 'path' => $src]], 'edits' => $case['edits']], $src);
        $outcome = $this->runTask($src);
        if ($case['empty']) {
            self::assertTrue($outcome->isSkipped());
            self::assertFileExists($src);
            return;
        }
        if (strlen($case['expected']) > 255) {
            self::assertTrue($outcome->changed);
            self::assertLessThanOrEqual(255, strlen(basename($outcome->outputs[0]->path)));
            self::assertFileExists($outcome->outputs[0]->path);
            return;
        }
        self::assertFileExists($this->tmp . '/' . $case['expected']);
        self::assertSame($case['expected'] !== $case['name'], $outcome->changed);
    }

    /** An edit that does not fit one file is named in that file's report, and the rest apply. */
    public function testAnEditThatDoesNotFitIsReportedAndTheOthersApply(): void
    {
        $src = $this->makeFile('short.mkv');
        $this->seed(['version' => 1, 'mode' => 'edit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src],
        ], 'edits' => ['items' => [
            ['anchor' => 'start', 'offset' => 0, 'remove' => 40, 'insert' => ''],
            ['anchor' => 'start', 'offset' => 0, 'remove' => 0, 'insert' => 'A '],
        ]]], $src);

        $outcome = $this->runTask($src);

        self::assertFileExists($this->tmp . '/A short.mkv');
        $details = $outcome->report->details ?? [];
        self::assertSame('Skipped edits', $details[0]->label ?? null);
        self::assertSame([['text' => 'Edit 1', 'title' => '']], $details[0]->items);
    }

    /** A case edit replays on the current name with part A's title case, and Undo renames it back. */
    public function testACaseEditReplaysOnTheCurrentName(): void
    {
        $src = $this->makeFile('the expanse s02e05.mkv');
        $this->seed(['version' => 1, 'mode' => 'edit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src],
        ], 'edits' => ['items' => [
            ['anchor' => 'start', 'offset' => 0, 'remove' => 18, 'insert' => '', 'case' => 'title'],
        ]]], $src);

        self::assertTrue($this->runTask($src)->changed);
        self::assertContains('The Expanse S02E05.mkv', scandir($this->tmp) ?: []);

        $renamed = $this->tmp . '/The Expanse S02E05.mkv';
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'entries' => [
            ['media_file_id' => 1, 'path' => $renamed, 'new_name' => 'the expanse s02e05.mkv'],
        ]], $renamed);
        self::assertTrue($this->runTask($renamed)->changed, 'Undo renames the file back');
        self::assertContains('the expanse s02e05.mkv', scandir($this->tmp) ?: []);
    }

    /** One edit that does not fit is logged in the singular, as the preview's "Edit 1 skipped" is. */
    public function testOneEditThatDoesNotFitIsLoggedInTheSingular(): void
    {
        $src = $this->makeFile('short.mkv');
        $this->seed(['version' => 1, 'mode' => 'edit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src],
        ], 'edits' => ['items' => [
            ['anchor' => 'start', 'offset' => 0, 'remove' => 40, 'insert' => ''],
            ['anchor' => 'start', 'offset' => 0, 'remove' => 0, 'insert' => 'A '],
        ]]], $src);
        $logger = new SpyLogger();

        $this->runTaskWith($this->task(logger: $logger), $src);

        self::assertContains('Edit 1 does not fit ' . $src . ', and the others apply.', $this->verboseLines($logger));
    }

    /** Two edits that do not fit are logged in the plural. */
    public function testTwoEditsThatDoNotFitAreLoggedInThePlural(): void
    {
        $src = $this->makeFile('short.mkv');
        $this->seed(['version' => 1, 'mode' => 'edit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src],
        ], 'edits' => ['items' => [
            ['anchor' => 'start', 'offset' => 0, 'remove' => 40, 'insert' => ''],
            ['anchor' => 'start', 'offset' => 30, 'remove' => 0, 'insert' => 'x'],
            ['anchor' => 'start', 'offset' => 0, 'remove' => 0, 'insert' => 'A '],
        ]]], $src);
        $logger = new SpyLogger();

        $this->runTaskWith($this->task(logger: $logger), $src);

        self::assertContains('Edits 1, 2 do not fit ' . $src . ', and the others apply.', $this->verboseLines($logger));
    }

    /** Renames and refusals retain their report without moving a failure's path into its summary. */
    #[DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $case): void
    {
        $source = $this->makeFile('old.mkv');
        $name = $case === 'same' ? 'old.mkv' : 'new.mkv';
        if ($case !== 'unplanned') {
            $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
                ['media_file_id' => 1, 'path' => $source, 'new_name' => $name],
            ]], $source);
        }
        if ($case === 'missing') {
            unlink($source);
        }
        if ($case === 'occupied') {
            $this->makeFile('new.mkv');
        }
        $this->dryRun = $case === 'dry';
        $result = $this->task(transfer: $case === 'failure' ? FileTransferFactory::crossDevice() : null)->processItem($this->taskRunFile($source));
        if ($case === 'failure') {
            self::assertTrue($result->isFailure());
            self::assertSame('Could not rename the file', \App\Tasks\Batch\Results\FileReport::failure($result)->summary);
            self::assertFileExists($source);
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        $skip = in_array($case, ['unplanned', 'missing', 'occupied'], true);
        self::assertSame($skip ? \App\Tasks\Batch\Results\ItemResolution::Skipped : \App\Tasks\Batch\Results\ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($case === 'changed', $outcome->changed);
        self::assertSame($case === 'dry', $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertSame(match ($case) {
            'same' => 'Already named old.mkv',
            'dry' => 'Would rename to the entered name',
            'unplanned' => 'No plan entry for this file',
            'missing' => 'Source file is missing on disk',
            'occupied' => 'A file with that name already exists',
            default => 'Renamed to the entered name',
        }, $outcome->report?->summary);
        if ($case === 'dry') {
            self::assertSame('New name', $outcome->report->details[0]->label);
            self::assertSame(\App\Tasks\Batch\Results\FileReportTagTone::Changed, $outcome->report->details[0]->tone);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportCases(): iterable
    {
        foreach (['changed', 'same', 'dry', 'unplanned', 'missing', 'occupied', 'failure'] as $case) {
            yield $case => [$case];
        }
    }

    /** @return list<string> */
    private function verboseLines(SpyLogger $logger): array
    {
        $lines = [];
        foreach ($logger->entries as $entry) {
            if ($entry['level'] === LogLevel::Verbose && is_string($entry['message'])) {
                $lines[] = $entry['message'];
            }
        }

        return $lines;
    }

    /** A name whose edits remove everything before the first dot skips the file, as one left with no name. */
    public function testEditsThatLeaveALeadingDotSkipTheFile(): void
    {
        $src = $this->makeFile('Film.Name.mkv');
        $this->seed(['version' => 1, 'mode' => 'edit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src],
        ], 'edits' => ['items' => [['anchor' => 'start', 'offset' => 0, 'remove' => 4, 'insert' => '']]]], $src);

        $outcome = $this->runTask($src);

        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($src);
        self::assertFileDoesNotExist($this->tmp . '/.Name.mkv');
    }

    /** Edits that empty the editable part skip the file rather than renaming it to its extension. */
    public function testEditsThatEmptyTheNameSkipTheFile(): void
    {
        $src = $this->makeFile('abc.mkv');
        $this->seed(['version' => 1, 'mode' => 'edit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src],
        ], 'edits' => ['items' => [['anchor' => 'start', 'offset' => 0, 'remove' => 3, 'insert' => '']]]], $src);

        $outcome = $this->runTask($src);

        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($src);
    }

    /** A rule whose result holds a folder separator would move the file into another folder, so the file keeps its name. */
    public function testARuleThatPutsASeparatorInTheNameSkipsTheFile(): void
    {
        $src = $this->makeFile('Show E01.mkv');
        $this->seed(['version' => 1, 'mode' => 'rules', 'rules' => ['find' => ' ', 'replace_with' => '/'], 'entries' => [
            ['media_file_id' => 1, 'path' => $src],
        ]], $src);
        $logger = new SpyLogger();

        $outcome = $this->runTaskWith($this->task(logger: $logger), $src);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The rename would produce an invalid filename', $outcome->report?->summary);
        self::assertSame(['Invalid computed name for ' . PathNormalizer::forDisplay($src) . ': Show/E01.mkv'], $logger->messagesAt(LogLevel::Warning));
        self::assertSame(['Show E01.mkv'], $this->names());
    }

    /** A run of a plan that is no rename plan has nothing to put in order, so it takes the files as they come. */
    public function testFilesOfAPlanThatIsNoRenamePlanKeepTheirOrder(): void
    {
        $this->registry->initialize(new \stdClass(), ['b' => new \stdClass(), 'a' => new \stdClass()]);
        $task = $this->task();

        self::assertSame($this->registry->resolvedPaths(), $task->provideFiles(new \App\Tasks\Batch\Progress\NullBatchProgressListener(), null));
        self::assertSame(['b', 'a'], $task->orderFreedFirst(['b', 'a']));
    }

    public function testSameNameIsCompletedNoOp(): void
    {
        $src = $this->makeFile('same.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'same.mkv'],
        ]], $src);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->isEvaluated());
        self::assertFalse($outcome->hasEffect());
    }

    public function testCollisionSkipsLoudly(): void
    {
        $src = $this->makeFile('old.mkv');
        file_put_contents($this->tmp . '/' . 'taken.mkv', 'other');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'taken.mkv'],
        ]], $src);

        $logger = new SpyLogger();
        $outcome = $this->runTaskWith($this->task(logger: $logger), $src);
        $this->assertNormalLog($logger, 'The target name is already in use, so the file is skipped.');
        self::assertContains('Target: ' . PathNormalizer::forDisplay($this->tmp . '/taken.mkv'), $logger->messagesAt(LogLevel::Debug));
        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($src); // not renamed over the collision
        self::assertSame('other', file_get_contents($this->tmp . '/' . 'taken.mkv'));
    }

    /** A name another file of the plan gives up is renamed into once that file has moved. */
    public function testAShiftRenamesEachFileAfterTheOneThatHoldsItsNewName(): void
    {
        $paths = [];
        foreach ([1, 2, 3] as $number) {
            $paths[$number] = $this->tmp . '/E0' . $number . '.mkv';
            file_put_contents($paths[$number], 'episode ' . $number);
        }
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $paths[1], 'new_name' => 'E02.mkv'],
            ['media_file_id' => 2, 'path' => $paths[2], 'new_name' => 'E03.mkv'],
            ['media_file_id' => 3, 'path' => $paths[3], 'new_name' => 'E04.mkv'],
        ]], $paths[1]);
        $task = $this->task();

        $order = $task->provideFiles(new \App\Tasks\Batch\Progress\NullBatchProgressListener(), null);
        self::assertSame([$paths[3], $paths[2], $paths[1]], $order);
        foreach ($order as $path) {
            self::assertTrue($this->runTaskWith($task, $path)->changed);
        }

        self::assertFileDoesNotExist($paths[1]);
        foreach ([2, 3, 4] as $number) {
            self::assertSame('episode ' . ($number - 1), file_get_contents($this->tmp . '/E0' . $number . '.mkv'));
        }
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function trades(): iterable
    {
        $ring = static fn(int ...$numbers): array => array_combine(
            array_map(static fn(int $number): string => 'E0' . $number . '.mkv', $numbers),
            array_map(static fn(int $number): string => 'E0' . $number . '.mkv', [...array_slice($numbers, 1), $numbers[0]]),
        );
        yield 'two files' => [$ring(1, 2)];
        yield 'a ring of three' => [$ring(1, 2, 3)];
        yield 'a ring of five' => [$ring(1, 2, 3, 4, 5)];
        yield 'two rings' => [$ring(1, 2) + $ring(3, 4, 5)];
        yield 'a ring beside files that follow each other' => [['E05.mkv' => 'E06.mkv', 'E06.mkv' => 'E07.mkv'] + $ring(1, 2)];
        yield 'files of two extensions' => [['E01.mkv' => 'E02.mkv', 'E02.mp4' => 'E01.mp4']];
        yield 'two versions of two episodes' => [$ring(1, 2) + ['E01.mp4' => 'E02.mp4', 'E02.mp4' => 'E01.mp4']];
        yield 'a file that follows one of the ring' => [['E03.srt' => 'E04.srt'] + $ring(1, 2)];
    }

    /**
     * Files that get each other's names each have their new one, with the subtitles, pictures, and folders
     * beside it, whichever files the plan holds beside them.
     *
     * @param array<string, string> $names
     */
    #[DataProvider('trades')]
    public function testFilesThatTradeNamesGetThem(array $names): void
    {
        $stems = [];
        foreach ($names as $from => $to) {
            file_put_contents($this->tmp . '/' . $from, $from);
            $stems[SidecarFiles::stem($from)] = SidecarFiles::stem($to);
        }
        foreach ($stems as $from => $to) {
            file_put_contents($this->tmp . '/' . $from . '.en.srt', 'subtitle of ' . $from);
            file_put_contents($this->tmp . '/' . $from . '-thumb.jpg', 'picture of ' . $from);
        }
        $withFolders = !in_array('E01.mp4', array_keys($names), true);
        foreach ($withFolders ? ['E01', 'E02'] : [] as $from) {
            mkdir($this->tmp . '/Subs/' . $from, 0o777, true);
            file_put_contents($this->tmp . '/Subs/' . $from . '/en.srt', 'other subtitle of ' . $from);
            mkdir($this->tmp . '/' . $from . '.trickplay');
            file_put_contents($this->tmp . '/' . $from . '.trickplay/1.jpg', 'pictures of ' . $from);
        }
        $task = $this->task();
        $batch = $this->tradeBatch($task, $names);

        $task->processBatch($batch);
        $task->afterRun();

        foreach ($batch->getTaskRunFiles() as $file) {
            self::assertTrue($batch->getOutcome($file)?->changed, basename($file->getRealPath()) . ': ' . $batch->getOutcome($file)?->report?->summary);
            self::assertContains($names[basename($file->getRealPath())], self::outputNames($batch->getOutcome($file)));
        }
        foreach ($names as $from => $to) {
            self::assertSame($from, file_get_contents($this->tmp . '/' . $to));
        }
        foreach ($stems as $from => $to) {
            if ($from === 'E03' && !isset($names['E03.mkv'])) {
                continue;
            }
            self::assertSame('subtitle of ' . $from, file_get_contents($this->tmp . '/' . $to . '.en.srt'));
            self::assertSame('picture of ' . $from, file_get_contents($this->tmp . '/' . $to . '-thumb.jpg'));
        }
        foreach ($withFolders ? ['E01' => $stems['E01'], 'E02' => $stems['E02']] : [] as $from => $to) {
            self::assertSame('other subtitle of ' . $from, file_get_contents($this->tmp . '/Subs/' . $to . '/en.srt'));
            self::assertSame('pictures of ' . $from, file_get_contents($this->tmp . '/' . $to . '.trickplay/1.jpg'));
        }
        self::assertSame(0, $this->trades?->count());
    }

    /** @return iterable<string, array{array<string, mixed>, RenamedFilePlace}> */
    public static function plansAndPlaces(): iterable
    {
        yield 'a typed name' => [['mode' => 'explicit'], RenamedFilePlace::Named];
        yield 'an undo of a typed name' => [['mode' => 'explicit', 'undo_of' => 4], RenamedFilePlace::Named];
        yield 'an undo of a name a template made' => [['mode' => 'explicit', 'undo_of' => 4, 'keeps_episodes' => true], RenamedFilePlace::Held];
        yield 'rules' => [['mode' => 'rules', 'rules' => ['find' => 'a', 'replace_with' => 'b']], RenamedFilePlace::Named];
        yield 'a template' => [['mode' => 'template'], RenamedFilePlace::Held];
    }

    /**
     * A template names a file after the episode Sonarr has it on, so the file stays on it, and any other name
     * numbers the episode itself.
     *
     * @param array<string, mixed> $plan
     */
    #[DataProvider('plansAndPlaces')]
    public function testWhatTheMediaManagerRecordsForAFileIsKeptBeforeItsRename(array $plan, RenamedFilePlace $place): void
    {
        $src = $this->makeFile('a.mkv');

        $this->assertRecordsAreKeptBeforeTheRename([$src => $this->tmp . '/b.mkv'], $place, function () use ($plan, $src): Result {
            if ($plan['mode'] === 'template') {
                $this->contexts = [1 => TemplateContext::fromArray(['movietitle' => 'b'])];
                $this->seedTemplate('{Movie Title}', $src);
            } else {
                $this->seed(['version' => 1, 'entries' => [['media_file_id' => 1, 'path' => $src] + ($plan['mode'] === 'explicit' ? ['new_name' => 'b.mkv'] : [])]] + $plan, $src);
            }

            return $this->task()->processItem($this->taskRunFile($src));
        });
    }

    /** The files of a ring are written down together, because each name keeps the record of the file that had it. */
    public function testWhatTheMediaManagerRecordsForFilesThatTradeNamesIsKeptTogether(): void
    {
        $names = ['E01.mkv' => 'E02.mkv', 'E02.mkv' => 'E01.mkv'];
        foreach (array_keys($names) as $name) {
            file_put_contents($this->tmp . '/' . $name, $name);
        }
        $moves = [$this->tmp . '/E01.mkv' => $this->tmp . '/E02.mkv', $this->tmp . '/E02.mkv' => $this->tmp . '/E01.mkv'];

        $this->assertRecordsAreKeptBeforeTheRename($moves, RenamedFilePlace::Named, function () use ($names): void {
            $task = $this->task();
            $task->processBatch($this->tradeBatch($task, $names));
        });
        self::assertCount(1, $this->fileRecords->landed ?? []);
    }

    /** Subtitles the plan renames itself go in the same step as their videos, and each keeps a row of its own. */
    public function testSubtitlesOfThePlanGoWithTheVideosThatTradeNames(): void
    {
        $names = ['E01.en.srt' => 'E02.en.srt', 'E01.mkv' => 'E02.mkv', 'E02.en.srt' => 'E01.en.srt', 'E02.fr.srt' => 'E01.french.srt', 'E02.mkv' => 'E01.mkv'];
        foreach (array_keys($names) as $name) {
            file_put_contents($this->tmp . '/' . $name, $name);
        }
        $task = $this->task();
        $batch = $this->tradeBatch($task, $names, ['preserve_subtitle_tags' => false]);
        self::assertCount(1, $task->filesKeptTogether());
        self::assertCount(5, $task->filesKeptTogether()[0]);

        // The first item alone has them all trade, so no stop leaves a subtitle beside the other video.
        self::assertTrue($task->processItem($batch->getTaskRunFiles()[0])->getValue()->changed);

        foreach ($names as $from => $to) {
            self::assertSame($from, file_get_contents($this->tmp . '/' . $to));
        }
        foreach ($batch->getTaskRunFiles() as $file) {
            self::assertSame([$names[basename($file->getRealPath())]], self::outputNames($task->processItem($file)->getValue()));
        }
    }

    /** A plan that leaves subtitles where they are has only the videos trade names. */
    public function testATradeWithoutRenameSidecarsLeavesTheSubtitles(): void
    {
        $names = ['E01.mkv' => 'E02.mkv', 'E02.mkv' => 'E01.mkv'];
        foreach ([...array_keys($names), 'E01.en.srt'] as $name) {
            file_put_contents($this->tmp . '/' . $name, $name);
        }
        $task = $this->task();
        $task->processBatch($this->tradeBatch($task, $names, ['rename_sidecars' => false]));

        self::assertSame(['E02.mkv', 'E01.en.srt', 'E01.mkv'], array_map(fn(string $name): string => (string) file_get_contents($this->tmp . '/' . $name), ['E01.mkv', 'E01.en.srt', 'E02.mkv']));
    }

    /** Where a third file has the name of a subtitle, every file keeps its name and says which one stopped it. */
    public function testASubtitleNameThatIsTakenStopsEveryFileOfTheRing(): void
    {
        $names = ['E01.mkv' => 'E02.mkv', 'E02.mkv' => 'E01.mkv'];
        foreach ([...array_keys($names), 'E01.en.srt'] as $name) {
            file_put_contents($this->tmp . '/' . $name, $name);
        }
        // A folder is no sidecar, so nothing takes it away.
        mkdir($this->tmp . '/E02.en.srt');
        $task = $this->task();
        $batch = $this->tradeBatch($task, $names);

        $task->processBatch($batch);

        $reports = $this->reports($batch);
        self::assertSame('The sidecar name E02.en.srt is taken', $reports['E01.mkv'][0]);
        self::assertSame(['It would trade file names with E01.mkv, which cannot be renamed', 'The sidecar name E02.en.srt is taken'], $reports['E02.mkv']);
        self::assertSame('E01.mkv', file_get_contents($this->tmp . '/E01.mkv'));
    }

    /** A name that does not fit stops the ring, and the reason says which file and why. */
    public function testANameThatIsTooLongStopsEveryFileOfTheRing(): void
    {
        $this->longNamesSetting = 'refuse';
        $long = str_repeat('a', 248);
        $names = ['E01.mkv' => $long . '.mkv', $long . '.mkv' => 'E01.mkv'];
        foreach ([...array_keys($names), 'E01.en.forced.srt'] as $name) {
            file_put_contents($this->tmp . '/' . $name, 'content');
        }
        $task = $this->task();
        $batch = $this->tradeBatch($task, $names);

        $task->processBatch($batch);

        $reports = $this->reports($batch);
        self::assertSame('The new name is too long', $reports['E01.mkv'][0]);
        self::assertSame('It would trade file names with E01.mkv, which cannot be renamed', $reports[$long . '.mkv'][0]);
        self::assertStringStartsWith('The new name is too long. ', $reports[$long . '.mkv'][1]);
    }

    /** @return iterable<string, array{\Closure(BatchContext, string): void, string}> */
    public static function membersThatStay(): iterable
    {
        yield 'a filter leaves it out of the run' => [static function (BatchContext $batch, string $path): void {
            $batch->setTaskRunFiles(array_values(array_filter($batch->getTaskRunFiles(), static fn(TaskRunFile $file): bool => $file->getRealPath() !== $path)));
            $batch->setLeftOut([$path => 'Left out by the filter']);
        }, 'Left out by the filter'];
        yield 'the run does not reach it' => [static function (BatchContext $batch, string $path): void {
            $batch->setTaskRunFiles(array_values(array_filter($batch->getTaskRunFiles(), static fn(TaskRunFile $file): bool => $file->getRealPath() !== $path)));
        }, 'This run does not rename it.'];
        yield 'its library is read only' => [static function (BatchContext $batch, string $path): void {
            $policy = self::createStub(\App\Core\Files\WritePolicy::class);
            $policy->method('placementVerdictFor')->willReturnCallback(static fn(string $asked): \App\Core\Files\WriteVerdict => $asked === $path
                ? \App\Core\Files\WriteVerdict::refused(\App\Core\Files\WriteRefusal::cases()[0], 'The library Shows is read only')
                : \App\Core\Files\WriteVerdict::allowed());
            $batch->setWritePolicy($policy);
        }, 'The library Shows is read only'];
        yield 'a safety policy protects it' => [static function (BatchContext $batch, string $path): void {
            $fixture = new \Tests\Support\TitleTagPolicyFixture();
            $fixture->protect($path);
            $batch->setTitleTagPolicies($fixture->service);
        }, 'Protected by the safety policy "Keep it"'];
    }

    /**
     * Where one file cannot move, no file of the ring does, and the others say which one stopped them.
     *
     * @param \Closure(BatchContext, string): void $hold
     */
    #[DataProvider('membersThatStay')]
    public function testAFileThatCannotMoveLeavesEveryFileOfTheRingItsName(\Closure $hold, string $why): void
    {
        $names = ['E01.mkv' => 'E02.mkv', 'E02.mkv' => 'E03.mkv', 'E03.mkv' => 'E01.mkv'];
        foreach (array_keys($names) as $name) {
            file_put_contents($this->tmp . '/' . $name, $name);
        }
        $task = $this->task();
        $batch = $this->tradeBatch($task, $names);
        $hold($batch, $this->tmp . '/E02.mkv');

        $task->processBatch($batch);

        $reports = $this->reports($batch);
        foreach (['E01.mkv', 'E03.mkv'] as $name) {
            self::assertSame(['It would trade file names with E02.mkv, which cannot be renamed', $why], $reports[$name]);
        }
        foreach (array_keys($names) as $name) {
            self::assertSame($name, file_get_contents($this->tmp . '/' . $name));
        }
    }

    /** A file another program has open defers every file of the ring, so a retry renames them all. */
    public function testAFileInUseDefersEveryFileOfTheRing(): void
    {
        $names = ['E01.mkv' => 'E02.mkv', 'E02.mkv' => 'E01.mkv'];
        foreach (array_keys($names) as $name) {
            file_put_contents($this->tmp . '/' . $name, $name);
        }
        $this->checksFileUse = true;
        $task = $this->task();
        $batch = $this->tradeBatch($task, $names);
        $probe = self::createStub(\App\Library\FileUse\FileUseProbe::class);
        $probe->method('probe')->willReturnCallback(static fn(string $path): \App\Library\FileUse\FileUseVerdict => basename($path) === 'E02.mkv'
            ? \App\Library\FileUse\FileUseVerdict::inUse('plex', 'playing in Plex')
            : \App\Library\FileUse\FileUseVerdict::free('plex'));
        $batch->setFileUseInspector(new \App\Library\FileUse\FileUseInspector([$probe]));

        $task->processBatch($batch);

        foreach ($batch->getTaskRunFiles() as $file) {
            self::assertTrue($batch->getOutcome($file)?->isDeferred());
        }
        self::assertSame('Deferred: it trades names with "E02.mkv": playing in Plex', $this->reports($batch)['E01.mkv'][0]);
        self::assertSame('E01.mkv', file_get_contents($this->tmp . '/E01.mkv'));
    }

    /** A dry run says what the run does with every file, and renames none. */
    public function testADryRunShowsTheTrade(): void
    {
        $names = ['E01.mkv' => 'E02.mkv', 'E02.mkv' => 'E01.mkv'];
        foreach ([...array_keys($names), 'E01.en.srt'] as $name) {
            file_put_contents($this->tmp . '/' . $name, $name);
        }
        $this->dryRun = true;
        $task = $this->task();
        $batch = $this->tradeBatch($task, $names);

        $task->processBatch($batch);

        foreach ($batch->getTaskRunFiles() as $file) {
            self::assertTrue($batch->getOutcome($file)?->wouldChange);
        }
        self::assertSame('Would rename to the entered name', $this->reports($batch)['E01.mkv'][0]);
        self::assertSame('E01.mkv', file_get_contents($this->tmp . '/E01.mkv'));
        self::assertSame(0, $this->trades?->count());
    }

    /** Auto Resolve Conflicting Names gives a number only where a name stays taken, so files that trade names get the names asked for. */
    public function testFilesThatTradeNamesGetNoNumber(): void
    {
        $names = ['E01.mkv' => 'E02.mkv', 'E02.mkv' => 'E01.mkv', 'E03.mkv' => 'E04.mkv'];
        foreach ([...array_keys($names), 'E04.mkv'] as $name) {
            file_put_contents($this->tmp . '/' . $name, $name);
        }
        $task = $this->task();

        $task->processBatch($this->tradeBatch($task, $names, ['number_conflicts' => true]));

        self::assertSame(['E02.mkv', 'E01.mkv', 'E04.mkv'], array_map(fn(string $name): string => (string) file_get_contents($this->tmp . '/' . $name), ['E01.mkv', 'E02.mkv', 'E04.mkv']));
        self::assertCount(4, $this->names());
    }

    /** Names that differ in letter case alone are one name on a disk that ignores case, so they trade too. */
    public function testNamesThatDifferInLetterCaseTrade(): void
    {
        file_put_contents($this->tmp . '/Show e01.mkv', 'one');
        file_put_contents($this->tmp . '/Show e02.mkv', 'two');
        if (!file_exists($this->tmp . '/SHOW E01.MKV')) {
            self::markTestSkipped('This folder tells letter case apart.');
        }
        $task = $this->task();

        $task->processBatch($this->tradeBatch($task, ['Show e01.mkv' => 'Show E02.mkv', 'Show e02.mkv' => 'Show E01.mkv']));

        self::assertSame(['Show E01.mkv', 'Show E02.mkv'], $this->names());
        self::assertSame(['two', 'one'], [file_get_contents($this->tmp . '/Show E01.mkv'), file_get_contents($this->tmp . '/Show E02.mkv')]);
    }

    /** Every file of a ring is settled the moment it has its name, so a run stopped right after owes the library nothing. */
    public function testATradeSettlesEveryFileOfTheRingAtOnce(): void
    {
        $names = ['E01.mkv' => 'E02.mkv', 'E02.mkv' => 'E01.mkv'];
        foreach (array_keys($names) as $name) {
            file_put_contents($this->tmp . '/' . $name, $name);
        }
        $task = $this->task();
        $batch = $this->tradeBatch($task, $names);
        $reconciled = [];
        $batch->setItemReconciler(function (array $items) use (&$reconciled, $batch): void {
            self::assertSame(1, $this->trades?->count(), 'The trade stays written down until the library lists the files.');
            $reconciled[] = array_map(static fn(TaskRunFile $file): bool => $batch->getOutcome($file)?->changed === true, $items);
        });

        $task->processBatch($batch);

        self::assertSame([[true, true]], $reconciled);
        self::assertSame(0, $this->trades?->count());
    }

    /** A trade the data folder cannot write down renames no file of the ring, and each file says why. */
    public function testATradeTheDatabaseCannotWriteDownRenamesNoFileOfTheRing(): void
    {
        $names = ['E01.mkv' => 'E02.mkv', 'E02.mkv' => 'E01.mkv'];
        foreach (array_keys($names) as $name) {
            file_put_contents($this->tmp . '/' . $name, $name);
        }
        $task = $this->task();
        $batch = $this->tradeBatch($task, $names);
        self::assertNotNull($this->trades);
        self::assertTrue($this->trades->db->exec("CREATE TEMP TRIGGER refuse_trade BEFORE INSERT ON scan_owed_work_items WHEN NEW.reason = 'name-trade' BEGIN SELECT RAISE(ABORT, 'the disk is full'); END"));

        $task->processBatch($batch);

        $reports = $this->reports($batch);
        self::assertSame('Could not rename the file', $reports['E01.mkv'][0]);
        self::assertSame('It would trade file names with E01.mkv, which cannot be renamed', $reports['E02.mkv'][0]);
        foreach (array_keys($names) as $name) {
            self::assertSame($name, file_get_contents($this->tmp . '/' . $name));
        }
        foreach ($batch->getTaskRunFiles() as $file) {
            self::assertFalse($batch->getOutcome($file)?->changed);
        }
        self::assertSame(0, $this->trades->count());
    }

    /** Where the first file of a ring cannot wait in the hidden folder, every file keeps its name and says it was not renamed. */
    public function testATradeWhoseFirstFileCannotWaitLeavesEveryFileItsName(): void
    {
        $names = ['E01.mkv' => 'E02.mkv', 'E02.mkv' => 'E01.mkv'];
        foreach (array_keys($names) as $name) {
            file_put_contents($this->tmp . '/' . $name, $name);
        }
        $task = $this->task(transfer: FileTransferFactory::refusingToRenameFrom($this->tmp . '/E01.mkv', $this->tmp . '/E02.mkv'));
        $batch = $this->tradeBatch($task, $names);

        $task->processBatch($batch);

        $reports = $this->reports($batch);
        foreach (array_keys($names) as $name) {
            self::assertSame('Could not rename the file', $reports[$name][0], $name);
            self::assertStringContainsString('being used by another process', implode(' ', $reports[$name]), $name);
            self::assertSame($name, file_get_contents($this->tmp . '/' . $name));
        }
        self::assertSame(0, $this->trades?->count());
    }

    /**
     * A share that goes away in the middle of a trade leaves it written down for Finish Stopped Renames, every file of
     * the ring says that it waits and why, and the next run gives every file its new name.
     */
    public function testATradeAShareLeftHalfDoneSaysSoOnEveryFile(): void
    {
        $names = ['E01.mkv' => 'E02.mkv', 'E02.mkv' => 'E01.mkv'];
        foreach (array_keys($names) as $name) {
            file_put_contents($this->tmp . '/' . $name, $name);
        }
        $task = $this->task(transfer: FileTransferFactory::failingAfterMoves(2, staysAway: true));
        $batch = $this->tradeBatch($task, $names);

        $task->processBatch($batch);

        $reports = $this->reports($batch);
        foreach (array_keys($names) as $name) {
            self::assertSame('A file that trades file names with this one waits for its file name', $reports[$name][0], $name);
            self::assertSame(PathNormalizer::forDisplay($this->tmp . '/E01.mkv') . ' could not be renamed now. another program has it open', $reports[$name][1] ?? '', $name);
        }
        foreach ($batch->getTaskRunFiles() as $file) {
            self::assertFalse($batch->getOutcome($file)?->changed);
        }
        $waiting = $this->trades?->repository->all()->getValue() ?? [];
        self::assertCount(1, $waiting, 'the trade stays written down for the next run');
        self::assertTrue($this->trades?->trades()->finish($waiting[0])->finished);
        self::assertSame(['E02.mkv', 'E01.mkv'], [file_get_contents($this->tmp . '/E01.mkv'), file_get_contents($this->tmp . '/E02.mkv')]);
    }

    /** A file of a ring that is gone from the disk takes no part, so the file that wanted its name is renamed alone. */
    public function testARingWhoseFileIsGoneRenamesTheRest(): void
    {
        file_put_contents($this->tmp . '/E01.mkv', 'E01.mkv');
        $task = $this->task();
        $batch = $this->tradeBatch($task, ['E01.mkv' => 'E02.mkv', 'E02.mkv' => 'E01.mkv']);

        $task->processBatch($batch);

        self::assertSame('E01.mkv', file_get_contents($this->tmp . '/E02.mkv'));
        self::assertFileDoesNotExist($this->tmp . '/E01.mkv');
        self::assertSame(0, $this->trades?->count());
    }

    /**
     * A batch of the plan's files in the order the run takes them.
     *
     * @param array<string, string> $names The new name of each file, by its name now.
     * @param array<string, mixed> $options
     */
    private function tradeBatch(RenameFiles $task, array $names, array $options = []): BatchContext
    {
        $entries = [];
        foreach (array_map(strval(...), array_keys($names)) as $index => $from) {
            $entries[] = ['media_file_id' => $index + 1, 'path' => $this->tmp . '/' . $from, 'new_name' => $names[$from]];
        }
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => $entries] + $options + ['rename_sidecars' => true], $entries[0]['path']);

        return new BatchContext(array_map($this->taskRunFile(...), $task->provideFiles(new \App\Tasks\Batch\Progress\NullBatchProgressListener(), null)));
    }

    /** @return array<string, list<string>> What each file of the batch reports, by its name. */
    private function reports(BatchContext $batch): array
    {
        $reports = [];
        foreach ($batch->getTaskRunFiles() as $file) {
            $report = $batch->getOutcome($file)?->report;
            self::assertNotNull($report);
            $reports[basename($file->getRealPath())] = [$report->summary, ...array_map(static fn(\App\Tasks\Batch\Results\FileReportDetail $detail): string => $detail->text, $report->details)];
        }

        return $reports;
    }

    /** @return list<string> */
    private static function outputNames(?ProcessOutcome $outcome): array
    {
        return array_values(array_map(static fn(\App\Tasks\Batch\Results\OutputFile $output): string => basename($output->path), $outcome->outputs ?? []));
    }

    public function testNumberedCollisionUsesTheFirstFreeSuffixBeforeTheExtension(): void
    {
        $src = $this->makeFile('old.mkv');
        $taken = $this->makeFile('taken.mkv');
        $takenOne = $this->makeFile('taken.1.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'number_conflicts' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'taken.mkv'],
        ]], $src);

        $outcome = $this->runTask($src);

        self::assertTrue($outcome->changed);
        self::assertSame($this->tmp . '/' . 'taken.2.mkv', $outcome->outputs[0]->path);
        self::assertFileDoesNotExist($src);
        self::assertSame('content', file_get_contents($taken));
        self::assertSame('content', file_get_contents($takenOne));
    }

    public function testNumberedBatchReportsTheActualDestinationsAfterRun(): void
    {
        $first = $this->makeFile('first.mkv');
        $second = $this->makeFile('second.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'number_conflicts' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $first, 'new_name' => 'shared.mkv'],
            ['media_file_id' => 2, 'path' => $second, 'new_name' => 'shared.mkv'],
        ]], $first);
        $broadcaster = self::createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->with([
            ['kind' => 'file', 'oldPath' => $first, 'newPath' => $this->tmp . '/' . 'shared.mkv'],
            ['kind' => 'file', 'oldPath' => $second, 'newPath' => $this->tmp . '/' . 'shared.1.mkv'],
        ], false);
        $task = $this->task($broadcaster);

        self::assertTrue($this->runTaskWith($task, $first)->changed);
        self::assertTrue($this->runTaskWith($task, $second)->changed);
        $task->afterRun();

        self::assertFileExists($this->tmp . '/' . 'shared.mkv');
        self::assertFileExists($this->tmp . '/' . 'shared.1.mkv');
    }

    public function testSubtitleConflictSkipsOccupiedNumbersBeforeTags(): void
    {
        $src = $this->makeFile('old.en.forced.srt');
        $this->makeFile('taken.en.forced.srt');
        $this->makeFile('taken.1.en.forced.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'number_conflicts' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'taken.srt'],
        ]], $src);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->changed);
        self::assertSame($this->tmp . '/' . 'taken.2.en.forced.srt', $outcome->outputs[0]->path);
    }

    public function testSubtitleRulesPreserveTagsByDefault(): void
    {
        $src = $this->makeFile('old.pt-BR.forced.srt');
        $this->seed(['version' => 1, 'mode' => 'rules', 'rules' => ['suffix' => '.1'], 'entries' => [
            ['media_file_id' => 1, 'path' => $src],
        ]], $src);
        self::assertSame($this->tmp . '/' . 'old.1.pt-BR.forced.srt', $this->runTask($src)->outputs[0]->path);
    }

    public function testSubtitleTemplateKeepsOriginalTags(): void
    {
        $src = $this->makeFile('old.en.sdh.srt');
        $this->contexts = [1 => TemplateContext::fromArray(['movietitle' => 'New Movie'])];
        $this->seedTemplate('{Movie Title}', $src);
        self::assertSame($this->tmp . '/' . 'New Movie.en.sdh.srt', $this->runTask($src)->outputs[0]->path);
    }

    public function testSubtitleTagsCanBeEditedWhenPreservationIsDisabled(): void
    {
        $src = $this->makeFile('old.en.srt');
        $this->seed(['version' => 1, 'mode' => 'rules', 'preserve_subtitle_tags' => false,
            'rules' => ['find' => '.en', 'replace_with' => '.pt'], 'entries' => [
                ['media_file_id' => 1, 'path' => $src],
            ]], $src);
        self::assertSame($this->tmp . '/' . 'old.pt.srt', $this->runTask($src)->outputs[0]->path);
    }

    public function testSkipsWhenNoPlanEntry(): void
    {
        $src = $this->makeFile('old.mkv');
        $result = $this->task()->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->isSkipped());
        self::assertSame('No plan entry for this file', $result->getValue()->report?->summary);
        self::assertSame('Skipped: No plan entry for this file.', $result->getMessage());
        self::assertSame(\App\Core\Models\LogLevel::Info, $result->getLogLevel());
        self::assertSame('RenameFiles', $result->getCategory());
    }

    // Template mode

    public function testTemplateRendersTheStemAndKeepsTheExtension(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->contexts = [1 => TemplateContext::fromArray([
            'seriestitle' => 'The Series Title',
            'season'      => 1,
            'episode'     => 2,
        ], MediaKind::Series)];
        $this->seedTemplate('{Series Title} - S{season:00}E{episode:00}', $src);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->changed);
        self::assertFileExists($this->tmp . '/' . 'The Series Title - S01E02.mkv');
        self::assertSame('Renamed from a template', $outcome->report?->summary);
        self::assertCount(1, $outcome->report->details);
        self::assertSame('Template', $outcome->report->details[0]->label);
        self::assertSame('{Series Title} - S{season:00}E{episode:00}', $outcome->report->details[0]->items[0]['text']);
    }

    /**
     * A run reads the values of all its files at its first one, and a sync with Sonarr can put a later file on
     * another episode while the run works or waits for the file. Its name is made from the episode it is on then.
     */
    public function testATemplateNameIsMadeFromTheEpisodeTheFileIsOnRightBeforeItsRename(): void
    {
        $src = $this->makeFile('old.mkv');
        $on = fn(int $episode): array => [1 => TemplateContext::fromArray(['seriestitle' => 'The Series Title', 'season' => 1, 'episode' => $episode], MediaKind::Series)];
        $this->contexts = $on(2);
        $this->seedTemplate('{Series Title} - S{season:00}E{episode:00}', $src);
        $claims = 0;

        $result = $this->task()->processPlanItem(new TaskRunFile($src), function () use ($on, &$claims): Result {
            $claims++;
            $this->contexts = $on(3);

            return Result::success('claimed');
        }, null);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($this->tmp . '/The Series Title - S01E03.mkv');
        self::assertFileDoesNotExist($this->tmp . '/The Series Title - S01E02.mkv');
        self::assertSame(1, $claims);
    }

    public function testTemplateAppliesTheThenRowRulesToTheRenderedName(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->contexts = [1 => TemplateContext::fromArray(['seriestitle' => 'The Series Title'])];
        $this->seedTemplate('{Series Title}', $src, ['find' => ' ', 'replace_with' => '.']);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->changed);
        self::assertFileExists($this->tmp . '/' . 'The.Series.Title.mkv');
        self::assertSame('Then', $outcome->report?->details[1]->label);
        self::assertSame(
            [['text' => 'Replace', 'title' => 'Replaces the text " " with "."']],
            $outcome->report->details[1]->items,
        );
    }

    public function testTemplateSkipsWhenTheSeasonIsMissing(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->contexts = [1 => TemplateContext::fromArray(['seriestitle' => 'Show', 'episode' => 2], MediaKind::Series)];
        $this->seedTemplate('{Series Title} - S{season:00}E{episode:00}', $src);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($src);
    }

    /**
     * The loader returns only the ids it found, so a file with no library record behind it
     * has no context at all. Renaming it anyway writes the bare extension.
     */
    public function testTemplateSkipsWhenTheFileHasNoContext(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->contexts = [];
        $this->seedTemplate('{Series Title}', $src);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($src);
        self::assertFileDoesNotExist($this->tmp . '/' . '.mkv');
    }

    /**
     * A template names no file of a title whose only match is one TMDB found by searching its
     * name, because a guess must not reach a file name, and the reason and the log line say that
     * the match must be confirmed first and where.
     */
    public function testTemplateSkipsAFileWhoseTitlesOnlyMatchIsASearchMatch(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->contexts = [1 => TemplateContext::fromArray(['movietitle' => 'New Movie'])];
        $this->searchMatchHolds = new \Tests\Support\MetadataProvider\FixedSearchMatchHolds([7 => ['TMDB']], [1 => 7]);
        $this->seedTemplate('{Movie Title}', $src);

        $result = $this->task()->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->isSkipped());
        self::assertSame('The title\'s TMDB match must be confirmed first', $result->getValue()->report?->summary);
        self::assertSame(\App\MetadataProvider\SearchMatchHolds::CONFIRM_WHERE, ($result->getValue()->report->details[0] ?? null)?->text);
        self::assertSame('Skipped: The title\'s TMDB match must be confirmed first (' . \App\MetadataProvider\SearchMatchHolds::CONFIRM_WHERE . ').', $result->getMessage());
        self::assertFileExists($src);
        self::assertFileDoesNotExist($this->tmp . '/New Movie.mkv');
    }

    public function testTemplateSkipsWhenEveryTokenRendersEmpty(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->contexts = [1 => TemplateContext::fromArray([])];
        $this->seedTemplate('{Series Title}', $src);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($src);
        self::assertFileDoesNotExist($this->tmp . '/' . '.mkv');
    }

    /**
     * The engine skips an empty stem, so this guard only fires when the Then-row rules
     * eat the name the engine produced. It is the last thing between a rename and a file
     * called `.mkv`.
     */
    public function testAThenRowThatEatsTheStemIsSkippedRatherThanRenamedToTheExtension(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->contexts = [1 => TemplateContext::fromArray(['seriestitle' => 'Show'])];
        $this->seedTemplate('{Series Title}', $src, ['find' => 'Show', 'replace_with' => '']);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($src);
        self::assertFileDoesNotExist($this->tmp . '/' . '.mkv');
    }

    public function testTemplateSkipsAMultiEpisodeFile(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->contexts = [1 => TemplateContext::fromArray([
            'seriestitle' => 'Show',
            'season'      => 1,
            'episode'     => 1,
            'entry.count' => 2,
        ], MediaKind::Series)];
        $this->seedTemplate('{Series Title} - S{season:00}E{episode:00}', $src);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->isSkipped());
        self::assertSame("The file's episodes are not numbered in a row", $outcome->report?->summary);
        self::assertFileExists($src);
    }

    /** A two-episode file whose absolute numbers have a gap keeps its name rather than taking one number. */
    public function testTemplateSkipsAbsoluteNumbersWithAGap(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->contexts = [1 => TemplateContext::fromArray([
            'seriestitle' => 'Show',
            'season'      => 1,
            'episode'     => 17,
            'absolute'    => 17,
            'entry.count' => 2,
        ], MediaKind::Series)];
        $this->seedTemplate('{Series Title} - {absolute:000}', $src);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->isSkipped());
        self::assertSame("The file's absolute numbers are not in a row", $outcome->report?->summary);
        self::assertFileExists($src);
        self::assertFileDoesNotExist($this->tmp . '/Show - 017.mkv');
    }

    /**
     * A singleton processor holds the contexts it loaded. `spl_object_id()` comes back
     * once the previous plan is freed, so keying the cache on it served the previous
     * job's contexts to the next one.
     */
    public function testASecondPlanDoesNotReadTheFirstPlansContexts(): void
    {
        $first = $this->makeFile('one.mkv');
        $this->contexts = [1 => TemplateContext::fromArray(['seriestitle' => 'First'])];
        $task = $this->task();
        $this->seedTemplate('{Series Title}', $first);
        self::assertTrue($this->runTaskWith($task, $first)->changed);
        $task->afterRun();

        // Free the first plan the way RenameFromTemplate::beforeBatch() does, so a new
        // plan object can land on the same spl_object_id().
        $this->registry->clear();
        gc_collect_cycles();

        $second = $this->makeFile('two.mkv');
        $this->contexts = [2 => TemplateContext::fromArray(['seriestitle' => 'Second'])];
        $this->seedTemplate('{Series Title}', $second, null, 2);
        self::assertTrue($this->runTaskWith($task, $second)->changed);

        self::assertFileExists($this->tmp . '/' . 'First.mkv');
        self::assertFileExists($this->tmp . '/' . 'Second.mkv');
    }

    // helpers

    private function runTask(string $src): ProcessOutcome
    {
        return $this->runTaskWith($this->task(), $src);
    }

    private function runTaskWith(RenameFiles $task, string $src): ProcessOutcome
    {
        $result = $task->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        return $outcome;
    }

    /** The message of a run on `$src` that must end as a skip. */
    private function skipMessage(RenameFiles $task, string $src): string
    {
        $result = $task->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->isSkipped());

        return $result->getMessage();
    }

    public function testARenameByATemplateNamesTheDetailedMediaInfoItsTokensNeed(): void
    {
        $src = $this->makeFile('a.mkv');
        $task = $this->task();
        self::assertTrue($task->detailedMediaInfoNeed($this->taskRunFile($src))->isEmpty(), 'No plan needs nothing.');

        $this->seedTemplate('{Movie Title} {MediaInfo AudioCodec} {MediaInfo AudioChannels}', $src);

        self::assertSame(
            [\App\MediaInfo\DetailedMediaInfoField::AudioFormat, \App\MediaInfo\DetailedMediaInfoField::AudioChannelLayout],
            $task->detailedMediaInfoNeed($this->taskRunFile($src))->fields,
        );
    }

    /** @param array<string, mixed>|null $rules */
    private function seedTemplate(string $template, string $srcPath, ?array $rules = null, int $mediaFileId = 1): void
    {
        $plan = ['version' => 1, 'mode' => 'template', 'template' => $template, 'entries' => [
            ['media_file_id' => $mediaFileId, 'path' => $srcPath],
        ]];
        if ($rules !== null) {
            $plan['rules'] = $rules;
        }
        $this->seed($plan, $srcPath);
    }

    /** @param array<string, mixed> $planArray */
    private function seed(array $planArray, string $srcPath): void
    {
        $planResult = RenamePlan::fromArray($planArray);
        self::assertTrue($planResult->isSuccess());
        $plan = $planResult->getValue();
        self::assertInstanceOf(RenamePlan::class, $plan);
        $entriesByPath = [];
        foreach ($plan->entries() as $entry) {
            $entriesByPath[$entry->path] = $entry;
        }
        $this->registry->initialize($plan, $entriesByPath);
    }


    /** Completion keeps multiple destinations and excludes pending or missing renames. */
    public function testCompletionReportsOnlyFinishedExplicitRenames(): void
    {
        $first = $this->makeFile('one.mkv');
        $second = $this->makeFile('two.mkv');
        $pending = $this->makeFile('pending.mkv');
        $missing = $this->tmp . '/' . 'missing.mkv';
        $this->seed(['version' => 1, 'mode' => 'explicit', 'ask_connections_to_rescan' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $first, 'new_name' => 'first.mkv'],
            ['media_file_id' => 2, 'path' => $second, 'new_name' => 'second.mkv'],
            ['media_file_id' => 3, 'path' => $pending, 'new_name' => 'held.mkv'],
            ['media_file_id' => 4, 'path' => $missing, 'new_name' => 'absent.mkv'],
        ]], $first);
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->with([
            ['kind' => 'file', 'oldPath' => $first, 'newPath' => $this->tmp . '/' . 'first.mkv'],
            ['kind' => 'file', 'oldPath' => $second, 'newPath' => $this->tmp . '/' . 'second.mkv'],
        ], true);
        $task = $this->task($broadcaster);
        self::assertTrue($task->processItem($this->taskRunFile($first))->isSuccess());
        self::assertTrue($task->processItem($this->taskRunFile($second))->isSuccess());
        $this->makeFile('held.mkv');

        $task->afterRun();
    }

    /** A template caller supplies the claim and the resulting operation identity. */
    public function testPublicPlanExecutorKeepsCallerEffectsAndClaimRefusals(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'new.mkv'],
        ]], $src);
        $task = $this->task();
        $failure = Result::fileInUseNoOp('source is busy');
        $result = $task->processPlanItem($this->taskRunFile($src), static fn(): Result => $failure, null);
        self::assertSame($failure, $result);
        self::assertSame('content', file_get_contents($src));
        $result = $task->processPlanItem(
            $this->taskRunFile($src),
            static fn(): Result => Result::success(),
            null,
            markNeedsUpdate: true,
        );

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
        self::assertSame(OutputKind::Move, $outcome->outputs[0]->kind);
        self::assertTrue((new \ReflectionMethod($task, 'processPlanItem'))->isPublic());
    }

    private function task(?LibraryChangeBroadcaster $broadcaster = null, ?FileTransfer $transfer = null, ?LoggerInterface $logger = null): RenameFiles
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn($this->dryRun);
        $runOptions->method('isCheckFileUse')->willReturn($this->checksFileUse);

        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn(new SqliteConnection(':memory:'));

        // A template-mode test hands over its own contexts. Everything else keeps the
        // real loader, which the other modes never reach.
        $source = $this->contexts === null
            ? new TemplateContextLoader(
                $library,
                self::createStub(LoggerInterface::class),
                new SqliteRunnerFactory(),
                new FilmFileRoleParser(),
            )
            : new FixedTemplateContextSource(fn(): array => $this->contexts ?? []);

        $engine = $transfer ?? FileTransferFactory::sameDevice();
        $guarded = $this->guardedTransfer($this->tmp, $engine);
        // The guard leaves the question whether a path is there unanswered, which a stub answers with no, and a
        // trade of names reads from the disk with it what waits in the hidden folder.
        if ($guarded instanceof \PHPUnit\Framework\MockObject\Stub) {
            $guarded->method('isThere')->willReturnCallback(static fn(string $path): bool => $engine->isThere($path));
        }

        return new RenameFiles(
            $config,
            $logger ?? self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->registry,
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
            $guarded,
            $source,
            new \App\Library\Rename\SubtitleRenamePolicy(new \App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser(new \App\Core\Utils\LanguageUtils()), new RenameRuleEngine()),
            new \App\Library\Rename\RenameEditEngine(new \App\Library\Rename\SubtitleRenamePolicy(new \App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser(new \App\Core\Utils\LanguageUtils()), new RenameRuleEngine()), new RenameRuleEngine()),
            new SidecarFiles($guarded, new ResultHandler(FileTransferFactory::silentLogger()), FixedLongNameConfig::policy($this->longNamesSetting), \Tests\Support\Library\OwedSidecarMovesFactory::repository()),
            FileTransferFactory::renamedNameFitter($this->longNamesSetting, $this->windowsPathLimit),
            $this->taskOptions(),
            $this->episodeRenameRuns ?? self::createStub(EpisodeRenameRunFactory::class),
            $this->titlePaths(),
            new FollowingSidecars(new SidecarFiles($guarded, new ResultHandler(FileTransferFactory::silentLogger()), FixedLongNameConfig::policy($this->longNamesSetting), \Tests\Support\Library\OwedSidecarMovesFactory::repository()), $guarded, new ResultHandler(FileTransferFactory::silentLogger()), FixedLongNameConfig::policy($this->longNamesSetting)),
            $this->searchMatchHolds ?? \Tests\Support\MetadataProvider\FixedSearchMatchHolds::none(),
            $this->shortenedNames ?? self::shortenedNamesThatPutBack(),
            ($this->trades = new \Tests\Support\Library\OwedNameTradesFactory())->recorded($guarded),
            $this->fileRecords(),
        );
    }

    private function titlePaths(): TitlePathResolver
    {
        $resolver = self::createStub(TitlePathResolver::class);
        $resolver->method('getTitlePath')->willReturn($this->tmp);

        return $resolver;
    }

    /** The undo of a rename to an episode order puts a file back in the folder it left, with its subtitle. */
    public function testAnUndoPutsAFileBackInItsFolderAndCarriesWatchHistory(): void
    {
        mkdir($this->tmp . '/Season 01');
        file_put_contents($this->tmp . '/Season 01/Show - S01E13.mkv', 'content');
        file_put_contents($this->tmp . '/Season 01/Show - S01E13.en.srt', 'subtitle');
        $now = $this->tmp . '/Season 01/Show - S01E13.mkv';
        $then = $this->tmp . '/Season 02/Show - S02E01.mkv';
        $this->seed(self::orderUndo($now, $this->tmp . '/Season 02'), $now);
        $service = $this->createMock(WatchPutBackService::class);
        $service->expects(self::once())->method('begin')->with([$this->tmp], ['plex-1' => ['900' => 'Show']], 'Undo Rename')
            ->willReturn(Result::successWithObject(new WatchPutBackStart(['Plex'])));
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterMoveOrRename');
        $broadcaster->expects(self::once())->method('afterRenumber')->with([$this->tmp], true, [$then]);
        $this->episodeRenameRuns = $this->episodeRenames($service, $broadcaster);
        $task = $this->task($broadcaster);

        $result = $task->processItem($this->taskRunFile($now));
        $task->afterRun();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('content', file_get_contents($then));
        self::assertSame('subtitle', file_get_contents($this->tmp . '/Season 02/Show - S02E01.en.srt'));
        self::assertDirectoryDoesNotExist($this->tmp . '/Season 01');
    }

    public function testAnUndoLeavesAFileWhoseNumberAnotherFileHas(): void
    {
        mkdir($this->tmp . '/Season 01');
        $now = $this->tmp . '/Season 01/Show - S01E13.mkv';
        file_put_contents($now, 'content');
        $this->seed(self::orderUndo($now, $this->tmp . '/Season 02'), $now);
        $service = self::createStub(WatchPutBackService::class);
        $service->method('begin')->willReturn(Result::successWithObject(new WatchPutBackStart(['Plex'])));
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $planner = self::createStub(EpisodeRenamePlanner::class);
        $planner->method('keptByNumber')->willReturn([$now => 'S02E01']);
        $this->episodeRenameRuns = $this->episodeRenames($service, $broadcaster, $planner);
        $task = $this->task($broadcaster);

        $result = $task->processItem($this->taskRunFile($now));
        $task->afterRun();

        self::assertSame('Another file has the number S02E01', $result->getValue()->report?->summary);
        self::assertFileExists($now);
        self::assertDirectoryDoesNotExist($this->tmp . '/Season 02');
    }

    /**
     * The undo of Move Episodes into Season Folders moves an episode back to its series folder and
     * removes the season folder it leaves empty only when the undone run made that folder, because a
     * folder that was there before the run stays.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testAnUndoRemovesAFolderItLeavesEmptyOnlyWhenTheRunMadeIt(bool $runMadeIt): void
    {
        mkdir($this->tmp . '/Season 01');
        $now = $this->tmp . '/Season 01/Show - S01E06.mkv';
        file_put_contents($now, 'content');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'preserve_subtitle_tags' => false, 'made_folders' => $runMadeIt ? [$this->tmp . '/Season 01'] : [], 'entries' => [[
            'media_file_id' => 1,
            'path' => $now,
            'new_name' => 'Show - S01E06.mkv',
            'new_folder' => $this->tmp,
        ]]], $now);
        $task = $this->task();

        $result = $task->processItem($this->taskRunFile($now));
        $task->afterRun();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('content', file_get_contents($this->tmp . '/Show - S01E06.mkv'));
        self::assertSame(!$runMadeIt, is_dir($this->tmp . '/Season 01'));
        self::assertSame('Moved back to the folder before task #5', $result->getValue()->report?->summary, 'The file kept its name, so the row says it moved.');
    }

    /** An undo of a file whose item the database does not answer about renames nothing, because Undo would lose the item. */
    public function testAnUndoOfAFileWhoseItemCannotBeReadKeepsItsName(): void
    {
        mkdir($this->tmp . '/Season 01');
        $now = $this->tmp . '/Season 01/Show - S01E13.mkv';
        file_put_contents($now, 'content');
        $this->seed(self::orderUndo($now, $this->tmp . '/Season 02'), $now);
        $service = self::createStub(WatchPutBackService::class);
        $service->method('begin')->willReturn(Result::successWithObject(new WatchPutBackStart(['Plex'])));
        $this->episodeRenameRuns = $this->episodeRenames($service, self::createStub(LibraryChangeBroadcaster::class), itemOf: Result::databaseFailure('database is locked'));
        $task = $this->task();

        $result = $task->processItem($this->taskRunFile($now));
        $task->afterRun();

        self::assertTrue($result->isFailure());
        self::assertSame('The database did not answer about this file, so it was not renamed.', $result->getMessage());
        self::assertSame('database is locked', $result->getCause()?->getMessage());
        self::assertSame('content', file_get_contents($now));
        self::assertDirectoryDoesNotExist($this->tmp . '/Season 02');
    }

    /** The undo of files that traded episode numbers renames none of them while the database does not answer about one. */
    public function testAnUndoOfATradeWhoseItemCannotBeReadKeepsEveryName(): void
    {
        mkdir($this->tmp . '/Season 01');
        $paths = [];
        foreach ([1, 2] as $number) {
            $paths[$number] = $this->tmp . '/Season 01/Show - S01E0' . $number . '.mkv';
            file_put_contents($paths[$number], 'episode ' . $number);
        }
        $entry = fn(int $number, int $to): array => ['media_file_id' => $number, 'path' => $paths[$number], 'new_name' => 'Show - S01E0' . $to . '.mkv', 'new_folder' => $this->tmp . '/Season 01', 'sidecars' => [], 'plexmatch' => []];
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'renumbers' => true, 'put_watch_history_back' => true, 'ask_connections_to_rescan' => true, 'preserve_subtitle_tags' => false, 'entries' => [$entry(1, 2), $entry(2, 1)]], $paths[1]);
        $service = self::createStub(WatchPutBackService::class);
        $service->method('begin')->willReturn(Result::successWithObject(new WatchPutBackStart(['Plex'])));
        $this->episodeRenameRuns = $this->episodeRenames($service, self::createStub(LibraryChangeBroadcaster::class), itemOf: Result::databaseFailure('database is locked'));
        $task = $this->task();
        $batch = new BatchContext(array_map($this->taskRunFile(...), $task->provideFiles(new \App\Tasks\Batch\Progress\NullBatchProgressListener(), null)));

        $task->processBatch($batch);
        $task->afterRun();

        $reports = $this->reports($batch);
        self::assertSame('The database did not answer about this file, so it was not renamed.', $reports['Show - S01E01.mkv'][0]);
        self::assertSame('It would trade file names with Show - S01E01.mkv, which cannot be renamed', $reports['Show - S01E02.mkv'][0]);
        self::assertSame(['episode 1', 'episode 2'], [file_get_contents($paths[1]), file_get_contents($paths[2])]);
        self::assertSame(0, $this->trades?->count());
    }

    public function testAnUndoThatCannotSaveWatchHistoryRenamesNothing(): void
    {
        mkdir($this->tmp . '/Season 01');
        $now = $this->tmp . '/Season 01/Show - S01E13.mkv';
        file_put_contents($now, 'content');
        $this->seed(self::orderUndo($now, $this->tmp . '/Season 02'), $now);
        $service = self::createStub(WatchPutBackService::class);
        $service->method('begin')->willReturn(Result::dependencyFailure('Plex does not answer.'));
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterRenumber');
        $this->episodeRenameRuns = $this->episodeRenames($service, $broadcaster);
        $task = $this->task($broadcaster);

        $result = $task->processItem($this->taskRunFile($now));
        $task->afterRun();

        self::assertSame('Watch history could not be saved', $result->getValue()->report?->summary);
        self::assertFileExists($now);
        self::assertDirectoryDoesNotExist($this->tmp . '/Season 02');
    }

    /**
     * @param list<array<string, string>>|null $sidecars
     * @param array<string, string> $plexmatch
     * @return array<string, mixed>
     */
    private static function orderUndo(string $path, string $folder, ?array $sidecars = null, array $plexmatch = []): array
    {
        return ['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'renumbers' => true, 'put_watch_history_back' => true, 'ask_connections_to_rescan' => true, 'preserve_subtitle_tags' => false, 'entries' => [[
            'media_file_id' => 1,
            'path' => $path,
            'new_name' => 'Show - S02E01.mkv',
            'new_folder' => $folder,
            'sidecars' => $sidecars ?? [['path' => dirname($path) . '/Show - S01E13.en.srt', 'new_name' => 'Show - S02E01.en.srt']],
            'plexmatch' => $plexmatch,
        ]]];
    }

    /** @param Result<int>|null $itemOf What the database answers about each file's item, or null for item 0. */
    private function episodeRenames(WatchPutBackService $service, LibraryChangeBroadcaster $broadcaster, ?EpisodeRenamePlanner $planner = null, ?Result $itemOf = null): EpisodeRenameRunFactory
    {
        $repository = self::createStub(EpisodeRenameRepository::class);
        $repository->method('titleIdsAt')->willReturn(Result::successWithArray([1]));
        $repository->method('seriesOnServers')->willReturn(Result::successWithArray(['plex-1' => ['900' => ['title' => 'Show', 'titleId' => 1]]]));
        $map = self::createStub(EpisodeMapRepository::class);
        $map->method('carry')->willReturn(Result::success());
        $map->method('storedMatches')->willReturn(Result::successWithArray([]));
        $map->method('entriesHoldingOtherVideos')->willReturn(Result::successWithArray([]));
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::success());
        $items = $this->createMock(RenumberedItems::class);
        $items->method('itemOf')->willReturn($itemOf ?? Result::successWithInt(0));
        $items->expects(self::atMost(1))->method('follow')->with(1, $this->tmp . '/Season 02/Show - S02E01.mkv')->willReturn(Result::successWithArray(['before' => [9], 'after' => [4], 'shared' => false]));

        return new EpisodeRenameRunFactory($repository, $items, $map, $merge, $service, $broadcaster, new ResultHandler(FileTransferFactory::silentLogger()), $planner ?? self::createStub(EpisodeRenamePlanner::class), $this->writers(), $this->plexmatchNumbers());
    }

    private function writers(): SeriesWriters
    {
        $putBack = self::createStub(WatchPutBackService::class);
        $putBack->method('free')->willReturn(Result::success());

        return SeriesWritersFactory::in($this->tmp . '-writers', self::createStub(SeriesTwins::class), $putBack);
    }

    private function plexmatchNumbers(): PlexmatchNumbers
    {
        $numbers = self::createStub(PlexmatchNumbers::class);
        $numbers->method('of')->willReturnCallback(fn(): array => $this->plexmatch);

        return $numbers;
    }

    /** The run's task options, with the Long Name Handling option when the test sets one. */
    private function taskOptions(): TaskRunOptions
    {
        $options = new TaskRunOptions();
        $options->initialize($this->longNamesOption === null ? [] : [LongNamesTaskOption::KEY => $this->longNamesOption]);

        return $options;
    }

    private function taskRunFile(string $path): TaskRunFile
    {
        return new TaskRunFile($path);
    }

    private function makeFile(string $name): string
    {
        $path = $this->tmp . '/' . $name;
        file_put_contents($path, 'content');
        return $path;
    }

    /**
     * A case-only name changes the name on disk, lands in the move list and is announced,
     * on a case-sensitive filesystem and a case-insensitive one alike.
     */
    /**
     * A repository whose list for Undo is `$moves`, which leaves out the run's other lists, such as whether
     * it asked connections to rescan.
     *
     * @param list<array<array-key, mixed>> $moves
     */
    private function movesRepository(array &$moves): TaskResultRepository
    {
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('appendToGroupList')->willReturnCallback(static function (int $jobId, string $group, string $list, array $item) use (&$moves): Result {
            if ($list === 'moves') {
                $moves[] = $item;
            }

            return Result::successWithInt(1);
        });

        return $repository;
    }

    public function testACaseOnlyRenameChangesTheNameOnDisk(): void
    {
        $src = $this->makeFile('same.mkv');
        $renamed = $this->tmp . '/SAME.mkv';
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'SAME.mkv'],
        ]], $src);
        $moves = [];
        $repository = $this->movesRepository($moves);
        $broadcaster = self::createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')
            ->with([['kind' => 'file', 'oldPath' => $src, 'newPath' => $renamed]], false);
        $batch = new BatchContext([$this->taskRunFile($src)]);
        $batch->setResultRecorder(new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7));
        $task = $this->task($broadcaster);

        $task->processBatch($batch);
        $task->afterRun();

        self::assertSame(['SAME.mkv'], array_values(array_diff((array) scandir($this->tmp), ['.', '..'])));
        self::assertSame([['old_path' => $src, 'new_path' => $renamed]], $moves);
    }

    /**
     * A batch writes the renames of its files down before the first file is renamed, each sidecar before its
     * video and in the same write, with one sync for the batch, so a worker killed at any point leaves every
     * rename it made in the list, and each file's own step writes nothing again.
     */
    public function testABatchWritesItsRenamesAndTheirSidecarsDownWithOneSyncBeforeTheFirstIsRenamed(): void
    {
        $first = $this->makeFile('First Old.mkv');
        $subtitle = $this->makeFile('First Old.en.srt');
        $second = $this->makeFile('Second Old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $first, 'new_name' => 'First New.mkv'],
            ['media_file_id' => 2, 'path' => $second, 'new_name' => 'Second New.mkv'],
        ]], $first);
        $appended = [];
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('appendToGroupList')->willReturnCallback(static function (int $jobId, string $group, string $list, array $item, bool $isSynced = false) use (&$appended): Result {
            if ($list === 'moves') {
                $appended[] = [$item, $isSynced];
            }

            return Result::successWithInt(1);
        });
        $recorder = new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7);
        $task = $this->task();

        self::assertTrue($task->writeMovesAhead([$first, $second], $recorder)->isSuccess());

        self::assertSame([
            [['old_path' => $subtitle, 'new_path' => $this->tmp . '/First New.en.srt', RenameMoveList::SIDECAR_OF_KEY => $this->tmp . '/First New.mkv'], false],
            [['old_path' => $first, 'new_path' => $this->tmp . '/First New.mkv'], false],
            [['old_path' => $second, 'new_path' => $this->tmp . '/Second New.mkv'], true],
        ], $appended, 'every rename is on the disk, with one sync, before the first file is renamed');
        self::assertFileExists($first);

        $batch = new BatchContext([$this->taskRunFile($first), $this->taskRunFile($second)]);
        $batch->setResultRecorder($recorder);
        $task->processBatch($batch);
        $task->settleMovesAhead();

        self::assertSame(['First New.en.srt', 'First New.mkv', 'Second New.mkv'], array_values(array_diff((array) scandir($this->tmp), ['.', '..'])));
        self::assertCount(3, $appended, 'no file\'s own step writes its rename again');
    }

    /** A rename written down ahead that its step does not make is taken out of the list again, its sidecar too. */
    public function testARenameWrittenDownAheadThatIsNotMadeLeavesTheList(): void
    {
        $first = $this->makeFile('First Old.mkv');
        $this->makeFile('First Old.en.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $first, 'new_name' => 'First New.mkv'],
        ]], $first);
        $listed = [];
        $taken = [];
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('appendToGroupList')->willReturnCallback(static function (int $jobId, string $group, string $list, array $item) use (&$listed): Result {
            if ($list === 'moves') {
                $listed[] = $item;
            }

            return Result::successWithInt(1);
        });
        $repository->method('groupListItemsStartingWith')->willReturnCallback(static function (string $group, string $list, string $field, string $prefix) use (&$listed): Result {
            $rows = [];
            foreach ($listed as $index => $item) {
                if ($list === 'moves' && str_starts_with(\App\Core\Utils\Cast::toString($item[$field] ?? ''), $prefix)) {
                    $rows[] = ['job_id' => 7, 'index' => $index, 'item' => $item];
                }
            }

            return Result::successWithArray($rows);
        });
        $repository->method('rewriteGroupListItem')->willReturnCallback(static function (int $jobId, string $group, string $list, int $index, ?array $item) use (&$listed, &$taken): Result {
            $taken[] = $listed[$index]['old_path'] ?? null;

            return Result::successWithInt(1);
        });
        $recorder = new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7);
        $task = $this->task(transfer: FileTransferFactory::readOnlyUnder($this->tmp));

        self::assertTrue($task->writeMovesAhead([$first], $recorder)->isSuccess());
        $batch = new BatchContext([$this->taskRunFile($first)]);
        $batch->setResultRecorder($recorder);
        $task->processBatch($batch);
        $task->settleMovesAhead();

        self::assertFileExists($first);
        self::assertEqualsCanonicalizing([$first, $this->tmp . '/First Old.en.srt'], $taken, 'the video\'s rename and its sidecar\'s leave the list');
    }

    /**
     * A rename written down ahead whose file the run never reached, as when it is stopped after the first file
     * of a batch, is taken out of the list again when the run settles the batch, its sidecar too, so Undo
     * names only the rename the run made.
     */
    public function testARenameWrittenDownAheadOfAFileTheRunNeverReachedLeavesTheList(): void
    {
        $first = $this->makeFile('First Old.mkv');
        $second = $this->makeFile('Second Old.mkv');
        $this->makeFile('Second Old.en.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $first, 'new_name' => 'First New.mkv'],
            ['media_file_id' => 2, 'path' => $second, 'new_name' => 'Second New.mkv'],
        ]], $first);
        $listed = [];
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('appendToGroupList')->willReturnCallback(static function (int $jobId, string $group, string $list, array $item) use (&$listed): Result {
            if ($list === 'moves') {
                $listed[] = $item;
            }

            return Result::successWithInt(1);
        });
        $repository->method('groupListItemsStartingWith')->willReturnCallback(static function (string $group, string $list, string $field, string $prefix) use (&$listed): Result {
            $rows = [];
            foreach ($listed as $index => $item) {
                if ($list === 'moves' && str_starts_with(\App\Core\Utils\Cast::toString($item[$field] ?? ''), $prefix)) {
                    $rows[] = ['job_id' => 7, 'index' => $index, 'item' => $item];
                }
            }

            return Result::successWithArray($rows);
        });
        $repository->method('rewriteGroupListItem')->willReturnCallback(static function (int $jobId, string $group, string $list, int $index, ?array $item) use (&$listed): Result {
            if ($item === null) {
                unset($listed[$index]);
            } else {
                $listed[$index] = $item;
            }

            return Result::successWithInt(1);
        });
        $recorder = new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7);
        $task = $this->task();

        self::assertTrue($task->writeMovesAhead([$first, $second], $recorder)->isSuccess());
        $batch = new BatchContext([$this->taskRunFile($first)]);
        $batch->setResultRecorder($recorder);
        $task->processBatch($batch);
        $task->settleMovesAhead();

        self::assertFileExists($second);
        self::assertSame([['old_path' => $first, 'new_path' => $this->tmp . '/First New.mkv']], array_values($listed), 'Undo names only the rename the run made.');
    }

    /** The entry is written before the rename, so one that was not made is taken away again. */
    public function testARenameThatFailsLeavesNoEntryForAnUndo(): void
    {
        $src = $this->makeFile('a.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [['media_file_id' => 1, 'path' => $src, 'new_name' => 'b.mkv']]], $src);
        $repository = $this->createMock(TaskResultRepository::class);
        // The move, and before it whether the run asks connections to rescan.
        $repository->expects(self::exactly(2))->method('appendToGroupList')->willReturn(Result::successWithInt(1));
        $repository->expects(self::once())->method('dropLastOfGroupList')->with(7, 'rename-moves', 'moves')->willReturn(Result::successWithInt(1));
        $batch = new BatchContext([$this->taskRunFile($src)]);
        $batch->setResultRecorder(new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7));

        $this->task(transfer: FileTransferFactory::readOnlyUnder($this->tmp))->processBatch($batch);

        self::assertFileExists($src);
    }

    /**
     * A rename step that throws before the file reached its new name takes its entry away too, so
     * the undo lists no rename that was never made. The throw still ends the step as before.
     */
    public function testARenameThatThrowsLeavesNoEntryForAnUndo(): void
    {
        $src = $this->makeFile('a.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [['media_file_id' => 1, 'path' => $src, 'new_name' => 'b.mkv']]], $src);
        $repository = $this->createMock(TaskResultRepository::class);
        // The move, and before it whether the run asks connections to rescan.
        $repository->expects(self::exactly(2))->method('appendToGroupList')->willReturn(Result::successWithInt(1));
        $repository->expects(self::once())->method('dropLastOfGroupList')->with(7, 'rename-moves', 'moves')->willReturn(Result::successWithInt(1));
        $transfer = self::createStub(FileTransfer::class);
        $transfer->method('rename')->willThrowException(new \RuntimeException('The disk went away.'));
        $batch = new BatchContext([$this->taskRunFile($src)]);
        $batch->setResultRecorder(new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7));

        try {
            $this->task(transfer: $transfer)->processBatch($batch);
            // @phpstan-ignore catch.swallowedException (the throw is the step under test, and the entry is what it checks)
        } catch (\RuntimeException) {
            // Whether the batch ends the run or only the file, the entry is gone.
        }

        self::assertFileExists($src);
    }

    /**
     * A rename step that throws after the file reached its new name keeps its entry, because the
     * undo has to find that rename, and the entry is written before the rename for that reason.
     */
    public function testARenameThatThrowsAfterTheMoveKeepsItsEntry(): void
    {
        $src = $this->makeFile('a.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [['media_file_id' => 1, 'path' => $src, 'new_name' => 'b.mkv']]], $src);
        $repository = $this->createMock(TaskResultRepository::class);
        // The move, and before it whether the run asks connections to rescan.
        $repository->expects(self::exactly(2))->method('appendToGroupList')->willReturn(Result::successWithInt(1));
        $repository->expects(self::never())->method('dropLastOfGroupList');
        $transfer = self::createStub(FileTransfer::class);
        $transfer->method('rename')->willReturnCallback(static function (string $from, string $to): never {
            file_put_contents($to, (string) file_get_contents($from));
            unlink($from);
            // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a step that ends after the move)
            throw new \RuntimeException('The log went away.');
        });
        $batch = new BatchContext([$this->taskRunFile($src)]);
        $batch->setResultRecorder(new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7));

        try {
            $this->task(transfer: $transfer)->processBatch($batch);
            // @phpstan-ignore catch.swallowedException (the throw is the step under test, and the entry is what it checks)
        } catch (\RuntimeException) {
            // Whether the batch ends the run or only the file, the entry stays.
        }

        self::assertFileExists($this->tmp . '/b.mkv');
    }

    /**
     * A case-insensitive filesystem answers the new spelling from the file being renamed,
     * and that is the file itself rather than a conflict.
     */
    public function testACaseOnlyTargetThatIsTheSourceIsRenamedRatherThanSkipped(): void
    {
        $src = $this->caseOnlyPairOnDisk();
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects(self::once())->method('sameFileUnderAnotherCase')
            ->with($src, $this->tmp . '/SAME.mkv')->willReturn(true);
        $transfer->expects(self::once())->method('rename')
            ->with($src, $this->tmp . '/SAME.mkv')->willReturn(Result::success());

        $outcome = $this->runTaskWith($this->task(transfer: $transfer), $src);

        self::assertTrue($outcome->changed);
    }

    /** A case-only name another file already carries is a conflict, as any taken name is. */
    public function testACaseOnlyTargetThatIsAnotherFileIsSkipped(): void
    {
        $src = $this->caseOnlyPairOnDisk();
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects(self::once())->method('sameFileUnderAnotherCase')
            ->with($src, $this->tmp . '/SAME.mkv')->willReturn(false);
        $transfer->expects(self::never())->method('rename');

        self::assertStringContainsString('A file with that name already exists', $this->skipMessage($this->task(transfer: $transfer), $src));
    }

    /**
     * `same.mkv` planned as `SAME.mkv`, with `SAME.mkv` answering on disk.
     *
     * A case-insensitive filesystem answers it from `same.mkv`, and a case-sensitive one
     * gets a second file, so both reach the same branch of the task.
     */
    private function caseOnlyPairOnDisk(): string
    {
        $src = $this->makeFile('same.mkv');
        if (!file_exists($this->tmp . '/SAME.mkv')) {
            $this->makeFile('SAME.mkv');
        }
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'SAME.mkv'],
        ]], $src);

        return $src;
    }

    /**
     * A rename whose entry the job's move list did not take is not made, and its failure takes no
     * other file's entry away.
     */
    public function testAFileWhoseUndoEntryCannotBeWrittenKeepsItsName(): void
    {
        $first = $this->makeFile('one.mkv');
        $second = $this->makeFile('two.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $first, 'new_name' => 'first.mkv'],
            ['media_file_id' => 2, 'path' => $second, 'new_name' => 'second.mkv'],
        ]], $first);
        $repository = $this->createMock(TaskResultRepository::class);
        $repository->method('appendToGroupList')->willReturnCallback(
            static fn(int $jobId, string $key, string $list, array $item): Result => ($item['old_path'] ?? '') === $second
                ? Result::databaseFailure('database or disk is full')
                : Result::successWithInt(1),
        );
        $repository->expects(self::never())->method('dropLastOfGroupList');
        $batch = new BatchContext([$this->taskRunFile($first), $this->taskRunFile($second)]);
        $batch->setResultRecorder(new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7));

        $this->task()->processBatch($batch);

        self::assertFileExists($this->tmp . '/first.mkv');
        self::assertFileExists($second, 'The file whose entry was not written keeps its name.');
        self::assertFileDoesNotExist($this->tmp . '/second.mkv');
    }

    /** Each completed rename lands in the job's move list, and a skipped one does not. */
    public function testACompletedRenameIsRecordedInTheJobsMoveList(): void
    {
        $src = $this->makeFile('old.mkv');
        $taken = $this->makeFile('taken-src.mkv');
        $this->makeFile('taken.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'new.mkv'],
            ['media_file_id' => 2, 'path' => $taken, 'new_name' => 'taken.mkv'],
        ]], $src);
        $moves = [];
        $repository = $this->movesRepository($moves);
        $batch = new BatchContext([$this->taskRunFile($src), $this->taskRunFile($taken)]);
        $batch->setResultRecorder(new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7));

        $this->task()->processBatch($batch);

        self::assertFileExists($this->tmp . '/new.mkv');
        self::assertFileExists($taken);
        self::assertSame([['old_path' => $src, 'new_path' => $this->tmp . '/new.mkv']], $moves);
    }

    /** The run takes the plan's files in plan order, a file gone from disk included. */
    public function testItProvidesThePlansFilesInPlanOrder(): void
    {
        $later = $this->makeFile('b.mkv');
        $gone = $this->tmp . '/gone.mkv';
        $earlier = $this->makeFile('a.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'entries' => [
            ['media_file_id' => 1, 'path' => $later, 'new_name' => 'x.mkv'],
            ['media_file_id' => 2, 'path' => $gone, 'new_name' => 'y.mkv'],
            ['media_file_id' => 3, 'path' => $earlier, 'new_name' => 'z.mkv'],
        ]], $later);

        $files = $this->task()->provideFiles(new \App\Tasks\Batch\Progress\NullBatchProgressListener(), null);

        self::assertSame([$later, $gone, $earlier], $files);
    }

    /** An undo entry renames the file back and says which task it undid. */
    public function testAnUndoEntryRenamesBackAndNamesTheUndoneTask(): void
    {
        $src = $this->makeFile('new.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'old.mkv'],
        ]], $src);

        $outcome = $this->runTask($src);

        self::assertTrue($outcome->changed);
        self::assertFileExists($this->tmp . '/old.mkv');
        self::assertSame('Renamed back to the name before task #5', $outcome->report?->summary);
    }

    /**
     * The undo of a run whose files traded names has them trade back, each with its subtitle, and the
     * connections are told of every one, though each old name is there again.
     */
    public function testAnUndoHasFilesThatTradedNamesTradeBack(): void
    {
        foreach ([1, 2, 3, 4] as $number) {
            $this->makeFile('E0' . $number . '.mkv');
            file_put_contents($this->tmp . '/E0' . $number . '.mkv', 'video ' . $number);
            file_put_contents($this->tmp . '/E0' . $number . '.en.srt', 'subtitle ' . $number);
        }
        $path = fn(int $number): string => $this->tmp . '/E0' . $number . '.mkv';
        // Three files in a ring, and one that takes a free name.
        $back = [1 => 2, 2 => 3, 3 => 1, 4 => 5];
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'entries' => array_map(
            static fn(int $from, int $to): array => ['media_file_id' => $from, 'path' => $path($from), 'new_name' => 'E0' . $to . '.mkv'],
            array_keys($back),
            $back,
        )], $path(1));
        $changes = [];
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('afterMoveOrRename')->willReturnCallback(static function (array $moved) use (&$changes): void {
            $changes = $moved;
        });
        $task = $this->task($broadcaster);
        self::assertEqualsCanonicalizing([$path(1), $path(2), $path(3)], $task->filesKeptTogether()[0]);
        $batch = new \App\Tasks\Batch\Models\BatchContext(array_map(fn(int $number): TaskRunFile => $this->taskRunFile($path($number)), array_keys($back)));

        $task->processBatch($batch);
        $task->afterRun();

        foreach ($back as $from => $to) {
            self::assertSame('video ' . $from, file_get_contents($path($to)));
        }
        foreach ([1 => 2, 2 => 3, 3 => 1] as $from => $to) {
            self::assertSame('subtitle ' . $from, file_get_contents($this->tmp . '/E0' . $to . '.en.srt'));
        }
        foreach ($batch->getTaskRunFiles() as $file) {
            $outcome = $batch->getOutcome($file);
            self::assertTrue($outcome?->changed);
            self::assertSame('Renamed back to the name before task #5', $outcome->report?->summary);
        }
        self::assertCount(4, $changes);
        self::assertSame(0, $this->trades?->count());
    }

    /** An undo entry whose file is gone from its recorded path is skipped with that reason. */
    public function testAnUndoEntryWhoseFileIsGoneIsSkipped(): void
    {
        $src = $this->tmp . '/new.mkv';
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'old.mkv'],
        ]], $src);

        self::assertSame('Skipped: ' . RenameFiles::UNDO_MOVED_REASON . '.', $this->skipMessage($this->task(), $src));
    }

    /** An undo entry never follows its file to the place a later move took it. */
    public function testAnUndoEntryDoesNotFollowAFileThatMovedOn(): void
    {
        $moved = $this->makeFile('moved-on.mkv');
        $planResult = RenamePlan::fromArray(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'entries' => [
            ['media_file_id' => 1, 'path' => $this->tmp . '/new.mkv', 'new_name' => 'old.mkv'],
        ]]);
        self::assertTrue($planResult->isSuccess());
        $plan = $planResult->getValue();
        $this->registry->initialize($plan, [$moved => $plan->entries()[0]]);

        self::assertSame('Skipped: ' . RenameFiles::UNDO_MOVED_REASON . '.', $this->skipMessage($this->task(), $moved));
        self::assertFileExists($moved);
        self::assertFileDoesNotExist($this->tmp . '/old.mkv');
    }

    /**
     * An undo entry whose earlier name is past the name limit of its folder is skipped on its own
     * row, which says which name and why, and the run goes on with the other files. A video whose
     * subtitle's earlier name is past the limit stays too, so they keep their pair of names.
     */
    public function testAnUndoEntryWhoseEarlierNameIsPastTheLimitIsSkippedAndSaysWhichNameAndWhy(): void
    {
        $src = $this->makeFile('short.mkv');
        $long = str_repeat('a', 252) . '.mkv';
        $sidecarVideo = $this->makeFile('short2.mkv');
        $sidecar = $this->makeFile('short2.en.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => $long],
            ['media_file_id' => 2, 'path' => $sidecarVideo, 'new_name' => 'long2.mkv', 'sidecars' => [['path' => $sidecar, 'new_name' => str_repeat('b', 252) . '.en.srt']]],
        ]], $src);

        $result = $this->task()->processItem($this->taskRunFile($src));
        $withSidecar = $this->task()->processItem($this->taskRunFile($sidecarVideo));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($withSidecar->isSuccess(), $withSidecar->getMessage());

        $why = 'The name ' . $long . ' is 256 characters, past the 255 a file name can hold.';
        foreach ([[$result, $why], [$withSidecar, 'The name ' . str_repeat('b', 252) . '.en.srt is 259 characters, past the 255 a file name can hold.']] as [$skipped, $reason]) {
            self::assertTrue($skipped->isSuccess(), $skipped->getMessage());
            $outcome = $skipped->getValue();
            self::assertInstanceOf(\App\Tasks\Batch\Results\ProcessOutcome::class, $outcome);
            self::assertTrue($outcome->isSkipped());
            self::assertSame(RenameFiles::UNDO_NAME_TOO_LONG, $outcome->report?->summary);
            self::assertStringContainsString($reason, $outcome->report->toLogLine());
        }
        self::assertFileExists($src);
        self::assertFileExists($sidecarVideo);
        self::assertFileExists($sidecar);
    }

    /**
     * An undo that gives a shortened file its earlier name back hands its record of the shortening
     * on, so the record goes when the long name came back and follows the file when the name is a
     * shorter one an earlier run gave it.
     */
    public function testAnUndoHandsTheRecordOfAShorteningOnToTheNameItPutsBack(): void
    {
        $src = $this->makeFile('Lo....mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'Long Title.mkv'],
        ]], $src);
        $names = $this->createMock(\App\Library\Rename\ShortenedFileNameRepository::class);
        $names->expects(self::once())->method('putBack')
            ->with(PathNormalizer::normalize($src), PathNormalizer::normalize($this->tmp . '/Long Title.mkv'))
            ->willReturn(Result::successWithInt(1));
        $this->shortenedNames = $names;

        $outcome = $this->runTask($src);

        self::assertTrue($outcome->changed);
    }

    /** An undo entry whose old name is taken is skipped as a conflict. */
    public function testAnUndoEntryWhoseOldNameIsTakenIsSkipped(): void
    {
        $src = $this->makeFile('new.mkv');
        $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'old.mkv'],
        ]], $src);

        self::assertSame('Skipped: A file with that name already exists.', $this->skipMessage($this->task(), $src));
        self::assertFileExists($src);
    }

    /** Each sidecar the folder holds follows its video and declares an auxiliary move from its old path. */
    public function testASidecarFollowsItsVideo(): void
    {
        $src = $this->makeFile('Movie.mkv');
        $this->makeFile('Movie.en.srt');
        $this->makeFile('Movie-poster.jpg');
        $this->makeFile('Movie 2.mkv');
        $this->makeFile('Movie 2.en.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'Film.mkv'],
        ]], $src);

        $outcome = $this->runTask($src);

        self::assertSame(['Film-poster.jpg', 'Film.en.srt', 'Film.mkv', 'Movie 2.en.srt', 'Movie 2.mkv'], $this->names());
        self::assertSame([OutputKind::Move, OutputKind::MoveAuxiliary, OutputKind::MoveAuxiliary], array_map(static fn($output) => $output->kind, $outcome->outputs));
        self::assertSame($this->tmp . '/Movie-poster.jpg', $outcome->outputs[1]->fromPath);
        self::assertSame($this->tmp . '/Film-poster.jpg', $outcome->outputs[1]->path);
        self::assertSame('Sidecars', $outcome->report?->details[0]->label);
        self::assertSame([['text' => 'Film-poster.jpg', 'title' => 'From Movie-poster.jpg'], ['text' => 'Film.en.srt', 'title' => 'From Movie.en.srt']], $outcome->report->details[0]->items);
    }

    /**
     * The video's `.trickplay` folder and its folder in `Subs` follow its new name, as Rename to
     * Episode Order takes them along, and Undo's list records them with the video. A dry run names
     * them. Before, a rename left them at the old name, which no video had any more.
     */
    public function testTheVideosOwnFoldersFollowItsNewName(): void
    {
        $src = $this->makeFile('Movie.mkv');
        mkdir($this->tmp . '/Movie.trickplay/320 - 10x10', 0o777, true);
        mkdir($this->tmp . '/Subs/Movie', 0o777, true);
        $this->makeFile('Movie.trickplay/320 - 10x10/0.jpg');
        $this->makeFile('Subs/Movie/2_English.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'Film.mkv'],
        ]], $src);

        $outcome = $this->runTask($src);

        self::assertFileExists($this->tmp . '/Film.trickplay/320 - 10x10/0.jpg');
        self::assertFileExists($this->tmp . '/Subs/Film/2_English.srt');
        self::assertDirectoryDoesNotExist($this->tmp . '/Movie.trickplay');
        self::assertDirectoryDoesNotExist($this->tmp . '/Subs/Movie');
        self::assertSame([['text' => 'Film.trickplay', 'title' => 'From Movie.trickplay'], ['text' => 'Subs/Film', 'title' => 'From Subs/Movie']], $outcome->report?->details[0]->items);
    }

    /** A sidecar one video's rename gives a later video's stem follows that video in the same run. */
    public function testALaterVideoInTheFolderPlansFromTheNamesTheRunMoved(): void
    {
        $first = $this->makeFile('Movie.mkv');
        $this->makeFile('Movie Cut.nfo');
        $second = $this->makeFile('Film Cut.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $first, 'new_name' => 'Film.mkv'],
            ['media_file_id' => 2, 'path' => $second, 'new_name' => 'Final.mkv'],
        ]], $first);
        $task = $this->task();

        $this->runTaskWith($task, $first);
        self::assertSame(['Film Cut.mkv', 'Film Cut.nfo', 'Film.mkv'], $this->names());
        $this->runTaskWith($task, $second);

        self::assertSame(['Film.mkv', 'Final.mkv', 'Final.nfo'], $this->names());
    }

    public function testAPlanWithoutRenameSidecarsLeavesThemInPlace(): void
    {
        $src = $this->makeFile('Movie.mkv');
        $this->makeFile('Movie.en.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'Film.mkv'],
        ]], $src);

        $outcome = $this->runTask($src);

        self::assertSame(['Film.mkv', 'Movie.en.srt'], $this->names());
        self::assertCount(1, $outcome->outputs);
    }

    /** A sidecar that is a plan entry or a held path follows its own rule rather than its video. */
    public function testACheckedSidecarKeepsItsOwnName(): void
    {
        $src = $this->makeFile('Movie.mkv');
        $entry = $this->makeFile('Movie.en.srt');
        $held = $this->makeFile('Movie.de.srt');
        $this->makeFile('Movie.nfo');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'held_paths' => [$held], 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'Film.mkv'],
            ['media_file_id' => 2, 'path' => $entry, 'new_name' => 'Subtitle.en.srt'],
        ]], $src);

        $this->runTask($src);

        self::assertSame(['Film.mkv', 'Film.nfo', 'Movie.de.srt', 'Movie.en.srt'], $this->names());
    }

    public function testATakenSidecarNameSkipsTheVideo(): void
    {
        $src = $this->makeFile('Movie.mkv');
        $this->makeFile('Movie.en.srt');
        $this->makeFile('Film.en.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'Film.mkv'],
        ]], $src);

        $logger = new SpyLogger();
        self::assertSame('Skipped: The sidecar name Film.en.srt is taken.', $this->skipMessage($this->task(logger: $logger), $src));
        $this->assertNormalLog($logger, 'The sidecar target name is already in use, so the file is skipped.');
        self::assertContains('Sidecar target: ' . PathNormalizer::forDisplay($this->tmp . '/Film.en.srt'), $logger->messagesAt(LogLevel::Debug));
        self::assertSame(['Film.en.srt', 'Movie.en.srt', 'Movie.mkv'], $this->names());
    }

    /** Numbering a taken name picks the first number free for the video and every sidecar. */
    public function testANumberedNameKeepsTheSidecarNamesFree(): void
    {
        $src = $this->makeFile('Movie.mkv');
        $this->makeFile('Movie.en.srt');
        $this->makeFile('Film.mkv');
        $this->makeFile('Film.1.en.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'number_conflicts' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'Film.mkv'],
        ]], $src);

        $this->runTask($src);

        self::assertSame(['Film.1.en.srt', 'Film.2.en.srt', 'Film.2.mkv', 'Film.mkv'], $this->names());
    }

    /** A case-only rename of a video renames its sidecars the same way on every filesystem. */
    public function testACaseOnlyRenameRenamesTheSidecars(): void
    {
        $src = $this->makeFile('movie.mkv');
        $this->makeFile('movie.en.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'Movie.mkv'],
        ]], $src);

        $this->runTask($src);

        self::assertSame(['Movie.en.srt', 'Movie.mkv'], $this->names());
    }

    public function testADryRunListsTheSidecarsAndMovesNothing(): void
    {
        $this->dryRun = true;
        $src = $this->makeFile('Movie.mkv');
        $this->makeFile('Movie.en.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'Film.mkv'],
        ]], $src);

        $outcome = $this->runTask($src);

        self::assertSame(['Movie.en.srt', 'Movie.mkv'], $this->names());
        self::assertNotNull($outcome->report);
        self::assertSame(['New name', 'Sidecars'], array_map(static fn($detail) => $detail->label, $outcome->report->details));
    }

    /** A sidecar's move lands in the move list after its video's and names the video's new path. */
    public function testASidecarMoveIsRecordedWithItsVideo(): void
    {
        $src = $this->makeFile('Movie.mkv');
        $this->makeFile('Movie.en.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'Film.mkv'],
        ]], $src);
        $recorded = [];
        $repository = $this->createMock(TaskResultRepository::class);
        $repository->expects(self::exactly(3))->method('appendToGroupList')
            ->willReturnCallback(static function (int $jobId, string $group, string $list, array $item) use (&$recorded): Result {
                if ($list === 'moves') {
                    $recorded[] = $item;
                }

                return Result::successWithInt(1);
            });
        $batch = new BatchContext([$this->taskRunFile($src)]);
        $batch->setResultRecorder(new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7));

        $this->task()->processBatch($batch);

        self::assertSame([
            ['old_path' => $this->tmp . '/Movie.en.srt', 'new_path' => $this->tmp . '/Film.en.srt', 'sidecar_of' => $this->tmp . '/Film.mkv'],
            ['old_path' => $src, 'new_path' => $this->tmp . '/Film.mkv'],
        ], $recorded, 'the sidecar goes into the list in the same write as its video, before it');
    }

    /** An undo entry moves back the sidecars it names and no others. */
    public function testAnUndoEntryMovesItsSidecarsBack(): void
    {
        $src = $this->makeFile('Film.mkv');
        $this->makeFile('Film.en.srt');
        $this->makeFile('Film.nfo');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'Movie.mkv', 'sidecars' => [
                ['path' => $this->tmp . '/Film.en.srt', 'new_name' => 'Movie.en.srt'],
                ['path' => $this->tmp . '/Film.gone.srt', 'new_name' => 'Movie.gone.srt'],
            ]],
        ]], $src);

        $outcome = $this->runTask($src);

        self::assertSame(['Film.nfo', 'Movie.en.srt', 'Movie.mkv'], $this->names());
        self::assertSame($this->tmp . '/Film.en.srt', $outcome->outputs[1]->fromPath);
    }

    public function testAnUndoSidecarOutsideItsFilesFolderIsRefused(): void
    {
        $plan = RenamePlan::fromArray(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'entries' => [
            ['media_file_id' => 1, 'path' => $this->tmp . '/Film.mkv', 'new_name' => 'Movie.mkv', 'sidecars' => [
                ['path' => $this->tmp . '/other/Film.en.srt', 'new_name' => 'Movie.en.srt'],
            ]],
        ]]);

        self::assertTrue($plan->isFailure());
        self::assertSame('Each sidecar must be a path in its file\'s folder.', $plan->getMessage());
    }

    /** @return list<string> */
    private function names(): array
    {
        $entries = scandir($this->tmp);
        self::assertIsArray($entries);
        $names = array_values(array_diff($entries, ['.', '..']));
        sort($names, SORT_STRING);

        return $names;
    }

    /** A different-device answer fails instead of copying under the target name. */
    public function testCrossDeviceRenamePreservesTheSource(): void
    {
        $src = $this->makeFile('old.mkv');
        $destination = $this->tmp . '/' . 'new.mkv';
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'new.mkv'],
        ]], $src);

        $result = $this->task(transfer: FileTransferFactory::crossDevice())->processItem($this->taskRunFile($src));

        self::assertSame([true, 'content', false], [$result->isFileSystemFailure(), file_get_contents($src), file_exists($destination)]);
    }

    /** A held claim blocks the rename only when this run writes files. */
    #[DataProvider('claimCases')]
    public function testACompetingRunPreventsTheRename(bool $dryRun): void
    {
        $this->dryRun = $dryRun;
        $src = $this->makeFile('old.mkv');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'new.mkv'],
        ]], $src);
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects($dryRun ? self::never() : self::once())->method('tryClaimFileForProcessing')
            ->with(7, 0, $src)->willReturn(Result::successWithBool(false));
        $queue->expects(self::never())->method('releaseFileClaim');
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects(self::never())->method('rename');
        $item = $this->taskRunFile($src);
        $batch = new BatchContext([$item]);
        $batch->setFileMutationClaim(new FileMutationClaim($queue, self::createStub(LoggerInterface::class), 7, new TaskDeadline(new SettableMonotonicClock())));

        $this->task(transfer: $transfer)->processBatch($batch);

        self::assertSame([$dryRun, !$dryRun, 'content', false], [$batch->getOutcome($item)?->wouldChange,
            $batch->getOutcome($item)?->isFailed(), file_get_contents($src), file_exists($this->tmp . '/' . 'new.mkv')]);
    }

    /**
     * The claim holds every sidecar the rename takes, so a run that is rewriting a subtitle never
     * finds it renamed under it, and lets them all go after.
     */
    public function testTheClaimHoldsEverySidecarTheRenameTakes(): void
    {
        $src = $this->makeFile('old.mkv');
        $this->makeFile('old.en.srt');
        $this->makeFile('other.en.srt');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'rename_sidecars' => true, 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => 'new.mkv'],
        ]], $src);
        $claimed = null;
        $released = null;
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturnCallback(static function (int $jobId, int $mediaFileId, ?string $path, array $along = []) use (&$claimed): Result {
            $claimed = $along;

            return Result::successWithBool(true);
        });
        $queue->method('releaseFileClaim')->willReturnCallback(static function (int $jobId, int $mediaFileId, ?string $path, array $along = []) use (&$released): Result {
            $released = $along;

            return Result::successWithInt(1);
        });
        $item = $this->taskRunFile($src);
        $batch = new BatchContext([$item]);
        $batch->setFileMutationClaim(new FileMutationClaim($queue, self::createStub(LoggerInterface::class), 7, new TaskDeadline(new SettableMonotonicClock())));

        $this->task()->processBatch($batch);

        self::assertSame([\App\Core\Utils\PathNormalizer::normalize($this->tmp . '/old.en.srt')], array_map(
            static fn(mixed $path): string => \App\Core\Utils\PathNormalizer::normalize(is_string($path) ? $path : ''),
            $claimed ?? [],
        ));
        self::assertSame($claimed, $released);
        self::assertFileExists($this->tmp . '/new.en.srt');
    }

    /** @return array<string, array{bool}> */
    public static function claimCases(): array
    {
        return ['preview' => [true], 'real' => [false]];
    }

    /** A list sends a name it did not change as it shows it, with U+FFFD, which must not rename the file. */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testAnUnchangedNameThatIsNotUtf8IsLeftAsItIs(): void
    {
        $src = $this->makeFile("Film \xE9.mkv");
        $this->seed(['version' => 1, 'mode' => 'explicit', 'entries' => [
            ['media_file_id' => 1, 'path' => $src, 'new_name' => "Film \u{FFFD}.mkv"],
        ]], $src);

        self::assertFalse($this->runTask($src)->changed);
        self::assertFileExists($src);
    }

    /** A video's own folders come back with it, and the app's .plexmatch says what it said. */
    public function testAnUndoBringsTheFoldersAndThePlexmatchBack(): void
    {
        $now = $this->tmp . '/Season 01/Show - S01E13.mkv';
        $then = $this->tmp . '/Season 02/Show - S02E01.mkv';
        mkdir($this->tmp . '/Season 01/Show - S01E13.trickplay', 0o777, true);
        mkdir($this->tmp . '/Season 01/Subs/Show - S01E13', 0o777, true);
        file_put_contents($now, 'content');
        file_put_contents($this->tmp . '/Season 01/Show - S01E13.trickplay/0.jpg', 'x');
        file_put_contents($this->tmp . '/Season 01/Subs/Show - S01E13/1.srt', 'x');
        $plan = self::orderUndo($now, $this->tmp . '/Season 02', [
            ['path' => $this->tmp . '/Season 01/Show - S01E13.trickplay', 'new_name' => 'Show - S02E01.trickplay'],
            ['path' => $this->tmp . '/Season 01/Subs/Show - S01E13', 'new_name' => 'Show - S02E01', 'subfolder' => 'Subs'],
        ], [$then => '5:1', $this->tmp . '/Season 01/Other.mkv' => '5:2']);
        $this->plexmatch = ['places' => [$now => '1:13', $this->tmp . '/Season 01/Other.mkv' => '1:2', $this->tmp . '/Season 01/Third.mkv' => '1:3'], 'foreign' => true];
        $this->seed($plan, $now);
        $service = self::createStub(WatchPutBackService::class);
        $service->method('begin')->willReturn(Result::successWithObject(new WatchPutBackStart(['Plex'])));
        $this->episodeRenameRuns = $this->episodeRenames($service, self::createStub(LibraryChangeBroadcaster::class));
        $recorder = $this->recorder();
        $task = $this->task();

        $result = $task->processPlanItem($this->taskRunFile($now), static fn(): Result => Result::success(), $recorder);
        $task->afterRun();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($this->tmp . '/Season 02/Show - S02E01.trickplay/0.jpg');
        self::assertFileExists($this->tmp . '/Season 02/Subs/Show - S02E01/1.srt');
        self::assertDirectoryDoesNotExist($this->tmp . '/Season 01', 'The emptied Subs goes.');
        $outputs = $result->getValue()->outputs;
        self::assertSame([$then => '5:1', $this->tmp . '/Season 01/Other.mkv' => '5:2'], $outputs[0]->plexPlaces);
        $video = array_find($this->recorded, static fn(array $move): bool => ($move['old_path'] ?? null) === $now);
        self::assertSame([$now => '1:13', $this->tmp . '/Season 01/Other.mkv' => '1:2'], $video['plexmatch'] ?? null, 'The undo of the undo knows what it said too.');
        self::assertContains($this->tmp . '/Season 02/Subs/Show - S02E01/1.srt', array_column($outputs, 'path'));
        self::assertStringContainsString('was not written by Tabularr', (string) json_encode($result->getValue()->report?->toJson()));
    }

    public function testAnUndoOfASeriesAnotherTaskWorksOnRenamesNothing(): void
    {
        mkdir($this->tmp . '/Season 01');
        $now = $this->tmp . '/Season 01/Show - S01E13.mkv';
        file_put_contents($now, 'content');
        $this->seed(self::orderUndo($now, $this->tmp . '/Season 02'), $now);
        $service = self::createStub(WatchPutBackService::class);
        $service->method('begin')->willReturn(Result::successWithObject(new WatchPutBackStart(['Plex'])));
        $this->episodeRenameRuns = $this->episodeRenames($service, self::createStub(LibraryChangeBroadcaster::class));
        $other = $this->writers()->claim(SeriesWriters::WRITE_PLEXMATCH, [$this->tmp])->getValue();
        $task = $this->task();

        $result = $task->processItem($this->taskRunFile($now));
        $task->afterRun();
        $other->release();

        self::assertSame('Another task is working on the series', $result->getValue()->report?->summary);
        self::assertFileExists($now);
    }

    /**
     * The undo writes a rename into the watch history ledger only once nothing stands in its way. A
     * rename it wrote down and then refused would stand there as made, and the put back would wait
     * for a media server to show the file at a name it never took.
     */
    public function testAnUndoOfASeriesAnotherTaskWorksOnOwesItsWatchHistoryNothing(): void
    {
        mkdir($this->tmp . '/Season 01');
        $second = $this->tmp . '/Season 01/Show - S01E05.mkv';
        $third = $this->tmp . '/Season 01/Show - S01E09.mkv';
        file_put_contents($second, 'the third episode');
        file_put_contents($third, 'the seventh episode');
        $this->seed(['version' => 1, 'mode' => 'explicit', 'undo_of' => 5, 'renumbers' => true, 'put_watch_history_back' => true, 'preserve_subtitle_tags' => false, 'entries' => [
            ['media_file_id' => 1, 'path' => $second, 'new_name' => 'Show - S01E03.mkv'],
            ['media_file_id' => 2, 'path' => $third, 'new_name' => 'Show - S01E07.mkv'],
        ]], $second);
        $ledgerPath = $this->tmp . '/ledger';
        touch($ledgerPath);
        $handle = fopen($ledgerPath, 'r+');
        $lock = fopen($ledgerPath . WatchPutBackLedger::LOCK, 'c');
        self::assertIsResource($handle);
        self::assertIsResource($lock);
        $ledger = new WatchPutBackLedger($handle, $lock, $ledgerPath);
        $ledger->saved('plex-1', 'save-1', [$second, $third]);
        $service = self::createStub(WatchPutBackService::class);
        $service->method('begin')->willReturn(Result::successWithObject(new WatchPutBackStart(['Plex'], [], $ledger)));
        $this->episodeRenameRuns = $this->episodeRenames($service, self::createStub(LibraryChangeBroadcaster::class));
        $other = $this->writers()->claim(SeriesWriters::WRITE_PLEXMATCH, [$this->tmp])->getValue();
        $task = $this->task();

        $first = $task->processItem($this->taskRunFile($second));
        $next = $task->processItem($this->taskRunFile($third));
        $owed = $ledger->contents()->parts[0]->moves;
        $task->afterRun();
        $other->release();

        self::assertSame('Another task is working on the series', $first->getValue()->report?->summary);
        self::assertSame('Another task is working on the series', $next->getValue()->report?->summary);
        self::assertSame([], $owed, 'No file was renamed, so the ledger names no rename.');
        self::assertFileDoesNotExist($ledgerPath, 'A ledger that owes nothing is not left for the put back.');
    }

    /** @var list<array<string, mixed>> */
    private array $recorded = [];

    private function recorder(): TaskResultRecorder
    {
        $results = self::createStub(TaskResultRepository::class);
        $results->method('appendToGroupList')->willReturnCallback(function (int $jobId, string $key, string $list, array $item): Result {
            if ($list !== 'moves') {
                return Result::successWithInt(1);
            }
            $this->recorded[] = Cast::toStringKeyedArray($item);

            return Result::successWithInt(1);
        });

        return new TaskResultRecorder($results, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7);
    }

    /**
     * A part of a film or of an episode in parts keeps its name with a reason of its own, and
     * never with the catch-all that says the template gave no name.
     */
    public function testAPartThatKeepsItsNameSaysSo(): void
    {
        $skip = new \ReflectionMethod(RenameFiles::class, 'templateSkip');
        foreach (['Each part of a multi-part film keeps its name.', 'Each part of an episode in parts keeps its name.'] as $reason) {
            $taskSkip = $skip->invoke(null, $reason);
            self::assertInstanceOf(\App\Tasks\Batch\Results\TaskSkip::class, $taskSkip);
            self::assertSame(rtrim($reason, '.'), $taskSkip->reason);
            self::assertSame([], $taskSkip->details, 'The catch-all repeats the reason as a detail.');
        }
    }

    /** The record of shortened names, which an Undo hands on to each name it puts back. */
    private static function shortenedNamesThatPutBack(): \App\Library\Rename\ShortenedFileNameRepository
    {
        $names = self::createStub(\App\Library\Rename\ShortenedFileNameRepository::class);
        $names->method('putBack')->willReturn(\App\Core\Models\Result::success());
        $names->method('putBackTogether')->willReturn(\App\Core\Models\Result::success());

        return $names;
    }
}

/**
 * Hands the task a fixed context map, the way the loader would for ids it found.
 *
 * The map is read per call rather than captured, so a test can run one task object over
 * two plans and give each its own contexts.
 */
final class FixedTemplateContextSource implements TemplateContextSource
{
    /** @param \Closure(): array<int, TemplateContext> $contexts */
    public function __construct(private \Closure $contexts) {}

    #[\Override]
    public function load(array $mediaFileIds, ?array $fieldKeys = null): Result
    {
        $available = ($this->contexts)();
        $found = [];
        foreach ($mediaFileIds as $id) {
            if (isset($available[$id])) {
                $found[$id] = $available[$id];
            }
        }

        return Result::successWithArray($found, 'Fixed contexts.');
    }
}
