/**
 * Tests for track-editor.js. The Edit Tracks modal plan assembly.
 *
 * Mirrors: web/assets/js/app/track-editor.js
 * Verifies collectPlan() builds a TrackEditPlan from the modal DOM: kept tracks in
 * DOM order, dropped tracks excluded, per-track fields read correctly, and
 * unsupported files skipped.
 *
 * A row's title policy and format live on the row as data attributes. The plan
 * carries the title they produced, never the policy itself.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {fixtureRowGrid} from './support/fixture-row-grid.js';
import {stubTrackPreview} from './support/track-preview-stub.js';
import {mountDialog} from './support/edit-tracks-dialog.js';
import {fileById, orderTracks} from 'app/track-editor-model';
import {drawnRow, reorderDrawnRows} from 'app/track-editor-view';

vi.mock('app/media-grid', async (importOriginal) => ({...(await importOriginal()), getMediaGrid: () => fixtureRowGrid()}));

vi.mock('app/confirm', () => ({
    confirmDialog: vi.fn(() => Promise.resolve(true)),
    confirmAsk: vi.fn(),
}));

import {applyManualOverrides, collectPlan, launchPlan, previewEditTracksPresets, renderCompiledPlan, renderPreviewIssues, submitEditTracks} from 'app/track-editor';
import {confirmDialog} from 'app/confirm';
import {dismissCtxDialog} from 'app/context-menus';
import {createComboBox} from 'app/combobox';
import {syncModifiedTracks} from 'app/track-editor-modified';
import {initializeEditTracksBaseline, restoreEditTracksUndo} from 'app/track-editor-history';
import {pickRowFormat, pickRowPolicy} from 'app/track-editor-title-format';
import {openTrackPresetBuilder} from 'app/track-preset-builder';

function warningPayload(fileId, message, code = 'preset_file_skipped') {
    const issue = {code, identity: `${code}:${fileId ?? 'selection'}::`, severity: 'warning', blocking: 'none', media_file_id: fileId, message, track_refs: []};
    return {issues: [issue]};
}

function trackRow({id, uid, type, keep = true, language = 'en', title = '', original = '', policy = 'leave', flags = {}}) {
    const flagInputs = ['default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original']
        .map((f) => `<input type="checkbox" data-field="${f}"${flags[f] ? ' checked' : ''}>`)
        .join('');
    return `
        <div class="et-track" data-track-id="${id}" data-track-uid="${uid}" data-track-type="${type}" data-title-policy="${policy}">
            <input type="checkbox" class="et-select-check" data-select>
            <span class="et-status"><label class="et-keep et-drop"><input type="checkbox" data-field="keep"${keep ? ' checked' : ''}></label></span>
            <input type="text" data-field="language" value="${language}" data-original-language="${language}">
            <input type="text" data-field="title" value="${title}" data-original-title="${original}">
            <button type="button" class="et-title-format" aria-label="Title format"></button>
            ${flagInputs}
        </div>`;
}

function fileHeading() {
    return `<span class="et-file-callouts" hidden></span>
    <span class="et-file-meta">
        <span class="et-file-identity">
            <span class="et-file-icon"></span>
            <span class="et-file-name">movie.mkv</span>
        </span>
    </span>`;
}

function footerChrome() {
    return `
            <div id="edit-tracks-status">
                <i data-et-status-icon hidden></i>
                <span data-et-status-text></span>
                <div id="et-blocker" hidden>
                    <span data-et-blocker-text></span>
                </div>
            </div>
            <span id="et-footer-counts">
                <span id="et-changed-files-count"></span>
                <span id="et-changed-tracks-count"></span>
                <span id="et-warning-count"><span></span></span>
                <span id="et-error-count"><span></span></span>
            </span>
            <button id="edit-tracks-save" disabled>Apply</button>`;
}

/** Opens the dialog on the files of `html`, which app/track-editor-view draws from their data. */
function mountRoot(html) {
    return mountDialog(html);
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('visible safety validation', () => {
    it('clears its blocking message when a required stream is restored', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1">
                ${fileHeading()}
                ${trackRow({id: 0, uid: '1', type: 'video'})}
                ${trackRow({id: 1, uid: '2', type: 'audio'})}
            </div>`);
        document.body.insertAdjacentHTML('beforeend', `
            <div id="edit-tracks-status">
                <i data-et-status-icon hidden></i>
                <span data-et-status-text></span>
                <div id="et-blocker" hidden>
                    <span data-et-blocker-text></span>
                </div>
            </div>
            <span id="et-footer-counts">
                <span id="et-changed-files-count"></span>
                <span id="et-changed-tracks-count"></span>
                <span id="et-warning-count"><span></span></span>
                <span id="et-error-count"><span></span></span>
            </span>
            <button id="edit-tracks-save" disabled>Apply</button>`);
        const audio = root.querySelector('.et-track[data-track-type="audio"] [data-field="keep"]');

        audio.checked = false;
        audio.dispatchEvent(new Event('change', {bubbles: true}));
        expect(document.querySelector('[data-et-blocker-text]').textContent)
            .toBe('A file keeps at least one audio track. To\u00A0keep only the video, run Extract Video.');
        expect(document.getElementById('et-blocker').hidden).toBe(false);
        expect(document.getElementById('edit-tracks-status').classList.contains('has-callout')).toBe(true);
        expect(root.querySelector('.et-file-callouts .issue-region-panel--error .issue-region-message').textContent)
            .toContain('A file keeps at least one audio track. To keep only the video, run Extract Video.');
        expect(document.querySelector('#et-error-count span').textContent).toBe('1 error');
        expect(document.getElementById('edit-tracks-save').disabled).toBe(true);

        audio.checked = true;
        audio.dispatchEvent(new Event('change', {bubbles: true}));
        expect(document.getElementById('et-blocker').hidden).toBe(true);
        expect(document.getElementById('edit-tracks-status').classList.contains('has-callout')).toBe(false);
        expect(root.querySelector('.et-file-callouts').hidden).toBe(true);
        expect(document.querySelector('#et-error-count span').textContent).toBe('0 errors');
    });

    it('exposes the launch refusal when video follows audio or text', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1">
                ${fileHeading()}
                ${trackRow({id: 0, uid: '1', type: 'text'})}
                ${trackRow({id: 1, uid: '2', type: 'audio'})}
                ${trackRow({id: 2, uid: '3', type: 'video'})}
            </div>`);
        document.body.insertAdjacentHTML('beforeend', footerChrome());
        const keep = root.querySelector('[data-field="keep"]');

        keep.checked = false;
        keep.dispatchEvent(new Event('change', {bubbles: true}));

        expect(root.querySelector('.et-file-callouts .issue-region-panel--error .issue-region-message').textContent)
            .toBe('Video tracks must come before audio and subtitles. Drag the video track to the top.');
        expect(document.querySelector('#et-error-count span').textContent).toBe('1 error');
        expect(document.getElementById('et-blocker').hidden).toBe(false);
        expect(document.getElementById('edit-tracks-save').disabled).toBe(true);
    });

    it('warns about two default subtitles and clears the warning when a hand edit leaves one', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1">
                ${fileHeading()}
                ${trackRow({id: 0, uid: '1', type: 'video', flags: {default: true}})}
                ${trackRow({id: 1, uid: '2', type: 'audio', flags: {default: true}})}
                ${trackRow({id: 2, uid: '3', type: 'text', flags: {default: true}})}
                ${trackRow({id: 3, uid: '4', type: 'text', flags: {default: true}})}
            </div>`);
        document.body.insertAdjacentHTML('beforeend', footerChrome());
        const second = root.querySelector('.et-track[data-track-uid="4"] [data-field="default"]');

        second.dispatchEvent(new Event('change', {bubbles: true}));
        renderPreviewIssues(root, warningPayload(1, 'More than one subtitle track is the default.', 'competing_defaults'));
        expect(root.querySelector('.et-file-callouts .issue-region-panel--warning [data-issue-id] .issue-region-message').textContent)
            .toBe('More than one subtitle track is the default.');

        second.checked = false;
        second.dispatchEvent(new Event('change', {bubbles: true}));
        renderPreviewIssues(root, {issues: []});
        expect(root.querySelector('.et-file-callouts').hidden).toBe(true);
        expect(document.querySelector('#et-warning-count span').textContent).toBe('0 warnings');
    });

    it('keeps the last-audio refusal until a track is restored', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1">
                ${fileHeading()}
                <div class="et-tracks">
                    ${trackRow({id: 0, uid: '1', type: 'video'})}
                    ${trackRow({id: 1, uid: '2', type: 'audio'})}
                </div>
            </div>`);
        document.body.insertAdjacentHTML('beforeend', footerChrome());
        root.querySelectorAll('.et-track').forEach((row) => row.setAttribute('data-original-keep', '1'));
        const audio = root.querySelector('.et-track[data-track-type="audio"] [data-field="keep"]');

        audio.checked = false;
        audio.dispatchEvent(new Event('change', {bubbles: true}));
        expect(document.getElementById('edit-tracks-save').disabled).toBe(true);

        expect(document.getElementById('et-safety-override')).toBeNull();
        expect(document.getElementById('et-blocker').hidden).toBe(false);
        expect(root.querySelector('.et-file-callouts .issue-region-panel--error .issue-region-message').textContent)
            .toContain('A file keeps at least one audio track. To keep only the video, run Extract Video.');
        expect(document.getElementById('edit-tracks-save').disabled).toBe(true);
        expect(document.getElementById('et-error-count').classList.contains('badge--danger')).toBe(true);
    });

    it('keeps a fully dropped file in the plan and blocks Apply', async () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1" data-path="a.mkv" data-container="mkv">
                ${fileHeading()}
                <div class="et-tracks">${trackRow({id: 0, uid: '1', type: 'audio'})}</div>
            </div>
            <div class="et-file" data-supported="1" data-media-file-id="2" data-path="b.mkv" data-container="mkv">
                ${fileHeading()}
                <div class="et-tracks">${trackRow({id: 0, uid: '2', type: 'audio'})}</div>
            </div>`);
        document.body.insertAdjacentHTML('beforeend', footerChrome());
        root.querySelectorAll('.et-track').forEach((row) => row.setAttribute('data-original-keep', '1'));
        const keep = root.querySelector('.et-file[data-media-file-id="1"] [data-field="keep"]');
        keep.checked = false;
        keep.dispatchEvent(new Event('change', {bubbles: true}));

        expect(collectPlan(root).entries.map((entry) => [entry.media_file_id, entry.tracks.length]))
            .toEqual([[1, 0], [2, 1]]);
        expect(root.querySelector('.et-file[data-media-file-id="1"] .issue-region-panel--error .issue-region-message').textContent)
            .toContain('Every file must keep at least one track.');
        expect(document.getElementById('et-safety-override')).toBeNull();
        expect(document.getElementById('edit-tracks-save').disabled).toBe(true);
        expect(document.getElementById('edit-tracks-save').dataset.tooltip)
            .toBe('Every file must keep at least one track.');
        const fetchSpy = vi.spyOn(globalThis, 'fetch');
        await submitEditTracks(document.getElementById('edit-tracks-save'));
        expect(fetchSpy).not.toHaveBeenCalled();
        fetchSpy.mockRestore();
    });

    it('treats an order-only edit as Modified and enables Apply', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1">
                <div class="et-tracks">
                    ${trackRow({id: 0, uid: '1', type: 'audio'})}
                    ${trackRow({id: 1, uid: '2', type: 'audio'})}
                </div>
            </div>`);
        document.body.insertAdjacentHTML('beforeend', `
            ${footerChrome()}`);
        const file = fileById('1');
        const [first, second] = file.tracks;
        const rows = () => file.tracks.map((track) => drawnRow(track));
        syncModifiedTracks(root);

        orderTracks(file, [second.identity, first.identity]);
        document.dispatchEvent(new CustomEvent('edit-tracks:order-changed'));

        expect(document.getElementById('edit-tracks-save').disabled).toBe(false);
        expect(document.getElementById('et-changed-files-count').textContent).toBe('1 changed file');
        expect(document.getElementById('et-changed-tracks-count').textContent).toBe('2 changed tracks');
        expect(document.getElementById('et-changed-files-count').classList.contains('badge--accent-highlight')).toBe(true);
        expect(document.getElementById('et-changed-tracks-count').classList.contains('badge--accent-highlight')).toBe(true);
        expect(document.querySelector('#et-warning-count span').textContent).toBe('0 warnings');
        expect(rows().every((row) => row.classList.contains('is-modified'))).toBe(true);

        orderTracks(file, [first.identity, second.identity]);
        document.dispatchEvent(new CustomEvent('edit-tracks:order-changed'));

        expect(document.getElementById('edit-tracks-save').disabled).toBe(true);
        expect(rows().every((row) => !row.classList.contains('is-modified'))).toBe(true);
        expect(document.getElementById('et-changed-files-count').classList.contains('badge--accent-highlight')).toBe(false);
        expect(document.getElementById('et-changed-tracks-count').classList.contains('badge--accent-highlight')).toBe(false);
    });
});

