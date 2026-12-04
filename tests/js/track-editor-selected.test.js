/**
 * Tests for track-editor-selected.js, the selection the Edit tracks dialog holds.
 *
 * Mirrors: web/assets/js/app/track-editor-selected.js
 * Rows are described from their controls, check marks follow the selection, the file search drops
 * hidden files' tracks, and the selection is mirrored onto every box, heading and the tally.
 */
import {afterEach, describe, expect, it} from 'vitest';
import {
    SELECTION_CHANGED,
    applySelection,
    clearTrackSelection,
    selectedTrackRows,
    shownTrackRows,
    trackSelection,
} from 'app/track-editor-selected';
import {filterTrackFiles} from 'app/track-editor-filter';
import {pick, toggleChip, emptyQuery} from 'app/track-editor-selection';
import {trackByRowId} from 'app/track-editor-model';
import {mountDialog} from './support/edit-tracks-dialog.js';

const FLAGS = ['forced', 'default', 'hearing_impaired', 'commentary', 'visual_impaired', 'original', 'enabled'];

function trackRow({uid, type, codec = 'AAC', channels = '', language = 'en', title = '', keep = true, flags = {}}) {
    const flagInputs = FLAGS.map((flag) => {
        const state = flags[flag] || 'off';
        return `<input type="checkbox" data-field="${flag}" data-source-state="${state}">`;
    }).join('');
    return `
        <div class="et-track" data-track-id="${uid}" data-track-uid="${uid}" data-track-type="${type}" data-channels="${channels}">
            <span class="et-select-cell"><label class="et-select"><input type="checkbox" class="et-select-check" data-select></label></span>
            <span class="et-track-name"><span class="et-track-label"></span></span>
            <span class="et-codec">${codec}</span>
            <input type="text" data-field="language" value="${language}">
            <input type="text" data-field="title" value="${title}">
            ${flagInputs}
            <span class="et-status"><label class="et-keep"><input type="checkbox" data-field="keep"${keep ? ' checked' : ''}></label></span>
        </div>`;
}

function fileHtml(id, path, rows) {
    return `
        <div class="et-file" data-supported="1" data-media-file-id="${id}" data-path="${path}">
            <div class="et-file-head"><span class="et-file-meta">
                <label class="et-select et-select--file"><input type="checkbox" class="et-select-check" data-select-file></label>
                <span class="et-file-name">${path}</span>
                <span class="et-file-selected" hidden></span>
            </span></div>
            <div class="et-tracks">${rows.join('')}</div>
        </div>`;
}

/** The dialog with two files: an English 5.1 and an English stereo track in the first. */
async function mount(files = null) {
    document.body.innerHTML = '';
    mountDialog(files ?? fileHtml(1, '/tv/Show S01E01.mkv', [
        trackRow({uid: 'v1', type: 'video', codec: 'HEVC'}),
        trackRow({uid: 'a1', type: 'audio', codec: 'E-AC-3', channels: '5.1', flags: {default: 'on'}}),
        trackRow({uid: 'a2', type: 'audio', codec: 'AAC', channels: '2.0'}),
        trackRow({uid: 's1', type: 'text', codec: 'SRT', flags: {forced: 'unknown'}}),
    ]) + fileHtml(2, '/tv/Show S01E02.mkv', [
        trackRow({uid: 'v2', type: 'video', codec: 'HEVC'}),
        trackRow({uid: 'a3', type: 'audio', codec: 'AAC', channels: '2.0', language: 'ja'}),
        trackRow({uid: 's2', type: 'text', codec: 'SRT', keep: false}),
    ]), {
        before: '<div class="et-colheader"><label class="et-select et-select--all"><input type="checkbox" class="et-select-check" data-select-all></label></div>',
        outside: `
            <input type="search" id="et-file-search">
            <input type="checkbox" id="et-supported-only">
            <section id="et-selector">
                <span id="et-selector-tally"></span>
                <button type="button" id="et-selector-clear" hidden>Clear</button>
                <div id="et-selector-guide" hidden></div>
                <div id="et-selector-hint"></div>
            </section>`,
    });
    document.dispatchEvent(new Event('htmx:afterSwap'));
}

const box = (uid) => document.querySelector(`.et-track[data-track-uid="${uid}"] .et-select-check`);
const checkRow = (uid, init = {}) => box(uid).dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, ...init}));
const selected = () => selectedTrackRows({includeUnkept: true}).map((track) => track.uid);
const uidOf = (rowId) => trackByRowId(rowId)?.uid;
const tally = () => document.getElementById('et-selector-tally').textContent;
const query = (...chips) => chips.reduce((next, [facet, value]) => toggleChip(next, facet, value, shownTrackRows()), emptyQuery());

