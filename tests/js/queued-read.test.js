/**
 * What a save says it queued, from a fetch answer and from a form HTMX sent.
 *
 * Mirrors: web/assets/js/app/queued-read.js
 */

import {beforeEach, describe, expect, it, vi} from 'vitest';

const {success, warning} = vi.hoisted(() => ({success: vi.fn(), warning: vi.fn()}));
vi.mock('app/toast', () => ({toast: {success, warning}}));

import {queuedReadMessage, showQueuedRead, showQueuedReadsOf} from 'app/queued-read';

const MESSAGE = 'The path is saved, and Get Latest from Media Managers is queued.';

/** @param {string|null} header */
function answer(header) {
    return /** @type {Response} */ (/** @type {unknown} */ ({headers: new Headers(header === null ? {} : {'HX-Trigger': header})}));
}

beforeEach(() => {
    success.mockReset();
    warning.mockReset();
});

describe('a save that queued a read', () => {
    it('is read from the answer of a fetch', () => {
        expect(queuedReadMessage(answer(JSON.stringify({'connection-saved': {message: MESSAGE}})))).toBe(MESSAGE);
    });

    it('is nothing in an answer without it', () => {
        expect(queuedReadMessage(answer(null))).toBe('');
        expect(queuedReadMessage(answer('not json'))).toBe('');
        expect(queuedReadMessage(answer(JSON.stringify({'connection-saved': {message: 7}})))).toBe('');
        expect(queuedReadMessage(/** @type {Response} */ (/** @type {unknown} */ ({ok: true})))).toBe('');
    });

    it('shows once for each save of the form, and nothing for an empty message', () => {
        const form = document.createElement('form');
        showQueuedReadsOf(form);
        showQueuedReadsOf(null);
        form.dispatchEvent(new CustomEvent('connection-saved', {bubbles: true, detail: {message: MESSAGE}}));
        showQueuedRead('');
        showQueuedRead(null);

        expect(success.mock.calls).toEqual([[MESSAGE, {placement: 'stack'}]]);
    });

    it('warns where something was refused', () => {
        const form = document.createElement('form');
        showQueuedReadsOf(form);
        form.dispatchEvent(new CustomEvent('connection-saved', {detail: {message: MESSAGE, warns: true}}));

        expect([success.mock.calls, warning.mock.calls]).toEqual([[], [[MESSAGE, {placement: 'stack'}]]]);
    });
});
