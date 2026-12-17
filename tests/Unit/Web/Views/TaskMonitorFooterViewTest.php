<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\SettingsPath;
use App\Tasks\Execution\FoundFilesOffer;
use App\Tasks\Jobs\TaskJob;
use App\Web\Models\TaskMonitorMode;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The shared footer offers actions for the job's current state in both monitor modes. */
final class TaskMonitorFooterViewTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    #[DataProvider('runStates')]
    public function testActionsMatchTheRunState(string $status, bool $dryRun, bool $cancel, bool $launch): void
    {
        foreach ([TaskMonitorMode::Files, TaskMonitorMode::Stages] as $mode) {
            $xpath = $this->render($status, $dryRun, $mode);
            self::assertSame($cancel ? 1 : 0, $this->countNodes($xpath, '//button[@id="task-monitor-cancel-btn"]'));
            self::assertSame($launch ? 1 : 0, $this->countNodes($xpath, '//button[@hx-post="/ui/tasks/42/run-for-real"]'));
            // The monitor is a view, so the header's X and Escape close it and the footer
            // holds only actions on the run.
            self::assertSame(0, $this->countNodes($xpath, '//*[@data-action="task-monitor.close"]'));
        }
    }

    /** @return iterable<string, array{string, bool, bool, bool}> */
    public static function runStates(): iterable
    {
        yield 'queued dry run' => ['queued', true, true, true];
        yield 'starting dry run' => ['starting', true, true, true];
        yield 'running dry run' => ['running', true, true, true];
        yield 'running real run' => ['running', false, true, false];
        yield 'completed dry run' => ['completed', true, false, true];
        yield 'dry run with errors' => ['completed_with_errors', true, false, true];
        yield 'failed dry run' => ['failed', true, false, false];
        yield 'canceled dry run' => ['canceled', true, false, false];
        yield 'completed real run' => ['completed', false, false, false];
    }

    /** A dry run asked to stop offers no Run for Real, because nothing would be left to stop. */
    public function testADryRunAskedToStopOffersNoRunForReal(): void
    {
        $xpath = $this->render('running', true, cancelRequested: true);

        self::assertSame(0, $this->countNodes($xpath, '//button[@hx-post="/ui/tasks/42/run-for-real"]'));
    }

    /**
     * Run for Real is the same button while the dry run waits or works and after it finished,
     * and its question says the dry run stops first and the real run takes every file the dry
     * run was given. After a finished dry run the question is the one it always was.
     */
    public function testRunForRealAsksWhetherToStopAWorkingDryRun(): void
    {
        foreach (['queued', 'running'] as $status) {
            $button = $this->element($this->render($status, true), '//button[@hx-post="/ui/tasks/42/run-for-real"]');
            self::assertSame('Run for Real on Every File', trim($button->textContent));
            self::assertSame('Run for Real on Every File', $button->getAttribute('data-confirm-title'));
            self::assertStringContainsString('btn--primary', $button->getAttribute('class'), 'A dry run that still works offers every file alone, as its next step.');
            self::assertSame('Run for Real', $button->getAttribute('data-confirm-ok'));
            self::assertSame('Keep Running', $button->getAttribute('data-confirm-cancel'));
            self::assertSame(
                'The dry run stops first. Then the task runs for real over every file the dry run was given, including the files it has not reached yet, so those files can change.',
                $button->getAttribute('hx-confirm'),
            );
            self::assertSame('task-monitor.ran-for-real', $button->getAttribute('data-hx-after-request'));
            self::assertTrue($button->hasAttribute('data-confirm-hold'), 'The stop refreshes the footer, so the button holds its shield until its answer arrives.');
            self::assertStringNotContainsString('Stop', $button->textContent);
        }

        $finished = $this->element($this->render('completed', true), '//button[@hx-post="/ui/tasks/42/run-for-real"]');
        self::assertSame('The task runs for real over every file dry run #42 was given and reads each one again, so files can change.', $finished->getAttribute('hx-confirm'));
        self::assertSame('Cancel', $finished->getAttribute('data-confirm-cancel'));
        self::assertFalse($finished->hasAttribute('data-confirm-hold'));
    }

    /**
     * A finished dry run that found files offers Run for Real on those files as its next step, with
     * the count in the label and a question that says which files it takes, and keeps Run for Real
     * on Every File quiet before it, with a tooltip that says it reads the whole scope again.
     */
    public function testAFinishedDryRunOffersRunForRealOnTheFilesItFound(): void
    {
        $footer = $this->render('completed', true, foundOffer: FoundFilesOffer::ready(5));
        $found = $this->element($footer, '//button[@id="task-monitor-real-found"]');
        $every = $this->element($footer, '//button[@id="task-monitor-real-every"]');

        self::assertSame('Run for Real on 5 Files', trim($found->textContent));
        self::assertSame('{"found_files":"1"}', $found->getAttribute('hx-vals'));
        self::assertStringContainsString('btn--primary', $found->getAttribute('class'));
        self::assertStringContainsString('on the 5 files that dry run #42 would change, failed on, or put off', $found->getAttribute('hx-confirm'));
        self::assertSame('Run for Real on Every File', trim($every->textContent));
        self::assertStringContainsString('btn--ghost', $every->getAttribute('class'));
        self::assertSame("Reads every file of the dry run's scope again, not only the files it found", $every->getAttribute('data-tooltip'));
        self::assertSame('Run for Real on 1 File', trim($this->element($this->render('completed', true, foundOffer: FoundFilesOffer::ready(1)), '//button[@id="task-monitor-real-found"]')->textContent));
    }

    /**
     * A task whose rows are folders names them as folders on both Run for Real buttons, in their
     * questions, and in the reasons a button is held back, because a person reads "files" as the
     * videos and subtitles the task does not touch.
     */
    public function testAFolderTaskOffersRunForRealOnItsFolders(): void
    {
        $definition = ['category' => 'manage', 'result_profile' => 'mutation', 'result_words' => ['noun' => 'folder', 'nouns' => 'folders', 'row' => 'folder', 'rows' => 'folders']];
        $footer = $this->render('completed', true, foundOffer: FoundFilesOffer::ready(2), definition: $definition);
        $found = $this->element($footer, '//button[@id="task-monitor-real-found"]');
        $every = $this->element($footer, '//button[@id="task-monitor-real-every"]');

        self::assertSame('Run for Real on 2 Folders', trim($found->textContent));
        self::assertSame('Run for Real on 2 Folders', $found->getAttribute('data-confirm-title'));
        self::assertSame('The task runs for real on the 2 folders that dry run #42 would change, failed on, or put off, and checks each one again first, so one that changed since then is handled as it is now. No other folder is read.', $found->getAttribute('hx-confirm'));
        self::assertSame('Run for Real on Every Folder', trim($every->textContent));
        self::assertSame('Run for Real on Every Folder', $every->getAttribute('data-confirm-title'));
        self::assertSame("Reads every folder of the dry run's scope again, not only the folders it found", $every->getAttribute('data-tooltip'));
        self::assertSame('The task runs for real over every folder dry run #42 was given and reads each one again, so folders can change.', $every->getAttribute('hx-confirm'));

        $working = $this->element($this->render('running', true, definition: $definition), '//button[@id="task-monitor-real-every"]');
        self::assertSame('The dry run stops first. Then the task runs for real over every folder the dry run was given, including the folders it has not reached yet, so those folders can change.', $working->getAttribute('hx-confirm'));

        $cleared = $this->element($this->render('completed', true, foundOffer: FoundFilesOffer::cleared(30), definition: $definition), '//button[@id="task-monitor-real-found"]');
        self::assertSame('Run for Real on Found Folders', trim($cleared->textContent));
        self::assertSame("Tabularr cleared this dry run's list of folders 30 days after it finished, as set on " . SettingsPath::Tasks->value . ', so it no longer knows every folder the dry run found.', $cleared->getAttribute('data-tooltip'));
        $unchecked = $this->element($this->render('completed', true, foundOffer: FoundFilesOffer::noneChecked(), definition: $definition), '//button[@id="task-monitor-real-found"]');
        self::assertSame('No folder is checked. Check one under Would Change to run it for real.', $unchecked->getAttribute('data-tooltip'));
    }

    /**
     * Run for Real on the files found is offered only once the dry run finished, and not after it ran
     * for real, while one that found nothing offers every file alone, as its next step.
     */
    public function testOnlyAFinishedDryRunThatFoundFilesOffersThem(): void
    {
        foreach (['queued', 'running'] as $status) {
            self::assertSame(0, $this->countNodes($this->render($status, true, foundOffer: FoundFilesOffer::ready(5)), '//button[@id="task-monitor-real-found"]'));
        }
        self::assertSame(0, $this->countNodes($this->render('completed', true, realRunIds: [61], foundOffer: FoundFilesOffer::ready(5)), '//button[@id="task-monitor-real-found"]'));
        $nothing = $this->render('completed', true);
        self::assertSame(0, $this->countNodes($nothing, '//button[@id="task-monitor-real-found"]'));
        self::assertStringContainsString('btn--primary', $this->element($nothing, '//button[@id="task-monitor-real-every"]')->getAttribute('class'));
    }

    /**
     * A dry run whose list the task history cleared, or whose rows are all unchecked, shows the
     * button held back with the reason, and Run for Real on Every File becomes the next step.
     */
    public function testAHeldBackRunForRealOnTheFilesFoundSaysWhy(): void
    {
        $cleared = $this->render('completed', true, foundOffer: FoundFilesOffer::cleared(30));
        $button = $this->element($cleared, '//button[@id="task-monitor-real-found"]');
        self::assertTrue($button->hasAttribute('disabled'));
        self::assertFalse($button->hasAttribute('hx-post'));
        self::assertSame('Run for Real on Found Files', trim($button->textContent));
        self::assertSame("Tabularr cleared this dry run's list of files 30 days after it finished, as set on " . SettingsPath::Tasks->value . ', so it no longer knows every file the dry run found.', $button->getAttribute('data-tooltip'));
        self::assertStringContainsString('btn--primary', $this->element($cleared, '//button[@id="task-monitor-real-every"]')->getAttribute('class'));

        $unchecked = $this->element($this->render('completed', true, foundOffer: FoundFilesOffer::noneChecked()), '//button[@id="task-monitor-real-found"]');
        self::assertTrue($unchecked->hasAttribute('disabled'));
        self::assertSame('No file is checked. Check one under Would Change to run it for real.', $unchecked->getAttribute('data-tooltip'));
    }

    /** A dry run that Run for Real stopped opens its real run, as a retried run opens its retry. */
    public function testAStoppedDryRunOpensItsRealRun(): void
    {
        $stopped = $this->render('canceled', true, realRunIds: [61]);
        $open = $this->element($stopped, '//div[contains(@class, "modal-footer__actions")]//button[@data-action="task-monitor.open-task"]');
        self::assertSame('61', $open->getAttribute('data-job-id'));
        self::assertSame('Open Task #61', trim($open->textContent));
        self::assertSame(0, $this->countNodes($stopped, '//button[@hx-post="/ui/tasks/42/run-for-real"]'));

        self::assertSame(0, $this->countNodes($this->render('canceled', true), '//button[@data-action="task-monitor.open-task"]'), 'A dry run canceled with Cancel Task opens a real run.');
    }

    /**
     * A finished dry run that was run for real opens that real run in place of Run for Real, the
     * same as one Run for Real stopped, because a second Run for Real would change its files
     * again. A finished dry run with no real run still offers Run for Real.
     */
    public function testAFinishedDryRunThatRanForRealOpensItsRealRun(): void
    {
        foreach (['completed', 'completed_with_errors'] as $status) {
            $ran = $this->render($status, true, realRunIds: [63, 61]);
            $open = $this->element($ran, '//div[contains(@class, "modal-footer__actions")]//button[@data-action="task-monitor.open-task"]');
            self::assertSame('63', $open->getAttribute('data-job-id'), $status);
            self::assertSame('Open Task #63', trim($open->textContent));
            self::assertSame(0, $this->countNodes($ran, '//button[@hx-post="/ui/tasks/42/run-for-real"]'), $status);
        }

        $notYet = $this->render('completed', true);
        self::assertSame(1, $this->countNodes($notYet, '//button[@hx-post="/ui/tasks/42/run-for-real"]'));
        self::assertSame(0, $this->countNodes($notYet, '//button[@data-action="task-monitor.open-task"]'));
    }

    public function testFailuresAndStagedFilesOfferTheirActionsOnlyAfterTheRun(): void
    {
        $running = $this->render('running', counts: ['failed' => 3, 'staged' => 2]);
        self::assertSame(0, $this->countNodes($running, '//button[@hx-post="/ui/tasks/42/retry"]'));
        self::assertSame(0, $this->countNodes($running, '//a[@href="/staged?job=42"]'));

        $finished = $this->render('completed_with_errors', counts: ['failed' => 3, 'staged' => 2]);
        $retry = $this->element($finished, '//button[@hx-post="/ui/tasks/42/retry"]');
        self::assertInstanceOf(DOMElement::class, $retry);
        self::assertSame('Retry Failed 3', trim($retry->textContent));
        self::assertSame(['failed' => '1'], json_decode($retry->getAttribute('hx-vals'), true));
        self::assertSame(1, $this->countNodes($finished, '//a[@href="/staged?job=42"]'));
    }

    public function testTheFooterKeepsTheStoredTotalAndDisablesRepeatedCancellation(): void
    {
        $finished = $this->render('completed');
        self::assertSame('Total time', $this->element($finished, '//*[@id="tm-run-duration-label"]')->textContent);
        $duration = $this->element($finished, '//*[@id="tm-run-duration"]');
        self::assertInstanceOf(DOMElement::class, $duration);
        self::assertSame('5m 4s', $duration->textContent);
        self::assertSame('2026-09-22T12:06:04+00:00', $duration->getAttribute('data-finished-at'));

        $requested = $this->render('running', cancelRequested: true);
        $cancel = $this->element($requested, '//button[@id="task-monitor-cancel-btn"]');
        self::assertInstanceOf(DOMElement::class, $cancel);
        self::assertTrue($cancel->hasAttribute('disabled'));
        self::assertSame('Cancel requested', trim($cancel->textContent));
        self::assertSame('Cancel requested', $this->element($requested, '//*[@id="task-monitor-progress-status"]')->textContent);
    }

    /**
     * The download attribute would save whatever answers as the file, which after an expired
     * sign-in is the sign-in page. Without it the browser follows the answer.
     */
    public function testDownloadCsvIsALinkTheBrowserFollows(): void
    {
        $link = $this->element($this->render('completed', exportUrl: '/ui/tasks/42/export'), '//a[@id="task-monitor-export-download"]');

        self::assertSame('/ui/tasks/42/export', $link->getAttribute('href'));
        self::assertFalse($link->hasAttribute('download'));
        self::assertSame(0, $this->countNodes($this->render('running', exportUrl: '/ui/tasks/42/export'), '//a[@id="task-monitor-export-download"]'));
    }

    /**
     * The buttons that are the run's next step are primary, in the accent color, and the
     * retries stay quiet, because reading why a file failed comes before running it again.
     */
    public function testTheNextStepIsThePrimaryButton(): void
    {
        $finished = $this->render('completed_with_errors', counts: ['failed' => 3, 'staged' => 2]);
        $primary = static fn(DOMElement $element): bool => in_array('btn--primary', explode(' ', $element->getAttribute('class')), true);

        self::assertFalse($primary($this->element($finished, '//a[@id="task-monitor-results-link"]')), 'View Results is primary beside View Staged Files.');
        self::assertTrue($primary($this->element($finished, '//a[@href="/staged?job=42"]')), 'View Staged Files is not primary.');
        self::assertFalse($primary($this->element($finished, '//button[@hx-post="/ui/tasks/42/retry"]')), 'Retry Failed is primary.');
        self::assertSame(1, $this->countNodes($finished, '//*[contains(concat(" ", @class, " "), " btn--primary ")]'), 'The row has more than one primary button.');
        self::assertSame('View Staged Files', trim($this->element($finished, '(//div[contains(@class, "modal-footer__actions")]/*[self::a or self::button])[last()]')->textContent), 'The primary button is not last.');
        self::assertTrue($primary($this->element($this->render('completed'), '//a[@id="task-monitor-results-link"]')), 'View Results is not primary when it is the only next step.');
        self::assertTrue($primary($this->element($this->render('completed', true), '//button[@hx-post="/ui/tasks/42/run-for-real"]')), 'Run for Real is not primary.');
        self::assertTrue($primary($this->element($this->render('completed', exportUrl: '/ui/tasks/42/export'), '//a[@id="task-monitor-export-download"]')), 'Download CSV is not primary.');
    }

    /** A run a later task already retries opens that task, so the footer never offers the same retry twice. */
    public function testARetriedRunOpensItsRetryRatherThanOfferingAnother(): void
    {
        $fresh = $this->render('completed_with_errors', counts: ['failed' => 3], deferred: 2);
        self::assertSame(2, $this->countNodes($fresh, '//button[@hx-post="/ui/tasks/42/retry"]'), 'A run nobody retried offers Retry Failed and Retry Deferred.');

        $retried = $this->render('completed_with_errors', counts: ['failed' => 3], deferred: 2, retryIds: [57, 51]);
        self::assertSame(0, $this->countNodes($retried, '//button[@hx-post="/ui/tasks/42/retry"]'), 'A retried run offers its retry again.');
        $open = $this->element($retried, '//div[contains(@class, "modal-footer__actions")]//button[@data-action="task-monitor.open-task"]');
        self::assertSame('57', $open->getAttribute('data-job-id'), 'The newest retry opens.');
        self::assertSame('Open Task #57', trim($open->textContent));
    }

    /** A task that runs its deferred files again itself offers no Retry Deferred, which would only find the same wait, and its run is never Nothing done. */
    public function testATaskThatRetriesItsDeferredFilesItselfOffersNoRetryDeferred(): void
    {
        $retryDeferred = '//button[contains(normalize-space(.), "Retry Deferred")]';
        self::assertSame(1, $this->countNodes($this->render('completed', deferred: 2), $retryDeferred));
        self::assertSame(0, $this->countNodes($this->render('completed', deferred: 2, retriesDeferredItself: true), $retryDeferred));

        $nothingDone = '//*[@id="task-monitor-footer"][@data-nothing-done="1"]';
        self::assertSame(1, $this->countNodes($this->render('completed', deferred: 2), $nothingDone));
        self::assertSame(0, $this->countNodes($this->render('completed', deferred: 2, retriesDeferredItself: true), $nothingDone), 'Its run is never Nothing done.');
    }

    /**
     * A finished run that left files out because they wait for their Detailed MediaInfo offers
     * Read Detailed MediaInfo and Run Again beside Retry Deferred, and a run whose deferred files
     * wait for something else, or that a later task retries, does not.
     */
    public function testARunWhoseFilesWaitForDetailedMediaInfoOffersToReadItAndRunAgain(): void
    {
        $selector = '//button[@hx-post="/ui/tasks/42/retry"][@hx-vals=\'{"detailed":"1"}\']';
        $button = $this->element($this->render('completed', deferred: 3, detailedWaits: 2), $selector);
        self::assertSame('Read Detailed MediaInfo and Run Again', trim($button->textContent));
        self::assertSame('task-monitor.retried', $button->getAttribute('data-hx-after-request'));

        self::assertSame(0, $this->countNodes($this->render('completed', deferred: 3), $selector), 'Files deferred for another reason offer the read.');
        self::assertSame(0, $this->countNodes($this->render('completed', deferred: 3, detailedWaits: 2, retryIds: [57]), $selector), 'A retried run offers the read again.');
        self::assertSame(0, $this->countNodes($this->render('running', deferred: 3, detailedWaits: 2), $selector), 'A running run offers the read.');
    }

    /**
     * A dry run of a task Run Task starts offers Edit Options…, a quiet button before Run for
     * Real, which stays the one primary button and comes last, while the dry run waits, works,
     * or has ended, and not while it is being stopped.
     */
    public function testADryRunOffersEditOptionsBeforeRunForReal(): void
    {
        $editOptions = '//button[@data-action="task-monitor.edit-options"]';
        foreach (['queued', 'running', 'completed', 'completed_with_errors', 'failed', 'canceled'] as $status) {
            $footer = $this->render($status, true);
            $button = $this->element($footer, $editOptions);
            self::assertSame('Edit Options…', trim($button->textContent), $status);
            self::assertSame('42', $button->getAttribute('data-job-id'), $status);
            self::assertStringContainsString('btn--ghost', $button->getAttribute('class'), $status . ': Edit Options is not quiet.');
        }

        $finished = $this->render('completed', true);
        $actions = '//div[contains(@class, "modal-footer__actions")]/*[self::a or self::button]';
        $order = [];
        foreach ($finished->query($actions) ?: [] as $node) {
            self::assertInstanceOf(DOMElement::class, $node);
            $order[] = $node->getAttribute('data-action') ?: $node->getAttribute('hx-post');
        }
        self::assertSame(['task-monitor.edit-options', '/ui/tasks/42/run-for-real'], array_values(array_filter($order, static fn(string $action): bool => in_array($action, ['task-monitor.edit-options', '/ui/tasks/42/run-for-real'], true))), 'Edit Options comes before Run for Real.');
        self::assertSame(1, $this->countNodes($finished, '//*[contains(concat(" ", @class, " "), " btn--primary ")]'), 'Run for Real stays the one primary button.');

        self::assertSame(0, $this->countNodes($this->render('running', true, cancelRequested: true), $editOptions), 'A dry run being stopped offers Edit Options.');
        self::assertSame(0, $this->countNodes($this->render('completed'), $editOptions), 'A real run offers Edit Options.');
        self::assertSame(0, $this->countNodes($this->render('completed', true, dialogStartsTask: false), $editOptions), 'A dry run of a task Run Task cannot start offers Edit Options.');
    }

    /** Counts the matching elements after checking that the XPath is valid. */
    private function countNodes(DOMXPath $xpath, string $selector): int
    {
        $nodes = $xpath->query($selector);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    /** Returns the matching element after checking that it exists. */
    private function element(DOMXPath $xpath, string $selector): DOMElement
    {
        $nodes = $xpath->query($selector);
        self::assertNotFalse($nodes);
        $element = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $element);

        return $element;
    }

    /**
     * @param array<string, int> $counts
     * @param list<int> $retryIds
     * @param list<int> $realRunIds
     * @param array<string, mixed>|null $definition
     */
    private function render(string $status, bool $dryRun = false, TaskMonitorMode $mode = TaskMonitorMode::Files, array $counts = [], bool $cancelRequested = false, string $exportUrl = '', int $deferred = 0, array $retryIds = [], int $detailedWaits = 0, array $realRunIds = [], bool $retriesDeferredItself = false, bool $dialogStartsTask = true, ?FoundFilesOffer $foundOffer = null, ?array $definition = null): DOMXPath
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/task-monitor-footer.php', [
            'jobId' => 42,
            'job' => self::assertSucceeded(TaskJob::fromRow([
                'id' => 42,
                'task_key' => 'find-example-files',
                'status' => $status,
                'started_at' => '2026-09-22 12:01:00',
                'finished_at' => $status === 'completed' ? '2026-09-22 12:06:04' : null,
                'cancel_requested_at' => $cancelRequested ? '2026-09-22 12:02:00' : null,
                'result_deferred' => $deferred,
                'options_json' => json_encode(['dry_run' => $dryRun]),
            ])),
            'retryIds' => $retryIds,
            'realRunIds' => $realRunIds,
            'foundOffer' => $foundOffer,
            'detailedWaits' => $detailedWaits,
            'retriesDeferredItself' => $retriesDeferredItself,
            'definition' => $definition ?? ['category' => 'find', 'result_profile' => 'finder', 'task_picker_eligible' => $dialogStartsTask],
            'mode' => $mode,
            'dryRun' => $dryRun,
            'tabCounts' => $counts,
            'exportDownloadUrl' => $exportUrl,
            'csrfToken' => 'test-token',
            'startedAtIso' => '2026-09-22T12:01:00+00:00',
            'finishedAtIso' => $status === 'completed' ? '2026-09-22T12:06:04+00:00' : '',
        ]);
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // The footer is UTF-8, as Edit Options… shows, and loadHTML() reads ISO-8859-1 unless told.
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
