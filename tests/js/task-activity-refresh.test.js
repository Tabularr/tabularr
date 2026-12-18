/**
 * Tests for task-activity-refresh.js.
 *
 * Mirrors: web/assets/js/app/task-activity-refresh.js
 */

import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import {
    elapsedLabel,
    installTaskDashboardResync,
    markStaleTaskCards,
    openDashboardJobFromQuery,
    refreshTaskDashboardRegions,
    scheduleActiveNowChange,
    scheduleStartTimeReads,
    START_TIME_CAME_EVENT,
    startTaskStalenessWatch,
    stopTaskStalenessWatch,
    triggerTaskActivityRefresh,
    updateTaskActivityProgress,
    updateTaskWorkerPulse,
} from 'app/task-activity-refresh';

describe('refreshTaskDashboardRegions()', () => {
    /** @type {HTMLDivElement} */
    let widget;
    let originalHtmx;

    beforeEach(() => {
        originalHtmx = window.htmx;
        window.htmx = { trigger: vi.fn() };
        widget = document.createElement('div');
        widget.id = 'task-activity-content';
        widget.innerHTML = `
            <div id="td-active-results"></div>
            <div id="td-history-results"></div>`;
        document.body.appendChild(widget);
        window.appState._taskDashboardRegionRefreshTimer = null;
    });

    afterEach(() => {
        widget.remove();
        document.querySelectorAll('.confirm-backdrop').forEach((el) => el.remove());
        if (window.appState._taskDashboardRegionRefreshTimer !== null) {
            clearTimeout(window.appState._taskDashboardRegionRefreshTimer);
            window.appState._taskDashboardRegionRefreshTimer = null;
        }
        window.htmx = originalHtmx;
    });

    it('refreshes history as well as Active Now', () => {
        // History is where the bulk-selected rows live; Active Now must also
        // reload because a running job appears in history too and can be
        // bulk-marked terminal, which has to retire its card.
        refreshTaskDashboardRegions('test');

        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('td-history-results'), 'refresh');
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('td-active-results'), 'refresh');
        expect(window.htmx.trigger).not.toHaveBeenCalledWith(widget, 'refresh');
    });

    it('does nothing on a page that has no dashboard', () => {
        widget.remove();
        refreshTaskDashboardRegions('test');
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });

    it('defers the swap while a confirm dialog is open, so the button it acts on stays attached', () => {
        vi.useFakeTimers();
        try {
            const backdrop = document.createElement('div');
            backdrop.className = 'confirm-backdrop';
            document.body.appendChild(backdrop);

            refreshTaskDashboardRegions('test');
            expect(window.htmx.trigger).not.toHaveBeenCalled();

            // Dialog closes; the deferred retry re-checks and swaps.
            backdrop.remove();
            vi.advanceTimersByTime(300);
            expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('td-history-results'), 'refresh');
        } finally {
            vi.useRealTimers();
        }
    });
});

describe('installTaskDashboardResync()', () => {
    /** @type {HTMLDivElement} */
    let widget;
    let originalHtmx;
    /** @type {Array<() => void>} */
    let openHandlers;
    const onOpen = (handler) => {
        openHandlers.push(handler);
        return () => {};
    };

    beforeEach(() => {
        originalHtmx = window.htmx;
        window.htmx = { trigger: vi.fn() };
        openHandlers = [];
        widget = document.createElement('div');
        widget.id = 'task-activity-content';
        widget.innerHTML = `
            <div id="td-active-results">
                <div id="td-active-job-7" data-task-active-card data-task-status="running"></div>
            </div>
            <div id="td-history-results"></div>`;
        document.body.appendChild(widget);
        window.appState._taskDashboardRegionRefreshTimer = null;
    });

    afterEach(() => {
        widget.remove();
        window.htmx = originalHtmx;
    });

    it('reads Active Now and the history again when the live updates connect', () => {
        // A run that ended before the page was listening, or while its connection was down,
        // sent its last event to nobody, because a stream that opens replays nothing. Its card
        // said Running at 1% until the page was loaded again.
        installTaskDashboardResync(onOpen);
        expect(window.htmx.trigger).not.toHaveBeenCalled();

        openHandlers.forEach((handler) => handler());

        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('td-active-results'), 'refresh');
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('td-history-results'), 'refresh');
    });

    it('reads them again on every reconnect, and on no page without the dashboard', () => {
        installTaskDashboardResync(onOpen);
        openHandlers.forEach((handler) => handler());
        openHandlers.forEach((handler) => handler());
        expect(window.htmx.trigger).toHaveBeenCalledTimes(4);

        widget.remove();
        openHandlers.forEach((handler) => handler());
        expect(window.htmx.trigger).toHaveBeenCalledTimes(4);
    });

    it('reads them once the shell has loaded when the live updates connect while it loads', () => {
        // The shell is #task-activity-content itself until its first answer replaces it, so a
        // read asked for meanwhile has no region to trigger. The answer may have been drawn
        // before the run ended, so the read waits for the regions and then runs.
        widget.innerHTML = '<div class="td-loading">Loading tasks…</div>';
        installTaskDashboardResync(onOpen);
        openHandlers.forEach((handler) => handler());
        expect(window.htmx.trigger).not.toHaveBeenCalled();

        widget.innerHTML = `
            <div id="td-active-results"></div>
            <div id="td-history-results"></div>`;
        document.body.dispatchEvent(new Event('htmx:afterSettle', { bubbles: true }));
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('td-active-results'), 'refresh');
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('td-history-results'), 'refresh');

        document.body.dispatchEvent(new Event('htmx:afterSettle', { bubbles: true }));
        expect(window.htmx.trigger).toHaveBeenCalledTimes(2);
    });

    it('reads them once the shell has loaded when a run ends while it loads', () => {
        widget.innerHTML = '<div class="td-loading">Loading tasks…</div>';
        installTaskDashboardResync(onOpen);
        updateTaskActivityProgress({ task_job_id: 7, status: 'completed', percent: 100 });
        expect(window.htmx.trigger).not.toHaveBeenCalled();

        widget.innerHTML = `
            <div id="td-active-results"><div id="td-active-job-7" data-task-active-card data-task-status="running"></div></div>
            <div id="td-history-results"></div>`;
        document.body.dispatchEvent(new Event('htmx:afterSettle', { bubbles: true }));
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('td-active-results'), 'refresh');
    });
});

