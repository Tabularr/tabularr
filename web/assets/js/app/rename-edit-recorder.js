/**
 * Turns one change in the direct edit input into a recorded splice, merges consecutive
 * splices, and keeps the undo history of the edit list.
 *
 * A splice comes from the selection captured at `beforeinput` and the event's `inputType`,
 * never from comparing the old and new text, because a comparison cannot tell which `a` of
 * `aa` was deleted. Positions are code points, and the input's UTF-16 indexes are converted
 * on the way in.
 */

import {MAX_INSERT_LENGTH, codePointOffset} from "app/rename-edits";

/** A pause between two edits longer than this ends a merge, in milliseconds. */
const MERGE_PAUSE_MS = 1000;

/** The input types that insert text, replacing the selection when there is one. */
const INSERT_TYPES = new Set([
    "insertText",
    "insertReplacementText",
    "insertFromPaste",
    "insertFromPasteAsQuotation",
    "insertFromDrop",
    "insertFromYank",
]);

/** The input types that delete, and how far each reaches from a collapsed caret. */
const DELETE_TYPES = new Set([
    "deleteContentBackward",
    "deleteContentForward",
    "deleteWordBackward",
    "deleteWordForward",
    "deleteSoftLineBackward",
    "deleteSoftLineForward",
    "deleteHardLineBackward",
    "deleteHardLineForward",
    "deleteEntireSoftLine",
    "deleteByCut",
    "deleteByDrag",
]);

/** A character that belongs to a word for Ctrl+Backspace and Ctrl+Delete. */
const WORD_CHARACTER = /[\p{L}\p{N}_]/u;

/** A character a filename cannot hold, as the List mode and the server refuse. */
const PATH_CHARACTER = /[/\\\u0000]/;

/**
 * The start of the word before a caret, past any separators directly before it.
 * @param {string[]} chars
 * @param {number} caret
 * @returns {number}
 */
function wordStartBefore(chars, caret) {
    let index = caret;
    while (index > 0 && !WORD_CHARACTER.test(chars[index - 1])) {
        index--;
    }
    while (index > 0 && WORD_CHARACTER.test(chars[index - 1])) {
        index--;
    }
    return index;
}

/**
 * The end of the word after a caret, past any separators directly after it.
 * @param {string[]} chars
 * @param {number} caret
 * @returns {number}
 */
function wordEndAfter(chars, caret) {
    let index = caret;
    while (index < chars.length && !WORD_CHARACTER.test(chars[index])) {
        index++;
    }
    while (index < chars.length && WORD_CHARACTER.test(chars[index])) {
        index++;
    }
    return index;
}

/**
 * The code point range a delete reaches from a collapsed caret.
 * @param {string[]} chars
 * @param {number} caret
 * @param {string} inputType
 * @returns {[number, number]}
 */
function collapsedDeleteRange(chars, caret, inputType) {
    switch (inputType) {
        case "deleteContentBackward":
            return [Math.max(caret - 1, 0), caret];
        case "deleteContentForward":
            return [caret, Math.min(caret + 1, chars.length)];
        case "deleteWordBackward":
            return [wordStartBefore(chars, caret), caret];
        case "deleteWordForward":
            return [caret, wordEndAfter(chars, caret)];
        case "deleteSoftLineBackward":
        case "deleteHardLineBackward":
            return [0, caret];
        case "deleteSoftLineForward":
        case "deleteHardLineForward":
            return [caret, chars.length];
        case "deleteEntireSoftLine":
            return [0, chars.length];
        default:
            return [caret, caret];
    }
}

/**
 * The edit one input event makes on the text the editor shows, or null when it changes
 * nothing, inserts a path character or inserts more than the longest insert.
 *
 * @param {string} value The editable text in the input.
 * @param {number} selectionStart The input's selection start, in UTF-16 units.
 * @param {number} selectionEnd The input's selection end, in UTF-16 units.
 * @param {string} inputType The `beforeinput` event's input type.
 * @param {string} text The text the event inserts, empty for a delete.
 * @param {"start"|"end"} anchor The end of the name the new edit counts from.
 * @returns {{edit: import("app/rename-edits").RenameEdit, caret: number}|null} The edit and
 *     the caret after it, in code points of the edited text.
 */
function recordSplice(value, selectionStart, selectionEnd, inputType, text, anchor) {
    const chars = Array.from(value);
    let start = codePointOffset(value, Math.min(selectionStart, selectionEnd));
    let end = codePointOffset(value, Math.max(selectionStart, selectionEnd));
    let insert = "";
    if (INSERT_TYPES.has(inputType)) {
        insert = text.replace(/[\r\n]/g, "");
        if (PATH_CHARACTER.test(insert) || Array.from(insert).length > MAX_INSERT_LENGTH) {
            return null;
        }
    } else if (DELETE_TYPES.has(inputType)) {
        if (start === end) {
            [start, end] = collapsedDeleteRange(chars, start, inputType);
        }
    } else {
        return null;
    }
    const remove = end - start;
    if (remove === 0 && insert === "") {
        return null;
    }
    const offset = anchor === "start" ? start : chars.length - end;
    return {edit: {anchor, offset, remove, insert}, caret: start + Array.from(insert).length};
}

