/**
 * The Choose Items dialog of a staged output: Keep Tracks on a track removal and Choose Parts on
 * a join. It opens on what the task did, keeps Apply off until the choice changes something, and
 * sends the items in the person's order with the choice beside Apply.
 */
import {afterEach, beforeAll, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {openStagedItems} from 'app/choose-items';

const TRACKS = {
    staged_id: 4, title: 'Keep Tracks', task_label: 'Remove Audio in Other Languages', item: 'track', items_name: 'tracks',
    orders: false, file_name: 'Show S01E01.mkv', keeping_all_is_original: true,
    kept_line: 'Kept when you apply', left_line: 'Removed when you apply',
    items: [
        {id: 'stream:2', label: 'French, Track 3, AAC', detail: 'Removed because its language is not in Audio Languages to Keep', kept: false, fixed: false},
        {id: 'stream:3', label: 'German, Track 4, AAC', detail: 'Removed because its language is not in Audio Languages to Keep', kept: false, fixed: false},
    ],
};

const PARTS = {
    staged_id: 5, title: 'Choose Parts', task_label: 'Join Video Parts', item: 'part', items_name: 'parts',
    orders: true, file_name: 'Film pt1.mkv', keeping_all_is_original: false,
    kept_line: 'Joined when you apply', left_line: 'Left out when you apply, so it stays in the folder',
    items: [
        {id: 'part:1', label: 'Film pt1.mkv', detail: '0:10 long, and stays first because the joined file takes its place', kept: true, fixed: true},
        {id: 'part:2', label: 'Film pt2.mkv', detail: '0:20 long', kept: true, fixed: false},
        {id: 'part:3', label: 'Film pt3.mkv', detail: 'Left out, so it stays in the folder', kept: false, fixed: false},
    ],
};

const ADDED = {
    staged_id: 6, title: 'Choose New Tracks', task_label: 'Add Stereo AAC Track', item: 'new track', items_name: 'new tracks',
    orders: false, file_name: 'Film.mkv', keeping_none_is_original: true,
    items: [
        {id: 'stream:1', label: 'Stereo AAC from English, Audio 1, DTS', detail: 'Added by the run', kept: true, fixed: false},
        {id: 'stream:2', label: 'Stereo AAC from French, Audio 2, AC-3', detail: 'Check it to add it too', kept: false, fixed: false},
    ],
};

/** Answers the dialog's read with `data` and its Apply with task #9, and records each request. */
function serve(data) {
    const fetch = vi.fn(async (url, init) => new Response(JSON.stringify(
        init?.method === 'POST' ? {ok: true, data: {job_id: 9}} : {ok: true, data},
    ), {status: 200, headers: {'Content-Type': 'application/json'}}));
    vi.stubGlobal('fetch', fetch);
    return fetch;
}

const root = () => document.getElementById('choose-items-modal');
const status = () => root().querySelector('.cia-status').textContent;
const applyButton = () => root().querySelector('[data-action="items.apply"]');
const detail = (name) => box(name).closest('.cia-item').querySelector('.cia-detail').textContent;
const box = (name) => root().querySelector(`input[aria-label="Keep ${name}"]`);

function toggle(name) {
    const input = box(name);
    input.checked = !input.checked;
    input.dispatchEvent(new Event('change', {bubbles: true}));
}

beforeAll(() => installActionDelegation());

describe('Choose Items', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('opens on what the task did with Apply off until a choice changes', async () => {
        serve(TRACKS);
        await openStagedItems('4');

        expect(root().querySelector('.cia-lead').textContent)
            .toBe('Each checked track is kept. Remove Audio in Other Languages runs again with your choice.');
        expect(box('French, Track 3, AAC').checked).toBe(false);
        expect(status()).toBe('Change a track to run Remove Audio in Other Languages again.');
        expect(applyButton().disabled).toBe(true);

        toggle('French, Track 3, AAC');
        expect(status()).toBe('');
        expect(applyButton().disabled).toBe(false);
    });

    it('says what Apply does with an item whose box the person changed, and the task\'s line once it is set back', async () => {
        serve(TRACKS);
        await openStagedItems('4');
        toggle('French, Track 3, AAC');
        expect(detail('French, Track 3, AAC')).toBe('Kept when you apply');
        expect(detail('German, Track 4, AAC')).toBe('Removed because its language is not in Audio Languages to Keep');

        toggle('French, Track 3, AAC');
        expect(detail('French, Track 3, AAC')).toBe('Removed because its language is not in Audio Languages to Keep');
    });

    it('says a part is joined or left out when you apply', async () => {
        serve(PARTS);
        await openStagedItems('5');
        toggle('Film pt3.mkv');
        toggle('Film pt2.mkv');

        expect(detail('Film pt3.mkv')).toBe('Joined when you apply');
        expect(detail('Film pt2.mkv')).toBe('Left out when you apply, so it stays in the folder');
        expect(detail('Film pt1.mkv')).toBe('0:10 long, and stays first because the joined file takes its place');
    });

    it('draws the line that asks for a change as a hint, and keeps the warning color for a choice Apply refuses', async () => {
        serve(TRACKS);
        await openStagedItems('4');
        expect(root().querySelector('.cia-status').classList.contains('cia-hint')).toBe(true);
        expect(root().querySelector('.cia-status').classList.contains('tla-problem')).toBe(false);

        toggle('French, Track 3, AAC');
        toggle('German, Track 4, AAC');
        expect(root().querySelector('.cia-status').classList.contains('tla-problem')).toBe(true);
        expect(root().querySelector('.cia-status').classList.contains('cia-hint')).toBe(false);
    });

    it('refuses to keep every track a removal took out, because that is the original', async () => {
        serve(TRACKS);
        await openStagedItems('4');
        toggle('French, Track 3, AAC');
        toggle('German, Track 4, AAC');

        expect(status()).toBe('Keeping every track leaves the original as it is, so reject the output instead.');
        expect(applyButton().disabled).toBe(true);
    });

    it('refuses to keep no track a task added, because that is the original', async () => {
        serve(ADDED);
        await openStagedItems('6');
        toggle('Stereo AAC from English, Audio 1, DTS');

        expect(status()).toBe('Keeping no new track leaves the original as it is, so reject the output instead.');
        expect(applyButton().disabled).toBe(true);

        toggle('Stereo AAC from French, Audio 2, AC-3');
        expect(status()).toBe('');
        expect(applyButton().disabled).toBe(false);
    });

    it('keeps every part of a join, because that is the whole join', async () => {
        serve(PARTS);
        await openStagedItems('5');
        toggle('Film pt3.mkv');

        expect(status()).toBe('');
        expect(applyButton().disabled).toBe(false);
    });

    it('opens Keep This with that item checked and focused', async () => {
        serve(TRACKS);
        await openStagedItems('4', null, 'stream:3', true);

        expect(box('German, Track 4, AAC').checked).toBe(true);
        expect(document.activeElement).toBe(box('German, Track 4, AAC'));
        expect(applyButton().disabled).toBe(false);
    });

    it('counts moving a left-out part as no change, because it is not in the join', async () => {
        serve(PARTS);
        await openStagedItems('5');
        root().querySelector('[aria-label="Move Film pt3.mkv up"]').click();

        expect(status()).toBe('Change a part to run Join Video Parts again.');
        expect(applyButton().disabled).toBe(true);
    });

    it('moves a part, never past the fixed first part, and sends the parts in the new order', async () => {
        const fetch = serve(PARTS);
        await openStagedItems('5');
        expect(root().querySelector('[aria-label="Move Film pt2.mkv up"]').disabled).toBe(true);
        expect(box('Film pt1.mkv').disabled).toBe(true);

        toggle('Film pt3.mkv');
        root().querySelector('[aria-label="Move Film pt3.mkv up"]').click();
        expect([...root().querySelectorAll('.cia-label')].map((label) => label.textContent))
            .toEqual(['Film pt1.mkv', 'Film pt3.mkv', 'Film pt2.mkv']);

        applyButton().click();
        await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));
        const [url, init] = fetch.mock.calls[1];
        expect(url).toBe('/ui/items/staged/5');
        expect(JSON.parse(init.body).items).toEqual([
            {id: 'part:1', kept: true}, {id: 'part:3', kept: true}, {id: 'part:2', kept: true},
        ]);
    });
    it('says beside Apply which stretches Trim at the Joins cut out once a change makes Apply run the join again', async () => {
        serve({...PARTS, trim_line: 'Trim at the Joins cut out 0:36 to 0:40, and the new output keeps that stretch.'});
        await openStagedItems('5');

        expect(status()).toBe('Change a part to run Join Video Parts again.');
        toggle('Film pt3.mkv');
        expect(applyButton().disabled).toBe(false);
        expect(status()).toBe('Trim at the Joins cut out 0:36 to 0:40, and the new output keeps that stretch.');
        expect(root().querySelector('.cia-status').classList.contains('tla-problem')).toBe(true);
        toggle('Film pt3.mkv');
        expect(status()).toBe('Change a part to run Join Video Parts again.');
    });

    it('says nothing of a trim on a join with none', async () => {
        serve({...PARTS, trim_line: ''});
        await openStagedItems('5');
        toggle('Film pt3.mkv');

        expect(status()).toBe('');
        expect(applyButton().disabled).toBe(false);
    });
});
