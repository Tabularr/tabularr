/**
 * The direct editor of the bulk rename preview, which edits one new filename in place and
 * applies the same positional edit to every checked file.
 *
 * A drag or a click on a checked row's new name swaps the name for one input holding the
 * same selection. Each change becomes a splice in the dialog's edit list, and the input is
 * rebuilt from replay so it always shows what the worker produces. The dialog module owns
 * the edit list field and the preview, and reaches this module through `EditorHost`.
 *
 * @typedef {Object} EditorHost
 * @property {() => import("app/rename-edits").RenameEditList} readList
 * @property {(list: import("app/rename-edits").RenameEditList) => void} writeList Stores the
 *     list and schedules one repaint.
 * @property {() => void} flush Runs a scheduled repaint now.
 * @property {(row: HTMLElement) => string|null} rowBase The name the active mode gives a
 *     checked row before the edits, or null when the edits do not apply to it.
 * @property {() => string[]} checkedBases That name for every row the edits apply to.
 * @property {() => import("app/rename-edits").SubtitleVocabulary} vocabulary
 * @property {() => import("app/rename-rules").CaseVocabulary|undefined} caseVocabulary The
 *     words title case reads, from the dialog's data.
 * @property {() => boolean} preserve Whether subtitle tags stay outside the editable part.
 * @property {(row: HTMLElement) => boolean} isPainted Whether a row's new name shows the last
 *     repaint, which an off-screen row does only once it renders.
 */

import {spliceEdit, splitEditable, serializeEditList, MAX_EDITS, MAX_INSERT_LENGTH} from "app/rename-edits";
import {
    MERGE_PAUSE_MS,
    createEditHistory,
    isNoOp,
    mergeEdits,
    mergeKeepsReplay,
    recordSplice,
    redoList,
    rememberList,
    undoList,
} from "app/rename-edit-recorder";
import {pushLayer} from "app/escape-layers";
import {joinedList} from "app/list-words";
import {badgeClass, badgeHtml} from "app/badge";
import {clearSelectionPreview, previewRow, selectionSplice} from "app/bulk-rename-selection-preview";

/** The longest insert a chip shows before it shortens the text. */
const CHIP_INSERT_LENGTH = 24;

/** The longest gap between the two presses of a double-click that opened the editor, in milliseconds. */
const DOUBLE_CLICK_MS = 500;

/** The chip verb of each case a case edit changes its range to. */
const CASE_LABELS = {upper: "Uppercase", lower: "Lowercase", title: "Title case"};

/**
 * The case each Alt shortcut changes the editor's selection to. Chromium and Firefox reserve
 * no Alt shortcut on these letters, and Firefox's Tools menu takes Alt+T.
 * @type {Record<string, "upper"|"lower"|"title">}
 */
const CASE_SHORTCUTS = {u: "upper", l: "lower", c: "title"};

/**
 * @typedef {Object} OpenEditor
 * @property {HTMLElement} row
 * @property {HTMLElement} nameEl
 * @property {HTMLElement} wrapper
 * @property {HTMLInputElement} input
 * @property {HTMLElement} tail
 * @property {string} base
 * @property {import("app/escape-layers").EscapeLayer|null} layer
 * @property {{start: number, end: number}|null} expected The selection the last edit left.
 * @property {number} lastEditAt
 * @property {boolean} mergeOpen
 * @property {{value: string, start: number, end: number}|null} composition
 * @property {{x: number, y: number, at: number}|null} opener The press that opened the editor.
 * @property {boolean} closing
 * @property {() => void} unbind Removes the listeners the editor added outside its input.
 */

/**
 * @typedef {Object} EditorState
 * @property {HTMLElement} root
 * @property {EditorHost} host
 * @property {"start"|"end"} anchor
 * @property {import("app/rename-edit-recorder").EditHistory} history
 * @property {OpenEditor|null} editor
 * @property {HTMLElement|null} dragOrigin
 * @property {{bases: string[], includeExtension: boolean, preserve: boolean, lengths: number[]}|null} lengths
 * @property {boolean} previewPending Whether a selection preview waits for the next frame.
 * @property {boolean} pressingExtension Whether a press on the include-extension box is under
 *     way, which moves the focus to the box for its click and hands it back to the editor.
 */

/** @type {WeakMap<HTMLElement, EditorState>} */
const stateByRoot = new WeakMap();

/**
 * The editable part of a base name after the list replays, and the tail the edits leave alone.
 * @param {string} base
 * @param {import("app/rename-edits").RenameEditList} list
 * @param {EditorHost} host
 * @returns {{editable: string, tail: string}}
 */
function replayEditable(base, list, host) {
    const [initial, tail] = splitEditable(base, list.includeExtension, host.vocabulary(), host.preserve());
    const caseVocabulary = host.caseVocabulary();
    const editable = list.items.reduce((text, edit) => spliceEdit(text, edit, caseVocabulary) ?? text, initial);
    return {editable, tail};
}

/**
 * The UTF-16 index of a code point offset in a value.
 * @param {string} value
 * @param {number} offset
 * @returns {number}
 */
function utf16Index(value, offset) {
    return Array.from(value).slice(0, offset).join("").length;
}

