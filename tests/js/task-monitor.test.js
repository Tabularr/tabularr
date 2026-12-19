/**
 * Tests for task-monitor.js. The task monitor modal's client behavior.
 *
 * Mirrors: web/assets/js/app/task-monitor.js
 *
 * Each describe() pins a contract that a real, live-reproduced bug violated:
 * - computeEta → ETA must read the server's instant as UTC
 * - pagination → requests come from module state, never the rendered DOM
 * - applyRowHtml → replace-only, and hand swapped rows to htmx
 * - scheduleCoalescedRefresh → bursts collapse into one authoritative pull
 * - teardown → closing detaches everything; re-init never stacks listeners
 * - following live → a reader who scrolled away keeps their place; the rows still update
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {toast} from 'app/toast';
import {debugChannelOverride, enableDebugChannel, resetDebugChannels} from 'app/debug';
import {closeTaskMonitor} from 'app/task-monitor-actions';
import {resetMercureStreamForTests, startMercureStream} from 'app/mercure-stream';
import {installFakeSharedWorker, lastPort} from './support/fake-mercure-worker.js';
import {wireDeclarativeModalBackdropDismiss} from 'app/context-menus';
import {pushLayer} from 'app/escape-layers';
import {
    applySidePanelPreference,
    toggleSidePanel,
    applyViewPreferences,
    closeTaskMonitorModal,
    handleRetryResponse,
    handleRunForRealResponse,
    handleFoundFileChosen,
    handleUndoRenameResponse,
    handleUndoLockResponse,
    handleAllowAgainResponse,
    computeEta,
    destroyTaskMonitorModal,
    handleRestoreResponse,
    initTaskMonitor,
    scheduleCoalescedRefresh,
    setPage,
    setPageSize,
    setTab,
    toggleFilesMenu,
    toggleScopePaths,
} from 'app/task-monitor';

/** Build the minimal modal DOM the module reads through the dom registry. */
function buildModalFixture(jobId = '42', {page = 1, pageSize = 100, status = 'running'} = {}) {
    document.body.innerHTML = `
        <div id="task-log-modal-anchor"></div>
        <div class="modal-backdrop" id="task-monitor-modal" data-job-id="${jobId}">
            <div class="modal-content task-monitor-content">
                <button type="button" id="tm-side-toggle" aria-pressed="true"></button>
                <div class="tm-progress" id="task-monitor-progress"
                     data-job-id="${jobId}" data-job-status="${status}"
                     data-server-percent="10" data-started-at="">
                    <span id="task-monitor-progress-pct">10%</span>
                    <span id="task-monitor-progress-eta"></span>
                    <span id="task-monitor-progress-status" class="tm-progress-status"></span>
                    <div id="task-monitor-progress-log"></div>
                </div>
                <div id="tm-tabs">
                    <button class="chip is-active" data-tab="all" aria-selected="true"></button>
                    <button class="chip" data-tab="failed" aria-selected="false"></button>
                </div>
                <span class="tm-live-note" data-live-note hidden>Too fast to follow</span>
                <button type="button" id="tm-live" data-state="live"><span class="state-dot" data-live-dot></span><span data-live-label>Following Live</span></button>
                <input type="search" id="tmf-search-input" name="q" value="">
                <div id="task-monitor-stream">
                    <div id="task-monitor-inner">
                        <div id="tmr-page-meta" data-page="${page}" data-page-size="${pageSize}"></div>
                        <div id="tm-rows">
                            <table id="task-monitor-table">
                                <tbody id="task-monitor-files-body"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    `;
}

let actionsInstalled = false;

/**
 * Installs the click delegation once for the whole file, because each install adds its own
 * document listeners, and a second one would run every action twice on one click.
 */
async function installActionsOnce() {
    if (!actionsInstalled) {
        const {installActionDelegation} = await import('app/actions');
        installActionDelegation();
        actionsInstalled = true;
    }
}

/** Last URL passed to the mocked htmx.ajax. */
function lastAjaxUrl() {
    const calls = window.htmx.ajax.mock.calls;
    return calls.length > 0 ? String(calls[calls.length - 1][1]) : '';
}

beforeEach(() => {
    window.htmx = {
        ajax: vi.fn(),
        process: vi.fn(),
        trigger: vi.fn(),
        remove: vi.fn(),
        on: vi.fn(),
        find: vi.fn(),
    };
});