describe('preset warnings', () => {
    it('places a skipped file\'s reason above that file', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="42">
                ${fileHeading()}
                ${trackRow({id: 0, uid: 'warning-1', type: 'audio'})}
            </div>
            <div class="et-file" data-supported="1" data-media-file-id="43">
                ${fileHeading()}
                ${trackRow({id: 0, uid: 'warning-2', type: 'audio'})}
            </div>`);
        const reason = 'No audio track matches Tracks to Keep, so the file is skipped.';

        renderPreviewIssues(root, warningPayload(42, reason));

        const [skipped, other] = root.querySelectorAll('.et-file-callouts');
        expect(skipped.hidden).toBe(false);
        expect(skipped.querySelector('.issue-region-panel--warning [data-issue-id]')).not.toBeNull();
        expect(skipped.querySelector('[data-issue-id] .issue-region-message').textContent).toBe(reason);
        expect(other.hidden).toBe(true);
        expect(root.dataset.warningCount).toBe('1');
    });

    it('gives a selection warning a visible home', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="42">
                ${fileHeading()}
                ${trackRow({id: 0, uid: 'warning-4', type: 'audio'})}
            </div>`);

        document.body.insertAdjacentHTML('beforeend', '<div id="et-selection-issues"></div>');
        renderPreviewIssues(root, warningPayload(null, 'Issue checks are unavailable.', 'checks_unavailable'));
        expect(document.getElementById('et-selection-issues').hidden).toBe(false);

        expect(root.querySelector('.et-file-callouts').hidden).toBe(true);
        expect(root.dataset.warningCount).toBe('1');
    });

    it('keeps other compiler warnings associated with their file', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="42">
                ${fileHeading()}
                ${trackRow({id: 0, uid: 'warning-3', type: 'audio'})}
            </div>`);
        const warningText = 'Multiple default audio tracks are present.';

        renderPreviewIssues(root, warningPayload(42, warningText));

        expect(root.querySelector('.et-file-callouts [data-issue-id] .issue-region-message').textContent).toBe(warningText);
        expect(root.querySelector('.et-file-callouts').hidden).toBe(false);
    });

    it('applies the selected presets without a preview button', async () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="9999" data-path="movie.mkv" data-container="mkv">
                <div class="et-tracks">
                    ${trackRow({id: 0, uid: 'preset-track', type: 'audio'})}
                </div>
            </div>`);
        document.body.insertAdjacentHTML('beforeend', `
            <div id="et-preset-combo"></div>
            <div id="edit-tracks-preview" hidden></div>`);
        const presetCombo = createComboBox({
            container: document.getElementById('et-preset-combo'),
            registryId: 'et-preset-combo',
            options: [{value: '7', label: 'Preset'}],
            selectedValue: ['7'],
            multiSelect: true,
        });
        const plan = collectPlan(root);
        plan.entries[0].tracks[0].title_edit = {operation: 'set', value: 'Preset title'};
        const preview = stubTrackPreview(() => ({plan, issues: []}));

        await previewEditTracksPresets();

        expect(preview.asked).toHaveLength(1);
        expect(root.querySelector('[data-field="title"]').value).toBe('Preset title');
        expect(root.dataset.previewDirty).toBe('0');
        expect(document.getElementById('et-preview-presets')).toBeNull();
        presetCombo.destroy();
        preview.restore();
    });
});