/**
 * The editable length of every checked name, reused while the names and the split that
 * decides the editable part stay the same.
 * @param {EditorState} state
 * @param {boolean} includeExtension
 * @returns {number[]}
 */
function checkedLengths(state, includeExtension) {
    const bases = state.host.checkedBases();
    const preserve = state.host.preserve();
    const cached = state.lengths;
    if (cached && cached.includeExtension === includeExtension && cached.preserve === preserve
        && cached.bases.length === bases.length && cached.bases.every((base, index) => base === bases[index])) {
        return cached.lengths;
    }
    const vocabulary = state.host.vocabulary();
    const lengths = bases.map((base) => Array.from(splitEditable(base, includeExtension, vocabulary, preserve)[0]).length);
    state.lengths = {bases, includeExtension, preserve, lengths};
    return lengths;
}

/**
 * The editable length of every checked name after some edits, and the edits a length-only
 * replay still has to run. A case edit can change a length, as `ß` becomes `SS`, so edits that
 * hold one replay on the names themselves.
 * @param {EditorState} state
 * @param {import("app/rename-edits").RenameEditList} list
 * @param {import("app/rename-edits").RenameEdit[]} earlier
 * @returns {{lengths: number[], earlier: import("app/rename-edits").RenameEdit[]}}
 */
function lengthsBefore(state, list, earlier) {
    if (!earlier.some((edit) => edit.case !== undefined)) {
        return {lengths: checkedLengths(state, list.includeExtension), earlier};
    }
    const vocabulary = state.host.vocabulary();
    const preserve = state.host.preserve();
    const caseVocabulary = state.host.caseVocabulary();
    const lengths = state.host.checkedBases().map((base) => {
        const initial = splitEditable(base, list.includeExtension, vocabulary, preserve)[0];
        return Array.from(earlier.reduce((text, edit) => spliceEdit(text, edit, caseVocabulary) ?? text, initial)).length;
    });
    return {lengths, earlier: []};
}

/**
 * The text of the chip for one edit.
 * @param {import("app/rename-edits").RenameEdit} edit
 * @param {number} [insertLength] The longest insert shown before the text is shortened.
 * @returns {string}
 */
function editLabel(edit, insertLength = CHIP_INSERT_LENGTH) {
    const chars = Array.from(edit.insert);
    const quoted = '"' + (chars.length > insertLength ? chars.slice(0, insertLength).join("") + "…" : edit.insert) + '"';
    const at = edit.offset === 0 ? "at " + edit.anchor : "at " + edit.offset + " from " + edit.anchor;
    if (edit.case !== undefined) {
        return CASE_LABELS[edit.case] + " " + edit.remove + (edit.offset === 0 ? " from " + edit.anchor : " " + at);
    }
    if (edit.insert === "") {
        return "Remove " + edit.remove + (edit.offset === 0 ? " from " + edit.anchor : " " + at);
    }
    if (edit.remove === 0) {
        return "Insert " + quoted + " " + at;
    }
    return "Replace " + edit.remove + " with " + quoted + " " + at;
}

/**
 * The mark a row carries for the edits that do not fit its name.
 * @param {number[]} numbers
 * @returns {string}
 */
function skippedLabel(numbers) {
    if (numbers.length === 1) {
        return "Edit " + numbers[0] + " skipped";
    }
    return "Edits " + joinedList(numbers) + " skipped";
}

/**
 * Shows or clears a row's mark for the edits that do not fit its name.
 * @param {HTMLElement} row
 * @param {number[]} skipped
 */
function markSkippedEdits(row, skipped) {
    let mark = /** @type {HTMLElement|null} */ (row.querySelector(".br-edit-skips"));
    if (skipped.length === 0) {
        if (mark) {
            mark.hidden = true;
        }
        return;
    }
    if (!mark) {
        mark = document.createElement("span");
        mark.className = badgeClass({tone: "warning", small: true, extra: "br-edit-skips"});
        mark.dataset.tooltip = "An edit that does not fit this name is left out for this file.";
        row.appendChild(mark);
    }
    mark.hidden = false;
    mark.textContent = skippedLabel(skipped);
}

/**
 * Repaints the Edit panel and the Undo and Redo state for the current list and mode.
 * @param {HTMLElement} root
 * @param {import("app/rename-edits").RenameEditList} list
 * @param {string} mode
 */
