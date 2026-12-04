/**
 * Tests for track-editor-title-format.js. A row's title format and policy.
 *
 * Mirrors: web/assets/js/app/track-editor-title-format.js
 * Covers live recompute on format/policy/language/flag changes, the hand-edit
 * reset to no format, picking None restoring the original, the Custom editor's
 * apply path, one Undo step per pick, and that every policy and format still
 * lands in the plan as the title it produces.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {combineTitle} from 'app/title-template';
import {collectPlan} from 'app/track-editor-rows';
import {FIELD_CHANGED, fileById, writeFlag} from 'app/track-editor-model';
import {fileView, mountDialog, trackView} from './support/edit-tracks-dialog.js';

const PARENS = '{language_name} ({properties})';

const CONFIG = {
    tokens: [
        {id: 'language_name', label: 'Language name', description: 'Language'},
        {id: 'properties', label: 'Properties', description: 'Flags'},
        {id: 'codec', label: 'Codec', description: 'Codec'},
    ],
    premades: [{name: 'Language (properties)', template: PARENS}],
    saved: [],
    languageNames: {EN: 'English', JA: 'Japanese'},
};

function mount({language = 'en', title = '', original = '', flags = {forced: true, hearing_impaired: true}} = {}) {
    document.body.innerHTML = '';
    mountDialog([fileView({id: 1, tracks: [trackView({id: 1, uid: 'a1', language, title: original, tokens: {codec_display: 'AC-3'},
        flags: {forced: flags.forced ? 'on' : 'off', hearing_impaired: flags.hearing_impaired ? 'on' : 'off'}})]})], {
        outside: `<script type="application/json" id="et-title-format-config" data-lang-names>${JSON.stringify(CONFIG)}</script>`,
    });
    // A title that differs from the source stands for an edit made before the test.
    fileById('1').tracks[0].title = title;
    document.querySelector('[data-field="title"]').value = title;
}

/** Runs `listener` when a track's title format changes, as the button's change used to announce. */
function onFormatChange(listener) {
    document.addEventListener(FIELD_CHANGED, (event) => {
        if (event.detail?.field === 'titleFormat') {
            listener();
        }
    });
}

async function settle() {
    document.dispatchEvent(new Event('htmx:afterSettle'));
    await new Promise((resolve) => setTimeout(resolve, 0));
}

/** The record of the track. */
function row() {
    return fileById('1').tracks[0];
}

function titleValue() {
    return document.querySelector('[data-field="title"]').value;
}

/** @type {any} */ let titleFormat;

function selectFormat(value) {
    titleFormat.pickRowFormat(row(), value);
}

function selectPolicy(value) {
    titleFormat.pickRowPolicy(row(), value);
}

beforeEach(async () => {
    // Imported for its install() side effect, the delegated listeners and the settle wiring.
    titleFormat = await import('app/track-editor-title-format');
});

afterEach(() => {
    document.body.innerHTML = '';
});

describe('recompute on format selection', () => {
    it('writes the title from the template with merged properties', async () => {
        mount();
        await settle();
        selectFormat(PARENS);
        expect(titleValue()).toBe('English (Forced SDH)');
        expect(row().titleFormat).toBe(PARENS);
        // A "leave"-policy row is bumped to overwrite so the format lands.
        expect(row().titlePolicy).toBe('overwrite');
    });

    it('empty properties are cleaned out of the parentheses', async () => {
        mount({flags: {}});
        await settle();
        selectFormat(PARENS);
        expect(titleValue()).toBe('English');
    });
});

