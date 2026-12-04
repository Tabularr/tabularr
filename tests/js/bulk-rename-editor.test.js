/**
 * Tests for bulk-rename-editor.js: the direct editor on the bulk rename preview, its keys,
 * the anchor, the edit strip and the skipped-edit marks, driven through the dialog module.
 *
 * Mirrors: web/assets/js/app/bulk-rename-editor.js
 * The splice recorder and merging are covered by tests/js/rename-edit-recorder.test.js.
 */

import {readFileSync} from 'node:fs';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {initBulkRenameDialog, readEditList, refreshPreview, switchMode, writeEditList} from 'app/bulk-rename';
import {closeNameEditor, editLabel, openNameEditor, skippedLabel} from 'app/bulk-rename-editor';
import {previewedText} from 'app/bulk-rename-selection-preview';

/** A worked example of a direct edit. */
const BLACK_CLOVER = [
    'Black Clover - 001-002 - Patreon reaction.mkv',
    'Black Clover - 003 - Patreon reaction.mkv',
];

/**
 * Builds a bound bulk rename dialog with one row per name.
 * @param {string[]} names
 * @returns {HTMLElement}
 */
function buildDialog(names) {
    const root = document.createElement('div');
    root.innerHTML = `
        <form id="bulk-rename-form">
            <input type="hidden" name="_csrf" value="tok">
            <input type="hidden" name="mode" id="br-mode" value="edit">
            <input type="hidden" name="template" id="br-template" value="">
            <input type="hidden" name="edits" id="br-edits" value="">
            <script type="application/json" id="br-preset-data">${JSON.stringify({
                presets: [],
                lastMode: 'edit',
                modes: ['current_name', 'name_list', 'template', 'edit'],
                contexts: {},
                subtitleNaming: {extensions: ['srt'], words: ['en'], flags: []},
                fieldGroups: [],
                tokenScopes: {},
            })}</script>
            <input type="checkbox" id="br-select-all" checked>
            <input type="checkbox" id="br-hide-unchanged">
            <input type="search" id="br-file-filter">
            <div id="br-edit-anchor">
                <button type="button" class="segmented-control__item is-active" data-anchor="start">Start</button>
                <button type="button" class="segmented-control__item" data-anchor="end">End</button>
            </div>
            <span id="br-preview-meta"></span>
            <div class="br-list" id="bulk-rename-list"><div class="br-rows"></div></div>
            <div id="br-edit-strip" hidden>
                <div id="br-edit-guide"></div>
                <div id="br-edit-list"></div>
                <div id="br-edit-case" hidden>
                    <button type="button" data-case="upper">UPPERCASE</button>
                    <button type="button" data-case="lower">lowercase</button>
                    <button type="button" data-case="title">Title Case</button>
                </div>
                <button type="button" id="br-edit-undo">Undo</button>
                <button type="button" id="br-edit-redo">Redo</button>
                <button type="button" id="br-edit-clear">Clear</button>
                <label><input type="checkbox" id="br-edit-ext"><span>Edit the whole name</span></label>

            </div>
            <input type="checkbox" id="br-preserve-subtitle-tags" name="preserve_subtitle_tags" value="1" checked>
            <div class="segmented-control" id="br-mode-switch">
                <button type="button" class="segmented-control__item is-active" data-mode="current_name">Rules</button>
                <button type="button" class="segmented-control__item" data-mode="name_list">List</button>
                <button type="button" class="segmented-control__item" data-mode="template">Template</button>
            </div>
            <div id="br-current-name">
                <input id="br-prefix" name="prefix" type="text">
            </div>
            <div id="br-name-list-panel" hidden>
                <textarea id="br-name-list" name="name_list"></textarea>
                <input id="br-keep-original-extension" name="keep_original_extension" type="checkbox" value="1" checked>
                <input id="br-number-conflicts" name="number_conflicts" type="checkbox" value="1">
            </div>
            <div id="br-template-panel" hidden></div>
            <div id="br-status"></div>
            <button id="br-apply" type="submit">Rename</button>
        </form>
    `;
    const rows = root.querySelector('.br-rows');
    names.forEach((name, index) => {
        const row = document.createElement('div');
        row.className = 'br-row';
        row.dataset.fileId = String(index + 1);
        row.dataset.original = name;
        row.dataset.dir = '/d';
        row.innerHTML =
            `<input type="hidden" name="ordered_file_ids[]" value="${index + 1}">` +
            `<input class="br-row-check" type="checkbox" name="file_ids[]" value="${index + 1}" checked>` +
            '<div class="br-gutter"><span class="br-idx"></span><span class="br-mark"></span></div>' +
            '<div class="br-names"><div class="br-old-name"></div><div class="br-new-name"></div></div>';
        rows.appendChild(row);
    });
    document.body.appendChild(root);
    initBulkRenameDialog(root);
    return root;
}

const form = (root) => root.querySelector('#bulk-rename-form');
const rowsOf = (root) => [...root.querySelectorAll('.br-row')];
const newNames = (root) => rowsOf(root).map((row) => row.querySelector('.br-new-name').textContent);
const editorInput = (root) => root.querySelector('.br-name-input');

