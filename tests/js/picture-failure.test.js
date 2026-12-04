/**
 * Tests for the one rule that keeps every failed picture from showing the browser's broken
 * picture icon and its alt text.
 *
 * Mirrors: web/assets/js/app/picture-failure.js
 */

import {readFileSync} from 'node:fs';
import {afterEach, describe, expect, it} from 'vitest';
import {installPictureFailure, PICTURE_FAILED, sweepFailedPictures} from 'app/picture-failure';

installPictureFailure();

/**
 * @param {string} html
 * @returns {HTMLImageElement}
 */
function mount(html) {
    document.body.innerHTML = html;

    return /** @type {HTMLImageElement} */ (document.querySelector('img'));
}

/**
 * Makes an image read as the browser reads one whose load has ended, with a decode that
 * succeeds or fails as given.
 *
 * @param {HTMLImageElement} image
 * @param {{width: number, decodes: boolean}} state
 */
function settle(image, {width, decodes}) {
    Object.defineProperty(image, 'complete', {configurable: true, get: () => true});
    Object.defineProperty(image, 'naturalWidth', {configurable: true, get: () => width});
    image.decode = () => (decodes ? Promise.resolve() : Promise.reject(new Error('EncodingError')));
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('a picture whose load failed', () => {
    it('is hidden, whatever its address, so neither the broken picture icon nor its alt text shows', () => {
        for (const source of ['/assets/img/tmdb-attribution.svg', '/ui/provider-match/poster?service=tmdb&path=%2Fa.jpg', 'http://127.0.0.1:1/none.png']) {
            const image = mount(`<span class="frame"><img src="${source}" alt="TMDB"></span>`);

            image.dispatchEvent(new Event('error'));

            expect(image.classList.contains(PICTURE_FAILED)).toBe(true);
        }
    });

    it('keeps its alt text on the element, so a screen reader still hears the name', () => {
        const image = mount('<img src="/assets/img/tmdb-attribution.svg" alt="TMDB">');

        image.dispatchEvent(new Event('error'));

        expect(image.getAttribute('alt')).toBe('TMDB');
        expect(image.isConnected).toBe(true);
    });

    it('shows again when a later address loads, which is a try or a fallback', () => {
        const image = mount('<img src="/media/4/artwork?type=poster" alt="">');
        image.dispatchEvent(new Event('error'));

        image.src = '/media/4/artwork?type=poster&retry=1';
        image.dispatchEvent(new Event('load'));

        expect(image.classList.contains(PICTURE_FAILED)).toBe(false);
    });

    it('stays hidden while a fallback its own action set is still on its way', () => {
        const image = mount('<img src="/a.jpg" alt="" data-fallback-src="/b.jpg">');
        // An action of the page that runs after this rule and moves the picture to its fallback.
        image.addEventListener('error', () => {
            image.src = String(image.dataset.fallbackSrc);
        });

        image.dispatchEvent(new Event('error'));

        expect(image.getAttribute('src')).toBe('/b.jpg');
        expect(image.classList.contains(PICTURE_FAILED)).toBe(true);
    });

    it('leaves an error that is not a picture alone', () => {
        document.body.innerHTML = '<video src="/a.mp4"></video>';
        const video = /** @type {HTMLElement} */ (document.querySelector('video'));

        video.dispatchEvent(new Event('error'));

        expect(video.classList.contains(PICTURE_FAILED)).toBe(false);
    });
});

describe('a picture that failed before the rule was installed', () => {
    it('is found and hidden, and its own action is told, as if it had just failed', async () => {
        const image = mount('<img src="/assets/img/missing.svg" alt="">');
        settle(image, {width: 0, decodes: false});
        let told = 0;
        image.addEventListener('error', () => told++);

        await sweepFailedPictures(document);

        expect(image.classList.contains(PICTURE_FAILED)).toBe(true);
        expect(told).toBe(1);
    });

    it('is not taken for one when it loaded, even with no size of its own, as an SVG may have', async () => {
        const image = mount('<img src="/assets/img/logo.svg" alt="">');
        settle(image, {width: 0, decodes: true});

        await sweepFailedPictures(document);

        expect(image.classList.contains(PICTURE_FAILED)).toBe(false);
    });

    it('leaves a picture still loading, and one with no address, to the listener', async () => {
        document.body.innerHTML = '<img src="/slow.jpg" alt=""><img alt="">';
        const [loading, empty] = /** @type {HTMLImageElement[]} */ ([...document.querySelectorAll('img')]);
        Object.defineProperty(loading, 'complete', {get: () => false});
        settle(empty, {width: 0, decodes: false});

        await sweepFailedPictures(document);

        expect(loading.classList.contains(PICTURE_FAILED)).toBe(false);
        expect(empty.classList.contains(PICTURE_FAILED)).toBe(false);
    });
});

describe('the stylesheet', () => {
    it('hides a failed picture in the last layer, so no component rule shows it again', () => {
        const css = readFileSync('web/assets/css/app/interaction-states.css', 'utf8');

        expect(css).toMatch(/img\.is-picture-failed\s*\{[^}]*opacity:\s*0/);
    });

    it('is installed by main.js', () => {
        const main = readFileSync('web/assets/js/app/main.js', 'utf8');

        expect(main).toMatch(/installPictureFailure\(\)/);
    });
});
