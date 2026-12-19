/**
 * Tests for task-picker-fields.js: the Run Task panel's option form markup, the filter
 * helpers and the fold summaries.
 *
 * Mirrors: web/assets/js/app/task-picker-fields.js
 */

import {afterEach, beforeEach, describe, expect, it} from 'vitest';
import {
    expandFilterField,
    readFieldValue,
    refreshFilterSummary,
    refreshFoldSummaries,
    refreshSwitchDependents,
    removeFilterField,
    renderOptionFields,
    setTokenFieldValues,
    suggestedCatalogs,
    taskNoticesHtml,
} from 'app/task-picker-fields';
import {normalizedFieldDefault} from 'app/task-field-defaults';
import {setHelpTopics} from 'app/help-topics';
import {getTokenField, initTokenFieldsAuto} from 'app/token-field';
import {installTaskKeys, TASK_KEYS} from './support/task-keys-fixture.js';

/** The notices a host shows above the form. @param {Record<string, unknown>} def */
function notices(def) {
    const host = document.createElement('div');
    host.innerHTML = taskNoticesHtml(def);
    return host;
}

/** @param {Record<string, unknown>} def @param {Record<string, unknown>} [values] */
function render(def, values = {}) {
    const host = document.createElement('div');
    host.innerHTML = renderOptionFields(def, values);
    document.body.appendChild(host);
    return host;
}

afterEach(() => {
    document.body.innerHTML = '';
    delete window.mediaUiBootstrap;
});

beforeEach(() => {
    const references = {
        defaults: ['Tasks', '/settings/tasks?setting=tasks.defaults#run-options'],
        check_file_use: ['Tasks', '/settings/tasks#file-use-checks'],
        include_extensions: ['Scanning', '/settings/scanning#extension-groups'],
        exclude_extensions: ['Scanning', '/settings/scanning#extension-groups'],
        update_version_tag: ['File Naming', '/settings/file-naming#version-tag'],
        ask_connections_to_rescan: ['Connections', '/settings/connections'],
    };
    window.mediaUiBootstrap = {
        runOptionReferences: Object.fromEntries(Object.entries(references).map(([key, [page, href]]) => [key, {
            text: `Settings → ${page}`,
            html: `<span class="text-emphasis">Settings → <a class="reference-link" href="${href}" aria-label="Settings → ${page}">${page}</a></span>`,
        }])),
        settingNameReferences: {
            'Skip Hidden Paths': '<span class="text-emphasis"><a class="reference-link" href="/settings/scanning#indexing" aria-label="Skip Hidden Paths">Skip Hidden Paths</a></span>',
        },
    };
});

describe('a setting named in an option description', () => {
    it('is bold and leads to the setting, in the description and in the warning', () => {
        const host = render({options_schema: [{
            key: 'hidden_files', type: 'checkbox', label: 'Hide Output Files',
            description: 'Hidden while Skip Hidden Paths is on.',
            warning: 'The files are left out of the Media Table and of scans while Skip Hidden Paths is on.',
        }]});
        const links = [...host.querySelectorAll('.option-row-desc .text-emphasis .reference-link')];

        expect(links.map((a) => a.textContent)).toEqual(['Skip Hidden Paths', 'Skip Hidden Paths']);
        expect(links[0].getAttribute('href')).toBe('/settings/scanning#indexing');
        expect(host.querySelector('.option-row-desc').textContent)
            .toBe('Hidden while Skip Hidden Paths is on. The files are left out of the Media Table and of scans while Skip Hidden Paths is on.');
    });
});

describe('an option or a choice named in an option description', () => {
    it('is set in semibold as a name, in the description and in the warning, each whole name once', () => {
        const host = render({options_schema: [{
            key: 'found', type: 'select', label: 'Found Files',
            options: [{value: 'list', label: 'List Only'}, {value: 'record', label: 'Record in Trash'}, {value: 'delete', label: 'Delete'}],
            description: 'List Only names each file, Record in Trash lists them in Trash, and Delete <removes> them.',
            warning: 'Deleted files are gone, so a Delete run cannot be undone, and Dry Run & Report still lists.',
            names: ['Dry Run & Report', 'Record in Trash', 'List Only', 'Delete'],
        }]});
        const desc = host.querySelector('.option-row-desc');

        expect([...desc.querySelectorAll('.option-name')].map((span) => span.textContent))
            .toEqual(['List Only', 'Record in Trash', 'Delete', 'Delete', 'Dry Run & Report']);
        expect(desc.textContent).toBe('List Only names each file, Record in Trash lists them in Trash, and Delete <removes> them. '
            + 'Deleted files are gone, so a Delete run cannot be undone, and Dry Run & Report still lists.');
    });
});

describe('a settings page the server marked in an option description', () => {
    it('is the link to the page alone, outside any name, and a marked setting is its link too', () => {
        const host = render({options_schema: [{
            key: 'include_extensions', type: 'tag-input', label: 'Include Extensions', group: 'master',
            description: 'The extension groups are defined on the \u2061Settings \u2192 Scanning\u2062 page, and \u2061Skip Hidden Paths\u2062 hides more.',
        }]});
        const desc = host.querySelector('.option-row-desc');
        const links = [...desc.querySelectorAll('.reference-link')];

        expect(links.map((a) => a.textContent)).toEqual(['Scanning', 'Skip Hidden Paths']);
        expect(links.every((a) => a.closest('.option-name') === null)).toBe(true);
        expect(desc.querySelectorAll('.option-name')).toHaveLength(0);
        expect(desc.textContent).toBe('The extension groups are defined on the Settings \u2192 Scanning page, and Skip Hidden Paths hides more.');
    });
});

describe('a name the server marked in an option description', () => {
    it('is set in semibold as a name once, and the option names around it are still marked', () => {
        const host = render({options_schema: [{
            key: 'scope', type: 'select', label: 'Track Scope',
            options: [{value: 'audio', label: 'Audio Only'}, {value: 'both', label: 'Both Kinds'}],
            description: 'Audio Only compares the audio, and \u2061Subtitles\u2062 opens on <the> \u2061Settings \u2192 Tasks\u2062 page.',
            warning: 'Both Kinds reads \u2061Edit Subtitles\u2062 too.',
            names: ['Both Kinds', 'Audio Only'],
        }]});
        const desc = host.querySelector('.option-row-desc');

        expect([...desc.querySelectorAll('.option-name')].map((span) => span.textContent))
            .toEqual(['Audio Only', 'Subtitles', 'Settings \u2192 Tasks', 'Both Kinds', 'Edit Subtitles']);
        expect(desc.textContent).toBe('Audio Only compares the audio, and Subtitles opens on <the> Settings \u2192 Tasks page. Both Kinds reads Edit Subtitles too.');
        expect(desc.textContent).not.toMatch(/[\u2061\u2062]/);
    });
});

