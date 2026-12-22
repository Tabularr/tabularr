/**
 * Tests for task-picker.js. GetTaskDefById, getEligibleTasks, buildTileHtml, the Pinned
 * view, getTaskPickerSelectionSubtitle.
 *
 * Mirrors: web/assets/js/app/task-picker.js
 */

import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest';
import { installActionDelegation } from 'app/actions';
import { getTokenField } from 'app/token-field';
import {
    getTaskDefByKey,
    getEligibleTasks,
    buildTileHtml,
    taskMatchesSearch,
    renderTaskTiles,
    setPickerCategory,
    getTaskPickerSelectionSubtitle,
    openTaskPicker,
    openTaskPickerForFolders,
    launchBulkTask,
    launchPinnedTask,
    renderPinnedTasksStrip,
    closeTaskPicker,
    useSelectedFoldersForTaskPicker,
    changeSelectedFolders,
    renderOptionFields,
    showTaskPickerConfigure,
    selectPickerTask,
    taskPickerBack,
} from 'app/task-picker';
import {setHelpTopics} from 'app/help-topics';
import {createTaskOptionsEditor, getTaskOptionsEditor} from 'app/task-options-editor';
import { toast } from 'app/toast';
import {refreshSelectionSummary, resetSelectionSummaryCache} from 'app/selection-summary';

// getTaskDefByKey

describe('getTaskDefByKey()', () => {
    beforeEach(() => {
        window.appState.taskDefinitions = [
            { key: 'scan', label: 'Scan Library', category: 'library' },
            { key: 'convert', label: 'Convert Media', category: 'processing' },
        ];
    });

    it('finds a task definition by id', () => {
        const def = getTaskDefByKey('scan');
        expect(def).toBeDefined();
        expect(def.label).toBe('Scan Library');
    });

    it('returns null for unknown id', () => {
        expect(getTaskDefByKey('nonexistent')).toBeNull();
    });

    it('returns null for empty string', () => {
        expect(getTaskDefByKey('')).toBeNull();
    });
});

describe('getEligibleTasks()', () => {
    beforeEach(() => {
        window.appState.selectedRowIds = new Set();
        window.appState.selectedFolderPaths = new Set();
        window.appState.pickerContextOverride = null;
        window.appState.taskDefinitions = [
            {key: 'regular', scope: 'user', task_picker_eligible: true},
            {key: 'system-scan', scope: 'system', task_picker_eligible: true},
            {key: 'move-files', scope: 'user', task_picker_eligible: false, requires_plan: true},
            {key: 'prune-history-and-logs', scope: 'system', task_picker_eligible: false},
        ];
    });

    it('uses modal eligibility rather than task scope', () => {
        expect(getEligibleTasks().map((task) => task.key)).toEqual(['regular', 'system-scan']);
    });

    it('fails closed for plan-driven tasks even if presentation metadata drifts', () => {
        window.appState.taskDefinitions[2].task_picker_eligible = true;
        expect(getEligibleTasks().map((task) => task.key)).not.toContain('move-files');
    });
});

// buildTileHtml

describe('buildTileHtml()', () => {
    it('generates HTML with task label', () => {
        const def = { key: 'scan', label: 'Scan Library', icon: 'fa-search', description: 'Scans files' };
        const html = buildTileHtml(def, new Set());
        expect(html).toContain('Scan Library');
    });

    it('indicates pinned state via active class', () => {
        const def = { key: 'scan', label: 'Scan', icon: 'fa-search' };
        const html = buildTileHtml(def, new Set(['scan']));
        // Pinned tiles get btn--active on the pin button
        expect(html).toContain('btn--active');
    });

    it('does not include pinned indicator when not pinned', () => {
        const def = { key: 'scan', label: 'Scan', icon: 'fa-search' };
        const html = buildTileHtml(def, new Set());
        expect(html).not.toContain('pinned');
    });

    it('draws a name the description marks as a name, and no mark as a character', () => {
        const def = { key: 'rename', label: 'Rename Subtitles', icon: 'fa-pen', description: 'Subtitle files take the names chosen in \u2061Edit Subtitles\u2062.' };
        const host = document.createElement('div');
        host.innerHTML = buildTileHtml(def, new Set());
        const desc = host.querySelector('.task-picker-tile-desc');

        expect([...desc.querySelectorAll('.option-name')].map((span) => span.textContent)).toEqual(['Edit Subtitles']);
        expect(desc.textContent).toBe('Subtitle files take the names chosen in Edit Subtitles.');
    });
});

describe('the search of the task picker', () => {
    it('finds words a mark stands between, as the reader sees them', () => {
        const def = { key: 'rename', label: 'Rename Subtitles', description: 'Subtitle files take the names chosen in \u2061Edit Subtitles\u2062.' };

        expect(taskMatchesSearch(def, 'chosen in edit')).toBe(true);
        expect(taskMatchesSearch(def, 'subtitles.')).toBe(true);
        expect(taskMatchesSearch(def, 'audio')).toBe(false);
    });

    it('finds a task by a search term its name and description do not hold', () => {
        const def = {
            key: '38fe7369',
            label: 'Add SRT Files from Image-Based Subtitles',
            description: 'The PGS, VobSub, and DVB subtitle tracks inside a video are read as text and written as SRT files beside it.',
            search_terms: ['OCR', 'Tesseract', 'SUP', 'bitmap'],
        };

        expect(taskMatchesSearch(def, 'ocr')).toBe(true);
        expect(taskMatchesSearch(def, 'bitmap')).toBe(true);
        expect(taskMatchesSearch({ ...def, search_terms: [] }, 'ocr')).toBe(false);
    });
});

describe('a tile while library access is read only', () => {
    afterEach(() => {
        delete document.body.dataset.libraryReadOnly;
    });

    /**
     * The tile stays where it was and loses its action, which is the shape the context
     * menus use for the same reason: a reader who cannot see the task cannot learn that
     * one setting is what stands between them and it.
     */
    it('keeps a writing task on the page and takes away its action', () => {
        document.body.dataset.libraryReadOnly = '1';
        const html = buildTileHtml({key: 'remux', label: 'Remux', writes_files: true}, new Set());

        expect(html).toContain('Remux');
        expect(html).toContain('is-disabled');
        expect(html).toContain('Library Access is read only');
        expect(html).not.toContain('task-picker.select-task');
    });

    /** A finder reads and reports, so the setting has nothing to say about it. */
    it('leaves a task that writes nothing alone', () => {
        document.body.dataset.libraryReadOnly = '1';
        const html = buildTileHtml({key: 'find-dupes', label: 'Find duplicates', writes_files: false}, new Set());

        expect(html).not.toContain('is-disabled');
        expect(html).toContain('task-picker.select-task');
    });

    it('leaves a writing task alone while the install is read and write', () => {
        document.body.dataset.libraryReadOnly = '0';
        const html = buildTileHtml({key: 'remux', label: 'Remux', writes_files: true}, new Set());

        expect(html).not.toContain('is-disabled');
        expect(html).toContain('task-picker.select-task');
    });

    /** The pin is not a file change, so it stays live on a refused tile. */
    it('keeps the pin button on a refused tile', () => {
        document.body.dataset.libraryReadOnly = '1';
        const html = buildTileHtml({key: 'remux', label: 'Remux', writes_files: true}, new Set());

        expect(html).toContain('task-picker.toggle-pin');
    });
});

// The Pinned view