describe('triggerTaskActivityRefresh() — confirm-dialog guard', () => {
    /** @type {HTMLDivElement} */
    let widget;
    /** @type {HTMLDivElement} */
    let activeResults;
    let originalHtmx;

    beforeEach(() => {
        originalHtmx = window.htmx;
        window.htmx = { trigger: vi.fn() };
        widget = document.createElement('div');
        widget.id = 'task-activity-content';
        activeResults = document.createElement('div');
        activeResults.id = 'td-active-results';
        widget.appendChild(activeResults);
        document.body.appendChild(widget);
        window.appState._lastTaskActivityRefreshAt = 0;
        window.appState._taskActivityRefreshTrailingTimer = null;
    });

    afterEach(() => {
        widget.remove();
        document.querySelectorAll('.confirm-backdrop').forEach((el) => el.remove());
        if (window.appState._taskActivityRefreshTrailingTimer !== null) {
            clearTimeout(window.appState._taskActivityRefreshTrailingTimer);
            window.appState._taskActivityRefreshTrailingTimer = null;
        }
        window.htmx = originalHtmx;
    });

    it('swaps the region when no confirm dialog is open', () => {
        triggerTaskActivityRefresh(true, 'test');
        expect(window.htmx.trigger).toHaveBeenCalledWith(activeResults, 'refresh');
        expect(window.htmx.trigger).not.toHaveBeenCalledWith(widget, 'refresh');
    });

    it('defers the swap while a confirm dialog is open, so the button it acts on stays attached', () => {
        // Regression: a Mercure-driven refresh must not swap a result region
        // while a "Cancel task #NN?" dialog is open. That detaches the button,
        // and the deferred issueRequest() then fires against a dead node.
        const backdrop = document.createElement('div');
        backdrop.className = 'modal-backdrop confirm-backdrop confirm-backdrop--visible';
        document.body.appendChild(backdrop);

        triggerTaskActivityRefresh(true, 'test');

        expect(window.htmx.trigger).not.toHaveBeenCalled();
        // A trailing retry is scheduled so the region isn't left stale once the
        // dialog closes (self-heals even if no further Mercure events arrive).
        expect(window.appState._taskActivityRefreshTrailingTimer).not.toBeNull();
    });

    it('treats a dialog that is fading out (--leaving) as already closed', () => {
        const backdrop = document.createElement('div');
        backdrop.className = 'modal-backdrop confirm-backdrop confirm-backdrop--leaving';
        document.body.appendChild(backdrop);

        triggerTaskActivityRefresh(true, 'test');
        expect(window.htmx.trigger).toHaveBeenCalledWith(activeResults, 'refresh');
    });
});

