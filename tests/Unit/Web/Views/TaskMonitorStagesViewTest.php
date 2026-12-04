<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Tasks\Jobs\TaskJob;
use App\Web\Config\Icon;
use App\Web\Models\TaskMonitorMode;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The stage checklist's FIRST PAINT, which is the whole panel for a job that is over.
 *
 * A finished job gets no hub URL and no live events, so whatever this file renders is
 * what the reader sees for as long as the panel is open. That is how "it says working…
 * forever" happened: a run that stopped mid-phase stores a checklist with an Active row,
 * and drawing that literally describes a scan that is still going hours after it died.
 */
final class TaskMonitorStagesViewTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testEmptyStagesDescribeTheActualLifecycle(): void
    {
        foreach ([
            'queued' => 'Queued. Waiting for an available worker.',
            'starting' => 'Starting. The worker is preparing this task.',
            'running' => 'The task has not reported any stages yet.',
            'failed' => 'The task failed before reporting any stages.',
            'canceled' => 'The task was canceled before reporting any stages.',
        ] as $status => $message) {
            $html = $this->render($status, StageSnapshot::empty());
            self::assertStringContainsString('<span>' . $message . '</span>', $html);
            self::assertStringNotContainsString('Waiting for the task to start', $html);
        }
    }

    /** A run with no checklist shows what it said last, which is its closing sentence once it is over. */
    public function testARunWithNoChecklistShowsItsOwnLine(): void
    {
        foreach (['running', 'completed', 'completed_with_errors'] as $status) {
            $html = $this->render($status, StageSnapshot::empty(), 'Backed up 2 databases.');
            self::assertStringContainsString('<span>Backed up 2 databases.</span>', $html);
        }
        $long = rtrim(str_repeat('Plex: Restored 34 marks for 2 accounts. 12 marks are already so. ', 12));
        self::assertStringContainsString('<span>' . $long . '</span>', $this->render('completed', StageSnapshot::empty(), $long), 'A long line is whole.');
        // A queued, failed, or canceled run says its message above the checklist.
        self::assertStringContainsString('<span>The task failed before reporting any stages.</span>', $this->render('failed', StageSnapshot::empty(), 'It broke.'));
        self::assertStringContainsString('<span>No detail available for this run.</span>', $this->render('completed', StageSnapshot::empty()));
    }

    /** A run still going says so. The spinner is right here and must not be lost. */
    public function testARunningJobStillSpinsOnItsActiveStage(): void
    {
        $html = $this->render('running', $this->snapshot(StageState::Active));

        self::assertStringContainsString('data-run-over="0"', $html);
        self::assertStringContainsString(Icon::BusySpinner->classes() . ' fa-spin', $html);
        self::assertStringContainsString('working…', $html);
        self::assertStringContainsString('waiting', $html);
    }

    /**
     * The reported bug: a job that ended, opened from the history list, spinning.
     *
     * A failed run's last checklist legitimately names a stage active. That is where it
     * stopped, and it is the useful half of the record. What it must not do is claim the
     * work is happening now.
     */
    public function testAFinishedJobNeitherSpinsNorClaimsToBeWorking(): void
    {
        $html = $this->render('failed', $this->snapshot(StageState::Active));

        self::assertStringContainsString('data-run-over="1"', $html);
        self::assertStringNotContainsString(
            'tms-stage-icon ' . Icon::BusySpinner->classes() . ' fa-spin',
            $html,
            'a finished run has no row spinning in it',
        );
        self::assertStringNotContainsString('working…', $html);
        self::assertStringContainsString('stopped', $html);
        // "waiting" promises a future this run does not have.
        self::assertStringNotContainsString('waiting', $html);
        self::assertStringContainsString('not reached', $html);
    }

    /**
     * The duration column. It is the thing that gives every row a right-hand edge. A
     * checklist of "short label, one word" rendered as a column of text down the left of a
     * dialog several hundred pixels wide, and the reader could not tell which step had
     * cost the run its afternoon.
     */
    public function testEachRowCarriesHowLongItsStepTook(): void
    {
        $html = $this->render('completed', new StageSnapshot([
            new Stage('reconcile', 'Files', StageState::Done, null, null, '', 192_000),
            new Stage('plex', 'Plex', StageState::Done, null, null, '', 4_000),
        ]));

        self::assertStringContainsString('3m 12s', $html);
        self::assertStringContainsString('4s', $html);
    }

    public function testScanResultsShowReportedCounts(): void
    {
        $html = $this->render('completed', new StageSnapshot(
            [new Stage('reconcile', 'Files', StageState::Done)],
            metrics: [
                ['label' => 'Scanned', 'value' => 1234],
                ['label' => 'Added', 'value' => 12],
            ],
        ));

        self::assertStringContainsString('<dt class="stat-tile__label">Scanned</dt>', $html);
        self::assertStringContainsString('<dd class="stat-tile__value">1,234</dd>', $html);
        self::assertStringContainsString('<dt class="stat-tile__label">Added</dt>', $html);
    }

    /**
     * A step nobody timed gets an empty cell, not a zero. The cell is still RENDERED.
     * it is a grid track, and one that appeared only once a duration existed would shift
     * the two columns beside it under a reader mid-scan. Every checklist stored before
     * stages were timed is this case.
     */
    /**
     * The message, the counter and the duration are three cells, so a note that changes
     * length never moves the counter. A row with no counter still has the cell, because it
     * is a grid track and a missing one shifts the columns beside it.
     */
    public function testTheMessageAndTheCounterAreSeparateCells(): void
    {
        $html = $this->render('running', new StageSnapshot([
            new Stage('sonarr', 'Sonarr', StageState::Active, 10_719, 10_829, 'Bewitched (1964)', 1_166_000),
            new Stage('plex', 'Plex', StageState::Pending),
        ]));

        self::assertStringContainsString('data-stage-detail title="Bewitched (1964)" data-title-value>Bewitched (1964)</span>', $html);
        self::assertStringContainsString('<span class="tms-stage-count" data-stage-count>10,719 / 10,829</span>', $html);
        self::assertStringContainsString('<span class="tms-stage-count" data-stage-count></span>', $html);
    }

    /**
     * A finished media server row reads like the counted rows beside it: `done` in the
     * message cell and its figure in the counter cell. A finished job gets no live event,
     * so this paint is all its panel ever shows.
     */
    public function testAFinishedMediaServerRowShowsItsFigureInTheCounterCell(): void
    {
        $html = $this->render('completed', new StageSnapshot([
            new Stage('reconcile', 'Files', StageState::Done, 138_229, 138_229, '', 97_000),
            new Stage('plex', 'Plex', StageState::Done, null, null, '', 24_000, '71 titles, 3,707 files'),
        ]));

        self::assertSame(2, substr_count($html, 'data-stage-detail title="done" data-title-value>done</span>'));
        self::assertStringContainsString('<span class="tms-stage-count" data-stage-count>138,229 / 138,229</span>', $html);
        self::assertStringContainsString('<span class="tms-stage-count" data-stage-count>71 titles, 3,707 files</span>', $html);
        self::assertStringNotContainsString('files · done', $html);
    }

    /** The pass a closed lane names stays in the message cell, beside the figure. */
    public function testAClosedLaneKeepsItsPassBesideTheFigure(): void
    {
        $html = $this->render('running', new StageSnapshot([
            new Stage('plex', 'Plex', StageState::Done, null, null, 'pass 2 of 2: music', 24_000, '1,341 titles, 4,950 files'),
        ]));

        self::assertStringContainsString('data-stage-detail title="pass 2 of 2: music · done" data-title-value>pass 2 of 2: music · done</span>', $html);
        self::assertStringContainsString('data-stage-count>1,341 titles, 4,950 files</span>', $html);
    }

    public function testAnUntimedStepGetsAnEmptyCellRatherThanAZero(): void
    {
        $html = $this->render('completed', new StageSnapshot([
            new Stage('reconcile', 'Files', StageState::Done),
        ]));

        self::assertStringContainsString('<span class="tms-stage-elapsed" data-stage-elapsed></span>', $html);
        self::assertStringNotContainsString('0s', $html);
    }

    /** The states that already described the past are untouched. This is a tense fix. */
    public function testAFinishedJobKeepsTheWordsForStagesThatReallyEnded(): void
    {
        $html = $this->render('completed', new StageSnapshot([
            new Stage('reconcile', 'Files', StageState::Done),
            new Stage('plex', 'Plex', StageState::Skipped),
        ]));

        self::assertStringContainsString('title="done" data-title-value>done', $html);
        self::assertStringContainsString('title="nothing to do" data-title-value>nothing to do', $html);
        self::assertStringNotContainsString(
            'tms-stage-icon ' . Icon::BusySpinner->classes() . ' fa-spin',
            $html,
        );
    }

    /**
     * The tail is a live line about work with no stage of its own. On a run that is over
     * it is a sentence in the present tense about a process that no longer exists. And
     * it carries its own spinner.
     */
    public function testTheTailLineIsHiddenOnceTheRunIsOver(): void
    {
        $running = $this->render('running', new StageSnapshot(
            [new Stage('reconcile', 'Files', StageState::Active)],
            'reconciling metadata — 42/173',
        ));
        $finished = $this->render('canceled', new StageSnapshot(
            [new Stage('reconcile', 'Files', StageState::Active)],
            'reconciling metadata — 42/173',
        ));

        self::assertStringContainsString('<div class="tms-tail" data-stage-tail>', $running);
        self::assertStringContainsString('<div class="tms-tail" data-stage-tail hidden>', $finished);
    }

    private function snapshot(StageState $first): StageSnapshot
    {
        return new StageSnapshot([
            new Stage('mediainfo', 'MediaInfo', $first),
            new Stage('plex', 'Plex', StageState::Pending),
        ]);
    }

    private function render(string $status, StageSnapshot $snapshot, string $line = ''): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $renderer->render('partials/task-monitor-modal.php', [
            'jobId'      => 42,
            'job'        => $this->job($status, $line),
            'definition' => ['label' => 'Scan & Update', 'icon' => 'fa-magnifying-glass'],
            'mode'       => TaskMonitorMode::Stages,
            'liveUrl'    => $status === 'running' ? 'https://hub.example/.well-known/mercure?match=x' : '',
            'csrfToken'  => 'test-csrf',
            'snapshot'   => $snapshot,
        ]);
    }

    private function job(string $status, string $line = ''): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id'          => 42,
            'task_key'     => TaskKeys::scan('scan-and-update'),
            'status'      => $status,
            'percent'     => $status === 'running' ? 61 : 100,
            'target_paths_json' => '["/media"]',
            'trigger_source' => 'manual',
            'queued_at'   => '2026-08-16 12:00:00',
            'created_at'  => '2026-08-16 12:00:00',
            'updated_at'  => '2026-08-16 12:31:00',
            'latest_log_line' => $line,
        ]));
    }
}
