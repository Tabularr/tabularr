<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Tasks\Jobs\TaskJob;
use App\Web\Config\Icon;
use App\Web\Models\TaskMonitorMode;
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
            // The line above the card says why a queued run waits, another run or a worker.
            'queued' => 'Queued.',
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
        foreach (['running', 'completed', 'completed_with_errors', 'canceled'] as $status) {
            $html = $this->render($status, StageSnapshot::empty(), 'Backed up 2 databases.');
            self::assertStringContainsString('<span>Backed up 2 databases.</span>', $html);
        }
        $long = rtrim(str_repeat('Plex: Restored 34 marks for 2 accounts. 12 marks are already so. ', 12));
        self::assertStringContainsString('<span>' . $long . '</span>', $this->render('completed', StageSnapshot::empty(), $long), 'A long line is whole.');
        // A canceled run shows the last thing it said, such as how far a purge got, because the
        // notice above says only that it was canceled.
        self::assertStringContainsString('<span>Removed 190,000 of 193,044 files.</span>', $this->render('canceled', StageSnapshot::empty(), 'Removed 190,000 of 193,044 files.'));
        self::assertStringContainsString('<span>The task was canceled before reporting any stages.</span>', $this->render('canceled', StageSnapshot::empty()));
        // A queued or failed run says its message above the checklist.
        self::assertStringContainsString('<span>The task failed before reporting any stages.</span>', $this->render('failed', StageSnapshot::empty(), 'It broke.'));
        self::assertStringContainsString('<span>No detail available for this run.</span>', $this->render('completed', StageSnapshot::empty()));
    }

    /** A run still going says so. The spinner is right here and must not be lost. */
    public function testARunningJobStillSpinsOnItsActiveStage(): void
    {
        $html = $this->render('running', $this->snapshot(StageState::Active));

        self::assertStringContainsString('data-run-over="0"', $html);
        self::assertStringContainsString(Icon::BusySpinner->classes() . ' fa-spin', $html);
        self::assertStringContainsString('<span class="tms-stage-state" data-stage-state>running</span>', $html);
        self::assertStringContainsString('<span class="tms-stage-state" data-stage-state>waiting</span>', $html);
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
        self::assertStringNotContainsString('data-stage-state>running', $html);
        self::assertStringContainsString('data-run-failed="1"', $html);
        self::assertStringContainsString('<span class="tms-stage-state" data-stage-state>failed</span>', $html, 'the row where a failed run stopped says it failed');
        // "waiting" promises a future this run does not have.
        self::assertStringNotContainsString('data-stage-state>waiting', $html);
        self::assertStringContainsString('<span class="tms-stage-state" data-stage-state>not reached</span>', $html);
        self::assertStringContainsString('<span class="tms-stage-state" data-stage-state>stopped</span>', $this->render('canceled', $this->snapshot(StageState::Active)), 'a canceled run stopped there');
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
     * The note sits on a line of its own under the step's name, and the state, the counter, and
     * the duration are cells of their own, so a note that changes length never moves them and
     * the state cell holds the state alone. A row with no counter or no note still has the
     * cell, because a missing one shifts the columns beside it.
     */
    public function testTheNoteTheStateAndTheCounterAreSeparateCells(): void
    {
        $html = $this->render('running', new StageSnapshot([
            new Stage('sonarr', 'Sonarr', StageState::Active, 10_719, 10_829, 'Bewitched (1964)', 1_166_000),
            new Stage('plex', 'Plex', StageState::Pending),
        ]));

        self::assertMatchesRegularExpression('~<span class="tms-stage-name">\s*<span class="tms-stage-label"[^>]*>Sonarr</span>\s*<span class="tms-stage-note" data-stage-note>Bewitched \(1964\)</span>\s*</span>\s*<span class="tms-stage-state" data-stage-state>running</span>\s*<span class="tms-stage-count" data-stage-count>10,719 / 10,829</span>~', $html);
        self::assertStringContainsString('<span class="tms-stage-note" data-stage-note hidden></span>', $html);
        self::assertStringContainsString('<span class="tms-stage-count" data-stage-count></span>', $html);
    }

    /**
     * A step that has not started counts nothing, so its counter cell is empty whatever the
     * producer sent. A scan's Monitor showed TVDB at `938 / 938` while it waited.
     */
    public function testAWaitingStepShowsNoCount(): void
    {
        $html = $this->render('running', new StageSnapshot([
            new Stage('thetvdb', 'TVDB', StageState::Pending, 938, 938, 'TVDB waits for Radarr to answer first.'),
        ]));

        self::assertStringContainsString('<span class="tms-stage-note" data-stage-note>TVDB waits for Radarr to answer first.</span>', $html);
        self::assertStringContainsString('<span class="tms-stage-state" data-stage-state>waiting</span>', $html);
        self::assertStringContainsString('<span class="tms-stage-count" data-stage-count></span>', $html);
        self::assertStringNotContainsString('938', $html);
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

        self::assertSame(2, substr_count($html, '<span class="tms-stage-state" data-stage-state>done</span>'));
        self::assertStringContainsString('<span class="tms-stage-count" data-stage-count>138,229 / 138,229</span>', $html);
        self::assertStringContainsString('<span class="tms-stage-count" data-stage-count>71 titles, 3,707 files</span>', $html);
        self::assertStringNotContainsString('files · done', $html);
    }

    /** The pass a closed lane names stays in its note, and its state cell says done alone. */
    public function testAClosedLaneKeepsItsPassBesideTheFigure(): void
    {
        $html = $this->render('running', new StageSnapshot([
            new Stage('plex', 'Plex', StageState::Done, null, null, 'pass 2 of 2: music', 24_000, '1,341 titles, 4,950 files'),
        ]));

        self::assertStringContainsString('<span class="tms-stage-note" data-stage-note>pass 2 of 2: music</span>', $html);
        self::assertStringContainsString('<span class="tms-stage-state" data-stage-state>done</span>', $html);
        self::assertStringNotContainsString('· done', $html);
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

        self::assertStringContainsString('data-stage-state>done</span>', $html);
        self::assertStringContainsString('data-stage-state>nothing to do</span>', $html);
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
