/**
 * Step 2's Cover panel: the Position strip redraws the box at once by rewriting the script's
 * style line, and sets its option and asks for step 2 again when a change ends. Before shows
 * no subtitle, and Jump to Cue pauses the video inside the picked cue.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {BOX_PADDING, FONT_SIZE, MARGIN, paintCover, patchStyle, resetCover, styleNumber} from 'app/subtitle-step-cover';
import {replaceAss, showVideo, stepPlayer, useSubtitles} from 'app/subtitle-step-player';
import {beginStep, endStep, STEP_RENDER_EVENT, stepOptions} from 'app/subtitle-step-table';

vi.mock('app/subtitle-step-player', () => ({showVideo: vi.fn(), useSubtitles: vi.fn(), replaceAss: vi.fn(), stepPlayer: vi.fn()}));

const STYLE = 'Style: Default,Arial,20.0,&H00FFFFFF,&H0000FFFF,&H00000000,&H00000000,-1,0,0,0,100,100,0,0,3,3.0,0.0,2,10,10,26,1';
const SCRIPT = `[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\n${STYLE}\n\n[Events]\nDialogue: 0,0:00:00.80,0:00:03.50,Default,,0,0,0,, Hello \n`;

/** @param {{margin?: number, size?: number, padding?: number}} [values] */
function drawPanel(values = {}) {
    const {margin = 26, size = 20, padding = 3} = values;
    document.body.innerHTML = `<div id="subtitle-manager"><div data-cover-panel data-step-layout>
        <script type="application/json" data-cover-script>${JSON.stringify({script: SCRIPT})}</script>
        <div data-step-player></div>
        <div data-cover-strip>
            <input type="range" min="0" max="288" value="${margin}" data-cover-field="${MARGIN}" data-action-input="subtitles.cover-live" data-action-change="subtitles.cover-commit">
            <input type="number" min="0" max="288" value="${margin}" data-cover-field="${MARGIN}" data-action-input="subtitles.cover-live" data-action-change="subtitles.cover-commit">
            <button data-action="subtitles.cover-nudge" data-step="1">Up</button>
            <span data-cover-percent="${MARGIN}"></span>
            <input type="number" min="1" max="200" value="${size}" data-cover-field="${FONT_SIZE}" data-action-input="subtitles.cover-live" data-action-change="subtitles.cover-commit">
            <input type="number" min="0" max="50" value="${padding}" data-cover-field="${BOX_PADDING}" data-action-input="subtitles.cover-live" data-action-change="subtitles.cover-commit">
            <button data-action="subtitles.cover-side" data-side="before">Before</button>
            <button data-action="subtitles.cover-side" data-side="after">After</button>
        </div>
        <button data-action="subtitles.cover-jump">Jump to Cue</button>
        <div data-diff>
            <div class="diff-view__row" data-pos="0" data-top="1" data-start="900" data-jump="2000" data-action="subtitles.cover-pick">Top</div>
            <div class="diff-view__row" data-pos="1" data-top="0" data-start="3500" data-jump="4500" data-action="subtitles.cover-pick">Bottom</div>
            <div class="diff-view__row" data-pos="2" data-top="0" data-start="7200" data-jump="8600" data-action="subtitles.cover-pick">Later</div>
        </div></div></div>`;
    return /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
}

/**
 * @param {HTMLElement} root
 * @param {string} selector
 * @param {string} value
 * @param {"input" | "change"} type
 */
function enter(root, selector, value, type) {
    const input = /** @type {HTMLInputElement} */ (root.querySelector(selector));
    input.value = value;
    input.dispatchEvent(new Event(type, {bubbles: true}));
}

