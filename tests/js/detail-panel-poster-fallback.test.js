/**
 * Tests for the detail band's poster fallback, in a file of its own so the delegated error
 * listener is installed once and each error runs the action once.
 *
 * Mirrors: web/assets/js/app/detail-panel.js
 */

import { describe, it, expect, vi } from 'vitest';
import 'app/detail-panel';
import {installActionDelegation} from 'app/actions';
import {iconHtml} from 'app/icons';

/**
 * Fails an image as a picture that is not there: the panel asks again twice, and the third
 * error falls back.
 *
 * @param {Element} image
 */
function failFully(image) {
    vi.useFakeTimers();
    try {
        for (let attempt = 0; attempt < 3; attempt++) {
            image.dispatchEvent(new Event('error'));
            vi.runOnlyPendingTimers();
        }
    } finally {
        vi.useRealTimers();
    }
}

vi.mock('app/media-grid', () => ({getMediaGrid: () => null, onMediaGrid: () => () => {}}));

installActionDelegation();

describe('detail band poster fallback', () => {
    it('keeps the poster and its enlarged copy hidden while it waits, and shows both once a try loads', () => {
        vi.useFakeTimers();
        try {
            document.body.innerHTML = `<div class="media-panel-poster"><span class="chip-tooltip-host">
                <img class="media-detail__poster-image" src="/media/9/artwork?type=poster"
                     data-action-error="detail-panel.poster-fallback" alt="Poster for Show">
                <span class="chip-tooltip"><img class="chip-tooltip-image" src="/media/9/artwork?type=poster" alt=""></span>
            </span></div>`;
            const poster = /** @type {HTMLImageElement} */ (document.querySelector('.media-detail__poster-image'));
            const enlarged = /** @type {HTMLImageElement} */ (document.querySelector('.chip-tooltip-image'));

            poster.dispatchEvent(new Event('error'));
            expect(poster.classList.contains('is-picture-waiting')).toBe(true);
            expect(enlarged.classList.contains('is-picture-waiting')).toBe(true);

            vi.runOnlyPendingTimers();
            poster.dispatchEvent(new Event('load'));
            expect(poster.classList.contains('is-picture-waiting')).toBe(false);
            expect(enlarged.classList.contains('is-picture-waiting')).toBe(false);
            expect(enlarged.getAttribute('src')).toBe('/media/9/artwork?type=poster&retry=1');
        } finally {
            vi.useRealTimers();
        }
    });

    it('falls a season poster back to the title poster once, then to the empty frame', () => {
        document.body.innerHTML = `<div class="media-panel-poster"><span class="chip-tooltip-host">
            <img class="media-detail__poster-image" src="/media/9/artwork?type=poster&amp;season=2"
                 data-action-error="detail-panel.poster-fallback" data-fallback-src="/media/9/artwork?type=poster" alt="">
            <span class="chip-tooltip"><img class="chip-tooltip-image" src="/media/9/artwork?type=poster&amp;season=2" alt=""></span>
        </span></div>`;
        const poster = /** @type {HTMLImageElement} */ (document.querySelector('.media-detail__poster-image'));

        failFully(poster);
        expect(poster.getAttribute('src')).toBe('/media/9/artwork?type=poster');
        expect(document.querySelector('.chip-tooltip-image')?.getAttribute('src')).toBe('/media/9/artwork?type=poster');
        expect(poster.hasAttribute('data-fallback-src')).toBe(false);

        failFully(poster);
        expect(document.querySelector('.media-panel-poster')?.classList.contains('media-panel-poster--empty')).toBe(true);
    });

    it('empties the frame of a poster with nothing to fall back to', () => {
        document.body.innerHTML = `<div class="media-panel-poster">
            <img src="/media/9/artwork?type=poster" data-action-error="detail-panel.poster-fallback" alt="">
        </div>`;

        failFully(document.querySelector('img'));
        expect(document.querySelector('.media-panel-poster')?.classList.contains('media-panel-poster--empty')).toBe(true);
    });

    it.each([
        ['media-panel-poster media-panel-poster--square', '', 'album-type'],
        ['media-panel-poster pm-poster', 'data-album', 'album-type'],
        ['media-panel-poster', '', 'title'],
    ])('draws a disc for an album and the title icon for any other: %s %s', (classes, attribute, icon) => {
        document.body.innerHTML = `<div class="${classes}" ${attribute}>
            <img src="/media/9/artwork?type=poster" data-action-error="detail-panel.poster-fallback" alt="">
        </div>`;

        failFully(document.querySelector('img'));
        expect(document.querySelector('.media-panel-poster')?.innerHTML).toBe(iconHtml(icon));
    });

    it("gives a Metadata Matches candidate's poster the empty look its frame names, at once", () => {
        document.body.innerHTML = `<span class="media-panel-poster pm-poster" data-empty-icon="review-matches">
            <img src="/ui/provider-match/poster?service=tmdb&amp;path=%2Fa.jpg" data-action-error="detail-panel.poster-fallback" alt="">
        </span>`;

        document.querySelector('img')?.dispatchEvent(new Event('error'));
        const frame = document.querySelector('.media-panel-poster');
        expect(frame?.classList.contains('media-panel-poster--empty')).toBe(true);
        expect(frame?.innerHTML).toBe(iconHtml('review-matches'));
        expect(frame?.getAttribute('aria-hidden')).toBe('true');
    });
});
