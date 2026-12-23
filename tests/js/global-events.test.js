/**
 * Tests the document-level global handlers wired by initApp() in
 * global-events.js: the top-search suggestion actions and the two live-update
 * listeners that drive the row status lane. Escape belongs to
 * app/escape-layers, whose own tests and escape-layers-surfaces.test.js cover it.
 *
 * Mirrors: web/assets/js/app/global-events.js
 * src/Web/Views/partials/_top-search-suggestions.php
 *
 * Only the canvas grid is a stand-in: the files the task events reach are `tr.media-row`
 * rows that support/fixture-row-grid.js holds as the grid's rows, with their task state in
 * their attributes. Each case is pinned on what the rows show after the event rather than
 * on which spy was called.
 */

import {beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {fixtureRowGrid, resetFixtureRowGrid} from './support/fixture-row-grid.js';

vi.mock('app/media-grid', async (importOriginal) => ({...(await importOriginal()), getMediaGrid: () => fixtureRowGrid()}));

import {initApp, initHtmxHooks} from 'app/global-events';
import {createComboBox} from 'app/combobox';
import {appState} from 'app/state';
import {toast} from 'app/toast';
import {laneRowForFile, laneStateByFileId, laneTooltipText, pendingJobStatusMap} from 'app/row-status';

/** Dispatch a bubbling click, as a real one would arrive at the document handler. */
function click(el) {
    el.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
}

beforeAll(() => {
    // Wires the document click and window task-progress-event listeners once.
    // Every init inside is guard-clause based, so the sparse jsdom DOM is fine.
    initApp();
});

beforeEach(() => {
    document.body.innerHTML = '';
    appState.selectMode = false;
    resetFixtureRowGrid();
    laneStateByFileId.clear();
    pendingJobStatusMap.clear();
});

// top-search suggestion actions

describe('title suggestions', () => {
    it('leaves Ctrl-click to the result link', () => {
        document.body.innerHTML = '<a href="#result" data-action="select-suggestion-title"'
            + ' data-title-path="/movies/Batman (1989)" data-title-id="42">Batman</a>';
        const item = document.querySelector('[data-action="select-suggestion-title"]');
        const click = new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true});

        item.dispatchEvent(click);

        expect(click.defaultPrevented).toBe(false);
    });

    it('handles an ordinary click without following the link', () => {
        document.body.setAttribute('data-page', 'settings');
        document.body.innerHTML = '<a href="#result" data-action="select-suggestion-title"'
            + ' data-title-path="/movies/Batman (1989)" data-title-id="42" data-title-name="Batman">Batman</a>';
        const item = document.querySelector('[data-action="select-suggestion-title"]');
        const assign = vi.fn();
        const realLocation = window.location;
        Object.defineProperty(window, 'location', {
            configurable: true,
            writable: true,
            value: {assign, href: 'http://localhost/settings'},
        });

        try {
            const click = new MouseEvent('click', {bubbles: true, cancelable: true});
            item.dispatchEvent(click);
            expect(click.defaultPrevented).toBe(true);
            expect(assign).toHaveBeenCalledWith(expect.stringMatching(/^\/media\/title\/42\/batman(\?|$)/));
        } finally {
            Object.defineProperty(window, 'location', {
                configurable: true,
                writable: true,
                value: realLocation,
            });
            document.body.removeAttribute('data-page');
        }
    });
});

