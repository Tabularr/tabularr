/**
 * Step 2's work around its diff: the shared view painted under the step's scope, Keep and
 * Remove, the results the left column remembers, and the queue that previews the others.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {postJson} from 'app/csrf';
import {clearResults, cueDirection, NOTHING_TO_APPLY, paintStep, resetDiff, shownStepBoxes, STEP_DIFF_SCOPE} from 'app/subtitle-diff';
import {diffState} from 'app/diff-view';
import {beginStep, endStep, focusKey, setFocus, STEP_RENDER_EVENT, stepOptions, stepRequest} from 'app/subtitle-step-table';
import {toast} from 'app/toast';

vi.mock('app/subtitle-step-player', () => ({showVideo: vi.fn()}));
vi.mock('app/csrf', () => ({postJson: vi.fn()}));
vi.mock('app/toast', () => ({toast: {success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn()}}));

/**
 * One row of the diff: `same` rows carry their run.
 *
 * @param {number} pos
 * @param {string} kind
 * @param {number} run
 */
function row(pos, kind, run = 0) {
    const choice = kind === 'removed' ? '<div class="diff-view__note"><button class="btn" data-action="subtitles.step-line" data-identity="id-' + pos + '" data-choice="keep">Keep</button></div>' : '';
    return `<div class="diff-view__row" data-pos="${pos}" data-kind="${kind}" data-kinds="${kind === 'same' ? '' : kind}"${run > 0 ? ` data-run="${run}"` : ''} data-start="${pos * 1000}">`
        + `<div class="diff-view__cell"><div class="cue-diff__cue"><span class="cue-diff__n">${pos + 1}</span><span class="cue-diff__x">Cue ${pos + 1}</span></div></div><div class="diff-view__cell"></div>${choice}</div>`;
}

/** @param {number} run */
function fold(run) {
    return `<div class="diff-view__fold" data-fold="${run}" hidden>`
        + `<button class="diff-view__fold-btn" data-action="diff-view.reveal" data-fold="${run}" data-edge="first"><i class="fa-solid fa-chevron-up"></i></button>`
        + '<span data-fold-count></span>'
        + `<button class="diff-view__fold-btn" data-action="diff-view.reveal" data-fold="${run}" data-edge="last"><i class="fa-solid fa-chevron-down"></i></button></div>`;
}

/**
 * A drawn step 2: two subtitles on the left, the first previewed, and a diff whose cues 1
 * and 6 are removed, with four unchanged cues between them and two after.
 *
 * @param {{previewed?: boolean}} [options]
 */
function drawStep({previewed = true} = {}) {
    document.body.innerHTML = `<div id="subtitle-manager">
        <input type="checkbox" data-step-master>
        <label><input type="checkbox" data-diff-view="onlyChanged" data-action-change="subtitles.diff-view"></label>
        <div data-step-hidden hidden><span data-hidden-text></span><button data-action="subtitles.step-show-all">Show All</button></div>
        <div class="sm-sg" data-group="a"><div data-step-source="a" class="is-focused"${previewed ? ' data-step-changed="1" data-step-fingerprint=\'{"size":41,"mtime":7}\'' : ''}>
            <span data-step-result>${previewed ? '<span class="badge badge--sm">2 removed</span>' : ''}</span></div></div>
        <div class="sm-sg" data-group="b"><div data-step-source="b" data-step-changed="0"><span data-step-result><span class="badge badge--sm">No change</span></span></div></div>
        <div data-step-focus="a"></div>
        <label><input type="checkbox" data-diff-view="changesOnly" data-diff-scope="subtitle-step" data-action-change="diff-view.view" checked></label>
        <label><input type="checkbox" data-diff-view="surrounding" data-diff-scope="subtitle-step" data-action-change="diff-view.view"></label>
        <button data-action="diff-view.kind" data-diff-scope="subtitle-step" data-kind="removed"></button>
        <button data-action="diff-view.kind" data-diff-scope="subtitle-step" data-kind="same"></button>
        <div class="sm-diff-scroll"><div class="diff-view" data-diff data-diff-scope="subtitle-step" data-diff-key="a">
            ${row(0, 'removed')}${row(1, 'same', 1)}${row(2, 'same', 1)}${row(3, 'same', 1)}${row(4, 'same', 1)}${fold(1)}
            ${row(5, 'removed')}${row(6, 'same', 2)}${row(7, 'same', 2)}${fold(2)}
        </div></div></div>`;
    const root = /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
    paintStep(root);
    return root;
}