const SECTIONS = {
    mode: 'Run Mode', filters: 'File Filters', selection: 'Selection', logging: 'Logging',
    processing: 'Processing', pacing: 'Pacing', side_effects: 'After the Run',
};

describe('an option that depends on a switch', () => {
    const def = {options_schema: [
        {key: 'shorten_show_title', type: 'checkbox', label: "Shorten the Show's Title"},
        {key: 'fewest_show_title_characters', type: 'number', label: "Fewest Characters Kept in the Show's Title", depends_on: 'shorten_show_title'},
    ]};
    const dependent = (host) => host.querySelector('[data-option-key="fewest_show_title_characters"]').closest('.task-picker-field');

    it('is folded away while the switch is off and shown once it is on', () => {
        const host = document.createElement('div');
        host.innerHTML = renderOptionFields(def, {shorten_show_title: false, fewest_show_title_characters: 3});

        refreshSwitchDependents(host);
        expect(dependent(host).classList.contains('task-picker-field--switched-off')).toBe(true);

        host.querySelector('[data-option-key="shorten_show_title"]').checked = true;
        refreshSwitchDependents(host);
        expect(dependent(host).classList.contains('task-picker-field--switched-off')).toBe(false);
    });

    it('is folded away while a switch above its own switch is off, as a master switch covers its parts', () => {
        const chain = {options_schema: [
            {key: 'modify_lines', type: 'checkbox', label: 'Merge and Split Cues'},
            {key: 'merge_repeating_lines', type: 'checkbox', label: 'Merge Duplicate Cues', depends_on: 'modify_lines'},
            {key: 'only_merge_duplicate', type: 'checkbox', label: 'Merge Duplicates Only', depends_on: 'merge_repeating_lines'},
        ]};
        const host = document.createElement('div');
        host.innerHTML = renderOptionFields(chain, {modify_lines: false, merge_repeating_lines: true, only_merge_duplicate: true});
        const off = (key) => host.querySelector(`[data-option-key="${key}"]`).closest('.task-picker-field').classList.contains('task-picker-field--switched-off');

        refreshSwitchDependents(host);
        expect(off('merge_repeating_lines')).toBe(true);
        expect(off('only_merge_duplicate')).toBe(true);

        host.querySelector('[data-option-key="modify_lines"]').checked = true;
        refreshSwitchDependents(host);
        expect(off('merge_repeating_lines')).toBe(false);
        expect(off('only_merge_duplicate')).toBe(false);
    });

    it('folds away a heading whose options are all folded away by their switch', () => {
        const grouped = {options_schema: [
            {key: 'modify_lines', type: 'checkbox', label: 'Merge and Split Cues', heading: 'Mode'},
            {key: 'merge_too_fast', type: 'checkbox', label: 'Merge Fast Cues', heading: 'Merging', depends_on: 'modify_lines'},
            {key: 'merge_overlapping', type: 'checkbox', label: 'Merge Overlapping Cues', heading: 'Merging', depends_on: 'modify_lines'},
        ]};
        const host = document.createElement('div');
        host.innerHTML = renderOptionFields(grouped, {modify_lines: false});
        const heading = (text) => Array.from(host.querySelectorAll('.option-group-label')).find((label) => label.textContent === text);

        refreshSwitchDependents(host);
        expect(heading('Merging').hidden).toBe(true);
        expect(heading('Mode').hidden).toBe(false);

        host.querySelector('[data-option-key="modify_lines"]').checked = true;
        refreshSwitchDependents(host);
        expect(heading('Merging').hidden).toBe(false);
    });

    it('folds away a More Options fold whose options are all folded away by their switch', () => {
        const grouped = {options_schema: [
            {key: 'cleaning_purge_ads', type: 'checkbox', label: 'Advertisements'},
            {key: 'strings_to_keep', type: 'tag-input', label: 'Strings to Keep', folded: true, depends_on: 'cleaning_purge_ads'},
            {key: 'strings_to_remove', type: 'tag-input', label: 'Strings to Remove', folded: true, depends_on: 'cleaning_purge_ads'},
        ]};
        const host = document.createElement('div');
        host.innerHTML = renderOptionFields(grouped, {cleaning_purge_ads: false});
        const fold = () => /** @type {HTMLElement} */ (host.querySelector('[data-more]'));

        refreshSwitchDependents(host);
        expect(fold().hidden).toBe(true);

        host.querySelector('[data-option-key="cleaning_purge_ads"]').checked = true;
        refreshSwitchDependents(host);
        expect(fold().hidden).toBe(false);
    });

    it('is shown from the start when the switch starts on', () => {
        const host = document.createElement('div');
        host.innerHTML = renderOptionFields(def, {shorten_show_title: true, fewest_show_title_characters: 3});

        refreshSwitchDependents(host);
        expect(dependent(host).classList.contains('task-picker-field--switched-off')).toBe(false);
    });

    it('is left out of the option count of the fold that holds it while it is folded away', () => {
        const folded = {options_schema: def.options_schema.map((field) => ({...field, folded: true}))};
        const host = document.createElement('div');
        host.innerHTML = renderOptionFields(folded, {shorten_show_title: false, fewest_show_title_characters: 3});
        const count = () => host.querySelector('[data-more-meta]').textContent;

        refreshSwitchDependents(host);
        refreshFoldSummaries(host);
        expect(count()).toBe('1 option');

        host.querySelector('[data-option-key="shorten_show_title"]').checked = true;
        refreshSwitchDependents(host);
        refreshFoldSummaries(host);
        expect(count()).toBe('2 options');
    });
});

describe('folder fields', () => {
    it('renders a typed path and a folder browser outside libraries without creating another option', () => {
        const host = render({options_schema: [{key: 'destination_folder', type: 'folder', label: 'Destination folder'}]}, {destination_folder: '/tracks/<audio>'});
        const input = host.querySelector('[data-option-key="destination_folder"]');
        expect(readFieldValue(input)).toBe('/tracks/<audio>');
        expect(host.querySelectorAll('[data-option-key]')).toHaveLength(1);
        expect(host.querySelector('[data-directory-picker]').dataset.directoryScope).toBe('outside-libraries');
        expect(host.querySelector('label').htmlFor).toBe(input.id);
        input.value = '/new/path';
        expect(readFieldValue(input)).toBe('/new/path');
    });

    it('draws Browse as a button of its own beside the box, at the height of the box', () => {
        const host = render({options_schema: [{key: 'destination_folder', type: 'folder', label: 'Destination folder'}]});
        const control = host.querySelector('[data-directory-control]');
        const button = control.querySelector('[data-directory-picker]');

        expect(control.classList.contains('task-picker-folder-control')).toBe(true);
        expect(control.classList.contains('control-affix')).toBe(false);
        expect(button.classList.contains('btn')).toBe(true);
        expect(button.classList.contains('btn--sm')).toBe(false);
        expect(button.textContent.trim()).toBe('Browse');
    });
});