describe('the Pinned view', () => {
    let modalRoot;

    const defs = [
        {key: 'scan', label: 'Scan Library', category: 'library', task_picker_eligible: true, supports_multi_select: true},
        {key: 'convert', label: 'Convert Media', category: 'convert', task_picker_eligible: true, supports_multi_select: true},
        {key: 'rename', label: 'Rename Title', category: 'rename', task_picker_eligible: true, supports_multi_select: false},
    ];

    /** @param {{order: string, task_keys: string[]}} data */
    function serverAnswers(data) {
        vi.stubGlobal('fetch', vi.fn(async () => ({status: 200, ok: true, json: async () => ({ok: true, data})})));
    }

    beforeEach(() => {
        window.appState.taskDefinitions = defs;
        window.appState.selectedRowIds = new Set();
        window.appState.selectedFolderPaths = new Set();
        window.appState.pickerContextOverride = null;
        window.appState.pinnedTaskKeys = ['convert', 'scan'];
        window.appState.pinnedTaskOrder = 'custom';
        modalRoot = document.createElement('div');
        modalRoot.innerHTML = `
            <div id="task-picker-modal">
                <div id="task-picker-browse">
                    <ul id="task-picker-cat-list"></ul>
                    <input id="task-picker-search">
                    <div id="task-picker-tiles"></div>
                </div>
            </div>`;
        document.body.appendChild(modalRoot);
        serverAnswers({order: 'custom', task_keys: ['convert', 'scan']});
    });

    afterEach(() => {
        modalRoot.remove();
        window.appState.pickerCategory = 'all';
        window.appState.pinnedTaskKeys = [];
        window.appState.pinnedTaskOrder = 'alphabetical';
        vi.unstubAllGlobals();
    });

    const tileIds = () => Array.from(document.querySelectorAll('#task-picker-tiles [data-pin-row]'))
        .map((tile) => tile.getAttribute('data-task-key'));

    it('leads the sidebar with a Pinned entry that counts the pins', () => {
        setPickerCategory('all');

        const first = document.querySelector('#task-picker-cat-list li');
        expect(first?.getAttribute('data-category')).toBe('pinned');
        expect(first?.textContent).toContain('Pinned');
        expect(first?.querySelector('.badge')?.textContent).toBe('2');
    });

    it('lists the pinned tasks in the stored order, each with a drag handle', () => {
        setPickerCategory('pinned');

        expect(tileIds()).toEqual(['convert', 'scan']);
        expect(document.querySelectorAll('#task-picker-tiles .shared-builder-drag-handle')).toHaveLength(2);
    });

    /** The view is where a user goes to start a favorite task, so a row starts it. */
    it('starts the task from a row', () => {
        setPickerCategory('pinned');

        const tile = document.querySelector('#task-picker-tiles [data-task-key="scan"]');
        expect(tile?.getAttribute('data-action')).toBe('task-picker.select-task');
    });

    it('offers Sort Alphabetically only for a custom order', () => {
        setPickerCategory('pinned');
        expect(document.querySelector('[data-action="task-picker.sort-pins"]')).not.toBeNull();

        window.appState.pinnedTaskOrder = 'alphabetical';
        setPickerCategory('pinned');
        expect(document.querySelector('[data-action="task-picker.sort-pins"]')).toBeNull();
        expect(document.querySelector('.task-picker-pinned-order')?.textContent).toContain('Alphabetical');
    });

    /** It stays listed so it can still be moved or unpinned, and says why it cannot run. */
    it('dims a pinned task the selection rules out and keeps it in the list', () => {
        window.appState.pinnedTaskKeys = ['rename', 'scan'];
        window.appState.selectedFolderPaths = new Set(['/media/A', '/media/B']);
        serverAnswers({order: 'custom', task_keys: ['rename', 'scan']});

        setPickerCategory('pinned');

        const rename = document.querySelector('#task-picker-tiles [data-task-key="rename"]');
        expect(rename?.classList.contains('is-disabled')).toBe(true);
        expect(rename?.getAttribute('data-tooltip')).toBe('This task runs on one file or folder at a time.');
        expect(rename?.getAttribute('data-action')).toBeNull();
        expect(tileIds()).toEqual(['rename', 'scan']);
    });

    it('says a pinned task whose target is the table view runs from the Media Table', () => {
        window.appState.taskDefinitions = [...window.appState.taskDefinitions, {key: 'export-csv', label: 'Export CSV', targets_table_view: true, supports_multi_select: true}];
        window.appState.pinnedTaskKeys = ['export-csv'];
        document.body.dataset.page = 'dashboard';
        serverAnswers({order: 'custom', task_keys: ['export-csv']});

        setPickerCategory('pinned');

        const tile = document.querySelector('#task-picker-tiles [data-task-key="export-csv"]');
        expect(tile?.classList.contains('is-disabled')).toBe(true);
        expect(tile?.getAttribute('data-tooltip')).toBe('This task runs from the Media Table.');
        delete document.body.dataset.page;
    });

    it('says how to pin a task when none is pinned', () => {
        window.appState.pinnedTaskKeys = [];
        serverAnswers({order: 'alphabetical', task_keys: []});

        setPickerCategory('pinned');

        expect(document.getElementById('task-picker-tiles')?.textContent).toContain('No tasks are pinned.');
    });

    /** Another tab may have pinned or reordered since this page loaded. */
    it('fetches the pins again when the view is chosen and redraws with the answer', async () => {
        serverAnswers({order: 'custom', task_keys: ['scan', 'convert']});

        setPickerCategory('pinned');

        expect(globalThis.fetch).toHaveBeenCalledWith('/ui/task-pins', expect.anything());
        await vi.waitFor(() => expect(tileIds()).toEqual(['scan', 'convert']));
    });

    it('does not name Library Access above a tile that only lacks its connection', () => {
        window.appState.taskDefinitions = [...defs, {key: 'sync', label: 'Sync', category: 'convert', task_picker_eligible: true, supports_multi_select: true, connection_refusal: 'No Lidarr is connected'}];
        document.body.dataset.libraryReadOnly = '0';
        setPickerCategory('all');

        expect(document.querySelector('.task-picker-tile-refusal')?.textContent).toContain('No Lidarr is connected');
        expect(document.querySelector('.task-picker-access-notice')).toBeNull();
        delete document.body.dataset.libraryReadOnly;
    });

    /**
     * A task a setting keeps from running shows the server's sentence on its tile, with the settings
     * page it names linked to the setting, and loses its action, before a person can press Run.
     */
    it('shows on the tile the sentence of a setting that keeps the task from running', () => {
        const sentence = 'Write NFO Files cannot run, because Allow Tabularr to Write NFO Files is off in the NFO Files section of the Settings → Scanning page.';
        window.appState.taskDefinitions = [...defs, {key: 'nfo', label: 'Write NFO Files', category: 'convert', task_picker_eligible: true, supports_multi_select: true,
            setting_refusal: sentence, setting_refusal_link: {page: 'Scanning', href: '/settings/scanning?setting=library.allow_nfo_writing#nfo-writing'}}];
        setPickerCategory('all');

        const tile = document.querySelector('.task-picker-tile[data-task-key="nfo"]');
        expect(tile?.classList.contains('is-disabled')).toBe(true);
        expect(tile?.getAttribute('data-action')).toBeNull();
        expect(tile?.getAttribute('data-tooltip')).toBe(sentence);
        const refusal = tile?.querySelector('.task-picker-tile-refusal');
        expect(refusal?.textContent).toBe(sentence);
        expect(refusal?.querySelector('a')?.getAttribute('href')).toBe('/settings/scanning?setting=library.allow_nfo_writing#nfo-writing');
        expect(refusal?.querySelector('a')?.textContent).toBe('Scanning');
    });

    /**
     * The pinned tasks of the selection band reach a task without its tile, so a refused one is
     * dimmed there too, and pressing it says the setting's sentence once instead of opening the
     * options with Run ready.
     */
    it('dims a refused pinned task in the selection band and says why instead of opening its options', () => {
        const sentence = 'Write NFO Files cannot run, because Allow Tabularr to Write NFO Files is off in the NFO Files section of the Settings → Scanning page.';
        window.appState.taskDefinitions = [{key: 'nfo', label: 'Write NFO Files', category: 'convert', task_picker_eligible: true, supports_multi_select: true,
            options_schema: [{key: 'mode', type: 'select', label: 'Mode', options: ['a', 'b']}], setting_refusal: sentence}];
        window.appState.pinnedTaskKeys = ['nfo'];
        const strip = document.createElement('div');
        strip.id = 'actions-pinned-tasks';
        document.body.appendChild(strip);
        const shown = vi.spyOn(toast, 'error').mockImplementation(() => undefined);

        renderPinnedTasksStrip();
        const button = strip.querySelector('[data-task-key="nfo"]');
        expect(button?.getAttribute('aria-disabled')).toBe('true');
        expect(button?.getAttribute('data-tooltip')).toBe('Write NFO Files');

        const pickedBefore = window.appState.pickerTaskKey;
        void launchPinnedTask('nfo');
        expect(shown).toHaveBeenCalledTimes(1);
        expect(shown).toHaveBeenCalledWith(sentence);
        expect(window.appState.pickerTaskKey).toBe(pickedBefore);

        shown.mockRestore();
        strip.remove();
        window.appState.pinnedTaskKeys = [];
    });

    /**
     * A tool every file of the task needs that cannot run keeps the task from launching, so its tile
     * names the tool, says where to install it with the Media Tools page linked, and loses its action.
     */
    it('names on the tile a tool the task needs that is not installed, and where to install it', () => {
        window.appState.taskDefinitions = [...defs, {key: 'ocr', label: 'Convert', category: 'convert', task_picker_eligible: true, supports_multi_select: true,
            tool_refusal: "Tesseract is not installed, or not on this machine's PATH", tool_fix: 'Settings\u00a0→\u00a0Media\u00a0Tools installs it, or says how to.'}];
        setPickerCategory('all');

        const tile = document.querySelector('.task-picker-tile[data-task-key="ocr"]');
        expect(tile?.classList.contains('is-disabled')).toBe(true);
        expect(tile?.getAttribute('data-action')).toBeNull();
        const refusal = tile?.querySelector('.task-picker-tile-refusal');
        expect(refusal?.textContent).toBe("Tesseract is not installed, or not on this machine's PATH. Settings\u00a0→\u00a0Media\u00a0Tools installs it, or says how to.");
        expect(refusal?.querySelector('a')?.getAttribute('href')).toBe('/settings/tools');
        expect(refusal?.querySelector('a')?.textContent).toBe('Media\u00a0Tools');
    });

    /**
     * A tool whose path is set wrong is named with the step that sets it, whose path starts at the
     * Media Tools page: the page is its link and the rest of the path is a name.
     */
    it('links the Media Tools page of a marked path and draws the rest of the path as a name', () => {
        window.appState.taskDefinitions = [...defs, {key: 'mkv', label: 'Clean', category: 'convert', task_picker_eligible: true, supports_multi_select: true,
            tool_refusal: 'mkvmerge cannot run', tool_fix: 'Set its location under \u2061Settings\u00a0→\u00a0Media\u00a0Tools →\u00a0Custom\u00a0Executable\u00a0Paths\u2062.'}];
        setPickerCategory('all');

        const refusal = document.querySelector('.task-picker-tile[data-task-key="mkv"] .task-picker-tile-refusal');
        expect(refusal?.textContent).toBe('mkvmerge cannot run. Set its location under Settings\u00a0→\u00a0Media\u00a0Tools →\u00a0Custom\u00a0Executable\u00a0Paths.');
        expect(refusal?.querySelector('a')?.getAttribute('href')).toBe('/settings/tools');
        expect(refusal?.querySelector('a')?.closest('.option-name')).toBeNull();
        expect([...(refusal?.querySelectorAll('.option-name') ?? [])].map((name) => name.textContent)).toEqual([' →\u00a0Custom\u00a0Executable\u00a0Paths']);
    });

    /**
     * A model the task needs that is not installed is named on the tile with the button that installs
     * it, while the task stays launchable, because a run may hold no file that needs the model.
     */
    it('names on the tile a model the task needs that is not installed, and keeps the task launchable', () => {
        const notice = "Tesseract's English model is not installed. Press \u2061Install\u2062 beside \u2061Tesseract\u2062 on \u2061Settings\u00a0→\u00a0Media\u00a0Tools\u2062.";
        window.appState.taskDefinitions = [...defs, {key: 'langs', label: 'Set Languages', category: 'convert', task_picker_eligible: true, supports_multi_select: true,
            needs_notice: notice}];
        setPickerCategory('all');

        const tile = document.querySelector('.task-picker-tile[data-task-key="langs"]');
        expect(tile?.classList.contains('is-disabled')).toBe(false);
        expect(tile?.getAttribute('data-action')).toBe('task-picker.select-task');
        const line = tile?.querySelector('.task-picker-tile-refusal');
        expect(line?.textContent).toBe("Tesseract's English model is not installed. Press Install beside Tesseract on Settings\u00a0→\u00a0Media\u00a0Tools.");
        expect(line?.querySelector('a')?.getAttribute('href')).toBe('/settings/tools');
        expect([...(line?.querySelectorAll('.option-name') ?? [])].map((name) => name.textContent)).toEqual(['Install', 'Tesseract']);
    });

    /** A missing tool keeps its short reason after the task's name, as a missing connection does. */
    it('names a missing model after the tool that keeps the task from launching', () => {
        const notice = "Tesseract's English model is not installed. Press \u2061Install\u2062 beside \u2061Tesseract\u2062 on \u2061Settings\u00a0→\u00a0Media\u00a0Tools\u2062.";
        window.appState.taskDefinitions = [...defs, {key: 'ocr', label: 'Convert', category: 'convert', task_picker_eligible: true, supports_multi_select: true,
            tool_refusal: 'No executable exists at the path configured for Tesseract (/opt/none/tesseract)', tool_fix: 'Set its location under Settings\u00a0→\u00a0Media\u00a0Tools.', needs_notice: notice}];
        setPickerCategory('all');

        const tile = document.querySelector('.task-picker-tile[data-task-key="ocr"]');
        expect(tile?.classList.contains('is-disabled')).toBe(true);
        expect(tile?.querySelector('.task-picker-tile-refusal')?.textContent).toBe(
            "No executable exists at the path configured for Tesseract (/opt/none/tesseract). Set its location under Settings\u00a0→\u00a0Media\u00a0Tools. Tesseract's English model is not installed. Press Install beside Tesseract on Settings\u00a0→\u00a0Media\u00a0Tools.",
        );
    });

    it('names the task before a missing tool when a pinned task is refused', () => {
        window.appState.taskDefinitions = [{key: 'ocr', label: 'Convert', category: 'convert', task_picker_eligible: true, supports_multi_select: true,
            tool_refusal: "Tesseract is not installed, or not on this machine's PATH"}];
        const shown = vi.spyOn(toast, 'error').mockImplementation(() => undefined);

        void launchPinnedTask('ocr');

        expect(shown).toHaveBeenCalledWith("Convert cannot run. Tesseract is not installed, or not on this machine's PATH.");
        shown.mockRestore();
    });

    /** A missing connection keeps its short reason after the task's name, as before. */
    it('names the task before a missing connection when a pinned task is refused', () => {
        window.appState.taskDefinitions = [{key: 'sync', label: 'Sync', category: 'convert', task_picker_eligible: true, supports_multi_select: true,
            connection_refusal: 'No Lidarr is connected'}];
        const shown = vi.spyOn(toast, 'error').mockImplementation(() => undefined);

        void launchPinnedTask('sync');

        expect(shown).toHaveBeenCalledWith('Sync cannot run. No Lidarr is connected.');
        shown.mockRestore();
    });

    /** A refused tile explains the safe default above the list, with the link to its switch. */
    it('says once above the tiles that Library Access turned the writing tasks off', () => {
        window.appState.taskDefinitions = [...defs, {key: 'remux', label: 'Remux', category: 'convert', task_picker_eligible: true, supports_multi_select: true, writes_files: true}];
        document.body.dataset.libraryReadOnly = '1';
        setPickerCategory('all');

        const tiles = document.getElementById('task-picker-tiles');
        const notices = tiles?.querySelectorAll('.task-picker-access-notice');
        expect(notices).toHaveLength(1);
        expect(notices?.[0].textContent).toContain('Library Access is read only, so tasks that change files are off.');
        expect(notices?.[0].querySelector('a')?.getAttribute('href')).toBe('/settings/general?setting=library_read_only#safety');

        document.body.dataset.libraryReadOnly = '0';
        renderTaskTiles('');
        expect(tiles?.querySelector('.task-picker-access-notice')).toBeNull();
        delete document.body.dataset.libraryReadOnly;
    });

    it('lists every task again while a search is typed', () => {
        setPickerCategory('pinned');

        renderTaskTiles('rename');

        const tiles = document.getElementById('task-picker-tiles');
        expect(tiles?.querySelector('[data-pin-row]')).toBeNull();
        expect(tiles?.querySelector('[data-task-key="rename"]')).not.toBeNull();
    });

    /** A search lists only the tasks it matches, so the recently used tasks never mix with them. */
    it('hides the Recently Used section while a search is typed', () => {
        localStorage.setItem('media_ui_recent_tasks', JSON.stringify(['rename', 'scan']));
        setPickerCategory('all');
        const tiles = document.getElementById('task-picker-tiles');
        expect(tiles?.querySelector('.task-picker-category--recent')).not.toBeNull();

        renderTaskTiles('rename');

        expect(tiles?.querySelector('.task-picker-category--recent')).toBeNull();
        expect(tiles?.querySelectorAll('.task-picker-tile[data-task-key="rename"]')).toHaveLength(1);
        expect(tiles?.querySelector('[data-task-key="scan"]')).toBeNull();
        localStorage.removeItem('media_ui_recent_tasks');
    });
});

