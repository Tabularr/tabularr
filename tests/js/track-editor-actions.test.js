/**
 * Tests for track-editor-actions.js, the action bar of the Edit tracks dialog.
 *
 * Mirrors: web/assets/js/app/track-editor-actions.js
 * The bar, Language, Remove, one Undo step per action with its toast, and the popovers'
 * opening and closing. Each action is driven through the bar, and the rows' own controls and
 * the plan collectPlan() builds are asserted afterwards.
 */
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {closeSurface} from 'app/track-editor-actions';
import {captureEditTracksUndo, undoEditTracks} from 'app/track-editor-history';
import {clearTrackSelection, trackSelection} from 'app/track-editor-selected';
import {readingTimeMs, toast} from 'app/toast';
import {action, bar, field, languages, mount, panel, planTrack, press, select, toastEl, valueOf} from './support/edit-tracks-actions-fixture.js';

beforeEach(async () => {
    await mount();
});

afterEach(() => {
    closeSurface(false);
    clearTrackSelection();
    document.body.innerHTML = '';
    vi.useRealTimers();
});

describe('the bar', () => {
    /** Its reading time is about 3 s, but a toast with a button stays 10 s, so a reader can reach Undo. */
    it('dismisses the action toast after 10 s and keeps the edit available for Undo', () => {
        vi.useFakeTimers();
        select('a2');
        press(action('remove'));
        const notification = toastEl();
        const due = readingTimeMs(notification.querySelector('.toast__msg').textContent, 'success');

        expect(due).toBeLessThan(3500);
        vi.advanceTimersByTime(9999);
        expect(notification.classList.contains('toast--leaving')).toBe(false);
        vi.advanceTimersByTime(1);
        expect(notification.classList.contains('toast--leaving')).toBe(true);
        vi.advanceTimersByTime(200);
        expect(notification.isConnected).toBe(false);
        undoEditTracks();
        expect(field('a2', 'keep').checked).toBe(true);
    });

    it('dismisses editor toasts when cleared, keeps page notifications and preserves the edit for Undo', () => {
        // The bar and a field on screen have a height, which jsdom does not give them, and a
        // toast is anchored only to an element on screen.
        const onScreen = () => ({top: 300, bottom: 330, left: 400, right: 500, width: 100, height: 30, x: 400, y: 300});
        bar().getBoundingClientRect = onScreen;
        field('a1', 'title').getBoundingClientRect = onScreen;
        select('a2');
        press(action('remove'));
        const undoToast = toastEl();
        const warning = toast.warning('Title format is empty.', {anchor: field('a1', 'title'), timeoutMs: 0});
        const notification = toast.info('Background task finished.', {placement: 'stack', timeoutMs: 0});

        press(action('clear'));

        expect(bar().hidden).toBe(true);
        expect(undoToast.classList.contains('toast--leaving')).toBe(true);
        expect(warning.classList.contains('toast--leaving')).toBe(true);
        expect(notification.classList.contains('toast--leaving')).toBe(false);
        expect(field('a2', 'keep').checked).toBe(false);
        undoEditTracks();
        expect(field('a2', 'keep').checked).toBe(true);
    });

    it('hides while nothing is selected and shows the count and values while something is', () => {
        expect(bar().hidden).toBe(true);

        select('a2', 'b2');
        expect(bar().hidden).toBe(false);
        expect(bar().parentElement.classList.contains('has-actions')).toBe(true);
        expect(bar().querySelector('[data-et-action-count]').textContent).toBe('2');
        expect(valueOf('language')).toBe('Japanese');
        expect(valueOf('title')).toBe('Mixed');

        select('a1', 'a2');
        expect(valueOf('language')).toBe('Mixed');
    });

    it('names an untitled selection None', () => {
        select('s1', 't1');

        expect(valueOf('title')).toBe('None');
    });

    it('empties the selection from its X and hides', () => {
        select('a2');
        press(action('clear'));

        expect(trackSelection().ids.size).toBe(0);
        expect(bar().hidden).toBe(true);
        expect(bar().parentElement.classList.contains('has-actions')).toBe(false);
    });
});

describe('Remove', () => {
    it('marks the selection for removal and reads Restore once every track is marked', () => {
        select('a2', 'b2');
        press(action('remove'));

        expect(field('a2', 'keep').checked).toBe(false);
        expect(field('b2', 'keep').checked).toBe(false);
        expect(field('a1', 'keep').checked).toBe(true);
        expect(planTrack(1, 'a2')).toBeUndefined();
        expect(action('remove').textContent.trim()).toBe('Restore');
        expect(trackSelection().ids.size).toBe(2);
        expect(toastEl().querySelector('.toast__msg').textContent).toBe('Marked 2 tracks for removal');

        press(action('remove'));
        expect(field('a2', 'keep').checked).toBe(true);
        expect(planTrack(1, 'a2')).toBeDefined();
        expect(action('remove').textContent.trim()).toBe('Remove');
    });

    it('turns off the other actions while every selected track is marked', () => {
        select('a2');
        press(action('remove'));

        expect(action('language').disabled).toBe(true);
        expect(action('title').disabled).toBe(true);
        expect(action('properties').disabled).toBe(true);
        expect(action('remove').disabled).toBe(false);
        expect(valueOf('language')).toBe('');
        expect(valueOf('title')).toBe('');
    });
});