function syncEditPanel(root, list, mode) {
    const panel = /** @type {HTMLElement|null} */ (root.querySelector("#br-edit-strip"));
    if (!panel) {
        return;
    }
    const state = stateByRoot.get(root);
    const history = state?.history;
    const canUndo = (history?.undo.length ?? 0) > 0;
    const canRedo = (history?.redo.length ?? 0) > 0;
    const selecting = state !== undefined && selectedSplice(state) !== null;
    panel.hidden = mode !== "edit";
    root.querySelector("#bulk-rename-list")?.classList.toggle("br-list--end", mode === "edit" && state?.anchor === "end");
    const caseGroup = /** @type {HTMLElement|null} */ (root.querySelector("#br-edit-case"));
    if (caseGroup) {
        caseGroup.hidden = !selecting;
    }
    const guide = /** @type {HTMLElement|null} */ (root.querySelector("#br-edit-guide"));
    if (guide) {
        guide.hidden = list.items.length > 0;
    }
    const chips = root.querySelector("#br-edit-list");
    if (chips) {
        chips.innerHTML = list.items.map((edit, index) => badgeHtml((index + 1) + ". " + editLabel(edit), {
            mono: true,
            attributes: {role: "listitem", title: editLabel(edit, Infinity)},
        })).join("");
    }
    const undo = /** @type {HTMLButtonElement|null} */ (root.querySelector("#br-edit-undo"));
    const redo = /** @type {HTMLButtonElement|null} */ (root.querySelector("#br-edit-redo"));
    const clear = /** @type {HTMLButtonElement|null} */ (root.querySelector("#br-edit-clear"));
    if (undo) {
        undo.disabled = !canUndo;
    }
    if (redo) {
        redo.disabled = !canRedo;
    }
    if (clear) {
        clear.disabled = list.items.length === 0;
    }
    const extension = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-edit-ext"));
    if (extension) {
        extension.checked = list.includeExtension;
        extension.disabled = list.items.length === 0;
    }
}

/**
 * Repaints the panel when the case buttons no longer match whether the editor holds a
 * selection, so they show while it does.
 * @param {HTMLElement} root
 */
function syncCaseButtons(root) {
    const state = stateByRoot.get(root);
    const group = /** @type {HTMLElement|null} */ (root.querySelector("#br-edit-case"));
    if (state && group && group.hidden === (selectedSplice(state) !== null)) {
        syncEditPanel(root, state.host.readList(), modeOf(root));
    }
}

/**
 * Shows the anchor on the anchor control and on the list's alignment.
 * @param {HTMLElement} root
 * @param {"start"|"end"} anchor
 */
function paintAnchor(root, anchor) {
    root.querySelectorAll("#br-edit-anchor .segmented-control__item").forEach((button) => {
        const on = /** @type {HTMLElement} */ (button).dataset.anchor === anchor;
        button.classList.toggle("is-active", on);
        button.setAttribute("aria-pressed", on ? "true" : "false");
    });
    root.querySelector("#bulk-rename-list")?.classList.toggle("br-list--end", anchor === "end");
}

/**
 * Sets the end of the name new edits count from, which ends a merge.
 * @param {HTMLElement} root
 * @param {"start"|"end"} anchor
 */
function setEditAnchor(root, anchor) {
    const state = stateByRoot.get(root);
    if (!state) {
        return;
    }
    state.anchor = anchor;
    if (state.editor) {
        state.editor.mergeOpen = false;
    }
    paintAnchor(root, anchor);
    scheduleSelectionPreview(root);
}

/**
 * Writes the replayed name into the open editor and puts the caret at a code point offset.
 * @param {EditorState} state
 * @param {number} caretFromStart
 * @param {number} [selectionLength]
 */
function rebuildEditor(state, caretFromStart, selectionLength = 0) {
    const editor = state.editor;
    if (!editor) {
        return;
    }
    const {editable, tail} = replayEditable(editor.base, state.host.readList(), state.host);
    const length = Array.from(editable).length;
    const start = Math.max(0, Math.min(caretFromStart, length));
    const end = Math.max(start, Math.min(start + selectionLength, length));
    editor.input.value = editable;
    editor.tail.textContent = tail;
    const startIndex = utf16Index(editable, start);
    const endIndex = utf16Index(editable, end);
    editor.input.setSelectionRange(startIndex, endIndex);
    editor.expected = {start: startIndex, end: endIndex};
    scheduleSelectionPreview(state.root);
}

/**
 * The splice the open editor's selection describes, counted from the active anchor, or null
 * when nothing is selected.
 * @param {EditorState} state
 * @returns {import("app/bulk-rename-selection-preview").PreviewSplice|null}
 */
function selectedSplice(state) {
    const input = state.editor?.input;
    if (!input || input.selectionStart === null || input.selectionEnd === null) {
        return null;
    }
    const value = input.value;
    const start = Array.from(value.slice(0, input.selectionStart)).length;
    const end = Array.from(value.slice(0, input.selectionEnd)).length;
    return selectionSplice(start, end, Array.from(value).length, state.anchor);
}

/**
 * Shows a splice on one row the edits apply to, when the row's new name is the replayed
 * editable part followed by its tail. A List row renumbered for a conflict shows nothing.
 * @param {EditorState} state
 * @param {HTMLElement} row
 * @param {import("app/rename-edits").RenameEditList} list
 * @param {import("app/bulk-rename-selection-preview").PreviewSplice} splice
 */
function previewOnRow(state, row, list, splice) {
    const nameEl = row.querySelector(".br-new-name");
    const base = state.host.rowBase(row);
    if (!nameEl || base === null) {
        return;
    }
    const {editable, tail} = replayEditable(base, list, state.host);
    const shown = nameEl.textContent === editable + tail;
    previewRow(row, nameEl, shown ? Array.from(editable).length : null, splice);
}

