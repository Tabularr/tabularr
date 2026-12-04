/**
 * Step 2's Convert panel: the target format sets a run option and asks for step 2 again,
 * and Before and After choose what the sample and the video show without a request.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {afterSubtitles, paintConvert, resetConvert} from 'app/subtitle-step-convert';
import {useSubtitles} from 'app/subtitle-step-player';
import {beginStep, endStep, STEP_RENDER_EVENT, stepOptions, usePreset} from 'app/subtitle-step-table';

vi.mock('app/subtitle-step-player', () => ({showVideo: vi.fn(), useSubtitles: vi.fn()}));

const AFTER = {kind: 'ass', text: '[Script Info]\nScriptType: v4.00+\n'};

function drawPanel(after = AFTER) {
    document.body.innerHTML = `<div id="subtitle-manager"><div class="sm-cv" data-convert-panel>
        <button data-action="subtitles.convert-side" data-side="before">Before</button>
        <button data-action="subtitles.convert-side" data-side="after">After</button>
        <button data-action="subtitles.convert-target" data-target="srt" data-default="srt">SRT</button>
        <button data-action="subtitles.convert-target" data-target="ass" data-default="srt">ASS</button>
        ${after === null ? '' : `<script type="application/json" data-step-after-text>${JSON.stringify(after)}</script>`}
        <div data-step-player hidden></div></div></div>`;
    return /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
}

/** @param {HTMLElement} root @param {string} selector */
function click(root, selector) {
    /** @type {HTMLElement} */ (root.querySelector(selector)).click();
}

describe('the Convert panel of step 2', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let render;

    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        render = vi.fn();
        document.addEventListener(STEP_RENDER_EVENT, render);
        beginStep('convert', ['external:12:/tv/show.en.srt']);
        resetConvert();
    });

    afterEach(() => {
        document.removeEventListener(STEP_RENDER_EVENT, render);
        endStep();
        document.body.innerHTML = '';
        vi.clearAllMocks();
    });

    it('shows After by default and gives the video the text the Apply writes', () => {
        const root = drawPanel();

        paintConvert(root);

        const panel = /** @type {HTMLElement} */ (root.querySelector('[data-convert-panel]'));
        expect(panel.dataset.sideShown).toBe('after');
        expect(root.querySelector('button[data-side="after"]')?.getAttribute('aria-pressed')).toBe('true');
        expect(useSubtitles).toHaveBeenCalledWith(root, [AFTER]);
    });

    it('switches to Before without a request and gives the video its source back', () => {
        const root = drawPanel();
        paintConvert(root);

        click(root, 'button[data-side="before"]');

        expect(/** @type {HTMLElement} */ (root.querySelector('[data-convert-panel]')).dataset.sideShown).toBe('before');
        expect(useSubtitles).toHaveBeenLastCalledWith(root, null);
        expect(render).not.toHaveBeenCalled();

        paintConvert(drawPanel());
        expect(useSubtitles).toHaveBeenLastCalledWith(expect.anything(), null);
    });

    it('sets the target as a run option and leaves the default as no value', () => {
        const root = drawPanel();
        usePreset('4', {target_format: 'ass', font: 'Georgia'});

        click(root, '[data-target="srt"]');
        expect(stepOptions()).toEqual({font: 'Georgia'});

        click(root, '[data-target="ass"]');
        expect(stepOptions()).toEqual({font: 'Georgia', target_format: 'ass'});
        expect(render).toHaveBeenCalledTimes(2);
    });

    it('reads no After from a panel without one', () => {
        expect(afterSubtitles(drawPanel(null))).toBeNull();
        expect(afterSubtitles(drawPanel({kind: 'text', text: '1\n00:00:01,000 --> 00:00:02,000\nHi\n'}))).toEqual([{kind: 'text', text: '1\n00:00:01,000 --> 00:00:02,000\nHi\n'}]);
    });
});
