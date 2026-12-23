/**
 * Tests for rename-edits.js, the direct edit replay of the bulk rename preview.
 *
 * Mirrors: web/assets/js/app/rename-edits.js
 * The vectors are shared with tests/Unit/Library/Rename/RenameEditEngineTest.php and
 * RenameEditListTest.php, so the preview and the worker agree.
 */

import {describe, expect, it} from 'vitest';
import vectors from '../Fixtures/rename-edit-vectors.json';
import caseVocabulary from '../Fixtures/rename-case-vocabulary.json';
import {
    MAX_EDITS,
    applyEdits,
    codePointOffset,
    emptyEditList,
    parseEditList,
    parseEditListJson,
    serializeEditList,
    spliceEdit,
} from 'app/rename-edits';

describe('shared vectors', () => {
    it('reads enough cases to mean something', () => {
        expect(vectors.cases.length).toBeGreaterThanOrEqual(20);
        expect(vectors.invalid.length).toBeGreaterThanOrEqual(10);
    });

    it.each(vectors.cases)('$label', ({name, edits, preserve, expected, skipped, empty}) => {
        const {list, error} = parseEditList(edits);
        expect(error).toBe('');
        expect(applyEdits(name, list, vectors.vocabulary, preserve, caseVocabulary)).toEqual({name: expected, skipped, empty});
    });

    it.each(vectors.invalid)('refuses $label', ({edits, error}) => {
        expect(parseEditList(edits)).toEqual({list: null, error});
    });

    it.each(vectors.invalid_on_windows)('refuses $label only where the server runs on Windows', ({edits, error}) => {
        document.body.dataset.serverWindows = '1';
        expect(parseEditList(edits)).toEqual({list: null, error});
        document.body.dataset.serverWindows = '0';
        expect(parseEditList(edits).error).toBe('');
        delete document.body.dataset.serverWindows;
    });
});

describe('parseEditList', () => {
    const edit = {anchor: 'start', offset: 0, remove: 0, insert: 'x'};

    it('bounds the number of edits', () => {
        expect(parseEditList({items: Array(MAX_EDITS).fill(edit)}).error).toBe('');
        expect(parseEditList({items: Array(MAX_EDITS + 1).fill(edit)})).toEqual({list: null, error: 'A rename holds at most 200 edits.'});
    });

    it('refuses an unsafe integer and a lone surrogate', () => {
        expect(parseEditList({items: [{...edit, offset: 2 ** 60}]}).error).toBe('Edit 1 must have a position and a length of 0 or more.');
        expect(parseEditList({items: [{...edit, insert: '\uD83D'}]}).error).toBe('Edit 1 must insert text.');
    });

    it('counts the insert bound in code points', () => {
        expect(parseEditList({items: [{...edit, insert: '😀'.repeat(255)}]}).error).toBe('');
        expect(parseEditList({items: [{...edit, insert: '😀'.repeat(256)}]}).error).toBe('Edit 1 inserts more than 255 characters.');
    });
});

describe('parseEditListJson and serializeEditList', () => {
    it('reads an empty field as no edits', () => {
        expect(parseEditListJson('  ')).toEqual({list: emptyEditList(), error: ''});
    });

    it('refuses unreadable JSON', () => {
        for (const json of ['{', '"text"', '12']) {
            expect(parseEditListJson(json)).toEqual({list: null, error: 'The edits could not be read.'});
        }
    });

    it('round-trips the posted shape and writes nothing for no edits', () => {
        const list = {items: [{anchor: 'end', offset: 2, remove: 1, insert: '😀'}, {anchor: 'start', offset: 0, remove: 3, insert: '', case: 'upper'}], includeExtension: true};
        const json = serializeEditList(list);
        expect(JSON.parse(json)).toEqual({items: list.items, include_extension: true});
        expect(parseEditListJson(json)).toEqual({list, error: ''});
        expect(serializeEditList(emptyEditList())).toBe('');
    });
});

describe('spliceEdit', () => {
    it('skips a splice that does not fit rather than clamping it', () => {
        expect(spliceEdit('abc', {anchor: 'end', offset: 0, remove: 4, insert: ''})).toBeNull();
        expect(spliceEdit('abcd', {anchor: 'end', offset: 0, remove: 4, insert: ''})).toBe('');
        expect(spliceEdit('abc', {anchor: 'start', offset: Number.MAX_SAFE_INTEGER, remove: 0, insert: ''})).toBeNull();
    });

    it('reads title case without a vocabulary as the word rules alone', () => {
        const edit = {anchor: 'start', offset: 0, remove: 14, insert: '', case: 'title'};
        expect(spliceEdit('the bluray cut', edit)).toBe('The Bluray Cut');
        expect(spliceEdit('the bluray cut', edit, caseVocabulary)).toBe('The BluRay Cut');
    });
});

describe('codePointOffset', () => {
    it('counts a character outside the BMP once', () => {
        const value = 'a😀b𝔸c';
        expect(codePointOffset(value, 0)).toBe(0);
        expect(codePointOffset(value, 1)).toBe(1);
        expect(codePointOffset(value, 3)).toBe(2);
        expect(codePointOffset(value, 4)).toBe(3);
        expect(codePointOffset(value, 6)).toBe(4);
        expect(codePointOffset(value, value.length)).toBe(5);
    });
});