describe('updateTaskActivityProgress()', () => {
    let originalHtmx;
    /** @type {HTMLDivElement} */
    let dashboard;
    /** @type {HTMLDivElement} */
    let activeResults;

    beforeEach(() => {
        originalHtmx = window.htmx;
        window.htmx = { trigger: vi.fn() };
        dashboard = document.createElement('div');
        dashboard.id = 'task-activity-content';
        activeResults = document.createElement('div');
        activeResults.id = 'td-active-results';
        dashboard.appendChild(activeResults);
        document.body.appendChild(dashboard);
        window.appState._lastTaskActivityRefreshAt = 0;
        window.appState._taskActivityRefreshTrailingTimer = null;
    });

    afterEach(() => {
        dashboard.remove();
        if (window.appState._taskActivityRefreshTrailingTimer !== null) {
            clearTimeout(window.appState._taskActivityRefreshTrailingTimer);
            window.appState._taskActivityRefreshTrailingTimer = null;
        }
        window.htmx = originalHtmx;
    });

    it('updates the active card and visible history row without swapping either region', () => {
        activeResults.innerHTML = `
            <div id="td-active-job-42" class="td-run td-is-running is-running" data-task-status="running">
                <span class="td-progress-pct">10%</span>
                <span class="td-run-status">Running</span>
                <div class="td-run-progress"><div class="progress"><div class="progress__fill" style="width: 10%"></div></div></div>
                <span class="td-detail-value is-log">Old message</span>
            </div>`;
        dashboard.insertAdjacentHTML('beforeend', `
            <div id="td-history-job-42" class="td-row td-is-running" data-task-status="running">
                <span class="td-row-status-text">Running</span>
                <div data-task-progress-fill style="width: 10%"></div>
                <span data-task-progress-label>10% complete</span>
            </div>`);

        updateTaskActivityProgress({
            task_job_id: 42,
            status: 'running',
            percent: 67,
            message: 'Scanning titles',
        });

        expect(document.querySelector('#td-active-job-42 .td-progress-pct')?.textContent).toBe('67%');
        expect(document.querySelector('#td-active-job-42 .progress__fill')?.style.width).toBe('67%');
        expect(document.querySelector('#td-active-job-42 .progress')?.classList.contains('progress--busy')).toBe(false);
        expect(document.querySelector('#td-active-job-42 .is-log')?.textContent).toBe('Scanning titles');
        expect(document.querySelector('#td-history-job-42 [data-task-progress-fill]')?.style.width).toBe('67%');
        expect(document.querySelector('#td-history-job-42 [data-task-progress-label]')?.textContent).toBe('67% complete');
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });

    it('moves the count under the results bar of a running system card with the run', () => {
        activeResults.innerHTML = `
            <div id="td-active-job-42" class="td-run is-system td-is-running is-running" data-task-status="running">
                <span class="td-progress-pct">10%</span>
                <span class="td-detail-value is-log">Scanning files, step 1 of 11</span>
                <div class="td-tally"><span class="td-tally-summary" data-live-tally="checked" data-title-value="0 of 3,181 checked"><span class="td-summary-line">0 of 3,181 checked</span></span></div>
            </div>`;

        updateTaskActivityProgress({
            task_job_id: 42,
            status: 'running',
            percent: 12,
            message: 'Scanning files, step 1 of 11',
            result_counts: {done: 2550, whole: 3181},
        });

        expect(document.querySelector('#td-active-job-42 .td-summary-line')?.textContent).toBe('2,550 of 3,181 checked');
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });

    it("writes a running user card's count and draws its bar again from each push", () => {
        activeResults.innerHTML = `
            <div id="td-active-job-44" class="td-run is-user td-is-running is-running" data-task-status="running">
                <span class="td-progress-pct">0%</span>
                <div class="td-run-results">
                    <div class="td-tally"><span class="td-tally-summary" data-live-tally="processed"><span class="td-summary-line">Queued</span></span></div>
                    <div class="progress progress--sm" data-live-bar="changed" hidden><div class="progress__segment td-breakdown-ok" style="width: 0%"></div><div class="progress__segment td-breakdown-neutral" style="width: 0%"></div><div class="progress__segment td-breakdown-fail" style="width: 0%"></div><div class="progress__segment td-breakdown-skip" style="width: 0%"></div></div>
                </div>
            </div>`;
        const width = (part) => /** @type {HTMLElement | null} */ (document.querySelector(`#td-active-job-44 .td-breakdown-${part}`))?.style.width;

        updateTaskActivityProgress({task_job_id: 44, status: 'running', percent: 20, message: 'x', result_counts: {done: 2, whole: 8, evaluated: 2, failed: 0, skipped: 0, changed: 1, matched: 0, would_change: 0}});
        expect(document.querySelector('#td-active-job-44 .td-summary-line')?.textContent).toBe('2 of 8 processed');
        expect(document.querySelector('#td-active-job-44 [data-live-bar]')?.hasAttribute('hidden')).toBe(false);
        expect([width('ok'), width('neutral'), width('fail'), width('skip')]).toEqual(['12.5%', '12.5%', '0%', '0%']);

        updateTaskActivityProgress({task_job_id: 44, status: 'running', percent: 60, message: 'x', result_counts: {done: 7, whole: 8, evaluated: 4, failed: 1, skipped: 2, changed: 3, matched: 0, would_change: 0}});
        expect(document.querySelector('#td-active-job-44 .td-summary-line')?.textContent).toBe('7 of 8 processed');
        expect([width('ok'), width('neutral'), width('fail'), width('skip')]).toEqual(['37.5%', '12.5%', '12.5%', '25%']);
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });

    it('counts the failed files once, so the parts add up to the files settled', () => {
        // The evaluated count leaves the failed files out: run #6 on guest 1477 checked 120 files,
        // evaluated 118, changed 78, and failed 2, and its bar is 78 changed, 40 left as they were,
        // and 2 failed, with no gap, as TaskDashboardRowPresenter::breakdown() draws it.
        activeResults.innerHTML = `
            <div id="td-active-job-47" class="td-run is-user td-is-running is-running" data-task-status="running">
                <div class="td-tally"><span class="td-tally-summary" data-live-tally="processed"><span class="td-summary-line">0 of 120 processed</span></span></div>
                <div class="progress progress--sm" data-live-bar="changed"><div class="progress__segment td-breakdown-ok" style="width: 0%"></div><div class="progress__segment td-breakdown-neutral" style="width: 0%"></div><div class="progress__segment td-breakdown-fail" style="width: 0%"></div><div class="progress__segment td-breakdown-skip" style="width: 0%"></div></div>
            </div>`;
        const width = (part) => /** @type {HTMLElement | null} */ (document.querySelector(`#td-active-job-47 .td-breakdown-${part}`))?.style.width;

        updateTaskActivityProgress({task_job_id: 47, status: 'running', percent: 99, message: 'x', result_counts: {done: 120, whole: 120, evaluated: 118, failed: 2, skipped: 0, changed: 78, matched: 0, would_change: 0}});

        expect([width('ok'), width('neutral'), width('fail'), width('skip')]).toEqual(['65%', '33.33%', '1.67%', '0%']);
    });

    it("draws a finder's found files and a dry run's would-change files as the bar's first part", () => {
        activeResults.innerHTML = `
            <div id="td-active-job-45" class="td-run is-user td-is-running is-running" data-task-status="running">
                <div class="td-tally"><span class="td-tally-summary" data-live-tally="checked"><span class="td-summary-line">0 of 10 checked</span></span></div>
                <div class="progress progress--sm" data-live-bar="matched"><div class="progress__segment td-breakdown-ok" style="width: 0%"></div><div class="progress__segment td-breakdown-neutral" style="width: 0%"></div><div class="progress__segment td-breakdown-fail" style="width: 0%"></div><div class="progress__segment td-breakdown-skip" style="width: 0%"></div></div>
            </div>
            <div id="td-active-job-46" class="td-run is-user td-is-running is-running" data-task-status="running">
                <div class="td-tally"><span class="td-tally-summary" data-live-tally="processed"><span class="td-summary-line">0 of 10 processed</span></span></div>
                <div class="progress progress--sm" data-live-bar="changed"><div class="progress__segment td-breakdown-ok" style="width: 0%"></div><div class="progress__segment td-breakdown-neutral" style="width: 0%"></div><div class="progress__segment td-breakdown-fail" style="width: 0%"></div><div class="progress__segment td-breakdown-skip" style="width: 0%"></div></div>
            </div>`;
        const counts = {done: 4, whole: 10, evaluated: 4, failed: 0, skipped: 0, changed: 0, matched: 1, would_change: 3};

        updateTaskActivityProgress({task_job_id: 45, status: 'running', percent: 40, message: 'x', result_counts: counts});
        updateTaskActivityProgress({task_job_id: 46, status: 'running', percent: 40, message: 'x', result_counts: counts});

        const width = (id, part) => /** @type {HTMLElement | null} */ (document.querySelector(`#td-active-job-${id} .td-breakdown-${part}`))?.style.width;
        expect([width(45, 'ok'), width(45, 'neutral')]).toEqual(['10%', '30%']);
        expect([width(46, 'ok'), width(46, 'neutral')]).toEqual(['30%', '10%']);
    });

    it('leaves a count the server drew alone when the card names no word for it or the run has ended', () => {
        activeResults.innerHTML = `
            <div id="td-active-job-42" class="td-run td-is-running is-running" data-task-status="running">
                <span class="td-progress-pct">10%</span>
                <div class="td-tally"><span class="td-tally-summary"><span class="td-summary-line">3 of 40 files modified</span></span></div>
            </div>
            <div id="td-active-job-43" class="td-run is-system td-is-running is-running" data-task-status="running">
                <span class="td-progress-pct">10%</span>
                <div class="td-tally"><span class="td-tally-summary" data-live-tally="checked"><span class="td-summary-line">7 of 9 checked</span></span></div>
            </div>`;

        updateTaskActivityProgress({task_job_id: 42, status: 'running', percent: 50, message: 'x', result_counts: {done: 20, whole: 40}});
        updateTaskActivityProgress({task_job_id: 43, status: 'completed', percent: 100, message: 'x', result_counts: {done: 9, whole: 9}});

        expect(document.querySelector('#td-active-job-42 .td-summary-line')?.textContent).toBe('3 of 40 files modified');
        expect(document.querySelector('#td-active-job-43 .td-summary-line')?.textContent).toBe('7 of 9 checked');
    });

    it('sweeps the active card bar while the run is queued and fills it once it runs', () => {
        activeResults.innerHTML = `
            <div id="td-active-job-42" class="td-run td-is-running is-running" data-task-status="running">
                <span class="td-progress-pct">0%</span>
                <div class="td-run-progress"><div class="progress"><div class="progress__fill" style="width: 0%"></div></div></div>
            </div>`;
        const bar = () => document.querySelector('#td-active-job-42 .progress');

        updateTaskActivityProgress({task_job_id: 42, status: 'queued', percent: 0});
        expect(bar()?.classList.contains('progress--busy')).toBe(true);

        updateTaskActivityProgress({task_job_id: 42, status: 'running', percent: 12});
        expect(bar()?.classList.contains('progress--busy')).toBe(false);
        expect(document.querySelector('#td-active-job-42 .progress__fill')?.style.width).toBe('12%');
    });

    it('refreshes history as well as Active Now when the job becomes terminal', () => {
        const historyResults = document.createElement('div');
        historyResults.id = 'td-history-results';
        dashboard.appendChild(historyResults);
        activeResults.innerHTML = `
            <div id="td-active-job-42" class="td-run td-is-running is-running" data-task-status="running">
                <span class="td-progress-pct">90%</span>
                <span class="td-run-status">Running</span>
                <div class="td-run-progress"><div class="progress"><div class="progress__fill" style="width: 90%"></div></div></div>
            </div>`;
        dashboard.insertAdjacentHTML('beforeend', `
            <div id="td-history-job-42" class="td-row td-is-running" data-task-status="running">
                <span class="td-row-status-text">Running</span>
                <div data-task-progress-fill style="width: 90%"></div>
                <span data-task-progress-label>90% complete</span>
            </div>`);

        updateTaskActivityProgress({task_job_id: 42, status: 'completed', percent: 100});

        expect(document.querySelector('#td-history-job-42 .td-row-status-text')?.textContent).toBe('Completed');
        expect(document.querySelector('#td-history-job-42 [data-task-progress-label]')?.textContent).toBe('Completed');
        expect(window.htmx.trigger).toHaveBeenCalledWith(historyResults, 'refresh');
        expect(window.htmx.trigger).toHaveBeenCalledWith(activeResults, 'refresh');
    });

    it('keeps the results the server drew when a finished run sends its last event again', () => {
        const historyResults = document.createElement('div');
        historyResults.id = 'td-history-results';
        dashboard.appendChild(historyResults);
        // The refresh after the first completed event already drew the row with its counts, and
        // the card is gone. A run sends a second completed event as its worker closes.
        dashboard.insertAdjacentHTML('beforeend', `
            <div id="td-history-job-42" class="td-row td-is-completed" data-task-status="completed">
                <span class="td-row-status-text">Completed</span>
                <span data-task-progress-label><span class="td-summary-line">6 checked</span><span class="td-summary-line">No samples</span></span>
            </div>`);

        updateTaskActivityProgress({task_job_id: 42, status: 'completed', percent: 100});

        expect(document.querySelector('#td-history-job-42 [data-task-progress-label]')?.textContent).toBe('6 checkedNo samples');
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });

    it('asks the server for the results of a run that ends while Active Now draws no card', () => {
        const historyResults = document.createElement('div');
        historyResults.id = 'td-history-results';
        activeResults.dataset.activeNow = 'off';
        dashboard.appendChild(historyResults);
        dashboard.insertAdjacentHTML('beforeend', `
            <div id="td-history-job-42" class="td-row td-is-running" data-task-status="running">
                <span class="td-row-status-text">Running</span>
                <div data-task-progress-fill style="width: 42%"></div>
                <span data-task-progress-label>42% complete</span>
            </div>`);

        updateTaskActivityProgress({task_job_id: 42, status: 'completed', percent: 100});

        expect(document.querySelector('#td-history-job-42 .td-row-status-text')?.textContent).toBe('Completed');
        expect(window.htmx.trigger).toHaveBeenCalledWith(historyResults, 'refresh');
    });

    it('refreshes history when a job finishes that was not yet in the list', () => {
        const historyResults = document.createElement('div');
        historyResults.id = 'td-history-results';
        dashboard.appendChild(historyResults);

        updateTaskActivityProgress({task_job_id: 7, status: 'completed', percent: 100});

        expect(window.htmx.trigger).toHaveBeenCalledWith(historyResults, 'refresh');
        expect(window.htmx.trigger).toHaveBeenCalledWith(activeResults, 'refresh');
    });

    it('loads the active-card region once a progress event arrives for a job not yet rendered', () => {
        updateTaskActivityProgress({task_job_id: 99, status: 'queued', percent: 0});

        expect(window.htmx.trigger).toHaveBeenCalledTimes(1);
        expect(window.htmx.trigger).toHaveBeenCalledWith(activeResults, 'refresh');
    });

    // The rule: a run that waits for its start time has its card drawn
    // hidden, so its start, or a change that brings it forward, reads Active Now again, which
    // shows the card at once.
    it('reads Active Now again for an event of a run that waits for its start time', () => {
        activeResults.innerHTML = `
            <div id="td-active-job-42" class="td-run td-is-queued is-queued" data-task-status="queued" data-task-active-card hidden data-task-waits-for-start>
                <span class="td-progress-pct">0%</span>
            </div>`;

        updateTaskActivityProgress({task_job_id: 42, status: 'queued', percent: 0, message: 'Starts now, because a change you made left work for it.'});

        expect(window.htmx.trigger).toHaveBeenCalledWith(activeResults, 'refresh');
    });

    // A run that goes back to the queue may wait for a start time now, which only the server can
    // tell, so its card is read again and leaves while it waits.
    it('reads Active Now again when a working run goes back to the queue', () => {
        activeResults.innerHTML = `
            <div id="td-active-job-42" class="td-run td-is-running is-running" data-task-status="running" data-task-active-card>
                <span class="td-progress-pct">40%</span>
            </div>`;

        updateTaskActivityProgress({task_job_id: 42, status: 'queued', percent: 0});

        expect(window.htmx.trigger).toHaveBeenCalledWith(activeResults, 'refresh');
    });

    // 690 1: a run that waits behind another run, whose start a repeated folder notification moves
    // later, may wait for its start time now, so its card is read again and leaves while it waits.
    it('reads Active Now again when the start of a queued run moves later', () => {
        activeResults.innerHTML = `
            <div id="td-active-job-42" class="td-run td-is-queued is-queued" data-task-status="queued" data-task-active-card>
                <span class="td-progress-pct">0%</span>
            </div>`;

        updateTaskActivityProgress({task_job_id: 42, status: 'queued', percent: 0, message: 'Job queued.', start_moved: true});

        expect(window.htmx.trigger).toHaveBeenCalledWith(activeResults, 'refresh');
    });

    // A run that waits behind another run keeps its card, and its events change it in place.
    it('leaves the card of a run that waits behind another run in place', () => {
        activeResults.innerHTML = `
            <div id="td-active-job-42" class="td-run td-is-queued is-queued" data-task-status="queued" data-task-active-card>
                <span class="td-progress-pct">0%</span>
            </div>`;

        updateTaskActivityProgress({task_job_id: 42, status: 'queued', percent: 0, message: 'Waiting for Library Scan #7 to finish.'});

        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });
});