describe('a task whose options a connected app has something to say about', () => {
    it('asks for its notices when the options open, and no other task does', () => {
        const asked = notices({key: '1708a5da', live_notices: true}).querySelector('[hx-get]');
        expect(asked?.getAttribute('hx-get')).toBe('/partials/tasks/live-notices?task_key=1708a5da');
        expect(asked?.getAttribute('hx-trigger')).toBe('load');
        expect(notices({key: '1708a5da', live_notices: false}).querySelector('[hx-get]')).toBeNull();
        expect(notices({key: '1708a5da'}).innerHTML).toBe('');
    });
});

describe('date fields', () => {
    it("renders Tabularr's own date field with its bounds, not the browser's picker, and reads its value as YYYY-MM-DD", () => {
        const host = render({options_schema: [{key: 'as_of', type: 'date', label: 'Date', min: '2020-01-01', max: '"x'}]}, {as_of: '2026-10-25'});
        const input = /** @type {HTMLInputElement} */ (host.querySelector('[data-option-key="as_of"]'));
        const field = /** @type {HTMLElement} */ (input.closest('[data-date-field]'));

        expect(input.type).toBe('text');
        expect(field.dataset.dateField).toBe('date');
        expect(field.dataset.min).toBe('2020-01-01');
        expect(field.dataset.max).toBe('"x');
        expect(host.querySelector('input[type="date"]')).toBeNull();
        expect(readFieldValue(input)).toBe('2026-10-25');
        expect(host.querySelector('label')?.htmlFor).toBe(input.id);
    });

    it('opens blank when the date is blank', () => {
        const host = render({options_schema: [{key: 'as_of', type: 'date', label: 'Date'}]}, {as_of: ''});

        expect(readFieldValue(host.querySelector('[data-option-key="as_of"]'))).toBe('');
    });
});

describe('text fields with suggestions', () => {
    const FONT = {
        key: 'cover_font', type: 'text', label: 'Font',
        suggestions: [
            {value: 'Arial', label: 'Arial', description: 'Windows and Mac have it.'},
            {value: 'Noto Sans', label: 'Noto Sans', description: 'Plex Media Server ships it.'},
        ],
    };

    it('offers the suggestions in a free text combobox with each note as a second line', () => {
        const host = render({options_schema: [FONT]}, {cover_font: 'Comic Neue'});
        const control = /** @type {HTMLElement} */ (host.querySelector('[data-option-key="cover_font"]'));
        const config = JSON.parse(control.dataset.combo || '{}');

        expect(control.dataset.fieldType).toBe('select');
        expect(config.allowFreeText).toBe(true);
        expect(config.options).toEqual([
            {value: 'Arial', label: 'Arial', description: 'Windows and Mac have it.'},
            {value: 'Noto Sans', label: 'Noto Sans', description: 'Plex Media Server ships it.'},
        ]);
        expect(readFieldValue(control)).toBe('Comic Neue');
        expect(host.querySelector('label')?.htmlFor).toBe(control.id + '-input');
    });

    it('keeps a plain text box for a text field with no suggestions', () => {
        const host = render({options_schema: [{key: 'cover_font', type: 'text', label: 'Font'}]}, {cover_font: 'Arial'});

        expect(host.querySelector('input[type="text"][data-option-key="cover_font"]')).not.toBeNull();
    });
});

describe('task notices', () => {
    it('leaves the description, the notice and the target out of the form', () => {
        const host = render({
            description: 'Remove unwanted audio.', notice: {type: 'info', message: 'Every file keeps audio.'},
            options_schema: [{key: 'crf', type: 'number', label: 'Quality'}],
        });

        expect(host.textContent).not.toContain('Remove unwanted audio.');
        expect(host.querySelector('.callout')).toBeNull();
        expect(host.querySelector('[data-target-chip]')).toBeNull();
    });

    it.each([
        ['info', 'fa-circle-info'],
        ['warning', 'fa-triangle-exclamation'],
        ['danger', 'fa-circle-exclamation'],
    ])('shows a %s notice', (type, icon) => {
        const message = 'The entire file is skipped if no audio would remain.';
        const notice = notices({description: 'Remove unwanted audio.', notice: {type, message}}).querySelector('.callout');

        expect(notice.classList.contains(`callout--${type}`)).toBe(true);
        expect(notice.querySelector('i').classList.contains(icon)).toBe(true);
        expect(notice.querySelector('span').textContent).toBe(message);
    });

    it.each([undefined, null, {type: 'info', message: ''}, {type: 'warning', message: '  '}])(
        'omits an absent or empty notice', (notice) => {
            expect(notices({notice}).innerHTML).toBe('');
        },
    );

    it('escapes notice text and limits the callout type to supported classes', () => {
        const message = '<img src=x onerror=alert(1)> & audio';
        const notice = notices({notice: {type: 'danger" onclick="alert(1)', message}}).querySelector('.callout');

        expect(notice.querySelector('img')).toBeNull();
        expect(notice.textContent).toBe(message);
        expect(notice.hasAttribute('onclick')).toBe(false);
        expect(notice.classList.contains('callout--info')).toBe(true);
    });
});

describe('an option that states a warning', () => {
    const host = document.createElement('div');
    host.innerHTML = renderOptionFields({
        options_schema: [
            {key: 'hide', type: 'checkbox', label: 'Hide Output Files', description: 'Names begin with a dot.', warning: 'Scans <leave> them out.'},
            {key: 'plain', type: 'checkbox', label: 'Keep Chapters', description: 'Chapters stay.'},
        ],
    }, {});
    const desc = (key) => host.querySelector(`[data-option-key="${key}"]`).closest('.option-row').querySelector('.option-row-desc');

    it('shows it after the description, behind the warning icon', () => {
        expect(desc('hide').textContent).toBe('Names begin with a dot. Scans <leave> them out.');
        const icon = desc('hide').querySelector('i.caveat-icon');
        expect(icon.getAttribute('aria-hidden')).toBe('true');
        expect(icon.classList.contains('fa-triangle-exclamation')).toBe(true);
    });

    it('draws no icon on an option without one', () => {
        expect(desc('plain').querySelector('i')).toBeNull();
    });
});

