/**
 * Tests for bulk-rename.js. The live-preview repaint, tab strip, dirty-dots,
 * and preset bar for the bulk-rename modal.
 *
 * Mirrors: web/assets/js/app/bulk-rename.js
 * The pure name engine itself is covered by tests/js/rename-rules.test.js;
 * these tests cover the DOM side: rule reading, row diff/classes, the status /
 * meta / apply state, tab switching, dirty-dots, and preset load/save/delete.
 */

import {readFileSync} from 'node:fs';
import {installActionDelegation} from 'app/actions';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {initBulkRenameDialog, readEditList, readRules, refreshPreview, switchTab, switchMode, writeEditList} from 'app/bulk-rename';
import {getCombobox, getComboboxFromElement, initComboboxAuto} from 'app/combobox';
import {confirmDialog} from 'app/confirm';

vi.mock('app/confirm', () => ({confirmAsk: vi.fn(), confirmDialog: vi.fn(() => Promise.resolve(false))}));

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

/** One category per scope, enough to see which set the builder opened on. */
const tokenScopes = {
    series: {
        label: 'Series',
        required: ['season', 'episode'],
        categories: [{
            key: 'series',
            label: 'Series',
            note: '',
            rows: [{
                insert: 'Series Title', key: 'seriestitle', sample: 'A Series', required: false,
                unfillable: false, blank: 'blank for this file', modifiers: ['wrap', 'truncate'],
            }],
        }],
    },
    movie: {
        label: 'Movie',
        required: [],
        categories: [{
            key: 'movie',
            label: 'Movie',
            note: '',
            rows: [{
                insert: 'Movie Title', key: 'movietitle', sample: 'A Movie', required: false,
                unfillable: false, blank: 'blank for this file', modifiers: ['wrap', 'truncate'],
            }],
        }],
    },
    music: {
        label: 'Music',
        required: [],
        categories: [{
            key: 'artist',
            label: 'Artist',
            note: '',
            rows: [{
                insert: 'Artist Name', key: 'artistname', sample: 'Artist Name', required: false,
                unfillable: false, blank: 'blank for this file', modifiers: ['wrap', 'truncate'],
            }],
        }],
    },
};

/**
 * Build the bulk-rename dialog DOM with the given rows.
 * @param {Array<{original: string, dir: string, modified?: number, season?: number, episode?: number, sidecars?: string[]}>} rows
 * @param {Object<string, string>} [inputValues] id → value for rule inputs.
 * @param {{presets?: Array<Object>, folderNames?: Object<string, string[]>}} [opts]
 * @returns {HTMLElement} the dialog root
 */
function buildDialog(rows, inputValues = {}, opts = {}) {
    const presets = opts.presets || [];
    const root = document.createElement('div');
    root.innerHTML = `
        <form id="bulk-rename-form">
            <input type="hidden" name="_csrf" value="tok">
            <input id="br-preserve-subtitle-tags" name="preserve_subtitle_tags" type="checkbox" value="1" checked>
            <input id="br-rename-sidecars" name="rename_sidecars" type="checkbox" value="1" checked>
            <input type="hidden" name="mode" id="br-mode" value="current_name">
            <input type="hidden" name="template" id="br-template" value="">
            <input type="hidden" name="edits" id="br-edits" value="">
            <script type="application/json" id="br-preset-data">${JSON.stringify({
                presets,
                modes: ['current_name', 'name_list', 'template', 'edit'],
                lastMode: opts.lastMode || 'current_name',
                contexts: opts.contexts || {},
                loadedFields: opts.loadedFields || [],
                subtitleNaming: {extensions: ["srt", "ass", "ssa", "vtt", "sup", "idx", "sub"], words: ["en", "eng", "forced", "sdh", "pt", "default", "commentary"], flags: ["forced", "sdh", "default", "commentary"]},
                extensions: ['mkv', 'mp4', 'srt', 'custom'],
                caseVocabulary: {spellings: {bluray: 'BluRay', hdr: 'HDR', ddp: 'DDP'}, audioCodecs: ['ddp'], smallWords: ['of', 'the']},
                fieldGroups: opts.fieldGroups || [],
                tokenScopes: opts.tokenScopes || {},
                folderNames: opts.folderNames || {},
            })}</script>
            <div class="segmented-control" id="br-mode-switch">
                <button type="button" class="segmented-control__item is-active" data-mode="current_name">Rules</button>
                <button type="button" class="segmented-control__item" data-mode="name_list">List</button>
                <button type="button" class="segmented-control__item" data-mode="template">Template</button>
            </div>
            <div id="br-current-name"></div>
            <div id="br-name-list-panel" hidden>
                <textarea id="br-name-list" name="name_list"></textarea>
                <input id="br-keep-original-extension" name="keep_original_extension" type="checkbox" value="1" checked>
                <input id="br-number-conflicts" name="number_conflicts" type="checkbox" value="1">
                <div id="br-list-warning" hidden><span id="br-list-warning-text"></span></div>
            </div>
            <div class="br-template" id="br-template-panel" hidden>
                <div id="br-tpl-editor"></div>
                <div id="br-token-builder"></div>
                <input id="br-then-problematic" name="then_cleanup_problematic_chars" type="checkbox" value="1">
                <input id="br-then-spaces" name="then_cleanup_collapse_spaces" type="checkbox" value="1">
                <input id="br-then-diacritics" name="then_normalize_diacritics" type="checkbox" value="1">
                <input id="br-then-ext" name="then_include_extension" type="checkbox" value="1">
            </div>
            <div class="br-preset-bar">
                <div id="br-preset-select" data-combo='${JSON.stringify({
                    options: [{value: '', label: 'No preset'}, ...presets.map((p) => ({value: String(p.id), label: p.name}))],
                    value: '',
                })}'></div>
                <span id="br-preset-dirty" hidden>•</span>
                <button type="button" id="br-preset-save" disabled>Save</button>
                <div class="br-preset-saveas-anchor">
                    <button type="button" id="br-preset-saveas" aria-expanded="false">Save as…</button>
                    <div class="popover popover--sm popover--above popover--end br-preset-saveas-panel" id="br-preset-saveas-row" hidden>
                        <input type="text" id="br-preset-name">
                        <input type="text" id="br-preset-description">
                        <button type="button" id="br-preset-saveas-confirm">Save</button>
                        <button type="button" id="br-preset-saveas-cancel">Cancel</button>
                    </div>
                </div>
                <button type="button" id="br-preset-delete" disabled>Delete</button>
            </div>
            <div class="tabs br-tabs-row"><div class="br-families" role="tablist">
                <button type="button" class="tabs__tab is-active" data-tab="replace" role="tab" aria-selected="true">Replace<span class="tabs__dot" hidden></span></button>
                <button type="button" class="tabs__tab" data-tab="add" role="tab" aria-selected="false">Add<span class="tabs__dot" hidden></span></button>
                <button type="button" class="tabs__tab" data-tab="remove" role="tab" aria-selected="false">Remove<span class="tabs__dot" hidden></span></button>
                <button type="button" class="tabs__tab" data-tab="number" role="tab" aria-selected="false">Number<span class="tabs__dot" hidden></span></button>
                <button type="button" class="tabs__tab" data-tab="case" role="tab" aria-selected="false">Case<span class="tabs__dot" hidden></span></button>
                <button type="button" class="tabs__tab" data-tab="cleanup" role="tab" aria-selected="false">Cleanup<span class="tabs__dot" hidden></span></button>
                <button type="button" class="tabs__tab" data-tab="characters" role="tab" aria-selected="false">Characters<span class="tabs__dot" hidden></span></button>
                <button type="button" class="tabs__tab" data-tab="extension" role="tab" aria-selected="false">Extension<span class="tabs__dot" hidden></span></button>
            </div></div>
            <div class="br-tabpanel is-active" data-panel="replace">
                <input id="br-find" name="find" type="text">
                <input id="br-replace" name="replace_with" type="text">
                <input id="br-case" name="case_sensitive" type="checkbox" value="1">
                <input id="br-match-literal" name="match_mode" type="radio" value="literal" checked>
                <input id="br-match-wildcard" name="match_mode" type="radio" value="wildcard">
                <input id="br-match-regex" name="match_mode" type="radio" value="regex">
                <div id="br-occurrence" data-combo='${JSON.stringify({
                    name: 'occurrence',
                    options: [{value: 'all', label: 'All'}, {value: 'first', label: 'First'}, {value: 'last', label: 'Last'}],
                    value: 'all',
                })}'></div>
                <p id="br-wildcard-hint" hidden></p>
            </div>
            <div class="br-tabpanel" data-panel="add" hidden>
                <input id="br-prefix" name="prefix" type="text">
                <input id="br-suffix" name="suffix" type="text">
                <input id="br-insert" name="insert_text" type="text">
                <input id="br-insert-pos" name="insert_pos" type="number">
                <input id="br-insert-from-start" name="insert_from" type="radio" value="start" checked>
                <input id="br-insert-from-end" name="insert_from" type="radio" value="end">
            </div>
            <div class="br-tabpanel" data-panel="remove" hidden>
                <input id="br-remove-position" name="remove_position" type="number">
                <input id="br-remove-count" name="remove_count" type="number">
                <input id="br-remove-from-start" name="remove_from" type="radio" value="start" checked>
                <input id="br-remove-from-end" name="remove_from" type="radio" value="end">
            </div>
            <div class="br-tabpanel" data-panel="number" hidden>
                <input id="br-number" name="number_enabled" type="checkbox" value="1">
                <input id="br-num-start" name="number_start" type="number">
                <input id="br-num-incr" name="number_increment" type="number">
                <input id="br-num-pad" name="number_padding" type="number">
                <div id="br-num-place" data-combo='${JSON.stringify({
                    name: 'number_placement',
                    options: [{value: 'suffix', label: 'suffix'}, {value: 'prefix', label: 'prefix'}, {value: 'pos', label: 'at pos'}],
                    value: 'suffix',
                })}'></div>
                <input id="br-num-pos" name="number_pos" type="number">
                <span id="br-num-pos-from-label">Count from</span>
                <div id="br-num-pos-from">
                    <input id="br-num-pos-from-start" name="number_pos_from" type="radio" value="start" checked>
                    <input id="br-num-pos-from-end" name="number_pos_from" type="radio" value="end">
                </div>
                <input id="br-num-separator" name="number_separator" type="text">
                <div id="br-num-order" data-combo='${JSON.stringify({
                    name: 'number_order',
                    options: [{value: 'selection', label: 'Selection'}, {value: 'name', label: 'Name'}, {value: 'modified', label: 'Modified date'}, {value: 'season_episode', label: 'Episode'}],
                    value: 'selection',
                })}'></div>
                <input id="br-num-restart" name="number_restart_per_folder" type="checkbox" value="1">
                <input id="br-pad-numbers" name="pad_numbers" type="checkbox" value="1">
                <input id="br-pad-numbers-width" name="pad_numbers_width" type="number" value="2">
            </div>
            <div class="br-tabpanel" data-panel="case" hidden>
                <div id="br-case-transform" data-combo='${JSON.stringify({
                    name: 'case_transform',
                    options: [{value: 'keep', label: 'Keep'}, {value: 'title', label: 'Title Case'}, {value: 'lower', label: 'lowercase'}, {value: 'upper', label: 'UPPERCASE'}, {value: 'sentence', label: 'Sentence case'}],
                    value: 'keep',
                })}'></div>
            </div>
            <div class="br-tabpanel" data-panel="cleanup" hidden>
                <input id="br-cleanup-problematic" name="cleanup_problematic_chars" type="checkbox" value="1">
                <input id="br-cleanup-replacement" name="cleanup_problematic_replacement" type="text" value="-">
                <input id="br-cleanup-spaces" name="cleanup_collapse_spaces" type="checkbox" value="1">
                <input id="br-cleanup-trim" name="cleanup_trim" type="checkbox" value="1">
                <input id="br-cleanup-brackets" name="cleanup_empty_brackets" type="checkbox" value="1">
            </div>
            <div class="br-tabpanel" data-panel="characters" hidden>
                <input id="br-normalize-diacritics" name="normalize_diacritics" type="checkbox" value="1">
                <input id="br-replace-symbols" name="replace_symbols" type="checkbox" value="1">
                <input id="br-symbol-replacement" name="symbol_replacement" type="text" value="-">
            </div>
            <div class="br-tabpanel" data-panel="extension" hidden>
                <div id="br-ext-transform" data-combo='${JSON.stringify({
                    name: 'ext_transform',
                    options: [{value: 'keep', label: 'Keep'}, {value: 'lower', label: 'lowercase'}, {value: 'replace', label: 'Replace with…'}],
                    value: 'keep',
                })}'></div>
                <input id="br-ext-replace" name="ext_replace" type="text">
            </div>
            <input id="br-ext" name="include_extension" type="checkbox" value="1">
            <input id="br-select-all" type="checkbox" checked>
            <input id="br-hide-unchanged" type="checkbox">
            <input id="br-file-filter" type="search">
            <div id="br-hidden-line" hidden><span data-hidden-text></span><button type="button" data-action="bulk-rename.show-all">Show All</button></div>
            <div id="br-rows"></div>
            <div id="br-preview-meta"></div>
            <div id="br-status"></div>
            <button id="br-apply" type="submit">Rename</button>
        </form>
    `;
    const rowsEl = root.querySelector('#br-rows');
    rows.forEach(({original, dir, modified = 0, season, episode, sidecars}, index) => {
        const row = document.createElement('div');
        row.className = 'br-row';
        row.dataset.fileId = String(index + 1);
        row.dataset.original = original;
        row.dataset.dir = dir;
        row.dataset.modified = String(modified);
        if (season !== undefined && episode !== undefined) {
            row.dataset.season = String(season);
            row.dataset.episode = String(episode);
        }
        if (sidecars !== undefined) {
            row.dataset.sidecars = JSON.stringify(sidecars);
        }
        row.innerHTML =
            `<input type="hidden" name="ordered_file_ids[]" value="${index + 1}">` +
            `<input class="br-row-check" type="checkbox" name="file_ids[]" value="${index + 1}" checked>` +
            '<div class="br-gutter"><span class="br-idx"></span><span class="br-mark"></span></div>' +
            '<div class="br-names"><div class="br-old-name"></div><div class="br-new-name"></div></div>';
        row.querySelector('.br-old-name').textContent = original;
        rowsEl.appendChild(row);
    });
    document.body.appendChild(root);
    initComboboxAuto();
    Object.entries(inputValues).forEach(([id, value]) => {
        const combo = getCombobox(id);
        if (combo) {
            combo.setValue(value, true);
            return;
        }
        const el = root.querySelector('#' + id);
        el.value = value;
    });
    return root;
}

