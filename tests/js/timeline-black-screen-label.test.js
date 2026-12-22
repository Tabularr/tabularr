import {readFileSync} from 'node:fs';
import {describe, expect, it, vi} from 'vitest';

/** A staged split whose cut, at 1:00.22, lies inside the black screen from 0:58.60 to 1:01.80, a little right of its middle. */
const TIMELINE = vi.hoisted(() => ({
    source: 'staged', staged_id: 4, title: 'Adjust Cuts', task_label: 'Split Multi-Episode Files', mark: 'cut', marks: 'cuts',
    adds: true, keyframes: false, removes: false, duration: 120, cuts: [60.22], expected: [60], windows: [[45, 75]],
    blacks: [[58.6, 61.8], [66, 70]], chapters: [], faint: [], scenes: [], season: 1, parts: [1, 2],
    episodes: [{number: 1, title: 'One'}, {number: 2, title: 'Two'}], file_name: 'Show S01E01-E02.mkv',
    play: {file_id: 40, staged_id: 4, index: null, ext: 'mkv'},
}));

vi.mock('app/json-request', () => ({requestJson: vi.fn(async () => ({ok: true, data: {ok: true, data: TIMELINE}}))}));
vi.mock('app/toast', () => ({toast: {success: vi.fn(), error: vi.fn(), info: vi.fn()}}));

const {openStagedTimeline} = await import('app/timeline-adjust');

describe('The name inside a black screen on the stretch strip', () => {
    it('stands beside the cut line, in the wider side of the box the cut lies in, so the line never runs through it', async () => {
        openStagedTimeline('4');
        await vi.waitFor(() => expect(document.querySelector('#timeline-adjust-modal .tla-stretch .tla-black')).not.toBeNull());

        const labels = [...document.querySelectorAll('#timeline-adjust-modal .tla-stretch .tla-black .tla-box-label')];
        expect(labels).toHaveLength(2);
        // The cut is 1.62 s into the 3.2 s black screen, so the label takes the left side, which ends
        // beside the cut line, and the box with no cut in it keeps its whole width.
        expect(labels[0]?.getAttribute('style')).toBe('right: calc(49.375% + 2px)');
        expect(labels[1]?.hasAttribute('style')).toBe(false);
        const styles = readFileSync('web/assets/css/app/staged-files.css', 'utf8');
        // The label's own width, not the box's, decides whether it is written on one line, on two, or not at all.
        expect(styles).toMatch(/\.tla-box-label \{[^}]*container: tla-box \/ inline-size;/);
    });
});
