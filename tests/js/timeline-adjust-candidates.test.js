import {readFileSync} from 'node:fs';
import {describe, expect, it, vi} from 'vitest';

/** A staged split of a 1400-second file whose one cut sits at a nearly black screen, with a scene change during a silence beside it. */
const TIMELINE = vi.hoisted(() => ({
    source: 'staged', staged_id: 4, title: 'Adjust Cuts', task_label: 'Split Multi-Episode Files', mark: 'cut', marks: 'cuts',
    adds: true, keyframes: false, removes: false, duration: 1400, cuts: [735.1], expected: [730], windows: [[590, 870]],
    blacks: [], chapters: [], faint: [[735, 735.2]], scenes: [741.5], season: 1, parts: [1, 2],
    episodes: [{number: 1, title: 'One'}, {number: 2, title: 'Two'}], file_name: 'Show S01E01-E02.mkv',
    play: {file_id: 40, staged_id: 4, index: null, ext: 'mkv'},
}));

vi.mock('app/json-request', () => ({requestJson: vi.fn(async () => ({ok: true, data: {ok: true, data: TIMELINE}}))}));
vi.mock('app/toast', () => ({toast: {success: vi.fn(), error: vi.fn(), info: vi.fn()}}));

const {openStagedTimeline} = await import('app/timeline-adjust');

describe('Adjust Cuts', () => {
    it('draws each nearly black screen and each scene change during a silence as a place the cut moves to', async () => {
        openStagedTimeline('4');
        await vi.waitFor(() => expect(document.querySelector('.tla-stretch')).not.toBeNull());

        const faint = document.querySelector('.tla-stretch .tla-faint');
        expect(faint?.getAttribute('data-to')).toBe('735.1');
        expect(faint?.getAttribute('data-tooltip')).toBe('Nearly black screen from 12:15.00 to 12:15.20');
        expect(faint?.getAttribute('aria-label')).toBe('Move the cut to the nearly black screen at 12:15.10');
        const scene = document.querySelector('.tla-stretch .tla-scene');
        expect(scene?.getAttribute('data-to')).toBe('741.5');
        expect(scene?.getAttribute('data-tooltip')).toBe('Scene change during a silence at 12:21.50');
        expect(scene?.getAttribute('aria-label')).toBe('Move the cut to the scene change at 12:21.50');
        expect(document.querySelectorAll('.tla-overview .tla-faint, .tla-overview .tla-scene')).toHaveLength(2);
    });

    it('lies over the task monitor, whose row of a file left whole opens it', async () => {
        openStagedTimeline('4');
        await vi.waitFor(() => expect(document.querySelector('#timeline-adjust-modal .tla-stretch')).not.toBeNull());

        expect(document.getElementById('timeline-adjust-modal')?.classList.contains('tla-backdrop')).toBe(true);
        const styles = readFileSync('web/assets/css/app/staged-files.css', 'utf8');
        const tokens = readFileSync('web/assets/css/app/tokens.css', 'utf8');
        const layer = (name) => Number(new RegExp(`${name}:\\s*(\\d+)`).exec(tokens)?.[1]);
        const used = /\.tla-backdrop \{[^}]*z-index: var\((--[\w-]+)\)/.exec(styles)?.[1];
        expect(layer(used)).toBeGreaterThan(layer('--z-task-monitor-backdrop'));
        expect(layer(used)).toBeLessThan(layer('--z-overlay'));
    });
});
