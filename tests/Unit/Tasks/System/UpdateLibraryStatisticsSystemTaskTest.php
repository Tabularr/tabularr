<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Core\Utils\NameMark;
use App\Library\Libraries\LibraryRepository;
use App\Library\Statistics\LibraryStatisticsService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\AssertsResults;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

/**
 * Update Library Statistics is the task whose closing line users actually read. It is how
 * a recompute says how much library it saw. That line has to survive the trip to the
 * dashboard, so these tests pin the two halves of the handover:
 *
 * - the counts land on the returned {@see SystemTaskOutcome}, which the worker publishes
 * as the run's single terminal event and writes to `jobs.latest_log_line`;
 * - the task does not emit a terminal event itself. A self-emit would be overwritten
 * by the worker later with "Task completed.", and the counts would never reach the user.
 */
final class UpdateLibraryStatisticsSystemTaskTest extends TestCase
{
    use AssertsResults;

    public function testMissingCountsDefaultToZeroAndTheRefreshIsNotNotable(): void
    {
        $result = $this->task([])->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertFalse($outcome->notable());
        self::assertSame('Updated the statistics of all libraries, with 0 files. No changes needed.', $outcome->terminalMessage());
    }

    public function testLibraryProgressUsesItsReservedBandAndCapsOverruns(): void
    {
        $service = self::createStub(LibraryStatisticsService::class);
        $service->method('statisticsLibraryIds')->willReturn([7, 8]);
        $service->method('computeAndSave')->willReturnCallback(static function (?int $id, ?\Closure $onProgress): array {
            self::assertNotNull($onProgress);
            $onProgress(1, 2, 7);
            $onProgress(2, 2, 8);
            $onProgress(3, 2, null);
            return [];
        });
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $percent, $message];
        });
        $task = new UpdateLibraryStatisticsSystemTask(
            $service,
            self::createStub(LoggerInterface::class),
            $this->publisher(),
            self::createStub(LibraryRepository::class),
            new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
        );
        self::assertSucceeded($task->execute($this->context(), $reporter));

        self::assertSame([
            ['running', 10, 'Updating the statistics of all libraries.'],
            ['running', 52, 'Computing library statistics… 1 / 2 libraries'],
            ['running', 95, 'Computing library statistics… 2 / 2 libraries'],
            ['running', 95, 'Computing library statistics… 3 / 2 libraries'],
        ], $events);
    }

    /** @var list<array{string, string}> */
    private array $captured = [];

    /**
     * @param array<string, mixed> $stats
     * @param array<int, string> $names
     */
    private function task(array $stats, array $names = []): UpdateLibraryStatisticsSystemTask
    {
        $service = self::createStub(LibraryStatisticsService::class);
        $service->method('computeAndSave')->willReturn($stats);
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('loadNameMap')->willReturn($names);

        return new UpdateLibraryStatisticsSystemTask(
            $service,
            self::createStub(LoggerInterface::class),
            $this->publisher(),
            $libraries,
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
        );
    }

    private function publisher(): MercurePublisher&Stub
    {
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturn(Result::success('', LogLevel::Debug));

        return $publisher;
    }

    /** A run scoped to one library, or to every library when the id is null. */
    private function context(?int $libraryId = null): TaskExecutionContext
    {
        $options = $libraryId === null
            ? []
            : [UpdateLibraryStatisticsSystemTask::LIBRARY_ID_OPTION => $libraryId];

        return new TaskExecutionContext(11, TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), $options, [], null);
    }

    private function reporter(): TaskProgressReporter&Stub
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(
            function (string $status, int $percent, string $message): void {
                $this->captured[] = [$status, $message];
            },
        );

        return $reporter;
    }

    public function testExpiredStatisticsReturnTheRunLimitFailure(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $deadline = new \App\Tasks\Execution\TaskDeadline($clock);
        $deadline->beginSystemRun(5);
        $service = self::createStub(LibraryStatisticsService::class);
        $service->method('statisticsLibraryIds')->willReturn([1, 2]);
        $service->method('computeAndSave')->willReturnCallback(static function (?int $id, ?\Closure $progress, ?\Closure $shouldStop) use ($clock): array {
            self::assertNotNull($shouldStop);
            self::assertFalse($shouldStop());
            $clock->advance(6);
            self::assertTrue($shouldStop());
            return [];
        });
        $names = self::createStub(LibraryRepository::class);
        $names->method('loadNameMap')->willReturn([1 => 'Movies', 2 => 'Shows']);
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::never())->method('publishEvent');
        $task = new UpdateLibraryStatisticsSystemTask($service, self::createStub(LoggerInterface::class), $publisher, $names, $deadline);
        $result = $task->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isFailure());
        self::assertSame('Stopped after 5 seconds, the time limit per run.', $result->getMessage());
    }

    public function testTheCountsLandOnTheOutcomeTheWorkerPublishes(): void
    {
        $result = $this->task(['title_count' => 2482, 'file_count' => 138820])
            ->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('completed', $outcome->terminalStatus());
        self::assertSame(
            'Updated the statistics of all libraries, with 138,820 files. 2,482 titles counted.',
            $outcome->terminalMessage(),
        );
    }

    public function testOneTitleAndOneFileReadInTheSingular(): void
    {
        $outcome = $this->task(['title_count' => 1, 'file_count' => 1])
            ->execute($this->context(), $this->reporter())
            ->getValue();
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('Updated the statistics of all libraries, with 1 file. 1 title counted.', $outcome->terminalMessage());
    }

    /** The worker owns the terminal event; a second one from here is what ate the message. */
    public function testTheTaskEmitsNoTerminalEventOfItsOwn(): void
    {
        $result = $this->task(['title_count' => 1, 'file_count' => 2])->execute($this->context(), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        foreach ($this->captured as [$status, $message]) {
            self::assertNotSame('completed', $status, 'emitted a terminal event: ' . $message);
        }
    }

    /** A single-library run names that library rather than reporting "all libraries". */
    public function testASingleLibraryRunNamesTheLibraryInTheMessage(): void
    {
        $result = $this->task(['title_count' => 5, 'file_count' => 6])->execute(
            $this->context(3),
            $this->reporter(),
        );
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertStringContainsString('library #3', $outcome->terminalMessage());
    }

    /** A library with a name is named as a person named it, which the closing line reads. */
    public function testASingleLibraryRunNamesTheLibraryByItsName(): void
    {
        $result = $this->task(['title_count' => 5, 'file_count' => 6], [3 => 'Anime'])->execute($this->context(3), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('Updated the statistics of the library Anime, with 6 files. 5 titles counted.', $outcome->terminalMessage());
    }


    // The stage checklist: one row per library, and one of them is always RUNNING.


    /**
 * A checklist that only ever COMPLETES rows answers half the question.
 *
 * "Which of these has finished?" is the easy half; the one someone actually opens
 * this panel to ask is "which one is it on?". And on this task the answer matters
 * most exactly when it is hardest to guess, because the biggest library (138,716
 * files on the production server) is the one long enough to make a reader wonder
 * whether anything is happening. So a row is activated before the work starts, and
 * the spinner is handed straight on as each library finishes.
 */
    public function testOneLibraryIsAlwaysActiveWhileTheRestAreWaitingOrDone(): void
    {
        /** @var list<array<string, StageState>> $timeline */
        $timeline = [];
        /** @var (callable(): StageSnapshot)|null $provider */
        $provider = null;

        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')->willReturnCallback(
            static function (?callable $p) use (&$provider): void {
                $provider = $p;
            },
        );

        $service = self::createStub(LibraryStatisticsService::class);
        $service->method('statisticsLibraryIds')->willReturn([7, 8, 9]);
        $service->method('computeAndSave')->willReturnCallback(
            static function (?int $libraryId, ?\Closure $onProgress) use (&$provider, &$timeline): array {
                unset($libraryId);
                self::assertNotNull($provider, 'the checklist is declared before the work starts');

                $states = static function () use (&$provider): array {
                    /** @var callable(): StageSnapshot $resolved */
                    $resolved = $provider;
                    $byKey = [];
                    foreach ($resolved()->stages as $stage) {
                        $byKey[$stage->key] = $stage->state;
                    }

                    return $byKey;
                };

                $timeline[] = $states();          // before any library is done
                $onProgress?->__invoke(1, 3, 7);
                $timeline[] = $states();
                $onProgress?->__invoke(2, 3, 8);
                $timeline[] = $states();
                $onProgress?->__invoke(3, 3, 9);
                $timeline[] = $states();

                return ['title_count' => 1, 'file_count' => 2];
            },
        );

        $names = self::createStub(LibraryRepository::class);
        $names->method('loadNameMap')->willReturn([7 => 'Movies', 8 => 'TV Shows', 9 => 'Music']);

        $task = new UpdateLibraryStatisticsSystemTask(
            $service,
            self::createStub(LoggerInterface::class),
            $this->publisher(),
            $names,
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
        );
        $result = $task->execute($this->context(), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            ['library-7' => StageState::Active,  'library-8' => StageState::Pending, 'library-9' => StageState::Pending],
            ['library-7' => StageState::Done,    'library-8' => StageState::Active,  'library-9' => StageState::Pending],
            ['library-7' => StageState::Done,    'library-8' => StageState::Done,    'library-9' => StageState::Active],
            ['library-7' => StageState::Done,    'library-8' => StageState::Done,    'library-9' => StageState::Done],
        ], $timeline);
    }

    /** A library whose statistics could not be saved ends its step with errors, and the others keep their check marks. */
    public function testALibraryWhoseStatisticsWereNotSavedEndsWithErrors(): void
    {
        /** @var (callable(): StageSnapshot)|null $provider */
        $provider = null;
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')->willReturnCallback(
            static function (?callable $p) use (&$provider): void {
                $provider = $p;
            },
        );
        $service = self::createStub(LibraryStatisticsService::class);
        $service->method('statisticsLibraryIds')->willReturn([7, 8]);
        $service->method('computeAndSave')->willReturnCallback(static function (?int $libraryId, ?\Closure $onProgress): array {
            $onProgress?->__invoke(1, 2, 7, false);
            $onProgress?->__invoke(2, 2, 8, true);

            return ['title_count' => 1, 'file_count' => 2];
        });
        $task = new UpdateLibraryStatisticsSystemTask(
            $service,
            self::createStub(LoggerInterface::class),
            $this->publisher(),
            self::createStub(LibraryRepository::class),
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
        );

        self::assertTrue($task->execute($this->context(), $reporter)->isSuccess());

        self::assertNotNull($provider);
        $snapshot = $provider();
        self::assertInstanceOf(StageSnapshot::class, $snapshot);
        $states = [];
        foreach ($snapshot->stages as $stage) {
            $states[$stage->key] = $stage->state;
        }
        self::assertSame(['library-7' => StageState::Partial, 'library-8' => StageState::Done], $states);
    }

    /**
     * A run in which a library's statistics could not be read or saved ends with errors and names
     * that library, because the Media page keeps the figures it had, and a run that reads as done
     * would say they are new. A run for that one library says so the same way.
     */
    public function testARunWhoseLibraryWasNotUpdatedEndsWithErrorsAndNamesIt(): void
    {
        $service = self::createStub(LibraryStatisticsService::class);
        $service->method('statisticsLibraryIds')->willReturn([7, 8]);
        $service->method('computeAndSave')->willReturnCallback(static function (?int $libraryId, ?\Closure $onProgress): array {
            if ($libraryId !== null) {
                $onProgress?->__invoke(1, 1, $libraryId, false);

                return [];
            }
            $onProgress?->__invoke(1, 2, 7, false);
            $onProgress?->__invoke(2, 2, 8, true);

            return ['title_count' => 1, 'file_count' => 2];
        });
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('loadNameMap')->willReturn([7 => 'Movies', 8 => 'Anime']);
        $task = new UpdateLibraryStatisticsSystemTask(
            $service,
            self::createStub(LoggerInterface::class),
            $this->publisher(),
            $libraries,
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
        );

        $all = $task->execute($this->context(), $this->reporter())->getValue();
        $one = $task->execute($this->context(7), $this->reporter())->getValue();

        self::assertInstanceOf(SystemTaskOutcome::class, $all);
        self::assertTrue($all->withErrors);
        self::assertSame(
            'Updated the statistics of all libraries, with 2 files. The statistics of the library Movies could not be updated, so the Media page keeps the figures it had for it. 1 title counted.',
            $all->terminalMessage(),
        );
        self::assertInstanceOf(SystemTaskOutcome::class, $one);
        self::assertTrue($one->withErrors);
        self::assertStringContainsString('The statistics of the library Movies could not be updated', $one->terminalMessage());
    }

    /** The rows are named from the libraries table, not numbered. */
    public function testEachStageIsLabeledWithItsLibraryName(): void
    {
        /** @var (callable(): StageSnapshot)|null $provider */
        $provider = null;
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('setStageSnapshotProvider')->willReturnCallback(
            static function (?callable $p) use (&$provider): void {
                $provider = $p;
            },
        );

        $service = self::createStub(LibraryStatisticsService::class);
        $service->method('statisticsLibraryIds')->willReturn([7, 8]);
        $service->method('computeAndSave')->willReturn(['title_count' => 1, 'file_count' => 2]);

        $names = self::createStub(LibraryRepository::class);
        $names->method('loadNameMap')->willReturn([7 => 'Movies']);

        $task = new UpdateLibraryStatisticsSystemTask(
            $service,
            self::createStub(LoggerInterface::class),
            $this->publisher(),
            $names,
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
        );
        self::assertSucceeded($task->execute($this->context(), $reporter));

        self::assertNotNull($provider);
        /** @var callable(): StageSnapshot $resolved */
        $resolved = $provider;
        self::assertSame(
            ['Movies', 'Library #8'],
            array_map(static fn($stage): string => $stage->label, $resolved()->stages),
            'a library missing from the name map still gets a row, identified by its id',
        );
    }

    /** A throwing computation is a run-level failure with a terminal `failed` emit. */
    public function testAThrowingComputationFailsTheRun(): void
    {
        $service = self::createStub(LibraryStatisticsService::class);
        $service->method('computeAndSave')->willThrowException(new RuntimeException('database is locked'));
        $task = new UpdateLibraryStatisticsSystemTask(
            $service,
            self::createStub(LoggerInterface::class),
            $this->publisher(),
            self::createStub(LibraryRepository::class),
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
        );

        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $percent, $message];
        });
        $result = $task->execute($this->context(), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('database is locked', $result->getMessage());
        self::assertSame(['failed', 0, NameMark::fromStars('Updating the library statistics failed, so the Media page keeps the figures it had. The run\'s *Run Info* says why.')], end($events));
    }
}
