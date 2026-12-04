/**
 * Tests for import-limit.js, the size check every Import from File shares.
 *
 * Mirrors: web/assets/js/app/import-limit.js
 */
import {describe, expect, it} from 'vitest';
import {importTooLarge, mostBytesOf, textBytes} from 'app/import-limit';

describe('the import limit', () => {
    it('refuses past the limit by the name and the size, and takes the limit itself', () => {
        expect(importTooLarge(2 * 1024 * 1024, 2 * 1024 * 1024, 'big.json', 'a tag set')).toBe('');
        expect(importTooLarge(25.32 * 1024 * 1024, 2 * 1024 * 1024, 'huge.json', 'a tag set')).toBe('huge.json is 25.32 MB, and a tag set takes at most 2.00 MB.');
        expect(importTooLarge(2 * 1024 * 1024 + 1, 2 * 1024 * 1024, 'The tag set', 'a tag set')).toBe('The tag set is 2.00 MB, and a tag set takes at most 2.00 MB.');
    });

    it('checks nothing where the page carries no limit', () => {
        document.body.innerHTML = '<input id="a" data-most-bytes="2097152"><input id="b"><input id="c" data-most-bytes="lots">';
        expect(mostBytesOf(document.getElementById('a'))).toBe(2097152);
        expect(mostBytesOf(document.getElementById('b'))).toBe(0);
        expect(mostBytesOf(document.getElementById('c'))).toBe(0);
        expect(mostBytesOf(null)).toBe(0);
        expect(importTooLarge(99 * 1024 * 1024, 0, 'huge.json', 'a tag set')).toBe('');
    });

    it('weighs a text as UTF-8 bytes', () => {
        expect(textBytes('é…')).toBe(5);
    });
});