describe('active-card note', () => {
    /** @type {HTMLDivElement} */
    let dashboard;

    /**
     * @param {{status?: string, lastEventAt?: number|null}} options
     * @returns {HTMLElement}
     */
    function card({status = 'running', lastEventAt = Date.now()} = {}) {
        dashboard.innerHTML = `
            <div id="td-active-results">
                <div id="td-active-job-42" class="td-run" data-task-active-card
                     data-task-status="${status}"
                     ${lastEventAt === null ? '' : `data-task-last-event-at="${lastEventAt}"`}>
                    <span class="td-progress-pct">42%</span>
                    <span class="td-run-status">Running</span>
                    <div class="td-run-progress"><div class="progress"><div class="progress__fill"></div></div></div>
                    <span class="td-detail-value is-log">Reading 3,494 titles again from Jellyfin.</span>
                    <div class="td-detail-row" data-task-stale-marker hidden>
                        <span class="td-detail-label">Note</span>
                        <span class="td-detail-value is-sentence td-log-stale" data-task-stale-text></span>
                    </div>
                </div>
            </div>`;
        return /** @type {HTMLElement} */ (document.getElementById('td-active-job-42'));
    }

    /** @returns {{hidden: boolean, text: string}} */
    function note() {
        const marker = /** @type {HTMLElement} */ (document.querySelector('[data-task-stale-marker]'));
        return {hidden: marker.hidden, text: marker.querySelector('[data-task-stale-text]')?.textContent ?? ''};
    }

    beforeEach(() => {
        window.htmx = {trigger: vi.fn()};
        dashboard = document.createElement('div');
        dashboard.id = 'task-activity-content';
        document.body.appendChild(dashboard);
        window.appState._taskStalenessTimer = null;
    });

    afterEach(() => {
        stopTaskStalenessWatch();
        dashboard.remove();
    });

    it('says nothing while the line still changes', () => {
        card({lastEventAt: Date.now() - 5000});

        markStaleTaskCards();

        expect(note()).toEqual({hidden: true, text: ''});
    });

    it('says how long ago the line changed once it stood still and no pulse was heard', () => {
        // It fires on the absence of changes, so it covers a silence nobody anticipated,
        // including a dead EventSource, which no server-side pulse can report on.
        card({lastEventAt: Date.now() - 240000});

        markStaleTaskCards();

        expect(note()).toEqual({hidden: false, text: 'Its line last changed 4 minutes ago.'});
    });

    it('says the run is still working while its worker pulses that it works', () => {
        // On the live server on 2026-11-28 a card said "no update for 3m" while Sync Recent
        // Changes read thousands of titles, and a person took the run for hung.
        const now = Date.now();
        card({lastEventAt: now - 185000});

        updateTaskWorkerPulse({task_job_id: 42, worker: 'working', quiet_seconds: 3}, now);

        expect(note()).toEqual({hidden: false, text: 'This run is still working, although its line last changed 3 minutes ago.'});
    });

    it('says the run may be stuck and what to do once its worker has written nothing for the silent limit', () => {
        const now = Date.now();
        card({lastEventAt: now - 1000000});

        updateTaskWorkerPulse({task_job_id: 42, worker: 'silent', quiet_seconds: 960}, now);

        expect(note()).toEqual({
            hidden: false,
            text: 'This run may be stuck, because its worker has written nothing for 16 minutes. You can end it with the Cancel button on this card.',
        });
    });

    it('says the run may be stuck at once when its worker process is stopped', () => {
        const now = Date.now();
        card({lastEventAt: now - 10000});

        updateTaskWorkerPulse({task_job_id: 42, worker: 'stopped', quiet_seconds: 10}, now);

        expect(note()).toEqual({
            hidden: false,
            text: 'This run may be stuck, because its worker process is stopped and runs no code. You can end it with the Cancel button on this card.',
        });
    });

    it('says the run may be stuck at once when its worker process is gone', () => {
        const now = Date.now();
        card({lastEventAt: now - 10000});

        updateTaskWorkerPulse({task_job_id: 42, worker: 'gone', quiet_seconds: 10}, now);

        expect(note()).toEqual({
            hidden: false,
            text: 'This run may be stuck, because its worker process is no longer running. You can end it with the Cancel button on this card.',
        });
    });

    // On guest 565 on 2026-11-28 a queued run said "Its line last changed 5 minutes ago." while it
    // waited behind a running one, which is how a queued run is meant to spend its time.
    it('says nothing on a queued card, which has no worker yet', () => {
        const now = Date.now();
        card({status: 'queued', lastEventAt: now - 300000});

        markStaleTaskCards(now);

        expect(note()).toEqual({hidden: true, text: ''});
    });

    it('stops trusting a pulse that no newer pulse followed', () => {
        const now = Date.now();
        card({lastEventAt: now - 300000});
        updateTaskWorkerPulse({task_job_id: 42, worker: 'working', quiet_seconds: 3}, now - 61000);

        markStaleTaskCards(now);

        expect(note().text).toBe('Its line last changed 5 minutes ago.');
    });

    // On guest 565 on 2026-11-28 the reaper marked a run failed 19 s after its worker was killed,
    // and the duty, which pulses only started runs, sent no pulse after that, while the card
    // stayed until the page was loaded again.
    it('keeps saying a gone worker may be stuck after the pulses stop, because a gone process never comes back', () => {
        const now = Date.now();
        card({lastEventAt: now - 960000});
        updateTaskWorkerPulse({task_job_id: 42, worker: 'gone', quiet_seconds: 1}, now - 120000);

        markStaleTaskCards(now);

        expect(note().text).toBe('This run may be stuck, because its worker process is no longer running. You can end it with the Cancel button on this card.');
    });

    it('ignores a pulse for another run or with an unknown word', () => {
        const now = Date.now();
        card({lastEventAt: now - 240000});

        updateTaskWorkerPulse({task_job_id: 41, worker: 'gone', quiet_seconds: 1}, now);
        updateTaskWorkerPulse({task_job_id: 42, worker: 'hung', quiet_seconds: 1}, now);
        markStaleTaskCards(now);

        expect(note().text).toBe('Its line last changed 4 minutes ago.');
    });

    it('writes long stretches in hours and minutes', () => {
        const now = Date.now();
        card({lastEventAt: now - (3600 + 300) * 1000});
        updateTaskWorkerPulse({task_job_id: 42, worker: 'working', quiet_seconds: 1}, now);

        expect(note().text).toBe('This run is still working, although its line last changed 1 hour and 5 minutes ago.');
    });

    it('never rewrites the log line itself', () => {
        // The message is the server's last word. The note is the browser saying how long ago
        // it was said. A different claim, in a different element.
        card({lastEventAt: Date.now() - 240000});

        markStaleTaskCards();

        expect(document.querySelector('.td-detail-value.is-log')?.textContent).toBe('Reading 3,494 titles again from Jellyfin.');
    });

    it('clears the note as soon as the line changes', () => {
        card({lastEventAt: Date.now() - 240000});
        markStaleTaskCards();
        expect(note().hidden).toBe(false);

        updateTaskActivityProgress({task_job_id: 42, status: 'running', percent: 42, message: 'Reading titles again from Jellyfin: 1,500 of 3,494.'});

        expect(note()).toEqual({hidden: true, text: ''});
    });

    it('keeps the note when an event changes nothing on the card', () => {
        // The note says how long ago the line changed, and whether the run still works comes
        // from the worker's pulse, so an event that repeats the line is not news.
        card({lastEventAt: Date.now() - 240000});
        markStaleTaskCards();

        updateTaskActivityProgress({task_job_id: 42, status: 'running', percent: 42, message: 'Reading 3,494 titles again from Jellyfin.'});

        expect(note().text).toBe('Its line last changed 4 minutes ago.');
    });

    it('keeps saying a gone worker may be stuck when its line changes', () => {
        const now = Date.now();
        card({lastEventAt: now - 10000});
        updateTaskWorkerPulse({task_job_id: 42, worker: 'gone', quiet_seconds: 10}, now);

        updateTaskActivityProgress({task_job_id: 42, status: 'running', percent: 43, message: 'Waiting for /media to answer.'});

        expect(note().text).toContain('its worker process is no longer running');
    });

    it('does not call a finished card stale', () => {
        // A completed job is not silent, it is done. Marking it would train the eye to
        // ignore the note on the cards where it means something.
        card({status: 'completed', lastEventAt: Date.now() - 600000});
        updateTaskWorkerPulse({task_job_id: 42, worker: 'gone', quiet_seconds: 600});

        markStaleTaskCards();

        expect(note().hidden).toBe(true);
    });

    it('says nothing about a card that has never reported a timestamp', () => {
        card({lastEventAt: null});

        markStaleTaskCards();

        expect(note().hidden).toBe(true);
    });

    it('runs no interval when the dashboard is not on the page', () => {
        dashboard.remove();

        startTaskStalenessWatch();

        expect(window.appState._taskStalenessTimer).toBeNull();
    });

    it('stops sweeping once the dashboard leaves the page', () => {
        vi.useFakeTimers();
        try {
            card();
            startTaskStalenessWatch();
            expect(window.appState._taskStalenessTimer).not.toBeNull();

            dashboard.remove();
            vi.advanceTimersByTime(20000);

            expect(window.appState._taskStalenessTimer).toBeNull();
        } finally {
            vi.useRealTimers();
        }
    });
});

