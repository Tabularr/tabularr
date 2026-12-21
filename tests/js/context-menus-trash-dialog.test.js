/**
 * The Delete dialog's part in context-menus.js: the GET that opens it, the focus it leaves on
 * the dialog, the busy button in the anchor, and the status line its launch event writes.
 *
 * The payloads below have the shape SelectionTrashController::submit() fires as
 * `ctx:selectionTrashed`, which tests/Unit/Web/Controllers/SelectionTrashControllerTest.php
 * pins. A field renamed on one side changes both.
 *
 * Mirrors: web/assets/js/app/context-menus.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/grid-row-element', () => import('./support/grid-row-copies-fixture.js'));

const {setActionsStatus, toast} = vi.hoisted(() => ({setActionsStatus: vi.fn(), toast: {error: vi.fn(), info: vi.fn(), success: vi.fn(), warning: vi.fn()}}));

vi.mock('app/selection-summary', async (importOriginal) => ({
    ...(await importOriginal()),
    selectionFilterParams: vi.fn(() => new URLSearchParams('filter=active')),
}));
vi.mock('app/toast', async (importOriginal) => ({
    ...(await importOriginal()),
    toast,
}));
vi.mock('app/grid-pending', async (importOriginal) => ({
    ...(await importOriginal()),
    pendRemoval: vi.fn(),
}));
vi.mock('app/task-picker', async (importOriginal) => ({
    ...(await importOriginal()),
    setActionsStatus,
}));

import {openTrashDialog, wireCtxDialogHtmxEvents} from 'app/context-menus';
import {openDryRunDialog} from 'app/dry-run-edit';
import {pendRemoval} from 'app/grid-pending';
import {appState} from 'app/state';
import {dialogAddress} from './support/dialog-request.js';

/** Dispatches a server payload the way htmx does, one event per key. */
function fireServerEvent(payload) {
    for (const [name, detail] of Object.entries(payload)) {
        document.body.dispatchEvent(new CustomEvent(name, {detail}));
    }
}

const lastStatus = () => String(setActionsStatus.mock.calls.at(-1)?.[0] ?? '');

describe('openTrashDialog', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="ctx-dialog-anchor"></div>';
        window.htmx = {ajax: vi.fn(() => Promise.resolve())};
    });

    afterEach(() => {
        delete window.htmx;
        vi.clearAllMocks();
    });

    /** @returns {URL} */
    const requested = () => new URL(String(dialogAddress(vi.mocked(window.htmx.ajax).mock.calls[0])), 'http://app.test');

    it('asks for the dialog with the selection and the table filters', () => {
        openTrashDialog([11, 12], ['/media/Show']);

        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        const [method, path, options] = vi.mocked(window.htmx.ajax).mock.calls[0];
        // The selection is posted, because thousands of rows are too long for an address.
        expect(method).toBe('POST');
        expect(path).toBe('/partials/ctx-dialog/trash/open');
        expect(options).toMatchObject({target: '#ctx-dialog-anchor', swap: 'innerHTML'});
        expect(options.source.getAttribute('hx-ext')).toBe('json-body');
        const url = requested();
        expect(url.pathname).toBe('/partials/ctx-dialog/trash');
        expect(url.searchParams.get('filter')).toBe('active');
        expect(url.searchParams.getAll('files[]')).toEqual(['11', '12']);
        expect(url.searchParams.getAll('folders[]')).toEqual(['/media/Show']);
        expect(url.searchParams.has('mode')).toBe(false);
    });

    it('opens on Titles for a title from the detail panel', () => {
        openTrashDialog([], [], {titleIds: [42], mode: 'titles'});

        const url = requested();
        expect(url.searchParams.getAll('titles[]')).toEqual(['42']);
        expect(url.searchParams.getAll('files[]')).toEqual([]);
        expect(url.searchParams.get('mode')).toBe('titles');
        expect(url.searchParams.has('title_locked')).toBe(false);
    });

    it('asks for a dialog locked to the title for a menu item that says Title', () => {
        openTrashDialog([], [], {titleIds: [42], mode: 'titles', titleLocked: true});

        expect(requested().searchParams.get('title_locked')).toBe('1');
    });

    it('opens on a dry run of Move to Trash with its files and choices for Edit Options', () => {
        openDryRunDialog({job_id: 7, task_key: 'trash', dialog: 'delete', options: {ask_connections_to_rescan: true, unmonitor_in_media_manager: false, dry_run: true},
            targets: [{type: 'file', path: '/media/a.mkv', id: 11}, {type: 'folder', path: '/media/b'}, {type: 'file', path: '/media/c.mkv', id: 12}]});

        const url = requested();
        expect(url.searchParams.getAll('files[]')).toEqual(['11', '12']);
        expect(url.searchParams.get('files_locked')).toBe('1');
        expect(url.searchParams.has('title_locked')).toBe(false);
        expect(url.searchParams.get('edit')).toBe('1');
        expect(url.searchParams.get('ask_connections_to_rescan')).toBe('1');
        expect(url.searchParams.has('unmonitor_in_media_manager')).toBe(false);
    });

    it('opens on Titles for a dry run of Delete Title', () => {
        document.body.insertAdjacentHTML('beforeend', '<script type="application/json" id="task-keys">{"deleteTitle":"del"}</script>');
        openDryRunDialog({job_id: 7, task_key: 'del', dialog: 'delete', options: {remove_from_media_manager: true}, targets: [{type: 'file', path: '/media/a.mkv', id: 11}]});

        const url = requested();
        expect(url.searchParams.get('title_locked')).toBe('1');
        expect(url.searchParams.get('remove_from_media_manager')).toBe('1');
    });

    it('opens nothing for a dry run none of whose files is in the library, and says why', async () => {
        const {toast} = await import('app/toast');
        openDryRunDialog({job_id: 7, task_key: 'trash', dialog: 'delete', options: {}, targets: [],
            notices: [{message: 'None of the files and folders of the dry run could be reached.', type: 'warning'}]});

        expect(window.htmx.ajax).not.toHaveBeenCalled();
        expect(toast.error).toHaveBeenCalledWith('None of the files and folders of the dry run could be reached.');
    });

    it('leaves a dry run of another dialog to that dialog', () => {
        openDryRunDialog({job_id: 7, task_key: 'set-order', dialog: 'set-episode-order', options: {}, targets: [{type: 'file', path: '/media/a.mkv', id: 11}]});

        expect(vi.mocked(window.htmx.ajax).mock.calls.map((call) => call[1])).not.toContain('/partials/ctx-dialog/trash/open');
    });
});

