import {afterEach, beforeAll, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';

/**
 * A film joined of two parts, whose video starts 0.5 s after its sound, 25 frames a second. The run
 * wrote where part 2 starts, 81.05 s, counted from the start of the file, as a chapter is. Trim at the
 * Joins counts every time from the start of the video, as the cut does, where that picture is at 80.55 s.
 */
const TIMELINE = vi.hoisted(() => ({
    source: 'staged', staged_id: 2, media_file_id: 0, title: 'Trim at the Joins', task_label: 'Join Video Parts', mark: 'mark', marks: 'marks',
    adds: true, keyframes: true, removes: true, duration: 161, cuts: [], expected: [], windows: [], blacks: [], chapters: [], joins: [81.05],
    season: 0, parts: [], episodes: [], file_name: 'Film (2021).mkv', play: {file_id: 0, staged_id: 2, index: 0, ext: 'mkv'}, exact_cuts: true,
}));

/** The player the preview mounts, which records each time it is sent to. */
const player = vi.hoisted(() => ({
    /** @type {*} */ options: null, /** @type {number[]} */ seeks: [], /** @type {HTMLVideoElement|null} */ video: null,
}));

/** The keyframes' answers, held back until a test lets them go. */
const keyframes = vi.hoisted(() => ({/** @type {(() => void)[]} */ waiting: [], held: false, fails: false, /** @type {string[]} */ asked: []}));

vi.mock('app/player-mount', () => ({
    mountVideoPlayer: vi.fn((host, options) => {
        player.options = options;
        const video = document.createElement('video');
        host.append(video);
        player.video = video;
        return {
            video, seek: (seconds) => player.seeks.push(seconds), play: () => {}, pause: () => {}, isPlaying: () => false, onTimeUpdate: () => () => {}, destroy: () => {},
        };
    }),
}));
vi.mock('app/playback-consent', () => ({
    decideVideoPlayback: vi.fn(async () => ({outcome: 'play', canDirectPlay: true, videoCodecParam: '', audioIndex: 0})),
}));
vi.mock('app/json-request', () => ({
    requestJson: vi.fn(async (url) => {
        if (String(url).startsWith('/ui/timeline/keyframes')) {
            keyframes.asked.push(new URL(String(url), 'http://t').searchParams.get('at') ?? '');
            if (keyframes.held) {
                await new Promise((resolve) => keyframes.waiting.push(() => resolve(null)));
            }
            return keyframes.fails ? {ok: false, message: 'Not read.'} : {ok: true, data: {ok: true, data: {times: [0, 80.55, 85.35], frame: 0.04, video_start: 0.5, exact_refusal: null}}};
        }
        if (String(url).endsWith('/mediainfo')) {
            return {ok: true, data: {ok: true, data: {media_file_id: 0}}};
        }
        return {ok: true, data: {ok: true, data: TIMELINE}};
    }),
}));
vi.mock('app/toast', () => ({toast: {success: vi.fn(), error: vi.fn(), info: vi.fn()}}));

const {openStagedTimeline} = await import('app/timeline-adjust');
const {createTimelinePreview} = await import('app/timeline-preview');

/** @param {string} selector @returns {HTMLElement|null} */
const find = (selector) => document.querySelector(`#timeline-adjust-modal ${selector}`);
/** @param {string} action */
const press = (action) => find(`[data-action="${action}"]`)?.dispatchEvent(new MouseEvent('click', {bubbles: true}));

beforeAll(() => installActionDelegation());

afterEach(() => {
    press('timeline.close');
    // The next test's dialog is drawn into a box of its own, so nothing it waits for is this one's.
    document.getElementById('timeline-adjust-modal')?.remove();
    Object.assign(player, {options: null, seeks: [], video: null});
    Object.assign(keyframes, {waiting: [], held: false, fails: false, asked: []});
});

describe('Trim at the Joins on a file whose video starts after its sound', () => {
    it('counts a seek on the player\'s own bar from the start of the video before any mark is set', async () => {
        openStagedTimeline(2);
        await vi.waitFor(() => expect(player.video).not.toBeNull());
        await vi.waitFor(() => expect(keyframes.asked).toEqual(['0']));
        await vi.waitFor(() => expect(find('.tla-chapter')?.getAttribute('data-to')).toBe('80.55'));
        const video = /** @type {HTMLVideoElement} */ (/** @type {unknown} */ (player.video));

        video.dispatchEvent(new Event('seeked'));
        video.currentTime = 47;
        video.dispatchEvent(new Event('seeked'));

        expect(find('.tla-playhead-grip')?.getAttribute('aria-valuenow')).toBe('46.5');
    });

    it('leaves the preview on the picture a person went to while the start of the video was read', async () => {
        keyframes.held = true;
        openStagedTimeline(2);
        await vi.waitFor(() => expect(keyframes.waiting.length).toBe(1));
        await vi.waitFor(() => expect(player.video).not.toBeNull());
        const video = /** @type {HTMLVideoElement} */ (/** @type {unknown} */ (player.video));
        video.dispatchEvent(new Event('seeked'));
        video.currentTime = 47;
        video.dispatchEvent(new Event('seeked'));
        const sent = player.seeks.length;

        keyframes.waiting.forEach((answer) => answer());

        await vi.waitFor(() => expect(find('.tla-playhead-grip')?.getAttribute('aria-valuenow')).toBe('46.5'));
        expect(player.seeks.length).toBe(sent);
    });

    it('draws the join and adds the first mark where part 2\'s first picture is, not half a second into it', async () => {
        openStagedTimeline(2);
        await vi.waitFor(() => expect(find('.tla-chapter')?.getAttribute('data-to')).toBe('80.55'));
        expect(find('.tla-chapter')?.getAttribute('data-tooltip')).toBe('Join at 1:20.55, where part 2 starts');
        await vi.waitFor(() => expect(player.video).not.toBeNull());

        press('timeline.add');

        await vi.waitFor(() => expect(find('.tla-marker')?.getAttribute('aria-valuenow')).toBe('80.55'));
        // 80.55 s of the video is 81.05 s of the file, and the preview goes into the frame that starts there.
        await vi.waitFor(() => expect(player.seeks.at(-1)).toBeCloseTo(81.08945, 5));
    });

    it('waits for the start of the video when Add Mark is pressed before it is read', async () => {
        keyframes.held = true;
        openStagedTimeline(2);
        await vi.waitFor(() => expect(keyframes.waiting.length).toBe(1));

        press('timeline.add');
        expect(find('.tla-marker')).toBeNull();
        keyframes.held = false;
        keyframes.waiting.forEach((answer) => answer());

        await vi.waitFor(() => expect(find('.tla-marker')?.getAttribute('aria-valuenow')).toBe('80.55'));
    });

    it('still adds a mark at the join when the start of the video cannot be read', async () => {
        keyframes.fails = true;
        openStagedTimeline(2);
        await vi.waitFor(() => expect(find('.tla-chapter')).not.toBeNull());

        press('timeline.add');

        await vi.waitFor(() => expect(find('.tla-marker')?.getAttribute('aria-valuenow')).toBe('81.05'));
    });

    it('tells the dialog the time of the frame shown, counted from the start of the video', async () => {
        const events = {onTime: vi.fn(), onShown: vi.fn()};
        const preview = createTimelinePreview(document.createElement('div'), TIMELINE.play, 0, events);
        await vi.waitFor(() => expect(player.video).not.toBeNull());
        preview.setVideoStart(0.5, 0.04);
        const video = /** @type {HTMLVideoElement} */ (/** @type {unknown} */ (player.video));

        video.currentTime = 47;
        video.dispatchEvent(new Event('seeked'));

        await vi.waitFor(() => expect(events.onShown).toHaveBeenCalled(), {timeout: 3000});
        expect(events.onShown.mock.lastCall?.[0]).toBe(46.5);
        preview.destroy();
    });
});
