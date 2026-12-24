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
const answer = vi.hoisted(() => ({
    refusal: /** @type {string|null} */ (null), fails: false, /** @type {*} */ posted: null, /** @type {number[]} */ times: [290.5, 294, 296, 298, 300.5, 302, 304],
    /** @type {number[][]} */ from: [], /** @type {(query: URLSearchParams) => *[]} */ places: () => [[-0.001, 600, null, null]], /** @type {boolean|null} */ indexed: null, /** @type {string[]} */ questions: [],
    /** @type {number[]} */ asked: [], /** @type {(() => void)|null} */ hold: null, held: false,
    /** @type {string|null} */ opening: null, /** @type {(string|null)[]} */ opened: [], /** @type {number[][]} */ lost: [],
}));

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
            const query = new URL(String(url), 'http://localhost').searchParams;
            answer.asked.push(Number(query.get('at')));
            answer.opened.push(query.get('opens'));
            answer.questions.push(['at', 'wide', 'indexed'].map((name) => query.get(name) ?? '').join(' ').trim());
            if (answer.held) {
                await new Promise((resolve) => {
                    answer.hold = () => resolve(null);
                });
            }
            return {ok: true, data: {ok: true, data: {times: answer.times, frame: 0.04, exact_refusal: answer.refusal ?? (query.get('opens') === '1' ? answer.opening : null), lost_before: answer.lost, reencoded_from: answer.from, exact_places: answer.places(query), indexed: answer.indexed}}};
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

/** The timeline as each test finds it, which a test changes. */
const SPLIT = {...TIMELINE};

beforeAll(() => installActionDelegation());

