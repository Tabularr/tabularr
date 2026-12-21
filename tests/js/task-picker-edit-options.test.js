/**
 * Tests for Edit Options in task-picker.js: a dry run's Task Monitor opens Run Task on the dry
 * run's task with its options, files, and scope, on any page, and the launch starts the edited
 * run through the dry run's own endpoint.
 *
 * Mirrors: web/assets/js/app/task-picker.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {closeTaskPicker, launchPickerTaskMonitor, launchPickerTask, openDryRunOptions} from 'app/task-picker';
import 'app/task-monitor';
import {DRY_RUN_EDIT_EVENT} from 'app/dry-run-edit';

/** The Run Task dialog, as task-picker-modal.php draws the parts the options step uses. */
const MODAL_HTML = `
    <div id="task-picker-modal" hidden aria-hidden="true">
        <strong id="task-picker-title"></strong>
        <span id="task-picker-subtitle"></span>
        <div id="task-picker-catalog-status" hidden></div>
        <div id="task-picker-browse">
            <nav id="task-picker-sidebar"><ul id="task-picker-cat-list"></ul></nav>
            <div class="task-picker-search-wrap"><input id="task-picker-search"></div>
            <div id="task-picker-tiles"></div>
            <div id="task-picker-folders" hidden><div id="task-picker-folders-picker"></div></div>
        </div>
        <div id="task-picker-folders-actions" hidden></div>
        <div id="task-picker-configure" hidden>
            <div id="task-picker-target"><span data-target-chip></span>
                <button id="task-picker-change-folders" hidden></button>
                <ul data-target-paths hidden></ul></div>
            <div id="task-picker-notices"></div>
            <div id="task-picker-preset-bar"></div>
            <div id="task-picker-saved-banner" hidden></div>
            <button type="button" id="task-picker-reset-all" data-action="task-picker.reset-saved" hidden>Reset All</button>
            <div data-run-mode-host></div>
            <div id="task-picker-option-fields"></div>
            <span id="task-picker-summary"></span>
            <button id="task-picker-back-btn" hidden>Back</button>
            <span id="task-picker-launch-status"></span>
            <button id="task-picker-launch-btn"></button>
            <button id="task-picker-launch-monitor-btn"></button>
        </div>
        <button class="help-button" data-help-topic="dialog:run-task"></button>
    </div>`;

const CONVERT = {
    key: 'convert',
    label: 'Convert to MKV',
    category: 'convert',
    task_picker_eligible: true,
    supports_multi_select: true,
    options_schema: [
        {key: 'crf', type: 'number', label: 'Quality'},
        {key: 'dry_run', type: 'checkbox', label: 'Dry Run', group: 'master', section: 'mode'},
    ],
    default_options: {crf: 20, dry_run: false},
    master_sections: {mode: 'Run Mode'},
};

const EXPORT_VIEW = {
    key: 'export-as-csv',
    label: 'Export Table View as CSV',
    category: 'export',
    task_picker_eligible: true,
    targets_table_view: true,
    options_schema: [{key: 'dry_run', type: 'checkbox', label: 'Dry Run', group: 'master', section: 'mode'}],
    default_options: {dry_run: false},
};

const EDIT_TRACKS = {
    key: 'c89a360c',
    label: 'Edit Tracks',
    category: 'convert',
    task_picker_eligible: true,
    options_schema: [{key: 'dry_run', type: 'checkbox', label: 'Dry Run', group: 'master', section: 'mode'}],
    default_options: {dry_run: false},
};

/** The answer GET /ui/tasks/7/edit-options gives, with `over` replacing its fields. */
function edit(over = {}) {
    return {
        job_id: 7,
        task_key: 'convert',
        options: {crf: 26, dry_run: true},
        targets: [
            {type: 'file', path: '/media/TV/Show/a.mkv', id: 11},
            {type: 'file', path: '/media/TV/Show/b.mkv', id: 12},
            {type: 'folder', path: '/media/TV/Other'},
        ],
        scope: '',
        view_summary: '',
        preset_ids: [],
        notices: [{message: '1 file of the dry run no longer exists, so this run leaves it out.', type: 'warning'}],
        ...over,
    };
}

/** @type {Record<string, unknown>} */
let answer;
/** @type {ReturnType<typeof vi.fn>} */
let ajax;