afterEach(() => {
    const modal = document.getElementById('task-monitor-modal');
    if (modal) {
        destroyTaskMonitorModal(modal, 'test-cleanup');
    }
    document.body.innerHTML = '';
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('computeEta()', () => {
    it('returns "" for a terminal status', () => {
        expect(computeEta(50, 'completed', '2026-07-07T00:00:00+00:00')).toBe('');
        expect(computeEta(50, 'failed', '2026-07-07T00:00:00+00:00')).toBe('');
    });

    it('returns "" at 0% and at 100%', () => {
        expect(computeEta(0, 'running', '2026-07-07T00:00:00+00:00')).toBe('');
        expect(computeEta(100, 'running', '2026-07-07T00:00:00+00:00')).toBe('');
    });

    it('returns "" for a missing or unparseable start time', () => {
        expect(computeEta(50, 'running', '')).toBe('');
        expect(computeEta(50, 'running', 'not-a-date')).toBe('');
    });

    it('reads the start instant as UTC, not local time', () => {
        // The regression: the server used to emit naive "Y-m-d H:i:s", which
        // Date.parse treats as LOCAL. Skewing elapsed (and so the ETA) by the
        // viewer's UTC offset. With an explicit-UTC instant the ETA is exact
        // regardless of the machine's timezone.
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-07-07T00:01:40Z')); // 100s after start
        // 100s elapsed at 50% => ~100s remaining.
        expect(computeEta(50, 'running', '2026-07-07T00:00:00+00:00')).toBe('~1m left');
    });

    it('formats seconds / minutes / hours at the boundaries', () => {
        vi.useFakeTimers();
        const start = '2026-07-07T00:00:00+00:00';

        // 59s elapsed at 50% => ~59s remaining.
        vi.setSystemTime(new Date('2026-07-07T00:00:59Z'));
        expect(computeEta(50, 'running', start)).toBe('~59s left');

        // 60s elapsed at 50% => ~60s remaining → minutes.
        vi.setSystemTime(new Date('2026-07-07T00:01:00Z'));
        expect(computeEta(50, 'running', start)).toBe('~1m left');

        // 3600s elapsed at 50% => ~3600s remaining → hours.
        vi.setSystemTime(new Date('2026-07-07T01:00:00Z'));
        expect(computeEta(50, 'running', start)).toBe('~1h left');
    });
});

describe('pagination requests come from module state', () => {
    it('sends the page the user asked for, not the page the DOM already shows', () => {
        // The meta stays at page 1 for the whole test: if the request derives
        // from it (the old bug) the URL will carry no page at all.
        buildModalFixture('42', {page: 1});
        initTaskMonitor('42', '');
        window.htmx.ajax.mockClear();

        setPage(1, true); // "Next" from page 1

        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(lastAjaxUrl()).toContain('page=2');
        expect(document.getElementById('tmr-page-meta').dataset.page).toBe('1');
    });

    it('sends page_size and resets to page 1 when the size changes', () => {
        buildModalFixture('42', {page: 1});
        initTaskMonitor('42', '');
        setPage(3, false);
        window.htmx.ajax.mockClear();

        setPageSize(25);

        const url = lastAjaxUrl();
        expect(url).toContain('page_size=25');
        expect(url).not.toContain('page=');
    });

    it('leaves the first page and its size to the server', () => {
        buildModalFixture('42', {page: 1});
        initTaskMonitor('42', '');

        const url = lastAjaxUrl();
        expect(url).not.toContain('page_size=');
        expect(url).not.toContain('page=');
    });

    it('sends every size the person picks, the server default too', () => {
        buildModalFixture('42', {page: 1});
        initTaskMonitor('42', '');
        window.htmx.ajax.mockClear();

        setPageSize(100);

        expect(lastAjaxUrl()).toContain('page_size=100');
    });

    it('carries the tab and the search', () => {
        buildModalFixture('42');
        initTaskMonitor('42', '');
        document.getElementById('tmf-search-input').value = 'foo';
        setTab('failed');
        window.htmx.ajax.mockClear();

        setPage(2, false);

        const url = lastAjaxUrl();
        expect(url).toContain('q=foo');
        expect(url).toContain('tab=failed');
        expect(url).toContain('page=2');
    });

    it('opens a tab from its first page and shows it selected at once', () => {
        buildModalFixture('42', {page: 3});
        initTaskMonitor('42', '');
        window.htmx.ajax.mockClear();

        setTab('failed');

        expect(lastAjaxUrl()).not.toContain('page=');
        expect(document.querySelector('[data-tab="failed"]').getAttribute('aria-selected')).toBe('true');
        expect(document.querySelector('[data-tab="all"]').classList.contains('is-active')).toBe(false);
    });
});

describe('refresh responses keep the latest filter', () => {
    let requests;

    beforeEach(() => {
        vi.useFakeTimers();
        requests = [];
        window.htmx.ajax.mockImplementation((method, path, options) => {
            const detail = {
                target: document.getElementById('task-monitor-inner'),
                elt: options.source,
                xhr: {},
                pathInfo: {requestPath: path},
            };
            requests.push(detail);
            document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail}));
        });
        buildModalFixture('42');
        initTaskMonitor('42', '');
    });

    function response(detail) {
        const event = new CustomEvent('htmx:beforeSwap', {detail, cancelable: true});
        document.body.dispatchEvent(event);
        return event;
    }

    function complete(detail, successful = true) {
        document.dispatchEvent(new CustomEvent('htmx:afterRequest', {detail: {...detail, successful}}));
    }

    /** A file list pull as the server renders it, with the failures box out of band. */
    function pull(rows, cause) {
        return `<div id="tmr-page-meta" data-page="1" data-page-size="100"></div>`
            + `<div class="tm-rows" id="tm-rows"><div class="tmr-list" id="task-monitor-files-body">${rows}</div></div>`
            + `<div class="tm-failures" id="tm-failures" hx-swap-oob="true"><span class="tm-failure-reason">${cause}</span></div>`;
    }

    function row(id, result) {
        return `<div class="tmr-row" id="tmr-row-${id}" data-media-file-id="${id}"><p class="tmr-detail-text">${result}</p>`
            + `<details class="tmr-fold"><summary>Output</summary><pre>exit 1</pre></details></div>`;
    }

    it('patches a pull in place, so an unchanged row keeps its node, a selection and an opened fold', () => {
        document.querySelector('#task-monitor-modal .task-monitor-content')
            .insertAdjacentHTML('afterbegin', '<div class="tm-failures" id="tm-failures" hidden></div>');
        const first = requests.at(-1);
        first.shouldSwap = true;
        first.serverResponse = pull(row(1, 'Failed: permission denied') + row(2, 'Processing'), 'Permission denied');
        response(first);
        complete(first);
        const kept = document.getElementById('tmr-row-1');
        const cause = document.querySelector('#tm-failures .tm-failure-reason');
        kept.querySelector('details').open = true;

        scheduleCoalescedRefresh('file-updated');
        vi.advanceTimersByTime(2000);
        const live = requests.at(-1);
        expect(live).not.toBe(first);
        const range = document.createRange();
        range.selectNodeContents(kept.querySelector('.tmr-detail-text'));
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);

        live.shouldSwap = true;
        live.serverResponse = pull(row(1, 'Failed: permission denied') + row(2, 'Failed: disk full') + row(3, 'Processing'), 'Permission denied');
        expect(response(live).defaultPrevented).toBe(false);

        expect(live.serverResponse).toBe('');
        expect(live.swapOverride).toBe('none');
        expect(document.getElementById('tmr-row-1')).toBe(kept);
        expect(kept.querySelector('details').open).toBe(true);
        expect(window.getSelection().toString()).toBe('Failed: permission denied');
        expect(document.querySelector('#tm-failures .tm-failure-reason')).toBe(cause);
        expect(document.getElementById('tm-failures').hasAttribute('hidden')).toBe(false);
        expect(document.getElementById('tm-failures').hasAttribute('hx-swap-oob')).toBe(false);
        expect(document.querySelector('#tmr-row-2 .tmr-detail-text').textContent).toBe('Failed: disk full');
        expect(document.querySelectorAll('#task-monitor-files-body .tmr-row')).toHaveLength(3);
    });

    it('keeps a retry\'s Open Task button across the pulls after it, which bring new failures', () => {
        const box = (failed) => `<div class="tm-failures" id="tm-failures" hx-swap-oob="true"><div class="tm-failures-head"><b>${failed} failed</b><span class="tm-failures-retried" data-retried></span></div></div>`;
        document.querySelector('#task-monitor-modal .task-monitor-content').insertAdjacentHTML('afterbegin', box(1).replace(' hx-swap-oob="true"', ''));
        handleRetryResponse({detail: {successful: true, xhr: {responseText: JSON.stringify({ok: true, data: {job_id: 77, retried_files: 3}})}}});
        const open = document.querySelector('#tm-failures [data-retried] button');
        expect(open.textContent).toBe('Open Task #77');

        const live = requests.at(-1);
        live.shouldSwap = true;
        live.serverResponse = '<div id="tmr-page-meta" data-page="1" data-page-size="100"></div><div class="tm-rows" id="tm-rows"></div>' + box(2);
        response(live);

        expect(document.querySelector('#tm-failures b').textContent).toBe('2 failed');
        expect(document.querySelector('#tm-failures [data-retried] button')).toBe(open);
    });

    it('leaves an out-of-band part alone while a confirmed request shields it, as HTMX does', () => {
        const footer = (button) => `<div class="task-monitor-footer" id="task-monitor-footer" hx-swap-oob="true">${button}</div>`;
        document.querySelector('#task-monitor-modal .task-monitor-content')
            .insertAdjacentHTML('beforeend', footer('<button type="button" data-hx-after-request="task-monitor.ran-for-real">Run for Real</button>').replace(' hx-swap-oob="true"', ''));
        const sent = document.querySelector('#task-monitor-footer button');
        const shield = (event) => {
            if (event.detail.target.contains(sent)) {
                event.detail.shouldSwap = false;
            }
        };
        document.body.addEventListener('htmx:oobBeforeSwap', shield, true);
        const live = requests.at(-1);
        live.shouldSwap = true;
        live.serverResponse = pull(row(1, 'Processing'), 'None') + footer('<button type="button" data-action="task-monitor.open-task" data-job-id="11">Open Task #11</button>');

        try {
            response(live);
        } finally {
            document.body.removeEventListener('htmx:oobBeforeSwap', shield, true);
        }

        expect(document.querySelector('#task-monitor-footer button')).toBe(sent);
        expect(sent.dataset.hxAfterRequest).toBe('task-monitor.ran-for-real');
        expect(sent.textContent).toBe('Run for Real');
        expect(document.querySelectorAll('#task-monitor-files-body .tmr-row')).toHaveLength(1);

        const next = requests.at(-1);
        next.shouldSwap = true;
        next.serverResponse = pull(row(1, 'Processing'), 'None') + footer('<button type="button" data-action="task-monitor.open-task" data-job-id="11">Open Task #11</button>');
        response(next);

        expect(document.querySelector('#task-monitor-footer button').textContent).toBe('Open Task #11');
    });

    it('holds a live pull while the reader selects text in the list and runs it once the selection clears', () => {
        const first = requests.at(-1);
        first.shouldSwap = true;
        first.serverResponse = pull(row(1, 'Failed: permission denied'), 'Permission denied');
        response(first);
        complete(first);
        const range = document.createRange();
        range.selectNodeContents(document.querySelector('#tmr-row-1 .tmr-detail-text'));
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
        const sent = requests.length;

        scheduleCoalescedRefresh('file-updated');
        vi.advanceTimersByTime(2000);
        expect(requests).toHaveLength(sent);

        window.getSelection().removeAllRanges();
        document.dispatchEvent(new Event('selectionchange'));
        vi.advanceTimersByTime(2000);
        expect(requests).toHaveLength(sent + 1);
    });

    it('rejects an older response before it can replace the rows or outcome chips', () => {
        const initial = requests.at(-1);
        setTab('failed');
        const failed = requests.at(-1);
        setTab('skipped');
        const skipped = requests.at(-1);

        expect(response(initial).defaultPrevented).toBe(true);
        expect(response(failed).defaultPrevented).toBe(true);
        expect(response(skipped).defaultPrevented).toBe(false);
        complete(skipped);
        expect(response(failed).defaultPrevented).toBe(true);
        scheduleCoalescedRefresh('file-updated');
        vi.advanceTimersByTime(2000);
        expect(lastAjaxUrl()).toContain('tab=skipped');
    });

    it('uses the stable list container as the HTMX request source', () => {
        expect(window.htmx.ajax.mock.calls.at(-1)[2].source).toBe(document.getElementById('task-monitor-inner'));
    });

    it('handles the promise rejection when a request is replaced', async () => {
        window.htmx.ajax.mockImplementationOnce(() => Promise.reject());

        setTab('failed');
        await Promise.resolve();
    });

    it('waits for a slow request before sending one trailing live refresh', () => {
        scheduleCoalescedRefresh('file-updated');
        vi.advanceTimersByTime(2000);
        scheduleCoalescedRefresh('next-file');
        vi.advanceTimersByTime(2000);
        expect(requests).toHaveLength(1);

        complete(requests[0]);
        vi.advanceTimersByTime(1500);
        expect(requests).toHaveLength(2);
    });

    it('does not let an aborted request release the newer request', () => {
        const initial = requests.at(-1);
        setTab('failed');
        const failed = requests.at(-1);
        complete(initial, false);
        scheduleCoalescedRefresh('file-updated');
        vi.advanceTimersByTime(2000);
        expect(requests).toHaveLength(2);

        complete(failed, false);
        vi.advanceTimersByTime(1500);
        expect(requests).toHaveLength(3);
        expect(lastAjaxUrl()).toContain('tab=failed');
    });

    it('rejects a response from a closed modal after the same job reopens', () => {
        const initial = requests.at(-1);
        closeTaskMonitorModal('reopen');
        buildModalFixture('42');
        initTaskMonitor('42', '');

        expect(response(initial).defaultPrevented).toBe(true);
        expect(response(requests.at(-1)).defaultPrevented).toBe(false);
    });

    it('keeps the chosen tab when reconciling the server page clamp', () => {
        setTab('failed');
        const meta = document.getElementById('tmr-page-meta');
        meta.dataset.tab = 'all';
        meta.dataset.page = '2';
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: requests.at(-1)}));
        complete(requests.at(-1));
        scheduleCoalescedRefresh('file-updated');
        vi.advanceTimersByTime(2000);

        expect(lastAjaxUrl()).toContain('tab=failed');
        expect(lastAjaxUrl()).toContain('page=2');
    });
});