afterEach(() => {
    document.querySelector('#timeline-adjust-modal [data-action="timeline.close"]')?.dispatchEvent(new MouseEvent('click', {bubbles: true}));
    answer.refusal = null;
    answer.opening = null;
    answer.opened = [];
    answer.lost = [];
    answer.fails = false;
    answer.posted = null;
    answer.places = () => [[-0.001, 600, null, null]];
    answer.indexed = null;
    answer.questions = [];
    answer.times = [290.5, 294, 296, 298, 300.5, 302, 304];
    answer.from = [];
    answer.asked = [];
    answer.held = false;
    answer.hold = null;
    Object.assign(TIMELINE, SPLIT);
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
    return (document.querySelector('#timeline-adjust-modal .tla-says .callout')?.textContent ?? '').replace(/\u00a0/g, ' ').trim();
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
        expect(callout()).toBe('0.5 seconds are re-encoded, from the cut to the next keyframe, so Part 2 starts exactly at the cut.');
        expect(document.querySelector('#timeline-adjust-modal .tla-says .callout')?.classList.contains('callout--info')).toBe(true);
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
        expect(exactSwitch().checked).toBe(false);
        expect(callout()).toBe('Part 2 starts on the keyframe at 5:00.50, because Exact Cuts re-encodes only H.264 and H.265 video, and the video of this file is VP9.');
        click('.tla-stretch .tla-black');
        expect(cutAt()).toBe(294);
        click('[data-action="timeline.apply"]');
        await vi.waitFor(() => expect(answer.posted).not.toBeNull());
        expect(answer.posted.exact_cuts).toBe(true);
    });

    it('says beforehand that a file is cut on keyframes for the start of the file, which it asks about once as it opens', async () => {
        answer.opening = 'because no keyframe lies within the first 15 seconds of the file';
        TIMELINE.cuts = [300, 330];
        TIMELINE.parts = [27, 28, 29];
        await opened(true);

        await vi.waitFor(() => expect(answer.asked).toHaveLength(2));
        await vi.waitFor(() => expect(exactSwitch().disabled).toBe(true));
        expect(answer.opened).toEqual(['1', null]);
        expect(callout()).toBe('Part 2 starts on the keyframe at 5:00.50, because no keyframe lies within the first 15 seconds of the file.');
    });

    it('says how many frames a cut on a keyframe leaves out, and names Exact Cuts where it keeps them', async () => {
        answer.lost = [[300.5, 4], [302, 1]];
        await opened(false);

        const lost = 'The parts leave out about 4 frames before that keyframe, because such a frame cannot be shown without it.';
        expect(callout()).toContain(`${lost} Exact Cuts keeps such frames.`);
        expect(document.querySelector('#timeline-adjust-modal .tla-says .option-name')?.textContent?.replace(/\u00a0/g, ' ')).toBe('Exact Cuts');
        exactSwitch().click();
        expect(callout()).not.toContain('leave out');

        answer.refusal = 'because the video of this file is interlaced, which Exact Cuts does not re-encode';
        await opened(true);
        expect(callout()).toMatch(new RegExp(`${lost}$`));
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

/** @returns {HTMLElement|null} the diagonal lines on the stretch strip, or null while none show */
function lines() {
    const found = document.querySelector('#timeline-adjust-modal .tla-stretch .tla-reencoded');
    return found instanceof HTMLElement && !found.hidden ? found : null;
}

/** @returns {[number, number]|null} where the lines start and end, in percent of the strip */
function linesAt() {
    const found = lines();
    if (!found) {
        return null;
    }
    // The test's document works out the difference in the width, so it holds one percentage.
    const left = parseFloat(found.style.left);
    return [left, left + Number(/([\d.]+)%/.exec(found.style.width)?.[1])];
}

/** @returns {string[]} the legend's names */
function legend() {
    return [...document.querySelectorAll('#timeline-adjust-modal .tla-legend li')].map((item) => item.textContent?.trim() ?? '');
}

/** @param {number} seconds @returns {number} its place on the strip of the cut at 300 s, which runs from 285 to 315 s, in percent */
const place = (seconds) => ((seconds - 285) / 30) * 100;

describe('What Exact Cuts re-encodes on the stretch strip', () => {
    it('has diagonal lines from the cut to the next keyframe, behind every mark, and names them in the legend after Keyframe', async () => {
        await opened(true);

        expect(linesAt()?.[0]).toBeCloseTo(place(300), 2);
        expect(linesAt()?.[1]).toBeCloseTo(place(300.5), 2);
        // The strip draws its children in order, so the first one is behind the black screens and every mark.
        const strip = document.querySelector('#timeline-adjust-modal .tla-stretch');
        expect(strip?.firstElementChild).toBe(lines());
        expect(strip?.querySelector('.tla-black')).not.toBeNull();
        expect(document.querySelector('#timeline-adjust-modal .tla-overview .tla-reencoded')).toBeNull();
        expect(legend().slice(2, 4)).toEqual(['Keyframe', 'Re-encoded']);
        const styles = readFileSync('web/assets/css/app/staged-files.css', 'utf8');
        const lined = /repeating-linear-gradient\(135deg, var\(--reencoded\)/;
        expect(/\n\.tla-reencoded,\n\.tla-legend__sample--reencoded \{([^}]*)\}/.exec(styles)?.[1]).toMatch(lined);
        // The lines take no click, so a click on the strip and every mark on it work as before.
        expect(/\n\.tla-reencoded \{([^}]*)\}/.exec(styles)?.[1]).toMatch(/top: 0;\s*bottom: 0;\s*pointer-events: none;/);
    });

    it('takes in the few frames before the cut that the server says are re-encoded too, and the callout counts them', async () => {
        answer.from = [[299.96, 299.96], [300, 299.8], [300.04, 299.8]];
        await opened(true);

        expect(linesAt()?.[0]).toBeCloseTo(place(299.8), 2);
        expect(linesAt()?.[1]).toBeCloseTo(place(300.5), 2);
        expect(callout()).toBe('0.7 seconds are re-encoded, from the cut to the next keyframe, so Part 2 starts exactly at the cut.');
    });

    it('is not drawn or named with the switch off, for a file Exact Cuts does not cut, or for a cut on a keyframe', async () => {
        await opened(true);
        expect(lines()).not.toBeNull();
        exactSwitch().click();
        expect(lines()).toBeNull();
        expect(legend()).not.toContain('Re-encoded');
        exactSwitch().click();
        expect(lines()).not.toBeNull();
        click('.tla-keyframe[data-to="302"]');
        expect(cutAt()).toBe(302);
        expect(lines()).toBeNull();
        expect(legend()).not.toContain('Re-encoded');
        expect(callout()).toBe('Nothing is re-encoded, because the cut is on a keyframe, and Part 2 starts exactly there.');
        click('[data-action="timeline.close"]');

        answer.refusal = 'because Exact Cuts re-encodes only H.264 and H.265 video, and the video of this file is VP9';
        await opened(true);
        expect(lines()).toBeNull();
        expect(legend()).not.toContain('Re-encoded');
    });

    it('is not drawn or named while the keyframes are being read', async () => {
        answer.held = true;
        openStagedTimeline('7');
        await vi.waitFor(() => expect(answer.hold).not.toBeNull());

        expect(callout()).toBe('Reading the keyframes near the cut\u2026');
        expect(lines()).toBeNull();
        expect(legend()).not.toContain('Re-encoded');
        answer.hold?.();
        await vi.waitFor(() => expect(lines()).not.toBeNull());
        expect(legend()).toContain('Re-encoded');
    });

    it('follows the cut while a key steps it and while it is dragged, before the drag is let go', async () => {
        await opened(true);

        const marker = () => document.querySelector('#timeline-adjust-modal .tla-stretch .tla-marker');
        marker()?.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true}));
        // The strip is around the cut, so the cut stays at its middle and the keyframe comes nearer.
        expect(linesAt()?.[0]).toBeCloseTo(50, 2);
        expect(linesAt()?.[1]).toBeCloseTo(50 + (0.46 / 30) * 100, 2);
        marker()?.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowLeft', bubbles: true}));

        const strip = document.querySelector('#timeline-adjust-modal .tla-stretch');
        if (!(strip instanceof HTMLElement)) {
            throw new Error('No stretch');
        }
        strip.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 0, width: 300, top: 0, height: 64, right: 300, bottom: 64, x: 0, y: 0, toJSON: () => ({})});
        marker()?.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true, clientX: 150}));
        window.dispatchEvent(new MouseEvent('pointermove', {clientX: 175}));
        expect(linesAt()?.[0]).toBeCloseTo(place(302.5), 2);
        expect(linesAt()?.[1]).toBeCloseTo(place(304), 2);
        // 302 s is a keyframe, so nothing is re-encoded there, and past the last keyframe the lines run to the strip's end.
        window.dispatchEvent(new MouseEvent('pointermove', {clientX: 170}));
        expect(lines()).toBeNull();
        expect(legend()).not.toContain('Re-encoded');
        window.dispatchEvent(new MouseEvent('pointermove', {clientX: 200}));
        expect(linesAt()?.[0]).toBeCloseTo(place(305), 2);
        expect(linesAt()?.[1]).toBeCloseTo(100, 2);
        expect(legend()).toContain('Re-encoded');
        window.dispatchEvent(new MouseEvent('pointerup', {clientX: 200}));
    });

    it('ends at the strip\'s end when no keyframe follows the cut, and the callout keeps its order', async () => {
        answer.times = [290.5, 294];
        await opened(true);

        expect(linesAt()?.[0]).toBeCloseTo(50, 2);
        expect(linesAt()?.[1]).toBeCloseTo(100, 2);
        expect(callout()).toBe('The seconds from the cut to the next keyframe are re-encoded, so Part 2 starts exactly at the cut.');
    });

    it('reads the keyframes again for a cut moved to where none read so far follows it, so the lines end at the keyframe after it', async () => {
        await opened(true);
        answer.times = [296, 298, 300.5, 302, 304, 316];
        answer.held = true;

        const strip = document.querySelector('#timeline-adjust-modal .tla-stretch');
        if (!(strip instanceof HTMLElement)) {
            throw new Error('No stretch');
        }
        strip.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 0, width: 300, top: 0, height: 64, right: 300, bottom: 64, x: 0, y: 0, toJSON: () => ({})});
        strip.querySelector('.tla-marker')?.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true, clientX: 150}));
        window.dispatchEvent(new MouseEvent('pointermove', {clientX: 250}));
        window.dispatchEvent(new MouseEvent('pointerup', {clientX: 250}));

        // The file is known to be cut exactly by now, and still nothing is drawn or named until the answer comes.
        await vi.waitFor(() => expect(answer.hold).not.toBeNull());
        expect(callout()).toBe('Reading the keyframes near the cut\u2026');
        expect(lines()).toBeNull();
        expect(legend()).not.toContain('Re-encoded');
        answer.hold?.();
        await vi.waitFor(() => expect(callout()).toBe('6 seconds are re-encoded, from the cut to the next keyframe, so Part 2 starts exactly at the cut.'));
        expect(answer.asked).toEqual([300, 310]);
    });
});

