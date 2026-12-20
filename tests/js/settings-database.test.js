/**
 * Tests for settings-database.js. The "Purge Orphaned Files" confirmAsk, whose task queues
 * the purge as a job and follows it.
 *
 * The "Optimize Databases" / restore / import hx-confirm buttons are no longer
 * intercepted here. They route through the global app/htmx-confirm.js handler
 * (covered by tests/js/htmx-confirm.test.js).
 *
 * Mirrors: web/assets/js/app/settings-database.js
 */

import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import {loadOnce} from './support/load-once.js';
import { appState } from 'app/state';
import {iconGlyph} from 'app/icons';

vi.mock('app/confirm', () => {
    return {
        confirmDialog: vi.fn(() => Promise.resolve(true)),
        confirmAsk: vi.fn(() => Promise.resolve({ confirmed: true, checkboxChecked: true, inputValue: '' })),
    };
});

/** @type {typeof import('app/settings-database')} */
let mod;
/** @type {typeof import('app/confirm')} */
let confirmMock;
/** @type {HTMLElement} */
let container;

// Defensive isolation: document.body isn't recreated per test, so any
// delegated listener a module might attach to it would leak across tests.
// Capture every body listener added during a test via a spy and remove it in
// afterEach so tests stay isolated.
/** @type {Array<[string, EventListenerOrEventListenerObject]>} */
let bodyListenersAdded = [];

/** The purge preview the fake fetch answers with; a test rewrites it before clicking. */
let preview;

/** @param {unknown} url */
const isPreviewUrl = (url) => String(url) === '/ui/libraries/purge-orphaned/preview';

/**
 * Click Purge Orphaned Files and let the preview request settle.
 *
 * The button measures before it asks, so a synchronous click reaches no dialog. Awaiting
 * the click handler is not possible from here (a listener's promise is dropped), and the
 * chain is three microtask hops deep: fetch, .json(), and the caller resuming.
 */
async function clickPurge() {
    document.getElementById('purge-orphaned-btn').click();
    for (let hop = 0; hop < 5; hop++) {
        await Promise.resolve();
    }
}

// The first test would load these modules cold inside its time limit. See support/load-once.
await loadOnce(async () => {
    await import('app/confirm');
    await import('app/settings-database');
});

beforeEach(async () => {
    vi.clearAllMocks();
    appState.mercureUrl = null;
    appState.debugDisableMercure = false;

    bodyListenersAdded = [];
    vi.spyOn(document.body, 'addEventListener').mockImplementation(function (type, listener, options) {
        bodyListenersAdded.push([type, listener]);
        return EventTarget.prototype.addEventListener.call(document.body, type, listener, options);
    });

    container = document.createElement('div');
    container.innerHTML = `
        <button id="backup-create-btn" class="database-action-btn" type="button"
                data-database-action="backup" data-task-key="back-up-database"
                data-status-target="backup-actions-status">Create Backup</button>
        <button id="backup-restore-latest-btn" class="database-action-btn" type="button"
                data-database-action="restore" data-task-key="system-database-restore"
                data-status-target="backup-actions-status">Restore Latest Backup</button>
        <form id="settings-database-form">
            <button id="settings-save-btn" type="submit">Save</button>
            <button id="database-optimize-btn" class="database-action-btn" type="button"
                    data-database-action="optimize" data-task-key="optimize-databases"
                    data-status-target="maintenance-actions-status">Optimize Databases</button>
            <button id="purge-orphaned-btn" class="database-action-btn" type="button"
                    data-database-action="purge" data-task-key="system-purge-orphaned-files"
                    data-status-target="maintenance-actions-status">Purge Orphaned Files</button>
            <button id="purge-emptied-titles-btn" class="database-action-btn" type="button"
                    data-database-action="remove-empty-titles" data-task-key="b4631100"
                    data-status-target="maintenance-actions-status">Remove Empty Titles</button>
            <button id="purge-albums-without-media-btn" class="database-action-btn" type="button"
                    data-database-action="remove-albums" data-task-key="b4631100"
                    data-status-target="maintenance-actions-status">Remove Albums Without Audio or Video</button>
            <div id="maintenance-actions-status"></div>
        </form>
        <div id="backup-actions-status"></div>
        <div id="database-size-card"></div>
        <div id="backup-schedule-card">
            <div class="backup-schedule" data-sched-id="7" data-sched-interval-value="4"
                 data-sched-interval-unit="days" data-sched-anchor-time="02:30" data-sched-enabled="0">
                <button type="button" data-backup-schedule-edit>Edit Schedule</button>
            </div>
        </div>
        <div id="schedule-modal" hidden>
            <div class="field"><input id="schedule-name" required></div>
            <input type="hidden" id="schedule-task-key">
            <div class="field"><div id="schedule-preset-combo"></div></div>
            <div class="field"><textarea id="schedule-target-paths"></textarea></div>
            <input id="schedule-edit-id">
            <input id="schedule-interval-value">
            <input id="schedule-anchor-time">
            <input id="schedule-enabled" type="checkbox">
            <input id="schedule-enabled-hidden">
            <div id="schedule-modal-message"></div>
            <button id="close-schedule-modal" type="button">Close</button>
            <button id="cancel-schedule-modal" type="button">Cancel</button>
        </div>
        <script type="application/json" id="confirm-lines">{"purgeFiles":["A file line"],"purgeTitles":["A title line"]}</script>
        <div id="backup-list-table">
            <form id="row-restore-form">
                <button type="submit" class="database-action-btn"
                        data-database-action="restore" data-task-key="system-database-restore"
                        data-status-target="backup-actions-status">Restore</button>
            </form>
        </div>
    `;
    document.body.appendChild(container);

    preview = { orphaned: 12, misfiled_titles: 0, misfiled_library_files: 0, misfiled_deleted_files: 0, live_total: 1200, percent: 1, threshold_percent: 50, mass: false, refusal: '' };
    globalThis.fetch = vi.fn((url) => isPreviewUrl(url)
        ? Promise.resolve({status: 200,  ok: true, json: () => Promise.resolve({ ok: true, data: preview }) })
        : Promise.resolve({ok: true, status: 200,  json: () => Promise.resolve({ ok: true }) }));

    confirmMock = await import('app/confirm');
    mod = await import('app/settings-database');

    // beginAction() schedules the queued-to-running frame 75 ms out, and resetModules() does
    // not cancel it. A real timer left by one test renders its action into the next test's
    // status element once that test runs past the 75 ms. The timers are faked after the
    // imports, so module loading keeps the real ones.
    vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval']});
});

