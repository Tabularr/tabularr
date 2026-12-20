/**
 * Tests for the Run Task panel's remembered options in task-picker.js.
 *
 * A launch remembers only the fields whose value differs from the task's default, so an
 * untouched field follows the current default. An entry in the older all-fields shape reads
 * as empty.
 *
 * Mirrors: web/assets/js/app/task-picker.js
 */

import {afterEach, beforeEach, describe, expect, it} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {
    collectPickerOptions,
    loadRememberedPickerOptions,
    saveRememberedPickerOptions,
    showTaskPickerConfigure,
} from 'app/task-picker';
import {getTokenField} from 'app/token-field';

installActionDelegation();

const KEY = 'media_ui_task_options_convert-to-mp4';

/** A convert-to-mp4 definition whose extension defaults are the ones served today. */
function convertDef() {
    return {
        key: 'convert-to-mp4',
        label: 'Convert to MP4',
        options_schema: [
            {key: 'crf', type: 'number', label: 'Quality'},
            {key: 'dry_run', type: 'checkbox', label: 'Dry run', group: 'master', section: 'safety'},
            {key: 'include_extensions', type: 'tag-input', suggest: 'extension', label: 'Required extensions', group: 'master', section: 'filters'},
            {key: 'exclude_extensions', type: 'tag-input', suggest: 'extension', label: 'Excluded extensions', group: 'master', section: 'filters'},
        ],
        default_options: {crf: 20, dry_run: false, include_extensions: ['@video'], exclude_extensions: ['mp4']},
        master_sections: {safety: 'Safety', filters: 'File Filters'},
    };
}

/** The options an untouched panel collects for convertDef(). */
function untouchedOptions() {
    return {crf: 20, dry_run: false, include_extensions: ['@video'], exclude_extensions: ['mp4']};
}

/** @param {string} key */
function field(key) {
    return /** @type {HTMLInputElement} */ (document.querySelector(`[data-option-key="${key}"]`));
}

/** The values of a list option's token field. @param {string} key */
function tokens(key) {
    return getTokenField(`picker-opt-${key}`)?.getValues();
}

function banner() {
    return /** @type {HTMLElement} */ (document.getElementById('task-picker-saved-banner'));
}

let def;

beforeEach(() => {
    localStorage.clear();
    def = convertDef();
    window.appState.taskDefinitions = [def];
    window.appState.pickerTaskKey = def.key;
    document.body.innerHTML = `
        <div id="task-picker-browse"></div>
        <div id="task-picker-configure" hidden>
            <div id="task-picker-saved-banner" hidden></div>
            <button type="button" id="task-picker-reset-all" data-action="task-picker.reset-saved" hidden>Reset All</button>
            <div id="task-picker-option-fields"></div>
        </div>`;
});

afterEach(() => {
    localStorage.clear();
    window.appState.pickerTaskKey = null;
    window.appState.taskDefinitions = [];
    document.body.innerHTML = '';
});

describe('saving the launched options', () => {
    it('remembers only the fields that differ from the default, in the versioned shape', () => {
        saveRememberedPickerOptions(def, {...untouchedOptions(), crf: 24, dry_run: true});

        expect(JSON.parse(localStorage.getItem(KEY))).toEqual({
            version: 3,
            options: {crf: 24, dry_run: true},
        });
    });

    it('forgets the task when every field matches its default', () => {
        localStorage.setItem(KEY, JSON.stringify({version: 3, options: {crf: 24}}));

        saveRememberedPickerOptions(def, untouchedOptions());

        expect(localStorage.getItem(KEY)).toBeNull();
    });

    it('does not remember an option that is not a schema field', () => {
        saveRememberedPickerOptions(def, {...untouchedOptions(), preset_ids: [3], crf: 24});

        expect(JSON.parse(localStorage.getItem(KEY)).options).toEqual({crf: 24});
    });

    it('starts the request to the connections from its default on every launch', () => {
        def.options_schema.push({key: 'ask_connections_to_rescan', type: 'checkbox', group: 'master', section: 'side_effects'});
        def.default_options.ask_connections_to_rescan = true;
        saveRememberedPickerOptions(def, {...untouchedOptions(), ask_connections_to_rescan: false});
        expect(localStorage.getItem(KEY)).toBeNull();

        localStorage.setItem(KEY, JSON.stringify({version: 3, options: {ask_connections_to_rescan: false}}));
        expect(loadRememberedPickerOptions(def)).toEqual({});
        showTaskPickerConfigure(def);
        expect(field('ask_connections_to_rescan').checked).toBe(true);
    });

    it('remembers the value the panel collected after an edit, and nothing untouched', () => {
        showTaskPickerConfigure(def);
        getTokenField('picker-opt-include_extensions')?.setValues(['mkv', 'avi']);

        saveRememberedPickerOptions(def, collectPickerOptions());

        expect(JSON.parse(localStorage.getItem(KEY)).options).toEqual({include_extensions: ['mkv', 'avi']});
    });
});

