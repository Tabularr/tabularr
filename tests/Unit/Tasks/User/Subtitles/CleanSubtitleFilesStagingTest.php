<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SubtitleLanguageFromName;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Clean Subtitle Files stages its output as Fix Subtitle Files does: with Finished Output at Always
 * Wait it cleans a copy of the file and holds the copy in Staged Files, and the file stays as it
 * was. At Wait When Unsure it holds a copy whose cleaner removed a cue at exactly the Removal Score
 * Threshold, with the reason, and installs any other copy over the file at once. At Install it
 * cleans the file where it stands, as before.
 */
final class CleanSubtitleFilesStagingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir = '';
    private string $path = '';
    private RunOptions $runOptions;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('clean-staging');
        $this->path = $this->dir . '/Show S01E01.en.srt';
        file_put_contents($this->path, "1\n00:00:01,000 --> 00:00:02,000\nSubtitles by someone\n\n2\n00:00:03,000 --> 00:00:04,000\nHello there\n");
        $this->runOptions = new RunOptions([]);
    }

    public function testCleanSubtitleFilesStagesItsOutputAndOpensEditSubtitlesOnClean(): void
    {
        $definition = (new TaskRegistry())->get('4b48ea81');

        self::assertNotNull($definition);
        self::assertTrue($definition->stagesOutput());
        self::assertSame(['kind' => 'open-editor', 'parameters' => ['label' => 'Open in Edit Subtitles', 'editor' => 'edit-subtitles', 'step' => 'clean']], $definition->stagedAdjustmentOf(\App\Tasks\Contracts\StagedAdjustmentKind::OpenEditor)?->toArray());
    }

    public function testAlwaysWaitHoldsACleanedCopyAndLeavesTheFile(): void
    {
        $this->runOptions->setScriptDefaults(['finished_output' => 'always-wait']);
        $workflow = $this->createMock(SubtitlesWorkflow::class);
        $workflow->expects(self::never())->method('cleanSubtitle');
        $workflow->method('cleanSubtitleCopy')->willReturnCallback($this->cleansTheCopy([]));
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects(self::never())->method('installInPlaceEdit');

        $outcome = $this->outcome($workflow, $installer);

        self::assertTrue($outcome->isStaged());
        self::assertSame(StagedFileRole::InPlace, $outcome->stagedFiles[0]->role);
        self::assertSame($this->path, $outcome->stagedFiles[0]->finalPath);
        self::assertSame("cleaned\n", file_get_contents($outcome->stagedFiles[0]->tempPath));
        self::assertStringContainsString('Subtitles by someone', (string) file_get_contents($this->path));
        self::assertNull($outcome->reviewReason);
        self::assertSame('Cleaned the subtitle', $outcome->report?->summary);
    }

    public function testWaitWhenUnsureHoldsACopyWhoseCleanerRemovedACueAtTheThreshold(): void
    {
        $this->runOptions->setScriptDefaults(['finished_output' => 'wait-when-unsure']);
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('cleanSubtitleCopy')->willReturnCallback($this->cleansTheCopy([self::line('Subtitles by someone', 1.0)]));
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects(self::never())->method('installInPlaceEdit');

        $outcome = $this->outcome($workflow, $installer);

        self::assertTrue($outcome->isStaged());
        self::assertSame(
            NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the cleaner removed the cue at 0:01, "Subtitles by someone", whose score is exactly the Removal Score Threshold of 3 points, so the cleaned subtitle waits in *Staged Files*.'),
            $outcome->reviewReason,
        );
    }

    public function testWaitWhenUnsureInstallsACopyItIsSureOf(): void
    {
        $this->runOptions->setScriptDefaults(['finished_output' => 'wait-when-unsure']);
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('cleanSubtitleCopy')->willReturnCallback($this->cleansTheCopy([]));
        $installed = [];
        $installer = self::createStub(FileInstaller::class);
        $installer->method('installInPlaceEdit')->willReturnCallback(function (TaskRunFile $file, string $temp) use (&$installed): Result {
            $installed[] = [$file->getRealPath(), file_get_contents($temp)];

            return Result::successWithObject(FileReplacement::make($file->getRealPath(), $file->getRealPath(), null));
        });

        $outcome = $this->outcome($workflow, $installer);

        self::assertFalse($outcome->isStaged());
        self::assertTrue($outcome->changed);
        self::assertSame([[$this->path, "cleaned\n"]], $installed);
    }

    public function testACopyThatNeedsNoCleanIsLeftAndRemoved(): void
    {
        $this->runOptions->setScriptDefaults(['finished_output' => 'always-wait']);
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('cleanSubtitleCopy')->willReturnCallback(static function (SubtitleFile $file, SubtitleFile $copy): Result {
            file_put_contents($copy->getRealPath(), 'copy');

            return Result::noOp('already clean');
        });

        $outcome = $this->outcome($workflow, self::createStub(FileInstaller::class));

        self::assertFalse($outcome->isStaged());
        self::assertSame('The subtitle is already clean', $outcome->report?->summary);
        self::assertFileDoesNotExist($this->dir . '/.tmp/staged.srt');
    }

    /**
     * @param list<SubtitleLine> $atThreshold
     * @return \Closure(SubtitleFile, SubtitleFile): Result<SubtitleFile>
     */
    private function cleansTheCopy(array $atThreshold): \Closure
    {
        return static function (SubtitleFile $file, SubtitleFile $copy) use ($atThreshold): Result {
            file_put_contents($copy->getRealPath(), "cleaned\n");
            foreach ($atThreshold as $line) {
                $copy->getCleanerData()->addPurgeBlock($line);
                $copy->getCleanerData()->addThresholdRemoval($line);
            }

            return Result::successWithObject($copy);
        };
    }

    private function outcome(SubtitlesWorkflow $workflow, FileInstaller $installer): ProcessOutcome
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($this->runOptions);
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize([]);
        $temps = self::createStub(OutputTempPathProvider::class);
        @mkdir($this->dir . '/.tmp');
        $temps->method('forSource')->willReturn(Result::successWithString($this->dir . '/.tmp/staged.srt'));
        $factory = self::createStub(TaskRunFileFactory::class);
        $factory->method('createSubtitleFile')->willReturnCallback(static fn(string $path): SubtitleFile => new SubtitleFile($path, new SubtitleCleanerFileData()));
        $utils = new LanguageUtils();
        $task = new CleanSubtitleFiles(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $factory,
            $workflow,
            $taskOptions,
            SubtitleFilePlanAdmissionFactory::withoutPlan(),
            new SubtitleLanguageFromName($utils, new LanguageMatcher($utils)),
            $temps,
            $installer,
        );

        $result = $task->processItem(new TaskRunFile($this->path));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    private static function line(string $text, float $start): SubtitleLine
    {
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setText($text);
        $line->setStartTime($start);

        return $line;
    }
}