describe('an option that a help question explains', () => {
    const schema = {
        options_schema: [
            {key: 'save_watch_history', type: 'checkbox', label: 'Keep Watch History', description: 'Marks are kept.', help: {topic: 'subject:rename-keeps-watch-history', label: 'Why keep <watch> history?'}},
        ],
    };
    const desc = (host) => host.querySelector('[data-option-key="save_watch_history"]').closest('.option-row').querySelector('.option-row-desc');

    afterEach(() => setHelpTopics([]));

    it('ends its description with the question, which opens the help panel at the answer', () => {
        setHelpTopics(['subject:rename-keeps-watch-history']);
        const host = document.createElement('div');
        host.innerHTML = renderOptionFields(schema, {});
        const link = desc(host).querySelector('button[data-action="help.open"]');

        expect(desc(host).textContent).toBe('Marks are kept. Why keep <watch> history?');
        expect(link.dataset.helpTopic).toBe('subject:rename-keeps-watch-history');
        expect(link.classList.contains('btn--link')).toBe(true);
    });

    it('asks nothing while no help page answers it', () => {
        const host = document.createElement('div');
        host.innerHTML = renderOptionFields(schema, {});

        expect(desc(host).textContent).toBe('Marks are kept.');
    });
});

describe('renderOptionFields() panels', () => {
    const def = {
        id: 'find-multiple-audio-tracks',
        label: 'Find Multiple Audio Tracks',
        options_schema: [
            {
                key: 'bitrate_threshold_kbps',
                type: 'number',
                label: 'Bitrate threshold',
                description: 'Flag files above this rate.',
                unit: 'kbps',
                min: 1
            },
            {key: 'dry_run', type: 'checkbox', label: 'Dry run', group: 'master', section: 'mode'},
            {key: 'include_extensions', type: 'tag-input', label: 'Required extensions', group: 'master', section: 'filters'},
            {
                key: 'skip_processed',
                type: 'checkbox',
                label: 'Skip processed',
                description: 'Skip files this task has handled.',
                group: 'master',
                section: 'selection'
            },
            {
                key: 'delay_seconds',
                type: 'number',
                label: 'Delay between files',
                group: 'master',
                section: 'pacing',
                folded: true
            },
        ],
        default_options: {
            bitrate_threshold_kbps: 5000,
            dry_run: false,
            include_extensions: ['mkv'],
            skip_processed: true,
            delay: 0
        },
        master_sections: SECTIONS,
    };

    /** The panel a field is in. @param {Element} host @param {string} key */
    const panelOf = (host, key) => host.querySelector(`[data-option-key="${key}"]`).closest('[data-option-panel]').dataset.optionPanel;

    it('renders a tab for the task options and a tab for the run options, opened on the first', () => {
        const host = render(def);

        const tabs = Array.from(host.querySelectorAll('[role="tablist"] [role="tab"]'));
        expect(tabs.map((tab) => tab.textContent)).toEqual(['Task Options', 'Run Options']);
        expect(tabs.map((tab) => tab.getAttribute('aria-selected'))).toEqual(['true', 'false']);
        expect(tabs.map((tab) => tab.getAttribute('tabindex'))).toEqual(['0', '-1']);
        tabs.forEach((tab) => {
            const panel = document.getElementById(tab.getAttribute('aria-controls'));
            expect(panel.getAttribute('role')).toBe('tabpanel');
            expect(panel.getAttribute('aria-labelledby')).toBe(tab.id);
        });
        expect(Array.from(host.querySelectorAll('[data-option-panel]')).map((panel) => panel.hidden)).toEqual([false, true]);
        expect(panelOf(host, 'bitrate_threshold_kbps')).toBe('task');
        expect(panelOf(host, 'skip_processed')).toBe('run');
        expect(host.querySelector('[data-option-panel="run"] .task-picker-panel-note .reference-link').getAttribute('href'))
            .toBe('/settings/tasks?setting=tasks.defaults#run-options');
    });

    it('draws File Filters first on the Run Options tab, with the Add Filter menu', () => {
        const host = render(def);

        expect(panelOf(host, 'include_extensions')).toBe('run');
        const labels = Array.from(host.querySelectorAll('[data-option-panel="run"] .option-group-label')).map((l) => l.textContent);
        expect(labels.slice(0, 2)).toEqual(['File Filters', 'Selection']);
        expect(host.querySelector('[data-file-filters] [data-add-filter-menu]')).not.toBeNull();
        expect(host.querySelector('[data-option-key="include_extensions"]').closest('.task-picker-field')
            .classList.contains('task-picker-field--collapsed')).toBe(false);
    });

    it('puts the Live and Dry Run switch at the end of the strip', () => {
        const host = render(def);

        const strip = host.querySelector('.tabs');
        expect(strip.lastElementChild.hasAttribute('data-run-mode-switch')).toBe(true);
        expect(Array.from(strip.querySelectorAll('[data-run-mode-value]')).map((b) => b.textContent)).toEqual(['Live', 'Dry Run']);
        const bare = render({...def, options_schema: def.options_schema.filter((f) => f.key !== 'dry_run')});
        expect(bare.querySelector('[data-run-mode-switch]')).toBeNull();
    });

    it('draws no strip for a task with only options of its own, and keeps its switch', () => {
        const host = render({...def, options_schema: def.options_schema.filter((f) => f.group !== 'master' || f.section === 'mode')});

        expect(host.querySelector('[role="tablist"]')).toBeNull();
        expect(host.querySelectorAll('[data-option-panel]')).toHaveLength(1);
        const panel = host.querySelector('[data-option-panel="task"]');
        expect(panel.hidden).toBe(false);
        expect(panel.hasAttribute('role')).toBe(false);
        expect(host.querySelector('[data-run-mode-row] [data-run-mode-switch]')).not.toBeNull();
    });

    it('links each shared option to the setting its description names', () => {
        const references = [
            ['check_file_use', 'selection', 'Tasks', '/settings/tasks#file-use-checks'],
            ['include_extensions', 'filters', 'Scanning', '/settings/scanning#extension-groups'],
            ['exclude_extensions', 'filters', 'Scanning', '/settings/scanning#extension-groups'],
            ['update_version_tag', 'side_effects', 'File Naming', '/settings/file-naming#version-tag'],
            ['ask_connections_to_rescan', 'side_effects', 'Connections', '/settings/connections'],
        ];
        const host = render({
            ...def,
            options_schema: references.map(([key, section, page]) => ({
                key, section, group: 'master', type: 'checkbox', label: key,
                description: `Choose this in Settings → ${page}.`,
            })),
        });

        for (const [key, , page, href] of references) {
            const row = host.querySelector(`[data-option-key="${key}"]`).closest('.option-row');
            expect(row.querySelector('.text-emphasis').textContent).toBe(`Settings → ${page}`);
            expect(row.querySelector('.reference-link').getAttribute('href')).toBe(href);
            expect(row.querySelector('.option-row-desc').textContent).toBe(`Choose this in Settings → ${page}.`);
        }
    });

    it('preserves reference markup supplied by PHP when its presentation changes', () => {
        window.mediaUiBootstrap.runOptionReferences.defaults.html = '<a class="new-reference" href="/settings/tasks#run-options">Settings / Tasks</a>';
        const host = render(def);

        expect(host.querySelector('.task-picker-panel-note .new-reference').textContent).toBe('Settings / Tasks');
        expect(host.querySelector('.task-picker-panel-note .reference-link')).toBeNull();
    });

    it('keeps task descriptions as escaped text', () => {
        const host = render({
            ...def,
            options_schema: [{
                key: 'custom', type: 'text', label: 'Custom',
                description: '<img src=x> Settings → Tasks',
            }],
        });
        const row = host.querySelector('[data-option-key="custom"]').closest('.option-row');

        expect(row.querySelector('img')).toBeNull();
        expect(row.querySelector('.reference-link')).toBeNull();
        expect(row.querySelector('.option-row-desc').textContent).toBe('<img src=x> Settings → Tasks');
    });

    it('links a task extension group description to Scanning', () => {
        const host = render({
            ...def,
            options_schema: [{
                key: 'video_extensions', type: 'tag-input', suggest: 'extension',
                label: 'Video extensions',
                description: 'Settings → Scanning defines the groups.',
            }],
        });
        const row = host.querySelector('[data-option-key="video_extensions"]').closest('.option-row');

        expect(row.querySelector('.text-emphasis').textContent).toBe('Settings → Scanning');
        expect(row.querySelector('.reference-link').getAttribute('href'))
            .toBe('/settings/scanning#extension-groups');
    });

    it('renders the run mode as a hidden input outside every panel', () => {
        const host = render(def, {dry_run: true});

        const input = host.querySelector('[data-option-key="dry_run"]');
        expect(input.hasAttribute('data-run-mode')).toBe(true);
        expect(input.hidden).toBe(true);
        expect(input.checked).toBe(true);
        expect(input.closest('[data-option-panel]')).toBeNull();
        expect(host.querySelector('[data-reset-key="dry_run"]')).toBeNull();
    });

    it('marks a live-only field so the dialog can hide it during a dry run', () => {
        const host = render({
            ...def,
            options_schema: [
                ...def.options_schema,
                {key: 'finished_output', type: 'select', label: 'Finished Output', group: 'master', section: 'processing', live_only: true, options: [{value: 'always-wait', label: 'Always Wait'}, {value: 'wait-when-unsure', label: 'Wait When Unsure'}, {value: 'install', label: 'Install'}]},
            ],
        });

        const rowOf = (key) => host.querySelector(`[data-option-key="${key}"]`).closest('.option-row');
        expect(rowOf('finished_output').hasAttribute('data-live-only')).toBe(true);
        expect(rowOf('skip_processed').hasAttribute('data-live-only')).toBe(false);
    });

    it('renders every description inline under a bold label, as a settings row does', () => {
        const host = render(def);

        const rowOf = (key) => host.querySelector(`[data-option-key="${key}"]`).closest('.option-row');
        expect(rowOf('bitrate_threshold_kbps').querySelector('.option-row-desc').textContent).toBe('Flag files above this rate.');
        expect(rowOf('skip_processed').querySelector('.option-row-desc').textContent).toBe('Skip files this task has handled.');
        expect(rowOf('skip_processed').querySelector('.option-row-title').textContent).toBe('Skip processed');
    });

    it('draws a checkbox as the settings switch', () => {
        const host = render(def);

        const input = host.querySelector('[data-option-key="skip_processed"]');
        expect(input.closest('.switch')).not.toBeNull();
        expect(input.closest('.option-row').classList.contains('option-row--toggle')).toBe(true);
        expect(input.checked).toBe(true);
    });

    it('renders min, max and step, and the unit inside the field', () => {
        const host = render(def);

        const input = host.querySelector('[data-option-key="bitrate_threshold_kbps"]');
        expect(input.getAttribute('min')).toBe('1');
        expect(input.closest('.control-affix').querySelector('.control-affix-unit').textContent).toBe('kbps');
        expect(input.closest('.control-affix').classList.contains('control-affix--with-unit')).toBe(true);
    });

    it('gives the unit of 1 in the singular', () => {
        const host = render({...def, options_schema: [{key: 'wait', type: 'number', label: 'Wait', unit: 'seconds'}], default_options: {wait: 1}});

        const chip = host.querySelector('[data-option-key="wait"]').closest('.control-affix').querySelector('.control-affix-unit');
        expect([chip.textContent, chip.dataset.unit]).toEqual(['second', 'seconds']);
    });

    it('says the zero label in place of the unit when a time limit is 0', () => {
        const host = render({...def, options_schema: [{key: 'run_time_limit_seconds', type: 'number', label: 'Time Limit Per Run', unit: 'seconds', zero_label: 'No Limit'}], default_options: {run_time_limit_seconds: 0}});

        const chip = host.querySelector('[data-option-key="run_time_limit_seconds"]').closest('.control-affix').querySelector('.control-affix-unit');
        expect([chip.textContent, chip.dataset.unit, chip.dataset.zeroLabel]).toEqual(['No Limit', 'seconds', 'No Limit']);
    });

    it('gives every row a hidden non-default dot', () => {
        const host = render(def);

        const dots = host.querySelectorAll('.option-row-reset');
        expect(dots.length).toBe(4);
        dots.forEach((dot) => expect(dot.hasAttribute('hidden')).toBe(true));
    });

    it('puts a folded field in a closed fold that counts it and titles its section', () => {
        const host = render(def);

        const fold = host.querySelector('[data-option-key="delay_seconds"]').closest('[data-more]');
        expect(fold).not.toBeNull();
        expect(fold.open).toBe(false);
        expect(fold.querySelector('.option-fold-title').textContent).toBe('Advanced');
        expect(fold.querySelector('[data-more-meta]').textContent).toBe('1 option');
        expect(fold.querySelector('.option-group-label').textContent).toBe('Pacing');
        expect(host.querySelector('[data-option-key="skip_processed"]').closest('[data-more]')).toBeNull();
    });

    it('never folds a required field', () => {
        const required = {
            ...def,
            options_schema: [{key: 'destination', type: 'text', label: 'Destination', required: true, folded: true}],
            default_options: {},
        };
        const host = render(required);

        expect(host.querySelector('[data-option-key="destination"]').closest('[data-more]')).toBeNull();
    });

    it('groups the task options under their headings and folds the folded ones into an Advanced fold', () => {
        const grouped = {
            id: 'extract-subtitles',
            label: 'Extract Subtitles',
            options_schema: [
                {key: 'languages', type: 'tag-input', label: 'Track languages', heading: 'Tracks'},
                {key: 'language_tag', type: 'checkbox', label: 'Add language suffix', heading: 'Output Files'},
                {key: 'track_numbers', type: 'checkbox', label: 'Add track numbers', heading: 'Output Files', folded: true},
                {key: 'clean', type: 'checkbox', label: 'Clean subtitles', heading: 'Cleaning'},
            ],
            default_options: {},
        };
        const host = render(grouped);
        const panel = host.querySelector('[data-option-panel="task"]');

        const visibleLabels = Array.from(panel.querySelectorAll(':scope > .option-group-label')).map((l) => l.textContent);
        expect(visibleLabels).toEqual(['Tracks', 'Output Files', 'Cleaning']);
        const fold = panel.querySelector('[data-more]');
        expect(fold.querySelector('.option-fold-title').textContent).toBe('Advanced');
        expect(fold.querySelector('[data-option-key="track_numbers"]')).not.toBeNull();
        expect(fold.querySelector('.option-group-label').textContent).toBe('Output Files');
    });

    it('gives a switch half a line and any other control the full line', () => {
        const toggles = {
            id: 't',
            options_schema: [
                {key: 'a', type: 'checkbox', label: 'A'},
                {key: 'b', type: 'checkbox', label: 'B'},
                {key: 'c', type: 'checkbox', label: 'C'},
                {key: 'd', type: 'text', label: 'D'},
            ],
            default_options: {},
        };
        const host = render(toggles);

        const halfLine = Array.from(host.querySelectorAll('[data-option-panel="task"] .option-row--toggle'))
            .map((row) => row.querySelector('[data-option-key]').getAttribute('data-option-key'));
        expect(halfLine).toEqual(['a', 'b', 'c']);
        expect(host.querySelector('[data-option-key="d"]').closest('.option-row').classList.contains('option-row--toggle')).toBe(false);
    });

    it('gives a switch with no other beside it the columns of the other controls', () => {
        /** @param {Array<[string, string]>} fields */
        const alone = (fields) => Array.from(render({
            id: 't',
            options_schema: fields.map(([key, type]) => ({key, type, label: key})),
            default_options: {},
        }).querySelectorAll('[data-option-panel="task"] .option-row--alone [data-option-key]'))
            .map((control) => control.getAttribute('data-option-key'));

        expect(alone([['a', 'text'], ['b', 'checkbox']])).toEqual(['b']);
        expect(alone([['a', 'checkbox'], ['b', 'text'], ['c', 'checkbox'], ['d', 'checkbox']])).toEqual(['a']);
        expect(alone([['a', 'checkbox'], ['b', 'checkbox']])).toEqual([]);
    });

    it('draws the only switch of a block where a switch sits in other tasks, not halfway along the line', () => {
        const host = render({key: 't', options_schema: [{key: 'search', type: 'checkbox', label: 'Search for Added Titles'}], default_options: {}});
        const row = host.querySelector('[data-option-key="search"]').closest('.option-row');

        expect(row.classList.contains('option-row--alone')).toBe(true);
    });

    it('lists a master field whose section is unknown under Run Options', () => {
        const stray = {
            id: 'stray',
            options_schema: [{
                key: 'mystery',
                type: 'checkbox',
                label: 'Mystery',
                group: 'master',
                section: 'brand_new'
            }],
            default_options: {},
            master_sections: SECTIONS,
        };
        const host = render(stray);

        expect(panelOf(host, 'mystery')).toBe('run');
    });

    it('falls back to built-in section titles when master_sections is missing', () => {
        const legacy = {
            id: 'legacy',
            options_schema: [{
                key: 'delay_seconds',
                type: 'number',
                label: 'Delay',
                group: 'master',
                section: 'pacing',
                folded: true
            }],
            default_options: {},
        };
        const host = render(legacy);

        expect(host.querySelector('[data-more] .option-group-label').textContent).toBe('Pacing');
    });

    it('draws no File Filters group for a task without filters', () => {
        const host = render({
            id: 'find-truncated', default_options: {},
            options_schema: [{key: 'skip_processed', type: 'checkbox', label: 'Skip processed', group: 'master', section: 'selection'}],
        });

        expect(host.querySelector('[data-file-filters]')).toBeNull();
        expect(host.querySelector('[data-add-filter-menu]')).toBeNull();
    });

    it('shows the Task Options tab first for a task with only run options, saying it has none of its own', () => {
        const host = render({
            key: 'find-truncated', default_options: {},
            options_schema: [{key: 'skip_processed', type: 'checkbox', label: 'Skip processed', group: 'master', section: 'selection'}],
        });

        const tabs = [...host.querySelectorAll('[role="tab"]')].map((tab) => tab.textContent.trim());
        expect(tabs).toEqual(['Task Options', 'Run Options']);
        const taskPanel = host.querySelector('[data-option-panel="task"]');
        expect(taskPanel.hidden).toBe(false);
        expect(taskPanel.textContent).toContain('This task has no options of its own.');
        expect(taskPanel.textContent).toContain('Run Options tab');
        expect(host.querySelector('[data-option-panel="run"]').hidden).toBe(true);
        expect(host.querySelector('[data-option-key="skip_processed"]').closest('[data-option-panel]').getAttribute('data-option-panel')).toBe('run');
    });

    it("points Edit Tracks' Task Options tab at the presets chosen above", () => {
        installTaskKeys();
        const host = render({
            key: TASK_KEYS.editTracks, default_options: {convert_to_mkv: false},
            options_schema: [
                {key: 'convert_to_mkv', type: 'checkbox', label: 'Convert Unsupported Videos to MKV', folded: true},
                {key: 'skip_processed', type: 'checkbox', label: 'Skip processed', group: 'master', section: 'selection'},
            ],
        });

        const taskPanel = host.querySelector('[data-option-panel="task"]');
        expect(taskPanel.textContent).toContain('Presets');
        expect(taskPanel.textContent).toContain('Edit Presets');
        expect(taskPanel.textContent).not.toContain('This task has no options of its own.');
        // The note stays beside the task's one option, which sits under Advanced.
        expect(taskPanel.querySelector('.option-fold [data-option-key="convert_to_mkv"]').checked).toBe(false);
    });

    it('says so when a task has no options', () => {
        const host = render({id: 'noop', options_schema: [], default_options: {}});

        expect(host.textContent).toContain('This task has no options.');
    });

    it('shows the caller-supplied value over the task default', () => {
        const host = render(def, {bitrate_threshold_kbps: 9000, skip_processed: false});

        expect(host.querySelector('[data-option-key="bitrate_threshold_kbps"]').getAttribute('value')).toBe('9000');
        expect(host.querySelector('[data-option-key="skip_processed"]').hasAttribute('checked')).toBe(false);
    });
});