/**
 * Waits for the repaint a direct edit schedules for the next animation frame. It resolves in a
 * task queued by a later frame callback, so a frame that runs late under load still comes first.
 */
const nextRepaint = () => new Promise((resolve) => requestAnimationFrame(() => setTimeout(resolve, 0)));

/** Sends one `beforeinput` to the open editor, as a keystroke does. */
function input(root, inputType, data = null) {
    const event = new InputEvent('beforeinput', {inputType, data, cancelable: true, bubbles: true});
    editorInput(root).dispatchEvent(event);
    return event;
}

/** Sends one keydown to the open editor. */
function key(root, name, init = {}) {
    const event = new KeyboardEvent('keydown', {key: name, cancelable: true, bubbles: true, ...init});
    editorInput(root).dispatchEvent(event);
    return event;
}

/** Puts the editor caret at a UTF-16 index with nothing selected. */
function caret(root, index) {
    editorInput(root).setSelectionRange(index, index);
}

afterEach(() => {
    document.body.innerHTML = '';
    vi.restoreAllMocks();
});

describe('opening the editor', () => {
    it('swaps a checked new name for one input with the selection a drag made in it', () => {
        const root = buildDialog(BLACK_CLOVER);
        const name = rowsOf(root)[0].querySelector('.br-new-name');
        const range = document.createRange();
        range.setStart(name.firstChild, 0);
        range.setEnd(name.firstChild, 15);

        name.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true, button: 0}));
        document.getSelection().removeAllRanges();
        document.getSelection().addRange(range);
        document.dispatchEvent(new MouseEvent('pointerup', {bubbles: true}));

        const field = editorInput(root);
        expect(root.querySelectorAll('.br-name-input')).toHaveLength(1);
        expect(name.hidden).toBe(true);
        expect(field.value).toBe('Black Clover - 001-002 - Patreon reaction');
        expect(root.querySelector('.br-name-tail').textContent).toBe('.mkv');
        expect(field.value.slice(field.selectionStart, field.selectionEnd)).toBe('Black Clover - ');
        expect(document.activeElement).toBe(field);
        expect(field.name).toBe('');
    });

    it('opens on a checked row only, so an unchecked name stays plain selectable text', () => {
        const root = buildDialog(BLACK_CLOVER);
        rowsOf(root)[1].querySelector('.br-row-check').checked = false;
        refreshPreview(root);

        expect(rowsOf(root)[0].classList.contains('br-row--editable')).toBe(true);
        expect(rowsOf(root)[1].classList.contains('br-row--editable')).toBe(false);
        rowsOf(root)[1].querySelector('.br-new-name').dispatchEvent(new MouseEvent('pointerdown', {bubbles: true, button: 0}));
        document.dispatchEvent(new MouseEvent('pointerup', {bubbles: true}));

        expect(editorInput(root)).toBeNull();
    });

    it('keeps one editor, moving it to the row opened last', () => {
        const root = buildDialog(BLACK_CLOVER);
        openNameEditor(form(root), rowsOf(root)[0], 0, 0);
        openNameEditor(form(root), rowsOf(root)[1], 0, 0);

        expect(root.querySelectorAll('.br-name-input')).toHaveLength(1);
        expect(rowsOf(root)[0].querySelector('.br-new-name').hidden).toBe(false);
        expect(editorInput(root).closest('.br-row')).toBe(rowsOf(root)[1]);
    });
});