/** @param {string} id @param {string} value */
function setComboValue(id, value) {
    const combo = getCombobox(id);
    expect(combo).not.toBeNull();
    combo.setValue(value);
}

afterEach(() => {
    document.body.innerHTML = '';
    vi.restoreAllMocks();
    delete global.fetch;
});

describe('readRules()', () => {
    it('reads text, number, checkbox and select controls with sane fallbacks', () => {
        const root = buildDialog([], {'br-find': 'x', 'br-num-pad': '0'});
        root.querySelector('#br-case').checked = true;
        const rules = readRules(root);
        expect(rules.find).toBe('x');
        expect(rules.caseSensitive).toBe(true);
        expect(rules.numberPadding).toBe(1);           // clamped to >= 1
        expect(rules.numberSeparator).toBe('');
        expect(rules.numberPlacement).toBe('suffix');  // default
        expect(rules.removePosition).toBe(0);          // empty number → 0
    });

    it('reads the new rule families', () => {
        const root = buildDialog([]);
        root.querySelector('#br-match-regex').checked = true;
        root.querySelector('#br-cleanup-problematic').checked = true;
        setComboValue('br-occurrence', 'last');
        setComboValue('br-case-transform', 'title');
        setComboValue('br-ext-transform', 'replace');
        root.querySelector('#br-ext-replace').value = 'mp4';
        const rules = readRules(root);
        expect(rules.matchMode).toBe('regex');
        expect(rules.occurrence).toBe('last');
        expect(rules.cleanupProblematicChars).toBe(true);
        expect(rules.cleanupProblematicReplacement).toBe('-');
        expect(rules.caseTransform).toBe('title');
        expect(rules.extTransform).toBe('replace');
        expect(rules.extReplace).toBe('.mp4');  // normalized to a leading dot
    });
});

describe('refreshPreview() — title case', () => {
    it('spells media tokens from the dialog vocabulary', () => {
        const root = buildDialog([{original: 'the.lord.of.the.rings.bluray.hdr.ddp5.1.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);
        setComboValue('br-case-transform', 'title');
        refreshPreview(root);

        expect(root.querySelector('.br-row .br-new-name').textContent).toBe('The.Lord.of.the.Rings.BluRay.HDR.DDP5.1.mkv');
    });
});

describe('refreshPreview() — status / apply state', () => {
    /**
     * The server draws the dialog again with the reason it refused the launch, and the preview
     * that runs as it opens must not write the count over it. A change to the rules ends it.
     */
    it('keeps the reason a launch was refused until the person changes the rules', () => {
        const root = buildDialog(
            [{original: 'old-a.mkv', dir: '/d'}, {original: 'keep.mkv', dir: '/d'}],
            {'br-find': 'old', 'br-replace': 'new'},
        );
        const reason = 'This server runs no jobs, because APP_DISABLE_JOBS is set.';
        const status = root.querySelector('#br-status');
        status.textContent = reason;
        status.classList.add('is-error');
        status.setAttribute('data-br-refusal', '');

        refreshPreview(root);
        refreshPreview(root);

        expect(status.textContent).toBe(reason);
        expect(status.classList.contains('is-error')).toBe(true);
        expect(root.querySelector('#br-apply').textContent).toBe('Rename 1', 'Apply still says what a new try renames.');

        root.querySelector('#br-replace').value = 'newer';
        refreshPreview(root);

        expect(status.textContent).toBe('1 of 2 selected will be renamed.');
        expect(status.classList.contains('is-error')).toBe(false);
        root.querySelector('#br-replace').value = 'new';
        refreshPreview(root);
        expect(status.textContent).toBe('1 of 2 selected will be renamed.', 'The reason does not come back with the old rules.');
    });

    it('keeps the reason a launch was refused when no file is left to rename', () => {
        const root = buildDialog([], {'br-find': 'old', 'br-replace': 'new'});
        const reason = 'This server runs no jobs, because APP_DISABLE_JOBS is set.';
        const status = root.querySelector('#br-status');
        status.textContent = reason;
        status.classList.add('is-error');
        status.setAttribute('data-br-refusal', '');

        refreshPreview(root);
        refreshPreview(root);

        expect(status.textContent).toBe(reason);
        expect(status.classList.contains('is-error')).toBe(true);
    });

    /** A preset's error takes the refusal's place, so the next preview may write over it. */
    it('lets the preview write over a preset error that took the place of a refused launch', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ok: false, status: 422,
            json: () => Promise.resolve({ok: false, error: 'A preset of that name exists.'}),
        }));
        const root = buildDialog(
            [{original: 'old-a.mkv', dir: '/d'}, {original: 'keep.mkv', dir: '/d'}],
            {'br-find': 'old', 'br-replace': 'new'},
        );
        const status = root.querySelector('#br-status');
        status.textContent = 'This server runs no jobs, because APP_DISABLE_JOBS is set.';
        status.classList.add('is-error');
        status.setAttribute('data-br-refusal', '');
        initBulkRenameDialog(root);
        refreshPreview(root);

        root.querySelector('#br-preset-saveas').click();
        root.querySelector('#br-preset-name').value = 'Old to new';
        root.querySelector('#br-preset-saveas-confirm').click();
        await flush();
        expect(status.textContent).toBe('A preset of that name exists.');

        refreshPreview(root);

        expect(status.textContent).toBe('1 of 2 selected will be renamed.');
        expect(status.classList.contains('is-error')).toBe(false);
    });

    it('marks changed rows, enables Apply, and shows the change count', () => {
        const root = buildDialog(
            [{original: 'old-a.mkv', dir: '/d'}, {original: 'keep.mkv', dir: '/d'}],
            {'br-find': 'old', 'br-replace': 'new'},
        );
        refreshPreview(root);

        const rows = root.querySelectorAll('.br-row');
        expect(rows[0].classList.contains('br-row--changed')).toBe(true);
        expect(rows[0].querySelector('.br-new-name').textContent).toBe('new-a.mkv');
        expect(rows[1].classList.contains('br-row--changed')).toBe(false);
        expect(rows[1].classList.contains('br-row--unchanged')).toBe(true);
        expect(root.querySelector('#br-status').textContent).toBe('1 of 2 selected will be renamed.');
        expect(root.querySelector('#br-apply').disabled).toBe(false);
        expect(root.querySelector('#br-apply').textContent).toBe('Rename 1');
    });

    it('disables Apply with the reason while library access is read only', () => {
        const root = buildDialog([{original: 'old-a.mkv', dir: '/d'}], {'br-find': 'old', 'br-replace': 'new'});
        document.body.dataset.libraryReadOnly = '1';
        try {
            refreshPreview(root);
        } finally {
            delete document.body.dataset.libraryReadOnly;
        }

        expect(root.querySelector('#br-apply').disabled).toBe(true);
        expect(root.querySelector('#br-apply').dataset.tooltip).toBe('Library Access is read only');
        refreshPreview(root);
        expect(root.querySelector('#br-apply').disabled).toBe(false);
        expect(root.querySelector('#br-apply').title).toBe('');
    });

    it('renders diff highlights on the changed row', () => {
        const root = buildDialog([{original: 'a.b.mkv', dir: '/d'}], {'br-find': '.', 'br-replace': ' '});
        refreshPreview(root);
        const row = root.querySelector('.br-row');
        // Only the changed punctuation is highlighted on each side.
        expect(row.querySelector('.br-old-name').querySelectorAll('.br-seg-del').length).toBeGreaterThan(0);
        expect(row.querySelector('.br-new-name').querySelectorAll('.br-seg-ins').length).toBeGreaterThan(0);
        expect(row.querySelector('.br-old-name').textContent).toBe('a.b.mkv');
        expect(row.querySelector('.br-new-name').textContent).toBe('a b.mkv');
        expect(row.querySelector('.br-mark').textContent).toBe('→');
    });

    it('highlights only changed characters within an otherwise matching token', () => {
        const root = buildDialog([{original: 'Episode.S01E09.mkv', dir: '/d'}], {'br-find': '09', 'br-replace': '10'});
        refreshPreview(root);
        const row = root.querySelector('.br-row');

        expect([...row.querySelectorAll('.br-seg-del')].map((el) => el.textContent)).toEqual(['09']);
        expect([...row.querySelectorAll('.br-seg-ins')].map((el) => el.textContent)).toEqual(['10']);
        expect(row.querySelector('.br-old-name').textContent).toBe('Episode.S01E09.mkv');
        expect(row.querySelector('.br-new-name').textContent).toBe('Episode.S01E10.mkv');
    });

    it('disables Apply when nothing changes', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}]);
        refreshPreview(root);
        expect(root.querySelector('#br-status').textContent).toBe('No selected files will change.');
        expect(root.querySelector('#br-apply').disabled).toBe(true);
        expect(root.querySelector('.br-mark').textContent).toBe('·');
    });

    it('flags conflicts, disables Apply, and reports the collision count', () => {
        const root = buildDialog(
            [{original: 'x1.mkv', dir: '/d'}, {original: 'x2.mkv', dir: '/d'}],
            {'br-remove-position': '2', 'br-remove-count': '1'},
        );
        refreshPreview(root);

        const rows = root.querySelectorAll('.br-row');
        expect(rows[0].classList.contains('br-row--conflict')).toBe(true);
        expect(rows[1].classList.contains('br-row--conflict')).toBe(true);
        expect(rows[0].querySelector('.br-mark').textContent).toBe('⚠');
        expect(root.querySelector('#br-status').textContent)
            .toBe('1 name collision. Nothing is renamed.');
        expect(root.querySelector('#br-apply').disabled).toBe(true);
    });

    it('counts two conflict groups whose space-joined keys would fuse into one', () => {
        const root = buildDialog(
            [
                {original: 'Xb.mkv', dir: '/x a'},
                {original: 'Yb.mkv', dir: '/x a'},
                {original: 'Xa b.mkv', dir: '/x'},
                {original: 'Ya b.mkv', dir: '/x'},
            ],
            {'br-remove-position': '1', 'br-remove-count': '1'},
        );
        refreshPreview(root);

        expect(root.querySelector('#br-preview-meta').textContent).toContain('2 conflicts');
        expect(root.querySelector('#br-status').textContent)
            .toBe('2 name collisions. Nothing is renamed.');
    });

    it('hides unchanged rows when hide-unchanged is checked', () => {
        const root = buildDialog(
            [{original: 'old.mkv', dir: '/d'}, {original: 'keep.mkv', dir: '/d'}],
            {'br-find': 'old', 'br-replace': 'new'},
        );
        root.querySelector('#br-hide-unchanged').checked = true;
        refreshPreview(root);

        const rows = root.querySelectorAll('.br-row');
        expect(rows[0].classList.contains('br-row--hidden')).toBe(false);
        expect(rows[1].classList.contains('br-row--hidden')).toBe(true);
    });

    it('keeps an unchanged file in view while a new name takes its name', () => {
        const root = buildDialog(
            [{original: 'old.mkv', dir: '/d'}, {original: 'new.mkv', dir: '/d'}, {original: 'keep.mkv', dir: '/d'}],
            {'br-find': 'old', 'br-replace': 'new'},
        );
        root.querySelector('#br-hide-unchanged').checked = true;
        refreshPreview(root);

        expect([...root.querySelectorAll('.br-row')].map((row) => row.classList.contains('br-row--hidden'))).toEqual([false, false, true]);
        expect(root.querySelector('#br-hidden-line [data-hidden-text]').textContent).toBe('1 unchanged file is hidden: Hide Unchanged is on.');
    });
});

