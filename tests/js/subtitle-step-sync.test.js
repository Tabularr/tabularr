/**
 * Step 2's Basic Sync panel: a value change retimes the cue list and the video in the browser
 * with the task's rule, and once the change ends it sets the run options and asks for step 2
 * again.
 */
import fs from 'node:fs';
import path from 'node:path';
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {openMenu, resetMenusForTests} from 'app/menu-controller';
import {changeOf, controlsKey, cueTimes, describeChange, paintSync, resetSync, retimeText, TIME} from 'app/subtitle-step-sync';
import {useSubtitles} from 'app/subtitle-step-player';
import {beginStep, endStep, setOption, STEP_RENDER_EVENT, stepOptions, usePreset} from 'app/subtitle-step-table';

vi.mock('app/subtitle-step-player', () => ({showVideo: vi.fn(), useSubtitles: vi.fn(), stepPlayer: vi.fn(() => null)}));

const SOURCE = {kind: 'text', text: '1\n00:00:01,000 --> 00:00:02,000\nCredits\n\n2\n00:00:05,000 --> 00:00:07,000\nHello.\n'};

/**
 * @param {{offset?: number, speed?: string, factor?: string, after?: object | null, hundredths?: boolean}} [values]
 */
function drawPanel({offset = 0, speed = 'none', factor = '1', after = null, hundredths = false, note = ''} = {}) {
    const combo = JSON.stringify({name: 'sync_speed', value: speed, options: [{value: 'none', label: 'No Change'}, {value: '25_24', label: '25 to 24'}, {value: 'custom', label: 'Custom'}]});
    document.body.innerHTML = `<div id="subtitle-manager"><div class="sm-sync" data-sync-panel data-hundredths="${hundredths ? '1' : '0'}"
            data-sync-rendered='${JSON.stringify({offset_ms: offset, speed, speed_factor: Number(factor)})}'>
        <div data-sync-controls data-step-keep="${controlsKey(offset, speed, Number(factor))}"></div>
        <button data-action="subtitles.sync-nudge" data-direction="-1">-</button>
        <input type="number" value="${offset}" data-sync-field="offset_ms" data-action-input="subtitles.sync-live" data-action-change="subtitles.sync-commit">
        <button data-action="subtitles.sync-nudge" data-direction="1">+</button>
        <button data-action="subtitles.sync-step" data-step="10">10 ms</button>
        <button data-action="subtitles.sync-step" data-step="100">100 ms</button>
        <button data-action="subtitles.sync-step" data-step="1000">1 s</button>
        <span data-sync-readout></span>
        <div data-combo='${combo}' data-action-change="subtitles.sync-speed"><input type="hidden" name="sync_speed" value="${speed}"></div>
        <label data-sync-factor hidden><input type="number" value="${factor}" data-sync-field="speed_factor" data-action-input="subtitles.sync-live" data-action-change="subtitles.sync-commit"></label>
        <span data-sync-count></span>
        ${note}
        <div data-step-player hidden></div>
        <script type="application/json" data-sync-source>${JSON.stringify(SOURCE)}</script>
        ${after === null ? '' : `<script type="application/json" data-sync-after>${JSON.stringify(after)}</script>`}
        <table data-sync-cues><tbody>
            <tr data-start="1000" data-end="2000"><td>1</td><td data-sync-new="start"></td><td data-sync-new="end"></td></tr>
            <tr data-start="5000" data-end="7000"><td>2</td><td data-sync-new="start"></td><td data-sync-new="end"></td></tr>
        </tbody></table></div></div>`;
    return /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
}

/** @param {HTMLElement} root @param {number} row */
const newTimes = (root, row) => Array.from(root.querySelectorAll('[data-sync-cues] tbody tr')[row].querySelectorAll('[data-sync-new]')).map((cell) => cell.textContent);