/**
 * Whether a row takes the selection preview: a painted row the edits apply to, which the
 * filter and Hide Unchanged leave in the list, other than the one the editor is open on.
 * @param {EditorState} state
 * @param {HTMLElement} row
 * @returns {boolean}
 */
function takesPreview(state, row) {
    return row !== state.editor?.row && !row.hidden && row.classList.contains("br-row--editable")
        && !row.classList.contains("br-row--hidden") && state.host.isPainted(row);
}

/**
 * Highlights the open editor's selection on every other row the edits apply to.
 * @param {HTMLElement} root
 */
function refreshSelectionPreview(root) {
    const state = stateByRoot.get(root);
    if (!state) {
        return;
    }
    state.previewPending = false;
    clearSelectionPreview(root);
    syncCaseButtons(root);
    const splice = selectedSplice(state);
    if (!splice) {
        return;
    }
    const list = state.host.readList();
    root.querySelectorAll(".br-row--editable").forEach((element) => {
        const row = /** @type {HTMLElement} */ (element);
        if (takesPreview(state, row)) {
            previewOnRow(state, row, list, splice);
        }
    });
}

/**
 * Highlights the open editor's selection on one row the list painted late.
 * @param {HTMLElement} root
 * @param {HTMLElement} row
 */
function previewPaintedRow(root, row) {
    const state = stateByRoot.get(root);
    const splice = state ? selectedSplice(state) : null;
    if (state && splice && takesPreview(state, row)) {
        previewOnRow(state, row, state.host.readList(), splice);
    }
}

/**
 * Runs the selection preview once in the next animation frame, however often the selection
 * moves before it.
 * @param {HTMLElement} root
 */
function scheduleSelectionPreview(root) {
    const state = stateByRoot.get(root);
    if (!state || state.previewPending) {
        return;
    }
    state.previewPending = true;
    const run = () => {
        if (state.previewPending) {
            refreshSelectionPreview(root);
        }
    };
    if (typeof requestAnimationFrame === "function") {
        requestAnimationFrame(run);
    } else {
        setTimeout(run, 0);
    }
}

/**
 * The caret of the open editor as a distance from the active anchor, in code points.
 * @param {EditorState} state
 * @returns {number}
 */
function caretFromAnchor(state) {
    const input = /** @type {OpenEditor} */ (state.editor).input;
    const value = input.value;
    const caret = Array.from(value.slice(0, input.selectionEnd ?? value.length)).length;
    return state.anchor === "start" ? caret : Array.from(value).length - caret;
}

/**
 * Restores a list from the history and keeps the caret at its distance from the anchor.
 * @param {HTMLElement} root
 * @param {"undo"|"redo"} direction
 */
function stepHistory(root, direction) {
    const state = stateByRoot.get(root);
    if (!state) {
        return;
    }
    const current = state.host.readList();
    const restored = direction === "undo" ? undoList(state.history, current) : redoList(state.history, current);
    if (!restored) {
        return;
    }
    const distance = state.editor ? caretFromAnchor(state) : 0;
    state.host.writeList(restored);
    if (state.editor) {
        state.editor.mergeOpen = false;
        const {editable} = replayEditable(state.editor.base, restored, state.host);
        const length = Array.from(editable).length;
        rebuildEditor(state, state.anchor === "start" ? distance : length - distance);
    }
    syncEditPanel(root, restored, modeOf(root));
}

/**
 * Removes every edit, which Undo restores.
 * @param {HTMLElement} root
 */
function clearEdits(root) {
    const state = stateByRoot.get(root);
    if (!state) {
        return;
    }
    const current = state.host.readList();
    if (current.items.length === 0) {
        return;
    }
    rememberList(state.history, current);
    const cleared = {...current, items: []};
    state.host.writeList(cleared);
    if (state.editor) {
        state.editor.mergeOpen = false;
        rebuildEditor(state, caretFromAnchor(state));
    }
    syncEditPanel(root, cleared, modeOf(root));
}

/**
 * Replaces the edit list with one from elsewhere, such as a preset, which Undo restores.
 * @param {HTMLElement} root
 * @param {import("app/rename-edits").RenameEditList} list
 */
function replaceEditList(root, list) {
    const state = stateByRoot.get(root);
    if (!state) {
        return;
    }
    const current = state.host.readList();
    if (serializeEditList(current) !== serializeEditList(list)) {
        rememberList(state.history, current);
    }
    state.host.writeList(list);
    if (state.editor) {
        state.editor.mergeOpen = false;
        rebuildEditor(state, caretFromAnchor(state));
    }
    syncEditPanel(root, list, modeOf(root));
}

/**
 * Makes the whole name editable or leaves the extension out, which Undo restores.
 * @param {HTMLElement} root
 * @param {boolean} includeExtension
 */
function setIncludeExtension(root, includeExtension) {
    const state = stateByRoot.get(root);
    if (!state) {
        return;
    }
    const current = state.host.readList();
    if (current.includeExtension === includeExtension) {
        return;
    }
    const distance = state.editor ? caretFromAnchor(state) : 0;
    rememberList(state.history, current);
    const next = {...current, includeExtension};
    state.host.writeList(next);
    if (state.editor) {
        state.editor.mergeOpen = false;
        const length = Array.from(replayEditable(state.editor.base, next, state.host).editable).length;
        rebuildEditor(state, state.anchor === "start" ? distance : length - distance);
    }
    syncEditPanel(root, next, modeOf(root));
}

