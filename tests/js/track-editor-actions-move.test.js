/**
 * Tests for track-editor-actions-move.js, the Move menu of the Edit tracks action bar.
 *
 * Mirrors: web/assets/js/app/track-editor-actions-move.js
 * The order each move leaves, First, Up one, Down one, Last and Swap Places driven through the
 * bar, what the menu says about files already in place, and that each move sends the plan a
 * drag of the same tracks sends, as one Undo step.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it} from 'vitest';
import {closeSurface} from 'app/track-editor-actions';
import {movedOrder} from 'app/track-editor-actions-move';
import {undoEditTracks} from 'app/track-editor-history';
import {installTrackOrdering} from 'app/track-editor-ordering';
import {collectPlan} from 'app/track-editor-rows';
import {applyManualOverrides} from 'app/track-editor-state';
import {clearTrackSelection} from 'app/track-editor-selected';
import {action, fileHtml, mount, moveMenu, order, planOrder, press, row, select, toastEl, trackRow} from './support/edit-tracks-actions-fixture.js';

const root = () => document.getElementById('edit-tracks-root');
const item = (move) => moveMenu().querySelector(move === 'swap' ? '[data-et-swap]' : `[data-et-move="${move}"]`);
const note = (move) => item(move).querySelector('.menu-item-description')?.textContent ?? '';
const label = (uid) => row(uid).querySelector('.et-track-label').textContent;
/** The newest toast's text. A dismissed toast stays in the page while it fades. */
const toastText = () => [...document.querySelectorAll('.toast:not(.toast--leaving) .toast__msg')].pop()?.textContent;

/** Opens the Move menu and picks one entry. @param {string} move */
function pickMove(move) {
    press(action('move'));
    press(item(move));
}

/** @param {string} type @param {Object} [init] */
function dragEvent(type, init = {}) {
    const event = new Event(type, {bubbles: true, cancelable: true});
    Object.defineProperty(event, 'clientY', {value: init.clientY ?? 0});
    Object.defineProperty(event, 'dataTransfer', {value: null});
    return event;
}

/** Drags one track by its handle onto the top edge of another, as a hand does. @param {string} uid @param {string} ontoUid */
function dragAbove(uid, ontoUid) {
    const handle = document.createElement('span');
    handle.className = 'shared-builder-drag-handle';
    handle.setAttribute('draggable', 'true');
    row(uid).prepend(handle);
    handle.dispatchEvent(dragEvent('dragstart'));
    row(ontoUid).dispatchEvent(dragEvent('dragover'));
    row(ontoUid).dispatchEvent(dragEvent('drop'));
    handle.dispatchEvent(dragEvent('dragend'));
    handle.remove();
}

/** @param {string|null} [files] */
async function mountLabeled(files = null) {
    await mount(files);
}

beforeAll(() => {
    installTrackOrdering();
});

beforeEach(async () => {
    await mountLabeled();
});

afterEach(() => {
    closeSurface(false);
    clearTrackSelection();
    document.body.innerHTML = '';
});

describe('the order a move leaves', () => {
    it('puts the selected tracks first or last, keeping their own order', () => {
        expect(movedOrder([false, true, false, true], 'first')).toEqual([1, 3, 0, 2]);
        expect(movedOrder([true, false, true, false], 'last')).toEqual([1, 3, 0, 2]);
    });

    it('moves each selected block one place and leaves a block already at the edge', () => {
        expect(movedOrder([false, true, true], 'up')).toEqual([1, 2, 0]);
        expect(movedOrder([true, false, true], 'up')).toEqual([0, 2, 1]);
        expect(movedOrder([true, true, false], 'up')).toEqual([0, 1, 2]);
        expect(movedOrder([true, true, false], 'down')).toEqual([2, 0, 1]);
        expect(movedOrder([true, false, true], 'down')).toEqual([1, 0, 2]);
        expect(movedOrder([false, true, true], 'down')).toEqual([0, 1, 2]);
    });
});