describe('live re-render', () => {
    it('recomputes when a flag is toggled off', async () => {
        mount();
        await settle();
        selectFormat(PARENS);
        writeFlag(row(), 'hearing_impaired', 'off');
        expect(titleValue()).toBe('English (Forced)');
    });

    it('recomputes when the language is edited', async () => {
        mount();
        await settle();
        selectFormat(PARENS);
        const lang = document.querySelector('[data-field="language"]');
        lang.value = 'ja';
        lang.dispatchEvent(new Event('input', {bubbles: true}));
        expect(titleValue()).toBe('Japanese (Forced SDH)');
    });

    it('a row with no format adopts the Language format when its policy is set to a writing policy', async () => {
        mount({title: 'Orig', original: 'Orig'});
        await settle();
        expect(row().titleFormat).toBe('');
        selectPolicy('overwrite');
        // Switching to a writing policy adopts {language_name} so the change is visible.
        expect(row().titleFormat).toBe('{language_name}');
        expect(titleValue()).toBe('English');
    });

    it('a row with no format left on leave does not adopt a format', async () => {
        mount({title: 'Orig', original: 'Orig'});
        await settle();
        // Re-selecting the current "leave" is a no-op; nothing to adopt.
        selectPolicy('leave');
        expect(row().titleFormat).toBeFalsy();
        expect(titleValue()).toBe('Orig');
    });

    it('a "clear" policy blanks the title without adopting a format', async () => {
        mount({title: 'Orig', original: 'Orig'});
        await settle();

        selectPolicy('clear');

        expect(titleValue()).toBe('');
        // "clear" renders nothing, so adopting {language_name} would leave the row
        // advertising a template it never used, and a later switch to Replace
        // would then silently apply it.
        expect(row().titleFormat).toBeFalsy();
    });

    it('a "clear" policy drops a format the row already had', async () => {
        mount({title: 'Orig', original: 'Orig'});
        await settle();
        selectFormat(PARENS);
        expect(row().titleFormat).toBe(PARENS);

        selectPolicy('clear');

        expect(titleValue()).toBe('');
        expect(row().titleFormat).toBeFalsy();
    });

    it('picking a format on a cleared row promotes it back to a writing policy', async () => {
        mount({title: 'Orig', original: 'Orig'});
        await settle();
        selectPolicy('clear');
        expect(titleValue()).toBe('');

        selectFormat(PARENS);

        // "clear" swallows any template, so it must give way like "leave" does,
        // otherwise the picked format lands on a blank title and reads as broken.
        expect(row().titlePolicy).toBe('overwrite');
        expect(titleValue()).toBe('English (Forced SDH)');
    });

    it('recomputes when the policy changes', async () => {
        mount({original: 'Orig'});
        await settle();
        selectFormat(PARENS);
        expect(titleValue()).toBe('English (Forced SDH)');
        selectPolicy('append');
        expect(titleValue()).toBe('Orig English (Forced SDH)');
    });
});

describe('None and hand-edit rules', () => {
    it('a hand-edit of the title returns the row to no format and the leave policy', async () => {
        mount();
        await settle();
        selectFormat(PARENS);
        expect(row().titleFormat).toBe(PARENS);
        const title = document.querySelector('[data-field="title"]');
        title.value = 'Typed by hand';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        expect(row().titleFormat).toBe('');
        expect(row().titlePolicy).toBe('leave');
        expect(titleValue()).toBe('Typed by hand');
    });

    it('picking None on a row with no format keeps a title typed by hand', async () => {
        mount({original: 'Original Name'});
        await settle();
        const title = document.querySelector('[data-field="title"]');
        title.value = 'Typed by hand';
        title.dispatchEvent(new Event('input', {bubbles: true}));

        selectFormat('');

        expect(titleValue()).toBe('Typed by hand');
    });

    it('picking None returns a cleared row to the leave policy and its original title', async () => {
        mount({title: 'Orig', original: 'Orig'});
        await settle();
        selectPolicy('clear');
        expect(titleValue()).toBe('');

        selectFormat('');

        expect(titleValue()).toBe('Orig');
        expect(row().titlePolicy).toBe('leave');
    });

    it('reverting to None restores the original title and the leave policy', async () => {
        mount({original: 'Original Name'});
        await settle();
        selectFormat(PARENS);
        expect(titleValue()).toBe('English (Forced SDH)');
        selectFormat('');
        expect(titleValue()).toBe('Original Name');
        expect(row().titleFormat).toBe('');
        expect(row().titlePolicy).toBe('leave');
    });
});

