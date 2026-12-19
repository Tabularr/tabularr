/**
 * Tests for task-dashboard-bulk.js.
 *
 * Mirrors: web/assets/js/app/task-dashboard-bulk.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';

vi.mock('app/confirm', () => ({
    confirmDialog: vi.fn(() => Promise.resolve(true)),
    confirmAsk: vi.fn(() => Promise.resolve({confirmed: true})),
}));
vi.mock('app/toast', () => ({
    toast: {error: vi.fn(), success: vi.fn(), warning: vi.fn(), info: vi.fn()},
}));

import {toast} from 'app/toast';
import {confirmDialog} from 'app/confirm';
import {
    dashboardBulkDelete,
    dashboardBulkReview,
    dashboardFilterFields,
    dashboardReviewAll,
    dashboardReviewedMessage,
    dashboardRetriedMessage,
    dashboardHandleRetried,
    dashboardReviewRow,
    dashboardBulkStatus,
    dashboardKeptForStagedFilesMessage,
    dashboardKeptJobsMessage,
    dashboardRowToggle,
    dashboardSelectMatching,
    dashboardStatusSetMessage,
    dashboardToggleSelectAll,
    installDashboardBulk,
} from 'app/task-dashboard-bulk';

/**
 * Build the dashboard as it exists AFTER the initial HTMX load.
 *
 * This shape is required for these tests: task-dashboard-panel.php declares
 * the shell as <div id="task-activity-content" hx-trigger="load, refresh"
 * hx-swap="outerHTML">, so on `load` it replaces ITSELF with the response, whose
 * root (task-dashboard-content.php) is a bare <div id="task-activity-content">
 * carrying no htmx attributes. Only #td-history-results and #td-active-results
 * declare hx-trigger="refresh", and both are children. So a `refresh` event
 * fired at the container bubbles up, away from them, and swaps nothing.
 */
function buildSettledDashboard() {
    const content = document.createElement('div');
    content.id = 'task-activity-content';
    content.innerHTML = `
        <div id="td-active-results"></div>
        <div id="td-history-results">
            <input type="checkbox" id="td-select-all">
            <div id="td-history-job-5" class="td-row">
                <input type="checkbox" class="td-row-checkbox" data-job-id="5">
            </div>
            <div id="td-history-job-6" class="td-row">
                <input type="checkbox" class="td-row-checkbox" data-job-id="6">
            </div>
            <div id="td-history-job-7" class="td-row">
                <input type="checkbox" class="td-row-checkbox" data-job-id="7" data-unfinished="1">
            </div>
            <div class="bulk-bar" id="td-bulk-bar" hidden>
                <strong><span id="td-bulk-count-num">0</span> selected</strong>
                <button type="button" data-action="dashboard.bulk-status" data-status="completed" hidden>Mark Completed</button>
                <button type="button" data-action="dashboard.bulk-status" data-status="failed" hidden>Mark Failed</button>
                <button type="button" data-action="dashboard.bulk-status" data-status="canceled" hidden>Mark Canceled</button>
                <button type="button" data-action="dashboard.clear">Clear</button>
            </div>
        </div>`;
    document.body.appendChild(content);
    return content;
}

