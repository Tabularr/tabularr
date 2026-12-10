/**
 * Step 2's Sync to Speech panel: the switch feeds the step video the subtitle as it is now or as
 * Sync writes it, a Check button or a cue row plays the video from its line, the audio track asks
 * for step 2 again, and a refusal's Ask Bazarr to Sync presses the strip's own button.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {paintSpeech, paintViews, resetSpeech, seekSeconds, subtitleOf} from 'app/subtitle-step-speech';
import {stepPlayer, useSubtitles} from 'app/subtitle-step-player';
import {beginStep, endStep, STEP_RENDER_EVENT, stepOptions} from 'app/subtitle-step-table';

vi.mock('app/subtitle-step-player', () => ({showVideo: vi.fn(), useSubtitles: vi.fn(), stepPlayer: vi.fn(() => null)}));

const NOW = {kind: 'text', text: '1\n00:00:04,000 --> 00:00:05,000\nHola.\n'};
const AFTER = {kind: 'text', text: '1\n00:00:01,000 --> 00:00:02,000\nHola.\n'};

/**
 * @param {{hasAfter?: boolean, strip?: string}} [options]
 */
function drawPanel({hasAfter = true, strip = ''} = {}) {
    document.body.innerHTML = `<div id="subtitle-manager"><div data-speech-panel data-has-after="${hasAfter ? '1' : '0'}">
        <button data-action="subtitles.speech-view" data-view="now">Now</button>
        <button data-action="subtitles.speech-view" data-view="after">After the Sync</button>
        <button data-action="subtitles.speech-ask-bazarr" hidden>Ask Bazarr to Sync</button>
        <button class="part" data-action="subtitles.speech-seek" data-seek-ms="12000" data-view="after">Check</button>
        <table><tbody><tr class="cue" data-action="subtitles.speech-seek" data-now-ms="4000" data-after-ms="1000"><td>1</td></tr></tbody></table>
        <button class="track" data-action="subtitles.speech-track" data-track="2">Use the Spanish Audio Track</button>
        <div class="speeds" data-action-change="subtitles.speech-speeds"><input name="speech_speeds" value="pal"></div>
        <div data-step-player></div>
        <script type="application/json" data-speech-source>${JSON.stringify(NOW)}</script>
        ${hasAfter ? `<script type="application/json" data-speech-after>${JSON.stringify(AFTER)}</script>` : ''}
    </div>${strip}</div>`;

    return /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
}

const pressed = (root, view) => root.querySelector(`[data-view="${view}"][data-action="subtitles.speech-view"]`)?.getAttribute('aria-pressed');

