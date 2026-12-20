/**
 * The cue a person is in stays that cue when a change moves it: Merge with Next joins it with the cue
 * after it wherever a typed time, a drag, or an undo took it. A button that takes the cursor to a cue
 * brings its row into view, which stops the list from following the video only when the list moved, and
 * what a person types while the table is drawn again is kept.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';

const player = {video: {currentTime: 0}, seek: vi.fn(), play: vi.fn()};

vi.mock('app/subtitle-step-player', () => ({stepPlayer: () => player, useSubtitles: () => {}}));
vi.mock('app/mercure-stream', () => ({
    addMercureTopicsFromUrl: vi.fn(),
    onMercureEvent: vi.fn(() => vi.fn()),
    onMercureOpen: vi.fn(() => vi.fn()),
    removeMercureTopics: vi.fn(),
}));

const {paintEdit, resetEdit} = await import('app/subtitle-step-edit');
const {isFollowing} = await import('app/subtitle-step-follow');
const {resetStrip} = await import('app/subtitle-step-waveform');
const {beginStep, cuesOf, focusKey, setFocus} = await import('app/subtitle-step-table');
const {installActionDelegation} = await import('app/actions');

installActionDelegation();

/** The list shows 300 px under a 30 px head, and each row is 30 px tall. */
const ROW = 30;
const LIST = 330;

/** Forty cues, one every 3 seconds, each 2 seconds long. */
const FORTY = Array.from({length: 40}, (_, index) => ({key: `k${index}`, start: index * 3000, end: index * 3000 + 2000, text: `Cue ${index + 1}`}));

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));
const press = (root, name) => root.querySelector(`[data-action="subtitles.edit-${name}"]`).click();
const texts = (root) => [...root.querySelectorAll('[data-edit-row] textarea')].map((text) => text.value);
const rowOf = (root, text) => [...root.querySelectorAll('[data-edit-row]')].find((row) => row.querySelector('textarea').value === text);
const list = (root) => root.querySelector('[data-edit-table]');

