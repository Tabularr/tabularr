import {describe, expect, it} from 'vitest';
import {readCellText} from 'app/context-menus';

describe('readCellText()', () => {
    it('uses icon titles while preserving other visible tokens', () => {
        const cell = document.createElement('td');
        cell.innerHTML = '<span class="style-deco" data-style-icon-only="true" title="AAC"><i class="fa-star"></i></span> | AC3';

        expect(readCellText(cell)).toBe('AAC | AC3');
        expect(cell.querySelector('.style-deco')).not.toBeNull();
    });

    it('reads a filename shown as an icon', () => {
        const cell = document.createElement('td');
        cell.innerHTML = '<span class="style-deco" data-style-icon-only="true" title="Movie &amp; More.mkv"><i class="fa-star"></i></span><span class="filename-cell-text"></span>';

        expect(readCellText(cell)).toBe('Movie & More.mkv');
    });
});
