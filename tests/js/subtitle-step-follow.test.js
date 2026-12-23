/**
 * The Edit step follows the video: while it plays, the playhead stays at the center of the waveform
 * and the sound moves under it, the list keeps the cue being spoken at its center, and that cue
 * carries a playing mark, which is never the selection. Following stops when a person moves the
 * waveform or the list, until the next Play or a move of the video, holds still while a person
 * drags a box or types in a row, and scrolls nothing while Auto Scroll is off.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';

const player = {
    /** @type {HTMLVideoElement} */
    video: /** @type {any} */ ({currentTime: 0}),
    seek: vi.fn((seconds) => {
        player.video.currentTime = seconds;
        player.video.dispatchEvent?.(new Event('seeking'));
        player.video.dispatchEvent?.(new Event('seeked'));
    }),
    play: vi.fn(),
};

vi.mock('app/subtitle-step-player', () => ({stepPlayer: () => player, showVideo: () => {}, useSubtitles: () => {}}));
vi.mock('app/mercure-stream', () => ({
    addMercureTopicsFromUrl: vi.fn(),
    onMercureEvent: vi.fn(() => vi.fn()),
    onMercureOpen: vi.fn(() => vi.fn()),
    removeMercureTopics: vi.fn(),
}));

// The Edit step asks for the window as it loads, so it is there before.
window.documentPictureInPicture = /** @type {any} */ (new EventTarget());
const {moveVideoToWindow} = await import('./support/player-window.js');
const {paintEdit, playingAt, resetEdit} = await import('app/subtitle-step-edit');
const {newClock, tellTime} = await import('app/subtitle-step-follow');
const {resetStrip} = await import('app/subtitle-step-waveform');
const {beginStep, setFocus} = await import('app/subtitle-step-table');
const {installActionDelegation} = await import('app/actions');

installActionDelegation();

/** The list shows 300 px under a 30 px head, and each row is 30 px tall. */
const ROW = 30;
const LIST = 330;

describe('the clock between two media events', () => {
    it('moves on smoothly while the video reports the same time, and takes the video\'s word within a moment', () => {
        const clock = newClock(1000, 0);
        expect(tellTime(clock, 20, 1000, 1, true)).toBeCloseTo(1020);
        expect(tellTime(clock, 40, 1000, 1, true)).toBeCloseTo(1040);

        // The video's next word is 10 ms ahead, so the clock closes in on it without a jump.
        const next = tellTime(clock, 60, 1070, 1, true);
        expect(next).toBeGreaterThan(1060);
        expect(next).toBeLessThan(1070);
    });

    it('follows the playback rate, jumps where the video jumped, and never runs on while the video waits for data', () => {
        const fast = newClock(0, 0);
        expect(tellTime(fast, 100, 0, 2, true)).toBeCloseTo(200);
        expect(tellTime(fast, 120, 90000, 2, true)).toBe(90000);

        const waiting = newClock(5000, 0);
        let told = 0;
        for (let now = 16; now < 2000; now += 16) {
            told = tellTime(waiting, now, 5000, 1, false);
        }
        expect(told).toBe(5000);
    });

    it('stops when the video\'s time stands still, and never goes back by a little', () => {
        const clock = newClock(5000, 0);
        let last = 5000;
        for (let now = 16; now < 2000; now += 16) {
            const told = tellTime(clock, now, 5000, 1, true);
            expect(told).toBeGreaterThanOrEqual(last);
            last = told;
        }
        expect(last).toBeLessThan(5300);
    });
});

describe('the cues being spoken', () => {
    const cues = [{start: 0, end: 5000}, {start: 1000, end: 2000}, {start: 2000, end: 3000}];

    it('names each cue on screen at a time, and none between two cues', () => {
        expect(playingAt(cues, 1500)).toEqual([0, 1]);
        expect(playingAt(cues, 2000)).toEqual([0, 2]);
        expect(playingAt(cues, 5000)).toEqual([]);
    });
});