// getTaskPickerSelectionSubtitle

describe('getTaskPickerSelectionSubtitle()', () => {
    beforeEach(() => {
        window.appState.pickerFolderSelection = [];
    });

    it('shows zero count when no selection', () => {
        window.appState.selectedRowIds = new Set();
        window.appState.pickerContextOverride = null;
        expect(getTaskPickerSelectionSubtitle()).toContain('0');
    });

    it('returns selection count when rows selected', () => {
        window.appState.selectedRowIds = new Set(['1', '2', '3']);
        window.appState.pickerContextOverride = null;
        const result = getTaskPickerSelectionSubtitle();
        expect(result).toContain('3');
    });

    it('falls back to the dashboard folder-selection count when there is no table/context selection', () => {
        window.appState.selectedRowIds = new Set();
        window.appState.selectedFolderPaths = new Set();
        window.appState.pickerContextOverride = null;
        window.appState.pickerFolderSelection = ['/media/Movies/Alpha', '/media/Movies/Beta'];

        expect(getTaskPickerSelectionSubtitle()).toBe('2 folders selected');
    });

    it('prefers a real table selection over the folder-selection fallback', () => {
        window.appState.selectedRowIds = new Set(['1']);
        window.appState.selectedFolderPaths = new Set();
        window.appState.pickerContextOverride = null;
        window.appState.pickerFolderSelection = ['/media/Movies/Alpha'];

        expect(getTaskPickerSelectionSubtitle()).toContain('1 file');
    });

    /**
     * A selected folder's files are counted by the server, so until its answer comes the
     * subtitle says that it counts rather than naming only the files selected by themselves.
     */
    describe('while a selected folder is counted', () => {
        const counted = (files) => vi.fn(async () => ({
            ok: true,
            status: 200,
            headers: new Headers({'Content-Type': 'application/json'}),
            json: async () => ({ok: true, files, folders: 1, size: '3 GB'}),
            text: async () => JSON.stringify({ok: true, files, folders: 1, size: '3 GB'}),
        }));

        beforeEach(() => {
            resetSelectionSummaryCache();
            document.body.innerHTML = '<div id="task-picker-browse"><span id="task-picker-subtitle"></span></div>';
            window.appState.selectAllMatching = false;
            window.appState.selectedRowIds = new Set([9]);
            window.appState.selectedFileIdToPath = new Map([[9, '/tv/Other (2020)/a.mkv']]);
            window.appState.selectedFolderPaths = new Set(['/tv/Show (2022)']);
            window.appState.pickerContextOverride = null;
        });

        afterEach(() => {
            resetSelectionSummaryCache();
            vi.useRealTimers();
            vi.unstubAllGlobals();
            window.appState.selectedRowIds = new Set();
            window.appState.selectedFileIdToPath = new Map();
            window.appState.selectedFolderPaths = new Set();
            document.body.innerHTML = '';
        });

        it('says that it counts until the count arrives', () => {
            expect(getTaskPickerSelectionSubtitle()).toBe('Counting the selected files…');
        });

        it('says that it counts for the mixed menu, whose targets are the selection', () => {
            window.appState.pickerContextOverride = [
                {type: 'file', id: 9, path: '/tv/Other (2020)/a.mkv', name: 'a.mkv'},
                {type: 'folder', path: '/tv/Show (2022)', name: 'Show (2022)'},
            ];

            expect(getTaskPickerSelectionSubtitle()).toBe('Counting the selected files…');
        });

        it('names the files and folders once the count arrives, and writes them on the open picker', async () => {
            vi.useFakeTimers();
            vi.stubGlobal('fetch', counted(7));
            const subtitle = document.getElementById('task-picker-subtitle');
            subtitle.textContent = getTaskPickerSelectionSubtitle();

            refreshSelectionSummary(() => {});
            await vi.advanceTimersByTimeAsync(200);
            await vi.waitFor(() => expect(subtitle.textContent).toBe('7 files selected across 1 folder'));

            expect(getTaskPickerSelectionSubtitle()).toBe('7 files selected across 1 folder');
        });
    });
});

// Dashboard folder-selection step (openTaskPicker → showTaskPickerFolders)

