<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Unit\MediaProcessing\Subtitles\Conversion\ConvertPreviewTest;

final class ConvertSubtitlesTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;

    public function testNameRefusalStopsBeforeReadingOrConvertingTheSubtitle(): void
    {
        $folder = $this->createTemporaryDirectory('convert-name-refusal');
        $installer = self::createMock(FileInstaller::class);
        $message = 'The new version cannot be installed';
        $installer->expects(self::once())->method('planNewVersionPath')
            ->with(self::isInstanceOf(TaskRunFile::class), 'ass')->willReturn(Result::fileSystemFailure($message));
        $installer->expects(self::never())->method('installNewVersion');
        $result = $this->task($folder, ['target_format' => 'ass', 'keep_original' => false], $installer)
            ->processItem(new TaskRunFile($folder . '/unreadable.srt'));

        // The batch processor skips a file whose failure holds a refused name in its cause.
        self::assertTrue($result->isFailure());
        self::assertSame($message, $result->getCause()?->getMessage());
        self::assertSame([], glob($folder . '/*'));
    }

    public function testKeptSidecarRefusesAWindowsPathWithoutCuttingItsPairingName(): void
    {
        $folder = $this->createTemporaryDirectory('convert-sidecar-refusal');
        $name = str_repeat('Title', 20) . '.en.srt';
        $policy = \Tests\Support\Config\FixedLongNameConfig::policy('fit_windows_paths', 64);
        $result = $this->task($folder, ['target_format' => 'ass', 'keep_original' => true], namePolicy: $policy)
            ->processItem(new TaskRunFile($folder . '/' . $name));

        // The batch processor skips a file whose failure holds a refused name in its cause.
        self::assertTrue($result->isFailure());
        self::assertSame(\App\Core\Files\LongNameFailure::Refused, $result->getCause()?->getFailureReason());
        self::assertStringContainsString(\App\Core\Files\LongNamePolicy::SETTINGS_REFERENCE, (string) $result->getCause()->getMessage());
        self::assertSame([], glob($folder . '/*'));
    }

    public function testTaskPickerAndPlanAreBothAvailable(): void
    {
        $attribute = (new \ReflectionClass(ConvertSubtitles::class))->getAttributes(Task::class)[0]->newInstance();
        self::assertSame(TaskKeys::of(ConvertSubtitles::class), $attribute->key);
        self::assertSame(SubtitleFilePlan::class, $attribute->planClass);
        self::assertFalse($attribute->requiresPlan);
        self::assertTrue($attribute->stagesOutput);
    }

    /**
     * A version tag would unpair the sidecar from its video, a remembered no-op would skip
     * the file in a later run with the other target, and the picker renders a select only
     * from a list of options.
     */
    public function testTheDefinitionKeepsSidecarNamesAndRunsEveryFileEachTime(): void
    {
        $attribute = (new \ReflectionClass(ConvertSubtitles::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertSame(['update_version_tag'], $attribute->hiddenSharedOptions);
        self::assertFalse($attribute->defaults['update_version_tag']);
        self::assertFalse($attribute->defaults['skip_processed']);
        self::assertTrue($attribute->resolvesSidecars);
        $options = null;
        foreach ($attribute->optionsSchema as $field) {
            if (is_array($field) && ($field['key'] ?? null) === 'target_format') {
                $options = $field['options'] ?? null;
            }
        }
        self::assertSame([['value' => 'srt', 'label' => 'SRT'], ['value' => 'ass', 'label' => 'ASS']], $options);
        self::assertSame(['srt', 'ass', 'ssa', 'vtt'], $attribute->defaults['include_extensions']);
    }

    /** An SSA converts to SRT as an ASS does, because the converter reads it by the ASS rules. */
    public function testAnSsaConvertsToSrt(): void
    {
        $folder = $this->createTemporaryDirectory(TaskKeys::of(ConvertSubtitles::class));
        $source = $folder . '/Episode.en.ssa';
        file_put_contents($source, "[Script Info]\nScriptType: v4.00\n\n[V4 Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, TertiaryColour, BackColour, Bold, Italic, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, AlphaLevel, Encoding\nStyle: Default,Arial,20,16777215,65535,65535,0,0,0,1,2,0,2,10,10,10,0,1\n\n[Events]\nFormat: Marked, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\nDialogue: Marked=0,0:00:01.00,0:00:02.00,Default,,0000,0000,0000,,{\\i1}Hello{\\i0} there\n");

        $result = $this->task($folder, ['target_format' => 'srt', 'keep_original' => true])->processItem(new TaskRunFile($source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
        self::assertSame("1\n00:00:01,000 --> 00:00:02,000\n<i>Hello</i> there\n", str_replace("\r\n", "\n", (string) file_get_contents($folder . '/Episode.en.srt')));
        self::assertSame('Converted SSA to SRT', $result->getValue()->report?->summary);
    }

    public function testEachDirectionWritesExactlyThePreviewedBytesWhenTheOriginalIsKept(): void
    {
        $samples = [
            ['ass', 'srt', "[Script Info]\nTitle: Test\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\nDialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,{\\i1}Hello{\\i0}\n"],
            ['vtt', 'srt', "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello\n"],
            ['srt', 'ass', "1\n00:00:01,000 --> 00:00:02,000\n<i>Hello</i>\n"],
        ];
        foreach ($samples as [$sourceFormat, $targetFormat, $text]) {
            $folder = $this->createTemporaryDirectory(TaskKeys::of(ConvertSubtitles::class));
            $source = $folder . '/Episode.en.' . $sourceFormat;
            file_put_contents($source, $text);
            $expected = ConvertPreviewTest::preview()->fromText($text, $source, $targetFormat);
            self::assertTrue($expected->isSuccess(), $expected->getMessage());

            $task = $this->task($folder, ['target_format' => $targetFormat, 'keep_original' => true]);
            $result = $task->processItem(new TaskRunFile($source));
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertTrue($result->getValue()->changed);
            self::assertTrue($result->getValue()->needsUpdate);
            self::assertSame(OutputKind::AddIndependent, $result->getValue()->outputs[0]->kind);
            self::assertSame($expected->getValue()['afterText'], file_get_contents($folder . '/Episode.en.' . $targetFormat));
            self::assertSame($text, file_get_contents($source));
        }
    }

    public function testAConflictSkipsWithoutChangingEitherFile(): void
    {
        $folder = $this->createTemporaryDirectory('convert-conflict');
        $source = $folder . '/Episode.en.srt';
        $target = $folder . '/Episode.en.ass';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        file_put_contents($target, 'existing');

        $result = $this->task($folder, ['target_format' => 'ass'])->processItem(new TaskRunFile($source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->isSkipped());
        self::assertSame('The target subtitle already exists', $result->getValue()->report?->summary);
        self::assertSame(\App\Core\Models\LogLevel::Info, $result->getLogLevel());
        self::assertSame('Skipped Episode.en.srt: The target subtitle already exists.', $result->getMessage());
        self::assertNull($result->getCategory());
        self::assertSame('existing', file_get_contents($target));
    }

    public function testReplacingTheOriginalUsesTheFileInstallerWithPreviewedBytes(): void
    {
        $folder = $this->createTemporaryDirectory('convert-replace');
        $source = $folder . '/Episode.en.srt';
        $text = "1\n00:00:01,000 --> 00:00:02,000\n<i>Hello</i>\n";
        file_put_contents($source, $text);
        $expected = ConvertPreviewTest::preview()->fromText($text, $source, 'ass');
        self::assertTrue($expected->isSuccess(), $expected->getMessage());
        $installer = $this->createMock(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->expects($this->once())->method('installNewVersion')
            ->with(self::isInstanceOf(TaskRunFile::class), self::anything(), 'ass')
            ->willReturnCallback(static function (TaskRunFile $file, string $temp) use ($expected): Result {
                self::assertSame($expected->getValue()['afterText'], file_get_contents($temp));
                return Result::success();
            });

        $result = $this->task($folder, ['target_format' => 'ass', 'keep_original' => false], $installer)
            ->processItem(new TaskRunFile($source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $masterOptions
     */
    private function task(string $folder, array $options, ?FileInstaller $installer = null, array $masterOptions = [], (OutputTempPathProvider&\PHPUnit\Framework\MockObject\Stub)|null $paths = null, ?\App\Tasks\SubtitleApply\SubtitleFilePlanAdmission $admission = null, ?\App\Core\Files\LongNamePolicy $namePolicy = null): ConvertSubtitles
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with($masterOptions));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $paths ??= self::createStub(OutputTempPathProvider::class);
        $paths->method('forSource')->willReturnCallback(
            static fn(string $source, ?string $extension): Result => Result::successWithString(
                $folder . '/output.' . $extension,
            ),
        );

        if ($installer === null) {
            $installer = self::createStub(FileInstaller::class);
            $installer->method('planNewVersionPath')->willReturn(Result::success());
        }

        return new ConvertSubtitles(
            $config,
            $logger,
            $handler,
            ConvertPreviewTest::preview(),
            $admission ?? SubtitleFilePlanAdmissionFactory::withoutPlan(),
            $taskOptions,
            $paths,
            $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice()),
            $installer,
            $namePolicy ?? \Tests\Support\Config\FixedLongNameConfig::policy(),
        );
    }
    /** A dry run reports the change without producing or installing subtitle bytes. */
    public function testDryRunPreservesSourceAndCreatesNoOutput(): void
    {
        $folder = $this->createTemporaryDirectory('convert-dry');
        $source = $folder . '/Episode.en.srt';
        $text = "1\n00:00:01,000 --> 00:00:02,000\nHello\n";
        file_put_contents($source, $text);
        $installer = $this->createMock(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->expects(self::never())->method('installNewVersion');
        $paths = $this->createMock(OutputTempPathProvider::class);
        $paths->expects(self::never())->method('forSource');
        $paths->expects(self::never())->method('release');
        $result = $this->task($folder, ['target_format' => 'ass'], $installer, ['dry_run' => true], $paths)->processItem(new TaskRunFile($source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertFalse($result->getValue()->changed);
        self::assertSame([], $result->getValue()->outputs);
        self::assertSame($text, file_get_contents($source));
        self::assertSame(['Episode.en.srt'], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])));
    }

    /** The converted ASS file carries every requested style value and its independent identity. */
    public function testUppercaseConversionUsesRequestedAssStyleAndReleasesScratch(): void
    {
        $folder = $this->createTemporaryDirectory('convert-style');
        $source = $folder . '/Episode.en.SRT';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $paths = $this->createMock(OutputTempPathProvider::class);
        $paths->expects(self::once())->method('release')->with($folder . '/output.ass');
        $result = $this->task($folder, [
            'target_format' => 'ASS', 'keep_original' => true, 'font' => 'Verdana', 'size' => 64,
            'text_color' => '#123456', 'outline' => 3.5, 'shadow' => 2.25, 'bottom_margin' => 75,
        ], paths: $paths)->processItem(new TaskRunFile($source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame($folder . '/Episode.en.ass', $outcome->outputs[0]->path);
        self::assertSame(OutputKind::AddIndependent, $outcome->outputs[0]->kind);
        self::assertSame('Converted SRT to ASS', $outcome->report?->summary);
        self::assertStringContainsString('Style: Default,Verdana,64,&H00563412,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,3.5,2.25,2,10,10,75,1', (string) file_get_contents($folder . '/Episode.en.ass'));
        self::assertFileDoesNotExist($folder . '/output.ass');
    }

    /** A held independent output stays in scratch until the user accepts it. */
    public function testHeldConversionRetainsScratchWithoutDeclaringAnInstalledOutput(): void
    {
        $folder = $this->createTemporaryDirectory('convert-held');
        $source = $folder . '/Episode.en.srt';
        $text = "1\n00:00:01,000 --> 00:00:02,000\nHello\n";
        file_put_contents($source, $text);
        $paths = $this->createMock(OutputTempPathProvider::class);
        $paths->expects(self::never())->method('release');
        $result = $this->task($folder, ['target_format' => 'ass', 'keep_original' => true], masterOptions: ['finished_output' => 'always-wait'], paths: $paths)->processItem(new TaskRunFile($source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isStaged());
        self::assertFalse($outcome->changed);
        self::assertSame([], $outcome->outputs);
        self::assertSame($folder . '/output.ass', $outcome->stagedFiles[0]->tempPath);
        self::assertSame($folder . '/Episode.en.ass', $outcome->stagedFiles[0]->finalPath);
        self::assertSame(OutputKind::AddIndependent, $outcome->stagedFiles[0]->kind);
        self::assertFileExists($folder . '/output.ass');
        self::assertFileDoesNotExist($folder . '/Episode.en.ass');
        self::assertSame($text, file_get_contents($source));
    }

    /** An installation refusal preserves the source and removes the uninstalled scratch file. */
    public function testInstallFailurePreservesTheSourceAndReleasesScratch(): void
    {
        $folder = $this->createTemporaryDirectory('convert-install-refused');
        $source = $folder . '/Episode.en.srt';
        $text = "1\n00:00:01,000 --> 00:00:02,000\nHello\n";
        file_put_contents($source, $text);
        $installer = $this->createMock(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->expects(self::once())->method('installNewVersion')->willReturn(Result::fileSystemFailure('Install refused.'));
        $paths = $this->createMock(OutputTempPathProvider::class);
        $paths->expects(self::once())->method('release')->with($folder . '/output.ass');
        $result = $this->task($folder, ['target_format' => 'ass'], $installer, paths: $paths)->processItem(new TaskRunFile($source));

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame($text, file_get_contents($source));
        self::assertFileDoesNotExist($folder . '/output.ass');
        self::assertFileDoesNotExist($folder . '/Episode.en.ass');
    }

    /** The installer's held replacement remains available for review. */
    public function testHeldReplacementRetainsTheInstallersScratchFile(): void
    {
        $folder = $this->createTemporaryDirectory('convert-replacement-held');
        $source = $folder . '/Episode.en.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $installer = $this->createMock(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->expects(self::once())->method('installNewVersion')->willReturnCallback(static function (TaskRunFile $file): Result {
            $file->setHoldsOutput(true);
            return Result::success();
        });
        $paths = $this->createMock(OutputTempPathProvider::class);
        $paths->expects(self::never())->method('release');
        $result = $this->task($folder, ['target_format' => 'ass'], $installer, paths: $paths)->processItem(new TaskRunFile($source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($folder . '/output.ass');
        self::assertSame([], $result->getValue()->outputs);
    }

    /** The fingerprint is checked before the line choices, so a changed file says it changed. */
    public function testAChangedFileWithLineChoicesIsRefusedAsChanged(): void
    {
        $folder = $this->createTemporaryDirectory('convert-plan-lines-changed');
        $source = $folder . '/Episode.en.srt';
        $text = "1\n00:00:01,000 --> 00:00:02,000\nHello\n";
        file_put_contents($source, $text);
        $plan = SubtitleFilePlan::fromArray(['version' => 1, 'entries' => [['video_id' => 4, 'path' => $source, 'fingerprint' => ['size' => strlen($text) + 1, 'mtime' => filemtime($source)], 'line_overrides' => ['cue:1' => 'keep']]]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $result = $this->task($folder, ['target_format' => 'ass'], admission: SubtitleFilePlanAdmissionFactory::forPlan($plan->getValue()))->processItem(new TaskRunFile($source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(basename($source) . ' changed after ' . NameMark::of('Edit Subtitles') . ' read it, so it was left as it is. Open it in ' . NameMark::of('Edit Subtitles') . ' again', $result->getValue()->report?->summary);
    }

    /** Conversion rejects a plan carrying line choices instead of ignoring those choices. */
    public function testLineChoicesPreserveTheSourceAndSkipConversion(): void
    {
        $folder = $this->createTemporaryDirectory('convert-plan-lines');
        $source = $folder . '/Episode.en.srt';
        $text = "1\n00:00:01,000 --> 00:00:02,000\nHello\n";
        file_put_contents($source, $text);
        $plan = SubtitleFilePlan::fromArray(['version' => 1, 'entries' => [['video_id' => 4, 'path' => $source, 'fingerprint' => ['size' => strlen($text), 'mtime' => filemtime($source)], 'line_overrides' => ['cue:1' => 'keep']]]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $result = $this->task($folder, ['target_format' => 'ass'], admission: SubtitleFilePlanAdmissionFactory::forPlan($plan->getValue()))->processItem(new TaskRunFile($source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->isSkipped());
        self::assertSame('Cue choices are not accepted by this task', $result->getValue()->report?->summary);
        self::assertSame($text, file_get_contents($source));
        self::assertFileDoesNotExist($folder . '/Episode.en.ass');
    }


    /** @return iterable<string, array{string, string, bool, bool, bool, bool}> */
    public static function reportPaths(): iterable
    {
        yield 'unsupported' => ['unsupported', 'SSA cannot be converted to ASS', false, false, false, false];
        yield 'conflict' => ['conflict', 'The target subtitle already exists', false, false, false, true];
        yield 'changed part' => ['changed', 'Converted SRT to ASS', true, false, false, false];
        yield 'changed replacement' => ['replacement', 'Converted SRT to ASS', true, false, false, false];
        yield 'staged part' => ['staged', 'Converted SRT to ASS', false, false, false, false];
        yield 'dry' => ['dry', 'Would convert SRT to ASS', false, true, false, false];
        yield 'read' => ['read', 'Could not read the subtitle', false, false, true, false];
        yield 'converter' => ['converter', 'Could not convert the subtitle', false, false, true, false];
        yield 'temp path' => ['temp', 'Could not write the converted subtitle', false, false, true, false];
        yield 'install' => ['install', 'Could not install the converted subtitle', false, false, true, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary, bool $changed, bool $dry, bool $failure, bool $skipped): void
    {
        $folder = $this->createTemporaryDirectory('convert-reports');
        $source = $folder . '/Episode.' . ($path === 'unsupported' ? 'ssa' : 'srt');
        if ($path !== 'read') {
            file_put_contents($source, $path === 'converter' ? 'invalid subtitle text' : "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        }
        if ($path === 'conflict') {
            file_put_contents($folder . '/Episode.ass', 'existing');
        }
        $paths = null;
        if ($path === 'temp') {
            $paths = self::createStub(OutputTempPathProvider::class);
            $paths->method('forSource')->willReturn(Result::fileSystemFailure('/private/input tool detail'));
        }
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->method('installNewVersion')->willReturn($path === 'install'
            ? Result::fileSystemFailure('/private/input tool detail') : Result::success());
        $result = $this->task(
            $folder,
            ['target_format' => 'ass', 'keep_original' => !in_array($path, ['install', 'replacement'], true)],
            $installer,
            ['dry_run' => $dry, 'finished_output' => $path === 'staged' ? 'always-wait' : 'install'],
            $paths,
        )->processItem(new TaskRunFile($source));
        $detailsExpected = in_array($path, ['temp', 'install'], true);
        $tags = [];

        if ($failure) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/private/', $report->summary);
            self::assertStringNotContainsString('tool detail', $report->summary);
            if ($detailsExpected) {
                self::assertStringContainsString('tool detail', $report->details[0]->text);
            }
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame($skipped ? ItemResolution::Skipped : ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($changed, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        $actual = [];
        foreach ($outcome->report->details as $detail) {
            if ($detail->kind === 'tags') {
                $actual[] = [$detail->label, $detail->tone];
                self::assertNotEmpty($detail->items);
            }
        }
        self::assertSame($tags, $actual);

        self::assertSame($path === 'staged', $outcome->isStaged());
    }

}