describe('"Scan this path" suggestion', () => {
    function renderSuggestion(path) {
        appState.csrfToken = '';
        window.mediaUiBootstrap.csrfToken = '';
        document.body.innerHTML = '<meta name="csrf-token" content="tok-123">'
            + `<button type="button" data-action="scan-this-path" data-path="${path}">Scan this path</button>`;
        return document.querySelector('[data-action="scan-this-path"]');
    }

    /**
     * The button sits inside a form-ish suggestion list; letting the default
     * through would navigate away before the POST is even sent.
     */
    it('swallows the default action', () => {
        const btn = renderSuggestion('/media/Series');
        globalThis.fetch = () => new Promise(() => {});

        const event = new MouseEvent('click', {bubbles: true, cancelable: true});
        btn.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
    });

    // Scans are slow to start and the button gives no other feedback. Without
    // the disable, an impatient second click dispatches a second scan of the
    // same path.
    it('disables itself while the request is in flight', () => {
        const btn = renderSuggestion('/media/Series');
        globalThis.fetch = () => new Promise(() => {});

        click(btn);

        expect(btn.disabled).toBe(true);
        expect(btn.classList.contains('is-loading')).toBe(true);
    });

    it('posts the path with the page CSRF token', () => {
        const btn = renderSuggestion('/media/Series/Show');
        let seen = null;
        globalThis.fetch = (url, init) => {
            seen = {url, init};
            return new Promise(() => {});
        };

        click(btn);

        expect(seen.url).toBe('/ui/media/scan-path');
        expect(seen.init.method).toBe('POST');
        expect(seen.init.headers['X-CSRF-Token']).toBe('tok-123');
        expect(seen.init.body.get('path')).toBe('/media/Series/Show');
        expect(seen.init.body.get('_csrf')).toBe('tok-123');
    });

    it('prefers the state token over a stale suggestion meta token', () => {
        const btn = renderSuggestion('/media/Series/Show');
        appState.csrfToken = 'current-state-token';
        globalThis.fetch = vi.fn(() => new Promise(() => {}));

        click(btn);

        const [, init] = fetch.mock.calls[0];
        expect(init.headers['X-CSRF-Token']).toBe('current-state-token');
        expect(init.body.get('_csrf')).toBe('current-state-token');
        expect(init.credentials).toBe('same-origin');
    });

    it('does nothing for a button carrying no path', () => {
        const btn = renderSuggestion('');
        let called = false;
        globalThis.fetch = () => {
            called = true;
            return new Promise(() => {});
        };

        click(btn);

        expect(called).toBe(false);
        expect(btn.disabled).toBe(false);
    });

    /**
     * A rejected dispatch must hand the button back. Leaving it disabled
     * strands the user on a dead control with no way to retry short of a
     * reload, and the error is often transient (a scan already running).
     */
    it('re-enables the button when the server refuses the scan', async () => {
        const btn = renderSuggestion('/media/Series');
        globalThis.fetch = () => Promise.resolve({json: () => Promise.resolve({ok: false, error: 'Already running'})});

        click(btn);
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(btn.disabled).toBe(false);
        expect(btn.classList.contains('is-loading')).toBe(false);
    });

    it('names a folder whole whose name holds a backslash', async () => {
        const btn = renderSuggestion('/media/AC\\DC');
        globalThis.fetch = () => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {job_id: 9}})});
        const success = vi.spyOn(toast, 'success').mockImplementation(() => {});

        try {
            click(btn);
            await vi.waitFor(() => expect(success).toHaveBeenCalled());

            expect(success.mock.calls[0][0]).toBe('Tabularr is scanning \u2068AC\\DC\u2069.');
        } finally {
            success.mockRestore();
        }
    });

    it('stays on the page once the scan starts, with a button that opens the folder', async () => {
        const btn = renderSuggestion('S:\\media\\Series');
        document.body.insertAdjacentHTML('afterbegin', '<input id="top-search">');
        globalThis.fetch = () => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {job_id: 9}})});
        const assign = vi.fn();
        const realLocation = window.location;
        Object.defineProperty(window, 'location', {configurable: true, writable: true, value: {assign, href: 'http://localhost/settings/general'}});
        const success = vi.spyOn(toast, 'success').mockImplementation(() => {});

        try {
            click(btn);
            await vi.waitFor(() => expect(success).toHaveBeenCalled());

            expect(assign).not.toHaveBeenCalled();
            expect(btn.disabled).toBe(false);
            const [message, options] = success.mock.calls[0];
            expect(message).toBe('Tabularr is scanning ⁨Series⁩.');
            expect(options.anchor).toBe(document.getElementById('top-search'));
            expect(options.action.label).toBe('Open in Media Table');
            options.action.onClick();
            expect(assign).toHaveBeenCalledWith('/media?path=' + encodeURIComponent('S:\\media\\Series'));
        } finally {
            success.mockRestore();
            Object.defineProperty(window, 'location', {configurable: true, writable: true, value: realLocation});
        }
    });

    it('re-enables the button when the request never lands', async () => {
        const btn = renderSuggestion('/media/Series');
        globalThis.fetch = () => Promise.reject(new Error('offline'));

        click(btn);
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(btn.disabled).toBe(false);
        expect(btn.classList.contains('is-loading')).toBe(false);
    });
});

