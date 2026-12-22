/**
 * The Staged files page's own logic: the size text, the filters that write the content's
 * hidden inputs and ask the server for the page again, and the selection of the page's rows.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {confirmAsk} from 'app/confirm';
import {installStagedFiles, SEARCH_DELAY_MS, sizeChange, stagedFilesState} from 'app/staged-files';
// The app installs the live morph once for every page, as main.js does by importing it.
import 'app/live-morph';

vi.mock('app/confirm', () => ({confirmAsk: vi.fn(async () => ({confirmed: false, checkboxChecked: false}))}));

function row(id, original, output, accepting = false, trashed = true) {
    return `<div class="sf-item${accepting ? ' is-accepting' : ''}" data-staged-row data-id="${id}"${trashed ? ' data-trashed' : ''}
                 data-original-bytes="${original}" data-output-bytes="${output}">
        <div class="sf-row"><input type="checkbox" class="sf-check" data-action-change="staged.select"></div>
    </div>`;
}

function buildPage(rows = [row(1, 2 * 1024 ** 3, 1024 ** 3), row(2, 1024 ** 3, 1024 ** 3), row(3, 1024 ** 3, 512 * 1024 ** 2)]) {
    document.body.innerHTML = `
        <div id="staged-files">
            <input type="hidden" name="task" value="" data-staged-param>
            <input type="hidden" name="job" value="" data-staged-param>
            <input type="hidden" name="page" value="3" data-staged-param>
            <button class="chip" data-action="staged.filter-task" data-task="split">Split</button>
            <input class="search-field-input" name="q" data-staged-param data-action-input="staged.search">
            <button class="sf-run" data-action="staged.filter-run" data-job="12"></button>
            <a class="sf-run-link" href="/staged?job=13" data-action="staged.filter-run" data-job="13">Task #13</a>
            <div class="sf-list">
                <div class="list-head sf-list-head"><input type="checkbox" class="sf-check" data-action-change="staged.select-all"></div>
                ${rows.join('')}
            </div>
            <input type="hidden" name="sort" value="date" data-staged-param>
            <input type="hidden" name="dir" value="desc" data-staged-param>
            <button class="sf-sort" data-action="staged.sort" data-sort="file" data-dir="asc">File</button>
            <div class="bulk-bar" data-staged-bulk hidden><strong data-bulk-count></strong><span data-bulk-size></span>
                <button class="btn bulk-bar-danger" data-action="staged.reject-selected">Reject</button></div>
        </div>`;
}

/** @param {string} name */
function param(name) {
    return document.querySelector(`[data-staged-param][name="${name}"]`).value;
}

function selectAll() {
    const all = document.querySelector('.sf-list-head .sf-check');
    all.checked = true;
    all.dispatchEvent(new Event('change', {bubbles: true}));
    return all;
}

// Clicks reach the page's actions through the one delegation the app installs.
beforeAll(() => installActionDelegation());

