<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Files\HardLinkCount;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\HardLinkPolicy;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Subtitles\Analysis\AssSubtitleAnalyzer;
use App\MediaProcessing\Subtitles\Cleaning\CleanPreview;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConverter;
use App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingFfmpeg;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingMkvMerge;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmer;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsHardLinkGuard;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Clean Subtitle Files run from a `SubtitleFilePlan`, through the real workflow and cleaner.
 *
 * The contract is the one Edit Subtitles relies on: the bytes a planned run writes equal
 * the After text of the clean preview for the same source, options and Keep and Remove
 * choices, and a file the plan does not name or that changed after its preview is left
 * alone with the reason in its report.
 */
final class CleanSubtitleFilesPlanTest extends TestCase
{
    use BuildsHardLinkGuard;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;

    private const string SRT = "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
        . "2\n00:00:30,000 --> 00:00:31,000\nwww.example.com\n\n"
        . "3\n00:00:50,000 --> 00:00:51,000\nA normal dialogue line.\n\n"
        . "4\n00:01:10,000 --> 00:01:12,000\nAnother line of dialogue.\n\n";

    private string $dir = '';
    private CleanPreview $preview;
    private SubtitleCleaner $cleaner;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('clean-subtitles-plan');
        mkdir($this->dir . '/trash');
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [$this->preview, $this->cleaner] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));
    }

    public function testAPlannedRunWritesThePreviewedBytes(): void
    {
        $path = $this->subtitle('Show - S01E01.en.srt');

        $result = $this->task(SubtitleFilePlanAdmissionFactory::forPlan($this->plan([$path])))->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertTrue($result->getValue()->changed);
        self::assertSame($this->previewAfter($path, []), file_get_contents($path));
    }

    /** Keep on the removed ad and Remove on the flagged line travel in the plan to the write. */
    public function testThePlansLineChoicesReachTheWriteAsThePreviewShowedThem(): void
    {
        $path = $this->subtitle('Show - S01E01.en.srt');
        $overrides = $this->choices($path);
        self::assertNotSame($this->previewAfter($path, []), $this->previewAfter($path, $overrides));

        $result = $this->task(SubtitleFilePlanAdmissionFactory::forPlan($this->plan([$path], $overrides)))
            ->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($this->previewAfter($path, $overrides), file_get_contents($path));
    }

    /**
     * Step 2 previews with `SubtitleCleaningOptions::fromValues()` on the Apply's values, and
     * a run reads the same values through its options, so the two agree away from the defaults.
     */
    public function testARunWithTheApplysOptionsWritesWhatThePreviewShowedWithThem(): void
    {
        $values = ['purge_threshold' => 2, 'ad_block_gap_seconds' => 0.0, 'opening_grace_seconds' => 0.0];
        $path = $this->subtitle('Show - S01E01.en.srt');
        $preview = $this->preview->fromText(self::SRT, basename($path), SubtitleCleaningOptions::fromValues($values));
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertNotSame($this->previewAfter($path, []), $preview->getValue()['afterText'], 'The options must change the result.');

        $result = $this->task(SubtitleFilePlanAdmissionFactory::forPlan($this->plan([$path])), $values)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($preview->getValue()['afterText'], file_get_contents($path));
    }

    public function testEditACopyCleansTheSubtitleAndLeavesItsOtherNameAlone(): void
    {
        $path = $this->subtitle('Show - S01E01.en.srt');
        $otherName = $this->linkedName($path);
        $guard = $this->hardLinkGuard(HardLinkPolicy::Copy, $this->tempRoot());

        $result = $this->task(SubtitleFilePlanAdmissionFactory::withoutPlan(), guard: $guard)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotSame(self::SRT, file_get_contents($path));
        self::assertSame(self::SRT, file_get_contents($otherName));
        self::assertSame(1, HardLinkCount::of($otherName));
    }

    public function testSkipDefersAHardLinkedSubtitleRatherThanCallingItClean(): void
    {
        $path = $this->subtitle('Show - S01E01.en.srt');
        $otherName = $this->linkedName($path);
        $guard = $this->hardLinkGuard(HardLinkPolicy::Skip, $this->tempRoot());

        $result = $this->task(SubtitleFilePlanAdmissionFactory::withoutPlan(), guard: $guard)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFileInUseNoOp(), $result->getMessage());
        self::assertSame(FileUseCause::HardLink, $result->getFailureReason());
        self::assertSame(self::SRT, file_get_contents($path));
        self::assertSame(self::SRT, file_get_contents($otherName));
    }

    public function testAFileThePlanDoesNotNameIsSkippedAndLeftAlone(): void
    {
        $planned = $this->subtitle('Show - S01E01.en.srt');
        $other = $this->subtitle('Show - S01E02.en.srt');

        $result = $this->task(SubtitleFilePlanAdmissionFactory::forPlan($this->plan([$planned])))->processItem(new TaskRunFile($other));

        self::assertSkippedWith($result, 'Not named by the plan');
        self::assertSame(self::SRT, file_get_contents($other));
    }

    public function testAFileThatChangedAfterItsPreviewIsRefused(): void
    {
        $path = $this->subtitle('Show - S01E01.en.srt');
        $plan = $this->plan([$path]);
        file_put_contents($path, self::SRT . "5\n00:02:00,000 --> 00:02:01,000\nA later edit.\n\n");
        clearstatcache();
        $edited = (string) file_get_contents($path);

        $result = $this->task(SubtitleFilePlanAdmissionFactory::forPlan($plan))->processItem(new TaskRunFile($path));

        self::assertSkippedWith($result, NameMark::fromStars('Show - S01E01.en.srt changed after *Edit Subtitles* read it, so it was left as it is. Open it in *Edit Subtitles* again'));
        self::assertSame($edited, file_get_contents($path));
    }

    public function testARunWithoutAPlanStillCleansWhatItsTargetsSelect(): void
    {
        $path = $this->subtitle('Show - S01E01.en.srt');

        $result = $this->task(SubtitleFilePlanAdmissionFactory::withoutPlan())->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($this->previewAfter($path, []), file_get_contents($path));
    }

    public function testCleanSubtitleFilesDeclaresTheSubtitleFilePlanWithoutRequiringOne(): void
    {
        $attribute = (new \ReflectionClass(CleanSubtitleFiles::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertSame(SubtitleFilePlan::class, $attribute->planClass);
        self::assertFalse($attribute->requiresPlan);
    }

    // helpers

    private function subtitle(string $name): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, self::SRT);

        return $path;
    }

    /** A second name for the file, as a torrent client seeding it would hold. */
    private function linkedName(string $path): string
    {
        $otherName = $this->dir . '/seeding-' . basename($path);
        if (!@link($path, $otherName)) {
            self::markTestSkipped('This filesystem makes no hard links.');
        }

        return $otherName;
    }

    /** The output temp root the guard's copy goes through, beside the subtitles. */
    private function tempRoot(): string
    {
        $root = $this->dir . '/.tmp';
        if (!is_dir($root)) {
            mkdir($root);
        }

        return $root;
    }

    /**
     * The preview's After text for the source as it is on disk now.
     *
     * @param array<string, 'keep'|'remove'> $overrides
     */
    private function previewAfter(string $path, array $overrides): string
    {
        $preview = $this->preview->fromText(self::SRT, basename($path), new SubtitleCleaningOptions(), $overrides);
        self::assertTrue($preview->isSuccess(), $preview->getMessage());

        return $preview->getValue()['afterText'];
    }

    /**
     * Keep on each removed cue and Remove on each warned one, keyed as the preview reports them.
     *
     * @return array<string, 'keep'|'remove'>
     */
    private function choices(string $path): array
    {
        $preview = $this->preview->fromText(self::SRT, basename($path));
        self::assertTrue($preview->isSuccess(), $preview->getMessage());

        $choices = [];
        foreach ($preview->getValue()['changes'] as $change) {
            if ($change['kind'] === 'removed') {
                $choices[$change['identity']] = 'keep';
            } elseif ($change['kind'] === 'warning') {
                $choices[$change['identity']] = 'remove';
            }
        }
        self::assertNotSame([], $choices, 'The fixture must flag at least one cue.');

        return $choices;
    }

    /**
     * @param list<string> $paths
     * @param array<string, 'keep'|'remove'> $overrides
     */
    private function plan(array $paths, array $overrides = []): SubtitleFilePlan
    {
        clearstatcache();
        $plan = SubtitleFilePlan::fromArray([
            'version' => 1,
            'entries' => array_map(static fn(string $path): array => [
                'video_id' => 4,
                'path' => $path,
                'fingerprint' => ['size' => (int) filesize($path), 'mtime' => (int) filemtime($path)],
                'line_overrides' => $overrides,
            ], $paths),
        ]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        return $plan->getValue();
    }

    /** @param array<string, mixed> $options the run's option values */
    private function task(SubtitleFilePlanAdmission $admission, array $options = [], ?HardLinkGuard $guard = null): CleanSubtitleFiles
    {
        $runOptions = RunOptionsFactory::with([]);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());
        $logger = self::createStub(LoggerInterface::class);

        $workflow = new SubtitlesWorkflow(
            $runOptions,
            $logger,
            new ResultHandler($logger),
            self::createStub(SubtitleHelper::class),
            self::createStub(SubtitleExtractorUsingMkvMerge::class),
            self::createStub(SubtitleExtractorUsingFfmpeg::class),
            self::createStub(EmbeddedTrackRewriter::class),
            self::createStub(AssSubtitleAnalyzer::class),
            self::createStub(SubtitleConverter::class),
            $this->cleaner,
            self::createStub(SubtitleTrimmer::class),
            $installer,
            new FlatTrashPathProvider(fn(): string => $this->dir . '/trash'),
            $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice()),
            new LanguageMatcher(new LanguageUtils()),
            $guard ?? $this->unlinkedFileGuard(),
        );
        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($options);

        return new CleanSubtitleFiles(
            $config,
            $logger,
            new ResultHandler($logger),
            new TaskRunFileFactory(),
            $workflow,
            $taskRunOptions,
            $admission,
            new \App\Core\Utils\SubtitleLanguageFromName(new \App\Core\Utils\LanguageUtils(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            self::createStub(\App\Core\Files\OutputTempPathProvider::class),
            self::createStub(\App\MediaProcessing\Pipeline\Services\FileInstaller::class),
        );
    }

    /** @param Result<mixed> $result */
    private static function assertSkippedWith(Result $result, string $reason): void
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame($reason, $outcome->report?->summary);
    }
}