// The listeners live on document.body, which jsdom keeps between tests, so they are wired once.
beforeAll(() => {
    wireCtxDialogHtmxEvents();
});

describe('the Delete dialog in the anchor', () => {
    /** Each mode's buttons as partials/ctx-dialog-trash.php renders them, Titles active. */
    const DIALOG = `
        <div class="modal-backdrop"><div class="modal-content" role="dialog">
            <form data-trash-dialog hx-post="/partials/ctx-dialog/trash">
                <button type="button" data-operation-mode="files">Files</button>
                <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                <button type="submit" data-trash-mode-for="files" hidden disabled>Trash 2 Files</button>
                <button type="submit" data-trash-mode-for="titles" data-trash-titles-submit>Delete Title</button>
            </form>
        </div></div>`;

    beforeEach(() => {
        document.body.innerHTML = `<button id="opener">Row</button><div id="ctx-dialog-anchor">${DIALOG}</div>`;
        document.getElementById('opener').focus();
    });

    const settle = () => document.getElementById('ctx-dialog-anchor').dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));

    // modal-focus.js focusInto() gives an opening dialog the focus, on the dialog itself, so
    // Enter or Space trashes nothing until a person chooses a button.
    const focusDialog = () => {
        const dialog = /** @type {HTMLElement} */ (document.querySelector('[role="dialog"]'));
        dialog.setAttribute('tabindex', '-1');
        dialog.focus();
        return dialog;
    };

    it('keeps the focus on the dialog, never on the button it commits with', () => {
        const dialog = focusDialog();
        settle();

        expect(document.activeElement).toBe(dialog);
    });

    it('keeps the focus on the dialog while every commit waits, rather than on Cancel', () => {
        /** @type {HTMLButtonElement} */ (document.querySelector('[data-trash-titles-submit]')).disabled = true;
        const dialog = focusDialog();
        settle();

        expect(document.activeElement).toBe(dialog);
    });

    it('shows the clicked button busy, not a hidden one of another mode', () => {
        const form = document.querySelector('form');
        const clicked = /** @type {HTMLButtonElement} */ (document.querySelector('[data-trash-titles-submit]'));
        form.dispatchEvent(new CustomEvent('htmx:beforeRequest', {
            bubbles: true,
            detail: {elt: form, requestConfig: {triggeringEvent: {submitter: clicked}}},
        }));

        expect(clicked.getAttribute('aria-busy')).toBe('true');
        expect(clicked.disabled).toBe(true);
        expect(document.querySelector('[data-trash-mode-for="files"]')?.hasAttribute('aria-busy')).toBe(false);
        form.dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail: {elt: form}}));
    });
});

