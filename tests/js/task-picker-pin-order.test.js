/**
 * Tests for task-picker-pin-order.js, reordering the Pinned view's rows.
 *
 * Mirrors: web/assets/js/app/task-picker-pin-order.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {installPinOrder} from 'app/task-picker-pin-order';

describe('installPinOrder()', () => {
    /** @type {HTMLElement} */
    let host;
    /** @type {string[]} */
    let values;
    /** @type {import('vitest').Mock} */
    let commit;
    /** @type {() => void} */
    let uninstall;

    function render() {
        host.innerHTML = values.map((id) => `<div class="task-picker-tile" data-task-key="${id}" data-pin-row>
            <button class="shared-builder-drag-handle" type="button" draggable="true">⣿</button>${id}
        </div>`).join('');
    }

    /** @param {string} id */
    const handle = (id) => /** @type {HTMLElement} */ (host.querySelector(`[data-task-key="${id}"] .shared-builder-drag-handle`));
    /** @param {string} id */
    const row = (id) => /** @type {HTMLElement} */ (host.querySelector(`[data-task-key="${id}"]`));

    /** @param {string} type @param {Element} target @param {number} [clientY] */
    function drag(type, target, clientY = 0) {
        const event = new Event(type, {bubbles: true, cancelable: true});
        Object.assign(event, {clientY, dataTransfer: {setData: vi.fn(), effectAllowed: ''}});
        target.dispatchEvent(event);
        return event;
    }

    beforeEach(() => {
        host = document.createElement('div');
        document.body.appendChild(host);
        values = ['a', 'b', 'c'];
        commit = vi.fn((next) => {
            values = next;
            render();
        });
        render();
        uninstall = installPinOrder({host, values: () => values, commit});
    });

    afterEach(() => {
        document.getSelection()?.removeAllRanges();
        uninstall();
        host.remove();
    });

    it('moves a row up with Alt and the up arrow and keeps the focus on its handle', () => {
        handle('b').focus();
        handle('b').dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowUp', altKey: true, bubbles: true}));

        expect(commit).toHaveBeenCalledWith(['b', 'a', 'c']);
        expect(document.activeElement).toBe(handle('b'));
    });

    it('leaves the last row where it is on Alt and the down arrow', () => {
        handle('c').dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', altKey: true, bubbles: true}));

        expect(commit).not.toHaveBeenCalled();
    });

    it('ignores an arrow without Alt, so the list still scrolls', () => {
        handle('a').dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));

        expect(commit).not.toHaveBeenCalled();
    });

    it('drops a dragged row below the lower half of the row it lands on', () => {
        row('c').getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 100, height: 40});

        drag('dragstart', handle('a'));
        expect(row('a').classList.contains('is-dragging')).toBe(true);
        drag('dragover', row('c'), 130);
        expect(row('c').classList.contains('is-drag-over-after')).toBe(true);
        drag('drop', row('c'), 130);

        expect(commit).toHaveBeenCalledWith(['b', 'c', 'a']);
    });

    it('drops a dragged row above the upper half of the row it lands on', () => {
        row('a').getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 0, height: 40});

        drag('dragstart', handle('c'));
        drag('drop', row('a'), 10);

        expect(commit).toHaveBeenCalledWith(['c', 'a', 'b']);
    });

    /** Only the handle starts a drag, so selecting a row's text never moves it. */
    it('starts no drag from the row body', () => {
        drag('dragstart', row('a'));
        drag('drop', row('c'), 0);

        expect(commit).not.toHaveBeenCalled();
    });

    it('clears selected row text before a handle drag and saves the dropped order', () => {
        const selection = document.getSelection();
        const range = document.createRange();
        range.selectNodeContents(row('a'));
        selection.addRange(range);
        expect(selection.isCollapsed).toBe(false);

        handle('a').dispatchEvent(new MouseEvent('pointerdown', {button: 0, bubbles: true}));

        expect(selection.isCollapsed).toBe(true);
        row('c').getBoundingClientRect = () => ({top: 100, height: 40});
        drag('dragstart', handle('a'));
        drag('drop', row('c'), 130);
        expect(commit).toHaveBeenCalledWith(['b', 'c', 'a']);
    });

    it('keeps text selected when the pointer presses the row body or a secondary handle button', () => {
        const selection = document.getSelection();
        const range = document.createRange();
        range.selectNodeContents(row('a'));
        selection.addRange(range);
        const selectedText = selection.toString();

        row('a').dispatchEvent(new MouseEvent('pointerdown', {button: 0, bubbles: true}));
        handle('b').dispatchEvent(new MouseEvent('pointerdown', {button: 2, bubbles: true}));

        expect(selection.toString()).toBe(selectedText);
        expect(commit).not.toHaveBeenCalled();
    });
});
