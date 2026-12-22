<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Progress\StageSnapshot;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\User\Rename\SeriesRenameGroup;
use App\Web\Presenters\NoBreakText;
use App\Web\Presenters\RenumberedNote;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

final class TaskMonitorFilesViewTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testQueuedAndStartingTasksDoNotClaimToBeFindingFiles(): void
    {
        foreach (['queued' => 'Task queued', 'starting' => 'Task starting'] as $status => $title) {
            $html = $this->render($this->createJob(scopeFileCount: 0, total: 0, status: $status));
            self::assertStringContainsString($title, $html);
            self::assertStringNotContainsString('Finding files', $html);
            self::assertStringNotContainsString('Dry run in progress', $html);
        }
    }

    /**
     * A running task shows its list once it has found every file, because the rows of a list that
     * is still being found are held back, so the state never promises files as they are found.
     */
    public function testARunStillFindingFilesSaysTheListAppearsOnceItsFilesAreFound(): void
    {
        $html = $this->render($this->createJob(scopeFileCount: 0, total: 0, status: 'running'));

        self::assertStringContainsString('Finding files', $html);
        self::assertStringContainsString('The file list appears here once the task has found its files.', $html);
    }

    public function testAnEarlyFailureIsNotAnEmptyLibrary(): void
    {
        $html = $this->render($this->createJob(scopeFileCount: 0, total: 0, status: 'failed'));
        self::assertStringContainsString('Task failed', $html);
        self::assertStringNotContainsString('No files found', $html);
        self::assertMatchesRegularExpression('/class="callout callout--danger[^"]*" id="task-monitor-state"[^>]*>\s*<i class="[^"]*fa-circle-exclamation/', $html);
    }

    /**
     * A run that finished with errors, or finished and still needs attention, shows its whole
     * sentence above its files, because the Task Dashboard row shows that sentence in at most two
     * lines and sends a person here for the rest. A run that finished with nothing to say shows
     * no state.
     */
    public function testAFinishedRunShowsItsWholeSentence(): void
    {
        $sentence = '210 of 210 files failed. ' . trim(str_repeat('Shorten the names of 90 folders, such as "A Long Title (2019)" by at least 77 characters. ', 20));
        $withErrors = self::assertSucceeded(TaskJob::fromRow(['id' => 42, 'task_key' => 'convert-mp4', 'status' => 'completed_with_errors', 'error_message' => $sentence]));
        $attention = self::assertSucceeded(TaskJob::fromRow(['id' => 43, 'task_key' => 'convert-mp4', 'status' => 'completed', 'error_message' => 'Completed, but 1 directory could not be read.']));

        self::assertMatchesRegularExpression('/class="callout callout--warning[^"]*" id="task-monitor-state"[^>]*>.*<strong>Finished with errors<\/strong> ' . preg_quote(htmlspecialchars($sentence, ENT_QUOTES), '/') . '/s', str_replace('&nbsp;', ' ', $this->render($withErrors)));
        self::assertStringContainsString('<strong>Finished</strong> Completed, but 1&nbsp;directory could not be read.', $this->render($attention));
        self::assertMatchesRegularExpression('/id="task-monitor-state"[^>]*hidden/', $this->render($this->createJob(scopeFileCount: 1, total: 1, evaluated: 1)));
    }

    /**
     * A canceled run whose task ended it with a line of its own says that line, such as what a
     * restore wrote, and one the worker or a forced cancel ended says that it stopped.
     */
    public function testACanceledRunSaysTheLineItsTaskEndedItWith(): void
    {
        $line = 'Canceled after 4 marks were written. 4 were not seen on the server yet.';
        $own = self::assertSucceeded(TaskJob::fromRow(['id' => 44, 'task_key' => 'watch-restore', 'status' => 'canceled', 'error_message' => $line, 'latest_log_line' => $line]));
        $worker = self::assertSucceeded(TaskJob::fromRow(['id' => 45, 'task_key' => 'watch-restore', 'status' => 'canceled', 'error_message' => 'Canceled by user.', 'latest_log_line' => 'The task is canceled by the user.']));

        self::assertStringContainsString('<strong>Task canceled</strong> Canceled after 4&nbsp;marks were written. 4&nbsp;were not seen on the server yet.', $this->render($own));
        self::assertStringContainsString('<strong>Task canceled</strong> The task stopped before it could finish.', $this->render($worker));
    }

    public function testAQueuedNoticeKeepsTheInfoIcon(): void
    {
        $html = $this->render($this->createJob(scopeFileCount: 0, total: 0, status: 'queued'));
        self::assertMatchesRegularExpression('/class="callout callout--sm tm-run-state" id="task-monitor-state"[^>]*>\s*<i class="[^"]*fa-circle-info/', $html);
    }

    public function testAStartingDryRunDoesNotSayItIsQueued(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 42, 'task_key' => 'test-task', 'status' => 'starting', 'options_json' => '{"dry_run":true}',
        ]));
        $html = $this->render($job);
        self::assertStringContainsString('Dry run starting.', $html);
        self::assertStringNotContainsString('Dry run queued.', $html);
    }

    public function testEmptyResultExplainsThatInputRulesRejectedFiles(): void
    {
        $html = $this->render($this->createJob(scopeFileCount: 12, total: 0));

        self::assertStringContainsString('12 found, 12 did not match the input rules', $html);
        self::assertStringContainsString('No files matched this task', $html);
        self::assertStringContainsString('none matched this task\'s input rules', $html);
        // The empty-state illustration is drawn at random from the task_files_not_found
        // pool (SettingsRegistry::ILLUSTRATION_POOLS), not the static noresults.svg.
        self::assertMatchesRegularExpression('~src="/assets/img/robot/[\w-]+\.svg\?v=[0-9a-f]{16}"~', $html);
        self::assertStringNotContainsString('/assets/img/noresults.svg', $html);
        // The robot sits in the art box that reserves its 5 by 3 space.
        self::assertMatchesRegularExpression('~<span class="empty-state__art"><img class="empty-state__illustration"[^>]*width="500" height="300"></span>~', $html);
    }

    /** Settings, General, Illustrations off leaves the empty state with its words alone. */
    public function testIllustrationsOffDrawsNoRobot(): void
    {
        $html = $this->render($this->createJob(scopeFileCount: 12, total: 0), showIllustrations: false);

        self::assertStringContainsString('No files matched this task', $html);
        self::assertStringNotContainsString('empty-state__art', $html);
        self::assertStringNotContainsString('/assets/img/robot/', $html);
    }

    /**
     * The band says how far the run got and draws each settled outcome as a segment in the
     * color its tab uses, so the bar's colors are explained by the tabs right under it.
     */
    public function testTheProgressBandCountsTheRunAndSegmentsItByOutcome(): void
    {
        $html = $this->render(
            $this->createJob(scopeFileCount: 12, total: 5, evaluated: 3, changed: 3, skipped: 1, failed: 1),
            tabCounts: ['all' => 5, 'changed' => 3, 'unchanged' => 0, 'skipped' => 1, 'failed' => 1],
        );

        self::assertStringContainsString('<strong>5</strong> of <strong>5</strong> files', $html);
        self::assertStringContainsString('12 found, 7 did not match the input rules', $html);
        self::assertStringContainsString('progress__segment tm-outcome--changed" style="width: 60%"', $html);
        self::assertStringContainsString('progress__segment tm-outcome--skipped" style="width: 20%"', $html);
        self::assertStringContainsString('progress__segment tm-outcome--failed" style="width: 20%"', $html);
        self::assertStringNotContainsString('tm-outcome--unchanged" style', $html);
        // Both ride out of band, so the counts come from the same pull as the rows.
        self::assertStringContainsString('id="task-monitor-progress" hx-swap-oob="true"', $html);
        self::assertStringContainsString('id="tm-tabs" role="tablist" aria-label="Outcome" hx-swap-oob="true"', $html);
    }

    /** The Changed tab is named with the task's own verb, and carries its count. */
    public function testTheChangedTabUsesTheDeclaredChangeVerb(): void
    {
        $html = $this->render(
            $this->createJob(scopeFileCount: 5, total: 5, evaluated: 5, changed: 3),
            ['result_profile' => 'mutation', 'change_verb' => 'copied'],
            tabCounts: ['all' => 5, 'changed' => 3, 'unchanged' => 2, 'skipped' => 0, 'failed' => 0],
        );

        self::assertMatchesRegularExpression('~data-tab="changed">\s*<span[^>]*></span>\s*Copied\s*<b class="chip__count">3</b>~', $html);
        self::assertStringNotContainsString('Modified', $html);
    }

    /**
     * A run with blocked files gets a Blocked tab, and every tab with no file is left out at every
     * window size, except All and the tab being viewed.
     */
    public function testBlockedFilesHaveTheirTabAndEmptyTabsAreMarked(): void
    {
        $job = $this->createJob(5, 5, 3);
        $counts = ['all' => 5, 'changed' => 0, 'unchanged' => 3, 'staged' => 0, 'skipped' => 0, 'blocked' => 2, 'failed' => 0];
        $html = $this->render($job, tabCounts: $counts);

        self::assertMatchesRegularExpression('~data-tab="blocked">\s*<span[^>]*></span>\s*Blocked\s*<b class="chip__count">2</b>~', $html);
        self::assertStringContainsString('progress__segment tm-outcome--blocked" style="width: 40%"', $html);
        self::assertStringContainsString('<strong>5</strong> of <strong>5</strong> files', $html);
        foreach (['changed', 'skipped', 'failed', 'staged'] as $empty) {
            self::assertStringNotContainsString('data-tab="' . $empty . '"', $html, ucfirst($empty) . ' holds no file');
        }
        self::assertStringContainsString('data-tab="all"', $html);
        $failedTab = $this->render($job, tabCounts: $counts, tab: TaskMonitorTab::Failed);
        self::assertMatchesRegularExpression('~class="chip is-active"[^>]*>\s*(?:<[^>]+>\s*)*?[^<]*?\s*<b class="chip__count">0</b>~', $failedTab, 'the tab the list shows stays');
        self::assertStringContainsString('data-tab="failed"', $failedTab);
        self::assertStringNotContainsString('data-tab="changed"', $failedTab);
        self::assertStringContainsString('data-tab="blocked"', $this->render($job, tabCounts: ['blocked' => 0] + $counts, tab: TaskMonitorTab::Blocked));
    }

    /**
     * A run that put files off gets a Deferred tab after Skipped, with its own segment in the
     * progress band, and a run that put none off gets no such tab.
     */
    public function testDeferredFilesHaveTheirTabOnlyWhenTheRunPutFilesOff(): void
    {
        $job = $this->createJob(320, 320, 50);
        $counts = ['all' => 320, 'changed' => 0, 'unchanged' => 50, 'staged' => 0, 'skipped' => 80, 'deferred' => 190, 'blocked' => 0, 'failed' => 0];
        $html = $this->render($job, ['result_profile' => 'inspection'], tabCounts: $counts);

        self::assertMatchesRegularExpression('~data-tab="skipped">\s*<span[^>]*></span>\s*Skipped\s*<b class="chip__count">80</b>\s*</button>\s*<button[^>]*data-tab="deferred">\s*<span[^>]*></span>\s*Deferred\s*<b class="chip__count">190</b>~', $html);
        self::assertStringContainsString('progress__segment tm-outcome--deferred"', $html);
        self::assertStringNotContainsString('data-tab="deferred"', $this->render($job, tabCounts: ['deferred' => 0] + $counts));
    }

    /**
     * A run that staged files gets a Staged tab and a link to Staged files filtered to it,
     * and a run that staged nothing gets neither.
     */
    public function testTheStagedTabAndItsLinkShowOnlyForARunThatStaged(): void
    {
        $job = $this->createJob(scopeFileCount: 5, total: 5, evaluated: 5);

        $staged = $this->render($job, tabCounts: ['all' => 5, 'changed' => 0, 'unchanged' => 3, 'staged' => 2, 'skipped' => 0, 'failed' => 0]);
        $none = $this->render($job, tabCounts: ['all' => 5, 'changed' => 0, 'unchanged' => 5, 'staged' => 0, 'skipped' => 0, 'failed' => 0]);

        self::assertMatchesRegularExpression('~data-tab="staged">\s*<span[^>]*></span>\s*Staged\s*<b class="chip__count">2</b>~', $staged);
        self::assertStringContainsString('href="/staged?job=' . $job->id . '"', $staged);
        self::assertStringContainsString('tm-outcome--staged', $staged, 'the progress bar gives staged files their own segment');
        self::assertStringNotContainsString('data-tab="staged"', $none);
        self::assertStringNotContainsString('data-tab="blocked"', $none);
        self::assertStringNotContainsString('/staged?job=', $none);
    }

    /** A tab that emptied the list says so, rather than claiming the run had nothing. */
    public function testAnEmptyTabPointsBackToTheRunsFiles(): void
    {
        $html = $this->render(
            $this->createJob(scopeFileCount: 5, total: 5, evaluated: 5),
            tabCounts: ['all' => 5, 'changed' => 0, 'unchanged' => 5, 'skipped' => 0, 'failed' => 0],
            tab: TaskMonitorTab::Failed,
        );

        self::assertStringContainsString('No files in this tab', $html);
        self::assertStringContainsString('This run has 5 files in All.', strip_tags($html));
        self::assertStringContainsString('data-tab="failed"', $html);
        self::assertStringNotContainsString('No files matched this task', $html);
    }

    /**
     * A task whose rows are folders names them in its empty tabs and its pager as its progress line
     * and Run for Real buttons do, and a title task names its own unit, so no page of one run says
     * files or titles where its count says folders or title folders.
     */
    public function testTheTabsAndThePagerNameTheTasksOwnRows(): void
    {
        $folders = $this->render(
            $this->createJob(scopeFileCount: 5, total: 5, evaluated: 5),
            ['result_profile' => 'mutation', 'result_words' => ['row' => 'folder', 'rows' => 'folders']],
            paging: ['page' => 1, 'page_size' => 25, 'total' => 5, 'total_pages' => 1],
            tabCounts: ['all' => 5, 'changed' => 0, 'unchanged' => 5, 'skipped' => 0, 'failed' => 0],
            tab: TaskMonitorTab::Failed,
        );
        self::assertStringContainsString('No folders in this tab', $folders);
        self::assertStringContainsString('This run has 5 folders in All.', strip_tags($folders));
        self::assertStringContainsString('Folders Per Page', $folders);
        self::assertStringNotContainsString('Files Per Page', $folders);

        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 42, 'task_key' => 'x', 'status' => 'completed', 'report_unit' => 'title']));
        $titleFolders = $this->render(
            $job,
            ['result_profile' => 'mutation', 'result_words' => ['noun' => 'title folder', 'nouns' => 'title folders']],
            paging: ['page' => 1, 'page_size' => 25, 'total' => 2, 'total_pages' => 1],
            extra: ['units' => [['id' => 5, 'group_label' => 'Show A', 'state' => 3, 'counts_json' => '{"unchanged":1}', 'seq' => 1]]],
        );
        self::assertStringContainsString('Title Folders Per Page', $titleFolders);
    }

    /** A run whose no-ops were cleared says so where they would be listed, and nowhere else. */
    public function testAClearedRunNamesTheClearedFilesOnTheirTabs(): void
    {
        $job = $this->createJob(scopeFileCount: 5, total: 5, evaluated: 4, changed: 1, skipped: 1);
        $counts = ['all' => 5, 'changed' => 1, 'unchanged' => 3, 'skipped' => 1, 'failed' => 0];
        $note = 'The list of skipped and unchanged files was cleared 30 days after this task finished. The files themselves were not touched.';

        // A Finder's related files are kept in the unchanged state, so the prune clears them too.
        foreach ([TaskMonitorTab::All, TaskMonitorTab::Unchanged, TaskMonitorTab::Related, TaskMonitorTab::Skipped] as $tab) {
            $html = $this->render($job, tabCounts: $counts, tab: $tab, noopsClearedDays: 30);
            self::assertStringContainsString($note, $html, $tab->value);
            self::assertStringContainsString('Skipped and unchanged files cleared', $html, 'An empty page says it as its empty state.');
            self::assertStringNotContainsString('No files', $html);
        }
        $listed = $this->render($job, files: [['id' => 1, 'media_file_id' => 7, 'status' => 'evaluated', 'file_path' => '/m/a.mkv', 'filename' => 'a.mkv']], tabCounts: $counts, noopsClearedDays: 30);
        self::assertMatchesRegularExpression(
            '~id="tm-rows"[^>]*>\s*<div class="callout callout--sm tm-cleared-note" id="task-monitor-noops-cleared"~',
            $listed,
            'A page with rows says it as the first item of the list, so it scrolls away with the rows.',
        );
        self::assertStringContainsString(NoBreakText::html($note), $listed);
        self::assertStringNotContainsString('task-monitor-noops-cleared', $this->render($job, tabCounts: $counts, tab: TaskMonitorTab::Changed, noopsClearedDays: 30));
        self::assertStringNotContainsString('task-monitor-noops-cleared', $this->render($job, tabCounts: $counts));
        self::assertStringContainsString('cleared 1 day after', $this->render($job, tabCounts: $counts, noopsClearedDays: 1));
    }

    /**
     * A run with failures gets the failures box out of band, its causes most common first
     * with the folder they share, and Retry all for exactly the failed files. A run with
     * none sends the box hidden, so a retry that fixed everything clears it.
     */
    public function testTheFailuresBoxGroupsTheRunsFailuresByCause(): void
    {
        $html = $this->render(
            $this->createJob(scopeFileCount: 5, total: 5, evaluated: 2, failed: 3),
            tabCounts: ['all' => 5, 'changed' => 0, 'unchanged' => 2, 'skipped' => 0, 'failed' => 3],
            failureGroups: [
                ['reason' => 'Permission denied', 'count' => 2, 'folder' => '/tv/Show/Season 01'],
                ['reason' => 'Failed', 'count' => 1, 'folder' => ''],
            ],
        );

        self::assertStringContainsString('id="tm-failures" hx-swap-oob="true">', $html);
        self::assertStringContainsString('3 files failed', $html);
        self::assertStringContainsString('hx-vals=\'{"failed":"1"}\'', $html);
        self::assertStringContainsString('Retry Failed 3', $html);
        self::assertMatchesRegularExpression('~Permission denied</span>\s*<span class="tm-failure-count" data-tooltip="Show the failed files">2 files</span>\s*<span class="tm-failure-folder" title="/tv/Show/Season 01" data-title-value>~', $html);

        $clean = $this->render(
            $this->createJob(scopeFileCount: 5, total: 5, evaluated: 5),
            tabCounts: ['all' => 5, 'changed' => 0, 'unchanged' => 5, 'skipped' => 0, 'failed' => 0],
        );
        self::assertStringContainsString('id="tm-failures" hx-swap-oob="true" hidden>', $clean);
    }

    /**
     * A run that reached no file because every one was busy reads Nothing done in the warning
     * tone and retries its deferred files. A run that also processed files stays Completed.
     */
    public function testARunThatDeferredEveryFileSaysNothingDoneAndRetriesThem(): void
    {
        $html = $this->render($this->createJob(scopeFileCount: 3, total: 3, skipped: 3, deferred: 3));

        self::assertMatchesRegularExpression('~<span class="tm-progress-status tm-status--completed-with-errors"[^>]*>Nothing done</span>~', $html);
        self::assertStringContainsString('data-nothing-done="1"', $html);
        self::assertStringContainsString('hx-vals=\'{"deferred":"1"}\'', $html);
        self::assertStringContainsString('Retry Deferred 3', $html);

        $partial = $this->render($this->createJob(scopeFileCount: 5, total: 5, evaluated: 3, skipped: 2, deferred: 2));
        self::assertMatchesRegularExpression('~<span class="tm-progress-status tm-status--completed"[^>]*>Completed</span>~', $partial);
        self::assertStringContainsString('data-nothing-done="0"', $partial);
        self::assertStringContainsString('Retry Deferred 2', $partial);

        self::assertStringNotContainsString('"deferred":"1"', $this->render($this->createJob(scopeFileCount: 5, total: 5, evaluated: 5)));
    }

    /** Both footer retries are refused for a task that writes files while access is read only. */
    public function testTheFooterRetriesAreRefusedWhileAccessIsReadOnly(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('libraryReadOnly', true);
        $job = $this->createJob(scopeFileCount: 4, total: 4, evaluated: 1, skipped: 2, failed: 1, status: 'completed_with_errors', deferred: 2);
        $html = $renderer->render('partials/task-monitor-files.php', [
            'jobId' => $job->id,
            'job' => $job,
            'files' => [],
            'paging' => ['page' => 1, 'page_size' => 100, 'total' => 0, 'total_pages' => 1],
            'tabCounts' => ['failed' => 1],
            'failureGroups' => [],
            'tab' => TaskMonitorTab::All,
            'definition' => ['result_profile' => 'mutation', 'writes_files' => true],
            'csrfToken' => 'test-csrf',
            'startedAtIso' => '',
        ]);

        self::assertSame(2, preg_match_all('~<button\b[^>]*disabled data-tooltip="Library Access is read only"[^>]*hx-post="/ui/tasks/42/retry"~', $html));
    }

    /** A cause reads without its log level, time and component tags, as the Task dashboard's rows do. */
    public function testTheFailuresBoxCleansEachCause(): void
    {
        $html = $this->render(
            $this->createJob(scopeFileCount: 3, total: 3, evaluated: 0, failed: 3),
            tabCounts: ['all' => 3, 'changed' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 3],
            failureGroups: [
                ['reason' => '[ERROR] 2026-10-16 19:40:50.059 +00:00 [MkvToolNix] Command timed out after 10s', 'count' => 2, 'folder' => ''],
                ['reason' => '[ERROR]', 'count' => 1, 'folder' => ''],
            ],
        );

        self::assertStringContainsString('<span class="tm-failure-reason" title="Command timed out after 10s" data-title-value>Command timed out after 10s</span>', $html);
        self::assertStringContainsString('<span class="tm-failure-reason" title="Failed" data-title-value>Failed</span>', $html);
        self::assertStringNotContainsString('[MkvToolNix]', $html);
    }

    public function testFileResultsUseTheUniversalPagerContract(): void
    {
        $html = $this->render(
            $this->createJob(scopeFileCount: 1, total: 1, evaluated: 1),
            ['result_profile' => 'mutation'],
            [[
                'media_file_id' => 7,
                'file_path' => '/media/example.mkv',
                'filename' => 'example.mkv',
                'result_status' => 'success',
            ]],
            ['page' => 1, 'page_size' => 25, 'total' => 1, 'total_pages' => 1],
        );

        self::assertSame(1, $this->countNodes($html, '//*[@id="task-monitor-footer"][@hx-swap-oob="true"]//nav[@id="tmr-pagination"][contains(@class, "app-pagination--inline")]'), 'the pager rides the out-of-band footer');
        self::assertSame(0, $this->countNodes($html, '//*[@id="tm-rows"]//nav'));
        self::assertStringNotContainsString('1–1 of 1 file', $html, 'the tabs carry the counts, so the footer pager has no summary');
        self::assertStringContainsString('Files Per Page', $html);
        self::assertStringContainsString('aria-label="Page 1 of 1"', $html);
        self::assertStringNotContainsString('onclick', $html);
    }

    /** The queued row of the file in flight reads Processing while the run is unfinished. */
    public function testTheRunsFileInFlightReadsProcessing(): void
    {
        $files = [
            ['media_file_id' => 7, 'file_path' => '/media/a.mkv', 'filename' => 'a.mkv', 'result_status' => 'queued'],
            ['media_file_id' => 8, 'file_path' => '/media/b.mkv', 'filename' => 'b.mkv', 'result_status' => 'queued'],
        ];
        $paging = ['page' => 1, 'page_size' => 25, 'total' => 2, 'total_pages' => 1];

        $running = $this->render($this->createJob(scopeFileCount: 2, total: 2, status: 'running', currentMediaFileId: 7), ['result_profile' => 'inspection'], $files, $paging);
        $finished = $this->render($this->createJob(scopeFileCount: 2, total: 2, currentMediaFileId: 7), ['result_profile' => 'inspection'], $files, $paging);

        self::assertSame(1, $this->countNodes($running, '//*[@id="tmr-row-7"][contains(@class, "tmr-processing")]'));
        self::assertSame(1, $this->countNodes($running, '//*[@id="tmr-row-8"][contains(@class, "tmr-queued")]'));
        self::assertSame(1, $this->countNodes($finished, '//*[@id="tmr-row-7"][contains(@class, "tmr-queued")]'));
    }

    /**
     * A running run's pull that carries the Stages card sends it out of band with the run's
     * latest line, so the card keeps up while push is down, and a pull without it sends none.
     */
    public function testARunningPullWithTheStagesCardSendsItWithTheLatestLine(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 41, 'task_key' => 'x', 'status' => 'running', 'latest_log_line' => 'Processing file 1162/1920']));

        $with = $this->render($job, extra: ['sideStages' => StageSnapshot::empty()]);
        $without = $this->render($job);

        self::assertSame(1, $this->countNodes($with, '//section[@id="tm-side-stages"][@hx-swap-oob="true"]'));
        self::assertStringContainsString('Processing file 1162/1920', $with);
        self::assertSame(0, $this->countNodes($without, '//*[@id="tm-side-stages"]'));
    }

    /**
     * A finished dry run that has not run for real draws a check box in place of the status icon of
     * each row it would change, checked unless a person left the file out, and none on a row it
     * left unchanged or failed on. One line above the rows says a file left out is found again by
     * the next run and links Settings → Scanning, where Exclude Path Patterns keeps it out of every run.
     */
    public function testADryRunsWouldChangeRowsCarryCheckBoxesAndOneLineAboutExclusions(): void
    {
        $files = [
            ['seq' => 1, 'state' => 2, 'media_file_id' => 7, 'file_path' => '/media/a.mkv', 'filename' => 'a.mkv', 'result_status' => 'evaluated', 'effect' => 'would_change'],
            ['seq' => 2, 'state' => 2, 'media_file_id' => 8, 'file_path' => '/media/b.mkv', 'filename' => 'b.mkv', 'result_status' => 'evaluated', 'effect' => 'would_change'],
            ['seq' => 3, 'state' => 3, 'media_file_id' => 9, 'file_path' => '/media/c.mkv', 'filename' => 'c.mkv', 'result_status' => 'evaluated'],
            ['seq' => 4, 'state' => 5, 'media_file_id' => 10, 'file_path' => '/media/d.mkv', 'filename' => 'd.mkv', 'result_status' => 'failed'],
        ];
        $paging = ['page' => 1, 'page_size' => 25, 'total' => 4, 'total_pages' => 1];
        $choice = \App\Web\Presenters\FoundFilesChoice::of(42, ['files' => [2], 'units' => []]);

        $html = $this->render($this->createJob(scopeFileCount: 4, total: 4), files: $files, paging: $paging, extra: ['foundChoice' => $choice]);

        self::assertSame(2, $this->countNodes($html, '//input[@type="checkbox"][@hx-post="/ui/tasks/42/found-files"]'));
        self::assertSame(1, $this->countNodes($html, '//*[@id="tmr-row-7"]//input[@type="checkbox"][@checked][@hx-vals=\'{"row":"1"}\'][@aria-label="Run for Real on a.mkv"]'));
        self::assertSame(1, $this->countNodes($html, '//*[@id="tmr-row-8"]//input[@type="checkbox"][not(@checked)][@hx-vals=\'{"row":"2"}\']'));
        self::assertSame(0, $this->countNodes($html, '//*[@id="tmr-row-9" or @id="tmr-row-10"]//input[@type="checkbox"]'));
        self::assertSame(1, $this->countNodes($html, '//*[@id="task-monitor-found-note"]'));
        self::assertStringContainsString('A file you uncheck here is found again by the next run, while <span class="option-name">Exclude Path Patterns</span> on', $html);
        self::assertSame(1, $this->countNodes($html, '//*[@id="task-monitor-found-note"]//a[@href="/settings/scanning?setting=library.exclude.ignore_patterns"]'));

        $after = $this->render($this->createJob(scopeFileCount: 4, total: 4), files: $files, paging: $paging);
        self::assertSame(0, $this->countNodes($after, '//input[@type="checkbox"][@hx-post]'));
        self::assertSame(0, $this->countNodes($after, '//*[@id="task-monitor-found-note"]'));
    }

    /**
     * In a run that reports by title, a title that holds a file the dry run would change carries the
     * check box, which leaves out the whole title, and a title it would not change carries none.
     */
    public function testATitleRunChoosesWholeTitles(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 42, 'task_key' => 'x', 'status' => 'completed', 'report_unit' => 'title', 'options_json' => '{"dry_run":true}']));
        $units = [
            ['id' => 5, 'group_label' => 'Show A', 'state' => 2, 'counts_json' => '{"changed":1,"unchanged":3}', 'seq' => 1],
            ['id' => 6, 'group_label' => 'Show B', 'state' => 3, 'counts_json' => '{"unchanged":2}', 'seq' => 2],
        ];
        $html = $this->render($job, files: [], paging: ['page' => 1, 'page_size' => 25, 'total' => 2, 'total_pages' => 1], extra: [
            'units' => $units,
            'foundChoice' => \App\Web\Presenters\FoundFilesChoice::of(42, ['files' => [], 'units' => []]),
        ]);

        self::assertSame(1, $this->countNodes($html, '//*[@id="tmr-unit-5"]//input[@type="checkbox"][@checked][@hx-vals=\'{"unit":"5"}\']'));
        self::assertSame(0, $this->countNodes($html, '//*[@id="tmr-unit-6"]//input[@type="checkbox"]'));
    }

    private function countNodes(string $html, string $expression): int
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<!doctype html><html><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $nodes = (new \DOMXPath($document))->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    /**
     * The page buttons name a registered action rather than an inline handler, which the
     * page's script policy refuses. A later page carries the page it opens.
     */
    public function testPageButtonsNameTheGoToPageAction(): void
    {
        $html = $this->render(
            $this->createJob(scopeFileCount: 60, total: 60, evaluated: 60),
            ['result_profile' => 'mutation'],
            [[
                'media_file_id' => 7,
                'file_path' => '/media/example.mkv',
                'filename' => 'example.mkv',
                'result_status' => 'success',
            ]],
            ['page' => 1, 'page_size' => 25, 'total' => 60, 'total_pages' => 3],
        );

        self::assertStringContainsString('data-action="task-monitor.go-to-page" data-page="2"', $html);
        self::assertStringContainsString('data-action="task-monitor.go-to-page" data-page="3"', $html);
    }

    /** Each series' line stands above its first file, with the names a dry run would give in place. */
    public function testARenameToAnEpisodeOrderDrawsItsSeriesAboveTheirFiles(): void
    {
        $row = static fn(string $path): array => ['id' => 1, 'file_path' => $path, 'filename' => basename($path), 'effect' => 'would_change', 'status' => 'completed', 'details_json' => '{}'];
        $html = $this->render(
            $this->createJob(scopeFileCount: 3, total: 3, evaluated: 3),
            files: [$row('/tv/Andor/S01E01.mkv'), $row('/tv/Andor/S01E02.mkv'), $row('/tv/Firefly <b>/S01E01.mkv')],
            extra: [
                'seriesGroups' => [
                    new SeriesRenameGroup('/tv/Andor', 'Andor', '24 files to TMDB Aired', 'changed'),
                    new SeriesRenameGroup('/tv/Firefly <b>', 'Firefly <b>', 'Skipped', 'skipped', '3 files have no match yet.', 7),
                ],
                'renumbered' => RenumberedNote::fromGroup('Plex', ['episodes' => 3, 'dry_run' => true, 'asked' => true]),
                'undoCount' => 2,
                'undoDetail' => 'Files return to their previous season folders.',
            ],
        );

        self::assertSame(2, substr_count($html, 'tmr-series '));
        self::assertLessThan(strpos($html, 'S01E01.mkv'), strpos($html, '24 files to TMDB Aired'));
        self::assertGreaterThan(strpos($html, 'S01E02.mkv'), strpos($html, '3 files have no match yet.'));
        self::assertStringContainsString('hx-get="/partials/title/7/episode-compare"', $html);
        self::assertStringNotContainsString('Firefly <b>', $html);
        self::assertMatchesRegularExpression('~id="tm-side-renumbered" hx-swap-oob="true">\s*<h3[^>]*>In Plex</h3>~', $html);
        self::assertStringContainsString('data-confirm-detail="Files return to their previous season folders."', $html);
        self::assertStringContainsString('<div id="tm-side-renumbered" hidden hx-swap-oob="true">', $this->render($this->createJob(scopeFileCount: 1, total: 1)));
    }

    /**
     * @param array<string, mixed> $definition
     * @param list<array<string, mixed>> $files
     * @param array{page: int, page_size: int, total: int, total_pages: int}|null $paging
     * @param array<string, int> $tabCounts
     * @param list<array{reason: string, count: int, folder: string}> $failureGroups
     * @param array<string, mixed> $extra
     */
    private function render(
        TaskJob $job,
        array $definition = ['result_profile' => 'mutation'],
        array $files = [],
        ?array $paging = null,
        array $tabCounts = [],
        TaskMonitorTab $tab = TaskMonitorTab::All,
        array $failureGroups = [],
        int $noopsClearedDays = 0,
        bool $showIllustrations = true,
        array $extra = [],
    ): string {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('showIllustrations', $showIllustrations);

        return $renderer->render('partials/task-monitor-files.php', [
            'jobId' => $job->id,
            'job' => $job,
            'files' => $files,
            'paging' => $paging ?? ['page' => 1, 'page_size' => 100, 'total' => 0, 'total_pages' => 1],
            'tabCounts' => $tabCounts,
            'failureGroups' => $failureGroups,
            'tab' => $tab,
            'definition' => $definition,
            'csrfToken' => 'test-csrf',
            'startedAtIso' => '',
            'noopsClearedDays' => $noopsClearedDays,
            ...$extra,
        ]);
    }

    private function createJob(
        int $scopeFileCount,
        int $total,
        int $evaluated = 0,
        int $changed = 0,
        int $skipped = 0,
        int $failed = 0,
        string $status = 'completed',
        ?int $currentMediaFileId = null,
        int $deferred = 0,
    ): TaskJob {
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => 42,
            'task_key' => 'convert-mp4',
            'status' => $status,
            'current_media_file_id' => $currentMediaFileId,
            'percent' => 100,
            'target_paths_json' => '["/media"]',
            'trigger_source' => 'manual',
            'scope_file_count' => $scopeFileCount,
            'result_total' => $total,
            'result_evaluated' => $evaluated,
            'result_changed' => $changed,
            'result_skipped' => $skipped,
            'result_failed' => $failed,
            'result_deferred' => $deferred,
            'queued_at' => '2026-07-16 12:00:00',
            'created_at' => '2026-07-16 12:00:00',
            'updated_at' => '2026-07-16 12:01:00',
        ]));
    }
}
