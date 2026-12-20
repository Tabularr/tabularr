/**
 * Step 2's Sync to Audio panel: the switch feeds the step video the subtitle as it is before the
 * sync or as Sync writes it, a Check button or a cue row plays the video from its line, a click on
 * the strip plays the video from that point and shows its line, the audio track asks for step 2
 * again, and a refusal's Ask Bazarr to Sync presses the strip's own button.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {clockOf, lineAt, paintSpeech, paintViews, pointUnder, resetSpeech, seekSeconds, subtitleOf} from 'app/subtitle-step-speech';
import {listenTo, stepPlayer, useSubtitles} from 'app/subtitle-step-player';
import {beginStep, endStep, setFocus, STEP_RENDER_EVENT, stepOptions, stepRequest} from 'app/subtitle-step-table';

vi.mock('app/subtitle-step-player', () => ({showVideo: vi.fn(), useSubtitles: vi.fn(), stepPlayer: vi.fn(() => null), listenTo: vi.fn()}));

const NOW = {kind: 'text', text: '1\n00:00:04,000 --> 00:00:05,000\nHola.\n'};
const AFTER = {kind: 'text', text: '1\n00:00:01,000 --> 00:00:02,000\nHola.\n'};

/**
 * @param {{hasAfter?: boolean, strip?: string}} [options]
 */