describe('refreshPreview() — sidecars', () => {
    /** @param {Element} row */
    const sidecarLines = (row) => [...row.querySelectorAll('.br-sidecar')].map((line) => [
        line.querySelector('.br-sidecar-old').textContent,
        line.querySelector('.br-sidecar-new').textContent,
    ]);

    it('lists each changing video row\'s sidecars as lines under it with their new names', () => {
        const root = buildDialog([{original: 'Movie.mkv', dir: '/d', sidecars: ['Movie.en.srt', 'Movie-poster.jpg']}], {'br-find': 'Movie', 'br-replace': 'Film'});
        refreshPreview(root);
        const row = root.querySelector('.br-row');
        expect(sidecarLines(row)).toEqual([['Movie.en.srt', 'Film.en.srt'], ['Movie-poster.jpg', 'Film-poster.jpg']]);
        expect(row.style.getPropertyValue('--br-sidecar-lines')).toBe('2');
        expect(root.querySelector('#br-preview-meta').textContent).toContain('2 sidecars');
    });

    it('lists none while Rename Sidecars is off', () => {
        const root = buildDialog([{original: 'Movie.mkv', dir: '/d', sidecars: ['Movie.en.srt']}], {'br-find': 'Movie', 'br-replace': 'Film'});
        root.querySelector('#br-rename-sidecars').checked = false;
        refreshPreview(root);
        expect(sidecarLines(root.querySelector('.br-row'))).toEqual([]);
    });

    it('leaves a sidecar that is a checked row to its own rule', () => {
        const root = buildDialog([
            {original: 'Movie.mkv', dir: '/d', sidecars: ['Movie.en.srt', 'Movie.nfo']},
            {original: 'Movie.en.srt', dir: '/d'},
        ], {'br-find': 'Movie', 'br-replace': 'Film'});
        refreshPreview(root);
        expect(sidecarLines(root.querySelectorAll('.br-row')[0])).toEqual([['Movie.nfo', 'Film.nfo']]);
    });

    it('blocks the rename when a sidecar\'s new name is a file that stays', () => {
        const root = buildDialog(
            [{original: 'Movie.mkv', dir: '/d', sidecars: ['Movie.nfo']}],
            {'br-find': 'Movie', 'br-replace': 'Film'},
            {folderNames: {'/d': ['Movie.mkv', 'Movie.nfo', 'Film.nfo']}},
        );
        initBulkRenameDialog(root);
        refreshPreview(root);
        const row = root.querySelector('.br-row');
        expect(row.classList.contains('br-row--conflict')).toBe(true);
        expect(row.querySelector('.br-sidecar').classList.contains('br-sidecar--conflict')).toBe(true);
        expect(root.querySelector('#br-status').textContent).toBe('1 name collision. Nothing is renamed.');
        expect(root.querySelector('#br-apply').disabled).toBe(true);
    });

    it('numbers a List name past the numbers its sidecars would collide on', () => {
        const root = buildDialog(
            [{original: 'Movie.mkv', dir: '/d', sidecars: ['Movie.en.srt']}, {original: 'Film.mkv', dir: '/d'}],
            {},
            {folderNames: {'/d': ['Movie.mkv', 'Movie.en.srt', 'Film.mkv', 'Film.1.en.srt']}},
        );
        initBulkRenameDialog(root);
        switchMode(root, 'name_list');
        root.querySelectorAll('.br-row-check')[1].checked = false;
        root.querySelector('#br-number-conflicts').checked = true;
        root.querySelector('#br-name-list').value = 'Film.mkv\nFilm.mkv';
        refreshPreview(root);
        const row = root.querySelector('.br-row');
        expect(row.querySelector('.br-new-name').textContent).toBe('Film.2.mkv');
        expect(sidecarLines(row)).toEqual([['Movie.en.srt', 'Film.2.en.srt']]);
    });

    it.each([['1', true], ['0', false]])('reads a backslash in a List name as the server does, on Windows %s', (windows, refused) => {
        document.body.dataset.serverWindows = windows;
        const root = buildDialog([{original: 'AC\\DC.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);
        switchMode(root, 'name_list');
        root.querySelector('#br-name-list').value = 'AC\\DC (Live).mkv';
        refreshPreview(root);

        expect(root.querySelector('#br-apply').disabled).toBe(refused);
        delete document.body.dataset.serverWindows;
    });
});

describe('refreshPreview() — long names', () => {
    const LONG = 'Show (2020) - S01E01 - ' + 'Long Title '.repeat(24).trim() + ' [WEBDL-1080p]-GRP.mkv';
    const FITTED = 'Show (2020) - S01E01 - Long Title Long... [WEBDL-1080p]-GRP.mkv';
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.clearAllTimers();
        vi.useRealTimers();
    });

    /** Answers the fitted-names route with `answer(name)` for each name it is asked for. */
    function fitServer(answer) {
        global.fetch = vi.fn((url, init) => {
            const body = new URLSearchParams(init.body);
            const names = JSON.parse(body.get('names') || '[]').map((item) => ({...item, ...answer(item.name, body)}));
            return Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {names, reason: 'the new name is too long'}})});
        });
    }

    /** Sets the new name of the single row through the name list, and repaints once the server answers. */
    async function renameTo(root, name) {
        switchMode(root, 'name_list');
        root.querySelector('#br-name-list').value = name;
        refreshPreview(root);
        await vi.runAllTimersAsync();
    }

    it('shows the shortened name the run writes and counts it', async () => {
        fitServer((name) => ({fitted: name === LONG ? FITTED : name, refusal: ''}));
        const root = buildDialog([{original: 'old.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);

        await renameTo(root, LONG);

        const row = root.querySelector('.br-row');
        expect(global.fetch.mock.calls[0][0]).toBe('/partials/ctx-dialog/bulk-rename/fitted-names');
        expect(JSON.parse(new URLSearchParams(global.fetch.mock.calls[0][1].body).get('names'))).toEqual([{id: 1, name: LONG}]);
        expect(row.querySelector('.br-new-name').textContent).toBe(FITTED);
        expect(row.querySelector('.br-new-name').dataset.tooltip).toBe('Shortened by Long Name Handling from ' + LONG);
        expect(row.classList.contains('br-row--shortened')).toBe(true);
        expect(row.querySelector('.br-mark').textContent).toBe('…');
        expect(root.querySelector('#br-preview-meta').textContent).toContain('1 shortened');
    });

    it('skips a refused name with its reason and keeps the refusal on hover', async () => {
        fitServer(() => ({fitted: '', refusal: 'The name cannot be written. See Settings → File Naming → Long Name Handling.'}));
        const root = buildDialog([{original: 'old.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);

        await renameTo(root, LONG);

        const row = root.querySelector('.br-row');
        expect(row.querySelector('.br-new-name').textContent).toBe('Skipped: the new name is too long');
        expect(row.querySelector('.br-new-name').dataset.tooltip).toBe('The name cannot be written. See Settings → File Naming → Long Name Handling.');
        expect(row.classList.contains('br-row--blocked')).toBe(true);
        expect(root.querySelector('#br-apply').disabled).toBe(true);
    });

    it('asks again with the new choice when Long Name Handling changes', async () => {
        fitServer((name, body) => ({fitted: body.get('long_names') === 'refuse' ? '' : name, refusal: body.get('long_names') === 'refuse' ? 'refused' : ''}));
        const root = buildDialog([{original: 'old.mkv', dir: '/d'}]);
        // The view draws Long Name Handling as a combobox host, which posts `long_names`.
        const host = document.createElement('div');
        host.id = 'br-long-names';
        host.dataset.combo = JSON.stringify({name: 'long_names', value: 'app_setting', options: [{value: 'app_setting', label: 'File Naming Setting'}, {value: 'refuse', label: 'Refuse'}]});
        root.querySelector('form').append(host);
        initBulkRenameDialog(root);
        await renameTo(root, 'new.mkv');
        expect(root.querySelector('.br-row .br-new-name').textContent).toBe('new.mkv');

        getComboboxFromElement(host).open();
        host.querySelector('.combobox-option[data-value="refuse"]').click();
        await vi.runAllTimersAsync();

        expect(global.fetch).toHaveBeenCalledTimes(2);
        expect(new URLSearchParams(global.fetch.mock.calls[1][1].body).get('long_names')).toBe('refuse');
        expect(root.querySelector('.br-row .br-new-name').textContent).toBe('Skipped: the new name is too long');
        expect(readRules(root)).not.toHaveProperty('long_names');
    });

    it('asks a template preview to cut by the titles of each file\'s episodes, and a list preview not', async () => {
        fitServer((name) => ({fitted: name, refusal: ''}));
        const root = buildDialog([{original: 'old.mkv', dir: '/d'}], {}, {
            contexts: {'1': {scope: 'movie', values: {movietitle: 'New Movie'}}},
        });
        initBulkRenameDialog(root);
        switchMode(root, 'template');
        const editor = root.querySelector('#br-tpl-editor .template-input-editor');
        const paste = new Event('paste', {bubbles: true, cancelable: true});
        paste.clipboardData = {getData: () => '{Movie Title}'};
        editor.dispatchEvent(paste);
        await vi.runAllTimersAsync();
        await renameTo(root, 'New Movie.mkv');

        expect(global.fetch).toHaveBeenCalledTimes(2);
        expect(new URLSearchParams(global.fetch.mock.calls[0][1].body).get('template')).toBe('1');
        expect(new URLSearchParams(global.fetch.mock.calls[1][1].body).get('template')).toBe('0');
    });

    it('asks for each name once, however often the preview repaints', async () => {
        fitServer((name) => ({fitted: name, refusal: ''}));
        const root = buildDialog([{original: 'old.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);

        await renameTo(root, 'new.mkv');
        refreshPreview(root);
        refreshPreview(root);
        await vi.runAllTimersAsync();

        expect(global.fetch).toHaveBeenCalledTimes(1);
    });
});

describe('file selection', () => {
    it('filters submitted files by filename and restores them when cleared', () => {
        const root = buildDialog(
            [{original: 'episode.mkv', dir: '/d'}, {original: 'episode.srt', dir: '/d'}],
            {'br-find': 'episode', 'br-replace': 'show'},
        );
        initBulkRenameDialog(root);
        const filter = root.querySelector('#br-file-filter');
        const enter = new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true});
        filter.dispatchEvent(enter);
        expect(enter.defaultPrevented).toBe(true);
        filter.value = '.srt';
        filter.dispatchEvent(new Event('input', {bubbles: true}));

        const rows = root.querySelectorAll('.br-row');
        expect(rows[0].hidden).toBe(true);
        expect(rows[0].querySelector('.br-row-check').disabled).toBe(true);
        expect(rows[0].querySelector('.br-row-check').checked).toBe(true);
        expect(rows[1].hidden).toBe(false);
        expect(new FormData(root.querySelector('form')).getAll('file_ids[]')).toEqual(['2']);
        expect(root.querySelector('#br-preview-meta').textContent).toContain('1 / 1 selected');

        filter.value = '';
        filter.dispatchEvent(new Event('input', {bubbles: true}));
        expect(rows[0].hidden).toBe(false);
        expect(rows[0].querySelector('.br-row-check').disabled).toBe(false);
        expect(new FormData(root.querySelector('form')).getAll('file_ids[]')).toEqual(['1', '2']);
    });

    it('selects only matching files and blocks an empty filter result', () => {
        const root = buildDialog(
            [{original: 'episode.mkv', dir: '/d'}, {original: 'episode.srt', dir: '/d'}],
            {'br-find': 'episode', 'br-replace': 'show'},
        );
        initBulkRenameDialog(root);
        const filter = root.querySelector('#br-file-filter');
        filter.value = '.srt';
        filter.dispatchEvent(new Event('input', {bubbles: true}));
        root.querySelector('#br-select-all').click();
        expect(new FormData(root.querySelector('form')).getAll('file_ids[]')).toEqual([]);
        root.querySelector('#br-select-all').click();
        expect(new FormData(root.querySelector('form')).getAll('file_ids[]')).toEqual(['2']);

        filter.value = '.nfo';
        filter.dispatchEvent(new Event('input', {bubbles: true}));
        expect(root.querySelector('#br-status').textContent).toBe('No files match the filter.');
        expect(root.querySelector('#br-apply').disabled).toBe(true);
    });

    it('says how many files the filter leaves out and Hide Unchanged hides, with Show All', () => {
        installActionDelegation();
        const root = buildDialog(
            [{original: 'episode.mkv', dir: '/d'}, {original: 'episode.srt', dir: '/d'}, {original: 'other.srt', dir: '/d'}],
            {'br-find': 'episode', 'br-replace': 'show'},
        );
        document.body.append(root);
        initBulkRenameDialog(root);
        const filter = root.querySelector('#br-file-filter');
        const line = root.querySelector('#br-hidden-line');
        const text = () => line.hidden ? '' : line.querySelector('[data-hidden-text]').textContent;
        expect(text()).toBe('');

        filter.value = '.srt';
        filter.dispatchEvent(new Event('input', {bubbles: true}));
        expect(text()).toBe('1 file is hidden and left out: the filter is “.srt”.');

        root.querySelector('#br-hide-unchanged').checked = true;
        root.querySelector('#br-hide-unchanged').dispatchEvent(new Event('change', {bubbles: true}));
        expect(text()).toBe('1 file is hidden and left out: the filter is “.srt”. 1 unchanged file is hidden: Hide Unchanged is on.');

        filter.value = '.nfo';
        filter.dispatchEvent(new Event('input', {bubbles: true}));
        expect(text()).toBe('3 files are hidden and left out: the filter is “.nfo”.');

        root.querySelector('[data-action="bulk-rename.show-all"]').click();
        expect(text()).toBe('');
        expect(filter.value).toBe('');
        expect(new FormData(root.querySelector('form')).getAll('file_ids[]')).toEqual(['1', '2', '3']);
    });

    it('excludes an unchecked row from preview changes, numbering, and submission', () => {
        const root = buildDialog(
            [{original: 'alpha.mkv', dir: '/d'}, {original: 'beta.mkv', dir: '/d'}],
            {'br-num-start': '1', 'br-num-incr': '1', 'br-num-pad': '2'},
        );
        root.querySelector('#br-number').checked = true;
        root.querySelectorAll('.br-row-check')[0].checked = false;

        refreshPreview(root);

        const rows = root.querySelectorAll('.br-row');
        const master = root.querySelector('#br-select-all');
        expect(rows[0].classList.contains('br-row--excluded')).toBe(true);
        expect(rows[0].querySelector('.br-new-name').textContent).toBe('alpha.mkv');
        expect(rows[1].querySelector('.br-new-name').textContent).toBe('beta01.mkv');
        expect(master.checked).toBe(false);
        expect(master.indeterminate).toBe(true);
        expect(root.querySelector('#br-preview-meta').textContent).toContain('1 / 2 selected');
        expect(root.querySelector('#br-status').textContent).toBe('1 of 1 selected will be renamed.');
        expect(new FormData(root.querySelector('form')).getAll('file_ids[]')).toEqual(['2']);
    });

    it('uses the master checkbox to clear and restore the whole batch', () => {
        const root = buildDialog(
            [{original: 'old-a.mkv', dir: '/d'}, {original: 'old-b.mkv', dir: '/d'}],
            {'br-find': 'old', 'br-replace': 'new'},
        );
        initBulkRenameDialog(root);
        const master = root.querySelector('#br-select-all');

        master.click();

        expect([...root.querySelectorAll('.br-row-check')].every((input) => !input.checked)).toBe(true);
        expect([...root.querySelectorAll('.br-row')].every((row) => row.classList.contains('br-row--excluded'))).toBe(true);
        expect(root.querySelector('#br-status').textContent).toBe('No files selected.');
        expect(root.querySelector('#br-apply').disabled).toBe(true);

        master.click();

        expect([...root.querySelectorAll('.br-row-check')].every((input) => input.checked)).toBe(true);
        expect(root.querySelector('#br-status').textContent).toBe('2 of 2 selected will be renamed.');
        expect(root.querySelector('#br-apply').disabled).toBe(false);
    });

    it('keeps excluded rows visible when unchanged rows are hidden', () => {
        const root = buildDialog(
            [{original: 'old.mkv', dir: '/d'}, {original: 'keep.mkv', dir: '/d'}],
            {'br-find': 'old', 'br-replace': 'new'},
        );
        root.querySelectorAll('.br-row-check')[1].checked = false;
        root.querySelector('#br-hide-unchanged').checked = true;

        refreshPreview(root);

        expect(root.querySelectorAll('.br-row')[1].classList.contains('br-row--hidden')).toBe(false);
    });

    it('detects a selected target that collides with an excluded original name', () => {
        const root = buildDialog(
            [{original: 'alpha.mkv', dir: '/d'}, {original: 'beta.mkv', dir: '/d'}],
            {'br-find': 'alpha', 'br-replace': 'beta'},
        );
        root.querySelectorAll('.br-row-check')[1].checked = false;

        refreshPreview(root);

        const rows = root.querySelectorAll('.br-row');
        expect(rows[0].classList.contains('br-row--conflict')).toBe(true);
        expect(rows[1].classList.contains('br-row--conflict')).toBe(false);
        expect(root.querySelector('#br-status').textContent).toBe('1 name collision. Nothing is renamed.');
    });
});

describe('refreshPreview() — numbering options', () => {
    /** @param {HTMLElement} root @returns {string[]} */
    const newNames = (root) => [...root.querySelectorAll('.br-row .br-new-name')].map((el) => el.textContent);
    const twoFolders = [
        {original: 'Ep 10.mkv', dir: '/one', modified: 400},
        {original: 'Ep 3.mkv', dir: '/two', modified: 300},
        {original: 'Ep 9.mkv', dir: '/one', modified: 200},
        {original: 'Ep 1.mkv', dir: '/two', modified: 100},
    ];

    it('numbers in name order and keeps the rows where they are', () => {
        const root = buildDialog(twoFolders, {'br-num-separator': ' ', 'br-num-pad': '1', 'br-num-order': 'name'});
        root.querySelector('#br-number').checked = true;

        refreshPreview(root);

        expect(newNames(root)).toEqual(['Ep 10 4.mkv', 'Ep 3 2.mkv', 'Ep 9 3.mkv', 'Ep 1 1.mkv']);
        expect([...root.querySelectorAll('.br-row')].map((row) => row.dataset.original)).toEqual(twoFolders.map((row) => row.original));
    });

    it('numbers in modified date order and restarts in each folder', () => {
        const root = buildDialog(twoFolders, {'br-num-separator': ' ', 'br-num-pad': '1', 'br-num-order': 'modified'});
        root.querySelector('#br-number').checked = true;
        root.querySelector('#br-num-restart').checked = true;

        refreshPreview(root);

        expect(newNames(root)).toEqual(['Ep 10 2.mkv', 'Ep 3 2.mkv', 'Ep 9 1.mkv', 'Ep 1 1.mkv']);
    });

    it('numbers in episode order with the files without an episode last', () => {
        const root = buildDialog([
            {original: 'b.mkv', dir: '/s'},
            {original: 'x.mkv', dir: '/s', season: 1, episode: 2},
            {original: 'a.mkv', dir: '/s'},
            {original: 'y.mkv', dir: '/s', season: 1, episode: 1},
        ], {'br-num-pad': '1', 'br-num-order': 'season_episode'});
        root.querySelector('#br-number').checked = true;

        refreshPreview(root);

        expect(newNames(root)).toEqual(['b4.mkv', 'x2.mkv', 'a3.mkv', 'y1.mkv']);
    });

    it('leaves an unchecked row out of the order', () => {
        const root = buildDialog(twoFolders, {'br-num-separator': ' ', 'br-num-pad': '1', 'br-num-order': 'name'});
        root.querySelector('#br-number').checked = true;
        root.querySelectorAll('.br-row-check')[3].checked = false;

        refreshPreview(root);

        expect(newNames(root)).toEqual(['Ep 10 3.mkv', 'Ep 3 1.mkv', 'Ep 9 2.mkv', 'Ep 1.mkv']);
    });

    it('pads the numbers in the name and lights the Number tab', () => {
        const root = buildDialog([{original: 'Show - 5 - 5.1.mkv', dir: '/s'}], {'br-pad-numbers-width': '3'});
        root.querySelector('#br-pad-numbers').checked = true;

        refreshPreview(root);

        expect(newNames(root)).toEqual(['Show - 005 - 5.1.mkv']);
        expect(root.querySelector('.br-families .tabs__tab[data-tab="number"] .tabs__dot').hidden).toBe(false);
    });
});

describe('name list mode', () => {
    it('waits for a name before warning about a line count mismatch', () => {
        const root = buildDialog([
            {original: 'alpha.mkv', dir: '/d'},
            {original: 'beta.mkv', dir: '/d'},
        ]);
        switchMode(root, 'name_list');
        const input = root.querySelector('#br-name-list');

        expect(root.querySelector('#br-list-warning').hidden).toBe(true);
        input.value = '   ';
        refreshPreview(root);
        expect(root.querySelector('#br-list-warning').hidden).toBe(true);

        input.value = 'new-alpha.mkv';
        refreshPreview(root);
        expect(root.querySelector('#br-list-warning').hidden).toBe(false);
    });

    it('aligns list lines with the filtered files only', () => {
        const root = buildDialog([
            {original: 'episode.mkv', dir: '/d'},
            {original: 'english.srt', dir: '/d'},
            {original: 'spanish.srt', dir: '/d'},
        ]);
        initBulkRenameDialog(root);
        switchMode(root, 'name_list');
        root.querySelector('#br-file-filter').value = '.srt';
        root.querySelector('#br-name-list').value = 'first\nsecond';
        refreshPreview(root);

        const rows = root.querySelectorAll('.br-row');
        expect(rows[0].hidden).toBe(true);
        expect(rows[1].querySelector('.br-new-name').textContent).toBe('first.srt');
        expect(rows[2].querySelector('.br-new-name').textContent).toBe('second.srt');
        expect(root.querySelector('#br-list-warning').hidden).toBe(true);
        const form = new FormData(root.querySelector('form'));
        expect(form.getAll('ordered_file_ids[]')).toEqual(['2', '3']);
        expect(form.getAll('file_ids[]')).toEqual(['2', '3']);
    });

    it('leaves duplicate names blocked while numbering is off', () => {
        const root = buildDialog([
            {original: 'alpha.mkv', dir: '/d'},
            {original: 'beta.mkv', dir: '/d'},
        ]);
        switchMode(root, 'name_list');
        root.querySelector('#br-name-list').value = 'shared.mkv\nshared.mkv';
        refreshPreview(root);

        expect(new FormData(root.querySelector('form')).has('number_conflicts')).toBe(false);
        expect(root.querySelector('#br-apply').disabled).toBe(true);
        expect(root.querySelector('#br-status').textContent).toContain('name collision');
    });

    it('preserves subtitle tags in rules and allows opting out', () => {
        const root = buildDialog([{original: 'old.pt-BR.forced.srt', dir: '/d'}], {'br-suffix': '.1'});
        initBulkRenameDialog(root);
        refreshPreview(root);
        expect(root.querySelector('.br-new-name').textContent).toBe('old.1.pt-BR.forced.srt');
        root.querySelector('#br-preserve-subtitle-tags').checked = false;
        refreshPreview(root);
        expect(root.querySelector('.br-new-name').textContent).toBe('old.pt-BR.forced.1.srt');
    });

    it('preserves original tags and numbers list conflicts before them', () => {
        const root = buildDialog([
            {original: 'first.en.forced.srt', dir: '/d'},
            {original: 'second.en.forced.srt', dir: '/d'},
        ]);
        initBulkRenameDialog(root);
        switchMode(root, 'name_list');
        root.querySelector('#br-name-list').value = 'shared.srt\nshared.srt';
        root.querySelector('#br-number-conflicts').checked = true;
        refreshPreview(root);
        expect([...root.querySelectorAll('.br-new-name')].map(el => el.textContent)).toEqual(['shared.en.forced.srt', 'shared.1.en.forced.srt']);
        expect(root.querySelector('#br-apply').disabled).toBe(false);
    });

    it('numbers repeated pasted names before their extension', () => {
        const root = buildDialog([
            {original: 'alpha.mkv', dir: '/d'},
            {original: 'shared.mkv', dir: '/d'},
            {original: 'shared.1.mkv', dir: '/d'},
            {original: 'beta.mkv', dir: '/d'},
        ]);
        switchMode(root, 'name_list');
        root.querySelectorAll('.br-row-check')[1].checked = false;
        root.querySelectorAll('.br-row-check')[2].checked = false;
        root.querySelector('#br-name-list').value = 'shared.mp4\n\n\nshared.mp4';
        root.querySelector('#br-keep-original-extension').checked = false;
        root.querySelector('#br-number-conflicts').checked = true;
        refreshPreview(root);

        const names = [...root.querySelectorAll('.br-new-name')].map((el) => el.textContent);
        expect(names).toEqual(['shared.mp4', 'shared.mkv', 'shared.1.mkv', 'shared.1.mp4']);
        expect(new FormData(root.querySelector('form')).get('number_conflicts')).toBe('1');
        expect(root.querySelector('#br-apply').disabled).toBe(false);
    });

    it.each([
        ['a pair', ['E01.mkv', 'E02.mkv'], ['E02.mkv', 'E01.mkv']],
        ['a ring of three', ['E01.mkv', 'E02.mkv', 'E03.mkv'], ['E02.mkv', 'E03.mkv', 'E01.mkv']],
        ['files that follow each other', ['E01.mkv', 'E02.mkv'], ['E02.mkv', 'E03.mkv']],
    ])('gives %s the typed names with no number and no mark', (_, originals, typed) => {
        const root = buildDialog(originals.map((original) => ({original, dir: '/d'})));
        switchMode(root, 'name_list');
        root.querySelector('#br-name-list').value = typed.join('\n');
        for (const numbers of [false, true]) {
            root.querySelector('#br-number-conflicts').checked = numbers;
            refreshPreview(root);

            expect([...root.querySelectorAll('.br-new-name')].map((el) => el.textContent)).toEqual(typed);
            expect(root.querySelectorAll('.br-row--conflict')).toHaveLength(0);
            expect(root.querySelector('#br-apply').disabled).toBe(false);
            expect(root.querySelector('#br-status').textContent).toBe(originals.length + ' of ' + originals.length + ' selected will be renamed.');
        }
    });

    it('marks a real collision beside files that trade names and keeps Rename off', () => {
        const root = buildDialog(['E01.mkv', 'E02.mkv', 'E03.mkv', 'E04.mkv'].map((original) => ({original, dir: '/d'})));
        switchMode(root, 'name_list');
        root.querySelector('#br-name-list').value = 'E02.mkv\nE01.mkv\nE05.mkv\nE05.mkv';
        refreshPreview(root);

        expect([...root.querySelectorAll('.br-row')].map((row) => row.classList.contains('br-row--conflict'))).toEqual([false, false, true, true]);
        expect(root.querySelector('#br-status').textContent).toBe('1 name collision. Nothing is renamed.');
        expect(root.querySelector('#br-apply').disabled).toBe(true);
    });

    it('marks a file whose new name belongs to a file that is not selected', () => {
        const root = buildDialog(['E01.mkv', 'E02.mkv'].map((original) => ({original, dir: '/d'})));
        switchMode(root, 'name_list');
        root.querySelector('#br-name-list').value = 'E02.mkv\nE01.mkv';
        root.querySelectorAll('.br-row-check')[1].checked = false;
        refreshPreview(root);

        expect([...root.querySelectorAll('.br-row')].map((row) => row.classList.contains('br-row--conflict'))).toEqual([true, false]);
        expect(root.querySelector('#br-apply').disabled).toBe(true);
    });

    it('skips occupied numbers before the original extension', () => {
        const root = buildDialog([
            {original: 'alpha.mkv', dir: '/d'},
            {original: 'shared.mkv', dir: '/d'},
            {original: 'shared.1.mkv', dir: '/d'},
            {original: 'beta.mkv', dir: '/d'},
        ]);
        switchMode(root, 'name_list');
        root.querySelectorAll('.br-row-check')[1].checked = false;
        root.querySelectorAll('.br-row-check')[2].checked = false;
        root.querySelector('#br-name-list').value = 'shared\n\n\nshared';
        root.querySelector('#br-number-conflicts').checked = true;
        refreshPreview(root);

        const names = [...root.querySelectorAll('.br-new-name')].map((el) => el.textContent);
        expect(names).toEqual(['shared.2.mkv', 'shared.mkv', 'shared.1.mkv', 'shared.3.mkv']);
        expect(root.querySelector('#br-apply').disabled).toBe(false);
    });

    it('aligns lines with displayed rows and keeps excluded rows in position', () => {
        const root = buildDialog([
            {original: 'alpha.mkv', dir: '/d'},
            {original: 'beta.mkv', dir: '/d'},
        ], {'br-prefix': 'ignored-'});
        initBulkRenameDialog(root);
        switchMode(root, 'name_list');
        root.querySelectorAll('.br-row-check')[0].checked = false;
        root.querySelector('#br-name-list').value = 'first.mkv\r\nsecond.mp4\r\n';

        refreshPreview(root);

        const rows = root.querySelectorAll('.br-row');
        expect(rows[0].querySelector('.br-new-name').textContent).toBe('alpha.mkv');
        expect(rows[1].querySelector('.br-new-name').textContent).toBe('second.mkv');
        expect(new FormData(root.querySelector('form')).get('keep_original_extension')).toBe('1');
        expect(root.querySelector('#br-list-warning').hidden).toBe(true);
        expect(root.querySelector('#br-apply').disabled).toBe(false);
        expect(root.querySelector('.br-preset-bar').hidden).toBe(true);
        expect(root.querySelector('#br-current-name').hidden).toBe(true);
        expect(new FormData(root.querySelector('form')).getAll('ordered_file_ids[]')).toEqual(['1', '2']);
        expect(new FormData(root.querySelector('form')).getAll('file_ids[]')).toEqual(['2']);
    });

    it('warns about missing or extra lines while allowing valid renames', () => {
        const root = buildDialog([
            {original: 'alpha.mkv', dir: '/d'},
            {original: 'beta.mkv', dir: '/d'},
        ]);
        switchMode(root, 'name_list');
        const input = root.querySelector('#br-name-list');
        input.value = 'new-alpha.mkv\n';
        refreshPreview(root);

        expect(root.querySelector('#br-list-warning').textContent).toContain('1) does not match the number of visible files (2');
        expect(root.querySelector('#br-list-warning').hidden).toBe(false);
        expect(root.querySelectorAll('.br-row')[1].querySelector('.br-new-name').textContent).toBe('beta.mkv');
        expect(root.querySelector('#br-apply').disabled).toBe(false);

        input.value = 'new-alpha.mkv\nnew-beta.mkv\nunused.mkv';
        refreshPreview(root);
        expect(root.querySelector('#br-list-warning').textContent).toContain('3) does not match the number of visible files (2');
        expect(root.querySelector('#br-apply').disabled).toBe(false);
    });

    it('rejects a path in a selected line', () => {
        const root = buildDialog([{original: 'alpha.mkv', dir: '/d'}]);
        switchMode(root, 'name_list');
        root.querySelector('#br-name-list').value = 'folder/alpha.mkv';
        refreshPreview(root);

        expect(root.querySelector('#br-status').textContent).toContain('Line 1');
        expect(root.querySelector('#br-apply').disabled).toBe(true);
    });

    it('uses pasted extensions when original extensions are not kept', () => {
        const root = buildDialog([{original: 'old.mkv', dir: '/d'}]);
        switchMode(root, 'name_list');
        root.querySelector('#br-keep-original-extension').checked = false;
        root.querySelector('#br-name-list').value = 'new.mp4';
        refreshPreview(root);

        expect(root.querySelector('.br-new-name').textContent).toBe('new.mp4');
        expect(new FormData(root.querySelector('form')).has('keep_original_extension')).toBe(false);
    });

    it('adds the original extension when a pasted name has none', () => {
        const root = buildDialog([{original: 'old.mkv', dir: '/d'}]);
        switchMode(root, 'name_list');
        root.querySelector('#br-name-list').value = 'new';
        refreshPreview(root);

        expect(root.querySelector('.br-new-name').textContent).toBe('new.mkv');
    });

    it.each(JSON.parse(readFileSync('tests/Fixtures/typed-file-names.json', 'utf8')))('keeps the original extension for %s', (_what, typed, original, name) => {
        const root = buildDialog([{original, dir: '/d'}]);
        initBulkRenameDialog(root);
        switchMode(root, 'name_list');
        root.querySelector('#br-name-list').value = typed;
        refreshPreview(root);

        expect(root.querySelector('.br-new-name').textContent).toBe(name);
    });

    it('restores rule presets when switching back', () => {
        const root = buildDialog([{original: 'alpha.mkv', dir: '/d'}]);
        switchMode(root, 'name_list');
        switchMode(root, 'current_name');

        expect(root.querySelector('.br-preset-bar').hidden).toBe(false);
        expect(root.querySelector('#br-name-list-panel').hidden).toBe(true);
        expect(root.querySelector('#br-current-name').hidden).toBe(false);
    });
});

describe('direct edits', () => {
    const blackClover = {
        items: [
            {anchor: 'start', offset: 0, remove: 15, insert: ''},
            {anchor: 'end', offset: 0, remove: 9, insert: ''},
        ],
        includeExtension: false,
    };
    const rows = [
        {original: 'Black Clover - 001-002 - Patreon reaction.mkv', dir: '/d'},
        {original: 'Black Clover - 003 - Patreon reaction.mkv', dir: '/d'},
    ];
    const newNames = (root) => [...root.querySelectorAll('.br-new-name')].map((el) => el.textContent);

    it('posts the edits in their own field and keeps them out of the rules', () => {
        const root = buildDialog(rows);
        writeEditList(root, blackClover);

        const posted = new FormData(root.querySelector('form')).get('edits');
        expect(JSON.parse(String(posted))).toEqual({items: blackClover.items, include_extension: false});
        expect(readEditList(root)).toEqual(blackClover);
        expect(Object.keys(readRules(root))).not.toContain('edits');
    });

    it('replays edits on current names of checked rows only', () => {
        const root = buildDialog(rows, {'br-prefix': 'x'});
        root.querySelectorAll('.br-row-check')[1].checked = false;
        switchMode(root, 'edit');
        writeEditList(root, {...blackClover, items: [{anchor: 'start', offset: 0, remove: 15, insert: ''}]});

        expect(newNames(root)[0]).toBe('001-002 - Patreon reaction.mkv');
        expect(root.querySelector('#br-apply').textContent).toBe('Rename 1');
    });

    it('ignores edits on List names', () => {
        const root = buildDialog(rows);
        switchMode(root, 'name_list');
        root.querySelector('#br-name-list').value = rows.map((row) => row.original).join('\n');
        writeEditList(root, blackClover);

        expect(newNames(root)).toEqual(rows.map(row => row.original));
        expect(root.querySelector('#br-apply').disabled).toBe(true);
    });

    it('skips a file whose edits empty its name, and keeps the row checked and editable', () => {
        const root = buildDialog([{original: 'abc.mkv', dir: '/d'}], {'br-prefix': 'x'});
        switchMode(root, 'edit');
        writeEditList(root, {items: [{anchor: 'start', offset: 0, remove: 3, insert: ''}], includeExtension: false});

        const row = root.querySelector('.br-row');
        expect(row.classList.contains('br-row--blocked')).toBe(true);
        expect(row.classList.contains('br-row--unchanged')).toBe(false);
        expect(row.classList.contains('br-row--editable')).toBe(true);
        expect(row.querySelector('.br-new-name').textContent).toBe('Skipped: the edits would leave the file with no name');
        expect(row.querySelector('.br-row-check').checked).toBe(true);
        expect(root.querySelector('#br-status').textContent).toBe('1 skipped. No selected files will change.');
        expect(root.querySelector('#br-apply').disabled).toBe(true);
    });

    const noName = 'Skipped: the rename would leave the file with no name';
    const dropFilm = {items: [{anchor: 'start', offset: 0, remove: 4, insert: ''}], includeExtension: false};

    /** @param {HTMLElement} root @param {HTMLElement} row */
    const expectSkippedForNoName = (root, row) => {
        expect(row.classList.contains('br-row--blocked')).toBe(true);
        expect(row.classList.contains('br-row--changed')).toBe(false);
        expect(row.querySelector('.br-new-name').textContent).toBe(noName);
        expect(row.querySelector('.br-row-check').checked).toBe(true);
        expect(root.querySelector('#br-status').textContent).toBe('1 skipped. No selected files will change.');
        expect(root.querySelector('#br-apply').disabled).toBe(true);
    };

    it('skips a file the rules leave starting with a dot, as the worker does', () => {
        const root = buildDialog([{original: 'Film.Name.mkv', dir: '/d'}], {'br-find': 'Film'});
        refreshPreview(root);

        expectSkippedForNoName(root, root.querySelector('.br-row'));
    });

    it('skips a file the edits leave starting with a dot, and keeps the row editable', () => {
        const root = buildDialog([{original: 'Film.Name.mkv', dir: '/d'}]);
        switchMode(root, 'edit');
        writeEditList(root, dropFilm);

        const row = root.querySelector('.br-row');
        expectSkippedForNoName(root, row);
        expect(row.classList.contains('br-row--editable')).toBe(true);
    });

    it('skips a list line that starts with a dot', () => {
        const root = buildDialog([{original: 'Film.Name.mkv', dir: '/d'}]);
        switchMode(root, 'name_list');
        root.querySelector('#br-name-list').value = '.Name.mkv';
        refreshPreview(root);

        expectSkippedForNoName(root, root.querySelector('.br-row'));
    });

    it('ignores direct edits on a template name', () => {
        const root = buildDialog([{original: 'Film.Name.mkv', dir: '/d'}], {}, {
            contexts: {'1': {values: {seriestitle: 'Film'}}},
        });
        initBulkRenameDialog(root);
        switchMode(root, 'template');
        const editor = root.querySelector('#br-tpl-editor .template-input-editor');
        const paste = new Event('paste', {bubbles: true, cancelable: true});
        paste.clipboardData = {getData: () => '{Series Title}.Name'};
        editor.dispatchEvent(paste);
        writeEditList(root, dropFilm);

        expect(newNames(root)).toEqual(['Film.Name.mkv']);
        expect(root.querySelector('.br-row').classList.contains('br-row--editable')).toBe(false);
    });

    it('renames a dotfile to a name that starts with a dot', () => {
        const root = buildDialog([{original: '.Film.Name.mkv', dir: '/d'}], {'br-find': 'Film.'});
        refreshPreview(root);

        expect(newNames(root)).toEqual(['.Name.mkv']);
        expect(root.querySelector('#br-apply').textContent).toBe('Rename 1');
    });

    it('reads an unreadable field as no edits', () => {
        const root = buildDialog(rows);
        root.querySelector('#br-edits').value = '{';

        expect(readEditList(root)).toEqual({items: [], includeExtension: false});
    });
});

describe('tabs + dirty-dots', () => {
    it('switchTab activates the panel and sets aria-selected', () => {
        const root = buildDialog([]);
        switchTab(root, 'cleanup');
        const cleanupTab = root.querySelector('.br-families .tabs__tab[data-tab="cleanup"]');
        const replaceTab = root.querySelector('.br-families .tabs__tab[data-tab="replace"]');
        expect(cleanupTab.classList.contains('is-active')).toBe(true);
        expect(cleanupTab.getAttribute('aria-selected')).toBe('true');
        expect(replaceTab.getAttribute('aria-selected')).toBe('false');
        expect(root.querySelector('.br-tabpanel[data-panel="cleanup"]').hidden).toBe(false);
        expect(root.querySelector('.br-tabpanel[data-panel="replace"]').hidden).toBe(true);
    });

    it('clicking a tab through init switches panels', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);
        root.querySelector('.br-families .tabs__tab[data-tab="number"]').click();
        expect(root.querySelector('.br-tabpanel[data-panel="number"]').hidden).toBe(false);
    });

    it('lights the dirty-dot only on tabs whose family is active', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {'br-find': 'x'});
        setComboValue('br-case-transform', 'upper');
        refreshPreview(root);
        const dot = (tab) => root.querySelector(`.br-families .tabs__tab[data-tab="${tab}"] .tabs__dot`);
        expect(dot('replace').hidden).toBe(false); // find set
        expect(dot('case').hidden).toBe(false);    // case transform set
        expect(dot('add').hidden).toBe(true);       // nothing in add
        expect(dot('cleanup').hidden).toBe(true);
        expect(dot('characters').hidden).toBe(true);
    });

    it('lights the Characters dirty-dot for either character operation', () => {
        const root = buildDialog([{original: 'naïve.mkv', dir: '/d'}]);
        root.querySelector('#br-normalize-diacritics').checked = true;
        refreshPreview(root);
        expect(root.querySelector('.br-families .tabs__tab[data-tab="characters"] .tabs__dot').hidden).toBe(false);
        expect(root.querySelector('.br-new-name').textContent).toBe('naive.mkv');
    });

    it('disables the extension-replace input unless the transform is replace', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}]);
        refreshPreview(root);
        expect(root.querySelector('#br-ext-replace').disabled).toBe(true);
        setComboValue('br-ext-transform', 'replace');
        refreshPreview(root);
        expect(root.querySelector('#br-ext-replace').disabled).toBe(false);
    });
});