describe('the Staged files page', () => {
    beforeEach(() => {
        window.htmx = {trigger: vi.fn()};
    });

    afterEach(() => {
        confirmAsk.mockClear();
        stagedFilesState.selected = new Set();
        delete window.htmx;
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    it('writes sizes as the server does', () => {
        expect(sizeChange(1024 ** 3, 645 * 1024 ** 2)).toBe('1.00 GB → 645.00 MB, 63%, −379 MB');
        expect(sizeChange(2 * 1024 ** 3, 1.86 * 1024 ** 3)).toBe('2.00 GB → 1.86 GB, 93%, −143 MB');
        expect(sizeChange(2 * 1024 ** 3, 1024 ** 3)).toBe('2.00 GB → 1.00 GB, 50%, −1.00 GB');
    });

    it('groups thousands in the bulk selection text', () => {
        buildPage([row(1, 1024 ** 3 - 1, 1024 ** 2)]);
        installStagedFiles();
        selectAll();
        expect(document.querySelector('[data-bulk-size]').textContent)
            .toBe('1,024.00 MB → 1.00 MB, 0%, −1,023 MB');
    });

    it('asks for the first page of a task a pill names', () => {
        buildPage();
        installStagedFiles();

        document.querySelector('.chip').click();

        expect(param('task')).toBe('split');
        expect(param('page')).toBe('1');
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('staged-files'), 'staged-refilter');
    });

    it('asks for the first page in the order a header names', () => {
        buildPage();
        installStagedFiles();

        document.querySelector('.sf-sort').click();

        expect([param('sort'), param('dir'), param('page')]).toEqual(['file', 'asc', '1']);
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('staged-files'), 'staged-refilter');
    });

    it('filters to a run from the menu and from a row link without following it', () => {
        buildPage();
        installStagedFiles();

        document.querySelector('.sf-run').click();
        expect(param('job')).toBe('12');

        const link = document.querySelector('.sf-run-link');
        const click = new MouseEvent('click', {bubbles: true, cancelable: true});
        link.dispatchEvent(click);
        expect(click.defaultPrevented).toBe(true);
        expect(param('job')).toBe('13');
        expect(window.htmx.trigger).toHaveBeenCalledTimes(2);
    });

    it('searches once typing rests', () => {
        vi.useFakeTimers();
        buildPage();
        installStagedFiles();
        const search = document.querySelector('.search-field-input');

        search.value = 'sho';
        search.dispatchEvent(new Event('input', {bubbles: true}));
        search.value = 'show';
        search.dispatchEvent(new Event('input', {bubbles: true}));
        vi.advanceTimersByTime(SEARCH_DELAY_MS - 1);
        expect(window.htmx.trigger).not.toHaveBeenCalled();

        vi.advanceTimersByTime(1);
        expect(window.htmx.trigger).toHaveBeenCalledTimes(1);
        expect(param('page')).toBe('1');
    });

    it('selects every row on the page and states the selection size', () => {
        buildPage();
        installStagedFiles();

        selectAll();

        const bulk = document.querySelector('[data-staged-bulk]');
        expect(bulk.hidden).toBe(false);
        expect(bulk.querySelector('[data-bulk-count]').textContent).toBe('3 selected');
        expect(bulk.querySelector('[data-bulk-size]').textContent).toBe('4.00 GB → 2.50 GB, 63%, −1.50 GB');
    });

    it('leaves a row an Accept run covers out of Select All', () => {
        buildPage([row(1, 1024 ** 3, 1024 ** 3), row(2, 1024 ** 3, 1024 ** 3), row(3, 1024 ** 3, 1024 ** 3, true)]);
        installStagedFiles();

        const all = selectAll();

        expect([...stagedFilesState.selected].sort()).toEqual(['1', '2']);
        expect(all.checked).toBe(true);
        expect(all.indeterminate).toBe(false);
    });

    it('keeps only the selected rows the new page still shows', () => {
        buildPage();
        installStagedFiles();
        selectAll();

        buildPage([row(2, 1024 ** 3, 1024 ** 3), row(4, 1024 ** 3, 1024 ** 3)]);
        installStagedFiles();

        expect([...stagedFilesState.selected]).toEqual(['2']);
        expect(document.querySelector('[data-staged-bulk] [data-bulk-count]').textContent).toBe('1 selected');
    });

    it('is red when every selected output goes to the trash, because red marks every destructive action', async () => {
        buildPage([row(1, 1024 ** 3, 1024 ** 3), row(2, 1024 ** 3, 1024 ** 3)]);
        installStagedFiles();
        selectAll();

        const button = document.querySelector('[data-action="staged.reject-selected"]');
        expect([...button.classList]).toEqual(['btn', 'bulk-bar-danger']);

        button.click();
        await vi.waitFor(() => expect(confirmAsk).toHaveBeenCalledTimes(1));
        expect(confirmAsk.mock.calls[0][0]).toMatchObject({variant: 'danger', okVariant: 'danger'});
    });

    it.each([
        ['a Reject to the trash asks for the trash only', true, '1'],
        ['a Reject that deletes lets the outputs be deleted', false, '0'],
    ])('%s', async (_name, trashed, expected) => {
        buildPage([row(1, 1024 ** 3, 1024 ** 3, false, trashed)]);
        installStagedFiles();
        selectAll();
        confirmAsk.mockResolvedValueOnce({confirmed: true, checkboxChecked: false});
        const fetch = vi.fn(async () => new Response(JSON.stringify({ok: true, data: {rejected: 1}}), {status: 200}));
        vi.stubGlobal('fetch', fetch);
        try {
            document.querySelector('[data-action="staged.reject-selected"]').click();
            await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
            const body = fetch.mock.calls[0][1].body;
            expect(body.get('trash_only')).toBe(expected);
            expect(body.get('ids')).toBe('1');
        } finally {
            vi.unstubAllGlobals();
        }
    });

    it('is red when a selected output is deleted because its trash is not set', async () => {
        buildPage([row(1, 1024 ** 3, 1024 ** 3), row(2, 1024 ** 3, 1024 ** 3, false, false)]);
        installStagedFiles();
        selectAll();

        const button = document.querySelector('[data-action="staged.reject-selected"]');
        expect([...button.classList]).toEqual(['btn', 'bulk-bar-danger']);

        button.click();
        await vi.waitFor(() => expect(confirmAsk).toHaveBeenCalledTimes(1));
        expect(confirmAsk.mock.calls[0][0]).toMatchObject({variant: 'danger', okVariant: 'danger'});
    });

    it.each([
        ['one output that goes to the trash', [true],
            'The staged output goes to the trash. The original stays as it is.'],
        ['outputs that all go to the trash', [true, true],
            'The staged outputs go to the trash. The originals stay as they are.'],
        ['one output the trash cannot take', [false],
            'The staged output is deleted rather than moved to the trash, because no trash folder is set for it,'
            + ' or its trash folder is missing, not answering, or cannot be written. The original stays as it is.'],
        ['outputs the trash cannot take', [false, false],
            'The staged outputs are deleted rather than moved to the trash, because no trash folder is set for them,'
            + ' or their trash folder is missing, not answering, or cannot be written. The originals stay as they are.'],
        ['one of three outputs the trash cannot take', [true, false, true],
            'The output of 1 of these staged files is deleted rather than moved to the trash, because no trash folder'
            + ' is set for it, or its trash folder is missing, not answering, or cannot be written. The other 2 go to'
            + ' the trash, and the originals stay as they are.'],
        ['two of three outputs the trash cannot take', [false, false, true],
            'The outputs of 2 of these staged files are deleted rather than moved to the trash, because no trash folder'
            + ' is set for them, or their trash folder is missing, not answering, or cannot be written. The other 1 goes to'
            + ' the trash, and the originals stay as they are.'],
    ])('asks about %s by what happens to it', async (_name, trashed, message) => {
        buildPage(trashed.map((goes, index) => row(index + 1, 1024 ** 3, 1024 ** 3, false, goes)));
        installStagedFiles();
        selectAll();

        document.querySelector('[data-action="staged.reject-selected"]').click();
        await vi.waitFor(() => expect(confirmAsk).toHaveBeenCalledTimes(1));
        expect(confirmAsk.mock.calls[0][0].message).toBe(message);
    });

    it.each([
        ['one file', [['split', 12, 'Split']],
            'With Skip on Later Runs, Split passes over this file until you choose Allow Again on its row in the run that made it.'],
        ['several files of one run', [['split', 12, 'Split'], ['split', 12, 'Split']],
            'With Skip on Later Runs, Split passes over these files until you choose Allow Again on each file\'s row in the run that made them.'],
        ['several runs of one task', [['split', 12, 'Split'], ['split', 13, 'Split']],
            'With Skip on Later Runs, Split passes over these files until you choose Allow Again on each file\'s row in the run that made it.'],
        ['several tasks', [['split', 12, 'Split'], ['join', 13, 'Join']],
            'With Skip on Later Runs, their tasks pass over these files until you choose Allow Again on each file\'s row in the run that made it.'],
    ])('says where Skip on Later Runs is taken back for %s', async (_name, staged, detail) => {
        buildPage(staged.map((_row, index) => row(index + 1, 1024 ** 3, 1024 ** 3)));
        document.querySelectorAll('[data-staged-row]').forEach((element, index) => {
            const [task, job, name] = staged[index];
            element.dataset.task = task;
            element.dataset.job = String(job);
            element.insertAdjacentHTML('beforeend', `<span class="sf-task-name">${name}</span>`);
        });
        installStagedFiles();
        selectAll();

        document.querySelector('[data-action="staged.reject-selected"]').click();
        await vi.waitFor(() => expect(confirmAsk).toHaveBeenCalledTimes(1));
        expect(confirmAsk.mock.calls[0][0].detail).toBe(detail);
    });
});

