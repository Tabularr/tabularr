import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {requestJson} from 'app/json-request';
import {toast} from 'app/toast';
import {getCombobox} from 'app/combobox';
import {getTokenField} from 'app/token-field';
import {createTaskOptionsEditor} from "app/task-options-editor";

vi.mock('app/json-request', () => ({requestJson: vi.fn()}));
vi.mock('app/toast', () => ({toast: {success: vi.fn(), error: vi.fn(), warning: vi.fn()}}));

const preset = {id: 8, preset_name: 'Nightly', options: {quality: 20, languages: ['en', 'ja']}};
const def = {
    key: 'convert', label: 'Convert',
    default_options: {quality: 18, mode: 'safe', enabled: false},
    options_schema: [
        {key: 'quality', type: 'number', label: 'Quality'},
        {key: 'enabled', type: 'checkbox', label: 'Enabled'},
        {key: 'mode', type: 'select', label: 'Mode', options: ['safe', 'fast']},
        {key: 'languages', type: 'ordered-list', label: 'Languages'},
    ],
};
let editor;
const save = () => document.querySelector('[data-action="task-options.save-preset"]');
const quality = () => document.querySelector('[data-option-key="quality"]');

/** Changes an ordinary input through the same event a keyboard edit produces. */
function editQuality(value) {
    quality().value = String(value);
    quality().dispatchEvent(new Event('input', {bubbles: true}));
}

beforeEach(() => {
    vi.useFakeTimers();
    vi.clearAllMocks();
    localStorage.clear();
    window.appState.taskDefinitions = [def];
    window.appState.pickerTaskKey = def.key;
    document.body.innerHTML = '<div class="task-picker-frame"><div id="task-picker-preset-bar"></div>'
        + '<span data-preset-says hidden></span><div data-run-mode-host></div>'
        + '<div id="task-picker-option-fields"></div></div>';
    window.htmx = {ajax: vi.fn((_method, url) => {
        const id = new URL(url, 'http://localhost').searchParams.get('selected_preset_id') || '';
        const bar = document.getElementById('task-picker-preset-bar');
        bar.innerHTML = `<div data-presets='${JSON.stringify([preset])}' data-selected-preset-id="${id}">
            <button data-action="task-options.save-preset">Save</button></div>`;
        bar.dispatchEvent(new CustomEvent('htmx:afterSettle'));
    })};
    editor = createTaskOptionsEditor(document.getElementById('task-picker-option-fields'), def, {
        presetHost: document.getElementById('task-picker-preset-bar'), idPrefix: '',
    });
    editor.render();
    void editor.loadPresets();
    void editor.selectPreset(8);
});

afterEach(() => {
    editor.destroy();
    vi.clearAllTimers();
    vi.useRealTimers();
    getCombobox('picker-opt-mode')?.destroy();
    getTokenField('picker-opt-languages')?.destroy();
    delete window.htmx;
    document.body.innerHTML = '';
});