// task-progress-event → row status lane

describe('task-progress-event row-status mapping', () => {
    /**
     * Render rows in these states, fire a task.progress payload of their job at the window
     * listener, and return the states the rows show after it.
     *
     * @param {string} jobId
     * @param {Record<string, unknown>} payload
     * @param {Array<string | null>} before
     */
    function fireProgress(jobId, payload, before) {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + before.map((state, index) => `<tr class="media-row" data-row-id="${index + 1}"${state ? ` data-row-status="${state}" data-task-job-id="${jobId}"` : ''}>`
                + '<td class="col-select row-lane"></td></tr>').join('')
            + '</tbody></table></div>';

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_key: 'user-convert-to-mkv', task_job_id: jobId, ...payload}),
        }));

        return Array.from(document.querySelectorAll('tr.media-row'), (row) => row.getAttribute('data-row-status'));
    }

    /** A file the run worked on has its own result by the time the run ends. */
    it.each([
        ['completed', ['completed', 'updated', null]],
        ['failed', ['failed', 'updated', null]],
        ['completed_with_errors', [null, 'updated', null]],
        ['canceled', [null, 'updated', null]],
    ])('leaves no result on a file a %s run never reached, and leaves no row running', (status, after) => {
        expect(fireProgress('9003', {status}, ['scanning', 'updated', 'queued'])).toEqual(after);
    });

    it('runs the row of the file a progress event names as in flight, and no other', () => {
        expect(fireProgress('9011', {status: 'running', current_media_file_id: 2}, ['queued', 'queued', 'queued'])).toEqual(['queued', 'scanning', 'queued']);
    });

    /** The run's order is not the table's, so a count in a message says nothing about a row. */
    it.each([
        'Processing file 2/3: /media/A/e2.mkv',
        'Processing file 2 of 3…',
        'Working…',
    ])('marks no row from the message "%s"', (message) => {
        expect(fireProgress('9050', {status: 'running', message}, ['queued', 'queued', 'queued'])).toEqual(['queued', 'queued', 'queued']);
    });

    // A cancel that has been asked for but not yet honored is still work in
    // progress. Showing it as terminal would claim the job stopped when the
    // worker is still mid-file.
    it('keeps a cancel_requested row spinning until the cancel actually lands', () => {
        expect(fireProgress('9012', {status: 'cancel_requested'}, ['scanning'])).toEqual(['scanning']);
    });

    it('leaves a row alone for a status it has never heard of', () => {
        expect(fireProgress('9013', {status: 'quiesced'}, ['queued', null])).toEqual(['queued', null]);
    });

    /**
     * A finished row must not be un-finished by a progress event that arrives late, or the row
     * flips back to a spinner after the work is visibly done.
     */
    it.each(['completed', 'failed', 'updated'])('does not walk a %s row back to a running status', (state) => {
        expect(fireProgress('9014', {status: 'running', current_media_file_id: 1}, [state])).toEqual([state]);
        expect(fireProgress('9014', {status: 'queued'}, [state])).toEqual([state]);
    });

    it('takes a row over for the file in flight of a later run', () => {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="7" data-row-status="updated" data-task-job-id="9015" data-task-label="Remux"><td class="col-select row-lane"></td></tr>'
            + '</tbody></table></div>';

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_key: 't', task_label: 'Extract Audio', task_job_id: '9016', status: 'running', current_media_file_id: 7}),
        }));

        expect(laneTooltipText(/** @type {any} */ (laneRowForFile(7)))).toBe('Extract Audio is running on this file. Select to see what the task did.');
    });

    /**
     * A rejected payload must be dropped BEFORE the listener does anything, not
     * merely produce no row change. Every event also pokes the sidebar scan
     * widget, and the row-status guards downstream would silently absorb a
     * garbage payload while that refresh still fired.
     *
     * `_diag.sidebarRefreshCount` is the observable: triggerSidebarScanRefresh()
     * increments it and calls `htmx.trigger`, both of which need window.htmx to
     * exist, so the stub below is what makes this assertion able to fail at all.
     *
     * @param {*} detail
     * @returns {number} sidebar refreshes caused by the event
     */
    function refreshesCausedBy(detail) {
        document.body.innerHTML = '<div id="sidebar-scan-activity"></div>'
            + '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="7" data-row-status="queued" data-task-job-id="9020"><td class="col-select row-lane"></td></tr>'
            + '</tbody></table></div>';
        window.htmx = {trigger: () => {}, ajax: () => {}};
        window.appState._lastSidebarScanRefreshAt = 0;
        const before = window.appState._diag.sidebarRefreshCount;

        window.dispatchEvent(new CustomEvent('task-progress-event', {detail}));

        const caused = window.appState._diag.sidebarRefreshCount - before;
        delete window.htmx;
        return caused;
    }

    // Precondition for the two rejection cases below: a well-formed event DOES
    // reach the sidebar, so a count of 0 there means something.
    it('pokes the sidebar scan widget for a well-formed event', () => {
        expect(refreshesCausedBy(JSON.stringify({task_key: 't', task_job_id: '9020', status: 'running'}))).toBe(1);
    });

    it('ignores a payload that is not JSON', () => {
        expect(refreshesCausedBy('{not json')).toBe(0);
        expect(document.querySelector('tr.media-row').getAttribute('data-row-status')).toBe('queued');
    });

    it('ignores a payload that is not an object', () => {
        expect(refreshesCausedBy('"just a string"')).toBe(0);
        expect(document.querySelector('tr.media-row').getAttribute('data-row-status')).toBe('queued');
    });

    it('names the task the row status lane explains', () => {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="1" data-row-status="queued" data-task-job-id="9060"><td class="col-select row-lane"></td></tr>'
            + '</tbody></table></div>';
        window.appState.taskDefinitions = [{key: '4c0462e8', label: 'Convert to MKV'}];

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_key: '4c0462e8', task_job_id: '9060', status: 'running'}),
        }));

        const row = document.querySelector('tr.media-row');
        expect(row.getAttribute('data-task-label')).toBe('Convert to MKV');
        expect(laneTooltipText(/** @type {any} */ (laneRowForFile(1))))
            .toBe('Convert to MKV is waiting to run on this file. Select to see what the task did.');
        window.appState.taskDefinitions = [];
    });

    /** The server names the task on the event, which outranks the page's definitions. */
    it('prefers the label the event carries', () => {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="1" data-row-status="queued" data-task-job-id="9062"><td class="col-select row-lane"></td></tr>'
            + '</tbody></table></div>';

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_key: 'c89a360c', task_label: 'Edit Tracks', task_job_id: '9062', status: 'running'}),
        }));

        expect(document.querySelector('tr.media-row').getAttribute('data-task-label')).toBe('Edit Tracks');
    });

    it('falls back to the raw task id when no definition carries a label', () => {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="1" data-row-status="queued" data-task-job-id="9061"><td class="col-select row-lane"></td></tr>'
            + '</tbody></table></div>';

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_key: 'system-library-scan', task_job_id: '9061', status: 'running'}),
        }));

        expect(document.querySelector('tr.media-row').getAttribute('data-task-label')).toBe('system-library-scan');
    });

    it('survives an event for a row that is not rendered', () => {
        document.body.innerHTML = '<div id="media-table-wrapper"><table><tbody></tbody></table></div>';

        expect(() => window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_key: 't', task_job_id: '9080', current_media_file_id: 999, status: 'running'}),
        }))).not.toThrow();
    });

    it('accepts an already-parsed payload object as well as a JSON string', () => {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="1" data-row-status="scanning" data-task-job-id="9090"><td class="col-select row-lane"></td></tr>'
            + '</tbody></table></div>';

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: {task_key: 't', task_job_id: '9090', status: 'completed'},
        }));

        expect(document.querySelector('tr.media-row').getAttribute('data-row-status')).toBe('completed');
    });
});