describe('dashboard folder-selection step', () => {
    beforeAll(() => ensureActionDelegation());

    /** @param {string} path @param {string} name */
    function folderRowHtml(path, name) {
        return `<div class="folder-picker__row" data-fp-folder data-path="${path}" data-name="${name}">
            <button type="button" class="folder-picker__row-select" data-fp-checkbox></button>
            <button type="button" class="folder-picker__row-open" data-fp-enter>
                <span class="folder-picker__row-name">${name}</span>
                <i class="fa-solid fa-chevron-right folder-picker__row-enter"></i>
            </button>
        </div>`;
    }

    /** @param {Array<{path: string, name: string}>} children */
    function folderPickerPanelHtml(children) {
        return `
            <div data-folder-picker data-picker-id="task-picker-folders-picker" data-multi="1" data-name="" data-target="">
                <div class="folder-picker__level" data-fp-level>
                    <div class="folder-picker__breadcrumb" data-fp-breadcrumb></div>
                    <div class="folder-picker__rows" data-fp-rows data-parent-path="/media/Movies">
                        ${children.map((c) => folderRowHtml(c.path, c.name)).join('')}
                    </div>
                </div>
                <div class="folder-picker__footer" data-fp-footer>
                    <span class="folder-picker__selection-summary">
                        <span class="folder-picker__selected-count" data-fp-count></span>
                        <button type="button" data-fp-clear hidden>Clear</button>
                    </span>
                </div>
            </div>`;
    }

    let modalRoot;

    beforeEach(() => {
        document.body.dataset.page = 'dashboard';
        window.appState.selectedRowIds = new Set();
        window.appState.selectedFolderPaths = new Set();
        window.appState.selectAllMatching = false;
        window.appState.pickerContextOverride = null;
        window.appState.pickerFolderSelection = [];
        const optionsSchema = [{key: 'crf', type: 'number', label: 'Quality'}];
        window.appState.taskDefinitions = [
            {key: 'convert', label: 'Convert Media', category: 'convert', supports_multi_select: true, options_schema: optionsSchema, default_options: {crf: 20}},
            {key: 'convert-single', label: 'Convert One', category: 'convert', supports_multi_select: false, options_schema: optionsSchema, default_options: {crf: 20}},
            {key: 'find-example-files', label: 'Find Example Files', category: 'find', supports_multi_select: true, options_schema: []},
        ];

        modalRoot = document.createElement('div');
        modalRoot.innerHTML = `
            <div id="task-picker-modal" hidden>
                <button id="task-picker-back-btn" hidden></button>
                <strong id="task-picker-title"></strong>
                <span id="task-picker-subtitle"></span>
                <button id="task-picker-change-folders" hidden></button>
                <div id="task-picker-browse">
                    <nav id="task-picker-sidebar"><ul id="task-picker-cat-list"></ul></nav>
                    <div class="task-picker-main">
                        <div class="task-picker-search-wrap"><input id="task-picker-search"></div>
                        <div id="task-picker-tiles"></div>
                        <div id="task-picker-folders" hidden>
                            <p id="task-picker-folders-intro"></p>
                            <div id="task-picker-folders-picker"></div>
                        </div>
                    </div>
                </div>
                <div id="task-picker-folders-actions" class="modal-footer" hidden>
                    <button type="button" data-action="task-picker.folders-back">Back</button>
                    <button id="task-picker-folders-continue-btn" class="btn btn--primary" disabled>Continue</button>
                </div>
                <div id="task-picker-configure" hidden>
                    <div id="task-picker-notices"></div>
                    <div id="task-picker-option-fields"></div>
                </div>
                <button class="help-button" data-help-topic="dialog:run-task"></button>
            </div>`;
        document.body.appendChild(modalRoot);

        // Simulate the shared loader's server round-trip without a network hop.
        vi.stubGlobal('fetch', vi.fn(async (url) => url === '/ui/media/task-definitions' ? {
            ok: true,
            status: 200,
            json: async () => ({ok: true, data: window.appState.taskDefinitions}),
        } : ({
            ok: true,
            text: async () => folderPickerPanelHtml([
                { path: '/media/Movies/Alpha', name: 'Alpha' },
                { path: '/media/Movies/Beta', name: 'Beta' },
            ]),
        })));
    });

    afterEach(() => {
        // closeTaskPicker() resets module-private folder-selection state and
        // requires #task-picker-modal to still be in the document. Reset it
        // before tearing down the DOM.
        closeTaskPicker();
        modalRoot.remove();
        document.body.dataset.page = 'media-table';
        vi.unstubAllGlobals();
    });

    /** Opens the picker for folders and chooses a task, which moves to its folder step. */
    async function openAndChoose(taskKey = 'convert') {
        await openTaskPicker();
        selectPickerTask(taskKey);
        await vi.waitFor(() => expect(modalRoot.querySelector('[data-fp-folder]')).not.toBeNull());
    }

    it('opens on the tasks, and a chosen task opens its folder step', async () => {
        await openTaskPicker();

        expect(document.getElementById('task-picker-tiles').hidden).toBe(false);
        expect(document.getElementById('task-picker-folders').hidden).toBe(true);
        expect(document.getElementById('task-picker-subtitle').textContent).toBe('Choose a task, then its folders');

        selectPickerTask('convert');
        await vi.waitFor(() => expect(globalThis.fetch.mock.calls.filter(([url]) => url.startsWith('/partials/folder-picker'))).toHaveLength(1));

        expect(document.getElementById('task-picker-folders').hidden).toBe(false);
        expect(document.getElementById('task-picker-folders-actions').hidden).toBe(false);
        expect(document.getElementById('task-picker-tiles').hidden).toBe(true);
        expect(document.getElementById('task-picker-title').textContent).toBe('Convert Media');
        expect(document.getElementById('task-picker-sidebar').classList.contains('is-disabled')).toBe(true);
        const folderRequest = globalThis.fetch.mock.calls.find(([url]) => url.startsWith('/partials/folder-picker'));
        expect(folderRequest[0]).not.toContain('select_current=1');
        // Run Task's picker has the Libraries level above Library Paths.
        expect(folderRequest[0]).toContain('library_level=1');
    });

    /**
     * The folder step opens on Library Paths each time it is shown, wherever its picker was left,
     * and the picker keeps the folders checked there.
     */
    it('opens the folder step on Library Paths again each time it is shown, with every check kept', async () => {
        await openAndChoose();
        modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-checkbox]').click();
        const childrenRequests = () => globalThis.fetch.mock.calls.filter(([url]) => String(url).startsWith('/partials/folder-picker/children'));
        expect(childrenRequests()).toHaveLength(0);

        modalRoot.querySelector('[data-action="task-picker.folders-back"]').click();
        selectPickerTask('convert');
        await vi.waitFor(() => expect(childrenRequests()).toHaveLength(1));

        const url = new URL(String(childrenRequests()[0][0]), 'http://x');
        expect(url.searchParams.get('path')).toBe('');
        await vi.waitFor(() => expect(modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"]')?.classList.contains('is-selected')).toBe(true));
    });

    it('opens the media header action on the tasks, and the folders it chooses are the target', async () => {
        document.body.dataset.page = 'media-table';
        window.appState.selectedRowIds = new Set(['41']);

        await openTaskPickerForFolders();
        selectPickerTask('find-example-files');
        await vi.waitFor(() => expect(
            modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"]'),
        ).not.toBeNull());
        modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-checkbox]').click();
        globalThis.fetch.mockResolvedValueOnce({
            ok: true,
            json: async () => ({ok: true, data: {}}),
        });

        // A task with nothing to set starts once its folders are chosen.
        useSelectedFoldersForTaskPicker();

        await vi.waitFor(() => expect(globalThis.fetch.mock.calls.at(-1)[0]).toBe('/tasks/launch'));
        const body = JSON.parse(globalThis.fetch.mock.calls.at(-1)[1].body);
        expect(body.media_file_ids).toEqual([]);
        expect(body.folder_paths).toEqual(['/media/Movies/Alpha']);
    });

    // A task that reads no file or folder, such as Find Unrecorded Trash Files, declares what it
    // covers, and Run Task asks for no folders.
    describe('a task with a fixed target', () => {
        const trashTask = {
            key: 'find-unrecorded', label: 'Find Unrecorded Trash Files', category: 'system', supports_multi_select: false,
            fixed_target: 'every trash folder',
            options_schema: [{key: 'found_files', type: 'select', label: 'Found Files', options: [{value: 'list', label: 'List Only'}]}],
            default_options: {found_files: 'list'},
        };

        beforeEach(() => {
            window.appState.taskDefinitions = [...window.appState.taskDefinitions, trashTask];
            modalRoot.querySelector('#task-picker-configure').insertAdjacentHTML('afterbegin',
                '<div id="task-picker-target"><span data-target-chip></span><ul data-target-paths hidden></ul></div><span id="task-picker-summary"></span>');
        });

        it('skips the folder step and names what it covers', async () => {
            await openTaskPicker();
            selectPickerTask('find-unrecorded');

            expect(document.getElementById('task-picker-folders').hidden).toBe(true);
            expect(document.getElementById('task-picker-configure').hidden).toBe(false);
            expect(document.querySelector('[data-target-chip]').textContent).toBe('Every trash folder');
            expect(document.querySelector('[data-target-paths]').hidden).toBe(true);
            expect(document.getElementById('task-picker-summary').textContent).toContain('Find Unrecorded Trash Files on every trash folder.');
            expect(document.getElementById('task-picker-change-folders').hidden).toBe(true);
            expect(globalThis.fetch.mock.calls.filter(([url]) => String(url).startsWith('/partials/folder-picker'))).toHaveLength(0);
        });

        it('stays offered with many rows selected and launches with no files or folders', async () => {
            document.body.dataset.page = 'media-table';
            window.appState.selectedRowIds = new Set(['41', '42']);
            expect(getEligibleTasks().map((task) => task.key)).toContain('find-unrecorded');
            globalThis.fetch.mockResolvedValueOnce({ok: true, status: 200, json: async () => ({ok: true, data: {job_id: 5}})});

            await launchBulkTask('find-unrecorded', {found_files: 'list'});

            const [url, init] = globalThis.fetch.mock.calls.at(-1);
            expect(url).toBe('/tasks/launch');
            const body = JSON.parse(init.body);
            expect(body.media_file_ids).toEqual([]);
            expect(body.folder_paths).toEqual([]);
            expect(body.options.found_files).toBe('list');
        });

        /**
         * The picker hides the Run button it was started from, and the task monitor opens over the
         * page, so a toast placed by the last press sat at the window's top left. The monitor names
         * the task and its number, so the queued toast belongs in the corner.
         */
        it('says the task is queued in the corner stack, not beside the button pressed', async () => {
            const shown = vi.spyOn(toast, 'success').mockImplementation(() => document.createElement('div'));
            globalThis.fetch.mockResolvedValueOnce({ok: true, status: 200, json: async () => ({ok: true, data: {job_id: 5}})});

            await launchBulkTask('find-unrecorded', {found_files: 'list'});

            expect(shown).toHaveBeenCalledWith('Task queued (#5).', {placement: 'stack'});
            shown.mockRestore();
        });

        /**
         * Run & Monitor opens the task monitor, which names the task, its number, and that it is
         * queued, so a queued toast would say it twice and cover the monitor's buttons.
         */
        it('says nothing in a toast when Run & Monitor opens the task monitor', async () => {
            const shown = vi.spyOn(toast, 'success').mockImplementation(() => document.createElement('div'));
            const ajax = vi.fn();
            vi.stubGlobal('htmx', {ajax});
            const anchor = document.createElement('div');
            anchor.id = 'task-log-modal-anchor';
            document.body.append(anchor);
            globalThis.fetch.mockResolvedValueOnce({ok: true, status: 200, json: async () => ({ok: true, data: {job_id: 5}})});

            try {
                await launchBulkTask('find-unrecorded', {found_files: 'list'}, true);

                expect(shown).not.toHaveBeenCalled();
                expect(ajax).toHaveBeenCalledWith('GET', '/partials/task-monitor/5', {target: '#task-log-modal-anchor', swap: 'innerHTML'});
            } finally {
                anchor.remove();
                shown.mockRestore();
            }
        });
    });

    // The picker has closed by the time the answer arrives, and the dashboard has no actions
    // line, so the toast is the only place a refused launch can be seen.
    it('shows a refused launch as a toast on a page without the actions line', async () => {
        const shown = vi.spyOn(toast, 'error').mockImplementation(() => undefined);
        window.appState.pickerFolderSelection = ['/media/Movies/Alpha'];
        globalThis.fetch.mockResolvedValueOnce({
            ok: false,
            status: 403,
            json: async () => ({ok: false, error: 'This request could not be verified. Reload the page and try again.', code: 'csrf'}),
        });

        await launchBulkTask('check-video-integrity', {});

        expect(shown).toHaveBeenCalledWith('This request could not be verified. Reload the page and try again.');
        shown.mockRestore();
    });

    it('selecting folders enables Continue, which commits them and opens the task\'s options', async () => {
        await openAndChoose();

        modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-checkbox]').click();
        const continueBtn = document.getElementById('task-picker-folders-continue-btn');
        expect(continueBtn.disabled).toBe(false);

        useSelectedFoldersForTaskPicker();

        expect(window.appState.pickerFolderSelection).toEqual(['/media/Movies/Alpha']);
        expect(document.getElementById('task-picker-folders-actions').hidden).toBe(true);
        expect(document.getElementById('task-picker-browse').hidden).toBe(true);
        expect(document.getElementById('task-picker-configure').hidden).toBe(false);
        expect(document.getElementById('task-picker-change-folders').hidden).toBe(false);
    });

    it('Continue does nothing while no folder is selected', async () => {
        await openAndChoose();

        useSelectedFoldersForTaskPicker();

        expect(window.appState.pickerFolderSelection).toEqual([]);
        expect(document.getElementById('task-picker-folders').hidden).toBe(false);
    });

    it('a task that runs on one folder at a time takes one folder', async () => {
        await openAndChoose('convert-single');

        modalRoot.querySelectorAll('[data-fp-checkbox]').forEach((checkbox) => checkbox.click());

        expect(document.getElementById('task-picker-folders-continue-btn').disabled).toBe(true);
        expect(document.getElementById('task-picker-folders-intro').textContent).toBe('Choose one folder. This task runs on one folder at a time.');
    });

    it('the categories do nothing while the folder step shows', async () => {
        await openAndChoose();
        modalRoot.querySelector('[data-fp-checkbox]').click();

        modalRoot.querySelector('[data-category="all"]').click();

        expect(document.getElementById('task-picker-sidebar').classList.contains('is-disabled')).toBe(true);
        expect(window.appState.pickerFolderSelection).toEqual([]);
        expect(document.getElementById('task-picker-folders').hidden).toBe(false);
    });

    it('Back on the folder step returns to the tasks and keeps the checked folders', async () => {
        await openAndChoose();
        modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-checkbox]').click();

        document.querySelector('[data-action="task-picker.folders-back"]').click();

        expect(document.getElementById('task-picker-tiles').hidden).toBe(false);
        expect(window.appState.pickerTaskKey).toBeNull();
        selectPickerTask('convert');
        expect(modalRoot.querySelector('[data-path="/media/Movies/Alpha"]').classList.contains('is-selected')).toBe(true);
    });

    it('re-opening starts with a fresh folder selection', async () => {
        await openAndChoose();
        modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-checkbox]').click();
        useSelectedFoldersForTaskPicker();

        closeTaskPicker();
        await openTaskPicker();

        expect(document.getElementById('task-picker-tiles').hidden).toBe(false);
        expect(window.appState.pickerFolderSelection).toEqual([]);
        selectPickerTask('convert');
        expect(document.getElementById('task-picker-folders').hidden).toBe(false);
        expect(modalRoot.querySelector('[data-path="/media/Movies/Alpha"]').classList.contains('is-selected')).toBe(false);
        expect(document.getElementById('task-picker-folders-continue-btn').disabled).toBe(true);
    });

    it('Change Folders and Back on the options return to the folder step with the folders still checked', async () => {
        await openAndChoose();
        modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-checkbox]').click();
        useSelectedFoldersForTaskPicker();

        changeSelectedFolders();

        expect(document.getElementById('task-picker-folders').hidden).toBe(false);
        const alphaRow = modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"]');
        expect(alphaRow.classList.contains('is-selected')).toBe(true);
        expect(document.getElementById('task-picker-folders-continue-btn').disabled).toBe(false);

        useSelectedFoldersForTaskPicker();
        taskPickerBack();

        expect(document.getElementById('task-picker-folders').hidden).toBe(false);
        expect(document.getElementById('task-picker-title').textContent).toBe('Convert Media');
    });

    it('Change returns to the options with their edits, and another choice of the task starts fresh', async () => {
        const crf = () => modalRoot.querySelector('[data-option-key="crf"]');
        await openAndChoose();
        modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-checkbox]').click();
        useSelectedFoldersForTaskPicker();
        crf().value = '24';
        crf().dispatchEvent(new Event('input', {bubbles: true}));

        changeSelectedFolders();
        useSelectedFoldersForTaskPicker();
        expect(document.getElementById('task-picker-configure').hidden).toBe(false);
        expect(crf().value).toBe('24');

        changeSelectedFolders();
        document.querySelector('[data-action="task-picker.folders-back"]').click();
        selectPickerTask('convert');
        useSelectedFoldersForTaskPicker();
        expect(crf().value).toBe('20');
    });

    it("opens the chosen task's help page from its options, and Run Task's own on the other steps", async () => {
        const topic = () => modalRoot.querySelector('.help-button').dataset.helpTopic;
        setHelpTopics(['dialog:run-task', 'task:convert']);
        try {
            await openAndChoose();
            expect(topic()).toBe('dialog:run-task');
            modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-checkbox]').click();
            useSelectedFoldersForTaskPicker();
            expect(topic()).toBe('task:convert');
            changeSelectedFolders();
            expect(topic()).toBe('dialog:run-task');
            setHelpTopics(['dialog:run-task']);
            useSelectedFoldersForTaskPicker();
            expect(topic()).toBe('dialog:run-task');
        } finally {
            setHelpTopics([]);
        }
    });

    it("shows the task's notices above its options", async () => {
        window.appState.taskDefinitions[0].notice = {type: 'info', message: 'Every file keeps audio.'};
        await openAndChoose();
        modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-checkbox]').click();
        useSelectedFoldersForTaskPicker();
        expect(document.getElementById('task-picker-notices').textContent).toBe('Every file keeps audio.');
    });

    /**
     * A run can move a folder the picker listed, as Shorten the Title Folder moves a title folder,
     * so the folder step lists Library Paths again each time it opens on them, rather than showing
     * the listing it drew before.
     */
    it('lists Library Paths again each time the folder step opens on them', async () => {
        await openAndChoose();
        const children = () => globalThis.fetch.mock.calls.filter(([url]) => String(url).startsWith('/partials/folder-picker/children'));
        expect(children()).toHaveLength(0);

        closeTaskPicker();
        await openAndChoose();

        await vi.waitFor(() => expect(children()).toHaveLength(1));
        expect(new URL(children()[0][0], 'http://x').searchParams.get('path')).toBe('');
        expect(globalThis.fetch.mock.calls.filter(([url]) => String(url).startsWith('/partials/folder-picker?'))).toHaveLength(1);
    });

    it('closeTaskPicker() resets the folder selection', async () => {
        await openAndChoose();
        modalRoot.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-checkbox]').click();
        useSelectedFoldersForTaskPicker();
        expect(window.appState.pickerFolderSelection.length).toBe(1);

        closeTaskPicker();

        expect(window.appState.pickerFolderSelection).toEqual([]);
        expect(modalRoot.querySelector('[data-path="/media/Movies/Alpha"]').classList.contains('is-selected')).toBe(false);
    });
});