describe('file filters', () => {
    const filterSchema = [
        {
            key: 'include_extensions',
            type: 'tag-input',
            suggest: 'extension',
            label: 'Required extensions',
            group: 'master',
            section: 'filters',
            heading: 'Extensions'
        },
        {
            key: 'exclude_extensions',
            type: 'tag-input',
            suggest: 'extension',
            label: 'Excluded extensions',
            group: 'master',
            section: 'filters',
            heading: 'Extensions'
        },
        {
            key: 'required_title_tags',
            type: 'tag-input',
            label: 'Required title tags',
            group: 'master',
            section: 'filters',
            heading: 'Title tags'
        },
        {
            key: 'required_title_tag_mode',
            type: 'select',
            label: 'Required tag matching',
            group: 'master',
            section: 'filters',
            heading: 'Title tags',
            options: ['any', 'all'],
            depends_on: 'required_title_tags'
        },
    ];
    const def = {
        id: 'convert',
        options_schema: filterSchema,
        default_options: {
            include_extensions: ['mkv'],
            exclude_extensions: [],
            required_title_tags: [],
            required_title_tag_mode: 'any'
        },
        master_sections: SECTIONS,
    };

    /** @param {Element} host @param {string} key */
    const isCollapsed = (host, key) => host.querySelector(`[data-option-key="${key}"]`)
        .closest('.task-picker-field').classList.contains('task-picker-field--collapsed');

    /** @param {Element} host */
    const offered = (host) => Array.from(host.querySelectorAll('[data-add-filter]:not([hidden])'))
        .map((item) => item.getAttribute('data-add-filter'));

    it('keeps a filter that carries a value on screen and folds the empty ones away', () => {
        const host = render(def);

        expect(isCollapsed(host, 'include_extensions')).toBe(false);
        expect(isCollapsed(host, 'exclude_extensions')).toBe(true);
        expect(isCollapsed(host, 'required_title_tags')).toBe(true);
    });

    it('still renders every folded filter, so the launch collects them all', () => {
        const host = render(def);

        const keys = Array.from(host.querySelectorAll('[data-option-key]')).map((el) => el.getAttribute('data-option-key'));
        filterSchema.forEach((f) => expect(keys).toContain(f.key));
    });

    it('offers each folded filter in the Add Filter menu under its heading, and no dependent', () => {
        const host = render(def);

        expect(offered(host)).toEqual(['exclude_extensions', 'required_title_tags']);
        const headings = Array.from(host.querySelectorAll('.task-picker-add-filter .menu-heading')).map((h) => h.textContent);
        expect(headings).toEqual(['Extensions', 'Title tags']);
    });

    it('hides the menu when every filter is already on screen', () => {
        const host = render(def, {exclude_extensions: ['tmp'], required_title_tags: ['4k']});

        expect(host.querySelector('[data-add-filter-menu]').hasAttribute('hidden')).toBe(true);
    });

    it('gives a filter a remove button and a dependent none', () => {
        const host = render(def, {required_title_tags: ['4k']});

        expect(host.querySelector('[data-remove-filter="required_title_tags"]')).not.toBeNull();
        expect(host.querySelector('[data-remove-filter="required_title_tag_mode"]')).toBeNull();
    });

    it('brings a filter and its dependent on screen, and drops it from the menu', () => {
        const host = render(def);

        expandFilterField(host, 'required_title_tags');

        expect(isCollapsed(host, 'required_title_tags')).toBe(false);
        expect(isCollapsed(host, 'required_title_tag_mode')).toBe(false);
        expect(offered(host)).toEqual(['exclude_extensions']);
    });

    it('hides a menu heading once every filter under it is on screen', () => {
        const host = render(def);

        expandFilterField(host, 'exclude_extensions');

        const groups = Array.from(host.querySelectorAll('[data-filter-group]'));
        expect(groups.map((g) => g.hidden)).toEqual([true, false]);
    });

    it('clears a removed filter, folds it away with its dependent and offers it again', () => {
        const host = render(def, {required_title_tags: ['4k']});

        removeFilterField(host, 'required_title_tags');

        expect(readFieldValue(host.querySelector('[data-option-key="required_title_tags"]'))).toEqual([]);
        expect(isCollapsed(host, 'required_title_tags')).toBe(true);
        expect(isCollapsed(host, 'required_title_tag_mode')).toBe(true);
        expect(offered(host)).toContain('required_title_tags');
    });

    it('says how many filters narrow the files', () => {
        const host = render(def);
        refreshFilterSummary(host);
        expect(host.querySelector('[data-filter-count]').textContent).toBe('1 filter narrows the files.');

        setTokenFieldValues(host.querySelector('[data-option-key="exclude_extensions"]'), ['tmp']);
        refreshFilterSummary(host);
        expect(host.querySelector('[data-filter-count]').textContent).toBe('2 filters narrow the files.');
    });

    it('says so when nothing is filtered', () => {
        const host = render({...def, default_options: {}});
        refreshFilterSummary(host);

        expect(host.querySelector('[data-filter-count]').textContent).toBe('No filters. Every selected file is processed.');
    });
});