// task-file-updated-event → per-file row status

describe('task-file-updated-event', () => {
    /**
     * The server emits one file.updated per file as it finishes, ahead of the
     * batch-level task.progress event. Its status vocabulary is the ITEM
     * outcome (success/errored/skipped), not the job status the other listener
     * maps. The two tables are deliberately different.
     *
     * @param {number} mediaFileId
     * @param {string} status
     * @param {string} [jobId]
     */
    function fireFileUpdated(mediaFileId, status, jobId = '9100') {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="11" data-row-status="scanning"><td class="col-select row-lane"></td></tr>'
            + '</tbody></table></div>';

        window.dispatchEvent(new CustomEvent('task-file-updated-event', {
            detail: JSON.stringify({media_file_id: mediaFileId, lane: status === 'errored' ? 'failed' : status === 'skipped' ? 'unchanged' : 'updated', status, task_job_id: jobId}),
        }));

        return document.querySelector('tr.media-row');
    }

    /**
     * Fire a file.updated payload with the live-update debug log on, and hand
     * back everything it recorded. Used to tell "dropped early" apart from
     * "looked for the row and missed". Two paths that leave the DOM identical.
     *
     * @param {object} payload
     * @returns {string} the concatenated log messages
     */
    function liveLogFor(payload) {
        const spy = vi.spyOn(console, 'log').mockImplementation(() => {});
        const warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => {});
        window.appState.liveUpdateDebugEnabled = true;
        window.mediaUiLiveLogs = [];
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="11" data-row-status="scanning"><td class="col-select row-lane"></td></tr>'
            + '</tbody></table></div>';

        window.dispatchEvent(new CustomEvent('task-file-updated-event', {detail: JSON.stringify(payload)}));

        const messages = (window.mediaUiLiveLogs || []).map((entry) => String(entry?.message ?? entry)).join(' ');
        window.appState.liveUpdateDebugEnabled = false;
        spy.mockRestore();
        warnSpy.mockRestore();
        return messages;
    }

    it('maps a successful file to completed', () => {
        expect(fireFileUpdated(11, 'success').getAttribute('data-row-status')).toBe('updated');
    });

    it('maps an errored file to failed', () => {
        expect(fireFileUpdated(11, 'errored').getAttribute('data-row-status')).toBe('failed');
    });

    // A skipped file is neither a success nor a failure, so it maps to its own
    // row status rather than collapsing into either.
    it('keeps skipped distinct from both completed and failed', () => {
        expect(['completed', 'failed']).not.toContain(
            fireFileUpdated(11, 'skipped').getAttribute('data-row-status'),
        );
    });

    /**
     * Regression: "skipped" was absent from row-status.js's ROW_STATUS_PRIORITY,
     * so it took the `?? 0` default and canApplyRowStatusTransition() refused it
     * from queued (1) and scanning (2). The only two states a row is in when
     * its file finishes. The listener mapped the status correctly and the paint
     * was then thrown away, so a skipped file spun forever. Third face of the
     * bug already fixed for "canceled" and "completed_with_errors" above.
     *
     * This is the assertion that matters: the row must LEAVE the spinner.
     */
    it('stops a skipped row spinning once its file is done', () => {
        expect(fireFileUpdated(11, 'skipped').getAttribute('data-row-status')).toBe('unchanged');
    });

    it('does paint skipped onto a row that had not started yet', () => {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="11"><td class="col-select row-lane"></td></tr>'
            + '</tbody></table></div>';

        window.dispatchEvent(new CustomEvent('task-file-updated-event', {
            detail: JSON.stringify({media_file_id: 11, task_job_id: 9101, status: 'skipped', lane: 'unchanged'}),
        }));

        expect(document.querySelector('tr.media-row').getAttribute('data-row-status')).toBe('unchanged');
    });

    it('maps completed to completed', () => {
        expect(fireFileUpdated(11, 'completed').getAttribute('data-row-status')).toBe('updated');
    });

    it('ignores an event carrying no media file id', () => {
        expect(fireFileUpdated(0, 'success').getAttribute('data-row-status')).toBe('scanning');
    });

    /**
     * The id check has to come BEFORE the row lookup, not lean on it. Both
     * refuse to touch the DOM, so the row state alone cannot tell them apart,
     * but looking up `[data-row-id="0"]` and missing gets reported as
     * "row-not-found", i.e. as a rendering problem. Every id-less event would
     * then file a false missing-row warning, in the one log a live-update
     * problem is actually diagnosed from.
     */
    it('drops an id-less event outright instead of reporting a missing row', () => {
        expect(liveLogFor({status: 'success', lane: 'updated'})).not.toContain('row-not-found');
    });

    // The positive half: a row that genuinely is not rendered SHOULD be
    // reported that way. Without this the assertion above would also pass on a
    // logger that had simply stopped recording.
    /** The grid's row store takes the state of a file it does not hold, which its row draws once it arrives. */
    it('keeps the state of a file the grid does not hold', () => {
        expect(liveLogFor({media_file_id: 999, task_job_id: 9102, status: 'success', lane: 'updated'})).not.toContain('row-not-found');
        expect(fixtureRowGrid()?.store.get(999).lane).toBe('updated');
    });

    it('leaves the row of another file alone', () => {
        expect(fireFileUpdated(999, 'success').getAttribute('data-row-status')).toBe('scanning');
    });

    it('tags the row with the job that updated it', () => {
        expect(fireFileUpdated(11, 'success', '9100').getAttribute('data-task-job-id')).toBe('9100');
    });

    it('ignores a payload that is not JSON', () => {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="11" data-row-status="scanning"><td class="col-select row-lane"></td></tr>'
            + '</tbody></table></div>';

        window.dispatchEvent(new CustomEvent('task-file-updated-event', {detail: '{nope'}));

        expect(document.querySelector('tr.media-row').getAttribute('data-row-status')).toBe('scanning');
    });

    it('accepts an already-parsed payload object', () => {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="11" data-row-status="scanning"><td class="col-select row-lane"></td></tr>'
            + '</tbody></table></div>';

        window.dispatchEvent(new CustomEvent('task-file-updated-event', {
            detail: {media_file_id: 11, task_job_id: 9103, status: 'success', lane: 'updated'},
        }));

        expect(document.querySelector('tr.media-row').getAttribute('data-row-status')).toBe('updated');
    });
});

