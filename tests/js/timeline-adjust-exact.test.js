import {readFileSync} from 'node:fs';
import {afterEach, beforeAll, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';

/**
 * A split of a file with one cut at 300 s inside a black screen from 290 to 292 s, a scene change at
 * 297 s, and keyframes every two seconds or so, so a copy starts the part after the cut on the
 * keyframe at 300.5 s, and Exact Cuts re-encodes the half second from the cut to it.
 */
const TIMELINE = vi.hoisted(() => ({
    source: 'staged', staged_id: 7, title: 'Adjust Cuts', task_label: 'Split Multi-Episode Files', mark: 'cut', marks: 'cuts',
    adds: true, keyframes: true, removes: false, duration: 600, cuts: [300], expected: [300], windows: [[240, 360]],
    blacks: [[290, 292]], chapters: [], faint: [], scenes: [297], season: 1, parts: [27, 28],
    episodes: [{number: 27, title: 'One'}, {number: 28, title: 'Two'}], file_name: 'Show S01E27-E28.mkv',
    play: {file_id: 28, staged_id: 7, index: null, ext: 'mkv'}, exact_cuts: true,
}));

/** What the keyframes' answer says, which a test changes: the reason Exact Cuts does not cut the file, or a failure. */
const answer = vi.hoisted(() => ({refusal: /** @type {string|null} */ (null), fails: false, /** @type {*} */ posted: null}));

const player = vi.hoisted(() => ({/** @type {number[]} */ seeks: [], /** @type {*} */ options: null}));

vi.mock('app/player-mount', () => ({
    mountVideoPlayer: vi.fn((host, options) => {
        player.options = options;
        const video = document.createElement('video');
        host.append(video);
        return {video, seek: (seconds) => player.seeks.push(seconds), play: () => {}, pause: () => {}, isPlaying: () => false, onTimeUpdate: () => () => {}, destroy: () => {}};
    }),
}));
vi.mock('app/playback-consent', () => ({
    decideVideoPlayback: vi.fn(async () => ({outcome: 'play', canDirectPlay: true, videoCodecParam: '', audioIndex: 0})),
}));
vi.mock('app/json-request', () => ({
    requestJson: vi.fn(async (url, options) => {
        if (String(url).startsWith('/ui/timeline/keyframes')) {
            if (answer.fails) {
                return {ok: false, message: 'ffprobe could not read the keyframes'};
            }
            return {ok: true, data: {ok: true, data: {times: [290.5, 294, 296, 298, 300.5, 302, 304], frame: 0.04, exact_refusal: answer.refusal}}};
        }
        if (String(url).endsWith('/mediainfo')) {
            return {ok: true, data: {ok: true, data: {media_file_id: 28}}};
        }
        if (options?.json) {
            answer.posted = options.json;
            return {ok: true, data: {ok: true, data: {job_id: 5}}};
        }
        return {ok: true, data: {ok: true, data: TIMELINE}};
    }),
}));
vi.mock('app/toast', () => ({toast: {success: vi.fn(), error: vi.fn(), info: vi.fn()}}));

const {openStagedTimeline} = await import('app/timeline-adjust');

beforeAll(() => installActionDelegation());

afterEach(() => {
    document.querySelector('#timeline-adjust-modal [data-action="timeline.close"]')?.dispatchEvent(new MouseEvent('click', {bubbles: true}));
    answer.refusal = null;
    answer.fails = false;
    answer.posted = null;
    TIMELINE.exact_cuts = true;
});

/**
 * Opens the dialog with Exact Cuts at `on` and waits for the keyframes, or for the line that says
 * they could not be read.
 * @param {boolean} on
 */
async function opened(on) {
    TIMELINE.exact_cuts = on;
    player.seeks = [];
    openStagedTimeline('7');
    await vi.waitFor(() => expect(callout()).toMatch(/^(?!Reading).+/));
    // A drag of an earlier test lets the strips take clicks again only after a turn of the event loop.
    await new Promise((resolve) => setTimeout(resolve, 0));
}

/** @returns {string} the callout under the strips */
function callout() {
    // The callout keeps a short word with the next by a no-break space, which reads as a space.
    return (document.querySelector('#timeline-adjust-modal .tla-exact .callout')?.textContent ?? '').replace(/\u00a0/g, ' ').trim();
}

/** @returns {number} the selected cut, as its marker gives it */
function cutAt() {
    return Number(document.querySelector('#timeline-adjust-modal .tla-stretch .tla-marker')?.getAttribute('aria-valuenow'));
}

/** @param {string} selector */
function click(selector) {
    const element = document.querySelector(`#timeline-adjust-modal ${selector}`);
    if (!(element instanceof HTMLElement)) {
        throw new Error(`No ${selector}`);
    }
    element.click();
}

/** @returns {HTMLInputElement} the Exact Cuts switch */
function exactSwitch() {
    const input = document.querySelector('#timeline-adjust-modal [data-tla-exact-switch]');
    if (!(input instanceof HTMLInputElement)) {
        throw new Error('No Exact Cuts switch');
    }
    return input;
}

describe('The Exact Cuts switch and its callout', () => {
    it('starts at the run\'s option and says, with Exact Cuts on, that the part starts at the cut and how many seconds are re-encoded', async () => {
        await opened(true);

        expect(exactSwitch().checked).toBe(true);
        expect(exactSwitch().closest('label')?.textContent?.trim()).toBe('Exact Cuts');
        expect(callout()).toBe('Part 2 starts exactly at the cut, because the 0.5 seconds from the cut to the next keyframe are re-encoded.');
        expect(document.querySelector('#timeline-adjust-modal .tla-exact .callout')?.classList.contains('callout--info')).toBe(true);
        // The preview opens where the part starts, at the cut, which the browser shows by a time one
        // frame less 0.55 thousandths past it, and the part table starts it there.
        await vi.waitFor(() => expect(player.seeks.at(-1) ?? player.options?.startSeconds).toBeCloseTo(300.03945, 6));
        expect(document.querySelector('#timeline-adjust-modal .tla-parts tbody tr:nth-child(2) td')?.textContent).toBe('5:00.00');
        expect(document.querySelector('#timeline-adjust-modal .tla-keyframe.is-landing')).toBeNull();
    });

    it('says, with Exact Cuts off, that a copy can only start a part on a keyframe, and which keyframe', async () => {
        await opened(false);

        expect(exactSwitch().checked).toBe(false);
        expect(callout()).toBe('Part 2 starts on the keyframe at 5:00.50, because the split copies the video without re-encoding, so a part can only start on a keyframe.');
        expect(document.querySelector('#timeline-adjust-modal .tla-keyframe.is-landing')?.getAttribute('data-tooltip')).toBe('Keyframe at 5:00.50');
    });

    it('turns with the switch, and Apply sends it', async () => {
        await opened(true);

        exactSwitch().click();
        expect(callout()).toContain('starts on the keyframe at 5:00.50');
        click('[data-action="timeline.apply"]');
        await vi.waitFor(() => expect(answer.posted).not.toBeNull());
        expect(answer.posted.exact_cuts).toBe(false);
        expect(answer.posted.cuts_ms).toEqual([300000]);
    });

    it('keeps the cut a copy makes for a file Exact Cuts does not cut, says why, and turns the switch off', async () => {
        answer.refusal = 'because Exact Cuts re-encodes only H.264 and H.265 video, and the video of this file is VP9';
        await opened(true);

        expect(exactSwitch().disabled).toBe(true);
        expect(callout()).toBe('Part 2 starts on the keyframe at 5:00.50, because Exact Cuts re-encodes only H.264 and H.265 video, and the video of this file is VP9.');
        click('.tla-stretch .tla-black');
        expect(cutAt()).toBe(294);
    });

    it('says the keyframes could not be read when they cannot', async () => {
        answer.fails = true;
        TIMELINE.exact_cuts = false;
        openStagedTimeline('7');
        await vi.waitFor(() => expect(callout()).toBe('The keyframes near the cut could not be read, so where part 2 starts is not known.'));
    });
});

describe('A cut with Exact Cuts off', () => {
    it('snaps a drag to the nearest keyframe of its stretch, and says where it went and why', async () => {
        await opened(false);

        const strip = document.querySelector('#timeline-adjust-modal .tla-stretch');
        if (!(strip instanceof HTMLElement)) {
            throw new Error('No stretch');
        }
        strip.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 0, width: 300, top: 0, height: 64, right: 300, bottom: 64, x: 0, y: 0, toJSON: () => ({})});
        document.querySelector('#timeline-adjust-modal .tla-stretch .tla-marker')?.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true, clientX: 150}));
        window.dispatchEvent(new MouseEvent('pointermove', {clientX: 186}));
        window.dispatchEvent(new MouseEvent('pointerup', {clientX: 186}));
        // The stretch runs from 285 to 315, so 186 of 300 pixels is 303.6, whose nearest keyframe is at 304.
        expect(cutAt()).toBe(304);
        expect(callout()).toBe('The cut moved from 5:03.60 to the keyframe at 5:04.00. Part 2 starts on the keyframe at 5:04.00, because the split copies the video without re-encoding, so a part can only start on a keyframe.');
    });

    it('puts the cut on the keyframe the part would start on for a click on a black screen, a scene change, or Move Cut Here', async () => {
        await opened(false);

        click('.tla-stretch .tla-black');
        expect(cutAt()).toBe(294);
        expect(callout()).toContain('The cut moved from 4:51.00 to the keyframe at 4:54.00.');
        click('.tla-stretch .tla-scene');
        expect(cutAt()).toBe(298);
        const strip = document.querySelector('#timeline-adjust-modal .tla-stretch');
        if (!(strip instanceof HTMLElement)) {
            throw new Error('No stretch');
        }
        strip.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 0, width: 300, top: 0, height: 64, right: 300, bottom: 64, x: 0, y: 0, toJSON: () => ({})});
        strip.dispatchEvent(new MouseEvent('click', {bubbles: true, clientX: 60}));
        click('[data-action="timeline.here"]');
        // The stretch now runs from 283 to 313, so the click put the playhead at 289, and the keyframe at or after it is at 290.5.
        expect(cutAt()).toBe(290.5);
    });

    it('steps the cut from keyframe to keyframe with its arrow keys, and says so in its tooltip', async () => {
        await opened(false);

        const marker = () => document.querySelector('#timeline-adjust-modal .tla-stretch .tla-marker');
        expect(marker()?.getAttribute('data-tooltip')).toBe('Cut 1 at 5:00.00. Drag it to a keyframe, or move it with the arrow keys from keyframe to keyframe.');
        marker()?.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true}));
        expect(cutAt()).toBe(300.5);
        marker()?.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', shiftKey: true, bubbles: true}));
        expect(cutAt()).toBe(302);
        marker()?.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowLeft', bubbles: true}));
        expect(cutAt()).toBe(300.5);
    });

    it('leaves the cut where it is put with Exact Cuts on', async () => {
        await opened(true);

        click('.tla-stretch .tla-black');
        expect(cutAt()).toBe(291);
        const marker = document.querySelector('#timeline-adjust-modal .tla-stretch .tla-marker');
        marker?.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true}));
        expect(cutAt()).toBe(291.04);
    });
});

