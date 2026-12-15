/**
 * Tests for the picture that is asked for again while the server fetches another one.
 *
 * Mirrors: web/assets/js/app/picture-retry.js
 */

import {readFileSync} from 'node:fs';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {askPictureAgain, PICTURE_RETRIES, PICTURE_WAITING} from 'app/picture-retry';

/** @param {string} source */
function mountImage(source) {
    document.body.innerHTML = `<span class="frame"><img src="${source}" alt="Poster for Show"></span>`;

    return /** @type {HTMLImageElement} */ (document.querySelector('img'));
}

beforeEach(() => vi.useFakeTimers());
afterEach(() => {
    vi.useRealTimers();
    document.body.innerHTML = '';
});

describe('askPictureAgain', () => {
    it('hides a picture from its failed answer until the next try has loaded', () => {
        const image = mountImage('/media/9/artwork?type=poster');

        expect(askPictureAgain(image)).toBe(true);
        expect(image.classList.contains(PICTURE_WAITING)).toBe(true);

        vi.runOnlyPendingTimers();
        expect(image.getAttribute('src')).toBe('/media/9/artwork?type=poster&retry=1');
        expect(image.classList.contains(PICTURE_WAITING)).toBe(true);

        image.dispatchEvent(new Event('load'));
        expect(image.classList.contains(PICTURE_WAITING)).toBe(false);
    });

    it('keeps the picture hidden through every try until one loads', () => {
        const image = mountImage('/people/8/photo');

        for (let attempt = 1; attempt <= PICTURE_RETRIES; attempt++) {
            expect(askPictureAgain(image)).toBe(true);
            vi.runOnlyPendingTimers();
            expect(image.getAttribute('src')).toBe(`/people/8/photo?retry=${attempt}`);
            expect(image.classList.contains(PICTURE_WAITING)).toBe(true);
        }
        image.dispatchEvent(new Event('load'));

        expect(image.classList.contains(PICTURE_WAITING)).toBe(false);
    });

    it('says when the tries are spent and leaves the picture hidden for its fallback to load', () => {
        const image = mountImage('/media/9/artwork?type=poster&season=2');
        for (let attempt = 0; attempt < PICTURE_RETRIES; attempt++) {
            askPictureAgain(image);
            vi.runOnlyPendingTimers();
        }

        expect(askPictureAgain(image)).toBe(false);
        expect(image.classList.contains(PICTURE_WAITING)).toBe(true);

        image.src = '/media/9/artwork?type=poster';
        expect(askPictureAgain(image)).toBe(true);
        vi.runOnlyPendingTimers();
        image.dispatchEvent(new Event('load'));
        expect(image.classList.contains(PICTURE_WAITING)).toBe(false);
    });

    it('leaves another picture alone that took the image while the old one waited for its try', () => {
        const image = mountImage('/media/9/artwork?type=fanart');
        askPictureAgain(image);

        // The panel was drawn again meanwhile, and the same image now shows another title's picture.
        image.setAttribute('src', '/media/4/artwork?type=poster');
        vi.runOnlyPendingTimers();

        expect(image.getAttribute('src')).toBe('/media/4/artwork?type=poster');
    });

    it('never asks again for a picture that is not one of the server\'s artwork or photos', () => {
        const image = mountImage('/assets/img/title-header-placeholder.jpg');

        expect(askPictureAgain(image)).toBe(false);
        expect(image.classList.contains(PICTURE_WAITING)).toBe(false);
    });

    it('hides the pictures that show the same one, and hands them the try that loaded', () => {
        document.body.innerHTML = `<img class="main" src="/media/9/artwork?type=poster" alt="">
            <img class="enlarged" src="/media/9/artwork?type=poster" alt="">`;
        const image = /** @type {HTMLImageElement} */ (document.querySelector('.main'));
        const enlarged = /** @type {HTMLImageElement} */ (document.querySelector('.enlarged'));

        askPictureAgain(image, {alongside: [enlarged]});
        expect(enlarged.classList.contains(PICTURE_WAITING)).toBe(true);
        vi.runOnlyPendingTimers();
        expect(enlarged.getAttribute('src')).toBe('/media/9/artwork?type=poster');

        image.dispatchEvent(new Event('load'));
        expect(enlarged.getAttribute('src')).toBe('/media/9/artwork?type=poster&retry=1');
        expect(enlarged.classList.contains(PICTURE_WAITING)).toBe(false);
    });

    it('tells the page the address that loaded, once it has loaded', () => {
        const image = mountImage('/media/9/artwork?type=fanart');
        const loaded = vi.fn();

        askPictureAgain(image, {loaded});
        vi.runOnlyPendingTimers();
        expect(loaded).not.toHaveBeenCalled();

        image.dispatchEvent(new Event('load'));
        expect(loaded).toHaveBeenCalledWith('/media/9/artwork?type=fanart&retry=1');
    });

    it('asks nothing more of a picture that left the page', () => {
        const image = mountImage('/media/9/artwork?type=poster');

        askPictureAgain(image);
        image.remove();
        vi.runOnlyPendingTimers();

        expect(image.getAttribute('src')).toBe('/media/9/artwork?type=poster');
    });

    it('hides a waiting picture with its alt text and keeps its place in the frame', () => {
        const css = readFileSync('web/assets/css/app/interaction-states.css', 'utf8');

        expect(css.match(/img\.is-picture-waiting \{([^}]*)\}/)?.[1]).toContain('visibility: hidden;');
    });
});