afterEach(() => {
    document.body.innerHTML = '';
    clearTrackSelection();
});

describe('describing the shown rows', () => {
    it('numbers each kept track within its type and file, and reads every control', async () => {
        await mount();
        const rows = shownTrackRows();

        expect(rows.map((row) => [uidOf(row.rowId), row.type, row.place])).toEqual([
            ['v1', 'video', 1], ['a1', 'audio', 1], ['a2', 'audio', 2], ['s1', 'text', 1],
            ['v2', 'video', 1], ['a3', 'audio', 1], ['s2', 'text', null],
        ]);
        const englishSurround = rows[1];
        expect(englishSurround).toMatchObject({fileId: '1', language: 'en', codec: 'E-AC-3', channels: '5.1', removed: false});
        expect(englishSurround.flags.default).toBe('on');
        expect(englishSurround.flags.forced).toBe('off');
        expect(rows[3].flags.forced).toBe('unknown');
        expect(rows[6].removed).toBe(true);
    });

    it('leaves out the rows of a file the search hides', async () => {
        await mount();
        document.getElementById('et-file-search').value = 'E02';
        filterTrackFiles();

        expect(shownTrackRows().map((row) => row.fileId)).toEqual(['2', '2', '2']);
    });
});

describe('checking rows by hand', () => {
    it('adds one track, turns the query off and shows the guide', async () => {
        await mount();
        applySelection(pick(shownTrackRows(), query(['type', 'audio'])));
        expect(selected()).toEqual(['a1', 'a2', 'a3']);

        checkRow('s1');

        expect(selected()).toEqual(['a1', 'a2', 's1', 'a3']);
        expect(trackSelection().query).toBeNull();
        expect(trackSelection().byHand).toBe(true);
        expect(document.getElementById('et-selector-guide').hidden).toBe(false);
        expect(document.getElementById('et-selector-hint').hidden).toBe(true);
    });

    it('removes a checked track on a second tick', async () => {
        await mount();
        checkRow('a1');
        checkRow('a1');

        expect(selected()).toEqual([]);
        expect(trackSelection().byHand).toBe(false);
        expect(document.getElementById('et-selector-guide').hidden).toBe(true);
        expect(document.getElementById('et-selector-hint').hidden).toBe(false);
    });

    it('checks every track from the last checked one with Shift', async () => {
        await mount();
        checkRow('a2');
        checkRow('a3', {shiftKey: true});

        expect(selected()).toEqual(['a2', 's1', 'v2', 'a3']);
    });

    it('checks a whole file from its heading box', async () => {
        await mount();
        document.querySelector('.et-file[data-media-file-id="2"] [data-select-file]').click();

        expect(selected()).toEqual(['v2', 'a3', 's2']);
        const labels = [...document.querySelectorAll('.et-file-selected')];
        expect(labels.map((label) => [label.hidden, label.textContent])).toEqual([[true, '0 selected'], [false, '3 selected']]);
    });

    it('selects every shown track from the header box and clears them on a second click', async () => {
        await mount();
        const all = document.querySelector('[data-select-all]');
        all.click();
        expect(selected()).toHaveLength(7);

        all.click();
        expect(selected()).toEqual([]);
        expect(trackSelection().byHand).toBe(false);
    });
});

describe('mirroring the selection', () => {
    it('checks the boxes, marks the rows and counts each file', async () => {
        await mount();
        checkRow('a1');
        checkRow('a3');

        expect(box('a1').checked).toBe(true);
        expect(box('a2').checked).toBe(false);
        expect(document.querySelector('[data-track-uid="a1"]').classList.contains('is-selected')).toBe(true);
        const labels = [...document.querySelectorAll('.et-file-selected')];
        expect(labels.map((label) => [label.hidden, label.textContent])).toEqual([[false, '1 selected'], [false, '1 selected']]);
        const fileBox = document.querySelector('.et-file[data-media-file-id="1"] [data-select-file]');
        expect([fileBox.checked, fileBox.indeterminate]).toEqual([false, true]);
        const all = document.querySelector('[data-select-all]');
        expect([all.checked, all.indeterminate]).toEqual([false, true]);
        expect(tally()).toBe('2 tracks in 2 files');
        expect(document.getElementById('et-selector-clear').hidden).toBe(false);
    });

    it('says when the chips match no track', async () => {
        await mount();
        applySelection(pick(shownTrackRows(), query(['type', 'video'], ['language', 'ja'])));

        expect(selected()).toEqual([]);
        expect(tally()).toBe('No track matches these chips');
        expect(document.getElementById('et-selector-clear').hidden).toBe(false);
    });

    it('announces every change', async () => {
        await mount();
        let announced = 0;
        const listener = () => { announced++; };
        document.addEventListener(SELECTION_CHANGED, listener);
        checkRow('a1');
        clearTrackSelection();
        document.removeEventListener(SELECTION_CHANGED, listener);

        expect(announced).toBe(2);
        expect(tally()).toBe('No tracks selected');
    });
});

