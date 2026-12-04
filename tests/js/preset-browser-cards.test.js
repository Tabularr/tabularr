/**
 * The List view of the preset browser.
 *
 * Mirrors: web/assets/js/app/preset-browser-cards.js
 */
import {describe, expect, it} from 'vitest';
import {listHtml} from 'app/preset-browser-cards';

describe('the List view', () => {
    it('aligns the header of a column of numbers to the right, as its values are', () => {
        document.body.innerHTML = listHtml([], {kind: 'column', online: true, multi: false, checked: [], selected: ''}, 'name');
        const numbers = [...document.querySelectorAll('th')].filter((th) => th.classList.contains('preset-browser-th--number')).map((th) => th.dataset.column);
        expect(numbers).toEqual(['size', 'saves']);
    });
});