/**
 * A row its run is installing when the page reads the list leaves without a message of its own once
 * the install succeeds, so the page asks again when the run's progress says the file is done.
 */
describe('a page that read the list while a run installed', () => {
    const read = vi.fn();
    const tick = (payload) => window.dispatchEvent(new CustomEvent('task-progress-event', {detail: JSON.stringify(payload)}));

    beforeEach(() => {
        buildPage([row(1, 1000, 900, true), row(2, 1000, 900)]);
        const [installing, waiting] = document.querySelectorAll('[data-staged-row]');
        installing.dataset.installing = '41';
        installing.dataset.job = '12';
        waiting.dataset.job = '11';
        read.mockReset();
        document.body.addEventListener('staged-outputs-changed', read);
    });

    afterEach(() => {
        document.body.removeEventListener('staged-outputs-changed', read);
        document.body.innerHTML = '';
        // With no such row left, the page forgets what it asked about.
        tick({});
    });

    it('reads it again once when the run goes on to its next file', () => {
        tick({task_job_id: 12, status: 'running', current_media_file_id: 41});
        tick({task_job_id: 12, status: 'running'});
        tick({task_job_id: 11, status: 'running', current_media_file_id: 42});
        expect(read).not.toHaveBeenCalled();

        tick({task_job_id: 12, status: 'running', current_media_file_id: 42});
        tick({task_job_id: 12, status: 'running', current_media_file_id: 42});
        expect(read).toHaveBeenCalledTimes(1);
    });

    it.each(['completed', 'completed_with_errors', 'failed', 'canceled'])('reads it again when the run ends as %s', (status) => {
        tick({task_job_id: 12, status, media_file_id: 41});
        expect(read).not.toHaveBeenCalled();
        tick({task_job_id: 12, status});
        expect(read).toHaveBeenCalledTimes(1);
    });

    it('asks nothing while it shows no such row', () => {
        document.querySelector('[data-installing]').removeAttribute('data-installing');
        tick({task_job_id: 12, status: 'completed'});
        expect(read).not.toHaveBeenCalled();
    });
});

