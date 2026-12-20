/**
 * The Edit step of an ASS or SSA subtitle hands the video the file's own text with the person's edits,
 * so the styles, the positions, and the tags show as they will once the edits are saved.
 */
import {afterEach, describe, expect, it, vi} from 'vitest';

const FILE = '[V4+ Styles]\nStyle: Sign,Impact\n\n[Fonts]\nfontname: a.ttf\nABC\n\n[Events]\n'
    + 'Dialogue: 0,0:00:05.00,0:00:06.00,Sign,,0,0,0,,{\\pos(1,2)}Shop\n'
    + 'Comment: 0,0:00:01.00,0:00:02.00,Sign,,0,0,0,,note\n'
    + 'Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello\n';

let file = FILE;
/** @type {Array<{text: string, drawn: string} | null>} */
let shown = [];
/** @type {Array<Array<{kind: string, text: string}>>} */
let words = [];
vi.mock('app/subtitle-step-player', () => ({
    stepPlayer: () => null,
    useSubtitles: (_, subtitles) => words.push(subtitles),
    useEditedAss: (_, write, fallback) => {
        shown.push(write(file));
        words.push(fallback());
    },
}));

const {paintEdit, resetEdit} = await import('app/subtitle-step-edit');
const {beginStep, setFocus} = await import('app/subtitle-step-table');
const {installActionDelegation} = await import('app/actions');

installActionDelegation();

afterEach(() => {
    document.body.replaceChildren();
    resetEdit();
    beginStep('', []);
    file = FILE;
    shown = [];
    words = [];
});

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

function panel(format = 'ass') {
    const root = document.createElement('div');
    root.id = 'subtitle-manager';
    root.innerHTML = `<div data-step-action="edit"><div data-step-layout><script type="application/json" data-edit-cues data-key="external:1" data-format="${format}"></script><div data-edit-table></div></div></div>`;
    root.querySelector('[data-edit-cues]').textContent = JSON.stringify([
        {key: 'a', start: 5000, end: 6000, text: '{\\pos(1,2)}Shop'},
        {key: 'b', start: 1000, end: 2000, text: 'note'},
        {key: 'c', start: 1000, end: 2000, text: 'Hello'},
    ]);
    document.body.append(root);
    beginStep('edit', ['external:1']);
    setFocus('external:1');
    paintEdit(root);
    return root;
}

async function type(root, row, text) {
    const box = root.querySelector(`[data-edit-row="${row}"] [data-edit-field="text"]`);
    box.value = text;
    box.dispatchEvent(new Event('change', {bubbles: true}));
    await tick();
}

describe('an unsaved ASS edit on the video', () => {
    it('is the file as a save writes it, drawn without the fonts the renderer holds', async () => {
        const root = panel();
        expect(shown.at(-1).text).toBe(FILE);

        expect([...root.querySelectorAll('[data-edit-field="text"]')].map((box) => box.value)).toEqual(['note', 'Hello', '{\\pos(1,2)}Shop']);
        await type(root, 2, '{\\pos(1,2)}Closed');

        expect(shown.at(-1).text).toBe(FILE.replace('Shop', 'Closed'));
        expect(shown.at(-1).drawn).toBe(FILE.replace('Shop', 'Closed').replace('\n[Fonts]\nfontname: a.ttf\nABC\n', ''));
    });

    it('is put together once for a file that holds no font', async () => {
        file = FILE.replace('[Fonts]\nfontname: a.ttf\nABC\n\n', '');
        const root = panel();
        const join = vi.spyOn(Array.prototype, 'join');
        await type(root, 2, '{\\pos(1,2)}Closed');
        const joined = join.mock.results.filter(({value}) => String(value).includes('[Events]')).length;
        join.mockRestore();

        expect(shown.at(-1).drawn).toBe(shown.at(-1).text);
        expect(shown.at(-1).text).toContain('Closed');
        expect(joined).toBe(1);
    });

    it('is the words alone where the file no longer holds the cues of the table', () => {
        file = FILE.replace('Shop', 'Bakery');
        panel('ssa');

        expect(shown.at(-1)).toBeNull();
        expect(words.at(-1)).toEqual([{kind: 'text', cues: expect.arrayContaining([expect.objectContaining({text: 'Shop'})])}]);
    });

    it('leaves an SRT subtitle as it was shown before', () => {
        panel('srt');

        expect(shown).toEqual([]);
        expect(words.at(-1)[0].kind).toBe('text');
    });
});
