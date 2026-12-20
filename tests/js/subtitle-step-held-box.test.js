/**
 * What a person holds on the waveform of the Edit step, and the wheel over it: a box stays with its
 * own cue when a typed time or an undo changes the list during the drag, only the pointer that pressed
 * it moves it, Escape puts it back and closes nothing, and a release outside the window ends it. A press
 * on a box never moves the video, a pinch zooms one step for a wheel's worth of movement, and the line
 * under the strip answers only the main button.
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
vi.mock('app/csrf', async (original) => ({...(await original()), postFormBeacon: vi.fn(() => true)}));

const {postFormBeacon} = await import('app/csrf');
const {onMercureEvent} = await import('app/mercure-stream');
const {pushLayer} = await import('app/escape-layers');
const {paintEdit, resetEdit} = await import('app/subtitle-step-edit');
const {resetStrip} = await import('app/subtitle-step-waveform');
const {beginStep, setFocus} = await import('app/subtitle-step-table');
const {installActionDelegation} = await import('app/actions');

installActionDelegation();

beforeAll(() => {
    globalThis.ResizeObserver ??= class {
        observe() {}
        disconnect() {}
    };
    HTMLCanvasElement.prototype.getContext = () => null;
    HTMLElement.prototype.setPointerCapture ??= () => {};
});

/** Five cues, one every 2 seconds and one second long, so 100 pixels of the strip are one second. */
const FIVE = Array.from({length: 5}, (_, index) => ({key: `k${index}`, start: index * 2000, end: index * 2000 + 1000, text: `Cue ${index + 1}`}));

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));
const click = (element, init = {}) => element.dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1, ...init}));
const field = (root, text, name) => rowOf(root, text).querySelector(`[data-edit-field="${name}"]`);
const rowOf = (root, text) => [...root.querySelectorAll('[data-edit-row]')].find((row) => row.querySelector('textarea').value === text);
const box = (root, index) => root.querySelector(`[data-wave-cue="${index}"]`);
const boxes = (root) => root.querySelector('[data-wave-cues]');
const view = (root) => root.querySelector('[data-wave-view]');
const range = (root) => root.querySelector('[data-wave-range]').textContent;
const escape = () => document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));

/** Sends a pointer event with the buttons a person holds then, and the pointer's own number. */
function pointer(element, type, {pointerId = 1, ...init} = {}) {
    const event = new MouseEvent(type, {bubbles: true, cancelable: true, button: 0, buttons: type === 'pointerup' ? 0 : 1, ...init});
    Object.defineProperty(event, 'pointerId', {value: pointerId});
    element.dispatchEvent(event);
    return event;
}

function type(input, value) {
    input.focus();
    input.value = value;
}

/** A browser tells of a typed change as the box loses the focus, which jsdom does not. */
function changeOnBlur(event) {
    if (event.target instanceof HTMLInputElement && event.target.value !== event.target.defaultValue) {
        event.target.dispatchEvent(new Event('change', {bubbles: true}));
    }
}