describe('files the presets skip', () => {
    /** Mounts two files and previews a preset that skips the second one. */
    async function previewSkippingTheSecondFile() {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1" data-path="a.mkv" data-container="mkv">
                <div class="et-tracks">${trackRow({id: 0, uid: 'kept-1', type: 'audio'})}</div>
            </div>
            <div class="et-file" data-supported="1" data-media-file-id="2" data-path="b.mkv" data-container="mkv">
                <div class="et-tracks">${trackRow({id: 0, uid: 'skipped-1', type: 'audio'})}</div>
            </div>`);
        document.body.insertAdjacentHTML('beforeend', `
            <div id="et-preset-combo"></div>
            <div id="edit-tracks-preview" hidden></div>
            ${footerChrome()}`);
        const presetCombo = createComboBox({
            container: document.getElementById('et-preset-combo'),
            registryId: 'et-preset-combo',
            options: [{value: '7', label: 'Preset'}],
            selectedValue: ['7'],
            multiSelect: true,
        });
        const plan = {...collectPlan(root), entries: collectPlan(root).entries.filter((entry) => entry.media_file_id === 1)};
        const reason = 'No audio track matches Tracks to Keep, so the file is skipped.';
        const preview = stubTrackPreview(() => ({plan, ...warningPayload(2, reason), skipped: [{media_file_id: 2, reason}]}));
        await previewEditTracksPresets();
        preview.restore();
        return {root, presetCombo};
    }

    it('leaves a skipped file out of the launched plan, as the launch planner does', async () => {
        const {root, presetCombo} = await previewSkippingTheSecondFile();

        expect(root.querySelector('.et-file[data-media-file-id="2"]').hasAttribute('data-preset-skipped')).toBe(true);
        expect(root.querySelector('.et-file[data-media-file-id="1"]').hasAttribute('data-preset-skipped')).toBe(false);
        expect(collectPlan(root).entries.map((entry) => entry.media_file_id)).toEqual([1, 2]);
        const {plan, allSkipped} = launchPlan();
        expect(plan.entries.map((entry) => entry.media_file_id)).toEqual([1]);
        expect(allSkipped).toBe(false);
        presetCombo.destroy();
    });

    it('keeps a skipped file whose tracks were changed by hand', async () => {
        const {presetCombo} = await previewSkippingTheSecondFile();

        fileById('2').tracks[0].view.modifiedFields = ['title'];

        expect(launchPlan().plan.entries.map((entry) => entry.media_file_id)).toEqual([1, 2]);
        presetCombo.destroy();
    });

    it('refuses a launch when the presets skip every file', async () => {
        const {presetCombo} = await previewSkippingTheSecondFile();
        fileById('1').presetSkipped = true;
        document.getElementById('edit-tracks-save').disabled = false;
        const fetchSpy = vi.spyOn(globalThis, 'fetch');

        await submitEditTracks(document.getElementById('edit-tracks-save'));

        expect(launchPlan().allSkipped).toBe(true);
        expect(fetchSpy).not.toHaveBeenCalled();
        expect(document.querySelector('[data-et-status-text]').textContent).toBe('The selected presets skip every file, so nothing runs.');
        fetchSpy.mockRestore();
        presetCombo.destroy();
    });
});

describe('files a filter hides', () => {
    /** Mounts two files with their filters, the presets and the footer. */
    function mountTwoFiles(presets = [], more = '') {
        const file = (id, name) => `
            <div class="et-file" data-supported="1" data-media-file-id="${id}" data-path="${name}" data-container="mkv">
                ${fileHeading().replace('movie.mkv', name)}
                <div class="et-tracks">${trackRow({id: 0, uid: 'v' + id, type: 'video'})}${trackRow({id: 1, uid: 'a' + id, type: 'audio'})}</div>
            </div>`;
        const root = mountRoot(file(1, 'first.mkv') + file(2, 'second.mkv') + more);
        document.body.insertAdjacentHTML('beforeend', `
            <input id="et-file-search" type="search"><input id="et-supported-only" type="checkbox">
            <div id="et-hidden-line" hidden><span data-hidden-text></span></div>
            <div id="et-preset-combo"></div><div id="edit-tracks-preview" hidden></div>
            <span id="et-left-out" hidden></span>${footerChrome()}`);
        const combo = createComboBox({container: document.getElementById('et-preset-combo'), registryId: 'et-preset-combo',
            options: [{value: '7', label: 'Preset'}], selectedValue: presets, multiSelect: true});
        initializeEditTracksBaseline(root);
        return {root, combo};
    }
    const title = (root, id) => root.querySelector(`[data-media-file-id="${id}"] [data-track-type="audio"] [data-field="title"]`);
    /** The audio title of a file, which a file the filters hide keeps in its record. */
    const audioTitle = (id) => fileById(String(id)).tracks.find((track) => track.type === 'audio').title;
    const edit = (input, value) => { input.value = value; input.dispatchEvent(new Event('input', {bubbles: true})); };
    const searchFor = (text) => edit(document.getElementById('et-file-search'), text);
    const ids = () => launchPlan().plan.entries.map((entry) => entry.media_file_id);
    const save = () => document.getElementById('edit-tracks-save');
    const leftOut = () => document.getElementById('et-left-out').hidden ? '' : document.getElementById('et-left-out').textContent;

    it('are left out of Apply and its counts, which says so, and come back with their edits', () => {
        const {root, combo} = mountTwoFiles();
        edit(title(root, 1), 'One');
        edit(title(root, 2), 'Two');
        expect(ids()).toEqual([1, 2]);
        expect(leftOut()).toBe('');

        searchFor('second');
        expect(ids()).toEqual([2]);
        expect(document.getElementById('et-changed-files-count').textContent).toBe('1 changed file');
        expect(leftOut()).toBe('1 file is hidden and left out, 1 edited by hand');
        expect(save().disabled).toBe(false);

        searchFor('nothing');
        expect(save().disabled).toBe(true);
        expect(save().dataset.tooltip).toBe('Every file is hidden. Show the files to change.');

        searchFor('');
        expect(ids()).toEqual([1, 2]);
        expect(title(root, 1).value).toBe('One');
        combo.destroy();
    });

    it('do not block Apply with an error', () => {
        const {root, combo} = mountTwoFiles();
        const keep = root.querySelector('[data-media-file-id="1"] [data-track-type="audio"] [data-field="keep"]');
        keep.checked = false;
        keep.dispatchEvent(new Event('change', {bubbles: true}));
        edit(title(root, 2), 'Two');
        expect(save().disabled).toBe(true);

        searchFor('second');
        expect(save().disabled).toBe(false);
        expect(document.getElementById('et-blocker').hidden).toBe(true);

        searchFor('');
        expect(save().disabled).toBe(true);
        combo.destroy();
    });

    /** Answers a preview with one title for every track of the files it names. */
    function titlesFor(root, request) {
        const plan = collectPlan(root);
        plan.entries = plan.entries.filter((entry) => request.file_ids.includes(String(entry.media_file_id)))
            .map((entry) => ({...entry, tracks: entry.tracks.map((track) => ({...track, title_edit: {operation: 'set', value: 'Preset'}}))}));
        return {plan, issues: []};
    }

    describe('and presets', () => {
        /** @type {ReturnType<typeof mountTwoFiles>} */
        let mounted;
        /** @type {ReturnType<typeof stubTrackPreview>} */
        let preview;
        /** Holds the next answers back until the test lets them go, in the order they were asked for. */
        let held = null;

        beforeEach(() => {
            vi.useFakeTimers();
            held = null;
            mounted = mountTwoFiles(['7']);
            preview = stubTrackPreview(async (request) => {
                const answer = titlesFor(mounted.root, request);
                if (held) {
                    await new Promise((resolve) => held.push(resolve));
                }
                return answer;
            });
        });

        afterEach(() => {
            preview.restore();
            mounted.combo.destroy();
            vi.useRealTimers();
        });

        const titles = () => [audioTitle(1), audioTitle(2)];

        it('take none until they show', async () => {
            searchFor('first');
            await vi.advanceTimersByTimeAsync(200);
            expect(preview.asked.map((request) => request.file_ids)).toEqual([['1']]);
            expect(titles()).toEqual(['Preset', '']);

            searchFor('firs');
            await vi.advanceTimersByTimeAsync(200);
            expect(preview.asked).toHaveLength(1);

            searchFor('');
            expect(save().disabled).toBe(true);
            await vi.advanceTimersByTimeAsync(200);
            expect(preview.asked[1].file_ids).toEqual(['1', '2']);
            expect(titles()).toEqual(['Preset', 'Preset']);
            expect(ids()).toEqual([1, 2]);
        });

        it('take theirs when they show while an earlier answer is on its way', async () => {
            searchFor('first');
            await vi.advanceTimersByTimeAsync(200);
            held = [];
            searchFor('second');
            await vi.advanceTimersByTimeAsync(200);
            searchFor('');
            await vi.advanceTimersByTimeAsync(200);
            expect(preview.asked.map((request) => request.file_ids)).toEqual([['1'], ['2'], ['1', '2']]);
            expect(save().disabled).toBe(true);

            held[0]();
            await vi.advanceTimersByTimeAsync(0);
            expect(save().disabled).toBe(true);
            held[1]();
            await vi.advanceTimersByTimeAsync(0);
            expect(titles()).toEqual(['Preset', 'Preset']);
            expect(save().disabled).toBe(false);
        });

        it('keep Apply off when an answer lands before the presets are asked for again', async () => {
            held = [];
            searchFor('first');
            await vi.advanceTimersByTimeAsync(200);
            searchFor('');
            held[0]();
            await vi.advanceTimersByTimeAsync(0);
            expect(save().disabled).toBe(true);

            held = null;
            await vi.advanceTimersByTimeAsync(200);
            expect(titles()).toEqual(['Preset', 'Preset']);
            expect(save().disabled).toBe(false);
        });

        it('say that the presets could not be applied when the server does not answer', async () => {
            preview.restore();
            const before = globalThis.fetch;
            globalThis.fetch = async () => { throw new TypeError('Failed to fetch'); };
            searchFor('first');
            await vi.advanceTimersByTimeAsync(200);
            expect(document.querySelector('[data-et-status-text]').textContent).toBe('The presets could not be applied. Choose them again.');
            expect(save().disabled).toBe(true);
            globalThis.fetch = before;
        });
    });

    describe('with edits by hand', () => {
        it('are named before Reset drops them, and Cancel keeps them', async () => {
            const {root, combo} = mountTwoFiles();
            document.body.insertAdjacentHTML('beforeend', '<button id="et-reset"></button>');
            edit(title(root, 1), 'One');
            edit(title(root, 2), 'Two');
            searchFor('second');
            vi.mocked(confirmDialog).mockClear();
            vi.mocked(confirmDialog).mockResolvedValueOnce(false);

            document.getElementById('et-reset').click();
            await Promise.resolve();
            expect(confirmDialog.mock.calls[0][0].message).toBe('1 hidden file has edits by hand. Reset drops them with the edits you can see.');
            expect([audioTitle(1), audioTitle(2)]).toEqual(['One', 'Two']);

            document.getElementById('et-reset').click();
            await Promise.resolve();
            await Promise.resolve();
            expect([audioTitle(1), audioTitle(2)]).toEqual(['', '']);

            vi.mocked(confirmDialog).mockClear();
            edit(title(root, 2), 'Again');
            document.getElementById('et-reset').click();
            expect(confirmDialog).not.toHaveBeenCalled();
            expect(audioTitle(2)).toBe('');
            combo.destroy();
        });

        it('are named before Apply drops them, and Cancel launches nothing and keeps them', async () => {
            const {root, combo} = mountTwoFiles();
            const before = globalThis.fetch;
            const launch = vi.fn(async () => new Response(JSON.stringify({ok: true, job: {job_id: 1}}), {status: 200, headers: {'Content-Type': 'application/json'}}));
            globalThis.fetch = launch;
            const launches = () => launch.mock.calls.filter(([url]) => String(url) === '/partials/ctx-dialog/edit-tracks');
            edit(title(root, 1), 'One');
            edit(title(root, 2), 'Two');
            searchFor('second');
            vi.mocked(confirmDialog).mockClear();
            vi.mocked(confirmDialog).mockResolvedValueOnce(false);

            await submitEditTracks(save());
            expect(confirmDialog).toHaveBeenCalledOnce();
            expect(confirmDialog.mock.calls[0][0].message).toBe('1 hidden file has edits by hand. Apply Edits drops them and changes only the files you can see.');
            expect(launches()).toHaveLength(0);
            expect([audioTitle(1), audioTitle(2)]).toEqual(['One', 'Two']);

            await submitEditTracks(save());
            expect(confirmDialog).toHaveBeenCalledTimes(2);
            expect(launches()).toHaveLength(1);
            expect(JSON.parse(launches()[0][1].body).plan.entries.map((entry) => entry.media_file_id)).toEqual([2]);
            globalThis.fetch = before;
            combo.destroy();
        });

        it('ask nothing more of Apply when none is in a hidden file', async () => {
            const {root, combo} = mountTwoFiles();
            const before = globalThis.fetch;
            const launch = vi.fn(async () => new Response(JSON.stringify({ok: true, job: {job_id: 1}}), {status: 200, headers: {'Content-Type': 'application/json'}}));
            globalThis.fetch = launch;
            edit(title(root, 2), 'Two');
            searchFor('second');
            vi.mocked(confirmDialog).mockClear();

            await submitEditTracks(save());
            expect(confirmDialog).not.toHaveBeenCalled();
            expect(launch.mock.calls.filter(([url]) => String(url) === '/partials/ctx-dialog/edit-tracks')).toHaveLength(1);
            globalThis.fetch = before;
            combo.destroy();
        });

        it('stay under an issue total that showed them when the edit fixes the issue', () => {
            const {root, combo} = mountTwoFiles();
            document.body.insertAdjacentHTML('beforeend', '<div class="et-modal"></div>');
            const keep = (id) => root.querySelector(`[data-media-file-id="${id}"] [data-track-type="audio"] [data-field="keep"]`);
            const drop = (id, dropped) => { keep(id).checked = !dropped; keep(id).dispatchEvent(new Event('change', {bubbles: true})); };
            // The first sync records how the tracks opened.
            edit(title(root, 1), '');
            drop(1, true);
            drop(2, true);
            root.dataset.issueFilter = 'error';
            document.getElementById('et-supported-only').dispatchEvent(new Event('change', {bubbles: true}));
            expect(ids()).toEqual([1, 2]);

            edit(title(root, 1), 'Fixed');
            drop(1, false);
            expect(ids()).toEqual([1, 2]);
            expect(leftOut()).toBe('');

            // Undone to how it opened, the file has neither an error nor an edit.
            edit(title(root, 1), '');
            expect(ids()).toEqual([2]);
            combo.destroy();
        });
    });

    it('are told apart from unsupported ones in the footer', () => {
        const {combo} = mountTwoFiles([], '<div class="et-file" data-supported="0" data-media-file-id="3" data-path="third.avi"></div>');
        searchFor('second');
        expect(document.querySelector('#et-hidden-line [data-hidden-text]').textContent).toBe('2 files are hidden: the search is “second”.');
        expect(leftOut()).toBe('1 supported file is hidden and left out');
        combo.destroy();
    });
});

describe('collectPlan', () => {
    it('includes pending edits in a file hidden by the file filter, which the issue checks read', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="7" data-path="Alien.mkv" data-container="mkv" hidden>
                <div class="et-tracks">
                    ${trackRow({id: 1, uid: '101', type: 'audio', title: 'Pending edit', original: 'Original', policy: 'overwrite'})}
                </div>
            </div>`);

        const plan = collectPlan(root);

        expect(plan.entries).toHaveLength(1);
        expect(plan.entries[0].media_file_id).toBe(7);
        expect(plan.entries[0].tracks[0].title_edit).toEqual({operation: 'set', value: 'Pending edit'});
    });

    it('builds an entry per supported file with kept tracks in DOM order', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="7" data-path="D:/m/x.mkv" data-container="mkv">
                <div class="et-tracks">
                    ${trackRow({id: 0, uid: '100', type: 'video'})}
                    ${trackRow({id: 1, uid: '101', type: 'audio', title: 'English 5.1', policy: 'overwrite', flags: {default: true}})}
                    ${trackRow({id: 2, uid: '102', type: 'subtitle', keep: false})}
                </div>
            </div>`);
        // The plan carries each flag's decision, and a flag nobody decided is left as it is.
        fileById('7').tracks[1].flags.forced.decision = 'off';

        const plan = collectPlan(root);
        expect(plan.version).toBe(2);
        expect(plan.entries).toHaveLength(1);

        const entry = plan.entries[0];
        expect(entry.media_file_id).toBe(7);
        expect(entry.path).toBe('D:/m/x.mkv');
        expect(entry.container).toBe('mkv');
        // The unchecked subtitle (id 2) is dropped.
        expect(entry.tracks.map((t) => t.source_stream_order)).toEqual([0, 1]);

        const audio = entry.tracks[1];
        expect(audio.stream_kind).toBe('audio');
        expect(audio.title_edit).toEqual({operation: 'set', value: 'English 5.1'});
        expect(audio.flags.default).toBe('leave');
        expect(audio.flags.forced).toBe('off');
    });

    it('preserves DOM order after reordering rows', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1" data-path="a.mkv" data-container="mkv">
                <div class="et-tracks">
                    ${trackRow({id: 0, uid: '1', type: 'video'})}
                    ${trackRow({id: 2, uid: '3', type: 'subtitle'})}
                    ${trackRow({id: 1, uid: '2', type: 'audio'})}
                </div>
            </div>`);

        const plan = collectPlan(root);
        expect(plan.entries[0].tracks.map((t) => t.source_stream_order)).toEqual([0, 2, 1]);
    });

    it('language picker fills the row input and is excluded from the plan', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1" data-path="a.mkv" data-container="mkv">
                <div class="et-tracks">
                    <div class="et-track" data-track-id="1" data-track-uid="101" data-track-type="audio">
                        <input type="checkbox" data-field="keep" checked>
                        <span class="lang-field">
                            <input type="text" class="lang-field-input" data-field="language" value="en-US">
                            <button type="button" class="lang-field-pick"><i></i></button>
                        </span>
                        <input type="text" data-field="title" value="">
                    </div>
                </div>
            </div>`);
        // Options template the shared popover clones from.
        const tpl = document.createElement('template');
        tpl.id = 'et-lang-options';
        tpl.setAttribute("data-lang-options", "");
        tpl.innerHTML = '<button type="button" class="lang-field-opt" data-value="en">EN (English)</button>'
            + '<button type="button" class="lang-field-opt" data-value="de">DE (German)</button>'
            + '<div class="lang-field-sep">Regional</div>'
            + '<button type="button" class="lang-field-opt" data-value="en-US">en-US</button>';
        document.body.appendChild(tpl);

        // Open the picker and choose "German".
        document.querySelector('.lang-field-pick').click();
        const opts = [...document.querySelectorAll('.lang-field-menu .lang-field-opt')];
        expect(opts.length).toBe(3);
        opts.find((o) => o.getAttribute('data-value') === 'de').click();

        // The row's free-text input is filled with the picked token.
        expect(document.querySelector('.lang-field-input').value).toBe('de');
        // …and the caret/popover contribute no extra field to the plan.
        expect(collectPlan(root).entries[0].tracks[0].language_edit).toBe('de');
    });

    it('derives the title edit: leave when unchanged, set when the title differs', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1" data-path="a.mkv" data-container="mkv">
                <div class="et-tracks">
                    ${trackRow({id: 1, uid: '1', type: 'audio', title: 'Orig', original: 'Orig'})}
                    ${trackRow({id: 2, uid: '2', type: 'audio', title: 'New Title', original: 'Orig'})}
                </div>
            </div>`);

        const tracks = collectPlan(root).entries[0].tracks;
        expect(tracks[0].title_edit).toEqual({operation: 'leave', value: 'Orig'});
        expect(tracks[1].title_edit).toEqual({operation: 'set', value: 'New Title'});
    });

    it('skips unsupported files and preserves files with no kept tracks', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="0" data-media-file-id="9" data-path="x.avi" data-container="avi"></div>
            <div class="et-file" data-supported="1" data-media-file-id="10" data-path="y.mkv" data-container="mkv">
                <div class="et-tracks">
                    ${trackRow({id: 0, uid: '1', type: 'audio', keep: false})}
                </div>
            </div>`);

        const plan = collectPlan(root);
        expect(plan.entries).toHaveLength(1);
        expect(plan.entries[0]).toMatchObject({media_file_id: 10, tracks: []});
    });
});

describe('applyManualOverrides', () => {
    it('keeps touched row fields and order on top of a preset preview', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="7">
                <div class="et-tracks">
                    ${trackRow({id: 1, uid: 'one', type: 'audio', language: 'en', title: 'Original', original: 'Original', flags: {default: true}})}
                    ${trackRow({id: 2, uid: 'two', type: 'audio', language: 'en', title: 'Second', original: 'Second'})}
                </div>
            </div>`);
        const row = root.querySelector('[data-track-uid="one"]');
        const language = row.querySelector('[data-field="language"]');
        language.setAttribute('data-original-language', 'en');
        language.value = 'de';
        language.dispatchEvent(new Event('input', {bubbles: true}));
        const title = row.querySelector('[data-field="title"]');
        title.value = 'Manual title';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        row.querySelector('[data-field="default"]').click();

        const preview = {
            version: 2,
            entries: [{
                media_file_id: 7,
                tracks: [
                    {uid: 'one', source_stream_order: 1, language_edit: 'fr', title_edit: {operation: 'set', value: 'Preset title'}, flags: {default: 'on'}},
                    {uid: 'two', source_stream_order: 2, language_edit: null, title_edit: {operation: 'leave', value: null}, flags: {default: 'off'}},
                ],
            }],
        };
        const result = applyManualOverrides(preview, root);
        expect(result.entries[0].tracks[0].language_edit).toBe('de');
        expect(result.entries[0].tracks[0].title_edit).toEqual({operation: 'set', value: 'Manual title'});
        expect(result.entries[0].tracks[0].flags.default).toBe('off');
    });
});