describe('scheduleCoalescedRefresh()', () => {
    it('collapses a burst of triggers into a single pull', () => {
        vi.useFakeTimers();
        buildModalFixture('42');
        initTaskMonitor('42', '');
        window.htmx.ajax.mockClear();

        scheduleCoalescedRefresh('a');
        scheduleCoalescedRefresh('b');
        scheduleCoalescedRefresh('c');

        expect(window.htmx.ajax).not.toHaveBeenCalled();
        vi.advanceTimersByTime(2000);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
    });

    it('does not fire after the modal is destroyed', () => {
        vi.useFakeTimers();
        buildModalFixture('42');
        initTaskMonitor('42', '');
        scheduleCoalescedRefresh('pending');
        window.htmx.ajax.mockClear();

        destroyTaskMonitorModal(document.getElementById('task-monitor-modal'), 'test');
        vi.advanceTimersByTime(5000);

        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });
});

describe('the file in flight', () => {
    it('pulls the list once for each new file a progress event names', () => {
        vi.useFakeTimers();
        buildModalFixture('42');
        initTaskMonitor('42', '');
        // Past the first fallback poll tick, so the next one lands after the last check.
        vi.advanceTimersByTime(5000);
        window.htmx.ajax.mockClear();
        const progress = (id) => window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 20, status: 'running', current_media_file_id: id},
        }));

        progress(7);
        vi.advanceTimersByTime(1600);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);

        progress(7);
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 21, status: 'running'},
        }));
        vi.advanceTimersByTime(1600);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);

        progress(8);
        vi.advanceTimersByTime(1600);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(2);
    });
});

describe('restore', () => {
    it('shows the structured error from the file restore endpoint', () => {
        const toastSpy = vi.spyOn(toast, 'error');
        handleRestoreResponse({detail: {successful: false, xhr: {
            responseText: JSON.stringify({ok: false, error: {code: 'restore_failed', message: 'The original file is unavailable.', meta: {}}}),
        }}}, 7);

        expect(toastSpy).toHaveBeenCalledWith('The original file is unavailable.');
    });

    it('pulls the file list from the server after a successful restore', () => {
        // Regression: the handler fired htmx.trigger(#task-monitor-inner,
        // "refresh"). That div is only ever a swap TARGET. It declares no
        // hx-get and no hx-trigger. So the event reached nothing and the row's
        // server-side state was never re-read. The local opacity fade below hid
        // it, and the fallback poll only runs while the job is non-terminal,
        // which a job you can restore from never is.
        vi.useFakeTimers();
        buildModalFixture('42', {status: 'completed'});
        initTaskMonitor('42', '');
        document.getElementById('task-monitor-files-body').innerHTML =
            '<tr id="tmr-row-7"><td>file</td></tr>';
        window.htmx.ajax.mockClear();

        handleRestoreResponse({detail: {successful: true}}, 7);
        vi.advanceTimersByTime(2000);

        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(lastAjaxUrl()).toContain('/partials/task-monitor/42/files');
    });

    it('closes its menu and marks the row restoring until the restore task ends, then reads the row again', () => {
        vi.useFakeTimers();
        buildModalFixture('42', {status: 'completed'});
        initTaskMonitor('42', '');
        document.getElementById('task-monitor-files-body').innerHTML =
            '<div class="tmr-row" id="tmr-row-7"><div class="tmr-result">Converted</div>'
            + '<button id="b7" aria-controls="m7" aria-expanded="false"></button>'
            + '<div id="m7" class="tmr-files-panel" hidden><button class="tmr-restore-btn" hx-post="/ui/files/7/restore"></button></div></div>';
        toggleFilesMenu(document.getElementById('b7'));
        expect(document.getElementById('m7').hidden).toBe(false);

        handleRestoreResponse({detail: {successful: true, xhr: {responseText: JSON.stringify({ok: true, data: {job_id: 90}})}}}, 7);

        expect(document.getElementById('m7').hidden).toBe(true);
        expect(document.querySelector('#tmr-row-7 [data-restoring-mark]').textContent).toContain('Restoring the original');
        expect(document.querySelector('#tmr-row-7 .tmr-restore-btn').getAttribute('aria-disabled')).toBe('true');

        // A pull that lands before the restore ends keeps the mark.
        document.getElementById('task-monitor-files-body').innerHTML =
            '<div class="tmr-row" id="tmr-row-7"><div class="tmr-result">Converted</div></div>';
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: document.getElementById('task-monitor-inner')}}));
        expect(document.querySelector('#tmr-row-7 [data-restoring-mark]')).not.toBeNull();

        vi.advanceTimersByTime(2000);
        window.htmx.ajax.mockClear();
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: {task_job_id: '90', status: 'completed', percent: 100}}));
        vi.advanceTimersByTime(2000);
        expect(lastAjaxUrl()).toContain('/partials/task-monitor/42/files');

        // The server's mark replaces the restoring one.
        document.getElementById('task-monitor-files-body').innerHTML =
            '<div class="tmr-row" id="tmr-row-7"><div class="tmr-result">Converted</div><div data-restored-mark>Original restored</div></div>';
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: document.getElementById('task-monitor-inner')}}));
        expect(document.querySelector('#tmr-row-7 [data-restoring-mark]')).toBeNull();
    });

    it('does not pull the file list when the restore failed', () => {
        vi.useFakeTimers();
        buildModalFixture('42', {status: 'completed'});
        initTaskMonitor('42', '');
        window.htmx.ajax.mockClear();

        handleRestoreResponse({detail: {successful: false, xhr: {responseText: '{}'}}}, 7);
        vi.advanceTimersByTime(2000);

        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });
});

describe('the count beside the percent', () => {
    /** Adds the count the server draws for a running run that counts files, as `0 of 0` hidden before its first count. */
    function addCounts(done, whole, hidden = false) {
        document.getElementById('task-monitor-progress').insertAdjacentHTML('afterbegin', `
            <span class="tm-progress-counts" data-live-counts data-noun-one="file" data-noun-many="files"${hidden ? ' hidden' : ''}>
                <strong data-live-done>${done}</strong> of <strong data-live-whole>${whole}</strong> <span data-live-noun>files</span>
            </span>`);
    }
    const counts = () => document.querySelector('.tm-progress-counts')?.textContent.replace(/\s+/g, ' ').trim();

    it('moves with each push of the run, counting the skipped files as done, and never back', () => {
        buildModalFixture('42');
        addCounts(0, 0, true);
        initTaskMonitor('42', '');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 40, status: 'running', result_counts: {done: 4, whole: 1200, evaluated: 3, failed: 1, skipped: 2, changed: 1, matched: 0, would_change: 0}},
        }));
        expect(counts()).toBe('6 of 1,200 files');
        expect(document.querySelector('.tm-progress-counts')?.hasAttribute('hidden')).toBe(false);

        // A pull drew a later count, so a push that the pull overtook leaves it.
        document.querySelector('[data-live-done]').textContent = '9';
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 41, status: 'running', result_counts: {done: 7, whole: 1200, evaluated: 6, failed: 1, skipped: 1, changed: 1, matched: 0, would_change: 0}},
        }));
        expect(counts()).toBe('9 of 1,200 files');
    });

    it('names one file in the singular', () => {
        buildModalFixture('42');
        addCounts(0, 0, true);
        initTaskMonitor('42', '');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 50, status: 'running', result_counts: {done: 0, whole: 1, evaluated: 0, failed: 0, skipped: 0, changed: 0, matched: 0, would_change: 0}},
        }));
        expect(counts()).toBe('0 of 1 file');
    });

    it('leaves a count the server drew without a live mark', () => {
        buildModalFixture('42');
        document.getElementById('task-monitor-progress').insertAdjacentHTML('afterbegin', '<span class="tm-progress-counts"><strong>3</strong> of <strong>40</strong> seasons</span>');
        initTaskMonitor('42', '');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 50, status: 'running', result_counts: {done: 20, whole: 400, evaluated: 20, failed: 0, skipped: 0, changed: 0, matched: 0, would_change: 0}},
        }));
        expect(counts()).toBe('3 of 40 seasons');
    });
});