/**
 * The page's content as the server renders it for a live refresh: the totals, the run menu,
 * and one row a staged file, each with its Outputs and Changes panels closed.
 *
 * @param {number[]} ids
 */
function liveContent(ids) {
    const row = (id) => `<div class="sf-item" data-staged-row data-id="${id}" id="staged-row-${id}" data-original-bytes="1000" data-output-bytes="900">
        <div class="sf-row" role="row">
            <span role="cell"><input type="checkbox" class="sf-check" data-action-change="staged.select"></span>
            <span role="cell" class="sf-actions">
                <button type="button" class="btn btn--sm sf-toggle" data-action="staged.toggle-panel" data-panel="outputs" aria-expanded="false">Outputs</button>
                <button type="button" class="btn btn--sm sf-toggle" data-action="staged.toggle-panel" data-panel="changes" data-row-action="changes" aria-expanded="false">Changes</button>
                <button type="button" class="btn btn--sm sf-accept" data-action="staged.accept" data-row-action="accept">Accept</button>
            </span>
        </div>
        <div class="sf-fold" data-panel="outputs" hidden><div><button type="button" class="btn btn--sm" data-action="staged.play-nothing">Part 1</button></div></div>
        <div class="sf-fold" data-panel="changes" hidden><div data-changes-url="/partials/staged/${id}/changes" data-script-filled><p>Comparing with the original…</p></div></div>
    </div>`;
    return `<dl class="sf-totals"><dd data-waiting>${ids.length} files</dd></dl>
        <input type="hidden" name="page" value="1" data-staged-param>
        <div class="sf-runs"><button type="button" class="search-field-toggle" data-action="staged.toggle-runs" aria-haspopup="true" aria-expanded="false">All Runs</button>
            <div class="menu sf-runs-menu" role="menu" hidden><button type="button" class="menu-item">All Runs <b>${ids.length}</b></button></div></div>
        <div class="sf-list">
            <div class="list-head sf-list-head"><input type="checkbox" class="sf-check" data-action-change="staged.select-all"></div>
            ${ids.map(row).join('')}
        </div>
        <div class="bulk-bar" data-staged-bulk hidden><strong data-bulk-count></strong><span data-bulk-size></span></div>`;
}