describe('recording edits', () => {
    it('reproduces the worked example and applies it to every checked file', async () => {
        const root = buildDialog(BLACK_CLOVER);
        openNameEditor(form(root), rowsOf(root)[0], 0, 15);
        input(root, 'deleteContentBackward');
        caret(root, editorInput(root).value.length);
        key(root, 'ArrowRight');
        for (let index = 0; index < 9; index++) {
            input(root, 'deleteContentBackward');
        }

        expect(editorInput(root).value).toBe('001-002 - Patreon');
        expect(readEditList(root).items).toEqual([
            {anchor: 'start', offset: 0, remove: 15, insert: ''},
            {anchor: 'end', offset: 0, remove: 9, insert: ''},
        ]);
        await nextRepaint();
        expect(newNames(root)[1]).toBe('003 - Patreon.mkv');
        expect(root.querySelector('#br-edit-list').textContent).toBe('1. Remove 15 from start2. Remove 9 from end');
    });

    it('merges a typed word into one edit and rebuilds the input from replay', () => {
        const root = buildDialog(['ab.mkv', 'cd.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 1, 1);
        input(root, 'insertText', 'x');
        input(root, 'insertText', 'y');
        input(root, 'insertText', 'z');

        expect(readEditList(root).items).toEqual([{anchor: 'start', offset: 1, remove: 0, insert: 'xyz'}]);
        expect(editorInput(root).value).toBe('axyzb');
        expect(editorInput(root).selectionStart).toBe(4);
    });

    it('starts a new edit after a caret move or a pause of a second', () => {
        const root = buildDialog(['abcdef.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 6, 6);
        input(root, 'deleteContentBackward');
        caret(root, 2);
        input(root, 'deleteContentBackward');

        expect(readEditList(root).items).toHaveLength(2);

        let now = performance.now() + 10_000;
        vi.spyOn(performance, 'now').mockImplementation(() => now);
        input(root, 'deleteContentBackward');
        now += 1500;
        input(root, 'deleteContentBackward');

        expect(readEditList(root).items).toHaveLength(3);
    });

    it('starts a new edit when merging would change a name the second edit does not fit', () => {
        const root = buildDialog(['abcdefgh.mkv', 'abc.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 0, 0);
        input(root, 'deleteContentForward');
        input(root, 'deleteContentForward');
        input(root, 'deleteContentForward');
        input(root, 'deleteContentForward');

        // Removing 4 at once skips the 3-character name, which removing 3 and then 1 does not.
        expect(readEditList(root).items).toEqual([
            {anchor: 'start', offset: 0, remove: 3, insert: ''},
            {anchor: 'start', offset: 0, remove: 1, insert: ''},
        ]);
    });

    it('records one edit for an IME composition', () => {
        const root = buildDialog(['ab.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 1, 1);
        const field = editorInput(root);
        field.dispatchEvent(new CompositionEvent('compositionstart', {data: ''}));
        field.dispatchEvent(new InputEvent('beforeinput', {inputType: 'insertCompositionText', data: 'に', isComposing: true, cancelable: false, bubbles: true}));
        field.value = 'aにほb';
        field.dispatchEvent(new CompositionEvent('compositionend', {data: 'にほ'}));

        expect(readEditList(root).items).toEqual([{anchor: 'start', offset: 1, remove: 0, insert: 'にほ'}]);
        expect(field.value).toBe('aにほb');
    });

    it('ignores a path character, which a filename cannot hold', () => {
        const root = buildDialog(['ab.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 1, 1);
        const event = input(root, 'insertText', '/');

        expect(event.defaultPrevented).toBe(true);
        expect(readEditList(root).items).toEqual([]);
        expect(editorInput(root).value).toBe('ab');
    });

    it('refuses a paste past the longest insert and keeps the edits before it', () => {
        const root = buildDialog(['ab.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 1, 1);
        input(root, 'insertText', 'x');
        const event = input(root, 'insertFromPaste', 'a'.repeat(256));

        expect(event.defaultPrevented).toBe(true);
        expect(readEditList(root).items).toEqual([{anchor: 'start', offset: 1, remove: 0, insert: 'x'}]);
        expect(editorInput(root).value).toBe('axb');
    });

    it('starts a new edit rather than merging past the longest insert', () => {
        const root = buildDialog(['ab.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 1, 1);
        input(root, 'insertFromPaste', 'a'.repeat(255));
        input(root, 'insertText', 'b');

        expect(readEditList(root).items).toEqual([
            {anchor: 'start', offset: 1, remove: 0, insert: 'a'.repeat(255)},
            {anchor: 'start', offset: 256, remove: 0, insert: 'b'},
        ]);
    });

    it('checks a merge against the lengths the include-extension setting gives', async () => {
        const root = buildDialog(['Film.Name.mkv', 'ab.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 0, 0);
        input(root, 'insertText', 'x');
        input(root, 'insertText', 'y');
        await nextRepaint();
        root.querySelector('#br-edit-ext').click();
        caret(root, 7);
        input(root, 'deleteContentForward');
        input(root, 'deleteContentForward');

        // With the extension editable, `xyab.mkv` loses its last character to the first Delete
        // and does not fit the second, so merging the two would skip both there.
        expect(readEditList(root).items).toEqual([
            {anchor: 'start', offset: 0, remove: 0, insert: 'xy'},
            {anchor: 'start', offset: 7, remove: 1, insert: ''},
            {anchor: 'start', offset: 7, remove: 1, insert: ''},
        ]);
        await nextRepaint();
        expect(newNames(root)[1]).toBe('xyab.mk');
    });

    it('repaints the list once for a burst of keystrokes', async () => {
        const root = buildDialog(['abcdef.mkv', 'ghijkl.mkv']);
        const watched = rowsOf(root)[1].querySelector('.br-new-name');
        let repaints = 0;
        const observer = new MutationObserver((records) => {
            repaints += records.some((record) => record.removedNodes.length > 0) ? 1 : 0;
        });
        observer.observe(watched, {childList: true});
        openNameEditor(form(root), rowsOf(root)[0], 0, 0);
        for (let index = 0; index < 5; index++) {
            input(root, 'deleteContentForward');
        }
        await Promise.resolve();
        observer.takeRecords();

        expect(watched.textContent).toBe('ghijkl.mkv');
        await nextRepaint();
        const records = observer.takeRecords();
        observer.disconnect();
        repaints += records.some((record) => record.removedNodes.length > 0) ? 1 : 0;

        expect(repaints).toBe(1);
        expect(watched.textContent).toBe('l.mkv');
    });
});

describe('keys in the editor', () => {
    it('undoes and redoes the edit list with Ctrl+Z, Ctrl+Y and Ctrl+Shift+Z', () => {
        const root = buildDialog(['abcdef.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 0, 2);
        input(root, 'deleteContentBackward');
        caret(root, 4);
        input(root, 'deleteContentBackward');

        expect(key(root, 'z', {ctrlKey: true}).defaultPrevented).toBe(true);
        expect(readEditList(root).items).toHaveLength(1);
        expect(editorInput(root).value).toBe('cdef');
        key(root, 'z', {ctrlKey: true});
        expect(readEditList(root).items).toHaveLength(0);
        key(root, 'y', {ctrlKey: true});
        expect(readEditList(root).items).toHaveLength(1);
        key(root, 'Z', {ctrlKey: true, shiftKey: true});
        expect(readEditList(root).items).toHaveLength(2);
        expect(editorInput(root).value).toBe('cde');
    });

    it('routes the input history types to the edit list rather than the input', () => {
        const root = buildDialog(['abcdef.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 0, 2);
        input(root, 'deleteContentBackward');

        expect(input(root, 'historyUndo').defaultPrevented).toBe(true);
        expect(readEditList(root).items).toHaveLength(0);
    });

    it('closes on Enter, keeps the edits and never submits the dialog', async () => {
        const root = buildDialog(BLACK_CLOVER);
        const submit = vi.fn((event) => event.preventDefault());
        form(root).addEventListener('submit', submit);
        openNameEditor(form(root), rowsOf(root)[0], 0, 15);
        input(root, 'deleteContentBackward');

        expect(key(root, 'Enter').defaultPrevented).toBe(true);
        expect(editorInput(root)).toBeNull();
        expect(submit).not.toHaveBeenCalled();
        expect(newNames(root)[0]).toBe('001-002 - Patreon reaction.mkv');
        expect(document.activeElement).toBe(rowsOf(root)[0].querySelector('.br-row-check'));
    });

    it('leaves Enter and the arrows to an IME composition', () => {
        const root = buildDialog(['abc.mkv', 'def.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 1, 1);
        const field = editorInput(root);

        expect(key(root, 'Enter', {isComposing: true}).defaultPrevented).toBe(false);
        expect(key(root, 'ArrowDown', {isComposing: true}).defaultPrevented).toBe(false);
        expect(editorInput(root)).toBe(field);
        expect(field.closest('.br-row')).toBe(rowsOf(root)[0]);
    });

    it('closes on the Escape layer and leaves the dialog open', () => {
        const root = buildDialog(BLACK_CLOVER);
        openNameEditor(form(root), rowsOf(root)[0], 0, 15);
        input(root, 'deleteContentBackward');
        key(root, 'Escape');

        expect(editorInput(root)).toBeNull();
        expect(form(root).isConnected).toBe(true);
        expect(readEditList(root).items).toHaveLength(1);
    });

    it('switches the anchor with Right Arrow at the end and Left Arrow at the start', () => {
        const root = buildDialog(['abcdef.mkv']);
        const list = root.querySelector('#bulk-rename-list');
        openNameEditor(form(root), rowsOf(root)[0], 3, 3);
        key(root, 'ArrowRight');
        expect(list.classList.contains('br-list--end')).toBe(false);

        caret(root, 6);
        key(root, 'ArrowRight');
        expect(list.classList.contains('br-list--end')).toBe(true);
        expect(root.querySelector('[data-anchor="end"]').getAttribute('aria-pressed')).toBe('true');
        input(root, 'deleteContentBackward');
        expect(readEditList(root).items[0]).toEqual({anchor: 'end', offset: 0, remove: 1, insert: ''});

        caret(root, 0);
        key(root, 'ArrowLeft');
        expect(list.classList.contains('br-list--end')).toBe(false);
    });

    it('sets the anchor from the anchor control and ends a merge', () => {
        const root = buildDialog(['abcdef.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 6, 6);
        input(root, 'deleteContentBackward');
        root.querySelector('[data-anchor="end"]').click();
        input(root, 'deleteContentBackward');

        expect(readEditList(root).items).toEqual([
            {anchor: 'start', offset: 5, remove: 1, insert: ''},
            {anchor: 'end', offset: 0, remove: 1, insert: ''},
        ]);
    });
});

describe('edit strip', () => {
    it('shows the guide in Edit mode and hides the panel in other modes', () => {
        const root = buildDialog(BLACK_CLOVER);
        expect(root.querySelector('#br-edit-strip').hidden).toBe(false);
        expect(root.querySelector('#br-edit-guide').hidden).toBe(false);
        writeEditList(root, {items: [{anchor: 'start', offset: 0, remove: 15, insert: ''}], includeExtension: false});
        expect(root.querySelector('#br-edit-guide').hidden).toBe(true);
        switchMode(root, 'name_list');
        expect(root.querySelector('#br-edit-strip').hidden).toBe(true);
    });

    it('clears every edit, which Undo restores', () => {
        const root = buildDialog(BLACK_CLOVER);
        openNameEditor(form(root), rowsOf(root)[0], 0, 15);
        input(root, 'deleteContentBackward');
        closeNameEditor(form(root));

        root.querySelector('#br-edit-clear').click();
        expect(readEditList(root).items).toEqual([]);
        expect(root.querySelector('#br-edit-strip').hidden).toBe(false);

        root.querySelector('#br-edit-undo').click();
        expect(readEditList(root).items).toHaveLength(1);
        root.querySelector('#br-edit-redo').click();
        expect(readEditList(root).items).toEqual([]);
    });

    it('labels each kind of edit', () => {
        expect(editLabel({anchor: 'start', offset: 0, remove: 15, insert: ''})).toBe('Remove 15 from start');
        expect(editLabel({anchor: 'end', offset: 4, remove: 3, insert: ''})).toBe('Remove 3 at 4 from end');
        expect(editLabel({anchor: 'end', offset: 4, remove: 0, insert: 'x'})).toBe('Insert "x" at 4 from end');
        expect(editLabel({anchor: 'start', offset: 0, remove: 0, insert: 'x'})).toBe('Insert "x" at start');
        expect(editLabel({anchor: 'start', offset: 2, remove: 5, insert: 'Old'})).toBe('Replace 5 with "Old" at 2 from start');
        expect(editLabel({anchor: 'start', offset: 0, remove: 0, insert: 'x'.repeat(30)})).toBe('Insert "' + 'x'.repeat(24) + '…" at start');
        expect(editLabel({anchor: 'start', offset: 3, remove: 5, insert: '', case: 'upper'})).toBe('Uppercase 5 at 3 from start');
        expect(editLabel({anchor: 'end', offset: 0, remove: 16, insert: '', case: 'title'})).toBe('Title case 16 from end');
        expect(editLabel({anchor: 'end', offset: 2, remove: 1, insert: '', case: 'lower'})).toBe('Lowercase 1 at 2 from end');
    });
});

describe('skipped edits', () => {
    it('marks each row with the numbers of the edits that do not fit its name', () => {
        const root = buildDialog(['abcdefgh.mkv', 'abc.mkv']);
        writeEditList(root, {items: [
            {anchor: 'start', offset: 0, remove: 1, insert: ''},
            {anchor: 'start', offset: 0, remove: 5, insert: ''},
        ], includeExtension: false});

        expect(rowsOf(root)[0].querySelector('.br-edit-skips')?.hidden ?? true).toBe(true);
        expect(rowsOf(root)[1].querySelector('.br-edit-skips').textContent).toBe('Edit 2 skipped');
        expect(newNames(root)).toEqual(['gh.mkv', 'bc.mkv']);

        writeEditList(root, {items: [], includeExtension: false});
        expect(rowsOf(root)[1].querySelector('.br-edit-skips').hidden).toBe(true);
    });

    it('lists several skipped edits in one mark', () => {
        expect(skippedLabel([2])).toBe('Edit 2 skipped');
        expect(skippedLabel([1, 3])).toBe('Edits 1 and 3 skipped');
        expect(skippedLabel([1, 2, 4])).toBe('Edits 1, 2, and 4 skipped');
    });
});

describe('rows off screen', () => {
    it('paints an off-screen row once it renders', () => {
        const root = buildDialog(['abc.mkv', 'def.mkv']);
        const row = rowsOf(root)[1];
        const visibility = (skipped) => {
            const event = new Event('contentvisibilityautostatechange');
            Object.defineProperty(event, 'skipped', {value: skipped});
            row.dispatchEvent(event);
        };
        visibility(true);
        writeEditList(root, {items: [{anchor: 'start', offset: 0, remove: 1, insert: ''}], includeExtension: false});

        expect(newNames(root)).toEqual(['bc.mkv', 'def.mkv']);
        expect(root.querySelector('#br-apply').textContent).toBe('Rename 2');

        visibility(false);
        expect(newNames(root)).toEqual(['bc.mkv', 'ef.mkv']);
    });
});

describe('selection preview', () => {
    beforeEach(() => {
        globalThis.Highlight = class extends Set {};
        globalThis.CSS = {highlights: new Map()};
    });

    afterEach(() => {
        delete globalThis.Highlight;
        delete globalThis.CSS;
    });

    /** Selects a UTF-16 range in the open editor and runs the scheduled preview. */
    async function select(root, start, end) {
        editorInput(root).setSelectionRange(start, end);
        editorInput(root).dispatchEvent(new Event('select'));
        await nextRepaint();
    }

    it('highlights the same splice on every other checked row, counted from the start', async () => {
        const root = buildDialog([...BLACK_CLOVER, 'Black Clover - 004 - Patreon reaction.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 0, 0);
        await select(root, 0, 15);

        expect(previewedText(rowsOf(root)[0])).toBeNull();
        expect(previewedText(rowsOf(root)[1])).toBe('Black Clover - ');
        expect(previewedText(rowsOf(root)[2])).toBe('Black Clover - ');
    });

    it('counts from the end while the anchor is end and leaves the tail alone', async () => {
        const root = buildDialog(BLACK_CLOVER);
        openNameEditor(form(root), rowsOf(root)[0], 0, 0);
        root.querySelector('[data-anchor="end"]').click();
        const value = editorInput(root).value;
        await select(root, value.length - 9, value.length);

        expect(previewedText(rowsOf(root)[1])).toBe(' reaction');
    });

    it('shows nothing on a row the splice does not fit or that is unchecked', async () => {
        const root = buildDialog(['Black Clover - 001.mkv', 'abc.mkv', 'Black Clover - 002.mkv']);
        rowsOf(root)[2].querySelector('.br-row-check').checked = false;
        refreshPreview(root);
        openNameEditor(form(root), rowsOf(root)[0], 0, 0);
        await select(root, 0, 15);

        expect(previewedText(rowsOf(root)[1])).toBeNull();
        expect(previewedText(rowsOf(root)[2])).toBeNull();
    });

    it('clears when the selection collapses and when the editor closes', async () => {
        const root = buildDialog(BLACK_CLOVER);
        openNameEditor(form(root), rowsOf(root)[0], 0, 0);
        await select(root, 0, 5);
        expect(previewedText(rowsOf(root)[1])).toBe('Black');

        await select(root, 3, 3);
        expect(previewedText(rowsOf(root)[1])).toBeNull();

        await select(root, 0, 5);
        closeNameEditor(form(root));
        expect(previewedText(rowsOf(root)[1])).toBeNull();
    });

    it('waits for an off-screen row to paint before highlighting it', async () => {
        // The idle slices would paint the row before the assertion.
        vi.stubGlobal('requestIdleCallback', vi.fn());
        const root = buildDialog(['abcdef.mkv', 'ghijkl.mkv']);
        const row = rowsOf(root)[1];
        const visibility = (skipped) => {
            const event = new Event('contentvisibilityautostatechange');
            Object.defineProperty(event, 'skipped', {value: skipped});
            row.dispatchEvent(event);
        };
        visibility(true);
        writeEditList(root, {items: [{anchor: 'start', offset: 0, remove: 1, insert: ''}], includeExtension: false});
        openNameEditor(form(root), rowsOf(root)[0], 0, 0);
        await select(root, 0, 2);
        expect(previewedText(row)).toBeNull();

        visibility(false);
        expect(previewedText(row)).toBe('hi');
        vi.unstubAllGlobals();
    });
});

describe('row navigation', () => {
    it('moves to the next and previous checked row and keeps the caret distance from the start', () => {
        const root = buildDialog(['abcdef.mkv', 'skip.mkv', 'ghijklmn.mkv']);
        rowsOf(root)[1].querySelector('.br-row-check').checked = false;
        refreshPreview(root);
        openNameEditor(form(root), rowsOf(root)[0], 4, 4);

        expect(key(root, 'ArrowDown').defaultPrevented).toBe(true);
        expect(editorInput(root).closest('.br-row')).toBe(rowsOf(root)[2]);
        expect(editorInput(root).selectionStart).toBe(4);

        key(root, 'ArrowUp');
        expect(editorInput(root).closest('.br-row')).toBe(rowsOf(root)[0]);
        expect(root.querySelectorAll('.br-name-input')).toHaveLength(1);
    });

    it('keeps the caret distance from the end while the anchor is end', () => {
        const root = buildDialog(['abcdef.mkv', 'ghijklmn.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 4, 4);
        root.querySelector('[data-anchor="end"]').click();
        key(root, 'ArrowDown');

        expect(editorInput(root).value).toBe('ghijklmn');
        expect(editorInput(root).selectionStart).toBe(6);
    });

    it('clamps the caret to a shorter name and stays put past the last row', () => {
        const root = buildDialog(['abcdefgh.mkv', 'ab.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 6, 6);
        key(root, 'ArrowDown');
        expect(editorInput(root).selectionStart).toBe(2);

        key(root, 'ArrowDown');
        expect(editorInput(root).closest('.br-row')).toBe(rowsOf(root)[1]);
    });

    it('opens on an off-screen row that has not painted yet', () => {
        const root = buildDialog(['abcdef.mkv', 'ghijkl.mkv']);
        const event = new Event('contentvisibilityautostatechange');
        Object.defineProperty(event, 'skipped', {value: true});
        rowsOf(root)[1].dispatchEvent(event);
        writeEditList(root, {items: [{anchor: 'start', offset: 0, remove: 1, insert: ''}], includeExtension: false});
        openNameEditor(form(root), rowsOf(root)[0], 1, 1);
        key(root, 'ArrowDown');

        expect(editorInput(root).closest('.br-row')).toBe(rowsOf(root)[1]);
        expect(editorInput(root).value).toBe('hijkl');
    });
});

describe('mode isolation', () => {
    it('keeps edits and history across mode changes and only edits in Edit mode', () => {
        const root = buildDialog(BLACK_CLOVER);
        openNameEditor(form(root), rowsOf(root)[0], 0, 15);
        input(root, 'deleteContentBackward');
        switchMode(root, 'current_name');
        expect(editorInput(root)).toBeNull();
        expect(rowsOf(root).every(row => !row.classList.contains('br-row--editable'))).toBe(true);
        expect(newNames(root)).toEqual(BLACK_CLOVER);
        switchMode(root, 'name_list');
        expect(rowsOf(root).every(row => !row.classList.contains('br-row--editable'))).toBe(true);
        switchMode(root, 'template');
        expect(rowsOf(root).every(row => !row.classList.contains('br-row--editable'))).toBe(true);
        switchMode(root, 'edit');
        expect(newNames(root)[0]).toBe('001-002 - Patreon reaction.mkv');
        root.querySelector('#br-edit-undo').click();
        expect(readEditList(root).items).toEqual([]);
        root.querySelector('#br-edit-redo').click();
        expect(readEditList(root).items).toHaveLength(1);
    });

    it('keeps unchanged rows available before the first edit', () => {
        const root = buildDialog(BLACK_CLOVER);
        root.querySelector('#br-hide-unchanged').checked = true;
        refreshPreview(root);
        expect(rowsOf(root).every(row => !row.classList.contains('br-row--hidden'))).toBe(true);
    });
});

describe('include extension', () => {
    it('makes the whole name editable, which Undo restores', async () => {
        const root = buildDialog(['abc.mkv', 'def.srt']);
        openNameEditor(form(root), rowsOf(root)[0], 3, 3);
        root.querySelector('[data-anchor="end"]').click();
        input(root, 'deleteContentBackward');
        await nextRepaint();
        const box = root.querySelector('#br-edit-ext');
        expect(box.disabled).toBe(false);
        expect(box.checked).toBe(false);

        box.click();
        expect(readEditList(root).includeExtension).toBe(true);
        expect(editorInput(root).value).toBe('abc.mk');
        await nextRepaint();
        expect(newNames(root)).toEqual(['abc.mk', 'def.sr']);

        root.querySelector('#br-edit-undo').click();
        expect(readEditList(root).includeExtension).toBe(false);
        expect(box.checked).toBe(false);
    });

    it('keeps the editor open when the box is pressed and closes it when the box takes the focus by keyboard', async () => {
        const root = buildDialog(['abc.mkv', 'def.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 3, 3);
        input(root, 'deleteContentBackward');
        await nextRepaint();
        const box = root.querySelector('#br-edit-ext');

        // A press on the label moves the focus to the box before its click, as Chromium does.
        box.closest('label').dispatchEvent(new MouseEvent('pointerdown', {bubbles: true, cancelable: true, button: 0}));
        box.focus();
        box.click();
        expect(editorInput(root)).not.toBeNull();
        expect(document.activeElement).toBe(editorInput(root));
        expect(editorInput(root).value).toBe('ab.mkv');

        box.focus();
        expect(editorInput(root)).toBeNull();
    });

    it('is off while there are no edits', () => {
        const root = buildDialog(['abc.mkv']);
        writeEditList(root, {items: [{anchor: 'start', offset: 0, remove: 1, insert: ''}], includeExtension: false});
        expect(root.querySelector('#br-edit-ext').disabled).toBe(false);
        root.querySelector('#br-edit-clear').click();
        expect(root.querySelector('#br-edit-ext').disabled).toBe(true);
    });
});

describe('case edits', () => {
    /** Selects a UTF-16 range in the open editor and runs the scheduled selection repaint. */
    async function select(root, start, end) {
        editorInput(root).setSelectionRange(start, end);
        editorInput(root).dispatchEvent(new Event('select'));
        await nextRepaint();
    }

    it('shows the case buttons only while the editor holds a selection', async () => {
        const root = buildDialog(BLACK_CLOVER);
        const strip = root.querySelector('#br-edit-strip');
        const group = root.querySelector('#br-edit-case');
        openNameEditor(form(root), rowsOf(root)[0], 0, 0);
        await nextRepaint();
        expect(strip.hidden).toBe(false);
        expect(group.hidden).toBe(true);

        await select(root, 0, 12);
        expect(strip.hidden).toBe(false);
        expect(group.hidden).toBe(false);

        await select(root, 3, 3);
        expect(strip.hidden).toBe(false);
        expect(group.hidden).toBe(true);

        await select(root, 0, 5);
        closeNameEditor(form(root));
        expect(strip.hidden).toBe(false);
        expect(group.hidden).toBe(true);
    });

    it('records an uppercase edit from a button and applies it to every checked file', async () => {
        const root = buildDialog(BLACK_CLOVER);
        openNameEditor(form(root), rowsOf(root)[0], 0, 12);
        root.querySelector('[data-case="upper"]').click();

        expect(readEditList(root).items).toEqual([{anchor: 'start', offset: 0, remove: 12, insert: '', case: 'upper'}]);
        expect(editorInput(root).value).toBe('BLACK CLOVER - 001-002 - Patreon reaction');
        expect([editorInput(root).selectionStart, editorInput(root).selectionEnd]).toEqual([0, 12]);
        await nextRepaint();
        expect(newNames(root)[1]).toBe('BLACK CLOVER - 003 - Patreon reaction.mkv');
        expect(root.querySelector('#br-edit-list').textContent).toBe('1. Uppercase 12 from start');
    });

    it('records one edit when the same case is applied twice to the same selection', () => {
        const root = buildDialog(BLACK_CLOVER);
        openNameEditor(form(root), rowsOf(root)[0], 0, 12);

        key(root, 'u', {altKey: true});
        key(root, 'u', {altKey: true});
        root.querySelector('[data-case="upper"]').click();

        expect(readEditList(root).items).toEqual([{anchor: 'start', offset: 0, remove: 12, insert: '', case: 'upper'}]);
        key(root, 'z', {ctrlKey: true});
        expect(readEditList(root).items).toEqual([]);
    });

    it('changes the case from the end with Alt+L and Alt+C, and Undo restores each', async () => {
        const root = buildDialog(['Black Clover - 001 - PATREON REACTION.mkv', 'Black Clover - 003 - patreon reaction.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 0, 0);
        root.querySelector('[data-anchor="end"]').click();
        const length = editorInput(root).value.length;
        editorInput(root).setSelectionRange(length - 16, length);

        expect(key(root, 'l', {altKey: true}).defaultPrevented).toBe(true);
        expect(editorInput(root).value).toBe('Black Clover - 001 - patreon reaction');
        expect(key(root, 'c', {altKey: true}).defaultPrevented).toBe(true);
        expect(editorInput(root).value).toBe('Black Clover - 001 - Patreon Reaction');
        expect(readEditList(root).items).toEqual([
            {anchor: 'end', offset: 0, remove: 16, insert: '', case: 'lower'},
            {anchor: 'end', offset: 0, remove: 16, insert: '', case: 'title'},
        ]);
        await nextRepaint();
        expect(newNames(root)[1]).toBe('Black Clover - 003 - Patreon Reaction.mkv');

        key(root, 'z', {ctrlKey: true});
        expect(editorInput(root).value).toBe('Black Clover - 001 - patreon reaction');
        key(root, 'z', {ctrlKey: true});
        expect(readEditList(root).items).toEqual([]);
    });

    it('reads Alt+U from the physical key when the key gives no letter', () => {
        const root = buildDialog(['abc.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 0, 2);

        expect(key(root, 'Dead', {altKey: true, code: 'KeyU'}).defaultPrevented).toBe(true);
        expect(editorInput(root).value).toBe('ABc');
    });

    it('leaves a shortcut alone without a selection or with another modifier', () => {
        const root = buildDialog(['abc.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 1, 1);
        expect(key(root, 'u', {altKey: true}).defaultPrevented).toBe(false);

        editorInput(root).setSelectionRange(0, 2);
        expect(key(root, 'u', {altKey: true, ctrlKey: true}).defaultPrevented).toBe(false);
        expect(key(root, 'u', {altKey: true, shiftKey: true}).defaultPrevented).toBe(false);
        expect(key(root, 't', {altKey: true}).defaultPrevented).toBe(false);
        expect(readEditList(root).items).toEqual([]);
    });

    it('never merges a typed edit into a case edit', () => {
        const root = buildDialog(['abcd.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 2, 4);
        key(root, 'u', {altKey: true});
        caret(root, 4);
        input(root, 'insertText', 'x');

        expect(readEditList(root).items).toEqual([
            {anchor: 'start', offset: 2, remove: 2, insert: '', case: 'upper'},
            {anchor: 'start', offset: 4, remove: 0, insert: 'x'},
        ]);
        expect(editorInput(root).value).toBe('abCDx');
    });

    it('measures a merge after a case edit on the names it gives', () => {
        const root = buildDialog(['abcd.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 0, 1);
        key(root, 'u', {altKey: true});
        caret(root, 2);
        input(root, 'deleteContentForward');
        input(root, 'deleteContentForward');

        // A case edit keeps the length of abcd, so two deletes at the end merge into one.
        expect(readEditList(root).items).toEqual([
            {anchor: 'start', offset: 0, remove: 1, insert: '', case: 'upper'},
            {anchor: 'start', offset: 2, remove: 2, insert: ''},
        ]);
        expect(editorInput(root).value).toBe('Ab');
    });

    it('keeps the new range selected when the case changes its length', () => {
        const root = buildDialog(['straße.mkv']);
        openNameEditor(form(root), rowsOf(root)[0], 0, 6);
        key(root, 'u', {altKey: true});

        expect(editorInput(root).value).toBe('STRASSE');
        expect([editorInput(root).selectionStart, editorInput(root).selectionEnd]).toEqual([0, 7]);
    });
});

describe('edit strip CSS contract', () => {
    it('keeps the strip from sizing the elastic dialog', () => {
        // jsdom lays nothing out, so the declaration stands in for the measurement: in a
        // browser, twelve edit chips widened the dialog by 199 px and moved it 99 px left.
        const css = readFileSync('web/assets/css/app/bulk-rename.css', 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
        const strip = css.split('}').find((block) => /(^|\s)\.br-edit-strip\s*\{/.test(block));

        expect(strip).toMatch(/contain:\s*inline-size/);
    });
});
