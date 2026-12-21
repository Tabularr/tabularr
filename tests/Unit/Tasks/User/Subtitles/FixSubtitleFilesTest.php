<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Cli\TaskOptionArgParser;
use App\Config\Config;
use App\Core\Files\HardLinkCount;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\WriteRefusal;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\HardLinkPolicy;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Fixing\SubFixerRunner;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTuning;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLayout;
use App\MediaProcessing\Subtitles\SubtitleLine;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsHardLinkGuard;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\SubFixerPipelines;
use Tests\Support\Subtitles\FixPreviewFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Unit\MediaProcessing\Subtitles\Fixing\SubFixerGoldenTest;

/**
 * The SubFixer task.
 *
 * The pipeline itself is frozen by SubFixerGoldenTest, so this covers the task's own
 * decisions: that its options reach the pipeline, that it installs through the app's
 * trash dir, that it can tell "fixed something" from "already fine", and, in
 * {@see testTheTaskWritesTheGoldenBytes}, that it writes the bytes SubFixerGoldenTest holds.
 *
 * The runner and the mapper are REAL here. Mocking them would leave the cross-check
 * asserting that a stub returns what the stub was told to return.
 */
#[AllowMockObjectsWithoutExpectations]
final class FixSubtitleFilesTest extends TestCase
{
    use BuildsHardLinkGuard;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;

    /**
     * Advanced One-Line Reshape matches the 'defaults' goldens, which hold a run that cleans nothing.
     */
    private const array ONE_LINE_OPTIONS = [...FixBuiltInPresets::ONE_LINE_RESHAPE, 'clean_first' => false];

    /**
     * The defaults leave 01-sdh.srt as it is, because it holds no mistake. Its cues are short,
     * so extending them gives each test of what a write does a change to write.
     */
    private const array FIXING_OPTIONS = ['clean_first' => false, 'extend_short_lines' => true];

    /** @var Config&Stub */
    private Config $config;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    /**
 * Mocked: install() calls recordInPlaceEdit() so the batch orchestrator learns the
 * sidecar was rewritten. What matters to these tests is the fixed TEXT on disk, not
 * the bookkeeping; the recording itself is pinned in SubtitlesWorkflowTest.
 *
 * @var FileInstaller&Stub
 */
    private FileInstaller $fileInstaller;

    private string $tempDir = '';
    private string $trashDir = '';
    /** The backup path the task handed to FileInstaller::recordInPlaceEdit(). */
    private ?string $recordedBackupPath = null;

    /**
 * The run's options, seeded per test through {@see givenTaskOptions()}.
 *
 * A real holder, not a stub. Two tests here run the task twice with different
 * options, and `->method('getTaskOptions')->willReturn(...)` a second time does NOT
 * replace the first stub. PHPUnit appends a matcher and the earliest still wins, so
 * both passed for the wrong reason until this stopped being a re-stub.
 * TaskRunOptions::initialize() replaces wholesale, which is the semantics those
 * tests wanted all along.
 */
    private TaskRunOptions $taskRunOptions;
    private RunOptions $runOptions;
    private OutputTempPathProvider $outputTempPathProvider;
    private SubtitleCleaner $subtitleCleaner;
    private SubtitleFilePlanAdmission $planAdmission;
    private ?HardLinkGuard $guard = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('subfixer-task') . '/subfixer-task';
        $this->trashDir = $this->tempDir . '/trash';
        mkdir($this->trashDir, 0777, true);

