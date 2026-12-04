/**
 * Tests for settings-suggestion.js. The one-click suggested value on a settings field.
 *
 * Mirrors: web/assets/js/app/settings-suggestion.js
 *
 * Each describe() pins a contract the feature would be wrong without:
 * - the button fills every suggested field in its own row, and no field outside it, which
 * is what lets one click cover a group of fields whose values belong together
 * - it fires bubbling input and change events, because the settings form decides from those
 * whether Save is enabled, and a field filled through the DOM fires neither on its own
 * - it stores nothing and posts nothing, which is what "suggested" has to mean for a
 * setting that decides which files exist in the library
 * - wiring is idempotent, because a settings page is re-initialized after every HTMX swap
 */

import {beforeEach, describe, expect, it, vi} from 'vitest';
import {applySuggestionsIn, initSettingsSuggestions} from 'app/settings-suggestion';
import {toast} from 'app/toast';
import {getTokenField, initTokenFieldsAuto} from 'app/token-field';

vi.mock('app/toast', () => ({
    toast: {
        info: vi.fn(),
        success: vi.fn(),
    },
}));

function mountPage() {
    document.body.innerHTML = `
        <form id="settings-scanning-form">
            <div class="settings-row">
                <div class="settings-row-value" id="row-index">
                    <input type="text" id="only" value="">
                    <input type="text" id="exts" value="" data-suggested-value="nfo, txt, db, @text, @image">
                    <textarea id="patterns" data-suggested-value="*/Sample/*&#10;*/Samples/*"></textarea>
                    <button type="button" id="apply" data-apply-suggestions
                            data-suggestion-applied-message="Suggestion applied."
                            data-suggestion-current-message="Suggestion already applied.">Use the suggested list</button>
                </div>
            </div>
            <div class="settings-row">
                <div class="settings-row-value" id="row-enrich">
                    <input type="text" id="other" value="" data-suggested-value="never touched">
                </div>
            </div>
        </form>`;
    return {
        apply: /** @type {HTMLButtonElement} */ (document.getElementById('apply')),
        only: /** @type {HTMLInputElement} */ (document.getElementById('only')),
        exts: /** @type {HTMLInputElement} */ (document.getElementById('exts')),
        patterns: /** @type {HTMLTextAreaElement} */ (document.getElementById('patterns')),
        other: /** @type {HTMLInputElement} */ (document.getElementById('other')),
        form: /** @type {HTMLFormElement} */ (document.getElementById('settings-scanning-form')),
    };
}

beforeEach(() => {
    document.body.innerHTML = '';
    vi.clearAllMocks();
});