describe('teardown', () => {
    it('stops applying progress events after close', () => {
        buildModalFixture('42');
        initTaskMonitor('42', '');
        const pct = document.getElementById('task-monitor-progress-pct');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 55, status: 'running'},
        }));
        expect(pct.textContent).toBe('55%');

        closeTaskMonitorModal('test');

        // The modal is gone; a late event must not resurrect or mutate anything.
        buildModalFixture('42');
        const pct2 = document.getElementById('task-monitor-progress-pct');
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 77, status: 'running'},
        }));
        expect(pct2.textContent).toBe('10%');
    });

    it('applies an event exactly once when a reopen follows a teardown-less close', () => {
        // Regression: init used to clear the installed-flag without unbinding,
        // orphaning the old listener (its reference was then overwritten, so it
        // could never be removed). Every such reopen stacked another handler
        // and one event got applied twice. Reproduce the condition that made it
        // bite: the modal leaving the DOM *without* destroy running, which is
        // what the broken inline close handler used to do (and which makes
        // destroyTaskMonitorModal early-return on !isConnected).
        buildModalFixture('42');
        initTaskMonitor('42', '');
        document.getElementById('task-monitor-modal').remove();

        buildModalFixture('42');
        initTaskMonitor('42', '');

        // Count writes rather than compare values: two stacked handlers apply
        // the *same* percent, so only the write count reveals the duplicate.
        const pct = document.getElementById('task-monitor-progress-pct');
        let writes = 0;
        let value = pct.textContent;
        Object.defineProperty(pct, 'textContent', {
            configurable: true,
            get: () => value,
            set: (v) => { writes++; value = v; },
        });

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 61, status: 'running'},
        }));

        expect(value).toBe('61%');
        expect(writes).toBe(1);
    });

    it('ignores progress events for a different job', () => {
        buildModalFixture('42');
        initTaskMonitor('42', '');
        const pct = document.getElementById('task-monitor-progress-pct');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '999', percent: 88, status: 'running'},
        }));

        expect(pct.textContent).toBe('10%');
    });
});

describe('fallback poll', () => {
    it('pulls while the job is live and push is down', () => {
        vi.useFakeTimers();
        buildModalFixture('42', {status: 'running'});
        initTaskMonitor('42', ''); // no mercure URL → push is down
        window.htmx.ajax.mockClear();

        vi.advanceTimersByTime(7000); // one 5s tick + the coalescing delay

        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(lastAjaxUrl()).toContain('/partials/task-monitor/42/files');
    });

    it('asks for the Stages card too, because no live update reaches it while push is down', () => {
        vi.useFakeTimers();
        buildModalFixture('42', {status: 'running'});
        initTaskMonitor('42', '');
        window.htmx.ajax.mockClear();

        vi.advanceTimersByTime(7000);

        expect(lastAjaxUrl()).toContain('stages=1');
    });

    it('leaves the Stages card to the live updates while push is up', () => {
        vi.useFakeTimers();
        window.mediaUiBootstrap = {mercure: {events: {}}};
        resetMercureStreamForTests();
        installFakeSharedWorker();
        startMercureStream('http://hub.test/.well-known/mercure?match=x');
        lastPort().reportLive(true);
        buildModalFixture('42', {status: 'running'});
        initTaskMonitor('42', 'http://hub.test/.well-known/mercure?match=/tasks/42/files');
        window.htmx.ajax.mockClear();

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', status: 'completed', percent: 100},
        }));
        vi.advanceTimersByTime(2000);

        expect(window.htmx.ajax).toHaveBeenCalled();
        expect(lastAjaxUrl()).not.toContain('stages=1');
    });

    it('stays silent on a terminal job', () => {
        // The gate must recognize every terminal status or a hub-down job that
        // ended on the missing one polls forever.
        for (const status of ['canceled', 'completed', 'failed']) {
            vi.useFakeTimers();
            buildModalFixture('42', {status});
            initTaskMonitor('42', '');
            window.htmx.ajax.mockClear();

            vi.advanceTimersByTime(15000);

            expect(window.htmx.ajax, status).not.toHaveBeenCalled();
            destroyTaskMonitorModal(document.getElementById('task-monitor-modal'), 'test');
        }
    });
});

describe('following the run live', () => {
    it('settles paused rows when the run ends without losing the scroll position', () => {
        vi.useFakeTimers();
        buildModalFixture('42');
        initTaskMonitor('42', '');
        const rows = document.getElementById('tm-rows');
        rows.scrollTop = 300;
        rows.dispatchEvent(new Event('scroll'));
        const detail = {target: document.getElementById('task-monitor-inner')};
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail}));
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', status: 'completed', percent: 100},
        }));
        vi.advanceTimersByTime(2000);
        expect(window.htmx.ajax.mock.calls.at(-1)[2].swap).toBe('innerHTML');
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail}));
        expect(rows.scrollTop).toBe(300);
    });

    it('centers the current file on its alphabetical page without pausing on its own scroll', () => {
        vi.useFakeTimers();
        buildModalFixture('42');
        initTaskMonitor('42', '');
        expect(lastAjaxUrl()).toContain('follow_live=1');
        const rows = document.getElementById('tm-rows');
        rows.dataset.currentMediaFileId = '7';
        rows.innerHTML = '<div data-media-file-id="7"></div>';
        Object.defineProperty(rows, 'clientHeight', {value: 400});
        rows.getBoundingClientRect = () => ({top: 100});
        rows.firstElementChild.getBoundingClientRect = () => ({top: 900, height: 100});
        document.getElementById('tmr-page-meta').dataset.page = '3';

        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {
            detail: {target: document.getElementById('task-monitor-inner')},
        }));
        expect(rows.scrollTop).toBe(650);
        rows.dispatchEvent(new Event('scroll'));
        expect(document.getElementById('tm-live').dataset.state).toBe('live');
        scheduleCoalescedRefresh('next-file');
        expect(document.getElementById('tm-live').dataset.tooltip).toContain('file being processed');

        rows.scrollTop = 450;
        rows.dispatchEvent(new Event('scroll'));
        expect(document.getElementById('tm-live').dataset.state).toBe('paused');
        vi.advanceTimersByTime(2000);
        expect(lastAjaxUrl()).toContain('page=3');
        expect(lastAjaxUrl()).not.toContain('follow_live');
        expect(window.htmx.ajax.mock.calls.at(-1)[2].swap).toBe('innerHTML');
    });

    it('resumes following from a later page through its action', async () => {
        buildModalFixture('42');
        initTaskMonitor('42', '');
        setPage(3, false);
        expect(lastAjaxUrl()).not.toContain('follow_live');
        await installActionsOnce();
        const live = document.getElementById('tm-live');
        live.dataset.action = 'task-monitor.follow-live';
        live.click();
        expect(lastAjaxUrl()).toContain('follow_live=1');
        expect(document.getElementById('tm-live').dataset.state).toBe('live');
    });

    it('updates the rows of a reader who scrolled away', () => {
        vi.useFakeTimers();
        buildModalFixture('42');
        initTaskMonitor('42', '');
        vi.advanceTimersByTime(2000);
        window.htmx.ajax.mockClear();

        const rows = document.getElementById('tm-rows');
        rows.scrollTop = 300;
        rows.dispatchEvent(new Event('scroll'));
        expect(document.getElementById('tm-live').dataset.state).toBe('paused');

        scheduleCoalescedRefresh('file-updated');
        vi.advanceTimersByTime(2000);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(window.htmx.ajax.mock.calls[0][2].swap).toBe('innerHTML');
        expect(lastAjaxUrl()).not.toContain('follow_live');
    });

    it('puts the row at the top of a paused view back in place when rows above it grow', () => {
        vi.useFakeTimers();
        buildModalFixture('42');
        initTaskMonitor('42', '');
        const rows = document.getElementById('tm-rows');
        rows.getBoundingClientRect = () => ({top: 100});
        const rowAt = (id, top) => {
            const row = document.createElement('div');
            row.className = 'task-monitor-row';
            row.dataset.mediaFileId = id;
            row.getBoundingClientRect = () => ({top, bottom: top + 40});
            return row;
        };
        rows.replaceChildren(rowAt('5', 20), rowAt('6', 80), rowAt('7', 120));
        rows.scrollTop = 300;
        rows.dispatchEvent(new Event('scroll'));

        const detail = {target: document.getElementById('task-monitor-inner')};
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail}));
        // Row 5 gained a skip block, so row 6, the top of the view, now sits 60px lower.
        rows.replaceChildren(rowAt('5', 20), rowAt('6', 140), rowAt('7', 180));
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail}));

        expect(rows.scrollTop).toBe(360);
    });

    it('holds a live pull while a Files menu is open and runs it once the menu closes', () => {
        vi.useFakeTimers();
        buildModalFixture('42');
        initTaskMonitor('42', '');
        vi.advanceTimersByTime(2000);
        document.getElementById('task-monitor-files-body').innerHTML =
            '<div class="tmr-row"><button id="b1" aria-controls="m1" aria-expanded="false"></button><div id="m1" class="tmr-files-panel" hidden></div></div>';
        toggleFilesMenu(document.getElementById('b1'));
        window.htmx.ajax.mockClear();

        scheduleCoalescedRefresh('file-updated');
        vi.advanceTimersByTime(2000);
        expect(window.htmx.ajax).not.toHaveBeenCalled();

        // The hub is down in this fixture, so the fallback poll's next tick is kept out of reach.
        toggleFilesMenu(document.getElementById('b1'));
        vi.advanceTimersByTime(100);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
    });

    it('swaps the list while following', () => {
        vi.useFakeTimers();
        buildModalFixture('42');
        initTaskMonitor('42', '');
        vi.advanceTimersByTime(2000);
        window.htmx.ajax.mockClear();

        scheduleCoalescedRefresh('file-updated-row-absent');
        vi.advanceTimersByTime(2000);
        expect(window.htmx.ajax.mock.calls[0][2].swap).toBe('innerHTML');
    });

    /** Lands a pull that says the run has finished `done` files, `afterMs` after the last one. */
    function landPull(done, afterMs) {
        vi.advanceTimersByTime(afterMs);
        document.getElementById('task-monitor-progress').setAttribute('data-done', String(done));
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {
            detail: {target: document.getElementById('task-monitor-inner')},
        }));
    }

    it('turns following off when clicked while following', async () => {
        buildModalFixture('42');
        initTaskMonitor('42', '');
        await installActionsOnce();
        const live = document.getElementById('tm-live');
        live.dataset.action = 'task-monitor.follow-live';
        window.htmx.ajax.mockClear();

        live.click();

        expect(live.dataset.state).toBe('paused');
        expect(live.getAttribute('aria-pressed')).toBe('false');
        expect(document.querySelector('[data-live-note]').hidden).toBe(true);
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it('stops following by itself when the run finishes files faster than they can be read, and says so', () => {
        vi.useFakeTimers();
        buildModalFixture('42');
        initTaskMonitor('42', '');
        landPull(0, 0);
        landPull(9, 1500);
        landPull(18, 1500);
        landPull(27, 1500);

        const live = document.getElementById('tm-live');
        expect(live.dataset.state).toBe('paused');
        expect(live.dataset.tooltip).toContain('faster than they can be read');
        expect(document.querySelector('[data-live-note]').hidden).toBe(false);
    });

    it('keeps following a run that finishes a few files a second', () => {
        vi.useFakeTimers();
        buildModalFixture('42');
        initTaskMonitor('42', '');
        for (let pull = 0; pull <= 8; pull++) {
            landPull(pull * 3, 1500);
        }

        expect(document.getElementById('tm-live').dataset.state).toBe('live');
        expect(document.querySelector('[data-live-note]').hidden).toBe(true);
    });

    it('keeps following a fast run when the person chose to follow it again', async () => {
        vi.useFakeTimers();
        buildModalFixture('42');
        initTaskMonitor('42', '');
        await installActionsOnce();
        const live = document.getElementById('tm-live');
        live.dataset.action = 'task-monitor.follow-live';
        landPull(0, 0);
        landPull(10, 1500);
        landPull(20, 1500);
        landPull(30, 1500);
        expect(live.dataset.state).toBe('paused');

        live.click();
        expect(live.dataset.state).toBe('live');
        expect(document.querySelector('[data-live-note]').hidden).toBe(true);
        landPull(40, 1500);
        landPull(50, 1500);
        landPull(60, 1500);

        expect(live.dataset.state).toBe('live');
    });

    it('stops following on a later page', () => {
        buildModalFixture('42');
        initTaskMonitor('42', '');

        setPage(2, false);

        expect(document.getElementById('tm-live').dataset.state).toBe('paused');
    });
});

