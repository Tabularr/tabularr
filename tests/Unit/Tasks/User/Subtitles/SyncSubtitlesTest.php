<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\HardLinkCount;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\HardLinkPolicy;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Fixing\EmbeddedFixOutcome;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechChannel;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Speech\SpeechSync;
use App\MediaProcessing\Subtitles\SubtitleFileInstall;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\MediaProcessing\Subtitles\Timing\SpeechAlignment;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetiming;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;
use App\Tasks\User\Subtitles\SpeechSyncedTrack;
use App\Tasks\User\Subtitles\SubtitleSyncTaskOption;
use App\Tasks\User\Subtitles\SyncEmbeddedSubtitles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsHardLinkGuard;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Subtitles\VideoSubtitlePlanAdmissionFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Both sync tasks with the real retimer, on disposable files. */
final class SyncSubtitlesTest extends TestCase
{
    use \Tests\Support\Streaming\AnswersSourceProbes;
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

    public function testTheDefaultsOfBothTasksAreChoicesOfTheirMenus(): void
    {
        $registry = new TaskRegistry();
        foreach ([SyncSubtitleFiles::class, SyncEmbeddedSubtitles::class] as $class) {
            $task = $registry->forClass($class);
            self::assertNotNull($task);
            $defaults = array_intersect_key($task->getDefaultOptions(), [SubtitleSyncTaskOption::AUDIO_TRACK => true, SubtitleSyncTaskOption::SPEEDS => true]);
            self::assertCount(2, $defaults);
            $check = (new TaskPresetOptionsValidator())->check($defaults, $task);

            self::assertTrue($check->isValid(), implode("\n", $check->problems));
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

    /**
     * 694: mkvextract gives the times an MKV holds, and an MKV cut at ten minutes out of a longer
     * recording holds times ten minutes later than the player shows. Its track is retimed on the
     * player's clock, where a speed change works from the start of the video, and written back on
     * the MKV's own.
     */
    public function testAnMkvWhoseClockStartsFarFromZeroIsRetimedOnThePlayersClock(): void
    {
        $path = $this->createTemporaryFile('sync-embedded-cut', 'Cut.mkv');
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $written = null;
        $workflow->method('extractFixEmbed')->willReturnCallback(
            /** @param callable(SubtitleTrack, string): Result<string> $fix */
            static function (TaskRunFile $file, SubtitleTrackCollection $received, $planned, callable $fix) use (&$written): Result {
                $written = $fix(new SubtitleTrack(), "1\n00:10:25,000 --> 00:10:50,000\nAlpha\n");

                return Result::successWithObject(EmbeddedFixOutcome::embedded([new SubtitleTrackSummary(2, 'eng', 'srt')], [], 'output.mkv'));
            },
        );

        $result = $this->embeddedTask($workflow, $this->tracks(), [SubtitleSyncTaskOption::SPEED => '25_24'], false, start: '600.000000')->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertInstanceOf(Result::class, $written);
        self::assertSame("1\n00:10:26,042 --> 00:10:52,083\nAlpha\n", $written->getValue());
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
                'Would lose every cue' => [['Track 3, eng, SRT'], FileReportTagTone::Kept],
                'No cue timing'        => [['Track 4, eng, SRT'], FileReportTagTone::Kept],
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

    /** The timed text of an MP4 and of a MOV has another codec id in each, and the list finds both. */
    public function testTheEmbeddedListHoldsEveryVideoWithATrackTheTaskReadsAsSrt(): void
    {
        $query = $this->embeddedTask(self::createStub(SubtitlesWorkflow::class), $this->tracks(), [], false)->getSearchQuery();

        self::assertNotNull($query);
        $values = array_column($query->bindings, 0);
        foreach (['S_TEXT/UTF8', 'TX3G', 'TEXT', 'TIMED TEXT'] as $name) {
            self::assertContains($name, $values);
        }
        self::assertNotContains('S_TEXT/ASS', $values);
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

    /** Keep Every Line is on unless a person clears it, so the line the change leaves out moves with the lines around it. */
    public function testAgainstTheSpeechKeepEveryLineKeepsTheLineByDefault(): void
    {
        $srt = "101\n00:00:03,000 --> 00:00:04,000\nAlpha\n\n102\n00:00:05,000 --> 00:00:06,000\nBeta\n\n103\n00:00:07,000 --> 00:00:08,000\nGamma\n";
        [$root, $path] = $this->sidecar($srt);
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturn(Result::successWithObject(self::check(SpeechAlignment::lined(3, [new SubtitleSyncPart([1, 3], 1.0, -2_000)], [8.0], 3, 0.9, 8.0, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -2_000, 1.0))));

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], $installer, speech: $speech)->processItem($this->tracked($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString("00:00:03,000 --> 00:00:04,000\nBeta", str_replace("\r", '', (string) file_get_contents($path)));
    }

    /**
     * A line a person took out with Take Out in Sync to Audio while Keep Every Line is on reaches
     * the task as a Remove choice, and the file the task writes leaves it out, as the step showed,
     * while every other line the check takes out is kept.
     */
    public function testAgainstTheSpeechALineTakenOutWhileKeepEveryLineIsOnIsLeftOut(): void
    {
        $srt = "101\n00:00:03,000 --> 00:00:04,000\nAlpha\n\n102\n00:00:05,000 --> 00:00:06,000\nBeta\n\n103\n00:00:07,000 --> 00:00:08,000\nGamma\n\n104\n00:00:09,000 --> 00:00:10,000\nDelta\n\n105\n00:00:11,000 --> 00:00:12,000\nEpsilon\n";
        [$root, $path] = $this->sidecar($srt);
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturn(Result::successWithObject(self::check(SpeechAlignment::lined(5, [new SubtitleSyncPart([1, 4, 5], 1.0, -2_000)], [8.0], 5, 0.9, 8.0, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -2_000, 1.0))));
        $plan = $this->plan($path, ['line:2' => 'remove']);

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], $installer, speech: $speech, admission: SubtitleFilePlanAdmissionFactory::forPlan($plan))->processItem($this->tracked($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $written = str_replace("\r", '', (string) file_get_contents($path));
        self::assertStringNotContainsString('Beta', $written);
        self::assertStringContainsString("Gamma", $written);
    }

    /** The same Take Out of a line of an embedded track leaves the line out of the track the task writes. */
    public function testAgainstTheSpeechALineTakenOutOfAnEmbeddedTrackIsLeftOut(): void
    {
        $srt = "1\n00:00:03,000 --> 00:00:04,000\nAlpha\n\n2\n00:00:05,000 --> 00:00:06,000\nBeta\n\n3\n00:00:07,000 --> 00:00:08,000\nGamma\n\n4\n00:00:09,000 --> 00:00:10,000\nDelta\n\n5\n00:00:11,000 --> 00:00:12,000\nEpsilon\n";
        $path = $this->createTemporaryFile('sync-embedded-take-out', 'Movie.mkv');
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturn(Result::successWithObject(self::check(SpeechAlignment::lined(5, [new SubtitleSyncPart([1, 4, 5], 1.0, -2_000)], [8.0], 5, 0.9, 8.0, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -2_000, 1.0))));
        $track = new SubtitleTrack();
        $track->setId(2);
        $track->setStreamOrder(2);
        $track->setExtension('srt');
        $written = null;
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('extractFixEmbed')->willReturnCallback(
            /** @param callable(SubtitleTrack, string): Result<string> $fix */
            static function (TaskRunFile $file, SubtitleTrackCollection $received, $planned, callable $fix) use ($track, $srt, &$written): Result {
                $synced = $fix($track, $srt);
                self::assertInstanceOf(Result::class, $synced);
                $written = $synced->getValue();

                return Result::successWithObject(EmbeddedFixOutcome::embedded([new SubtitleTrackSummary(2, 'eng', 'srt')], [], 'output.mkv'));
            },
        );
        $plan = VideoSubtitlePlanAdmissionFactory::forPlan(VideoSubtitlePlanAdmissionFactory::planFor($path, [['stream_order' => 2, 'line_overrides' => ['line:2' => 'remove']]]));

        $result = $this->embeddedTask($workflow, new SubtitleTrackCollection([$track]), [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], false, $speech, $plan)->processItem($this->tracked($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsString($written);
        self::assertStringNotContainsString('Beta', $written);
        self::assertStringContainsString('Gamma', $written);
    }

    /**
     * A one-file plan for a sidecar, dated with its own size and time, with a person's choices of its lines.
     *
     * @param array<string, 'keep'|'remove'> $overrides
     */
    private function plan(string $path, array $overrides): SubtitleFilePlan
    {
        clearstatcache(true, $path);
        $plan = SubtitleFilePlan::fromArray([
            'version' => 1,
            'entries' => [[
                'video_id' => 7,
                'path' => $path,
                'fingerprint' => ['size' => (int) filesize($path), 'mtime' => (int) filemtime($path)],
                'line_overrides' => $overrides,
            ]],
        ]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        return $plan->getValue();
    }

    /**
     * The speech decides the change, and the lines the retimer takes out are the aligner's line
     * numbers, counted from 1 in the file's order, never the cue numbers the file prints. Keep
     * Every Line is off, so the line the change leaves out goes.
     */
    public function testAgainstTheSpeechTheCheckDecidesTheChangeByLinePlaceNotCueNumber(): void
    {
        $srt = "101\n00:00:03,000 --> 00:00:04,000\nAlpha\n\n102\n00:00:05,000 --> 00:00:06,000\nBeta\n\n103\n00:00:07,000 --> 00:00:08,000\nGamma\n";
        [$root, $path] = $this->sidecar($srt);
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturn(Result::successWithObject(self::check(SpeechAlignment::lined(3, [new SubtitleSyncPart([1, 3], 1.0, -2_000)], [8.0], 3, 0.9, 8.0, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -2_000, 1.0))));

        $options = [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH, SubtitleSyncTaskOption::KEEP_EVERY_LINE => false];
        $result = $this->fileTask($root, $options, $installer, speech: $speech)->processItem($this->tracked($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame("1\n00:00:01,000 --> 00:00:02,000\nAlpha\n\n2\n00:00:05,000 --> 00:00:06,000\nGamma\n", str_replace("\r", '', (string) file_get_contents($path)));
        self::assertStringStartsWith('Synced to the audio: ', (string) $result->getValue()->report?->summary);
        self::assertContains('Taken out, because the video lacks their scene', array_column($result->getValue()->report->details ?? [], 'label'));
    }

    /**
     * At Wait When Unsure a sync against the audio whose match is weak, which the step calls Fairly
     * sure, waits in Staged Files with the figures, and the file stays as it was.
     */
    public function testAgainstTheSpeechAWeakMatchWaitsWhenUnsure(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturn(Result::successWithObject(self::check(SpeechAlignment::lined(2, [SubtitleSyncPart::everyLine(1.0, -1_000)], [3.2], 2, 0.9, 3.2, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -1_000, 1.0))));

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], self::createStub(FileInstaller::class), speech: $speech, finished: 'wait-when-unsure')->processItem($this->tracked($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->isStaged());
        self::assertSame(
            NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the lines fit the place Tabularr found in the audio only 3.2 times better than anywhere else, where a sure match fits 5 times better, so the synced subtitle waits in *Staged Files*.'),
            $result->getValue()->reviewReason,
        );
        self::assertSame(self::SRT, file_get_contents($path));
    }

    public function testAgainstTheSpeechASureMatchIsInstalledWhenUnsure(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturn(Result::successWithObject(self::check(SpeechAlignment::lined(2, [SubtitleSyncPart::everyLine(1.0, -1_000)], [8.0], 2, 0.9, 8.0, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -1_000, 1.0))));

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], $installer, speech: $speech, finished: 'wait-when-unsure')->processItem($this->tracked($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue()->isStaged());
        self::assertTrue($result->getValue()->changed);
        self::assertNotSame(self::SRT, file_get_contents($path));
    }

    /** A subtitle the speech does not line up clearly is left as it was, with the reason. */
    public function testAgainstTheSpeechARefusedSubtitleIsLeftWithTheReason(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturn(Result::successWithObject(self::check(SpeechAlignment::refused(2, SpeechRefusal::TooFewLines, 2, 0.4, 1.1, 1.4, [SubtitleSpeed::None], 0.2, 0.3, 0, 1.0))));

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], self::createStub(FileInstaller::class), speech: $speech)->processItem($this->tracked($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(ItemResolution::Skipped, $result->getValue()->resolution);
        self::assertStringStartsWith('Not synced to the audio, because ', (string) $result->getValue()->report?->summary);
        self::assertSame(self::SRT, file_get_contents($path));
    }

    /**
     * A check refused because its parts cross leaves the file as it was, skipped rather than
     * synced, and the run's line says why in words.
     */
    public function testAgainstTheSpeechAnAnswerWhosePartsCrossIsLeftWithTheReason(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        $crossing = SpeechAlignment::lined(3, [SubtitleSyncPart::range(1, 2, 1.0, 0), SubtitleSyncPart::range(3, null, 1.0, -4_000)], [5.0, 4.0], 3, 0.9, 4.0, 1.3, [SubtitleSpeed::None], 0.9, 0.9, 0, 1.0)->crossing(1);
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturn(Result::successWithObject(self::check($crossing)));

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], self::createStub(FileInstaller::class), speech: $speech)->processItem($this->tracked($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(ItemResolution::Skipped, $result->getValue()->resolution);
        self::assertSame(
            'Not synced to the audio, because the audio lines the subtitle up in parts that cross one another, so 1 of its 3 lines would start before a line that comes earlier in the subtitle',
            (string) $result->getValue()->report?->summary,
        );
        self::assertSame(self::SRT, file_get_contents($path));
    }

    public function testAgainstTheSpeechASubtitleInSyncIsLeft(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturn(Result::successWithObject(self::check(SpeechAlignment::lined(2, [SubtitleSyncPart::everyLine(1.0, 40)], [8.0], 2, 0.9, 8.0, 1.4, [SubtitleSpeed::None], 1.0, 1.0, 40, 1.0))));

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], self::createStub(FileInstaller::class), speech: $speech)->processItem($this->tracked($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(ItemResolution::Skipped, $result->getValue()->resolution);
        self::assertSame('Already in sync with the audio', $result->getValue()->report?->summary);
        self::assertSame(self::SRT, file_get_contents($path));
    }

    /** A Stop that ended the read of the audio is the file's stop, so the file reads as canceled, as a stopped checksum read does. */
    public function testAgainstTheSpeechAStopInsideTheReadOfTheAudioIsTheFilesStop(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturn(Result::noOp('The read of the audio was stopped.', LogLevel::Info));

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], self::createStub(FileInstaller::class), speech: $speech)->processItem($this->tracked($path));

        self::assertTrue($result->isFailure());
        self::assertSame(RunStop::Stop, WorkStops::in($result));
        self::assertSame(LogLevel::Info, $result->getLogLevel());
        self::assertSame(self::SRT, file_get_contents($path));
    }

    /** A Stop leaves every track of a video as it was, because a video written without the later tracks would be half synced. */
    public function testAgainstTheSpeechAStopInsideTheReadOfATrackIsTheVideosStop(): void
    {
        $path = $this->createTemporaryFile('sync-embedded-stopped', 'Movie.mkv');
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturn(Result::noOp('The read of the audio was stopped.', LogLevel::Info));
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('extractFixEmbed')->willReturnCallback(
            /** @param callable(SubtitleTrack, string): Result<string> $fix */
            static function (TaskRunFile $file, SubtitleTrackCollection $received, $planned, callable $fix): Result {
                $fixed = $fix(new SubtitleTrack(), self::SRT);
                self::assertInstanceOf(Result::class, $fixed);

                return $fixed;
            },
        );

        $result = $this->embeddedTask($workflow, $this->tracks(), [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], false, $speech)->processItem($this->tracked($path));

        self::assertTrue($result->isFailure());
        self::assertSame(RunStop::Stop, WorkStops::in($result));
    }

    public function testAgainstTheSpeechASubtitleWithNoVideoIsLeft(): void
    {
        [$root, $path] = $this->sidecar(self::SRT);
        $speech = $this->createMock(SpeechSync::class);
        $speech->expects(self::never())->method('check');

        $result = $this->fileTask($root, [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], self::createStub(FileInstaller::class), speech: $speech, videoId: null)->processItem($this->tracked($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(ItemResolution::Skipped, $result->getValue()->resolution);
        self::assertSame('No video to listen to', $result->getValue()->report?->summary);
    }

    /** Each track gets its own change against the speech, and a refused track is listed with its reason. */
    public function testAgainstTheSpeechEachEmbeddedTrackGetsItsOwnChange(): void
    {
        $path = $this->createTemporaryFile('sync-embedded-speech', 'Movie.mkv');
        $late = self::check(SpeechAlignment::lined(2, [SubtitleSyncPart::everyLine(1.0, -1_000)], [8.0], 2, 0.9, 8.0, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -1_000, 1.0));
        $refused = self::check(SpeechAlignment::refused(2, SpeechRefusal::TooFewLines, 2, 0.4, 1.1, 1.4, [SubtitleSpeed::None], 0.2, 0.3, 0, 1.0));
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturnOnConsecutiveCalls(Result::successWithObject($late), Result::successWithObject($refused));
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('extractFixEmbed')->willReturnCallback(
            /** @param callable(SubtitleTrack, string): Result<string> $fix */
            static function (TaskRunFile $file, SubtitleTrackCollection $received, $planned, callable $fix): Result {
                $synced = $fix(new SubtitleTrack(), self::SRT);
                self::assertInstanceOf(Result::class, $synced);
                self::assertSame("1\r\n00:00:00,000 --> 00:00:02,000\r\nAlpha\r\n\r\n2\r\n00:00:03,000 --> 00:00:05,000\r\nBeta\r\n", $synced->getValue());
                $left = $fix(new SubtitleTrack(), self::SRT);
                self::assertInstanceOf(Result::class, $left);
                self::assertTrue($left->isNoOp());
                self::assertStringStartsWith('Not synced to the audio, because ', $left->getMessage());

                return Result::successWithObject(EmbeddedFixOutcome::embedded([new SubtitleTrackSummary(2, 'eng', 'srt')], [['track' => new SubtitleTrackSummary(3, 'spa', 'srt'), 'reason' => $left->getMessage()]], 'output.mkv'));
            },
        );

        $result = $this->embeddedTask($workflow, $this->tracks(), [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], false, $speech)->processItem($this->tracked($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Synced to the audio: Earlier by 1 s', $result->getValue()->report?->summary);
    }

    /** A track whose match against the audio is weak holds the video at Wait When Unsure, before the workflow installs it. */
    public function testAgainstTheSpeechAWeakTrackHoldsTheVideoWhenUnsure(): void
    {
        $path = $this->createTemporaryFile('sync-embedded-weak', 'Movie.mkv');
        $file = $this->tracked($path);
        $weak = self::check(SpeechAlignment::lined(2, [SubtitleSyncPart::everyLine(1.0, -1_000)], [3.2], 2, 0.9, 3.2, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -1_000, 1.0));
        $speech = self::createStub(SpeechSync::class);
        $speech->method('check')->willReturn(Result::successWithObject($weak));
        $heldAtInstall = null;
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('extractFixEmbed')->willReturnCallback(
            /** @param callable(SubtitleTrack, string): Result<string> $fix */
            static function (TaskRunFile $item, SubtitleTrackCollection $received, $planned, callable $fix) use (&$heldAtInstall): Result {
                $track = new SubtitleTrack();
                $track->setStreamOrder(3);
                $fix($track, self::SRT);
                $heldAtInstall = $item->holdsOutput();

                return Result::successWithObject(EmbeddedFixOutcome::embedded([new SubtitleTrackSummary(3, 'eng', 'srt')], [], 'output.mkv'));
            },
        );

        $result = $this->embeddedTask($workflow, $this->tracks(), [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], false, $speech, finished: 'wait-when-unsure')->processItem($file);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($heldAtInstall);
        self::assertSame(
            NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and in track 3, the lines fit the place Tabularr found in the audio only 3.2 times better than anywhere else, where a sure match fits 5 times better, so the synced file waits in *Staged Files*.'),
            $result->getValue()->reviewReason,
        );
    }

    /** With no change asked for, the method Against the Audio still reads the tracks. */
    public function testAgainstTheSpeechAnEmbeddedRunNeedsNoOffset(): void
    {
        $path = $this->createTemporaryFile('sync-embedded-speech-left', 'Movie.mkv');
        $workflow = $this->createMock(SubtitlesWorkflow::class);
        $workflow->expects(self::once())->method('extractFixEmbed')->willReturn(Result::successWithObject(EmbeddedFixOutcome::unchanged([
            ['track' => new SubtitleTrackSummary(2, 'eng', 'srt'), 'reason' => 'Not synced to the audio, because it has too few lines'],
        ])));

        $result = $this->embeddedTask($workflow, $this->tracks(), [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], false, self::createStub(SpeechSync::class))->processItem($this->tracked($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(ItemResolution::Skipped, $result->getValue()->resolution);
        self::assertSame('Not synced to the audio, because it has too few lines', $result->getValue()->report?->summary);
    }

    /**
     * A video whose every track was left for one cause gives that cause, and one whose tracks were
     * left for different causes counts the tracks and the causes, with a row of tags for each. It is
     * blocked exactly when the audio could not line up one of its tracks.
     *
     * @return iterable<string, array{bool, list<string>, string, bool, list<array{string, list<string>}>}>
     */
    public static function leftTracks(): iterable
    {
        $unclear = 'Not synced to the audio, because the audio does not line the subtitle up clearly';
        $few = static fn(string $lines): string => 'Not synced to the audio, because the subtitle has ' . $lines . ', and a check needs 12';
        yield 'every track in sync' => [true, [SpeechSyncedTrack::IN_SYNC, SpeechSyncedTrack::IN_SYNC], 'Every track is already in sync with the audio', false,
            [['Already in sync with the audio', ['Track 1, eng, SRT', 'Track 2, eng, SRT']]]];
        yield 'one in sync and one that came out the same' => [true, [SpeechSyncedTrack::IN_SYNC, SubtitlesWorkflow::SAME_AS_VIDEO], 'Every track is already in sync with the audio', false,
            [['Already in sync with the audio', ['Track 1, eng, SRT', 'Track 2, eng, SRT']]]];
        yield 'one in sync and one empty' => [true, [SpeechSyncedTrack::IN_SYNC, SubtitlesWorkflow::TRACK_IS_EMPTY], '2 subtitles were left as they were, for 2 different reasons', false,
            [['Already in sync with the audio', ['Track 1, eng, SRT']], ['No cue timing', ['Track 2, eng, SRT']]]];
        yield 'one in sync and one the audio could not line up' => [true, [SpeechSyncedTrack::IN_SYNC, $unclear, $unclear], '3 subtitles were left as they were, for 2 different reasons, and some need a look', true,
            [['Already in sync with the audio', ['Track 1, eng, SRT']], [$unclear, ['Track 2, eng, SRT', 'Track 3, eng, SRT']]]];
        yield 'one empty and one the audio could not line up' => [true, [SubtitleRetimer::NO_TIMING, $unclear], '2 subtitles were left as they were, for 2 different reasons, and some need a look', true,
            [['No cue timing', ['Track 1, eng, SRT']], [$unclear, ['Track 2, eng, SRT']]]];
        yield 'two the audio could not line up for different reasons' => [true, [$few('1 spoken line'), $unclear], '2 subtitles were left as they were, for 2 different reasons, and some need a look', true,
            [[$few('1 spoken line'), ['Track 1, eng, SRT']], [$unclear, ['Track 2, eng, SRT']]]];
        yield 'two the audio could not line up for one reason' => [true, [$unclear, $unclear], $unclear, true,
            [['Not synced', ['Track 1, eng, SRT', 'Track 2, eng, SRT']]]];
        yield 'two with one reason and other figures' => [true, [$few('1 spoken line'), $few('3 spoken lines')], 'No track synced to the audio', true,
            [[$few('1 spoken line'), ['Track 1, eng, SRT']], [$few('3 spoken lines'), ['Track 2, eng, SRT']]]];
        yield 'every track empty' => [true, [SubtitlesWorkflow::TRACK_IS_EMPTY, SubtitleRetimer::NO_TIMING], 'No cue timing', false,
            [['No cue timing', ['Track 1, eng, SRT', 'Track 2, eng, SRT']]]];
        yield 'an offset, with every track empty' => [false, [SubtitlesWorkflow::TRACK_IS_EMPTY], 'No cue timing', false,
            [['No cue timing', ['Track 1, eng, SRT']]]];
        yield 'an offset that changes nothing' => [false, [SubtitlesWorkflow::SAME_AS_VIDEO], 'The new cue times are the same as in the video', false,
            [['The fixed track is the same as in the video', ['Track 1, eng, SRT']]]];
        yield 'an offset, with one track empty and one the same' => [false, [SubtitlesWorkflow::TRACK_IS_EMPTY, SubtitlesWorkflow::SAME_AS_VIDEO], '2 subtitles were left as they were, for 2 different reasons', false,
            [['No cue timing', ['Track 1, eng, SRT']], ['The fixed track is the same as in the video', ['Track 2, eng, SRT']]]];
    }

    /**
     * @param list<string> $reasons
     * @param list<array{string, list<string>}> $rows
     */
    #[DataProvider('leftTracks')]
    public function testAVideoWhoseTracksWereLeftNamesEveryCause(bool $speech, array $reasons, string $summary, bool $blocked, array $rows): void
    {
        $left = [];
        foreach ($reasons as $index => $reason) {
            $left[] = ['track' => new SubtitleTrackSummary($index + 1, 'eng', 'srt'), 'reason' => $reason];
        }
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('extractFixEmbed')->willReturn(Result::successWithObject(EmbeddedFixOutcome::unchanged($left)));
        $options = $speech ? [SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH] : [SubtitleSyncTaskOption::OFFSET => 1_000];

        $result = $this->embeddedTask($workflow, $this->tracks(), $options, false, $speech ? self::createStub(SpeechSync::class) : null)
            ->processItem($this->tracked($this->createTemporaryFile('sync-embedded-left', 'Movie.mkv')));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(ItemResolution::Skipped, $result->getValue()->resolution);
        $report = $result->getValue()->report;
        self::assertNotNull($report);
        self::assertSame($summary, $report->summary);
        self::assertSame($blocked, BlockedReasons::contain(SyncEmbeddedSubtitles::class, $report->summary));
        self::assertSame($rows, array_map(
            static fn(FileReportDetail $detail): array => [$detail->label, array_column($detail->items, 'text')],
            array_values(array_filter($report->details, static fn(FileReportDetail $detail): bool => $detail->label !== '')),
        ));
    }

    private static function check(SpeechAlignment $alignment): SpeechCheck
    {
        $profile = new SpeechProfile(str_repeat("\x80", 2_000), -10.0, new SpeechAudioTrack(1, 'eac3', 6, '5.1', 'en', ''), SpeechChannel::Center);

        return SpeechCheck::ofAlignment($alignment, $profile, 'English', 8_000, '2026-12-09 10:00:00');
    }

    private function tracked(string $path): TaskRunFile
    {
        $file = new TaskRunFile($path);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 40]);

        return $file;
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
    private function fileTask(string $root, array $options, FileInstaller $installer, bool $dry = false, bool $stage = false, ?HardLinkGuard $guard = null, ?SpeechSync $speech = null, ?int $videoId = 7, ?SubtitleFilePlanAdmission $admission = null, string $finished = ''): SyncSubtitleFiles
    {
        $runOptions = new RunOptions([]);
        $runOptions->setScriptDefaults(['finished_output' => $finished !== '' ? $finished : ($stage ? 'always-wait' : 'install'), 'dry_run' => $dry]);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('getTrashDir')->willReturn($root . '/trash');
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $temp = self::createStub(OutputTempPathProvider::class);
        $temp->method('forSource')->willReturn(Result::successWithString($root . '/staged.srt'));
        $checks = self::createStub(SubtitleChecks::class);
        $checks->method('videoOfSubtitle')->willReturn(Result::successWithNullableInt($videoId));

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
            $admission ?? SubtitleFilePlanAdmissionFactory::withoutPlan(),
            $checks,
            $speech ?? self::createStub(SpeechSync::class),
            CueListLoaderFactory::real(),
            new SubtitleNameParser(new LanguageUtils()),
            new TaskDeadline(new SettableMonotonicClock()),
        );
    }

    /** @param array<string, mixed> $options */
    private function embeddedTask(SubtitlesWorkflow $workflow, SubtitleTrackCollection $tracks, array $options, bool $dry, ?SpeechSync $speech = null, ?VideoSubtitlePlanAdmission $admission = null, string $start = '0.000000', string $finished = 'install'): SyncEmbeddedSubtitles
    {
        $runOptions = new RunOptions([]);
        $runOptions->setScriptDefaults(['dry_run' => $dry, 'finished_output' => $finished]);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $provider = self::createStub(SubtitleTrackProvider::class);
        $provider->method('getTrackCollection')->willReturn(Result::successWithObject($tracks));
        $mkv = self::createStub(MkvMergeProvider::class);
        $mkv->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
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
            $admission ?? VideoSubtitlePlanAdmissionFactory::withoutPlan(),
            new \App\Tasks\TrackSelection\SubtitleTrackSelectionFactory(new TaskRunOptions(), new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils())),
            new SpeechSyncedTrack($speech ?? self::createStub(SpeechSync::class), CueListLoaderFactory::real(), new TaskDeadline(new SettableMonotonicClock()), new ResultHandler(FileTransferFactory::silentLogger())),
            self::sourceProbe('{"format":{"start_time":"' . $start . '"},"streams":[{"codec_type":"video","codec_name":"h264"}]}'),
        );
    }
}
