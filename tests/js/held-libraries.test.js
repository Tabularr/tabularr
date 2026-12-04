/**
 * Tests for held-libraries.js, the refusal of a library change while a removal is held, and for
 * the status line and the toast that lead from it to Settings\u00A0→\u00A0Status.
 *
 * Mirrors: web/assets/js/app/held-libraries.js
 */

import {afterEach, describe, expect, it} from 'vitest';
import {HELD_LIBRARIES_REASON, HELD_LIBRARIES_URL, heldLibrariesRefusalHtml, isHeldLibrariesRefusal} from 'app/held-libraries';
import {inlineStatusHtml} from 'app/inline-status';
import {toast} from 'app/toast';

const REFUSAL = `${HELD_LIBRARIES_REASON}. Settle it in Settings\u00A0→\u00A0Status.`;

afterEach(() => {
    document.body.innerHTML = '';
});

describe('a refusal while libraries are on hold', () => {
    it('is recognized alone and inside a longer message', () => {
        expect(isHeldLibrariesRefusal(REFUSAL)).toBe(true);
        expect(isHeldLibrariesRefusal(`Import failed: ${REFUSAL} Nothing was applied.`)).toBe(true);
        expect(isHeldLibrariesRefusal('Library ID must be unique.')).toBe(false);
    });

    it('links the page and escapes the rest', () => {
        const html = heldLibrariesRefusalHtml(`<b> ${REFUSAL}`);

        expect(html).toContain(`href="${HELD_LIBRARIES_URL}"`);
        expect(html).toContain('&lt;b&gt;');
    });

    it('links the page in a status line, and no other message', () => {
        const host = document.createElement('div');
        host.innerHTML = inlineStatusHtml(REFUSAL, {tone: 'error'});
        expect(host.querySelector('a')?.getAttribute('href')).toBe('/settings/status#health');
        expect(host.textContent).toBe(REFUSAL);

        host.innerHTML = inlineStatusHtml('Settle it in Settings\u00A0→\u00A0Status.', {tone: 'error'});
        expect(host.querySelector('a')).toBeNull();
    });

    it('gets the button to the page in a toast', () => {
        toast.error(REFUSAL);
        expect(document.querySelector('.toast__action')?.textContent).toBe('Open Status');
    });
});