        $this->config = self::createStub(Config::class);
        $this->runOptions = new RunOptions([]);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->config->method('getTrashDir')->willReturn($this->trashDir);
        $this->taskRunOptions = new TaskRunOptions();
        $this->logger = self::createStub(LoggerInterface::class);
        $this->fileInstaller = self::createStub(FileInstaller::class);
        $this->fileInstaller->method('recordInPlaceEdit')->willReturnCallback(
            function (TaskRunFile $item, ?string $backupPath = null): Result {
                $this->recordedBackupPath = $backupPath;
                return Result::success();
            },
        );
        $this->outputTempPathProvider = self::createStub(OutputTempPathProvider::class);
        $this->outputTempPathProvider->method('forSource')->willReturnCallback(
            fn(string $source, ?string $extension = null): Result => Result::successWithString($this->tempDir . ($extension === null ? '/staged.srt' : '/working.' . $extension)),
        );
        $this->subtitleCleaner = self::createStub(SubtitleCleaner::class);
        $this->planAdmission = SubtitleFilePlanAdmissionFactory::withoutPlan();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            self::removeTree($this->tempDir);
        }

        parent::tearDown();
    }

    /**
     * A file the task fixes holds the golden text with the input's byte order mark and line
     * endings, and the original is archived.
     *
     * The goldens are what SubFixer writes, which is Unix line endings with no byte order mark,
     * and the task gives the input's layout back, so `07-crlf-bom.srt` keeps both. A flag
     * mapped wrong, or a write that changes the text, fails here.
     */
    #[DataProvider('fixtureProvider')]
    public function testTheTaskWritesTheGoldenBytes(string $fixture): void
    {
        $path = $this->copyFixture($fixture);
        $this->givenTaskOptions(self::ONE_LINE_OPTIONS);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), 'processItem failed: ' . $result->getMessage());

        $golden = file_get_contents(SubFixerGoldenTest::goldenPathFor('defaults', $fixture));
        self::assertIsString($golden);
        self::assertStringEqualsFile(
            $path,
            SubtitleLayout::of((string) file_get_contents(SubFixerGoldenTest::inputPath($fixture)))->applyTo($golden),
            'The task wrote different bytes than the golden holds for ' . $fixture . '.',
        );
        self::assertFileEquals(
            SubFixerGoldenTest::inputPath($fixture),
            $this->trashDir . '/' . basename($fixture, '.srt') . '.ORIGINAL.srt',
        );
    }

    /** A plan run fixes the file it names to the same bytes a Task Picker run writes. */
    public function testAPlanRunFixesThePlannedFileToTheGoldenBytes(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $this->givenTaskOptions(self::ONE_LINE_OPTIONS);
        $this->givenPlan([$path]);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertTrue($result->getValue()->changed);
        self::assertStringEqualsFile(SubFixerGoldenTest::goldenPathFor('defaults', '01-sdh.srt'), (string) file_get_contents($path));
    }

    /**
     * A plan that holds an edited cue writes the person's text for it, keeps every other fix, and
     * keeps the original in the trash.
     */
    public function testAPlanRunWritesTheEditedCueAsThePersonWroteIt(): void
    {
        $path = $this->copyFixture('05-too-fast.srt');
        $this->givenTaskOptions(self::ONE_LINE_OPTIONS);
        $identity = '1000:' . hash('sha256', 'He said he would never agree to any of it.');
        $this->givenPlan([$path], [], [$identity => 'He said no.']);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
        $written = (string) file_get_contents($path);
        self::assertStringStartsWith("1\n00:00:01,000 --> 00:00:01,600\nHe said no.\n\n", $written);
        self::assertStringNotContainsString('never agree', $written);
        self::assertFileEquals(SubFixerGoldenTest::inputPath('05-too-fast.srt'), $this->trashDir . '/05-too-fast.ORIGINAL.srt');
    }

    /** A file the plan does not name is skipped and left as it was. */
    public function testAPlanRunSkipsAFileThePlanDoesNotName(): void
    {
        $planned = $this->copyFixture('01-sdh.srt');
        $other = $this->copyFixture('01-sdh.srt', 'other.en.srt');
        $this->givenTaskOptions(['clean_first' => false]);
        $this->givenPlan([$planned]);

        $result = $this->newTask()->processItem(new TaskRunFile($other));

        $this->assertSkippedWith($result, 'Not named by the plan');
        self::assertSame('Skipped ' . basename($other) . ': Not named by the plan.', $result->getMessage());
        self::assertSame(\App\Core\Models\LogLevel::Info, $result->getLogLevel());
        self::assertSame(\App\Core\Logging\LogChannel::SUBFIXER, $result->getCategory());
        self::assertFileEquals(SubFixerGoldenTest::inputPath('01-sdh.srt'), $other);
    }

    /** A file whose bytes changed after the preview is refused, with the reason in its report. */
    public function testAPlanRunRefusesAFileThatChangedAfterItsPreview(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $this->givenTaskOptions(['clean_first' => false]);
        $this->givenPlan([$path]);
        file_put_contents($path, "
", FILE_APPEND);
        clearstatcache();
        $changed = (string) file_get_contents($path);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        $this->assertSkippedWith($result, basename($path) . ' changed after ' . NameMark::of('Edit Subtitles') . ' read it, so it was left as it is. Open it in ' . NameMark::of('Edit Subtitles') . ' again');
        self::assertSame($changed, file_get_contents($path));
    }

    /** Fix has no per-line choice, so an entry carrying Keep or Remove choices is refused. */
    public function testAPlanEntryWithLineChoicesIsRefused(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $this->givenTaskOptions(['clean_first' => false]);
        $this->givenPlan([$path], ['1000:abc' => 'keep']);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        $this->assertSkippedWith($result, 'Cue choices are not accepted by this task');
        self::assertFileEquals(SubFixerGoldenTest::inputPath('01-sdh.srt'), $path);
    }

    /**
     * The fingerprint is checked before the line choices, so a file that changed after its
     * preview gives that reason even when its entry also carries line choices.
     */
    public function testAChangedFileWithLineChoicesIsRefusedAsChanged(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $this->givenTaskOptions(['clean_first' => false]);
        $this->givenPlan([$path], ['1000:abc' => 'keep']);
        file_put_contents($path, "\n", FILE_APPEND);
        clearstatcache();

        $this->assertSkippedWith($this->newTask()->processItem(new TaskRunFile($path)), basename($path) . ' changed after ' . NameMark::of('Edit Subtitles') . ' read it, so it was left as it is. Open it in ' . NameMark::of('Edit Subtitles') . ' again');
    }

    public function testFixSubtitleFilesDeclaresTheSubtitleFilePlanAndStillRunsWithoutOne(): void
    {
        $attribute = (new \ReflectionClass(FixSubtitleFiles::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertSame(SubtitleFilePlan::class, $attribute->planClass);
        self::assertFalse($attribute->requiresPlan);
    }

    /**
     * A run stopped after its copy of the original reached the trash and before the fixed file
     * replaced the original leaves that copy. The next run takes it as its own copy and makes
     * no second one, and records it so the fix can be restored.
     */
    public function testACopyAStoppedRunLeftInTheTrashIsTakenAndNotCopiedAgain(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        touch($path, 1_700_000_000);
        $left = $this->trashDir . '/01-sdh.ORIGINAL.srt';
        copy($path, $left);
        touch($left, 1_700_000_000);
        $this->givenTaskOptions(self::FIXING_OPTIONS);
        $item = new TaskRunFile($path);

        $result = $this->newTask()->processItem($item);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['01-sdh.ORIGINAL.srt'], array_values(array_diff(scandir($this->trashDir) ?: [], ['.', '..'])));
        self::assertStringEqualsFile($left, (string) file_get_contents(SubFixerGoldenTest::inputPath('01-sdh.srt')));
        self::assertNotSame(file_get_contents($left), file_get_contents($path), 'The subtitle was fixed.');
        self::assertSame($left, $this->recordedBackupPath);
        $recorded = $item->getItemDataValue('__trash_files');
        self::assertIsArray($recorded);
        self::assertIsArray($recorded[0] ?? null);
        self::assertSame('01-sdh.ORIGINAL.srt', $recorded[0]['filename'] ?? null);
    }

    public function testAFixedFileIsReportedAsChangedAndTheOriginalIsArchived(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $this->givenTaskOptions(self::FIXING_OPTIONS);
        $item = new TaskRunFile($path);

        $result = $this->newTask()->processItem($item);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate, 'A changed sidecar asks for the update ticks of the run.');
        self::assertSame('Fixed the subtitle', $outcome->report?->summary);

        // Archived into the app's trash dir.
        $archived = glob($this->trashDir . '/01-sdh.ORIGINAL.srt') ?: [];
        self::assertCount(1, $archived, 'The original was not archived to the app trash dir.');
        self::assertStringEqualsFile(
            $archived[0],
            (string) file_get_contents(SubFixerGoldenTest::inputPath('01-sdh.srt')),
            'The archive must be the ORIGINAL bytes, not the fixed ones.',
        );

        // ...and recorded, so the run is restorable exactly like a SubCleaner run.
        self::assertSame(
            [['role' => 'original_subtitle', 'filename' => basename($archived[0]), 'track' => null, 'original_path' => \App\Core\Utils\PathNormalizer::normalize($path), 'track_info' => null]],
            $item->getItemDataValue('__trash_files') ?? null,
        );
        // The installer is told where the archive is, so the superseded row records it and
        // Restore original can find a file whose name differs from the sidecar's.
        self::assertSame($archived[0], $this->recordedBackupPath);
    }

    public function testEditACopyLeavesTheSubtitlesOtherNameWithTheOriginal(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $otherName = $this->linkedName($path);
        $this->guard = $this->hardLinkGuard(HardLinkPolicy::Copy, $this->tempDir);
        $this->givenTaskOptions(self::FIXING_OPTIONS);
        $item = new TaskRunFile($path);

        $result = $this->newTask()->processItem($item);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $original = (string) file_get_contents(SubFixerGoldenTest::inputPath('01-sdh.srt'));
        self::assertStringEqualsFile($otherName, $original);
        self::assertNotSame($original, file_get_contents($path));
        self::assertSame(1, HardLinkCount::of($path));
        self::assertSame(strlen($original), $item->getBrokenHardLinkBytes());
    }

    public function testSkipDefersAHardLinkedSubtitleAndLeavesBothNames(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $otherName = $this->linkedName($path);
        $this->guard = $this->hardLinkGuard(HardLinkPolicy::Skip, $this->tempDir);
        $this->givenTaskOptions(self::FIXING_OPTIONS);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFileInUseNoOp(), $result->getMessage());
        self::assertSame(FileUseCause::HardLink, $result->getFailureReason());
        self::assertSame(2, HardLinkCount::of($path));
        self::assertStringEqualsFile($otherName, (string) file_get_contents(SubFixerGoldenTest::inputPath('01-sdh.srt')));
        self::assertSame([], glob($this->trashDir . '/*.srt') ?: [], 'A skipped file is not archived.');
    }

    /** A refused edit in place reports the refusal as the file's summary and leaves the subtitle as it was. */
    public function testARefusedEditInPlaceLeavesTheSubtitleAndSaysWhy(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $this->guard = $this->outsideLibrariesGuard('The subtitle is a link to a file outside every library.');
        $this->givenTaskOptions(self::FIXING_OPTIONS);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertSame('The subtitle is a link to a file outside every library.', $result->getMessage());
        self::assertSame(WriteRefusal::OutsideLibraries, $result->getFailureReason());
        self::assertStringEqualsFile($path, (string) file_get_contents(SubFixerGoldenTest::inputPath('01-sdh.srt')));
        self::assertSame([], glob($this->trashDir . '/*.srt') ?: [], 'A refused file is not archived.');
    }

    public function testAutoAcceptOffStagesARewrittenCopyAndKeepsTheOriginal(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $original = (string) file_get_contents($path);
        $this->runOptions->setScriptDefaults(['finished_output' => 'always-wait']);
        $this->givenTaskOptions(self::ONE_LINE_OPTIONS);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isStaged());
        self::assertSame(StagedFileRole::InPlace, $outcome->stagedFiles[0]->role);
        self::assertSame($original, file_get_contents($path));
        self::assertStringEqualsFile(
            $outcome->stagedFiles[0]->tempPath,
            (string) file_get_contents(SubFixerGoldenTest::goldenPathFor('defaults', '01-sdh.srt')),
        );
        self::assertSame([], glob($this->trashDir . '/*') ?: []);
    }

    public function testStagingChecksTheOriginalNameBeforeCleaning(): void
    {
        $path = $this->copyFixture('01-sdh.srt', 'Episode.fr.srt');
        $this->runOptions->setScriptDefaults(['finished_output' => 'always-wait']);
        $this->givenTaskOptions([...self::FIXING_OPTIONS, 'clean_first' => true]);
        $cleaner = $this->createMock(SubtitleCleaner::class);
        $cleaner->expects($this->once())
            ->method('languageSkipResult')
            ->with(self::callback(static fn(SubtitleFile $file): bool => $file->getRealPath() === $path))
            ->willReturn(Result::noOp('French subtitle is not cleaned.'));
        $cleaner->expects($this->never())->method('cleanSubtitle');
        $this->subtitleCleaner = $cleaner;

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->isStaged());
    }

    /**
 * Running the task twice must not report a second change. SubFixer is not idempotent
 * by construction. It rewrites whatever it is given. So this is a real property to
 * pin, and it is what stops every scheduled run marking every file "changed".
 */
    public function testAnAlreadyFixedFileIsANoOpRatherThanAChange(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $this->givenTaskOptions(self::FIXING_OPTIONS);
        $task = $this->newTask();

        self::assertTrue($task->processItem(new TaskRunFile($path))->isSuccess());
        $before = (string) file_get_contents($path);

        $second = $task->processItem(new TaskRunFile($path));

        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertInstanceOf(ProcessOutcome::class, $second->getValue());
        self::assertFalse($second->getValue()->changed);
        self::assertSame('The subtitle needs no fix', $second->getValue()->report?->summary);
        self::assertStringEqualsFile($path, $before, 'A no-op run must not touch the file.');
        self::assertCount(
            1,
            glob($this->trashDir . '/*.ORIGINAL.*') ?: [],
            'A no-op run must not archive anything.',
        );
    }

    /**
     * The fixer works on a staged copy, whose name says no language, so the task hands it the
     * sidecar's own name: a German sidecar keeps its l' whatever its text reads as, and a Middle
     * English one takes the English repairs.
     */
    public function testTheEnglishRepairsFollowTheSidecarsOwnName(): void
    {
        $text = "1\n00:00:01,000 --> 00:00:04,000\nl'm going home now.\n\n2\n00:00:05,000 --> 00:00:08,000\nWhere is the station?\n";
        $german = $this->tempDir . '/Episode.de.srt';
        $middleEnglish = $this->tempDir . '/Episode.enm.srt';
        file_put_contents($german, $text);
        file_put_contents($middleEnglish, $text);
        $this->givenTaskOptions(['clean_first' => false]);

        self::assertTrue($this->newTask()->processItem(new TaskRunFile($german))->isSuccess());
        self::assertTrue($this->newTask()->processItem(new TaskRunFile($middleEnglish))->isSuccess());

        self::assertStringContainsString("l'm going home", (string) file_get_contents($german));
        self::assertStringContainsString("I'm going home", (string) file_get_contents($middleEnglish));
    }

    /** Options must reach the pipeline, or the whole form is decoration. */
    public function testAnOptionActuallyChangesTheOutput(): void
    {
        $withDefaults = $this->copyFixture('01-sdh.srt');
        $this->givenTaskOptions(['clean_first' => false]);
        self::assertTrue($this->newTask()->processItem(new TaskRunFile($withDefaults))->isSuccess());

        $withOption = $this->copyFixture('01-sdh.srt', 'second-01-sdh.srt');
        $this->givenTaskOptions(['clean_first' => false, 'parenthesis_to_sdh' => true]);
        self::assertTrue($this->newTask()->processItem(new TaskRunFile($withOption))->isSuccess());

        self::assertNotSame(
            (string) file_get_contents($withDefaults),
            (string) file_get_contents($withOption),
            'parenthesis_to_sdh made no difference — the option never reached the pipeline.',
        );
    }

    /** Clean Before Fixing drives the in-process cleaner on the working copy, never an exec(). */
    public function testSubcleanerOptionRunsTheAppsCleanerInProcess(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $this->givenTaskOptions(['clean_first' => true]);
        $cleaner = $this->createMock(SubtitleCleaner::class);
        $cleaner->expects(self::once())
            ->method('cleanSubtitle')
            ->with(self::callback(fn(SubtitleFile $file): bool => $file->getRealPath() === $this->tempDir . '/staged.srt'))
            ->willReturn(Result::noOp('already clean'));
        $this->subtitleCleaner = $cleaner;

        self::assertTrue($this->newTask()->processItem(new TaskRunFile($path))->isSuccess());
    }

    /**
     * The language gate reaches that in-process cleaner, and reads the source's name. It
     * belongs to the cleaning step alone: fixing timing and formatting is language-neutral,
     * and the fixer still runs over a subtitle in any language.
     */
    public function testTheLanguageGateReachesTheInProcessCleaner(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $this->givenTaskOptions(['clean_first' => true, 'cleaning_languages' => []]);

        $received = null;
        $cleaner = $this->createMock(SubtitleCleaner::class);
        $cleaner->expects(self::once())
            ->method('languageSkipResult')
            ->willReturnCallback(function (SubtitleFile $file, ?SubtitleCleaningOptions $options) use (&$received, $path): ?Result {
                self::assertSame($path, $file->getRealPath());
                $received = $options;

                return null;
            });
        $cleaner->method('cleanSubtitle')->willReturn(Result::noOp('already clean'));
        $this->subtitleCleaner = $cleaner;

        self::assertTrue($this->newTask()->processItem(new TaskRunFile($path))->isSuccess());
        self::assertInstanceOf(SubtitleCleaningOptions::class, $received);
        self::assertSame([], $received->languages);
    }

    public function testSubcleanerOptionOffSkipsTheCleaner(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $this->givenTaskOptions(['clean_first' => false]);
        $cleaner = $this->createMock(SubtitleCleaner::class);
        $cleaner->expects(self::never())->method('languageSkipResult');
        $cleaner->expects(self::never())->method('cleanSubtitle');
        $this->subtitleCleaner = $cleaner;

        self::assertTrue($this->newTask()->processItem(new TaskRunFile($path))->isSuccess());
    }

    /**
     * A clean that changed the file is a change, even when SubFixer then finds nothing
     * left to fix. Otherwise the task would report "unchanged" over a file it rewrote.
     */
    public function testACleanOnlyChangeIsStillReportedAsChanged(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $this->givenTaskOptions(self::FIXING_OPTIONS);
        // Pre-fix it, so SubFixer itself has nothing to do on the run below.
        self::assertTrue($this->newTask()->processItem(new TaskRunFile($path))->isSuccess());
        $fixed = (string) file_get_contents($path);
        // The flat trash names one archive per file, and the run below archives again.
        array_map(unlink(...), glob($this->trashDir . '/*') ?: []);
        file_put_contents($path, $fixed . "\n999\n02:00:00,000 --> 02:00:03,000\nSubtitles by an advertiser\n");

        $this->givenTaskOptions([...self::FIXING_OPTIONS, 'clean_first' => true]);
        $this->subtitleCleaner = $this->cleanerThatWrites($fixed);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed, 'The cleaner changed the file, so the item changed.');
        self::assertSame('Cleaned the subtitle', $outcome->report?->summary);
        self::assertStringEqualsFile($path, $fixed);
    }

    /**
     * With Subtitle Cleaning on, the fix holds an output whose clean removed a cue at exactly the
     * Removal Score Threshold under Wait When Unsure, with the reason Clean Subtitle Files gives,
     * so the same cleaner holds the same cue whichever task ran it.
     */
    public function testWaitWhenUnsureHoldsAFixWhoseCleanRemovedACueAtTheThreshold(): void
    {
        [$path, $fixed] = $this->fileWithAnAdCue();
        $before = (string) file_get_contents($path);
        $this->runOptions->setScriptDefaults(['finished_output' => 'wait-when-unsure']);
        $this->givenTaskOptions([...self::FIXING_OPTIONS, 'clean_first' => true]);
        $this->subtitleCleaner = $this->cleanerThatWrites($fixed, 'Subtitles by an advertiser', 7200.0);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isStaged());
        self::assertSame(StagedFileRole::InPlace, $outcome->stagedFiles[0]->role);
        $threshold = (new SubFixerTaskOptionsMapper())->cleaningOptions([...self::FIXING_OPTIONS, 'clean_first' => true])->purgeThreshold;
        self::assertSame(
            NameMark::of('Finished Output') . ' is ' . NameMark::of('Wait When Unsure') . ', and the cleaner removed the cue at 2:00:00, "Subtitles by an advertiser", whose score is exactly the Removal Score Threshold of '
            . $threshold . ' points, so the fixed subtitle waits in ' . NameMark::of('Staged Files') . '.',
            $outcome->reviewReason,
        );
        self::assertStringEqualsFile($path, $before);
        self::assertStringEqualsFile($outcome->stagedFiles[0]->tempPath, $fixed);
    }

    public function testWaitWhenUnsureInstallsAFixWhoseCleanRemovedNoCueAtTheThreshold(): void
    {
        [$path, $fixed] = $this->fileWithAnAdCue();
        $this->runOptions->setScriptDefaults(['finished_output' => 'wait-when-unsure']);
        $this->givenTaskOptions([...self::FIXING_OPTIONS, 'clean_first' => true]);
        $this->subtitleCleaner = $this->cleanerThatWrites($fixed);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertFalse($outcome->isStaged());
        self::assertNull($outcome->reviewReason);
        self::assertStringEqualsFile($path, $fixed);
    }

    /**
     * A subtitle already fixed with an ad cue added at its end, and the fixed text without it.
     *
     * @return array{string, string}
     */
    private function fileWithAnAdCue(): array
    {
        $path = $this->copyFixture('01-sdh.srt');
        $this->givenTaskOptions(self::FIXING_OPTIONS);
        self::assertTrue($this->newTask()->processItem(new TaskRunFile($path))->isSuccess());
        $fixed = (string) file_get_contents($path);
        array_map(unlink(...), glob($this->trashDir . '/*') ?: []);
        file_put_contents($path, $fixed . "\n999\n02:00:00,000 --> 02:00:03,000\nSubtitles by an advertiser\n");

        return [$path, $fixed];
    }

    public function testACleanerFailureFailsTheItemAndLeavesTheFileAlone(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $before = (string) file_get_contents($path);
        $this->givenTaskOptions(['clean_first' => true]);
        $cleaner = self::createStub(SubtitleCleaner::class);
        $cleaner->method('cleanSubtitle')->willReturn(Result::fileSystemFailure('disk is on fire'));
        $this->subtitleCleaner = $cleaner;

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertStringEqualsFile($path, $before);
    }

    /**
     * A fix that would leave no cue is refused, and the file stays as it was, as the
     * preview shows it. The fix runs on the working copy, so nothing reached the file.
     */
    public function testAFixThatWouldLeaveNoCueLeavesTheFileAsItWas(): void
    {
        $path = $this->tempDir . '/short.en.srt';
        $before = "1\n00:00:01,000 --> 00:00:03,000\n:)\n";
        file_put_contents($path, $before);
        $this->givenTaskOptions(['clean_first' => false, 'restyle_text' => true]);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('empty subtitle', FileReport::failure($result)->details[0]->text);
        self::assertStringEqualsFile($path, $before);
        self::assertSame([], glob($this->trashDir . '/*') ?: []);
    }

    /**
     * A WebVTT file is fixed and written back as WebVTT: its header and the lines below it, its
     * STYLE, REGION, and NOTE blocks, and a cue's identifier and settings stay, and its times keep
     * their dots. Fixed as SRT text, it lost its header and its players.
     */
    public function testAWebVttFileIsWrittenBackAsWebVtt(): void
    {
        $path = $this->tempDir . '/show.en.vtt';
        file_put_contents($path, "WEBVTT - Show\nKind: captions\nLanguage: en\n\n"
            . "STYLE\n::cue { color: yellow; }\n\n"
            . "REGION\nid:top\nwidth:40%\n\n"
            . "NOTE Made for the test.\n\n"
            . "intro\n00:00:01.000 --> 00:00:03.000 align:start line:10%\nl'm here.\n\n"
            . "00:00:05.000 --> 00:00:07.500\nWe stay & wait.\n\n"
            . "NOTE The last cue follows.\n\n"
            . "outro\n00:01:05.000 --> 00:01:07.000 region:top\nGoodbye.\n");
        $this->givenTaskOptions(['clean_first' => false]);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame("WEBVTT - Show\nKind: captions\nLanguage: en\n\n"
            . "STYLE\n::cue { color: yellow; }\n\n"
            . "REGION\nid:top\nwidth:40%\n\n"
            . "NOTE Made for the test.\n\n"
            . "intro\n00:00:01.000 --> 00:00:03.000 align:start line:10%\nI'm here.\n\n"
            . "00:00:05.000 --> 00:00:07.500\nWe stay &amp; wait.\n\n"
            . "NOTE The last cue follows.\n\n"
            . "outro\n00:01:05.000 --> 00:01:07.000 region:top\nGoodbye.\n", file_get_contents($path));
    }

    /**
     * A fixed WebVTT file waits as WebVTT when its output waits. The SRT copy of its cues lies in the
     * same `.tmp` folder as the waiting output, and the provider takes that folder away when the
     * last path it gave out there is released, so the copy is released only once the output is
     * written.
     */
    public function testAWaitingWebVttFixIsStagedAsWebVtt(): void
    {
        $path = $this->tempDir . '/show.en.vtt';
        file_put_contents($path, "WEBVTT\n\nNOTE Kept.\n\n00:00:01.000 --> 00:00:03.000 align:start\nl'm here.\n");
        $this->runOptions->setScriptDefaults(['finished_output' => 'always-wait']);
        $this->givenTaskOptions(['clean_first' => false]);
        $tmp = $this->tempDir . '/.tmp';
        $this->outputTempPathProvider = self::createStub(OutputTempPathProvider::class);
        $this->outputTempPathProvider->method('forSource')->willReturnCallback(static function (string $source, ?string $extension = null) use ($tmp): Result {
            if (!is_dir($tmp)) {
                mkdir($tmp);
            }

            return Result::successWithString($tmp . ($extension === null ? '/staged.vtt' : '/working.' . $extension));
        });
        // As the provider does: the folder goes once nothing it holds is left in it.
        $this->outputTempPathProvider->method('release')->willReturnCallback(static function (string $released): void {
            @rmdir(dirname($released));
        });

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isStaged());
        self::assertSame("WEBVTT\n\nNOTE Kept.\n\n00:00:01.000 --> 00:00:03.000 align:start\nI'm here.\n", file_get_contents($outcome->stagedFiles[0]->tempPath));
        self::assertFileDoesNotExist($tmp . '/working.srt');
    }

    /**
     * A subtitle that is neither SRT nor WebVTT, such as an ASS file a person added to the
     * extensions, is left with the sentence that says what Fix works on and which task converts
     * it, rather than the refusal of a fix that would leave an empty subtitle.
     */
    public function testAnAssFileIsLeftWithTheFormatsFixWorksOn(): void
    {
        $path = $this->tempDir . '/show.en.ass';
        $before = "[Script Info]\nScriptType: v4.00+\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:03.00,Default,,0,0,0,,Hello there.\n";
        file_put_contents($path, $before);

        $this->assertSkippedWith(
            $this->newTask()->processItem(new TaskRunFile($path)),
            NameMark::fromStars('*Fix Subtitle Files* works on SRT and WebVTT files, so the ASS file was left as it is. *Convert Subtitle Files* makes an SRT file of it'),
        );
        self::assertStringEqualsFile($path, $before);
    }

    /** A fix that keeps 5 of 12 cues is refused by count, and the file stays as it was. */
    public function testAFixThatKeepsLessThanHalfTheCuesLeavesTheFileAsItWas(): void
    {
        $path = $this->tempDir . '/collapse.en.srt';
        $before = '';
        for ($n = 1; $n <= 12; $n++) {
            $before .= sprintf("%d
00:%02d:01,000 --> 00:%02d:02,500
%s

", $n, $n, $n, $n <= 5 ? 'Line ' . $n : ':)');
        }
        file_put_contents($path, $before);
        $this->givenTaskOptions(['clean_first' => false, 'restyle_text' => true]);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertSame("Refusing to write the fixed subtitle
The fix would keep 5 of 12 cues.", FileReport::failure($result)->details[0]->text);
        self::assertStringEqualsFile($path, $before);
    }

    /**
     * A clean that leaves one cue still fixes it, as Fix Embedded Subtitles fixes the same
     * subtitle as a track. A forced subtitle of one sign is fixed this way.
     */
    public function testAFixThatLeavesOneCueWritesIt(): void
    {
        $oneCue = "1\n00:00:01,000 --> 00:00:01,300\nHello there.\n";
        $path = $this->tempDir . '/short.en.srt';
        file_put_contents($path, $oneCue . "\n2\n00:00:05,000 --> 00:00:07,000\nSubtitles by an advertiser\n");
        $this->givenTaskOptions(['clean_first' => true, 'extend_short_lines' => true]);
        $this->subtitleCleaner = $this->cleanerThatWrites($oneCue);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString("00:00:01,000 --> 00:00:02,000\nHello there.", (string) file_get_contents($path));
    }

    /** A file that is gone fails its own item, and the worker goes on. */
    public function testAMissingFileIsAFailureRatherThanAKilledWorker(): void
    {
        $this->givenTaskOptions(['clean_first' => false]);

        $result = $this->newTask()->processItem(new TaskRunFile($this->tempDir . '/does-not-exist.srt'));

        self::assertTrue($result->isFailure());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function filesWithoutSubtitles(): iterable
    {
        yield 'no bytes' => ['', false];
        yield 'no bytes, cleaned first' => ['', true];
        yield 'a byte order mark alone' => ["\xEF\xBB\xBF", false];
        yield 'text with no cue' => ["held by another show\n", false];
        yield 'text with no cue, cleaned first' => ["held by another show\n", true];
    }

    /**
     * A file that holds no cue has nothing to fix, so it is skipped with that reason and is
     * neither archived nor staged, where it was reported as an error.
     */
    #[DataProvider('filesWithoutSubtitles')]
    public function testAFileThatHoldsNoSubtitlesIsSkipped(string $text, bool $cleanFirst): void
    {
        $path = $this->tempDir . '/empty.en.srt';
        file_put_contents($path, $text);
        $this->givenTaskOptions(['clean_first' => $cleanFirst]);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        $this->assertSkippedWith($result, 'The file holds no subtitles');
        self::assertSame([$text, [], false], [file_get_contents($path),
            glob($this->trashDir . '/*') ?: [], is_file($this->tempDir . '/staged.srt')]);
    }

    public function testACleanerThatDeletesEveryCueLeavesTheOriginalAndReleasesTheWorkingCopy(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $before = file_get_contents($path);
        $this->givenTaskOptions(['clean_first' => true]);
        $this->subtitleCleaner = $this->cleanerThatWrites('');

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertSame([true, $before, [], false], [$result->isFailure(), file_get_contents($path),
            glob($this->trashDir . '/*') ?: [], is_file($this->tempDir . '/staged.srt')]);
    }

    public function testTheWorkingPathFailureIsReturnedBeforeCreatingAnArchive(): void
    {
        $path = $this->copyFixture('01-sdh.srt');
        $before = file_get_contents($path);
        $this->givenTaskOptions(['clean_first' => false]);
        $provider = self::createStub(OutputTempPathProvider::class);
        $provider->method('forSource')->willReturn(Result::fileSystemFailure('No staging directory.'));
        $this->outputTempPathProvider = $provider;

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertSame([true, 'Could not stage the subtitle', $before, []], [$result->isFailure(), $result->getMessage(),
            file_get_contents($path), glob($this->trashDir . '/*') ?: []]);
    }

    /** The task engine finds tasks by attribute; a wrong id or category hides it. */
    public function testTheTaskIsDiscoverableAndConfigurable(): void
    {
        $attributes = (new \ReflectionClass(FixSubtitleFiles::class))->getAttributes(Task::class);
        self::assertCount(1, $attributes);

        $task = $attributes[0]->newInstance();
        self::assertInstanceOf(Task::class, $task);

        self::assertSame(TaskKeys::of(FixSubtitleFiles::class), $task->key);
        self::assertSame('Fix Subtitle Files', $task->label);
        self::assertSame('subtitles', $task->category);
        self::assertTrue($task->stagesOutput);
        self::assertTrue($task->mutatesFiles, 'SubFixer edits the original in place.');
        self::assertTrue($task->resolvesSidecars, 'A Servarr webhook hands over the video path.');
        self::assertSame(['srt', 'vtt'], $task->defaults['include_extensions'] ?? null, 'The task writes a WebVTT file back, so a run with the defaults finds one.');

        // Every toggle must be renderable AND pre-checked correctly, or the form lies about
        // how the task will run.
        $schemaKeys = array_column($task->optionsSchema, 'key');
        foreach (array_keys(SubFixerTaskOptionsMapper::TASK_DEFAULTS) as $key) {
            self::assertContains($key, $schemaKeys, $key . ' is a task option but is not in optionsSchema.');
            self::assertArrayHasKey($key, $task->defaults, $key . ' has no default, so the checkbox renders unchecked.');
        }

        // The picker reads String(f.type || "text") -- an entry without a type renders as
        // a text box, not a checkbox.
        foreach ($task->optionsSchema as $field) {
            self::assertIsArray($field);
            self::assertArrayHasKey('type', $field, 'An option is missing its type: ' . json_encode($field));
        }
    }

    /** Run Task opens on the switches most runs choose between, and Advanced holds the rest. */
    public function testTheMainFixesStayOpen(): void
    {
        $open = array_filter(FixSubtitleFiles::OPTIONS_SCHEMA, static fn(array $field): bool => ($field['folded'] ?? false) !== true);

        self::assertSame([
            'modify_lines',
            'merge_too_fast',
            'merge_repeating_lines',
            'merge_overlapping',
            'break_long_lines',
            'repair_timing',
            'extend_short_lines',
            'normalize_text',
            'restyle_text',
        ], array_column($open, 'key'));
        self::assertSame(['Mode', 'Merging', 'Wrapping', 'Timing', 'Text Rewrites'], array_values(array_unique(array_column($open, 'heading'))));
    }

    public function testTaskDefaultsMatchTheMapper(): void
    {
        $task = (new \ReflectionClass(FixSubtitleFiles::class))->getAttributes(Task::class)[0]->newInstance();
        self::assertInstanceOf(Task::class, $task);

        foreach (SubFixerTaskOptionsMapper::TASK_DEFAULTS as $key => $expected) {
            self::assertSame($expected, $task->defaults[$key] ?? null, 'Default for ' . $key . ' differs.');
        }
    }

    /** @return iterable<string, array{0: string}> */
    public static function fixtureProvider(): iterable
    {
        foreach (SubFixerGoldenTest::fixtures() as $fixture) {
            yield $fixture => [$fixture];
        }
    }

    /**
     * Seeds the worker's plan with entries dated by each file as it is now.
     *
     * @param list<string> $paths
     * @param array<string, 'keep'|'remove'> $lineOverrides
     * @param array<string, string> $cueEdits
     */
    private function givenPlan(array $paths, array $lineOverrides = [], array $cueEdits = []): void
    {
        clearstatcache();
        $plan = SubtitleFilePlan::fromArray([
            'version' => 1,
            'entries' => array_map(static fn(string $path): array => [
                'video_id' => 7,
                'path' => $path,
                'fingerprint' => ['size' => (int) filesize($path), 'mtime' => (int) filemtime($path)],
                'line_overrides' => $lineOverrides,
                'cue_edits' => $cueEdits,
            ], $paths),
        ]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $this->planAdmission = SubtitleFilePlanAdmissionFactory::forPlan($plan->getValue());
    }

    /** @param Result<mixed> $result */
    private function assertSkippedWith(Result $result, string $reason): void
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame($reason, $outcome->report?->summary);
    }

    /** @param array<string, mixed> $options */
    private function givenTaskOptions(array $options): void
    {
        $this->taskRunOptions->initialize($options);
    }

    /** The preview a plan that holds cues runs through, over the real cleaner and SubFixer. */
    private function fixPreview(): FixPreview
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('runOptions')->willReturn(new RunOptions([]));

        return (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview;
    }

    private function newTask(): FixSubtitleFiles
    {
        return new FixSubtitleFiles(
            $this->config,
            $this->logger,
            new ResultHandler($this->logger),
            new TaskRunFileFactory(),
            new SubFixerRunner(
                SubFixerPipelines::factory(),
                new ResultHandler($this->logger),
            ),
            new SubFixerTaskOptionsMapper(),
            $this->taskRunOptions,
            $this->fileInstaller,
            new FlatTrashPathProvider(fn(): string => $this->trashDir),
            $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice()),
            $this->outputTempPathProvider,
            $this->subtitleCleaner,
            $this->planAdmission,
            $this->guard ?? $this->unlinkedFileGuard(),
            $this->fixPreview(),
        );
    }

    /**
     * A cleaner that rewrites the working copy with the given text and reports a change, and with
     * `$atThreshold` records that it removed that cue, starting at `$start` seconds, with a score
     * of exactly the Removal Score Threshold.
     */
    private function cleanerThatWrites(string $text, ?string $atThreshold = null, float $start = 0.0): SubtitleCleaner
    {
        $cleaner = self::createStub(SubtitleCleaner::class);
        $cleaner->method('cleanSubtitle')->willReturnCallback(static function (SubtitleFile $file) use ($text, $atThreshold, $start): Result {
            file_put_contents($file->getRealPath(), $text);
            if ($atThreshold !== null) {
                $line = new SubtitleLine(new SubtitleCleanerLineData());
                $line->setText($atThreshold);
                $line->setStartTime($start);
                $file->getCleanerData()->addPurgeBlock($line);
                $file->getCleanerData()->addThresholdRemoval($line);
            }

            return Result::success('cleaned');
        });

        return $cleaner;
    }

    /** A second name for the file, as a torrent client seeding it would hold. */
    private function linkedName(string $path): string
    {
        $otherName = $this->tempDir . '/seeding-' . basename($path);
        if (!@link($path, $otherName)) {
            self::markTestSkipped('This filesystem makes no hard links.');
        }

        return $otherName;
    }

    private function copyFixture(string $fixture, ?string $as = null): string
    {
        $path = $this->tempDir . '/' . ($as ?? $fixture);
        copy(SubFixerGoldenTest::inputPath($fixture), $path);

        return $path;
    }

    /**
 * scandir(), not glob(): the trash archives are named ".ORIGINAL_..." and glob('*')
 * does not match dotfiles, so a glob-based clean-up leaves them behind and rmdir()
 * fails with "Directory not empty".
 */
    private static function removeTree(string $dir): void
    {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            is_dir($path) ? self::removeTree($path) : unlink($path);
        }
        rmdir($dir);
    }

    public function testADryRunUsesTheRealCleanersTextAndLeavesTheSourceAlone(): void
    {
        $path = $this->copyFixture('01-sdh.srt', 'Movie.en.srt');
        $before = (string) file_get_contents($path);
        $advert = "\n999\n02:00:00,000 --> 02:00:03,000\nSubtitles by www.opensubtitles.org\n";
        file_put_contents($path, $before . $advert);
        $original = (string) file_get_contents($path);
        $this->config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [, $this->subtitleCleaner] = SubtitleCleanerFactory::pipeline($this->config, self::createStub(DisplayUtils::class), $this->runOptions);
        $this->givenTaskOptions(['clean_first' => true, 'cleaning_languages' => []]);
        $this->runOptions->setScriptDefaults(['dry_run' => true, 'finished_output' => 'install', 'formatting' => false]);

        $dry = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($dry->isSuccess(), $dry->getMessage());
        self::assertTrue($dry->getValue()->wouldChange);
        self::assertFalse($dry->getValue()->changed);
        self::assertStringEqualsFile($path, $original);
        self::assertSame([], glob($this->trashDir . '/*') ?: []);
        self::assertNull($this->recordedBackupPath);
        self::assertFileDoesNotExist($this->tempDir . '/staged.srt');
        self::assertNotNull($dry->getValue()->report);
        self::assertStringStartsWith('Would remove', $dry->getValue()->report->summary);

        $this->runOptions->setScriptDefaults(['dry_run' => false, 'finished_output' => 'install', 'formatting' => false]);
        $real = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($real->isSuccess(), $real->getMessage());
        self::assertTrue($real->getValue()->changed);
        self::assertNotNull($real->getValue()->report);
        self::assertSame('Removed 1 ad cue', $real->getValue()->report->summary);
        self::assertSame('Would remove 1 ad cue', $dry->getValue()->report->summary);
        self::assertStringNotContainsString('opensubtitles', (string) file_get_contents($path));
    }

    /**
     * A subtitle that writes some lyrics between # signs and lost the notes of others gets its
     * lost notes back after the real cleaner ran first, because the fixer reads the signs of lost
     * notes from the cues before the clean, where the # lyric is no note yet.
     */
    public function testLostMusicNotesAreToldFromTheCuesBeforeTheClean(): void
    {
        $path = $this->tempDir . '/Show.en.srt';
        $cues = ['#So put another dime in the jukebox, baby #', '?If it told that I love', "?If I'm falling over you", "?Doesn't mean you're gonna die ?"];
        $text = '';
        foreach ($cues as $i => $cue) {
            $text .= ($i + 1) . "\n" . sprintf('00:00:%02d,000 --> 00:00:%02d,000', 1 + $i * 4, 4 + $i * 4) . "\n" . $cue . "\n\n";
        }
        file_put_contents($path, $text);
        $this->config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [, $this->subtitleCleaner] = SubtitleCleanerFactory::pipeline($this->config, self::createStub(DisplayUtils::class), $this->runOptions);
        $this->givenTaskOptions([...FixBuiltInPresets::SAFE_TEXT, 'clean_first' => true, 'cleaning_languages' => []]);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $fixed = (string) file_get_contents($path);
        self::assertStringContainsString('♪So put another dime in the jukebox, baby ♪', $fixed);
        self::assertStringContainsString("♪If it told that I love\n", $fixed);
        self::assertStringContainsString("♪Doesn't mean you're gonna die ♪", $fixed);
    }

    /** @return iterable<string, array{string, bool, bool, bool}> */
    public static function reportPaths(): iterable
    {
        yield 'changed' => ['changed', true, false, false];
        yield 'dry fixer' => ['dry', false, true, false];
        yield 'dry cleaner then fixer' => ['dry-clean', false, true, false];
        yield 'staged' => ['staged', false, false, false];
        yield 'unchanged' => ['unchanged', false, false, false];
        yield 'missing' => ['missing', false, false, true];
        yield 'stage failure' => ['stage', false, false, true];
        yield 'clean failure' => ['clean', false, false, true];
        yield 'empty output' => ['empty-output', false, false, true];
        yield 'install failure' => ['install', false, false, true];
    }

    #[DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, bool $changed, bool $dry, bool $failure): void
    {
        $source = $this->copyFixture('01-sdh.srt');
        $before = (string) file_get_contents($source);
        $this->givenTaskOptions([
            'clean_first'        => in_array($path, ['dry-clean', 'clean'], true),
            'extend_short_lines' => $path !== 'unchanged',
            'restyle_text'       => $path === 'empty-output',
        ]);
        $this->runOptions->setScriptDefaults(['dry_run' => $dry, 'finished_output' => $path === 'staged' ? 'always-wait' : 'install']);
        if ($path === 'unchanged') {
            file_put_contents($source, (string) file_get_contents(SubFixerGoldenTest::goldenPathFor('defaults', '01-sdh.srt')));
            $before = (string) file_get_contents($source);
        } elseif ($path === 'missing') {
            unlink($source);
        } elseif ($path === 'stage') {
            $this->outputTempPathProvider = self::createStub(OutputTempPathProvider::class);
            $this->outputTempPathProvider->method('forSource')->willReturn(Result::fileSystemFailure('tool detail'));
        } elseif ($path === 'clean') {
            $cleaner = self::createStub(SubtitleCleaner::class);
            $this->subtitleCleaner = $cleaner;
            $cleaner->method('cleanSubtitle')->willReturn(Result::commandFailure('tool detail'));
        } elseif ($path === 'empty-output') {
            file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\n:)\n");
            $before = (string) file_get_contents($source);
        } elseif ($path === 'install') {
            $this->fileInstaller = self::createStub(FileInstaller::class);
            $this->fileInstaller->method('recordInPlaceEdit')->willReturn(Result::fileSystemFailure('tool detail'));
        } elseif ($path === 'dry-clean') {
            $cleaner = self::createStub(SubtitleCleaner::class);
            $this->subtitleCleaner = $cleaner;
            $cleaner->method('cleanSubtitle')->willReturnCallback(static function (SubtitleFile $file) use ($before): Result {
                $file->setContents(str_replace('MOTHER', 'FATHER', $before));
                $file->markModified(\App\MediaProcessing\Subtitles\SubtitleChangeReason::CueTextRewritten);
                return Result::dryRunNoOp('would clean');
            });
        }
        $result = $this->newTask()->processItem(new TaskRunFile($source));
        $tags = [];
        $summary = match ($path) {
            'missing' => 'The subtitle is not a file',
            'stage' => 'Could not stage the subtitle',
            'clean', 'empty-output' => 'Could not fix the subtitle',
            'install' => 'Could not install the fixed subtitle',
            'unchanged' => 'The subtitle needs no fix',
            'dry-clean' => 'Would clean the subtitle',
            'dry' => 'Would fix the subtitle',
            default => 'Fixed the subtitle',
        };
        if (!$failure && $path !== 'unchanged') {
            $tags = [['Found', FileReportTagTone::Found]];
            if ($path === 'dry-clean') {
                array_unshift($tags, ['Would also', FileReportTagTone::Changed]);
            }
        }

        if ($failure) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString($source, $report->summary);
            self::assertStringNotContainsString('tool detail', $report->summary);
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($changed, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        $actual = [];
        foreach ($outcome->report->details as $detail) {
            if ($detail->kind === FileReportDetail::TAGS) {
                $actual[] = [$detail->label, $detail->tone];
                self::assertNotEmpty($detail->items);
            }
        }
        self::assertSame($tags, $actual);

        if ($dry || $path === 'staged' || $path === 'unchanged') {
            self::assertStringEqualsFile($source, $before);
            self::assertSame([], glob($this->trashDir . '/*') ?: []);
        }
        self::assertSame($path === 'staged', $outcome->isStaged());
    }

    /**
     * `bin/run.php --option key=value` sets every fix option, in the type the task reads.
     *
     * Each option is written as a command line gives it, with a value other than its default.
     */
    public function testACommandLineRunSetsEveryFixOption(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(FixSubtitleFiles::class));
        self::assertNotNull($definition);
        $sanitizer = new LaunchOptionSanitizer($this->logger);

        $expected = [];
        $arguments = [];
        foreach (FixSubtitleFiles::FIX_DEFAULTS as $key => $default) {
            $value = match (true) {
                is_bool($default)  => !$default,
                is_array($default) => ['fre', 'ger'],
                is_float($default) => $default + 0.01,
                default            => $default + 1,
            };
            $expected[$key] = $value;
            $arguments[] = $key . '=' . (is_array($value) ? implode(',', $value) : json_encode($value));
        }
        $parsed = (new TaskOptionArgParser())->parse($arguments, LaunchOptionSanitizer::valueShapes($definition));

        self::assertSame([], $sanitizer->undeclared($parsed, $definition));
        $run = $sanitizer->sanitize($parsed, $definition);
        self::assertSame($expected, $run);

        $mapper = new SubFixerTaskOptionsMapper();
        $changed = (array) $mapper->map($run);
        $unchanged = (array) $mapper->map([]);
        // Less one, because Merge Overlapping Cues turned off reads as it does by default,
        // where Merge and Split Cues is off and covers it, and plus one, because Wrap Length
        // Threshold also sets the longest row the wrap allows.
        self::assertCount(
            count(SubFixerTaskOptionsMapper::FLAG_DEFAULTS) + count(SubFixerTuning::TUNABLES),
            array_filter($changed, static fn(mixed $value, string $name): bool => $value !== $unchanged[$name], ARRAY_FILTER_USE_BOTH),
        );
        self::assertTrue($mapper->cleansFirst($run));
        self::assertSame(['fre', 'ger'], $mapper->cleaningOptions($run)->languages);
    }
}