describe('presets', () => {
    const userPreset = {
        id: '7',
        name: 'Dots to spaces',
        is_system: false,
        mode: 'current_name',
        rules: {find: '.', replace_with: ' ', cleanup_problematic_chars: true, cleanup_problematic_replacement: '_'},
    };
    const systemPreset = {id: '1', name: 'Scene cleanup', is_system: true, mode: 'current_name', rules: {find: '.', replace_with: ' '}};
    const regexPreset = {id: '8', name: 'Last number', is_system: false, mode: 'current_name', rules: {find: '\\d+', replace_with: '#', match_mode: 'regex', occurrence: 'last'}};

    it('loads the match choice and occurrences, and resets them when a preset omits them', () => {
        const root = buildDialog([{original: 'a1b2.mkv', dir: '/d'}], {}, {presets: [regexPreset, userPreset]});
        initBulkRenameDialog(root);

        setComboValue('br-preset-select', '8');
        expect(root.querySelector('#br-match-regex').checked).toBe(true);
        expect(root.querySelector('#br-match-literal').checked).toBe(false);
        expect(getCombobox('br-occurrence').getValue()).toBe('last');
        expect(root.querySelector('.br-new-name').textContent).toBe('a1b#.mkv');

        setComboValue('br-preset-select', '7');
        expect(root.querySelector('#br-match-literal').checked).toBe(true);
        expect(getCombobox('br-occurrence').getValue()).toBe('all');
    });

    it('loads a preset into the controls and resets omitted fields', () => {
        const root = buildDialog([{original: 'a.b.mkv', dir: '/d'}], {'br-suffix': 'LEFTOVER'}, {presets: [userPreset]});
        initBulkRenameDialog(root);

        setComboValue('br-preset-select', '7');

        expect(root.querySelector('#br-find').value).toBe('.');
        expect(root.querySelector('#br-replace').value).toBe(' ');
        expect(root.querySelector('#br-cleanup-problematic').checked).toBe(true);
        expect(root.querySelector('#br-cleanup-replacement').value).toBe('_');
        expect(root.querySelector('#br-suffix').value).toBe('');           // omitted → reset to neutral
        expect(root.querySelector('#br-num-pad').value).toBe('2');         // neutral default
        expect(root.querySelector('#br-preset-save').disabled).toBe(false); // user preset → editable
        expect(root.querySelector('#br-preset-delete').disabled).toBe(false);
        expect(root.querySelector('#br-preset-dirty').hidden).toBe(true);   // freshly loaded → not dirty
    });

    it('keeps Save/Delete disabled for a system preset', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {presets: [systemPreset]});
        initBulkRenameDialog(root);
        setComboValue('br-preset-select', '1');
        expect(root.querySelector('#br-preset-save').disabled).toBe(true);
        expect(root.querySelector('#br-preset-delete').disabled).toBe(true);
    });

    it('shows the dirty marker after editing a loaded preset', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {presets: [userPreset]});
        initBulkRenameDialog(root);
        setComboValue('br-preset-select', '7');
        expect(root.querySelector('#br-preset-dirty').hidden).toBe(true);

        const find = root.querySelector('#br-find');
        find.value = 'changed';
        find.dispatchEvent(new Event('input', {bubbles: true}));
        expect(root.querySelector('#br-preset-dirty').hidden).toBe(false);
    });

    it('resets controls to neutral when "No Preset" is selected', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {presets: [userPreset]});
        initBulkRenameDialog(root);
        setComboValue('br-preset-select', '7');
        expect(root.querySelector('#br-find').value).toBe('.');

        setComboValue('br-preset-select', '');
        expect(root.querySelector('#br-find').value).toBe('');
        expect(root.querySelector('#br-cleanup-problematic').checked).toBe(false);
        expect(root.querySelector('#br-cleanup-replacement').value).toBe('-');
        expect(root.querySelector('#br-preset-save').disabled).toBe(true);
    });

    it('saves the loaded preset and rebuilds the select from the response', async () => {
        const updated = {id: '7', name: 'Dots to spaces', is_system: false, mode: 'current_name', rules: {find: '..'}};
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {presets: [updated], saved_preset_id: '7'}}),
        }));
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {presets: [userPreset]});
        initBulkRenameDialog(root);
        setComboValue('br-preset-select', '7');

        root.querySelector('#br-preset-save').click();
        root.querySelector('#br-preset-saveas-confirm').click();
        await flush();

        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(global.fetch.mock.calls[0][0]).toBe('/ui/media/rename-presets/save');
        expect(global.fetch.mock.calls[0][1].body.toString()).toContain('preset_id=7');
        expect(global.fetch.mock.calls[0][1].body.toString()).toContain('rules_json=');
        expect(root.querySelector('#br-preset-dirty').hidden).toBe(true);
        expect(root.querySelector('#br-preset-saveas-row').hidden).toBe(true);
    });

    /** Save asks for the name and the description with the rules, so it can change either. */
    it("saves the loaded preset's name and description with its rules", async () => {
        const described = {...userPreset, description: 'Turns dots into spaces.'};
        const updated = {...described, name: 'Dots to Spaces', description: 'Also trims.'};
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {presets: [updated], saved_preset_id: '7'}}),
        }));
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {presets: [described]});
        initBulkRenameDialog(root);
        setComboValue('br-preset-select', '7');

        root.querySelector('#br-preset-save').click();
        expect(global.fetch).not.toHaveBeenCalled();
        expect(root.querySelector('#br-preset-saveas-row').hidden).toBe(false);
        expect(root.querySelector('#br-preset-name').value).toBe('Dots to spaces');
        expect(root.querySelector('#br-preset-description').value).toBe('Turns dots into spaces.');
        expect(root.querySelector('#br-preset-save').getAttribute('aria-expanded')).toBe('true');
        root.querySelector('#br-preset-name').value = 'Dots to Spaces';
        root.querySelector('#br-preset-description').value = ' Also trims. ';
        root.querySelector('#br-preset-description').dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
        await flush();

        const sent = new URLSearchParams(global.fetch.mock.calls[0][1].body.toString());
        expect([sent.get('preset_id'), sent.get('name'), sent.get('description')]).toEqual(['7', 'Dots to Spaces', 'Also trims.']);
        const presetCombo = getCombobox('br-preset-select');
        expect(presetCombo.getValue()).toBe('7');
        expect(presetCombo.getOptions().find((option) => option.value === '7')?.description).toBe('Also trims.');
    });

    it('opens Save As with an empty name after Save, so it saves a new preset', async () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {presets: [userPreset]});
        initBulkRenameDialog(root);
        setComboValue('br-preset-select', '7');
        root.querySelector('#br-preset-save').click();
        root.querySelector('#br-preset-saveas-cancel').click();

        root.querySelector('#br-preset-saveas').click();
        root.querySelector('#br-preset-name').value = 'Copy';
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {presets: [userPreset], saved_preset_id: '10'}}),
        }));
        root.querySelector('#br-preset-saveas-confirm').click();
        await flush();

        expect(new URLSearchParams(global.fetch.mock.calls[0][1].body.toString()).has('preset_id')).toBe(false);
    });

    it('saves as a new preset without a preset_id and selects the new id', async () => {
        const created = {id: '9', name: 'My preset', is_system: false, mode: 'current_name', rules: {find: 'a'}};
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {presets: [created], saved_preset_id: '9'}}),
        }));
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {'br-find': 'a'});
        initBulkRenameDialog(root);

        root.querySelector('#br-preset-saveas').click();
        expect(root.querySelector('#br-preset-saveas-row').hidden).toBe(false);
        root.querySelector('#br-preset-name').value = 'My preset';
        root.querySelector('#br-preset-saveas-confirm').click();
        await flush();

        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(global.fetch.mock.calls[0][1].body.toString()).not.toContain('preset_id=');
        expect(global.fetch.mock.calls[0][1].body.toString()).toContain('name=My+preset');
        const presetCombo = getCombobox('br-preset-select');
        expect(presetCombo.getValue()).toBe('9');
        expect(presetCombo.getOptions().some((option) => option.value === '9')).toBe(true);
        expect(root.querySelector('#br-preset-saveas-row').hidden).toBe(true);
    });

    it("saves a new preset with its description, which starts as the loaded preset's and shows under its name", async () => {
        const described = {...userPreset, description: 'Turns dots into spaces.'};
        const created = {id: '9', name: 'Mine', is_system: false, mode: 'current_name', rules: {}, description: 'Also trims.'};
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {presets: [described, created], saved_preset_id: '9'}}),
        }));
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {presets: [described]});
        initBulkRenameDialog(root);
        setComboValue('br-preset-select', '7');

        root.querySelector('#br-preset-saveas').click();
        expect(root.querySelector('#br-preset-description').value).toBe('Turns dots into spaces.');
        root.querySelector('#br-preset-name').value = 'Mine';
        root.querySelector('#br-preset-description').value = ' Also trims. ';
        root.querySelector('#br-preset-saveas-confirm').click();
        await flush();

        expect(new URLSearchParams(global.fetch.mock.calls[0][1].body.toString()).get('description')).toBe('Also trims.');
        expect(getCombobox('br-preset-select').getOptions().find((option) => option.value === '9')?.description).toBe('Also trims.');
    });

    it('asks before it deletes the loaded preset and clears the selection', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {presets: [], saved_preset_id: ''}}),
        }));
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {presets: [userPreset]});
        initBulkRenameDialog(root);
        setComboValue('br-preset-select', '7');

        root.querySelector('#br-preset-delete').click();
        await flush();
        expect(global.fetch).not.toHaveBeenCalled();
        expect(confirmDialog.mock.calls[0][0].message).toContain(userPreset.name);

        confirmDialog.mockResolvedValueOnce(true);
        root.querySelector('#br-preset-delete').click();
        await flush();

        expect(global.fetch.mock.calls[0][0]).toBe('/ui/media/rename-presets/delete');
        expect(global.fetch.mock.calls[0][1].body.toString()).toContain('preset_id=7');
        const presetCombo = getCombobox('br-preset-select');
        expect(presetCombo.getValue()).toBe('');
        expect(presetCombo.getOptions().map((option) => option.value)).toEqual(['']);
    });
});