afterEach(() => {
    vi.clearAllTimers();
    vi.useRealTimers();
    bodyListenersAdded.forEach(([type, listener]) => document.body.removeEventListener(type, listener));
    document.body.removeChild(container);
    container = null;
    delete globalThis.fetch;
    vi.restoreAllMocks();
    vi.resetModules();
});

describe('Purge Orphaned Files button', () => {
    it('asks for confirmation with a required checkbox and a task-backed submit', async () => {
        mod.initDatabasePage();

        await clickPurge();

        expect(confirmMock.confirmAsk).toHaveBeenCalledTimes(1);
        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        expect(askArgs.variant).toBe('danger');
        expect(askArgs.checkbox).toBeTruthy();
        expect(askArgs.checkbox.required).toBe(true);
        expect(askArgs.task).toBeTruthy();
        expect(typeof askArgs.task.submit).toBe('function');
    });

    it('follows the purge job the request queues, rather than waiting on the request', async () => {
        mod.initDatabasePage();

        await clickPurge();

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        expect(askArgs.task.followJob).toBe(true);
        expect(askArgs.task.waitForExternal).toBeUndefined();
    });

    it('task.submit POSTs to /ui/libraries/purge-orphaned and answers the queued job', async () => {
        globalThis.fetch = vi.fn((url) => isPreviewUrl(url)
            ? Promise.resolve({status: 200,  ok: true, json: () => Promise.resolve({ ok: true, data: preview }) })
            : Promise.resolve({ok: true, status: 200,  json: () => Promise.resolve({ ok: true, data: {job_id: 42} }) }));
        mod.initDatabasePage();
        await clickPurge();

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        const result = await askArgs.task.submit('req-123');

        const postCall = globalThis.fetch.mock.calls.find((call) => !isPreviewUrl(call[0]));
        expect(postCall[0]).toBe('/ui/libraries/purge-orphaned');
        expect(postCall[1].method).toBe('POST');
        expect(result).toEqual({ok: true, jobId: '42'});
    });

    it('hands a purge still running when its dialog closes to the page banner', async () => {
        confirmMock.confirmAsk.mockResolvedValueOnce({confirmed: true, checkboxChecked: true, inputValue: '', jobId: '42', jobEnd: null});
        mod.initDatabasePage();

        await clickPurge();
        for (let hop = 0; hop < 5; hop++) {
            await Promise.resolve();
        }

        const status = document.getElementById('maintenance-actions-status');
        expect(status.textContent).toContain('Purging orphaned files');
    });

    it('says how the purge ended once its dialog saw the job end', async () => {
        confirmMock.confirmAsk.mockResolvedValueOnce({confirmed: true, checkboxChecked: true, inputValue: '', jobId: '42', jobEnd: {status: 'completed', message: 'Purged the scanned data of the orphaned files: 12 files and 0 titles.'}});
        mod.initDatabasePage();

        await clickPurge();
        for (let hop = 0; hop < 5; hop++) {
            await Promise.resolve();
        }

        const status = document.getElementById('maintenance-actions-status');
        // The banner keeps a count with its noun on one line, so it joins them with a no-break space.
        expect(status.textContent.replace(/ /g, ' ')).toContain('Purged the scanned data of the orphaned files: 12 files and 0 titles.');
    });

    it('task.submit reports failure when the server responds with ok:false', async () => {
        globalThis.fetch = vi.fn((url) => isPreviewUrl(url)
            ? Promise.resolve({status: 200,  ok: true, json: () => Promise.resolve({ ok: true, data: preview }) })
            : Promise.resolve({ok: true, status: 200,  json: () => Promise.resolve({ ok: false, error: 'boom' }) }));

        mod.initDatabasePage();
        await clickPurge();

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        const result = await askArgs.task.submit('req-456');

        expect(result.ok).toBe(false);
        expect(result.error).toBe('boom');
    });

    it('task.submit reports failure when the response has no parseable JSON', async () => {
        globalThis.fetch = vi.fn((url) => isPreviewUrl(url)
            ? Promise.resolve({status: 200,  ok: true, json: () => Promise.resolve({ ok: true, data: preview }) })
            : Promise.resolve({ok: true, status: 200,  json: () => Promise.reject(new Error('bad json')) }));

        mod.initDatabasePage();
        await clickPurge();

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        const result = await askArgs.task.submit('req-789');

        expect(result.ok).toBe(false);
        expect(result.error).toBe('Tabularr did not answer, so the purge may not be queued. The Tasks page shows whether it runs.');
    });

    it('restores the page controls when the purge request fails to send', async () => {
        globalThis.fetch = vi.fn((url) => isPreviewUrl(url)
            ? Promise.resolve({status: 200,  ok: true, json: () => Promise.resolve({ ok: true, data: preview }) })
            : Promise.reject(new Error('network unavailable')));

        mod.initDatabasePage();
        await clickPurge();

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        const result = await askArgs.task.submit('req-network-error');

        expect(result).toEqual({ok: false, error: 'Tabularr did not answer, so the purge may not be queued. The Tasks page shows whether it runs.'});
        document.querySelectorAll('button.database-action-btn').forEach((actionButton) => {
            expect(actionButton.disabled).toBe(false);
            expect(actionButton.classList.contains('is-submerged')).toBe(false);
        });
    });

    it('does nothing when the button is absent from the page', () => {
        document.getElementById('purge-orphaned-btn').remove();
        expect(() => mod.initDatabasePage()).not.toThrow();
    });

    it('states the share of the library the purge would remove', async () => {
        preview = { orphaned: 1039, misfiled_titles: 0, misfiled_library_files: 0, misfiled_deleted_files: 0, live_total: 136994, percent: 0.7584, threshold_percent: 50, mass: false, refusal: '' };
        mod.initDatabasePage();

        await clickPurge();

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        expect(askArgs.detail[0].text).toContain('1,039 of 136,994 indexed files');
        expect(askArgs.detail[0].variant).toBe('info');
        // The measuring line has nothing left to say once the dialog it was waiting for
        // is up, and Cancel would otherwise leave its spinner turning for good.
        expect(document.getElementById('maintenance-actions-status').textContent).toBe('');
    });

    it('lists what the server declares a purge of files takes', async () => {
        mod.initDatabasePage();

        await clickPurge();

        expect(confirmMock.confirmAsk.mock.calls[0][0].list).toEqual(['A file line']);
    });

    it('marks a purge past the bulk-deletion threshold as the mass deletion it is', async () => {
        preview = { orphaned: 120000, misfiled_titles: 0, misfiled_library_files: 0, misfiled_deleted_files: 0, live_total: 136994, percent: 87.6, threshold_percent: 50, mass: true, refusal: '' };
        mod.initDatabasePage();

        await clickPurge();

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        expect(askArgs.detail[0].variant).toBe('danger');
        expect(askArgs.detail[1].text).toContain('more than the 50%');
    });

    it('offers no purge at all when there is no scope to call anything orphaned', async () => {
        preview = {
            orphaned: 0, misfiled_titles: 0, misfiled_library_files: 0, misfiled_deleted_files: 0,
            live_total: 136994, percent: 0, threshold_percent: 50, mass: false,
            refusal: 'No library paths are configured, so no file can be identified as orphaned.',
        };
        mod.initDatabasePage();

        await clickPurge();

        expect(confirmMock.confirmAsk).not.toHaveBeenCalled();
        expect(document.getElementById('maintenance-actions-status').textContent)
            .toContain('No library paths are configured');
    });

    it('offers no purge when nothing is orphaned', async () => {
        preview = { orphaned: 0, misfiled_titles: 0, misfiled_library_files: 0, misfiled_deleted_files: 0, live_total: 136994, percent: 0, threshold_percent: 50, mass: false, refusal: '' };
        mod.initDatabasePage();

        await clickPurge();

        expect(confirmMock.confirmAsk).not.toHaveBeenCalled();
        expect(document.getElementById('maintenance-actions-status').textContent)
            .toContain('No orphaned files were found.');
    });

    it('states the orphans, the misfiled title and its library files apart', async () => {
        preview = {
            orphaned: 1041, misfiled_titles: 1, misfiled_library_files: 3, misfiled_deleted_files: 2,
            live_total: 137804, percent: 0.76, threshold_percent: 50, mass: false, refusal: '',
        };
        mod.initDatabasePage();

        await clickPurge();

        const args = confirmMock.confirmAsk.mock.calls[0][0];
        const texts = args.detail.map((segment) => segment.text);
        expect(texts[0]).toContain('1,046 of 137,804 indexed files');
        expect(texts.some((text) => text.startsWith('1 misfiled title that names no folder will be removed'))).toBe(true);
        expect(texts.slice(2)).toEqual([
            '1,041 file records outside every library, live and deleted.',
            '3 files on the misfiled title are in a library. The next scan registers them again without their MediaInfo and task history.',
            '2 records of deleted library files on the misfiled title.',
        ]);
        expect(args.list).toEqual(['A title line']);
        expect(args.confirmText).toContain('except for the misfiled titles');
    });

    it('offers the purge when only a misfiled title is left', async () => {
        preview = {
            orphaned: 0, misfiled_titles: 1, misfiled_library_files: 0, misfiled_deleted_files: 0,
            live_total: 137804, percent: 0, threshold_percent: 50, mass: false, refusal: '',
        };
        mod.initDatabasePage();

        await clickPurge();

        expect(confirmMock.confirmAsk).toHaveBeenCalledTimes(1);
    });

    it('offers no purge and restores the controls when the count cannot be taken', async () => {
        globalThis.fetch = vi.fn(() => Promise.resolve({status: 200,  ok: false, json: () => Promise.resolve(null) }));
        mod.initDatabasePage();

        await clickPurge();

        expect(confirmMock.confirmAsk).not.toHaveBeenCalled();
        expect(document.getElementById('maintenance-actions-status').textContent)
            .toContain('could not be counted');
        document.querySelectorAll('button.database-action-btn').forEach((actionButton) => {
            expect(actionButton.disabled).toBe(false);
        });
    });
});