/**
 * Moves the editor to the previous or next row the edits apply to, with the caret at the
 * same distance from the active anchor.
 * @param {HTMLElement} root
 * @param {-1|1} step
 */
function moveEditorRow(root, step) {
    const state = stateByRoot.get(root);
    const editor = state?.editor;
    if (!state || !editor) {
        return;
    }
    const rows = /** @type {HTMLElement[]} */ ([...root.querySelectorAll(".br-row--editable")])
        .filter((row) => row === editor.row || (!row.hidden && !row.classList.contains("br-row--hidden")));
    const target = rows[rows.indexOf(editor.row) + step];
    const base = target ? state.host.rowBase(target) : null;
    if (!target || base === null) {
        return;
    }
    const distance = caretFromAnchor(state);
    const {editable} = replayEditable(base, state.host.readList(), state.host);
    const length = Array.from(editable).length;
    const caret = utf16Index(editable, state.anchor === "start" ? Math.min(distance, length) : Math.max(0, length - distance));
    if (typeof target.scrollIntoView === "function") {
        target.scrollIntoView({block: "nearest"});
    }
    openNameEditor(root, target, caret, caret);
}

/**
 * The active rename mode.
 * @param {HTMLElement} root
 * @returns {string}
 */
function modeOf(root) {
    return /** @type {HTMLInputElement|null} */ (root.querySelector("#br-mode"))?.value || "current_name";
}

/**
 * Records one splice from the open editor, merging it into the edit before it when the
 * merged replay is identical, and rebuilds the input from replay.
 * @param {HTMLElement} root
 * @param {string} value The editable text the splice was made on.
 * @param {number} selectionStart
 * @param {number} selectionEnd
 * @param {string} inputType
 * @param {string} text
 */
function commitSplice(root, value, selectionStart, selectionEnd, inputType, text) {
    const state = stateByRoot.get(root);
    const editor = state?.editor;
    if (!state || !editor) {
        return;
    }
    const recorded = recordSplice(value, selectionStart, selectionEnd, inputType, text, state.anchor);
    if (!recorded) {
        rebuildEditor(state, Array.from(value.slice(0, selectionStart)).length, Array.from(value.slice(selectionStart, selectionEnd)).length);
        return;
    }
    const now = performance.now();
    const list = state.host.readList();
    const items = [...list.items];
    const previous = items.at(-1);
    const caretKept = editor.expected !== null && editor.expected.start === selectionStart && editor.expected.end === selectionEnd;
    const merged = previous && editor.mergeOpen && caretKept && now - editor.lastEditAt < MERGE_PAUSE_MS
        ? mergeEdits(previous, recorded.edit)
        : null;
    const before = merged ? lengthsBefore(state, list, items.slice(0, -1)) : null;
    if (merged && previous && before && Array.from(merged.insert).length <= MAX_INSERT_LENGTH && mergeKeepsReplay(before.lengths, before.earlier, previous, recorded.edit)) {
        if (isNoOp(merged)) {
            items.pop();
        } else {
            items[items.length - 1] = merged;
        }
    } else {
        if (items.length >= MAX_EDITS) {
            rebuildEditor(state, Array.from(value.slice(0, selectionStart)).length);
            return;
        }
        rememberList(state.history, list);
        items.push(recorded.edit);
    }
    const next = {...list, items};
    state.host.writeList(next);
    editor.lastEditAt = now;
    editor.mergeOpen = true;
    rebuildEditor(state, recorded.caret);
}

/**
 * Records a case edit over the open editor's selection, which keeps the range selected in its
 * new case so another case can follow.
 * @param {HTMLElement} root
 * @param {"upper"|"lower"|"title"} editCase
 */
function changeSelectionCase(root, editCase) {
    const state = stateByRoot.get(root);
    const editor = state?.editor;
    const splice = state ? selectedSplice(state) : null;
    if (!state || !editor || !splice) {
        return;
    }
    const list = state.host.readList();
    const edit = {anchor: splice.anchor, offset: splice.offset, remove: splice.remove, insert: "", case: editCase};
    const last = list.items.at(-1);
    // The same case on the same span again changes no file, so it records no second edit.
    const repeats = last !== undefined && last.case === edit.case && last.anchor === edit.anchor
        && last.offset === edit.offset && last.remove === edit.remove && last.insert === "";
    if (repeats || list.items.length >= MAX_EDITS) {
        return;
    }
    const value = editor.input.value;
    const start = Array.from(value.slice(0, Math.min(editor.input.selectionStart ?? 0, editor.input.selectionEnd ?? 0))).length;
    rememberList(state.history, list);
    const next = {...list, items: [...list.items, edit]};
    state.host.writeList(next);
    editor.lastEditAt = performance.now();
    editor.mergeOpen = false;
    const length = Array.from(replayEditable(editor.base, next, state.host).editable).length;
    rebuildEditor(state, start, splice.remove + length - Array.from(value).length);
    syncEditPanel(root, next, modeOf(root));
}

