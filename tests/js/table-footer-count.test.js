/**
 * Tests for table-footer-count.js, the media table footer's file counts.
 *
 * Mirrors: web/assets/js/app/table-footer-count.js
 */

import {describe, it, expect, beforeEach} from 'vitest';
import {setFooterCountFailed, setFooterFileTotal, setFooterMatchTotal} from 'app/table-footer-count';

/** @param {string} which */
function footer(which) {
    return document.querySelector(`[data-footer-files="${which}"]`)?.textContent;
}

describe('table-footer-count', () => {
    beforeEach(() => {
        document.body.innerHTML = '<span id="media-table-meta-summary">Showing '
            + '<strong data-footer-files="total">2,340</strong> <span data-footer-files="noun">files</span></span>';
    });

    it('sets the total the server counted', () => {
        setFooterFileTotal(2341);

        expect(footer('total')).toBe('2,341');
        expect(document.body.textContent).toBe('Showing 2,341 files');
    });

    it('says one file and no files in words that fit', () => {
        setFooterFileTotal(1);
        expect(document.body.textContent).toBe('Showing 1 file');

        setFooterFileTotal(0);
        expect(document.body.textContent).toBe('Showing 0 files');
    });

    it('ignores a total that is not a count', () => {
        setFooterFileTotal(-1);
        setFooterFileTotal(Number.NaN);

        expect(footer('total')).toBe('2,340');
    });

    it('does nothing in a view whose footer shows no count', () => {
        document.body.innerHTML = '<span id="media-table-meta-summary">Directory Tree</span>';

        expect(() => setFooterFileTotal(4)).not.toThrow();
        expect(document.body.textContent).toBe('Directory Tree');
    });

    describe('a page that shows its rows before they are counted', () => {
        beforeEach(() => {
            document.body.innerHTML = '<span id="media-table-meta-summary">'
                + '<span data-footer-count="pending">Tabularr is counting the files.</span></span>';
        });

        it('shows the count when it arrives', () => {
            setFooterFileTotal(683291);

            expect(document.body.textContent).toBe('Showing 683,291 files');
            expect(document.querySelector('[data-footer-count]')).toBeNull();
        });

        it('says the count failed, and shows a count that arrives later', () => {
            setFooterCountFailed();

            expect(document.querySelector('[data-footer-count]')?.getAttribute('data-footer-count')).toBe('failed');
            expect(document.body.textContent).toBe('Tabularr could not count the files and is trying again.');

            setFooterFileTotal(1);
            expect(document.body.textContent).toBe('Showing 1 file');
        });

        it('says nothing of a failure once the files are counted', () => {
            setFooterFileTotal(4);
            setFooterCountFailed();

            expect(document.body.textContent).toBe('Showing 4 files');
        });
    });

    describe('the match count of an Also Show mode', () => {
        beforeEach(() => {
            document.body.innerHTML = '<span id="media-table-meta-summary">Showing '
                + '<strong data-footer-files="total">2,340</strong> files, <strong data-footer-matches>1,200</strong> matching</span>';
        });

        /** @returns {string|undefined} */
        const matches = () => document.querySelector('[data-footer-matches]')?.textContent;

        it('sets the count the server made and ignores one that is not a count', () => {
            setFooterMatchTotal(1201);
            setFooterMatchTotal(-1);

            expect(matches()).toBe('1,201');
            expect(footer('total')).toBe('2,340');
        });

        it('does nothing outside an Also Show mode', () => {
            document.body.innerHTML = '<span id="media-table-meta-summary">Showing <strong data-footer-files="total">5</strong> files</span>';

            setFooterMatchTotal(3);

            expect(document.body.textContent).toBe('Showing 5 files');
        });
    });
});