describe('openDashboardJobFromQuery()', () => {
    /** @type {string} */
    let originalSearch;

    beforeEach(() => {
        originalSearch = window.location.search;
        window.htmx = {ajax: vi.fn()};
        document.body.innerHTML = '<div id="task-log-modal-anchor"></div>';
    });

    afterEach(() => {
        document.body.innerHTML = '';
        delete window.htmx;
        window.history.replaceState({}, '', originalSearch === '' ? '/' : originalSearch);
    });

    it('opens the monitor for ?job=N', () => {
        window.history.replaceState({}, '', '/tasks?job=42');
        openDashboardJobFromQuery();

        expect(window.htmx.ajax).toHaveBeenCalledWith('GET', '/partials/task-monitor/42', {
            target: '#task-log-modal-anchor',
            swap: 'innerHTML',
        });
    });

    it('does nothing without a job query param', () => {
        window.history.replaceState({}, '', '/tasks');
        openDashboardJobFromQuery();

        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });
});

describe('running card elapsed time', () => {
    /** @type {HTMLDivElement} */
    let dashboard;

    /**
     * @param {{status?: string, seconds?: number|null, text?: string}} options
     * @returns {HTMLElement}
     */
    function card({status = 'running', seconds = 189, text = '3m 9s elapsed'} = {}) {
        dashboard.innerHTML = `
            <div id="td-active-results">
                <div id="td-active-job-42" class="td-run" data-task-active-card
                     data-task-status="${status}" data-task-last-event-at="${Date.now()}"
                     ${seconds === null ? '' : `data-task-elapsed-seconds="${seconds}"`}>
                    <span class="td-progress-pct">42%</span>
                    <span class="td-progress-elapsed">${text}</span>
                    <span class="td-run-status">Running</span>
                    <div class="td-run-progress"><div class="progress"><div class="progress__fill"></div></div></div>
                    <span class="td-detail-value is-log">Reading titles.</span>
                </div>
            </div>`;
        return /** @type {HTMLElement} */ (document.getElementById('td-active-job-42'));
    }

    const elapsed = () => document.querySelector('.td-progress-elapsed')?.textContent ?? '';

    beforeEach(() => {
        vi.useFakeTimers();
        window.htmx = {trigger: vi.fn(), ajax: vi.fn()};
        window.fetch = vi.fn();
        dashboard = document.createElement('div');
        dashboard.id = 'task-activity-content';
        document.body.appendChild(dashboard);
        window.appState._taskStalenessTimer = null;
        window.appState._taskElapsedTimer = null;
    });

    afterEach(() => {
        stopTaskStalenessWatch();
        dashboard.remove();
        vi.useRealTimers();
    });

    it('counts up every second from the run start, with no request to the server', () => {
        // The time counts on in the browser, so a run with no progress still shows how long it has run, beside a
        // note that says how long ago its line changed.
        card({seconds: 189});
        startTaskStalenessWatch();
        expect(elapsed()).toBe('3m 9s elapsed');

        vi.advanceTimersByTime(1000);
        expect(elapsed()).toBe('3m 10s elapsed');
        vi.advanceTimersByTime(5 * 60 * 1000);
        expect(elapsed()).toBe('8m 10s elapsed');

        expect(window.htmx.trigger).not.toHaveBeenCalled();
        expect(window.htmx.ajax).not.toHaveBeenCalled();
        expect(window.fetch).not.toHaveBeenCalled();
    });

    it('stops when the run ends', () => {
        card({seconds: 30});
        startTaskStalenessWatch();
        vi.advanceTimersByTime(2000);
        expect(elapsed()).toBe('32s elapsed');

        updateTaskActivityProgress({task_job_id: 42, status: 'completed', percent: 100});
        vi.advanceTimersByTime(60000);

        expect(elapsed()).toBe('32s elapsed');
    });

    it('waits while queued and counts from the moment the run starts', () => {
        card({status: 'queued', seconds: null, text: 'Waiting…'});
        startTaskStalenessWatch();
        vi.advanceTimersByTime(3000);
        expect(elapsed()).toBe('Waiting…');

        updateTaskActivityProgress({task_job_id: 42, status: 'running', percent: 0});
        vi.advanceTimersByTime(5000);

        expect(elapsed()).toBe('5s elapsed');
    });

    it('counts on when the clock of the PC is set back during a run', () => {
        // A clock that is set back an hour would put the start in the future, and the card stood at "0s elapsed"
        // until the clock had passed the start again.
        card({seconds: 189});
        startTaskStalenessWatch();
        vi.advanceTimersByTime(1000);
        expect(elapsed()).toBe('3m 10s elapsed');

        vi.setSystemTime(Date.now() - 60 * 60 * 1000);
        vi.advanceTimersByTime(2000);
        expect(elapsed()).toBe('3m 12s elapsed');

        vi.setSystemTime(Date.now() - 5000);
        vi.advanceTimersByTime(60 * 1000);
        expect(elapsed()).toBe('4m 12s elapsed');
    });

    it('counts the time the PC slept, during which no timer ran', () => {
        card({seconds: 189});
        startTaskStalenessWatch();
        vi.advanceTimersByTime(1000);

        // The clock is two hours on and no second was counted in between.
        vi.setSystemTime(Date.now() + 2 * 60 * 60 * 1000);
        vi.advanceTimersByTime(1000);

        expect(elapsed()).toBe('2h 03m elapsed');
    });

    it('writes the time as the server does, in seconds, then minutes and seconds, then hours and minutes', () => {
        expect([59, 60, 3599, 3600, 7322].map((seconds) => elapsedLabel(seconds * 1000))).toEqual([
            '59s elapsed', '1m 0s elapsed', '59m 59s elapsed', '1h 00m elapsed', '2h 02m elapsed',
        ]);
    });
});