describe('task dashboard bulk actions', () => {
    beforeAll(() => installActionDelegation());

    /** @type {HTMLDivElement} */
    let content;
    let originalHtmx;
    let originalFetch;

    beforeEach(() => {
        originalHtmx = window.htmx;
        originalFetch = global.fetch;
        window.htmx = {trigger: vi.fn()};
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {updated: 2, deleted: 2}}),
        }));
        content = buildSettledDashboard();
        // Selection is module-scoped state that survives HTMX swaps, so it also
        // survives between tests. Seed it explicitly per test.
        dashboardRowToggle(5, true);
        dashboardRowToggle(6, true);
    });

    afterEach(() => {
        dashboardRowToggle(5, false);
        dashboardRowToggle(6, false);
        dashboardRowToggle(7, false);
        content.remove();
        window.htmx = originalHtmx;
        global.fetch = originalFetch;
        vi.clearAllMocks();
    });

    it('refreshes the history region after a bulk delete', async () => {
        // Regression: refreshDashboard() fired `refresh` at #task-activity-content,
        // which owns no hx-trigger once the shell has swapped itself away. The
        // rows just deleted on the server stayed on screen until a manual reload.
        const history = document.getElementById('td-history-results');
        expect(history).not.toBeNull(); // precondition

        await dashboardBulkDelete();

        expect(global.fetch).toHaveBeenCalledTimes(1); // precondition: the delete was actually sent
        expect(window.htmx.trigger).toHaveBeenCalledWith(history, 'refresh');
    });

    it.each(['status', 'delete'])('sends the state token when no other source has one for bulk %s', async action => {
        const stateToken = window.appState.csrfToken;
        const bootstrapToken = window.mediaUiBootstrap.csrfToken;
        window.appState.csrfToken = 'state-only-token';
        window.mediaUiBootstrap.csrfToken = '';
        try {
            if (action === 'status') {
                await dashboardBulkStatus('completed');
            } else {
                await dashboardBulkDelete();
            }
            const [, init] = global.fetch.mock.calls[0];
            expect(init.headers['X-CSRF-Token']).toBe('state-only-token');
            expect(JSON.parse(init.body)).toMatchObject({_csrf: 'state-only-token', job_ids: [5, 6]});
            expect(init.credentials).toBe('same-origin');
        } finally {
            window.appState.csrfToken = stateToken;
            window.mediaUiBootstrap.csrfToken = bootstrapToken;
        }
    });

    it.each(['status', 'delete'])('keeps the selection when HTTP failure claims %s succeeded', async action => {
        global.fetch = vi.fn().mockResolvedValue(new Response(JSON.stringify({ok: true, data: {updated: 2, deleted: 2}}), {status: 500}));
        if (action === 'status') {
            await dashboardBulkStatus('completed');
        } else {
            await dashboardBulkDelete();
        }
        expect(toast.error).toHaveBeenCalledWith(action === 'status' ? 'The runs could not be marked.' : 'The runs could not be deleted.');
        expect(window.htmx.trigger).not.toHaveBeenCalled();
        expect(document.getElementById('td-bulk-bar').hidden).toBe(false);
        expect(document.getElementById('td-bulk-count-num').textContent).toBe('2');
    });

    it('refreshes the history region after a bulk status change', async () => {
        const history = document.getElementById('td-history-results');

        await dashboardBulkStatus('completed');

        expect(global.fetch).toHaveBeenCalledTimes(1); // precondition
        expect(window.htmx.trigger).toHaveBeenCalledWith(history, 'refresh');
    });

    it('also refreshes Active Now after a bulk status change, since history lists running jobs too', async () => {
        // listJobs() pages over ALL jobs, so a running job appears in the history
        // list and can be bulk-marked terminal, which must retire its Active Now
        // card as well.
        const active = document.getElementById('td-active-results');

        await dashboardBulkStatus('completed');

        expect(window.htmx.trigger).toHaveBeenCalledWith(active, 'refresh');
    });

    it('does not fire refresh at the container, which listens for nothing', async () => {
        await dashboardBulkDelete();

        expect(window.htmx.trigger).not.toHaveBeenCalledWith(content, 'refresh');
    });

    it('says a plain delete succeeded', async () => {
        await dashboardBulkDelete();

        expect(toast.success).toHaveBeenCalledWith('2 runs deleted.');
        expect(toast.warning).not.toHaveBeenCalled();
    });

    it('warns which runs were kept for their staged files and what to do next', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {deleted: 1, kept: 1}}),
        }));

        await dashboardBulkDelete();

        expect(toast.warning).toHaveBeenCalledWith(
            'Kept 1 run that has staged files waiting, and deleted 1. Accept or reject its staged files, then delete it.',
        );
        expect(toast.success).not.toHaveBeenCalled();
    });

    it('warns which runs were kept because they are still running', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {deleted: 1, kept: 0, active: 1}}),
        }));

        await dashboardBulkDelete();

        expect(toast.warning).toHaveBeenCalledWith(
            'Kept 1 run that is still queued or running, and deleted 1. Delete it once it finishes.',
        );
        expect(toast.success).not.toHaveBeenCalled();
    });

    /** @returns {boolean[]} whether each status override is hidden */
    function overridesHidden() {
        return Array.from(document.querySelectorAll('[data-action="dashboard.bulk-status"]')).map((b) => b.hidden);
    }

    it('hides the status overrides while every selected run has finished', () => {
        expect(overridesHidden()).toEqual([true, true, true]);
    });

    it('shows the status overrides once the selection holds an unfinished run, and hides them when it leaves', () => {
        dashboardRowToggle(7, true, true);
        expect(overridesHidden()).toEqual([false, false, false]);

        dashboardRowToggle(7, false, true);
        expect(overridesHidden()).toEqual([true, true, true]);
    });

    it('reads the unfinished mark from each row when the header checkbox selects the page', () => {
        dashboardToggleSelectAll(true);
        expect(overridesHidden()).toEqual([false, false, false]);
    });

    it('hides the status overrides after a refresh redraws the selected run as finished', () => {
        dashboardRowToggle(7, true, true);
        installDashboardBulk();
        expect(overridesHidden()).toEqual([false, false, false]); // precondition

        delete document.querySelector('[data-job-id="7"]').dataset.unfinished;
        document.dispatchEvent(new Event('htmx:afterSettle'));

        expect(overridesHidden()).toEqual([true, true, true]);
    });

    it('says how many runs a status override changed and warns about one still running', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {changed: 1, finished: 2, live: 1}}),
        }));

        await dashboardBulkStatus('failed');

        expect(toast.warning).toHaveBeenCalledWith(
            '1 run marked failed. 2 runs had finished and were left unchanged.'
            + ' 1 run is still running and was left unchanged. Stop it with Cancel.',
        );
        expect(toast.success).not.toHaveBeenCalled();
    });

    it('informs rather than warns when the only runs left had finished', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {changed: 2, finished: 1, live: 0}}),
        }));

        await dashboardBulkStatus('canceled');

        expect(toast.info).toHaveBeenCalledWith('2 runs marked canceled. 1 run had finished and was left unchanged.');
    });

    it('marks the row of a checked box, every row from the header box, and none after Clear', () => {
        const row = (id) => document.getElementById(`td-history-job-${id}`);
        const box = row(7).querySelector('.td-row-checkbox');
        box.setAttribute('data-action-change', 'dashboard.row-toggle');
        box.checked = true;
        box.dispatchEvent(new Event('change', {bubbles: true}));
        expect(row(7).classList.contains('is-selected')).toBe(true);

        const all = document.getElementById('td-select-all');
        all.setAttribute('data-action-change', 'dashboard.select-all');
        all.checked = true;
        all.dispatchEvent(new Event('change', {bubbles: true}));
        expect([5, 6, 7].every((id) => row(id).classList.contains('is-selected'))).toBe(true);

        document.querySelector('[data-action="dashboard.clear"]').click();
        expect(document.querySelectorAll('.td-row.is-selected')).toHaveLength(0);
    });

    it('clears the selection and hides the bar from its Clear button', () => {
        const bar = document.getElementById('td-bulk-bar');
        expect(bar.hidden).toBe(false); // precondition: two rows are selected

        bar.querySelector('[data-action="dashboard.clear"]').click();

        expect(bar.hidden).toBe(true);
        expect(document.querySelectorAll('.td-row-checkbox:checked')).toHaveLength(0);
    });
});