describe('media table request failures', () => {
    it('keeps the current table, lifts Loading, and shows the server validation message', () => {
        /** @type {Record<string, Function[]>} */
        const handlers = {};
        window.htmx = {
            on: (name, handler) => {
                handlers[name] = handlers[name] || [];
                handlers[name].push(handler);
            },
        };
        initHtmxHooks();
        document.body.innerHTML = '<div id="media-table-wrapper"><table><tbody>'
            + '<tr data-row-id="11"><td>existing row</td></tr>'
            + '</tbody></table></div><div id="media-table-overlay" class="is-visible"></div>';
        const wrapper = document.getElementById('media-table-wrapper');

        // A fetch names no source element, so htmx sends its failure to the body.
        handlers['htmx:responseError'].forEach((handler) => handler({
            target: document.body,
            detail: {
                elt: document.body,
                target: wrapper,
                xhr: {
                    status: 422,
                    responseText: JSON.stringify({error: 'Filter could not be applied. Select a comparison field.'}),
                    getResponseHeader: () => null,
                },
            },
        }));

        expect(document.querySelector('tr[data-row-id="11"]')?.textContent).toContain('existing row');
        expect(document.getElementById('toast-stack')?.textContent).toContain('Filter could not be applied');
        expect(document.getElementById('media-table-overlay')?.classList.contains('is-visible')).toBe(false);
        delete window.htmx;
    });
});