describe('refreshFoldSummaries()', () => {
    const def = {
        id: 'x',
        options_schema: [
            {
                key: 'log_reasoning',
                type: 'checkbox',
                label: 'Log per-file reasoning',
                group: 'master',
                section: 'logging',
                folded: true
            },
            {key: 'force', type: 'checkbox', label: 'Force', group: 'master', section: 'processing', folded: true},
        ],
        default_options: {},
        master_sections: SECTIONS,
    };

    it('adds how many options inside the fold are changed', () => {
        const host = render(def);
        host.querySelector('[data-reset-key="force"]').hidden = false;

        refreshFoldSummaries(host);

        const meta = host.querySelector('[data-more-meta]');
        expect(meta.textContent).toBe('2 options, 1 changed');
        expect(meta.querySelector('.option-fold-changed').textContent).toBe('1 changed');
    });

    it('drops the changed count once nothing inside is changed', () => {
        const host = render(def);
        host.querySelector('[data-reset-key="force"]').hidden = false;
        refreshFoldSummaries(host);
        host.querySelector('[data-reset-key="force"]').hidden = true;

        refreshFoldSummaries(host);

        expect(host.querySelector('[data-more-meta]').textContent).toBe('2 options');
    });
});

describe('list options', () => {
    const def = {
        id: 'extract-subtitles',
        label: 'Extract Subtitles',
        options_schema: [
            {key: 'plain', type: 'text', label: 'Plain text'},
            {key: 'languages', type: 'tag-input', label: 'Track languages', suggest: 'subtitle-language'},
            {key: 'formats', type: 'tag-input', label: 'Subtitle formats', suggest: 'subtitle-format'},
            {key: 'keywords', type: 'tag-input', label: 'Keywords'},
            {key: 'order', type: 'ordered-list', label: 'Order', suggest: 'subtitle-language'},
            {key: 'include_extensions', type: 'tag-input', suggest: 'extension', label: 'Required extensions', group: 'master', section: 'filters'},
        ],
        default_options: {plain: '', languages: ['en', 'und'], formats: 'srt, ass', keywords: [], order: ['ja', 'en'], include_extensions: ['.MKV']},
        master_sections: SECTIONS,
    };

    /** @param {Element} host @param {string} key */
    const control = (host, key) => /** @type {HTMLElement} */ (host.querySelector(`[data-option-key="${key}"]`));

    /** @param {Element} host @param {string} key */
    const config = (host, key) => JSON.parse(control(host, key).getAttribute('data-token-field') || 'null');

    /** @param {Element} target @param {string} key */
    const press = (target, key) => target.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true}));

    it('draws every list as a token field on the task options surface, with no comma hint', () => {
        const host = render(def);

        expect(config(host, 'languages')).toEqual({
            values: ['en', 'und'], surface: 'task-options', catalog: 'subtitle-language', orderable: false,
            inputId: 'picker-opt-languages-input',
        });
        expect(config(host, 'formats').values).toEqual(['srt', 'ass']);
        expect(config(host, 'keywords').catalog).toBeNull();
        expect(config(host, 'order')).toMatchObject({orderable: true, catalog: 'subtitle-language'});
        expect(host.textContent).not.toContain('Separate values with commas.');
        expect(control(host, 'plain').hasAttribute('data-token-field')).toBe(false);
    });

    it('draws an extension list as a token field on the extension catalog that drops a leading dot', () => {
        const host = render(def);

        expect(config(host, 'include_extensions')).toMatchObject({
            catalog: 'extension', surface: 'task-options', normalize: {lowercase: true, dropLeading: '.'},
        });
        expect(host.textContent).not.toContain('Separate extensions or @groups with commas.');

        initTokenFieldsAuto(host);
        const text = /** @type {HTMLInputElement} */ (control(host, 'include_extensions').querySelector('.token-field-text'));
        text.value = '.@Video';
        press(text, 'Enter');

        expect(readFieldValue(control(host, 'include_extensions'))).toEqual(['mkv', '@video']);
    });

    it('names the text input in the label, once the field is built', () => {
        const host = render(def);
        initTokenFieldsAuto(host);

        const label = /** @type {HTMLLabelElement} */ (host.querySelector('label[for="picker-opt-languages-input"]'));
        expect(label.control).toBe(control(host, 'languages').querySelector('.token-field-text'));
    });

    it('reads the values from the config before the field is built, and from the field after', () => {
        const host = render(def);
        expect(readFieldValue(control(host, 'languages'))).toEqual(['en', 'und']);

        initTokenFieldsAuto(host);
        const text = /** @type {HTMLInputElement} */ (control(host, 'keywords').querySelector('.token-field-text'));
        text.value = 'sample';
        press(text, 'Enter');
        text.value = 'extras';
        press(text, ',');

        expect(readFieldValue(control(host, 'keywords'))).toEqual(['sample', 'extras']);
    });

    it('writes values into the built field and its config alike', () => {
        const host = render(def);
        initTokenFieldsAuto(host);

        setTokenFieldValues(control(host, 'languages'), ['de']);

        expect(getTokenField('picker-opt-languages')?.getValues()).toEqual(['de']);
        expect(config(host, 'languages').values).toEqual(['de']);
        expect(readFieldValue(control(host, 'languages'))).toEqual(['de']);
    });

    it('lists the catalogs the token fields name, once each', () => {
        expect(suggestedCatalogs(def.options_schema)).toEqual(['subtitle-language', 'subtitle-format', 'extension']);
    });
});