/**
 * The case an Alt shortcut changes the selection to, or null for any other key. A key that
 * gives no letter, as Option does on a Mac, is read from its physical key.
 * @param {KeyboardEvent} event
 * @returns {"upper"|"lower"|"title"|null}
 */
function caseShortcut(event) {
    if (!event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
        return null;
    }
    const letter = /^[a-z]$/i.test(event.key) ? event.key.toLowerCase() : event.code.replace(/^Key/, "").toLowerCase();
    return CASE_SHORTCUTS[letter] ?? null;
}

/**
 * The text a `beforeinput` event inserts.
 * @param {InputEvent} event
 * @returns {string}
 */
function insertedText(event) {
    if (typeof event.data === "string") {
        return event.data;
    }
    return event.dataTransfer?.getData("text/plain") ?? "";
}

/**
 * The range of the word around a UTF-16 index, for a double-click on the open editor.
 * @param {string} value
 * @param {number} index
 * @returns {[number, number]}
 */
function wordAround(value, index) {
    const word = /[\p{L}\p{N}_]/u;
    let start = index;
    let end = index;
    while (start > 0 && word.test(value[start - 1])) {
        start--;
    }
    while (end < value.length && word.test(value[end])) {
        end++;
    }
    return [start, end];
}

/**
 * Wires the keys, the input events and the closing of one open editor.
 * @param {HTMLElement} root
 * @param {EditorState} state
 * @param {OpenEditor} editor
 */
function bindEditor(root, state, editor) {
    const {input} = editor;
    input.addEventListener("beforeinput", (event) => {
        const inputEvent = /** @type {InputEvent} */ (event);
        if (inputEvent.isComposing || inputEvent.inputType.includes("Composition")) {
            return;
        }
        event.preventDefault();
        if (inputEvent.inputType === "historyUndo" || inputEvent.inputType === "historyRedo") {
            stepHistory(root, inputEvent.inputType === "historyUndo" ? "undo" : "redo");
            return;
        }
        commitSplice(root, input.value, input.selectionStart ?? 0, input.selectionEnd ?? 0, inputEvent.inputType, insertedText(inputEvent));
    });
    input.addEventListener("compositionstart", () => {
        editor.composition = {value: input.value, start: input.selectionStart ?? 0, end: input.selectionEnd ?? 0};
    });
    input.addEventListener("compositionend", (event) => {
        const composition = editor.composition;
        editor.composition = null;
        if (!composition) {
            return;
        }
        const data = /** @type {CompositionEvent} */ (event).data || "";
        // The composed text is already in the input, so the caret check for a merge reads
        // the selection the composition started from.
        editor.expected = editor.expected && editor.expected.start === composition.start && editor.expected.end === composition.end
            ? editor.expected
            : null;
        if (data === "") {
            rebuildEditor(state, Array.from(composition.value.slice(0, composition.start)).length);
            return;
        }
        commitSplice(root, composition.value, composition.start, composition.end, "insertText", data);
    });
    // The preview repaints from the edit list, never from the input's own events.
    input.addEventListener("input", (event) => event.stopPropagation());
    input.addEventListener("change", (event) => event.stopPropagation());
    input.addEventListener("keydown", (event) => {
        // Enter and the arrows pick a candidate while an IME composes, so they stay its keys.
        if (event.isComposing) {
            return;
        }
        const key = event.key;
        const modifier = event.ctrlKey || event.metaKey;
        const editCase = caseShortcut(event);
        if (editCase !== null && input.selectionStart !== input.selectionEnd) {
            event.preventDefault();
            changeSelectionCase(root, editCase);
            return;
        }
        if (modifier && !event.altKey && (key === "z" || key === "Z")) {
            event.preventDefault();
            stepHistory(root, event.shiftKey ? "redo" : "undo");
            return;
        }
        if (modifier && !event.altKey && (key === "y" || key === "Y")) {
            event.preventDefault();
            stepHistory(root, "redo");
            return;
        }
        if (key === "Enter") {
            event.preventDefault();
            closeNameEditor(root, {focusRow: true});
            return;
        }
        if (!modifier && !event.shiftKey && !event.altKey && (key === "ArrowUp" || key === "ArrowDown")) {
            event.preventDefault();
            moveEditorRow(root, key === "ArrowUp" ? -1 : 1);
            return;
        }
        const collapsed = input.selectionStart === input.selectionEnd;
        if (!modifier && !event.shiftKey && !event.altKey && collapsed) {
            if (key === "ArrowRight" && input.selectionEnd === input.value.length) {
                setEditAnchor(root, "end");
            } else if (key === "ArrowLeft" && input.selectionStart === 0) {
                setEditAnchor(root, "start");
            }
        }
    });
    input.addEventListener("pointerdown", (event) => {
        const opener = editor.opener;
        editor.opener = null;
        const pointer = /** @type {PointerEvent} */ (event);
        if (opener && pointer.detail < 2 && performance.now() - opener.at < DOUBLE_CLICK_MS
            && Math.abs(pointer.clientX - opener.x) < 4 && Math.abs(pointer.clientY - opener.y) < 4) {
            event.preventDefault();
            const [start, end] = wordAround(input.value, input.selectionStart ?? 0);
            input.setSelectionRange(start, end);
        }
    });
    input.addEventListener("blur", () => {
        if (!state.pressingExtension) {
            closeNameEditor(root);
        }
    });
    input.addEventListener("select", () => scheduleSelectionPreview(root));
    const onSelectionChange = () => {
        if (document.activeElement === input) {
            scheduleSelectionPreview(root);
        }
    };
    document.addEventListener("selectionchange", onSelectionChange);
    editor.unbind = () => document.removeEventListener("selectionchange", onSelectionChange);
}

