<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashEmptier;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Files\TrashLedgerSource;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\System\MeasureFolderSizesSystemTask;
use App\Tasks\System\TrashEmptyLauncher;
use App\Tasks\System\TrashEmptySystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

/**
 * Empty Trash deletes what the page named, queues the measurement when it deleted a file, and
 * ends with a sentence that says what stayed and why. A run that left copies ends completed with
 * errors, so the page asks whether any stayed offline.
 */
final class TrashEmptySystemTaskTest extends TestCase
{
    private const array NOTHING = ['deleted' => 0, 'missing' => 0, 'outside' => 0, 'failed' => 0, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []];

    public function testTheOptionsReachTheEmptierAndTheMeasurementIsQueued(): void
    {
        $emptier = $this->createMock(TrashEmptier::class);
        $emptier->expects(self::once())->method('empty')->with('Show', TrashLedgerSource::User, 'abc12345', ['file:4', 'copy:7'])
            ->willReturn(Result::successWithArray(['deleted' => 2] + self::NOTHING));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with(self::callback(static fn(array $launch): bool => $launch['task_key'] === TaskKeys::of(MeasureFolderSizesSystemTask::class)))
            ->willReturn(Result::successWithArray(['job_id' => 12]));

        $result = $this->task($emptier, $handler)->execute($this->context([
            'trash_search' => 'Show', 'trash_source' => 'user', 'trash_task' => 'abc12345', 'trash_selection' => '["file:4","copy:7"]',
        ]), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('', $outcome->message);
        self::assertFalse($outcome->withErrors);
    }

    /**
     * A pass that deleted nothing queues no measurement, because the measurement waits for a
     * silent trash share and would hold its worker for nothing.
     */
    public function testAPassThatDeletedNothingQueuesNoMeasurement(): void
    {
        foreach (['offline' => 1, 'unrecorded' => 1, 'missing' => 1, 'read_only' => 1] as $count => $value) {
            $emptier = self::createStub(TrashEmptier::class);
            $emptier->method('empty')->willReturn(Result::successWithArray([$count => $value, 'offline_folders' => ['/x/.trash']] + self::NOTHING));
            $handler = $this->createMock(TaskHandler::class);
            $handler->expects(self::never())->method('launch');

            $result = $this->task($emptier, $handler)->execute($this->context(), self::createStub(TaskProgressReporter::class));
            SystemTaskLines::assertLeavesTheCountToTheBar($result);

            self::assertTrue($result->isSuccess(), $count);
        }
    }

    /** An empty selection is no selection, so the filters decide. */
    public function testNoSelectionLeavesTheFiltersToDecide(): void
    {
        $emptier = $this->createMock(TrashEmptier::class);
        $emptier->expects(self::once())->method('empty')->with('', TrashLedgerSource::All, '', null)->willReturn(Result::successWithArray(self::NOTHING));

        $result = $this->task($emptier)->execute($this->context(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        self::assertSame('No changes needed.', $result->getMessage());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badOptions(): iterable
    {
        yield 'unknown source' => [['trash_source' => 'elsewhere']];
        yield 'selection that is not a list' => [['trash_selection' => '{"a":"file:1"}']];
        yield 'selection with a foreign key' => [['trash_selection' => '["file:1","row:2"]']];
        yield 'selection that is not JSON' => [['trash_selection' => 'file:1']];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('badOptions')]
    public function testOptionsThePageNeverSendsAreRefusedBeforeAnythingIsDeleted(array $options): void
    {
        $emptier = $this->createMock(TrashEmptier::class);
        $emptier->expects(self::never())->method('empty');

        self::assertTrue($this->task($emptier)->validate($this->context($options))->isFailure());
    }

    /**
     * @param array{deleted: int, missing: int, outside: int, failed: int, offline: int, read_only: int, unrecorded: int, offline_folders: list<string>} $counts
     */
    #[DataProvider('sentences')]
    public function testTheSentenceNamesWhatHappenedAndWhatStayed(array $counts, string $sentence): void
    {
        self::assertSame($sentence, TrashEmptySystemTask::sentence($counts));
    }

    /** @return iterable<string, array{array{deleted: int, missing: int, outside: int, failed: int, offline: int, read_only: int, unrecorded: int, offline_folders: list<string>}, string}> */
    public static function sentences(): iterable
    {
        yield 'one deleted' => [self::counts(deleted: 1), ''];
        yield 'only missing records' => [self::counts(missing: 1), '1 was already missing, and is no longer listed.'];
        yield 'nothing' => [self::counts(), ''];
        yield 'one copy with no recorded drive' => [self::counts(unrecorded: 1), '1 was not found and stays listed, because no record says which drive it was on.'];
        yield 'everything that can stay' => [
            self::counts(deleted: 3, missing: 2, offline: 2, folders: ['/mnt/films/.trash', 'T:/.trash'], readOnly: 1, outside: 1, failed: 2, unrecorded: 2),
            '2 were already missing, and are no longer listed.'
            . ' 2 stay in the trash, because /mnt/films/.trash, T:/.trash are not reachable.'
            . ' 2 were not found and stay listed, because no record says which drive they were on.'
            . ' 1 stays in the trash, because library access is read only.'
            . ' 1 was skipped, because the recorded path is outside every trash folder.'
            . ' The log says what went wrong.',
        ];
    }

    /** Copies that stayed end the run with errors, and missing copies alone do not. */
    public function testCopiesThatStayedEndTheRunWithErrors(): void
    {
        foreach (['offline' => true, 'unrecorded' => true, 'read_only' => true, 'failed' => true, 'outside' => true, 'missing' => false] as $count => $withErrors) {
            $emptier = self::createStub(TrashEmptier::class);
            $emptier->method('empty')->willReturn(Result::successWithArray([$count => 1, 'offline_folders' => ['/x/.trash']] + self::NOTHING));

            $outcome = $this->task($emptier)->execute($this->context(), self::createStub(TaskProgressReporter::class))->getValue();
            SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

            self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
            self::assertSame($withErrors, $outcome->withErrors, $count);
        }
    }

    /**
     * One pass's counts.
     *
     * @param list<string> $folders
     * @return array{deleted: int, missing: int, outside: int, failed: int, offline: int, read_only: int, unrecorded: int, offline_folders: list<string>}
     */
    private static function counts(int $deleted = 0, int $missing = 0, int $outside = 0, int $failed = 0, int $offline = 0, int $readOnly = 0, array $folders = [], int $unrecorded = 0): array
    {
        return ['deleted' => $deleted, 'missing' => $missing, 'outside' => $outside, 'failed' => $failed, 'offline' => $offline, 'read_only' => $readOnly, 'unrecorded' => $unrecorded, 'offline_folders' => $folders];
    }

    private function task(TrashEmptier $emptier, ?TaskHandler $handler = null): TrashEmptySystemTask
    {
        $resultHandler = new ResultHandler(self::createStub(LoggerInterface::class));
        if ($handler === null) {
            $handler = self::createStub(TaskHandler::class);
            $handler->method('launch')->willReturn(Result::successWithArray(['job_id' => 12]));
        }
        $taskOptions = new TaskRunOptions();

        return new TrashEmptySystemTask(
            $emptier,
            new TrashEmptyLauncher($handler, new TaskRegistry(), $resultHandler),
            $resultHandler,
            self::createStub(LoggerInterface::class),
            $taskOptions,
            new TaskOptionApplier(new RunOptions([]), $taskOptions, self::createStub(ExtensionGroupService::class)),
        );
    }

    /** @param array<string, mixed> $options */
    private function context(array $options = []): TaskExecutionContext
    {
        return new TaskExecutionContext(1, TaskKeys::of(TrashEmptySystemTask::class), $options, [], null);
    }
}