describe('the Scope card', () => {
    it('shows the folded paths under the first ones and names the next click', () => {
        document.body.innerHTML = '<section><div class="tm-side-path">/a</div>'
            + '<div id="tm-side-scope-more" hidden><div class="tm-side-path">/b</div></div>'
            + '<button id="t" aria-controls="tm-side-scope-more" aria-expanded="false" data-show-label="Show All Paths (1 More)" data-hide-label="Show Fewer Paths">Show All Paths (1 More)</button></section>';
        const button = document.getElementById('t');
        const list = document.getElementById('tm-side-scope-more');

        toggleScopePaths(button);
        expect(list.hidden).toBe(false);
        expect(button.getAttribute('aria-expanded')).toBe('true');
        expect(button.textContent).toBe('Show Fewer Paths');

        toggleScopePaths(button);
        expect(list.hidden).toBe(true);
        expect(button.textContent).toBe('Show All Paths (1 More)');
    });
});

describe('the side panel', () => {
    it('opens hidden when the reader hid it last time', () => {
        window.localStorage.setItem('taskMonitor.sidePanel', 'hidden');
        buildModalFixture('42');
        initTaskMonitor('42', '');

        expect(document.querySelector('.task-monitor-content').classList.contains('is-side-hidden')).toBe(true);
        expect(document.getElementById('tm-side-toggle').getAttribute('aria-pressed')).toBe('false');
        window.localStorage.removeItem('taskMonitor.sidePanel');
    });

    it('opens shown by default', () => {
        window.localStorage.removeItem('taskMonitor.sidePanel');
        buildModalFixture('42');
        applySidePanelPreference();

        expect(document.querySelector('.task-monitor-content').classList.contains('is-side-hidden')).toBe(false);
    });

    describe('where it would cover the list', () => {
        const hidden = () => document.querySelector('.task-monitor-content').classList.contains('is-side-hidden');

        beforeEach(() => {
            window.localStorage.removeItem('taskMonitor.sidePanel');
            vi.stubGlobal('matchMedia', vi.fn(() => ({matches: true, addEventListener: vi.fn()})));
            buildModalFixture('42');
            applySidePanelPreference();
        });

        afterEach(() => vi.unstubAllGlobals());

        it('folds the causes of the failures until the reader opens them', () => {
            const folded = () => document.querySelector('.task-monitor-content').classList.contains('tm-failures-collapsed');
            window.localStorage.removeItem('taskMonitor.failuresCollapsed');
            initTaskMonitor('42', '');
            expect(folded()).toBe(true);
            window.localStorage.setItem('taskMonitor.failuresCollapsed', '0');
            initTaskMonitor('42', '');
            expect(folded()).toBe(false);
            window.localStorage.removeItem('taskMonitor.failuresCollapsed');
        });

        it('opens hidden, and a look at it is not remembered', () => {
            expect(hidden()).toBe(true);
            toggleSidePanel();
            expect(hidden()).toBe(false);
            expect(window.localStorage.getItem('taskMonitor.sidePanel')).toBeNull();
            toggleSidePanel();
            expect(hidden()).toBe(true);
        });

        describe('over the list', () => {
            const el = (selector) => document.querySelector(selector);

            beforeEach(() => {
                el('#task-monitor-modal').remove();
                document.body.insertAdjacentHTML('beforeend', `<div id="task-monitor-modal"><div class="task-monitor-content is-side-hidden">
                    <button id="tm-side-toggle"></button><div class="tm-body"><main class="tm-main"><button id="row"></button></main>
                    <aside id="tm-side" tabindex="-1"><button id="inside"></button></aside></div></div></div>`);
                el('#tm-side-toggle').focus();
                toggleSidePanel();
            });

            it('takes the focus and keeps the list inert', () => {
                expect(document.activeElement).toBe(el('#tm-side'));
                expect(el('.tm-main').inert).toBe(true);
                toggleSidePanel();
                expect(el('.tm-main').inert).toBe(false);
                expect(document.activeElement).toBe(el('#tm-side-toggle'));
            });

            it('Escape closes it alone and gives the focus back', () => {
                const monitor = vi.fn();
                const layer = pushLayer({element: el('.task-monitor-content'), dismiss: monitor});
                toggleSidePanel();
                toggleSidePanel();
                el('#inside').focus();
                document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
                expect(hidden()).toBe(true);
                expect(monitor).not.toHaveBeenCalled();
                expect(document.activeElement).toBe(el('#tm-side-toggle'));
                document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
                expect(monitor).toHaveBeenCalledOnce();
                layer.release();
            });

            it('a click beside it closes it, and one on the backdrop leaves the monitor open', () => {
                const backdrop = vi.fn();
                document.addEventListener('click', backdrop);
                el('#inside').click();
                expect(hidden()).toBe(false);
                el('.tm-body').click();
                expect(hidden()).toBe(true);
                expect(document.activeElement).toBe(el('#tm-side-toggle'));
                toggleSidePanel();
                backdrop.mockClear();
                el('#task-monitor-modal').click();
                expect(hidden()).toBe(true);
                expect(backdrop).not.toHaveBeenCalled();
                el('#task-monitor-modal').click();
                expect(backdrop).toHaveBeenCalledOnce();
                document.removeEventListener('click', backdrop);
            });

            it('stays as it is while the run goes on', () => {
                window.dispatchEvent(new CustomEvent('task-progress-event', {detail: {job_id: '42', status: 'running', percent: 40}}));
                expect(hidden()).toBe(false);
                toggleSidePanel();
                window.dispatchEvent(new CustomEvent('task-progress-event', {detail: {job_id: '42', status: 'running', percent: 50}}));
                expect(hidden()).toBe(true);
            });
        });
    });
});