/**
 * Remove Empty Titles and Remove Albums Without Audio or Video queue Purge Scanned Data with the
 * titles the person checked, and their dialogs follow the job as Purge Orphaned Files does,
 * because no purge runs inside a web request.
 */
describe('Remove Empty Titles and Remove Albums follow the purge job', () => {
    const emptyPreview = {titles: 2, files: 3, held: [{id: 7, title: 'Kept', title_path: '/m/Kept', holds: ['tags']}, {id: 9, title: 'Other', title_path: '/m/Other', holds: ['tags']}], live_total: 100, percent: 2, threshold_percent: 50, mass: false, refusal: ''};
    const albums = [{id: 3, title: 'A', artist: 'B', title_path: '/m/B/A', files: ['cover.jpg']}, {id: 4, title: 'C', artist: 'B', title_path: '/m/B/C', files: ['folder.jpg']}];

    /** Answers the previews, and the purge requests with the job they queued. */
    function answerWithJob() {
        globalThis.fetch = vi.fn((url) => {
            const data = String(url) === '/ui/libraries/purge-emptied-titles/preview' ? emptyPreview
                : String(url) === '/ui/libraries/purge-albums-without-media/preview' ? {albums}
                    : {job_id: 61};
            return Promise.resolve({status: 200, ok: true, json: () => Promise.resolve({ok: true, data})});
        });
    }

    /** @param {string} id */
    async function clickButton(id) {
        document.getElementById(id).click();
        for (let hop = 0; hop < 5; hop++) {
            await Promise.resolve();
        }
    }

    it('Remove Empty Titles queues the purge with the checked titles and follows its job', async () => {
        answerWithJob();
        mod.initDatabasePage();
        await clickButton('purge-emptied-titles-btn');

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        expect(askArgs.task.followJob).toBe(true);
        expect(askArgs.task.waitForExternal).toBeUndefined();
        const result = await askArgs.task.submit('req-1', {toggles: {'title-7': true, 'title-9': false}});

        const postCall = globalThis.fetch.mock.calls.find((call) => String(call[0]) === '/ui/libraries/purge-emptied-titles');
        expect(postCall[1].method).toBe('POST');
        expect(postCall[1].body.get('include_title_ids')).toBe('7');
        expect(result).toEqual({ok: true, jobId: '61'});
    });

    it('Remove Albums queues the purge with the checked albums and follows its job', async () => {
        answerWithJob();
        mod.initDatabasePage();
        await clickButton('purge-albums-without-media-btn');

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        expect(askArgs.task.followJob).toBe(true);
        expect(askArgs.task.waitForExternal).toBeUndefined();
        const result = await askArgs.task.submit('req-2', {toggles: {'3': true, '4': true}});

        const postCall = globalThis.fetch.mock.calls.find((call) => String(call[0]) === '/ui/libraries/purge-albums-without-media');
        expect(postCall[1].method).toBe('POST');
        expect(JSON.parse(postCall[1].body)).toEqual({title_ids: [3, 4]});
        expect(result).toEqual({ok: true, jobId: '61'});
    });

    // PHP keeps only the first 1,000 fields of a form, so a form of one field per album would
    // remove a third of 3,000 checked albums. The albums go as one JSON body, as a selection does.
    it('Remove Albums sends every one of 3,000 checked albums in one JSON body', async () => {
        answerWithJob();
        mod.initDatabasePage();
        await clickButton('purge-albums-without-media-btn');

        const askArgs = confirmMock.confirmAsk.mock.calls[0][0];
        const toggles = Object.fromEntries(Array.from({length: 3000}, (_, i) => [String(i + 1), true]));
        await askArgs.task.submit('req-3', {toggles});

        const postCall = globalThis.fetch.mock.calls.find((call) => String(call[0]) === '/ui/libraries/purge-albums-without-media');
        expect(new Headers(postCall[1].headers).get('Content-Type')).toBe('application/json');
        expect(JSON.parse(postCall[1].body).title_ids).toHaveLength(3000);
    });

    it('hands a removal still running when its dialog closes to the page banner', async () => {
        answerWithJob();
        confirmMock.confirmAsk.mockResolvedValueOnce({confirmed: true, checkboxChecked: true, inputValue: '', jobId: '61', jobEnd: null});
        mod.initDatabasePage();
        await clickButton('purge-albums-without-media-btn');
        for (let hop = 0; hop < 5; hop++) {
            await Promise.resolve();
        }

        expect(document.getElementById('maintenance-actions-status').textContent).toContain('Removing the albums');
    });

    it('says how the removal ended once its dialog saw the job end', async () => {
        answerWithJob();
        confirmMock.confirmAsk.mockResolvedValueOnce({confirmed: true, checkboxChecked: true, inputValue: '', jobId: '61', jobEnd: {status: 'completed', message: 'Removed 2 empty titles.'}});
        mod.initDatabasePage();
        await clickButton('purge-emptied-titles-btn');
        for (let hop = 0; hop < 5; hop++) {
            await Promise.resolve();
        }

        expect(document.getElementById('maintenance-actions-status').textContent.replace(/ /g, ' ')).toContain('Removed 2 empty titles.');
    });
});

