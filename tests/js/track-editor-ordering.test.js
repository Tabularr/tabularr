/**
 * Dragging in Edit Tracks starts only from the handle and previews the exact
 * insertion edge before the DOM order changes.
 */

import {expect, it} from 'vitest';
import 'app/track-editor';
import {installTrackOrdering, trackLabel, trackLabelTooltip} from 'app/track-editor-ordering';
import {batchEditorMutation} from 'app/track-editor-batch';
import {fileById} from 'app/track-editor-model';
import {fileView, mountDialog, trackView} from './support/edit-tracks-dialog.js';

/**
 * These listeners live on document.body, so every dragstart on the page reaches
 * them. main.js imports app/track-editor on every page, so "the page" is the
 * whole app: the column/filter/style preset builders, the track preset builder,
 * the task option list, the Edit Tracks preset chips, plain text drags.
 *
 * An unscoped preventDefault() here refused the drag session for all of them.
 * A builder row took its own is-dragging class from its own handler and then
 * never saw a drop or a dragend, because no drag had been allowed to start.
 * Every per-builder drag test still passed: they dispatch synthetic events
 * straight at their own container and never load this module.
 */

function dragEvent(type, {clientY = 0, dataTransfer = null} = {}) {
    const event = new Event(type, {bubbles: true, cancelable: true});
    Object.defineProperty(event, 'clientY', {value: clientY});
    Object.defineProperty(event, 'dataTransfer', {value: dataTransfer});
    return event;
}

it('names a track by a letter for its type and its place among that type', () => {
    expect(trackLabel('video', 1)).toBe('V1');
    expect(trackLabel('audio', 2)).toBe('A2');
    expect(trackLabel('text', 20)).toBe('S20');
    expect(trackLabelTooltip('text', 3)).toBe('Subtitle track 3');
    expect(trackLabelTooltip('audio', 1)).toBe('Audio track 1');
});

it('relabels after a batch of keep changes and at once after a hand change', () => {
    document.body.innerHTML = '';
    const root = mountDialog([fileView({id: 1, tracks: ['video', 'audio', 'audio', 'text']
        .map((type, index) => trackView({id: index, uid: `t${index}`, type}))})]);
    installTrackOrdering();
    const keeps = [...root.querySelectorAll('[data-field="keep"]')];
    const labels = () => [...root.querySelectorAll('.et-track-label')].map((label) => label.textContent);

    batchEditorMutation(() => {
        keeps.slice(1, 3).forEach((keep) => {
            keep.checked = false;
            keep.dispatchEvent(new Event('change', {bubbles: true}));
        });
        expect(labels()).toEqual(['V1', 'A1', 'A2', 'S1']);
    });
    expect(labels()).toEqual(['V1', '', '', 'S1']);

    keeps[1].checked = true;
    keeps[1].dispatchEvent(new Event('change', {bubbles: true}));
    expect(labels()).toEqual(['V1', 'A1', '', 'S1']);
});

it('protects input text selection and shows an insertion line until drop', () => {
    document.body.innerHTML = '';
    mountDialog([fileView({id: 1, tracks: ['one', 'two', 'three'].map((uid, index) => trackView({id: index, uid, title: uid}))})]);
    installTrackOrdering();

    const rows = [...document.querySelectorAll('.et-track')];
    const inputDrag = dragEvent('dragstart');
    rows[0].querySelector('[data-field="title"]').dispatchEvent(inputDrag);

    expect(inputDrag.defaultPrevented).toBe(true);
    expect(rows[0].classList.contains('et-dragging')).toBe(false);

    const transfer = {effectAllowed: '', dropEffect: '', setData() {}};
    rows[0].querySelector('.shared-builder-drag-handle')
        .dispatchEvent(dragEvent('dragstart', {dataTransfer: transfer}));
    rows[1].getBoundingClientRect = () => ({top: 0, height: 40});
    rows[1].dispatchEvent(dragEvent('dragover', {clientY: 30, dataTransfer: transfer}));

    expect(rows[1].classList.contains('is-drag-over-after')).toBe(true);
    expect([...document.querySelectorAll('.et-track')].map((row) => row.dataset.trackUid))
        .toEqual(['one', 'two', 'three']);

    rows[1].dispatchEvent(dragEvent('drop', {clientY: 30, dataTransfer: transfer}));
    rows[0].querySelector('.shared-builder-drag-handle').dispatchEvent(dragEvent('dragend'));

    expect([...document.querySelectorAll('.et-track')].map((row) => row.dataset.trackUid))
        .toEqual(['two', 'one', 'three']);
    expect(fileById('1').tracks.map((track) => track.uid)).toEqual(['two', 'one', 'three']);
    expect(document.querySelector('.is-drag-over-before, .is-drag-over-after')).toBeNull();
    expect(document.querySelector('.et-dragging')).toBeNull();
});

it('leaves drags that start outside the Edit Tracks modal alone', () => {
    document.body.innerHTML = `
        <div id="column-builder-rows">
            <div class="column-builder-row shared-builder-row" data-row-index="0">
                <button class="shared-builder-drag-handle" draggable="true"></button>
                <input type="text" value="label">
            </div>
        </div>
        <ol id="et-active-presets">
            <li class="et-active-presets__item" draggable="true" data-preset-id="p1"></li>
        </ol>
        <span id="plain-text">selectable text</span>
        <div id="edit-tracks-root"></div>`;
    installTrackOrdering();

    // A preset builder's handle: same .shared-builder-drag-handle[draggable]
    // selector this module matches on, but not inside #edit-tracks-root.
    const builderHandle = dragEvent('dragstart', {dataTransfer: {effectAllowed: '', setData() {}}});
    document.querySelector('#column-builder-rows .shared-builder-drag-handle').dispatchEvent(builderHandle);
    expect(builderHandle.defaultPrevented).toBe(false);

    // The Edit Tracks preset chips sit above #edit-tracks-root, not inside it.
    const chipDrag = dragEvent('dragstart');
    document.querySelector('.et-active-presets__item').dispatchEvent(chipDrag);
    expect(chipDrag.defaultPrevented).toBe(false);

    // And an ordinary browser drag of page content.
    const textDrag = dragEvent('dragstart');
    document.getElementById('plain-text').dispatchEvent(textDrag);
    expect(textDrag.defaultPrevented).toBe(false);

    // None of them registered as a track drag, so a later dragover is inert.
    expect(document.querySelector('.et-dragging')).toBeNull();
});