describe('the kept-for-staged-files message', () => {
    it('counts several kept runs and leaves out a delete that removed none', () => {
        expect(dashboardKeptForStagedFilesMessage(0, 3)).toBe(
            'Kept 3 runs that have staged files waiting. Accept or reject their staged files, then delete them.',
        );
    });
});

describe('the kept-runs message', () => {
    it('names the staged files alone when no run is active', () => {
        expect(dashboardKeptJobsMessage(2, 1, 0)).toBe(dashboardKeptForStagedFilesMessage(2, 1));
    });

    it('counts several active runs', () => {
        expect(dashboardKeptJobsMessage(0, 0, 3)).toBe(
            'Kept 3 runs that are still queued or running. Delete them once they finish.',
        );
    });

    it('names both reasons when runs are active and others hold staged files', () => {
        expect(dashboardKeptJobsMessage(4, 2, 1)).toBe(
            'Kept 1 run that is still queued or running and 2 runs that have staged files waiting, and deleted 4.'
            + ' Delete each one once it finishes and its staged files are accepted or rejected.',
        );
    });
});

describe('the status override message', () => {
    it('counts the changed runs alone when nothing was left', () => {
        expect(dashboardStatusSetMessage('completed', 1, 0, 0)).toBe('1 run marked completed.');
        expect(dashboardStatusSetMessage('completed', 0, 0, 0)).toBe('0 runs marked completed.');
    });

    it('leaves out the changed count when none changed and says why', () => {
        expect(dashboardStatusSetMessage('failed', 0, 3, 0)).toBe('3 runs had finished and were left unchanged.');
        expect(dashboardStatusSetMessage('failed', 0, 0, 2)).toBe(
            '2 runs are still running and were left unchanged. Stop them with Cancel.',
        );
    });
});

