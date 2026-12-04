<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\HardLinkCount;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\HardLinkPolicy;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Fixing\EmbeddedFixOutcome;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleFileInstall;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetiming;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\User\Subtitles\SubtitleSyncTaskOption;
use App\Tasks\User\Subtitles\SyncEmbeddedSubtitles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsHardLinkGuard;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Subtitles\VideoSubtitlePlanAdmissionFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Both sync tasks with the real retimer, on disposable files. */
final class SyncSubtitlesTest extends TestCase
{
    use BuildsHardLinkGuard;
    use CreatesTemporaryDirectories;

    private const string SRT = "1\r\n00:00:01,000 --> 00:00:03,000\r\nAlpha\r\n\r\n2\r\n00:00:04,000 --> 00:00:06,000\r\nBeta\r\n";

    public function testRegistrationDeclaresThePlansTheOptionsAndTheirDefaults(): void
    {
        $registry = new TaskRegistry();
        $files = $registry->forClass(SyncSubtitleFiles::class);
        $tracks = $registry->forClass(SyncEmbeddedSubtitles::class);
        self::assertNotNull($files);
        self::assertNotNull($tracks);
        self::assertSame(SubtitleFilePlan::class, $files->getPlanClass());
        self::assertSame(VideoSubtitlePlan::class, $tracks->getPlanClass());
        self::assertSame(['srt', 'vtt', 'ass', 'ssa'], $files->getDefaultOptions()['include_extensions']);
        foreach ([$files, $tracks] as $task) {
            self::assertSame(0, $task->getDefaultOptions()[SubtitleSyncTaskOption::OFFSET]);
            self::assertSame('none', $task->getDefaultOptions()[SubtitleSyncTaskOption::SPEED]);
            self::assertSame(1.0, $task->getDefaultOptions()[SubtitleSyncTaskOption::FACTOR]);
            self::assertFalse($task->getDefaultOptions()['skip_processed']);
            self::assertTrue($task->getDefaultOptions()['check_file_use']);
            $keys = array_column($task->getOptionsSchema(), 'key');
            self::assertContains(SubtitleSyncTaskOption::OFFSET, $keys);
            self::assertContains(SubtitleSyncTaskOption::SPEED, $keys);
            self::assertContains(SubtitleSyncTaskOption::FACTOR, $keys);
        }
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function sidecarModes(): iterable
    {
        yield 'applied' => [false, false];
        yield 'dry run' => [true, false];
        yield 'staged' => [false, true];
    }

    #[DataProvider('sidecarModes')]
    public function testASidecarIsRetimedInPlaceWithItsOriginalArchived(bool $dry, bool $stage): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects(!$dry && !$stage ? self::once() : self::never())->method('recordInPlaceEdit')->willReturn(Result::success());

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::OFFSET => 1500], $installer, $dry, $stage)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertSame(!$dry && !$stage, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertSame($stage, $outcome->isStaged());
        self::assertNotNull($outcome->report);
        self::assertSame($dry ? 'Would sync: Later by 1.5 s' : 'Synced: Later by 1.5 s', $outcome->report->summary);
        self::assertSame(['Cues retimed'], array_column($outcome->report->details, 'label'));
        $retimed = "1\r\n00:00:02,500 --> 00:00:04,500\r\nAlpha\r\n\r\n2\r\n00:00:05,500 --> 00:00:07,500\r\nBeta\r\n";
        if ($dry || $stage) {
            self::assertSame(self::SRT, file_get_contents($path));
        }
        if ($stage) {
            self::assertSame($retimed, file_get_contents($root . '/staged.srt'));
        }
        if (!$dry && !$stage) {
            self::assertSame($retimed, file_get_contents($path));
            self::assertSame(self::SRT, file_get_contents($root . '/trash/Movie.en.ORIGINAL.srt'), 'The original is archived before the write.');
        }
    }

    /** @return iterable<string, array{HardLinkPolicy}> */
    public static function hardLinkPolicies(): iterable
    {
        foreach (HardLinkPolicy::cases() as $policy) {
            yield $policy->value => [$policy];
        }
    }

    /** A copy changes the one name, an edit in place changes both, and a skip changes neither. */
    #[DataProvider('hardLinkPolicies')]
    public function testAHardLinkedSubtitleFollowsTheHardLinkSetting(HardLinkPolicy $policy): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        $other = $root . '/seeded.srt';
        self::assertTrue(link($path, $other));
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());
        $item = new TaskRunFile($path);

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::OFFSET => 1500], $installer, guard: $this->hardLinkGuard($policy, $root))->processItem($item);

        $before = self::SRT;
        self::assertSame($policy === HardLinkPolicy::Skip, $result->isFileInUseNoOp(), $result->getMessage());
        self::assertSame($policy === HardLinkPolicy::Skip ? FileUseCause::HardLink : null, $result->getFailureReason());
        self::assertSame($policy !== HardLinkPolicy::InPlace, file_get_contents($other) === $before);
        self::assertSame($policy === HardLinkPolicy::Skip, file_get_contents($path) === $before);
        self::assertSame($policy === HardLinkPolicy::Copy ? 1 : 2, HardLinkCount::of($path));
        self::assertSame($policy === HardLinkPolicy::Copy ? strlen($before) : 0, (int) $item->getBrokenHardLinkBytes());
        self::assertSame($policy === HardLinkPolicy::Skip ? [] : [$before], array_map(file_get_contents(...), glob($root . '/trash/*.srt') ?: []));
    }

    /** The dry run says what the run would do, and copies nothing. */
    public function testADryRunReportsASkippedHardLinkAndLeavesTheOthers(): void
    {
        foreach (HardLinkPolicy::cases() as $policy) {
            [$root, $path] = $this->sidecar(self::SRT);
            self::assertTrue(link($path, $root . '/seeded.srt'));

            $result = $this->fileTask($root, [SubtitleSyncTaskOption::OFFSET => 1500], self::createStub(FileInstaller::class), true, guard: $this->hardLinkGuard($policy, $root))->processItem(new TaskRunFile($path));

            self::assertSame($policy === HardLinkPolicy::Skip, $result->isFileInUseNoOp(), $result->getMessage());
            self::assertSame($policy !== HardLinkPolicy::Skip, $result->isSuccess() && $result->getValue()->wouldChange);
            self::assertSame(2, HardLinkCount::of($path));
        }
    }

    /** A path the app does not edit, such as a link to outside every library, keeps its bytes and archives none. */
    public function testARefusedEditInPlaceIsTheFilesSummary(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::OFFSET => 1500], self::createStub(FileInstaller::class), guard: $this->outsideLibrariesGuard('It leads outside.'))->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertSame('It leads outside.', $result->getMessage());
        self::assertSame(self::SRT, file_get_contents($path));
        self::assertSame([], glob($root . '/trash/*.srt'));
    }

    /** The system's reason is the file's, and nothing is archived for a linked subtitle that stays. */
    public function testALinkedSubtitleThatRefusesTheWriteFailsWithTheReason(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        self::assertTrue(link($path, $root . '/seeded.srt'));
        chmod($path, 0444);
        if (is_writable($path)) {
            self::markTestSkipped('This account writes a read-only file.');
        }

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::OFFSET => 1500], self::createStub(FileInstaller::class), guard: $this->hardLinkGuard(HardLinkPolicy::InPlace, $root))->processItem(new TaskRunFile($path));

        chmod($path, 0666);
        self::assertTrue($result->isFailure());
        self::assertSame('Could not install the changed subtitle', $result->getMessage());
        self::assertStringContainsString('Permission denied', (string) $result->getCause()?->getCause()?->getMessage());
        self::assertSame(self::SRT, file_get_contents($path));
        self::assertSame([], glob($root . '/trash/*.srt'));
    }

    /** Another account's subtitle in a folder the app may write is replaced, as it always was. */
    public function testASubtitleOfOneNameIsReplacedWhoeverMayWriteIt(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        chmod($path, 0444);
        if (PHP_OS_FAMILY === 'Windows' || is_writable($path)) {
            chmod($path, 0666);
            self::markTestSkipped('A read-only file stands for another account\'s only where a rename may replace it.');
        }
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::OFFSET => 1500], $installer)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotSame(self::SRT, file_get_contents($path));
    }

    /** A link to a subtitle stays a link, and the file it leads to takes the change. */
    public function testALinkedPathStaysALink(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        rename($path, $root . '/target.srt');
        if (!@symlink($root . '/target.srt', $path)) {
            self::markTestSkipped('This account makes no symbolic link.');
        }
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::OFFSET => 1500], $installer)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue(is_link($path));
        self::assertNotSame(self::SRT, file_get_contents($root . '/target.srt'));
    }

    public function testASubtitleThatIsGoneFailsWithTheReason(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        unlink($path);

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::OFFSET => 1500], self::createStub(FileInstaller::class))->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not read the subtitle', $result->getMessage());
    }

    public function testNoOffsetAndNoSpeedSkipsTheFileUnread(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);

        $result = $this->fileTask($root, [], self::createStub(FileInstaller::class))->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(ItemResolution::Skipped, $result->getValue()->resolution);
        self::assertSame('No timing change', $result->getValue()->report?->summary);
        self::assertSame(self::SRT, file_get_contents($path));
    }

    public function testAFileWithNoCueTimingIsSkipped(): void
    {
        [$root, $path] = $this->sidecar("no cues here\n");

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::SPEED => '25_24'], self::createStub(FileInstaller::class))->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(ItemResolution::Skipped, $result->getValue()->resolution);
        self::assertSame('No cue timing', $result->getValue()->report?->summary);
    }

    public function testAnOffsetThatRemovesMostCuesFailsAndWritesNothing(): void
    {
        $text = '';
        for ($cue = 1; $cue <= 12; $cue++) {
            $text .= $cue . "\n00:00:" . sprintf('%02d', $cue) . ",000 --> 00:00:" . sprintf('%02d', $cue) . ",500\n" . 'Line ' . $cue . "\n\n";
        }
        [$root, $path] = $this->sidecar($text);

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::OFFSET => -10_000], self::createStub(FileInstaller::class))->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertSame("The sync would remove too many cues\nThe sync would keep 3 of 12 cues.", $result->getMessage());
        self::assertSame($text, file_get_contents($path));
    }

    public function testOptionsOutOfRangeFail(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::SPEED => 'custom', SubtitleSyncTaskOption::FACTOR => 3], self::createStub(FileInstaller::class))->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertSame('The sync options are not valid', $result->getMessage());
    }

    /** @return iterable<string, array{bool}> */
    public static function embeddedModes(): iterable
    {
        yield 'applied' => [false];
        yield 'dry run' => [true];
    }

    #[DataProvider('embeddedModes')]
    public function testAnEmbeddedTrackIsRetimedThroughTheRewriteWorkflow(bool $dry): void
    {
        $path = $this->createTemporaryFile('sync-embedded', 'Movie.mkv');
        file_put_contents($path, 'video bytes');
        $track = new SubtitleTrack();
        $track->setId(2);
        $track->setExtension('srt');
        $tracks = new SubtitleTrackCollection([$track]);
        $workflow = $this->createMock(SubtitlesWorkflow::class);
        $workflow->expects(self::once())->method('extractFixEmbed')->willReturnCallback(
            /** @param callable(SubtitleTrack, string): Result<string> $fix */
            static function (TaskRunFile $file, SubtitleTrackCollection $received, $planned, callable $fix) use ($track, $dry): Result {
                $retimed = $fix($track, "1\n00:00:25,000 --> 00:00:50,000\nAlpha\n");
                self::assertInstanceOf(Result::class, $retimed);
                self::assertTrue($retimed->isSuccess(), $retimed->getMessage());
                self::assertSame("1\n00:00:26,042 --> 00:00:52,083\nAlpha\n", $retimed->getValue());
                $empty = $fix($track, '');
                self::assertInstanceOf(Result::class, $empty);
                self::assertTrue($empty->isNoOp());
                self::assertSame('No cue timing', $empty->getMessage());
                $summary = new SubtitleTrackSummary(2, 'eng', 'srt');

                return Result::successWithObject($dry ? EmbeddedFixOutcome::dryRun([$summary], []) : EmbeddedFixOutcome::embedded([$summary], [], 'output.mkv'));
            },
        );

        $result = $this->embeddedTask($workflow, $tracks, [SubtitleSyncTaskOption::SPEED => '25_24'], $dry)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertSame(!$dry, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertSame(($dry ? 'Would sync: ' : 'Synced: ') . 'Speed 25 to 24 fps', $outcome->report?->summary);
        self::assertSame('video bytes', file_get_contents($path));
    }

    /** A forced track of one early cue stays as it was, and the video's other tracks are synced. */
    public function testATrackTheSyncWouldEmptyStaysAndTheReportNamesIt(): void
    {
        $path = $this->createTemporaryFile('sync-embedded-empty', 'Movie.mkv');
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('extractFixEmbed')->willReturnCallback(
            /** @param callable(SubtitleTrack, string): Result<string> $fix */
            static function (TaskRunFile $file, SubtitleTrackCollection $received, $planned, callable $fix): Result {
                $left = [];
                foreach ([[3, 'forced', "1\n00:00:01,000 --> 00:00:02,000\nSign\n"], [4, '', '']] as [$id, $title, $text]) {
                    $result = $fix(new SubtitleTrack(), $text);
                    self::assertInstanceOf(Result::class, $result);
                    self::assertTrue($result->isNoOp(), $result->getMessage());
                    $left[] = ['track' => new SubtitleTrackSummary($id, 'eng', 'srt', $title), 'reason' => $result->getMessage()];
                }
                $full = $fix(new SubtitleTrack(), self::SRT);
                self::assertInstanceOf(Result::class, $full);
                self::assertTrue($full->isSuccess(), $full->getMessage());

                return Result::successWithObject(EmbeddedFixOutcome::embedded([new SubtitleTrackSummary(2, 'eng', 'srt')], $left, 'output.mkv'));
            },
        );

        $result = $this->embeddedTask($workflow, $this->tracks(), [SubtitleSyncTaskOption::OFFSET => -2500], false)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $details = [];
        foreach (array_filter($result->getValue()->report->details ?? [], static fn($detail): bool => $detail->label !== '') as $detail) {
            $details[$detail->label] = [array_column($detail->items, 'text'), $detail->tone];
        }
        self::assertSame(
            [
                'Cues retimed'         => [['2 cues'], FileReportTagTone::Changed],
                'Cut at the start'     => [['1 cue'], FileReportTagTone::Changed],
                'Would lose every cue' => [['Track 3 · eng · SRT'], FileReportTagTone::Kept],
                'No cue timing'        => [['Track 4 · eng · SRT'], FileReportTagTone::Kept],
            ],
            $details,
        );
        self::assertTrue($result->getValue()->changed);
    }

    /** A sync changes the timing, so the workflow records the tracks it changed for their checks. */
    public function testTheSyncAsksTheWorkflowToRecordTheTracksItRetimes(): void
    {
        $path = $this->createTemporaryFile('sync-embedded-retimes', 'Movie.mkv');
        $retimes = null;
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('extractFixEmbed')->willReturnCallback(
            static function (TaskRunFile $file, SubtitleTrackCollection $received, $planned, callable $fix, bool $finalize = true, bool $retimesTracks = false) use (&$retimes): Result {
                $retimes = $retimesTracks;

                return Result::successWithObject(EmbeddedFixOutcome::unchanged([]));
            },
        );

        $result = $this->embeddedTask($workflow, $this->tracks(), [SubtitleSyncTaskOption::OFFSET => 1_000], false)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($retimes);
    }

    /** With no track left to sync the video fails as a file does, so a wrong offset is not read as done. */
    public function testAVideoWhoseEveryTrackTheSyncWouldEmptyFails(): void
    {
        $path = $this->createTemporaryFile('sync-embedded-all-empty', 'Movie.mkv');
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('extractFixEmbed')->willReturn(Result::successWithObject(EmbeddedFixOutcome::unchanged([
            ['track' => new SubtitleTrackSummary(2, 'eng', 'srt'), 'reason' => 'Would lose every cue'],
            ['track' => new SubtitleTrackSummary(3, 'eng', 'srt'), 'reason' => 'No cue timing'],
        ])));

        $result = $this->embeddedTask($workflow, $this->tracks(), [SubtitleSyncTaskOption::OFFSET => -36_000_000], false)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertSame("The sync would remove too many cues\nThe sync would move every cue before the start of the video.", $result->getMessage());
    }

    /** A track that would keep some of its cues and lose most of them still stops the video. */
    public function testATrackThatWouldLoseMostOfItsCuesIsAFailure(): void
    {
        $result = SubtitleRetimer::trackResult(Result::successWithObject(new SubtitleRetiming('', 12, 9, 0)));

        self::assertTrue($result->isFailure());
        self::assertSame("The sync would remove too many cues\nThe sync would keep 3 of 12 cues.", $result->getMessage());
    }

    private function tracks(): SubtitleTrackCollection
    {
        $track = new SubtitleTrack();
        $track->setId(2);
        $track->setExtension('srt');

        return new SubtitleTrackCollection([$track]);
    }

    public function testAnEmbeddedRunWithNoChangeNeverExtracts(): void
    {
        $path = $this->createTemporaryFile('sync-embedded-idle', 'Movie.mkv');
        $workflow = $this->createMock(SubtitlesWorkflow::class);
        $workflow->expects(self::never())->method('extractFixEmbed');

        $result = $this->embeddedTask($workflow, new SubtitleTrackCollection([]), [], false)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(ItemResolution::Skipped, $result->getValue()->resolution);
        self::assertSame('No timing change', $result->getValue()->report?->summary);
    }

    /** @return array{string, string} the folder and the sidecar's path */
    private function sidecar(string $text): array
    {
        $root = $this->createTemporaryDirectory('sync-sidecar');
        mkdir($root . '/trash');
        $path = $root . '/Movie.en.srt';
        file_put_contents($path, $text);

        return [$root, $path];
    }

    /** @param array<string, mixed> $options */
    private function fileTask(string $root, array $options, FileInstaller $installer, bool $dry = false, bool $stage = false, ?HardLinkGuard $guard = null): SyncSubtitleFiles
    {
        $runOptions = new RunOptions([]);
        $runOptions->setScriptDefaults(['auto_accept' => !$stage, 'dry_run' => $dry]);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('getTrashDir')->willReturn($root . '/trash');
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $temp = self::createStub(OutputTempPathProvider::class);
        $temp->method('forSource')->willReturn(Result::successWithString($root . '/staged.srt'));

        return new SyncSubtitleFiles(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            new SubtitleRetimer(),
            $taskOptions,
            $guard ?? $this->unlinkedFileGuard(),
            new SubtitleFileInstall(
                FileTransferFactory::sameDevice(),
                new FlatTrashPathProvider(static fn(): string => $root . '/trash'),
                $installer,
                new ResultHandler(FileTransferFactory::silentLogger()),
            ),
            FileTransferFactory::sameDevice(),
            $temp,
            SubtitleFilePlanAdmissionFactory::withoutPlan(),
        );
    }

    /** @param array<string, mixed> $options */
    private function embeddedTask(SubtitlesWorkflow $workflow, SubtitleTrackCollection $tracks, array $options, bool $dry): SyncEmbeddedSubtitles
    {
        $runOptions = new RunOptions([]);
        $runOptions->setScriptDefaults(['dry_run' => $dry, 'auto_accept' => true]);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $provider = self::createStub(SubtitleTrackProvider::class);
        $provider->method('getTrackCollection')->willReturn(Result::successWithObject($tracks));
        $mkv = self::createStub(MkvMergeProvider::class);
        $mkv->method('getMetadata')->willReturn(['tracks' => []]);
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);

        return new SyncEmbeddedSubtitles(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            $workflow,
            $provider,
            $mkv,
            self::createStub(SubtitleHelper::class),
            self::createStub(ContainerSubtitleTracks::class),
            LiveFileQueryFactory::create(),
            new SubtitleRetimer(),
            $taskOptions,
            VideoSubtitlePlanAdmissionFactory::withoutPlan(),
            new \App\Tasks\TrackSelection\SubtitleTrackSelectionFactory(new TaskRunOptions(), new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()))),
        );
    }
}
