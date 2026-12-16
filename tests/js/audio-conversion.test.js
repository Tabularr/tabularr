/**
 * Tests for audio-conversion.js: an audio file the browser cannot decode plays converted.
 *
 * Mirrors: web/assets/js/app/audio-conversion.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/csrf', () => ({
    csrfToken: () => 'test-csrf',
    postForm: vi.fn(() => Promise.resolve({ok: true})),
    postFormBeacon: vi.fn(() => true),
    postJson: vi.fn(() => Promise.resolve({ok: true})),
}));
vi.mock('app/player-runtime', () => ({ensurePlayerRuntime: vi.fn(() => Promise.resolve())}));

import {postFormBeacon} from 'app/csrf';
import {convertAudioInto} from 'app/audio-conversion';

/** A shaka stand-in that records what each player was attached to and loaded. */
function installFakeShaka() {
    const players = [];
    globalThis.shaka = {
        polyfill: {installAll: vi.fn()},
        Player: class {
            static isBrowserSupported() {
                return true;
            }

            constructor() {
                this.loads = [];
                this.attached = null;
                this.destroyed = false;
                players.push(this);
            }

            attach(media) {
                this.attached = media;
                return Promise.resolve();
            }

            getNetworkingEngine() {
                return {registerResponseFilter: () => undefined};
            }

            addEventListener() {
            }

            configure() {
            }

            load(url, start, mime) {
                this.loads.push({url, start, mime});
                return Promise.resolve();
            }

            unload() {
                return Promise.resolve();
            }

            destroy() {
                this.destroyed = true;
            }
        },
    };

    return players;
}

const beacons = () => vi.mocked(postFormBeacon).mock.calls.map(([url]) => String(url));

describe('convertAudioInto()', () => {
    /** @type {Array<*>} */
    let players;

    beforeEach(() => {
        players = installFakeShaka();
        vi.mocked(postFormBeacon).mockClear();
    });

    afterEach(() => {
        delete globalThis.shaka;
        vi.unstubAllGlobals();
    });

    it('starts the encode, then plays the converted stream in the element it is given', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true})})));
        const media = document.createElement('audio');

        const conversion = convertAudioInto(media, {fileBase: '/ui/trash-copies/12', audioIndex: 0});

        expect(await conversion.ready).toBe(true);
        expect(String(vi.mocked(fetch).mock.calls[0][0])).toMatch(/^\/ui\/trash-copies\/12\/hls\/0\/probe\?sid=[a-z0-9]+-1&_csrf=test-csrf$/);
        expect(players[0].attached).toBe(media);
        expect(players[0].loads[0].url).toMatch(/^\/ui\/trash-copies\/12\/hls\/0\/playlist\.m3u8\?sid=[a-z0-9]+-1&_csrf=test-csrf$/);
        expect(players[0].loads[0].mime).toBe('application/vnd.apple.mpegurl');
        conversion.destroy();
    });

    it('stops the encode when it is closed, once', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true})})));
        const conversion = convertAudioInto(document.createElement('audio'), {fileBase: '/ui/staged/3/outputs/0', audioIndex: 0});
        await conversion.ready;

        conversion.destroy();
        conversion.destroy();

        expect(beacons()).toHaveLength(1);
        expect(beacons()[0]).toMatch(/^\/ui\/staged\/3\/outputs\/0\/hls\/0\/stop\?sid=[a-z0-9]+-1$/);
        expect(players[0].destroyed).toBe(true);
    });

    it('stops the encode when the page goes away', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true})})));
        const conversion = convertAudioInto(document.createElement('audio'), {fileBase: '/ui/files/5', audioIndex: 1});
        await conversion.ready;

        window.dispatchEvent(new Event('pagehide'));

        expect(beacons()[0]).toMatch(/^\/ui\/files\/5\/hls\/1\/stop\?sid=/);
        conversion.destroy();
    });

    it('says why when the server could not start the encode', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
            ok: false,
            status: 404,
            json: () => Promise.resolve({ok: false, error: {code: 'not_found', message: 'This staged output is no longer waiting.'}}),
        })));

        const conversion = convertAudioInto(document.createElement('audio'), {fileBase: '/ui/staged/3/outputs/0', audioIndex: 0});

        expect(await conversion.ready).toBe(false);
        expect(conversion.failure()).toBe('This staged output is no longer waiting.');
        expect(players).toHaveLength(0);
        conversion.destroy();
    });

    it('loads nothing when it is closed before the encode is ready', async () => {
        let answerProbe = () => {};
        vi.stubGlobal('fetch', vi.fn(() => new Promise((resolve) => {
            answerProbe = () => resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true})});
        })));

        const conversion = convertAudioInto(document.createElement('audio'), {fileBase: '/ui/files/5', audioIndex: 0});
        await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
        conversion.destroy();
        answerProbe();

        expect(await conversion.ready).toBe(false);
        expect(players).toHaveLength(0);
        expect(conversion.failure()).toBe('');
    });
});