describe('the reviewed message', () => {
    it('counts every run when all of them changed', () => {
        expect(dashboardReviewedMessage(true, 1, 1)).toBe('1 run marked reviewed.');
        expect(dashboardReviewedMessage(false, 3, 3)).toBe('3 runs marked unreviewed.');
    });

    it('says why some runs stayed as they were', () => {
        expect(dashboardReviewedMessage(true, 2, 5)).toBe('2 of 5 runs marked reviewed. The others had no errors or were reviewed already.');
        expect(dashboardReviewedMessage(true, 2, 3)).toBe('2 of 3 runs marked reviewed. The other had no errors or was reviewed already.');
        expect(dashboardReviewedMessage(false, 1, 2)).toBe('1 of 2 runs marked unreviewed. The other was not reviewed.');
        expect(dashboardReviewedMessage(false, 1, 4)).toBe('1 of 4 runs marked unreviewed. The others were not reviewed.');
    });

    it('says what is true of one run that did not change', () => {
        expect(dashboardReviewedMessage(false, 0, 1)).toBe('The run is not reviewed.');
        expect(dashboardReviewedMessage(true, 0, 1)).toBe('The run has no errors or is reviewed already.');
    });

    it('says so when no run changed', () => {
        expect(dashboardReviewedMessage(true, 0, 3)).toBe('None of the 3 runs changed. They have no errors or are reviewed already.');
        expect(dashboardReviewedMessage(false, 0, 1200)).toBe('None of the 1,200 runs are reviewed.');
        expect(dashboardReviewedMessage(true, 0, 0)).toBe('No runs match the filter.');
    });
});