// renderOptionFields(): card layout + master-section grouping

// Non-default markers: dot shows on change, click resets

describe('non-default markers', () => {
    const def = {
        key: 'find-multiple-audio-tracks',
        options_schema: [
            { key: 'bitrate_threshold_kbps', type: 'number', label: 'Bitrate threshold' },
            { key: 'dry_run', type: 'checkbox', label: 'Dry run', group: 'master', section: 'safety' },
            { key: 'include_extensions', type: 'tag-input', suggest: 'extension', label: 'Required extensions', group: 'master', section: 'filters' },
            { key: 'languages', type: 'tag-input', label: 'Track languages' },
        ],
        default_options: { bitrate_threshold_kbps: 5000, dry_run: false, include_extensions: ['mkv'], languages: ['en'] },
        master_sections: { safety: 'Safety', filters: 'File Filters' },
    };

    /** @type {HTMLElement} */
    let host;
    let editor;

    beforeEach(async () => {
        window.appState.taskDefinitions = [def];
        window.appState.pickerTaskKey = def.key;
        host = document.createElement('div');
        host.id = 'task-picker-option-fields';
        document.body.appendChild(host);
        editor = createTaskOptionsEditor(host, def, {idPrefix: ''});
        editor.render();
        editor.refresh();
    });

    afterEach(() => {
        getTaskOptionsEditor(host)?.destroy();
        host.remove();
        window.appState.pickerTaskKey = null;
        window.appState.taskDefinitions = [];
    });

    it('keeps every dot hidden while values match the defaults', () => {
        document.querySelectorAll('.option-row-reset').forEach((dot) => {
            expect(dot.hidden).toBe(true);
        });
    });

    it('shows the dot for exactly the field that differs from its default', async () => {
        const checkbox = document.querySelector('[data-option-key="dry_run"]');
        checkbox.checked = true;

        editor.refresh();

        expect(document.querySelector('[data-reset-key="dry_run"]').hidden).toBe(false);
        expect(document.querySelector('[data-reset-key="bitrate_threshold_kbps"]').hidden).toBe(true);
        expect(document.querySelector('[data-reset-key="include_extensions"]').hidden).toBe(true);
    });

    it('reads a dotted extension that matches the default as no change (no spurious dot)', async () => {
        const text = document.querySelector('[data-option-key="include_extensions"] .token-field-text');
        const enter = () => text.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
        text.value = '.MKV';
        enter();
        editor.refresh();
        expect(getTokenField('picker-opt-include_extensions').getValues()).toEqual(['mkv']);
        expect(document.querySelector('[data-reset-key="include_extensions"]').hidden).toBe(true);

        text.value = '.mp4';
        enter();
        editor.refresh();
        expect(document.querySelector('[data-reset-key="include_extensions"]').hidden).toBe(false);
    });

    it('clicking the dot resets the field to its default and hides the dot again', async () => {
        const checkbox = document.querySelector('[data-option-key="dry_run"]');
        checkbox.checked = true;
        editor.refresh();

        const dot = document.querySelector('[data-reset-key="dry_run"]');
        expect(dot.hidden).toBe(false);
        dot.click();

        expect(checkbox.checked).toBe(false);
        expect(document.querySelector('[data-reset-key="dry_run"]').hidden).toBe(true);
    });

    it('marks a token field a person changed, and its dot puts the default tokens back', async () => {
        const text = document.querySelector('[data-option-key="languages"] .token-field-text');
        expect(document.querySelector('[data-reset-key="languages"]').hidden).toBe(true);

        text.value = 'de';
        text.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
        editor.refresh();
        expect(document.querySelector('[data-reset-key="languages"]').hidden).toBe(false);

        document.querySelector('[data-reset-key="languages"]').click();

        expect(getTokenField('picker-opt-languages').getValues()).toEqual(['en']);
        expect(document.querySelector('[data-option-key="languages"] .token-field-label').textContent).toBe('en');
        expect(document.querySelector('[data-reset-key="languages"]').hidden).toBe(true);
    });
});

// Preset bar. Combobox subscription survives every reload