/**
 * Swaps a checked row's new name for the editor input with a selection, in UTF-16 indexes
 * of the name the row shows.
 * @param {HTMLElement} root
 * @param {HTMLElement} row
 * @param {number} selectionStart
 * @param {number} selectionEnd
 * @param {"forward"|"backward"|"none"} [direction]
 * @param {{x: number, y: number}|null} [opener] Where the press that opened it landed.
 * @returns {HTMLInputElement|null}
 */
function openNameEditor(root, row, selectionStart, selectionEnd, direction = "none", opener = null) {
    const state = stateByRoot.get(root);
    if (!state) {
        return null;
    }
    const base = state.host.rowBase(row);
    const nameEl = /** @type {HTMLElement|null} */ (row.querySelector(".br-new-name"));
    if (base === null || !nameEl) {
        return null;
    }
    closeNameEditor(root);
    const {editable, tail} = replayEditable(base, state.host.readList(), state.host);

    const wrapper = document.createElement("div");
    wrapper.className = "br-name-editor";
    const input = document.createElement("input");
    input.type = "text";
    input.className = "br-name-input";
    input.autocomplete = "off";
    input.spellcheck = false;
    input.setAttribute("aria-label", "New name of " + (row.dataset.original || "this file"));
    input.value = editable;
    const tailEl = document.createElement("span");
    tailEl.className = "br-name-tail";
    tailEl.textContent = tail;
    wrapper.append(input, tailEl);
    nameEl.hidden = true;
    nameEl.after(wrapper);

    /** @type {OpenEditor} */
    const editor = {
        row,
        nameEl,
        wrapper,
        input,
        tail: tailEl,
        base,
        layer: null,
        expected: null,
        lastEditAt: 0,
        mergeOpen: false,
        composition: null,
        opener: opener ? {...opener, at: performance.now()} : null,
        closing: false,
        unbind: () => {},
    };
    state.editor = editor;
    bindEditor(root, state, editor);
    editor.layer = pushLayer({element: wrapper, dismiss: () => closeNameEditor(root, {focusRow: true})});
    const start = Math.min(selectionStart, selectionEnd, editable.length);
    const end = Math.min(Math.max(selectionStart, selectionEnd), editable.length);
    input.focus({preventScroll: true});
    input.setSelectionRange(start, end, direction);
    scheduleSelectionPreview(root);
    return input;
}

/**
 * Closes the open editor and keeps the edits, then runs the scheduled repaint.
 * @param {HTMLElement} root
 * @param {{focusRow?: boolean, flush?: boolean}} [options]
 */
function closeNameEditor(root, {focusRow = false, flush = true} = {}) {
    const state = stateByRoot.get(root);
    const editor = state?.editor;
    if (!state || !editor || editor.closing) {
        return;
    }
    editor.closing = true;
    state.editor = null;
    editor.unbind();
    clearSelectionPreview(root);
    state.previewPending = false;
    editor.layer?.release();
    editor.wrapper.remove();
    editor.nameEl.hidden = false;
    syncCaseButtons(root);
    if (focusRow) {
        /** @type {HTMLElement|null} */ (editor.row.querySelector(".br-row-check"))?.focus({preventScroll: true});
    }
    if (flush) {
        state.host.flush();
    }
}

/**
 * Whether the editor is open on a row.
 * @param {HTMLElement} root
 * @param {HTMLElement} row
 * @returns {boolean}
 */
function isEditingRow(root, row) {
    return stateByRoot.get(root)?.editor?.row === row;
}

/**
 * Closes the editor when its row no longer takes edits, as after unchecking it.
 * @param {HTMLElement} root
 */
function closeEditorIfDetached(root) {
    const state = stateByRoot.get(root);
    const editor = state?.editor;
    if (editor && (editor.row.hidden || !editor.row.classList.contains("br-row--editable"))) {
        closeNameEditor(root, {flush: false});
    }
}

/**
 * The character offset of a boundary point inside a name element, through a range from the
 * name's start.
 * @param {HTMLElement} nameEl
 * @param {Node} node
 * @param {number} offset
 * @returns {number}
 */
function offsetInName(nameEl, node, offset) {
    if (!nameEl.contains(node)) {
        const position = nameEl.compareDocumentPosition(node);
        return position & Node.DOCUMENT_POSITION_PRECEDING ? 0 : (nameEl.textContent || "").length;
    }
    const range = document.createRange();
    range.setStart(nameEl, 0);
    range.setEnd(node, offset);
    return range.toString().length;
}