describe('initSettingsSuggestions', () => {
    it('fills every suggested field in the button\'s own row', () => {
        const page = mountPage();
        initSettingsSuggestions();

        page.apply.click();

        expect(page.exts.value).toBe('nfo, txt, db, @text, @image');
        expect(page.patterns.value).toBe('*/Sample/*\n*/Samples/*');
    });

    it('leaves a field with no suggestion, and a suggested field in another row, alone', () => {
        const page = mountPage();
        initSettingsSuggestions();

        page.apply.click();

        expect(page.only.value).toBe('');
        expect(page.other.value).toBe('');
    });

    it('tells the form the fields changed, or Save could never light up', () => {
        const page = mountPage();
        const seen = [];
        page.form.addEventListener('input', (e) => seen.push(['input', /** @type {HTMLElement} */ (e.target).id]));
        page.form.addEventListener('change', (e) => seen.push(['change', /** @type {HTMLElement} */ (e.target).id]));
        initSettingsSuggestions();

        page.apply.click();

        expect(seen).toEqual([
            ['input', 'exts'], ['change', 'exts'],
            ['input', 'patterns'], ['change', 'patterns'],
        ]);
    });

    it('applies nothing on its own: no request leaves the page', () => {
        const page = mountPage();
        const fetchSpy = vi.fn();
        const submitSpy = vi.fn();
        window.fetch = fetchSpy;
        page.form.addEventListener('submit', submitSpy);
        initSettingsSuggestions();

        page.apply.click();

        expect(fetchSpy).not.toHaveBeenCalled();
        expect(submitSpy).not.toHaveBeenCalled();
    });

    it('wires a button once, however many times the page is initialized', () => {
        const page = mountPage();
        let inputs = 0;
        page.form.addEventListener('input', () => {
            inputs++;
        });
        initSettingsSuggestions();
        initSettingsSuggestions();
        initSettingsSuggestions();

        page.apply.click();

        expect(inputs).toBe(2);
    });

    it('confirms when it applies the suggested value', () => {
        const page = mountPage();
        initSettingsSuggestions();

        page.apply.click();

        expect(toast.success).toHaveBeenCalledWith('Suggestion applied.', {anchor: page.apply});
        expect(toast.info).not.toHaveBeenCalled();
    });

    it('reports when every suggested value is already current', () => {
        const page = mountPage();
        page.exts.value = 'nfo, txt, db, @text, @image';
        page.patterns.value = '*/Sample/*\n*/Samples/*';
        initSettingsSuggestions();

        page.apply.click();

        expect(toast.info).toHaveBeenCalledWith('Suggestion already applied.', {anchor: page.apply});
        expect(toast.success).not.toHaveBeenCalled();
    });
});

describe('applySuggestionsIn', () => {
    it('returns how many fields it filled, and fills none where there are none', () => {
        const page = mountPage();

        expect(applySuggestionsIn(document.getElementById('row-index'))).toBe(2);
        expect(applySuggestionsIn(document.getElementById('row-enrich'))).toBe(1);
        expect(page.other.value).toBe('never touched');
    });
});

describe('a token field with a suggestion', () => {
    function mountTokens(values) {
        const options = JSON.stringify({name: 'library.enrich.only_extensions', values, separator: ', ', normalize: {lowercase: true, dropLeading: '.'}});
        document.body.innerHTML = `
            <form id="form">
                <div class="settings-row-value">
                    <div id="enrich" data-token-field='${options}' data-suggested-value="@audio, @video"></div>
                    <button type="button" id="apply" data-apply-suggestions
                            data-suggestion-applied-message="Applied." data-suggestion-current-message="Current.">Use default</button>
                </div>
            </form>`;
        initTokenFieldsAuto();
        initSettingsSuggestions();
        return {
            apply: /** @type {HTMLButtonElement} */ (document.getElementById('apply')),
            form: /** @type {HTMLFormElement} */ (document.getElementById('form')),
            hidden: /** @type {HTMLInputElement} */ (document.querySelector('#enrich input[type="hidden"]')),
        };
    }

    it('fills the field through its values and posts them as the form reads them', () => {
        const page = mountTokens(['mkv']);

        page.apply.click();

        expect(getTokenField('enrich')?.getValues()).toEqual(['@audio', '@video']);
        expect(page.hidden.value).toBe('@audio, @video');
        expect(page.hidden.name).toBe('library.enrich.only_extensions');
        expect(toast.success).toHaveBeenCalledWith('Applied.', {anchor: page.apply});
    });

    it('fires input and change itself, because setting the values fires neither', () => {
        const page = mountTokens([]);
        const seen = [];
        page.form.addEventListener('input', (e) => seen.push(['input', /** @type {HTMLElement} */ (e.target).id]));
        page.form.addEventListener('change', (e) => seen.push(['change', /** @type {HTMLElement} */ (e.target).id]));

        page.apply.click();

        expect(seen).toEqual([['input', 'enrich'], ['change', 'enrich']]);
    });

    it('reads values that already match the suggestion as current, whatever their case', () => {
        const page = mountTokens(['@Audio', '@video']);

        page.apply.click();

        expect(toast.info).toHaveBeenCalledWith('Current.', {anchor: page.apply});
        expect(toast.success).not.toHaveBeenCalled();
    });
});
