/**
 * The Staged files page's own logic: the size text, the filters that write the content's
 * hidden inputs and ask the server for the page again, and the selection of the page's rows.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {confirmAsk} from 'app/confirm';
import {installStagedFiles, SEARCH_DELAY_MS, sizeChange, stagedFilesState} from 'app/staged-files';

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

describe('the Staged files page', () => {
    beforeAll(() => installActionDelegation());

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
});