describe('Language', () => {
    it('lists the languages of the selected types first and writes a pick to the kept tracks alone', () => {
        field('b1', 'keep').click();
        select('a1', 'a2', 'b1');
        press(action('language'));

        const items = [...languages().querySelectorAll('[data-et-language]')];
        expect(items.filter((item) => !item.hidden).map((item) => item.dataset.etLanguage)).toEqual(['en', 'ja']);
        expect(languages().querySelector('.et-action-language-find').placeholder).toBe('Mixed: English, Japanese');
        expect(languages().querySelector('.menu-heading').textContent).toBe('Language of 2 tracks');

        press(items.find((item) => item.dataset.etLanguage === 'ja'));

        expect(languages().hidden).toBe(true);
        expect(field('a1', 'language').value).toBe('ja');
        expect(field('a2', 'language').value).toBe('ja');
        expect(field('b1', 'language').value).toBe('en');
        expect(planTrack(1, 'a1').language_edit).toBe('ja');
        expect(planTrack(1, 'a2').language_edit).toBeNull();
        expect(toastEl().querySelector('.toast__msg').textContent).toBe('Set the language of 1 track to Japanese');
    });

    it('shows every language from More languages and finds one by name', () => {
        select('a1');
        press(action('language'));
        const shown = () => [...languages().querySelectorAll('[data-et-language]')].filter((item) => !item.hidden)
            .map((item) => item.dataset.etLanguage);

        press(languages().querySelector('[data-et-more-languages]'));
        expect(shown()).toEqual(['en', 'ja', 'de', 'tl']);

        const find = languages().querySelector('.et-action-language-find');
        expect(languages().querySelector('.menu-note')).toBeNull();
        find.value = 'zzz';
        find.dispatchEvent(new Event('input', {bubbles: true}));
        expect(shown()).toEqual([]);
        expect(languages().querySelector('.menu-note').textContent).toBe('No language matches.');

        find.value = 'germ';
        find.dispatchEvent(new Event('input', {bubbles: true}));
        expect(shown()).toEqual(['de']);
        expect(languages().querySelector('.menu-note')).toBeNull();

        find.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
        expect(field('a1', 'language').value).toBe('de');
    });

    it('writes nothing and takes no step when every track already has the language', () => {
        select('a2', 'b2');
        press(action('language'));
        press(languages().querySelector('[data-et-language="ja"]'));

        expect(document.getElementById('et-undo').disabled).toBe(true);
        expect(toastEl()).toBeNull();
    });
});

describe('one Undo step per action, and its toast', () => {
    it('takes back a whole action with one Undo', () => {
        select('a1', 'a2', 'b1', 'b2');
        press(action('language'));
        press(languages().querySelector('[data-et-language="tl"]'));
        expect(['a1', 'a2', 'b1', 'b2'].map((uid) => field(uid, 'language').value)).toEqual(['tl', 'tl', 'tl', 'tl']);

        undoEditTracks();

        expect(['a1', 'a2', 'b1', 'b2'].map((uid) => field(uid, 'language').value)).toEqual(['en', 'ja', 'en', 'ja']);
        expect(document.getElementById('et-undo').disabled).toBe(true);
    });

    it('takes the action back from the toast', () => {
        select('a2');
        press(action('remove'));
        toastEl().querySelector('.toast__action').click();

        expect(field('a2', 'keep').checked).toBe(true);
    });

    it('leaves once a later step is taken, so its Undo never takes back another change', () => {
        select('a2');
        press(action('remove'));
        const shown = toastEl();

        captureEditTracksUndo(document.getElementById('edit-tracks-root'));

        expect(shown.classList.contains('toast--leaving')).toBe(true);
    });
});

describe('the popovers', () => {
    it('close on Escape and give focus back to their button', () => {
        select('a1');
        press(action('properties'));
        expect(panel().hidden).toBe(false);
        expect(action('properties').getAttribute('aria-expanded')).toBe('true');

        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));

        expect(panel().hidden).toBe(true);
        expect(document.activeElement).toBe(action('properties'));
    });

    it('close on a click outside them', () => {
        select('a1');
        press(action('title'));
        document.body.dispatchEvent(new Event('pointerdown', {bubbles: true}));
        document.body.dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1}));

        expect(panel().hidden).toBe(true);
    });

    it('toggle closed from their own button', () => {
        select('a1');
        press(action('language'));
        press(action('language'));

        expect(languages().hidden).toBe(true);
    });
});