describe('a media table request the server never answered', () => {
    /** @type {Record<string, Function[]>} */
    let handlers = {};
    const visible = () => document.getElementById('media-table-overlay')?.classList.contains('is-visible');
    const send = (name, target) => handlers[name].forEach((handler) => handler({target: document.body, detail: {elt: document.body, target, xhr: {status: 0}}}));

    beforeEach(() => {
        handlers = {};
        window.htmx = {on: (name, handler) => (handlers[name] ??= []).push(handler)};
        initHtmxHooks();
        document.body.innerHTML = '<div id="media-table-wrapper"><p>existing row</p></div><div id="other"></div>'
            + '<div id="media-table-overlay" class="is-visible"></div>';
    });

    afterEach(() => {
        delete window.htmx;
    });

    it.each(['htmx:sendError', 'htmx:timeout'])('lifts Loading on %s, keeps the table, and says why', (name) => {
        send(name, document.getElementById('media-table-wrapper'));

        expect(visible()).toBe(false);
        expect(document.getElementById('media-table-wrapper')?.textContent).toBe('existing row');
        expect(document.getElementById('toast-stack')?.textContent).toContain('the server did not answer');
    });

    it('leaves Loading for a request of another part of the page', () => {
        send('htmx:sendError', document.getElementById('other'));

        expect(visible()).toBe(true);
    });
});