describe('shared preset combo wiring', () => {
    /** @type {HTMLElement} */
    let bar;
    let editor;

    /** Simulate the server rendering the preset bar, then HTMX settling it. */
    function fakePresetBarSwap(presets, selectedId) {
        bar.innerHTML = `
            <div class="task-picker-preset-bar-inner"
                 data-presets='${JSON.stringify(presets)}'
                 data-selected-preset-id="${selectedId}">
                <div id="task-picker-preset-combo"
                     data-combo='${JSON.stringify({
                         options: presets.map((p) => ({value: String(p.id), label: p.preset_name})),
                         value: String(selectedId),
                         placeholder: 'Choose a preset…',
                     })}'></div>
            </div>`;
        bar.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true, detail: {target: bar}}));
    }

    beforeEach(() => {
        window.appState.taskDefinitions = [{
            key: 'my-task',
            label: 'My Task',
            options_schema: [{key: 'quality', type: 'text', label: 'Quality'}],
            default_options: {quality: 'default'},
        }];
        window.appState.pickerTaskKey = 'my-task';

        bar = document.createElement('div');
        bar.id = 'task-picker-preset-bar';
        document.body.appendChild(bar);
        const fields = document.createElement('div');
        fields.id = 'task-picker-option-fields';
        document.body.appendChild(fields);
        editor = createTaskOptionsEditor(fields, window.appState.taskDefinitions[0], {presetHost: bar, idPrefix: ''});

        window.htmx = {
            ajax: vi.fn((method, url) => {
                // Mirror the real partial: select the requested preset, and none when the
                // request names none.
                const m = /selected_preset_id=(\d+)/.exec(String(url));
                fakePresetBarSwap([
                    {id: 1, preset_name: 'Low', options: {quality: 'low'}},
                    {id: 2, preset_name: 'High', options: {quality: 'high'}},
                ], m ? Number(m[1]) : '');
            }),
        };
    });

    afterEach(() => {
        editor.destroy();
        delete window.htmx;
        window.appState.pickerTaskKey = null;
        window.appState.taskDefinitions = [];
        document.body.innerHTML = '';
    });

    it('picking a preset in the dropdown fills the option fields', async () => {
        const {getCombobox} = await import('app/combobox');

        void editor.loadPresets();

        const cb = getCombobox('task-picker-preset-combo');
        expect(cb).toBeTruthy();

        cb.setValue('2'); // user picks "High" (non-silent → notifies subscribers)

        const input = document.querySelector('#task-picker-option-fields [data-option-key="quality"]');
        expect(input).toBeTruthy();
        expect(input.value).toBe('high');
    });

    it('re-subscribes the fresh combo instance after the bar reloads again', async () => {
        const {getCombobox} = await import('app/combobox');

        void editor.loadPresets();
        getCombobox('task-picker-preset-combo').setValue('2');
        // Selecting the preset replaces the bar and its combobox.

        getCombobox('task-picker-preset-combo').setValue('1'); // pick "Low" on the NEW instance

        const input = document.querySelector('#task-picker-option-fields [data-option-key="quality"]');
        expect(input.value).toBe('low');
    });

    it('opens with no preset selected, so choosing the first preset fills its options', async () => {
        // Regression: the bar preselected the first preset while the fields held the task
        // defaults, and choosing the displayed preset changed nothing, so it never applied.
        const {getCombobox} = await import('app/combobox');
        const fields = document.getElementById('task-picker-option-fields');
        fields.innerHTML = renderOptionFields(window.appState.taskDefinitions[0], {quality: 'default'});

        void editor.loadPresets();

        expect(getCombobox('task-picker-preset-combo').getValue()).toBe('');
        expect(editor.selectedPresetId()).toBeNull();
        expect(document.getElementById('task-picker-preset-combo-input').placeholder).toBe('Choose a preset…');

        getCombobox('task-picker-preset-combo').setValue('1');

        expect(fields.querySelector('[data-option-key="quality"]').value).toBe('low');
        expect(editor.selectedPresetId()).toBe('1');
    });

    it('selects no preset after Reset puts the defaults back', async () => {
        const {resetPickerToDefaults} = await import('app/task-picker');
        const {getCombobox} = await import('app/combobox');

        void editor.loadPresets();
        getCombobox('task-picker-preset-combo').setValue('2');
        expect(editor.selectedPresetId()).toBe('2');

        resetPickerToDefaults();

        const input = document.querySelector('#task-picker-option-fields [data-option-key="quality"]');
        expect(input.value).toBe('default');
        expect(editor.selectedPresetId()).toBeNull();
    });

    it('starts a new preset when Save is pressed with no preset selected', async () => {
        const fetchSpy = vi.spyOn(globalThis, 'fetch');

        void editor.loadPresets();
        void editor.savePreset();

        expect(fetchSpy).not.toHaveBeenCalled();
        expect(document.querySelector('[data-new-preset-dialog] [data-new-preset-name]')).not.toBeNull();
        fetchSpy.mockRestore();
    });
});

// Select fields render as the app's combobox, never a native <select>

describe('renderOptionField() select → combobox', () => {
    const def = {
        key: 'tagged',
        options_schema: [
            { key: 'required_title_tag_mode', type: 'select', label: 'Required tag matching', group: 'master', section: 'filters', options: ['any', 'all'] },
        ],
        default_options: { required_title_tag_mode: 'all' },
        master_sections: { filters: 'File Filters' },
    };

    it('emits a data-combo container instead of a native <select>', () => {
        const container = document.createElement('div');
        container.innerHTML = renderOptionFields(def, {});

        expect(container.querySelector('select')).toBeNull();
        const el = container.querySelector('[data-option-key="required_title_tag_mode"]');
        expect(el.tagName).toBe('DIV');
        expect(el.getAttribute('data-field-type')).toBe('select');

        const cfg = JSON.parse(el.getAttribute('data-combo'));
        expect(cfg.options).toEqual([{value: 'any', label: 'any'}, {value: 'all', label: 'all'}]);
        expect(cfg.value).toBe('all');
    });

    it('points the label at the combobox INPUT, not the unlabelable container div', () => {
        // `<label for="<container-id>">` on a <div> silently resolves to nothing;
        // createComboBox ids its inner text input "<container-id>-input".
        const container = document.createElement('div');
        container.innerHTML = renderOptionFields(def, {});

        expect(container.querySelector('label').getAttribute('for'))
            .toBe('picker-opt-required_title_tag_mode-input');
    });

    it('falls back to the first option when the default names no valid one', () => {
        const container = document.createElement('div');
        container.innerHTML = renderOptionFields({...def, default_options: {}}, {});

        const cfg = JSON.parse(container.querySelector('[data-option-key="required_title_tag_mode"]').getAttribute('data-combo'));
        expect(cfg.value).toBe('any');
    });

    it('reads its value from data-combo before the combobox upgrade has run', async () => {
        const { collectPickerOptions } = await import('app/task-picker');
        const host = document.createElement('div');
        host.id = 'task-picker-option-fields';
        host.innerHTML = renderOptionFields(def, {});
        document.body.appendChild(host);

        // No initComboboxAuto() here. A launch must still post the real value.
        expect(collectPickerOptions().required_title_tag_mode).toBe('all');

        getTaskOptionsEditor(host)?.destroy();
        host.remove();
    });
});

// File Filters card: empty filters fold away behind an "add" rail

// The form's clicks, which task-picker.js delegates from document.body

let actionDelegationInstalled = false;

/**
 * Wires `data-action` clicks the way main.js does on a live page, once for the whole file,
 * because a second install dispatches every click twice.
 */
function ensureActionDelegation() {
    if (!actionDelegationInstalled) {
        installActionDelegation();
        actionDelegationInstalled = true;
    }
}


describe('the option form in the modal', () => {
    const def = {
        key: 'convert',
        label: 'Convert',
        options_schema: [
            {key: 'dry_run', type: 'checkbox', label: 'Dry run', group: 'master', section: 'mode'},
            {key: 'exclude_extensions', type: 'tag-input', suggest: 'extension', label: 'Excluded extensions', group: 'master', section: 'filters'},
            {key: 'required_title_tags', type: 'tag-input', label: 'Required title tags', group: 'master', section: 'filters'},
            {key: 'required_title_tag_mode', type: 'select', label: 'Required tag matching', group: 'master', section: 'filters', options: ['any', 'all'], depends_on: 'required_title_tags'},
            {key: 'force', type: 'checkbox', label: 'Force', group: 'master', section: 'processing', folded: true},
        ],
        default_options: {dry_run: false, force: false},
        master_sections: {mode: 'Run Mode', filters: 'File Filters', processing: 'Processing'},
    };

    /** @type {HTMLElement} */
    let host;
    let editor;

    beforeAll(() => ensureActionDelegation());

    beforeEach(async () => {
        window.appState.taskDefinitions = [def];
        window.appState.pickerTaskKey = def.key;
        document.body.innerHTML = `
            <div class="task-picker-dialog">
                <div class="task-picker-frame">
                    <button type="button" class="btn btn--link" id="task-picker-reset-all" hidden>Reset All</button>
                    <div data-run-mode-host></div>
                    <div id="task-picker-option-fields"></div>
                </div>
                <span id="task-picker-summary"></span>
                <button type="button" class="btn btn--primary" id="task-picker-launch-monitor-btn">Run &amp; Monitor</button>
            </div>`;
        host = document.getElementById('task-picker-option-fields');
        showTaskPickerConfigure(def);
        editor = getTaskOptionsEditor(host);
        editor.refresh();
        // The task has no options of its own, so the form opens on its Task Options tab.
        host.querySelector('[role="tab"][data-option-tab="run"]').click();
    });

    afterEach(() => {
        document.body.innerHTML = '';
        window.appState.pickerTaskKey = null;
        window.appState.taskDefinitions = [];
    });

    /** @param {string} key */
    const field = (key) => host.querySelector(`[data-option-key="${key}"]`).closest('.task-picker-field');

    const resetAll = () => document.getElementById('task-picker-reset-all');

    it('clicking a menu item brings its filter and dependent on screen and closes the menu', () => {
        const menu = host.querySelector('[data-add-filter-menu]');
        menu.open = true;

        host.querySelector('[data-add-filter="required_title_tags"]').click();

        expect(field('required_title_tags').classList.contains('task-picker-field--collapsed')).toBe(false);
        expect(field('required_title_tag_mode').classList.contains('task-picker-field--collapsed')).toBe(false);
        expect(host.querySelector('[data-add-filter="required_title_tags"]').hidden).toBe(true);
        expect(menu.open).toBe(false);
    });

    it('a click outside the Add Filter menu closes it', async () => {
        const menu = host.querySelector('[data-add-filter-menu]');
        menu.open = true;
        // The menu opens under the menu controller on its toggle event, which is queued.
        await new Promise((resolve) => setTimeout(resolve, 0));

        document.body.click();

        expect(menu.open).toBe(false);
    });

    it('the remove button empties a token field filter and puts Reset All away', async () => {
        host.querySelector('[data-add-filter="required_title_tags"]').click();
        const text = host.querySelector('[data-option-key="required_title_tags"] .token-field-text');
        text.value = 'anime';
        text.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
        editor.refresh();
        expect(resetAll().hidden).toBe(false);

        host.querySelector('[data-remove-filter="required_title_tags"]').click();

        expect(getTokenField('picker-opt-required_title_tags').getValues()).toEqual([]);
        expect(field('required_title_tags').classList.contains('task-picker-field--collapsed')).toBe(true);
        expect(resetAll().hidden).toBe(true);
    });

    it('offers Reset All for any changed option, a folded one included', async () => {
        host.querySelector('[data-option-key="force"]').checked = true;

        editor.refresh();

        expect(resetAll().hidden).toBe(false);
        expect(host.querySelector('[data-more-meta]').textContent).toBe('1 option, 1 changed');

        host.querySelector('[data-option-key="force"]').checked = false;
        editor.refresh();

        expect(resetAll().hidden).toBe(true);
    });

    it('removing a filter returns its dependent to the default, so Reset All counts nothing hidden', () => {
        host.querySelector('[data-add-filter="required_title_tags"]').click();
        host.querySelector('[data-option-key="required_title_tags"]').value = '4k';
        const mode = host.querySelector('[data-option-key="required_title_tag_mode"]');
        mode.setAttribute('data-combo', JSON.stringify({options: [{value: 'any', label: 'any'}, {value: 'all', label: 'all'}], value: 'all'}));

        host.querySelector('[data-remove-filter="required_title_tags"]').click();

        expect(JSON.parse(mode.getAttribute('data-combo')).value).toBe('any');
        expect(resetAll().hidden).toBe(true);
    });

    it('Escape closes an open Add Filter menu and leaves the modal alone', async () => {
        const menu = host.querySelector('[data-add-filter-menu]');
        // The menu becomes a layer on its toggle event, which the browser fires a task later.
        const toggled = new Promise((resolve) => menu.addEventListener('toggle', resolve, {once: true}));
        menu.open = true;
        await toggled;
        // Page listeners in both phases stand in for whatever else would close the modal.
        const modalEscape = vi.fn();
        document.addEventListener('keydown', modalEscape, true);
        document.addEventListener('keydown', modalEscape);

        menu.querySelector('summary').dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
        document.removeEventListener('keydown', modalEscape, true);
        document.removeEventListener('keydown', modalEscape);

        expect(menu.open).toBe(false);
        expect(modalEscape).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(menu.querySelector('summary'));
    });

    it('Escape with the Add Filter menu closed still reaches the modal', () => {
        const modalEscape = vi.fn();
        document.addEventListener('keydown', modalEscape);

        host.querySelector('[data-add-filter-menu] summary').dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
        document.removeEventListener('keydown', modalEscape);

        expect(modalEscape).toHaveBeenCalledOnce();
    });

    it('the Dry Run button sets the run-mode input and relabels the dialog', () => {
        const launchMonitor = document.getElementById('task-picker-launch-monitor-btn');
        document.querySelector('[data-run-mode-value="dry"]').click();

        expect(launchMonitor.classList.contains('btn--primary-warning')).toBe(true);
        expect(launchMonitor.classList.contains('btn--primary')).toBe(false);

        expect(host.querySelector('[data-option-key="dry_run"]').checked).toBe(true);
        expect(document.querySelector('[data-run-mode-value="dry"]').getAttribute('aria-pressed')).toBe('true');
        expect(document.querySelector('[data-run-mode-value="live"]').getAttribute('aria-pressed')).toBe('false');
        expect(document.querySelector('.task-picker-dialog').classList.contains('is-dry-run')).toBe(true);
        expect(resetAll().hidden).toBe(false);
        expect(document.getElementById('task-picker-summary').textContent).toBe('A dry run of Convert, which changes no file.');

        document.querySelector('[data-run-mode-value="live"]').click();

        expect(host.querySelector('[data-option-key="dry_run"]').checked).toBe(false);
        expect(document.querySelector('.task-picker-dialog').classList.contains('is-dry-run')).toBe(false);
        expect(launchMonitor.classList.contains('btn--primary')).toBe(true);
        expect(launchMonitor.classList.contains('btn--primary-warning')).toBe(false);
        expect(document.getElementById('task-picker-summary').textContent).toBe('Convert.');
    });
});