describe('The legend under the stretch', () => {
    /** @returns {string[]} the legend's names */
    const names = () => [...document.querySelectorAll('#timeline-adjust-modal .tla-legend li')].map((item) => item.textContent?.trim() ?? '');

    it('names each mark the strips draw, with a sample of it to the left of its name, and only the marks the dialog can draw', async () => {
        await opened(false);

        expect(names()).toEqual(['Cut', 'Playhead', 'Keyframe', 'Keyframe the part starts on', 'Black screen', 'Scene change during a silence', 'Search window']);
        const first = document.querySelector('#timeline-adjust-modal .tla-legend li');
        expect(first?.firstElementChild?.className).toBe('tla-legend__sample tla-legend__sample--cut');
        const styles = readFileSync('web/assets/css/app/staged-files.css', 'utf8');
        expect(styles).toMatch(/\.tla-legend__sample--cut \{[^}]*var\(--warning-highlight\)/);
        expect(styles).toMatch(/\.tla-legend__sample--playhead \{[^}]*var\(--playhead\)/);
        expect(styles).toMatch(/\.tla-legend__sample--landing \{[^}]*var\(--success\)/);
    });

    it('leaves out the keyframe the part starts on while the part starts at the cut', async () => {
        await opened(true);

        expect(names()).not.toContain('Keyframe the part starts on');
        expect(names()).toContain('Keyframe');
    });
});