/**
 * The edit with its insert reversed, so an edit counted from the end composes as one
 * counted from the start of the reversed name.
 * @param {import("app/rename-edits").RenameEdit} edit
 * @returns {import("app/rename-edits").RenameEdit}
 */
function reversed(edit) {
    return {...edit, insert: Array.from(edit.insert).reverse().join("")};
}

/**
 * One edit that does what two consecutive edits with the same anchor do, or null when the
 * second does not touch the text the first inserted, the anchors differ or either is a case
 * edit.
 *
 * Both edits count from one end, so the composition depends on positions alone. Whether
 * both edits fit every name is a separate question for `mergeKeepsReplay()`.
 *
 * @param {import("app/rename-edits").RenameEdit} first
 * @param {import("app/rename-edits").RenameEdit} second
 * @returns {import("app/rename-edits").RenameEdit|null}
 */
function mergeEdits(first, second) {
    if (first.anchor !== second.anchor || first.case !== undefined || second.case !== undefined) {
        return null;
    }
    const flip = first.anchor === "end";
    const a = flip ? reversed(first) : first;
    const b = flip ? reversed(second) : second;
    const inserted = Array.from(a.insert);
    const insertedEnd = a.offset + inserted.length;
    const secondEnd = b.offset + b.remove;
    if (b.offset > insertedEnd || secondEnd < a.offset) {
        return null;
    }
    const regionStart = Math.min(a.offset, b.offset);
    const regionEnd = Math.max(insertedEnd, secondEnd);
    const keepBefore = inserted.slice(0, Math.max(b.offset - a.offset, 0)).join("");
    const keepAfter = inserted.slice(Math.min(secondEnd - a.offset, inserted.length)).join("");
    const merged = {
        anchor: first.anchor,
        offset: regionStart,
        remove: regionEnd - regionStart - inserted.length + a.remove,
        insert: keepBefore + b.insert + keepAfter,
    };
    return flip ? reversed(merged) : merged;
}

/**
 * Whether an edit fits a name of the given length, for either anchor.
 * @param {import("app/rename-edits").RenameEdit} edit
 * @param {number} length
 * @returns {boolean}
 */
function fits(edit, length) {
    return edit.offset + edit.remove <= length;
}

/**
 * The editable length after an edit replays on a name of the given length.
 * @param {import("app/rename-edits").RenameEdit} edit
 * @param {number} length
 * @returns {number}
 */
function replayedLength(edit, length) {
    return fits(edit, length) ? length - edit.remove + Array.from(edit.insert).length : length;
}

/**
 * Whether replaying a merged edit gives every name what replaying both edits gives it.
 *
 * The merged edit is a composition by position, so the results differ only where one of
 * the two edits fits a name and the other does not. That depends on lengths alone.
 *
 * @param {number[]} lengths The editable length of each checked name before any edit.
 * @param {import("app/rename-edits").RenameEdit[]} earlier The edits before the first one.
 * @param {import("app/rename-edits").RenameEdit} first
 * @param {import("app/rename-edits").RenameEdit} second
 * @returns {boolean}
 */
function mergeKeepsReplay(lengths, earlier, first, second) {
    return lengths.every((initial) => {
        const length = earlier.reduce((current, edit) => replayedLength(edit, current), initial);
        return fits(first, length)
            ? fits(second, replayedLength(first, length))
            : !fits(second, length);
    });
}

/**
 * Whether an edit changes nothing.
 * @param {import("app/rename-edits").RenameEdit} edit
 * @returns {boolean}
 */
function isNoOp(edit) {
    return edit.remove === 0 && edit.insert === "";
}

/**
 * @typedef {Object} EditHistory
 * @property {import("app/rename-edits").RenameEditList[]} undo The lists before each change, newest last.
 * @property {import("app/rename-edits").RenameEditList[]} redo The lists each undo left, newest last.
 */

/** @returns {EditHistory} */
function createEditHistory() {
    return {undo: [], redo: []};
}

/**
 * Records the list a change is about to replace, which clears the redo history.
 * @param {EditHistory} history
 * @param {import("app/rename-edits").RenameEditList} list
 */
function rememberList(history, list) {
    history.undo.push(list);
    history.redo = [];
}

/**
 * The list Undo restores, or null when there is nothing to undo.
 * @param {EditHistory} history
 * @param {import("app/rename-edits").RenameEditList} current
 * @returns {import("app/rename-edits").RenameEditList|null}
 */
function undoList(history, current) {
    const previous = history.undo.pop();
    if (previous === undefined) {
        return null;
    }
    history.redo.push(current);
    return previous;
}

/**
 * The list Redo restores, or null when there is nothing to redo.
 * @param {EditHistory} history
 * @param {import("app/rename-edits").RenameEditList} current
 * @returns {import("app/rename-edits").RenameEditList|null}
 */
function redoList(history, current) {
    const next = history.redo.pop();
    if (next === undefined) {
        return null;
    }
    history.undo.push(current);
    return next;
}

export {
    MERGE_PAUSE_MS,
    createEditHistory,
    isNoOp,
    mergeEdits,
    mergeKeepsReplay,
    recordSplice,
    redoList,
    rememberList,
    undoList,
};
