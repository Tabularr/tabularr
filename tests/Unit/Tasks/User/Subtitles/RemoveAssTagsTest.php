<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\FileTransfer;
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
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\AssSrtReport;
use App\Tasks\User\Subtitles\RemoveAssTagsFromEmbeddedSrt;
use App\Tasks\User\Subtitles\RemoveAssTagsFromSrtFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsHardLinkGuard;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Subtitles\VideoSubtitlePlanAdmissionFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Unit\MediaProcessing\Subtitles\Conversion\AssSrtConverterTest;

/** Tests both task entry points with the real converter and disposable media. */
final class RemoveAssTagsTest extends TestCase
{
    use BuildsHardLinkGuard;
    use CreatesTemporaryDirectories;

    public function testRegistrationDeclaresTheWarningAndSidecarScope(): void
    {
        $registry = new TaskRegistry();
        // The files task keeps the position tags by default, so its warning says they keep their place.
        foreach ([RemoveAssTagsFromSrtFiles::class => AssSrtReport::NOTICE_KEEPING_POSITIONS, RemoveAssTagsFromEmbeddedSrt::class => AssSrtReport::NOTICE] as $class => $notice) {
            $task = $registry->forClass($class);
            self::assertNotNull($task);
            self::assertSame($notice, $task->getNotice());
            self::assertTrue($task->getDefaultOptions()['check_file_use']);
            self::assertFalse($task->getDefaultOptions()['skip_processed']);
        }
    }

    /** @return iterable<string, array{bool, bool, bool}> */
    public static function sidecarModes(): iterable
    {
        yield 'plain' => [false, false, false];
        yield 'changed' => [true, false, false];
        yield 'dry run' => [true, true, false];
        yield 'staged' => [true, false, true];
    }

    #[DataProvider('sidecarModes')]
    public function testSidecarsPreserveUntouchedBytesAndReportChanges(bool $tagged, bool $dry, bool $stage): void
    {
        $root = $this->createTemporaryDirectory('plain-srt');
        $path = $root . '/Movie.en.srt';
        $text = "1\r\n00:00:01,000 --> 00:00:06,000\r\n" . ($tagged ? '{\\an8}{\\i1}' : '') . "Alpha\r\n\r\n2\r\n00:00:03,000 --> 00:00:08,000\r\nBeta\r\n\r\n";
        file_put_contents($path, $text);
        touch($path, 1000000000);
        mkdir($root . '/trash');
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects($tagged && !$dry && !$stage ? self::once() : self::never())->method('recordInPlaceEdit')->willReturn(Result::success());
        // With Keep Position Tags off, so the position tag goes with the rest.
        $result = $this->fileTask($root, $installer, $dry, $stage, options: [RemoveAssTagsFromSrtFiles::KEEP_POSITION_TAGS => false])
            ->processItem(new TaskRunFile($path));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertNotNull($outcome->report);
        if (!$tagged || $dry || $stage) {
            clearstatcache(true, $path);
            self::assertSame($text, file_get_contents($path));
            self::assertSame(1000000000, filemtime($path));
        }
        if (!$tagged) {
            self::assertSame(ItemResolution::Skipped, $outcome->resolution);
            self::assertSame('No ASS tags to remove', $outcome->report->summary);
            return;
        }
        self::assertSame(!$dry && !$stage, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertSame($stage, $outcome->isStaged());
        self::assertSame(['Translated to SRT', 'Removed', 'Cues merged'], array_column($outcome->report->details, 'label'));
        self::assertSame([FileReportTagTone::Changed, FileReportTagTone::Removed, FileReportTagTone::Changed], array_column($outcome->report->details, 'tone'));
        if (!$dry) {
            $after = file_get_contents($stage ? $root . '/staged.srt' : $path);
            self::assertIsString($after);
            self::assertStringNotContainsString('{\\', $after);
            self::assertStringContainsString("<i>Alpha</i>\r\nBeta", $after);
        }
    }

    /**
     * A run with the task's defaults keeps the position tags, which players read in an SRT
     * file, and a subtitle that holds only kept tags is left as it is.
     */
    public function testADefaultRunKeepsPositionTagsAndTheTagsListed(): void
    {
        $root = $this->createTemporaryDirectory('plain-srt-kept');
        mkdir($root . '/trash');
        $path = $root . '/Movie.en.srt';
        file_put_contents($path, "1\r\n00:00:01,000 --> 00:00:06,000\r\n{\\an8\\fs30}{\\i1}Alpha\r\n\r\n");
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());

        $result = $this->fileTask($root, $installer)->processItem(new TaskRunFile($path));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame("1\r\n00:00:01,000 --> 00:00:06,000\r\n{\\an8}<i>Alpha</i>\r\n\r\n", file_get_contents($path));

        file_put_contents($path, "1\r\n00:00:01,000 --> 00:00:06,000\r\n{\\an8\\pos(20,30)}Alpha\r\n\r\n");
        $result = $this->fileTask($root, $installer, options: [RemoveAssTagsFromSrtFiles::TAGS_TO_KEEP => ['pos']])->processItem(new TaskRunFile($path));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(ItemResolution::Skipped, $result->getValue()->resolution);
        self::assertSame('No ASS tags to remove', $result->getValue()->report?->summary);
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
        [$root, $path] = $this->sidecar();
        $other = $root . '/seeded.srt';
        self::assertTrue(link($path, $other));
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());
        $item = new TaskRunFile($path);

