<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\DbClock;
use App\Scheduling\Models\Schedule;
use App\Web\Help\HelpSubject;
use App\Web\Help\HelpTopics;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Renders missed-schedule notices according to startup catch-up settings.
 */
final class ScheduleListMissedNoteTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private const string ON_NOTE = 'while Tabularr was not running. It runs once, 60 minutes after Tabularr starts';
    private const string OFF_NOTE = 'It waits for its next regular run, because Run Missed Schedules After Startup is off.';

    public function testAutomaticRowCarriesModeEligibilityAndEscapedDerivation(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $schedule = self::assertSucceeded(Schedule::fromRow(['id' => 42, 'kind' => 'system', 'system_key' => 'scan-and-update', 'interval_mode' => 'automatic', 'interval_value' => 7, 'interval_unit' => 'Days']));
        $html = $renderer->render('partials/settings/schedules/schedule-list.php', [
            'system' => true, 'schedules' => [$schedule], 'lease' => null,
            'automaticIntervals' => [42 => new \App\Config\Automatic\AutomaticValue('3', 'Size < history & cost.')],
        ]);
        self::assertStringContainsString('data-sched-interval-mode="automatic"', $html);
        self::assertStringContainsString('data-sched-automatic-eligible="1"', $html);
        self::assertStringContainsString('data-sched-automatic-value="3"', $html);
        self::assertStringContainsString('Size &lt; history &amp; cost.', $html);
        self::assertStringContainsString('Automatic, every 3 days', $html);
    }

    public function testAnOverdueScheduleSaysTheAppWasNotRunningWhenCatchUpIsOn(): void
    {
        $html = $this->render($this->schedule(dueSecondsAgo: 86400), runMissedOnStartup: true);

        self::assertStringContainsString('sched-missed-note', $html);
        self::assertStringContainsString(self::ON_NOTE, $html);
        self::assertStringNotContainsString(self::OFF_NOTE, $html);
        self::assertStringNotContainsString('It runs once, a while after it starts.', $html);
    }

    public function testAnOverdueScheduleSaysItWillWaitWhenCatchUpIsOff(): void
    {
        $html = $this->render($this->schedule(dueSecondsAgo: 86400), runMissedOnStartup: false);

        self::assertStringContainsString(self::OFF_NOTE, $html);
        self::assertStringNotContainsString(self::ON_NOTE, $html);
    }

    /**
     * The control that makes the two above mean something: an ordinary schedule waiting
     * for a future run must wear no note at all.
     */
    public function testAScheduleThatIsNotOverdueCarriesNoNote(): void
    {
        $html = $this->render($this->schedule(dueSecondsAgo: -3600), runMissedOnStartup: true);

        self::assertStringNotContainsString('sched-missed-note', $html);
    }

    /**
     * A disabled schedule is overdue forever by construction. It is not waiting for
     * anything, and telling the user it is about to run would be simply false.
     */
    public function testADisabledScheduleCarriesNoNoteEvenWhenLongOverdue(): void
    {
        $html = $this->render(
            $this->schedule(dueSecondsAgo: 864000, enabled: false),
            runMissedOnStartup: true,
        );

        self::assertStringNotContainsString('sched-missed-note', $html);
    }

    /**
     * A row seconds past its due time is mid-tick, not missed. Without the tolerance every
     * schedule would flash the note in the gap between coming due and being fired.
     */
    public function testAScheduleOnlySecondsPastDueIsNotCalledMissed(): void
    {
        $html = $this->render($this->schedule(dueSecondsAgo: 30), runMissedOnStartup: true);

        self::assertStringNotContainsString('sched-missed-note', $html);
    }

    /** The Backups page's schedule link must land on the backup/update group. */
    public function testBackupGroupKeepsItsCrossPageAnchor(): void
    {
        $html = $this->render(
            $this->schedule(dueSecondsAgo: -3600, systemKey: 'database-backup'),
            runMissedOnStartup: true,
        );

        self::assertStringContainsString('<tr class="data-table__group" id="system-backup">', $html);
        self::assertStringContainsString('data-setting-key="schedules.database_backup"', $html);
    }

    /**
     * Optimize Databases is a vacuum, not a backup, and must not inherit the
     * backup group's cross-page anchor. That would send Settings to Database's
     * "also runs weekly" link to the wrong heading.
     */
    public function testDatabaseOptimizeRendersUnderMaintenanceNotBackups(): void
    {
        $html = $this->render(
            $this->schedule(dueSecondsAgo: -3600, systemKey: 'database-optimize', name: 'Optimize Databases'),
            runMissedOnStartup: true,
        );

        self::assertStringContainsString('Optimize Databases', $html);
        self::assertStringContainsString('data-setting-key="schedules.database_optimize"', $html);
        self::assertStringContainsString('Maintenance', $html);
        self::assertStringNotContainsString('id="system-backup"', $html);
        self::assertStringNotContainsString('Backups &amp; updates', $html);
    }

    /** The system table names each group in a row that spans it, and a group with no rows is not drawn. */
    public function testSystemSchedulesAreGroupedByRowsThatSpanTheTable(): void
    {
        $html = $this->render($this->schedule(dueSecondsAgo: -3600), runMissedOnStartup: true);

        self::assertSame(1, substr_count($html, 'class="data-table__group"'));
        self::assertStringContainsString('<th scope="colgroup" colspan="6">', $html);
        self::assertStringContainsString('Scans &amp; Syncs', $html);
    }

    /** The Scans & Syncs group links to the help page on the three scans once a page claims it. */
    public function testTheScansGroupLinksToTheScanHelpPage(): void
    {
        $unclaimed = $this->render($this->schedule(dueSecondsAgo: -3600), runMissedOnStartup: true);
        self::assertStringNotContainsString('data-action="help.open"', $unclaimed);
        self::assertStringNotContainsString('data-help-title', $unclaimed, 'The group carries no pinned help of its own.');

        $claimed = $this->render($this->schedule(dueSecondsAgo: -3600), runMissedOnStartup: true, helpTopics: new HelpTopics([HelpSubject::ScanKinds->topic()]));
        self::assertStringContainsString(
            'data-action="help.open" data-help-topic="subject:scan-kinds">Learn More</button></th>',
            $claimed,
        );
    }

    /** The scheduler state sits beside the list's heading in every list render. */
    public function testTheSchedulerPillSitsInTheListsHeading(): void
    {
        $html = $this->render($this->schedule(dueSecondsAgo: -3600), runMissedOnStartup: true);

        self::assertStringContainsString('class="settings-section-actions"><span class="badge badge--muted" id="scheduler-status"', $html);
        self::assertStringContainsString('Scheduler not running', $html);
        self::assertStringNotContainsString('hx-swap-oob', $html);
    }

    /** A paused row says so in its state pill and shows no next run, because the stored due time is stale. */
    public function testAPausedRowCarriesTheMutedPillAndNoNextRun(): void
    {
        $html = $this->render($this->schedule(dueSecondsAgo: -3600, enabled: false), runMissedOnStartup: true);

        self::assertStringContainsString('sched-row is-disabled', $html);
        self::assertStringContainsString('<span class="badge badge--muted">Paused</span>', $html);
        self::assertStringContainsString('data-sched-enabled="0"', $html);
    }

    /**
     * A schedule whose task writes files fires into a refusal while library access is read
     * only, so the row says so. It is annotated rather than drawn as paused, because the
     * schedule is still a stored intent and becomes live again the moment the setting
     * changes. Nothing about the row's own state is touched, and the section links once to
     * the switch.
     */
    public function testAWritingTasksScheduleSaysItWillNotRunWhileAccessIsReadOnly(): void
    {
        $html = $this->render(
            $this->schedule(dueSecondsAgo: -3600),
            runMissedOnStartup: true,
            libraryReadOnly: true,
            writingTasks: [TaskKeys::scan('scan') => true],
        );

        self::assertStringContainsString('Will not run: Library Access is read only.', $html);
        self::assertSame(1, substr_count($html, 'href="/settings/general?setting=library_read_only#safety"'));
        self::assertStringContainsString('data-sched-enabled="1"', $html);
        self::assertStringNotContainsString('Paused', $html);
    }

    /**
     * A schedule whose task can no longer run on one says only that, because the read-only note
     * would tell a person to change a setting that cannot make the schedule run. It shows Off,
     * no next run, and a menu that holds Edit and Delete, and nothing links to the switch.
     */
    public function testARowWhoseTaskCanNoLongerRunOnAScheduleSaysOnlyWhy(): void
    {
        $offNote = 'Remux can no longer run on a schedule, because it does the same work on every file at each run.';
        $html = $this->render(
            $this->schedule(dueSecondsAgo: -3600, name: 'Nightly remux', kind: Schedule::KIND_USER),
            runMissedOnStartup: true,
            libraryReadOnly: true,
            writingTasks: [TaskKeys::scan('scan') => true],
            offNotes: [1 => $offNote],
        );

        self::assertStringContainsString('<span class="sched-missed-note">' . $offNote . '</span>', $html);
        self::assertStringNotContainsString('Library Access is read only', $html);
        self::assertStringNotContainsString('#safety', $html);
        self::assertStringContainsString('<span class="badge badge--muted">Off</span>', $html);
        self::assertStringContainsString('data-sched-enabled="0"', $html);
        self::assertStringNotContainsString('Run Now', $html);
        self::assertStringNotContainsString('&quot;Disable&quot;', $html);
        self::assertStringContainsString('Delete', $html);
    }

    /**
     * A schedule whose task needs a connection that no usable one serves says what it needs, shows
     * no next run, and keeps On and its Disable, because it runs again on its own once one is
     * added. Its menu offers no Run Now, because a run would only fail with the same need.
     */
    public function testARowThatNeedsAConnectionOffersNoRunNow(): void
    {
        $html = $this->render(
            $this->schedule(dueSecondsAgo: -3600),
            runMissedOnStartup: true,
            needNotes: [1 => 'Needs a media manager or media server'],
        );

        self::assertStringContainsString('<span class="sched-missed-note">Needs a media manager or media server</span>', $html);
        self::assertStringContainsString('data-sched-enabled="1"', $html);
        self::assertStringContainsString('&quot;Disable&quot;', $html);
        self::assertStringNotContainsString('Run Now', $html);
        self::assertStringContainsString('<span class="data-table__none">—</span>', $html);

        $missed = $this->render($this->schedule(dueSecondsAgo: 86400), runMissedOnStartup: true, needNotes: [1 => 'Needs a media manager or media server']);
        self::assertStringNotContainsString(self::ON_NOTE, $missed, 'A missed run that waits for a connection does not run after Tabularr starts, so the row does not say it will.');
        self::assertStringContainsString('Needs a media manager or media server', $missed);
    }

    /**
     * A row names its task's label, so the Edit Schedule dialog can name a task the picker no
     * longer offers, rather than its key.
     */
    public function testARowNamesItsTasksLabelForTheEditDialog(): void
    {
        $html = $this->render(
            $this->schedule(dueSecondsAgo: -3600, name: 'Weekly retime', kind: Schedule::KIND_USER),
            runMissedOnStartup: true,
            taskLabels: [TaskKeys::scan('scan') => 'Retime Subtitle Files'],
        );

        self::assertStringContainsString(' data-sched-task-label="Retime Subtitle Files"', $html);
    }

    /** A task that writes nothing runs exactly as it did, so the row says nothing extra. */
    public function testAFindersScheduleIsNotAnnotated(): void
    {
        $html = $this->render(
            $this->schedule(dueSecondsAgo: -3600),
            runMissedOnStartup: true,
            libraryReadOnly: true,
            writingTasks: [TaskKeys::scan('scan') => false],
        );

        self::assertStringNotContainsString('Will not run', $html);
        self::assertStringNotContainsString('#safety', $html);
    }

    /** And the same writing task on a writable install carries no note either. */
    public function testAWritingTasksScheduleIsNotAnnotatedOnAWritableInstall(): void
    {
        $html = $this->render(
            $this->schedule(dueSecondsAgo: -3600),
            runMissedOnStartup: true,
            libraryReadOnly: false,
            writingTasks: [TaskKeys::scan('scan') => true],
        );

        self::assertStringNotContainsString('Will not run', $html);
    }

    /**
     * A connection's own tag sync row says why the scheduler skips it, and a paused row does not.
     */
    public function testASkippedTagSyncRowSaysWhyAndAPausedOneDoesNot(): void
    {
        $skipNotes = [1 => 'Skipped while Sonarr 4K is disabled.'];

        $html = $this->render($this->schedule(dueSecondsAgo: -600, systemKey: 'title-tag-sync:7', name: 'Sync Title Tags: Sonarr 4K'), runMissedOnStartup: true, skipNotes: $skipNotes);
        $paused = $this->render($this->schedule(dueSecondsAgo: -600, enabled: false, systemKey: 'title-tag-sync:7', name: 'Sync Title Tags: Sonarr 4K'), runMissedOnStartup: true, skipNotes: $skipNotes);

        self::assertStringContainsString('<span class="sched-missed-note">Skipped while Sonarr 4K is disabled.</span>', $html);
        self::assertStringNotContainsString('Skipped while', $paused);
    }

    /**
     * A row that says it will not run shows a dash for its Next Run, as a paused row does,
     * because the scheduler skips that time and naming it would say the schedule runs then.
     * The row keeps its On state, because the schedule is still a stored intent that runs again
     * once the reason goes, and an ordinary row keeps its date.
     */
    public function testARowThatWillNotRunShowsADashForItsNextRun(): void
    {
        $refused = $this->render(
            $this->schedule(dueSecondsAgo: -3600, name: 'Nightly extract', kind: Schedule::KIND_USER),
            runMissedOnStartup: true,
            skipNotes: [1 => 'Will not run: Extract Subtitles cannot run on a schedule with Replace Existing Output Files on.'],
        );
        $readOnly = $this->render(
            $this->schedule(dueSecondsAgo: -3600),
            runMissedOnStartup: true,
            libraryReadOnly: true,
            writingTasks: [TaskKeys::scan('scan') => true],
        );
        $runs = $this->render($this->schedule(dueSecondsAgo: -3600), runMissedOnStartup: true);

        foreach (['a refused option' => $refused, 'read-only library access' => $readOnly] as $why => $html) {
            self::assertSame('<span class="data-table__none">—</span>', self::nextRunCell($html), 'A row that will not run because of ' . $why . ' names no next run.');
            self::assertStringContainsString('<span class="badge badge--accent', $html, 'It stays On.');
        }
        self::assertStringNotContainsString('data-table__none', self::nextRunCell($runs), 'A row that runs names its next run.');
    }

    private static function nextRunCell(string $html): string
    {
        if (preg_match('~<td class="data-table__fit data-table__muted settings-col-standard">(.*?)</td>~s', $html, $cell) !== 1) {
            self::fail('The row has no Next Run cell.');
        }

        return $cell[1];
    }

    private function schedule(int $dueSecondsAgo, bool $enabled = true, string $systemKey = 'library-scan', string $name = 'Library Scan', string $kind = Schedule::KIND_SYSTEM): Schedule
    {
        return self::assertSucceeded(Schedule::fromRow([
            'id'                => 1,
            'schedule_name'     => $name,
            'kind'              => $kind,
            'system_key'        => $kind === Schedule::KIND_SYSTEM ? $systemKey : null,
            'task_key'           => TaskKeys::scan('scan'),
            'preset_ids'        => [],
            'options_json'      => '{}',
            'target_paths_json' => '[]',
            'interval_value'    => 1,
            'interval_unit'     => 'Days',
            'anchor_time'       => '02:00',
            'enabled'           => $enabled ? 1 : 0,
            'next_due_at'       => DbClock::fromTimestamp(time() - $dueSecondsAgo),
            'last_run_at'       => null,
            'last_job_id'       => null,
            'created_at'        => DbClock::now(),
            'updated_at'        => DbClock::now(),
        ]));
    }

    /**
     * @param array<string, bool> $writingTasks
     * @param array<int, string> $skipNotes
     * @param array<int, string> $offNotes
     * @param array<string, string> $taskLabels
     * @param array<int, string> $needNotes
     */
    private function render(
        Schedule $schedule,
        bool $runMissedOnStartup,
        bool $libraryReadOnly = false,
        array $writingTasks = [],
        array $skipNotes = [],
        ?HelpTopics $helpTopics = null,
        array $offNotes = [],
        array $taskLabels = [],
        array $needNotes = [],
    ): string {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('libraryReadOnly', $libraryReadOnly);
        if ($helpTopics !== null) {
            $renderer->setGlobal('helpTopics', $helpTopics);
        }

        return $renderer->render('partials/settings/schedules/schedule-list.php', [
            'system'             => $schedule->isSystem(),
            'schedules'          => [$schedule],
            'lease'              => null,
            'staleSeconds'       => 90,
            'runMissedOnStartup' => $runMissedOnStartup,
            'writingTasks'       => $writingTasks,
            'skipNotes'          => $skipNotes,
            'offNotes'           => $offNotes,
            'needNotes'          => $needNotes,
            'taskLabels'         => $taskLabels,
            'csrfToken'          => 'test-token',
            'error'              => '',
        ]);
    }
}