describe('the revert button', () => {
    it('restores the source title and drops the format, as one announced edit', async () => {
        mount({original: 'Signs & Songs'});
        await settle();
        selectFormat(PARENS);
        selectPolicy('append');
        const events = [];
        document.addEventListener('edit-tracks:before-edit', () => events.push('before'));
        onFormatChange(() => events.push('change'));

        document.querySelector('.et-title-revert').click();

        expect(titleValue()).toBe('Signs & Songs');
        expect(row().titleFormat).toBe('');
        expect(row().titlePolicy).toBe('leave');
        expect(events).toEqual(['before', 'change']);
        expect(document.activeElement).toBe(document.querySelector('[data-field="title"]'));
    });

    it('restores a title typed by hand', async () => {
        mount({title: 'Signs & Songs', original: 'Signs & Songs'});
        await settle();
        const title = document.querySelector('[data-field="title"]');
        title.value = 'Typed by hand';
        title.dispatchEvent(new Event('input', {bubbles: true}));

        titleFormat.revertRowTitle(row());

        expect(titleValue()).toBe('Signs & Songs');
    });
});

describe('one Undo step per pick', () => {
    it('announces the edit on the row before it and a change on the title button after it', async () => {
        mount({original: 'Orig'});
        await settle();
        const events = [];
        document.addEventListener('edit-tracks:before-edit', () => events.push(['before', titleValue()]));
        onFormatChange(() => events.push(['change', titleValue()]));

        selectFormat(PARENS);
        selectPolicy('append');
        // A pick that changes nothing announces nothing.
        selectPolicy('append');
        selectFormat(PARENS);

        expect(events).toEqual([
            ['before', ''],
            ['change', 'English (Forced SDH)'],
            ['before', 'English (Forced SDH)'],
            ['change', 'Orig English (Forced SDH)'],
        ]);
    });

    it('announces a Custom template applied to the row', async () => {
        mount();
        await settle();
        const events = [];
        document.addEventListener('edit-tracks:before-edit', () => events.push('before'));
        onFormatChange(() => events.push('change'));
        selectFormat('__custom__');
        const popover = document.querySelector('.et-format-panel');
        const editorInput = popover.querySelector('.template-input-editor');
        editorInput.textContent = '{language_code_upper}';
        editorInput.dispatchEvent(new Event('input', {bubbles: true}));

        popover.querySelector('[data-pop-apply]').dispatchEvent(new MouseEvent('click', {bubbles: true}));

        expect(events).toEqual(['before', 'change']);
    });
});

describe('the plan carries the title each policy and format produce', () => {
    const CASES = [
        ['overwrite', 'Orig', 'English (Forced SDH)'],
        ['append', 'Orig', 'Orig English (Forced SDH)'],
        ['prepend', 'Orig', 'English (Forced SDH) Orig'],
        ['keep_if_nonblank', 'Orig', 'Orig'],
        ['keep_if_nonblank', '', 'English (Forced SDH)'],
        ['clear', 'Orig', ''],
    ];

    it.each(CASES)('%s on "%s" writes "%s"', async (policy, original, expected) => {
        mount({title: original, original});
        await settle();

        selectFormat(PARENS);
        selectPolicy(policy);

        expect(combineTitle(policy, original, 'English (Forced SDH)')).toBe(expected);
        const track = collectPlan(document.getElementById('edit-tracks-root')).entries[0].tracks[0];
        expect(track.title_edit).toEqual({operation: expected === original ? 'leave' : 'set', value: expected});
    });

    it('None leaves the title out of the plan', async () => {
        mount({title: 'Orig', original: 'Orig'});
        await settle();
        selectFormat(PARENS);

        selectFormat('');

        const track = collectPlan(document.getElementById('edit-tracks-root')).entries[0].tracks[0];
        expect(track.title_edit).toEqual({operation: 'leave', value: 'Orig'});
    });
});

describe('the summary the title button shows', () => {
    it('names the format and the combine choice, and is empty for the default', async () => {
        mount();
        await settle();

        expect(titleFormat.titleFormatSummary('leave', '')).toBe('');
        expect(titleFormat.titleFormatSummary('overwrite', PARENS)).toBe('Language (properties), Replace');
        expect(titleFormat.titleFormatSummary('keep_if_nonblank', '{codec}')).toBe('Custom, Only If Empty');
        expect(titleFormat.titleFormatSummary('clear', '')).toBe('Clear');
        expect(titleFormat.titleFormatSummary('append', '')).toBe('Add After');
    });
});