describe('restoring the remembered options', () => {
    it('reads an entry in the older all-fields shape as empty', () => {
        // Job 26067 launched with this stored list, which was the default before 392410a61.
        localStorage.setItem(KEY, JSON.stringify({
            crf: 20,
            dry_run: false,
            include_extensions: ['avi', 'divx', 'flv', 'm2ts', 'm4v', 'mkv', 'mov', 'mpeg', 'mpg', 'mts', 'ts', 'webm', 'wmv'],
            exclude_extensions: [],
        }));

        expect(loadRememberedPickerOptions(def)).toEqual({});
    });

    it('drops a remembered value the current default now equals, and a field the schema lost', () => {
        localStorage.setItem(KEY, JSON.stringify({
            version: 3,
            options: {crf: 24, exclude_extensions: ['mp4'], removed_field: 'x'},
        }));

        expect(loadRememberedPickerOptions(def)).toEqual({crf: 24});
    });

    it('reads an entry carrying another version as empty', () => {
        localStorage.setItem(KEY, JSON.stringify({version: 1, options: {crf: 24}}));

        expect(loadRememberedPickerOptions(def)).toEqual({});
    });

    it('reads an entry of the older keys under the new ones, and stores it so', () => {
        localStorage.setItem(KEY, JSON.stringify({
            version: 2,
            options: {crf: 24, include_exts: ['mkv'], exclude_exts: ['mp4'], force: true, gone_option: 1},
        }));

        expect(loadRememberedPickerOptions(def)).toEqual({crf: 24, include_extensions: ['mkv']});
        expect(JSON.parse(localStorage.getItem(KEY))).toEqual({version: 3, options: {crf: 24, include_extensions: ['mkv']}});
    });

    it('keeps a remembered Force only on Split Multi-Episode Files, and a bitrate becomes kbps', () => {
        const split = {
            key: '0dd0c39e',
            options_schema: [{key: 'allow_unconfirmed_cuts', type: 'checkbox'}, {key: 'audio_bitrate_kbps', type: 'number'}],
            default_options: {allow_unconfirmed_cuts: false, audio_bitrate_kbps: 0},
        };
        localStorage.setItem('media_ui_task_options_0dd0c39e', JSON.stringify({version: 2, options: {force: true, audio_bitrate: '448k'}}));

        expect(loadRememberedPickerOptions(split)).toEqual({allow_unconfirmed_cuts: true, audio_bitrate_kbps: 448});
    });

    it('drops a remembered Search for Weaker Signs and keeps the even split', () => {
        const split = {
            key: '0dd0c39e',
            options_schema: [{key: 'allow_unconfirmed_cuts', type: 'checkbox'}],
            default_options: {allow_unconfirmed_cuts: false},
        };
        localStorage.setItem('media_ui_task_options_0dd0c39e', JSON.stringify({version: 3, options: {allow_unconfirmed_cuts: true, search_for_weaker_signs: true}}));

        expect(loadRememberedPickerOptions(split)).toEqual({allow_unconfirmed_cuts: true});

        saveRememberedPickerOptions(split, {allow_unconfirmed_cuts: true});
        expect(JSON.parse(localStorage.getItem('media_ui_task_options_0dd0c39e')).options).toEqual({allow_unconfirmed_cuts: true});
    });

    it('reads unparsable storage as empty', () => {
        localStorage.setItem(KEY, 'not-json');

        expect(loadRememberedPickerOptions(def)).toEqual({});
    });

    it('renders an untouched field at the current default beside a remembered change', () => {
        localStorage.setItem(KEY, JSON.stringify({version: 3, options: {crf: 24}}));

        showTaskPickerConfigure(def);

        expect(field('crf').value).toBe('24');
        expect(tokens('include_extensions')).toEqual(['@video']);
        expect(tokens('exclude_extensions')).toEqual(['mp4']);
        expect(document.querySelector('[data-reset-key="crf"]').hidden).toBe(false);
        expect(document.querySelector('[data-reset-key="include_extensions"]').hidden).toBe(true);
        expect(banner().hidden).toBe(false);
    });

    it('opens an older-shape entry on the current defaults with no banner', () => {
        localStorage.setItem(KEY, JSON.stringify({include_extensions: ['avi', 'mkv'], exclude_extensions: []}));

        showTaskPickerConfigure(def);

        expect(tokens('include_extensions')).toEqual(['@video']);
        expect(tokens('exclude_extensions')).toEqual(['mp4']);
        expect(banner().hidden).toBe(true);
    });

    it('carries a remembered change through the next launch unchanged', () => {
        localStorage.setItem(KEY, JSON.stringify({version: 3, options: {include_extensions: ['mkv']}}));
        showTaskPickerConfigure(def);

        saveRememberedPickerOptions(def, collectPickerOptions());

        expect(JSON.parse(localStorage.getItem(KEY))).toEqual({version: 3, options: {include_extensions: ['mkv']}});
    });
});

describe('the last-run settings banner', () => {
    it('carries no Reset of its own, and Reset All forgets the remembered options and renders the defaults', () => {
        localStorage.setItem(KEY, JSON.stringify({version: 3, options: {crf: 24}}));
        showTaskPickerConfigure(def);
        expect(field('crf').value).toBe('24');

        expect(banner().textContent).toBe('Filled from your last run');
        expect(banner().querySelector('button')).toBeNull();
        const reset = document.getElementById('task-picker-reset-all');
        expect(reset.hidden).toBe(false);
        reset.click();

        expect(localStorage.getItem(KEY)).toBeNull();
        expect(field('crf').value).toBe('20');
        expect(banner().hidden).toBe(true);
        expect(reset.hidden).toBe(true);
    });
});
