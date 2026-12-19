<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashVolumeRecorder;
use App\Library\Files\TrashLedgerCopies;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\FindTrashFoldersLauncher;
use App\Tasks\System\FindTrashFoldersSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTaskLines;

/**
 * Record Trash Drives records the volume of each trash copy that has none, and the first start
 * after an upgrade queues it only while such a copy exists.
 */
final class FindTrashFoldersSystemTaskTest extends TestCase
{
    public function testTheRunSaysHowManyCopiesGotTheirDrive(): void
    {
        $recorder = self::createStub(TrashVolumeRecorder::class);
        $recorder->method('run')->willReturn(Result::successWithArray(['recorded' => 3, 'waiting' => 1]));

        $outcome = (new FindTrashFoldersSystemTask($recorder))->execute(self::createStub(TaskExecutionContext::class), self::createStub(TaskProgressReporter::class))->getValue();
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(FindTrashFoldersSystemTask::sentence(3, 1), $outcome->message);
        self::assertFalse($outcome->withErrors);
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function sentences(): iterable
    {
        yield 'nothing owed' => [0, 0, ''];
        yield 'one recorded' => [1, 0, 'Tabularr knows the drive of each one in the trash now.'];
        yield 'three recorded' => [3, 0, 'Tabularr knows the drive of each one in the trash now.'];
        yield 'one waiting' => [0, 1, NameMark::fromStars('1 more waits for a trash folder that did not answer, and *Clean Up Tabularr Data* records it once it does.')];
        yield 'both' => [2, 4, NameMark::fromStars('4 more wait for a trash folder that did not answer, and *Clean Up Tabularr Data* records them once it does.')];
    }

    /** A copy whose folder was silent is named, so a start on a silent share never reads as done. */
    #[DataProvider('sentences')]
    public function testTheSentenceNamesWhatWasRecordedAndWhatWaits(int $recorded, int $waiting, string $sentence): void
    {
        self::assertSame($sentence, FindTrashFoldersSystemTask::sentence($recorded, $waiting));
    }

    public function testARecorderFailureFailsTheRun(): void
    {
        $recorder = self::createStub(TrashVolumeRecorder::class);
        $recorder->method('run')->willReturn(Result::databaseFailure('locked'));

        self::assertTrue((new FindTrashFoldersSystemTask($recorder))->execute(self::createStub(TaskExecutionContext::class), self::createStub(TaskProgressReporter::class))->isFailure());
    }

    public function testTheLauncherQueuesTheTaskOnlyWhileACopyHasNoVolume(): void
    {
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched[] = $launch;

            return Result::successWithArray(['job_id' => 3]);
        });
        $registry = new TaskRegistry();
        $resultHandler = new ResultHandler(self::createStub(LoggerInterface::class));

        $owed = self::createStub(TrashLedgerCopies::class);
        $owed->method('withoutVolume')->willReturn(Result::successWithArray([['kind' => 'file', 'row_id' => 1, 'trash_path' => '/t/.trash/a.mkv']]));
        $settled = self::createStub(TrashLedgerCopies::class);
        $settled->method('withoutVolume')->willReturn(Result::successWithArray([]));

        self::assertTrue((new FindTrashFoldersLauncher($owed, $handler, $registry, $resultHandler))->launchIfOwed()->getValue());
        self::assertFalse((new FindTrashFoldersLauncher($settled, $handler, $registry, $resultHandler))->launchIfOwed()->getValue());
        self::assertSame([['task_key' => $registry->keyFor(FindTrashFoldersSystemTask::class), 'trigger_source' => 'auto']], $launched);
    }
}