describe('the Files menu', () => {
    /** Two rows, each with a closed menu. */
    function buildRowsWithMenus() {
        buildModalFixture('42');
        initTaskMonitor('42', '');
        document.getElementById('task-monitor-files-body').innerHTML = `
            <div class="tmr-row"><button id="b1" aria-controls="m1" aria-expanded="false"></button><div id="m1" class="tmr-files-panel" hidden></div></div>
            <div class="tmr-row"><button id="b2" aria-controls="m2" aria-expanded="false"></button><div id="m2" class="tmr-files-panel" hidden></div></div>
        `;
    }

    it('opens one menu at a time', () => {
        buildRowsWithMenus();

        toggleFilesMenu(document.getElementById('b1'));
        expect(document.getElementById('m1').hidden).toBe(false);
        expect(document.getElementById('b1').getAttribute('aria-expanded')).toBe('true');

        toggleFilesMenu(document.getElementById('b2'));
        expect(document.getElementById('m1').hidden).toBe(true);
        expect(document.getElementById('m2').hidden).toBe(false);
    });

    it('closes on Escape without the Escape reaching the monitor', () => {
        buildRowsWithMenus();
        const reachedDocument = vi.fn();
        document.addEventListener('keydown', reachedDocument);

        toggleFilesMenu(document.getElementById('b1'));
        document.getElementById('b1').dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));

        expect(document.getElementById('m1').hidden).toBe(true);
        expect(reachedDocument).not.toHaveBeenCalled();
        document.removeEventListener('keydown', reachedDocument);
    });

    it('closes on a click outside it', () => {
        buildRowsWithMenus();

        toggleFilesMenu(document.getElementById('b1'));
        document.getElementById('task-monitor-progress').dispatchEvent(new MouseEvent('click', {bubbles: true}));

        expect(document.getElementById('m1').hidden).toBe(true);
    });
});

describe('a Retry', () => {
    it('names the new task and offers to open it', () => {
        buildModalFixture('42');
        document.querySelector('.task-monitor-content').insertAdjacentHTML('beforeend', '<div id="tm-failures"><span data-retried></span></div>');

        handleRetryResponse({detail: {successful: true, xhr: {responseText: JSON.stringify({ok: true, data: {job_id: 77, retried_files: 3}})}}});

        const open = document.querySelector('#tm-failures [data-retried] button');
        expect(open.textContent).toBe('Open Task #77');
        expect(open.dataset.action).toBe('task-monitor.open-task');
        expect(open.dataset.jobId).toBe('77');
    });

    it('turns Retry Deferred into the button that opens the retry, drops Retry Failed, and reads the rows again, when there is no failures box', () => {
        vi.useFakeTimers();
        buildModalFixture('42', {status: 'completed'});
        initTaskMonitor('42', '');
        document.querySelector('.task-monitor-content').insertAdjacentHTML('beforeend',
            '<div id="tm-failures" hidden><span data-retried></span></div>'
            + '<div id="task-monitor-footer"><button id="retry-failed" hx-post="/ui/tasks/42/retry">Retry Failed 2</button>'
            + '<button id="retry-deferred" hx-post="/ui/tasks/42/retry">Retry Deferred 1</button></div>');
        vi.advanceTimersByTime(2000);
        window.htmx.ajax.mockClear();

        handleRetryResponse({detail: {
            successful: true,
            elt: document.getElementById('retry-deferred'),
            xhr: {responseText: JSON.stringify({ok: true, data: {job_id: 21, retried_files: 1}})},
        }});

        expect(document.getElementById('retry-deferred')).toBeNull();
        expect(document.getElementById('retry-failed')).toBeNull();
        const open = document.querySelector('#task-monitor-footer button');
        expect(open.textContent).toBe('Open Task #21');
        expect(open.className).toBe('btn btn--ghost');
        expect(open.dataset.jobId).toBe('21');
        vi.advanceTimersByTime(2000);
        expect(lastAjaxUrl()).toContain('/partials/task-monitor/42/files');
    });

    /** A canceled run's Run Again runs the whole task again, so its answer counts no files, as the Tasks page's Run Again says it. */
    it('says a whole run runs again as the Tasks page says it, without a count of files', () => {
        buildModalFixture('42', {status: 'canceled'});
        document.querySelector('.task-monitor-content').insertAdjacentHTML('beforeend',
            '<div id="task-monitor-footer"><button id="run-again" hx-post="/ui/tasks/42/retry">Run Again</button></div>');
        const shown = vi.spyOn(toast, 'success').mockImplementation(() => undefined);

        handleRetryResponse({detail: {
            successful: true,
            elt: document.getElementById('run-again'),
            xhr: {responseText: JSON.stringify({ok: true, data: {job_id: 23, status: 'queued'}})},
        }});

        expect(shown).toHaveBeenCalledWith('Running again as task #23.');
        expect(document.querySelector('#task-monitor-footer button')?.textContent).toBe('Open Task #23');
        shown.mockRestore();
    });

    it('offers nothing when the retry did not start', () => {
        buildModalFixture('42');
        document.querySelector('.task-monitor-content').insertAdjacentHTML('beforeend', '<div id="tm-failures"><span data-retried></span></div>');

        handleRetryResponse({detail: {successful: false, xhr: {responseText: JSON.stringify({ok: false, error: {message: 'no failed files'}})}}});

        expect(document.querySelector('#tm-failures [data-retried] button')).toBeNull();
    });
});

