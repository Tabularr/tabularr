/**
 * Tests for rename-edit-recorder.js: splices recorded from input events, merging of
 * consecutive splices, and the edit list history.
 *
 * Mirrors: web/assets/js/app/rename-edit-recorder.js
 */

import {describe, expect, it} from 'vitest';
import {applyEdits} from 'app/rename-edits';
import {
    createEditHistory,
    isNoOp,
    mergeEdits,
    mergeKeepsReplay,
    recordSplice,
    redoList,
    rememberList,
    undoList,
} from 'app/rename-edit-recorder';

const vocabulary = {extensions: [], words: [], flags: []};

/** Replays edits on an editable name with no extension. */
const replay = (name, items) => applyEdits(name, {items, includeExtension: true}, vocabulary, false).name;

/** Records a run of keystrokes, each from the caret the one before left. */
function typeRun(value, caret, anchor, keys) {
    const edits = [];
    let text = value;
    let position = caret;
    for (const [inputType, data] of keys) {
        const index = Array.from(text).slice(0, position).join('').length;
        const recorded = recordSplice(text, index, index, inputType, data, anchor);
        edits.push(recorded.edit);
        text = replay(text, [recorded.edit]);
        position = recorded.caret;
    }
    return {edits, text};
}

describe('recordSplice()', () => {
    it('records a selection deleted from the start as a remove counted from the start', () => {
        const recorded = recordSplice('Black Clover - 003 - Patreon reaction', 0, 15, 'deleteContentBackward', '', 'start');

        expect(recorded).toEqual({edit: {anchor: 'start', offset: 0, remove: 15, insert: ''}, caret: 0});
    });

    it('counts the offset after the splice when the anchor is the end', () => {
        const value = '003 - Patreon reaction';
        const recorded = recordSplice(value, 13, 22, 'deleteContentForward', '', 'end');

        expect(recorded.edit).toEqual({anchor: 'end', offset: 0, remove: 9, insert: ''});
        expect(replay(value, [recorded.edit])).toBe('003 - Patreon');
    });

    it('takes the character before the caret for Backspace and the one after for Delete', () => {
        expect(recordSplice('abcd', 2, 2, 'deleteContentBackward', '', 'start').edit)
            .toEqual({anchor: 'start', offset: 1, remove: 1, insert: ''});
        expect(recordSplice('abcd', 2, 2, 'deleteContentForward', '', 'start').edit)
            .toEqual({anchor: 'start', offset: 2, remove: 1, insert: ''});
    });

    it('tells which a of aa was deleted from the caret, not from the text', () => {
        const first = recordSplice('aa', 1, 1, 'deleteContentBackward', '', 'end');
        const second = recordSplice('aa', 2, 2, 'deleteContentBackward', '', 'end');

        expect(first.edit.offset).toBe(1);
        expect(second.edit.offset).toBe(0);
    });

    it('replaces the selection with typed or pasted text', () => {
        const recorded = recordSplice('A Young Man', 2, 7, 'insertFromPaste', 'Old', 'start');

        expect(recorded).toEqual({edit: {anchor: 'start', offset: 2, remove: 5, insert: 'Old'}, caret: 5});
    });

    it('drops line breaks from pasted text', () => {
        expect(recordSplice('ab', 1, 1, 'insertFromPaste', 'x\r\ny', 'start').edit.insert).toBe('xy');
    });

    it('records a backslash only where the server does not run on Windows, as a name there may hold one', () => {
        document.body.dataset.serverWindows = '1';
        expect(recordSplice('ab', 1, 1, 'insertText', '\\', 'start')).toBeNull();
        document.body.dataset.serverWindows = '0';
        expect(recordSplice('ab', 1, 1, 'insertText', '\\', 'start')).toEqual({edit: {anchor: 'start', offset: 1, remove: 0, insert: '\\'}, caret: 2});
        delete document.body.dataset.serverWindows;
    });

    it('records nothing for a path character, a delete at the edge or an unknown input type', () => {
        expect(recordSplice('ab', 1, 1, 'insertText', '/', 'start')).toBeNull();
        expect(recordSplice('ab', 0, 0, 'deleteContentBackward', '', 'start')).toBeNull();
        expect(recordSplice('ab', 2, 2, 'deleteContentForward', '', 'start')).toBeNull();
        expect(recordSplice('ab', 1, 1, 'formatBold', '', 'start')).toBeNull();
    });

    it('records nothing for an insert past the longest one, counted in code points', () => {
        expect(recordSplice('ab', 1, 1, 'insertFromPaste', 'a'.repeat(256), 'start')).toBeNull();
        expect(recordSplice('ab', 1, 1, 'insertFromPaste', 'a'.repeat(255), 'start').edit.insert).toHaveLength(255);
        expect(recordSplice('ab', 1, 1, 'insertFromPaste', '😀'.repeat(255), 'end').edit.insert).toBe('😀'.repeat(255));
    });

    it('converts UTF-16 caret indexes to code points', () => {
        // The emoji is two UTF-16 units and one code point.
        const value = 'a😀b';
        const recorded = recordSplice(value, 3, 3, 'deleteContentBackward', '', 'start');

        expect(recorded.edit).toEqual({anchor: 'start', offset: 1, remove: 1, insert: ''});
        expect(replay(value, [recorded.edit])).toBe('ab');
    });

    it('deletes to the word boundary for Ctrl+Backspace and Ctrl+Delete', () => {
        expect(recordSplice('Asta and Yuno', 13, 13, 'deleteWordBackward', '', 'start').edit)
            .toEqual({anchor: 'start', offset: 9, remove: 4, insert: ''});
        expect(recordSplice('Asta and Yuno', 4, 4, 'deleteWordForward', '', 'start').edit)
            .toEqual({anchor: 'start', offset: 4, remove: 4, insert: ''});
    });

    it('deletes to the line edge for the line input types', () => {
        expect(recordSplice('abcd', 3, 3, 'deleteSoftLineBackward', '', 'end').edit)
            .toEqual({anchor: 'end', offset: 1, remove: 3, insert: ''});
        expect(recordSplice('abcd', 1, 1, 'deleteHardLineForward', '', 'start').edit)
            .toEqual({anchor: 'start', offset: 1, remove: 3, insert: ''});
    });
});