/**
 * Answers a live refresh of the page as HTMX does: the swap events around the response, with the
 * page's own live morph patching it, and a plain swap only when nothing patched it.
 *
 * @param {HTMLElement} root
 * @param {string} html
 */
function liveRefresh(root, html) {
    const detail = {target: root, serverResponse: html, shouldSwap: true, isError: false};
    root.dispatchEvent(new CustomEvent('htmx:beforeSwap', {bubbles: true, detail}));
    if (detail.swapOverride !== 'none') {
        root.innerHTML = detail.serverResponse;
    }
    root.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true, detail: {target: root}}));
}

describe('a live refresh of the Staged files page', () => {
    beforeEach(() => {
        window.htmx = {
            trigger: vi.fn(),
            process: vi.fn(),
            ajax: vi.fn((method, url, {target}) => {
                target.innerHTML = '<p data-loaded-changes>Audio track 2 removed</p>';
            }),
        };
        document.body.innerHTML = `<div class="sf-page" id="staged-files" data-staged-page data-live-morph>${liveContent([3, 2, 1])}</div>`;
        installStagedFiles();
    });

    afterEach(() => {
        stagedFilesState.selected = new Set();
        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
        delete window.htmx;
        document.body.innerHTML = '';
    });

    it('keeps what the person is looking at when a run stages a new file', () => {
        const root = document.getElementById('staged-files');
        root.querySelector('#staged-row-3 [data-panel="changes"].sf-toggle').click();
        const outputsToggle = root.querySelector('#staged-row-2 [data-panel="outputs"].sf-toggle');
        outputsToggle.click();
        outputsToggle.focus();
        const select = root.querySelector('#staged-row-3 .sf-row .sf-check');
        select.checked = true;
        select.dispatchEvent(new Event('change', {bubbles: true}));
        root.querySelector('[data-action="staged.toggle-runs"]').click();
        const row2 = root.querySelector('#staged-row-2');
        const playButton = row2.querySelector('[data-panel="outputs"].sf-fold button');

        // A run staged row 4, and row 1 was accepted elsewhere.
        liveRefresh(root, liveContent([4, 3, 2]));

        expect(root.querySelector('#staged-row-2')).toBe(row2);
        expect(row2.querySelector('[data-panel="outputs"].sf-fold').hidden).toBe(false);
        expect(row2.querySelector('[data-panel="outputs"].sf-fold button')).toBe(playButton);
        expect(outputsToggle.getAttribute('aria-expanded')).toBe('true');
        expect(row2.classList.contains('is-open')).toBe(true);
        expect(document.activeElement).toBe(outputsToggle);

        const row3 = root.querySelector('#staged-row-3');
        expect(row3.querySelector('[data-panel="changes"].sf-fold').hidden).toBe(true);
        expect(row3.querySelector('.sf-row .sf-check').checked).toBe(true);
        expect(row3.classList.contains('is-selected')).toBe(true);

        expect(root.querySelector('.sf-runs-menu').hidden).toBe(false);
        expect(root.querySelector('[data-action="staged.toggle-runs"]').getAttribute('aria-expanded')).toBe('true');

        const row4 = root.querySelector('#staged-row-4');
        expect(row4).not.toBeNull();
        expect(row4.querySelector('[data-panel="outputs"].sf-fold').hidden).toBe(true);
        expect(root.querySelector('#staged-row-1')).toBeNull();
        expect([...root.querySelectorAll('[data-staged-row]')].map((element) => element.dataset.id)).toEqual(['4', '3', '2']);
        expect(root.querySelector('[data-waiting]').textContent).toBe('3 files');

        // Row 3 closed when row 2 opened, and its Changes show at once when it opens again.
        row3.querySelector('[data-panel="changes"].sf-toggle').click();
        expect(row3.querySelector('[data-panel="changes"].sf-fold').hidden).toBe(false);
        expect(row3.querySelector('[data-loaded-changes]')).not.toBeNull();
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
    });

    it('forgets the panel of a row that left, so it does not open when the row comes back', () => {
        const root = document.getElementById('staged-files');
        root.querySelector('#staged-row-1 [data-panel="outputs"].sf-toggle').click();

        liveRefresh(root, liveContent([3, 2]));
        liveRefresh(root, liveContent([3, 2, 1]));

        expect(root.querySelector('#staged-row-1 [data-panel="outputs"].sf-fold').hidden).toBe(true);
        expect(root.querySelector('#staged-row-1').classList.contains('is-open')).toBe(false);
    });
    it('puts the focus on the same control of the row that took the place of a row that left', () => {
        const root = document.getElementById('staged-files');
        root.querySelector('#staged-row-2 [data-row-action="changes"]').focus();

        // Row 2 was accepted elsewhere while a run staged row 4 above the others.
        liveRefresh(root, liveContent([4, 3, 1]));

        expect(document.activeElement).toBe(root.querySelector('#staged-row-1 [data-row-action="changes"]'));
    });

    it('keeps the panel, the focus, and the row itself when the row goes from being installed to waiting', () => {
        const root = document.getElementById('staged-files');
        const group = (id, label) => `<div class="sf-group" id="${id}" role="row">${label}</div>`;
        const installing = document.createElement('template');
        installing.innerHTML = liveContent([1, 3, 2]);
        const first = installing.content.querySelector('#staged-row-1');
        first.classList.add('is-accepting');
        first.insertAdjacentHTML('beforebegin', group('staged-group-installing', 'Being installed now'));
        first.insertAdjacentHTML('afterend', group('staged-group-waiting', 'Waiting for approval'));
        liveRefresh(root, installing.innerHTML);
        const row1 = root.querySelector('#staged-row-1');
        const toggle = row1.querySelector('[data-panel="outputs"].sf-toggle');
        toggle.click();
        toggle.focus();

        liveRefresh(root, liveContent([3, 2, 1]));

        expect(root.querySelector('#staged-row-1')).toBe(row1);
        expect(root.querySelector('.sf-group')).toBeNull();
        expect(row1.classList.contains('is-accepting')).toBe(false);
        expect(row1.querySelector('[data-panel="outputs"].sf-fold').hidden).toBe(false);
        expect(document.activeElement).toBe(toggle);
    });

    it('puts the focus on the row before when the last row leaves', () => {
        const root = document.getElementById('staged-files');
        root.querySelector('#staged-row-1 [data-row-action="accept"]').focus();

        liveRefresh(root, liveContent([3, 2]));

        expect(document.activeElement).toBe(root.querySelector('#staged-row-2 [data-row-action="accept"]'));
    });

    it('leaves the focus where it is when its row stays', () => {
        const root = document.getElementById('staged-files');
        const search = document.createElement('input');
        document.body.appendChild(search);
        search.focus();

        liveRefresh(root, liveContent([3, 1]));

        expect(document.activeElement).toBe(search);
    });

    it('moves the focus to the next row when its own Accept starts accepting the row', async () => {
        const fetch = vi.fn(async () => new Response(JSON.stringify({ok: true, data: {job_ids: [24]}}), {status: 200}));
        vi.stubGlobal('fetch', fetch);
        try {
            const root = document.getElementById('staged-files');
            const accept = root.querySelector('#staged-row-3 [data-row-action="accept"]');
            accept.focus();
            accept.click();

            await vi.waitFor(() => expect(accept.disabled).toBe(true));
            expect(document.activeElement).toBe(root.querySelector('#staged-row-2 [data-row-action="accept"]'));
        } finally {
            vi.unstubAllGlobals();
        }
    });
});