describe('presets exclude direct edits', () => {
    it('loading presets keeps the Edit mode list and does not change dirty tracking', () => {
        const preset = {id: '7', name: 'Prefix', is_system: false, mode: 'current_name', rules: {prefix: 'X '}};
        const root = buildDialog([{original: 'Show.mkv', dir: '/d'}], {}, {presets: [preset]});
        initBulkRenameDialog(root);
        const list = {items: [{anchor: 'start', offset: 0, remove: 0, insert: 'New '}], includeExtension: false};
        writeEditList(root, list);
        setComboValue('br-preset-select', '7');
        expect(readEditList(root)).toEqual(list);
        writeEditList(root, {...list, items: []});
        expect(root.querySelector('#br-preset-dirty').hidden).toBe(true);
        setComboValue('br-preset-select', '');
        expect(readEditList(root).items).toEqual([]);
    });

    it('saves no edits_json field', async () => {
        const preset = {id: '7', name: 'Rules', mode: 'current_name', rules: {}};
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {presets: [preset], saved_preset_id: '7'}}),
        }));
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {presets: [preset]});
        initBulkRenameDialog(root);
        setComboValue('br-preset-select', '7');
        writeEditList(root, {items: [{anchor: 'start', offset: 0, remove: 0, insert: 'X'}], includeExtension: false});
        root.querySelector('#br-preset-save').click();
        root.querySelector('#br-preset-saveas-confirm').click();
        await flush();
        expect(new URLSearchParams(global.fetch.mock.calls[0][1].body).has('edits_json')).toBe(false);
    });
});

