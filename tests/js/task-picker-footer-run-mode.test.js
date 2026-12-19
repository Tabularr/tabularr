import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {createTaskOptionsEditor} from 'app/task-options-editor';

vi.mock('app/json-request', () => ({requestJson: vi.fn()}));
vi.mock('app/toast', () => ({toast: {success: vi.fn(), error: vi.fn(), warning: vi.fn()}}));

/**
 * Run Task's Live and Dry Run switch sits in the footer, left of Cancel, whatever the form's strip,
 * because whether to dry run is decided at the moment of running. The editor moves the switch into
 * the host it is given, and the switch still drives the form's run mode input, which a preset saves
 * and sets again.
 */
const mode = {key: 'dry_run', type: 'checkbox', label: 'Dry run', group: 'master', section: 'mode'};
const tabbed = {
    key: 'convert', label: 'Convert',
    default_options: {quality: 18, dry_run: false, skip_processed: false},
    options_schema: [
        {key: 'quality', type: 'number', label: 'Quality'},
        mode,
        {key: 'skip_processed', type: 'checkbox', label: 'Skip', group: 'master', section: 'selection'},
    ],
};
const untabbed = {key: 'clean', label: 'Clean', default_options: {quality: 18, dry_run: false}, options_schema: [{key: 'quality', type: 'number', label: 'Quality'}, mode]};
const preset = {id: 4, preset_name: 'Trial', options: {quality: 18, dry_run: true}};

let editor;
const footerHost = () => document.getElementById('task-picker-run-mode-host');
const frame = () => document.querySelector('.task-picker-frame');
const dialog = () => document.querySelector('.task-picker-dialog');

/** @param {Record<string, any>} def */
function mount(def) {
    editor = createTaskOptionsEditor(document.getElementById('task-picker-option-fields'), def, {
        presetHost: document.getElementById('task-picker-preset-bar'), idPrefix: '', runModeHost: footerHost(),
    });
    editor.render();
}

beforeAll(() => installActionDelegation());

beforeEach(() => {
    document.body.innerHTML = `<div class="task-picker-dialog">
        <div class="task-picker-frame"><div id="task-picker-preset-bar"></div><span data-preset-says hidden></span>
            <div id="task-picker-option-fields"></div></div>
        <div class="modal-footer"><div class="modal-footer__actions">
            <div id="task-picker-run-mode-host" class="task-picker-footer-run-mode"></div>
            <button type="button" data-action="task-picker.close">Cancel</button>
        </div></div></div>`;
    window.htmx = {ajax: vi.fn((_method, url) => {
        const id = new URL(url, 'http://localhost').searchParams.get('selected_preset_id') || '';
        const bar = document.getElementById('task-picker-preset-bar');
        bar.innerHTML = `<div data-presets='${JSON.stringify([preset])}' data-selected-preset-id="${id}"></div>`;
        bar.dispatchEvent(new CustomEvent('htmx:afterSettle'));
    })};
});

afterEach(() => {
    editor?.destroy();
    delete window.htmx;
    document.body.innerHTML = '';
});

describe('the run mode switch in the footer', () => {
    it.each([['with a tab strip', tabbed], ['with no tab strip', untabbed]])('sits in the footer for a task %s, and nowhere in the frame', (_name, def) => {
        mount(def);

        expect(footerHost().querySelectorAll('[data-run-mode-switch] [data-run-mode-value]')).toHaveLength(2);
        expect(frame().querySelector('[data-run-mode-switch]')).toBeNull();
        expect(frame().querySelector('[data-run-mode-row]')).toBeNull();
    });

    it('drives the form, and the dialog\'s buttons follow it', () => {
        mount(tabbed);
        footerHost().querySelector('[data-run-mode-value="dry"]').click();

        expect(editor.isDryRun()).toBe(true);
        expect(editor.collect().dry_run).toBe(true);
        expect(dialog().classList.contains('is-dry-run')).toBe(true);
        expect(footerHost().querySelector('[data-run-mode-value="dry"]').getAttribute('aria-pressed')).toBe('true');

        footerHost().querySelector('[data-run-mode-value="live"]').click();
        expect(dialog().classList.contains('is-dry-run')).toBe(false);
    });

    it('is set again by a preset that saved Dry Run', async () => {
        mount(tabbed);
        await editor.loadPresets();
        await editor.selectPreset(4);

        expect(editor.isDryRun()).toBe(true);
        expect(footerHost().querySelector('[data-run-mode-value="dry"]').getAttribute('aria-pressed')).toBe('true');
        expect(dialog().classList.contains('is-dry-run')).toBe(true);
    });

    it('keeps its place in the frame for an editor with no footer, such as the preset editor on the settings pages', () => {
        editor = createTaskOptionsEditor(document.getElementById('task-picker-option-fields'), tabbed, {idPrefix: ''});
        editor.render();

        expect(footerHost().children).toHaveLength(0);
        expect(frame().querySelectorAll('[data-run-mode-switch]')).toHaveLength(1);
    });
});
