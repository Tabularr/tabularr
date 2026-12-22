/**
 * The Delete dialog's mode switch and its Confirm Removal gate.
 *
 * The fixture keeps the hooks partials/ctx-dialog-trash.php renders: one fieldset and one
 * set of footer buttons per mode, and the removal, exclusion, callout and confirm boxes in
 * Titles. tests/Unit/Web/Views/TrashDialogViewTest.php pins the same hooks on the server.
 *
 * Mirrors: web/assets/js/app/trash-dialog.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';

import {installActionDelegation} from 'app/actions';
import {applyTrashMode, ROWS_CHANGED_EVENT, TRASH_REREAD_DELAY_MS} from 'app/trash-dialog';

const FIXTURE = `
<form data-trash-dialog>
    <input type="hidden" name="operation_mode" value="files">
    <span data-path-operation-source-name>2 files</span>
    <button type="button" data-operation-mode="files" data-source-label="2 files" class="is-active">Files</button>
    <button type="button" data-operation-mode="folders" data-source-label="1 folder">Folders</button>
    <button type="button" data-operation-mode="titles" data-source-label="1 title">Titles</button>
    <fieldset data-trash-mode="files"><input type="checkbox" name="ask_connections_to_rescan"></fieldset>
    <fieldset data-trash-mode="folders" hidden disabled><input type="checkbox" name="ask_connections_to_rescan"></fieldset>
    <fieldset data-trash-mode="titles" hidden disabled>
        <label><input type="checkbox" name="remove_from_media_manager" data-action-change="trash.removal" data-trash-removal></label>
        <label class="is-disabled"><input type="checkbox" name="add_list_exclusion" data-trash-exclusion data-option-reason="exclusion-reason" aria-describedby="exclusion-reason" disabled></label>
        <small id="exclusion-reason">Check "Remove from Sonarr" first.</small>
        <div data-trash-removal-callout hidden>
            <input type="checkbox" name="confirm_removal" data-action-change="trash.confirm-removal" data-trash-confirm disabled>
        </div>
    </fieldset>
    <input type="checkbox" name="dry_run" data-action-change="trash.dry-run" data-trash-dry-run>
    <button type="submit" class="btn btn--danger" data-trash-mode-for="files" data-label-plain="Trash 2 Files">Trash 2 Files</button>
    <button type="submit" class="btn btn--danger" data-trash-mode-for="folders" data-label-plain="Trash 1 Folder (3 Files)" hidden disabled>Trash 1 Folder (3 Files)</button>
    <button type="submit" class="btn btn--danger" data-trash-mode-for="titles"
            data-trash-titles-submit data-label-plain="Delete Title" data-label-removal="Delete and Remove from Sonarr"
            disabled hidden>Delete Title</button>
</form>`;

/** @returns {HTMLFormElement} */
const form = () => /** @type {HTMLFormElement} */ (document.querySelector('[data-trash-dialog]'));

/** @param {string} selector @returns {HTMLInputElement} */
const box = (selector) => /** @type {HTMLInputElement} */ (form().querySelector(selector));

/** @returns {HTMLButtonElement} */
const titlesSubmit = () => /** @type {HTMLButtonElement} */ (form().querySelector('[data-trash-titles-submit]'));

/** Checks or unchecks a box the way a click does, so the delegated change action runs. */
function setBox(selector, checked) {
    const input = box(selector);
    input.checked = checked;
    input.dispatchEvent(new Event('change', {bubbles: true}));
}