describe('the review actions', () => {
    beforeAll(() => installActionDelegation());

    /** @type {HTMLDivElement} */
    let content;
    let originalHtmx;
    let originalFetch;

    beforeEach(() => {
        originalHtmx = window.htmx;
        originalFetch = global.fetch;
        window.htmx = {trigger: vi.fn()};
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {changed: 2, requested: 2}}),
        }));
        content = document.createElement('div');
        content.id = 'task-activity-content';
        content.innerHTML = `
            <input type="hidden" name="trigger_source" value="">
            <input type="radio" name="date_range" value="week">
            <input type="radio" name="date_range" value="month" checked>
            <input type="radio" name="status" value="" >
            <input type="radio" name="status" value="errors" checked>
            <input type="search" name="search" value="remux">
            <input type="hidden" name="kind" value="user">
            <div id="td-history-results">
                <input type="hidden" name="page" value="3">
                <input type="hidden" name="show_reviewed" value="0">
                <input type="checkbox" class="td-row-checkbox" data-job-id="5">
                <input type="checkbox" class="td-row-checkbox" data-job-id="6">
                <button type="button" data-action="dashboard.review" data-job-id="5" data-reviewed="1">Mark Reviewed</button>
                <div class="bulk-bar" id="td-bulk-bar" hidden><span id="td-bulk-count-num">0</span></div>
            </div>
            <div id="td-active-results"></div>`;
        document.body.appendChild(content);
    });

    afterEach(() => {
        dashboardRowToggle(5, false);
        dashboardRowToggle(6, false);
        dashboardRowToggle(7, false);
        content.remove();
        window.htmx = originalHtmx;
        global.fetch = originalFetch;
        vi.clearAllMocks();
    });

    it('reads the filter fields the list sends, and only those', () => {
        expect(dashboardFilterFields()).toEqual({
            trigger_source: '',
            date_range: 'month',
            status: 'errors',
            search: 'remux',
            kind: 'user',
            show_reviewed: '0',
        });
    });

    it('marks one row from its button and refreshes the history', async () => {
        content.querySelector('[data-action="dashboard.review"]').click();
        await vi.waitFor(() => expect(window.htmx.trigger).toHaveBeenCalled());

        const [url, init] = global.fetch.mock.calls[0];
        expect(url).toBe('/ui/tasks/bulk-review');
        expect(JSON.parse(init.body)).toMatchObject({job_ids: [5], reviewed: '1'});
        expect(init.headers['X-CSRF-Token']).toBeTruthy();
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('td-history-results'), 'refresh');
    });

    it('clears the mark on a row', async () => {
        await dashboardReviewRow(9, false);

        expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toMatchObject({job_ids: [9], reviewed: '0'});
    });

    it('marks the selection and says how many changed', async () => {
        dashboardRowToggle(5, true);
        dashboardRowToggle(6, true);

        await dashboardBulkReview(true);

        expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toMatchObject({job_ids: [5, 6], reviewed: '1'});
        expect(toast.success).toHaveBeenCalledWith('2 runs marked reviewed.');
        expect(document.getElementById('td-bulk-bar').hidden).toBe(true);
    });

    it('says so when part of the selection could not be marked', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {changed: 1, requested: 2}}),
        }));
        dashboardRowToggle(5, true);
        dashboardRowToggle(6, true);

        await dashboardBulkReview(true);

        expect(toast.info).toHaveBeenCalledWith('1 of 2 runs marked reviewed. The other had no errors or was reviewed already.');
    });

    it('confirms Review All with the count and sends the filter instead of ids', async () => {
        await dashboardReviewAll(38);

        expect(confirmDialog).toHaveBeenCalledWith(expect.objectContaining({message: '38 runs are marked reviewed.'}));
        const body = JSON.parse(global.fetch.mock.calls[0][1].body);
        expect(body).toMatchObject({scope: 'matching', reviewed: '1', status: 'errors', date_range: 'month', search: 'remux', kind: 'user', show_reviewed: '0'});
        expect(body.job_ids).toBeUndefined();
        expect(body.page).toBeUndefined();
        expect(toast.success).toHaveBeenCalledWith('2 runs marked reviewed.');
    });

    it('says so when Review All changed none of the runs', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {changed: 0, requested: 0}}),
        }));

        await dashboardReviewAll(3);

        expect(toast.info).toHaveBeenCalledWith('No runs match the filter.');
        expect(toast.success).not.toHaveBeenCalled();
    });

    it('sends nothing when Review All is canceled', async () => {
        confirmDialog.mockResolvedValueOnce(false);

        await dashboardReviewAll(4);

        expect(global.fetch).not.toHaveBeenCalled();
    });

    it('reports a refused request and refreshes nothing', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: false, error: 'No runs selected.'}),
        }));

        await dashboardReviewRow(5, true);

        expect(toast.error).toHaveBeenCalledWith('No runs selected.');
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });
});