describe('the Basic Sync panel of step 2', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let render;

    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        vi.useFakeTimers();
        render = vi.fn();
        document.addEventListener(STEP_RENDER_EVENT, render);
        beginStep('sync', ['external:12:/tv/show.en.srt']);
        resetSync();
    });

    afterEach(() => {
        document.removeEventListener(STEP_RENDER_EVENT, render);
        endStep();
        document.body.innerHTML = '';
        vi.clearAllMocks();
        vi.useRealTimers();
        resetMenusForTests();
    });

    it('scales from the start, then moves, and removes a cue that ends before zero', () => {
        expect(cueTimes(25_000, 50_000, changeOf(1000, '25_24', 1), false)).toEqual([27_042, 53_083]);
        expect(cueTimes(1000, 2000, changeOf(-2500, 'none', 1), false)).toBeNull();
        expect(cueTimes(1000, 4000, changeOf(-2500, 'none', 1), false)).toEqual([0, 1500]);
        expect(cueTimes(1000, 2000, changeOf(1255, 'none', 1), true)).toEqual([2260, 3260]);
    });

    it('refuses a factor and an offset out of range as the task does', () => {
        expect(changeOf(0, 'custom', 2.5).problem).toBe('The custom speed factor is outside 0.5 to 2.');
        expect(changeOf(0, 'custom', NaN).problem).toBe('The custom speed factor is outside 0.5 to 2.');
        expect(changeOf(36_000_001, 'none', 1).problem).toBe('The offset is more than ten hours.');
        expect(changeOf(0, 'warp', 1).problem).toBe('The speed is not one Basic Sync knows.');
    });

    it('says the change in the words the task report uses', () => {
        expect(describeChange(changeOf(1250, 'none', 1), 'No Change')).toBe('Later by 1.25 s');
        expect(describeChange(changeOf(-500, '25_24', 1), '25 to 24')).toBe('Earlier by 0.5 s, speed 25 to 24 fps');
        expect(describeChange(changeOf(0, 'custom', 1.0427), 'Custom')).toBe('Speed times 1.0427');
        expect(describeChange(changeOf(0, 'none', 1), 'No Change')).toBe('No timing change');
    });

    it('retimes SRT, WebVTT and ASS text for the video and keeps every other byte', () => {
        const change = changeOf(1500, 'none', 1);
        expect(retimeText('1\r\n00:00:01,000 --> 00:00:02,000 X1:2\r\nA\r\n', 'text', change)).toBe('1\r\n00:00:02,500 --> 00:00:03,500 X1:2\r\nA\r\n');
        expect(retimeText('WEBVTT\n\n00:01.000 --> 00:02.000\nA\n', 'text', change)).toBe('WEBVTT\n\n00:00:02.500 --> 00:00:03.500\nA\n');
        expect(retimeText('2\r\n00:00:01,000 ~ 00:00:02,000 \r\nA\r\n', 'text', change)).toBe('2\r\n00:00:02,500 ~ 00:00:03,500 \r\nA\r\n');
        const inText = '1\n00:00:01,000 --> 00:00:02,000\nGo? 00:00:01.500 ~ 00:00:02.000 Now.\nFrom 00:00:01,500 ~ 00:00:02,000\n';
        expect(retimeText(inText, 'text', change)).toBe(inText.replace('00:00:01,000 --> 00:00:02,000', '00:00:02,500 --> 00:00:03,500'));
        expect(retimeText('[Events]\nDialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hi, there\n', 'ass', change))
            .toBe('[Events]\nDialogue: 0,0:00:02.50,0:00:03.50,Default,,0,0,0,,Hi, there\n');
    });

    it('reads the cue times the PHP readers read', () => {
        const php = fs.readFileSync(path.resolve(import.meta.dirname, '..', '..', 'src/MediaProcessing/Subtitles/CueTime.php'), 'utf8');

        expect(/PATTERN = '([^']+)'/.exec(php)?.[1]).toBe(TIME);
    });

    it('rounds a half away from zero, as the task does', () => {
        expect(retimeText('[Events]\nDialogue: 0,0:00:25.00,0:00:50.00,Default,,0,0,0,,{\\t(-25,75,\\fs40)}A\n', 'ass', changeOf(0, 'custom', 0.98)))
            .toContain('{\\t(-25,74,\\fs40)}A');
    });

    it('scales the lengths inside an ASS event by the speed, as the task does', () => {
        const event = (start, end, text) => `[Events]\r\nDialogue: 0,${start},${end},Default,,0,0,0,,${text}\r\n`;
        const source = '{\\k50}La {\\kf13}la{\\KO13}la{\\kt100} {\\t(0,500,\\fs40\\clip(0,0,9,9))\\t(2,\\fs9)\\move(1,2,3,4,500,1000)\\move(1,2,3,4)\\fad(200,300)\\fade(255,0,255,0,500,1000,1500)\\pos(100,200)}A \\k50';
        const faster = '{\\k48}La {\\kf12}la{\\KO13}la{\\kt96} {\\t(0,480,\\fs40\\clip(0,0,9,9))\\t(2,\\fs9)\\move(1,2,3,4,480,960)\\move(1,2,3,4)\\fad(192,288)\\fade(255,0,255,0,480,960,1440)\\pos(100,200)}A \\k50';

        expect(retimeText(event('0:00:25.00', '0:00:50.00', source), 'ass', changeOf(0, '24_25', 1))).toBe(event('0:00:24.00', '0:00:48.00', faster));
        expect(retimeText(event('0:00:25.00', '0:00:50.00', source), 'ass', changeOf(1000, 'none', 1))).toBe(event('0:00:26.00', '0:00:51.00', source));
        expect(retimeText(event('0:00:00.00', '0:00:00.00', source), 'ass', changeOf(0, '24_25', 1))).toBe(event('0:00:00.00', '0:00:00.00', source));
    });

    it('retimes the cue list and the video while the offset is typed, and asks for step 2 once it settles', () => {
        const root = drawPanel();
        paintSync(root);
        const offset = /** @type {HTMLInputElement} */ (root.querySelector('[data-sync-field="offset_ms"]'));

        offset.value = '-2500';
        offset.dispatchEvent(new Event('input', {bubbles: true}));

        expect(newTimes(root, 0)).toEqual(['Removed', '']);
        expect(newTimes(root, 1)).toEqual(['00:00:02,500', '00:00:04,500']);
        expect(root.querySelectorAll('tr.is-removed')).toHaveLength(1);
        expect(root.querySelector('[data-sync-readout]')?.textContent).toBe('Earlier by 2.5 s');
        expect(root.querySelector('[data-sync-count]')?.textContent).toBe('2 cues · 1 removed');
        expect(useSubtitles).toHaveBeenLastCalledWith(root, [{kind: 'text', text: '1\n00:00:00,000 --> 00:00:00,000\nCredits\n\n2\n00:00:02,500 --> 00:00:04,500\nHello.\n'}]);
        expect(render).not.toHaveBeenCalled();

        vi.advanceTimersByTime(400);

        expect(stepOptions()).toEqual({offset_ms: -2500});
        expect(render).toHaveBeenCalledTimes(1);
        expect(/** @type {HTMLElement} */ (root.querySelector('[data-sync-controls]')).dataset.stepKeep)
            .toBe('sync-controls:-2500:none:1', 'The redraw that brings these values keeps the controls.');
    });

    it('fills in the change the timing comparison found once, when the step opens', () => {
        const suggest = `<p data-sync-comparison data-sync-suggest='${JSON.stringify({offset_ms: -1400, speed: '25_24'})}'>About 1.4 seconds late.</p>`;
        paintSync(drawPanel({note: suggest}));

        expect(stepOptions()).toEqual({offset_ms: -1400, speed: '25_24'});
        expect(render).toHaveBeenCalledTimes(1);

        setOption('offset_ms', undefined);
        setOption('speed', undefined);
        paintSync(drawPanel({note: suggest}));
        expect(stepOptions()).toEqual({}, 'A redraw of the same step fills in nothing again.');
    });

    it('leaves a change the person made, or one the step opened with, as it is', () => {
        const suggest = `<p data-sync-comparison data-sync-suggest='${JSON.stringify({offset_ms: -1400, speed: 'none'})}'>About 1.4 seconds late.</p>`;
        const root = drawPanel();
        paintSync(root);
        /** @type {HTMLElement} */ (root.querySelector('[data-direction="1"]')).click();
        paintSync(drawPanel({offset: 100, note: suggest}));
        expect(stepOptions()).toEqual({offset_ms: 100});

        resetSync();
        paintSync(drawPanel({offset: -600, note: suggest}));
        expect(render).not.toHaveBeenCalled();
    });

    it('waits through a comparison that is still extracting, and fills in what it finds after', () => {
        paintSync(drawPanel({note: '<p data-sync-comparison data-step-pending>Tabularr is extracting the English subtitle.</p>'}));
        expect(stepOptions()).toEqual({});

        paintSync(drawPanel({note: `<p data-sync-comparison data-sync-suggest='${JSON.stringify({offset_ms: 2000, speed: 'none'})}'>About 2 seconds early.</p>`}));
        expect(stepOptions()).toEqual({offset_ms: 2000});
    });

    it('holds the redraw while a menu is open, so the speed list stays open', () => {
        const root = drawPanel();
        paintSync(root);
        /** @type {HTMLElement} */ (root.querySelector('[data-direction="1"]')).click();
        const list = document.createElement('div');
        root.append(list);
        const menu = openMenu({element: list, dismiss: () => list.remove()});
        vi.advanceTimersByTime(1200);
        expect(render).not.toHaveBeenCalled();

        menu.release();
        vi.advanceTimersByTime(400);
        expect(render).toHaveBeenCalledTimes(1);
        expect(stepOptions()).toEqual({offset_ms: 100});
    });

    it('sets the options at once, so an Apply right after a nudge sends the new offset', () => {
        const root = drawPanel();
        paintSync(root);

        /** @type {HTMLElement} */ (root.querySelector('[data-direction="1"]')).click();

        expect(stepOptions()).toEqual({offset_ms: 100});
        expect(render).not.toHaveBeenCalled();
    });

    it('keeps a nudge made while a redraw was on its way', () => {
        const root = drawPanel();
        paintSync(root);
        /** @type {HTMLElement} */ (root.querySelector('[data-direction="1"]')).click();
        vi.advanceTimersByTime(400);
        /** @type {HTMLElement} */ (root.querySelector('[data-direction="1"]')).click();
        const old = /** @type {HTMLElement} */ (root.querySelector('[data-sync-panel]'));
        const redrawn = /** @type {HTMLElement} */ (old.cloneNode(false));
        expect(/** @type {HTMLElement} */ (root.querySelector('[data-sync-controls]')).dataset.stepKeep)
            .toBe('sync-controls:100:none:1', 'The redraw of the first nudge keeps the controls of the second.');
        // The redraw moves the kept controls into a new panel and drops the old one.
        redrawn.append(...Array.from(old.childNodes));
        old.replaceWith(redrawn);

        vi.advanceTimersByTime(400);

        expect(stepOptions()).toEqual({offset_ms: 200});
        expect(render).toHaveBeenCalledTimes(2);
        expect(/** @type {HTMLElement} */ (root.querySelector('[data-sync-controls]')).dataset.stepKeep).toBe('sync-controls:200:none:1');
    });

    it('leaves a closed step alone', () => {
        const root = drawPanel();
        paintSync(root);
        /** @type {HTMLElement} */ (root.querySelector('[data-direction="1"]')).click();
        root.replaceChildren();
        endStep();

        vi.advanceTimersByTime(400);

        expect(render).not.toHaveBeenCalled();
        expect(stepOptions()).toEqual({});
    });

    it('retimes a time behind a direction mark and leaves a cue at zero there', () => {
        const change = changeOf(1500, 'none', 1);
        expect(retimeText('1\n‎00:00:01,000 --> 00:00:02,000\nA\n', 'text', change)).toBe('1\n‎00:00:02,500 --> 00:00:03,500\nA\n');
        expect(cueTimes(0, 0, changeOf(-1000, 'none', 1), true)).toEqual([0, 0]);
        expect(cueTimes(0, 0, changeOf(0, '25_24', 1), true)).toEqual([0, 0]);
    });

    it('nudges by the step size the user picked, ten times with Shift', () => {
        const root = drawPanel();
        paintSync(root);
        const offset = /** @type {HTMLInputElement} */ (root.querySelector('[data-sync-field="offset_ms"]'));

        /** @type {HTMLElement} */ (root.querySelector('[data-step="1000"]')).click();
        expect(root.querySelector('[data-step="1000"]')?.getAttribute('aria-pressed')).toBe('true');
        expect(offset.step).toBe('1000');
        /** @type {HTMLElement} */ (root.querySelector('[data-direction="1"]')).click();
        expect(offset.value).toBe('1000');
        root.querySelector('[data-direction="-1"]')?.dispatchEvent(new MouseEvent('click', {bubbles: true, shiftKey: true}));
        expect(offset.value).toBe('-9000');

        /** @type {HTMLElement} */ (root.querySelector('[data-step="10"]')).click();
        /** @type {HTMLElement} */ (root.querySelector('[data-direction="1"]')).click();
        expect(offset.value).toBe('-8990');
    });

    it('shows the custom factor for the Custom speed and sends the defaults as no value', () => {
        const root = drawPanel({offset: 500});
        usePreset('4', {offset_ms: 500});
        paintSync(root);
        const speed = /** @type {HTMLInputElement} */ (root.querySelector('input[name="sync_speed"]'));

        speed.value = 'custom';
        speed.dispatchEvent(new Event('change', {bubbles: true}));

        expect(/** @type {HTMLElement} */ (root.querySelector('[data-sync-factor]')).hidden).toBe(false);
        expect(stepOptions()).toEqual({offset_ms: 500, speed: 'custom'});
        expect(render).toHaveBeenCalledTimes(1);
    });

    it('plays the text the server drew while the values match it', () => {
        const after = {kind: 'text', text: 'drawn by the task engine'};
        const root = drawPanel({offset: 1500, after});

        paintSync(root);

        expect(useSubtitles).toHaveBeenLastCalledWith(root, [after]);
    });

    it('leaves the cue list alone while a value is out of range and says why', () => {
        const root = drawPanel({speed: 'custom', factor: '1'});
        paintSync(root);
        const factor = /** @type {HTMLInputElement} */ (root.querySelector('[data-sync-field="speed_factor"]'));

        factor.value = '3';
        factor.dispatchEvent(new Event('input', {bubbles: true}));

        expect(root.querySelector('[data-sync-readout]')?.textContent).toBe('The custom speed factor is outside 0.5 to 2.');
        expect(root.querySelector('[data-sync-readout]')?.classList.contains('is-invalid')).toBe(true);
        expect(newTimes(root, 1)).toEqual(['00:00:05,000', '00:00:07,000']);
    });
});
