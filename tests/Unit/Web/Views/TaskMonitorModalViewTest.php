<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Progress\StageSnapshot;
use App\MediaServer\MetadataLocks\LockedCounts;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Jobs\TaskJob;
use App\Web\Help\HelpTopics;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** Pins the task monitor's transition from a running finder to its result set. */
final class TaskMonitorModalViewTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testFileRefreshesReplaceThePreviousRequest(): void
    {
        $xpath = $this->xpath($this->render('running'));
        $nodes = $xpath->query('//*[@id="task-monitor-inner"]');
        self::assertNotFalse($nodes);
        $inner = $nodes->item(0);

        self::assertInstanceOf(DOMElement::class, $inner);
        self::assertSame('this:replace', $inner->getAttribute('hx-sync'));
        self::assertSame('hx-sync', $inner->getAttribute('hx-disinherit'));
    }

    public function testRunningFinderCarriesAHiddenResultsLink(): void
    {
        $link = $this->resultsLink('running');

        self::assertSame('/media?task_result_job_id=42', $link->getAttribute('href'));
        self::assertFalse($link->hasAttribute('target'));
        self::assertTrue($link->hasAttribute('hidden'));
        self::assertSame('View Results', trim($link->textContent));
    }

    public function testCompletedFinderShowsTheResultsLink(): void
    {
        $link = $this->resultsLink('completed');

        self::assertFalse($link->hasAttribute('hidden'));
    }

    /** The results link follows the Finder profile, so a Check task keeps it and a mutation has none. */
    public function testTheResultsLinkFollowsTheFinderProfile(): void
    {
        $check = $this->render('completed', false, ['label' => 'Check Video Integrity', 'category' => 'check', 'result_profile' => 'finder']);
        $mutation = $this->render('completed', false, ['label' => 'Remux', 'category' => 'convert', 'result_profile' => 'mutation']);

        self::assertStringContainsString('id="task-monitor-results-link"', $check);
        self::assertStringNotContainsString('id="task-monitor-results-link"', $mutation);
    }

    public function testFinishedRunKeepsTheStagedNoticeAndMovesItsLinkToTheFooter(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $render = fn(string $status): string => $renderer->render('partials/task-monitor-progress.php', [
            'jobId' => 42,
            'job' => $this->job($status),
            'tabCounts' => ['staged' => 2],
        ]);
        $finished = $render('completed');

        self::assertStringContainsString('2&nbsp;files are ready in Staged Files.', strip_tags($finished));
        self::assertStringNotContainsString('href="/staged?job=42"', $finished);
        $footer = $renderer->render('partials/task-monitor-footer.php', [
            'jobId' => 42,
            'job' => $this->job('completed'),
            'tabCounts' => ['staged' => 2],
        ]);
        self::assertStringContainsString('href="/staged?job=42"', $footer);
        self::assertLessThan(strpos($finished, 'class="progress tm-bar"'), strpos($finished, 'class="callout callout--sm tm-staged-complete"'));
        self::assertStringNotContainsString('tm-staged-complete', $render('running'));
    }

    /** The counters read the tab counts while the job's own columns lag, and a file in flight is not done. */
    public function testTheCountersReadTheTabCountsWhileTheJobLags(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-monitor-progress.php', [
            'jobId' => 42,
            'job' => $this->job('running'),
            'tabCounts' => ['all' => 10, 'changed' => 3, 'unchanged' => 2, 'staged' => 1, 'skipped' => 1, 'failed' => 1],
        ]);

        self::assertStringContainsString('aria-label="8 of 10 files done"', $html);
    }

    /**
     * A running run that counts files marks its count beside the percent, so app/task-monitor writes
     * it again from each push of the run. One that has not counted yet has the count hidden until
     * its first push, and one that counts seasons or titles, which a push does not count, has no mark.
     */
    public function testARunningRunMarksItsCountForThePushes(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $running = $renderer->render('partials/task-monitor-progress.php', ['jobId' => 42, 'job' => $this->job('running'), 'tabCounts' => ['all' => 10, 'changed' => 3]]);
        $queued = $renderer->render('partials/task-monitor-progress.php', ['jobId' => 42, 'job' => $this->job('queued'), 'tabCounts' => []]);
        $bySeason = $renderer->render('partials/task-monitor-progress.php', ['jobId' => 42, 'job' => $this->job('running', reportUnit: 'season'), 'tabCounts' => ['all' => 10, 'changed' => 3]]);
        $finished = $renderer->render('partials/task-monitor-progress.php', ['jobId' => 42, 'job' => $this->job('completed'), 'tabCounts' => ['all' => 10, 'changed' => 3]]);

        self::assertStringContainsString('<span class="tm-progress-counts" data-live-counts data-noun-one="file" data-noun-many="files">', $running);
        self::assertStringContainsString('<strong data-live-done>3</strong> of <strong data-live-whole>10</strong> <span data-live-noun>files</span>', $running);
        self::assertStringContainsString('<span class="tm-progress-counts" data-live-counts data-noun-one="file" data-noun-many="files" hidden>', $queued);
        self::assertStringNotContainsString('data-live-counts', $bySeason);
        self::assertStringNotContainsString('data-live-counts', $finished);
        self::assertStringContainsString('<strong>3</strong> of <strong>10</strong> files', $finished);
    }

    /**
     * A deferred file is settled for this run, as the bar's segment and the finished run's count
     * say, so a working run whose files were all deferred so far does not read "0 of" its total.
     */
    public function testADeferredFileCountsAsDoneWhileTheRunWorks(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-monitor-progress.php', [
            'jobId' => 42,
            'job' => $this->job('running'),
            'tabCounts' => ['all' => 10, 'unchanged' => 2, 'deferred' => 5],
        ]);

        self::assertStringContainsString('aria-label="7 of 10 files done"', $html);
    }

    /**
     * A canceled run lists the files it never reached as skipped, but did nothing with them, so the
     * header counts only the files it reached and names the rest, rather than "20,000 of 20,000".
     */
    public function testACanceledRunCountsOnlyTheFilesItReached(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-monitor-progress.php', [
            'jobId' => 42,
            'job' => $this->job('canceled'),
            'tabCounts' => ['all' => 20000, 'changed' => 6000, 'unchanged' => 400, 'skipped' => 13600],
            'notReached' => 13400,
        ]);

        self::assertStringContainsString('aria-label="6,600 of 20,000 files done"', $html);
        self::assertStringContainsString('<strong>6,600</strong> of <strong>20,000</strong> files', $html);
        self::assertStringContainsString('13,400 files were not reached before the run was canceled', $html);
        // The Skipped segment holds the 200 files the run skipped, and the unreached ones stay unfilled.
        self::assertStringContainsString('tm-outcome--skipped" style="width: 1%"', $html);
    }

    /**
     * The file a canceled run was working on is neither done nor unreached, so the header leaves it
     * out of the files done and names it apart, and a run canceled between two files names none.
     */
    public function testACanceledRunNamesTheFileItWasWorkingOnApart(): void
    {
        $render = fn(int $working): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-monitor-progress.php', [
            'jobId' => 42,
            'job' => $this->job('canceled'),
            'tabCounts' => ['all' => 9 + $working, 'changed' => 3, 'skipped' => 6 + $working],
            'notReached' => 6,
            'canceledWhileWorking' => $working,
        ]);

        $html = $render(1);
        self::assertStringContainsString('aria-label="3 of 10 files done"', $html);
        self::assertStringContainsString('6 files were not reached before the run was canceled', $html);
        self::assertStringContainsString('1 file was canceled while the run was working on it', $html);
        self::assertStringNotContainsString('tm-outcome--skipped', $html, 'no skipped file is left to fill the bar');
        self::assertStringContainsString('2 files were canceled while the run was working on them', $render(2));
        self::assertStringNotContainsString('while the run was working', $render(0));
    }

    /**
     * A file the run checked whose reason says the task could not do its work counts as evaluated in
     * the job's own counts and lists under Blocked, which holds skipped files too, so the band counts
     * each file once, as a canceled Find Abnormal Episode Size run over files with no size read
     * "5,000 of 5,000 files" with 35 not reached.
     */
    public function testACanceledRunCountsABlockedFileItCheckedOnce(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-monitor-progress.php', [
            'jobId' => 42,
            'job' => $this->job('canceled', counts: ['result_total' => 5000, 'result_evaluated' => 4800]),
            'tabCounts' => ['all' => 5000, 'blocked' => 4965, 'skipped' => 35],
            'notReached' => 35,
        ]);

        self::assertStringContainsString('<strong>4,965</strong> of <strong>5,000</strong> files', $html);
        self::assertStringContainsString('35 files were not reached before the run was canceled', $html);
    }

    /** The same holds while the run works, so the count never runs ahead of the files the run finished. */
    public function testARunningRunCountsABlockedFileItCheckedOnce(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-monitor-progress.php', [
            'jobId' => 42,
            'job' => $this->job('running', counts: ['result_total' => 100, 'result_evaluated' => 30, 'result_skipped' => 5]),
            'tabCounts' => ['all' => 100, 'unchanged' => 10, 'blocked' => 25],
        ]);

        self::assertStringContainsString('aria-label="35 of 100 files done"', $html);
    }

    /** A finder's related files are files the run finished, so a running run counts them as done. */
    public function testARunningFinderCountsItsRelatedFilesAsDone(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-monitor-progress.php', [
            'jobId' => 42,
            'job' => $this->job('running', counts: ['result_total' => 100]),
            'definition' => ['result_profile' => 'finder'],
            'tabCounts' => ['all' => 100, 'changed' => 2, 'related' => 8, 'unchanged' => 20],
        ]);

        self::assertStringContainsString('aria-label="30 of 100 files done"', $html);
    }

    public function testSystemTasksUseTheNarrowMonitorWidth(): void
    {
        $html = $this->render('completed', false, ['label' => 'Scan library', 'scope' => 'system']);
        self::assertStringContainsString('modal-size--standard', $html);
        self::assertStringContainsString('modal-size--wide', $this->render('completed'));
    }

    public function testRealLaunchIsOfferedWhileTheDryRunWaitsOrWorksAndOnceItCompletes(): void
    {
        $completed = $this->render('completed', true);
        self::assertStringContainsString('hx-post="/ui/tasks/42/run-for-real"', $completed);
        self::assertStringContainsString('data-hx-after-request="task-monitor.ran-for-real"', $completed);
        self::assertStringContainsString('Dry run finished', $completed);
        self::assertStringContainsString('ran on and checks it all again, so files can change', $completed);
        self::assertStringContainsString('Dry run in progress', $this->render('running', true));
        self::assertStringContainsString('Dry run failed', $this->render('failed', true));
        self::assertStringContainsString('Dry run canceled', $this->render('canceled', true));
        foreach (['running', 'queued'] as $status) {
            self::assertStringContainsString('/run-for-real', $this->render($status, true));
        }
        foreach (['cancel_requested', 'failed', 'canceled'] as $status) {
            self::assertStringNotContainsString('/run-for-real', $this->render($status, true));
        }
        self::assertStringNotContainsString('/run-for-real', $this->render('completed'));
        self::assertStringContainsString('/run-for-real', $this->render('completed_with_errors', true));
    }

    /** A queued watch scan the running scan takes in says so where a queued run waits for a worker. */
    public function testAQueuedWatchScanTheRunningScanTakesInSaysSo(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/task-monitor-modal.php', [
            'jobId' => 42,
            'job' => $this->job('queued'),
            'definition' => ['label' => 'Library Scan'],
            'intakeLine' => '3 folders changed during the running scan',
            'intakeJobId' => 41,
        ]);

        self::assertStringContainsString('<strong>Queued</strong> 3&nbsp;folders changed during the running scan. Task&nbsp;#41 walks them before it finishes, and this run then ends.', $html);
        self::assertStringNotContainsString('<strong>Queued</strong> 3&nbsp;folders', $this->render('queued'));
    }

    public function testMonitorOffersTheOverallLogAndCompletedDuration(): void
    {
        $html = $this->render('completed');
        $xpath = $this->xpath($html);
        $log = $xpath->query('//*[@id="task-monitor-footer"]//button[@hx-get="/partials/task-log/42"]');
        self::assertNotFalse($log);
        self::assertSame(1, $log->length);
        $button = $log->item(0);
        self::assertInstanceOf(DOMElement::class, $button);
        self::assertSame('View Log', $button->getAttribute('aria-label'));
        self::assertStringContainsString('Total time', $html);
        self::assertStringContainsString('5m 4s', $html);
    }

    public function testTheFooterOwnsStatusTimeAndActionsOutsideRunInfo(): void
    {
        $xpath = $this->xpath($this->render('running'));
        foreach (['task-monitor-progress-status', 'tm-run-duration', 'task-monitor-cancel-btn'] as $id) {
            $nodes = $xpath->query('//*[@id="task-monitor-footer"]//*[@id="' . $id . '"]');
            self::assertNotFalse($nodes);
            self::assertSame(1, $nodes->length);
            $all = $xpath->query('//*[@id="' . $id . '"]');
            self::assertNotFalse($all);
            self::assertSame(1, $all->length);
        }
        $close = $xpath->query('//*[@id="task-monitor-footer"]//button[@data-action="task-monitor.close"]');
        self::assertNotFalse($close);
        self::assertSame(0, $close->length);
        $headerClose = $xpath->query('//*[contains(@class,"modal-header__actions")]//button[@data-action="task-monitor.close"]');
        self::assertNotFalse($headerClose);
        self::assertSame(1, $headerClose->length);
        $headerLog = $xpath->query('//*[contains(@class,"modal-header__actions")]//button[@hx-get]');
        self::assertNotFalse($headerLog);
        self::assertSame(0, $headerLog->length);
    }

    /** The task ID is text in the header with a copy button beside it. */
    public function testTheTaskIdCarriesACopyButton(): void
    {
        $xpath = $this->xpath($this->render('completed'));
        $id = $xpath->query('//*[contains(@class,"modal-header__main")]/span[@class="task-monitor-job-id"]/following-sibling::*[1]');
        self::assertNotFalse($id);
        $copy = $id->item(0);
        self::assertInstanceOf(DOMElement::class, $copy);
        self::assertSame('clipboard.copy', $copy->getAttribute('data-action'));
        self::assertSame('42', $copy->getAttribute('data-copy-text'));
        self::assertSame('Copy task ID', $copy->getAttribute('aria-label'));
    }

    /** The paths past the first few continue the Scope card's list, under the card's heading. */
    public function testScopePathsPastTheFirstFewExtendTheScopeCard(): void
    {
        $paths = array_map(static fn(int $i): string => '/media/tv/Show ' . $i, range(1, 8));
        $xpath = $this->xpath($this->render('completed', paths: $paths));
        $section = $xpath->query('//section[h3[normalize-space()="Scope"]]');
        self::assertNotFalse($section);
        self::assertSame(1, $section->length);
        $scope = $section->item(0);
        self::assertInstanceOf(DOMElement::class, $scope);
        self::assertSame(0, $this->nodes($xpath, './/details', $scope));
        $more = $this->first($xpath, './/*[@id="tm-side-scope-more"]', $scope);
        self::assertInstanceOf(DOMElement::class, $more);
        self::assertTrue($more->hasAttribute('hidden'));
        $toggle = $this->first($xpath, './/button[@data-action="task-monitor.toggle-scope"]', $scope);
        self::assertInstanceOf(DOMElement::class, $toggle);
        self::assertSame('tm-side-scope-more', $toggle->getAttribute('aria-controls'));
        self::assertSame('false', $toggle->getAttribute('aria-expanded'));
        self::assertSame($toggle->getAttribute('data-show-label'), trim($toggle->textContent));
        self::assertSame('Show Fewer Paths', $toggle->getAttribute('data-hide-label'));
        self::assertSame($more, $this->first($xpath, 'preceding-sibling::*[1]', $toggle));
        self::assertSame(8, $this->nodes($xpath, './/*[contains(@class,"tm-side-path")]', $scope));
    }

    public function testFiltersComeBeforeTaskOptionsAndAdvancedValuesAreCollapsed(): void
    {
        $html = $this->render('completed', false, [
            'label' => 'Example',
            'options_schema' => [
                ['key' => 'task_mode', 'label' => 'Task mode', 'type' => 'select'],
                ['key' => 'advanced', 'label' => 'Advanced choice', 'type' => 'checkbox', 'folded' => true],
                ['key' => 'include_extensions', 'label' => 'Extensions', 'type' => 'tag-input', 'group' => 'master', 'section' => 'filters'],
            ],
            'default_options' => ['task_mode' => 'normal', 'advanced' => true, 'include_extensions' => ['mkv']],
        ]);

        self::assertLessThan(strpos($html, 'Task Options</bdi></h4>'), strpos($html, 'File Filters</bdi></h4>'));
        self::assertStringContainsString('<details class="tm-side-more">', $html);
        self::assertStringContainsString('Advanced choice', $html);
    }

    /** An option's tags wrap inside their badges, so a long value stays inside Run info. */
    public function testOptionTagsWrapInsideTheirBadges(): void
    {
        $html = $this->render('completed', false, [
            'label' => 'Example',
            'options_schema' => [
                ['key' => 'ignored_error_patterns', 'label' => 'Ignored FFmpeg Errors', 'type' => 'tag-input'],
            ],
            'default_options' => ['ignored_error_patterns' => ['quant_step_size larger than huff_lsbs']],
        ]);

        $tags = $this->xpath($html)->query('//*[contains(@class, "tm-side-tags")]/span[contains(@class, "badge--wrap")]');
        self::assertNotFalse($tags);
        self::assertSame(1, $tags->length);
    }

    /** A dry run is named in the header, so it shows with the Run info panel closed. */
    public function testADryRunIsBadgedInTheHeader(): void
    {
        $badge = $this->xpath($this->render('completed', true))->query('//*[contains(@class, "modal-header")]//*[contains(@class, "badge--info")]');
        self::assertNotFalse($badge);
        self::assertSame(1, $badge->length);
        $element = $badge->item(0);
        self::assertInstanceOf(DOMElement::class, $element);
        self::assertSame('Dry run', trim($element->textContent));

        self::assertStringNotContainsString('badge--info', $this->render('completed', false));
    }

    /** The dry run notice explains the outcome while its launch action stays in the footer. */
    public function testDryRunNoticeIsAnInfoCallout(): void
    {
        $xpath = $this->xpath($this->render('completed', true));
        $notices = $xpath->query('//*[contains(concat(" ", @class, " "), " tm-dry-run-notice ")]');
        self::assertNotFalse($notices);
        self::assertSame(1, $notices->length);
        $notice = $notices->item(0);
        self::assertInstanceOf(DOMElement::class, $notice);
        self::assertSame('callout callout--sm tm-dry-run-notice', $notice->getAttribute('class'));

        $children = $xpath->query('./*', $notice);
        self::assertNotFalse($children);
        $icon = $children->item(0);
        self::assertInstanceOf(DOMElement::class, $icon);
        self::assertSame('i', $icon->tagName);
        $body = $children->item(1);
        self::assertInstanceOf(DOMElement::class, $body);
        self::assertSame("Dry run finished. Files\u{00A0}stay unchanged. 0\u{00A0}files would change.", trim($body->textContent));
        self::assertSame(2, $children->length);
        $buttons = $xpath->query('//*[@id="task-monitor-footer"]//button[@hx-post="/ui/tasks/42/run-for-real"]');
        self::assertNotFalse($buttons);
        $button = $buttons->item(0);
        self::assertInstanceOf(DOMElement::class, $button);
        self::assertSame('btn btn--primary', $button->getAttribute('class'));

        self::assertStringNotContainsString('tm-dry-run-notice', $this->render('completed'));
    }

    /**
     * A task whose rows are folders, as Remove Empty Title Folders declares, counts and names them
     * as folders in the progress line and in the dry run's sentences, never as files.
     */
    public function testAFolderTaskCountsFoldersInTheProgressLineAndTheDryRunNotice(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 42,
            'task_key' => 'cc2632c1',
            'status' => 'completed',
            'percent' => 100,
            'result_would_change' => 3,
            'options_json' => '{"dry_run":true}',
            'started_at' => '2026-09-22 12:01:00',
            'finished_at' => '2026-09-22 12:06:04',
        ]));
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-monitor-progress.php', [
            'jobId' => 42,
            'job' => $job,
            'definition' => ['label' => 'Remove Empty Title Folders', 'category' => 'manage', 'result_profile' => 'mutation', 'result_words' => ['noun' => 'folder', 'nouns' => 'folders', 'row' => 'folder', 'rows' => 'folders']],
            'tabCounts' => ['all' => 3, 'changed' => 3],
        ]);
        $text = (string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($html))));

        self::assertStringContainsString('3 of 3 folders', $text);
        self::assertStringContainsString('aria-label="3 of 3 folders done"', $html);
        self::assertStringContainsString('Dry run finished. Folders stay unchanged. 3 folders would change.', $text);
        self::assertStringNotContainsString('file', strtolower($text));
    }

    /** File pulls refresh run facts while the stage stream owns an active checklist. */
    public function testAFinishedRunsFilePullRefreshesTheStagesAndRunCards(): void
    {
        $finished = $this->xpath($this->renderFiles('completed'));
        $running = $this->xpath($this->renderFiles('running'));

        $run = $finished->query('//section[@id="tm-side-run"][@hx-swap-oob="true"]');
        self::assertNotFalse($run);
        self::assertSame(1, $run->length);
        $card = $run->item(0);
        self::assertInstanceOf(DOMElement::class, $card);
        self::assertStringContainsString('Finished', $card->textContent);
        $stages = $finished->query('//section[@id="tm-side-stages"][@hx-swap-oob="true"]//*[@data-stage-key="reconcile"]');
        self::assertNotFalse($stages);
        self::assertSame(1, $stages->length);
        $runningCards = $running->query('//*[@id="tm-side-run"][@hx-swap-oob="true"]');
        self::assertNotFalse($runningCards);
        self::assertSame(1, $runningCards->length);
    }

    /** The Run card names the run this one retries and lists every retry of it, newest first, each opening its monitor. */
    public function testTheRunCardListsTheRetryOriginAndEveryRetry(): void
    {
        $card = $this->xpath($this->renderFiles('completed', retryOfJobId: 41, retryIds: [50, 45]))
            ->query('//section[@id="tm-side-run"]//dd/button[@data-action="task-monitor.open-task"]');
        self::assertNotFalse($card);

        $opened = [];
        foreach ($card as $button) {
            self::assertInstanceOf(DOMElement::class, $button);
            $opened[] = [$button->getAttribute('data-job-id'), trim($button->textContent)];
        }
        self::assertSame([['41', '#41'], ['50', '#50'], ['45', '#45']], $opened);

        $plain = $this->renderFiles('completed');
        self::assertStringNotContainsString('Retry of', $plain);
        self::assertStringNotContainsString('Retried as', $plain);
    }

    /**
     * The Run card lists the runs Run Again started from this one under "Ran again as" and the runs
     * Retry Failed or Retry Blocked started under "Retried as", the term of the newest run first.
     */
    public function testTheRunCardSaysRanAgainAsForARunRunAgainStarted(): void
    {
        self::assertSame(['Ran again as' => [50]], $this->runCardTerms([50], [50]));
        self::assertSame(['Retried as' => [50]], $this->runCardTerms([50], []));
        self::assertSame(['Retried as' => [52], 'Ran again as' => [50]], $this->runCardTerms([52, 50], [50]));
        self::assertSame(['Ran again as' => [52], 'Retried as' => [50, 45]], $this->runCardTerms([52, 50, 45], [52]));
    }

    /**
     * The terms of the Run card of a failed run with these retries, each with the runs it lists.
     *
     * @param list<int> $retryIds
     * @param list<int> $ranAgainIds
     * @return array<string, list<int>>
     */
    private function runCardTerms(array $retryIds, array $ranAgainIds): array
    {
        $xpath = $this->xpath($this->renderFiles('failed', retryIds: $retryIds, ranAgainIds: $ranAgainIds));
        $read = [];
        foreach ($xpath->query('//section[@id="tm-side-run"]//dt') ?: [] as $term) {
            self::assertInstanceOf(DOMElement::class, $term);
            $definition = $term->nextSibling;
            while ($definition !== null && !$definition instanceof DOMElement) {
                $definition = $definition->nextSibling;
            }
            $ids = [];
            foreach ($definition instanceof DOMElement ? $xpath->query('.//button', $definition) ?: [] : [] as $button) {
                self::assertInstanceOf(DOMElement::class, $button);
                $ids[] = (int) $button->getAttribute('data-job-id');
            }
            $read[trim($term->textContent)] = $ids;
        }

        return array_intersect_key($read, ['Ran again as' => 1, 'Retried as' => 1]);
    }

    /** The Run card names the dry run a real run carries out, and the button opens its monitor. */
    public function testTheRunCardNamesTheDryRunARealRunCarriesOut(): void
    {
        $xpath = $this->xpath($this->renderFiles('completed', realRunOfJobId: 38));
        $term = $xpath->query('//section[@id="tm-side-run"]//dt[normalize-space(.)="Real run of"]/following-sibling::dd[1]/button[@data-action="task-monitor.open-task"]');
        self::assertNotFalse($term);
        self::assertSame(1, $term->length);
        $button = $term->item(0);
        self::assertInstanceOf(DOMElement::class, $button);
        self::assertSame('38', $button->getAttribute('data-job-id'));
        self::assertSame('#38', trim($button->textContent));

        self::assertStringNotContainsString('Real run of', $this->renderFiles('completed'));
    }

    /** A real run that also retries a run names both on the Run card, each opening its own run. */
    public function testTheRunCardNamesBothARetriedRunAndADryRun(): void
    {
        $xpath = $this->xpath($this->renderFiles('completed', retryOfJobId: 37, realRunOfJobId: 38));
        $buttons = [];
        foreach (['Retry of', 'Real run of'] as $label) {
            $found = $xpath->query('//section[@id="tm-side-run"]//dt[normalize-space(.)="' . $label . '"]/following-sibling::dd[1]/button[@data-action="task-monitor.open-task"]');
            self::assertNotFalse($found);
            self::assertSame(1, $found->length, $label);
            $button = $found->item(0);
            self::assertInstanceOf(DOMElement::class, $button);
            $buttons[$label] = $button->getAttribute('data-job-id');
        }

        self::assertSame(['Retry of' => '37', 'Real run of' => '38'], $buttons);
    }

    /** A run that Run Again started names the run it runs again from on the Run card, where a file retry names the run it retries. */
    public function testTheRunCardSaysARunAgainRunsAgainFromItsRun(): void
    {
        $xpath = $this->xpath($this->renderFiles('completed', retryOfJobId: 37, runAgain: true));
        $found = $xpath->query('//section[@id="tm-side-run"]//dt[normalize-space(.)="Run again from"]/following-sibling::dd[1]/button[@data-job-id="37"]');

        self::assertNotFalse($found);
        self::assertSame(1, $found->length);
        $retryOf = $xpath->query('//section[@id="tm-side-run"]//dt[normalize-space(.)="Retry of"]');
        self::assertNotFalse($retryOf);
        self::assertSame(0, $retryOf->length);
    }

    /** The Run card opens the task's help page once a page claims the task, and says nothing before. */
    public function testTheRunCardLinksTheTasksHelpPageOnceOneClaimsIt(): void
    {
        $link = $this->xpath($this->renderFiles('completed', helpTopics: new HelpTopics(['task:find-example-files'])))
            ->query('//section[@id="tm-side-run"]//dd/button[@data-help-topic="task:find-example-files"]');
        self::assertNotFalse($link);
        self::assertSame(1, $link->length);
        $button = $link->item(0);
        self::assertInstanceOf(DOMElement::class, $button);
        self::assertSame('Learn More', trim($button->textContent));

        self::assertStringNotContainsString('Task page', $this->renderFiles('completed', helpTopics: new HelpTopics(['task:another'])));
        self::assertStringNotContainsString('Task page', $this->renderFiles('completed'));
    }

    /** Undo Lock appears out of band with what it unlocks, and a run with nothing to undo keeps the swap target. */
    public function testALockRunOffersUndoLockWithItsCounts(): void
    {
        $button = $this->xpath($this->renderFiles('completed', undoLocks: new LockedCounts(2, 0, 3, 1, ['episode' => 3])))->query('//section[@id="tm-side-undo-lock"]/button');
        self::assertNotFalse($button);
        $found = $button->item(0);
        self::assertInstanceOf(DOMElement::class, $found);
        self::assertSame(['/ui/tasks/42/undo-lock', 'Unlock what this run locked in 2 series?', 'task-monitor.undo-locked'], [$found->getAttribute('hx-post'), $found->getAttribute('hx-confirm'), $found->getAttribute('data-hx-after-request')]);
        self::assertStringStartsWith('3 titles and 1 summary of 3 episodes are unlocked.', $found->getAttribute('data-confirm-detail'));

        self::assertStringContainsString('<div id="tm-side-undo-lock" hidden hx-swap-oob="true"></div>', $this->renderFiles('completed'));
    }

    /**
     * @param list<int> $retryIds
     * @param list<int> $ranAgainIds
     */
    private function renderFiles(string $status, ?int $retryOfJobId = null, array $retryIds = [], ?HelpTopics $helpTopics = null, ?int $realRunOfJobId = null, ?LockedCounts $undoLocks = null, bool $runAgain = false, array $ranAgainIds = []): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $renderer->render('partials/task-monitor-files.php', [
            'jobId' => 42,
            'job' => $this->job($status, $retryOfJobId, $realRunOfJobId, runAgain: $runAgain),
            'helpTopics' => $helpTopics,
            'retryIds' => $retryIds,
            'ranAgainIds' => $ranAgainIds,
            'files' => [],
            'paging' => ['page' => 1, 'page_size' => 100, 'total' => 0, 'total_pages' => 1, 'q' => ''],
            'tabCounts' => [],
            'failureGroups' => [],
            'tab' => TaskMonitorTab::fromQuery(''),
            'dryRun' => false,
            'definition' => ['label' => 'Find example files', 'category' => 'find', 'result_profile' => 'finder'],
            'csrfToken' => 'test-csrf',
            'startedAtIso' => '2026-09-22T12:01:00+00:00',
            'finishedAtIso' => $status === 'completed' ? '2026-09-22T12:06:04+00:00' : '',
            'undoCount' => 0,
            'undoPruned' => false,
            'undoLocks' => $undoLocks,
            'sideStages' => $status === 'completed'
                ? StageSnapshot::fromJson('{"stages":[{"key":"reconcile","label":"Reconcile","state":"done"}],"tail":""}', $jsonProblem)
                : null,
        ]);
    }

    /**
     * A finished run of a task that changes files cannot be retried while the install is read
     * only, and Run Info says so with the link to the switch. A finder is never refused.
     */
    public function testRunInfoLinksToTheSwitchWhenReadOnlyTurnsRetryOff(): void
    {
        $writing = ['label' => 'Remux', 'category' => 'convert', 'writes_files' => true];
        $link = 'href="/settings/general?setting=library_read_only#safety"';

        $html = $this->render('completed', definition: $writing, libraryReadOnly: true);
        self::assertStringContainsString('Library Access is read only, so Retry is off for this task.', strip_tags($html));
        self::assertStringContainsString($link, $html);

        self::assertStringNotContainsString($link, $this->render('completed', definition: $writing));
        self::assertStringNotContainsString($link, $this->render('completed', libraryReadOnly: true));
    }

    private function first(DOMXPath $xpath, string $query, DOMElement $context): ?DOMElement
    {
        $nodes = $xpath->query($query, $context);
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    private function nodes(DOMXPath $xpath, string $query, DOMElement $context): int
    {
        $nodes = $xpath->query($query, $context);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    /**
     * @param array<string, mixed> $definition
     * @param list<string> $paths
     */
    private function render(string $status, bool $dryRun = false, array $definition = ['label' => 'Find example files', 'category' => 'find', 'result_profile' => 'finder'], bool $libraryReadOnly = false, array $paths = ['/media']): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('libraryReadOnly', $libraryReadOnly);

        return $renderer->render('partials/task-monitor-modal.php', [
            'jobId' => 42,
            'job' => $this->job($status, paths: $paths),
            'definition' => $definition,
            'mercureUrl' => '',
            'csrfToken' => 'test-csrf',
            'dryRun' => $dryRun,
            'startedAtIso' => '2026-09-22T12:01:00+00:00',
            'finishedAtIso' => $status === 'completed' ? '2026-09-22T12:06:04+00:00' : '',
        ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function resultsLink(string $status): DOMElement
    {
        $html = $this->render($status);

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $nodes = (new DOMXPath($document))->query('//*[@id="task-monitor-results-link"]');
        self::assertNotFalse($nodes);
        $link = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $link);

        return $link;
    }

    /** @param list<string> $paths */
    /**
     * @param list<string> $paths
     * @param array<string, int> $counts The job's own result columns, such as `result_evaluated`.
     */
    private function job(string $status, ?int $retryOfJobId = null, ?int $realRunOfJobId = null, array $paths = ['/media'], string $reportUnit = 'file', bool $runAgain = false, array $counts = []): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow($counts + [
            'id' => 42,
            'report_unit' => $reportUnit,
            'retry_of_job_id' => $retryOfJobId,
            'real_run_of_job_id' => $realRunOfJobId,
            'task_key' => 'find-example-files',
            'status' => $status,
            'percent' => $status === 'completed' ? 100 : 25,
            'target_paths_json' => json_encode($paths, JSON_THROW_ON_ERROR),
            'trigger_source' => 'manual',
            'options_json' => $runAgain ? '{"include_extensions":["mkv"],"run_again":true}' : '{"include_extensions":["mkv"]}',
            'queued_at' => '2026-09-22 12:00:00',
            'started_at' => '2026-09-22 12:01:00',
            'finished_at' => $status === 'completed' ? '2026-09-22 12:06:04' : null,
            'created_at' => '2026-09-22 12:00:00',
            'updated_at' => '2026-09-22 12:01:00',
        ]));
    }
}