describe('Custom popover', () => {
    it('applies a custom template to the row', async () => {
        mount();
        await settle();
        selectFormat('__custom__');
        const popover = document.querySelector('.et-format-panel');
        expect(popover).not.toBeNull();
        expect(popover.hidden).toBe(false);
        // Author a custom template that matches no premade.
        const editorInput = popover.querySelector('.template-input-editor');
        editorInput.textContent = '{language_code_upper}';
        editorInput.dispatchEvent(new Event('input', {bubbles: true}));
        popover.querySelector('[data-pop-apply]').dispatchEvent(new MouseEvent('click', {bubbles: true}));
        expect(row().titleFormat).toBe('{language_code_upper}');
        expect(row().titlePolicy).toBe('overwrite');
        expect(titleValue()).toBe('EN');
        expect(popover.hidden).toBe(true);
    });

    it('seeds the editor with the row\'s own template', async () => {
        mount();
        await settle();
        titleFormat.applyRowTitleControls(row(), 'overwrite', '{codec}');

        selectFormat('__custom__');

        // The editor draws each token as a chip with its label.
        const editorInput = document.querySelector('.et-format-panel .template-input-editor');
        expect(editorInput.textContent.trim()).toBe('Codec');
    });

    it('saves a named format: POSTs, rewrites the config, and selects it on the row', async () => {
        mount();
        await settle();
        const fetchMock = vi.fn().mockResolvedValue({ok: true, status: 200,
            json: async () => ({ok: true, saved_preset_id: '9', formats: [{id: '9', name: 'My Fmt', template: '{language_code_upper}'}]}),
        });
        global.fetch = fetchMock;

        selectFormat('__custom__');
        const popover = document.querySelector('.et-format-panel');
        const editorInput = popover.querySelector('.template-input-editor');
        editorInput.textContent = '{language_code_upper}';
        editorInput.dispatchEvent(new Event('input', {bubbles: true}));
        popover.querySelector('[data-pop-name]').value = 'My Fmt';
        popover.querySelector('[data-pop-save]').dispatchEvent(new MouseEvent('click', {bubbles: true}));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/partials/ctx-dialog/edit-tracks/title-formats');
        expect(init.headers['X-CSRF-Token']).toBe('test-csrf');
        expect(JSON.parse(init.body)).toEqual({name: 'My Fmt', template: '{language_code_upper}'});

        // The row got the saved format and its rendered title, and the format is named now.
        expect(row().titleFormat).toBe('{language_code_upper}');
        expect(titleValue()).toBe('EN');
        expect(titleFormat.titleFormatSummary('overwrite', '{language_code_upper}')).toBe('My Fmt, Replace');
        expect(popover.hidden).toBe(true);

        // The modal's config script is rewritten too: a later settle re-reads it,
        // so a stale script would clobber the fresh saved list.
        expect(document.getElementById('et-title-format-config').textContent).toContain('My Fmt');
        await settle();
        selectFormat('__custom__');
        const reopened = document.querySelector('.et-format-panel');
        const reopenedInput = reopened.querySelector('.template-input-editor');
        reopenedInput.textContent = '{language_code_upper}';
        reopenedInput.dispatchEvent(new Event('input', {bubbles: true}));
        // Still recognized as a saved format after the re-read → delete offered.
        expect(reopened.querySelector('[data-pop-delete]').hidden).toBe(false);
    });

    it('deletes a saved format: shows the button on a match, DELETEs, rewrites the config', async () => {
        mount();
        // Server-rendered config carries one saved format; the settle re-read picks it up.
        const savedConfig = {...CONFIG, saved: [{id: '7', name: 'Mine', template: '{codec}'}]};
        document.getElementById('et-title-format-config').textContent = JSON.stringify(savedConfig);
        await settle();

        const fetchMock = vi.fn().mockResolvedValue({ok: true, status: 200, json: async () => ({ok: true, formats: []})});
        global.fetch = fetchMock;

        selectFormat('__custom__');
        const popover = document.querySelector('.et-format-panel');
        const deleteButton = popover.querySelector('[data-pop-delete]');
        // Default seed matches no saved format → hidden.
        expect(deleteButton.hidden).toBe(true);
        const editorInput = popover.querySelector('.template-input-editor');
        editorInput.textContent = '{codec}';
        editorInput.dispatchEvent(new Event('input', {bubbles: true}));
        expect(deleteButton.hidden).toBe(false);

        deleteButton.dispatchEvent(new MouseEvent('click', {bubbles: true}));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/partials/ctx-dialog/edit-tracks/title-formats/7');
        expect(init.method).toBe('DELETE');
        expect(init.headers['X-CSRF-Token']).toBe('test-csrf');

        // Gone from the config script and no longer offered for deletion.
        expect(document.getElementById('et-title-format-config').textContent).not.toContain('Mine');
        expect(deleteButton.hidden).toBe(true);
    });

    it('fills the format name when the template matches a saved format', async () => {
        mount();
        const savedConfig = {...CONFIG, saved: [{id: '7', name: 'Mine', template: '{codec}'}]};
        document.getElementById('et-title-format-config').textContent = JSON.stringify(savedConfig);
        await settle();

        selectFormat('__custom__');
        const popover = document.querySelector('.et-format-panel');
        const nameInput = popover.querySelector('[data-pop-name]');
        expect(nameInput.value).toBe('');

        const editorInput = popover.querySelector('.template-input-editor');
        editorInput.textContent = '{codec}';
        editorInput.dispatchEvent(new Event('input', {bubbles: true}));

        expect(nameInput.value).toBe('Mine');
        expect(popover.querySelector('[data-pop-delete]').hidden).toBe(false);
    });

    it('preview toggle swaps track data for example values', async () => {
        mount({language: '', flags: {}});
        await settle();
        selectFormat('__custom__');
        const popover = document.querySelector('.et-format-panel');
        const out = popover.querySelector('.et-format-panel-out');
        const label = popover.querySelector('[data-pop-preview-label]');
        const toggle = popover.querySelector('[data-pop-preview-toggle]');

        expect(label.textContent).toBe('Preview (track data):');
        expect(out.textContent).toBe('—');
        expect(toggle.checked).toBe(false);

        toggle.click();

        expect(label.textContent).toBe('Preview (example):');
        expect(out.textContent).toBe('English (SDH)');
        expect(toggle.checked).toBe(true);
    });

    it('reopens when Custom is picked again after closing', async () => {
        mount();
        await settle();
        selectFormat('__custom__');
        const popover = document.querySelector('.et-format-panel');
        expect(popover.hidden).toBe(false);
        popover.querySelector('[data-pop-close]').dispatchEvent(new MouseEvent('click', {bubbles: true}));
        expect(popover.hidden).toBe(true);

        selectFormat('__custom__');

        expect(document.querySelector('.et-format-panel').hidden).toBe(false);
    });

    it('closes on a click outside the popover, not inside it', async () => {
        mount();
        await settle();
        selectFormat('__custom__');
        const popover = document.querySelector('.et-format-panel');
        expect(popover.hidden).toBe(false);

        popover.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true}));
        popover.dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1}));
        expect(popover.hidden).toBe(false);

        const outside = document.querySelector('.et-track');
        outside.dispatchEvent(new MouseEvent('pointerdown', {bubbles: true}));
        outside.dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1}));
        expect(popover.hidden).toBe(true);
    });

    it('puts Apply on the far right of the action row', async () => {
        mount();
        await settle();
        selectFormat('__custom__');
        const actions = document.querySelector('.et-format-panel-actions');
        expect(actions.lastElementChild.getAttribute('data-pop-apply')).toBe('');
        const close = actions.querySelector('[data-pop-close]');
        expect(close.nextElementSibling).toBe(actions.lastElementChild);
    });
});

describe('empty-token warning', () => {
    afterEach(() => {
        document.querySelectorAll('.toast').forEach((el) => el.remove());
    });

    it('warns when a picked format renders blank because its tokens are empty', async () => {
        mount({language: '', flags: {}});
        await settle();
        selectFormat(PARENS);
        expect(titleValue()).toBe('');
        const toastEl = document.querySelector('.toast--warning');
        expect(toastEl).not.toBeNull();
        expect(toastEl.textContent).toContain('language name');
    });

    it('does not warn when the format renders text', async () => {
        mount(); // language 'en', forced + SDH → "English (Forced SDH)"
        await settle();
        selectFormat(PARENS);
        expect(titleValue()).toBe('English (Forced SDH)');
        expect(document.querySelector('.toast--warning')).toBeNull();
    });
});