describe('unrelated live swaps', () => {
    it('leaves an open preset menu intact when a sidebar region refreshes', () => {
        /** @type {Record<string, Function[]>} */
        const handlers = {};
        window.htmx = {
            on: (name, handler) => {
                handlers[name] = handlers[name] || [];
                handlers[name].push(handler);
            },
        };
        initHtmxHooks();
        document.body.innerHTML = `
            <input id="preset-id" value="9">
            <div id="filter-preset-combo"></div>
            <div id="scan-libraries-btn-wrap"></div>
        `;
        appState.filterPresets = [{id: '9', name: 'ASS Subs'}];
        appState.currentFilterPresetId = '9';
        const combo = createComboBox({
            container: document.getElementById('filter-preset-combo'),
            options: [{value: '9', label: 'ASS Subs'}],
            selectedValue: '9',
            registryId: 'filter-preset-combo',
        });
        combo.open();
        const option = document.querySelector('#filter-preset-combo .combobox-option[data-value="9"]');

        handlers['htmx:afterSwap'].forEach((handler) => handler({
            target: document.getElementById('scan-libraries-btn-wrap'),
        }));

        expect(option.isConnected).toBe(true);
        expect(document.querySelector('#filter-preset-combo .combobox-menu').hidden).toBe(false);
        combo.destroy();
        delete window.htmx;
    });
});

