import {beforeEach, afterEach, describe, expect, it, vi} from 'vitest';

const summary = {
    key: 'example', label: 'Example task', icon: 'fa-search', task_picker_eligible: true,
    requires_plan: false, supports_multi_select: true, writes_files: false, has_options: true,
};
const definition = {
    ...summary, category: 'find', description: 'Finds example files.',
    options_schema: [{key: 'dry_run', type: 'bool', label: 'Dry run'}], default_options: {dry_run: true},
};
const answer = (data) => ({ok: true, status: 200, json: async () => ({ok: true, data})});
let picker;
let calls;

beforeEach(async () => {
    vi.resetModules();
    document.body.dataset.page = 'media-table';
    document.body.innerHTML = '<div id="actions-pinned-tasks"></div><div id="task-picker-modal" hidden>'
        + '<div id="task-picker-catalog-status" hidden></div><div id="task-picker-title"></div>'
        + '<div id="task-picker-subtitle"></div><button id="task-picker-back-btn" hidden></button>'
        + '<div id="task-picker-browse"><ul id="task-picker-cat-list"></ul><div id="task-picker-tiles"></div></div>'
        + '<div id="task-picker-configure" hidden><div id="task-picker-option-fields"></div></div></div>';
    window.appState.taskDefinitions = [summary];
    window.appState.pinnedTaskKeys = ['example'];
    window.appState.selectedRowIds = new Set(['34']);
    window.appState.selectedFolderPaths = new Set();
    window.appState.pickerContextOverride = null;
    window.appState.pickerFolderSelection = [];
    calls = vi.fn(async (url) => answer(url === '/ui/media/task-definitions' ? [definition] : {}));
    vi.stubGlobal('fetch', calls);
    picker = await import('app/task-picker');
});