describe('invalid find feedback', () => {
    it('shows a status error, disables Apply, and flags the find input', () => {
        const root = buildDialog(
            [{original: 'a.b.mkv', dir: '/d'}],
            {'br-find': '[S0', 'br-suffix': '-x'} // suffix would otherwise keep Apply live
        );
        root.querySelector('#br-match-regex').checked = true;
        refreshPreview(root);

        const status = root.querySelector('#br-status');
        expect(status.textContent).toContain('Invalid regular expression');
        expect(status.classList.contains('is-error')).toBe(true);
        expect(root.querySelector('#br-apply').disabled).toBe(true);
        expect(root.querySelector('#br-find').classList.contains('is-invalid')).toBe(true);
    });

    it('clears the error state once the pattern compiles again', () => {
        const root = buildDialog([{original: 'a.b.mkv', dir: '/d'}], {'br-find': '[S0', 'br-replace': 'x'});
        root.querySelector('#br-match-regex').checked = true;
        refreshPreview(root);
        expect(root.querySelector('#br-apply').disabled).toBe(true);

        root.querySelector('#br-find').value = '[ab]';
        refreshPreview(root);
        expect(root.querySelector('#br-find').classList.contains('is-invalid')).toBe(false);
        expect(root.querySelector('#br-status').classList.contains('is-error')).toBe(false);
        expect(root.querySelector('#br-apply').disabled).toBe(false);
        expect(root.querySelector('.br-new-name').textContent).toBe('x.x.mkv');
    });

    it('ignores an uncompilable pattern while regex mode is off', () => {
        const root = buildDialog([{original: 'a[S0b.mkv', dir: '/d'}], {'br-find': '[S0', 'br-replace': 'x'});
        refreshPreview(root);
        expect(root.querySelector('#br-find').classList.contains('is-invalid')).toBe(false);
        expect(root.querySelector('.br-new-name').textContent).toBe('axb.mkv');
    });

    it('names a wildcard With that uses more captures than Find makes', () => {
        const root = buildDialog([{original: 'ab.mkv', dir: '/d'}], {'br-find': 'a*', 'br-replace': '**'});
        root.querySelector('#br-match-wildcard').checked = true;
        refreshPreview(root);

        expect(root.querySelector('#br-status').textContent).toBe('With uses 2 wildcards and Find has 1. Remove the extra ones from With.');
        expect(root.querySelector('#br-apply').disabled).toBe(true);
        expect(root.querySelector('#br-find').classList.contains('is-invalid')).toBe(true);
    });
});