describe('backup schedule editor', () => {
    it('opens the shared modal with the card cadence and enabled state', () => {
        mod.initDatabasePage();

        document.querySelector('[data-backup-schedule-edit]').click();

        expect(document.getElementById('schedule-modal').hidden).toBe(false);
        expect(document.getElementById('schedule-edit-id').value).toBe('7');
        expect(document.getElementById('schedule-interval-value').value).toBe('4');
        expect(document.getElementById('schedule-anchor-time').value).toBe('02:30');
        expect(document.getElementById('schedule-enabled').checked).toBe(false);
        expect(document.getElementById('schedule-enabled-hidden').value).toBe('0');
        expect(document.getElementById('schedule-name').required).toBe(false);
    });
});

describe('Restore Complete dialog', () => {
    /** Puts the dialog the server drew into the page's slot, as Settings, Backups sends it. */
    function sendWithThePage() {
        const slot = document.createElement('div');
        slot.id = 'restore-report-slot';
        slot.innerHTML = `
            <div id="restore-report-modal" class="modal-backdrop" hidden>
                <div class="modal-content" role="dialog">
                    <button type="button" data-restore-report-close>Close</button>
                </div>
            </div>`;
        container.appendChild(slot);

        return document.getElementById('restore-report-modal');
    }

    it('opens when the page that carries it loads', () => {
        const modal = sendWithThePage();

        mod.initDatabasePage();

        expect(modal.hidden).toBe(false);
    });

    it('closes from its Close button without a request', () => {
        const modal = sendWithThePage();
        mod.initDatabasePage();

        modal.querySelector('[data-restore-report-close]').click();

        expect(modal.hidden).toBe(true);
        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it('stays away when the page carries no report', () => {
        mod.initDatabasePage();

        expect(document.getElementById('restore-report-modal')).toBeNull();
    });
});

describe('responsive database action state', () => {
    it.each([
        ['backup-create-btn', 'backup-actions-status', 'Backup queued.'],
        ['backup-restore-latest-btn', 'backup-actions-status', 'Restore queued.'],
        ['database-optimize-btn', 'maintenance-actions-status', 'Database optimization queued.'],
    ])('locks every action button and renders queued status for %s before the HTMX request runs', (buttonId, targetId, message) => {
        mod.initDatabasePage();
        const button = document.getElementById(buttonId);
        const parameters = {};

        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {
            detail: {elt: button, parameters},
        }));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {
            detail: {elt: button},
        }));

        expect(parameters.request_id).toBeTruthy();
        document.querySelectorAll('button.database-action-btn').forEach((actionButton) => {
            expect(actionButton.disabled).toBe(true);
            expect(actionButton.classList.contains('is-submerged')).toBe(true);
        });
        const status = document.getElementById(targetId);
        expect(status.dataset.databaseActionState).toBe('queued');
        expect(status.textContent).toContain(message);
        expect(status.querySelector(`.${iconGlyph("busy-spinner")}.fa-spin`)).not.toBeNull();
    });

    it('uses the correlated Mercure completion to update status and unlock all buttons', () => {
        mod.initDatabasePage();
        const button = document.getElementById('backup-create-btn');
        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {
            detail: {elt: button, parameters: {}},
        }));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {
            detail: {elt: button},
        }));

        const status = document.getElementById('backup-actions-status');
        status.dataset.databaseAction = 'backup';
        status.dataset.databaseActionState = 'running';
        status.dataset.taskJobId = '42';
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: status}}));

        mod.handleDatabaseTaskProgressEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 42, task_key: 'back-up-database', status: 'completed'}),
        }));

        expect(status.dataset.databaseActionState).toBe('success');
        expect(status.textContent).toContain('Backup complete.');
        document.querySelectorAll('button.database-action-btn').forEach((actionButton) => {
            expect(actionButton.disabled).toBe(false);
            expect(actionButton.classList.contains('is-submerged')).toBe(false);
        });
    });

    it('keeps the names the server drew in the line of an action that could not start', () => {
        mod.initDatabasePage();
        const button = document.getElementById('backup-create-btn');
        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {detail: {elt: button, parameters: {}}}));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {elt: button}}));

        const status = document.getElementById('backup-actions-status');
        status.dataset.databaseAction = 'backup';
        status.dataset.databaseActionState = 'error';
        status.innerHTML = '<span><span class="option-name">Export Library List</span> could not be queued.</span>';
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: status}}));

        expect(status.querySelector('.option-name')?.textContent).toBe('Export Library List');
        expect(status.textContent).toBe('Export Library List could not be queued.');
        expect(button.disabled).toBe(false);
    });

    it('draws the names a run carries in its own message, and shows the rest of it as text', () => {
        mod.initDatabasePage();
        const button = document.getElementById('backup-create-btn');
        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {detail: {elt: button, parameters: {}}}));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {elt: button}}));
        const status = document.getElementById('backup-actions-status');
        status.dataset.databaseAction = 'backup';
        status.dataset.databaseActionState = 'running';
        status.dataset.taskJobId = '42';
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: status}}));

        mod.handleDatabaseTaskProgressEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 42, status: 'failed', message: 'Turn on \u2061Backup Folder\u2062 in <b>x</b>.'}),
        }));

        expect(status.querySelector('.option-name')?.textContent).toBe('Backup Folder');
        expect(status.textContent).toBe('Turn on Backup Folder in <b>x</b>.');
    });

    it.each(['canceled'])(
        "treats the '%s' status as terminal and unlocks the buttons",
        (spelling) => {
            // Regression: a status missing from TERMINAL_STATUSES / the failure
            // branch never finished the action: the status stayed "running" and
            // every database button stayed disabled forever.
            mod.initDatabasePage();
            const button = document.getElementById('backup-create-btn');
            document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {
                detail: {elt: button, parameters: {}},
            }));
            document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {
                detail: {elt: button},
            }));

            const status = document.getElementById('backup-actions-status');
            status.dataset.databaseAction = 'backup';
            status.dataset.databaseActionState = 'running';
            status.dataset.taskJobId = '77';
            document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: status}}));

            mod.handleDatabaseTaskProgressEvent(new CustomEvent('task-progress-event', {
                detail: JSON.stringify({task_job_id: 77, task_key: 'back-up-database', status: spelling, message: 'Job canceled.'}),
            }));

            expect(status.dataset.databaseActionState).toBe('error');
            // The event of a cancel says only "Job canceled.", which names neither the backup
            // nor what became of it.
            expect(status.textContent.trim()).toBe('The backup was stopped, so no backup file was kept.');
            document.querySelectorAll('button.database-action-btn').forEach((actionButton) => {
                expect(actionButton.disabled).toBe(false);
                expect(actionButton.classList.contains('is-submerged')).toBe(false);
            });
        },
    );

    it('does not start a phantom restore when the backup list refreshes itself', () => {
        // Regression: finishActiveAction() fires `refresh` on #backup-list-table
        // after a successful backup, and HTMX reports the LIST CONTAINER as the
        // request initiator. actionElementFrom() used to fall back to
        // `querySelector('[data-database-action]')`, which picked the first
        // per-row Restore button in the already-rendered table. So a completed
        // backup immediately announced "Restoring database backup..." and left
        // every database button disabled forever.
        mod.initDatabasePage();
        const button = document.getElementById('backup-create-btn');
        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {
            detail: {elt: button, parameters: {}},
        }));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {elt: button}}));

        const status = document.getElementById('backup-actions-status');
        status.dataset.databaseAction = 'backup';
        status.dataset.databaseActionState = 'running';
        status.dataset.taskJobId = '51';
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: status}}));

        mod.handleDatabaseTaskProgressEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 51, task_key: 'back-up-database', status: 'completed'}),
        }));

        // …which dispatches `refresh` on the list; replay the HTMX events it produces.
        const list = document.getElementById('backup-list-table');
        const listParams = {};
        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {
            detail: {elt: list, parameters: listParams},
        }));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {elt: list}}));
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: list}}));

        expect(listParams.request_id).toBeUndefined();
        expect(status.dataset.databaseAction).toBe('backup');
        expect(status.dataset.databaseActionState).toBe('success');
        expect(status.textContent).toContain('Backup complete.');
        expect(status.textContent).not.toContain('Restor');
        document.querySelectorAll('button.database-action-btn').forEach((actionButton) => {
            expect(actionButton.disabled).toBe(false);
            expect(actionButton.classList.contains('is-submerged')).toBe(false);
        });
    });

    it('leaves the maintenance banner alone when the settings form is saved', () => {
        // Regression: Settings → Database is one #settings-database-form, and Optimize
        // and Purge sit inside it. The form-initiator branch matched any descendant,
        // so pressing Save announced "Optimizing database..." over a save that had
        // already finished and disabled every database button until a reload.
        mod.initDatabasePage();
        const form = document.getElementById('settings-database-form');
        const parameters = {};

        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {detail: {elt: form, parameters}}));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {elt: form}}));

        const status = document.getElementById('maintenance-actions-status');
        expect(parameters.request_id).toBeUndefined();
        expect(status.dataset.databaseAction).toBeUndefined();
        expect(status.textContent).toBe('');
        document.querySelectorAll('button.database-action-btn').forEach((actionButton) => {
            expect(actionButton.disabled).toBe(false);
        });
    });

    it('still resolves the Restore button when its row form is the HTMX initiator', () => {
        mod.initDatabasePage();
        const form = document.getElementById('row-restore-form');
        const parameters = {};

        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {detail: {elt: form, parameters}}));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {elt: form}}));

        expect(parameters.request_id).toBeTruthy();
        const status = document.getElementById('backup-actions-status');
        expect(status.dataset.databaseAction).toBe('restore');
        expect(status.textContent).toContain('Restore queued.');
    });

    it('drops the previous action job id when a new action starts', () => {
        // The status element is swapped by outerHTML, but a client-rendered
        // "queued" frame reuses the node. Carrying the finished action's
        // data-task-job-id into the new one, which then correlates against the
        // wrong job.
        mod.initDatabasePage();
        const status = document.getElementById('backup-actions-status');
        status.dataset.taskJobId = '900';

        const button = document.getElementById('backup-create-btn');
        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {
            detail: {elt: button, parameters: {}},
        }));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {elt: button}}));

        expect(status.dataset.taskJobId).toBeUndefined();
    });

    it('replays a terminal Mercure update that arrives before the launch response', () => {
        mod.initDatabasePage();
        const button = document.getElementById('database-optimize-btn');
        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {
            detail: {elt: button, parameters: {}},
        }));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {
            detail: {elt: button},
        }));

        mod.handleDatabaseTaskProgressEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 84, task_key: 'optimize-databases', status: 'completed'}),
        }));

        const status = document.getElementById('maintenance-actions-status');
        status.dataset.databaseAction = 'optimize';
        status.dataset.databaseActionState = 'running';
        status.dataset.taskJobId = '84';
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: status}}));

        expect(status.dataset.databaseActionState).toBe('success');
        expect(status.textContent).toContain('Database optimization complete.');
        document.querySelectorAll('button.database-action-btn').forEach((actionButton) => {
            expect(actionButton.disabled).toBe(false);
        });
    });
});

