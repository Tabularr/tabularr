<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputDecisions;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagedReplacement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;

/**
 * A rerun of a staged row finds the row it replaces by the original's file ID, and by the
 * original's path once another program changed the original, so the next scan ended its row and
 * gave the file at that path a new one. Without the path the rerun staged a second row beside
 * the old one.
 */
#[CoversClass(StagedReplacement::class)]
final class StagedReplacementTest extends TestCase
{
    private const string TASK = 'ee4009d0';

    /**
     * The replaced row is rejected without Skip on Later Runs, and as a replacement, so the
     * staging run's row says a later run replaced it rather than that a person rejected it.
     */
    public function testRetireRejectsTheRowAsReplaced(): void
    {
        $decisions = $this->createMock(StagedOutputDecisions::class);
        $decisions->expects($this->once())->method('reject')
            ->with([7], false, false, true)
            ->willReturn(Result::successWithInt(1));

        $result = $this->retiring($decisions)->retire($this->splitRow());

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** A row that could not be rejected stays, and the failure names its file and why. */
    public function testARowThatCouldNotBeRejectedFailsWithItsName(): void
    {
        $decisions = self::createStub(StagedOutputDecisions::class);
        $decisions->method('reject')->willReturn(Result::fileSystemFailure('The trash is not available.'));

        $result = $this->retiring($decisions)->retire($this->splitRow());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Show S01E01-E02.mkv', $result->getMessage());
        self::assertStringContainsString('The trash is not available.', $result->getMessage());
    }

    public function testARowFoundByItsFileIdIsReplaced(): void
    {
        self::assertSame(7, $this->replacement(liveFileIds: [10])->replacedFor(self::TASK, 10, '/media/Film (2017)/Film (2017).mkv')?->id);
        self::assertSame(7, $this->replacement(liveFileIds: [10])->replacedFor(self::TASK, 10)?->id);
    }

    public function testARowWhoseOriginalRowEndedIsReplacedByTheFileNowAtItsPath(): void
    {
        $replaced = $this->replacement(liveFileIds: [])->replacedFor(self::TASK, 11, '/media/Film (2017)/Film (2017).mkv');

        self::assertSame(7, $replaced?->id);
    }

    public function testARowWhoseOriginalIsStillLiveIsNotTakenByAnotherFileAtItsOldPath(): void
    {
        self::assertNull($this->replacement(liveFileIds: [10])->replacedFor(self::TASK, 11, '/media/Film (2017)/Film (2017).mkv'));
    }

    /**
     * A run from the Tasks page or a schedule names no row, and the file another program changed
     * has a new row, so its skip lets it through. The run replaces the task's row at the file's
     * path whose original's row ended, as a rerun does, and Staged Files keeps one row for the file.
     */
    public function testAPlainRunReplacesTheTasksRowWhoseOriginalAnotherProgramChanged(): void
    {
        self::assertSame(7, $this->replacement(liveFileIds: [], named: [])->replacedFor(self::TASK, 11, '/media/Film (2017)/Film (2017).mkv')?->id);
    }

    /** A plain run replaces no row whose original still has its row, nor the row that waits for this very file. */
    public function testAPlainRunLeavesARowWhoseOriginalIsLiveOrIsThisFile(): void
    {
        self::assertNull($this->replacement(liveFileIds: [10], named: [])->replacedFor(self::TASK, 11, '/media/Film (2017)/Film (2017).mkv'));
        self::assertNull($this->replacement(liveFileIds: [], named: [])->replacedFor(self::TASK, 10, '/media/Film (2017)/Film (2017).mkv'));
        self::assertNull($this->replacement(liveFileIds: [], named: [])->replacedFor(self::TASK, 11));
    }

    /**
     * A file a run installs at once is looked up only when the run names rows or the task has an
     * output waiting, so a run of a task with nothing waiting asks nothing more for each file.
     */
    public function testARunMayReplaceOnlyWhenItNamesRowsOrTheTaskHasOneWaiting(): void
    {
        self::assertTrue($this->replacement(liveFileIds: [], named: [7])->replacesAny(self::TASK));
        self::assertTrue($this->replacement(liveFileIds: [], named: [], waiting: true)->replacesAny(self::TASK));
        self::assertFalse($this->replacement(liveFileIds: [], named: [], waiting: false)->replacesAny(self::TASK));
    }

    public function testAnotherPathOrAnotherTaskIsNoMatch(): void
    {
        self::assertNull($this->replacement(liveFileIds: [])->replacedFor(self::TASK, 11, '/media/Other (2018)/Other (2018).mkv'));
        self::assertNull($this->replacement(liveFileIds: [])->replacedFor('a0c5135a', 11, '/media/Film (2017)/Film (2017).mkv'));
        self::assertNull($this->replacement(liveFileIds: [])->replacedFor(self::TASK, 11));
    }

    /**
     * @param list<int> $liveFileIds the files of the staged rows that still have a live row
     * @param list<int> $named the staged rows the run names, which a rerun from Staged Files names and a plain run does not
     */
    private function replacement(array $liveFileIds, array $named = [7], bool $waiting = true): StagedReplacement
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getReplacedStagedIds')->willReturn($named);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);

        $row = new StagedOutput(7, 3, self::TASK, 10, '/media/Film (2017)/Film (2017).mkv', 1000, 1, [], 900, '2026-12-17 10:00:00');
        $stagedOutputs = self::createStub(StagedOutputRepository::class);
        $stagedOutputs->method('findMany')->willReturn(Result::successWithArray([$row]));
        $stagedOutputs->method('hasWaiting')->willReturn(Result::successWithInt($waiting ? 1 : 0));
        $stagedOutputs->method('findWaitingAt')->willReturnCallback(
            static fn(string $taskKey, string $path): Result => Result::successWithArray($taskKey === $row->taskKey && $path === $row->sourcePath ? [$row] : []),
        );

        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findLiveFilePathsByIds')->willReturnCallback(
            static function (array $ids) use ($liveFileIds): Result {
                $paths = [];
                foreach ($ids as $id) {
                    if (is_int($id) && in_array($id, $liveFileIds, true)) {
                        $paths[$id] = '/media/Film (2017)/Film (2017).mkv';
                    }
                }

                return Result::successWithArray($paths);
            },
        );

        return new StagedReplacement($config, $stagedOutputs, self::createStub(StagedOutputDecisions::class), new ResultHandler(FileTransferFactory::silentLogger()), $mediaFiles);
    }

    private function retiring(StagedOutputDecisions $decisions): StagedReplacement
    {
        return new StagedReplacement(self::createStub(Config::class), self::createStub(StagedOutputRepository::class), $decisions, new ResultHandler(new SpyLogger()), self::createStub(MediaFileRepository::class));
    }

    private function splitRow(): StagedOutput
    {
        return new StagedOutput(7, 3, 'split', 1, '/tv/Show S01E01-E02.mkv', 8, 1, [], 4, '2026-12-01 10:00:00');
    }
}