describe('Move', () => {
    it('makes the selected tracks first in every file and sends the plan a drag sends', () => {
        select('a2', 'b2');
        pickMove('first');

        expect(order(1)).toEqual(['a2', 'a1', 's1']);
        expect(order(2)).toEqual(['b2', 'b1', 't1']);
        expect(planOrder(1)).toEqual(['a2', 'a1', 's1']);
        expect(label('a2')).toBe('A2 → A1');
        expect(label('a1')).toBe('A1 → A2');
        expect(moveMenu().hidden).toBe(true);
        expect(toastText()).toBe('Moved 2 tracks first');
        const moved = collectPlan(root());

        undoEditTracks();
        expect(order(1)).toEqual(['a1', 'a2', 's1']);
        dragAbove('a2', 'a1');
        dragAbove('b2', 'b1');
        expect(collectPlan(root())).toEqual(moved);
    });

    it('keeps the tracks of other types and a removed track in their places', async () => {
        await mountLabeled(fileHtml(1, [
            trackRow({uid: 'a1', id: 1}),
            trackRow({uid: 's1', id: 2, type: 'text'}),
            trackRow({uid: 'a2', id: 3}),
            trackRow({uid: 'a3', id: 4, keep: false}),
            trackRow({uid: 'a4', id: 5}),
        ]));
        select('a4');
        pickMove('first');

        expect(order(1)).toEqual(['a4', 's1', 'a1', 'a3', 'a2']);
        expect(planOrder(1)).toEqual(['a4', 's1', 'a1', 'a2']);
    });

    it('moves up one and down one within the type', async () => {
        await mountLabeled(fileHtml(1, [
            trackRow({uid: 'a1', id: 1}),
            trackRow({uid: 'a2', id: 2}),
            trackRow({uid: 'a3', id: 3}),
            trackRow({uid: 's1', id: 4, type: 'text'}),
        ]));
        select('a3');
        pickMove('up');
        expect(order(1)).toEqual(['a1', 'a3', 'a2', 's1']);
        expect(toastText()).toBe('Moved 1 track up one');

        pickMove('up');
        expect(order(1)).toEqual(['a3', 'a1', 'a2', 's1']);

        pickMove('down');
        expect(order(1)).toEqual(['a1', 'a3', 'a2', 's1']);
        pickMove('last');
        expect(order(1)).toEqual(['a1', 'a2', 'a3', 's1']);
        expect(toastText()).toBe('Moved 1 track last');
    });

    it('says in how many files the tracks are there already', () => {
        select('a1', 'b2');
        press(action('move'));

        expect(note('first')).toBe('Already first in 1 of 2 files');
        expect(note('up')).toBe('Already first in 1 of 2 files');
        expect(note('down')).toBe('Already last in 1 of 2 files');
        expect(note('last')).toBe('Already last in 1 of 2 files');
        expect(item('first').disabled).toBe(false);
    });

    it('turns off a move every file already has', () => {
        select('a1', 'b1');
        press(action('move'));

        expect(item('first').disabled).toBe(true);
        expect(item('up').disabled).toBe(true);
        expect(note('first')).toBe('Already first in every file');
        expect(item('last').disabled).toBe(false);
        expect(note('last')).toBe('');
        expect(item('last').classList.contains('menu-item--described')).toBe(false);
    });

    it('keeps the order for a preset applied afterwards, as a drag does', () => {
        select('a2', 'b2');
        pickMove('first');
        const compiled = {entries: [{media_file_id: 1, tracks: ['a1', 'a2', 's1'].map((uid) => ({uid}))}]};

        expect(applyManualOverrides(compiled, root()).entries[0].tracks.map((track) => track.uid)).toEqual(['a2', 'a1', 's1']);
    });

    it('is one Undo step, which the toast takes back', () => {
        select('a2', 'b2');
        pickMove('first');
        toastEl().querySelector('.toast__action').click();

        expect(order(1)).toEqual(['a1', 'a2', 's1']);
        expect(order(2)).toEqual(['b1', 'b2', 't1']);
    });

    it('turns off while every selected track is marked for removal', () => {
        select('a2');
        press(action('remove'));

        expect(action('move').disabled).toBe(true);
    });
});

describe('Swap Places', () => {
    it('trades the two selected tracks in each file and sends the plan a drag sends', () => {
        select('a1', 'a2', 'b1', 'b2');
        press(action('move'));
        expect(item('swap').disabled).toBe(false);
        expect(note('swap')).toBe('A1 and A2 trade places in each of 2 files');

        press(item('swap'));
        expect(order(1)).toEqual(['a2', 'a1', 's1']);
        expect(order(2)).toEqual(['b2', 'b1', 't1']);
        expect(toastText()).toBe('Swapped \u2068A1 and A2\u2069 in 2 files');
        const swapped = collectPlan(root());

        undoEditTracks();
        dragAbove('a2', 'a1');
        dragAbove('b2', 'b1');
        expect(collectPlan(root())).toEqual(swapped);
    });

    it('is off unless each file holds two selected tracks of one type', () => {
        select('a1', 'a2', 'b1');
        press(action('move'));
        expect(item('swap').disabled).toBe(true);
        expect(note('swap')).toBe('Select two tracks of one type in each file');
        closeSurface(false);
        clearTrackSelection();

        select('a2', 's1');
        press(action('move'));
        expect(item('swap').disabled).toBe(true);
    });

    it('names the tracks only where every file swaps the same two', async () => {
        await mountLabeled(fileHtml(1, [
            trackRow({uid: 'a1', id: 1}),
            trackRow({uid: 'a2', id: 2}),
            trackRow({uid: 'a3', id: 3}),
        ]) + fileHtml(2, [
            trackRow({uid: 'b1', id: 1}),
            trackRow({uid: 'b2', id: 2}),
            trackRow({uid: 'b3', id: 3}),
        ]));
        select('a1', 'a2', 'b2', 'b3');
        press(action('move'));
        expect(note('swap')).toBe('The two tracks trade places in each of 2 files');

        press(item('swap'));
        expect(order(1)).toEqual(['a2', 'a1', 'a3']);
        expect(order(2)).toEqual(['b1', 'b3', 'b2']);
        expect(toastText()).toBe('Swapped two tracks in 2 files');
    });

    it('drops "in each file" for one file', () => {
        select('a1', 'a2');
        press(action('move'));

        expect(note('swap')).toBe('A1 and A2 trade places');
    });
});
