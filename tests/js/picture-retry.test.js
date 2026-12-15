/**
 * Tests for the picture that is asked for again while the server fetches another one.
 *
 * Mirrors: web/assets/js/app/picture-retry.js
 */

import {readFileSync} from 'node:fs';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {ASKED_AT_ONCE, BUSY_RETRY_MAX_MS, askPictureAgain, forgetAskedPictures, PICTURE_WAITING} from 'app/picture-retry';

/**
 * Every request the page made to the server, answered by the test. A read of the browser's cache
 * is answered at once with what `kept` holds for the address, and fails when it holds nothing.
 *
 * `lose` ends the request without an answer, as a server that is starting again does.
 *
 * @type {Array<{url: string, signal: AbortSignal, answer: (status: number) => Promise<void>, lose: () => Promise<void>}>}
 */
let asked = [];

/** @type {Map<string, number>} the status the browser kept for each address */
let kept = new Map();

const flush = async () => {
    for (let i = 0; i < 12; i++) {
        await Promise.resolve();
    }
};

/** @param {string} source */
function mountImage(source) {
    document.body.innerHTML = `<span class="frame"><img src="${source}" alt="Poster for Show"></span>`;

    return /** @type {HTMLImageElement} */ (document.querySelector('img'));
}

/**
 * Says an image failed and asks for it again, as a page's error action does, and records the
 * fallback the action would run on false.
 *
 * @param {HTMLImageElement} image
 * @param {import('app/picture-retry').PictureAgainOptions} [options]
 */
function listenLikeAPage(image, options) {
    const fellBack = vi.fn();
    image.addEventListener('error', () => {
        if (!askPictureAgain(image, options)) {
            fellBack();
        }
    });
    return fellBack;
}

beforeEach(() => {
    asked = [];
    kept = new Map();
    vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout', 'performance']});
    vi.stubGlobal('fetch', (/** @type {string} */ url, /** @type {RequestInit} */ init) => {
        if (init.cache === 'only-if-cached') {
            const status = kept.get(url);
            return status === undefined
                ? Promise.reject(new TypeError('Nothing kept.'))
                : Promise.resolve({status, ok: status >= 200 && status < 300});
        }
        return new Promise((resolve, reject) => {
            const signal = /** @type {AbortSignal} */ (init.signal);
            signal.addEventListener('abort', () => reject(new DOMException('gone', 'AbortError')));
            asked.push({url, signal, answer: async (status) => {
                resolve({status, ok: status >= 200 && status < 300, arrayBuffer: () => Promise.resolve(new ArrayBuffer(1))});
                await flush();
            }, lose: async () => {
                reject(new TypeError('Failed to fetch'));
                await flush();
            }});
        });
    });
});