describe('match choice', () => {
    it('previews a wildcard replace of the whole name', () => {
        const root = buildDialog(
            [{original: 'Black Clover - 001-002 - Patreon reaction.mkv', dir: '/d'}],
            {'br-find': 'Black Clover - * - Patreon*', 'br-replace': '*'},
        );
        root.querySelector('#br-match-wildcard').checked = true;
        refreshPreview(root);
        expect(root.querySelector('.br-new-name').textContent).toBe('001-002.mkv');
    });

    it('disables Occurrences and shows the wildcard hint in Wildcard only', () => {
        const root = buildDialog([{original: 'a.b.c.mkv', dir: '/d'}], {'br-find': '.', 'br-replace': ' '});
        initBulkRenameDialog(root);
        const occurrence = root.querySelector('#br-occurrence .combobox');
        const hint = root.querySelector('#br-wildcard-hint');
        expect(occurrence.classList.contains('combobox--disabled')).toBe(false);
        expect(hint.hidden).toBe(true);

        const wildcard = root.querySelector('#br-match-wildcard');
        wildcard.checked = true;
        wildcard.dispatchEvent(new Event('change', {bubbles: true}));
        expect(occurrence.classList.contains('combobox--disabled')).toBe(true);
        expect(hint.hidden).toBe(false);
        expect(root.querySelector('#br-occurrence-input').getAttribute('aria-describedby')).toBe('br-wildcard-hint');
        expect(root.querySelector('#br-find').getAttribute('aria-describedby')).toBe('br-wildcard-hint');

        const literal = root.querySelector('#br-match-literal');
        literal.checked = true;
        literal.dispatchEvent(new Event('change', {bubbles: true}));
        setComboValue('br-occurrence', 'last');
        expect(occurrence.classList.contains('combobox--disabled')).toBe(false);
        expect(hint.hidden).toBe(true);
        expect(root.querySelector('#br-find').hasAttribute('aria-describedby')).toBe(false);
        expect(root.querySelector('.br-new-name').textContent).toBe('a.b c.mkv');
    });
});

describe('conditional controls', () => {
    it('changes a neutral remove count to one when the user adjusts the position', () => {
        const root = buildDialog([{original: 'abcd.mkv', dir: '/d'}], {
            'br-remove-position': '0',
            'br-remove-count': '0',
        });
        initBulkRenameDialog(root);

        const position = root.querySelector('#br-remove-position');
        position.value = '2';
        position.dispatchEvent(new Event('input', {bubbles: true}));

        expect(root.querySelector('#br-remove-count').value).toBe('1');
        expect(root.querySelector('.br-new-name').textContent).toBe('acd.mkv');
        expect(root.querySelector('#br-status').textContent).toBe('1 of 1 selected will be renamed.');
    });

    it('preserves a non-zero remove count when the position changes', () => {
        const root = buildDialog([{original: 'abcdef.mkv', dir: '/d'}], {
            'br-remove-position': '1',
            'br-remove-count': '3',
        });
        initBulkRenameDialog(root);

        const position = root.querySelector('#br-remove-position');
        position.value = '2';
        position.dispatchEvent(new Event('input', {bubbles: true}));

        expect(root.querySelector('#br-remove-count').value).toBe('3');
        expect(root.querySelector('.br-new-name').textContent).toBe('aef.mkv');
    });

    it('hides the number-position input and its Count from unless placement is "at pos"', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}]);
        const hidden = () => ['#br-num-pos', '#br-num-pos-from', '#br-num-pos-from-label']
            .map((selector) => root.querySelector(selector).hidden);
        refreshPreview(root);
        expect(hidden()).toEqual([true, true, true]);

        setComboValue('br-num-place', 'pos');
        refreshPreview(root);
        expect(hidden()).toEqual([false, false, false]);

        setComboValue('br-num-place', 'prefix');
        refreshPreview(root);
        expect(hidden()).toEqual([true, true, true]);
    });
});

describe('count from', () => {
    it('counts Remove, Insert and Number at position from the end when End is chosen', () => {
        const root = buildDialog([{original: 'abcdef.mkv', dir: '/d'}], {
            'br-remove-position': '1',
            'br-remove-count': '2',
        });
        initBulkRenameDialog(root);
        expect(root.querySelector('.br-new-name').textContent).toBe('cdef.mkv');

        const removeEnd = root.querySelector('#br-remove-from-end');
        removeEnd.checked = true;
        removeEnd.dispatchEvent(new Event('change', {bubbles: true}));
        expect(root.querySelector('.br-new-name').textContent).toBe('abcd.mkv');

        root.querySelector('#br-remove-position').value = '0';
        root.querySelector('#br-insert').value = '-';
        root.querySelector('#br-insert-pos').value = '2';
        const insertEnd = root.querySelector('#br-insert-from-end');
        insertEnd.checked = true;
        insertEnd.dispatchEvent(new Event('change', {bubbles: true}));
        expect(root.querySelector('.br-new-name').textContent).toBe('abcd-ef.mkv');

        root.querySelector('#br-insert').value = '';
        root.querySelector('#br-number').checked = true;
        root.querySelector('#br-num-pos').value = '1';
        setComboValue('br-num-place', 'pos');
        const numberEnd = root.querySelector('#br-num-pos-from-end');
        numberEnd.checked = true;
        numberEnd.dispatchEvent(new Event('change', {bubbles: true}));
        expect(root.querySelector('.br-new-name').textContent).toBe('abcde1f.mkv');
    });

    it.each([
        ['br-remove-position', 'br-remove-from-end', 'removePosition', 'removeFrom'],
        ['br-insert-pos', 'br-insert-from-end', 'insertPos', 'insertFrom'],
        ['br-num-pos', 'br-num-pos-from-end', 'numberPos', 'numberPosFrom'],
    ])('turns a negative %s into End and the number without its sign', (positionId, endId, positionKey, fromKey) => {
        const root = buildDialog([{original: 'abcdef.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);
        const position = root.querySelector('#' + positionId);
        position.value = '-2';
        position.dispatchEvent(new Event('input', {bubbles: true}));

        expect(position.value).toBe('2');
        expect(root.querySelector('#' + endId).checked).toBe(true);
        expect(readRules(root)).toMatchObject({[positionKey]: 2, [fromKey]: 'end'});
    });

    it('leaves Count from alone for a positive position', () => {
        const root = buildDialog([{original: 'abcdef.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);
        const position = root.querySelector('#br-insert-pos');
        position.value = '3';
        position.dispatchEvent(new Event('input', {bubbles: true}));

        expect(position.value).toBe('3');
        expect(root.querySelector('#br-insert-from-start').checked).toBe(true);
    });

    it('loads Count from from a preset and resets it to Start when a preset omits it', () => {
        const fromEnd = {id: '9', name: 'Trim tail', is_system: false, mode: 'current_name', rules: {remove_position: 1, remove_count: 4, remove_from: 'end'}};
        const plain = {id: '7', name: 'Dots to spaces', is_system: false, mode: 'current_name', rules: {find: '.', replace_with: ' '}};
        const root = buildDialog([{original: 'abcdef.mkv', dir: '/d'}], {}, {presets: [fromEnd, plain]});
        initBulkRenameDialog(root);

        setComboValue('br-preset-select', '9');
        expect(root.querySelector('#br-remove-from-end').checked).toBe(true);
        expect(root.querySelector('.br-new-name').textContent).toBe('ab.mkv');
        expect(root.querySelector('#br-preset-dirty').hidden).toBe(true);

        setComboValue('br-preset-select', '7');
        expect(root.querySelector('#br-remove-from-start').checked).toBe(true);
    });
});

describe('save-as keyboard handling', () => {
    it('opens a compact panel and closes it on an outside click', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);
        const trigger = root.querySelector('#br-preset-saveas');
        const panel = root.querySelector('#br-preset-saveas-row');
        expect(panel.closest('.br-preset-saveas-anchor')).not.toBeNull();

        trigger.click();
        expect(panel.hidden).toBe(false);
        expect(trigger.getAttribute('aria-expanded')).toBe('true');
        expect(document.activeElement).toBe(root.querySelector('#br-preset-name'));

        root.querySelector('#br-file-filter').click();
        expect(panel.hidden).toBe(true);
        expect(trigger.getAttribute('aria-expanded')).toBe('false');
    });

    it('Enter in the name input saves the preset instead of submitting the form', async () => {
        const created = {id: '9', name: 'Kbd preset', is_system: false, mode: 'current_name', rules: {find: 'a'}};
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200,
            json: () => Promise.resolve({ok: true, data: {presets: [created], saved_preset_id: '9'}}),
        }));
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {'br-find': 'a'});
        initBulkRenameDialog(root);

        root.querySelector('#br-preset-saveas').click();
        const name = root.querySelector('#br-preset-name');
        name.value = 'Kbd preset';
        const enter = new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true});
        name.dispatchEvent(enter);
        await flush();

        expect(enter.defaultPrevented).toBe(true); // the form must not submit
        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(global.fetch.mock.calls[0][1].body.toString()).toContain('name=Kbd+preset');
        expect(root.querySelector('#br-preset-saveas-row').hidden).toBe(true);
    });

    it('Escape closes the save-as row without saving and stays inside the dialog', () => {
        global.fetch = vi.fn();
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);

        root.querySelector('#br-preset-saveas').click();
        const name = root.querySelector('#br-preset-name');
        const esc = new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true});
        const seenAtRoot = vi.fn();
        root.addEventListener('keydown', seenAtRoot);
        name.dispatchEvent(esc);

        expect(root.querySelector('#br-preset-saveas-row').hidden).toBe(true);
        expect(global.fetch).not.toHaveBeenCalled();
        expect(seenAtRoot).not.toHaveBeenCalled(); // stopPropagation keeps the dialog open
    });
});