describe('the style line the strip rewrites', () => {
    it('writes each strip option into its field as the cover writer does', () => {
        const patched = patchStyle(SCRIPT, {[MARGIN]: 14.6, [FONT_SIZE]: 18.5, [BOX_PADDING]: 4});

        expect(patched).toContain('Style: Default,Arial,18.5,&H00FFFFFF,&H0000FFFF,&H00000000,&H00000000,-1,0,0,0,100,100,0,0,3,4.0,0.0,2,10,10,15,1');
        expect(patched).toContain('Dialogue: 0,0:00:00.80,0:00:03.50,Default,,0,0,0,, Hello ');
    });

    it('leaves a field alone when its value is not a number', () => {
        expect(patchStyle(SCRIPT, {[MARGIN]: null, [FONT_SIZE]: Number.NaN})).toBe(SCRIPT);
    });

    it('formats a size with two decimals at most and one at least', () => {
        expect([styleNumber(20), styleNumber(20.5), styleNumber(3.25), styleNumber(3.333)]).toEqual(['20.0', '20.5', '3.25', '3.33']);
    });
});

describe('the Cover panel of step 2', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let render;

    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        render = vi.fn();
        document.addEventListener(STEP_RENDER_EVENT, render);
        beginStep('cover', ['external:12:/movies/film.en.srt']);
        resetCover();
    });

    afterEach(() => {
        document.removeEventListener(STEP_RENDER_EVENT, render);
        endStep();
        document.body.innerHTML = '';
        vi.clearAllMocks();
        vi.useRealTimers();
    });

    it('shows the script on the video in After and no subtitle in Before', () => {
        const root = drawPanel();

        paintCover(root);
        expect(useSubtitles).toHaveBeenLastCalledWith(root, [{kind: 'ass', text: SCRIPT}]);

        /** @type {HTMLElement} */ (root.querySelector('[data-side="before"]')).click();
        expect(useSubtitles).toHaveBeenLastCalledWith(root, []);
        expect(root.querySelector('[data-side="before"]')?.getAttribute('aria-pressed')).toBe('true');
        expect(render).not.toHaveBeenCalled();
    });

    it('redraws the box while a value changes and asks for step 2 once it is set', () => {
        const root = drawPanel();
        paintCover(root);

        enter(root, `input[type="range"][data-cover-field="${MARGIN}"]`, '40', 'input');

        expect(/** @type {HTMLInputElement} */ (root.querySelector(`input[type="number"][data-cover-field="${MARGIN}"]`)).value).toBe('40');
        expect(root.querySelector(`[data-cover-percent="${MARGIN}"]`)?.textContent).toBe('13.9%');
        expect(replaceAss).toHaveBeenLastCalledWith(root, expect.stringContaining(',2,10,10,40,1'));
        expect(render).not.toHaveBeenCalled();

        enter(root, `input[type="range"][data-cover-field="${MARGIN}"]`, '40', 'change');

        expect(stepOptions()[MARGIN]).toBe(40);
        expect(render).toHaveBeenCalledTimes(1);
    });

    it('keeps a typed value inside its range', () => {
        const root = drawPanel();
        paintCover(root);

        enter(root, `input[type="number"][data-cover-field="${FONT_SIZE}"]`, '500', 'change');

        expect(stepOptions()[FONT_SIZE]).toBe(200);
    });

    it('nudges by one, or ten with Shift, and reruns the preview once the nudges settle', () => {
        vi.useFakeTimers();
        const root = drawPanel();
        paintCover(root);
        const up = /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.cover-nudge"]'));

        up.click();
        up.dispatchEvent(new MouseEvent('click', {bubbles: true, shiftKey: true}));

        expect(/** @type {HTMLInputElement} */ (root.querySelector(`input[type="number"][data-cover-field="${MARGIN}"]`)).value).toBe('37');
        expect(render).not.toHaveBeenCalled();
        vi.advanceTimersByTime(400);
        expect(stepOptions()[MARGIN]).toBe(37);
        expect(render).toHaveBeenCalledTimes(1);
    });

    it('swallows the click that ends a drag, and no click after a canceled one', async () => {
        const root = drawPanel();
        paintCover(root);
        const video = document.createElement('video');
        Object.defineProperties(video, {videoWidth: {value: 1280}, videoHeight: {value: 720}});
        video.getBoundingClientRect = () => new DOMRect(0, 0, 1280, 720);
        root.querySelector('[data-step-player]')?.append(video);
        const before = /** @type {HTMLElement} */ (root.querySelector('[data-side="before"]'));
        /** @param {string} type */
        const pointer = (type) => {
            const event = new MouseEvent(type, {bubbles: true, cancelable: true, button: 0, clientX: 640, clientY: 620});
            Object.defineProperty(event, 'pointerId', {value: 1});
            video.dispatchEvent(event);
        };

        pointer('pointerdown');
        pointer('pointercancel');
        before.click();
        expect(before.getAttribute('aria-pressed')).toBe('true');

        /** @type {HTMLElement} */ (root.querySelector('[data-side="after"]')).click();
        pointer('pointerdown');
        pointer('pointerup');
        before.click();
        expect(before.getAttribute('aria-pressed')).toBe('false');
        await new Promise((resolve) => window.setTimeout(resolve, 0));
        before.click();
        expect(before.getAttribute('aria-pressed')).toBe('true');
    });

    it('takes no press on the open list of the Audio menu for a drag of the box, though the list lies over the picture', () => {
        const root = drawPanel();
        paintCover(root);
        const host = /** @type {HTMLElement} */ (root.querySelector('[data-step-player]'));
        host.innerHTML = '<div class="sm-step-screen"><video></video></div><div class="sm-audio"><div class="menu"><span class="menu-item-label">French</span></div></div>';
        const video = /** @type {HTMLVideoElement} */ (host.querySelector('video'));
        Object.defineProperties(video, {videoWidth: {value: 1280}, videoHeight: {value: 720}});
        video.getBoundingClientRect = () => new DOMRect(0, 0, 1280, 720);
        /** @param {Element | null} target */
        const press = (target) => {
            const event = new MouseEvent('pointerdown', {bubbles: true, cancelable: true, button: 0, clientX: 640, clientY: 620});
            Object.defineProperty(event, 'pointerId', {value: 1});
            target?.dispatchEvent(event);

            return host.classList.contains('is-dragging-box');
        };

        expect(press(host.querySelector('.menu-item-label'))).toBe(false);
        expect(press(video)).toBe(true);
        const cancel = new MouseEvent('pointercancel', {bubbles: true});
        Object.defineProperty(cancel, 'pointerId', {value: 1});
        video.dispatchEvent(cancel);
    });

    it('jumps into the picked cue, or the first bottom cue, and pauses there', async () => {
        const pause = vi.fn();
        const seek = vi.fn();
        vi.mocked(stepPlayer).mockReturnValue(/** @type {*} */ ({video: {pause}, seek}));
        const root = drawPanel();
        paintCover(root);
        const jump = /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.cover-jump"]'));

        jump.click();
        await vi.waitFor(() => expect(seek).toHaveBeenCalledWith(4.5));
        expect(pause).toHaveBeenCalled();
        expect(root.querySelector('.diff-view__row[data-pos="1"]')?.classList.contains('is-picked')).toBe(true);

        /** @type {HTMLElement} */ (root.querySelector('.diff-view__row[data-pos="2"]')).click();
        jump.click();
        await vi.waitFor(() => expect(seek).toHaveBeenLastCalledWith(8.6));
    });

    it('shows a hidden video at Large before it jumps', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(new Response('{"ok":true}'))));
        const seek = vi.fn();
        vi.mocked(stepPlayer).mockReturnValue(/** @type {*} */ ({video: {pause: vi.fn()}, seek}));
        const root = drawPanel();
        root.dataset.coverVideoSize = 'hidden';

        /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.cover-jump"]')).click();
        await vi.waitFor(() => expect(seek).toHaveBeenCalledWith(4.5));

        expect(root.dataset.coverVideoSize).toBe('large');
        expect(showVideo).toHaveBeenLastCalledWith(root, true);
        vi.unstubAllGlobals();
    });
});
