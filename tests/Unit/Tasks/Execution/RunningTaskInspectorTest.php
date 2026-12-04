<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\RunningTaskInspector;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\InstallUpdateSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * The one answer two destructive actions share: "is anything running right now?"
 *
 * Both callers. The update apply task and App mode's quit. Act on it by refusing, so the
 * distinction that matters most is the one between "nothing is running" and "I could not
 * tell". Those must never collapse into each other: the first is a green light, the second
 * is a half-updated installation or an interrupted library scan.
 */
final class RunningTaskInspectorTest extends TestCase
{
    public function testRunningLabelsAreSortedIndependentlyOfTheQueryOrder(): void
    {
        self::assertSame(['Alpha unknown', 'Zulu unknown'], $this->labels(Result::successWithArray([
            'Zulu unknown' => 2, 'Alpha unknown' => 1,
        ])));
    }

    /**
 * @param Result<mixed> $census what the jobs table answers
 */
    private function inspector(Result $census): RunningTaskInspector
    {
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('summarizeRunningByTaskKey')->willReturn($census);

        return new RunningTaskInspector(
            $queue,
            new TaskRegistry(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    public function testAnEmptyCensusIsAnEmptyListAndASuccess(): void
    {
        self::assertSame([], $this->labels(Result::successWithArray([], 'nothing')));
    }

    /** Failing closed. A read error is a FAILURE, never an empty list. */
    public function testADatabaseErrorIsAFailureAndNotAnEmptyList(): void
    {
        $result = $this->inspector(Result::databaseFailure('jobs table unreadable'))->runningLabels();

        self::assertTrue($result->isFailure());
    }

    /**
 * Keys become labels, because every caller renders this to a person and the label is what
 * the task dashboard would have called the same job.
 */
    public function testRunningTasksComeBackAsTheirHumanLabels(): void
    {
        $expected = (new TaskRegistry())->get(TaskKeys::scan('scan'))?->getLabel();
        self::assertNotNull($expected, 'The registry no longer knows Library Scan.');

        self::assertSame(
            [$expected],
            $this->labels(Result::successWithArray([TaskKeys::scan('scan') => 1], 'one')),
        );
    }

    /** An id the registry does not know still names itself rather than vanishing. */
    public function testAnUnknownTaskKeyFallsBackToTheRawId(): void
    {
        self::assertSame(
            ['not-a-real-task'],
            $this->labels(Result::successWithArray(['not-a-real-task' => 1], 'one')),
        );
    }

    /**
 * The caller's own job is excluded by id. It is running by definition while it asks, and
 * counting it would refuse every update forever.
 */
    public function testTheCallersOwnTaskIsExcluded(): void
    {
        self::assertSame(
            [],
            $this->labels(Result::successWithArray([TaskKeys::of(InstallUpdateSystemTask::class) => 1], 'just me'), TaskKeys::of(InstallUpdateSystemTask::class)),
        );
    }

    public function testExcludingOneTaskLeavesTheOthers(): void
    {
        self::assertCount(
            1,
            $this->labels(
                Result::successWithArray([TaskKeys::of(InstallUpdateSystemTask::class) => 1, TaskKeys::scan('scan') => 1], 'two'),
                TaskKeys::of(InstallUpdateSystemTask::class),
            ),
        );
    }

    /**
 * Run the inspector over a census and unwrap the labels, insisting on success first.
 *
 * The check is not ceremony for the linter: these cases are all about WHICH labels come
 * back, so a Result that had quietly failed would otherwise satisfy an
 * `assertSame([], ...)` and pass for the wrong reason.
 *
 * @param Result<mixed> $census
 *
 * @return list<string>
 */
    private function labels(Result $census, string $exceptTaskKey = ''): array
    {
        $result = $this->inspector($census)->runningLabels($exceptTaskKey);
        self::assertTrue($result->isSuccess(), 'The census was expected to succeed.');

        /** @var list<string> $labels */
        $labels = $result->getValue();

        return $labels;
    }

    /**
 * The sentence the two callers build around the list. The verb has to agree, because both
 * paste this straight in front of a user mid-sentence.
 */
    public function testTheDescriptionAgreesWithItsSubject(): void
    {
        $inspector = $this->inspector(Result::successWithArray([], 'unused'));

        self::assertSame('Nothing is', $inspector->describe([]));
        self::assertSame('Library Scan is', $inspector->describe(['Library Scan']));
        self::assertSame(
            'Deep Scan and Library Scan are',
            $inspector->describe(['Deep Scan', 'Library Scan']),
        );
        self::assertSame(
            'A, B, and C are',
            $inspector->describe(['A', 'B', 'C']),
        );
    }
}
