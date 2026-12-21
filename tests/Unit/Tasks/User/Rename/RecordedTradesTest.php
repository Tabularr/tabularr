<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\NameTradeEnd;
use App\Library\Rename\NameTrades;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\RecordedTrades;
use App\Tasks\User\Rename\TradingFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The moves of files that trade names are written down for Undo before the first file is renamed, and what is
 * written down matches where each file ends: nothing when the trade could not begin, and each file's place when
 * the trade ended elsewhere than planned.
 */
final class RecordedTradesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ONE = '/media/Show/Show - S01E01.mkv';
    private const string TWO = '/media/Show/Show - S01E02.mkv';

    /** @var list<array<mixed>> What the run's list holds, as Undo reads it. */
    private array $written = [];

    /** How many items the list takes before it stops answering. */
    private int $takes = PHP_INT_MAX;

    public function testATradeOfNoFileOfItsOwnIsRefused(): void
    {
        $traded = $this->trades()->carryOut([new TradingFile(self::ONE . '.srt', self::TWO . '.srt', [], 0, along: self::ONE)], self::renamed(...), $this->recorder(), null, self::landed(...));

        self::assertTrue($traded->isFailure());
        self::assertSame('No file trades names', $traded->getMessage());
    }

    /** A list that stops taking the moves part way leaves nothing written down, and no file is renamed. */
    public function testAListThatStopsTakingTheMovesLeavesNothingWrittenAndRenamesNothing(): void
    {
        $this->takes = 1;
        $trades = $this->createMock(NameTrades::class);
        $trades->expects(self::never())->method('carryOut');

        $traded = $this->trades($trades)->carryOut($this->ring(), self::renamed(...), $this->recorder(), null, self::landed(...));

        self::assertTrue($traded->isFailure());
        self::assertSame('The data folder took no note of the rename', $traded->getMessage());
        self::assertSame([], $this->written);
    }

    /** A trade that could not begin leaves every file where it was, so nothing of it stays written down. */
    public function testATradeThatCouldNotBeginLeavesNothingWritten(): void
    {
        $trades = self::createStub(NameTrades::class);
        $trades->method('carryOut')->willReturn(Result::databaseFailure('The trade of names could not be written down, so no file was renamed'));

        $traded = $this->trades($trades)->carryOut($this->ring(), self::renamed(...), $this->recorder(), null, self::landed(...));

        self::assertTrue($traded->isFailure());
        self::assertSame('Could not rename the file', $traded->getMessage());
        self::assertSame([], $this->written);
    }

    /** A trade that ended elsewhere than planned writes down where each file is, and a file that stayed is no move. */
    public function testATradeThatEndedElsewhereThanPlannedWritesDownWhereEachFileIs(): void
    {
        $waiting = self::TWO . '.trading-names';
        $trades = self::createStub(NameTrades::class);
        $trades->method('carryOut')->willReturnCallback(static function (array $members, \Closure $rename, mixed $held = null, ?\Closure $landed = null) use ($waiting): Result {
            $end = new NameTradeEnd([0 => $waiting, 1 => self::TWO], failure: Result::fileSystemFailure('the share went away'));
            $landed?->__invoke($end);

            return Result::successWithObject($end);
        });
        $at = [];

        $traded = $this->trades($trades)->carryOut($this->ring(), self::renamed(...), $this->recorder(), null, static function (array $now) use (&$at): void {
            $at = $now;
        });

        self::assertTrue($traded->isSuccess());
        self::assertSame('', $traded->getValue());
        self::assertSame([self::ONE => $waiting, self::TWO => self::TWO], $at);
        self::assertSame([['old_path' => self::ONE, 'new_path' => $waiting]], $this->written);
    }

    /** A trade that a file still waits in tells why, and keeps the moves written down for the process that finishes it. */
    public function testATradeAFileStillWaitsInSaysWhy(): void
    {
        $trades = self::createStub(NameTrades::class);
        $trades->method('carryOut')->willReturn(Result::successWithObject(new NameTradeEnd([], finished: false, why: 'the share went away')));

        $traded = $this->trades($trades)->carryOut($this->ring(), self::renamed(...), $this->recorder(), null, self::landed(...));

        self::assertTrue($traded->isSuccess());
        self::assertSame('the share went away', $traded->getValue());
        self::assertCount(2, $this->written);
    }

    /** A new name that a file outside the trade has keeps the files from trading, and so does a folder beside one that cannot go to its new folder. */
    public function testWhatKeepsTheFilesFromTradingIsNamed(): void
    {
        $folder = str_replace('\\', '/', $this->createTemporaryDirectory('recorded-trades'));
        file_put_contents($folder . '/other.mkv', 'x');
        $fileTransfer = self::createStub(FileTransfer::class);
        $fileTransfer->method('sameFileUnderAnotherCase')->willReturn(false);
        $fileTransfer->method('mayRenameFolderInto')->willReturn(false);
        $sidecars = self::createStub(SidecarFiles::class);
        $sidecars->method('isTaken')->willReturn(false);
        $trades = new RecordedTrades(self::createStub(NameTrades::class), $fileTransfer, $sidecars, new ResultHandler(new SpyLogger()));

        $taken = $trades->problem([new TradingFile($folder . '/a.mkv', $folder . '/other.mkv', [], 1), new TradingFile($folder . '/other.mkv', $folder . '/a.mkv', [], 2)]);
        self::assertNull($taken, 'a name one of the files gives up is free');
        $taken = $trades->problem([new TradingFile($folder . '/a.mkv', $folder . '/b.mkv', [], 1), new TradingFile($folder . '/b.mkv', $folder . '/other.mkv', [], 2)]);
        self::assertSame($folder . '/b.mkv', $taken?->path);
        self::assertNull($taken->sidecar);

        $previews = new SidecarMove($folder . '/a.trickplay', $folder . '/Extras/b.trickplay', true);
        $moved = $trades->problem([new TradingFile($folder . '/a.mkv', $folder . '/b.mkv', [$previews], 1), new TradingFile($folder . '/b.mkv', $folder . '/a.mkv', [], 2)]);
        self::assertSame([$folder . '/a.mkv', $previews, true], [$moved?->path, $moved?->sidecar, $moved?->onAnotherDrive]);
    }

    /** @return list<TradingFile> */
    private function ring(): array
    {
        return [new TradingFile(self::ONE, self::TWO, [], 1), new TradingFile(self::TWO, self::ONE, [], 2)];
    }

    private function trades(?NameTrades $trades = null): RecordedTrades
    {
        return new RecordedTrades($trades ?? self::createStub(NameTrades::class), self::createStub(FileTransfer::class), self::createStub(SidecarFiles::class), new ResultHandler(new SpyLogger()));
    }

    private function recorder(): TaskResultRecorder
    {
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('appendToGroupList')->willReturnCallback(function (int $jobId, string $group, string $list, array $item): Result {
            if (count($this->written) >= $this->takes) {
                return Result::databaseFailure('disk full');
            }
            $this->written[] = $item;

            return Result::success();
        });
        $repository->method('dropLastOfGroupList')->willReturnCallback(function (): Result {
            array_pop($this->written);

            return Result::success();
        });

        return new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7);
    }

    /** @return Result<null> */
    private static function renamed(TradingFile $file): Result
    {
        return Result::success();
    }

    private static function landed(): void {}
}