describe('horizontal table position across swaps', () => {
    /** Routes lifecycle events through the app's installed HTMX handlers. */
    function lifecycle() {
        const handlers = {};
        window.htmx = {
            on: (name, handler) => (handlers[name] ||= []).push(handler),
        };
        initHtmxHooks();
        return (name, target, detail = {}) => {
            handlers[name]?.forEach(handler => handler({target, detail: {target, ...detail}}));
        };
    }

    /** Builds a replacement scroller with measured widths that jsdom cannot supply. */
    function shell(wrapper, className = 'virtual-table-shell', width = 2400, viewport = 600) {
        wrapper.innerHTML = `<div class="${className}" data-table-scroll><table><tbody><tr><td>Row</td></tr></tbody></table></div>`;
        const element = wrapper.firstElementChild;
        Object.defineProperties(element, {
            scrollWidth: {configurable: true, value: width},
            clientWidth: {configurable: true, value: viewport},
        });
        return element;
    }

    it.each(['flat', 'folder', 'tree'])('restores %s horizontally before returning from afterSwap and leaves vertical position alone', (view) => {
        const emit = lifecycle();
        document.body.innerHTML = '<div id="media-table-wrapper"></div><div id="sidebar"></div>';
        const wrapper = document.getElementById('media-table-wrapper');
        const oldShell = shell(wrapper);
        oldShell.dataset.view = view;
        oldShell.scrollLeft = 200;
        oldShell.scrollTop = 720;
        emit('htmx:beforeRequest', wrapper);
        oldShell.scrollLeft = 900;
        emit('htmx:beforeSwap', wrapper);
        const replacement = shell(wrapper);
        replacement.dataset.view = view;
        replacement.scrollTop = 0;
        emit('htmx:afterSwap', document.getElementById('sidebar'));
        emit('htmx:afterSwap', wrapper);
        expect(replacement.scrollLeft).toBe(900);
        expect(replacement.scrollTop).toBe(0);
        delete window.htmx;
    });

    it('clamps narrower and nonoverflowing replacements to their horizontal range', () => {
        const emit = lifecycle();
        document.body.innerHTML = '<div id="media-table-wrapper"></div>';
        const wrapper = document.getElementById('media-table-wrapper');
        for (const [width, viewport, expected] of [[850, 600, 250], [450, 600, 0]]) {
            shell(wrapper).scrollLeft = 900;
            emit('htmx:beforeSwap', wrapper);
            const replacement = shell(wrapper, 'virtual-table-shell', width, viewport);
            emit('htmx:afterSwap', wrapper);
            expect(replacement.scrollLeft).toBe(expected);
        }
        delete window.htmx;
    });

    it('keeps horizontal position when the view changes', () => {
        const emit = lifecycle();
        document.body.innerHTML = '<div id="media-table-wrapper"></div>';
        const wrapper = document.getElementById('media-table-wrapper');
        const oldShell = shell(wrapper);
        oldShell.dataset.view = 'flat';
        oldShell.scrollLeft = 900;
        emit('htmx:beforeSwap', wrapper);
        const replacement = shell(wrapper);
        replacement.dataset.view = 'tree';
        emit('htmx:afterSwap', wrapper);
        expect(replacement.scrollLeft).toBe(900);
        delete window.htmx;
    });

    it('keeps the trash ledger position through its innerHTML reload', () => {
        const emit = lifecycle();
        document.body.innerHTML = '<div id="trash-table"></div>';
        const wrapper = document.getElementById('trash-table');
        shell(wrapper, 'trash-ledger-scroll').scrollLeft = 900;
        emit('htmx:beforeSwap', wrapper);
        const replacement = shell(wrapper, 'trash-ledger-scroll');
        emit('htmx:afterSwap', wrapper);
        expect(replacement.scrollLeft).toBe(900);
        delete window.htmx;
    });

    it('keeps a Title Tags table position when outerHTML replaces its pane', () => {
        const emit = lifecycle();
        document.body.innerHTML = '<section id="ttag-pane"></section>';
        const wrapper = document.getElementById('ttag-pane');
        shell(wrapper, 'ttag-table-wrap').scrollLeft = 900;
        emit('htmx:beforeSwap', wrapper);
        wrapper.outerHTML = '<section id="ttag-pane"></section>';
        const replacementWrapper = document.getElementById('ttag-pane');
        const replacement = shell(replacementWrapper, 'ttag-table-wrap');
        emit('htmx:afterSwap', replacementWrapper, {target: wrapper});
        expect(replacement.scrollLeft).toBe(900);
        delete window.htmx;
    });
});

describe('per-file lane contract', () => {
    it.each(['updated', 'unchanged', 'deferred'])('uses %s instead of the monitor resolution', (lane) => {
        document.body.innerHTML = '<table><tr class="media-row" data-row-id="11" data-row-status="queued"><td class="row-lane"></td></tr></table>';
        window.dispatchEvent(new CustomEvent('task-file-updated-event', {detail: {
            media_file_id: 11, task_job_id: 42, status: 'evaluated', lane, reason: lane === 'deferred' ? 'busy' : '',
        }}));
        const row = document.querySelector('tr');
        expect(row.dataset.rowStatus).toBe(lane);
        expect(row.dataset.taskJobId).toBe('42');
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: {
            task_job_id: 42, task_key: 'test', status: 'completed',
        }}));
        expect(row.dataset.rowStatus).toBe(lane);
    });
});