describe('a row that stands for repeated errors', () => {
    beforeAll(() => {
        installActionDelegation();
        installDashboardBulk();
    });

    /** @type {HTMLDivElement} */
    let content;
    let originalHtmx;
    let originalFetch;

    beforeEach(() => {
        originalHtmx = window.htmx;
        originalFetch = global.fetch;
        window.htmx = {trigger: vi.fn()};
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {changed: 3, requested: 3}}),
        }));
        content = document.createElement('div');
        content.id = 'task-activity-content';
        content.innerHTML = `
            <div id="td-history-results">
                <input type="checkbox" id="td-select-all">
                <div id="td-history-job-30">
                    <label><input type="checkbox" class="td-row-checkbox" data-job-id="30" data-job-ids="30,29,28"
                           data-action-change="dashboard.row-toggle"></label>
                    <div class="td-row-group"><details class="reference-disclosure" data-job-ids="30,29,28"><summary>2 earlier runs</summary></details></div>
                    <button type="button" data-action="dashboard.review" data-job-id="30" data-job-ids="30,29,28" data-reviewed="1">Mark 3 runs reviewed</button>
                </div>
                <div id="td-history-job-27">
                    <input type="checkbox" class="td-row-checkbox" data-job-id="27">
                </div>
                <div class="bulk-bar" id="td-bulk-bar" hidden>
                    <strong><span id="td-bulk-count-num">0</span> selected</strong>
                    <button type="button" data-action="dashboard.bulk-status" data-status="completed" hidden>Mark Completed</button>
                </div>
            </div>
            <div id="td-active-results"></div>`;
        document.body.appendChild(content);
    });

    afterEach(() => {
        dashboardRowToggle([30, 29, 28, 27], false);
        const details = content.querySelector('details');
        if (details.open) {
            details.open = false;
            details.dispatchEvent(new Event('toggle'));
        }
        content.remove();
        window.htmx = originalHtmx;
        global.fetch = originalFetch;
        vi.clearAllMocks();
    });

    it('selects every run of the group from its checkbox', () => {
        const box = content.querySelector('[data-job-ids="30,29,28"].td-row-checkbox');
        box.checked = true;
        box.dispatchEvent(new Event('change', {bubbles: true}));

        expect(document.getElementById('td-bulk-count-num').textContent).toBe('3');
        expect(document.getElementById('td-bulk-bar').hidden).toBe(false);
        expect(content.querySelector('[data-action="dashboard.bulk-status"]').hidden).toBe(true);
    });

    it('marks every run of the group reviewed from the bulk bar', async () => {
        dashboardRowToggle([30, 29, 28], true);

        await dashboardBulkReview(true);

        expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toMatchObject({job_ids: [30, 29, 28], reviewed: '1'});
        expect(toast.success).toHaveBeenCalledWith('3 runs marked reviewed.');
    });

    it('checks the group box after a refresh only while all its runs are selected', () => {
        const box = content.querySelector('.td-row-checkbox');
        dashboardRowToggle([30, 29], true);
        document.dispatchEvent(new Event('htmx:afterSettle'));
        expect(box.checked).toBe(false);

        dashboardRowToggle(28, true);
        document.dispatchEvent(new Event('htmx:afterSettle'));
        expect(box.checked).toBe(true);
    });

    it('counts every run of the group when the header checkbox selects the page', () => {
        dashboardToggleSelectAll(true);

        expect(document.getElementById('td-bulk-count-num').textContent).toBe('4');
    });

    it('marks every run of the group from its review button', async () => {
        content.querySelector('[data-action="dashboard.review"]').click();
        await vi.waitFor(() => expect(global.fetch).toHaveBeenCalled());

        expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toMatchObject({job_ids: [30, 29, 28], reviewed: '1'});
    });

    it('keeps the disclosure open across a refresh of the history', () => {
        const details = content.querySelector('details');
        details.open = true;
        details.dispatchEvent(new Event('toggle'));

        const redrawn = document.createElement('div');
        redrawn.innerHTML = '<details class="reference-disclosure" data-job-ids="31,30,29,28"><summary>3 earlier runs</summary></details>';
        details.replaceWith(redrawn.firstElementChild);
        document.dispatchEvent(new Event('htmx:afterSettle'));

        expect(content.querySelector('details').open).toBe(true);
    });
});

