/**
 * Mirrors: web/assets/js/app/subtitle-step-spelling.js
 *
 * The Spelling step shows and changes the list of cues it shares with Edit: what is typed is in the list at
 * once, one visit to a text is one undo in both steps, Esc puts the text back, and nothing says that a
 * subtitle is checked.
 */
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {paintSpelling, readText, resetSpelling, textHtml} from 'app/subtitle-step-spelling';
import {paintEdit, resetEdit} from 'app/subtitle-step-edit';
import {applySources, beginStep, cuesOf, focusKey, leaveStepAsking, listOf, setFocus, switchStep} from 'app/subtitle-step-table';
import {installActionDelegation} from 'app/actions';
import {resetEscapeLayersForTests} from 'app/escape-layers';

installActionDelegation();

const KEY = 'external:12:/tv/Show/S01E01.en.srt';
const FILE = [
    {key: 'a', start: 1000, end: 2000, text: '- Is that you, lllyana?\n- No.'},
    {key: 'b', start: 3000, end: 4000, text: '<i>Go to bod.</i>'},
    {key: 'c', start: 4_868_300, end: 4_870_000, text: 'He paid GO crowns.'},
];
const IMAGES = [
    [1000, 2000, 500, 120, [[0, 50, 5, 480, 40], [66, 116, 5, 120, 106]]],
    [3000, 4000, 300, 50, [[0, 50, 5, 290, 40]]],
    [4_868_300, 4_870_000, 400, 60, []],
];

/** @param {{cues?: object[], images?: object[], step?: string}} [how] */
function draw({cues = FILE, images = IMAGES, step = 'spelling'} = {}) {
    const history = step === 'spelling' ? 'spelling' : 'edit';
    document.body.innerHTML = `<div id="subtitle-manager"><button data-action="subtitles.apply" disabled>Save</button><div data-step-action="${step}">
        <button data-action="subtitles.${history}-undo" disabled></button><button data-action="subtitles.${history}-redo" disabled></button>
        <script type="application/json" data-edit-cues data-format="srt" data-key="${KEY}">${JSON.stringify(cues).replace(/</g, '\\u003c')}</script>
        ${step === 'spelling' ? `<script type="application/json" data-spelling-images data-video-id="12" data-track="1" data-letter="40">${JSON.stringify(images)}</script><div data-spelling-note></div><div data-spelling-list></div>` : '<div data-edit-table></div><div data-edit-warnings></div>'}
    </div></div>`;
    const root = document.getElementById('subtitle-manager');
    (step === 'spelling' ? paintSpelling : paintEdit)(root);
    return root;
}

const texts = () => [...document.querySelectorAll('.sm-pair-text')];
const button = (action) => document.querySelector(`[data-action="subtitles.${action}"]`);
const settle = () => new Promise((resolve) => setTimeout(resolve, 5));

/** Types as a person does: the text gets the focus, and the browser changes it and says so. */
function type(box, html) {
    box.focus();
    box.innerHTML = html;
    box.dispatchEvent(new Event('input', {bubbles: true}));
}

beforeEach(() => {
    // The test's page measures no text, so every line is as wide as its image.
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(null);
    const png = {png: 'AAAA', own: false, width: 10, height: 10};
    vi.stubGlobal('fetch', vi.fn(async (url) => {
        const numbers = new URL(String(url), 'http://x').searchParams.get('cues').split(',');
        return new Response(JSON.stringify({ok: true, data: {images: Object.fromEntries(numbers.map((number) => [number, {...png, own: number === '2'}]))}}), {status: 200, headers: {'Content-Type': 'application/json'}});
    }));
    beginStep('spelling', [KEY]);
    setFocus(KEY);
});

