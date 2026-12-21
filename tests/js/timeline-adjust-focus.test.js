import {describe, expect, it, vi} from 'vitest';

/** A file the split left whole, whose one cut stands at the even share, with its keyframes read once the dialog is open. */
const TIMELINE = vi.hoisted(() => ({
    source: 'skipped', staged_id: 0, media_file_id: 28, title: 'Choose Where to Cut', task_label: 'Split Multi-Episode Files', mark: 'cut', marks: 'cuts',
    adds: true, keyframes: true, removes: false, duration: 600, cuts: [300], expected: [300], windows: [[240, 360]],
    blacks: [], chapters: [], faint: [], scenes: [], season: 1, parts: [27, 28],
    episodes: [{number: 27, title: 'One'}, {number: 28, title: 'Two'}], file_name: 'Show S01E27-E28.mkv',
    play: {file_id: 28, staged_id: null, index: null, ext: 'mkv'},
}));

/** Lets the test say when the keyframes arrive, so the dialog is open and focused before they do. */
const keyframes = vi.hoisted(() => {
    let release = () => {};
    const arrived = new Promise((resolve) => {
        release = () => resolve({ok: true, data: {ok: true, data: {times: [296, 298, 300, 302], frame: 0.04}}});
    });
    return {arrived, release: () => release()};
});

vi.mock('app/json-request', () => ({
    requestJson: vi.fn(async (url) => (String(url).startsWith('/ui/timeline/keyframes') ? keyframes.arrived : {ok: true, data: {ok: true, data: TIMELINE}})),
}));
vi.mock('app/toast', () => ({toast: {success: vi.fn(), error: vi.fn(), info: vi.fn()}}));

const {openSkippedTimeline} = await import('app/timeline-adjust');

describe('Choose Where to Cut opened with the keyboard', () => {
    it('keeps the focus on the selected cut when the keyframes near it arrive', async () => {
        const opener = document.createElement('button');
        document.body.append(opener);
        opener.focus();

        openSkippedTimeline(28, 28, opener);
        await vi.waitFor(() => expect(document.activeElement?.classList.contains('tla-marker')).toBe(true));

        keyframes.release();
        await vi.waitFor(() => expect(document.querySelector('#timeline-adjust-modal .tla-keyframe')).not.toBeNull());

        expect(document.activeElement?.classList.contains('tla-marker')).toBe(true);
        expect(document.activeElement?.getAttribute('data-index')).toBe('0');
    });
});