/**
 * Backup History follows every backup, also one another tab, a schedule, or a reload started,
 * because a page that did not start the backup holds no action of its own to finish.
 */
describe('Backup History follows every backup', () => {
    /** Counts the refreshes the history table receives. */
    function countRefreshes() {
        const counted = {refreshes: 0};
        document.getElementById('backup-list-table').addEventListener('refresh', () => {
            counted.refreshes++;
        });

        return counted;
    }

    /** @param {string} taskKey @param {string} status */
    function progress(taskKey, status) {
        mod.handleDatabaseTaskProgressEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 77, task_key: taskKey, status}),
        }));
    }

    it('shows how far the backup is on its Creating row', () => {
        mod.initDatabasePage();
        document.getElementById('backup-list-table').insertAdjacentHTML('beforeend',
            '<table><tbody><tr data-backup-creating><td class="settings-col-standard"><span class="badge" data-backup-status>Creating</span></td></tr></tbody></table>');

        mod.handleDatabaseTaskProgressEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 77, task_key: 'back-up-database', status: 'running', percent: 45, message: 'Copying the database: 3.00 GB of 6.00 GB.'}),
        }));

        const badge = document.querySelector('[data-backup-creating] [data-backup-status]');
        expect(badge.textContent).toBe('Creating, 45%');
        expect(badge.dataset.tooltip).toBe('Copying the database: 3.00 GB of 6.00 GB.');
    });

    it('refreshes the list when such a backup ends, so its row stops saying Creating', () => {
        mod.initDatabasePage();
        const counted = countRefreshes();

        progress('back-up-database', 'completed');

        expect(counted.refreshes).toBe(1);
    });

    it('refreshes the list once when such a backup runs and the list shows no running backup yet', () => {
        mod.initDatabasePage();
        const counted = countRefreshes();

        progress('back-up-database', 'running');
        document.getElementById('backup-list-table').insertAdjacentHTML('beforeend', '<table data-backup-creating></table>');
        progress('back-up-database', 'running');

        expect(counted.refreshes).toBe(1);
    });

    it('shows the Creating row of a backup this page started, so its percentage has a row to show on', () => {
        mod.initDatabasePage();
        const counted = countRefreshes();
        const button = document.getElementById('backup-create-btn');
        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {detail: {elt: button, parameters: {}}}));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {elt: button}}));
        const status = document.getElementById(button.dataset.statusTarget);
        status.dataset.databaseAction = 'backup';
        status.dataset.databaseActionState = 'running';
        status.dataset.taskJobId = '77';
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: status}}));

        progress('back-up-database', 'running');
        document.getElementById('backup-list-table').insertAdjacentHTML('beforeend', '<table data-backup-creating></table>');
        progress('back-up-database', 'running');

        expect(counted.refreshes).toBe(1);
    });

    it('leaves the list alone for the runs of other tasks', () => {
        mod.initDatabasePage();
        const counted = countRefreshes();

        progress('optimize-databases', 'completed');
        progress('optimize-databases', 'running');

        expect(counted.refreshes).toBe(0);
    });
});