describe('the one open row of the Staged files page', () => {
    beforeEach(() => {
        window.htmx = {
            trigger: vi.fn(),
            process: vi.fn(),
            ajax: vi.fn((method, url, {target}) => {
                target.innerHTML = '<p data-loaded-changes>Audio track 2 removed</p>';
            }),
        };
        document.body.innerHTML = `<div class="app-layout"><div class="sf-page" id="staged-files" data-staged-page data-live-morph>${liveContent([3, 2, 1])}</div></div>`;
        installStagedFiles();
    });

    afterEach(() => {
        stagedFilesState.selected = new Set();
        stagedFilesState.open = null;
        delete window.htmx;
        document.body.innerHTML = '';
    });

    const toggle = (id, panel) => document.querySelector(`#staged-row-${id} [data-panel="${panel}"].sf-toggle`);
    /** The open panels, as "row panel". */
    const openPanels = () => [...document.querySelectorAll('.sf-fold')].filter((fold) => !fold.hidden)
        .map((fold) => fold.closest('[data-staged-row]').dataset.id + ' ' + fold.dataset.panel);
    const openRows = () => [...document.querySelectorAll('.is-open')].map((row) => row.dataset.id);

    it('is closed by a panel that opens on another row, with its button, while the focus stays on the button pressed', () => {
        toggle(3, 'outputs').click();
        expect(openPanels()).toEqual(['3 outputs']);
        toggle(1, 'changes').focus();
        toggle(1, 'changes').click();

        expect(openPanels()).toEqual(['1 changes']);
        expect(openRows()).toEqual(['1']);
        expect(toggle(3, 'outputs').getAttribute('aria-expanded')).toBe('false');
        expect(toggle(3, 'outputs').classList.contains('btn--active')).toBe(false);
        expect(document.activeElement).toBe(toggle(1, 'changes'));
    });

    it('changes between its two panels, and closes on a second click', () => {
        toggle(2, 'outputs').click();
        toggle(2, 'changes').click();
        expect(openPanels()).toEqual(['2 changes']);
        toggle(2, 'changes').click();
        expect(openPanels()).toEqual([]);
        expect(openRows()).toEqual([]);
    });

    /**
     * Lays the page out as a browser would: six rows 100 high, an open panel as high as its place in
     * the row says, 500 for Outputs and 40 for Changes, and the scroller 400 high at the window's top.
     */
    function layOut() {
        document.getElementById('staged-files').innerHTML = liveContent([6, 5, 4, 3, 2, 1]);
        const scroller = document.querySelector('.app-layout');
        const all = [...document.querySelectorAll('[data-staged-row]')];
        const height = (row) => 100 + (row.querySelector('.sf-fold[data-panel="outputs"]').hidden ? 0 : 500) + (row.querySelector('.sf-fold[data-panel="changes"]').hidden ? 0 : 40);
        const sum = (some) => some.reduce((total, row) => total + height(row), 0);
        let top = 0;
        Object.defineProperty(scroller, 'scrollTop', {
            get: () => Math.min(top, Math.max(0, sum(all) - 400)),
            set: (value) => {
                top = Math.min(Math.max(value, 0), Math.max(0, sum(all) - 400));
            },
        });
        document.querySelectorAll('.sf-toggle').forEach((button) => {
            button.getBoundingClientRect = () => ({top: sum(all.slice(0, all.indexOf(button.closest('[data-staged-row]')))) - scroller.scrollTop});
        });
        return scroller;
    }

    it.each([
        ['a row in the middle', 4, 650, 50],
        ['the last row, whose own panel is shorter than the one that closes', 1, 700, 300],
    ])('leaves %s where it is on the screen when the panel above it closes', (_name, id, scrolled, place) => {
        const scroller = layOut();
        toggle(6, 'outputs').click();
        scroller.scrollTop = scrolled;
        expect(toggle(id, 'changes').getBoundingClientRect().top).toBe(place);
        toggle(id, 'changes').click();

        expect(toggle(id, 'changes').getBoundingClientRect().top).toBe(place);
        expect(scroller.scrollTop).toBe(scrolled - 500);
    });

    it('does not scroll the page when the panel that closes is below the row pressed', () => {
        const scroller = layOut();
        toggle(4, 'outputs').click();
        scroller.scrollTop = 100;
        toggle(5, 'changes').click();

        expect(scroller.scrollTop).toBe(100);
    });
});