describe('selecting every run the filter matches', () => {
    beforeAll(() => {
        installActionDelegation();
        installDashboardBulk();
    });

    /** @type {HTMLDivElement} */
    let content;
    let originalHtmx;
    let originalFetch;

    beforeEach(() => {
        originalHtmx = window.htmx;
        originalFetch = global.fetch;
        window.htmx = {trigger: vi.fn()};
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {changed: 38, requested: 38, finished: 0, live: 0, deleted: 36, kept: 1, active: 1}}),
        }));
        content = document.createElement('div');
        content.id = 'task-activity-content';
        content.innerHTML = `
            <input type="hidden" name="trigger_source" value="">
            <input type="radio" name="date_range" value="month" checked>
            <input type="radio" name="status" value="" checked>
            <input type="radio" name="status" value="errors">
            <input type="search" name="search" value="">
            <input type="hidden" name="kind" value="all">
            <div id="td-history-results">
                <input type="hidden" name="show_reviewed" value="0">
                <input type="checkbox" id="td-select-all">
                <input type="checkbox" class="td-row-checkbox" data-job-id="30" data-job-ids="30,29,28">
                <input type="checkbox" class="td-row-checkbox" data-job-id="27" data-action-change="dashboard.row-toggle">
                <div class="bulk-bar" id="td-bulk-bar" hidden data-matching-count="38" data-matching-unfinished="1">
                    <strong><span id="td-bulk-count-num">0</span> selected</strong>
                    <button type="button" data-action="dashboard.select-matching" hidden>Select All 38</button>
                    <button type="button" data-action="dashboard.bulk-status" data-status="completed" hidden>Mark Completed</button>
                    <button type="button" data-action="dashboard.clear">Clear</button>
                </div>
            </div>
            <div id="td-active-results"></div>`;
        document.body.appendChild(content);
    });

    afterEach(() => {
        content.querySelector('[data-action="dashboard.clear"]').click();
        content.remove();
        window.htmx = originalHtmx;
        global.fetch = originalFetch;
        vi.clearAllMocks();
    });

    function selectMatchingButton() {
        return /** @type {HTMLButtonElement} */ (content.querySelector('[data-action="dashboard.select-matching"]'));
    }

    function bar() {
        return /** @type {HTMLElement} */ (document.getElementById('td-bulk-bar'));
    }

    function sentBody() {
        return JSON.parse(global.fetch.mock.calls[0][1].body);
    }

    it('offers Select All only once the header checkbox has selected the page', () => {
        dashboardRowToggle(27, true);
        expect(selectMatchingButton().hidden).toBe(true);

        dashboardToggleSelectAll(true);
        expect(selectMatchingButton().hidden).toBe(false);
    });

    it('compares the matching runs with the selected runs rather than the rows', () => {
        bar().dataset.matchingCount = '4';
        dashboardToggleSelectAll(true);
        expect(document.getElementById('td-bulk-count-num').textContent).toBe('4');
        expect(selectMatchingButton().hidden).toBe(true);

        bar().dataset.matchingCount = '5';
        dashboardToggleSelectAll(true);
        expect(selectMatchingButton().hidden).toBe(false);
    });

    it('counts every matching run once selected and hides the offer', () => {
        dashboardToggleSelectAll(true);
        selectMatchingButton().click();

        expect(document.getElementById('td-bulk-count-num').textContent).toBe('38');
        expect(selectMatchingButton().hidden).toBe(true);
    });

    it('marks the matching runs reviewed by sending the filter instead of ids', async () => {
        dashboardToggleSelectAll(true);
        dashboardSelectMatching();

        await dashboardBulkReview(true);

        const body = sentBody();
        expect(global.fetch.mock.calls[0][0]).toBe('/ui/tasks/bulk-review');
        expect(body).toMatchObject({scope: 'matching', reviewed: '1', status: '', date_range: 'month', kind: 'all', show_reviewed: '0'});
        expect(body.job_ids).toBeUndefined();
        expect(toast.success).toHaveBeenCalledWith('38 runs marked reviewed.');
        expect(bar().hidden).toBe(true);
    });

    it('shows the status overrides from what the server says the filter may hold, and sends the filter', async () => {
        dashboardToggleSelectAll(true);
        dashboardSelectMatching();
        expect(content.querySelector('[data-action="dashboard.bulk-status"]').hidden).toBe(false);

        await dashboardBulkStatus('failed');

        expect(global.fetch.mock.calls[0][0]).toBe('/ui/tasks/bulk-status');
        // The override travels as set_status, so the filter's own status still names the runs.
        expect(sentBody()).toMatchObject({scope: 'matching', set_status: 'failed', status: ''});
        expect(sentBody().job_ids).toBeUndefined();
    });

    it('hides the status overrides when the filter holds only finished runs', () => {
        bar().dataset.matchingUnfinished = '0';
        dashboardToggleSelectAll(true);
        dashboardSelectMatching();

        expect(content.querySelector('[data-action="dashboard.bulk-status"]').hidden).toBe(true);
    });

    it('confirms a delete with the count and reports the runs the server kept', async () => {
        dashboardToggleSelectAll(true);
        dashboardSelectMatching();

        await dashboardBulkDelete();

        expect(confirmDialog).toHaveBeenCalledWith(expect.objectContaining({
            title: 'Delete Runs',
            message: 'This deletes 38 runs from the task history. No media file is touched.',
        }));
        expect(global.fetch.mock.calls[0][0]).toBe('/ui/tasks/bulk-delete');
        expect(sentBody()).toMatchObject({scope: 'matching', status: ''});
        expect(sentBody().job_ids).toBeUndefined();
        expect(toast.warning).toHaveBeenCalledWith(
            'Kept 1 run that is still queued or running and 1 run that has staged files waiting, and deleted 36.'
            + ' Delete each one once it finishes and its staged files are accepted or rejected.',
        );
    });

    it('sends nothing when the delete is canceled', async () => {
        confirmDialog.mockResolvedValueOnce(false);
        dashboardToggleSelectAll(true);
        dashboardSelectMatching();

        await dashboardBulkDelete();

        expect(global.fetch).not.toHaveBeenCalled();
    });

    it('goes back to the checked runs when a row is unchecked', async () => {
        dashboardToggleSelectAll(true);
        dashboardSelectMatching();

        const box = /** @type {HTMLInputElement} */ (content.querySelector('[data-job-id="27"]'));
        box.checked = false;
        box.dispatchEvent(new Event('change', {bubbles: true}));
        await dashboardBulkReview(false);

        expect(sentBody()).toMatchObject({job_ids: [30, 29, 28], reviewed: '0'});
        expect(sentBody().scope).toBeUndefined();
    });

    it('keeps the selection on another page of the same filter and checks its rows', () => {
        dashboardToggleSelectAll(true);
        dashboardSelectMatching();

        const next = document.createElement('div');
        next.innerHTML = '<input type="checkbox" class="td-row-checkbox" data-job-id="12">';
        content.querySelector('#td-history-results').prepend(next.firstElementChild);
        document.dispatchEvent(new Event('htmx:afterSettle'));

        expect(/** @type {HTMLInputElement} */ (content.querySelector('[data-job-id="12"]')).checked).toBe(true);
        expect(document.getElementById('td-bulk-count-num').textContent).toBe('38');
    });

    it('ends Select All when the filter changes', async () => {
        dashboardToggleSelectAll(true);
        dashboardSelectMatching();

        /** @type {HTMLInputElement} */ (content.querySelector('[name="status"][value="errors"]')).checked = true;
        document.dispatchEvent(new Event('htmx:afterSettle'));
        await dashboardBulkReview(true);

        expect(sentBody().scope).toBeUndefined();
        expect(sentBody().job_ids).toEqual([30, 29, 28, 27]);
    });
});