describe('database size card', () => {
    /** Drive one action from launch to a terminal Mercure event. */
    function runAction(buttonId, taskKey, jobId, status = 'completed') {
        mod.initDatabasePage();
        const button = document.getElementById(buttonId);
        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {
            detail: {elt: button, parameters: {}},
        }));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {elt: button}}));

        const statusEl = document.getElementById(button.dataset.statusTarget);
        statusEl.dataset.databaseAction = button.dataset.databaseAction;
        statusEl.dataset.databaseActionState = 'running';
        statusEl.dataset.taskJobId = String(jobId);
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: statusEl}}));

        mod.handleDatabaseTaskProgressEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: jobId, task_key: taskKey, status}),
        }));
    }

    /** @returns {{refreshes: number, stop: () => void}} */
    function watchCard() {
        const card = document.getElementById('database-size-card');
        const state = {refreshes: 0, stop: () => card.removeEventListener('refresh', onRefresh)};
        function onRefresh() {
            state.refreshes++;
        }
        card.addEventListener('refresh', onRefresh);
        return state;
    }

    it('re-measures after an optimize completes', () => {
        // The VACUUM is the one moment this card is being read; without the
        // refresh it keeps showing the pre-optimize size until a page reload.
        const card = watchCard();

        runAction('database-optimize-btn', 'optimize-databases', 91);

        expect(card.refreshes).toBe(1);
        card.stop();
    });

    it('re-measures after a restore completes', () => {
        const card = watchCard();

        runAction('backup-restore-latest-btn', 'system-database-restore', 92);

        expect(card.refreshes).toBe(1);
        card.stop();
    });

    it('leaves the card alone after a backup — it writes elsewhere', () => {
        const card = watchCard();

        runAction('backup-create-btn', 'back-up-database', 93);

        expect(card.refreshes).toBe(0);
        card.stop();
    });

    it('does not re-measure when the action failed', () => {
        const card = watchCard();

        runAction('database-optimize-btn', 'optimize-databases', 94, 'failed');

        expect(card.refreshes).toBe(0);
        card.stop();
    });
});