describe('Delete dialog', () => {
    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        document.body.innerHTML = FIXTURE;
    });

    it('shows one mode and turns the others off', () => {
        applyTrashMode(form(), 'titles');

        expect(box('input[name="operation_mode"]').value).toBe('titles');
        expect(form().querySelector('[data-path-operation-source-name]')?.textContent).toBe('1 title');
        const fieldsets = [...form().querySelectorAll('fieldset[data-trash-mode]')];
        expect(fieldsets.map((f) => [f.getAttribute('data-trash-mode'), f.hidden, f.disabled])).toEqual([
            ['files', true, true], ['folders', true, true], ['titles', false, false],
        ]);
        const buttons = [...form().querySelectorAll('button[data-trash-mode-for]')];
        expect(buttons.map((b) => b.hidden)).toEqual([true, true, false]);
        expect(titlesSubmit().disabled).toBe(false);
        expect(titlesSubmit().textContent).toBe('Delete Title');
    });

    it('counts the mode\'s files in the art header, as the mode switch does', () => {
        form().insertAdjacentHTML('beforebegin', '<div class="modal-header modal-art"><p class="modal-art__meta">2007 · '
            + '<span data-trash-mode-for="files">1 file</span><span data-trash-mode-for="folders" hidden>2 files</span><span data-trash-mode-for="titles" hidden>9 files</span></p></div>');
        const shown = () => [...document.querySelectorAll('.modal-art__meta span')].filter((count) => !count.hidden).map((count) => count.textContent);

        applyTrashMode(form(), 'titles');
        expect(shown()).toEqual(['9 files']);

        applyTrashMode(form(), 'files');
        expect(shown()).toEqual(['1 file']);
    });

    it('turns every button into a dry run while Dry Run is checked, and back', () => {
        const buttons = () => [...form().querySelectorAll('button[type="submit"]')].map((button) => [button.textContent, button.className]);
        setBox('[data-trash-dry-run]', true);
        expect(buttons()).toEqual([['Dry Run', 'btn btn--primary'], ['Dry Run', 'btn btn--primary'], ['Delete Title', 'btn btn--primary']]);
        applyTrashMode(form(), 'titles');
        setBox('[data-trash-removal]', true);
        expect(titlesSubmit().textContent).toBe('Dry Run');
        expect(titlesSubmit().disabled).toBe(true);

        setBox('[data-trash-dry-run]', false);
        expect(buttons()).toEqual([['Trash 2 Files', 'btn btn--danger'], ['Trash 1 Folder (3 Files)', 'btn btn--danger'], ['Delete and Remove from Sonarr', 'btn btn--danger']]);
    });

    it('ignores a mode the dialog does not have', () => {
        applyTrashMode(form(), 'everything');

        expect(box('input[name="operation_mode"]').value).toBe('files');
    });

    it('holds the removal behind Confirm Removal', () => {
        applyTrashMode(form(), 'titles');
        setBox('[data-trash-removal]', true);

        expect(form().querySelector('[data-trash-removal-callout]')?.hasAttribute('hidden')).toBe(false);
        expect(box('[data-trash-exclusion]').disabled).toBe(false);
        expect(document.getElementById('exclusion-reason')?.hidden).toBe(true);
        expect(box('[data-trash-exclusion]').hasAttribute('aria-describedby')).toBe(false);
        expect(box('[data-trash-confirm]').disabled).toBe(false);
        expect(titlesSubmit().disabled).toBe(true);
        expect(titlesSubmit().textContent).toBe('Delete and Remove from Sonarr');
        expect(titlesSubmit().classList.contains('btn--danger')).toBe(true);

        setBox('[data-trash-confirm]', true);

        expect(titlesSubmit().disabled).toBe(false);
    });

    it('asks again after the removal is unchecked and checked', () => {
        applyTrashMode(form(), 'titles');
        setBox('[data-trash-removal]', true);
        setBox('[data-trash-exclusion]', true);
        setBox('[data-trash-confirm]', true);
        setBox('[data-trash-removal]', false);

        expect(form().querySelector('[data-trash-removal-callout]')?.hasAttribute('hidden')).toBe(true);
        expect(box('[data-trash-exclusion]').checked).toBe(false);
        expect(box('[data-trash-exclusion]').disabled).toBe(true);
        expect(document.getElementById('exclusion-reason')?.hidden).toBe(false);
        expect(box('[data-trash-exclusion]').getAttribute('aria-describedby')).toBe('exclusion-reason');
        expect(box('[data-trash-confirm]').checked).toBe(false);
        expect(titlesSubmit().disabled).toBe(false);
        expect(titlesSubmit().textContent).toBe('Delete Title');
        expect([titlesSubmit().classList.contains('btn--danger'), titlesSubmit().classList.contains('btn--primary-warning')]).toEqual([true, false]);

        setBox('[data-trash-removal]', true);

        expect(titlesSubmit().disabled).toBe(true);
    });
});

/**
 * The dialog of one folder as the server draws it, with the folder's file count and the files
 * beside them that are not in the library.
 *
 * @param {number} files @param {number} untracked
 */
