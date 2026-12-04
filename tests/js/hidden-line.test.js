/**
 * The hidden line: the sentence every dialog's filters use, the line that shows it, and the
 * note in place of rows that are all hidden.
 */
import {afterEach, describe, expect, it} from 'vitest';
import {hiddenSentence, offReason, onReason, paintHiddenLine, paintHiddenNote, searchReason} from 'app/hidden-line';

/** The text a person reads. @param {string} html */
function textOf(html) {
    const element = document.createElement('div');
    element.innerHTML = html;
    return element.textContent;
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('hiddenSentence()', () => {
    it('counts the hidden rows and names every reason', () => {
        expect(textOf(hiddenSentence(1, 'file', 'files', [offReason('Skipped')]))).toBe('1 file is hidden: Skipped is off.');
        expect(textOf(hiddenSentence(1200, 'file', 'files', [searchReason(' a<b '), onReason('Supported Files Only')], 'and left out')))
            .toBe('1,200 files are hidden and left out: the search is “a<b” and Supported Files Only is on.');
        expect(hiddenSentence(0, 'file', 'files', [offReason('Skipped')])).toBe('');
    });
});

describe('paintHiddenLine()', () => {
    it('shows the line while it has a sentence and writes an unchanged one once', () => {
        document.body.innerHTML = '<div id="line" hidden><span data-hidden-text></span><button>Show All</button></div>';
        const line = document.getElementById('line');
        paintHiddenLine(line, '<b>2 hidden</b>');
        const written = line.querySelector('b');
        expect(line.hidden).toBe(false);

        paintHiddenLine(line, '<b>2 hidden</b>');
        expect(line.querySelector('b')).toBe(written);

        paintHiddenLine(line, '');
        expect(line.hidden).toBe(true);
        expect(() => paintHiddenLine(null, 'x')).not.toThrow();
    });
});

describe('a line that goes away', () => {
    const mount = (before) => {
        document.body.innerHTML = `<button id="outside"></button><div role="dialog">${before}
            <div id="line"><span data-hidden-text>2 hidden</span><button id="all">Show All</button></div><input id="after"></div>`;
        document.getElementById('all').focus();
        paintHiddenLine(document.getElementById('line'), '');
        return document.activeElement.id;
    };

    it('leaves the focus of its Show All with the control before it', () => {
        expect(mount('<input id="far"><input id="search"><button id="off" disabled></button>')).toBe('search');
    });

    it('stays inside its dialog, and leaves a focus it does not hold alone', () => {
        expect(mount('')).not.toBe('outside');
        document.getElementById('after').focus();
        paintHiddenLine(document.getElementById('line'), '1 hidden');
        paintHiddenLine(document.getElementById('line'), '');
        expect(document.activeElement.id).toBe('after');
    });
});

describe('paintHiddenNote()', () => {
    it('stands after the head, is written over, and leaves with an empty sentence', () => {
        document.body.innerHTML = '<div id="host"><p id="head"></p><p id="row"></p></div>';
        const host = document.getElementById('host');
        paintHiddenNote(host, 'All hidden.', {extra: 'own', after: document.getElementById('head')});
        paintHiddenNote(host, 'Still hidden.', {extra: 'own', after: document.getElementById('head')});
        expect([...host.children].map((child) => child.id || child.className)).toEqual(['head', 'hidden-line hidden-line--place own', 'row']);
        expect(host.children[1].textContent).toBe('Still hidden.');

        paintHiddenNote(host, '');
        expect(host.children).toHaveLength(2);
    });
});