describe('the selection after the rows change', () => {
    it('keeps the tracks and drops the query once an edit takes a track out of it', async () => {
        await mount();
        applySelection(pick(shownTrackRows(), query(['language', 'ja'])));
        const language = document.querySelector('[data-track-uid="a3"] [data-field="language"]');
        language.value = 'de';
        language.dispatchEvent(new Event('input', {bubbles: true}));

        expect(selected()).toEqual(['a3']);
        expect(trackSelection().query).toBeNull();
        expect(trackSelection().byHand).toBe(false);
    });

    it('selects again among the shown files while a query is on', async () => {
        await mount();
        applySelection(pick(shownTrackRows(), query(['type', 'audio'])));
        document.getElementById('et-file-search').value = 'E02';
        filterTrackFiles();
        expect(selected()).toEqual(['a3']);

        document.getElementById('et-file-search').value = '';
        filterTrackFiles();
        expect(selected()).toEqual(['a1', 'a2', 'a3']);
        expect(tally()).toBe('3 tracks in 2 files');
    });

    it('drops the hand-checked tracks of a hidden file for good', async () => {
        await mount();
        checkRow('a1');
        checkRow('a3');
        document.getElementById('et-file-search').value = 'E02';
        filterTrackFiles();
        document.getElementById('et-file-search').value = '';
        filterTrackFiles();

        expect(selected()).toEqual(['a3']);
        expect(box('a1').checked).toBe(false);
    });

    it('leaves a removed track out unless the caller asks for it', async () => {
        await mount();
        checkRow('s2');
        checkRow('a3');

        expect(selectedTrackRows().map((track) => track.uid)).toEqual(['a3']);
        expect(selected()).toEqual(['a3', 's2']);
    });

    it('starts a fresh dialog with nothing selected', async () => {
        await mount();
        checkRow('a1');
        await mount();

        expect(selected()).toEqual([]);
        expect(trackSelection().query).toBeNull();
    });
});

describe('a file with 20 tracks', () => {
    it('numbers all 20 subtitles and checks a range across them', async () => {
        const subtitles = Array.from({length: 20}, (_, index) => trackRow({uid: 's' + (index + 1), type: 'text', codec: 'SRT'}));
        await mount(fileHtml(1, '/tv/Many.mkv', subtitles));

        expect(shownTrackRows().map((row) => row.place)).toEqual(Array.from({length: 20}, (_, index) => index + 1));
        checkRow('s5');
        checkRow('s20', {shiftKey: true});
        expect(selected()).toHaveLength(16);
    });
});

describe('a swap elsewhere on the page', () => {
    it('reads an untouched unknown flag before the editor initializes its checkbox', async () => {
        await mount();
        const flag = document.querySelector('[data-track-uid="s1"] [data-field="forced"]');
        flag.dataset.sourceState = 'unknown';
        const modal = document.querySelector('.et-modal');
        modal.replaceWith(modal.cloneNode(true));
        document.dispatchEvent(new Event('htmx:afterSwap'));

        expect(shownTrackRows().find((row) => uidOf(row.rowId) === 's1').flags.forced).toBe('unknown');
    });

    /** Counts the selection announcements one swap on `target` produces. */
    function announcementsAfterSwap(target) {
        let count = 0;
        const onChange = () => { count++; };
        document.addEventListener(SELECTION_CHANGED, onChange);
        target.dispatchEvent(new Event('htmx:afterSwap', {bubbles: true}));
        document.removeEventListener(SELECTION_CHANGED, onChange);
        return count;
    }

    it('leaves the dialog alone when the swap is outside it', async () => {
        await mount();
        const outside = document.createElement('span');
        document.body.append(outside);

        expect(announcementsAfterSwap(outside)).toBe(0);
    });

    it('leaves the track list alone when the swap is inside the inline preset builder', async () => {
        await mount();
        const builder = document.createElement('div');
        builder.id = 'et-builder-view';
        builder.innerHTML = '<form id="track-preset-form"></form>';
        document.querySelector('.et-modal').append(builder);

        expect(announcementsAfterSwap(document.getElementById('track-preset-form'))).toBe(0);
    });

    it('refreshes the selection when the swap is inside the dialog', async () => {
        await mount();

        expect(announcementsAfterSwap(document.getElementById('et-selector-tally'))).toBe(1);
    });
});