function folderDialog(files, untracked) {
    return `<div class="modal-backdrop"><div class="modal-content" role="dialog" tabindex="-1">
<div class="modal-header"><h2>Delete</h2></div>
<form class="modal-form" data-trash-dialog hx-post="/partials/ctx-dialog/trash?library_ids=3&amp;q=dune">
<div class="modal-body">
    <input type="hidden" name="folders[]" value="/media/Dune">
    <input type="hidden" name="operation_mode" value="files">
    <button type="button" data-operation-mode="files" class="is-active">Files</button>
    <button type="button" data-operation-mode="folders">Folders</button>
    <fieldset data-trash-mode="files"><input type="hidden" name="files_hash" value="f1">
        <p>Move 0 files to the trash?</p><input type="checkbox" name="unmonitor_in_media_manager" value="1"></fieldset>
    <fieldset data-trash-mode="folders" hidden disabled><input type="hidden" name="folders_hash" value="h${files}">
        <p class="ctx-dialog-question">Move ${files} files in Dune to the trash?</p>
        <details class="ctx-dialog-affected" data-file-listing><summary>1 Folder</summary><p>/media/Dune</p></details>
        <input type="checkbox" name="unmonitor_in_media_manager" value="1">
        <p class="ctx-dialog-note">The folder also holds ${untracked} files that are not in the library. They stay on disk.</p>
    </fieldset>
</div>
<button type="submit" data-trash-mode-for="files">Trash 0 Files</button>
<button type="submit" data-trash-mode-for="folders" hidden disabled>Trash 1 Folder (${files} Files)</button>
</form></div></div>`;
}

describe('Delete dialog under a live update', () => {
    /** @type {import('vitest').Mock} */
    let fetchMock;

    beforeEach(() => {
        vi.useFakeTimers();
        document.body.innerHTML = '<div id="ctx-dialog-anchor">' + folderDialog(3, 2) + '</div>';
        fetchMock = vi.fn(async () => new Response(folderDialog(5, 1), {status: 200, headers: {'Content-Type': 'text/html'}}));
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    /** @returns {Promise<void>} once the re-read has settled */
    async function liveUpdate() {
        document.body.dispatchEvent(new CustomEvent(ROWS_CHANGED_EVENT, {bubbles: true}));
        await vi.advanceTimersByTimeAsync(TRASH_REREAD_DELAY_MS);
        await vi.runAllTimersAsync();
    }

    it('reads the folder coverage again, keeping the mode, the checks, the open list and the focus', async () => {
        applyTrashMode(form(), 'folders');
        const unmonitor = box('fieldset[data-trash-mode="folders"] input[name="unmonitor_in_media_manager"]');
        unmonitor.checked = true;
        /** @type {HTMLDetailsElement} */ (form().querySelector('details')).open = true;
        unmonitor.focus();

        await liveUpdate();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/partials/ctx-dialog/trash/open');
        expect(JSON.parse(init.body)).toMatchObject({folders: ['/media/Dune'], mode: 'folders', library_ids: '3', q: 'dune'});
        const folders = form().querySelector('fieldset[data-trash-mode="folders"]');
        expect(folders?.querySelector('.ctx-dialog-question')?.textContent).toBe('Move 5 files in Dune to the trash?');
        expect(folders?.querySelector('.ctx-dialog-note')?.textContent).toContain('1 files that are not in the library');
        expect(box('input[name="folders_hash"]').value).toBe('h5');
        expect(box('input[name="operation_mode"]').value).toBe('folders');
        expect(/** @type {HTMLElement} */ (folders).hidden).toBe(false);
        expect(form().querySelector('button[data-trash-mode-for="folders"]')?.textContent).toBe('Trash 1 Folder (5 Files)');
        const fresh = box('fieldset[data-trash-mode="folders"] input[name="unmonitor_in_media_manager"]');
        expect(fresh).not.toBe(unmonitor);
        expect(fresh.checked).toBe(true);
        expect(/** @type {HTMLDetailsElement} */ (form().querySelector('details')).open).toBe(true);
        expect(document.activeElement).toBe(fresh);
    });

    it('reads once for a burst of updates, and leaves a dialog that reads the same as it is', async () => {
        fetchMock.mockImplementation(async () => new Response(folderDialog(3, 2), {status: 200}));
        const question = form().querySelector('fieldset[data-trash-mode="folders"] .ctx-dialog-question');

        document.body.dispatchEvent(new CustomEvent(ROWS_CHANGED_EVENT, {bubbles: true}));
        await vi.advanceTimersByTimeAsync(TRASH_REREAD_DELAY_MS / 2);
        await liveUpdate();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(form().querySelector('fieldset[data-trash-mode="folders"] .ctx-dialog-question')).toBe(question);
    });

    it('keeps what it showed when the read fails', async () => {
        fetchMock.mockImplementation(async () => new Response('<p>error</p>', {status: 500}));

        await liveUpdate();

        expect(form().querySelector('fieldset[data-trash-mode="folders"] .ctx-dialog-question')?.textContent).toBe('Move 3 files in Dune to the trash?');
    });

    it('reads nothing when no Delete dialog is open', async () => {
        document.body.innerHTML = '<div id="ctx-dialog-anchor"></div>';

        await liveUpdate();

        expect(fetchMock).not.toHaveBeenCalled();
    });
});