describe('Download Backup dialog', () => {
    /** Puts a finished row's Download button and the dialog the backups page draws into the page. */
    function drawRowAndDialog({password = true} = {}) {
        const slot = document.createElement('div');
        slot.innerHTML = `
            <button type="button" data-backup-download="5" data-backup-name="backup_v0.1.0_20261201_101500.db">Download</button>
            <div id="backup-download-modal" class="modal-backdrop" hidden>
                <form id="backup-download-form">
                    <code data-backup-download-name></code>
                    ${password ? '<input type="password" id="backup-download-current-password" name="current_password">' : ''}
                    <span data-backup-download-message></span>
                    <button type="button" data-backup-download-close>Cancel</button>
                    <button type="submit" id="backup-download-submit">Download</button>
                </form>
            </div>`;
        container.appendChild(slot);

        return document.getElementById('backup-download-modal');
    }

    /** Lets the ticket request and its JSON body settle. */
    async function settle() {
        for (let hop = 0; hop < 8; hop++) {
            await Promise.resolve();
        }
    }

    it('opens from a row and names the backup it saves', () => {
        const modal = drawRowAndDialog();
        mod.initDatabasePage();

        document.querySelector('[data-backup-download]').click();

        expect(modal.hidden).toBe(false);
        expect(modal.querySelector('[data-backup-download-name]').textContent).toBe('backup_v0.1.0_20261201_101500.db');
        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it('asks for the ticket with the current password and saves the file from the address it answers', async () => {
        const modal = drawRowAndDialog();
        const saved = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () {
            saved.href = this.getAttribute('href');
        });
        globalThis.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {url: '/ui/system/backups/5/download?ticket=abc'}})}));
        mod.initDatabasePage();
        document.querySelector('[data-backup-download]').click();
        document.getElementById('backup-download-current-password').value = 'secret-words';

        document.getElementById('backup-download-form').dispatchEvent(new Event('submit', {cancelable: true, bubbles: true}));
        await settle();

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        const [url, init] = globalThis.fetch.mock.calls[0];
        expect(url).toBe('/ui/system/backups/5/download');
        expect(init.body.get('current_password')).toBe('secret-words');
        expect(saved).toHaveBeenCalledTimes(1);
        expect(saved.href).toBe('/ui/system/backups/5/download?ticket=abc');
        expect(modal.hidden).toBe(true);
        expect(document.getElementById('backup-download-current-password').value).toBe('');
    });

    it('keeps the dialog open with the reason when the server refuses', async () => {
        const modal = drawRowAndDialog();
        const saved = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
        globalThis.fetch = vi.fn(() => Promise.resolve({ok: false, status: 403, json: () => Promise.resolve({ok: false, error: {message: 'The current password is wrong.'}})}));
        mod.initDatabasePage();
        document.querySelector('[data-backup-download]').click();

        document.getElementById('backup-download-form').dispatchEvent(new Event('submit', {cancelable: true, bubbles: true}));
        await settle();

        expect(saved).not.toHaveBeenCalled();
        expect(modal.hidden).toBe(false);
        expect(modal.querySelector('[data-backup-download-message]').textContent).toContain('The current password is wrong.');
    });
});