describe('the waveform under a person\'s hand', () => {
    beforeEach(() => {
        vi.stubGlobal('fetch', vi.fn(async () => new Response(new Uint8Array(6000).fill(128), {status: 200})));
        document.addEventListener('focusout', changeOnBlur);
        player.seek.mockClear();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        document.removeEventListener('focusout', changeOnBlur);
        document.body.replaceChildren();
        resetEdit();
        resetStrip();
        beginStep('', []);
    });

    function step(cues, key) {
        return '<div data-step-action="edit"><div data-step-layout data-video-size="small">'
            + `<script type="application/json" data-edit-cues data-key="${key}">${JSON.stringify(cues)}</script>`
            + '<div data-edit-warnings></div>'
            + '<button type="button" data-action="subtitles.edit-undo"></button><button type="button" data-action="subtitles.edit-redo"></button>'
            + '<button type="button" data-action="subtitles.edit-wave" data-edit-wave-toggle aria-pressed="false"><span data-edit-wave-label>Show Waveform</span></button>'
            + '<div data-edit-wave data-video-id="42" data-language="en" hidden></div>'
            + '<div data-edit-table></div><div data-step-player></div></div></div>';
    }

    function panel(cues = FIVE) {
        const anchor = document.createElement('div');
        anchor.id = 'ctx-dialog-anchor';
        const root = document.createElement('div');
        root.id = 'subtitle-manager';
        root.innerHTML = step(cues, 'external:1');
        anchor.append(root);
        document.body.append(anchor);
        beginStep('edit', ['external:1', 'external:2']);
        setFocus('external:1');
        paintEdit(root);
        return root;
    }

    async function shown() {
        const root = panel();
        click(root.querySelector('[data-action="subtitles.edit-wave"]'));
        await vi.waitFor(() => expect(box(root, 0)).not.toBeNull());
        Object.defineProperty(view(root), 'clientWidth', {value: 1200, configurable: true});
        view(root).getBoundingClientRect = () => ({left: 0, width: 1200, top: 0, height: 128, right: 1200, bottom: 128});
        return root;
    }

    it('keeps the box a person takes hold of on its own cue when the time they just typed moves the cues', async () => {
        const root = await shown();
        // Cue 2 goes after Cue 4 as the press takes the focus from its box, so Cue 4 is third from then on.
        type(field(root, 'Cue 2', 'start'), '0:00:07.000');
        pointer(box(root, 3), 'pointerdown', {clientX: 650});
        await tick();
        paintEdit(root);
        pointer(boxes(root), 'pointermove', {clientX: 700});
        pointer(boxes(root), 'pointerup', {clientX: 700});
        await tick();

        expect(field(root, 'Cue 4', 'start').value).toBe('0:00:06.500');
        expect(field(root, 'Cue 2', 'start').value).toBe('0:00:07.000');
        expect(field(root, 'Cue 5', 'start').value).toBe('0:00:08.000');
    });

    it('selects the cue of the box that was clicked when the time just typed moves the cues', async () => {
        const root = await shown();
        type(field(root, 'Cue 2', 'start'), '0:00:07.000');
        pointer(box(root, 3), 'pointerdown', {clientX: 650});
        pointer(boxes(root), 'pointerup', {clientX: 650});
        await tick();

        expect([...root.querySelectorAll('[data-edit-row].is-selected textarea')].map((text) => text.value)).toEqual(['Cue 4']);
    });

    it('ends a drag when an undo changes the list, and gives the dragged times to no cue', async () => {
        const root = await shown();
        type(field(root, 'Cue 1', 'start'), '0:00:09.000');
        field(root, 'Cue 1', 'start').blur();
        await tick();

        pointer(box(root, 0), 'pointerdown', {clientX: 250});
        pointer(boxes(root), 'pointermove', {clientX: 300});
        click(root.querySelector('[data-action="subtitles.edit-undo"]'));
        await tick();
        pointer(boxes(root), 'pointermove', {clientX: 350});
        pointer(boxes(root), 'pointerup', {clientX: 350});
        await tick();

        expect([...root.querySelectorAll('[data-edit-field="start"]')].map((input) => input.value)).toEqual(FIVE.map((cue) => `0:00:0${cue.start / 1000}.000`));
    });

    it('puts the cue back on Escape, and closes nothing else', async () => {
        const root = await shown();
        const dismiss = vi.fn();
        const dialog = pushLayer({element: root, dismiss});
        pointer(box(root, 1), 'pointerdown', {clientX: 250});
        pointer(boxes(root), 'pointermove', {clientX: 400});
        expect(field(root, 'Cue 2', 'start').value).toBe('0:00:03.500');

        escape();
        expect(dismiss).not.toHaveBeenCalled();
        expect(field(root, 'Cue 2', 'start').value).toBe('0:00:02.000');
        expect(root.querySelector('.is-dragged')).toBeNull();

        pointer(boxes(root), 'pointermove', {clientX: 500});
        pointer(boxes(root), 'pointerup', {clientX: 500});
        await tick();
        expect(field(root, 'Cue 2', 'start').value).toBe('0:00:02.000');
        expect(root.querySelector('[data-action="subtitles.edit-undo"]').disabled).toBe(true);

        escape();
        expect(dismiss).toHaveBeenCalledTimes(1);
        dialog.release();
    });

    it('lets the box go where it is when the button was let go outside the window', async () => {
        const root = await shown();
        pointer(box(root, 1), 'pointerdown', {clientX: 250});
        pointer(boxes(root), 'pointermove', {clientX: 300});
        pointer(view(root), 'pointermove', {clientX: 600, buttons: 0});
        pointer(view(root), 'pointermove', {clientX: 700, buttons: 0});
        await tick();

        expect(field(root, 'Cue 2', 'start').value).toBe('0:00:02.500');
        await vi.waitFor(() => expect(root.querySelector('.is-dragged')).toBeNull());
    });

    it('moves the box with the pointer that pressed it alone, and opens no menu during the drag', async () => {
        const root = await shown();
        pointer(box(root, 1), 'pointerdown', {clientX: 250});
        pointer(boxes(root), 'pointermove', {clientX: 300});
        pointer(box(root, 3), 'pointerdown', {clientX: 650, pointerId: 2});
        pointer(boxes(root), 'pointermove', {clientX: 900, pointerId: 2});
        pointer(boxes(root), 'pointerup', {clientX: 900, pointerId: 2});
        expect(field(root, 'Cue 2', 'start').value).toBe('0:00:02.500');
        expect(pointer(boxes(root), 'contextmenu').defaultPrevented).toBe(true);

        pointer(boxes(root), 'pointermove', {clientX: 350});
        pointer(boxes(root), 'pointerup', {clientX: 350});
        await tick();

        expect(field(root, 'Cue 2', 'start').value).toBe('0:00:03.000');
        expect(field(root, 'Cue 4', 'start').value).toBe('0:00:06.000');
        expect(pointer(boxes(root), 'contextmenu').defaultPrevented).toBe(false);
    });

    it('never moves the video by a click on a box or the end of a drag, wherever it is let go', async () => {
        const root = await shown();
        pointer(box(root, 1), 'pointerdown', {clientX: 250});
        pointer(boxes(root), 'pointerup', {clientX: 250});
        // The holder of the boxes keeps the pointer, so the browser sends it the click.
        click(boxes(root), {clientX: 250});
        pointer(box(root, 1), 'pointerdown', {clientX: 250});
        pointer(boxes(root), 'pointermove', {clientX: 320});
        pointer(boxes(root), 'pointerup', {clientX: 320});
        click(view(root), {clientX: 320});
        expect(player.seek).not.toHaveBeenCalled();

        const sound = root.querySelector('[data-wave-canvas]');
        pointer(sound, 'pointerdown', {clientX: 600});
        pointer(sound, 'pointerup', {clientX: 600});
        click(sound, {clientX: 600});
        expect(player.seek).toHaveBeenCalledTimes(1);
    });

    describe('the wheel and the touchpad', () => {
        const span = (root) => root.querySelector('[data-wave-span]').textContent;
        const wheel = (root, init) => view(root).dispatchEvent(new WheelEvent('wheel', {bubbles: true, cancelable: true, clientX: 600, ...init}));

        it('zooms one step for a wheel\'s step, and not for each small step of a pinch', async () => {
            const root = await shown();
            expect(span(root)).toBe('12 seconds');
            for (let step = 0; step < 12; step++) {
                wheel(root, {deltaY: 2, ctrlKey: true});
            }
            expect(span(root)).toBe('12 seconds');
            for (let step = 0; step < 4; step++) {
                wheel(root, {deltaY: 2, ctrlKey: true});
            }
            expect(span(root)).toBe('20 seconds');

            wheel(root, {deltaY: -100, ctrlKey: true});
            expect(span(root)).toBe('12 seconds');
        });

        it('scrolls by the direction two fingers moved most in, though they never move quite straight', async () => {
            const root = await shown();
            for (let step = 0; step < 10; step++) {
                wheel(root, {deltaX: step % 2 === 0 ? 1 : -1, deltaY: 20});
            }
            expect(range(root)).toBe('0:00:02.000 to 0:00:14.000');

            for (let step = 0; step < 10; step++) {
                wheel(root, {deltaX: -10, deltaY: 1});
            }
            expect(range(root)).toBe('0:00:01.000 to 0:00:13.000');
        });
    });

    describe('the line under the strip', () => {
        const over = (root) => {
            const line = root.querySelector('[data-wave-over]');
            line.getBoundingClientRect = () => ({left: 0, width: 600, top: 0, height: 12, right: 600, bottom: 12});
            return line;
        };

        it('answers the main button alone', async () => {
            const root = await shown();
            const before = range(root);
            pointer(over(root), 'pointerdown', {clientX: 300, button: 2, buttons: 2});
            pointer(over(root), 'pointermove', {clientX: 500, buttons: 0});
            expect(range(root)).toBe(before);

            pointer(over(root), 'pointerdown', {clientX: 300});
            expect(range(root)).toBe('0:00:24.000 to 0:00:36.000');
            pointer(over(root), 'pointermove', {clientX: 400});
            expect(range(root)).toBe('0:00:34.000 to 0:00:46.000');
            pointer(over(root), 'pointerup', {clientX: 400});
            pointer(over(root), 'pointermove', {clientX: 100, buttons: 0});
            expect(range(root)).toBe('0:00:34.000 to 0:00:46.000');
        });

        it('puts the view back where it was on Escape', async () => {
            const root = await shown();
            const before = range(root);
            pointer(over(root), 'pointerdown', {clientX: 300});
            pointer(over(root), 'pointermove', {clientX: 400});
            escape();
            expect(range(root)).toBe(before);
        });
    });

    it('draws the strip of another subtitle of the same video whose sound was asked for by the one before it', async () => {
        /** @type {(value: Response) => void} */
        let answer = () => {};
        vi.stubGlobal('fetch', vi.fn(() => new Promise((resolve) => {
            answer = resolve;
        })));
        vi.mocked(postFormBeacon).mockClear();
        const root = panel();
        click(root.querySelector('[data-action="subtitles.edit-wave"]'));

        root.innerHTML = step(FIVE.slice(0, 2), 'external:2');
        setFocus('external:2');
        paintEdit(root);
        await tick();
        answer(new Response(new Uint8Array(6000).fill(128), {status: 200}));

        await vi.waitFor(() => expect(root.querySelectorAll('[data-wave-cue]')).toHaveLength(2));
        expect(postFormBeacon).not.toHaveBeenCalled();
        expect(vi.mocked(onMercureEvent)).toHaveBeenCalled();
    });
});
