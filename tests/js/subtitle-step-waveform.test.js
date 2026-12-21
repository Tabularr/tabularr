/**
 * The waveform of the Edit step: the rows its boxes sit on, the times a drag gives a cue, the
 * view's zoom, and the strip in the panel, where Show Waveform reads the sound once, a click on a
 * box selects its row, and a drag is one change on the undo list. A first read is asked for in two
 * steps, the track and then the read, shows how far it got from its own track's progress on the
 * video's topic, and stops waiting on Stop, Hide Waveform, and a page that is left.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';

const player = {video: {currentTime: 0}, seek: vi.fn(), play: vi.fn()};

vi.mock('app/subtitle-step-player', () => ({
    stepPlayer: () => player,
    useSubtitles: () => {},
}));

vi.mock('app/mercure-stream', () => ({
    addMercureTopicsFromUrl: vi.fn(),
    onMercureEvent: vi.fn(() => vi.fn()),
    onMercureOpen: vi.fn(() => vi.fn()),
    removeMercureTopics: vi.fn(),
}));
vi.mock('app/csrf', async (original) => ({...(await original()), postFormBeacon: vi.fn(() => true)}));

const {onMercureEvent, onMercureOpen, addMercureTopicsFromUrl} = await import('app/mercure-stream');
const {postFormBeacon} = await import('app/csrf');
const {paintEdit, resetEdit} = await import('app/subtitle-step-edit');
const {SHORTEST, SPANS, cueRows, clampStart, dragged, heightAt, levelAt, resetStrip, rulerLabel, spanAt} = await import('app/subtitle-step-waveform');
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

describe('the rows of boxes', () => {
    it('puts cues that follow each other on the first row', () => {
        expect(cueRows([{start: 0, end: 1000}, {start: 1000, end: 2000}, {start: 2500, end: 3000}])).toEqual([0, 0, 0]);
    });

    it('puts a cue that starts before the one on the first row ends on the second row, so both stay whole', () => {
        expect(cueRows([{start: 0, end: 3000}, {start: 1000, end: 2000}, {start: 2500, end: 4000}, {start: 4000, end: 5000}]))
            .toEqual([0, 1, 1, 0]);
    });

    it('gives each of three or more cues at once a row of its own, so every box stays whole', () => {
        expect(cueRows([{start: 0, end: 3000}, {start: 500, end: 2500}, {start: 1000, end: 2000}, {start: 2600, end: 2800}, {start: 1000, end: 2000}]))
            .toEqual([0, 1, 2, 1, 3]);
    });
});

describe('a drag', () => {
    const cue = {start: 1000, end: 3000};

    it('moves the start alone, never past the end', () => {
        expect(dragged(cue, 'start', 400)).toEqual({start: 1400, end: 3000});
        expect(dragged(cue, 'start', 5000)).toEqual({start: 3000 - SHORTEST, end: 3000});
    });

    it('moves the end alone, never before the start', () => {
        expect(dragged(cue, 'end', -250.4)).toEqual({start: 1000, end: 2750});
        expect(dragged(cue, 'end', -9000)).toEqual({start: 1000, end: 1000 + SHORTEST});
    });

    it('moves the whole cue from its middle, and never below 0', () => {
        expect(dragged(cue, '', 500)).toEqual({start: 1500, end: 3500});
        expect(dragged(cue, '', -4000)).toEqual({start: 0, end: 2000});
    });

    it('never takes a cue past the end of the sound, nor pulls back one already past it', () => {
        expect(dragged(cue, 'end', 9000, 5000)).toEqual({start: 1000, end: 5000});
        expect(dragged(cue, '', 9000, 5000)).toEqual({start: 3000, end: 5000});
        expect(dragged({start: 1000, end: 6000}, 'end', -500, 5000)).toEqual({start: 1000, end: 5500});
        expect(dragged({start: 1000, end: 6000}, '', 500, 5000)).toEqual({start: 1000, end: 6000});
        expect(dragged({start: 1000, end: 6000}, '', -500, 5000)).toEqual({start: 500, end: 5500});
    });
});

describe('the view', () => {
    it('zooms from 3 to 60 seconds and never shows more than the sound', () => {
        expect(SPANS[0]).toBe(3000);
        expect(SPANS.at(-1)).toBe(60000);
        expect(spanAt(7, 600000)).toBe(60000);
        expect(spanAt(7, 20000)).toBe(20000);
    });

    it('labels the ruler with whole seconds and the hour of a long film', () => {
        expect(rulerLabel(0)).toBe('0:00');
        expect(rulerLabel(65_000)).toBe('1:05');
        expect(rulerLabel(3_725_000)).toBe('1:02:05');
        expect(rulerLabel(11_100_000)).toBe('3:05:00');
    });

    it('keeps its start inside the sound', () => {
        expect(clampStart(-500, 12000, 600000)).toBe(0);
        expect(clampStart(595000, 12000, 600000)).toBe(588000);
    });

    it('draws nothing up to 42 dB below full scale, and a height that grows faster near the top', () => {
        // A stored level is 60 dB below full scale at 0 and full scale at 1.
        const level = (db) => (db + 60) / 60;
        expect(heightAt(level(-60))).toBe(0);
        expect(heightAt(level(-42))).toBe(0);
        expect(heightAt(level(-21))).toBeCloseTo(Math.pow(0.5, 1.7));
        expect(heightAt(level(0))).toBe(1);
    });

    it('draws the loudest level of each stretch', () => {
        const levels = new Uint8Array([0, 51, 255, 0]);
        expect(levelAt(levels, 0, 15)).toBeCloseTo(0.2);
        expect(levelAt(levels, 0, 25)).toBe(1);
        expect(levelAt(levels, 30, 30)).toBe(0);
    });
});

describe('the strip in the panel', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let fetched;

    beforeEach(() => {
        fetched = vi.fn(async () => new Response(new Uint8Array(6000).fill(128), {status: 200}));
        vi.stubGlobal('fetch', fetched);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.replaceChildren();
        resetEdit();
        resetStrip();
        beginStep('', []);
    });

    function panel(cues, language = 'en') {
        const root = document.createElement('div');
        root.id = 'subtitle-manager';
        root.innerHTML = '<div data-step-action="edit"><div data-step-layout data-video-size="small">'
            + '<script type="application/json" data-edit-cues data-key="external:1"></script>'
            + '<div data-edit-warnings></div>'
            + '<button type="button" data-action="subtitles.edit-undo"></button><button type="button" data-action="subtitles.edit-redo"></button>'
            + '<button type="button" data-action="subtitles.edit-set-in"></button><button type="button" data-action="subtitles.edit-set-out"></button>'
            + '<button type="button" data-action="subtitles.edit-delete"></button>'
            + '<button type="button" data-action="subtitles.edit-wave" data-edit-wave-toggle aria-pressed="false"><span data-edit-wave-label>Show Waveform</span></button>'
            + `<div data-edit-wave data-video-id="42" data-language="${language}" data-mercure-url="/.well-known/mercure?topic=%2Fsubtitles%2Fwaveform%2F42" hidden></div>`
            + '<div data-edit-table></div><div data-step-player></div></div></div>';
        root.querySelector('[data-edit-cues]').textContent = JSON.stringify(cues);
        document.body.append(root);
        beginStep('edit', ['external:1']);
        setFocus('external:1');
        paintEdit(root);
        return root;
    }

    const two = [
        {key: 'a', start: 1000, end: 2000, text: 'One'},
        {key: 'b', start: 1500, end: 4000, text: 'Two'},
    ];
    const click = (element, init = {}) => element.dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1, ...init}));
    const pointer = (element, type, init = {}) => element.dispatchEvent(new MouseEvent(type, {bubbles: true, cancelable: true, button: 0, buttons: type === 'pointerup' ? 0 : 1, ...init}));

    // The table is drawn again after a change on the next turn, and the first change of a file
    // has the server draw step 2 again, which `paintEdit` stands in for here.
    async function redrawn(root) {
        await new Promise((resolve) => setTimeout(resolve, 0));
        paintEdit(root);
    }

    async function show(root) {
        click(root.querySelector('[data-action="subtitles.edit-wave"]'));
        await vi.waitFor(() => expect(root.querySelector('[data-wave-cue]')).not.toBeNull());
        const view = root.querySelector('[data-wave-view]');
        Object.defineProperty(view, 'clientWidth', {value: 1200, configurable: true});
        view.getBoundingClientRect = () => ({left: 0, width: 1200, top: 0, height: 128, right: 1200, bottom: 128});
    }

    it('stays hidden, and reads nothing, until a person presses Show Waveform', async () => {
        const root = panel(two);

        expect(root.querySelector('[data-edit-wave]').hidden).toBe(true);
        expect(fetched).not.toHaveBeenCalled();

        await show(root);

        expect(root.querySelector('[data-edit-wave]').hidden).toBe(false);
        expect(fetched).toHaveBeenCalledTimes(1);
        expect(fetched.mock.calls[0][0]).toMatch(/^\/ui\/subtitles\/waveform\?media_file_id=42&language=en&page=[0-9a-z-]{8,}$/);
        const toggle = root.querySelector('[data-edit-wave-toggle]');
        expect(toggle.getAttribute('aria-pressed')).toBe('true');
        expect(toggle.textContent).toBe('Hide Waveform');
    });

    it('reads the video again for a subtitle in another language, whose track may be another', async () => {
        await show(panel(two, 'en'));
        document.body.replaceChildren();
        resetEdit();
        beginStep('', []);
        const japanese = panel(two, 'ja&x');
        await vi.waitFor(() => expect(japanese.querySelector('[data-wave-cue]')).not.toBeNull());

        expect(fetched.mock.calls.map((call) => String(call[0]).replace(/&page=.*$/, ''))).toEqual([
            '/ui/subtitles/waveform?media_file_id=42&language=en',
            '/ui/subtitles/waveform?media_file_id=42&language=ja%26x',
        ]);
    });

    it('draws a box for each cue, the overlapping one on the second row', async () => {
        const root = panel(two);
        await show(root);

        const boxes = [...root.querySelectorAll('[data-wave-cue]')];
        expect(boxes.map((box) => box.style.top)).toEqual(['0px', '27px']);
        expect(boxes[0].dataset.tooltip).toBe('Cue 1, 0:00:01.000 to 0:00:02.000');
    });

    it('draws at the width the strip has once the Edit step drew its rows again, not at a width it had while they changed', async () => {
        const root = panel(two);
        await show(root);
        const view = root.querySelector('[data-wave-view]');
        let width = 105;
        Object.defineProperty(view, 'clientWidth', {get: () => width, configurable: true});

        paintEdit(root);
        width = 1200;
        await new Promise((resolve) => setTimeout(resolve, 0));

        // Cue 2 lasts 2.5 of the 12 seconds the strip shows.
        expect(root.querySelector('[data-wave-cue="1"]').style.width).toBe('250px');
    });

    it('selects a row by a click on its box, with Ctrl adding to the selection', async () => {
        const root = panel(two);
        await show(root);

        pointer(root.querySelector('[data-wave-cue="1"]'), 'pointerdown', {clientX: 300});
        pointer(root.querySelector('[data-wave-cue="1"]'), 'pointerup', {clientX: 300});
        expect(root.querySelector('[data-edit-row="1"]').classList.contains('is-selected')).toBe(true);
        expect(root.querySelector('[data-wave-cue="1"]').classList.contains('is-selected')).toBe(true);

        pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerdown', {clientX: 100});
        pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerup', {clientX: 100, ctrlKey: true});
        expect([...root.querySelectorAll('[data-edit-row].is-selected')].length).toBe(2);
    });

    it('leaves a Ctrl-click on a box on a Mac to the menu, as macOS sends it as a right-click, and adds a box with Cmd', async () => {
        document.documentElement.dataset.commandKey = 'Cmd';
        try {
            const root = panel(two);
            await show(root);
            pointer(root.querySelector('[data-wave-cue="1"]'), 'pointerdown', {clientX: 300});
            pointer(root.querySelector('[data-wave-cue="1"]'), 'pointerup', {clientX: 300});

            pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerdown', {clientX: 100, ctrlKey: true});
            pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerup', {clientX: 100, ctrlKey: true});
            expect([...root.querySelectorAll('[data-edit-row].is-selected')].map((r) => r.dataset.editRow)).toEqual(['1']);

            pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerdown', {clientX: 100, metaKey: true});
            pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerup', {clientX: 100, metaKey: true});
            expect([...root.querySelectorAll('[data-edit-row].is-selected')].length).toBe(2);
        } finally {
            delete document.documentElement.dataset.commandKey;
        }
    });

    it('shows a drag in the row as it goes, takes it as one change, and leaves the view where it was', async () => {
        const root = panel(two);
        await show(root);
        const range = root.querySelector('[data-wave-range]').textContent;
        const edge = root.querySelector('[data-wave-cue="0"] [data-wave-edge="end"]');

        // 12 seconds over 1200 pixels, so 50 pixels is half a second.
        pointer(edge, 'pointerdown', {clientX: 200});
        pointer(edge, 'pointermove', {clientX: 230});
        pointer(root.querySelector('[data-wave-cues]'), 'pointermove', {clientX: 250});
        expect(root.querySelector('[data-edit-row="0"] [data-edit-field="end"]').value).toBe('0:00:02.500');
        pointer(root.querySelector('[data-wave-cues]'), 'pointerup', {clientX: 250});
        await redrawn(root);

        expect(root.querySelector('[data-edit-row="0"] [data-edit-field="end"]').value).toBe('0:00:02.500');
        expect(root.querySelector('[data-wave-range]').textContent).toBe(range);
        expect(root.querySelector('[data-action="subtitles.edit-undo"]').disabled).toBe(false);

        click(root.querySelector('[data-action="subtitles.edit-undo"]'));
        await redrawn(root);
        expect(root.querySelector('[data-edit-row="0"] [data-edit-field="end"]').value).toBe('0:00:02.000');
        expect(root.querySelector('[data-action="subtitles.edit-undo"]').disabled).toBe(true);
    });

    it('moves the selected cue a tenth of a second with Shift and an arrow key, as one change', async () => {
        const root = panel(two);
        await show(root);
        pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerdown', {clientX: 100});
        pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerup', {clientX: 100});

        root.querySelector('[data-wave-view]').dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', shiftKey: true, bubbles: true}));
        await redrawn(root);

        expect(root.querySelector('[data-edit-row="0"] [data-edit-field="start"]').value).toBe('0:00:01.100');
        expect(root.querySelector('[data-edit-row="0"] [data-edit-field="end"]').value).toBe('0:00:02.100');
    });

    it('takes every press of a held key, also those that come before the table is drawn again', async () => {
        const root = panel(two);
        await show(root);
        pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerdown', {clientX: 100});
        pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerup', {clientX: 100});
        const view = root.querySelector('[data-wave-view]');

        view.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', shiftKey: true, bubbles: true}));
        view.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', shiftKey: true, bubbles: true}));
        view.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowLeft', ctrlKey: true, bubbles: true}));
        await redrawn(root);

        expect(root.querySelector('[data-edit-row="0"] [data-edit-field="start"]').value).toBe('0:00:01.100');
        expect(root.querySelector('[data-edit-row="0"] [data-edit-field="end"]').value).toBe('0:00:02.200');
    });

    it('names Cmd on a Mac and moves the start with it there, and leaves the Windows key alone elsewhere', async () => {
        const move = async (dataset) => {
            Object.assign(document.documentElement.dataset, dataset);
            const root = panel(two);
            await show(root);
            pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerdown', {clientX: 100});
            pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerup', {clientX: 100});
            const view = root.querySelector('[data-wave-view]');
            view.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowLeft', metaKey: true, bubbles: true}));
            await redrawn(root);

            return [
                root.querySelector('[data-edit-row="0"] [data-edit-field="start"]').value,
                view.getAttribute('aria-keyshortcuts').split(' ')[4],
                root.querySelector('[data-step="1"]').dataset.tooltip,
            ];
        };

        try {
            expect(await move({commandKey: 'Cmd'})).toEqual(['0:00:00.900', 'Meta+ArrowLeft', 'Zoom out (the minus key, or Cmd and the mouse wheel)']);
            expect(await move({commandKey: 'Ctrl'})).toEqual(['0:00:01.000', 'Control+ArrowLeft', 'Zoom out (the minus key, or Ctrl and the mouse wheel)']);
        } finally {
            delete document.documentElement.dataset.commandKey;
        }
    });

    it('moves the video to the time of a click on the sound', async () => {
        const root = panel(two);
        await show(root);
        player.seek.mockClear();

        const range = root.querySelector('[data-wave-range]').textContent;
        click(root.querySelector('[data-wave-view] canvas'), {clientX: 600});

        expect(player.seek).toHaveBeenCalledTimes(1);
        expect(root.querySelector('[data-wave-range]').textContent).toBe(range);
    });

    describe('the rows of the strip', () => {
        const height = (root) => root.querySelector('[data-wave-view]').style.getPropertyValue('--sm-wave-height');
        const apart = [
            {key: 'a', start: 1000, end: 2000, text: 'One'},
            {key: 'b', start: 3000, end: 4000, text: 'Two'},
            {key: 'c', start: 40000, end: 41000, text: 'Three'},
        ];

        it('is one row tall when no cue overlaps another, and two when one does anywhere in the subtitle', async () => {
            const flat = panel(apart);
            await show(flat);
            expect(height(flat)).toBe('101px');

            document.body.replaceChildren();
            resetEdit();
            // The overlap is 40 seconds in, outside the 12 seconds in view.
            const later = panel([...apart, {key: 'd', start: 40500, end: 42000, text: 'Four'}]);
            await vi.waitFor(() => expect(later.querySelector('[data-wave-cue]')).not.toBeNull());
            expect(height(later)).toBe('128px');
        });

        it('changes when the drag that makes the first overlap, or ends the last one, is let go, and never during it', async () => {
            const root = panel(apart);
            await show(root);
            const boxes = () => root.querySelector('[data-wave-cues]');
            const drawn = async () => {
                await redrawn(root);
                await new Promise((resolve) => setTimeout(resolve, 0));
            };

            pointer(root.querySelector('[data-wave-cue="0"] [data-wave-edge="end"]'), 'pointerdown', {clientX: 200});
            pointer(boxes(), 'pointermove', {clientX: 350});
            expect(root.querySelector('[data-edit-row="0"] [data-edit-field="end"]').value).toBe('0:00:03.500');
            expect(height(root)).toBe('101px');
            expect(root.querySelector('[data-wave-cue="0"]').classList.contains('is-dragged')).toBe(true);
            pointer(boxes(), 'pointerup', {clientX: 350});
            await drawn();
            expect(height(root)).toBe('128px');

            pointer(root.querySelector('[data-wave-cue="0"] [data-wave-edge="end"]'), 'pointerdown', {clientX: 350});
            pointer(boxes(), 'pointermove', {clientX: 200});
            expect(height(root)).toBe('128px');
            pointer(boxes(), 'pointerup', {clientX: 200});
            await drawn();
            expect(height(root)).toBe('101px');
        });
    });

    describe('a drag past the edge', () => {
        /** @type {((now: number) => void)[]} */
        let frames;
        let now;
        const far = [{key: 'a', start: 1000, end: 2000, text: 'One'}, {key: 'b', start: 50000, end: 52000, text: 'Two'}];
        const start = (root) => /^(\S+) to/.exec(root.querySelector('[data-wave-range]').textContent)[1];
        const field = (root, name) => root.querySelector(`[data-edit-row="0"] [data-edit-field="${name}"]`).value;
        const boxes = (root) => root.querySelector('[data-wave-cues]');

        beforeEach(() => {
            frames = [];
            now = 0;
            vi.stubGlobal('requestAnimationFrame', (run) => frames.push(run));
            vi.stubGlobal('cancelAnimationFrame', (id) => {
                if (id > 0 && frames[id - 1]) {
                    frames.splice(id - 1, 1);
                }
            });
        });

        /** Runs the frames that wait, one after another, for `ms`. */
        function run(ms) {
            for (let gone = 0; gone < ms && frames.length > 0; gone += 16) {
                now += 16;
                frames.splice(0).forEach((frame) => frame(now));
            }
        }

        it('scrolls that way while the pointer rests outside, keeps the edge at the view\'s edge, and stops when it comes back', async () => {
            const root = panel(far);
            await show(root);
            pointer(root.querySelector('[data-wave-cue="0"] [data-wave-edge="end"]'), 'pointerdown', {clientX: 200});
            pointer(boxes(root), 'pointermove', {clientX: 1260});
            expect(field(root, 'end')).toBe('0:00:12.000');

            run(1000);
            const reached = start(root);
            const seconds = Number(reached.slice(5));
            expect(seconds).toBeGreaterThan(1);
            // The end stays at the right edge of the 12 seconds in view.
            expect(Number(field(root, 'end').slice(5))).toBeCloseTo(seconds + 12, 1);

            pointer(boxes(root), 'pointermove', {clientX: 1100});
            run(1000);
            expect(start(root)).toBe(reached);
            expect(Number(field(root, 'end').slice(5))).toBeCloseTo(seconds + 11, 1);

            pointer(boxes(root), 'pointerup', {clientX: 1100});
            await redrawn(root);
            expect(root.querySelector('[data-action="subtitles.edit-undo"]').disabled).toBe(false);
            click(root.querySelector('[data-action="subtitles.edit-undo"]'));
            await redrawn(root);
            expect(field(root, 'end')).toBe('0:00:02.000');
            expect(root.querySelector('[data-action="subtitles.edit-undo"]').disabled).toBe(true);
        });

        it('goes faster the further out the pointer is', async () => {
            const reach = async (clientX) => {
                const root = panel(far);
                await show(root);
                pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerdown', {clientX: 150});
                pointer(boxes(root), 'pointermove', {clientX});
                run(500);
                pointer(boxes(root), 'pointerup', {clientX});
                const seconds = Number(start(root).slice(5));
                document.body.replaceChildren();
                resetEdit();
                resetStrip();
                beginStep('', []);
                return seconds;
            };

            const near = await reach(1210);
            const further = await reach(1320);

            expect(near).toBeGreaterThan(0);
            expect(further).toBeGreaterThan(near * 2);
        });

        it('stops at the video\'s end and start, and when the box is let go', async () => {
            const root = panel(far);
            await show(root);
            pointer(root.querySelector('[data-wave-cue="0"]'), 'pointerdown', {clientX: 150});
            pointer(boxes(root), 'pointermove', {clientX: 1500});
            run(60000);
            expect(frames).toHaveLength(0);
            expect(start(root)).toBe('0:00:48.000');

            pointer(boxes(root), 'pointermove', {clientX: -400});
            run(60000);
            expect(frames).toHaveLength(0);
            expect(start(root)).toBe('0:00:00.000');
            expect(field(root, 'start')).toBe('0:00:00.000');

            pointer(boxes(root), 'pointermove', {clientX: 1400});
            run(200);
            const left = start(root);
            expect(left).not.toBe('0:00:00.000');
            pointer(boxes(root), 'pointerup', {clientX: 1400});
            run(1000);
            expect(start(root)).toBe(left);
        });

        it('does not scroll on where an edge can go no further', async () => {
            const root = panel(far);
            await show(root);
            pointer(root.querySelector('[data-wave-cue="0"] [data-wave-edge="start"]'), 'pointerdown', {clientX: 100});
            pointer(boxes(root), 'pointermove', {clientX: 1400});
            run(1000);

            expect(field(root, 'start')).toBe('0:00:01.900');
            expect(start(root)).toBe('0:00:00.000');
        });
    });

    it('says so when the sound could not be read', async () => {
        fetched.mockImplementation(async () => new Response('', {status: 422}));
        const root = panel(two);

        click(root.querySelector('[data-action="subtitles.edit-wave"]'));

        await vi.waitFor(() => expect(root.querySelector('[data-wave-note]').textContent).toBe('Tabularr could not read the sound of this video.'));
    });

    it('says in its own words that a video with no audio track has no sound', async () => {
        fetched.mockImplementation(async () => Response.json({ok: false, error: {code: 'waveform_no_audio', message: 'The video has no audio track, so it has no sound to draw.'}}, {status: 422}));
        const root = panel(two);

        click(root.querySelector('[data-action="subtitles.edit-wave"]'));

        await vi.waitFor(() => expect(root.querySelector('[data-wave-note]').textContent).toBe('The video has no audio track, so it has no sound to draw.'));
    });

    describe('a first read', () => {
        /** @param {string} name @returns {(frame: {data: unknown}) => void} */
        function handlerOf(name) {
            const call = vi.mocked(onMercureEvent).mock.calls.findLast((args) => args[0] === name);
            expect(call).toBeDefined();
            return /** @type {(frame: {data: unknown}) => void} */ (call?.[1]);
        }

        /** The server answers that the page waits for track 1, and starts its read. */
        function reading() {
            fetched.mockImplementation(async () => Response.json({ok: true, data: {audio_stream: 1, read_minutes: 0, total_minutes: null}}, {status: 202}));
        }

        /** @param {number} call @returns {string} the wait name the page sent in that request */
        const waitOf = (call) => new URL(String(fetched.mock.calls[call][0]), 'http://x').searchParams.get('page') ?? '';

        beforeEach(() => {
            vi.mocked(onMercureEvent).mockClear();
            vi.mocked(onMercureOpen).mockClear();
            vi.mocked(postFormBeacon).mockClear();
        });

        it('asks once, which starts the read on the server, and says how far its own track has got', async () => {
            reading();
            const root = panel(two);
            click(root.querySelector('[data-action="subtitles.edit-wave"]'));
            const note = () => root.querySelector('[data-wave-note]');
            await vi.waitFor(() => expect(note().textContent).toContain('It has read 0 minutes'));

            expect(fetched).toHaveBeenCalledTimes(1);
            expect(fetched.mock.calls[0][0]).not.toContain('read=');
            expect(vi.mocked(addMercureTopicsFromUrl)).toHaveBeenCalledWith('waveform:42:en', '/.well-known/mercure?topic=%2Fsubtitles%2Fwaveform%2F42');
            expect(note().textContent).toBe('Tabularr is reading the sound of the video. It has read 0 minutes of the video. Stop');

            const progress = handlerOf('subtitles.waveform.read.progress');
            progress({data: JSON.stringify({media_file_id: 42, audio_stream: 0, read_minutes: 99, total_minutes: 185})});
            progress({data: JSON.stringify({media_file_id: 41, audio_stream: 1, read_minutes: 98, total_minutes: 185})});
            progress({data: JSON.stringify({media_file_id: 42, audio_stream: 1, read_minutes: 12, total_minutes: 185})});

            expect(note().textContent).toBe("Tabularr is reading the sound of the video. It has read 12 of the video's 185 minutes. Stop");
            expect(note().querySelector('[data-action="subtitles.wave-stop"]')).not.toBeNull();
        });

        it('asks again under the same wait when live updates come back, because the end may have been missed', async () => {
            reading();
            const root = panel(two);
            click(root.querySelector('[data-action="subtitles.edit-wave"]'));
            await vi.waitFor(() => expect(root.querySelector('[data-wave-note]').textContent).toContain('It has read 0'));

            vi.mocked(onMercureOpen).mock.calls.at(-1)?.[0]();

            await vi.waitFor(() => expect(fetched).toHaveBeenCalledTimes(2));
            expect(waitOf(1)).toBe(waitOf(0));
        });

        it('draws the sound when the read ended', async () => {
            reading();
            const root = panel(two);
            click(root.querySelector('[data-action="subtitles.edit-wave"]'));
            await vi.waitFor(() => expect(root.querySelector('[data-wave-note]').textContent).toContain('It has read 0'));
            fetched.mockImplementation(async () => new Response(new Uint8Array(6000).fill(128), {status: 200}));

            handlerOf('subtitles.waveform.read.ended')({data: {media_file_id: 42, audio_stream: 1, read: true}});

            await vi.waitFor(() => expect(root.querySelector('[data-wave-cue]')).not.toBeNull());
            expect(root.querySelector('[data-wave-note]').hidden).toBe(true);
        });

        it('says so when the read failed', async () => {
            reading();
            const root = panel(two);
            click(root.querySelector('[data-action="subtitles.edit-wave"]'));
            await vi.waitFor(() => expect(root.querySelector('[data-wave-note]').textContent).toContain('It has read 0'));

            handlerOf('subtitles.waveform.read.ended')({data: {media_file_id: 42, audio_stream: 1, read: false}});

            expect(root.querySelector('[data-wave-note]').textContent).toBe('Tabularr could not read the sound of this video.');
        });

        it('stops waiting on Stop, hides the strip, and waits again under a new name the next time it is shown', async () => {
            reading();
            const root = panel(two);
            click(root.querySelector('[data-action="subtitles.edit-wave"]'));
            await vi.waitFor(() => expect(root.querySelector('[data-wave-note]').textContent).toContain('It has read 0'));

            click(root.querySelector('[data-action="subtitles.wave-stop"]'));

            expect(vi.mocked(postFormBeacon)).toHaveBeenCalledWith('/ui/subtitles/waveform/release', {media_file_id: 42, page: waitOf(0)});
            expect(root.querySelector('[data-edit-wave]').hidden).toBe(true);
            expect(root.querySelector('[data-edit-wave-toggle]').textContent).toBe('Show Waveform');
            expect(document.activeElement).toBe(root.querySelector('[data-edit-wave-toggle]'), 'Stop is gone, so the focus moves to the button that shows the waveform again.');

            fetched.mockImplementation(async () => new Response(new Uint8Array(6000).fill(128), {status: 200}));
            await show(root);
            expect(fetched).toHaveBeenCalledTimes(2);
            expect(waitOf(1)).not.toBe(waitOf(0));
        });

        it('stops waiting when the waveform is hidden or the page is left', async () => {
            reading();
            const root = panel(two);
            click(root.querySelector('[data-action="subtitles.edit-wave"]'));
            await vi.waitFor(() => expect(fetched).toHaveBeenCalledTimes(1));
            click(root.querySelector('[data-action="subtitles.edit-wave"]'));
            expect(vi.mocked(postFormBeacon)).toHaveBeenCalledTimes(1);

            click(root.querySelector('[data-action="subtitles.edit-wave"]'));
            await vi.waitFor(() => expect(fetched).toHaveBeenCalledTimes(2));
            window.dispatchEvent(new Event('pagehide'));

            expect(vi.mocked(postFormBeacon)).toHaveBeenCalledTimes(2);
            window.dispatchEvent(new Event('pagehide'));
            expect(vi.mocked(postFormBeacon)).toHaveBeenCalledTimes(2);
        });
    });
});
