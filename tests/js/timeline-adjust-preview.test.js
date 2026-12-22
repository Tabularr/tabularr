import {readFileSync} from 'node:fs';
import {afterEach, beforeAll, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';

/**
 * A file the split left whole, with one cut at 300 s, a black screen before it, and keyframes every
 * two seconds or so, so the part after the cut starts on the keyframe at 300.5 s.
 */
const TIMELINE = vi.hoisted(() => ({
    source: 'skipped', staged_id: 0, media_file_id: 28, title: 'Choose Where to Cut', task_label: 'Split Multi-Episode Files', mark: 'cut', marks: 'cuts',
    adds: true, keyframes: true, removes: false, duration: 600, cuts: [300], expected: [300], windows: [[240, 360]],
    blacks: [[290, 292]], chapters: [], faint: [], scenes: [297], season: 1, parts: [27, 28],
    episodes: [{number: 27, title: 'One'}, {number: 28, title: 'Two'}], file_name: 'Show S01E27-E28.mkv',
    play: {file_id: 28, staged_id: 0, index: null, ext: 'mkv'},
}));

/** The player the preview mounts, which records where it is sent and whether it was taken away. */
const player = vi.hoisted(() => ({
    /** @type {*} */ options: null, /** @type {HTMLElement|null} */ host: null, /** @type {number[]} */ seeks: [], destroyed: 0, playing: false,
    /** @type {HTMLVideoElement|null} */ video: null,
    /**
     * Where the preview is, in the dialog's times: its last seek, or where it started. Once the
     * keyframes' answer names a frame of 0.04 seconds, which every test waits for, the preview is
     * sent one frame less 0.55 thousandths past the time, inside the first frame at or after it,
     * whether it starts after the answer or seeks when the answer comes, and this takes it back off.
     * @returns {number}
     */
    at() {
        const sent = this.seeks.length > 0 ? this.seeks[this.seeks.length - 1] : this.options?.startSeconds;
        return Math.round((sent - 0.03945) * 1e6) / 1e6;
    },
}));

vi.mock('app/player-mount', () => ({
    mountVideoPlayer: vi.fn((host, options) => {
        player.host = host;
        player.options = options;
        const video = document.createElement('video');
        host.append(video);
        player.video = video;
        return {
            video,
            seek: (seconds) => player.seeks.push(seconds),
            play: () => {
                player.playing = true;
            },
            pause: () => {
                player.playing = false;
            },
            isPlaying: () => player.playing,
            onTimeUpdate: () => () => {},
            destroy: () => {
                player.destroyed += 1;
            },
        };
    }),
}));
vi.mock('app/playback-consent', () => ({
    decideVideoPlayback: vi.fn(async () => ({outcome: 'play', canDirectPlay: false, videoCodecParam: '', audioIndex: 0})),
}));
vi.mock('app/json-request', () => ({
    requestJson: vi.fn(async (url) => {
        if (String(url).startsWith('/ui/timeline/keyframes')) {
            return {ok: true, data: {ok: true, data: {times: [290.5, 294, 296, 298, 300.5, 302, 304], frame: 0.04}}};
        }
        if (String(url).endsWith('/mediainfo')) {
            return {ok: true, data: {ok: true, data: {media_file_id: 28}}};
        }
        return {ok: true, data: {ok: true, data: TIMELINE}};
    }),
}));
vi.mock('app/toast', () => ({toast: {success: vi.fn(), error: vi.fn(), info: vi.fn()}}));

const {openSkippedTimeline} = await import('app/timeline-adjust');
const {keyframeNoteText} = await import('app/timeline-preview');

beforeAll(() => installActionDelegation());

/** @returns {Promise<void>} once the dialog is open, its keyframes read, and its preview there */
async function opened() {
    player.seeks = [];
    player.destroyed = 0;
    player.playing = false;
    openSkippedTimeline(1, 28);
    await vi.waitFor(() => expect(document.querySelector('#timeline-adjust-modal .tla-keyframe')).not.toBeNull());
    await vi.waitFor(() => expect(player.host).not.toBeNull());
    await vi.waitFor(() => expect(player.at()).toBe(300.5));
}

/** @param {string} selector */
function click(selector) {
    const element = document.querySelector(`#timeline-adjust-modal ${selector}`);
    if (!(element instanceof HTMLElement)) {
        throw new Error(`No ${selector}`);
    }
    element.click();
}

/** @returns {number} the selected cut, as its marker gives it */
function cutAt() {
    return Number(document.querySelector('#timeline-adjust-modal .tla-stretch .tla-marker')?.getAttribute('aria-valuenow'));
}

afterEach(() => {
    document.querySelector('#timeline-adjust-modal [data-action="timeline.close"]')?.dispatchEvent(new MouseEvent('click', {bubbles: true}));
    player.host = null;
});

describe('The preview in the timeline dialog', () => {
    it('lines up with both strips on their right, from the top of the first to the foot of the stretch, paused on the keyframe the part starts on', async () => {
        await opened();

        // The preview runs from the top of the whole file's strip to the foot of the cut's stretch, and
        // the stretch's times and the preview's buttons share the row below them.
        const cut = document.querySelector('#timeline-adjust-modal .tla-cut');
        expect([...(cut?.children ?? [])].map((child) => child.className)).toEqual(['tla-cut__strips', 'tla-preview', 'tla-cut__scale', 'tla-cut__side', 'tla-cut__below']);
        const strips = cut?.querySelector('.tla-cut__strips');
        expect(strips?.firstElementChild?.classList.contains('tla-overview')).toBe(true);
        expect(strips?.lastElementChild?.classList.contains('tla-stretch')).toBe(true);
        expect(cut?.querySelector('.tla-cut__scale .tla-scale')?.textContent).toBe('4:45.005:15.00');
        expect([...(cut?.querySelector('.tla-cut__side')?.children ?? [])].map((child) => child.className)).toEqual(['tla-preview-controls', 'tla-preview-note']);
        expect(strips?.querySelector('.tla-stretch-head')?.textContent).toContain('Add Cut');
        expect(player.host?.classList.contains('tla-preview')).toBe(true);
        expect(player.options.autoplay).toBe(false);
        expect(player.options.serveUrl).toBe('/ui/files/28/serve');
        const styles = readFileSync('web/assets/css/app/staged-files.css', 'utf8');
        expect(styles).toMatch(/\.tla-cut \{[^}]*grid-template-columns: minmax\(0, 1fr\) 320px;[^}]*grid-template-areas:\s*"strips preview"\s*"scale side"\s*"below side";/);
        expect(styles).toMatch(/\.tla-preview \{[^}]*grid-area: preview;[^}]*align-self: stretch;/);
        // A Narrow window stacks the preview under the stretch, by a rule that comes after the one it overrides.
        const narrow = styles.search(/@media \(width < 960px\) \{\s*\.tla-cut \{[^}]*grid-template-areas:\s*"strips"\s*"scale"\s*"below"\s*"preview"\s*"side";/);
        expect(narrow).toBeGreaterThan(styles.search(/\.tla-cut \{[^}]*320px;/));
    });

    it('follows the cut when a key steps it, when a black screen is clicked, and when a drag is let go', async () => {
        await opened();

        const marker = document.querySelector('#timeline-adjust-modal .tla-stretch .tla-marker');
        marker?.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', shiftKey: true, bubbles: true}));
        await vi.waitFor(() => expect(player.at()).toBe(302));

        click('.tla-stretch .tla-black');
        await vi.waitFor(() => expect(player.at()).toBe(294));

        const strip = document.querySelector('#timeline-adjust-modal .tla-stretch');
        if (!(strip instanceof HTMLElement)) {
            throw new Error('No stretch');
        }
        strip.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 0, width: 300, top: 0, height: 64, right: 300, bottom: 64, x: 0, y: 0, toJSON: () => ({})});
        const dragged = document.querySelector('#timeline-adjust-modal .tla-stretch .tla-marker');
        dragged?.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true, clientX: 60}));
        window.dispatchEvent(new MouseEvent('pointermove', {clientX: 270}));
        window.dispatchEvent(new MouseEvent('pointerup', {clientX: 270}));
        // The stretch ran from 276 to 306, so 270 of 300 pixels is 303, whose part starts at 304.
        await vi.waitFor(() => expect(player.at()).toBe(304));
        expect(cutAt()).toBe(303);
    });

    it('moves the blue playhead and the preview on a click on an empty spot of a strip, and leaves the cut', async () => {
        await opened();

        expect(document.querySelectorAll('#timeline-adjust-modal .tla-overview .tla-playhead, #timeline-adjust-modal .tla-stretch .tla-playhead')).toHaveLength(2);
        const strip = document.querySelector('#timeline-adjust-modal .tla-stretch');
        if (!(strip instanceof HTMLElement)) {
            throw new Error('No stretch');
        }
        strip.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 0, width: 300, top: 0, height: 64, right: 300, bottom: 64, x: 0, y: 0, toJSON: () => ({})});
        strip.dispatchEvent(new MouseEvent('click', {bubbles: true, clientX: 60}));

        expect(player.at()).toBe(291);
        expect(cutAt()).toBe(300);
        expect(strip.querySelector('.tla-playhead')?.getAttribute('style')).toMatch(/left: 20(\.0+)?%/);
        const styles = readFileSync('web/assets/css/app/staged-files.css', 'utf8');
        expect(styles).toMatch(/\.tla-playhead \{[^}]*var\(--playhead\)/);
    });

    it('plays with the player\'s own controls inside the video, and offers Go to Cut and Move Cut Here on one line below it', async () => {
        await opened();

        const buttons = [...document.querySelectorAll('#timeline-adjust-modal .tla-preview-controls button')];
        expect(buttons.map((button) => button.textContent?.trim())).toEqual(['Go to Cut', 'Move Cut Here']);
        expect(document.querySelector('#timeline-adjust-modal [data-action="timeline.toggle"], #timeline-adjust-modal [data-action="timeline.back"]')).toBeNull();
        const styles = readFileSync('web/assets/css/app/staged-files.css', 'utf8');
        expect(styles).not.toMatch(/\.tla-preview \.shaka-controls-container/);
        expect(styles).toMatch(/\.tla-preview-controls \{[^}]*flex-wrap: nowrap;/);

        click('[data-action="timeline.here"]');
        expect(cutAt()).toBe(300.5);
        click('[data-action="timeline.goto"]');
        expect(player.at()).toBe(300.5);

        // The player's own seek bar moves the playhead, and its pause leaves the playhead where the picture stopped.
        if (!player.video) {
            throw new Error('No video');
        }
        // The dialog's own seek to the cut ends first.
        player.video.dispatchEvent(new Event('seeked'));
        player.video.currentTime = 296.25;
        player.video.dispatchEvent(new Event('seeked'));
        expect(document.querySelector('#timeline-adjust-modal .tla-stretch .tla-playhead-grip')?.getAttribute('aria-valuenow')).toBe('296.25');
        expect(cutAt()).toBe(300.5);
        player.video.currentTime = 309.75;
        player.video.dispatchEvent(new Event('pause'));
        click('[data-action="timeline.here"]');
        expect(cutAt()).toBe(309.75);
        // A seek the dialog asked for leaves the playhead where the dialog put it, though a stream that
        // copies the video lands on a keyframe beside it.
        player.video.currentTime = 296.25;
        player.video.dispatchEvent(new Event('seeked'));
        click('[data-action="timeline.goto"]');
        player.video.currentTime = 310.5;
        player.video.dispatchEvent(new Event('seeked'));
        expect(document.querySelector('#timeline-adjust-modal .tla-stretch .tla-playhead-grip')?.getAttribute('aria-valuenow')).toBe('309.75');
    });

    it('names the keyframe the preview shows when it is more than half a second from the playhead', async () => {
        await opened();

        const video = player.video;
        if (!video) {
            throw new Error('No video');
        }
        video.requestVideoFrameCallback = (callback) => {
            callback(0, /** @type {*} */ ({mediaTime: 302.004}));
            return 1;
        };
        const strip = document.querySelector('#timeline-adjust-modal .tla-stretch');
        if (!(strip instanceof HTMLElement)) {
            throw new Error('No stretch');
        }
        strip.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 0, width: 300, top: 0, height: 64, right: 300, bottom: 64, x: 0, y: 0, toJSON: () => ({})});
        strip.dispatchEvent(new MouseEvent('click', {bubbles: true, clientX: 162}));
        video.dispatchEvent(new Event('seeked'));

        const note = document.querySelector('#timeline-adjust-modal .tla-preview-note');
        expect(note?.textContent).toBe('The preview shows the keyframe at 5:02.00, 0.8 s after the playhead.');
        expect(keyframeNoteText(301.2, 301.6, 'copy', [301.6], (s) => String(s), 0.5)).toBe('');
        expect(keyframeNoteText(301.2, 302, 'direct', [302], (s) => String(s), 0.5)).toBe('');
    });

    it('ends its stream when the dialog closes', async () => {
        await opened();

        click('[data-action="timeline.close"]');

        expect(player.destroyed).toBe(1);
    });
});