/**
 * Opens the editor on the name a drag or a click started in, with the selection it made
 * clamped to that name.
 * @param {HTMLElement} root
 * @param {HTMLElement} nameEl
 * @param {{x: number, y: number}} opener
 */
function openFromSelection(root, nameEl, opener) {
    const row = /** @type {HTMLElement|null} */ (nameEl.closest(".br-row"));
    if (!row) {
        return;
    }
    const selection = document.getSelection();
    const length = (nameEl.textContent || "").length;
    let anchorOffset = length;
    let focusOffset = length;
    if (selection && selection.rangeCount > 0 && selection.anchorNode && selection.focusNode
        && nameEl.contains(selection.anchorNode)) {
        anchorOffset = offsetInName(nameEl, selection.anchorNode, selection.anchorOffset);
        focusOffset = offsetInName(nameEl, selection.focusNode, selection.focusOffset);
    }
    selection?.removeAllRanges();
    const backward = focusOffset < anchorOffset;
    openNameEditor(root, row, Math.min(anchorOffset, focusOffset), Math.max(anchorOffset, focusOffset), backward ? "backward" : "forward", opener);
}

/**
 * Wires the direct editor into a bound bulk rename dialog.
 * @param {HTMLElement} root
 * @param {EditorHost} host
 */
function initNameEditor(root, host) {
    /** @type {EditorState} */
    const state = {root, host, anchor: "start", history: createEditHistory(), editor: null, dragOrigin: null, lengths: null, previewPending: false, pressingExtension: false};
    stateByRoot.set(root, state);
    paintAnchor(root, state.anchor);

    const list = /** @type {HTMLElement|null} */ (root.querySelector("#bulk-rename-list"));
    list?.addEventListener("pointerdown", (event) => {
        const pointer = /** @type {PointerEvent} */ (event);
        const target = /** @type {Element|null} */ (event.target instanceof Element ? event.target : null);
        const nameEl = /** @type {HTMLElement|null} */ (target?.closest(".br-row--editable .br-new-name") ?? null);
        if (pointer.button !== 0 || !nameEl) {
            return;
        }
        state.dragOrigin = nameEl;
        nameEl.classList.add("is-drag-origin");
        list.classList.add("br-list--selecting");
        const start = {x: pointer.clientX, y: pointer.clientY};
        document.addEventListener("pointerup", () => {
            const origin = state.dragOrigin;
            state.dragOrigin = null;
            list.classList.remove("br-list--selecting");
            origin?.classList.remove("is-drag-origin");
            if (origin && origin.isConnected && !origin.hidden) {
                openFromSelection(root, origin, start);
            }
        }, {once: true});
    });

    const anchorControl = root.querySelector("#br-edit-anchor");
    anchorControl?.querySelectorAll(".segmented-control__item").forEach((button) => {
        // A press keeps the focus in an open editor, so the anchor changes without closing it.
        button.addEventListener("pointerdown", (event) => event.preventDefault());
        button.addEventListener("click", () => {
            setEditAnchor(root, /** @type {HTMLElement} */ (button).dataset.anchor === "end" ? "end" : "start");
        });
    });
    root.querySelectorAll("#br-edit-case [data-case]").forEach((button) => {
        // A press keeps the focus and the selection in the open editor.
        button.addEventListener("pointerdown", (event) => event.preventDefault());
        button.addEventListener("click", () => {
            const editCase = /** @type {HTMLElement} */ (button).dataset.case;
            if (editCase === "upper" || editCase === "lower" || editCase === "title") {
                changeSelectionCase(root, editCase);
            }
        });
    });
    for (const [id, action] of /** @type {const} */ ([["#br-edit-undo", "undo"], ["#br-edit-redo", "redo"], ["#br-edit-clear", "clear"]])) {
        const button = root.querySelector(id);
        button?.addEventListener("pointerdown", (event) => event.preventDefault());
        button?.addEventListener("click", () => {
            if (action === "clear") {
                clearEdits(root);
            } else {
                stepHistory(root, action);
            }
        });
    }
    const extension = /** @type {HTMLInputElement|null} */ (root.querySelector("#br-edit-ext"));
    // A label click focuses its box, so a press keeps an open editor through that focus move,
    // and the box hands the focus back once it changes. The flag clears after the click.
    extension?.closest("label")?.addEventListener("pointerdown", (event) => {
        event.preventDefault();
        state.pressingExtension = state.editor !== null;
        document.addEventListener("pointerup", () => setTimeout(() => {
            state.pressingExtension = false;
        }, 0), {once: true});
    });
    // The box reports on `input`, which reaches it before the form's own repaint reads the list.
    extension?.addEventListener("input", () => {
        setIncludeExtension(root, extension.checked);
        if (state.pressingExtension) {
            state.pressingExtension = false;
            state.editor?.input.focus({preventScroll: true});
        }
    });
}

export {
    changeSelectionCase,
    closeEditorIfDetached,
    closeNameEditor,
    editLabel,
    initNameEditor,
    isEditingRow,
    markSkippedEdits,
    openNameEditor,
    previewPaintedRow,
    refreshSelectionPreview,
    replaceEditList,
    setEditAnchor,
    skippedLabel,
    syncEditPanel,
};