describe('ctx:selectionTrashed status line', () => {
    beforeEach(() => {
        setActionsStatus.mockClear();
        document.body.innerHTML = '';
    });

    it('names the run for files', () => {
        fireServerEvent({'ctx:selectionTrashed': {
            mode: 'files', fileIds: [1, 2], folderPaths: [], fileCount: 2, titleCount: 0, jobId: 7,
        }});

        expect(lastStatus()).toBe('Trashing 2 files (#7)…');
        expect(setActionsStatus.mock.calls.at(-1)?.[1]).toBe('busy');
    });

    /**
     * Files trashes the files the table shows of a folder the filters show part of, so the
     * folder lets go of its check and stays on the table with the files the filters hide.
     */
    it('unchecks a folder Files leaves on the table and removes only the trashed files', () => {
        appState.selectedFolderPaths.add('/media/Show');
        vi.mocked(pendRemoval).mockClear();

        fireServerEvent({'ctx:selectionTrashed': {
            mode: 'files', fileIds: [1], folderPaths: [], selectedFolders: ['/media/Show'], fileCount: 1, titleCount: 0, jobId: 7,
        }});

        expect(appState.selectedFolderPaths.has('/media/Show')).toBe(false);
        expect(pendRemoval).toHaveBeenCalledWith(7, [1], []);
    });

    it('names the titles and their files for a title delete', () => {
        fireServerEvent({'ctx:selectionTrashed': {
            mode: 'titles', fileIds: [1, 2, 3], folderPaths: ['/media/Show'], fileCount: 3, titleCount: 1, jobId: 9,
        }});

        expect(lastStatus()).toBe('Deleting 1 title. Trashing 3 files…');
    });

    it('leaves every row and the selection for a dry run and opens its Task Monitor', () => {
        appState.selectedRowIds = new Set(['1']);
        vi.mocked(pendRemoval).mockClear();
        window.htmx = {ajax: vi.fn(() => Promise.resolve())};

        fireServerEvent({'ctx:selectionTrashed': {mode: 'files', dryRun: true, jobId: 12, fileIds: [], folderPaths: [], selectedFolders: []}});

        expect(pendRemoval).not.toHaveBeenCalled();
        expect(appState.selectedRowIds.has('1')).toBe(true);
        expect(window.htmx.ajax).toHaveBeenCalledWith('GET', '/partials/task-monitor/12', {target: '#task-log-modal-anchor', swap: 'innerHTML'});
        delete window.htmx;
    });

    it('reports a launch that trashed nothing as an error', () => {
        fireServerEvent({'ctx:selectionTrashed': {
            mode: 'files', fileIds: [], folderPaths: [], fileCount: 0, titleCount: 0, jobId: 0,
        }});

        expect(lastStatus()).toBe('Nothing in this selection went to the trash.');
        expect(setActionsStatus.mock.calls.at(-1)?.[1]).toBe('error');
    });
});

describe('an answer in the anchor with no dialog in it', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="ctx-dialog-anchor"></div>';
    });

    afterEach(() => {
        vi.clearAllMocks();
    });

    /** Swaps `html` into the anchor the way htmx does, with the event on the anchor. */
    function swap(html) {
        const anchor = document.getElementById('ctx-dialog-anchor');
        anchor.innerHTML = html;
        anchor.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));
        return anchor;
    }

    // The anchor sits under the page, where a body that does not scroll hides what lands in it.
    it('says a refusal in a toast and leaves the anchor empty', () => {
        const anchor = swap('<div class="inline-status inline-status--error" role="alert"><span class="inline-status__text">'
            + 'No file in this selection is in the library, so Edit Tracks &lt;b&gt; has nothing to edit.</span></div>');

        expect(toast.error).toHaveBeenLastCalledWith('No file in this selection is in the library, so Edit Tracks <b> has nothing to edit.');
        expect(anchor.innerHTML).toBe('');
    });

    // A post from an open dialog can be refused with a status alone, such as "The trash
    // directory cannot go to the trash." The dialog then closes as Cancel closes it.
    it('closes the open dialog it replaces as Cancel does, with focus back where it was opened from', () => {
        const opener = document.createElement('button');
        opener.textContent = 'Delete';
        document.body.append(opener);
        opener.focus();
        swap('<div class="modal-backdrop"><div class="modal-content" role="dialog"><form><button type="submit">Move to Trash</button></form></div></div>');
        document.querySelector('.modal-content button').focus();
        const dismissed = vi.fn();
        document.getElementById('ctx-dialog-anchor').addEventListener('ctx:dialogDismissed', dismissed);

        swap('<div class="inline-status inline-status--error" role="alert"><span class="inline-status__text">The trash directory cannot go to the trash.</span></div>');

        expect(toast.error).toHaveBeenLastCalledWith('The trash directory cannot go to the trash.');
        expect(dismissed).toHaveBeenCalledTimes(1);
        expect(document.activeElement).toBe(opener);
        expect(document.getElementById('ctx-dialog-anchor').innerHTML).toBe('');
    });

    it('leaves a dialog and an empty answer alone', () => {
        const anchor = swap('<div class="modal-backdrop"><div class="modal-content" role="dialog"><div class="inline-status inline-status--error"><span class="inline-status__text">Refused.</span></div></div></div>');
        swap('');

        expect(toast.error).not.toHaveBeenCalled();
        expect(toast.info).not.toHaveBeenCalled();
        expect(anchor.innerHTML).toBe('');
    });
});