describe('The playhead handle', () => {
    it('sits below each strip, apart from the cut handle above it, and moves the playhead and never the cut by a drag or the keys', async () => {
        await opened();

        const grips = document.querySelectorAll('#timeline-adjust-modal [data-tla-strip] .tla-playhead-grip');
        expect(grips).toHaveLength(2);
        const grip = document.querySelector('#timeline-adjust-modal .tla-stretch .tla-playhead-grip');
        if (!(grip instanceof HTMLElement)) {
            throw new Error('No playhead handle');
        }
        expect(grip.getAttribute('role')).toBe('slider');
        expect(grip.getAttribute('aria-label')).toBe('Playhead');
        expect(grip.getAttribute('aria-valuetext')).toBe('5:00.50');
        expect(grip.getAttribute('data-tooltip')).toBe('Playhead at 5:00.50. Drag it, or move it with the arrow keys by a frame, with Shift by a second, and with Page Up and Page Down by five seconds.');

        grip.focus();
        grip.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', shiftKey: true, bubbles: true}));
        expect(player.at()).toBe(301.5);
        expect(cutAt()).toBe(300);
        expect(document.activeElement?.classList.contains('tla-playhead-grip')).toBe(true);

        const strip = document.querySelector('#timeline-adjust-modal .tla-stretch');
        if (!(strip instanceof HTMLElement)) {
            throw new Error('No stretch');
        }
        strip.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 0, width: 300, top: 0, height: 64, right: 300, bottom: 64, x: 0, y: 0, toJSON: () => ({})});
        grip.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true, clientX: 165}));
        window.dispatchEvent(new MouseEvent('pointermove', {clientX: 240}));
        window.dispatchEvent(new MouseEvent('pointerup', {clientX: 240}));
        strip.dispatchEvent(new MouseEvent('click', {bubbles: true, clientX: 240}));
        // The stretch runs from 285 to 315, so 240 of 300 pixels is 309.
        expect(player.at()).toBe(309);
        expect(cutAt()).toBe(300);

        const styles = readFileSync('web/assets/css/app/staged-files.css', 'utf8');
        expect(styles).toMatch(/\.tla-playhead-grip \{[^}]*bottom: -[\d]+px;/);
    });
});