describe('subtitle-step-speech', () => {
    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        resetSpeech();
        beginStep('speech', ['external:7:/m/a.es.srt']);
        vi.mocked(useSubtitles).mockClear();
        vi.mocked(stepPlayer).mockReset();
        vi.mocked(stepPlayer).mockReturnValue(null);
    });

    afterEach(() => {
        endStep();
        document.body.innerHTML = '';
    });

    it('marks the choice on a drawn step that is not in the page yet, the one a person picked included', () => {
        const root = drawPanel();
        paintSpeech(root);
        /** @type {HTMLElement} */ (root.querySelector('[data-view="now"]')).click();
        const template = document.createElement('template');
        template.innerHTML = root.innerHTML.replaceAll('aria-pressed="true"', 'aria-pressed="false"');

        expect(paintViews(template.content)).toBe('now');
        expect(template.content.querySelector('[data-view="now"]')?.getAttribute('aria-pressed')).toBe('true');
        expect(template.content.querySelector('[data-view="after"]')?.getAttribute('aria-pressed')).toBe('false');
    });

    it('shows the subtitle after the sync until a person picks Now', () => {
        const root = drawPanel();
        paintSpeech(root);

        expect(pressed(root, 'after')).toBe('true');
        expect(useSubtitles).toHaveBeenLastCalledWith(root, [AFTER]);

        /** @type {HTMLElement} */ (root.querySelector('[data-view="now"]')).click();

        expect(pressed(root, 'now')).toBe('true');
        expect(useSubtitles).toHaveBeenLastCalledWith(root, [NOW]);
    });

    it('shows the subtitle as it is when the check found nothing to write', () => {
        const root = drawPanel({hasAfter: false});
        paintSpeech(root);

        expect(pressed(root, 'now')).toBe('true');
        expect(subtitleOf(/** @type {HTMLElement} */ (root.querySelector('[data-speech-panel]')), 'after')).toBeNull();
        expect(useSubtitles).toHaveBeenLastCalledWith(root, [NOW]);
    });

    it('plays a cue from its time in the subtitle the video shows', () => {
        const root = drawPanel();
        const player = {seek: vi.fn(), play: vi.fn()};
        vi.mocked(stepPlayer).mockReturnValue(/** @type {any} */ (player));
        paintSpeech(root);
        const cue = /** @type {HTMLElement} */ (root.querySelector('.cue'));

        cue.click();
        expect(player.seek).toHaveBeenLastCalledWith(1);

        /** @type {HTMLElement} */ (root.querySelector('[data-view="now"]')).click();
        cue.click();
        expect(player.seek).toHaveBeenLastCalledWith(4);
        expect(seekSeconds(cue, 'now')).toBe(4);
    });

    it('checks a part from 5 seconds before its first line, with the times after the sync, whatever the switch showed', () => {
        const root = drawPanel();
        const player = {seek: vi.fn(), play: vi.fn()};
        vi.mocked(stepPlayer).mockReturnValue(/** @type {any} */ (player));
        paintSpeech(root);
        /** @type {HTMLElement} */ (root.querySelector('[data-view="now"]')).click();

        /** @type {HTMLElement} */ (root.querySelector('.part')).click();

        expect(pressed(root, 'after')).toBe('true');
        expect(player.seek).toHaveBeenLastCalledWith(12);
        expect(player.play).toHaveBeenCalled();
    });

    it('asks for step 2 again with the audio track a refusal names', () => {
        const root = drawPanel();
        const rendered = vi.fn();
        document.addEventListener(STEP_RENDER_EVENT, rendered);

        /** @type {HTMLElement} */ (root.querySelector('.track')).click();

        expect(stepOptions()).toMatchObject({speech_audio_track: 2});
        expect(rendered).toHaveBeenCalled();
        document.removeEventListener(STEP_RENDER_EVENT, rendered);
    });

    it('asks for step 2 again with the speeds a person chose, and leaves the default out', () => {
        const root = drawPanel();
        const rendered = vi.fn();
        document.addEventListener(STEP_RENDER_EVENT, rendered);
        const input = /** @type {HTMLInputElement} */ (root.querySelector('input[name="speech_speeds"]'));

        input.value = 'all';
        input.dispatchEvent(new Event('change', {bubbles: true}));
        expect(stepOptions()).toMatchObject({speech_speeds: 'all'});
        expect(rendered).toHaveBeenCalledTimes(1);

        input.value = 'pal';
        input.dispatchEvent(new Event('change', {bubbles: true}));
        expect(stepOptions()).not.toHaveProperty('speech_speeds');
        document.removeEventListener(STEP_RENDER_EVENT, rendered);
    });

    it('offers Ask Bazarr to Sync only while the strip can ask, and presses the strip\'s button', () => {
        const without = drawPanel();
        paintSpeech(without);
        expect(/** @type {HTMLElement} */ (without.querySelector('[data-action="subtitles.speech-ask-bazarr"]')).hidden).toBe(true);

        const root = drawPanel({strip: '<div id="new-subtitles-strip"><button type="button" class="ask" data-strip-ask="resync">Ask Bazarr to Sync</button></div>'});
        const asked = vi.fn();
        root.querySelector('.ask')?.addEventListener('click', asked);
        paintSpeech(root);
        const ask = /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.speech-ask-bazarr"]'));

        expect(ask.hidden).toBe(false);
        ask.click();
        expect(asked).toHaveBeenCalledTimes(1);
    });
});
