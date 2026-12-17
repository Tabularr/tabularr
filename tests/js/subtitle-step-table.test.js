/**
 * Step 2's state: the subtitles an action takes, each row's values, and row selection with
 * click, Ctrl-click and Shift-click.
 */
import {afterEach, describe, expect, it, vi} from 'vitest';
import {getComboboxFromElement, initComboboxAuto} from 'app/combobox';
import {
    applySources,
    beginUploadStep,
    beginStep,
    clearChoices,
    commonValue,
    endStep,
    focusKey,
    NAME_DEFAULTS,
    paintRows,
    requestStepRender,
    selectRow,
    setChoice,
    setEdit,
    setFingerprint,
    setFocus,
    setIncluded,
    setOption,
    setPreviewRefused,
    setRowValue,
    setUndone,
    setValue,
    STEP_RENDER_EVENT,
    stepAction,
    stepOptions,
    stepRequest,
    targetKeys,
    usePreset,
    uploadValuesOf,
} from 'app/subtitle-step-table';

const KEYS = ['a', 'b', 'c', 'd'];

describe('step 2 of Edit Subtitles', () => {
    afterEach(() => {
        endStep();
        document.body.innerHTML = '';
    });

    it('starts with every subtitle taken and every value at its default', () => {
        beginStep('name', KEYS);

        expect(stepAction()).toBe('name');
        expect(stepRequest()).toEqual({
            sources: KEYS.map((key) => ({key, name: {...NAME_DEFAULTS}})),
            excluded: [],
            selected: [],
            focus: '',
        });
    });

    it('names the row a person picked last, whose cues Label lists', () => {
        beginStep('name', KEYS);

        selectRow('b', {}, KEYS);
        selectRow('d', {ctrl: true}, KEYS);

        expect(stepRequest().focus).toBe('d');
    });

    it('selects one row on a click, adds one on Ctrl-click and a range on Shift-click', () => {
        beginStep('name', KEYS);

        selectRow('b', {}, KEYS);
        expect(stepRequest().selected).toEqual(['b']);
        selectRow('d', {ctrl: true}, KEYS);
        expect(stepRequest().selected).toEqual(['b', 'd']);
        selectRow('a', {shift: true}, KEYS);
        expect(stepRequest().selected).toEqual(['a', 'b', 'c', 'd'], 'The range runs from the last clicked row.');
        selectRow('c', {}, KEYS);
        expect(stepRequest().selected).toEqual(['c']);
        selectRow('c', {}, KEYS);
        expect(stepRequest().selected).toEqual([], 'A click on the only selected row clears it.');
    });

    it('sets a value on the selected rows, or on every row when none is selected', () => {
        beginStep('name', KEYS);

        setValue('sdh', 'on');
        expect(KEYS.map((key) => stepRequest().sources.find((source) => source.key === key)?.name?.sdh)).toEqual(['on', 'on', 'on', 'on']);

        selectRow('b', {}, KEYS);
        setValue('language', 'fr');
        expect(targetKeys()).toEqual(['b']);
        expect(commonValue('language')).toBe('fr');
        selectRow('c', {ctrl: true}, KEYS);
        expect(commonValue('language')).toBe('mixed');
        expect(commonValue('sdh')).toBe('on');
    });

    it('leaves an unchecked subtitle out of the Apply and the selection', () => {
        beginStep('name', KEYS);
        selectRow('b', {}, KEYS);

        setIncluded('b', false);
        setRowValue('c', 'on_conflict', 'keep_both');
        setRowValue('c', 'unknown_field', 'ignored');

        expect(stepRequest().excluded).toEqual(['b']);
        expect(stepRequest().selected).toEqual([]);
        expect(applySources().map((source) => source.key)).toEqual(['a', 'c', 'd']);
        expect(applySources()[1].name).toEqual({...NAME_DEFAULTS, on_conflict: 'keep_both'});
    });

    it('sends a previewed action its options, preset and focus, and each subtitle its choices and fingerprint', () => {
        beginStep('clean', ['a', 'b']);
        setOption('purge_threshold', 2);
        setFocus('b');
        setChoice('b', '1000:abc', 'keep');
        setChoice('b', '4000:def', 'remove');
        setFingerprint('b', {size: 41, mtime: 1790000000});

        expect(focusKey()).toBe('b');
        expect(stepRequest()).toEqual({
            sources: [{key: 'a'}, {key: 'b', fingerprint: {size: 41, mtime: 1790000000}, line_overrides: {'1000:abc': 'keep', '4000:def': 'remove'}}],
            excluded: [],
            selected: [],
            options: {purge_threshold: 2},
            preset: '',
            focus: 'b',
        });
        expect(applySources()).toEqual(stepRequest().sources);
    });

    it('excludes a Fix preview refusal from Apply until a changed option reruns the preview', () => {
        beginStep('fix', ['a', 'b']);
        setPreviewRefused('a', 'The fix would leave an empty subtitle.');

        expect(applySources()).toEqual([{key: 'b'}]);
        expect(stepRequest().preview_refused).toEqual({a: 'The fix would leave an empty subtitle.'});

        setOption('clean_first', false);
        expect(applySources()).toEqual([{key: 'a'}, {key: 'b'}]);
        expect(stepRequest().preview_refused).toEqual({});
    });

    it('clears a choice with an empty one, and every choice of a subtitle at once', () => {
        beginStep('clean', ['a']);
        setChoice('a', '1000:abc', 'keep');
        setChoice('a', '4000:def', 'remove');

        setChoice('a', '1000:abc', '');
        expect(applySources()).toEqual([{key: 'a', line_overrides: {'4000:def': 'remove'}}]);
        clearChoices('a');
        expect(applySources()).toEqual([{key: 'a'}]);
    });

    it('sends the cues a person edited and the changes left out, and clears them with the choices', () => {
        beginStep('fix', ['a']);
        setEdit('a', '1000:abc', 'Hello.');
        setUndone('a', ['2000:def', '2500:ghi'], true);
        setUndone('a', ['7000:jkl'], true);

        expect(applySources()).toEqual([{key: 'a', cue_edits: {'1000:abc': 'Hello.'}, undone_changes: [['2000:def', '2500:ghi'], ['7000:jkl']]}]);

        setUndone('a', ['2000:def', '2500:ghi'], false);
        setEdit('a', '1000:abc', '  ');
        expect(applySources()).toEqual([{key: 'a', undone_changes: [['7000:jkl']]}]);
        clearChoices('a');
        expect(applySources()).toEqual([{key: 'a'}]);
    });

    it('replaces the options with a preset, and leaves the preset once an option is set by hand', () => {
        beginStep('clean', ['a']);
        setOption('cleaning_languages', []);

        usePreset('6', {subtitle_formats: ['srt']});
        expect(stepOptions()).toEqual({subtitle_formats: ['srt']});
        expect(stepRequest().preset).toBe('6');

        setOption('purge_threshold', 4);
        expect(stepRequest().preset).toBe('');
        setOption('purge_threshold', undefined);
        expect(stepOptions()).toEqual({subtitle_formats: ['srt']});
    });

    it('forgets the options, focus, choices and fingerprints of the last step 2', () => {
        beginStep('clean', ['a']);
        setOption('purge_threshold', 2);
        setFocus('a');
        setChoice('a', '1000:abc', 'keep');
        setFingerprint('a', {size: 1, mtime: 2});

        beginStep('clean', ['a']);

        expect(stepRequest()).toEqual({sources: [{key: 'a'}], excluded: [], selected: [], options: {}, preset: '', focus: ''});
    });

    it('asks the modal to draw step 2 again through one event', () => {
        const listener = vi.fn();
        document.addEventListener(STEP_RENDER_EVENT, listener);

        requestStepRender();

        expect(listener).toHaveBeenCalledTimes(1);
        document.removeEventListener(STEP_RENDER_EVENT, listener);
    });

    it('sends no values for an action that takes none', () => {
        beginStep('clean', ['a']);

        expect(applySources()).toEqual([{key: 'a'}]);
    });

    it('keeps received files, their upload choices and the focused row across bulk edits', () => {
        const files = [
            {id: 'a', name: 'Episode.en.ass', video_id: 1, name_language: 'en', forced: false},
            {id: 'b', name: 'Short.srt', video_id: 1, text_language: 'fr', text_language_reliable: false, forced: true},
        ];
        beginUploadStep(files);
        const order = ['received:a', 'received:b'];

        expect(stepAction()).toBe('upload');
        expect(uploadValuesOf(order[0])).toMatchObject({language: 'en', type: 'full', on_conflict: '', convert_to_srt: true});
        expect(uploadValuesOf(order[1])).toMatchObject({language: '', type: 'forced', convert_to_srt: false});

        selectRow(order[1], {}, order);
        setValue('language', 'fr');
        setRowValue(order[0], 'on_conflict', 'keep_both');
        setIncluded(order[0], false);
        const request = stepRequest();

        expect(request.focused).toBe(order[1]);
        expect(request.excluded).toEqual([order[0]]);
        expect(request.received[0].values.on_conflict).toBe('keep_both');
        expect(request.received[1].values.language).toBe('fr');
        expect(request.selected).toEqual([order[1]]);
    });

    it('draws the selection, the line saying which rows a control sets, and the controls', () => {
        document.body.innerHTML = `<div id="root">
            <div data-step-controls>
                <div data-field="language" data-combo='{"name":"label_language","value":"","options":[{"value":"","label":"Keep current"},{"value":"fr","label":"French"}]}'></div>
                <button data-field="sdh" data-value="keep"></button><button data-field="sdh" data-value="on"></button>
                <span data-step-applies></span>
            </div>
            <table><tbody>${KEYS.map((key) => `<tr data-step-row="${key}"></tr>`).join('')}</tbody></table></div>`;
        const root = /** @type {HTMLElement} */ (document.getElementById('root'));
        initComboboxAuto();
        const language = () => getComboboxFromElement(root.querySelector('[data-field="language"]'));
        beginStep('name', KEYS);
        setRowValue('a', 'language', 'fr');
        setRowValue('b', 'sdh', 'on');

        selectRow('a', {}, KEYS);
        paintRows(root);

        expect(root.querySelector('[data-step-row="a"]')?.classList.contains('is-selected')).toBe(true);
        expect(root.querySelector('[data-step-applies]')?.textContent).toBe('Applies to 1 selected');
        expect(language().getValue()).toBe('fr');
        expect(language().getOptions().map((option) => option.value)).toEqual(['', 'fr']);
        expect(root.querySelector('[data-value="keep"]')?.getAttribute('aria-pressed')).toBe('true');

        selectRow('b', {ctrl: true}, KEYS);
        paintRows(root);

        expect(language().getValue()).toBe('mixed');
        expect(language().getOptions()[0]).toEqual({value: 'mixed', label: 'Mixed', disabled: true});
        expect(root.querySelector('[data-field="language"] .combobox-input').value).toBe('Mixed');
        expect(root.querySelector('[data-value="keep"]')?.getAttribute('aria-pressed')).toBe('false');
        expect(root.querySelector('[data-value="on"]')?.getAttribute('aria-pressed')).toBe('false');
        selectRow('b', {ctrl: true}, KEYS);
        selectRow('a', {ctrl: true}, KEYS);
        paintRows(root);
        expect(root.querySelector('[data-step-applies]')?.textContent).toBe('Applies to all 4');
    });
});