/** @param {HTMLElement} root @returns {number[]} the positions of the rows that show */
const shown = (root) => Array.from(root.querySelectorAll('.diff-view__row')).filter((node) => !(/** @type {HTMLElement} */ (node)).hidden)
    .map((node) => Number(/** @type {HTMLElement} */ (node).dataset.pos));

/** @param {HTMLElement} root @param {number} run */
const foldOf = (root, run) => /** @type {HTMLElement} */ (root.querySelector(`.diff-view__fold[data-fold="${run}"]`));

describe('the diff of a step 2 preview', () => {
    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        beginStep('clean', ['a', 'b']);
        resetDiff();
    });

    afterEach(() => {
        endStep();
        document.body.innerHTML = '';
        vi.clearAllMocks();
    });

    it('shows the changed cues and folds the unchanged ones between them', () => {
        const root = drawStep();

        expect(shown(root)).toEqual([0, 5]);
        const between = foldOf(root, 1);
        expect(between.hidden).toBe(false);
        expect(between.querySelector('[data-fold-count]')?.textContent).toBe('4 unchanged cues');
        expect(between.querySelector('[data-edge="first"]')?.getAttribute('aria-label')).toBe('Show line 2');
        expect(between.querySelector('[data-edge="last"]')?.getAttribute('aria-label')).toBe('Show line 5');
        expect(between.querySelector('[data-edge="first"] i.fa-chevron-up')).not.toBeNull();
        const after = foldOf(root, 2);
        expect(/** @type {HTMLElement} */ (after.querySelector('[data-edge="last"]')).hidden).toBe(true, 'The last run ends the file, so it reveals from the top only.');
    });

    it('says how many unchanged subtitles Only with changes hides, and Show All turns it off', () => {
        const root = drawStep();
        root.querySelectorAll('[data-step-source]').forEach((node) => node.insertAdjacentHTML('afterbegin', `<input type="checkbox" data-step-include value="${node.getAttribute('data-step-source')}"${node.getAttribute('data-step-source') === 'b' ? ' checked' : ''}>`));
        const line = /** @type {HTMLElement} */ (root.querySelector('[data-step-hidden]'));
        const only = /** @type {HTMLInputElement} */ (root.querySelector('[data-diff-view="onlyChanged"]'));
        const master = /** @type {HTMLInputElement} */ (root.querySelector('[data-step-master]'));
        paintStep(root);
        expect(line.hidden).toBe(true);
        expect(master.indeterminate).toBe(true);

        only.checked = true;
        only.dispatchEvent(new Event('change', {bubbles: true}));
        expect(line.hidden).toBe(false);
        expect(line.querySelector('[data-hidden-text]')?.textContent).toBe('1 unchanged subtitle is hidden: Only with changes is on.');
        expect([master.checked, master.indeterminate]).toEqual([false, false], 'The box over the list covers what shows.');
        expect(shownStepBoxes(root).map((box) => box.value)).toEqual(['a']);

        /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.step-show-all"]')).click();
        expect(line.hidden).toBe(true);
        expect(only.checked).toBe(false);
        expect(/** @type {HTMLElement} */ (root.querySelector('[data-step-source="b"]')).hidden).toBe(false);
        expect(/** @type {HTMLInputElement} */ (root.querySelector('[data-step-include][value="b"]')).checked).toBe(true, 'A hidden subtitle keeps its check mark.');
    });

    it('reveals one more line at a time from either side of a fold', () => {
        const root = drawStep();

        /** @type {HTMLElement} */ (foldOf(root, 1).querySelector('[data-edge="first"]')).click();
        /** @type {HTMLElement} */ (foldOf(root, 1).querySelector('[data-edge="last"]')).click();

        expect(shown(root)).toEqual([0, 1, 4, 5]);
        expect(foldOf(root, 1).querySelector('[data-fold-count]')?.textContent).toBe('2 unchanged cues');
        expect(foldOf(root, 1).previousElementSibling?.getAttribute('data-pos')).toBe('1', 'The fold sits where its hidden cues are.');
    });

    it('keeps the reveals of a subtitle across a redraw', () => {
        let root = drawStep();
        /** @type {HTMLElement} */ (foldOf(root, 1).querySelector('[data-edge="first"]')).click();

        root = drawStep();

        expect(shown(root)).toEqual([0, 1, 5]);
    });

    it('shows the cue beside each change with Surrounding cues, and every cue with Unchanged', () => {
        const root = drawStep();

        /** @type {HTMLInputElement} */ (root.querySelector('[data-diff-view="surrounding"]')).click();
        expect(shown(root)).toEqual([0, 1, 4, 5, 6]);

        /** @type {HTMLElement} */ (root.querySelector('button[data-kind="same"]')).click();
        expect(shown(root)).toHaveLength(8);
        expect(foldOf(root, 1).hidden).toBe(true);
        expect(/** @type {HTMLInputElement} */ (root.querySelector('[data-diff-view="changesOnly"]')).checked).toBe(false);
        expect(diffState(STEP_DIFF_SCOPE).changesOnly).toBe(false);
    });

    it('hides the cues of a kind that is turned off', () => {
        const root = drawStep();

        /** @type {HTMLElement} */ (root.querySelector('button[data-kind="removed"]')).click();

        expect(shown(root)).toEqual([]);
        expect(root.querySelector('button[data-kind="removed"]')?.getAttribute('aria-pressed')).toBe('false');
    });

    it('keeps a Fix group visible while one of its kinds is still on', () => {
        const root = drawStep();
        const first = /** @type {HTMLElement} */ (root.querySelector('.diff-view__row'));
        first.dataset.kinds = 'removed wrapped';
        const wrapped = document.createElement('button');
        wrapped.className = 'chip diff-kind--accent';
        wrapped.dataset.action = 'diff-view.kind';
        wrapped.dataset.diffScope = 'subtitle-step';
        wrapped.dataset.kind = 'wrapped';
        wrapped.setAttribute('aria-pressed', 'true');
        root.querySelector('button[data-kind="removed"]')?.after(wrapped);

        expect(wrapped.getAttribute('aria-pressed')).toBe('true');

        /** @type {HTMLElement} */ (root.querySelector('button[data-kind="removed"]')).click();
        expect(shown(root)).toEqual([0]);
        expect(wrapped.getAttribute('aria-pressed')).toBe('true');
        /** @type {HTMLElement} */ (root.querySelector('button[data-kind="wrapped"]')).click();
        expect(shown(root)).toEqual([]);
        expect(wrapped.getAttribute('aria-pressed')).toBe('false');
    });

    it('learns the focus and the fingerprint the preview read', () => {
        drawStep();

        expect(focusKey()).toBe('a');
        expect(stepRequest().sources[0]).toEqual({key: 'a', fingerprint: {size: 41, mtime: 7}});
    });

    it('keeps the result of a subtitle previewed earlier on its row', () => {
        drawStep();
        const root = drawStep({previewed: false});

        const row = /** @type {HTMLElement} */ (root.querySelector('[data-step-source="a"]'));
        expect(row.querySelector('[data-step-result]')?.textContent).toBe('2 removed');
        expect(row.dataset.stepChanged).toBe('1');
    });

    it('turns Apply off while every included subtitle is known to have nothing to change', () => {
        const root = drawStep();
        root.insertAdjacentHTML('beforeend', '<button data-action="subtitles.apply" data-apply-count="2">Clean 2 files</button>'
            + '<input type="checkbox" data-step-include checked>');
        // Each row carries its include box, as the step's left column draws it.
        root.querySelectorAll('[data-step-source]').forEach((node) => node.insertAdjacentHTML('afterbegin', '<input type="checkbox" data-step-include checked>'));
        const apply = /** @type {HTMLButtonElement} */ (root.querySelector('[data-action="subtitles.apply"]'));

        paintStep(root);
        expect(apply.disabled).toBe(false);

        /** @type {HTMLInputElement} */ (root.querySelector('[data-step-source="a"] [data-step-include]')).checked = false;
        paintStep(root);
        expect(apply.disabled).toBe(true);
        expect(apply.dataset.tooltip).toBe(NOTHING_TO_APPLY);

        // An option change forgets every result, so subtitle b is not known again until previewed.
        clearResults();
        /** @type {HTMLElement} */ (root.querySelector('[data-step-source="b"]')).removeAttribute('data-step-changed');
        paintStep(root);
        expect(apply.disabled).toBe(false, 'A subtitle not previewed yet may still change.');
        expect(apply.dataset.tooltip).toBeUndefined();
    });

    it('keeps Apply off when the server counts nothing to apply', () => {
        const root = drawStep();
        root.insertAdjacentHTML('beforeend', '<button data-action="subtitles.apply" data-apply-count="0" disabled>Clean</button>');
        root.querySelectorAll('[data-step-source]').forEach((node) => node.insertAdjacentHTML('afterbegin', '<input type="checkbox" data-step-include checked>'));

        paintStep(root);
        expect(/** @type {HTMLButtonElement} */ (root.querySelector('[data-action="subtitles.apply"]')).disabled).toBe(true);
    });

    it('hides the rows known to have nothing to change while Only with changes is on', () => {
        const root = drawStep();

        /** @type {HTMLInputElement} */ (root.querySelector('[data-diff-view="onlyChanged"]')).click();

        expect(/** @type {HTMLElement} */ (root.querySelector('[data-step-source="b"]')).hidden).toBe(true);
        expect(/** @type {HTMLElement} */ (root.querySelector('[data-group="b"]')).hidden).toBe(true);
        expect(/** @type {HTMLElement} */ (root.querySelector('[data-step-source="a"]')).hidden).toBe(false);
        /** @type {HTMLElement} */ (root.querySelector('[data-step-source="a"]')).dataset.stepChanged = '0';
        paintStep(root);
        expect(/** @type {HTMLElement} */ (root.querySelector('[data-step-source="a"]')).hidden).toBe(true);
        expect(/** @type {HTMLElement} */ (root.querySelector('[data-group="a"]')).hidden).toBe(true);
        /** @type {HTMLInputElement} */ (root.querySelector('[data-diff-view="onlyChanged"]')).click();
        expect(/** @type {HTMLElement} */ (root.querySelector('[data-group="a"]')).hidden).toBe(false);
    });

    it('analyzes the other included Clean Subtitles and filters clean results', async () => {
        vi.mocked(postJson).mockResolvedValue(/** @type {Response} */ ({ok: true, text: async () =>
            '<div data-step-source="b" data-step-changed="0"><span data-step-result><span>No change</span></span></div>'}));
        document.body.innerHTML = `<div id="subtitle-manager">
            <input type="checkbox" data-diff-view="onlyChanged" data-action-change="subtitles.diff-view">
            <div data-step-source="a" data-step-changed="1"><input type="checkbox" data-step-include checked><span data-step-result>1 removed</span></div>
            <div data-step-source="b"><input type="checkbox" data-step-include checked><span data-step-result></span></div>
            <div data-step-focus="a"></div>
            <span data-step-analysis-status></span><button data-action="subtitles.step-analyze-all">Reanalyze all</button>
        </div>`;
        const root = /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
        paintStep(root);
        await vi.waitFor(() => expect(root.querySelector('[data-step-source="b"]')?.getAttribute('data-step-changed')).toBe('0'));
        expect(vi.mocked(postJson)).toHaveBeenCalledTimes(1);
        expect(vi.mocked(postJson).mock.calls[0][1]).toMatchObject({sources: [{key: 'b'}], focus: 'b'});
        expect(root.querySelector('[data-step-analysis-status]')?.textContent).toBe('Analyzed all 2 subtitles.');
        /** @type {HTMLInputElement} */ (root.querySelector('[data-diff-view="onlyChanged"]')).click();
        expect(/** @type {HTMLElement} */ (root.querySelector('[data-step-source="b"]')).hidden).toBe(true);

        clearResults();
        // An option change forgets every result, so subtitle b is not known again until previewed.
        clearResults();
        /** @type {HTMLElement} */ (root.querySelector('[data-step-source="b"]')).removeAttribute('data-step-changed');
        paintStep(root);
        expect(vi.mocked(postJson)).toHaveBeenCalledTimes(1);
        expect(root.querySelector('[data-step-analysis-status]')?.textContent).toContain('Reanalyze All');
        /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.step-analyze-all"]')).click();
        paintStep(root);
        await vi.waitFor(() => expect(vi.mocked(postJson)).toHaveBeenCalledTimes(2));
    });

    it('analyzes Fix subtitles and remembers a preview refusal', async () => {
        beginStep('fix', ['a', 'b']);
        resetDiff();
        vi.mocked(postJson).mockResolvedValue(/** @type {Response} */ ({ok: true, text: async () =>
            '<div data-step-source="b" data-step-changed="0"><span data-step-result>Cannot fix</span></div>'
            + '<div data-fix-refusal-key="b" data-fix-refusal="The fix is refused."></div>'}));
        document.body.innerHTML = `<div id="subtitle-manager">
            <input type="checkbox" data-diff-view="onlyChanged" data-action-change="subtitles.diff-view">
            <div class="sm-sg" data-group="a"><div data-step-source="a" data-step-changed="1"><input type="checkbox" data-step-include checked><span data-step-result>1 change</span></div></div>
            <div class="sm-sg" data-group="b"><div data-step-source="b"><input type="checkbox" data-step-include checked><span data-step-result></span></div></div>
            <div data-step-focus="a"></div>
            <span data-step-analysis-status></span><button data-action="subtitles.step-analyze-all">Reanalyze all</button>
        </div>`;
        const root = /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
        paintStep(root);
        await vi.waitFor(() => expect(root.querySelector('[data-step-source="b"]')?.getAttribute('data-step-changed')).toBe('0'));
        expect(vi.mocked(postJson).mock.calls[0][0]).toBe('/partials/subtitles/step/fix');
        expect(stepRequest().preview_refused).toEqual({b: 'The fix is refused.'});
        /** @type {HTMLInputElement} */ (root.querySelector('[data-diff-view="onlyChanged"]')).click();
        expect(/** @type {HTMLElement} */ (root.querySelector('[data-group="b"]')).hidden).toBe(true);
        /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.step-analyze-all"]')).click();
        expect(stepRequest().preview_refused).toEqual({});
        /** @type {HTMLElement} */ (root.querySelector('[data-step-source="b"]')).removeAttribute('data-step-changed');
        paintStep(root);
        await vi.waitFor(() => expect(vi.mocked(postJson)).toHaveBeenCalledTimes(2));
    });

    /**
     * The cards of the list as `partials/subtitle-step.php` draws them: a checkbox, the button
     * of the name, and the line of result chips beside it.
     *
     * @param {{excludedB?: boolean}} [options]
     */
    function drawCards({excludedB = false} = {}) {
        const card = (/** @type {string} */ key, /** @type {boolean} */ included) => `<div class="sm-si is-pickable${included ? '' : ' is-excluded'}"
                data-action="subtitles.step-pick-row" data-step-source="${key}">
            <label class="checkbox-hit-area"><input type="checkbox" data-step-include value="${key}"${included ? ' checked' : ''}><span class="checkbox-hit-area__ring"></span></label>
            <button type="button" class="sm-si-pick" data-action="subtitles.step-focus" data-key="${key}"${included ? '' : ' disabled'}><span class="sm-si-label"><span class="sm-si-name">${key}.en.srt</span></span></button>
            <span class="sm-si-result" data-step-result><span class="badge badge--sm">1 removed</span><span class="badge badge--sm">134 corrected</span></span>
        </div>`;
        document.body.innerHTML = `<div id="subtitle-manager"><div class="sm-sg">${card('a', true)}${card('b', !excludedB)}</div></div>`;
        setFocus('a');
        return /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
    }

    it('opens a subtitle from a click anywhere on its card but its checkbox', () => {
        const listener = vi.fn();
        document.addEventListener(STEP_RENDER_EVENT, listener);
        const root = drawCards();
        const b = /** @type {HTMLElement} */ (root.querySelector('[data-step-source="b"]'));

        /** @type {HTMLElement} */ (b.querySelector('.badge')).click();
        expect(focusKey()).toBe('b', 'A result chip opens its subtitle, as its name does.');
        expect(listener).toHaveBeenCalledTimes(1);

        setFocus('a');
        b.click();
        expect(focusKey()).toBe('b', 'So does the card around them.');

        setFocus('a');
        const box = /** @type {HTMLInputElement} */ (b.querySelector('input[data-step-include]'));
        box.click();
        expect(box.checked).toBe(false, 'The checkbox still works on its own.');
        expect(focusKey()).toBe('a', 'A click on the checkbox opens nothing.');
        /** @type {HTMLElement} */ (b.querySelector('.checkbox-hit-area__ring')).click();
        expect(focusKey()).toBe('a');

        /** @type {HTMLElement} */ (b.querySelector('.sm-si-name')).click();
        expect(focusKey()).toBe('b', 'The name opens it as before.');
        document.removeEventListener(STEP_RENDER_EVENT, listener);
    });

    it('opens nothing from a card whose subtitle is left out', () => {
        const root = drawCards({excludedB: true});
        const b = /** @type {HTMLElement} */ (root.querySelector('[data-step-source="b"]'));

        /** @type {HTMLElement} */ (b.querySelector('.badge')).click();
        b.click();
        /** @type {HTMLElement} */ (b.querySelector('.sm-si-name')).click();

        expect(focusKey()).toBe('a');
    });

    it('records a Keep on the focused subtitle and asks for step 2 again', () => {
        const listener = vi.fn();
        document.addEventListener(STEP_RENDER_EVENT, listener);
        const root = drawStep();

        /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.step-line"]')).click();

        expect(listener).toHaveBeenCalledTimes(1);
        expect(stepRequest().sources[0].line_overrides).toEqual({'id-0': 'keep'});
        document.removeEventListener(STEP_RENDER_EVENT, listener);
    });

    it('saves Always Keep to Settings, Subtitles, says where, and asks for step 2 again with the step\'s options as they were', async () => {
        const listener = vi.fn();
        document.addEventListener(STEP_RENDER_EVENT, listener);
        const root = drawStep();
        root.querySelector('.diff-view__row[data-pos="0"] .diff-view__note').insertAdjacentHTML('beforeend',
            '<button class="btn" data-action="subtitles.step-teach" data-list="strings_to_keep" data-text="Harbor Lights">Always Keep</button>');
        vi.mocked(postJson).mockResolvedValue(/** @type {Response} */ ({ok: true, json: async () => ({ok: true, message: 'Added “Harbor Lights” to Strings to Keep on Settings → Subtitles.'})}));

        /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.step-teach"]')).click();

        await vi.waitFor(() => expect(listener).toHaveBeenCalledTimes(1));
        expect(vi.mocked(postJson).mock.calls[0].slice(0, 2)).toEqual(['/settings/subtitles/add-string', {list: 'strings_to_keep', text: 'Harbor Lights'}]);
        expect(vi.mocked(toast.success)).toHaveBeenCalledWith('Added “Harbor Lights” to Strings to Keep on Settings → Subtitles.');
        expect(stepOptions().strings_to_keep).toBeUndefined();
        document.removeEventListener(STEP_RENDER_EVENT, listener);
    });

    it('says why Always Remove could not be saved and keeps the preview', async () => {
        const listener = vi.fn();
        document.addEventListener(STEP_RENDER_EVENT, listener);
        const root = drawStep();
        root.querySelector('.diff-view__row[data-pos="0"] .diff-view__note').insertAdjacentHTML('beforeend',
            '<button class="btn" data-action="subtitles.step-teach" data-list="strings_to_remove" data-text="Visit our site">Always Remove</button>');
        vi.mocked(postJson).mockResolvedValue(/** @type {Response} */ ({ok: false, json: async () => ({ok: false, message: 'Strings to Remove could not be saved.'})}));

        /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.step-teach"]')).click();

        await vi.waitFor(() => expect(vi.mocked(toast.error)).toHaveBeenCalledWith('Strings to Remove could not be saved.'));
        expect(listener).not.toHaveBeenCalled();
        document.removeEventListener(STEP_RENDER_EVENT, listener);
    });

    it('leaves a change of Fix out with Undo, by every cue it took', () => {
        const root = drawStep();
        root.querySelector('.diff-view__row')?.insertAdjacentHTML('beforeend', '<button data-action="subtitles.step-line" data-identity="1:a 2:b" data-choice="undo" data-choice-subject="change">Undo</button>');

        /** @type {HTMLElement} */ (root.querySelector('[data-choice-subject="change"]')).click();

        expect(stepRequest().sources[0].undone_changes).toEqual([['1:a', '2:b']]);
    });

    it('edits a cue in place, saves it with Ctrl+Enter, and cancels with Esc back to the pencil', () => {
        const listener = vi.fn();
        document.addEventListener(STEP_RENDER_EVENT, listener);
        const root = drawStep();
        const cell = /** @type {HTMLElement} */ (root.querySelector('.diff-view__row .diff-view__cell + .diff-view__cell'));
        cell.setAttribute('data-edit-cell', '');
        cell.innerHTML = '<span class="diff-view__gone">Removed</span><button data-action="subtitles.step-edit" data-identity="id-0" data-edit-text="Ad line&#10;Dialogue.">Edit</button>';

        /** @type {HTMLElement} */ (cell.querySelector('[data-action="subtitles.step-edit"]')).click();
        const text = /** @type {HTMLTextAreaElement} */ (cell.querySelector('textarea'));
        expect(document.activeElement).toBe(text);
        expect(text.value).toBe('Ad line\nDialogue.');
        text.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
        expect(cell.querySelector('textarea')).toBeNull();
        expect(document.activeElement).toBe(cell.querySelector('[data-action="subtitles.step-edit"]'));

        /** @type {HTMLElement} */ (cell.querySelector('[data-action="subtitles.step-edit"]')).click();
        const again = /** @type {HTMLTextAreaElement} */ (cell.querySelector('textarea'));
        again.value = 'Dialogue.';
        again.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', ctrlKey: true, bubbles: true}));

        expect(listener).toHaveBeenCalledTimes(1);
        expect(stepRequest().sources[0].cue_edits).toEqual({'id-0': 'Dialogue.'});
        document.removeEventListener(STEP_RENDER_EVENT, listener);
    });
});

describe('the direction of a text box', () => {
    it('is found by the browser for words alone, and from the words where tags stand before them', () => {
        expect(cueDirection('مرحبا.')).toBe('auto');
        expect(cueDirection('Hello, مرحبا')).toBe('auto');
        expect(cueDirection('<i>مرحبا.</i>')).toBe('rtl');
        expect(cueDirection('{\\an8\\i1}שלום (hi).')).toBe('rtl');
        expect(cueDirection('<i>Hello</i> مرحبا')).toBe('ltr');
        expect(cueDirection('&lrm;مرحبا')).toBe('rtl');
        expect(cueDirection('{\\an8}...')).toBe('auto');
    });
});