describe('The callout with Exact Cuts on', () => {
    it.each([
        ['one second', 301, [], '1 second is re-encoded, from the cut to the next keyframe, so Part 2 starts exactly at the cut.'],
        ['a single frame', 301.96, [], 'Less than 0.1 seconds is re-encoded, from the cut to the next keyframe, so Part 2 starts exactly at the cut.'],
        ['a keyframe whose earlier pictures need it', 302, [[302, 301.88]], '0.1 seconds are re-encoded at the end of Part 1, so it ends exactly at the cut, and Part 2 starts on the keyframe there.'],
    ])('says what is re-encoded first, for %s', async (_name, cut, from, text) => {
        TIMELINE.cuts = [cut];
        answer.from = from;
        await opened(true);

        expect(callout()).toBe(text);
    });
});

/** The reasons the server gives, in the words of the run's row, with the mark for the cut's own time. */
const FAR_AFTER = 'because no keyframe lies within 15 seconds after the cut at {cut}';
const FAR_BEFORE = 'because no keyframe lies within 15 seconds before the cut at {cut}';

describe('A cut the run makes on a keyframe although Exact Cuts is on', () => {
    /** @returns {HTMLElement} the selected cut's stretch, 300 pixels wide in the test */
    function strip() {
        const found = document.querySelector('#timeline-adjust-modal .tla-stretch');
        if (!(found instanceof HTMLElement)) {
            throw new Error('No stretch');
        }
        found.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 0, width: 300, top: 0, height: 64, right: 300, bottom: 64, x: 0, y: 0, toJSON: () => ({})});
        return found;
    }

    it('says that each part starts on a keyframe and why, in the words of the row, and draws no lines', async () => {
        answer.times = [290.5, 294];
        answer.places = () => [[285, 294, null, null], [294, 315, FAR_AFTER, null]];
        await opened(true);

        expect(callout()).toBe('Each part starts on a keyframe, because no keyframe lies within 15 seconds after the cut at 5:00.0. Part 2 starts on the first keyframe after the cut.');
        expect(lines()).toBeNull();
        expect(legend()).not.toContain('Re-encoded');
        expect(legend()).toContain('Keyframe the part starts on');
        // The answer is the place's, so the switch stays usable and the cut stays where it is.
        expect(exactSwitch().disabled).toBe(false);
        expect(exactSwitch().checked).toBe(true);
        expect(cutAt()).toBe(300);
    });

    it('shows the keyframe the part starts on where one is read, and is exact again where the cut is moved to a place with keyframes on both sides', async () => {
        answer.places = () => [[285, 294, null, null], [294, 301, FAR_BEFORE, null], [301, 315, null, null]];
        await opened(true);

        expect(callout()).toBe('Each part starts on a keyframe, because no keyframe lies within 15 seconds before the cut at 5:00.0. Part 2 starts on the keyframe at 5:00.50.');
        expect(document.querySelector('#timeline-adjust-modal .tla-keyframe.is-landing')?.getAttribute('data-to')).toBe('300.5');
        // Each step and each move of a drag takes its answer from the read made as the dialog opened.
        const marker = () => document.querySelector('#timeline-adjust-modal .tla-stretch .tla-marker');
        marker()?.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true}));
        expect(cutAt()).toBe(300.04);
        expect(lines()).toBeNull();
        strip();
        marker()?.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true, clientX: 150}));
        window.dispatchEvent(new MouseEvent('pointermove', {clientX: 155}));
        expect(lines()).toBeNull();
        window.dispatchEvent(new MouseEvent('pointermove', {clientX: 175}));
        expect(lines()).not.toBeNull();
        window.dispatchEvent(new MouseEvent('pointerup', {clientX: 175}));
        expect(cutAt()).toBeCloseTo(302.54, 3);
        expect(callout()).toBe('1.5 seconds are re-encoded, from the cut to the next keyframe, so Part 2 starts exactly at the cut.');
        expect(answer.questions).toEqual(['300']);
    });

    it('says so for every cut of the file, and names the one', async () => {
        Object.assign(TIMELINE, {cuts: [200, 400]});
        answer.times = [190, 200.5, 210, 390, 400.5, 410];
        answer.places = (query) => (query.get('at') === '400' ? [[385, 415, FAR_AFTER, null]] : [[185, 215, null, null]]);
        await opened(true);

        await vi.waitFor(() => expect(callout()).toBe('Each part starts on a keyframe, because no keyframe lies within 15 seconds after the cut at 6:40.0. Part 2 starts on the keyframe at 3:20.50.'));
        expect(lines()).toBeNull();
        const starts = [...document.querySelectorAll('#timeline-adjust-modal .tla-parts tbody tr td:first-of-type')].map((cell) => cell.textContent);
        expect(starts).toEqual(['0:00.00', '3:20.50', '6:40.50']);
    });

    it('reads again, from twice as far and then around the cut itself, where a read does not tell', async () => {
        answer.indexed = true;
        answer.places = (query) => (query.get('wide') ? [] : (query.get('at') === '300' ? [[285, 299, null, null]] : [[300.119, 300.12, FAR_AFTER, null]]));
        TIMELINE.cuts = [300.12];
        answer.times = [290.5, 294];
        await opened(true);

        await vi.waitFor(() => expect(callout()).toContain('Each part starts on a keyframe, because no keyframe lies within 15 seconds after the cut at 5:00.1.'));
        expect(answer.questions).toEqual(['300', '300 1 1', '300.12  1']);
    });

    it('says the seconds to the end of the file are re-encoded where the file ends before a keyframe', async () => {
        answer.times = [290.5, 294];
        answer.places = () => [[285, 315, null, 308.2]];
        await opened(true);

        expect(callout()).toBe('8.2 seconds are re-encoded, from the cut to the end of the file, so Part 2 starts exactly at the cut.');
        expect(linesAt()?.[1]).toBeCloseTo(place(308.2), 2);
    });
});