describe('preset Save state', () => {
    it('starts disabled and follows edits and reversions against the preset', () => {
        expect(save().disabled).toBe(true);
        expect(save().dataset.tooltip).toBe('No changes to save');
        editQuality(24);
        expect(save().disabled).toBe(false);
        editQuality(20);
        expect(save().disabled).toBe(true);
    });

    it('tracks checkbox, combobox and ordered list edits', () => {
        const toggle = document.querySelector('[data-option-key="enabled"]');
        toggle.checked = true;
        toggle.dispatchEvent(new Event('change', {bubbles: true}));
        expect(save().disabled).toBe(false);
        toggle.checked = false;
        toggle.dispatchEvent(new Event('change', {bubbles: true}));
        expect(save().disabled).toBe(true);
        getCombobox('picker-opt-mode').setValue('fast');
        expect(save().disabled).toBe(false);
        getCombobox('picker-opt-mode').setValue('safe');
        expect(save().disabled).toBe(true);
        getTokenField('picker-opt-languages').setValues(['ja', 'en']);
        editor.refreshSave();
        expect(save().disabled).toBe(false);
    });

    it('shows Saved for two seconds and compares subsequent edits with the new stored values', async () => {
        editQuality(24);
        requestJson.mockResolvedValue({ok: true, data: {ok: true}});
        await editor.savePreset();
        expect(save().textContent).toBe('Saved');
        expect(save().querySelector('i').className).toContain('fa-check');
        expect(save().disabled).toBe(true);
        expect(toast.success).toHaveBeenCalledWith('Preset saved.');
        vi.advanceTimersByTime(1999);
        expect(save().textContent).toBe('Saved');
        vi.advanceTimersByTime(1);
        expect(save().textContent).toBe('Save');
        expect(save().disabled).toBe(true);
        editQuality(20);
        expect(save().disabled).toBe(false);
        editQuality(24);
        expect(save().disabled).toBe(true);
    });

    it('returns to Save immediately when fields change during the Saved interval', async () => {
        editQuality(24);
        requestJson.mockResolvedValue({ok: true, data: {ok: true}});
        await editor.savePreset();
        editQuality(25);
        expect(save().textContent).toBe('Save');
        expect(save().disabled).toBe(false);
    });

    it('keeps the changes enabled when the server refuses the save', async () => {
        editQuality(24);
        requestJson.mockResolvedValue({ok: false, data: {ok: false, error: 'Refused'}});
        await editor.savePreset();
        expect(save().textContent).toBe('Save');
        expect(save().disabled).toBe(false);
        expect(toast.error).toHaveBeenCalledWith('Refused');
    });
});

describe('renaming in the preset bar', () => {
    it('posts only the id and name and keeps unsaved option edits', async () => {
        editQuality(24);
        editor.renamePreset();
        const input = document.getElementById('task-picker-new-preset-input');
        expect(input.value).toBe('Nightly');
        input.value = 'Overnight';
        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: {preset_id: 8}}});
        await editor.confirmName();
        expect(requestJson).toHaveBeenCalledWith('/ui/tasks/presets/rename', {
            json: {preset_id: '8', preset_name: 'Overnight', _csrf: 'test-csrf'},
        });
        expect(quality().value).toBe('24');
        expect(window.htmx.ajax.mock.calls.at(-1)[1]).toContain('selected_preset_id=8');
    });

    it('keeps a refused name editable and Cancel restores the selected preset', async () => {
        editor.renamePreset();
        document.getElementById('task-picker-new-preset-input').value = 'Taken';
        requestJson.mockResolvedValue({ok: false, data: {ok: false, error: 'Name is taken'}});
        await editor.confirmName();
        expect(document.getElementById('task-picker-new-preset-input').value).toBe('Taken');
        editor.cancelName();
        expect(window.htmx.ajax.mock.calls.at(-1)[1]).toContain('selected_preset_id=8');
    });
});

describe('duplicating in the preset bar', () => {
    it('copies the selected preset, keeps the fields and selects the copy', async () => {
        editQuality(24);
        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: {preset_id: 12, preset_name: 'Nightly (Copy)'}}});
        await editor.duplicatePreset();
        expect(requestJson).toHaveBeenCalledWith('/ui/tasks/presets/duplicate', {
            json: {preset_id: '8', _csrf: 'test-csrf'},
        });
        expect(toast.success).toHaveBeenCalledWith('Preset duplicated as “\u2068Nightly (Copy)\u2069”.');
        expect(quality().value).toBe('24');
        expect(window.htmx.ajax.mock.calls.at(-1)[1]).toContain('selected_preset_id=12');
    });

    it('reports a refused copy and keeps the selection', async () => {
        const loads = window.htmx.ajax.mock.calls.length;
        requestJson.mockResolvedValue({ok: false, data: {ok: false, error: 'Preset not found.'}});
        await editor.duplicatePreset();
        expect(toast.error).toHaveBeenCalledWith('Preset not found.');
        expect(window.htmx.ajax.mock.calls.length).toBe(loads);
    });
});

