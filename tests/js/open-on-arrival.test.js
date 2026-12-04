/**
 * A settings page reached with `?add=1` opens its Add dialog once, and drops the query.
 *
 * Mirrors: web/assets/js/app/open-on-arrival.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {openDialogOnArrival} from 'app/open-on-arrival';

describe('opening a page\'s Add dialog on arrival', () => {
    let clicked;

    beforeEach(() => {
        document.body.innerHTML = '<button id="add-connection-btn">Add Connection</button>';
        clicked = vi.fn();
        document.getElementById('add-connection-btn').addEventListener('click', clicked);
    });

    afterEach(() => {
        window.history.replaceState(null, '', '/');
        document.body.innerHTML = '';
    });

    it('clicks the Add button and drops the query, so a reload opens nothing', () => {
        window.history.replaceState(null, '', '/settings/connections?add=1#metadata-providers');

        openDialogOnArrival('add-connection-btn');

        expect(clicked).toHaveBeenCalledTimes(1);
        expect(window.location.pathname + window.location.search + window.location.hash).toBe('/settings/connections#metadata-providers');
    });

    it('opens nothing on an ordinary visit', () => {
        window.history.replaceState(null, '', '/settings/connections');

        openDialogOnArrival('add-connection-btn');

        expect(clicked).not.toHaveBeenCalled();
    });
});
