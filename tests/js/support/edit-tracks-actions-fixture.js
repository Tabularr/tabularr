/**
 * The Edit tracks dialog the action bar tests mount: two episodes with an English and a
 * Japanese audio track and a subtitle each, the bar, the language list and the title format
 * config, with helpers that select tracks and read the rows, their order and the plan back.
 */
import {getComboboxFromElement} from 'app/combobox';
// The editor's settle handler takes the baseline Reset restores, as main.js loads it in the app.
import 'app/track-editor';
import {fileById, trackByRowId} from 'app/track-editor-model';
import {collectPlan} from 'app/track-editor-rows';
import {applySelection, refreshTrackSelection, shownTrackRows, trackSelection} from 'app/track-editor-selected';
import {checkMany} from 'app/track-editor-selection';
import {drawnRow} from 'app/track-editor-view';
import {mountDialog} from './edit-tracks-dialog.js';

const FLAGS = ['forced', 'default', 'hearing_impaired', 'commentary', 'visual_impaired', 'original', 'enabled'];

const CONFIG = {
    tokens: [{id: 'language_name', label: 'Language name', description: 'Language'}],
    premades: [{name: 'Language name', template: '{language_name}'}],
    saved: [],
    languageNames: {en: 'English', ja: 'Japanese', tl: 'Tagalog', de: 'German'},
};

export function trackRow({uid, id, type = 'audio', language = 'en', title = '', keep = true, flags = {}, codec = 'AAC'}) {
    const flagInputs = FLAGS.map((flag) => {
        const state = flags[flag] || 'off';
        return `<label class="track-flag"><input type="checkbox" data-field="${flag}" data-source-state="${state}"`
            + ` data-edit-decision="leave"${state === 'on' ? ' checked' : ''}></label>`;
    }).join('');
    return `
        <div class="et-track" data-track-id="${id}" data-track-uid="${uid}" data-track-type="${type}" data-channels="2.0">
            <span class="et-select-cell"><label class="et-select"><input type="checkbox" class="et-select-check" data-select></label></span>
            <span class="et-track-label" data-kind-position="1"></span>
            <span class="et-codec">${codec}</span>
            <span class="lang-field"><input type="text" class="lang-field-input" data-field="language" value="${language}" data-original-language="${language}"></span>
            <span class="et-title-cell">
                <input type="text" data-field="title" value="${title}" data-original-title="${title}">
                <button type="button" class="et-title-format" aria-label="Title format"></button>
            </span>
            ${flagInputs}
            <span class="et-status">
                <button type="button" class="et-like-this" aria-haspopup="menu" aria-expanded="false" aria-label="Select similar tracks"></button>
                <label class="et-keep"><input type="checkbox" data-field="keep"${keep ? ' checked' : ''}></label>
            </span>
        </div>`;
}

export function fileHtml(id, rows) {
    return `<div class="et-file" data-supported="1" data-media-file-id="${id}" data-path="/tv/E0${id}.mkv" data-container="mkv">
        <div class="et-file-head"><span class="et-file-name">E0${id}.mkv</span></div>
        <div class="et-tracks">${rows.join('')}</div></div>`;
}

const BAR = `
    <div class="bulk-bar et-actions" id="et-actions" hidden>
        <strong><span data-et-action-count>0</span> selected</strong>
        <button type="button" class="btn btn--sm" data-et-action="language" aria-expanded="false"><span>Language</span><span data-et-action-value></span></button>
        <button type="button" class="btn btn--sm" data-et-action="title" aria-expanded="false"><span>Title</span><span data-et-action-value></span></button>
        <button type="button" class="btn btn--sm" data-et-action="properties" aria-expanded="false"><span>Properties</span></button>
        <button type="button" class="btn btn--sm" data-et-action="move" aria-expanded="false"><span>Move</span></button>
        <button type="button" class="btn btn--sm bulk-bar-danger" data-et-action="remove"><i></i><span data-et-action-label>Remove</span></button>
        <button type="button" class="btn btn--sm btn--icon" data-et-action="clear" aria-label="Clear the selection"></button>
    </div>`;