describe('Trim at the Joins', () => {
    /** Opens the dialog of a joined file with one mark at 300 s, with no Keep box cleared. */
    async function openedTrim() {
        Object.assign(TIMELINE, {removes: true, mark: 'mark', marks: 'marks', cuts: [300], joins: [300], blacks: [], scenes: [], windows: [], episodes: [], parts: []});
        answer.from = [[300, 299.8]];
        await opened(true);
    }

    /** @param {number} stretch */
    const toggleKeep = (stretch) => click(`[data-tla-keep="${stretch}"]`);

    it('shows the switch off for a joined file Exact Cuts does not cut', async () => {
        answer.refusal = 'because Exact Cuts re-encodes only H.264 and H.265 video, and the video of this file is VP9';
        await openedTrim();
        expect([exactSwitch().disabled, exactSwitch().checked]).toEqual([true, false]);
    });

    it('says, in its own words, where the join cuts on keyframes, for a mark a stretch kept starts or ends at alone', async () => {
        answer.places = () => [[285, 315, FAR_AFTER, null]];
        await openedTrim();
        expect(callout()).toBe('Nothing is re-encoded at the mark, because stretches 1 and 2 are both kept.');
        toggleKeep(0);
        expect(callout()).toBe('Each stretch starts and ends on a keyframe, because no keyframe lies within 15 seconds after the cut at 5:00.0. Stretch 2 starts on the keyframe at 5:00.50.');
        toggleKeep(0);
        toggleKeep(1);
        expect(callout()).toBe('Each stretch starts and ends on a keyframe, because no keyframe lies within 15 seconds after the cut at 5:00.0. Stretch 1 ends on the keyframe at 5:00.50.');
    });

    it('says where a stretch goes when no keyframe follows its mark and another mark puts the file on keyframes', async () => {
        answer.places = (query) => (query.get('at') === '400' ? [[385, 415, FAR_AFTER, null]] : [[285, 315, null, 590]]);
        answer.times = [290.5];
        await openedTrim();
        TIMELINE.cuts = [300, 400];
        click('[data-action="timeline.close"]');
        await opened(true);
        toggleKeep(1);
        expect(callout()).toContain('at 6:40.0. Stretch 1 runs on to the end of the file.');
    });

    it('draws and counts only what the marks as they stand re-encode, in its own words', async () => {
        await openedTrim();
        expect(callout()).toBe('Nothing is re-encoded at the mark, because stretches 1 and 2 are both kept.');
        expect(lines()).toBeNull();
        expect(legend()).not.toContain('Re-encoded');

        // Stretch 1 is cut out, so stretch 2 starts at the mark, and nothing before the mark is written.
        toggleKeep(0);
        expect(callout()).toBe('0.5 seconds are re-encoded, from the mark to the next keyframe, so Stretch 2 starts exactly at the mark.');
        expect(linesAt()?.[0]).toBeCloseTo(place(300), 2);
        expect(linesAt()?.[1]).toBeCloseTo(place(300.5), 2);
        expect(legend()).toContain('Re-encoded');

        toggleKeep(1);
        expect(callout()).toBe('Nothing is re-encoded at the mark, because stretches 1 and 2 are both cut out.');
        expect(lines()).toBeNull();

        // Stretch 1 ends at the mark, so only the frames before it that need a frame past it are written again.
        toggleKeep(0);
        expect(callout()).toBe('0.2 seconds are re-encoded at the end of Stretch 1, so it ends exactly at the mark.');
        expect(linesAt()?.[0]).toBeCloseTo(place(299.8), 2);
        expect(linesAt()?.[1]).toBeCloseTo(place(300), 2);
    });

    it('counts a stretch without a keyframe whole, at the mark that starts it and at the one that ends it', async () => {
        // The keyframes near the marks stand at 298, 300.5, and 302 s, and the stretch between 300.6 and 301.9 s holds none.
        await openedTrim();
        TIMELINE.cuts = [300.6, 301.9];
        answer.from = [[300.6, 300.6], [301.9, 301.8]];
        click('[data-action="timeline.close"]');
        await opened(true);
        toggleKeep(0);
        toggleKeep(2);
        expect(callout()).toBe('1.3 seconds are re-encoded, the whole of Stretch 2, so it starts exactly at the mark.');
        expect(linesAt()?.[1]).toBeCloseTo((301.9 - 285.6) / 30 * 100, 1);

        const second = document.querySelector('#timeline-adjust-modal .tla-marker[data-index="1"]');
        second?.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true, clientX: 150}));
        second?.dispatchEvent(new MouseEvent('pointerup', {bubbles: true, clientX: 150}));
        expect(callout()).toBe('1.3 seconds are re-encoded, the whole of Stretch 2, so it ends exactly at the mark.');
    });

    it('says nothing is re-encoded where a stretch kept ends on a frame no other needs', async () => {
        await openedTrim();
        answer.from = [];
        click('[data-action="timeline.close"]');
        await opened(true);
        toggleKeep(1);

        expect(callout()).toBe('Nothing is re-encoded, and Stretch 1 ends exactly at the mark.');
    });
});

