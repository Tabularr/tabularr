/**
 * Tests for track-editor-actions-flags.js, the Flags popover of the Edit tracks action bar.
 *
 * Mirrors: web/assets/js/app/track-editor-actions-flags.js
 * The flag counts, Default on with its box, no decision for a value a track already holds,
 * and what the toast says.
 */
import {afterEach, beforeEach, describe, expect, it} from 'vitest';
import {closeSurface} from 'app/track-editor-actions';
import {flagsMessage} from 'app/track-editor-actions-flags';
import {repaintDrawn} from 'app/track-editor-view';
import {syncModifiedTracks} from 'app/track-editor-modified';
import {clearTrackSelection} from 'app/track-editor-selected';
import {action, field, mount, panel, planTrack, press, select, toastEl, trackOf} from './support/edit-tracks-actions-fixture.js';

beforeEach(async () => {
    await mount();
});

afterEach(() => {
    closeSurface(false);
    clearTrackSelection();
    document.body.innerHTML = '';
});

describe('Flags', () => {
    it('lists Enabled first, then Forced and Default, as the rows do', () => {
        select('a1', 'a2', 'b2');
        press(action('properties'));

        expect(panel().querySelector('.menu-heading').textContent).toBe('Flags of 3 tracks');
        expect([...new Set([...panel().querySelectorAll('[data-et-flag]')].map((flag) => flag.getAttribute('data-et-flag')))])
            .toEqual(['enabled', 'forced', 'default', 'hearing_impaired', 'commentary', 'visual_impaired', 'original']);
        expect(panel().querySelector('[data-et-flags-set]').textContent).toBe('Set Flags');
    });

    it('names each flag in full, as the flags of a track do', () => {
        select('a1');
        press(action('properties'));

        expect([...panel().querySelectorAll('.segmented-control[role="group"]')].map((group) => group.getAttribute('aria-label')))
            .toEqual(['Enabled', 'Forced', 'Default', 'Hearing Impaired (SDH)', 'Commentary', 'Visually Impaired (AD)', 'Original']);
    });

    it('counts each flag among the selected tracks', () => {
        select('a1', 'a2', 'b2');
        press(action('properties'));
        const state = (fieldName) => panel().querySelector(`[data-et-flag="${fieldName}"]`)
            .closest('.et-action-flag').querySelector('.et-action-flag-state').textContent;

        expect(state('default')).toBe('2 of 3');
        expect(state('forced')).toBe('none');
        expect(panel().querySelector('[data-et-flags-set]').disabled).toBe(true);
    });

    it('turns Default on and off on the other tracks of that type in each file', () => {
        select('a2');
        press(action('properties'));
        press(panel().querySelector('[data-et-flag="default"][data-et-flag-choice="on"]'));
        expect(panel().querySelector('[data-et-default-others]').checked).toBe(true);
        press(panel().querySelector('[data-et-flags-set]'));

        expect(field('a2', 'default').checked).toBe(true);
        expect(field('a1', 'default').checked).toBe(false);
        expect(field('b2', 'default').checked).toBe(true);
        expect(planTrack(1, 'a2').flags.default).toBe('on');
        expect(planTrack(1, 'a1').flags.default).toBe('off');
        expect(planTrack(1, 's1').flags.default).toBe('leave');
        expect(toastEl().querySelector('.toast__msg').textContent)
            .toBe('Turned Default on for 1 track, and Default off for 1 other track');
    });

    it('never turns Default off on a track the selection gives it to', () => {
        select('a1', 'a2');
        press(action('properties'));
        press(panel().querySelector('[data-et-flag="default"][data-et-flag-choice="on"]'));
        press(panel().querySelector('[data-et-flags-set]'));

        expect(field('a1', 'default').checked).toBe(true);
        expect(field('a2', 'default').checked).toBe(true);
        expect(planTrack(1, 'a1').flags.default).toBe('leave');
        expect(planTrack(1, 'a2').flags.default).toBe('on');
    });

    it('leaves the other tracks alone when the box is unchecked', () => {
        select('a2');
        press(action('properties'));
        press(panel().querySelector('[data-et-flag="default"][data-et-flag-choice="on"]'));
        const others = panel().querySelector('[data-et-default-others]');
        others.checked = false;
        others.dispatchEvent(new Event('change', {bubbles: true}));
        press(panel().querySelector('[data-et-flags-set]'));

        expect(field('a1', 'default').checked).toBe(true);
        expect(planTrack(1, 'a1').flags.default).toBe('leave');
    });

    it('takes no decision on a track already holding the value, as a hand click cannot', () => {
        select('a1', 'a2');
        press(action('properties'));
        press(panel().querySelector('[data-et-flag="default"][data-et-flag-choice="off"]'));
        press(panel().querySelector('[data-et-flag="forced"][data-et-flag-choice="on"]'));
        press(panel().querySelector('[data-et-flags-set]'));

        expect(planTrack(1, 'a1').flags.default).toBe('off');
        expect(planTrack(1, 'a2').flags.default).toBe('leave');
        expect(planTrack(1, 'a1').flags.forced).toBe('on');
        expect(planTrack(1, 'a2').flags.forced).toBe('on');
    });
});

describe('flagsMessage', () => {
    it('names every flag set and the tracks Default turned off', () => {
        expect(flagsMessage({forced: 'on', commentary: 'off'}, 3, 0)).toBe('Turned Forced on and Commentary off for 3 tracks');
        expect(flagsMessage({default: 'on'}, 0, 2)).toBe('Turned Default off for 2 other tracks');
    });
});

it.each(['on', 'off', 'unknown'])('keeps every flag representation consistent after bulk changes from %s', (source) => {
    const root = document.getElementById('edit-tracks-root');
    root.insertAdjacentHTML('afterend', '<button id="edit-tracks-save"></button>');
    const input = field('a2', 'forced');
    trackOf('a2').flags.forced = {source, decision: 'leave'};
    syncModifiedTracks();
    repaintDrawn();
    for (const choice of ['on', 'off']) {
        select('a2');
        press(action('properties'));
        press(panel().querySelector(`[data-et-flag="forced"][data-et-flag-choice="${choice}"]`));
        press(panel().querySelector('[data-et-flags-set]'));
        expect(input.checked).toBe(choice === 'on');
        expect(input.dataset.editDecision).toBe(source === choice ? 'leave' : choice);
        expect(input.indeterminate).toBe(false);
        expect(input.getAttribute('aria-checked')).toBe(String(choice === 'on'));
        expect(input.closest('.track-flag').classList.contains('is-on')).toBe(choice === 'on');
    }
});