describe('initBulkRenameDialog()', () => {
    it('paints the initial preview and repaints on input', () => {
        const root = buildDialog([{original: 'old.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);
        expect(root.querySelector('#br-status').textContent).toBe('No selected files will change.');

        const find = root.querySelector('#br-find');
        find.value = 'old';
        root.querySelector('#br-replace').value = 'new';
        find.dispatchEvent(new Event('input', {bubbles: true}));

        expect(root.querySelector('.br-new-name').textContent).toBe('new.mkv');
        expect(root.querySelector('#br-apply').disabled).toBe(false);
    });

    it('guards against double-binding via data-br-bound', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);
        initBulkRenameDialog(root);
        expect(root.querySelector('#bulk-rename-form').dataset.brBound).toBe('1');
    });
});

describe('template mode', () => {
    const trashStandard = '{Series TitleYear} - S{season:00}E{episode:00} - {Episode CleanTitle}';

    it('shows why a file of a title matched only by search keeps its name, and renames the others', () => {
        const held = "The title's TMDB match must be confirmed first. Confirm it in Metadata Matches, in the Edit menu of the title's right-click menu.";
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}, {original: 'b.mkv', dir: '/d'}], {}, {
            contexts: {'1': {scope: 'movie', values: {movietitle: 'Guess'}, held}, '2': {scope: 'movie', values: {movietitle: 'Sure'}}},
        });
        initBulkRenameDialog(root);
        switchMode(root, 'template');
        const editor = root.querySelector('#br-tpl-editor .template-input-editor');
        const paste = new Event('paste', {bubbles: true, cancelable: true});
        paste.clipboardData = {getData: () => '{Movie Title}'};
        editor.dispatchEvent(paste);
        const rows = [...root.querySelectorAll('.br-row')];
        expect(rows[0].classList.contains('br-row--blocked')).toBe(true);
        expect(rows[0].querySelector('.br-new-name').textContent).toContain(held);
        expect(rows[1].querySelector('.br-new-name').textContent).toBe('Sure.mkv');
    });

    it('preserves subtitle tags on template names and updates when unchecked', () => {
        const root = buildDialog([{original: 'old.en.forced.srt', dir: '/d'}], {}, {
            contexts: {'1': {scope: 'movie', values: {movietitle: 'New Movie'}}},
        });
        initBulkRenameDialog(root);
        switchMode(root, 'template');
        const editor = root.querySelector('#br-tpl-editor .template-input-editor');
        const paste = new Event('paste', {bubbles: true, cancelable: true});
        paste.clipboardData = {getData: () => '{Movie Title}'};
        editor.dispatchEvent(paste);
        expect(root.querySelector('.br-new-name').textContent).toBe('New Movie.en.forced.srt');
        root.querySelector('#br-preserve-subtitle-tags').checked = false;
        refreshPreview(root);
        expect(root.querySelector('.br-new-name').textContent).toBe('New Movie.srt');
    });

    it('asks once for a library field the template names and the dialog did not load, and repaints with it', async () => {
        vi.useFakeTimers();
        try {
            global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {values: {
                '1': {'themoviedb_title.title': 'Film One'}, '2': {'themoviedb_title.title': 'Film Two'},
            }}})}));
            const root = buildDialog([{original: 'a.mkv', dir: '/d'}, {original: 'b.mkv', dir: '/d'}], {}, {
                contexts: {'1': {scope: 'movie', values: {movietitle: 'A'}}, '2': {scope: 'movie', values: {movietitle: 'B'}}},
                loadedFields: ['title.title'],
            });
            initBulkRenameDialog(root);
            switchMode(root, 'template');
            const editor = root.querySelector('#br-tpl-editor .template-input-editor');
            const paste = new Event('paste', {bubbles: true, cancelable: true});
            paste.clipboardData = {getData: () => '{Movie Title} {themoviedb_title.title} {title.title}'};
            editor.dispatchEvent(paste);
            await vi.runAllTimersAsync();
            refreshPreview(root);
            await vi.runAllTimersAsync();

            const asked = global.fetch.mock.calls.filter((call) => call[0] === '/partials/ctx-dialog/bulk-rename/field-values');
            expect(asked).toHaveLength(1);
            const body = new URLSearchParams(asked[0][1].body);
            expect(JSON.parse(body.get('file_ids'))).toEqual([1, 2]);
            expect(JSON.parse(body.get('fields'))).toEqual(['themoviedb_title.title']);
            expect([...root.querySelectorAll('.br-new-name')].map((name) => name.textContent)).toEqual(['A Film One.mkv', 'B Film Two.mkv']);
        } finally {
            vi.useRealTimers();
        }
    });

    it('keeps Rules as the default and hides the template panel', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);
        expect(root.querySelector('#br-mode').value).toBe('current_name');
        expect(root.querySelector('#br-template-panel').hidden).toBe(true);
        expect(root.querySelector('#br-current-name').hidden).toBe(false);
    });

    it('switches to Template, pastes a TRaSH string into chips, and copies the same string', () => {
        const root = buildDialog([{original: 'Show.S01E01.mkv', dir: '/d'}], {}, {
            contexts: {
                '1': {scope: 'series', values: {seriestitleyear: 'Show (2020)', season: 1, episode: 1, episodecleantitle: 'Pilot'}},
            },
        });
        initBulkRenameDialog(root);
        switchMode(root, 'template');
        expect(root.querySelector('#br-mode').value).toBe('template');
        expect(root.querySelector('#br-template-panel').hidden).toBe(false);
        expect(root.querySelector('#br-current-name').hidden).toBe(true);

        const editor = root.querySelector('#br-tpl-editor .template-input-editor');
        const paste = new Event('paste', {bubbles: true, cancelable: true});
        paste.clipboardData = {getData: () => trashStandard};
        editor.dispatchEvent(paste);

        expect(root.querySelectorAll('#br-tpl-editor .template-input-chip').length).toBeGreaterThan(2);
        // Copy takes the selection, so select the whole template first.
        const all = document.createRange();
        all.selectNodeContents(editor);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(all);
        editor.dispatchEvent(new Event('mouseup', {bubbles: true}));
        const copy = new Event('copy', {bubbles: true, cancelable: true});
        const stored = {};
        copy.clipboardData = {setData: (type, value) => { stored[type] = value; }};
        editor.dispatchEvent(copy);
        expect(stored['text/plain']).toBe(trashStandard);
        expect(root.querySelector('#br-template').value).toBe(trashStandard);
        expect(root.querySelector('.br-new-name').textContent).toBe('Show (2020) - S01E01 - Pilot.mkv');
    });

    it('unchecks a series file that is missing episode under TRaSH Standard', () => {
        const root = buildDialog(
            [
                {original: 'ready.mkv', dir: '/d'},
                {original: 'special.mkv', dir: '/d'},
            ],
            {},
            {
                contexts: {
                    '1': {scope: 'series', values: {seriestitleyear: 'Show (2020)', season: 1, episode: 2, episodecleantitle: 'Two'}},
                    '2': {scope: 'series', values: {seriestitleyear: 'Show (2020)', season: 1, episodecleantitle: 'Special'}},
                },
                tokenScopes,
            },
        );
        initBulkRenameDialog(root);
        switchMode(root, 'template');
        const editor = root.querySelector('#br-tpl-editor .template-input-editor');
        const paste = new Event('paste', {bubbles: true, cancelable: true});
        paste.clipboardData = {getData: () => trashStandard};
        editor.dispatchEvent(paste);

        const rows = root.querySelectorAll('.br-row');
        expect(rows[0].classList.contains('br-row--changed')).toBe(true);
        expect(rows[1].classList.contains('br-row--blocked')).toBe(true);
        expect(rows[1].querySelector('.br-row-check').checked).toBe(false);
        expect(rows[1].querySelector('.br-new-name').textContent).toBe('Skipped: Episode is missing.');
        expect(root.querySelector('#br-status').textContent).toContain('skipped');
    });

    it('filters the preset list to Template presets only', () => {
        const current = {id: '1', name: 'Scene cleanup', is_system: true, mode: 'current_name', rules: {find: '.'}};
        const trash = {id: '2', name: 'TRaSH Standard', is_system: true, mode: 'template', template: trashStandard, rules: {}};
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {presets: [current, trash]});
        initBulkRenameDialog(root);
        const combo = getCombobox('br-preset-select');
        expect(combo.getOptions().map((option) => option.value)).toEqual(['', '1']);

        switchMode(root, 'template');
        expect(combo.getOptions().map((option) => option.value)).toEqual(['', '2']);
    });

    it('inserts {video.height} from the Library fields category', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {
            fieldGroups: [{
                key: 'video',
                label: 'Video',
                options: [{value: 'height', label: 'height', column_key: 'video.height'}],
            }],
        });
        initBulkRenameDialog(root);
        switchMode(root, 'template');
        const tab = [...root.querySelectorAll('.br-builder-categories .chip')]
            .find((node) => node.dataset.category === 'library_fields');
        tab.click();
        root.querySelector('.br-builder-row').click();
        root.querySelector('.br-builder-insert').click();
        expect(root.querySelector('#br-template').value).toBe('{video.height}');
        expect(root.querySelector('#br-tpl-editor .template-input-chip').textContent).toBe('video.height');
    });

    it('closes the token drawer when another mode is chosen', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {tokenScopes});
        initBulkRenameDialog(root);
        switchMode(root, 'template');
        root.querySelector('.br-builder-categories .chip').click();
        expect(root.querySelector('.br-builder-panel').hidden).toBe(false);
        switchMode(root, 'current_name');
        switchMode(root, 'template');
        expect(root.querySelector('.br-builder-panel').hidden).toBe(true);
    });

    it('opens the builder on the Movie scope for a selection of movies', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {
            contexts: {1: {scope: 'movie', values: {movietitle: 'Arrival'}}},
            tokenScopes: tokenScopes,
        });
        root.querySelector('.br-row').dataset.fileId = '1';
        initBulkRenameDialog(root);
        switchMode(root, 'template');
        const active = root.querySelector('.br-builder-scope-switch .is-active');
        expect(active.dataset.scope).toBe('movie');
        expect([...root.querySelectorAll('.br-builder-categories .chip')].map((node) => node.textContent))
            .toEqual(['Movie']);
    });

    it('opens the builder on the Music scope for a selection of tracks', () => {
        const root = buildDialog([{original: '03 - Hapag.flac', dir: '/d'}], {}, {
            contexts: {1: {scope: 'music', values: {artistname: 'Alamat', track: 3, tracktitle: 'Hapag'}}},
            tokenScopes: tokenScopes,
        });
        root.querySelector('.br-row').dataset.fileId = '1';
        initBulkRenameDialog(root);
        switchMode(root, 'template');
        expect(root.querySelector('.br-builder-scope-switch .is-active').dataset.scope).toBe('music');
        expect([...root.querySelectorAll('.br-builder-categories .chip')].map((node) => node.textContent))
            .toEqual(['Artist']);
    });

    it('opens the builder on the first scope the server lists for a file with no scope', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}], {}, {
            contexts: {1: {scope: null, values: {}}},
            tokenScopes: tokenScopes,
        });
        root.querySelector('.br-row').dataset.fileId = '1';
        initBulkRenameDialog(root);
        switchMode(root, 'template');
        expect(root.querySelector('.br-builder-scope-switch .is-active').dataset.scope).toBe('series');
    });

    it('does not skip a track with no track number, because the Music scope requires none', () => {
        const root = buildDialog([{original: 'b.flac', dir: '/d'}], {}, {
            contexts: {1: {scope: 'music', values: {tracktitle: 'Hapag'}}},
            tokenScopes: tokenScopes,
        });
        root.querySelector('.br-row').dataset.fileId = '1';
        initBulkRenameDialog(root);
        switchMode(root, 'template');
        const editor = root.querySelector('#br-tpl-editor .template-input-editor');
        const paste = new Event('paste', {bubbles: true, cancelable: true});
        paste.clipboardData = {getData: () => '{track:00} - {Track Title}'};
        editor.dispatchEvent(paste);
        expect(root.querySelector('.br-new-name').textContent).toBe('Hapag.flac');
    });
});

describe('dialog submission', () => {
    it.each(['br-find', 'br-replace', 'br-prefix', 'br-insert'])('prevents Enter in %s from submitting', (id) => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);
        const field = root.querySelector('#' + id);
        expect(field).not.toBeNull();
        const event = new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true});
        field.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
    });

    it('leaves List newlines and the Rename button Enter alone', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);
        for (const selector of ['#br-name-list', '#br-apply']) {
            const event = new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true});
            root.querySelector(selector).dispatchEvent(event);
            expect(event.defaultPrevented).toBe(false);
        }
    });

    it('leaves Enter to an IME composition', () => {
        const root = buildDialog([{original: 'a.mkv', dir: '/d'}]);
        initBulkRenameDialog(root);
        const event = new KeyboardEvent('keydown', {key: 'Enter', isComposing: true, bubbles: true, cancelable: true});
        root.querySelector('#br-find').dispatchEvent(event);
        expect(event.defaultPrevented).toBe(false);
    });
});
