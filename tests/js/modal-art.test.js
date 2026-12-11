/**
 * Tests for the art header of a dialog about one title.
 *
 * Mirrors: web/assets/js/app/modal-art.js
 */

import {readFileSync} from 'node:fs';
import {describe, it, expect, vi} from 'vitest';
import 'app/modal-art';
import {installActionDelegation, registeredActionNames} from 'app/actions';

installActionDelegation();

describe('modal art', () => {
    it('registers the poster fallback', () => {
        expect(registeredActionNames()).toContain('modal-art.poster-fallback');
    });

    it('takes the poster frame\'s size from the frame, never from a picture that may not load', () => {
        const css = readFileSync('web/assets/css/app/modal-art.css', 'utf8');

        expect(css.match(/\.modal-art__poster \{([^}]*)\}/)?.[1]).toContain('width: var(--modal-art-poster);');
        expect(css).not.toMatch(/\.modal-art__poster\[hidden\]/);
    });

    it('lets a press through the picture, so it drags the dialog as the header does', () => {
        const css = readFileSync('web/assets/css/app/modal-art.css', 'utf8');

        expect(css.match(/\.modal-art__backdrop \{([^}]*)\}/)?.[1]).toContain('pointer-events: none;');
    });

    it('hides a poster the artwork proxy could not serve and keeps its frame and the name', () => {
        document.body.innerHTML = `<div class="modal-header modal-art">
            <span class="media-panel-poster modal-art__poster" aria-hidden="true">
                <span class="media-panel-poster__placeholder"><i class="fa-solid fa-film"></i></span>
                <img src="/media/7/artwork?type=poster" alt="" data-action-error="modal-art.poster-fallback">
            </span>
            <div class="modal-art__id"><p class="modal-art__name">Show</p></div>
        </div>`;
        const poster = /** @type {HTMLImageElement} */ (document.querySelector('.modal-art__poster img'));

        vi.useFakeTimers();
        try {
            for (let attempt = 0; attempt < 3; attempt++) {
                poster.dispatchEvent(new Event('error'));
                vi.runOnlyPendingTimers();
            }
        } finally {
            vi.useRealTimers();
        }

        expect(poster.hidden).toBe(true);
        expect(/** @type {HTMLElement} */ (document.querySelector('.modal-art__poster')).hidden).toBe(false);
        expect(document.querySelector('.media-panel-poster__placeholder')).not.toBeNull();
        expect(document.querySelector('.modal-art__name')?.textContent).toBe('Show');
    });

    it('asks again for a poster the server was too busy to send, hidden until a try loads', () => {
        document.body.innerHTML = `<div class="modal-header modal-art">
            <span class="media-panel-poster modal-art__poster" aria-hidden="true">
                <img src="/media/7/artwork?type=poster" alt="" data-action-error="modal-art.poster-fallback">
            </span>
        </div>`;
        const poster = /** @type {HTMLImageElement} */ (document.querySelector('.modal-art__poster img'));

        vi.useFakeTimers();
        try {
            poster.dispatchEvent(new Event('error'));
            expect(poster.hidden).toBe(false);
            expect(poster.classList.contains('is-picture-waiting')).toBe(true);
            vi.runOnlyPendingTimers();
            expect(poster.getAttribute('src')).toBe('/media/7/artwork?type=poster&retry=1');
        } finally {
            vi.useRealTimers();
        }
        poster.dispatchEvent(new Event('load'));

        expect(poster.classList.contains('is-picture-waiting')).toBe(false);
    });
});