describe('the inline row that renames a preset', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('reads Cancel as a ghost, then Rename as the alternative commit', async () => {
        document.body.innerHTML = `<div id="task-picker-preset-bar">
            <div data-presets='[{"id":8,"preset_name":"Nightly"}]' data-selected-preset-id="8"></div></div>
            <div id="task-picker-option-fields"></div>`;

        const editor = createTaskOptionsEditor(document.getElementById('task-picker-option-fields'), {key: 'test'}, {
            presetHost: document.getElementById('task-picker-preset-bar'), idPrefix: '',
        });
        editor.renamePreset();

        const row = [...document.querySelectorAll('#task-picker-preset-bar .btn')]
            .map((button) => [button.textContent.trim(), [...button.classList].filter((name) => name.startsWith('btn--') && name !== 'btn--sm')]);
        expect(row).toEqual([
            ['Cancel', ['btn--ghost']],
            ['Rename', ['btn--secondary']],
        ]);
        editor.destroy();
    });
});

// A right-click target against a row left checked in the table

describe('a right-click target with a row left checked', () => {
    const def = {
        key: 'convert',
        label: 'Convert',
        supports_multi_select: false,
        options_schema: [{key: 'crf', type: 'number', label: 'Quality'}],
        default_options: {crf: 20},
    };

    beforeAll(() => ensureActionDelegation());

    beforeEach(() => {
        document.body.innerHTML = `
            <div id="task-picker-modal" hidden></div>
            <div id="task-picker-browse"></div>
            <div id="task-picker-configure" hidden>
                <div id="task-picker-target"><span data-target-chip></span><ul data-target-paths hidden></ul></div>
                <div id="task-picker-option-fields"></div>
                <span id="task-picker-summary"></span>
            </div>`;
        window.appState.taskDefinitions = [def];
        window.appState.pickerTaskKey = def.key;
        window.appState.pickerFolderSelection = [];
        window.appState.selectedRowIds = new Set([5, 6]);
        window.appState.selectedFolderPaths = new Set();
        window.appState.selectAllMatching = false;
        window.appState.pickerContextOverride = [{type: 'folder', path: '/tv/Show (2022)', name: 'Show (2022)'}];
    });

    afterEach(() => {
        closeTaskPicker();
        document.body.innerHTML = '';
        window.appState.selectedRowIds = new Set();
        window.appState.taskDefinitions = [];
        vi.unstubAllGlobals();
    });

    it('counts the right-clicked folder on the chip', () => {
        showTaskPickerConfigure(def);

        expect(document.querySelector('[data-target-chip]').textContent).toContain('1 folder selected');
        expect(document.getElementById('task-picker-summary').textContent).toBe('Convert on 1 folder. Every task option is at its default.');
    });

    it('sizes the eligible tasks by the right-clicked folder', () => {
        expect(getEligibleTasks().map((task) => task.key)).toEqual(['convert']);
    });

    it('launches the task on the right-clicked folder alone', async () => {
        const fetchMock = vi.fn(async () => ({ok: true, status: 200, json: async () => ({ok: true, data: {}})}));
        vi.stubGlobal('fetch', fetchMock);

        await launchBulkTask('convert', {});

        const body = JSON.parse(fetchMock.mock.calls.at(-1)[1].body);
        expect(body.media_file_ids).toEqual([]);
        expect(body.folder_paths).toEqual(['/tv/Show (2022)']);
    });

    describe('on the Media Table', () => {
        /** @param {Record<string, unknown>} answer */
        const answering = (answer) => vi.fn(async (url) => ({
            ok: true,
            status: 200,
            json: async () => (String(url).startsWith('/ui/media/selection/task-files') ? {ok: true, ...answer} : {ok: true, data: {job_id: 4}}),
        }));
        const launches = (fetchMock) => fetchMock.mock.calls.filter(([url]) => url === '/tasks/launch');

        beforeEach(() => {
            document.body.dataset.page = 'media-table';
            document.body.insertAdjacentHTML('beforeend', '<input type="hidden" id="filter-q" value="S01E01">');
        });

        afterEach(() => {
            delete document.body.dataset.page;
        });

        it('acts on the files of the folder the filter shows', async () => {
            const fetchMock = answering({narrows: true, ids: [11, 12]});
            vi.stubGlobal('fetch', fetchMock);

            await launchBulkTask('convert', {});

            const asked = JSON.parse(fetchMock.mock.calls[0][1].body);
            expect(asked).toEqual({files: [], folders: ['/tv/Show (2022)']});
            const body = JSON.parse(launches(fetchMock)[0][1].body);
            expect(body.media_file_ids).toEqual([11, 12]);
            expect(body.folder_paths).toEqual([]);
        });

        it('asks nothing while no filter, search, or run is on the table', async () => {
            document.getElementById('filter-q').value = '';
            const fetchMock = answering({narrows: true, ids: [11]});
            vi.stubGlobal('fetch', fetchMock);

            await launchBulkTask('convert', {});

            expect(fetchMock.mock.calls.filter(([url]) => String(url).startsWith('/ui/media/selection/task-files'))).toHaveLength(0);
            expect(JSON.parse(launches(fetchMock)[0][1].body).folder_paths).toEqual(['/tv/Show (2022)']);
        });

        it('acts on the whole folder while nothing narrows the table', async () => {
            const fetchMock = answering({narrows: false, ids: []});
            vi.stubGlobal('fetch', fetchMock);

            await launchBulkTask('convert', {});

            const body = JSON.parse(launches(fetchMock)[0][1].body);
            expect(body.media_file_ids).toEqual([]);
            expect(body.folder_paths).toEqual(['/tv/Show (2022)']);
        });

        it('counts the files of the folder the filter shows, as the selection band does', async () => {
            vi.stubGlobal('fetch', answering({narrows: true, ids: [11]}));

            showTaskPickerConfigure(def);
            await vi.waitFor(() => expect(document.querySelector('[data-target-chip]').textContent).toContain('1 file selected'));

            expect(document.getElementById('task-picker-summary').textContent).toBe('Convert on 1 file. Every task option is at its default.');
            expect(getTaskPickerSelectionSubtitle()).toBe('1 file selected');
        });

        it('counts the folder while nothing narrows the table', async () => {
            const fetchMock = answering({narrows: false, ids: []});
            vi.stubGlobal('fetch', fetchMock);

            showTaskPickerConfigure(def);
            await vi.waitFor(() => expect(fetchMock).toHaveBeenCalled());
            await Promise.resolve();

            expect(document.querySelector('[data-target-chip]').textContent).toContain('1 folder selected');
            expect(getTaskPickerSelectionSubtitle()).toBe('1 folder selected');
        });

        it('launches nothing when no file of the folder matches', async () => {
            const fetchMock = answering({narrows: true, ids: []});
            vi.stubGlobal('fetch', fetchMock);
            const shown = vi.spyOn(toast, 'error').mockImplementation(() => {});

            await launchBulkTask('convert', {});

            expect(launches(fetchMock)).toHaveLength(0);
            expect(shown).toHaveBeenCalledWith('No file in the selected folders matches the filter.');
            shown.mockRestore();
        });
    });
});

// The target row's chip and its path list