/** The requests made to `url`. @param {string} url */
function calls(url) {
    return globalThis.fetch.mock.calls.filter(([called]) => String(called) === url);
}

beforeAll(() => installActionDelegation());

beforeEach(() => {
    localStorage.clear();
    window.appState.taskDefinitions = [CONVERT, EXPORT_VIEW, EDIT_TRACKS];
    window.appState.pickerContextOverride = null;
    window.appState.selectedRowIds = new Set(['99']);
    window.appState.selectedFolderPaths = new Set();
    document.body.dataset.page = 'settings';
    document.body.innerHTML = '<div id="task-log-modal-anchor"></div>';
    answer = edit();
    ajax = vi.fn(() => Promise.resolve());
    vi.stubGlobal('htmx', {ajax, process: vi.fn()});
    vi.stubGlobal('fetch', vi.fn(async (url, init) => {
        const json = (data) => ({ok: true, status: 200, json: async () => data, text: async () => JSON.stringify(data)});
        if (url === '/ui/media/task-definitions') {
            return json({ok: true, data: window.appState.taskDefinitions});
        }
        if (url === '/partials/task-picker-modal') {
            return {ok: true, status: 200, text: async () => MODAL_HTML};
        }
        if (url === '/ui/tasks/7/edit-options' && (init?.method ?? 'GET') === 'GET') {
            return json({ok: true, data: answer});
        }
        if (url === '/ui/tasks/7/edit-options') {
            return json({ok: true, data: {job_id: 99, target_paths: ['/media/TV/Show/a.mkv']}});
        }
        return json({ok: true, data: {}});
    }));
});

afterEach(() => {
    if (document.getElementById('task-picker-modal')) {
        closeTaskPicker();
    }
    document.body.innerHTML = '';
    delete document.body.dataset.page;
    window.appState.taskDefinitions = [];
    window.appState.selectedRowIds = new Set();
    localStorage.clear();
    vi.unstubAllGlobals();
});

/** @param {string} key */
function field(key) {
    return /** @type {HTMLInputElement} */ (document.querySelector(`[data-option-key="${key}"]`));
}