describe('a title tag filter', () => {
    const def = {
        id: 'convert',
        options_schema: [
            {key: 'required_title_tags', type: 'tag-input', label: 'Required title tags', group: 'master', section: 'filters', heading: 'Title tags'},
        ],
        default_options: {required_title_tags: []},
        master_sections: SECTIONS,
    };

    it('takes the caret when the Add Filter menu brings it on screen, and is emptied by its remove button', () => {
        const host = render(def);
        initTokenFieldsAuto(host);
        const field = /** @type {HTMLElement} */ (host.querySelector('[data-option-key="required_title_tags"]'));

        expandFilterField(host, 'required_title_tags');
        expect(document.activeElement).toBe(field.querySelector('.token-field-text'));

        getTokenField(field.id)?.setValues(['anime']);
        refreshFilterSummary(host);
        expect(host.querySelector('[data-filter-count]').textContent).toBe('1 filter narrows the files.');

        removeFilterField(host, 'required_title_tags');
        expect(readFieldValue(field)).toEqual([]);
        refreshFilterSummary(host);
        expect(host.querySelector('[data-filter-count]').textContent).toBe('No filters. Every selected file is processed.');
    });
});

describe('options of row ids', () => {
    const schema = [
        {key: 'library_id', type: 'number', reference: 'library', label: 'Library'},
        {key: 'library_ids', type: 'tag-input', reference: 'library', label: 'Libraries'},
        {key: 'shelf', type: 'text', reference: 'library', label: 'Shelf'},
        {key: 'connection_ids', type: 'tag-input', suggest: 'connection', label: 'Connections'},
        {key: 'limit', type: 'number', label: 'Limit'},
        {key: 'run', type: 'number', reference: 'record', label: 'Run'},
    ];
    const controls = (values) => {
        const host = render({options_schema: schema}, values);
        initTokenFieldsAuto(host);
        return (key) => host.querySelector(`[data-option-key="${key}"]`);
    };

    it('are picked by name, one at a time where the option holds one', () => {
        expect(suggestedCatalogs(schema)).toEqual(['library', 'connection']);
        const control = controls({library_id: 4, library_ids: ['1', '2'], shelf: '3', connection_ids: ['7'], limit: 5, run: 6});

        expect(control('library_id').hasAttribute('data-token-field')).toBe(true);
        expect(JSON.parse(control('library_id').dataset.tokenField)).toMatchObject({catalog: 'library', maxValues: 1, values: ['4']});
        expect(JSON.parse(control('library_ids').dataset.tokenField)).toMatchObject({catalog: 'library', values: ['1', '2']});
        expect(control('limit')).toBeInstanceOf(HTMLInputElement);
        expect(control('run')).toBeInstanceOf(HTMLInputElement);
        expect(['library_id', 'library_ids', 'shelf', 'connection_ids', 'limit'].map((key) => readFieldValue(control(key))))
            .toEqual([4, ['1', '2'], '3', ['7'], 5]);
    });

    it('hold 0 where one is empty, which is its default', () => {
        const control = controls({library_id: 0});
        expect(getTokenField(control('library_id').id).getValues()).toEqual([]);
        expect(readFieldValue(control('library_id'))).toBe(0);
        expect(normalizedFieldDefault(schema[0], {library_id: 0})).toBe(0);
        expect(normalizedFieldDefault(schema[0], {})).toBe(0);
        expect(normalizedFieldDefault(schema[4], {})).toBeNull();

        getTokenField(control('library_id').id).setValues(['9']);
        expect(readFieldValue(control('library_id'))).toBe(9);
    });

    it('read their values before the field is built', () => {
        const host = render({options_schema: schema}, {library_id: 4});
        expect(readFieldValue(host.querySelector('[data-option-key="library_id"]'))).toBe(4);
    });
});