describe('a Run for Real', () => {
    it('says the dry run stopped when it stopped one, and opens the real run', () => {
        buildModalFixture('42');
        const success = vi.spyOn(toast, 'success');

        handleRunForRealResponse({detail: {successful: true, xhr: {responseText: JSON.stringify({ok: true, data: {job_id: 77, stopped_dry_run: true}})}}});

        expect(success).toHaveBeenCalledWith('Dry run #42 stopped, and task #77 runs it for real.');
        expect(lastAjaxUrl()).toBe('/partials/task-monitor/77');
    });

    it('names the real run of a finished dry run as it always did', () => {
        buildModalFixture('42');
        const success = vi.spyOn(toast, 'success');

        handleRunForRealResponse({detail: {successful: true, xhr: {responseText: JSON.stringify({ok: true, data: {job_id: 77}})}}});

        expect(success).toHaveBeenCalledWith('Task #77 launched with dry run turned off.');
    });

    it('counts what a run for real on the files found takes, in the task\'s own unit', () => {
        buildModalFixture('42');
        const success = vi.spyOn(toast, 'success');

        handleRunForRealResponse({detail: {successful: true, xhr: {responseText: JSON.stringify({ok: true, data: {job_id: 77, found_files: 5, found_label: '5 files'}})}}});
        handleRunForRealResponse({detail: {successful: true, xhr: {responseText: JSON.stringify({ok: true, data: {job_id: 78, found_files: 9, found_label: '1 title folder'}})}}});

        expect(success).toHaveBeenCalledWith('Task #77 runs dry run #42 for real on 5 files.');
        expect(success).toHaveBeenCalledWith('Task #78 runs dry run #42 for real on 1 title folder.');
    });

    it('draws the footer again once a check box stored its row, and puts a refused box back', () => {
        buildModalFixture('42');
        document.querySelector('.task-monitor-content').insertAdjacentHTML('beforeend',
            '<div class="modal-footer" id="task-monitor-footer"></div><input type="checkbox" id="box">');
        const refreshes = [];
        document.getElementById('task-monitor-footer').addEventListener('task-monitor-footer-refresh', (event) => refreshes.push(event.type));
        const box = /** @type {HTMLInputElement} */ (document.getElementById('box'));
        const error = vi.spyOn(toast, 'error');

        box.checked = false;
        handleFoundFileChosen(box, {detail: {successful: true, xhr: {responseText: '{"ok":true,"data":{"checked":false}}'}}});
        expect(box.checked).toBe(false);
        expect(refreshes).toHaveLength(1);

        handleFoundFileChosen(box, {detail: {successful: false, xhr: {responseText: JSON.stringify({ok: false, error: {message: 'Dry run #42 ran for real.'}})}}});
        expect(box.checked).toBe(true);
        expect(error).toHaveBeenCalledWith('Dry run #42 ran for real.');
        expect(refreshes).toHaveLength(2);
    });

    it('keeps the refusal on screen when the footer it was pressed in is replaced', async () => {
        // A dry run that keeps working re-sends the footer with every pull of its file list, so a
        // refusal written as the footer's status line was gone within a second.
        buildModalFixture('42');
        document.querySelector('.task-monitor-content').insertAdjacentHTML('beforeend',
            '<div class="modal-footer" id="task-monitor-footer"><div class="modal-footer__actions"><button id="rfr" hx-post="/ui/tasks/42/run-for-real">Run for Real</button></div></div>');
        const rect = (top, height) => () => /** @type {DOMRect} */ ({x: 600, y: top, top, left: 600, right: 700, bottom: top + height, width: 100, height, toJSON: () => ({})});
        const content = /** @type {HTMLElement} */ (document.querySelector('.task-monitor-content'));
        content.getBoundingClientRect = rect(100, 760);
        const button = /** @type {HTMLElement} */ (document.getElementById('rfr'));
        button.getBoundingClientRect = rect(800, 30);
        // The press makes the button the toast's origin, as a person's click does.
        button.dispatchEvent(new Event('pointerdown', {bubbles: true}));

        handleRunForRealResponse({detail: {successful: false, elt: button, xhr: {responseText: JSON.stringify({ok: false, error: {message: 'Rename Files cannot run: Library Access is read only.'}})}}});
        document.getElementById('task-monitor-footer').outerHTML = '<div class="modal-footer" id="task-monitor-footer"><div class="modal-footer__actions"><button>Run for Real</button></div></div>';
        await Promise.resolve();

        const shown = [...document.querySelectorAll('.toast')].map((el) => el.textContent);
        expect(shown.some((text) => text.includes('Library Access is read only.'))).toBe(true);
    });

    it('shows the refusal and opens nothing when the real run was refused', () => {
        buildModalFixture('42');
        const error = vi.spyOn(toast, 'error');
        window.htmx.ajax.mockClear();

        handleRunForRealResponse({detail: {successful: false, xhr: {responseText: JSON.stringify({ok: false, error: {message: 'Rename Files cannot run: Library Access is read only.'}})}}});

        expect(error).toHaveBeenCalledWith('Rename Files cannot run: Library Access is read only.');
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    // A second tab, or a second press, finds the dry run already run for real, so the footer is
    // drawn again and offers Open Task for that run in place of a Run for Real that cannot start.
    it('redraws the footer after a refusal, so it offers the real run another tab started', () => {
        buildModalFixture('42');
        document.querySelector('.task-monitor-content').insertAdjacentHTML('beforeend', '<div class="modal-footer" id="task-monitor-footer"></div>');
        const refresh = vi.fn();
        document.getElementById('task-monitor-footer').addEventListener('task-monitor-footer-refresh', refresh);

        handleRunForRealResponse({detail: {successful: false, xhr: {responseText: JSON.stringify({ok: false, error: {message: 'Task #2257 already runs dry run #42 for real.'}})}}});

        expect(refresh).toHaveBeenCalledTimes(1);
    });
});

describe('an Undo Rename', () => {
    it('opens the monitor of the run that renames the files back', () => {
        buildModalFixture('42');

        handleUndoRenameResponse({detail: {successful: true, xhr: {responseText: JSON.stringify({ok: true, data: {job_id: 77, undone_files: 12}})}}});

        expect(lastAjaxUrl()).toBe('/partials/task-monitor/77');
    });

    it('opens nothing when the undo did not start', () => {
        buildModalFixture('42');

        handleUndoRenameResponse({detail: {successful: false, xhr: {responseText: JSON.stringify({ok: false, error: {message: 'Task #42 has no renames to undo.'}})}}});

        expect(document.getElementById('task-monitor-modal')).not.toBeNull();
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });
});

describe('Undo Lock', () => {
    it('opens the undo run', () => {
        buildModalFixture('42');

        handleUndoLockResponse({detail: {successful: true, xhr: {responseText: JSON.stringify({ok: true, data: {job_id: 78, undone_series: 3}})}}});

        expect(lastAjaxUrl()).toBe('/partials/task-monitor/78');
    });

    it('opens nothing when the undo did not start', () => {
        buildModalFixture('42');

        handleUndoLockResponse({detail: {successful: true, xhr: {responseText: 'no answer'}}});

        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });
});

describe('Allow Again', () => {
    it('retires the button once the rejection is lifted', () => {
        document.body.innerHTML = '<button hx-post="/ui/tasks/9/allow-again">Allow Again</button>';
        const button = document.querySelector('button');

        handleAllowAgainResponse(button, {detail: {successful: true, xhr: {responseText: JSON.stringify({ok: true, data: {allowed: 1}})}}});

        expect(button.textContent).toBe('Allowed Again');
        expect(button.getAttribute('aria-disabled')).toBe('true');
        expect(button.hasAttribute('hx-post')).toBe(false);
    });

    it('keeps the button when the request failed', () => {
        document.body.innerHTML = '<button hx-post="/ui/tasks/9/allow-again">Allow Again</button>';
        const button = document.querySelector('button');

        handleAllowAgainResponse(button, {detail: {successful: false, xhr: {responseText: JSON.stringify({ok: false, error: {message: 'no such task'}})}}});

        expect(button.textContent).toBe('Allow Again');
        expect(button.hasAttribute('hx-post')).toBe(true);
    });
});

describe('the row view toggles', () => {
    it('shows Details until the reader turns it off', () => {
        window.localStorage.removeItem('taskMonitor.details');
        buildModalFixture('42');
        applyViewPreferences();
        expect(document.querySelector('.task-monitor-content').classList.contains('tm-show-details')).toBe(true);

        window.localStorage.setItem('taskMonitor.details', 'off');
        applyViewPreferences();
        expect(document.querySelector('.task-monitor-content').classList.contains('tm-show-details')).toBe(false);
        window.localStorage.removeItem('taskMonitor.details');
    });

    it('open the way the reader left them', () => {
        window.localStorage.setItem('taskMonitor.fullPaths', 'on');
        window.localStorage.setItem('taskMonitor.times', 'off');
        buildModalFixture('42');

        applyViewPreferences();

        const content = document.querySelector('.task-monitor-content');
        expect(content.classList.contains('tm-show-full-paths')).toBe(true);
        expect(content.classList.contains('tm-show-times')).toBe(false);
        window.localStorage.removeItem('taskMonitor.fullPaths');
        window.localStorage.removeItem('taskMonitor.times');
    });
});

describe('progress rules', () => {
    it('forces 100% only for completed states', () => {
        buildModalFixture('42');
        initTaskMonitor('42', '');
        const pct = document.getElementById('task-monitor-progress-pct');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 40, status: 'completed'},
        }));
        expect(pct.textContent).toBe('100%');

        // A failed or canceled job must show how far it actually got.
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 40, status: 'failed'},
        }));
        expect(pct.textContent).toBe('40%');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 25, status: 'canceled'},
        }));
        expect(pct.textContent).toBe('25%');
    });

    it('sets the status color by class, never inline', () => {
        buildModalFixture('42');
        initTaskMonitor('42', '');
        const statusEl = document.getElementById('task-monitor-progress-status');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 10, status: 'failed'},
        }));
        expect(statusEl.classList.contains('tm-status--failed')).toBe(true);
        expect(statusEl.style.color).toBe('');

        // Classes are swapped, not accumulated.
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 10, status: 'completed'},
        }));
        expect(statusEl.classList.contains('tm-status--failed')).toBe(false);
        expect(statusEl.classList.contains('tm-status--completed')).toBe(true);
    });

    it('offers the filtered result set when a finder completes', () => {
        buildModalFixture('42');
        const link = document.createElement('a');
        link.id = 'task-monitor-results-link';
        link.hidden = true;
        document.querySelector('.task-monitor-content').appendChild(link);
        initTaskMonitor('42', '');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 100, status: 'completed'},
        }));

        expect(link.hidden).toBe(false);
    });

    it('keeps the result-set link hidden when the task fails', () => {
        buildModalFixture('42');
        const link = document.createElement('a');
        link.id = 'task-monitor-results-link';
        link.hidden = true;
        document.querySelector('.task-monitor-content').appendChild(link);
        initTaskMonitor('42', '');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_job_id: '42', percent: 30, status: 'failed'},
        }));

        expect(link.hidden).toBe(true);
    });
});

