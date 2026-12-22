import {afterEach, beforeAll, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';

/**
 * An MP4 whose video starts 21 milliseconds after its sound, 50 frames a second, with one cut at 300 s,
 * so the part after the cut starts on the keyframe at 300.5 s, counted from the start of the video as
 * the split counts.
 */
const TIMELINE = vi.hoisted(() => ({
    source: 'skipped', staged_id: 0, media_file_id: 28, title: 'Choose Where to Cut', task_label: 'Split Multi-Episode Files', mark: 'cut', marks: 'cuts',
    adds: true, keyframes: true, removes: false, duration: 600, cuts: [300], expected: [300], windows: [[240, 360]],
    blacks: [[290, 292]], chapters: [], faint: [], scenes: [], season: 1, parts: [27, 28],
    episodes: [{number: 27, title: 'One'}, {number: 28, title: 'Two'}], file_name: 'Show S01E27-E28.mp4',
    play: {file_id: 28, staged_id: 0, index: null, ext: 'mp4'},
}));

/** The player the preview mounts, which records each time it is sent to. */
const player = vi.hoisted(() => ({
    /** @type {*} */ options: null, /** @type {HTMLElement|null} */ host: null, /** @type {number[]} */ seeks: [],
    /** @type {HTMLVideoElement|null} */ video: null,
    /** @returns {number} where the preview is: its last seek, or where it started */
    at() {
        return this.seeks.length > 0 ? this.seeks[this.seeks.length - 1] : this.options?.startSeconds;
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
            play: () => {},
            pause: () => {},
            isPlaying: () => false,
            onTimeUpdate: () => () => {},
            destroy: () => {},
        };
    }),
}));
vi.mock('app/playback-consent', () => ({
    decideVideoPlayback: vi.fn(async () => ({outcome: 'play', canDirectPlay: true, videoCodecParam: '', audioIndex: 0})),
}));
vi.mock('app/json-request', () => ({
    requestJson: vi.fn(async (url) => {
        if (String(url).startsWith('/ui/timeline/keyframes')) {
            return {ok: true, data: {ok: true, data: {times: [290.5, 294, 296, 298, 300.5, 302, 304], frame: 0.02, video_start: 0.021}}};
        }
        if (String(url).endsWith('/mediainfo')) {
            return {ok: true, data: {ok: true, data: {media_file_id: 28}}};
        }
        return {ok: true, data: {ok: true, data: TIMELINE}};
    }),
}));
vi.mock('app/toast', () => ({toast: {success: vi.fn(), error: vi.fn(), info: vi.fn()}}));

const {openSkippedTimeline} = await import('app/timeline-adjust');

beforeAll(() => installActionDelegation());

afterEach(() => {
    document.querySelector('#timeline-adjust-modal [data-action="timeline.close"]')?.dispatchEvent(new MouseEvent('click', {bubbles: true}));
    player.host = null;
});

describe('The preview of a file whose video starts after its sound', () => {
    it('seeks to the start of the frame at or after the playhead by the start of the video, so it shows the frame the part starts on, and counts the player\'s times back from it', async () => {
        player.seeks = [];
        openSkippedTimeline(1, 28);
        await vi.waitFor(() => expect(document.querySelector('#timeline-adjust-modal .tla-keyframe')).not.toBeNull());
        await vi.waitFor(() => expect(player.host).not.toBeNull());

        // The dialog's 300.5 s from the start of the video is 300.521 s from the start of the file,
        // which the browser counts from, and the preview goes one frame less 0.55 thousandths past
        // it, inside that frame, because a browser shows the frame whose time span holds the time.
        await vi.waitFor(() => expect(player.at()).toBeCloseTo(300.54045, 6));
        const video = player.video;
        if (!video) {
            throw new Error('No video');
        }
        // The player can end the one seek the dialog asked for twice, and both leave the playhead on
        // the dialog's time, while a seek of the person's on the player's own bar moves the playhead to
        // the time it shows, counted from the start of the video.
        video.currentTime = player.at();
        video.dispatchEvent(new Event('seeked'));
        video.dispatchEvent(new Event('seeked'));
        expect(document.querySelector('#timeline-adjust-modal .tla-stretch .tla-playhead-grip')?.getAttribute('aria-valuenow')).toBe('300.5');
        video.currentTime = 296.271;
        video.dispatchEvent(new Event('seeked'));
        expect(document.querySelector('#timeline-adjust-modal .tla-stretch .tla-playhead-grip')?.getAttribute('aria-valuenow')).toBe('296.25');
        video.currentTime = 309.771;
        video.dispatchEvent(new Event('pause'));
        document.querySelector('#timeline-adjust-modal [data-action="timeline.here"]')?.dispatchEvent(new MouseEvent('click', {bubbles: true}));
        expect(Number(document.querySelector('#timeline-adjust-modal .tla-stretch .tla-marker')?.getAttribute('aria-valuenow'))).toBe(309.75);
        // The cut at 309.75 s lies inside the frame from 309.74 s, so the part after it starts on the
        // frame at 309.76 s, 309.781 s in the browser's times, whose span holds the time the preview goes to.
        document.querySelector('#timeline-adjust-modal [data-action="timeline.goto"]')?.dispatchEvent(new MouseEvent('click', {bubbles: true}));
        expect(player.at()).toBeCloseTo(309.79045, 6);
    });
});