describe('the cue a person is in', () => {
    beforeAll(() => {
        globalThis.ResizeObserver ??= class {
            observe() {}
            disconnect() {}
        };
        HTMLCanvasElement.prototype.getContext = () => null;
        HTMLElement.prototype.setPointerCapture ??= () => {};
    });

    beforeEach(() => {
        vi.stubGlobal('requestAnimationFrame', () => 0);
        vi.stubGlobal('cancelAnimationFrame', () => {});
        vi.stubGlobal('fetch', vi.fn(async () => new Response(new Uint8Array(12000).fill(128), {status: 200})));
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.replaceChildren();
        resetEdit();
        resetStrip();
        beginStep('', []);
    });

    function panel() {
        const root = document.createElement('div');
        root.id = 'subtitle-manager';
        root.dataset.autoScroll = '1';
        root.innerHTML = '<div data-step-action="edit"><div data-step-layout data-video-size="small">'
            + `<script type="application/json" data-edit-cues data-key="external:1">${JSON.stringify(FORTY)}</script><div data-edit-warnings></div>`
            + ['undo', 'redo', 'insert', 'delete', 'split', 'merge', 'find'].map((name) => `<button type="button" data-action="subtitles.edit-${name}"></button>`).join('')
            + '<button type="button" data-action="subtitles.edit-wave" data-edit-wave-toggle><span data-edit-wave-label></span></button>'
            + '<input type="search" data-edit-find><div data-edit-wave data-video-id="42" data-language="en" hidden></div>'
            + '<div data-edit-table></div><div data-step-player><video></video></div></div></div>';
        document.body.append(root);
        const video = root.querySelector('video');
        const state = {currentTime: 0, paused: true, readyState: 4, playbackRate: 1};
        Object.keys(state).forEach((name) => Object.defineProperty(video, name, {get: () => state[name], set: (value) => {
            state[name] = value;
        }, configurable: true}));
        player.video = video;
        beginStep('edit', ['external:1']);
        setFocus('external:1');
        paintEdit(root);
        let top = 0;
        const most = () => root.querySelectorAll('[data-edit-row]').length * ROW + ROW - LIST;
        Object.defineProperty(list(root), 'scrollTop', {configurable: true, get: () => top, set: (value) => {
            top = Math.max(0, Math.min(value, most()));
        }});
        Object.defineProperty(list(root), 'clientHeight', {get: () => LIST});
        Object.defineProperty(list(root), 'scrollHeight', {get: () => most() + LIST});
        list(root).getBoundingClientRect = () => ({top: 0, bottom: LIST, height: LIST, left: 0, right: 900, width: 900});
        Object.defineProperty(list(root).querySelector('thead'), 'offsetHeight', {get: () => ROW});
        vi.spyOn(HTMLTableRowElement.prototype, 'getBoundingClientRect').mockImplementation(function () {
            const at = ROW + Number(this.dataset.editRow) * ROW - top;
            return /** @type {DOMRect} */ ({top: at, bottom: at + ROW, height: ROW});
        });
        return {root, video};
    }

    /** Types a time in a cue's box and leaves the box for no other box, as a click on a toolbar does. */
    async function typeStart(root, text, time) {
        const input = rowOf(root, text).querySelector('[data-edit-field="start"]');
        input.focus();
        input.value = time;
        input.dispatchEvent(new Event('change', {bubbles: true}));
        input.blur();
        await tick();
    }

    const drag = async (root, index, by) => {
        const send = (element, type, clientX) => element.dispatchEvent(new MouseEvent(type, {bubbles: true, button: 0, buttons: type === 'pointerup' ? 0 : 1, clientX}));
        send(root.querySelector(`[data-wave-cue="${index}"]`), 'pointerdown', 100);
        send(root.querySelector('[data-wave-cues]'), 'pointermove', 100 + by);
        send(root.querySelector('[data-wave-cues]'), 'pointerup', 100 + by);
        await tick();
    };

    const play = (video, seconds) => {
        video.currentTime = seconds;
        video.paused = false;
        video.dispatchEvent(new Event('play'));
    };

    it('joins with the cue after its new place when a typed time moved it', async () => {
        const {root} = panel();
        await typeStart(root, 'Cue 5', '0:00:19.000');

        press(root, 'merge');

        expect(texts(root).slice(3, 8)).toEqual(['Cue 4', 'Cue 6', 'Cue 7', 'Cue 5\nCue 8', 'Cue 9']);
    });

    it('joins with the cue after its new place when a drag moved it, and stays the dragged cue after an undo', async () => {
        const {root} = panel();
        root.querySelector('[data-action="subtitles.edit-wave"]').click();
        await vi.waitFor(() => expect(root.querySelector('[data-wave-cue]')).not.toBeNull());
        Object.defineProperty(root.querySelector('[data-wave-view]'), 'clientWidth', {value: 1200});
        root.querySelector('[data-wave-view]').getBoundingClientRect = () => ({left: 0, width: 1200, top: 0, height: 128, right: 1200, bottom: 128});
        rowOf(root, 'Cue 2').querySelector('textarea').focus();

        // Cue 2 goes from 3 to 7 seconds, after Cue 3.
        await drag(root, 1, 400);
        expect(texts(root).slice(0, 4)).toEqual(['Cue 1', 'Cue 3', 'Cue 2', 'Cue 4']);
        document.activeElement.blur();

        press(root, 'undo');
        await tick();
        press(root, 'merge');
        expect(texts(root).slice(0, 3)).toEqual(['Cue 1', 'Cue 2\nCue 3', 'Cue 4']);

        press(root, 'undo');
        await tick();
        await drag(root, 1, 400);
        press(root, 'merge');
        expect(texts(root).slice(0, 3)).toEqual(['Cue 1', 'Cue 3', 'Cue 2\nCue 4']);
    });

    // A tap presses, lets go, and clicks in one go, before the table is drawn again for the time just typed.
    it('is split with its own text by a tap right after a typed time moved it', async () => {
        const {root} = panel();
        const start = rowOf(root, 'Cue 5').querySelector('[data-edit-field="start"]');
        start.focus();
        start.value = '0:00:00.500';
        start.dispatchEvent(new Event('change', {bubbles: true}));
        press(root, 'split');
        await tick();

        const split = cuesOf(focusKey()).filter((cue) => cue.from === 'k4');
        expect(split.map((cue) => cue.text).filter((text) => text !== '')).toEqual(['Cue 5']);
        expect(texts(root).filter((text) => text === 'Cue 2')).toHaveLength(1);
    });

    it('is checked by a tap on its own row right after a typed time moved it or the cues beside it', async () => {
        const {root} = panel();
        const start = rowOf(root, 'Cue 2').querySelector('[data-edit-field="start"]');
        const tapped = rowOf(root, 'Cue 5');
        start.focus();
        start.value = '0:01:00.000';
        start.dispatchEvent(new Event('change', {bubbles: true}));
        tapped.querySelector('[data-edit-field="check"]').click();
        await tick();

        expect([...root.querySelectorAll('[data-edit-row].is-selected textarea')].map((text) => text.value)).toEqual(['Cue 5']);
    });

    it('is selected by a click that holds the button while the typed time is taken', async () => {
        const {root} = panel();
        const start = rowOf(root, 'Cue 3').querySelector('[data-edit-field="start"]');
        start.focus();
        start.value = '0:01:00.500';
        const pressed = rowOf(root, 'Cue 5');
        const cell = pressed.querySelector('[data-edit-measure]');
        cell.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true, button: 0, buttons: 1}));
        start.dispatchEvent(new Event('change', {bubbles: true}));
        start.blur();
        await new Promise((resolve) => setTimeout(resolve, 30));
        // The row under the pointer stays where it was pressed until the button is let go.
        expect(texts(root).slice(0, 5)).toEqual(['Cue 1', 'Cue 2', 'Cue 3', 'Cue 4', 'Cue 5']);
        cell.dispatchEvent(new MouseEvent('pointerup', {bubbles: true, button: 0}));
        cell.dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1}));
        await tick();

        expect(texts(root).slice(0, 5)).toEqual(['Cue 1', 'Cue 2', 'Cue 4', 'Cue 5', 'Cue 6']);
        expect([...root.querySelectorAll('[data-edit-row].is-selected textarea')].map((text) => text.value)).toEqual(['Cue 5']);
        // Merge with Next joins the clicked cue, so it is the cue the person is in.
        press(root, 'merge');
        expect(texts(root)[3]).toBe('Cue 5\nCue 6');
    });

    it('takes the change of its own box when two boxes give theirs before either is drawn', async () => {
        const {root} = panel();
        const start = rowOf(root, 'Cue 2').querySelector('[data-edit-field="start"]');
        const text = rowOf(root, 'Cue 5').querySelector('textarea');
        start.focus();
        start.value = '0:01:00.000';
        start.dispatchEvent(new Event('change', {bubbles: true}));
        text.focus();
        text.value = 'Five';
        text.dispatchEvent(new Event('change', {bubbles: true}));
        await tick();

        expect(cuesOf(focusKey()).find((cue) => cue.from === 'k4').text).toBe('Five');
        expect(texts(root).filter((value) => /^(Five|Cue 5|Cue 6)$/.test(value))).toEqual(['Five', 'Cue 6']);
    });

    it('comes into view when Find Next goes to it, and the list stops following the video', () => {
        const {root, video} = panel();
        play(video, 90);
        list(root).scrollTop = 900;
        root.querySelector('[data-edit-find]').value = 'Cue 3';

        press(root, 'find');

        expect(document.activeElement.value).toBe('Cue 3');
        expect(list(root).scrollTop).toBe(2 * ROW);
        expect(isFollowing(root)).toBe(false);
    });

    it('leaves a list that shows it already where it is, and the list goes on following', () => {
        const {root, video} = panel();
        play(video, 6);
        root.querySelector('[data-edit-find]').value = 'Cue 5';

        press(root, 'find');

        expect(list(root).scrollTop).toBe(0);
        expect(isFollowing(root)).toBe(true);
    });

    it('comes into view when Split at Cursor makes it, and keeps the list in place when a typed change only gives the focus back', async () => {
        const {root, video} = panel();
        rowOf(root, 'Cue 2').querySelector('textarea').focus();
        rowOf(root, 'Cue 2').querySelector('textarea').setSelectionRange(3, 3);
        play(video, 90);
        list(root).scrollTop = 900;

        press(root, 'split');
        expect(document.activeElement.value).toBe('2');
        expect(list(root).scrollTop).toBe(2 * ROW);
        expect(isFollowing(root)).toBe(false);

        play(video, 90);
        list(root).scrollTop = 900;
        const text = document.activeElement;
        text.value = 'Two';
        text.dispatchEvent(new Event('change', {bubbles: true}));
        await tick();
        expect(document.activeElement.value).toBe('Two');
        expect(list(root).scrollTop).toBe(900);
        expect(isFollowing(root)).toBe(true);
    });

    it('stays off the screen where a person scrolled away from it, and comes along when its typed time moves it', async () => {
        const {root} = panel();
        const text = rowOf(root, 'Cue 2').querySelector('textarea');
        text.focus();
        text.value = 'Two';
        list(root).scrollTop = 600;
        text.dispatchEvent(new Event('change', {bubbles: true}));
        await tick();
        expect(list(root).scrollTop).toBe(600);

        list(root).scrollTop = 0;
        const start = rowOf(root, 'Two').querySelector('[data-edit-field="start"]');
        start.focus();
        start.value = '0:01:40.000';
        start.dispatchEvent(new Event('change', {bubbles: true}));
        await tick();
        const row = rowOf(root, 'Two').getBoundingClientRect();
        expect([row.top >= ROW, row.bottom <= LIST]).toEqual([true, true]);
    });

    it('keeps the box and the letters a person types while the change before it draws the table again', async () => {
        const {root} = panel();
        const first = rowOf(root, 'Cue 1').querySelector('textarea');
        const second = rowOf(root, 'Cue 2').querySelector('textarea');
        first.focus();
        first.value = 'First';
        first.dispatchEvent(new Event('change', {bubbles: true}));
        second.focus();
        await tick();
        second.value = 'Sec';
        second.setSelectionRange(3, 3);
        // The server's answer moves the table in the page, which leaves the box and takes its change.
        second.dispatchEvent(new Event('change', {bubbles: true}));
        paintEdit(root);
        await tick();

        expect(second.isConnected).toBe(true);
        expect(document.activeElement).toBe(second);
        expect(second.value).toBe('Sec');
        expect(second.selectionStart).toBe(3);
        expect(texts(root).slice(0, 3)).toEqual(['First', 'Sec', 'Cue 3']);
    });
});