        $result = $this->fileTask($root, $installer, guard: $this->hardLinkGuard($policy, $root))->processItem($item);

        $before = self::TAGGED;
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
            [$root, $path] = $this->sidecar();
            self::assertTrue(link($path, $root . '/seeded.srt'));

            $result = $this->fileTask($root, self::createStub(FileInstaller::class), true, guard: $this->hardLinkGuard($policy, $root))->processItem(new TaskRunFile($path));

            self::assertSame($policy === HardLinkPolicy::Skip, $result->isFileInUseNoOp(), $result->getMessage());
            self::assertSame($policy !== HardLinkPolicy::Skip, $result->isSuccess() && $result->getValue()->wouldChange);
            self::assertSame(2, HardLinkCount::of($path));
        }
    }

    /** A path the app does not edit, such as a link to outside every library, keeps its bytes and archives none. */
    public function testARefusedEditInPlaceIsTheFilesSummary(): void
    {
        [$root, $path] = $this->sidecar();

        $result = $this->fileTask($root, self::createStub(FileInstaller::class), guard: $this->outsideLibrariesGuard('It leads outside.'))->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertSame('It leads outside.', $result->getMessage());
        self::assertSame(self::TAGGED, file_get_contents($path));
        self::assertSame([], glob($root . '/trash/*.srt'));
    }

    /** The system's reason is the file's, and nothing is archived for a linked subtitle that stays. */
    public function testALinkedSubtitleThatRefusesTheWriteFailsWithTheReason(): void
    {
        [$root, $path] = $this->sidecar();
        self::assertTrue(link($path, $root . '/seeded.srt'));
        chmod($path, 0444);
        if (is_writable($path)) {
            self::markTestSkipped('This account writes a read-only file.');
        }

        $result = $this->fileTask($root, self::createStub(FileInstaller::class), guard: $this->hardLinkGuard(HardLinkPolicy::InPlace, $root))->processItem(new TaskRunFile($path));

        chmod($path, 0666);
        self::assertTrue($result->isFailure());
        self::assertSame('Could not install the changed subtitle', $result->getMessage());
        self::assertStringContainsString('Permission denied', (string) $result->getCause()?->getCause()?->getMessage());
        self::assertSame(self::TAGGED, file_get_contents($path));
        self::assertSame([], glob($root . '/trash/*.srt'));
    }

    /** Another account's subtitle in a folder the app may write is replaced, as it always was. */
    public function testASubtitleOfOneNameIsReplacedWhoeverMayWriteIt(): void
    {
        [$root, $path] = $this->sidecar();
        chmod($path, 0444);
        if (PHP_OS_FAMILY === 'Windows' || is_writable($path)) {
            chmod($path, 0666);
            self::markTestSkipped('A read-only file stands for another account\'s only where a rename may replace it.');
        }
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());

        $result = $this->fileTask($root, $installer)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotSame(self::TAGGED, file_get_contents($path));
    }

    /** A link to a subtitle stays a link, and the file it leads to takes the change. */
    public function testALinkedPathStaysALink(): void
    {
        [$root, $path] = $this->sidecar();
        rename($path, $root . '/target.srt');
        if (!@symlink($root . '/target.srt', $path)) {
            self::markTestSkipped('This account makes no symbolic link.');
        }
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());

        $result = $this->fileTask($root, $installer)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue(is_link($path));
        self::assertNotSame(self::TAGGED, file_get_contents($root . '/target.srt'));
    }

    /**
     * A subtitle installed in place, with Finished Output at Install, asks for the room an output
     * needs, as one that waits in Staged Files does, and a disk without it leaves the subtitle and
     * the trash as they were.
     */
    public function testASubtitleInstalledInPlaceAsksForTheRoomAnOutputNeeds(): void
    {
        [$root, $path] = $this->sidecar();
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturn(Result::success());

        $result = $this->fileTask($root, $installer, transfer: FileTransferFactory::sameDeviceWithFreeSpace(10.0))->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not install the changed subtitle', $result->getMessage());
        self::assertStringStartsWith('The disk of ', (string) $result->getCause()?->getCause()?->getMessage());
        self::assertStringContainsString('the output of', (string) $result->getCause()?->getCause()?->getMessage());
        self::assertSame(self::TAGGED, file_get_contents($path));
        self::assertSame([], glob($root . '/trash/*'));
    }

    public function testASubtitleThatIsGoneFailsWithTheReason(): void
    {
        [$root, $path] = $this->sidecar();
        unlink($path);

        $result = $this->fileTask($root, self::createStub(FileInstaller::class))->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not read the subtitle', $result->getMessage());
    }

    private const string TAGGED = "1\r\n00:00:01,000 --> 00:00:06,000\r\n{\\i1}Alpha\r\n\r\n";

    /** @return array{string, string} the folder and the sidecar's path */
    private function sidecar(): array
    {
        $root = $this->createTemporaryDirectory('plain-srt-links');
        mkdir($root . '/trash');
        file_put_contents($root . '/Movie.en.srt', self::TAGGED);

        return [$root, $root . '/Movie.en.srt'];
    }

    /** @param array<string, mixed> $options the run's task options, each missing one at its default */
    private function fileTask(
        string $root,
        FileInstaller $installer,
        bool $dry = false,
        bool $stage = false,
        ?HardLinkGuard $guard = null,
        array $options = [],
        ?FileTransfer $transfer = null,
    ): RemoveAssTagsFromSrtFiles {
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $config = self::createStub(Config::class);
        $options = new RunOptions([]);
        $options->setScriptDefaults(['finished_output' => $stage ? 'always-wait' : 'install', 'dry_run' => $dry]);
        $config->method('runOptions')->willReturn($options);
        $config->method('getTrashDir')->willReturn($root . '/trash');
        $temp = self::createStub(OutputTempPathProvider::class);
        $temp->method('forSource')->willReturn(Result::successWithString($root . '/staged.srt'));

        return new RemoveAssTagsFromSrtFiles(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            AssSrtConverterTest::textConverter(),
            $guard ?? $this->unlinkedFileGuard(),
            new SubtitleFileInstall(
                $transfer ?? FileTransferFactory::sameDevice(),
                new FlatTrashPathProvider(static fn(): string => $root . '/trash'),
                $installer,
                new ResultHandler(FileTransferFactory::silentLogger()),
            ),
            FileTransferFactory::sameDevice(),
            $temp,
            SubtitleFilePlanAdmissionFactory::withoutPlan(),
            $taskOptions,
        );
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function embeddedModes(): iterable
    {
        yield 'untagged' => [false, false];
        yield 'tagged' => [true, false];
        yield 'dry' => [true, true];
    }

    #[DataProvider('embeddedModes')]
    public function testEmbeddedTracksUseTheWorkflowAndSkipWithoutARemux(bool $tagged, bool $dry): void
    {
        $path = $this->createTemporaryFile('embedded-plain-srt', 'Movie.mkv');
        file_put_contents($path, 'video bytes');
        touch($path, 1000000000);
        $config = self::createStub(Config::class);
        $options = new RunOptions([]);
        $options->setScriptDefaults(['dry_run' => $dry, 'finished_output' => 'install']);
        $config->method('runOptions')->willReturn($options);
        $track = new SubtitleTrack();
        $track->setId(2);
        $track->setExtension('srt');
        $tracks = new SubtitleTrackCollection([$track]);
        $provider = self::createStub(SubtitleTrackProvider::class);
        $provider->method('getTrackCollection')->willReturn(Result::successWithObject($tracks));
        $mkv = self::createStub(MkvMergeProvider::class);
        $mkv->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $workflow = $this->createMock(SubtitlesWorkflow::class);
        $workflow->expects(self::once())->method('extractFixEmbed')->willReturnCallback(
            /** @param callable(SubtitleTrack, string): Result<string> $fix */
            static function (TaskRunFile $file, SubtitleTrackCollection $received, $planned, callable $fix) use ($tracks, $track, $tagged, $dry): Result {
                self::assertSame($tracks, $received);
                $converted = $fix($track, "1\n00:00:01,000 --> 00:00:06,000\n" . ($tagged ? '{\\i1}' : '') . "Alpha\n\n");
                self::assertInstanceOf(Result::class, $converted);
                self::assertTrue($converted->isSuccess() || $converted->isNoOp());
                $summary = new SubtitleTrackSummary(2, 'eng', 'srt');
                if (!$tagged) {
                    self::assertTrue($converted->isNoOp());
                    self::assertSame('No ASS tags', $converted->getMessage());
                    return Result::successWithObject(EmbeddedFixOutcome::unchanged([['track' => $summary, 'reason' => 'No ASS tags']]));
                }
                self::assertTrue($converted->isSuccess());
                $convertedText = $converted->getValue();
                self::assertIsString($convertedText);
                self::assertStringContainsString('<i>Alpha</i>', $convertedText);
                return Result::successWithObject($dry ? EmbeddedFixOutcome::dryRun([$summary], []) : EmbeddedFixOutcome::embedded([$summary], [], 'output.mkv'));
            },
        );
        $task = new RemoveAssTagsFromEmbeddedSrt(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            $workflow,
            $provider,
            $mkv,
            self::createStub(SubtitleHelper::class),
            self::createStub(ContainerSubtitleTracks::class),
            LiveFileQueryFactory::create(),
            AssSrtConverterTest::textConverter(),
            VideoSubtitlePlanAdmissionFactory::withoutPlan(),
            new \App\Tasks\TrackSelection\SubtitleTrackSelectionFactory(new \App\Tasks\Execution\TaskRunOptions(), new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils())),
        );
        $result = $task->processItem(new TaskRunFile($path));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertSame($tagged && !$dry, $outcome->changed);
        self::assertSame($tagged && $dry, $outcome->wouldChange);
        self::assertSame('video bytes', file_get_contents($path));
        clearstatcache(true, $path);
        self::assertSame(1000000000, filemtime($path));
        self::assertNotNull($outcome->report);
        self::assertSame($tagged ? ($dry ? 'Would remove ASS tags' : 'Removed ASS tags') : 'No ASS tags', $outcome->report->summary);
    }
}