describe('The stretch strip and the text of the timeline dialog', () => {
    it('writes the kind of each black screen inside its box on the stretch strip, on one line or two as the box is wide', async () => {
        await opened();

        const label = document.querySelector('#timeline-adjust-modal .tla-stretch .tla-black .tla-box-label .tla-box-label__text');
        expect([...(label?.children ?? [])].map((part) => part.textContent)).toEqual(['Black', 'Screen']);
        expect(document.querySelector('#timeline-adjust-modal .tla-overview .tla-box-label')).toBeNull();
        expect(document.querySelector('#timeline-adjust-modal .tla-stretch .tla-scene .tla-box-label')).toBeNull();
        expect(document.querySelector('#timeline-adjust-modal .tla-stretch .tla-black')?.getAttribute('data-tooltip')).toBe('Black screen from 4:50.00 to 4:52.00');
        const styles = readFileSync('web/assets/css/app/staged-files.css', 'utf8');
        expect(styles).toMatch(/container: tla-box \/ inline-size;/);
        expect(styles).toMatch(/@container tla-box \(width >= [\d.]+em\) \{\s*\.tla-black \.tla-box-label__text \{[^}]*flex-direction: column;/);
        expect(styles).toMatch(/@container tla-box \(width >= [\d.]+em\) \{\s*\.tla-black \.tla-box-label__text \{[^}]*flex-direction: row;/);
    });

    it('says in one sentence what the dialog is for and keeps the keys in the marker tooltip', async () => {
        await opened();

        const lead = document.querySelector('#timeline-adjust-modal .tla-lead')?.textContent ?? '';
        expect(lead).toBe('Move each cut to where the next episode starts, and Apply splits the file there.');
        expect(document.querySelector('#timeline-adjust-modal .tla-keys')).toBeNull();
        expect(document.querySelector('#timeline-adjust-modal .tla-stretch .tla-marker')?.getAttribute('data-tooltip'))
            .toBe('Cut 1 at 5:00.00. Drag it, or move it with the arrow keys by a frame, with Shift by a second, and with Page Up and Page Down by five seconds.');
    });
});

describe('The preview in Trim at the Joins', () => {
    it('names its buttons for the mark, keeps the two that need a mark off until one is set, and says what the dialog is for', async () => {
        const kept = {...TIMELINE};
        Object.assign(TIMELINE, {source: 'staged', staged_id: 9, title: 'Trim at the Joins', task_label: 'Join Video Parts', mark: 'mark', marks: 'marks', removes: true, cuts: [], joins: [300], windows: [], blacks: [], scenes: []});
        try {
            player.host = null;
            openSkippedTimeline(1, 28);
            await vi.waitFor(() => expect(player.host).not.toBeNull());

            const buttons = [...document.querySelectorAll('#timeline-adjust-modal .tla-preview-controls button')];
            expect(buttons.map((button) => [button.textContent?.trim(), button.hasAttribute('disabled')])).toEqual([['Go to Mark', true], ['Move Mark Here', true]]);
            expect(document.querySelector('#timeline-adjust-modal .tla-cut__strips .tla-stretch-head')?.textContent?.trim()).toBe('Add Mark');
            expect(document.querySelector('#timeline-adjust-modal .tla-lead')?.textContent).toBe('Mark where each stretch to cut out starts and ends, and clear its Keep box below.');
        } finally {
            Object.keys(TIMELINE).forEach((key) => delete TIMELINE[key]);
            Object.assign(TIMELINE, kept);
        }
    });
});
