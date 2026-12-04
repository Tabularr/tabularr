/**
 * The table overlay follows the table when the layout above it moves the table.
 *
 * The overlay is fixed and placed from the table's measured rect. Opening or closing the
 * media panel moves the table without a window resize, so the wrapper's resize repositions it.
 * The empty table's picture starts below the column headers, so a short table keeps them in
 * sight, and the loading veil covers them as well.
 *
 * Mirrors: web/assets/js/app/table-layout.js
 */

import {beforeEach, describe, expect, it, vi} from 'vitest';

const observers = vi.hoisted(() => {
    /** @type {{callback: Function, targets: Element[]}[]} */
    const created = [];
    globalThis.ResizeObserver = class {
        /** @param {Function} callback */
        constructor(callback) {
            this.record = {callback, targets: []};
            created.push(this.record);
        }

        /** @param {Element} target */
        observe(target) {
            this.record.targets.push(target);
        }

        disconnect() {
            this.record.targets = [];
        }
    };
    return created;
});

vi.mock('app/presets', () => ({
    renderFilterPresetSelect: vi.fn(),
    renderLibraryPresetSelect: vi.fn(),
    updateLibraryScopeWarning: vi.fn(),
    setMediaTableLoading: vi.fn(),
    fetchTable: vi.fn(),
}));

vi.mock('app/filters', () => ({
    submitFilters: vi.fn(),
    clearAllFiltersAndSubmit: vi.fn(),
}));

import {positionOverlayOnWrapper} from 'app/table-layout';

/**
 * @param {Element} element
 * @param {number} top
 */
function placeAt(element, top) {
    element.getBoundingClientRect = () => ({top, left: 16, width: 1200, height: 900 - top, right: 1216, bottom: 900, x: 16, y: top, toJSON: () => ({})});
}

/** The observer that watches the table's wrapper. */
function wrapperObserver() {
    const wrapper = document.getElementById('media-table-wrapper');
    return observers.find((record) => record.targets.includes(wrapper));
}

describe('table overlay position', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <section id="media-table-wrapper"><div class="virtual-table-shell"></div></section>
            <div id="media-table-overlay" class="media-table-overlay is-visible"><div class="media-table-overlay-inner"></div></div>
        `;
        window.innerHeight = 1000;
    });

    it('moves the visible overlay with the table when the wrapper resizes', () => {
        const shell = document.querySelector('.virtual-table-shell');
        const overlay = document.getElementById('media-table-overlay');
        placeAt(shell, 149);
        positionOverlayOnWrapper();
        expect(overlay.style.getPropertyValue('--overlay-top')).toBe('149px');

        placeAt(shell, 285);
        wrapperObserver().callback([]);

        expect(overlay.style.getPropertyValue('--overlay-top')).toBe('285px');
        expect(overlay.style.getPropertyValue('--overlay-height')).toBe('615px');
    });

    it("starts the empty table's picture below the column headers", () => {
        document.querySelector('.virtual-table-shell').innerHTML = '<table><thead><tr><th>Filename</th></tr></thead></table>';
        const shell = document.querySelector('.virtual-table-shell');
        const overlay = document.getElementById('media-table-overlay');
        placeAt(shell, 640);
        shell.querySelector('thead').getBoundingClientRect = () => ({top: 640, left: 16, width: 1200, height: 36, right: 1216, bottom: 676, x: 16, y: 640, toJSON: () => ({})});

        overlay.dataset.overlayMode = 'empty';
        positionOverlayOnWrapper();
        expect(overlay.style.getPropertyValue('--overlay-top')).toBe('676px');
        expect(overlay.style.getPropertyValue('--overlay-height')).toBe('224px');

        overlay.dataset.overlayMode = 'loading';
        positionOverlayOnWrapper();
        expect(overlay.style.getPropertyValue('--overlay-top')).toBe('640px');
        expect(overlay.style.getPropertyValue('--overlay-height')).toBe('260px');
    });

    it('leaves a hidden overlay alone', () => {
        const shell = document.querySelector('.virtual-table-shell');
        const overlay = document.getElementById('media-table-overlay');
        placeAt(shell, 149);
        positionOverlayOnWrapper();
        overlay.classList.remove('is-visible');

        placeAt(shell, 285);
        wrapperObserver().callback([]);

        expect(overlay.style.getPropertyValue('--overlay-top')).toBe('149px');
    });
});