describe('Active Now delays', () => {
    let originalHtmx;
    /** @type {HTMLDivElement} */
    let dashboard;
    /** @type {HTMLDivElement} */
    let activeResults;

    beforeEach(() => {
        vi.useFakeTimers();
        originalHtmx = window.htmx;
        window.htmx = { trigger: vi.fn() };
        dashboard = document.createElement('div');
        dashboard.id = 'task-activity-content';
        activeResults = document.createElement('div');
        activeResults.id = 'td-active-results';
        dashboard.appendChild(activeResults);
        document.body.appendChild(dashboard);
        window.appState._lastTaskActivityRefreshAt = 0;
        window.appState._taskActivityRefreshTrailingTimer = null;
    });

    afterEach(() => {
        dashboard.remove();
        vi.clearAllTimers();
        vi.useRealTimers();
        window.appState._activeNowChangeTimer = null;
        window.appState._taskActivityRefreshTrailingTimer = null;
        window.htmx = originalHtmx;
    });

    it('reads Active Now again when its next card shows or leaves, and not before', () => {
        activeResults.dataset.taskNextChangeMs = '4000';

        scheduleActiveNowChange();
        vi.advanceTimersByTime(3999);
        expect(window.htmx.trigger).not.toHaveBeenCalled();

        vi.advanceTimersByTime(1);
        expect(window.htmx.trigger).toHaveBeenCalledWith(activeResults, 'refresh');
    });

    it('keeps one wait, the one the region drawn last asks for', () => {
        activeResults.dataset.taskNextChangeMs = '4000';
        scheduleActiveNowChange();
        activeResults.dataset.taskNextChangeMs = '0';
        scheduleActiveNowChange();

        vi.advanceTimersByTime(10000);
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });

    // Every swap on the page asks again, also a swap of the history, so a wait for a start time
    // hours away must not start over each time, or the card would not show when it is due.
    it('keeps the pending wait when a later swap asks for the same one', () => {
        activeResults.dataset.taskNextChangeMs = '4000';
        scheduleActiveNowChange();
        vi.advanceTimersByTime(3000);
        scheduleActiveNowChange();

        vi.advanceTimersByTime(1000);
        expect(window.htmx.trigger).toHaveBeenCalledWith(activeResults, 'refresh');
    });

    it('asks for no card while Active Now is turned off', () => {
        activeResults.dataset.activeNow = 'off';

        updateTaskActivityProgress({task_job_id: 77, status: 'running', percent: 5});
        vi.advanceTimersByTime(1000);

        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });
});