function drawPanel({hasAfter = true, strip = ''} = {}) {
    document.body.innerHTML = `<div id="subtitle-manager"><div data-speech-panel data-has-after="${hasAfter ? '1' : '0'}">
        <button data-action="subtitles.speech-view" data-view="now">Before the Sync</button>
        <button data-action="subtitles.speech-view" data-view="after">After the Sync</button>
        <button data-action="subtitles.speech-ask-bazarr" hidden>Ask Bazarr to Sync</button>
        <button class="part" data-action="subtitles.speech-seek" data-seek-ms="12000" data-view="after">Check</button>
        <table data-speech-cues><tbody><tr class="cue" data-action="subtitles.speech-seek" data-now-ms="4000" data-after-ms="1000"><td>1</td></tr></tbody></table>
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

    it('shows the subtitle after the sync until a person picks Before the Sync', () => {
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
        const player = {seek: vi.fn(), play: vi.fn(), onTimeUpdate: vi.fn()};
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
        const player = {seek: vi.fn(), play: vi.fn(), onTimeUpdate: vi.fn()};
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

    it('sends Keep Every Line cleared as false, because the option is on unless a person clears it', () => {
        const root = drawPanel();
        root.insertAdjacentHTML('beforeend', '<label data-action-change="subtitles.speech-keep-every"><input type="checkbox" checked></label>');
        const box = /** @type {HTMLInputElement} */ (root.querySelector('[data-action-change="subtitles.speech-keep-every"] input'));

        box.checked = false;
        box.dispatchEvent(new Event('change', {bubbles: true}));
        expect(stepOptions()).toMatchObject({speech_keep_every_line: false});

        box.checked = true;
        box.dispatchEvent(new Event('change', {bubbles: true}));
        expect(stepOptions()).toMatchObject({speech_keep_every_line: true});
    });

    it('sends a Take Out of a line Keep Every Line keeps as Remove, and its Keep clears the choice', () => {
        const root = drawPanel();
        setFocus('external:7:/m/a.es.srt');
        root.insertAdjacentHTML('beforeend', '<button class="out" data-action="subtitles.speech-keep" data-line="4" data-choice="remove">Take Out</button><button class="back" data-action="subtitles.speech-keep" data-line="4" data-choice="">Keep</button>');

        /** @type {HTMLElement} */ (root.querySelector('.out')).click();
        expect(stepRequest().sources?.[0]?.line_overrides).toEqual({'line:4': 'remove'});

        /** @type {HTMLElement} */ (root.querySelector('.back')).click();
        expect(stepRequest().sources?.[0]?.line_overrides).toBeUndefined();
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
    /**
     * A panel with a strip 1000 pixels wide over a video of 100 seconds, and three lines: before
     * the sync at 10, 40, and 70 seconds, and after it at 8, 38, and taken out.
     *
     * @param {{hidden?: boolean, audio?: string}} [options]
     */
    function drawStrip({hidden = false, audio = ''} = {}) {
        document.body.innerHTML = `<div id="subtitle-manager"><div data-speech-panel data-has-after="1"${audio === '' ? '' : ` data-audio-index="${audio}"`}>
            <div class="sm-sync-scroll">
                <figure data-speech-strip data-length-ms="100000">
                    <svg data-lane="speech" tabindex="0"><rect x="100" width="50"></rect><rect x="500" width="50"></rect></svg>
                    <svg data-lane="now" tabindex="0"></svg>
                    <svg data-lane="after" tabindex="0"></svg>
                    <span data-speech-cursor hidden><span class="sm-speech-cursor-time"></span></span>
                </figure>
                <table data-speech-cues><tbody>
                    <tr class="sm-sync-row" data-now-ms="10000" data-after-ms="8000"><td>1</td></tr>
                    <tr class="sm-sync-row" data-now-ms="40000" data-after-ms="38000"><td>2</td></tr>
                    <tr class="sm-sync-row is-removed" data-now-ms="70000" data-after-ms="70000"><td>3</td></tr>
                </tbody></table>
            </div>
            <div data-step-player${hidden ? ' hidden' : ''}></div>
        </div></div>`;
        const root = /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
        root.querySelectorAll('svg').forEach((svg) => {
            svg.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 0, width: 1000, top: 0, height: 12});
        });

        return root;
    }

    const lane = (root, name) => /** @type {Element} */ (root.querySelector(`[data-lane="${name}"]`));
    const clickAt = (element, clientX) => element.dispatchEvent(new MouseEvent('click', {bubbles: true, clientX}));
    const located = (root) => [...root.querySelectorAll('.sm-sync-row')].findIndex((row) => row.classList.contains('is-located')) + 1;

    it('reads the point under the pointer and writes it as the lines write their times', () => {
        const root = drawStrip();

        expect(pointUnder(lane(root, 'speech'), 250, 100_000)).toBe(25_000);
        expect(pointUnder(lane(root, 'speech'), -20, 100_000)).toBe(0);
        expect(clockOf(3_754_900)).toBe('01:02:34');
    });

    it('finds the line at a point on each row, and leaves a line the sync takes out off After the Sync', () => {
        const panel = /** @type {HTMLElement} */ (drawStrip().querySelector('[data-speech-panel]'));

        expect(lineAt(panel, 'now', 'after', 45_000)?.at).toBe(40_000);
        expect(lineAt(panel, 'after', 'after', 90_000)?.at).toBe(38_000);
        expect(lineAt(panel, 'now', 'after', 2_000)?.at).toBe(10_000);
        expect(lineAt(panel, 'speech', 'now', 75_000)?.at).toBe(70_000);
    });

    it('plays Before the Sync from the time a line has now and After the Sync from the time it gets, and shows the line', () => {
        const root = drawStrip();
        const player = {seek: vi.fn(), play: vi.fn(), onTimeUpdate: vi.fn()};
        vi.mocked(stepPlayer).mockReturnValue(/** @type {any} */ (player));

        clickAt(lane(root, 'now'), 450);
        expect(player.seek).toHaveBeenLastCalledWith(40);
        expect(located(root)).toBe(2);

        clickAt(lane(root, 'after'), 100);
        expect(player.seek).toHaveBeenLastCalledWith(8);
        expect(located(root)).toBe(1);

        clickAt(lane(root, 'speech'), 505);
        expect(player.seek).toHaveBeenLastCalledWith(50.5);
        expect(player.play).toHaveBeenCalledTimes(3);
    });

    it('plays the audio track the check listened to, such as the second, from a click on the strip or a part', () => {
        const root = drawStrip({audio: '1'});
        const player = {seek: vi.fn(), play: vi.fn(), onTimeUpdate: vi.fn()};
        vi.mocked(stepPlayer).mockReturnValue(/** @type {any} */ (player));
        vi.mocked(listenTo).mockClear();

        clickAt(lane(root, 'speech'), 505);

        expect(listenTo).toHaveBeenCalledWith(root, 1);
        expect(vi.mocked(listenTo).mock.invocationCallOrder[0]).toBeLessThan(player.play.mock.invocationCallOrder[0]);
    });

    it('keeps the marked line on the line the video plays after a click on the strip, until a person scrolls the lines', () => {
        const root = drawStrip();
        /** @type {((seconds: number) => void)[]} */
        const listeners = [];
        const player = {seek: vi.fn(), play: vi.fn(), onTimeUpdate: vi.fn((listener) => listeners.push(listener))};
        vi.mocked(stepPlayer).mockReturnValue(/** @type {any} */ (player));
        root.querySelectorAll('.sm-sync-row').forEach((row) => {
            row.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 0, height: 20});
        });

        clickAt(lane(root, 'after'), 100);
        expect(located(root)).toBe(1);
        listeners.forEach((listener) => listener(39));
        expect(located(root)).toBe(2);

        clickAt(lane(root, 'after'), 100);
        expect(listeners).toHaveLength(1);
        root.querySelector('.sm-sync-scroll')?.dispatchEvent(new WheelEvent('wheel', {bubbles: true, deltaY: 40}));
        listeners.forEach((listener) => listener(39));
        expect(located(root)).toBe(1);
    });

    it('moves the lines but not the hidden video, and keeps the switch as it was', () => {
        const root = drawStrip({hidden: true});
        const player = {seek: vi.fn(), play: vi.fn(), onTimeUpdate: vi.fn()};
        vi.mocked(stepPlayer).mockReturnValue(/** @type {any} */ (player));

        clickAt(lane(root, 'now'), 450);

        expect(located(root)).toBe(2);
        expect(player.seek).not.toHaveBeenCalled();
    });

    it('steps from line to line with the arrow keys and says the time of the point', () => {
        const root = drawStrip();
        const now = lane(root, 'now');
        const key = (name) => now.dispatchEvent(new KeyboardEvent('keydown', {key: name, bubbles: true}));

        key('ArrowRight');
        expect(now.getAttribute('aria-valuetext')).toBe('00:00:10');
        key('ArrowRight');
        expect(located(root)).toBe(2);
        key('End');
        expect(now.getAttribute('aria-valuenow')).toBe('70');
        key('Home');
        expect(located(root)).toBe(1);
        lane(root, 'speech').dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true}));
        expect(lane(root, 'speech').getAttribute('aria-valuetext')).toBe('00:00:10');
    });

    it('shows the time under the pointer and hides it when the pointer leaves', () => {
        const root = drawStrip();
        const cursor = /** @type {HTMLElement} */ (root.querySelector('[data-speech-cursor]'));

        lane(root, 'after').dispatchEvent(new MouseEvent('pointermove', {bubbles: true, clientX: 125}));
        expect(cursor.hidden).toBe(false);
        expect(cursor.textContent).toBe('00:00:12');

        lane(root, 'after').dispatchEvent(new MouseEvent('pointerout', {bubbles: true}));
        expect(cursor.hidden).toBe(true);
    });
});