/** Two episodes: English and Japanese audio and a subtitle each, the second episode's Japanese audio the default. */
export async function mount(files = null) {
    document.body.innerHTML = `<div id="ctx-dialog-anchor"></div>`;
    mountDialog(files ?? fileHtml(1, [
        trackRow({uid: 'a1', id: 1, language: 'en', title: 'English', flags: {default: 'on'}}),
        trackRow({uid: 'a2', id: 2, language: 'ja', title: 'Japanese'}),
        trackRow({uid: 's1', id: 3, type: 'text', language: 'en'}),
    ]) + fileHtml(2, [
        trackRow({uid: 'b1', id: 1, language: 'en', title: 'English'}),
        trackRow({uid: 'b2', id: 2, language: 'ja', title: '', flags: {default: 'on'}}),
        trackRow({uid: 't1', id: 3, type: 'text', language: 'tl'}),
    ]), {
        after: BAR,
        outside: `
            <button type="button" id="et-undo" disabled></button>
            <script type="application/json" id="et-title-format-config" data-lang-names>${JSON.stringify(CONFIG)}</script>
            <template id="et-lang-options" data-lang-options>
                <button type="button" class="menu-item lang-field-opt" data-value="de">DE (German)</button>
                <button type="button" class="menu-item lang-field-opt" data-value="en">EN (English)</button>
                <button type="button" class="menu-item lang-field-opt" data-value="ja">JA (Japanese)</button>
                <button type="button" class="menu-item lang-field-opt" data-value="tl">TL (Tagalog)</button>
            </template>`,
    });
    document.dispatchEvent(new Event('htmx:afterSettle'));
    await new Promise((resolve) => setTimeout(resolve, 0));
}

/** The record of the track with this uid, in any file. @param {string} uid */
export const trackOf = (uid) => shownTrackRows().map((described) => trackByRowId(described.rowId)).find((track) => track?.uid === uid)
    ?? [1, 2, 3].flatMap((id) => fileById(String(id))?.tracks ?? []).find((track) => track.uid === uid);

export const row = (uid) => drawnRow(trackOf(uid));
export const field = (uid, name) => row(uid).querySelector(`[data-field="${name}"]`);
export const bar = () => document.getElementById('et-actions');
export const action = (kind) => bar().querySelector(`[data-et-action="${kind}"]`);
export const valueOf = (kind) => action(kind).querySelector('[data-et-action-value]').textContent;
export const panel = () => document.getElementById('et-action-panel');
export const languages = () => document.getElementById('et-action-languages');
export const moveMenu = () => document.getElementById('et-action-move');
/** The track uids of one file, in display order. @param {number} fileId */
export const order = (fileId) => fileById(String(fileId)).tracks.map((track) => track.uid);
/** The uids collectPlan() sends for one file, in order. @param {number} fileId */
export const planOrder = (fileId) => collectPlan().entries
    .find((entry) => entry.media_file_id === fileId)?.tracks.map((track) => track.uid);
export const toastEl = () => document.querySelector('.toast');
export const planTrack = (fileId, uid) => collectPlan().entries
    .find((entry) => entry.media_file_id === fileId)?.tracks.find((track) => track.uid === uid);

/** Selects the given tracks, as checking them would. @param {...string} uids */
export function select(...uids) {
    refreshTrackSelection();
    const ids = shownTrackRows().filter((described) => uids.includes(trackByRowId(described.rowId)?.uid)).map((described) => described.rowId);
    applySelection(checkMany(trackSelection(), ids, true));
}

/** Picks a format in the Title popover's picker. @param {string} value */
export const pickFormat = (value) => getComboboxFromElement(panel().querySelector('[data-et-title-format-combo]')).setValue(value);

/** @param {Element} el */
export const press = (el) => {
    el.dispatchEvent(new Event('pointerdown', {bubbles: true}));
    el.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
};
