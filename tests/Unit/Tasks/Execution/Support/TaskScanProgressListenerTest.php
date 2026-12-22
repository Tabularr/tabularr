<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Progress\LineChangeListener;
use App\Core\Progress\ProgressCount;
use App\Library\ValueObjects\ScanPhase;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\TaskScanProgressListenerFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;

/** The scan adapter preserves scope and phase while bounding percentages. */
final class TaskScanProgressListenerTest extends TestCase
{
    #[DataProvider('percentages')]
    public function testFactoryBindsTheReporterAndScope(int $input, int $expected): void
    {
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects($this->once())->method('emit')
            ->with('running', $expected, 'Scanning', '/scope', 'info', ['scan_phase' => 'sonarr']);
        $listener = new TaskScanProgressListenerFactory()->create($reporter, '/scope');

        $listener->onScanProgress(ScanPhases::of('sonarr'), $input, 'Scanning');
    }

    /** @return iterable<string, array{int, int}> */
    public static function percentages(): iterable
    {
        yield 'below zero' => [-1, 0];
        yield 'zero' => [0, 0];
        yield 'middle' => [37, 37];
        yield 'complete' => [100, 100];
        yield 'above complete' => [101, 100];
    }

    public function testFactoryDefaultScopeAndInstancesStayIndependent(): void
    {
        $first = $this->createMock(TaskProgressReporter::class);
        $first->expects($this->once())->method('emit')->with('running', 5, 'First', null, 'info', ['scan_phase' => 'reconcile']);
        $second = $this->createMock(TaskProgressReporter::class);
        $second->expects($this->once())->method('emit')->with('running', 10, 'Second', '/second', 'info', ['scan_phase' => 'plex']);
        $factory = new TaskScanProgressListenerFactory();
        $a = $factory->create($first);
        $b = $factory->create($second, '/second');

        self::assertNotSame($a, $b);
        $a->onScanProgress(ScanPhase::reconcile(), 5, 'First');
        $b->onScanProgress(ScanPhases::of('plex'), 10, 'Second');
    }

    /**
     * The walk's count goes under the run's results bar, as "2,550 of 3,181 checked", so the line
     * beside it leaves the count out. A step without such a count writes no count.
     */
    public function testTheWalksCountGoesToTheResultsBar(): void
    {
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects($this->once())->method('systemCount')->with(2550, 3181);
        $reporter->expects($this->exactly(2))->method('emit');
        $listener = new TaskScanProgressListenerFactory()->create($reporter);

        $listener->onScanProgress(ScanPhase::reconcile(), 9, 'Scanning files, step 1 of 10', new ProgressCount('', 2550, 3181, 'files'));
        $listener->onScanProgress(ScanPhase::mediaInfo(), 40, 'Reading MediaInfo 5 of 10 files, step 3 of 10');
    }

    /** A line that says the run moved to other work is written at once, inside the cadence window too. */
    public function testALineThatChangesTheWorkIsWrittenAtOnce(): void
    {
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects($this->once())->method('writeNextLine');
        $listener = new TaskScanProgressListenerFactory()->create($reporter);

        self::assertInstanceOf(LineChangeListener::class, $listener);
        $listener->writeNextLine();
    }
}