afterEach(() => {
    picker.closeTaskPicker();
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('the deferred task catalog', () => {
    it.each(['media-table', 'dashboard'])('fetches once on %s and keeps the full fields for a second open', async (page) => {
        document.body.dataset.page = page;
        expect(calls).not.toHaveBeenCalled();
        await picker.openTaskPicker();
        expect(document.querySelector('.task-picker-tile').textContent).toContain('Finds example files.');
        expect(picker.getTaskDefByKey('example').options_schema).toEqual(definition.options_schema);
        picker.closeTaskPicker();
        await picker.openTaskPicker();
        expect(calls.mock.calls.filter(([url]) => url === '/ui/media/task-definitions')).toHaveLength(1);
    });

    it('shows the modal spinner and shares an in-flight request across opens', async () => {
        let complete;
        calls.mockImplementationOnce(() => new Promise((resolve) => { complete = resolve; }));
        const first = picker.openTaskPicker();
        expect(document.getElementById('task-picker-modal').hidden).toBe(false);
        expect(document.getElementById('task-picker-catalog-status').textContent).toContain('Loading tasks');
        expect(document.querySelector('#task-picker-catalog-status .spinner')).not.toBeNull();
        picker.closeTaskPicker();
        const second = picker.openTaskPicker();
        expect(calls).toHaveBeenCalledTimes(1);
        complete(answer([definition]));
        await Promise.all([first, second]);
        expect(document.querySelector('.task-picker-tile')).not.toBeNull();
    });

    it('shows a failed request in the modal and retries on the next open', async () => {
        calls.mockResolvedValueOnce({ok: false, status: 503, json: async () => ({ok: false, error: 'Tasks are unavailable.'})});
        await picker.openTaskPicker();
        const status = document.getElementById('task-picker-catalog-status');
        expect(status.textContent).toContain('Tasks are unavailable.');
        expect(status.classList.contains('inline-status--error')).toBe(true);
        expect(window.appState.taskDefinitions).toEqual([summary]);
        picker.closeTaskPicker();
        await picker.openTaskPicker();
        expect(calls).toHaveBeenCalledTimes(2);
        expect(status.hidden).toBe(true);
        expect(document.querySelector('.task-picker-tile')).not.toBeNull();
    });

    it('draws no help button on a tile, even when a help page claims its task', async () => {
        const {setHelpTopics} = await import('app/help-topics');
        setHelpTopics(['task:example']);
        await picker.openTaskPicker();
        expect(document.querySelector('.task-picker-tile')).not.toBeNull();
        expect(document.querySelector('.task-picker-tile .help-button')).toBeNull();
        setHelpTopics([]);
    });

    // TASK-PICKER-NATIVE-TITLE: each label's help is a data-tooltip, as every help text is,
    // because a native title outside a clipped value is reported as an error in development mode.
    it('draws the labels the server sends after the task name, with their tooltips', async () => {
        calls.mockImplementation(async (url) => answer(url === '/ui/media/task-definitions' ? [{
            ...definition,
            labels: [
                {text: 'Irreversible', tone: 'warning', title: 'Changes each file where it stands.'},
                {text: 'Lossy', tone: 'warning', title: 'Re-encodes audio or video.'},
            ],
        }] : {}));
        await picker.openTaskPicker();
        const badges = [...document.querySelectorAll('.task-picker-tile-label .task-picker-tile-labels .badge')];
        expect(badges.map((badge) => badge.textContent)).toEqual(['Irreversible', 'Lossy']);
        expect(badges[0].classList.contains('badge--warning')).toBe(true);
        expect(badges[0].dataset.tooltip).toBe('Changes each file where it stands.');
        expect(badges.some((badge) => badge.hasAttribute('title'))).toBe(false);
    });

    it.each([
        ['No Sonarr is connected', 'Add one'],
        ['The connection "Sonarr" has no API key', 'Enter the key'],
    ])('says on the tile that %s and what to do', async (refusal, fix) => {
        calls.mockImplementation(async (url) => answer(url === '/ui/media/task-definitions' ? [{
            ...definition, connection_refusal: refusal, connection_fix: fix,
        }] : {}));
        await picker.openTaskPicker();
        expect(document.querySelector('.task-picker-tile-refusal').textContent)
            .toBe(`${refusal}. ${fix} under Settings\u00A0→\u00A0Connections.`);
    });

    it('draws no label holder for a task without labels', async () => {
        await picker.openTaskPicker();
        expect(document.querySelector('.task-picker-tile-labels')).toBeNull();
    });

    it('escapes a label the server sends', () => {
        expect(picker.taskLabelsHtml([{text: '<b>x</b>', tone: 'muted', title: '"q"'}])).toContain('&lt;b&gt;x&lt;/b&gt;');
        expect(picker.taskLabelsHtml('not a list')).toBe('');
    });

    it('draws a connection label with a dot in its service color', () => {
        const html = picker.taskLabelsHtml([{text: 'Sonarr', tone: 'neutral', title: 't', color: 'sonarr'}, {text: 'Modifies', tone: 'neutral'}]);
        expect(html).toContain('style="--state-dot-color: var(--sonarr, var(--accent))"></span>Sonarr</span>');
        expect(html.match(/class="state-dot /g)).toHaveLength(1);
    });

    it('keeps a closed modal closed when the request completes', async () => {
        let complete;
        calls.mockImplementationOnce(() => new Promise((resolve) => { complete = resolve; }));
        const opening = picker.openTaskPicker();
        picker.closeTaskPicker();
        complete(answer([definition]));
        await opening;
        expect(document.getElementById('task-picker-modal').hidden).toBe(true);
        await picker.openTaskPicker();
        expect(calls).toHaveBeenCalledTimes(1);
    });

    it('keeps the fetched catalog when a table swap parses the page bootstrap again', async () => {
        window.mediaUiBootstrap.taskDefinitions = [summary];
        await picker.openTaskPicker();
        picker.closeTaskPicker();
        const {parseBootstrap} = await import('app/bootstrap');
        parseBootstrap();
        await picker.openTaskPicker();
        expect(picker.getTaskDefByKey('example').options_schema).toEqual(definition.options_schema);
        expect(calls.mock.calls.filter(([url]) => url === '/ui/media/task-definitions')).toHaveLength(1);
    });

    it('fetches before opening the configure step of a pinned task', async () => {
        await picker.launchPinnedTask('example');
        expect(calls.mock.calls[0][0]).toBe('/ui/media/task-definitions');
        expect(document.getElementById('task-picker-configure').hidden).toBe(false);
        expect(document.querySelector('[data-option-key="dry_run"]')).not.toBeNull();
    });

    it('launches a pinned task without options from the summary without fetching', async () => {
        window.appState.taskDefinitions = [{...summary, has_options: false}];
        await picker.launchPinnedTask('example');
        expect(calls).toHaveBeenCalledTimes(1);
        expect(calls.mock.calls[0][0]).toBe('/tasks/launch');
    });

    it('renders the pinned strip, row menu and any queued task label from summaries alone', async () => {
        const other = {...summary, key: 'other', label: 'Unpinned task'};
        window.appState.taskDefinitions = [summary, other];
        picker.renderPinnedTasksStrip();
        expect(document.getElementById('actions-pinned-tasks').textContent).toContain('Example task');
        // A queued row's lane names its task from the same summary.
        expect(picker.getTaskDefByKey('other')?.label).toBe('Unpinned task');
        const {showContextMenu, dismissContextMenu} = await import('app/context-menus');
        showContextMenu(10, 10, [34], 'example.mkv');
        expect(document.querySelector('[data-action="run-pinned-task"]').textContent).toContain('Example task');
        dismissContextMenu();
        // The menu asks only for the title behind its row, never for the task catalog.
        expect(calls.mock.calls.map(([url]) => url)).toEqual(['/ui/media/copy-values']);
    });
});

describe('the order of a category', () => {
    it('lists the tasks of a category by name, whatever order the catalog sends them in', async () => {
        const task = (key, label) => ({...definition, key, label, description: label + '.'});
        const tasks = [task('b', 'Find Video Start Offsets'), task('c', 'Show Custom Format Score'),
            task('d', 'Find Renamed Title Folders'), task('e', 'List Library File History'), task('a', 'Find Audio Start Offsets')];
        window.appState.taskDefinitions = tasks;
        calls.mockImplementation(async (url) => answer(url === '/ui/media/task-definitions' ? tasks : {}));
        await picker.openTaskPicker();

        const names = [...document.querySelectorAll('.task-picker-tile .task-picker-tile-label')].map((name) => name.childNodes[0].textContent.trim());
        expect(names).toEqual(['Find Audio Start Offsets', 'Find Renamed Title Folders', 'Find Video Start Offsets',
            'List Library File History', 'Show Custom Format Score']);
    });
});