afterEach(() => {
    forgetAskedPictures();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('askPictureAgain', () => {
    it('keeps asking while the server is busy, and shows the picture once it is sent', async () => {
        const image = mountImage('/media/9/artwork?type=poster');
        const fellBack = listenLikeAPage(image);

        image.dispatchEvent(new Event('error'));
        await flush();
        expect(image.classList.contains(PICTURE_WAITING)).toBe(true);

        for (let busy = 1; busy <= 6; busy++) {
            expect(asked).toHaveLength(busy);
            expect(asked[busy - 1].url).toBe(`/media/9/artwork?type=poster&retry=${busy}`);
            await asked[busy - 1].answer(503);
            vi.advanceTimersByTime(BUSY_RETRY_MAX_MS * 1.25);
            await flush();
        }
        expect(fellBack).not.toHaveBeenCalled();
        expect(image.getAttribute('src')).toBe('/media/9/artwork?type=poster');

        await asked[6].answer(200);
        expect(image.getAttribute('src')).toBe('/media/9/artwork?type=poster&retry=7');
        expect(image.classList.contains(PICTURE_WAITING)).toBe(true);

        image.dispatchEvent(new Event('load'));
        expect(image.classList.contains(PICTURE_WAITING)).toBe(false);
        expect(fellBack).not.toHaveBeenCalled();
    });

    it('waits longer after each busy answer, up to the most', async () => {
        const image = mountImage('/people/8/photo');
        listenLikeAPage(image);
        image.dispatchEvent(new Event('error'));
        await flush();

        const waits = [];
        for (let busy = 0; busy < 5; busy++) {
            const before = performance.now();
            await asked[busy].answer(503);
            while (asked.length === busy + 1) {
                vi.advanceTimersByTime(100);
                await flush();
            }
            waits.push(performance.now() - before);
        }

        expect(waits[1]).toBeGreaterThan(waits[0]);
        expect(waits[2]).toBeGreaterThan(waits[1]);
        expect(Math.max(...waits)).toBeLessThanOrEqual(BUSY_RETRY_MAX_MS * 1.25 + 100);
    });

    it('falls back at once on a 404 the server sends', async () => {
        const image = mountImage('/media/9/artwork?type=poster&season=2');
        const fellBack = listenLikeAPage(image);

        image.dispatchEvent(new Event('error'));
        await flush();
        await asked[0].answer(404);

        expect(fellBack).toHaveBeenCalledTimes(1);
        expect(asked).toHaveLength(1);
        expect(image.classList.contains(PICTURE_WAITING)).toBe(true);
    });

    it('asks again when the server gave no answer, and for no other picture until the wait is over', async () => {
        document.body.innerHTML = [1, 2].map((id) => `<img src="/media/${id}/artwork?type=poster" alt="">`).join('');
        const images = /** @type {HTMLImageElement[]} */ ([...document.querySelectorAll('img')]);
        const fellBack = images.map((image) => listenLikeAPage(image));
        images.forEach((image) => image.dispatchEvent(new Event('error')));
        await flush();

        await asked[0].lose();
        expect(asked).toHaveLength(1);
        vi.advanceTimersByTime(BUSY_RETRY_MAX_MS * 1.25);
        await flush();
        // A proxy in front of the server says the same in its own way.
        await asked[1].answer(502);
        expect(asked).toHaveLength(2);
        expect(images.every((image) => image.classList.contains(PICTURE_WAITING))).toBe(true);

        vi.advanceTimersByTime(BUSY_RETRY_MAX_MS * 1.25);
        await flush();
        await asked[2].answer(200);
        await asked[3].answer(200);
        expect(images.map((image) => image.getAttribute('src'))).toEqual([
            '/media/1/artwork?type=poster&retry=3',
            '/media/2/artwork?type=poster&retry=1',
        ]);
        fellBack.forEach((fallback) => expect(fallback).not.toHaveBeenCalled());
    });

    it('falls back without asking the server when the browser kept a 404', async () => {
        kept.set('/media/9/artwork?type=poster', 404);
        const image = mountImage('/media/9/artwork?type=poster');
        const fellBack = listenLikeAPage(image);

        image.dispatchEvent(new Event('error'));
        await flush();

        expect(fellBack).toHaveBeenCalledTimes(1);
        expect(asked).toHaveLength(0);
    });

    it('falls back when a picture the server sent cannot be shown', async () => {
        const image = mountImage('/media/9/artwork?type=poster');
        const fellBack = listenLikeAPage(image);
        image.dispatchEvent(new Event('error'));
        await flush();
        await asked[0].answer(200);

        image.dispatchEvent(new Event('error'));

        expect(fellBack).toHaveBeenCalledTimes(1);
        expect(asked).toHaveLength(1);
    });

    it('asks afresh for the fallback that takes the picture\'s place', async () => {
        const image = mountImage('/media/9/artwork?type=poster&season=2');
        image.addEventListener('error', () => {
            if (!askPictureAgain(image)) {
                image.src = '/media/9/artwork?type=poster';
            }
        });
        image.dispatchEvent(new Event('error'));
        await flush();
        await asked[0].answer(404);
        image.dispatchEvent(new Event('error'));
        await flush();

        expect(asked[1].url).toBe('/media/9/artwork?type=poster&retry=1');
        await asked[1].answer(200);
        image.dispatchEvent(new Event('load'));
        expect(image.classList.contains(PICTURE_WAITING)).toBe(false);
    });

    it('asks the server for one picture at a time, in the order they failed', async () => {
        document.body.innerHTML = [1, 2, 3, 4].map((id) => `<img src="/media/${id}/artwork?type=poster" alt="">`).join('');
        const images = /** @type {HTMLImageElement[]} */ ([...document.querySelectorAll('img')]);
        images.forEach((image) => listenLikeAPage(image));

        images.forEach((image) => image.dispatchEvent(new Event('error')));
        await flush();
        expect(asked).toHaveLength(ASKED_AT_ONCE);

        await asked[0].answer(200);
        expect(asked).toHaveLength(2);
        expect(asked[1].url).toBe('/media/2/artwork?type=poster&retry=1');
        await asked[1].answer(503);
        expect(asked[2].url).toBe('/media/3/artwork?type=poster&retry=1');
    });

    it('stops asking for a picture that left the page', async () => {
        const image = mountImage('/media/9/artwork?type=poster');
        const fellBack = listenLikeAPage(image);
        image.dispatchEvent(new Event('error'));
        await flush();
        await asked[0].answer(503);

        image.remove();
        vi.advanceTimersByTime(BUSY_RETRY_MAX_MS * 2);
        await flush();

        expect(asked).toHaveLength(1);
        expect(fellBack).not.toHaveBeenCalled();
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

    it('hides the pictures that show the same one, and hands them the try that loaded', async () => {
        document.body.innerHTML = `<img class="main" src="/media/9/artwork?type=poster" alt="">
            <img class="enlarged" src="/media/9/artwork?type=poster" alt="">`;
        const image = /** @type {HTMLImageElement} */ (document.querySelector('.main'));
        const enlarged = /** @type {HTMLImageElement} */ (document.querySelector('.enlarged'));

        askPictureAgain(image, {alongside: [enlarged]});
        expect(enlarged.classList.contains(PICTURE_WAITING)).toBe(true);
        await flush();
        await asked[0].answer(200);
        expect(enlarged.getAttribute('src')).toBe('/media/9/artwork?type=poster');

        image.dispatchEvent(new Event('load'));
        expect(enlarged.getAttribute('src')).toBe('/media/9/artwork?type=poster&retry=1');
        expect(enlarged.classList.contains(PICTURE_WAITING)).toBe(false);
    });

    it('tells the page the address that loaded, once it has loaded', async () => {
        const image = mountImage('/media/9/artwork?type=fanart');
        const loaded = vi.fn();

        askPictureAgain(image, {loaded});
        await flush();
        await asked[0].answer(200);
        expect(loaded).not.toHaveBeenCalled();

        image.dispatchEvent(new Event('load'));
        expect(loaded).toHaveBeenCalledWith('/media/9/artwork?type=fanart&retry=1');
    });

    it('hides a waiting picture with its alt text and keeps its place in the frame', () => {
        const css = readFileSync('web/assets/css/app/interaction-states.css', 'utf8');

        expect(css.match(/img\.is-picture-waiting \{([^}]*)\}/)?.[1]).toContain('visibility: hidden;');
    });
});