describe('Edit Options', () => {
    it('hands a dry run of a task its own dialog starts to that dialog and opens no Run Task', async () => {
        answer = edit({task_key: 'set-order', dialog: 'set-episode-order', options: {series: ['12=order:tvdbDvd'], dry_run: true}, targets: [], notices: []});
        const before = vi.fn();
        const heard = vi.fn();
        document.addEventListener(DRY_RUN_EDIT_EVENT, heard);

        expect(await openDryRunOptions('7', before)).toBe(true);

        document.removeEventListener(DRY_RUN_EDIT_EVENT, heard);
        expect(before).toHaveBeenCalledOnce();
        expect(heard).toHaveBeenCalledOnce();
        expect(heard.mock.calls[0][0].detail).toMatchObject({job_id: 7, dialog: 'set-episode-order', options: {series: ['12=order:tvdbDvd']}});
        expect(calls('/partials/task-picker-modal')).toHaveLength(0);
        expect(document.getElementById('task-picker-modal')).toBeNull();
    });

    it('adds Run Task to a page that has none and opens it on the dry run\'s task', async () => {
        const before = vi.fn();

        expect(await openDryRunOptions('7', before)).toBe(true);

        expect(calls('/partials/task-picker-modal')).toHaveLength(1);
        const modal = document.getElementById('task-picker-modal');
        expect(modal?.hidden).toBe(false);
        expect(document.getElementById('task-picker-configure')?.hidden).toBe(false);
        expect(document.getElementById('task-picker-title')?.textContent).toBe('Convert to MKV');
        expect(document.getElementById('task-picker-back-btn')?.hidden).toBe(true);
        expect(before).toHaveBeenCalledOnce();
    });

    it('fills the options from the dry run, never the remembered ones, with Dry Run on', async () => {
        localStorage.setItem('media_ui_task_options_convert', JSON.stringify({version: 3, options: {crf: 30}}));

        await openDryRunOptions('7');

        expect(field('crf').value).toBe('26');
        expect(/** @type {HTMLInputElement} */ (document.querySelector('[data-run-mode]')).checked).toBe(true);
        expect(document.getElementById('task-picker-saved-banner')?.textContent).toBe('Filled from dry run #7');
    });

    it('resets the form to the defaults with Reset All, keeps Dry Run on, and keeps the options remembered from the last run', async () => {
        const remembered = JSON.stringify({version: 3, options: {crf: 30}});
        localStorage.setItem('media_ui_task_options_convert', remembered);
        await openDryRunOptions('7');

        document.getElementById('task-picker-reset-all')?.click();

        expect(field('crf').value).toBe('20');
        expect(localStorage.getItem('media_ui_task_options_convert')).toBe(remembered);
        expect(/** @type {HTMLInputElement} */ (document.querySelector('[data-run-mode]')).checked).toBe(true);
    });

    it('takes the dry run\'s files and folders as the target, not the table selection, and shows its lines', async () => {
        await openDryRunOptions('7');

        expect(document.querySelector('[data-target-chip]')?.textContent).toContain('2 files and 1 folder selected');
        expect(document.getElementById('task-picker-notices')?.textContent?.replace(/\s+/g, ' ')).toContain('of the dry run no longer exists, so this run leaves it out.');
        expect(document.getElementById('task-picker-change-folders')?.hidden).toBe(true);
    });

    it('disables Run while none of the dry run\'s files and folders is left, and enables it for the next opening', async () => {
        answer = edit({targets: [], notices: [{message: 'None of the files and folders of the dry run exists any more, so there is nothing to run on.', type: 'warning'}]});
        await openDryRunOptions('7');

        expect(/** @type {HTMLButtonElement} */ (document.getElementById('task-picker-launch-btn')).disabled).toBe(true);
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('task-picker-launch-monitor-btn')).disabled).toBe(true);

        closeTaskPicker();
        answer = edit();
        await openDryRunOptions('7');

        expect(/** @type {HTMLButtonElement} */ (document.getElementById('task-picker-launch-monitor-btn')).disabled).toBe(false);
    });

    it('names the whole scope of a run that covered one', async () => {
        answer = edit({targets: [], scope: 'All libraries', notices: []});

        await openDryRunOptions('7');

        expect(document.querySelector('[data-target-chip]')?.textContent).toBe('All libraries');
        expect(document.getElementById('task-picker-summary')?.textContent).toContain('on all libraries');
    });

    it('shows the dry run\'s view for a task whose target is the table view', async () => {
        answer = edit({task_key: 'export-as-csv', targets: [], view_summary: 'Filter: Big files. Sort: Size, descending. Columns: Name.'});

        await openDryRunOptions('7');

        expect(document.querySelector('[data-target-chip]')?.textContent).toBe('The dry run\'s view');
        expect(document.querySelector('[data-target-paths]')?.textContent).toBe('Filter: Big files. Sort: Size, descending. Columns: Name.');
    });

    it('opens Edit Tracks with the presets the dry run used chosen', async () => {
        answer = edit({task_key: 'c89a360c', preset_ids: ['7', '5']});

        await openDryRunOptions('7');

        const bar = ajax.mock.calls.find(([, url]) => String(url).startsWith('/partials/task-picker-preset-bar'));
        expect(bar?.[1]).toBe('/partials/task-picker-preset-bar?task_key=c89a360c&selected_preset_ids=7%2C5');
    });

    it('opens nothing, and keeps the monitor, when the dry run cannot be read', async () => {
        answer = null;
        globalThis.fetch.mockImplementationOnce(async () => ({ok: false, status: 400, json: async () => ({ok: false, error: {message: 'Edit Options opens a dry run.'}})}));
        const before = vi.fn();

        expect(await openDryRunOptions('7', before)).toBe(false);

        expect(before).not.toHaveBeenCalled();
        expect(document.getElementById('task-picker-modal')).toBeNull();
    });

    it('goes back to the dry run\'s monitor when Run Task closes without a launch', async () => {
        await openDryRunOptions('7');

        ajax.mockImplementation((method, url) => {
            if (url === '/partials/task-monitor/7') {
                document.getElementById('task-log-modal-anchor').innerHTML = `<div id="task-monitor-footer">
                    <button type="button" data-action="task-monitor.edit-options" data-job-id="7">Edit Options…</button></div>`;
            }
            return Promise.resolve();
        });

        closeTaskPicker();

        expect(ajax).toHaveBeenCalledWith('GET', '/partials/task-monitor/7', {target: '#task-log-modal-anchor', swap: 'innerHTML'});
        await vi.waitFor(() => expect(document.activeElement?.getAttribute('data-action')).toBe('task-monitor.edit-options'));
    });

    it('puts the focus on Edit Options when the monitor\'s answer is swapped in after the request ends', async () => {
        await openDryRunOptions('7');
        ajax.mockImplementation((method, url) => {
            if (url === '/partials/task-monitor/7') {
                setTimeout(() => {
                    document.getElementById('task-log-modal-anchor').innerHTML = `<div id="task-monitor-modal" role="dialog" aria-modal="true">
                        <div id="task-monitor-footer"><button type="button" data-action="task-monitor.edit-options" data-job-id="7">Edit Options…</button></div></div>`;
                }, 60);
            }
            return Promise.resolve();
        });

        closeTaskPicker();

        await vi.waitFor(() => expect(document.activeElement?.getAttribute('data-action')).toBe('task-monitor.edit-options'));
    });

    it('launches through the dry run with the form\'s options alone and opens the new run\'s monitor', async () => {
        await openDryRunOptions('7');
        field('crf').value = '28';
        field('crf').dispatchEvent(new Event('input', {bubbles: true}));

        launchPickerTaskMonitor();

        await vi.waitFor(() => expect(ajax).toHaveBeenCalledWith('GET', '/partials/task-monitor/99', {target: '#task-log-modal-anchor', swap: 'innerHTML'}));
        const posts = globalThis.fetch.mock.calls.filter(([url, init]) => url === '/ui/tasks/7/edit-options' && init?.method === 'POST');
        expect(posts).toHaveLength(1);
        const body = JSON.parse(posts[0][1].body);
        expect(body.options).toEqual({crf: 28, dry_run: true});
        expect(body).not.toHaveProperty('media_file_ids');
        expect(body).not.toHaveProperty('folder_paths');
        expect(calls('/tasks/launch')).toHaveLength(0);
        expect(ajax).not.toHaveBeenCalledWith('GET', '/partials/task-monitor/7', expect.anything());
    });

    it('goes back to the dry run\'s monitor after Run, with the focus on Edit Options', async () => {
        await openDryRunOptions('7');
        ajax.mockImplementation((method, url) => {
            if (url === '/partials/task-monitor/7') {
                document.getElementById('task-log-modal-anchor').innerHTML = `<div id="task-monitor-footer">
                    <button type="button" data-action="task-monitor.edit-options" data-job-id="7">Edit Options…</button></div>`;
            }
            return Promise.resolve();
        });

        launchPickerTask();

        await vi.waitFor(() => expect(ajax).toHaveBeenCalledWith('GET', '/partials/task-monitor/7', {target: '#task-log-modal-anchor', swap: 'innerHTML'}));
        expect(ajax.mock.calls.filter(([, url]) => url === '/partials/task-monitor/7')).toHaveLength(1);
        await vi.waitFor(() => expect(document.activeElement?.getAttribute('data-action')).toBe('task-monitor.edit-options'));
    });

    it('opens the next ordinary Run Task without the dry run', async () => {
        await openDryRunOptions('7');
        closeTaskPicker();
        document.body.dataset.page = 'media-table';
        window.appState.pickerContextOverride = [{type: 'file', id: 41, path: '/media/x.mkv'}];

        const {openTaskPicker, selectPickerTask} = await import('app/task-picker');
        await openTaskPicker();
        expect(document.getElementById('task-picker-browse')?.hidden).toBe(false);
        selectPickerTask('convert');

        expect(field('crf').value).toBe('20');
        expect(document.getElementById('task-picker-saved-banner')?.hidden).toBe(true);
        expect(document.querySelector('[data-target-chip]')?.textContent).toContain('1 file selected');
        expect(document.getElementById('task-picker-back-btn')?.hidden).toBe(false);
    });

    it('is the monitor footer\'s button, which closes the monitor once the dry run\'s options are read', async () => {
        document.getElementById('task-log-modal-anchor').innerHTML = `
            <div id="task-monitor-modal"><div id="task-monitor-footer">
                <button type="button" data-action="task-monitor.edit-options" data-job-id="7">Edit Options…</button>
            </div></div>`;

        document.querySelector('[data-action="task-monitor.edit-options"]').click();

        await vi.waitFor(() => expect(document.getElementById('task-picker-modal')?.hidden).toBe(false));
        expect(calls('/ui/tasks/7/edit-options')).toHaveLength(1);
        expect(document.getElementById('task-monitor-modal')).toBeNull();
    });
});