describe('The place of the Exact Cuts switch', () => {
    it('is on the row of the legend, after it, with the callout below that row', async () => {
        await opened(true);

        const below = document.querySelector('#timeline-adjust-modal .tla-cut__below');
        expect([...(below?.children ?? [])].map((child) => child.className)).toEqual(['tla-legend-row', 'tla-says']);
        const row = below?.querySelector('.tla-legend-row');
        expect(row?.firstElementChild?.querySelector('.tla-legend')).not.toBeNull();
        expect(row?.lastElementChild?.contains(exactSwitch())).toBe(true);
        expect(row?.querySelector('.callout')).toBeNull();
        const styles = readFileSync('web/assets/css/app/staged-files.css', 'utf8');
        // The switch goes to the row's right end, and below the legend where the row is too narrow for both.
        expect(/\n\.tla-legend-row \{([^}]*)\}/.exec(styles)?.[1]).toMatch(/display: flex;\s*flex-wrap: wrap;/);
        expect(/\n\.tla-legend-row > :first-child \{([^}]*)\}/.exec(styles)?.[1]).toMatch(/flex: 1 1 \d+px;/);
    });

    it('is the legend\'s alone for a task without the switch', async () => {
        delete (/** @type {*} */ (TIMELINE)).exact_cuts;
        openStagedTimeline('7');
        await vi.waitFor(() => expect(legend()).toContain('Keyframe the part starts on'));

        expect(document.querySelector('#timeline-adjust-modal [data-tla-exact-switch]')).toBeNull();
        expect(document.querySelector('#timeline-adjust-modal .tla-exact')?.childElementCount).toBe(0);
        expect(document.querySelector('#timeline-adjust-modal .tla-says')?.childElementCount).toBe(0);
        const styles = readFileSync('web/assets/css/app/staged-files.css', 'utf8');
        expect(styles).toMatch(/\.tla-exact:empty,\s*\.tla-says:empty \{\s*display: none;/);
    });
});
