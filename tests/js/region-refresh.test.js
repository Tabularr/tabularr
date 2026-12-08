/**
 * Tests for region-refresh.js: one region drawn again in place from a fresh render of the page.
 *
 * Mirrors: web/assets/js/app/region-refresh.js
 */

import {afterEach, describe, expect, it, vi} from 'vitest';
import {refreshRegion} from 'app/region-refresh';

/** @param {string} body the fresh page's body */
function servePage(body, ok = true) {
    globalThis.fetch = vi.fn(() => Promise.resolve({ok, status: ok ? 200 : 500, text: () => Promise.resolve('<!doctype html><html><body>' + body + '</body></html>')}));
}

afterEach(() => {
    delete globalThis.fetch;
    document.body.innerHTML = '';
});

describe('refreshRegion()', () => {
    it('patches the region from the fresh page and keeps the nodes that did not change', async () => {
        document.body.innerHTML = '<input id="outside" value="typed"><section id="region"><p id="kept">Same</p><p id="old">Old</p></section>';
        const kept = document.getElementById('kept');
        /** @type {HTMLInputElement} */ (document.getElementById('outside')).value = 'still typed';
        servePage('<input id="outside" value=""><section id="region"><p id="kept">Same</p><p id="new">New</p></section>');

        expect(await refreshRegion('region', '/settings/security')).toBe(true);

        expect(globalThis.fetch).toHaveBeenCalledWith('/settings/security', expect.objectContaining({cache: 'no-store'}));
        expect(document.getElementById('kept')).toBe(kept);
        expect(document.getElementById('old')).toBeNull();
        expect(document.getElementById('new').textContent).toBe('New');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('outside')).value).toBe('still typed');
    });

    it('leaves the region as it was when the page cannot be read or lacks the region', async () => {
        document.body.innerHTML = '<section id="region"><p>Old</p></section>';

        servePage('<section id="region"><p>New</p></section>', false);
        expect(await refreshRegion('region', '/x')).toBe(false);
        servePage('<main>Signed out</main>');
        expect(await refreshRegion('region', '/x')).toBe(false);
        globalThis.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        expect(await refreshRegion('region', '/x')).toBe(false);

        expect(document.getElementById('region').textContent).toBe('Old');
    });
});