describe('the Failed row Retry', () => {
    let originalHtmx;

    beforeEach(() => {
        originalHtmx = window.htmx;
        window.htmx = {trigger: vi.fn()};
        document.body.innerHTML = '<div id="task-activity-content"><div id="td-history-results"></div><div id="td-active-results"></div></div>';
    });

    afterEach(() => {
        document.body.innerHTML = '';
        window.htmx = originalHtmx;
        vi.clearAllMocks();
    });

    /**
     * @param {boolean} successful
     * @param {object} body
     */
    function answer(successful, body) {
        return {detail: {successful, xhr: {responseText: JSON.stringify(body)}}};
    }

    it('words a started, a queued and a joined Run Again as running the task again', () => {
        expect(dashboardRetriedMessage({job_id: 41, status: 'starting'})).toBe('Running again as task #41.');
        expect(dashboardRetriedMessage({job_id: 42, status: 'queued'})).toBe('Running again as task #42, which waits in the queue.');
        expect(dashboardRetriedMessage({job_id: 43, status: 'queued', deduplicated: true})).toBe('Running again in task #43, which was already queued.');
    });

    it('toasts the new run and refreshes the history so the row shows it', () => {
        dashboardHandleRetried(answer(true, {ok: true, data: {job_id: 41, status: 'starting'}}));

        expect(toast.success).toHaveBeenCalledWith('Running again as task #41.');
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('td-history-results'), 'refresh');
    });

    it('says why a refused retry did not start, and refreshes nothing', () => {
        dashboardHandleRetried(answer(false, {ok: false, error: {message: 'Task not found: #9'}}));
        dashboardHandleRetried(answer(false, {}));

        expect(toast.error).toHaveBeenNthCalledWith(1, 'Task not found: #9');
        expect(toast.error).toHaveBeenNthCalledWith(2, 'The retry did not start.');
        expect(toast.success).not.toHaveBeenCalled();
        expect(window.htmx.trigger).not.toHaveBeenCalled();
    });
});