describe('Download Support Export dialog', () => {
    /** Puts the Support section's file list and the dialog the Logs page draws into the page. */
    function drawFilesAndDialog() {
        const slot = document.createElement('div');
        slot.innerHTML = `
            <div id="support-database-files">
                <button type="button" data-support-download="support-export_0.1.0_20261205_101500_runtime.db.gz">Download Task Logs and Events</button>
            </div>
            <div id="support-download-modal" class="modal-backdrop" hidden>
                <form id="support-download-form">
                    <code data-support-download-name></code>
                    <input type="password" id="support-download-current-password" name="current_password">
                    <span data-support-download-message></span>
                    <button type="button" data-support-download-close>Cancel</button>
                    <button type="submit" id="support-download-submit">Download</button>
                </form>
            </div>`;
        container.appendChild(slot);

        return document.getElementById('support-download-modal');
    }

    async function settle() {
        for (let hop = 0; hop < 8; hop++) {
            await Promise.resolve();
        }
    }

    it('names the file and saves it from the address the server answers, after the password', async () => {
        const modal = drawFilesAndDialog();
        const saved = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () {
            saved.href = this.getAttribute('href');
        });
        const name = 'support-export_0.1.0_20261205_101500_runtime.db.gz';
        globalThis.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {url: '/ui/system/support-exports/' + name + '/download?ticket=abc'}})}));
        mod.initSupportExports();
        document.querySelector('[data-support-download]').click();
        expect(modal.hidden).toBe(false);
        expect(modal.querySelector('[data-support-download-name]').textContent).toBe(name);
        document.getElementById('support-download-current-password').value = 'secret-words';

        document.getElementById('support-download-form').dispatchEvent(new Event('submit', {cancelable: true, bubbles: true}));
        await settle();

        const [url, init] = globalThis.fetch.mock.calls[0];
        expect(url).toBe('/ui/system/support-exports/' + name + '/download');
        expect(init.body.get('current_password')).toBe('secret-words');
        expect(saved.href).toBe('/ui/system/support-exports/' + name + '/download?ticket=abc');
        expect(modal.hidden).toBe(true);
    });

    it('saves nothing from an address outside the file it asked for', async () => {
        const modal = drawFilesAndDialog();
        const saved = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
        globalThis.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {url: 'https://elsewhere.example/file'}})}));
        mod.initSupportExports();
        document.querySelector('[data-support-download]').click();

        document.getElementById('support-download-form').dispatchEvent(new Event('submit', {cancelable: true, bubbles: true}));
        await settle();

        expect(saved).not.toHaveBeenCalled();
        expect(modal.hidden).toBe(false);
    });
});

describe('a support export that is stopped', () => {
    /** Draws a Support row's button and status line, starts its export, and stops it. */
    function stopExport(action, statusId) {
        const slot = document.createElement('div');
        slot.innerHTML = `
            <div id="${statusId}" class="database-action-status"></div>
            <button type="button" id="${action}-btn" class="database-action-btn" data-database-action="${action}"
                    data-task-key="${action}-key" data-status-target="${statusId}">Create</button>`;
        container.appendChild(slot);
        mod.initSupportExports();
        const button = document.getElementById(action + '-btn');
        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {detail: {elt: button, parameters: {}}}));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {elt: button}}));
        const status = document.getElementById(statusId);
        status.dataset.databaseAction = action;
        status.dataset.databaseActionState = 'running';
        status.dataset.taskJobId = '88';
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: status}}));
        mod.handleDatabaseTaskProgressEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 88, task_key: action + '-key', status: 'canceled', message: 'Job canceled.'}),
        }));

        return status;
    }

    it('says the database export wrote no new file', () => {
        const status = stopExport('support-export', 'support-export-status');

        expect(status.dataset.databaseActionState).toBe('error');
        expect(status.textContent.trim()).toBe('The support export was stopped, so it wrote no new file.');
    });

    it('says the log export wrote no new file', () => {
        const status = stopExport('support-logs-export', 'support-logs-export-status');

        expect(status.textContent.trim()).toBe('The support log export was stopped, so it wrote no new file.');
    });
});

describe('a backup that fails', () => {
    function failBackup(message) {
        mod.initDatabasePage();
        const button = document.getElementById('backup-create-btn');
        document.body.dispatchEvent(new CustomEvent('htmx:configRequest', {detail: {elt: button, parameters: {}}}));
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {detail: {elt: button}}));
        const status = document.getElementById('backup-actions-status');
        status.dataset.databaseAction = 'backup';
        status.dataset.databaseActionState = 'running';
        status.dataset.taskJobId = '79';
        document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: status}}));
        mod.handleDatabaseTaskProgressEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 79, task_key: 'back-up-database', status: 'failed', message}),
        }));

        return status.textContent.trim();
    }

    it('shows the reason the run gives', () => {
        expect(failBackup('The backup was not made, because the disk is full.')).toBe('The backup was not made, because the disk is full.');
    });

    it('says what became of the backup when the event names nothing', () => {
        expect(failBackup('Job failed.')).toBe('The backup failed, so no backup file was kept.');
    });

    it('fetches Backup History again, which lists the failed backup with its reason', () => {
        let refreshes = 0;
        document.getElementById('backup-list-table').addEventListener('refresh', () => refreshes++);

        failBackup('The backup was not made, because the disk is full.');

        expect(refreshes).toBe(1);
    });
});