describe('track labels', () => {
    /** Like trackRow() but with only the keep box a label depends on. */
    function trackRowWithLabel({id, uid, type, keep = true}) {
        return `
            <div class="et-track" data-track-id="${id}" data-track-uid="${uid}" data-track-type="${type}">
                <input type="checkbox" data-field="keep"${keep ? ' checked' : ''}>
            </div>`;
    }

    const labels = (root) => [...root.querySelectorAll('.et-track-label')].map((label) => label.textContent);

    it('labels kept tracks by their place among their type and blanks unchecked tracks', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1" data-path="a.mkv" data-container="mkv">
                ${trackRowWithLabel({id: 0, uid: '1', type: 'video'})}
                ${trackRowWithLabel({id: 1, uid: '2', type: 'audio', keep: false})}
                ${trackRowWithLabel({id: 2, uid: '3', type: 'text'})}
                ${trackRowWithLabel({id: 3, uid: '4', type: 'audio'})}
            </div>`);

        syncModifiedTracks(root);

        // The unchecked audio track has no label, so the other audio track is A1.
        expect(labels(root)).toEqual(['V1', '', 'S1', 'A1']);
        const label = root.querySelector('[data-track-uid="4"] .et-track-label');
        expect(label.dataset.kindPosition).toBe('1');
        expect(label.dataset.tooltip).toBe('Audio track 1');
        expect(root.querySelector('[data-track-uid="2"] .et-track-label').dataset.kindPosition).toBe('');
    });

    it('recounts after a reorder so labels follow the new order', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1" data-path="a.mkv" data-container="mkv">
                ${trackRowWithLabel({id: 0, uid: '1', type: 'video'})}
                ${trackRowWithLabel({id: 1, uid: '2', type: 'text'})}
                ${trackRowWithLabel({id: 2, uid: '3', type: 'text'})}
            </div>`);
        const file = fileById('1');

        // A drag moves the last subtitle to the front.
        orderTracks(file, [file.tracks[2], file.tracks[0], file.tracks[1]].map((track) => track.identity));
        reorderDrawnRows(file);
        document.dispatchEvent(new CustomEvent('edit-tracks:order-changed'));

        expect(labels(root)).toEqual(['S2 → S1', 'V1', 'S1 → S2']);
        expect(root.querySelector('[data-track-uid="3"] .et-track-label').dataset.tooltip).toBe('Moved from S2 to S1');
    });

    it('counts within each type, not across the file', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1" data-path="a.mkv" data-container="mkv">
                ${trackRowWithLabel({id: 0, uid: '1', type: 'video'})}
                ${trackRowWithLabel({id: 1, uid: '2', type: 'video'})}
                ${trackRowWithLabel({id: 2, uid: '3', type: 'audio'})}
                ${trackRowWithLabel({id: 3, uid: '4', type: 'text'})}
            </div>`);

        expect(labels(root)).toEqual(['V1', 'V2', 'A1', 'S1']);
    });

    it('resets the count per file', () => {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1" data-path="a.mkv" data-container="mkv">
                ${trackRowWithLabel({id: 0, uid: '1', type: 'audio'})}
                ${trackRowWithLabel({id: 1, uid: '2', type: 'audio'})}
            </div>
            <div class="et-file" data-supported="1" data-media-file-id="2" data-path="b.mkv" data-container="mkv">
                ${trackRowWithLabel({id: 0, uid: '3', type: 'audio'})}
            </div>`);

        expect(labels(root)).toEqual(['A1', 'A2', 'A1']);
    });
});