afterEach(() => {
    resetEscapeLayersForTests();
    document.body.replaceChildren();
    resetSpelling();
    resetEdit();
    beginStep('', []);
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('the page', () => {
    it('shows every cue in the order of the subtitle, each line of its image over its line of text', async () => {
        const root = draw();
        await settle();
        const rows = [...root.querySelectorAll('[data-pair]')];
        expect(rows.map((row) => row.querySelector('.sm-pair-n').textContent)).toEqual(['1', '2', '3']);
        expect(rows.map((row) => row.querySelector('.sm-pair-t').textContent)).toEqual(['0:01.0', '0:03.0', '1:21:08.3']);
        const inks = [...rows[0].querySelectorAll('.sm-pair-inks .sm-pair-ink')];
        expect(inks).toHaveLength(2);
        // The letters of the second line stand one line of the page below those of the first.
        const foot = (ink, top, base) => parseFloat(ink.style.top) + (base - top + 1) * (16 * 0.698 / 40);
        expect(foot(inks[1], 66, 106) - foot(inks[0], 0, 40)).toBeCloseTo(43, 1);
        expect(inks[0].style.maskImage).toContain('data:image/png;base64,AAAA');
        expect(rows[1].querySelector('i').textContent).toBe('Go to bod.');
        // The image of two speakers keeps its colors and is shown whole.
        expect(rows[2].querySelector('.sm-pair-own').style.backgroundImage).toContain('AAAA');
        expect(rows[2].querySelectorAll('.sm-pair-inks .sm-pair-ink')).toHaveLength(0);
    });

    it('turns the spell checker of the browser off and never says that a subtitle is checked', () => {
        const root = draw();
        expect(texts().every((box) => box.getAttribute('spellcheck') === 'false')).toBe(true);
        expect(root.textContent).not.toMatch(/checked|correct/i);
        expect(root.querySelector('.fa-check, .fa-circle-check')).toBeNull();
    });

    it('shows the text alone when there is no image', () => {
        draw({images: []});
        expect(texts()).toHaveLength(3);
        expect(document.querySelectorAll('.sm-pair.is-plain')).toHaveLength(3);
        expect(fetch).not.toHaveBeenCalled();
    });

    it('has only the rows near the screen for a film', () => {
        const cues = Array.from({length: 1500}, (_, index) => ({key: `k${index}`, start: index * 3000, end: index * 3000 + 2000, text: `Cue ${index}`}));
        draw({cues, images: cues.map(({start, end}) => [start, end, 300, 50, [[0, 50, 5, 290, 40]]])});
        expect(document.querySelectorAll('[data-pair]').length).toBeLessThan(80);
        expect(document.querySelector('[data-pair="1499"]')).not.toBeNull();
    });

    it('says when images do not come, and asks again', async () => {
        fetch.mockResolvedValueOnce(new Response('{"ok":false,"error":{"code":"server_error"}}', {status: 500, headers: {'Content-Type': 'application/json'}}));
        const root = draw();
        await settle();
        expect(root.querySelector('[data-spelling-note]').textContent).toContain('Some images could not be loaded.');
        fetch.mockResolvedValueOnce(new Response('{"ok":false,"error":{"code":"server_error"}}', {status: 500, headers: {'Content-Type': 'application/json'}}));
        button('spelling-images').click();
        await settle();
        expect(root.querySelector('[data-spelling-note]').textContent).toContain('Some images could not be loaded.');
        button('spelling-images').disabled = false;
        button('spelling-images').click();
        await settle();
        expect(root.querySelector('[data-spelling-note]').textContent).toBe('');
        expect(root.querySelectorAll('.sm-pair-ink.is-inked').length).toBeGreaterThan(0);
    });
});

describe('typing', () => {
    it('is in the list at once, keeps italics and line breaks, and readies Save', () => {
        const root = draw();
        type(texts()[1], '<i>Go to bed.</i>\nNow.');
        expect(listOf(KEY)[1].text).toBe('<i>Go to bed.</i>\nNow.');
        expect(root.querySelector('[data-action="subtitles.apply"]').disabled).toBe(false);
        expect(applySources()[0].cues.map((cue) => cue.text)).toContain('<i>Go to bed.</i>\nNow.');
    });

    it('shows an italic tag a person typed as italics once they have left the text', async () => {
        draw();
        type(texts()[2], '&lt;i&gt;He paid.&lt;/i&gt;');
        expect(texts()[2].textContent).toBe('<i>He paid.</i>');
        document.activeElement.blur();
        await settle();
        expect(texts()[2].querySelector('i').textContent).toBe('He paid.');
        expect(listOf(KEY)[2].text).toBe('<i>He paid.</i>');
    });

    it('is one undo for one visit to a text, and Undo goes to its cue', async () => {
        const root = draw();
        type(texts()[1], '<i>Go to b.</i>');
        type(texts()[1], '<i>Go to bed.</i>');
        type(texts()[2], 'He paid 60 crowns.');
        await settle();
        button('spelling-undo').click();
        expect(listOf(KEY).map((cue) => cue.text)).toEqual([FILE[0].text, '<i>Go to bed.</i>', FILE[2].text]);
        button('spelling-undo').click();
        expect(cuesOf(KEY)).toBeNull();
        expect(texts()[1].textContent).toBe('Go to bod.');
        expect(root.querySelector('.sm-pair.is-current').dataset.pair).toBe('1');
        expect(button('spelling-undo').disabled).toBe(true);
        button('spelling-redo').click();
        expect(listOf(KEY)[1].text).toBe('<i>Go to bed.</i>');
    });

    it('is put back by Esc, which leaves nothing to undo and does not close the dialog', async () => {
        const root = draw();
        type(texts()[1], 'Gone');
        const closed = vi.fn();
        root.addEventListener('keydown', closed);
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        await settle();
        expect(readText(texts()[1])).toBe(FILE[1].text);
        expect(cuesOf(KEY)).toBeNull();
        expect(button('spelling-undo').disabled).toBe(true);
        expect(document.activeElement).toBe(root);
    });

    it('is kept by Ctrl+Enter, which leaves the text', async () => {
        const root = draw();
        type(texts()[1], 'Kept');
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', ctrlKey: true, bubbles: true, cancelable: true}));
        await settle();
        expect(listOf(KEY)[1].text).toBe('Kept');
        expect(document.activeElement).toBe(root);
    });
});

describe('the list Edit and Spelling share', () => {
    it('goes along with unsaved changes, and each step undoes what the other did', async () => {
        draw();
        type(texts()[2], 'He paid 60 crowns.');
        switchStep('edit');
        const edit = draw({step: 'edit'});
        const box = edit.querySelector('[data-edit-row="2"] textarea');
        expect(box.value).toBe('He paid 60 crowns.');
        box.focus();
        box.value = 'He paid sixty crowns.';
        box.dispatchEvent(new Event('input', {bubbles: true}));
        switchStep('spelling');
        draw();
        expect(texts()[2].textContent).toBe('He paid sixty crowns.');
        button('spelling-undo').click();
        expect(texts()[2].textContent).toBe('He paid 60 crowns.');
        switchStep('edit');
        draw({step: 'edit'});
        button('edit-undo').click();
        expect(cuesOf(KEY)).toBeNull();
        button('edit-redo').click();
        expect(listOf(KEY)[2].text).toBe('He paid 60 crowns.');
    });

    it('opens the other step at the cue the person was in', () => {
        const root = draw();
        texts()[2].focus();
        switchStep('edit', {key: KEY, index: Number(root.querySelector('.is-current').dataset.pair)});
        const edit = draw({step: 'edit'});
        expect(document.activeElement.closest('[data-edit-row]')).toBe(edit.querySelector('[data-edit-row="2"]'));
    });

    it('keeps its history while the dialog is open, also when a step is left and opened again', async () => {
        draw();
        type(texts()[1], 'Changed');
        await settle();
        document.activeElement.blur();
        await settle();
        button('spelling-undo').click();
        await leaveStepAsking(() => beginStep('', []));
        beginStep('edit', [KEY]);
        setFocus(KEY);
        draw({step: 'edit'});
        expect(focusKey()).toBe(KEY);
        button('edit-redo').click();
        expect(listOf(KEY)[1].text).toBe('Changed');
    });
});

describe('the text of a cue', () => {
    it.each(['Plain', '<i>All of it</i>', 'One <i>word</i> & more\n<i>two\nlines</i>', '{\\an8}<b>Bold</b> a < b', '<i>never closed'])('comes back as it was: %s', (text) => {
        const box = document.createElement('div');
        box.innerHTML = textHtml(text);
        expect(readText(box)).toBe(text);
    });

    it('is read from the line breaks a browser puts in', () => {
        const box = document.createElement('div');
        box.innerHTML = 'One<br>two<br>';
        expect(readText(box)).toBe('One\ntwo');
    });
});
