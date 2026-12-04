/**
 * Tests for track-editor-actions-title.js, the Title popover of the Edit tracks action bar.
 *
 * Mirrors: web/assets/js/app/track-editor-actions-title.js
 * Text and formats combine with each original title, a format becomes each row's own, Custom
 * hands over to the format editor, and the result list shows what each track gets.
 */
import {afterEach, beforeEach, describe, expect, it} from 'vitest';
import {getComboboxFromElement} from 'app/combobox';
import {closeSurface} from 'app/track-editor-actions';
import {clearTrackSelection} from 'app/track-editor-selected';
import {action, field, fileHtml, languages, mount, panel, pickFormat, planTrack, press, select, toastEl, trackOf, trackRow} from './support/edit-tracks-actions-fixture.js';

beforeEach(async () => {
    await mount();
});

afterEach(() => {
    closeSurface(false);
    clearTrackSelection();
    document.body.innerHTML = '';
});

describe('Title', () => {
    it('writes typed text combined with each original title, as plain titles', () => {
        select('a1', 'b2');
        press(action('title'));
        press(panel().querySelector('[data-et-title-mode="text"]'));
        const text = panel().querySelector('[data-et-title-text]');
        text.value = 'Stereo';
        text.dispatchEvent(new Event('input', {bubbles: true}));
        press(panel().querySelector('[data-et-title-policy="append"]'));

        expect([...panel().querySelectorAll('.et-action-to')].map((el) => el.textContent)).toEqual(['English Stereo', 'Stereo']);
        expect(field('a1', 'title').value).toBe('English');

        press(panel().querySelector('[data-et-title-set]'));
        expect(field('a1', 'title').value).toBe('English Stereo');
        expect(field('b2', 'title').value).toBe('Stereo');
        expect(trackOf('a1').titlePolicy).toBe('leave');
        expect(trackOf('a1').titleFormat).toBe('');
        expect(planTrack(1, 'a1').title_edit).toEqual({operation: 'set', value: 'English Stereo'});
        expect(planTrack(2, 'b1').title_edit).toEqual({operation: 'leave', value: 'English'});
    });

    it('sets a format as each row\'s own, so a later language change renders it again', () => {
        select('a1', 'a2');
        press(action('title'));
        expect(panel().querySelector('[data-et-title-set]').disabled).toBe(true);
        expect(panel().querySelectorAll('.et-action-to')).toHaveLength(0);
        expect(panel().querySelectorAll('.et-action-from--kept')).toHaveLength(2);

        expect(getComboboxFromElement(panel().querySelector('[data-et-title-format-combo]')).getOptions()
            .map((option) => option.label)).toEqual(['Language name', 'Custom…']);
        pickFormat('{language_name}');
        expect(panel().querySelector('[data-et-title-set]').disabled).toBe(false);
        press(panel().querySelector('[data-et-title-set]'));

        expect(trackOf('a1').titleFormat).toBe('{language_name}');
        expect(trackOf('a1').titlePolicy).toBe('overwrite');
        expect(field('a1', 'title').value).toBe('English');
        expect(field('a2', 'title').value).toBe('Japanese');

        press(action('language'));
        press(languages().querySelector('[data-et-language="ja"]'));
        expect(field('a1', 'title').value).toBe('Japanese');
    });

    it('hands Custom to the format editor, whose Apply sets the titles', () => {
        select('a1');
        press(action('title'));
        pickFormat('__custom__');

        expect(panel().hidden).toBe(true);
        const editor = document.querySelector('.et-format-panel');
        expect(editor.hidden).toBe(false);
        expect(editor.querySelector('[data-pop-apply]').textContent).toBe('Apply to Selected');

        editor.querySelector('[data-pop-apply]').click();
        expect(trackOf('a1').titleFormat).toBe('{language_name} ({properties})');
        expect(trackOf('a1').titlePolicy).toBe('overwrite');
        expect(toastEl().querySelector('.toast__msg').textContent).toBe('Set the title of 1 track');
    });

    it('clears every selected title', () => {
        select('a1', 'a2');
        press(action('title'));
        press(panel().querySelector('[data-et-title-clear]'));

        expect(field('a1', 'title').value).toBe('');
        expect(trackOf('a1').titlePolicy).toBe('clear');
        expect(planTrack(1, 'a2').title_edit).toEqual({operation: 'set', value: ''});
        expect(toastEl().querySelector('.toast__msg').textContent).toBe('Cleared the title of 2 tracks');
    });

    it('reverts every changed title, format and policy to how the modal opened them', () => {
        select('a1', 'a2');
        press(action('title'));
        expect(panel().querySelector('[data-et-title-revert]').disabled).toBe(true);
        pickFormat('{language_name}');
        press(panel().querySelector('[data-et-title-set]'));
        press(action('title'));
        press(panel().querySelector('[data-et-title-clear]'));
        expect(field('a1', 'title').value).toBe('');

        press(action('title'));
        expect(panel().querySelector('[data-et-title-revert]').disabled).toBe(false);
        press(panel().querySelector('[data-et-title-revert]'));

        expect(field('a1', 'title').value).toBe('English');
        expect(trackOf('a1').titlePolicy).toBe('leave');
        expect(trackOf('a1').titleFormat).toBe('');
        expect(planTrack(1, 'a1').title_edit).toEqual({operation: 'leave', value: 'English'});
        expect(planTrack(1, 'a2').title_edit).toEqual({operation: 'leave', value: 'Japanese'});
        expect([...document.querySelectorAll('.toast__msg')].at(-1).textContent).toBe('Reverted the title of 2 tracks');
    });

    it('lists six results and counts the rest', async () => {
        const many = Array.from({length: 20}, (_, index) => trackRow({uid: `x${index}`, id: index, type: 'text', title: `T${index}`}));
        await mount(fileHtml(1, many));
        select(...many.map((_, index) => `x${index}`));
        press(action('title'));

        expect(panel().querySelectorAll('.et-action-from')).toHaveLength(6);
        expect(panel().querySelector('.et-action-more').textContent).toBe('and 14 more tracks');
    });
});
