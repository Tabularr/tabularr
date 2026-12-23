/**
 * Tests for preview-modals.js: the video player's window grows with the browser window to the
 * largest size at which the whole picture fits, at the picture's own shape, and follows the
 * browser window when it is resized.
 *
 * Mirrors: web/assets/js/app/preview-modals.js
 */

import {afterEach, describe, expect, it} from 'vitest';
import {fitViewerToPicture, pictureSize} from 'app/preview-modals';
import {moveVideoToWindow} from './support/player-window.js';

/** The header and the track bar above the picture, and the window's borders, in pixels. */
const CHROME = {chromeWidth: 2, chromeHeight: 90};

describe('pictureSize', () => {
    it.each([
        // A window of 3840 by 2160 gives a 16:9 picture far more than the old 1200 px.
        [3840, 2160, 16 / 9, 3371, 1896],
        [1920, 1080, 16 / 9, 1605, 903],
        [1280, 800, 16 / 9, 1147, 645],
        // A wide film is as wide as the window lets it be, and its height follows.
        [3840, 2160, 2.39, 3528, 1476],
        [1280, 800, 2.39, 1173, 491],
        // A 4:3 picture is as tall as the window lets it be.
        [3840, 2160, 4 / 3, 2528, 1896],
        [1280, 800, 4 / 3, 860, 645],
    ])('fits a picture in a window of %i by %i at shape %f', (windowWidth, windowHeight, aspect, width, height) => {
        const size = pictureSize({windowWidth, windowHeight, aspect, ...CHROME});

        expect(size).toEqual({width, height});
        // The player is as wide as the picture drawn at its height, to the pixel.
        expect(Math.abs(size.width - size.height * aspect)).toBeLessThan(1);
        expect(size.width + CHROME.chromeWidth).toBeLessThanOrEqual(windowWidth * 0.92);
        expect(size.height + CHROME.chromeHeight).toBeLessThanOrEqual(windowHeight * 0.92);
    });

    it('draws a picture of no known shape at 16:9', () => {
        expect(pictureSize({windowWidth: 1920, windowHeight: 1080, aspect: 0, ...CHROME}))
            .toEqual(pictureSize({windowWidth: 1920, windowHeight: 1080, aspect: 16 / 9, ...CHROME}));
    });
});

describe('fitViewerToPicture', () => {
    /** @type {() => void} */
    let stop = () => {};

    afterEach(() => {
        stop();
        document.body.innerHTML = '';
    });

    /**
     * A preview window whose header and bar take 90 px above a host of the given size, as a browser
     * lays it out, which jsdom does not.
     */
    function viewer() {
        const dialog = document.createElement('div');
        const body = document.createElement('div');
        body.innerHTML = '<div class="preview-shaka-host"><video></video></div>';
        dialog.appendChild(body);
        document.body.appendChild(dialog);
        const host = /** @type {HTMLElement} */ (body.querySelector('.preview-shaka-host'));
        const video = /** @type {HTMLVideoElement} */ (body.querySelector('video'));
        const px = (value) => Number.parseFloat(value || '0');
        Object.defineProperty(host, 'clientWidth', {get: () => px(dialog.style.getPropertyValue('--viewer-width')) - 2 || 1200});
        Object.defineProperty(host, 'offsetHeight', {get: () => px(dialog.style.getPropertyValue('--viewer-picture-height')) || 675});
        Object.defineProperty(dialog, 'offsetWidth', {get: () => host.clientWidth + 2});
        Object.defineProperty(dialog, 'offsetHeight', {configurable: true, get: () => host.offsetHeight + 90});

        return {dialog, body, video};
    }

    function resizeWindow(width, height) {
        Object.defineProperty(window, 'innerWidth', {configurable: true, value: width});
        Object.defineProperty(window, 'innerHeight', {configurable: true, value: height});
        window.dispatchEvent(new Event('resize'));
    }

    it('sizes the window to the picture and follows the browser window and the picture', () => {
        resizeWindow(3840, 2160);
        const {dialog, body, video} = viewer();

        stop = fitViewerToPicture(dialog, body);

        expect(dialog.style.getPropertyValue('--viewer-width')).toBe('3373px');
        expect(dialog.style.getPropertyValue('--viewer-picture-height')).toBe('1896px');

        Object.defineProperty(video, 'videoWidth', {configurable: true, value: 1920});
        Object.defineProperty(video, 'videoHeight', {configurable: true, value: 1440});
        video.dispatchEvent(new Event('loadedmetadata'));
        expect(dialog.style.getPropertyValue('--viewer-width')).toBe('2530px');

        resizeWindow(1280, 800);
        expect(dialog.style.getPropertyValue('--viewer-width')).toBe('862px');
        expect(dialog.style.getPropertyValue('--viewer-picture-height')).toBe('645px');
    });

    it('keeps the picture\'s own shape while the video plays in the Picture-in-Picture window', () => {
        resizeWindow(3840, 2160);
        const {dialog, body, video} = viewer();
        Object.defineProperty(video, 'videoWidth', {configurable: true, value: 1920});
        Object.defineProperty(video, 'videoHeight', {configurable: true, value: 1440});
        const {view} = moveVideoToWindow(video);
        stop = fitViewerToPicture(dialog, body);

        resizeWindow(1280, 800);

        expect(dialog.style.getPropertyValue('--viewer-width')).toBe('862px');
        expect(dialog.style.getPropertyValue('--viewer-picture-height')).toBe('645px');
        view.close();
    });

    /**
     * A preview window as a browser lays it out at its most: a 55 px header, a track bar that wraps
     * to 93 px in a window narrower than 500 px and is 38 px otherwise, and a window no taller than
     * 92% of the browser window, whose body scrolls what it cannot hold.
     */
    function cappedViewer() {
        const {dialog, body, video} = viewer();
        const host = /** @type {HTMLElement} */ (body.querySelector('.preview-shaka-host'));
        const bar = () => (host.clientWidth < 500 ? 93 : 38);
        const content = () => 55 + bar() + host.offsetHeight;
        const shown = () => Math.min(content(), Math.floor(window.innerHeight * 0.92));
        Object.defineProperty(dialog, 'offsetHeight', {get: shown});
        Object.defineProperty(body, 'clientHeight', {get: () => shown() - 55});
        Object.defineProperty(body, 'scrollHeight', {get: () => bar() + host.offsetHeight});

        return {dialog, body, video};
    }

    it('counts a track bar that wraps in a narrow window, so a portrait picture fits with nothing to scroll', () => {
        resizeWindow(1280, 800);
        const {dialog, body, video} = cappedViewer();
        Object.defineProperty(video, 'videoWidth', {configurable: true, value: 1080});
        Object.defineProperty(video, 'videoHeight', {configurable: true, value: 1920});

        stop = fitViewerToPicture(dialog, body);

        expect(body.scrollHeight).toBeLessThanOrEqual(body.clientHeight);
        expect(dialog.style.getPropertyValue('--viewer-picture-height')).toBe('586px');
        expect(dialog.style.getPropertyValue('--viewer-width')).toBe('332px');
    });

    it('stops following the browser window once the preview closes', () => {
        resizeWindow(1920, 1080);
        const {dialog, body} = viewer();
        fitViewerToPicture(dialog, body)();

        resizeWindow(3840, 2160);

        expect(dialog.style.getPropertyValue('--viewer-width')).toBe('1607px');
    });
});
