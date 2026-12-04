/**
 * The run options of a step 2 panel: the fold, its fields drawn by the Task Picker's
 * renderer, a change that sets the option, and the preset menu.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {keepInPlace, optionFieldsHtml, paintOptions, resetOptions} from 'app/subtitle-step-options';
import {beginStep, endStep, STEP_RENDER_EVENT, stepOptions, stepRequest} from 'app/subtitle-step-table';

vi.mock('app/subtitle-step-player', () => ({showVideo: vi.fn()}));

const SCHEMA = {
    fields: [
        {key: 'cleaning_languages', type: 'tag-input', label: 'Subtitle Languages to Clean', description: 'Skips cleaning.'},
        {key: 'purge_threshold', type: 'number', label: 'Removal Score Threshold', description: 'How many points delete a line.', min: 1, max: 9},
    ],
    values: {cleaning_languages: ['en', 'eng', 'und'], purge_threshold: 3},
};

function drawPanel(schema = SCHEMA) {
    document.body.innerHTML = `<div id="subtitle-manager">
        <select class="sm-preset" data-action-change="subtitles.step-preset">
            <option value="" selected>Default</option>
            <option value="6" data-options='{"purge_threshold":2}'>Aggressive</option>
        </select>
        <button data-action="subtitles.diff-options" aria-expanded="false">Options</button>
        <div data-step-layout><div data-step-options hidden>
            <script type="application/json" data-step-options-schema>${JSON.stringify(schema)}</script>
            <div data-step-options-fields></div>
        </div></div></div>`;
    const root = /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
    paintOptions(root);
    return root;
}

describe('the run options of step 2', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let render;

    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        beginStep('clean', ['a']);
        resetOptions();
        render = vi.fn();
        document.addEventListener(STEP_RENDER_EVENT, render);
    });

    it('marks the panel\'s layout while the options are open, so they take their column', () => {
        const root = drawPanel();
        const layout = /** @type {HTMLElement} */ (root.querySelector('[data-step-layout]'));
        const button = /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.diff-options"]'));
        expect(layout.hasAttribute('data-options-open')).toBe(false);

        button.click();
        expect(layout.hasAttribute('data-options-open')).toBe(true);
        button.click();
        expect(layout.hasAttribute('data-options-open')).toBe(false);
    });

    afterEach(() => {
        vi.useRealTimers();
        document.removeEventListener(STEP_RENDER_EVENT, render);
        endStep();
        document.body.innerHTML = '';
    });

    it('draws each field as the Task Picker does, with ids of its own', () => {
        const html = optionFieldsHtml(JSON.stringify(SCHEMA));

        expect(html).toContain('data-option-key="cleaning_languages"');
        expect(html).toContain('data-option-key="purge_threshold"');
        expect(html).toContain('value="3"');
        expect(html).toContain('id="sm-step-opt-purge_threshold"');
        expect(html).not.toContain('picker-opt-');
        expect(optionFieldsHtml('not json')).toBe('');
    });

    it('groups the fields under their headings and folds the folded ones, as the Task Picker does', () => {
        const html = optionFieldsHtml(JSON.stringify({
            fields: [
                {key: 'fast_merge', type: 'checkbox', label: 'Merge Fast Cues', heading: 'Merging'},
                {key: 'long_split', type: 'checkbox', label: 'Split Long Cues', heading: 'Splitting'},
                {key: 'gap_ms', type: 'number', label: 'Gap Between Cues', heading: 'Timing', folded: true},
            ],
            values: {},
        }));
        const host = document.createElement('div');
        host.innerHTML = html;

        expect(Array.from(host.querySelectorAll('.option-group-label'), (label) => label.textContent))
            .toEqual(['Merging', 'Splitting', 'Timing']);
        const fold = host.querySelector('details.option-fold');
        expect(fold?.hasAttribute('open')).toBe(false);
        expect(fold?.querySelector('[data-option-key="gap_ms"]')).not.toBeNull();
        expect(fold?.querySelector('[data-option-key="fast_merge"]')).toBeNull();
    });

    it('opens and closes the fold, and draws the fields while it is closed', () => {
        const root = drawPanel();
        const host = /** @type {HTMLElement} */ (root.querySelector('[data-step-options]'));

        expect(host.hidden).toBe(true);
        expect(root.querySelectorAll('[data-option-key]')).toHaveLength(2);

        /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.diff-options"]')).click();
        expect(host.hidden).toBe(false);
        expect(root.querySelector('[data-action="subtitles.diff-options"]')?.getAttribute('aria-expanded')).toBe('true');
    });

    it('puts a short description on the label of a field that opens a menu, and on the row of any other', () => {
        const root = drawPanel({
            fields: [
                {key: 'clean_languages', type: 'select', label: 'Subtitle Languages to Clean', description: 'Skips cleaning.', options: []},
                {key: 'fast_merge', type: 'checkbox', label: 'Merge Fast Cues', description: 'Joins two lines.'},
            ],
            values: {},
        });
        expect(root.querySelector('.option-row-label[data-tooltip]')?.getAttribute('data-tooltip')).toBe('Skips cleaning.');
        expect(root.querySelector('.option-row[data-tooltip]')?.getAttribute('data-tooltip')).toBe('Joins two lines.');
        expect(root.querySelector('.option-row-label button:not(.option-row-reset)')).toBeNull();
    });

    it('keeps a description longer than a hover holds in view', () => {
        const root = drawPanel({
            fields: [{key: 'fast_merge', type: 'checkbox', label: 'Merge Fast Cues', description: 'x'.repeat(101)}],
            values: {},
        });
        expect(root.querySelector('[data-tooltip="' + 'x'.repeat(101) + '"]')).toBeNull();
        expect(root.querySelector('.option-row-desc')?.textContent).toBe('x'.repeat(101));
    });

    it('opens an advanced Fix option and highlights it from a cue reason', () => {
        vi.useFakeTimers();
        beginStep('fix', ['a']);
        const root = drawPanel({
            fields: [{key: 'extend_short_lines', type: 'checkbox', label: 'Extend Short Cues', folded: true}],
            values: {extend_short_lines: true},
        });
        const fold = /** @type {HTMLDetailsElement} */ (root.querySelector('details[data-more]'));
        expect(fold.open).toBe(false);
        root.insertAdjacentHTML('beforeend', '<button data-action="subtitles.fix-option" data-option="extend_short_lines">Extend Short Cues</button>');

        /** @type {HTMLElement} */ (root.querySelector('[data-action="subtitles.fix-option"]')).click();

        const row = /** @type {HTMLElement} */ (root.querySelector('.option-row'));
        expect(fold.open).toBe(true);
        expect(row.classList.contains('is-guided')).toBe(true);
        expect(document.activeElement).toBe(root.querySelector('[data-option-key="extend_short_lines"]'));
        vi.advanceTimersByTime(3200);
        expect(row.classList.contains('is-guided')).toBe(false);
    });

    it('sets the option a field changes and asks for step 2 again', () => {
        const root = drawPanel();
        const input = /** @type {HTMLInputElement} */ (root.querySelector('[data-option-key="purge_threshold"]'));

        input.value = '2';
        input.dispatchEvent(new Event('change', {bubbles: true}));

        expect(stepOptions()).toEqual({purge_threshold: 2});
        expect(render).toHaveBeenCalledTimes(1);
    });

    it('keeps a cleared language field as all languages and sets the tokens a person adds', () => {
        const root = drawPanel();
        const field = /** @type {HTMLElement} */ (root.querySelector('[data-option-key="cleaning_languages"]'));
        const text = /** @type {HTMLInputElement} */ (field.querySelector('.token-field-text'));
        /** @param {string} key */
        const press = (key) => text.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true}));
        expect([...field.querySelectorAll('.token-field-token')].map((chip) => chip.getAttribute('data-value'))).toEqual(['en', 'eng', 'und']);

        press('Backspace');
        press('Backspace');
        press('Backspace');
        expect(stepOptions()).toEqual({cleaning_languages: []});

        text.value = 'es';
        press('Enter');
        text.value = 'und';
        press('Enter');
        expect(stepOptions()).toEqual({cleaning_languages: ['es', 'und']});
    });

    it('waits for the token, so text on its way to one asks for no step', () => {
        const root = drawPanel();
        const text = /** @type {HTMLInputElement} */ (root.querySelector('[data-option-key="cleaning_languages"] .token-field-text'));

        text.value = 'fr';
        text.dispatchEvent(new Event('change', {bubbles: true}));

        expect(stepOptions()).toEqual({});
        expect(render).not.toHaveBeenCalled();
    });

    it('keeps the More Options fold open when a change draws the fields again', () => {
        const schema = {
            fields: [
                {key: 'cleaning_languages', type: 'tag-input', label: 'Subtitle Languages to Clean'},
                {key: 'score_websites', type: 'checkbox', label: 'Websites', heading: 'Warning patterns', folded: true},
            ],
            values: {cleaning_languages: ['en'], score_websites: true},
        };
        const fold = () => /** @type {HTMLDetailsElement} */ (document.querySelector('details[data-more]'));
        drawPanel(schema);
        fold().open = true;
        fold().dispatchEvent(new Event('toggle'));

        drawPanel(schema);
        expect(fold().open).toBe(true);

        fold().open = false;
        fold().dispatchEvent(new Event('toggle'));
        drawPanel(schema);
        expect(fold().open).toBe(false);
    });

    it('scrolls the panel by as much as a change moves the changed row, so the row stays in view', () => {
        document.body.innerHTML = '<div data-step-options><div class="option-row"><input type="checkbox"></div></div>';
        const panel = /** @type {HTMLElement} */ (document.querySelector('[data-step-options]'));
        const row = /** @type {HTMLElement} */ (document.querySelector('.option-row'));
        let top = 300;
        row.getBoundingClientRect = () => /** @type {DOMRect} */ ({top});
        panel.scrollTop = 400;

        keepInPlace(/** @type {Element} */ (row.querySelector('input')), () => {
            top = 195;
        });
        expect(panel.scrollTop).toBe(295);
    });

    it('counts changed category options in the closed More Options fold', () => {
        const root = drawPanel({
            fields: [
                {key: 'cleaning_languages', type: 'tag-input', label: 'Subtitle Languages to Clean'},
                {key: 'score_websites', type: 'checkbox', label: 'Websites', heading: 'Warning patterns', folded: true},
                {key: 'remove_websites', type: 'checkbox', label: 'Websites', heading: 'Removal patterns', folded: true},
            ],
            values: {cleaning_languages: ['en', 'eng', 'und'], score_websites: true, remove_websites: true},
        });
        const meta = root.querySelector('[data-more-meta]');
        const warning = /** @type {HTMLInputElement} */ (root.querySelector('[data-option-key="score_websites"]'));
        const purge = /** @type {HTMLInputElement} */ (root.querySelector('[data-option-key="remove_websites"]'));

        expect(meta?.textContent).toBe('2 options');
        warning.checked = false;
        warning.dispatchEvent(new Event('change', {bubbles: true}));
        expect(meta?.textContent).toBe('2 options · 1 changed');
        purge.checked = false;
        purge.dispatchEvent(new Event('change', {bubbles: true}));
        expect(meta?.textContent).toBe('2 options · 2 changed');
        warning.checked = true;
        warning.dispatchEvent(new Event('change', {bubbles: true}));
        expect(meta?.textContent).toBe('2 options · 1 changed');
    });

    it('leaves an option its switch folds away out of the More Options counts', () => {
        const root = drawPanel({
            fields: [
                {key: 'cleaning_purge_ads', type: 'checkbox', label: 'Advertisements'},
                {key: 'score_websites', type: 'checkbox', label: 'Websites', heading: 'Warning patterns', folded: true, depends_on: 'cleaning_purge_ads'},
                {key: 'purge_threshold', type: 'number', label: 'Removal Score Threshold', folded: true},
            ],
            values: {cleaning_purge_ads: true, score_websites: true, purge_threshold: 3},
        });
        const meta = root.querySelector('[data-more-meta]');
        const ads = /** @type {HTMLInputElement} */ (root.querySelector('[data-option-key="cleaning_purge_ads"]'));
        const warning = /** @type {HTMLInputElement} */ (root.querySelector('[data-option-key="score_websites"]'));

        warning.checked = false;
        warning.dispatchEvent(new Event('change', {bubbles: true}));
        expect(meta?.textContent).toBe('2 options · 1 changed');
        ads.checked = false;
        ads.dispatchEvent(new Event('change', {bubbles: true}));
        expect(meta?.textContent).toBe('1 option');
    });

    it('keeps the default baseline when a preset redraws the fields', () => {
        const schema = {
            fields: [{key: 'purge_threshold', type: 'number', label: 'Removal Score Threshold', folded: true}],
            values: {purge_threshold: 3},
        };
        const root = drawPanel(schema);
        const select = /** @type {HTMLSelectElement} */ (root.querySelector('.sm-preset'));
        select.value = '6';
        select.dispatchEvent(new Event('change', {bubbles: true}));

        const fields = /** @type {HTMLElement} */ (root.querySelector('[data-step-options-fields]'));
        fields.replaceChildren();
        delete fields.dataset.drawn;
        const script = /** @type {HTMLScriptElement} */ (root.querySelector('[data-step-options-schema]'));
        script.textContent = JSON.stringify({...schema, values: {purge_threshold: 2}});
        paintOptions(root);

        expect(root.querySelector('[data-more-meta]')?.textContent).toBe('1 option · 1 changed');
    });

    it('replaces the options with a preset\'s values', () => {
        const root = drawPanel();
        const select = /** @type {HTMLSelectElement} */ (root.querySelector('.sm-preset'));

        select.value = '6';
        select.dispatchEvent(new Event('change', {bubbles: true}));

        expect(stepOptions()).toEqual({purge_threshold: 2});
        expect(stepRequest().preset).toBe('6');
        expect(render).toHaveBeenCalledTimes(1);
    });

    it('saves every shown option as a new preset of the step\'s task and selects it', async () => {
        const root = drawPanel();
        root.insertAdjacentHTML('afterbegin', `<span data-save-task="dca621c0">
            <button data-action="subtitles.preset-save-as">Save As</button>
            <span hidden data-save-name>
                <input type="text" data-preset-name>
                <button data-action="subtitles.preset-save-cancel">Cancel</button>
                <button data-action="subtitles.preset-save-confirm">Save</button>
            </span></span>`);
        const fetchMock = vi.fn(async () => new Response(JSON.stringify({ok: true, data: {preset_id: 41}}), {status: 200, headers: {'Content-Type': 'application/json'}}));
        vi.stubGlobal('fetch', fetchMock);
        const field = /** @type {HTMLElement} */ (root.querySelector('[data-save-name]'));
        const input = /** @type {HTMLInputElement} */ (root.querySelector('[data-preset-name]'));
        /** @param {string} action */
        const click = (action) => /** @type {HTMLElement} */ (root.querySelector(`[data-action="subtitles.${action}"]`)).click();

        click('preset-save-as');
        expect(field.hidden).toBe(false);
        expect(document.activeElement).toBe(input);
        click('preset-save-cancel');
        expect(field.hidden).toBe(true);

        click('preset-save-as');
        click('preset-save-confirm');
        expect(fetchMock).not.toHaveBeenCalled();

        const purge = /** @type {HTMLInputElement} */ (root.querySelector('[data-option-key="purge_threshold"]'));
        purge.value = '5';
        purge.dispatchEvent(new Event('change', {bubbles: true}));
        input.value = 'Gentle';
        input.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
        await vi.waitFor(() => expect(stepRequest().preset).toBe('41'));

        const sent = JSON.parse(String(/** @type {*} */ (fetchMock.mock.calls[0])[1].body));
        expect(fetchMock.mock.calls[0][0]).toBe('/ui/tasks/presets/create');
        expect(sent).toMatchObject({task_key: 'dca621c0', preset_name: 'Gentle', options: {cleaning_languages: ['en', 'eng', 'und'], purge_threshold: 5}});
        expect(stepOptions()).toEqual(sent.options);
        expect(field.hidden).toBe(true);
        expect(render).toHaveBeenCalled();
        vi.unstubAllGlobals();
    });

    it('reads a preset selected through the shared combobox', () => {
        const root = drawPanel();
        const select = root.querySelector('.sm-preset');
        select.outerHTML = `<div class="sm-preset" data-action-change="subtitles.step-preset" data-preset-values='{"6":{"purge_threshold":2}}'>
            <input type="hidden" name="subtitle_step_preset" value="6">
        </div>`;

        root.querySelector('input[name="subtitle_step_preset"]').dispatchEvent(new Event('change', {bubbles: true}));

        expect(stepRequest().preset).toBe('6');
        expect(stepOptions()).toEqual({purge_threshold: 2});
    });
});