describe('file.status batched events', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        delete window.mediaUiBootstrap;
    });

    /**
     * Opens the monitor on a live shared stream and hands back its per-event handlers.
     *
     * The monitor registers on app/mercure-stream, which attaches the tab to the worker that
     * holds the browser's one socket, so the stream is started first and the frames below
     * arrive over the worker's port.
     */
    function initWithFileStream(jobId = '42') {
        // The monitor resolves event names via the bootstrap constants and falls back to the
        // literal names when the map is empty.
        window.mediaUiBootstrap = {mercure: {events: {}}};
        resetMercureStreamForTests();
        installFakeSharedWorker();
        startMercureStream('http://hub.test/.well-known/mercure?match=x');
        buildModalFixture(jobId);
        initTaskMonitor(jobId, 'http://hub.test/.well-known/mercure?match=/tasks/' + jobId + '/files');
        window.htmx.ajax.mockClear();
        return {'file.status': (frame) => lastPort().deliver('file.status', frame.data)};
    }

    it('answers a deferred-flush status batch with ONE coalesced pull, never a fetch per id', () => {
        vi.useFakeTimers();
        const listeners = initWithFileStream('42');

        expect(listeners['file.status']).toBeTypeOf('function');
        listeners['file.status']({
            data: JSON.stringify({status: 'skipped', file_ids: [1, 2, 3], task_job_id: 42}),
        });

        vi.advanceTimersByTime(2000);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
    });

    it('refreshes the server order when visible queued files finish', () => {
        vi.useFakeTimers();
        initWithFileStream('42');
        document.getElementById('task-monitor-files-body').innerHTML =
            [5, 4, 3, 2, 1, 6, 7].map(id => `<tr id="tmr-row-${id}" class="task-monitor-row"><td>${id}</td></tr>`).join('');

        for (const id of [6, 7]) {
            lastPort().deliver('task.file.updated', JSON.stringify({
                task_job_id: 42, media_file_id: id, status: 'evaluated',
                row_path: '/partials/task-monitor/42/row/' + id,
            }));
        }

        vi.advanceTimersByTime(2000);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(lastAjaxUrl()).toContain('/partials/task-monitor/42/files');
        expect(window.htmx.ajax.mock.calls[0][2].swap).toBe('innerHTML');
    });

    it('updates paused rows when a visible file finishes', () => {
        vi.useFakeTimers();
        initWithFileStream('42');
        const rows = document.getElementById('tm-rows');
        rows.scrollTop = 300;
        rows.dispatchEvent(new Event('scroll'));

        lastPort().deliver('task.file.updated', JSON.stringify({
            task_job_id: 42, media_file_id: 6, status: 'evaluated',
        }));

        vi.advanceTimersByTime(2000);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(window.htmx.ajax.mock.calls[0][2].swap).toBe('innerHTML');
    });

    it('ignores a status batch addressed to another job', () => {
        vi.useFakeTimers();
        const listeners = initWithFileStream('42');

        listeners['file.status']({
            data: JSON.stringify({status: 'skipped', file_ids: [1], task_job_id: 99}),
        });

        vi.advanceTimersByTime(5000);
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it('ignores a malformed batch without file_ids', () => {
        vi.useFakeTimers();
        const listeners = initWithFileStream('42');

        listeners['file.status']({data: JSON.stringify({status: 'skipped'})});

        vi.advanceTimersByTime(5000);
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });
});
/**
 * The diagnostic log says what closed the monitor, and the two ways to close it are the
 * button and the backdrop. A log that records both as the same thing cannot answer the
 * question it exists for, which is why a monitor closed while a job was running.
 *
 * The chain is the test: a click on the backdrop reaches
 * `executeModalDismissAction`, which reaches `window.mediaUi.taskMonitorCloseModal`,
 * which is `closeTaskMonitor`. Asserting the recorded line rather than the argument is
 * what makes a break anywhere along it visible.
 */
describe('dismissal reason in the diagnostic log', () => {
    /** @type {import('vitest').MockInstance} */
    let consoleLog;

    /**
     * The `data` object of every diagnostic line recorded so far.
     *
     * @returns {Array<Record<string, unknown>>}
     */
    function recorded() {
        return consoleLog.mock.calls
            .filter((call) => call[0] === '[task-monitor]' && String(call[1]).includes('Monitor modal'))
            .map((call) => /** @type {Record<string, unknown>} */ (call[2]))
            .filter(Boolean);
    }

    beforeEach(() => {
        window.history.replaceState({}, '', '/tasks?diag_debug=1');
        consoleLog = vi.spyOn(console, 'log').mockImplementation(() => undefined);
    });

    afterEach(() => {
        consoleLog.mockRestore();
        resetDebugChannels();
        window.history.replaceState({}, '', '/tasks');
        delete window.mediaUi;
    });

    it('records the button when the close button closes it', () => {
        buildModalFixture('42');

        closeTaskMonitor('button');

        const closed = recorded().find((data) => 'reason' in data);
        expect(closed?.reason).toBe('button');
    });

    it('records the backdrop when a click on the backdrop closes it', () => {
        buildModalFixture('42');
        const backdrop = document.getElementById('task-monitor-modal');
        backdrop.setAttribute('data-modal-dismiss', 'taskMonitorCloseModal');
        backdrop.setAttribute('data-modal-dismiss-reason', 'backdrop');
        window.mediaUi = {taskMonitorCloseModal: closeTaskMonitor};
        wireDeclarativeModalBackdropDismiss();

        backdrop.dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
        backdrop.dispatchEvent(new MouseEvent('click', {bubbles: true}));

        const closed = recorded().find((data) => 'reason' in data);
        expect(closed?.reason).toBe('backdrop');
    });
});


describe('task monitor debug channel', () => {
    let logSpy;
    let warnSpy;
    let errorSpy;

    beforeEach(() => {
        resetDebugChannels();
        localStorage.clear();
        window.history.replaceState({}, '', '/tasks');
        logSpy = vi.spyOn(console, 'log').mockImplementation(() => undefined);
        warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => undefined);
        errorSpy = vi.spyOn(console, 'error').mockImplementation(() => undefined);
        buildModalFixture('42');
    });

    afterEach(() => {
        resetDebugChannels();
        localStorage.clear();
        window.history.replaceState({}, '', '/tasks');
        vi.restoreAllMocks();
    });

    function expectOpened() {
        expect(logSpy).toHaveBeenCalledWith('[task-monitor]', 'modal initialized', {activeJobId: '42'});
        expect(logSpy).toHaveBeenCalledWith('[task-monitor]', 'Monitor modal rendered.', expect.objectContaining({jobId: '42'}));
    }

    it('keeps lifecycle and aborted-request diagnostics quiet by default', () => {
        initTaskMonitor('42', '');
        document.body.dispatchEvent(new CustomEvent('htmx:sendAbort', {bubbles: true, detail: {
            target: document.getElementById('task-log-modal-anchor'),
            requestConfig: {path: '/partials/task-monitor/42'},
        }}));
        expect(logSpy).not.toHaveBeenCalled();
        expect(warnSpy).not.toHaveBeenCalled();
        expect(errorSpy).not.toHaveBeenCalled();
    });

    it('uses the app debug channel without the diagnostic switch', () => {
        enableDebugChannel('task-monitor');
        initTaskMonitor('42', '');
        expectOpened();
    });

    it('maps the URL switch to the debug channel', () => {
        window.history.replaceState({}, '', '/tasks?diag_debug=1');
        initTaskMonitor('42', '');
        expectOpened();
    });

    it('maps the storage switch to the debug channel', () => {
        localStorage.setItem('media_ui_diag_debug', '1');
        initTaskMonitor('42', '');
        expectOpened();
    });

    it('lets the URL disable both the storage switch and an enabled channel', () => {
        localStorage.setItem('media_ui_diag_debug', '1');
        enableDebugChannel('task-monitor');
        window.history.replaceState({}, '', '/tasks?diag_debug=0');
        initTaskMonitor('42', '');
        expect(logSpy).not.toHaveBeenCalled();
        expect(debugChannelOverride('task-monitor')).toBe('');
    });

    it('writes the channel once while the switch stays on', () => {
        window.history.replaceState({}, '', '/tasks?diag_debug=1');
        const info = vi.spyOn(console, 'info').mockImplementation(() => {});
        initTaskMonitor('42', '');
        initTaskMonitor('42', '');
        expect(info.mock.calls.filter((call) => String(call[0]).includes('"task-monitor" set to'))).toHaveLength(1);
    });
});


describe('a fully deferred completion', () => {
    it('retains the server warning label when client progress arrives', () => {
        buildModalFixture('42', {status: 'completed'});
        document.querySelector('.task-monitor-content').insertAdjacentHTML('beforeend', '<div id="task-monitor-footer" data-nothing-done="1"></div>');
        initTaskMonitor('42', '');
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: {task_job_id: '42', status: 'completed', percent: 100}}));
        const status = document.getElementById('task-monitor-progress-status');
        expect(status.textContent).toBe('Nothing done');
        expect(status.classList.contains('tm-status--completed-with-errors')).toBe(true);
        expect(status.classList.contains('tm-status--completed')).toBe(false);
    });
});