describe('what the preset line says', () => {
    const says = () => document.querySelector('[data-preset-says]');

    /** Mounts a task with both kinds of options and a run mode, with its one preset selected. */
    function mountTabbed() {
        editor.destroy();
        const tabbed = {
            ...def,
            default_options: {...def.default_options, dry_run: false, skip_processed: false},
            options_schema: [
                ...def.options_schema,
                {key: 'dry_run', type: 'checkbox', label: 'Dry run', group: 'master', section: 'mode'},
                {key: 'skip_processed', type: 'checkbox', label: 'Skip', group: 'master', section: 'selection'},
            ],
        };
        editor = createTaskOptionsEditor(document.getElementById('task-picker-option-fields'), tabbed, {
            presetHost: document.getElementById('task-picker-preset-bar'), idPrefix: '',
        });
        editor.render();
        void editor.loadPresets();
    }

    it('says nothing with no preset selected, and that it keeps both tabs with one', () => {
        mountTabbed();
        expect(says().hidden).toBe(true);
        void editor.selectPreset(8);
        expect(says().textContent).toBe('Keeps both tabs');
        expect(says().hidden).toBe(false);
        expect(says().classList.contains('is-unsaved')).toBe(false);
    });

    it('names each tab with an unsaved change and the run mode, and opens the tab it names', () => {
        mountTabbed();
        void editor.selectPreset(8);
        editQuality(24);
        expect(says().textContent).toBe('Not saved: Task Options');
        const skip = document.querySelector('[data-option-key="skip_processed"]');
        skip.checked = true;
        skip.dispatchEvent(new Event('change', {bubbles: true}));
        editor.setRunMode(true);
        expect(says().textContent).toBe('Not saved: Task Options, Run Options, run mode');
        expect(says().classList.contains('is-unsaved')).toBe(true);

        const named = [...says().querySelectorAll('[data-action="task-options.open-tab"]')];
        expect(named.map((button) => button.dataset.optionTab)).toEqual(['task', 'run']);
        editor.openTab('run');
        named[0].focus();
        editor.refresh();
        expect(document.activeElement).toBe(named[0]);

        editQuality(20);
        expect(says().textContent).toBe('Not saved: Run Options, run mode');
    });

    it('names no tab for a task with one kind of options', () => {
        expect(says().hidden).toBe(true);
        editQuality(24);
        expect(says().textContent).toBe('Not saved: options');
        expect(says().querySelector('button')).toBeNull();
    });
});

describe('a bar that shows another task', () => {
    it('shows only its label before this task\'s presets load, and when an earlier answer lands late', async () => {
        editor.destroy();
        const bar = document.getElementById('task-picker-preset-bar');
        const foreign = `<div data-task-key="other" data-presets='${JSON.stringify([{id: 8, options: {}}])}' data-selected-preset-id="8"></div>`;
        bar.innerHTML = foreign;
        window.htmx = {ajax: vi.fn()};
        editor = createTaskOptionsEditor(document.getElementById('task-picker-option-fields'), def, {presetHost: bar, idPrefix: ''});
        await editor.loadPresets();
        // The row keeps its label while the presets load, so it never stands as an empty band.
        expect(bar.querySelector('[data-presets]')).toBeNull();
        expect(bar.textContent.trim()).toBe('Presets');

        bar.innerHTML = foreign;
        bar.dispatchEvent(new CustomEvent('htmx:afterSettle'));
        expect(bar.querySelector('[data-presets]')).toBeNull();
        expect(bar.textContent.trim()).toBe('Presets');

        bar.innerHTML = `<div data-task-key="convert" data-presets='${JSON.stringify([preset])}' data-selected-preset-id="8"></div>`;
        bar.dispatchEvent(new CustomEvent('htmx:afterSettle'));
        expect(editor.selectedPresetId()).toBe('8');
    });
});