describe('the target row', () => {
    const def = {
        key: 'convert',
        label: 'Convert',
        options_schema: [{key: 'crf', type: 'number', label: 'Quality'}],
        default_options: {crf: 20},
    };

    beforeAll(() => ensureActionDelegation());

    beforeEach(() => {
        window.appState.taskDefinitions = [def];
        window.appState.pickerTaskKey = def.key;
        window.appState.pickerContextOverride = [
            {type: 'folder', path: '/tv/Show (2022)/Season 01'},
            {type: 'file', path: '/movies/Arrival (2016)/Arrival (2016) Bluray-1080p.mkv'},
        ];
        document.body.innerHTML = `
            <div id="task-picker-browse"></div>
            <div id="task-picker-configure" hidden>
                <div id="task-picker-target"><span data-target-chip></span><ul data-target-paths hidden></ul></div>
                <div id="task-picker-option-fields"></div>
                <span id="task-picker-summary"></span>
            </div>`;
    });

    afterEach(() => {
        document.body.innerHTML = '';
        window.appState.pickerContextOverride = null;
        window.appState.pickerTaskKey = null;
        window.appState.taskDefinitions = [];
    });

    it('counts the selection on the chip and keeps the full paths hidden until asked', () => {
        showTaskPickerConfigure(def);

        const chip = document.querySelector('[data-target-chip]');
        expect(chip.textContent).toContain('1 file and 1 folder selected');
        const list = document.querySelector('[data-target-paths]');
        expect(list.hidden).toBe(true);
        expect(Array.from(list.querySelectorAll('li')).map((li) => li.textContent)).toEqual([
            '/tv/Show (2022)/Season 01',
            '/movies/Arrival (2016)/Arrival (2016) Bluray-1080p.mkv',
        ]);
    });

    it('Show Paths opens the list and turns into Hide Paths', () => {
        showTaskPickerConfigure(def);
        const button = document.querySelector('[data-action="task-picker.toggle-paths"]');

        button.click();

        expect(document.querySelector('[data-target-paths]').hidden).toBe(false);
        expect(button.textContent).toBe('Hide Paths');
        expect(button.getAttribute('aria-expanded')).toBe('true');
    });

    it('says how many chosen files a staging task skips because they were rejected', async () => {
        window.appState.pickerContextOverride = [
            {type: 'folder', path: '/tv/Show (2022)/Season 01'},
            {type: 'file', id: 41, path: '/tv/Other/Other S01E01-E02.mkv'},
        ];
        const fetchMock = vi.fn(async () => ({ok: true, status: 200, json: async () => ({ok: true, data: {count: 2}})}));
        vi.stubGlobal('fetch', fetchMock);
        try {
            showTaskPickerConfigure({...def, key: 'split-multi-episode-file', stages_output: true});

            await vi.waitFor(() => expect(document.querySelector('.task-picker-target-rejected')).not.toBeNull());
            expect(document.querySelector('.task-picker-target-rejected').textContent).toBe('2 files were rejected in Staged Files, so this task skips them');
            // The selection is posted, because thousands of files are too long for an address.
            const [url, init] = fetchMock.mock.calls[0];
            expect(url).toBe('/ui/staged/rejections');
            expect(init.method).toBe('POST');
            expect(JSON.parse(init.body)).toEqual({task_key: 'split-multi-episode-file', file_ids: ['41'], folders: ['/tv/Show (2022)/Season 01']});
        } finally {
            vi.unstubAllGlobals();
        }
    });

    it('shows what a task has to say of the chosen files below its own lines', async () => {
        window.appState.pickerContextOverride = [
            {type: 'folder', path: '/tv/Show (2022)'},
            {type: 'file', id: 41, path: '/tv/Other/Other S01E01.mkv'},
        ];
        const fetchMock = vi.fn(async () => ({ok: true, status: 200, json: async () => ({ok: true, data: {notices: ['Sonarr names <b> the files of 1 of the 2 series.']}})}));
        vi.stubGlobal('fetch', fetchMock);
        try {
            document.getElementById('task-picker-configure').insertAdjacentHTML('beforeend', '<div id="task-picker-notices"></div>');
            showTaskPickerConfigure({...def, target_notices: true, notices: [{message: 'Its own line.', type: 'info'}]});

            const notices = document.getElementById('task-picker-notices');
            await vi.waitFor(() => expect(notices.textContent.replace(/\s/gu, ' ')).toContain('Sonarr names <b> the files of 1 of the 2 series.'));
            expect(notices.textContent.indexOf('Its own line.')).toBeLessThan(notices.textContent.indexOf('Sonarr'));
            const [url, init] = fetchMock.mock.calls[0];
            expect(url).toBe('/ui/tasks/target-notices');
            expect(init.method).toBe('POST');
            expect(JSON.parse(init.body)).toEqual({task_key: def.key, file_ids: ['41'], folders: ['/tv/Show (2022)']});
        } finally {
            vi.unstubAllGlobals();
        }
    });

    it('asks nothing for a task that cannot stage output', () => {
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);
        try {
            showTaskPickerConfigure(def);

            expect(fetchMock).not.toHaveBeenCalled();
            expect(document.querySelector('.task-picker-target-rejected')).toBeNull();
        } finally {
            vi.unstubAllGlobals();
        }
    });
});

// A task whose target is the media table's view, such as Export Table View as CSV

describe('a task whose target is the table view', () => {
    const def = {
        key: 'export-as-csv',
        label: 'Export Table View as CSV',
        category: 'export',
        task_picker_eligible: true,
        supports_multi_select: true,
        targets_table_view: true,
        options_schema: [{key: 'run_time_limit_seconds', type: 'number', label: 'Time Limit Per Run', folded: true}],
        default_options: {run_time_limit_seconds: 3600},
    };

    beforeAll(() => ensureActionDelegation());

    beforeEach(() => {
        window.appState.taskDefinitions = [def, {key: 'convert', task_picker_eligible: true, supports_multi_select: true}];
        window.appState.pickerTaskKey = def.key;
        window.appState.pickerContextOverride = null;
        window.appState.filterPresets = [{id: 'hevc', name: 'HEVC Only'}];
        document.body.dataset.page = 'media-table';
        document.body.innerHTML = `
            <form id="media-filter-form">
                <input type="hidden" name="filter_preset_id" id="preset-id" value="hevc">
                <input type="hidden" name="temp_filters" id="filter-temp-filters" value='[{"source":"file.size"}]'>
                <input type="hidden" name="sort" id="filter-sort" value="size">
                <input type="hidden" name="dir" id="filter-dir" value="desc">
                <input type="hidden" name="q" id="filter-q" value="">
            </form>
            <div id="media-table-meta-summary"><span data-footer-files="total">12,480</span></div>
            <table><thead><tr>
                <th class="media-table-header-cell" data-column-key="file.filename" data-column-label="Filename" data-sort-key="filename"></th>
                <th class="media-table-header-cell" data-column-key="file.size" data-column-label="Size" data-sort-key="size"></th>
            </tr></thead></table>
            <div id="task-picker-browse"></div>
            <div id="task-picker-configure" hidden>
                <div id="task-picker-target"><span data-target-chip></span><ul data-target-paths hidden></ul></div>
                <div id="task-picker-option-fields"></div>
                <span id="task-picker-summary"></span>
            </div>`;
    });

    afterEach(() => {
        document.body.innerHTML = '';
        delete document.body.dataset.page;
        window.appState.pickerTaskKey = null;
        window.appState.taskDefinitions = [];
        window.appState.filterPresets = [];
        vi.unstubAllGlobals();
    });

    it('is offered on the Media page and nowhere else', () => {
        expect(getEligibleTasks().map((task) => task.key)).toContain('export-as-csv');

        document.body.dataset.page = 'dashboard';

        expect(getEligibleTasks().map((task) => task.key)).toEqual(['convert']);
    });

    it('reads This view with the filter, sort and columns the file will hold', () => {
        showTaskPickerConfigure(def);

        expect(document.querySelector('[data-target-chip]').textContent).toBe('This view, 12,480 files');
        expect(document.getElementById('task-picker-summary').textContent).toContain('Export Table View as CSV on this view, 12,480 files.');
        const list = document.querySelector('[data-target-paths]');
        expect(list.hidden).toBe(false);
        expect(Array.from(list.querySelectorAll('li')).map((li) => li.textContent)).toEqual([
            'Filter: HEVC Only, 1 temporary rule',
            'Sort: Size, descending',
            'Columns: Filename, Size',
        ]);
    });

    it('launches with the view in its options and no files or folders, whatever rows are selected', async () => {
        window.appState.pickerContextOverride = [{type: 'file', id: 7, path: '/tv/a.mkv'}];
        const fetchMock = vi.fn(async () => ({ok: true, status: 200, json: async () => ({ok: true, data: {job_id: 9}})}));
        vi.stubGlobal('fetch', fetchMock);

        await launchBulkTask('export-as-csv', {run_time_limit_seconds: 3600});

        const [url, init] = fetchMock.mock.calls.at(-1);
        expect(url).toBe('/tasks/launch');
        const body = JSON.parse(init.body);
        expect(body.media_file_ids).toEqual([]);
        expect(body.folder_paths).toEqual([]);
        expect(body.options.run_time_limit_seconds).toBe(3600);
        const view = new URLSearchParams(body.options.view);
        expect([view.get('sort'), view.get('dir')]).toEqual(['size', 'desc']);
        expect(view.has('page')).toBe(false);
    });

    it('launches with the words the dialog showed for the view, which the Task Monitor shows in place of the query string', async () => {
        const fetchMock = vi.fn(async () => ({ok: true, status: 200, json: async () => ({ok: true, data: {job_id: 9}})}));
        vi.stubGlobal('fetch', fetchMock);

        await launchBulkTask('export-as-csv', {run_time_limit_seconds: 3600});

        const body = JSON.parse(fetchMock.mock.calls.at(-1)[1].body);
        expect(body.options.view_summary).toBe('Filter: HEVC Only, 1 temporary rule. Sort: Size, descending. Columns: Filename, Size.');
    });
});

/**
 * A results view's own task buttons, such as the ones a Find Renamed Title Folders's results
 * offer, open the task for the checked rows, or for the row a click selected while no checkbox
 * is checked, because the checkboxes are hidden by default.
 */
describe('a results view task button', () => {
    beforeEach(async () => {
        installActionDelegation();
        const {clearAll} = await import('app/selection-model');
        const {clearRowFocus} = await import('app/row-focus');
        clearAll();
        clearRowFocus();
        window.appState.pickerContextOverride = null;
        window.appState.taskDefinitions = [{key: 'rename', label: 'Rename Title', category: 'rename', task_picker_eligible: true, supports_multi_select: true}];
        document.body.innerHTML = `
            <nav>
                <button type="button" data-action="task-picker.configure-selection" data-task-key="rename">Rename Title</button>
                <span id="task-result-actions-status"></span>
            </nav>`;
    });

    afterEach(() => {
        window.appState.pickerContextOverride = null;
        document.body.innerHTML = '';
    });

    const status = () => document.getElementById('task-result-actions-status')?.textContent?.trim() ?? '';

    it('opens the task for the clicked row when no checkbox is checked', async () => {
        const {focusRowKey} = await import('app/row-focus');
        focusRowKey('41');

        /** @type {HTMLButtonElement} */ (document.querySelector('button')).click();

        expect(status()).toBe('');
        expect(window.appState.pickerContextOverride).toEqual([expect.objectContaining({type: 'file', id: 41})]);
    });

    it('opens the task for the checked rows and leaves the clicked row out', async () => {
        const {selectFile} = await import('app/selection-model');
        const {focusRowKey} = await import('app/row-focus');
        selectFile(43, '/tv/b.mkv');
        focusRowKey('41');

        /** @type {HTMLButtonElement} */ (document.querySelector('button')).click();

        expect(status()).toBe('');
        expect(window.appState.pickerContextOverride).toBeNull();
    });

    it('asks for rows first when no row is checked or clicked', () => {
        /** @type {HTMLButtonElement} */ (document.querySelector('button')).click();

        expect(status()).toBe('Select the rows first.');
        expect(window.appState.pickerContextOverride).toBeNull();
    });
});