/**
 * A read the messages of a run cause names the rows they named and the rows the page shows, so the
 * server draws only those rows, and any other read, or a message that named no rows, reads the
 * whole list.
 */
describe('what a read of the Staged files page asks for', () => {
    /** @param {string} type @returns {Record<string, string>} the parameters the read sends */
    const configure = (type) => {
        const parameters = {};
        document.dispatchEvent(new CustomEvent('htmx:configRequest', {detail: {elt: document.getElementById('staged-files'), triggeringEvent: new Event(type), parameters}}));
        return parameters;
    };
    const told = (ids) => document.body.dispatchEvent(new CustomEvent('staged-outputs-changed', {bubbles: true, detail: ids === undefined ? {count: 3} : {count: 3, ids}}));
    const answered = () => document.getElementById('staged-files').dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail: {successful: true, elt: document.getElementById('staged-files')}}));

    beforeEach(() => {
        buildPage([row(30, 10, 9), row(20, 10, 9), row(10, 10, 9)]);
        configure('staged-refilter');
        answered();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('names the rows the messages named and the rows the page shows', () => {
        told([40]);
        told([20, 40]);

        expect(configure('staged-outputs-changed')).toEqual({changed: '20,40', shown: '30,20,10'});
        answered();
        told([50]);
        expect(configure('staged-outputs-changed')).toEqual({changed: '50', shown: '30,20,10'});
    });

    it('reads the whole list after a message that named no rows, a filter, or an answer that stood in for a row it lacks', () => {
        told([40]);
        told(undefined);
        expect(configure('staged-outputs-changed')).toEqual({});
        answered();
        told([40]);
        expect(configure('staged-refilter')).toEqual({});
        answered();
        told([40]);
        expect(configure('live-morph-incomplete')).toEqual({});
    });

    it('asks again for the rows of a read that was replaced before its answer came', () => {
        told([40]);
        configure('staged-outputs-changed');
        told([50]);

        expect(configure('staged-outputs-changed')).toEqual({changed: '40,50', shown: '30,20,10'});
    });

    it('reads the whole list when the messages named more rows than the page shows', () => {
        told([40, 41, 42, 43]);

        expect(configure('staged-outputs-changed')).toEqual({});
    });
});