describe('compiled preview rendering', () => {
    it('writes every file of the plan into its records and relabels the drawn rows', () => {
        const row = (id, uid) => `<div class="et-track" data-track-id="${id}" data-track-uid="${uid}" data-track-type="audio">
            <input type="checkbox" data-field="keep" checked>
            <span class="et-track-label">A${id + 1}</span>
        </div>`;
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1"><div class="et-tracks">
                ${row(0, 'a')}${row(1, 'b')}
            </div></div>
            <div class="et-file" data-supported="1" data-media-file-id="2"><div class="et-tracks">
                ${row(0, 'c')}${row(1, 'd')}
            </div></div>`);
        const source = collectPlan(root);
        const plan = {entries: [
            {...source.entries[0], tracks: [source.entries[0].tracks[1]]},
            {...source.entries[1], tracks: [...source.entries[1].tracks].reverse()},
        ]};

        renderCompiledPlan(root, plan);
        // The preview syncs the labels with the rest of the state once the plan is written.
        syncModifiedTracks(root);

        expect(Object.fromEntries(fileById('1').tracks.map((track) => [track.uid, track.keep]))).toEqual({a: false, b: true});
        expect(fileById('2').tracks.map((track) => track.uid)).toEqual(['d', 'c']);
        expect([...root.querySelectorAll('.et-file[data-media-file-id="1"] .et-track-label')]
            .map((label) => label.textContent)).toEqual(['A1', '']);
        expect([...root.querySelectorAll('.et-file[data-media-file-id="2"] .et-track-label')]
            .map((label) => label.textContent)).toEqual(['A2 → A1', 'A1 → A2']);
        expect([...root.querySelectorAll('.et-file[data-media-file-id="2"] .et-track')]
            .map((track) => track.dataset.trackUid)).toEqual(['d', 'c']);
    });
});

describe('preset actions ☰ menu dismissal', () => {
    function mountPresetRow() {
        document.body.innerHTML = `
            <div class="modal-content et-modal">
                <div class="et-preset-menu-wrap">
                    <button type="button" id="et-preset-menu-toggle" aria-expanded="false"></button>
                    <div id="et-preset-menu" hidden>
                        <button type="button" data-preset-action="new">New Preset</button>
                    </div>
                </div>
                <div id="edit-tracks-root"></div>
            </div>`;
        return {
            toggle: document.getElementById('et-preset-menu-toggle'),
            menu: document.getElementById('et-preset-menu'),
        };
    }

    it('closes on a click outside the menu', () => {
        // Regression: only the ☰ itself (or picking an action) could close this
        // menu. It stayed open over the editor through scrolling, row edits and
        // preset changes, unlike every other popover in the modal.
        const {toggle, menu} = mountPresetRow();

        toggle.click();
        expect(menu.hidden).toBe(false);

        document.getElementById('edit-tracks-root').click();

        expect(menu.hidden).toBe(true);
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
    });

    it('stays open for a click on the menu itself', () => {
        const {toggle, menu} = mountPresetRow();
        toggle.click();

        menu.click();

        expect(menu.hidden).toBe(false);
    });

    it('closes on Escape and keeps the key away from the dialog-dismissing handler', () => {
        // global-events.js dismisses the whole ctx dialog on Escape; an open
        // inner menu has to claim the key first or backing out of the dropdown
        // throws away every unsaved edit in the modal.
        const {toggle, menu} = mountPresetRow();
        toggle.click();
        const onDocument = vi.fn();
        document.addEventListener('keydown', onDocument);

        document.body.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));

        expect(menu.hidden).toBe(true);
        expect(onDocument).not.toHaveBeenCalled();
        document.removeEventListener('keydown', onDocument);
    });

    it('lets Escape through when the menu is already closed', () => {
        mountPresetRow();
        const onDocument = vi.fn();
        document.addEventListener('keydown', onDocument);

        document.body.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));

        expect(onDocument).toHaveBeenCalledTimes(1);
        document.removeEventListener('keydown', onDocument);
    });
});

/**
 * Undo for hand edits.
 *
 * The bulk masters and the preset apply snapshot themselves before they write.
 * A hand edit has no such moment, so the editor arms a step on the gesture that
 * is about to move a control (a pointerdown, a keystroke, a drag) and commits it
 * once a change actually lands. Before this, the footer's Undo. Captioned "Undo
 * the last change". Stayed dead through every per-row edit and every reorder.
 */
describe('undo for hand edits', () => {
    /** @returns {Element} */
    function mountEditor() {
        const root = mountRoot(`
            <div class="et-file" data-supported="1" data-media-file-id="1">
                <div class="et-tracks">
                    ${trackRow({id: 0, uid: '1', type: 'video'})}
                    ${trackRow({id: 1, uid: '2', type: 'audio', title: 'One', original: 'One'})}
                    ${trackRow({id: 2, uid: '3', type: 'audio', title: 'Two', original: 'Two'})}
                </div>
            </div>`);
        // The real modal wraps the keep box in a .et-keep label and gives each row
        // a drag handle; both are what the editor watches for a hand gesture.
        root.querySelectorAll('[data-field="keep"]').forEach((el) => el.classList.add('et-keep'));
        root.querySelectorAll('.et-track').forEach((el) => {
            el.insertAdjacentHTML('afterbegin', '<button class="shared-builder-drag-handle" type="button" draggable="true"></button>');
        });
        document.body.insertAdjacentHTML('beforeend', `
            <div id="edit-tracks-status"></div>
            <span id="et-footer-counts">
                <span id="et-changed-files-count"></span>
                <span id="et-changed-tracks-count"></span>
                <span id="et-warning-count"><span></span></span>
            </span>
            <button id="et-undo" disabled></button>
            <button id="edit-tracks-save" disabled>Apply</button>`);
        initializeEditTracksBaseline(root);
        return root;
    }

    /** Toggle a row's keep box the way a pointer does: press, then activate. */
    function clickKeep(root, uid) {
        const box = root.querySelector(`.et-track[data-track-uid="${uid}"] [data-field="keep"]`);
        box.dispatchEvent(new Event('pointerdown', {bubbles: true}));
        box.checked = !box.checked;
        box.dispatchEvent(new Event('input', {bubbles: true}));
        box.dispatchEvent(new Event('change', {bubbles: true}));
    }

    /** Type into a text field the way a keyboard does: beforeinput, then input. */
    function typeInto(field, text) {
        for (const character of text) {
            field.dispatchEvent(new InputEvent('beforeinput', {bubbles: true, cancelable: true, data: character}));
            field.value += character;
            field.dispatchEvent(new Event('input', {bubbles: true}));
        }
        field.dispatchEvent(new Event('change', {bubbles: true}));
    }

    it('gives each row toggle a step of its own', () => {
        const root = mountEditor();

        clickKeep(root, '2');
        expect(document.getElementById('et-undo').disabled).toBe(false);
        clickKeep(root, '3');

        expect(restoreEditTracksUndo(root)).toBe(true);
        expect(root.querySelector('.et-track[data-track-uid="3"] [data-field="keep"]').checked).toBe(true);
        expect(root.querySelector('.et-track[data-track-uid="2"] [data-field="keep"]').checked).toBe(false);
        expect(restoreEditTracksUndo(root)).toBe(true);
        expect(root.querySelector('.et-track[data-track-uid="2"] [data-field="keep"]').checked).toBe(true);
        expect(restoreEditTracksUndo(root)).toBe(false);
    });

    /**
     * Only typing coalesces. A toggle that opened a burst would make the NEXT
     * press on the same box look like a continuation of it. The box would flip
     * back with no step of its own, and one Undo would skip both.
     */
    it('gives the same toggle a fresh step each time it is pressed', () => {
        const root = mountEditor();

        clickKeep(root, '2');
        clickKeep(root, '2');

        expect(root.querySelector('.et-track[data-track-uid="2"] [data-field="keep"]').checked).toBe(true);
        expect(restoreEditTracksUndo(root)).toBe(true);
        expect(root.querySelector('.et-track[data-track-uid="2"] [data-field="keep"]').checked).toBe(false);
        expect(restoreEditTracksUndo(root)).toBe(true);
        expect(root.querySelector('.et-track[data-track-uid="2"] [data-field="keep"]').checked).toBe(true);
        expect(restoreEditTracksUndo(root)).toBe(false);
    });

    it('collapses typing across one field into a single step', () => {
        const root = mountEditor();

        typeInto(root.querySelector('.et-track[data-track-uid="2"] [data-field="title"]'), 'ABC');

        expect(restoreEditTracksUndo(root)).toBe(true);
        expect(root.querySelector('.et-track[data-track-uid="2"] [data-field="title"]').value).toBe('One');
        expect(restoreEditTracksUndo(root)).toBe(false);
    });

    it('keeps the typing in two different fields apart', () => {
        const root = mountEditor();

        typeInto(root.querySelector('.et-track[data-track-uid="2"] [data-field="title"]'), 'A');
        typeInto(root.querySelector('.et-track[data-track-uid="3"] [data-field="title"]'), 'B');

        expect(restoreEditTracksUndo(root)).toBe(true);
        expect(root.querySelector('.et-track[data-track-uid="3"] [data-field="title"]').value).toBe('Two');
        expect(root.querySelector('.et-track[data-track-uid="2"] [data-field="title"]').value).toBe('OneA');
        expect(restoreEditTracksUndo(root)).toBe(true);
        expect(root.querySelector('.et-track[data-track-uid="2"] [data-field="title"]').value).toBe('One');
    });

    /**
     * The language picker writes its pick straight into the row input and fires
     * `input` alone. No `change` to close the burst that pick opened. Reaching
     * for the next option has to close it, or a run of picks folds into one
     * step and a single Undo throws away all of them.
     */
    it('gives each language pick a step of its own', () => {
        const root = mountEditor();
        document.body.insertAdjacentHTML('beforeend', `
            <div class="lang-field-menu">
                <button class="lang-field-opt" data-value="de"></button>
                <button class="lang-field-opt" data-value="fr"></button>
            </div>`);
        const field = root.querySelector('.et-track[data-track-uid="2"] [data-field="language"]');
        const pick = (value) => {
            document.querySelector(`.lang-field-opt[data-value="${value}"]`)
                .dispatchEvent(new Event('pointerdown', {bubbles: true}));
            field.value = value;
            field.dispatchEvent(new Event('input', {bubbles: true}));
        };

        pick('de');
        pick('fr');

        expect(restoreEditTracksUndo(root)).toBe(true);
        expect(field.value).toBe('de');
        expect(restoreEditTracksUndo(root)).toBe(true);
        expect(field.value).toBe('en');
        expect(restoreEditTracksUndo(root)).toBe(false);
    });

    /**
     * The title format popover lives on the body and a pick there may come from
     * the keyboard, so no gesture inside the editor arms its step. The row
     * announces the edit instead, and each pick is a step of its own.
     */
    it('gives each title format pick a step of its own, from the keyboard too', () => {
        const root = mountEditor();
        const track = fileById('1').tracks[1];
        const title = () => drawnRow(track).querySelector('[data-field="title"]');

        pickRowFormat(track, 'Dub');
        expect(title().value).toBe('Dub');
        pickRowPolicy(track, 'append');
        expect(title().value).toBe('One Dub');

        expect(restoreEditTracksUndo(root)).toBe(true);
        expect(title().value).toBe('Dub');
        expect(track.titlePolicy).toBe('overwrite');
        expect(restoreEditTracksUndo(root)).toBe(true);
        expect(title().value).toBe('One');
        expect(track.titleFormat).toBe('');
        expect(track.titlePolicy).toBe('leave');
        expect(restoreEditTracksUndo(root)).toBe(false);
    });

    it('leaves no step behind for a press that changes nothing', () => {
        const root = mountEditor();

        root.querySelector('.et-track[data-track-uid="2"] [data-field="keep"]')
            .dispatchEvent(new Event('pointerdown', {bubbles: true}));

        expect(document.getElementById('et-undo').disabled).toBe(true);
        expect(restoreEditTracksUndo(root)).toBe(false);
    });

    it('records a drag that reordered the file, and not one that dropped nowhere', () => {
        const root = mountEditor();
        const host = root.querySelector('.et-tracks');
        const rows = [...host.querySelectorAll('.et-track')];

        // A drag that lands: dragstart arms the step, the drop reports moved.
        rows[2].querySelector('.shared-builder-drag-handle').dispatchEvent(new Event('dragstart', {bubbles: true}));
        host.insertBefore(rows[2], rows[1]);
        document.dispatchEvent(new CustomEvent('edit-tracks:order-changed', {detail: {moved: true}}));

        expect(document.getElementById('et-undo').disabled).toBe(false);

        // A drag released off the list reports moved: false and leaves nothing.
        rows[0].querySelector('.shared-builder-drag-handle').dispatchEvent(new Event('dragstart', {bubbles: true}));
        document.dispatchEvent(new CustomEvent('edit-tracks:order-changed', {detail: {moved: false}}));

        expect(restoreEditTracksUndo(root)).toBe(true);
        expect([...host.querySelectorAll('.et-track')].map((row) => row.dataset.trackUid)).toEqual(['1', '2', '3']);
        expect(restoreEditTracksUndo(root)).toBe(false);
    });
});

describe('discard confirmation', () => {
    async function settleEditor() {
        document.dispatchEvent(new Event('htmx:afterSettle'));
        await new Promise((resolve) => setTimeout(resolve, 0));
    }

    function mountModal({title = '', original = ''} = {}) {
        document.body.innerHTML = '';
        mountDialog(`<div class="et-file" data-supported="1" data-media-file-id="1">${trackRow({id: 0, uid: '1', type: 'audio', title, original})}</div>`,
            {outside: '<button type="button" id="edit-tracks-save"></button>'});
        // The dialog stands in a backdrop, with the inline builder's view beside it.
        const anchor = document.getElementById('ctx-dialog-anchor');
        const backdrop = Object.assign(document.createElement('div'), {className: 'modal-backdrop'});
        backdrop.append(...anchor.childNodes);
        anchor.append(backdrop);
        anchor.insertAdjacentHTML('beforeend', '<div id="et-builder-view" hidden></div>');
    }

    /** Opens the inline builder on preset 5, edits its name, and goes back to the tracks. */
    async function editInlinePreset() {
        const fetchBefore = globalThis.fetch;
        globalThis.fetch = vi.fn().mockResolvedValueOnce({
            ok: true,
            text: async () => `<section id="track-preset-builder" data-preset-id="5">
                <input id="track-preset-name" value="Preset">
                <form id="track-preset-form"><input name="audio[default][mode]" value="position"></form>
                <div id="track-preset-builder-status"></div>
                <button type="button" data-track-preset-back>Back to tracks</button>
            </section>`,
        });
        await openTrackPresetBuilder(5);
        globalThis.fetch = fetchBefore;
        const name = document.getElementById('track-preset-name');
        name.value = 'Edited preset';
        name.dispatchEvent(new Event('input', {bubbles: true}));
        document.querySelector('[data-track-preset-back]').click();
        expect(document.getElementById('et-builder-view').hidden).toBe(true);
    }

    afterEach(() => {
        vi.mocked(confirmDialog).mockClear();
        vi.mocked(confirmDialog).mockImplementation(() => Promise.resolve(true));
    });

    it('asks to discard when a track is modified', async () => {
        const pending = new Promise(() => {});
        vi.mocked(confirmDialog).mockReturnValueOnce(pending);
        mountModal({title: 'New', original: 'Old'});
        await settleEditor();

        dismissCtxDialog();

        expect(confirmDialog).toHaveBeenCalledOnce();
        expect(confirmDialog.mock.calls[0][0]).toMatchObject({
            title: 'Discard changes?',
            okLabel: 'Discard',
            variant: 'warning',
        });
        expect(document.querySelector('.modal-backdrop')).not.toBeNull();
    });

    it('asks before closing over an unsaved inline preset edit, and Cancel keeps the dialog', async () => {
        mountModal({title: 'Same', original: 'Same'});
        await settleEditor();
        await editInlinePreset();
        vi.mocked(confirmDialog).mockImplementation(() => Promise.resolve(false));

        dismissCtxDialog();
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(confirmDialog).toHaveBeenCalledOnce();
        expect(confirmDialog.mock.calls[0][0]).toEqual({
            title: 'Discard changes?',
            message: 'Closing discards your unsaved tracks preset changes.',
            variant: 'warning',
            okLabel: 'Discard',
        });
        expect(document.querySelector('.modal-backdrop')).not.toBeNull();
        expect(document.getElementById('track-preset-name').value).toBe('Edited preset');
    });

    it('closes Edit tracks over an unsaved inline preset edit once Discard is chosen', async () => {
        mountModal({title: 'Same', original: 'Same'});
        await settleEditor();
        await editInlinePreset();

        dismissCtxDialog();
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(confirmDialog).toHaveBeenCalledOnce();
        expect(document.querySelector('.modal-backdrop')).toBeNull();
    });

    it('names both edits in one question when a track and the inline preset are unsaved', async () => {
        vi.mocked(confirmDialog).mockImplementation(() => Promise.resolve(false));
        mountModal({title: 'New', original: 'Old'});
        await settleEditor();
        await editInlinePreset();

        dismissCtxDialog();
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(confirmDialog).toHaveBeenCalledOnce();
        expect(confirmDialog.mock.calls[0][0].message).toBe('Closing discards your unsaved track edits and tracks preset changes.');
        expect(document.querySelector('.modal-backdrop')).not.toBeNull();
    });

    it('closes without a confirm when nothing is modified', async () => {
        mountModal({title: 'Same', original: 'Same'});
        await settleEditor();

        dismissCtxDialog();
        await Promise.resolve();

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(document.querySelector('.modal-backdrop')).toBeNull();
    });
});

/**
 * Reset returns the dialog to how it opened. The snapshot it restores is taken when the dialog
 * settles, so this boots the dialog through its settle alone, as production does.
 */
describe('reset after the dialog settles', () => {
    async function mountSettledModal() {
        document.body.innerHTML = '';
        mountDialog(`
            <div class="et-file" data-supported="1" data-media-file-id="1">
                ${trackRow({id: 0, uid: '1', type: 'video'})}
                ${trackRow({id: 1, uid: '2', type: 'audio', title: 'English', original: 'English'})}
            </div>`, {outside: `${footerChrome()}
                <button type="button" id="et-undo" disabled></button>
                <button type="button" id="et-reset"></button>`});
        document.dispatchEvent(new Event('htmx:afterSettle'));
        await new Promise((resolve) => setTimeout(resolve, 0));
    }

    const audio = () => document.querySelector('.et-track[data-track-uid="2"]');

    it('restores an edited title and flag and clears the footer counts', async () => {
        await mountSettledModal();
        const title = audio().querySelector('[data-field="title"]');
        const forced = audio().querySelector('[data-field="forced"]');

        title.dispatchEvent(new Event('pointerdown', {bubbles: true}));
        title.value = 'Commentary';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        forced.dispatchEvent(new Event('pointerdown', {bubbles: true}));
        forced.click();

        expect(title.value).toBe('Commentary');
        expect(forced.dataset.editDecision).toBe('on');
        expect(document.getElementById('et-changed-files-count').textContent).toBe('1 changed file');

        document.getElementById('et-reset').click();

        expect(title.value).toBe('English');
        expect(forced.checked).toBe(false);
        expect(forced.dataset.editDecision).toBe('leave');
        expect(document.getElementById('et-changed-files-count').textContent).toBe('0 changed files');
        expect(document.getElementById('et-changed-tracks-count').textContent).toBe('0 changed tracks');
        expect(document.getElementById('et-undo').disabled).toBe(true);
    });
});


it('tags exactly the launched plan rows before closing Edit Tracks', async () => {
    const root = mountRoot(`<div class="et-file" data-supported="1" data-media-file-id="1" data-path="a.mkv" data-container="mkv">${fileHeading()}<div class="et-tracks">${trackRow({id: 0, uid: '1', type: 'audio'})}</div></div>`);
    document.body.insertAdjacentHTML('beforeend', footerChrome() + '<table><tr class="media-row" data-row-id="1"><td class="row-lane"></td></tr><tr class="media-row" data-row-id="2"><td class="row-lane"></td></tr></table>');
    root.querySelector('.et-track').classList.add('is-modified');
    const response = new Response(JSON.stringify({ok: true, job: {job_id: 42}}), {status: 200, headers: {'Content-Type': 'application/json'}});
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(response);
    try {
        await submitEditTracks(document.getElementById('edit-tracks-save'));
        expect(document.querySelector('[data-row-id="1"]').dataset.taskJobId).toBe('42');
        expect(document.querySelector('[data-row-id="1"]').dataset.rowStatus).toBe('queued');
        expect(document.querySelector('[data-row-id="2"]').dataset.rowStatus).toBeUndefined();
    } finally {
        fetchSpy.mockRestore();
    }
});

describe('flag activation state', () => {
    async function mountFlag(source) {
        const row = trackRow({id: 0, uid: 'flag', type: 'audio'})
            .replace(/data-field="(?!keep")(\w+)"/g, `data-field="$1" data-source-state="${source}"`);
        const root = mountRoot(`<div class="et-file" data-supported="1" data-media-file-id="1">${row}</div>`);
        document.body.insertAdjacentHTML('beforeend', footerChrome() + '<button id="et-undo"></button><button id="et-reset"></button>');
        document.dispatchEvent(new Event('htmx:afterSettle'));
        await new Promise((resolve) => setTimeout(resolve, 0));
        return {root, input: root.querySelector('[data-field="forced"]')};
    }

    function assertFlag(input, decision, checked, mixed = false) {
        expect(input.dataset.editDecision).toBe(decision);
        expect(input.checked).toBe(checked);
        expect(input.indeterminate).toBe(mixed);
        expect(input.getAttribute('aria-checked')).toBe(mixed ? 'mixed' : String(checked));
        expect(input.closest('.track-flag').classList.contains('is-on')).toBe(checked);
    }

    it('models checkbox restoration after a canceled click', () => {
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.checked = true;
        document.body.append(input);
        const inside = [];
        input.addEventListener('click', (event) => {
            event.preventDefault();
            input.checked = false;
            inside.push(input.checked);
        });
        input.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        expect(inside).toEqual([false]);
        expect(input.checked).toBe(true);
    });

    it.each(['on', 'off', 'unknown'])('settles every click from a %s source with one change', async (source) => {
        const {input} = await mountFlag(source);
        const change = vi.fn();
        input.addEventListener('change', change);
        const steps = source === 'unknown'
            ? [['on', true], ['off', false], ['leave', false, true]]
            : [[source === 'on' ? 'off' : 'on', source !== 'on'], ['leave', source === 'on']];
        for (let round = 0; round < 2; round++) {
            for (const [decision, checked, mixed] of steps) {
                input.dispatchEvent(new Event('pointerdown', {bubbles: true}));
                const click = new MouseEvent('click', {bubbles: true, cancelable: true});
                input.dispatchEvent(click);
                assertFlag(input, decision, checked, mixed);
                expect(click.defaultPrevented).toBe(false);
            }
        }
        expect(change).toHaveBeenCalledTimes(steps.length * 2);
    });

    it.each(['on', 'off', 'unknown'])('restores a %s flag through Undo and Reset', async (source) => {
        const {root, input} = await mountFlag(source);
        input.dispatchEvent(new Event('pointerdown', {bubbles: true}));
        input.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        expect(restoreEditTracksUndo(root)).toBe(true);
        assertFlag(input, 'leave', source === 'on', source === 'unknown');
        input.dispatchEvent(new Event('pointerdown', {bubbles: true}));
        input.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        document.getElementById('et-reset').click();
        assertFlag(input, 'leave', source === 'on', source === 'unknown');
    });

    it.each(['on', 'off', 'unknown'])('synchronizes flags from a %s source after a preset', async (source) => {
        const {root, input} = await mountFlag(source);
        for (const decision of ['on', 'off', 'leave']) {
            renderCompiledPlan(root, {entries: [{media_file_id: 1, tracks: [{uid: 'flag', source_stream_order: 0, flags: {forced: decision}}]}]});
            syncModifiedTracks(root);
            assertFlag(input, decision, decision === 'on' || (decision === 'leave' && source === 'on'), decision === 'leave' && source === 'unknown');
        }
    });

    it('arms Undo before keyboard Space activates a focused flag', async () => {
        const {root, input} = await mountFlag('off');
        input.focus();
        input.dispatchEvent(new KeyboardEvent('keydown', {key: ' ', bubbles: true}));
        input.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        assertFlag(input, 'on', true);
        expect(restoreEditTracksUndo(root)).toBe(true);
        assertFlag(input, 'leave', false);
    });
});
