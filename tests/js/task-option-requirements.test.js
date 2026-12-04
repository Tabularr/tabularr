import {afterEach, beforeAll, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import cases from '../Fixtures/Tasks/option-set-cases.json';
import {hasRequiredOption, optionIsSet, REQUIRES_OPTION_MESSAGE, taskNoticesHtml} from 'app/task-picker-fields';
import {closeTaskPicker, showTaskPickerConfigure} from 'app/task-picker';

afterEach(() => {
    document.body.innerHTML = '';
    localStorage.clear();
});

describe('the shared PHP and JS set rule', () => {
    it.each(cases)('$name', ({value, set}) => {
        expect(optionIsSet(value)).toBe(set);
    });

    it('requires a named option and ignores other values', () => {
        expect(hasRequiredOption({requires_one_of: ['remove_sdh']}, {keep_forced: true})).toBe(false);
        expect(hasRequiredOption({requires_one_of: ['remove_sdh']}, {remove_sdh: true})).toBe(true);
        expect(hasRequiredOption({}, {})).toBe(true);
    });
});

describe('configured task launches', () => {
    const def = {
        key: 'remove-test', label: 'Remove Audio Tracks', category: 'audio',
        requires_one_of: ['languages_to_remove', 'max_channels', 'remove_commentary'],
        notice: {message: 'Every file keeps audio.', type: 'warning'},
        default_options: {languages_to_remove: [], max_channels: 0, remove_commentary: false},
        options_schema: [
            {key: 'languages_to_remove', type: 'tag-input', label: 'Audio languages to remove'},
            {key: 'max_channels', type: 'number', label: 'Maximum channels'},
            {key: 'remove_commentary', type: 'checkbox', label: 'Remove commentary tracks'},
            {key: 'required_text', type: 'text', label: 'Required text', required: true},
        ],
    };

    it('places the configuration notice above the task notice', () => {
        const html = taskNoticesHtml(def);
        expect(html.indexOf(REQUIRES_OPTION_MESSAGE)).toBeLessThan(html.indexOf('Every file keeps audio.'));
        const host = document.createElement('div');
        host.innerHTML = html;
        expect(host.querySelectorAll('aside.callout')).toHaveLength(2);
        expect(host.querySelector('aside').classList.contains('callout--info')).toBe(true);
    });

    /** The configure step of a task, with the two launch buttons and the footer's status line. */
    function configure(task) {
        document.body.innerHTML = `
            <div id="task-picker-configure"></div><div id="task-picker-option-fields"></div>
            <div id="task-picker-launch-status"></div>
            <button id="task-picker-launch-btn" data-action="task-picker.launch"></button>
            <button id="task-picker-launch-monitor-btn" data-action="task-picker.launch-monitor"></button>`;
        window.appState.taskDefinitions = [task];
        window.appState.pickerTaskKey = task.key;
        showTaskPickerConfigure(task);
    }

    const status = () => document.getElementById('task-picker-launch-status').textContent;
    const launch = () => document.getElementById('task-picker-launch-btn').click();
    const edit = (key, value) => {
        const input = document.querySelector(`[data-option-key="${key}"]`);
        input.value = value;
        input.dispatchEvent(new Event('input', {bubbles: true}));
    };

    beforeAll(() => installActionDelegation());

    afterEach(() => {
        closeTaskPicker();
        window.appState.taskDefinitions = [];
        vi.unstubAllGlobals();
    });

    it('keeps Run live, and names what is missing in place of a launch', () => {
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);
        configure(def);
        expect(document.getElementById('task-picker-launch-btn').disabled).toBe(false);

        launch();

        expect(status()).toBe('Set Required text first.');
        expect(document.activeElement.getAttribute('data-option-key')).toBe('required_text');
        expect(fetchMock).not.toHaveBeenCalledWith('/tasks/launch', expect.anything());

        edit('required_text', 'ready');
        expect(status()).toBe('');

        launch();
        expect(status()).toBe('Set Audio languages to remove, Maximum channels, or Remove commentary tracks first.');
        expect(fetchMock).not.toHaveBeenCalledWith('/tasks/launch', expect.anything());

        edit('max_channels', '6');
        launch();
        expect(status()).toBe('');
        expect(fetchMock).not.toHaveBeenCalledWith('/tasks/launch', expect.anything());
    });

    it.each([
        ['a switch', () => {
            const checkbox = document.querySelector('[data-option-key="remove_commentary"]');
            checkbox.checked = true;
            checkbox.dispatchEvent(new Event('change', {bubbles: true}));
        }, () => {
            const checkbox = document.querySelector('[data-option-key="remove_commentary"]');
            checkbox.checked = false;
            checkbox.dispatchEvent(new Event('change', {bubbles: true}));
        }],
        ['a list item', () => {
            const language = document.querySelector('#picker-opt-languages_to_remove .token-field-text');
            language.value = 'fr';
            language.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
        }, () => document.querySelector('#picker-opt-languages_to_remove .token-field-remove').click()],
        ['a number above zero', () => edit('max_channels', '6'), () => edit('max_channels', '0')],
    ])('takes %s as the set option, and asks again once it is taken back', (_name, set, unset) => {
        configure(def);
        edit('required_text', 'ready');
        set();
        unset();
        launch();
        expect(status()).toBe('Set Audio languages to remove, Maximum channels, or Remove commentary tracks first.');

        set();
        launch();
        expect(status()).toBe('');
    });

    it('opens the tab and the fold of the missing option', () => {
        configure({
            ...def,
            requires_one_of: ['hidden_one'],
            default_options: {},
            options_schema: [
                {key: 'other', type: 'text', label: 'Other'},
                {key: 'hidden_one', type: 'text', label: 'Hidden One', folded: true},
                {key: 'skip_processed', type: 'checkbox', label: 'Skip', group: 'master', section: 'selection'},
            ],
        });
        document.querySelector('[role="tab"][data-option-tab="run"]').click();
        expect(document.querySelector('[data-option-panel="task"]').hidden).toBe(true);

        launch();

        expect(document.querySelector('[data-option-panel="task"]').hidden).toBe(false);
        expect(document.querySelector('[data-more]').open).toBe(true);
        expect(document.activeElement.getAttribute('data-option-key')).toBe('hidden_one');
        expect(status()).toBe('Set Hidden One first.');
    });

    it('names no more than three of the options that would do', () => {
        configure({
            ...def, requires_one_of: ['a', 'b', 'c', 'd'], default_options: {},
            options_schema: ['a', 'b', 'c', 'd'].map((key) => ({key, type: 'text', label: key})),
        });

        launch();

        expect(status()).toBe('Set one of the task options first.');
    });
});
