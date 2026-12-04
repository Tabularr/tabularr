/**
 * Tests for bulk-rename-selection-preview.js: the splice a selection describes, where it falls
 * on another name, and the ranges it hands to the CSS Custom Highlight API.
 *
 * Mirrors: web/assets/js/app/bulk-rename-selection-preview.js
 * The preview driven through the open editor is covered by tests/js/bulk-rename-editor.test.js.
 */

import {afterEach, beforeEach, describe, expect, it} from 'vitest';
import {
    HIGHLIGHT_NAME,
    clearSelectionPreview,
    previewRow,
    previewedText,
    selectionSplice,
    spliceSpan,
    textRange,
} from 'app/bulk-rename-selection-preview';

/** Installs a Highlight API stand-in, which jsdom does not implement. */
function installHighlights() {
    globalThis.Highlight = class extends Set {};
    globalThis.CSS = {highlights: new Map()};
}

/** A name element split into text and spans, as the diff markup renders it. */
function nameElement(parts) {
    const element = document.createElement('div');
    parts.forEach((part) => {
        if (typeof part === 'string') {
            element.appendChild(document.createTextNode(part));
        } else {
            const span = document.createElement('span');
            span.textContent = part.ins;
            element.appendChild(span);
        }
    });
    document.body.appendChild(element);
    return element;
}

beforeEach(installHighlights);

afterEach(() => {
    clearSelectionPreview();
    delete globalThis.Highlight;
    delete globalThis.CSS;
    document.body.innerHTML = '';
});

describe('selectionSplice', () => {
    it('counts a selection from the start', () => {
        expect(selectionSplice(2, 5, 10, 'start')).toEqual({anchor: 'start', offset: 2, remove: 3});
    });

    it('counts a selection from the end', () => {
        expect(selectionSplice(2, 5, 10, 'end')).toEqual({anchor: 'end', offset: 5, remove: 3});
    });

    it('describes nothing for a caret', () => {
        expect(selectionSplice(4, 4, 10, 'start')).toBeNull();
    });
});

describe('spliceSpan', () => {
    it('places a start splice at its offset', () => {
        expect(spliceSpan({anchor: 'start', offset: 2, remove: 3}, 8)).toEqual([2, 5]);
    });

    it('places an end splice counted back from the length', () => {
        expect(spliceSpan({anchor: 'end', offset: 1, remove: 3}, 8)).toEqual([4, 7]);
    });

    it('gives nothing when the splice does not fit', () => {
        expect(spliceSpan({anchor: 'start', offset: 6, remove: 3}, 8)).toBeNull();
        expect(spliceSpan({anchor: 'end', offset: 6, remove: 3}, 8)).toBeNull();
    });

    it('fits a splice that ends at the last character', () => {
        expect(spliceSpan({anchor: 'start', offset: 5, remove: 3}, 8)).toEqual([5, 8]);
    });
});

describe('textRange', () => {
    it('spans the text nodes the diff markup splits a name into', () => {
        const element = nameElement(['Black ', {ins: 'Clover'}, ' - 003.mkv']);
        expect(textRange(element, 3, 9)?.toString()).toBe('ck Clo');
    });

    it('counts code points outside the BMP as one character', () => {
        const element = nameElement(['a😀b', {ins: 'cd'}]);
        expect(textRange(element, 1, 4)?.toString()).toBe('😀bc');
    });
});

describe('previewRow', () => {
    it('adds a range for a splice that fits and replaces it on the next call', () => {
        const row = document.createElement('div');
        const element = nameElement(['Black Clover - 003 - Patreon reaction', '.mkv']);

        previewRow(row, element, 37, {anchor: 'start', offset: 0, remove: 15});
        expect(previewedText(row)).toBe('Black Clover - ');
        expect(CSS.highlights.get(HIGHLIGHT_NAME).size).toBe(1);

        previewRow(row, element, 37, {anchor: 'end', offset: 0, remove: 9});
        expect(previewedText(row)).toBe(' reaction');
        expect(CSS.highlights.get(HIGHLIGHT_NAME).size).toBe(1);
    });

    it('shows nothing where the splice does not fit or the name is not the editable part', () => {
        const row = document.createElement('div');
        const element = nameElement(['short.mkv']);

        previewRow(row, element, 5, {anchor: 'start', offset: 0, remove: 15});
        expect(previewedText(row)).toBeNull();

        previewRow(row, element, null, {anchor: 'start', offset: 0, remove: 2});
        expect(previewedText(row)).toBeNull();
    });

    it('clears every row', () => {
        const row = document.createElement('div');
        previewRow(row, nameElement(['abcdef']), 6, {anchor: 'start', offset: 1, remove: 2});
        clearSelectionPreview();
        expect(previewedText(row)).toBeNull();
        expect(CSS.highlights.get(HIGHLIGHT_NAME).size).toBe(0);
    });

    it('does nothing in a browser without the Highlight API', () => {
        delete globalThis.CSS;
        const row = document.createElement('div');
        previewRow(row, nameElement(['abcdef']), 6, {anchor: 'start', offset: 1, remove: 2});
        expect(previewedText(row)).toBeNull();
    });
});
