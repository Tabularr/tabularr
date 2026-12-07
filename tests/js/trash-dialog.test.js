/**
 * The Delete dialog's mode switch and its Confirm Removal gate.
 *
 * The fixture keeps the hooks partials/ctx-dialog-trash.php renders: one fieldset and one
 * set of footer buttons per mode, and the removal, exclusion, callout and confirm boxes in
 * Titles. tests/Unit/Web/Views/TrashDialogViewTest.php pins the same hooks on the server.
 *
 * Mirrors: web/assets/js/app/trash-dialog.js
 */

import {beforeAll, beforeEach, describe, expect, it} from 'vitest';

import {installActionDelegation} from 'app/actions';
import {applyTrashMode} from 'app/trash-dialog';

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
    <button type="submit" name="scope" value="all" data-trash-mode-for="files">Move to Trash</button>
    <button type="submit" name="scope" value="all" data-trash-mode-for="folders" hidden disabled>Move to Trash</button>
    <button type="submit" name="scope" value="all" class="btn btn--danger" data-trash-mode-for="titles"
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