describe('mergeEdits()', () => {
    it('merges a typed word into one insert counted from the start', () => {
        const {edits, text} = typeRun('ab', 1, 'start', [['insertText', 'x'], ['insertText', 'y'], ['insertText', 'z']]);
        const merged = edits.reduce((first, second) => mergeEdits(first, second));

        expect(merged).toEqual({anchor: 'start', offset: 1, remove: 0, insert: 'xyz'});
        expect(replay('ab', [merged])).toBe(text);
    });

    it('merges a typed word into one insert counted from the end', () => {
        const {edits, text} = typeRun('ab', 1, 'end', [['insertText', 'x'], ['insertText', 'y']]);
        const merged = mergeEdits(edits[0], edits[1]);

        expect(merged).toEqual({anchor: 'end', offset: 1, remove: 0, insert: 'xy'});
        expect(replay('ab', [merged])).toBe(text);
    });

    it('merges held Backspace into one delete for either anchor', () => {
        for (const anchor of ['start', 'end']) {
            const {edits, text} = typeRun('Patreon reaction', 16, anchor, Array(9).fill(['deleteContentBackward', '']));
            const merged = edits.reduce((first, second) => mergeEdits(first, second));

            expect(merged).toEqual({anchor, offset: anchor === 'start' ? 7 : 0, remove: 9, insert: ''});
            expect(text).toBe('Patreon');
            expect(replay('Patreon reaction', [merged])).toBe(text);
        }
    });

    it('merges held Delete into one delete for either anchor', () => {
        for (const anchor of ['start', 'end']) {
            const {edits, text} = typeRun('abcdef', 1, anchor, Array(3).fill(['deleteContentForward', '']));
            const merged = edits.reduce((first, second) => mergeEdits(first, second));

            expect(text).toBe('aef');
            expect(replay('abcdef', [merged])).toBe(text);
        }
    });

    it('shortens an insert that Backspace takes back, down to an edit that does nothing', () => {
        const {edits} = typeRun('ab', 1, 'start', [['insertText', 'x'], ['insertText', 'y'], ['deleteContentBackward', ''], ['deleteContentBackward', '']]);
        const merged = edits.reduce((first, second) => mergeEdits(first, second));

        expect(merged).toEqual({anchor: 'start', offset: 1, remove: 0, insert: ''});
        expect(isNoOp(merged)).toBe(true);
    });

    it('keeps a typed replacement of a selection as one edit', () => {
        const first = recordSplice('A Young Man', 2, 7, 'insertText', 'O', 'end').edit;
        const second = recordSplice('A O Man', 3, 3, 'insertText', 'l', 'end').edit;

        expect(mergeEdits(first, second)).toEqual({anchor: 'end', offset: 4, remove: 5, insert: 'Ol'});
    });

    it('does not merge edits that do not touch or that count from different ends', () => {
        expect(mergeEdits({anchor: 'start', offset: 0, remove: 1, insert: ''}, {anchor: 'start', offset: 5, remove: 1, insert: ''})).toBeNull();
        expect(mergeEdits({anchor: 'start', offset: 0, remove: 1, insert: ''}, {anchor: 'end', offset: 0, remove: 1, insert: ''})).toBeNull();
    });

    it('does not merge a case edit with any other edit', () => {
        const upper = {anchor: 'start', offset: 0, remove: 2, insert: '', case: 'upper'};
        expect(mergeEdits(upper, {anchor: 'start', offset: 2, remove: 0, insert: 'x'})).toBeNull();
        expect(mergeEdits({anchor: 'start', offset: 0, remove: 0, insert: 'x'}, upper)).toBeNull();
        expect(mergeEdits(upper, {...upper, case: 'lower'})).toBeNull();
    });
});