describe('scheduleStartTimeReads()', () => {
    let originalHtmx;

    beforeEach(() => {
        vi.useFakeTimers();
        originalHtmx = window.htmx;
        window.htmx = {trigger: vi.fn()};
    });

    afterEach(() => {
        document.body.innerHTML = '';
        scheduleStartTimeReads();
        vi.useRealTimers();
        window.htmx = originalHtmx;
    });

    // A region that leaves out a run that waits for its start time is read again when that run
    // starts, because a run a concurrency limit then holds sends no event.
    it('reads a region again when the first run that waits for its start time starts', () => {
        document.body.innerHTML = '<span id="topbar-task-count" data-next-start-ms="600000"></span>';

        scheduleStartTimeReads();
        vi.advanceTimersByTime(599_999);
        expect(window.htmx.trigger).not.toHaveBeenCalled();

        vi.advanceTimersByTime(1);
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('topbar-task-count'), START_TIME_CAME_EVENT);
        expect(START_TIME_CAME_EVENT).toBe('run-start-time-came');
    });

    it('keeps one wait for each region, the one it named last', () => {
        document.body.innerHTML = '<span id="topbar-task-count" data-next-start-ms="600000"></span>';
        scheduleStartTimeReads();
        document.getElementById('topbar-task-count')?.setAttribute('data-next-start-ms', '1000');
        scheduleStartTimeReads();

        vi.advanceTimersByTime(1000);
        expect(window.htmx.trigger).toHaveBeenCalledTimes(1);
        vi.advanceTimersByTime(600_000);
        expect(window.htmx.trigger).toHaveBeenCalledTimes(1);
    });

    // Every swap on the page sets the waits, so a swap of another region must not start a wait
    // over, or a start hours away would move later with each swap and never come.
    it('keeps the pending wait when a later swap finds the same start', () => {
        document.body.innerHTML = '<span id="topbar-task-count" data-next-start-ms="171000"></span>';
        scheduleStartTimeReads();
        vi.advanceTimersByTime(170_000);
        scheduleStartTimeReads();

        vi.advanceTimersByTime(1000);
        expect(window.htmx.trigger).toHaveBeenCalledTimes(1);
    });

    it('clears the wait of a region that names no start any more', () => {
        document.body.innerHTML = '<span id="topbar-task-count" data-next-start-ms="1000"></span>';
        scheduleStartTimeReads();
        document.getElementById('topbar-task-count')?.removeAttribute('data-next-start-ms');
        scheduleStartTimeReads();

        vi.advanceTimersByTime(5000);
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });
});