describe('the step while the video plays', () => {
    /** @type {((now: number) => void)[]} */
    let frames;
    let now;

    beforeAll(() => {
        globalThis.ResizeObserver ??= class {
            observe() {}
            disconnect() {}
        };
        HTMLCanvasElement.prototype.getContext = () => null;
        HTMLElement.prototype.setPointerCapture ??= () => {};
    });

    beforeEach(() => {
        frames = [];
        now = 0;
        vi.stubGlobal('requestAnimationFrame', (run) => frames.push(run));
        vi.stubGlobal('cancelAnimationFrame', (id) => {
            if (id > 0 && frames[id - 1]) {
                frames[id - 1] = () => {};
            }
        });
        // Two minutes of sound.
        vi.stubGlobal('fetch', vi.fn(async (url) => String(url).includes('waveform') ? new Response(new Uint8Array(12000).fill(128), {status: 200}) : new Response('{"ok":true}')));
        player.seek.mockClear();
        player.play.mockClear();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.replaceChildren();
        resetEdit();
        resetStrip();
        beginStep('', []);
    });

    /** Runs the frames that wait, `ms` later. */
    function frame(ms = 16) {
        now += ms;
        const due = frames.splice(0);
        due.forEach((run) => run(now));
    }

    /** Runs half a second, in which a glide to a place ends and a playing video plays on. */
    function settle() {
        for (let i = 0; i < 30; i++) {
            player.video.currentTime += player.video.paused ? 0 : 0.016;
            frame();
        }
    }

    /** Forty cues, one every 3 seconds, each 2 seconds long, so a gap of a second stands between two. */
    const forty = Array.from({length: 40}, (_, i) => ({key: `k${i}`, start: i * 3000, end: i * 3000 + 2000, text: `Cue ${i + 1}`}));

    function panel(cues = forty, autoScroll = '1') {
        const root = document.createElement('div');
        root.id = 'subtitle-manager';
        root.dataset.autoScroll = autoScroll;
        root.innerHTML = '<div data-step-action="edit"><div data-step-layout data-video-size="small">'
            + '<script type="application/json" data-edit-cues data-key="external:1"></script><div data-edit-warnings></div>'
            + '<button type="button" data-action="subtitles.edit-undo"></button><button type="button" data-action="subtitles.edit-redo"></button>'
            + '<button type="button" data-action="subtitles.edit-delete"></button>'
            + '<button type="button" data-action="subtitles.edit-set-in"></button><button type="button" data-action="subtitles.edit-set-out"></button>'
            + '<button type="button" data-action="subtitles.edit-wave" data-edit-wave-toggle aria-pressed="false"><span data-edit-wave-label>Show Waveform</span></button>'
            + `<input type="checkbox" role="switch" data-auto-scroll-toggle data-action-change="subtitles.auto-scroll"${autoScroll === '1' ? ' checked' : ''}>`
            + '<div data-edit-wave data-video-id="42" data-language="en" hidden></div>'
            + '<div data-edit-table></div><div data-step-player><video></video></div></div></div>';
        root.querySelector('[data-edit-cues]').textContent = JSON.stringify(cues);
        document.body.append(root);
        const video = /** @type {HTMLVideoElement} */ (root.querySelector('video'));
        const state = {currentTime: 0, paused: true, readyState: 4, playbackRate: 1};
        for (const name of ['currentTime', 'paused', 'readyState', 'playbackRate']) {
            Object.defineProperty(video, name, {get: () => state[name], set: (value) => {
                state[name] = value;
            }, configurable: true});
        }
        player.video = video;
        beginStep('edit', ['external:1']);
        setFocus('external:1');
        paintEdit(root);
        measureList(root);
        return {root, video};
    }

    /** Gives the list and its rows the places a browser would lay them out at. */
    function measureList(root) {
        const list = root.querySelector('[data-edit-table]');
        let top = 0;
        const rows = () => list.querySelectorAll('[data-edit-row]').length;
        Object.defineProperty(list, 'scrollTop', {get: () => top, set: (value) => {
            top = Math.max(0, Math.min(value, Math.max(0, rows() * ROW + ROW - LIST)));
        }, configurable: true});
        Object.defineProperty(list, 'clientHeight', {get: () => LIST, configurable: true});
        Object.defineProperty(list, 'scrollHeight', {get: () => rows() * ROW + ROW, configurable: true});
        list.getBoundingClientRect = () => ({top: 0, bottom: LIST, height: LIST, left: 0, right: 900, width: 900});
        Object.defineProperty(list.querySelector('thead'), 'offsetHeight', {get: () => ROW, configurable: true});
        HTMLTableRowElement.prototype.getBoundingClientRect = function () {
            const at = ROW + Number(this.dataset.editRow) * ROW - top;
            return /** @type {DOMRect} */ ({top: at, bottom: at + ROW, height: ROW});
        };
    }

    async function showWave(root) {
        click(root.querySelector('[data-action="subtitles.edit-wave"]'));
        await vi.waitFor(() => expect(root.querySelector('[data-wave-cue]')).not.toBeNull());
        const view = root.querySelector('[data-wave-view]');
        Object.defineProperty(view, 'clientWidth', {value: 1200, configurable: true});
        view.getBoundingClientRect = () => ({left: 0, width: 1200, top: 0, height: 128, right: 1200, bottom: 128});
        key(view, '=');
        key(view, '-');
        key(view, 'ArrowLeft');
    }

    const click = (element, init = {}) => element.dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1, ...init}));
    const pointer = (element, type, init = {}) => element.dispatchEvent(new MouseEvent(type, {bubbles: true, cancelable: true, button: 0, buttons: type === 'pointerup' ? 0 : 1, ...init}));
    const key = (element, name, init = {}) => element.dispatchEvent(new KeyboardEvent('keydown', {key: name, bubbles: true, cancelable: true, ...init}));
    const wheel = (element, deltaY) => element.dispatchEvent(new WheelEvent('wheel', {deltaY, bubbles: true, cancelable: true}));
    const row = (root, index) => root.querySelector(`[data-edit-row="${index}"]`);
    const cell = (root, index) => row(root, index).querySelector('.sm-edit-measure');
    const box = (root, index) => root.querySelector(`[data-wave-cue="${index}"]`);
    const list = (root) => root.querySelector('[data-edit-table]');
    const marked = (root) => [...root.querySelectorAll('[data-edit-row].is-playing')].map((found) => Number(found.dataset.editRow));
    /** Where the list is scrolled to with a row at the center of the 300 px under the head. */
    const centered = (index) => Math.max(0, index * ROW - (LIST - ROW - ROW) / 2);

    /** How far the sound is shifted under the view, in pixels. */
    const shift = (root) => parseFloat(root.querySelector('[data-wave-track]').style.transform.slice('translateX('.length));
    /** The time at the left edge of the view, in seconds, from its own words. */
    const viewStart = (root) => {
        const [, hours, minutes, seconds] = /^(\d+):(\d+):([\d.]+) to/.exec(root.querySelector('[data-wave-range]').textContent);
        return Number(hours) * 3600 + Number(minutes) * 60 + Number(seconds);
    };

    function play(video, seconds) {
        video.currentTime = seconds;
        video.paused = false;
        video.dispatchEvent(new Event('play'));
    }

    /** Plays on for a time, a frame every 16 ms. */
    function playOn(video, ms) {
        for (let gone = 0; gone < ms; gone += 16) {
            video.currentTime += 0.016;
            frame();
        }
    }

    function pause(video) {
        video.paused = true;
        video.dispatchEvent(new Event('pause'));
    }

    it('keeps the playhead at the center of the waveform and moves the sound under it', async () => {
        const {root, video} = panel();
        await showWave(root);

        play(video, 60);
        playOn(video, 1500);
        pause(video);

        // 12 seconds show, so the view starts 6 seconds before the line.
        expect(viewStart(root)).toBeCloseTo(video.currentTime - 6, 1);
        expect(root.querySelector('[data-wave-playhead]').hidden).toBe(false);
        expect(parseFloat(root.querySelector('[data-wave-playhead]').style.transform.slice(11))).toBeCloseTo(600, -1);
    });

    it('follows a video that plays in the Picture-in-Picture window as it follows one in the page', async () => {
        const {root, video} = panel();
        await showWave(root);
        const {view} = moveVideoToWindow(video);

        play(video, 60);
        playOn(video, 1500);
        pause(video);

        expect(marked(root)).toEqual([20]);
        expect(viewStart(root)).toBeCloseTo(video.currentTime - 6, 1);
        expect(root.querySelector('[data-wave-playhead]').hidden).toBe(false);
        view.close();
        expect(root.contains(video)).toBe(true);
    });

    it('lets the line leave the center where the view can go no further, at the video\'s start and end', async () => {
        const {root, video} = panel();
        await showWave(root);

        play(video, 2);
        playOn(video, 500);
        expect(viewStart(root)).toBe(0);

        video.currentTime = 118;
        video.dispatchEvent(new Event('seeking'));
        settle();
        pause(video);
        expect(viewStart(root)).toBe(108);
    });

    it('keeps the cue being spoken at the center of the list, and stays where it is between two cues', () => {
        const {root, video} = panel();

        play(video, 60.5);
        settle();
        expect(list(root).scrollTop).toBeCloseTo(centered(20), 0);

        video.currentTime = 62.5;
        settle();
        expect(marked(root)).toEqual([]);
        expect(list(root).scrollTop).toBeCloseTo(centered(20), 0);

        video.currentTime = 63.1;
        settle();
        expect(marked(root)).toEqual([21]);
        expect(list(root).scrollTop).toBeCloseTo(centered(21), 0);
    });

    it('does not go back to a long cue when a shorter cue over it ends', () => {
        const cues = forty.map((cue) => ({...cue}));
        cues[10].end = 90000;
        const {root, video} = panel(cues);

        play(video, 60.5);
        settle();
        expect(marked(root)).toEqual([10, 20]);
        video.currentTime = 62.5;
        settle();

        expect(marked(root)).toEqual([10]);
        expect(list(root).scrollTop).toBeCloseTo(centered(20), 0);
    });

    it('marks the row and the box of each cue spoken, and never changes the selection or the cue a person is in', async () => {
        const cues = forty.map((cue) => ({...cue}));
        cues[19].end = 61500;
        const {root, video} = panel(cues);
        await showWave(root);
        click(cell(root, 3));

        play(video, 60.5);
        settle();

        expect(marked(root)).toEqual([19, 20]);
        expect([...root.querySelectorAll('[data-wave-cue].is-playing')].map((found) => found.dataset.waveCue)).toEqual(['19', '20']);
        expect([...root.querySelectorAll('[data-edit-row].is-selected')].map((found) => found.dataset.editRow)).toEqual(['3']);

        click(root.querySelector('[data-action="subtitles.edit-delete"]'));
        await new Promise((resolve) => setTimeout(resolve, 0));
        paintEdit(root);
        const texts = [...root.querySelectorAll('textarea')].map((text) => text.value);
        expect(texts).not.toContain('Cue 4');
        expect(texts).toContain('Cue 21');
        // The rows after the deleted one moved up by one, and the marks went with their cues.
        expect(marked(root)).toEqual([18, 19]);
    });

    it('keeps the cue being spoken at the center of the list when an undo brings rows back above it', async () => {
        const {root, video} = panel();
        [0, 1, 2].forEach((index) => click(cell(root, index), {ctrlKey: true}));
        click(root.querySelector('[data-action="subtitles.edit-delete"]'));
        /** @type {HTMLElement} */ (document.activeElement).blur();
        play(video, 60.1);
        settle();
        expect(marked(root)).toEqual([17]);
        expect(list(root).scrollTop).toBeCloseTo(centered(17), 0);

        click(root.querySelector('[data-action="subtitles.edit-undo"]'));
        await new Promise((resolve) => setTimeout(resolve, 0));
        settle();

        expect(marked(root)).toEqual([20]);
        expect(list(root).scrollTop).toBeCloseTo(centered(20), 0);
    });

    it('stops when a person scrolls the waveform, until the next Play', async () => {
        const {root, video} = panel();
        await showWave(root);
        play(video, 60);
        settle();

        wheel(root.querySelector('[data-wave-view]'), 600);
        const moved = viewStart(root);
        const scrolled = list(root).scrollTop;
        playOn(video, 4000);
        expect(viewStart(root)).toBe(moved);
        expect(list(root).scrollTop).toBe(scrolled);
        expect(marked(root)).toEqual([21]);

        pause(video);
        play(video, video.currentTime);
        settle();
        pause(video);
        expect(viewStart(root)).toBeCloseTo(video.currentTime - 6, 1);
    });

    it('stops when a person scrolls the list, and not when the list scrolled by itself', () => {
        const {root, video} = panel();
        play(video, 60);
        settle();
        list(root).dispatchEvent(new Event('scroll'));
        playOn(video, 3800);
        expect(list(root).scrollTop).toBeCloseTo(centered(21), 0);

        wheel(list(root), 60);
        list(root).scrollTop = 30;
        list(root).dispatchEvent(new Event('scroll'));
        playOn(video, 4000);

        expect(list(root).scrollTop).toBe(30);
    });

    it('stops when a person scrolls the list by a key or its scroll bar', () => {
        const {root, video} = panel();
        play(video, 60);
        settle();

        key(document.body, 'PageUp');
        list(root).scrollTop = 30;
        list(root).dispatchEvent(new Event('scroll'));
        playOn(video, 4000);
        expect(list(root).scrollTop).toBe(30);

        pause(video);
        play(video, 60);
        settle();
        expect(list(root).scrollTop).toBeCloseTo(centered(20), 0);
        pointer(list(root), 'pointerdown');
        list(root).scrollTop = 90;
        list(root).dispatchEvent(new Event('scroll'));
        pointer(document.body, 'pointerup');
        playOn(video, 4000);
        expect(list(root).scrollTop).toBe(90);
    });

    it('stops when a person scrolls the list by a key while it still glides to a row', () => {
        const {root, video} = panel();
        play(video, 60.5);
        settle();
        video.currentTime = 90.5;
        frame();
        frame();
        key(row(root, 20).querySelector('.sm-edit-play'), 'PageUp');
        // The browser moves the list before the frame and tells of the scroll after it.
        list(root).scrollTop -= 40;
        const left = list(root).scrollTop;
        frame();
        list(root).dispatchEvent(new Event('scroll'));
        settle();

        expect(list(root).scrollTop).toBe(left);
        pause(video);
    });

    it('goes on after a click that follows a scroll the browser made by itself, as to show the box a person types in', () => {
        const {root, video} = panel();
        play(video, 60);
        settle();
        pause(video);
        // Long after the last key or click, so the scroll is nobody's.
        const later = performance.now() + 10_000;
        vi.spyOn(performance, 'now').mockReturnValue(later);
        list(root).scrollTop += 70;
        list(root).dispatchEvent(new Event('scroll'));

        pointer(row(root, 20), 'pointerdown');
        pointer(document.body, 'pointerup');
        play(video, 60);
        settle();

        expect(list(root).scrollTop).toBeCloseTo(centered(20), 0);
        vi.restoreAllMocks();
        pause(video);
        pointer(document.body, 'pointerup');
    });

    it('comes to rest at a row whose center falls between two pixels, which a browser scrolls to neither of', () => {
        const {root, video} = panel();
        const held = list(root);
        let at = 0;
        let writes = 0;
        // A browser keeps whole pixels, and the row is 0.8 pixels further down than one.
        Object.defineProperty(held, 'scrollTop', {get: () => at, set: (value) => {
            writes++;
            at = Math.floor(value);
        }, configurable: true});
        vi.spyOn(HTMLTableRowElement.prototype, 'getBoundingClientRect').mockImplementation(function () {
            const top = ROW + Number(this.dataset.editRow) * ROW - at + 0.8;
            return /** @type {DOMRect} */ ({top, bottom: top + ROW, height: ROW});
        });
        play(video, 60.1);
        settle();
        expect(Math.abs(at - centered(20) - 0.8)).toBeLessThan(1);

        writes = 0;
        playOn(video, 320);
        expect(writes, 'a list at rest is not scrolled again in every frame').toBe(0);
        vi.restoreAllMocks();
        pause(video);
    });

    it('stops at a click that moves the view, and goes on after one that moves nothing', async () => {
        const {root, video} = panel();
        await showWave(root);
        play(video, 60);
        settle();

        // Cue 21 is wholly in view, so the click on its row moves nothing.
        click(cell(root, 20));
        playOn(video, 2000);
        pause(video);
        expect(viewStart(root)).toBeCloseTo(video.currentTime - 6, 1);

        play(video, 60);
        settle();
        click(cell(root, 35));
        expect(viewStart(root)).toBe(100);
        playOn(video, 2000);
        expect(viewStart(root)).toBe(100);
    });

    it('starts again when the video is moved, as by a click on the sound', async () => {
        const {root, video} = panel();
        await showWave(root);
        play(video, 60);
        settle();
        wheel(root.querySelector('[data-wave-view]'), 600);

        click(root.querySelector('[data-wave-view] canvas'), {clientX: 300});
        settle();
        pause(video);

        expect(viewStart(root)).toBeCloseTo(video.currentTime - 6, 1);
    });

    it('goes on as it was when the player loads its stream again by itself', async () => {
        const {root, video} = panel();
        await showWave(root);
        play(video, 60);
        settle();
        wheel(root.querySelector('[data-wave-view]'), 600);
        const moved = viewStart(root);

        video.paused = true;
        video.readyState = 0;
        video.currentTime = 0;
        video.dispatchEvent(new Event('emptied'));
        video.dispatchEvent(new Event('timeupdate'));
        video.readyState = 4;
        video.currentTime = 60.9;
        video.dispatchEvent(new Event('seeking'));
        play(video, 60.9);
        playOn(video, 1000);

        expect(viewStart(root)).toBe(moved);
    });

    it('scrolls nothing while a person types in a row, and goes on when the box is left', async () => {
        const {root, video} = panel();
        await showWave(root);
        play(video, 60);
        settle();
        const at = list(root).scrollTop;
        row(root, 20).querySelector('textarea').focus();
        const view = shift(root);

        playOn(video, 7000);
        expect(list(root).scrollTop).toBe(at);
        expect(shift(root)).toBeCloseTo(view, -0.5);
        expect(marked(root)).toEqual([22]);

        /** @type {HTMLElement} */ (document.activeElement).blur();
        settle();
        pause(video);
        expect(viewStart(root)).toBeCloseTo(video.currentTime - 6, 1);
        expect(list(root).scrollTop).toBeCloseTo(centered(22), 0);
    });

    it('scrolls nothing while a person drags a box', async () => {
        const {root, video} = panel();
        await showWave(root);
        play(video, 60);
        settle();
        const at = list(root).scrollTop;
        const boxes = root.querySelector('[data-wave-cues]');
        pointer(box(root, 20), 'pointerdown', {clientX: 620});
        pointer(boxes, 'pointermove', {clientX: 660});
        const view = shift(root);

        playOn(video, 4000);

        expect(shift(root)).toBeCloseTo(view, -0.5);
        expect(list(root).scrollTop).toBe(at);
        pointer(boxes, 'pointerup', {clientX: 660});
        settle();
        pause(video);
        expect(viewStart(root)).toBeCloseTo(video.currentTime - 6, 1);
    });

    it('brings the line and its cue into view when the paused video is moved out of view, and leaves a view that holds them', async () => {
        const {root, video} = panel();
        await showWave(root);
        const opened = viewStart(root);

        video.currentTime = 4;
        video.dispatchEvent(new Event('seeking'));
        expect(viewStart(root)).toBe(opened);
        expect(list(root).scrollTop).toBe(0);

        video.currentTime = 90.5;
        video.dispatchEvent(new Event('seeking'));
        expect(viewStart(root)).toBe(84.5);
        expect(marked(root)).toEqual([30]);
        expect(list(root).scrollTop).toBe(centered(30));
    });

    it('scrolls nothing with Auto Scroll off, and still marks the cue and moves the line', async () => {
        const {root, video} = panel(forty, '0');
        await showWave(root);
        const opened = viewStart(root);

        play(video, 4);
        settle();
        playOn(video, 2000);
        expect(viewStart(root)).toBe(opened);
        expect(root.querySelector('[data-wave-playhead]').hidden).toBe(false);
        video.currentTime = 90.5;
        video.dispatchEvent(new Event('seeking'));
        settle();

        expect(viewStart(root)).toBe(opened);
        expect(root.querySelector('[data-wave-playhead]').hidden).toBe(true);
        expect(list(root).scrollTop).toBe(0);
        expect(marked(root)).toEqual([30]);

        click(cell(root, 35));
        expect(viewStart(root)).toBe(opened);
    });

    it('starts to follow as soon as Auto Scroll is turned on while the video plays', async () => {
        const {root, video} = panel(forty, '0');
        await showWave(root);
        play(video, 60);
        settle();

        const toggle = root.querySelector('[data-auto-scroll-toggle]');
        toggle.checked = true;
        toggle.dispatchEvent(new Event('change', {bubbles: true}));
        settle();
        pause(video);

        expect(viewStart(root)).toBeCloseTo(video.currentTime - 6, 1);
    });

    it('plays from the cue whose row is double-clicked, outside its boxes', () => {
        const {root} = panel();

        cell(root, 12).dispatchEvent(new MouseEvent('dblclick', {bubbles: true, detail: 2}));
        expect(player.seek).toHaveBeenCalledWith(36);
        expect(player.play).toHaveBeenCalledTimes(1);

        row(root, 14).querySelector('textarea').dispatchEvent(new MouseEvent('dblclick', {bubbles: true, detail: 2}));
        expect(player.play).toHaveBeenCalledTimes(1);
    });

    describe('a click', () => {
        it('on a row brings a box out of view, or partly out of view, to the center, and leaves one in view', async () => {
            const {root} = panel();
            await showWave(root);
            expect(viewStart(root)).toBe(0);

            click(cell(root, 2));
            expect(viewStart(root)).toBe(0);

            // Cue 5 runs from 12 to 14 seconds, past the edge of a view of 0 to 12.
            click(cell(root, 4));
            expect(viewStart(root)).toBe(7);
            expect(box(root, 4).classList.contains('is-selected')).toBe(true);

            click(cell(root, 30));
            expect(viewStart(root)).toBe(85);
        });

        it('on a row shows the start of a cue longer than the view', async () => {
            const cues = forty.map((cue) => ({...cue}));
            cues[20].end = 100000;
            const {root} = panel(cues);
            await showWave(root);

            click(cell(root, 20));

            expect(viewStart(root)).toBeLessThan(60);
            expect(viewStart(root)).toBeGreaterThan(56);
        });

        it('on a box centers a row out of view, or partly out of view, and leaves one in view', async () => {
            const {root} = panel();
            await showWave(root);
            const press = (index) => {
                pointer(box(root, index), 'pointerdown', {clientX: 10});
                pointer(root.querySelector('[data-wave-cues]'), 'pointerup', {clientX: 10});
            };

            press(2);
            expect(list(root).scrollTop).toBe(0);

            // Row 2 is cut by 10 px under the head.
            list(root).scrollTop = 40;
            press(1);
            expect(list(root).scrollTop).toBe(0);

            click(cell(root, 30));
            press(30);
            expect(list(root).scrollTop).toBe(centered(30));
        });

        it('on a box scrolls the list only until the row touches its edge with Auto Scroll off', async () => {
            const {root} = panel(forty, '0');
            await showWave(root);
            list(root).scrollTop = 600;

            pointer(box(root, 2), 'pointerdown', {clientX: 610});
            pointer(root.querySelector('[data-wave-cues]'), 'pointerup', {clientX: 610});

            expect(list(root).scrollTop).toBe(2 * ROW);
        });
    });
});