describe('mergeKeepsReplay()', () => {
    const first = {anchor: 'start', offset: 0, remove: 3, insert: ''};
    const second = {anchor: 'start', offset: 0, remove: 2, insert: ''};

    it('accepts a merge when both edits fit every name', () => {
        expect(mergeKeepsReplay([10, 8, 5], [], first, second)).toBe(true);
    });

    it('accepts a merge when neither edit fits a short name', () => {
        expect(mergeKeepsReplay([10, 1], [], first, second)).toBe(true);
    });

    it('refuses a merge when the first edit fits a name and the second does not', () => {
        // Both edits remove 5 of a 4-character name only when merged, so the replays differ.
        expect(mergeKeepsReplay([10, 4], [], first, second)).toBe(false);
        expect(replay('abcd', [first, second])).toBe('d');
        expect(replay('abcd', [mergeEdits(first, second)])).toBe('abcd');
    });

    it('replays the earlier edits before checking the lengths', () => {
        const earlier = [{anchor: 'end', offset: 0, remove: 5, insert: ''}];

        expect(mergeKeepsReplay([10], earlier, first, second)).toBe(true);
        expect(mergeKeepsReplay([9], earlier, first, second)).toBe(false);
    });
});

describe('edit history', () => {
    const one = {items: [{anchor: 'start', offset: 0, remove: 1, insert: ''}], includeExtension: false};
    const two = {items: [...one.items, {anchor: 'end', offset: 0, remove: 1, insert: ''}], includeExtension: false};
    const empty = {items: [], includeExtension: false};

    it('undoes to the list before each change and redoes it', () => {
        const history = createEditHistory();
        rememberList(history, empty);
        rememberList(history, one);

        expect(undoList(history, two)).toBe(one);
        expect(undoList(history, one)).toBe(empty);
        expect(undoList(history, empty)).toBeNull();
        expect(redoList(history, empty)).toBe(one);
        expect(redoList(history, one)).toBe(two);
        expect(redoList(history, two)).toBeNull();
    });

    it('clears the redo history when a new change is remembered', () => {
        const history = createEditHistory();
        rememberList(history, empty);
        undoList(history, one);
        rememberList(history, empty);

        expect(history.redo).toEqual([]);
    });
});
