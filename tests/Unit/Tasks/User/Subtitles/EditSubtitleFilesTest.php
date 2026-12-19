<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;
use App\Tasks\User\Subtitles\EditSubtitleFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsHardLinkGuard;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Edit Subtitle Files writes the cue list a person left in the Edit step, keeps the original in the
 * trash, and leaves a file whose list is the file's own, or that changed since the step read it.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass(EditSubtitleFiles::class)]
final class EditSubtitleFilesTest extends TestCase
{
    use BuildsHardLinkGuard;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;
    use CreatesTemporaryDirectories;

    private const string SRT = "1\r\n00:00:01,000 --> 00:00:03,000\r\nWhere were you?\r\n\r\n"
        . "2\r\n00:00:03,500 --> 00:00:06,000\r\nVisit www.subsworld.example\r\nI was at the harbor.\r\n\r\n"
        . "3\r\n00:00:20,000 --> 00:00:22,000\r\nBecome a VIP member\r\n";

    private string $tempDir = '';

    private string $trashDir = '';

    private ?string $recordedBackupPath = null;

    private SubtitleFilePlanAdmission $planAdmission;

    private RunOptions $runOptions;

    /** @var list<\App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFile> The files that wait in Staged Files. */
    private array $waiting = [];

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('edit-subtitles') . '/edit-subtitles';
        $this->trashDir = $this->tempDir . '/trash';
        mkdir($this->trashDir, 0777, true);
        $this->runOptions = new RunOptions([]);
        $this->planAdmission = SubtitleFilePlanAdmissionFactory::withoutPlan();
    }

    public function testThePersonsCuesAreWrittenAndTheOriginalIsKeptInTheTrash(): void
    {
        $path = $this->subtitle();
        $cues = $this->cuesOf($path);
        // The ad is cut out of the second cue, and the last cue, all ad, is deleted.
        $this->givenPlan($path, [$cues[0], [...$cues[1], 'text' => 'I was at the harbor.']]);
        $item = new TaskRunFile($path);

        $result = $this->newTask()->processItem($item);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->hasEffect());
        self::assertSame(
            "1\r\n00:00:01,000 --> 00:00:03,000\r\nWhere were you?\r\n\r\n2\r\n00:00:03,500 --> 00:00:06,000\r\nI was at the harbor.\r\n",
            file_get_contents($path),
        );
        self::assertNotNull($this->recordedBackupPath);
        self::assertStringEqualsFile($this->recordedBackupPath, self::SRT);
    }

    /**
     * A file that waits in ' . NameMark::of('Staged Files') . ', as Convert Embedded Picture Subtitles to SRT Files writes
     * one, takes the person's cues where it stands, with no copy in the trash, and keeps waiting.
     */
    public function testAWaitingFileTakesTheCuesWhereItStandsWithNoTrashCopy(): void
    {
        $path = $this->subtitle();
        $this->waiting = [new \App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFile(7, 12, $path, $this->tempDir . '/Movie.en.srt')];
        $cues = $this->cuesOf($path);
        $this->givenPlan($path, [$cues[0], [...$cues[1], 'text' => 'I was at the harbor.']]);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertFalse($outcome->isStaged());
        self::assertStringContainsString('I was at the harbor.', (string) file_get_contents($path));
        self::assertNull($this->recordedBackupPath);
        self::assertSame([], array_values(array_diff(scandir($this->trashDir) ?: [], ['.', '..'])));
        self::assertSame(NameMark::fromStars('Wrote 2 cues as they were edited into the file that waits in *Staged Files*'), $outcome->report?->summary);
    }

    public function testAListThatIsTheFilesOwnLeavesTheFileAsItIs(): void
    {
        $path = $this->subtitle();
        $this->givenPlan($path, $this->cuesOf($path));

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue()->hasEffect());
        self::assertSame(self::SRT, file_get_contents($path));
        self::assertNull($this->recordedBackupPath);
    }

    public function testAFileThatChangedAfterTheStepReadItIsSkipped(): void
    {
        $path = $this->subtitle();
        $cues = $this->cuesOf($path);
        $this->givenPlan($path, [[...$cues[0], 'text' => 'Edited']]);
        file_put_contents($path, self::SRT . "\r\n4\r\n00:00:30,000 --> 00:00:31,000\r\nMore\r\n");
        $task = $this->newTask();
        $task->beforeRun([$path]);

        $result = $task->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->isSkipped());
        self::assertSame(
            basename($path) . ' changed after ' . NameMark::of('Edit Subtitles') . ' read it, so it was left as it is. Open it in ' . NameMark::of('Edit Subtitles') . ' again',
            $result->getValue()->report?->summary,
            'The row names the file and says to open it again.',
        );
        self::assertStringNotContainsString('Edited', (string) file_get_contents($path));
        self::assertSame(
            'The file ' . basename($path) . ' changed after ' . NameMark::of('Edit Subtitles') . ' read it, so it was left as it is. Open it in ' . NameMark::of('Edit Subtitles') . ' again.',
            $task->closingNote(),
            'The toast says the same.',
        );
    }

    public function testADryRunWritesNothing(): void
    {
        $path = $this->subtitle();
        $cues = $this->cuesOf($path);
        $this->givenPlan($path, [[...$cues[0], 'text' => 'Edited']]);
        $this->runOptions = new RunOptions(['dry-run' => true]);

        $result = $this->newTask()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(self::SRT, file_get_contents($path));
    }

    private function subtitle(): string
    {
        $path = $this->tempDir . '/Show - S01E01.en.srt';
        file_put_contents($path, self::SRT);
        touch($path, 1_700_000_000);

        return $path;
    }

    /** @return list<array{start: int, end: int, text: string, from: string}> the file's cues as the Edit step reads them */
    private function cuesOf(string $path): array
    {
        return array_map(
            static fn(array $cue): array => ['start' => $cue['start'], 'end' => $cue['end'], 'text' => $cue['text'], 'from' => $cue['key']],
            SubtitleCleanerFactory::cueEditor()->cues((string) file_get_contents($path), $path)->getValue(),
        );
    }

    /** @param list<array{start: int, end: int, text: string, from: string}> $cues */
    private function givenPlan(string $path, array $cues): void
    {
        clearstatcache();
        $plan = SubtitleFilePlan::fromArray([
            'version' => 1,
            'entries' => [[
                'video_id' => 7,
                'path' => $path,
                'fingerprint' => ['size' => (int) filesize($path), 'mtime' => (int) filemtime($path)],
                'cues' => $cues,
            ]],
        ]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $this->planAdmission = SubtitleFilePlanAdmissionFactory::forPlan($plan->getValue());
    }

    private function newTask(): EditSubtitleFiles
    {
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($this->runOptions);
        $config->method('getTrashDir')->willReturn($this->trashDir);
        $installer = self::createStub(FileInstaller::class);
        $installer->method('recordInPlaceEdit')->willReturnCallback(function (TaskRunFile $item, ?string $backupPath = null): Result {
            $this->recordedBackupPath = $backupPath;

            return Result::success();
        });
        $staging = self::createStub(OutputTempPathProvider::class);
        $staging->method('forSource')->willReturnCallback(fn(): Result => Result::successWithString($this->tempDir . '/staged.srt'));

        return new EditSubtitleFiles(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->planAdmission,
            SubtitleCleanerFactory::cueEditor(),
            $installer,
            new FlatTrashPathProvider(fn(): string => $this->trashDir),
            $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice()),
            $staging,
            $this->unlinkedFileGuard(),
            new \Tests\Support\Subtitles\WaitingFiles($this->waiting),
        );
    }
}
