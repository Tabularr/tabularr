/**
 * What the Edit Subtitles filters hide is always said: the bar's count with its reasons, a
 * file row's own count, and the line in place of a file's rows. Show All and a dimmed chip
 * change this window alone, a hidden check mark never reaches an action, and opening a subtitle
 * file opens on its row.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {createComboBox, getComboboxFromElement} from 'app/combobox';
import {applyFilters, resetTree, selectedSources, showSource} from 'app/subtitle-tree';
import 'app/subtitle-manager';
import {KEYS, modalHtml, mountModal} from './support/subtitle-manager-fixture.js';

/** @param {string} id */
const row = (id) => /** @type {HTMLElement} */ (document.querySelector(`.sm-row-track[data-source="${id}"]`));
/** @param {string} id */
const chip = (id) => /** @type {HTMLElement} */ (document.querySelector(`.sm-chips .sm-lc[data-source="${id}"]`));
/** @param {string} kind */
const toggle = (kind) => /** @type {HTMLElement} */ (document.querySelector(`[data-kind="${kind}"]`));
/** @param {number} id */
const block = (id) => /** @type {HTMLElement} */ (document.querySelector(`[data-video-id="${id}"]`));
/** @param {number} id */
const status = (id) => block(id).querySelector('.sm-row-video > .sm-stt').textContent;
/** @param {number} id */
const note = (id) => block(id).querySelector('.sm-hidden-note')?.textContent ?? null;
const bar = () => /** @type {HTMLElement} */ (document.querySelector('[data-subtitle-hidden]'));
const barText = () => bar().querySelector('[data-hidden-text]').textContent;
const showAll = () => /** @type {HTMLElement} */ (bar().querySelector('[data-action="subtitles.show-all"]'));
const pressed = () => ['external', 'embedded', 'image_based'].map((kind) => toggle(kind).getAttribute('aria-pressed'));

/** @param {string} text */
function searchFor(text) {
    const search = /** @type {HTMLInputElement} */ (document.querySelector('.sm-tools .search-field-input'));
    search.value = text;
    search.dispatchEvent(new Event('input', {bubbles: true}));
}

/** @param {string} value */
function pickLanguage(value) {
    const language = /** @type {HTMLInputElement} */ (document.querySelector('.sm-language input[name="language"]'));
    language.value = value;
    language.dispatchEvent(new Event('change', {bubbles: true}));
}

describe('the Edit Subtitles filters', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let post;
    /** @type {ReturnType<typeof vi.fn>} */
    let scrolled;

    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        post = vi.fn(() => Promise.resolve(new Response('{"ok":true}')));
        vi.stubGlobal('fetch', post);
        window.htmx = {ajax: vi.fn(() => Promise.resolve())};
        scrolled = vi.fn();
        Element.prototype.scrollIntoView = function () {
            scrolled(this);
        };
    });

    afterEach(() => {
        resetTree();
        vi.unstubAllGlobals();
        delete window.htmx;
        delete Element.prototype.scrollIntoView;
        document.body.innerHTML = '';
    });

    describe('saying what is hidden', () => {
        it('counts the hidden subtitles and names the filter that hides them', () => {
            mountModal();

            expect(bar().hidden).toBe(false);
            expect(barText()).toBe('1 subtitle is hidden: Image-based is off.');
            expect(bar().querySelector('.option-name').textContent).toBe('Image-based');
            expect(status(1)).toBe('2 of 3 subtitles');
            expect(status(2)).toBe('2 subtitles');
            expect(note(1)).toBeNull();

            toggle('image_based').click();

            expect(bar().hidden).toBe(true);
            expect(status(1)).toBe('3 subtitles');
        });

        it('names every filter that hides something, in the order of the bar', () => {
            mountModal();
            toggle('external').click();
            pickLanguage('fr');
            searchFor('track');

            expect(barText()).toBe('4 subtitles are hidden: External is off, Image-based is off, the language is fr, and the search is “track”.');
        });

        it('lists the reasons in place of the rows when every subtitle of a file is hidden', () => {
            mountModal();
            toggle('embedded').click();

            expect(note(1)).toBeNull();
            expect(note(2)).toBe('2 subtitles are hidden: Embedded is off.');
            expect(status(2)).toBe('0 of 2 subtitles');

            toggle('external').click();
            expect(note(1)).toBe('3 subtitles are hidden: External is off, Embedded is off, and Image-based is off.');

            toggle('embedded').click();
            expect(note(1)).toBeNull();
            expect(note(2)).toBeNull();
        });

        it('keeps a file whose matching subtitle another filter hides, and drops one the search misses', () => {
            mountModal();
            searchFor('Track 5');

            expect(row('1-c').hidden).toBe(true);
            expect(block(1).hidden).toBe(false);
            expect(note(1)).toBe('3 subtitles are hidden: Image-based is off and the search is “Track 5”.');
            expect(block(2).hidden).toBe(true);
            expect(document.querySelector('[data-subtitle-filter-empty]').hidden).toBe(true);
            expect(barText()).toContain('5 subtitles are hidden');
        });

        it('never reads a file status it wrote as text the search can find', () => {
            mountModal();
            searchFor('0 of 2');

            expect(block(1).hidden).toBe(true);
            expect(block(2).hidden).toBe(true);
            searchFor('3 subtitles');
            expect(block(1).hidden).toBe(false);
            expect(block(2).hidden).toBe(true);
        });

        it('keeps a file with several languages for any of them', () => {
            mountModal();
            row('1-a').dataset.language = 'en fr';
            pickLanguage('fr');
            expect(row('1-a').hidden).toBe(false);
            expect(row('1-b').hidden).toBe(true);

            pickLanguage('en');
            expect(row('1-a').hidden).toBe(false);
            pickLanguage('de');
            expect(row('1-a').hidden).toBe(true);
        });

        it('gives a chip its tooltip back once the filter shows its subtitle again', () => {
            mountModal();
            chip('1-a').dataset.tooltip = 'English, French, .idx';
            pickLanguage('fr');
            expect(chip('1-a').dataset.tooltip).toBe('English, French, .idx\nHidden by the filters. Click to show it.');
            pickLanguage('');
            expect(chip('1-a').dataset.tooltip).toBe('English, French, .idx');
        });

        it('escapes the search text it repeats', () => {
            mountModal();
            searchFor('<img src=x>');

            expect(bar().querySelector('img')).toBeNull();
            expect(barText()).toContain('the search is “<img src=x>”');
        });

        it('counts what each toggle covers and quiets one that covers none', () => {
            mountModal();
            const counts = () => ['external', 'embedded', 'image_based'].map((kind) => toggle(kind).querySelector('.chip__count').textContent);

            expect(counts()).toEqual(['1', '4', '1']);
            toggle('embedded').click();
            expect(counts()).toEqual(['1', '4', '1']);

            row('1-c').remove();
            applyFilters();
            expect(counts()).toEqual(['1', '3', '0']);
            expect(toggle('image_based').classList.contains('chip--muted')).toBe(true);
            expect(toggle('external').classList.contains('chip--muted')).toBe(false);
        });

        it('keeps a received file count in the status over the hidden count', () => {
            mountModal();
            block(1).dataset.receivedCount = '2';
            applyFilters();

            expect(status(1)).toBe('2 received');
        });
    });

    describe('Show All', () => {
        it('turns on every kind, every language and an empty search, and remembers nothing', () => {
            mountModal({language: 'fr'});
            toggle('external').click();
            searchFor('track');
            post.mockClear();

            showAll().click();

            expect(pressed()).toEqual(['true', 'true', 'true']);
            expect(document.querySelector('[data-subtitle-tree]').dataset.language).toBe('');
            expect(document.querySelector('.sm-tools .search-field-input').value).toBe('');
            expect(document.querySelectorAll('.sm-row-track[hidden]')).toHaveLength(0);
            expect(bar().hidden).toBe(true);
            expect(post).not.toHaveBeenCalled();
            expect(document.activeElement.getAttribute('role')).toBe('treeitem');
        });

        it('shows All Languages in the picker without remembering it', () => {
            mountModal();
            const holder = document.querySelector('.sm-language');
            holder.replaceChildren();
            createComboBox({container: holder, name: 'language', options: [{value: '', label: 'All Languages'}, {value: 'fr', label: 'French'}], selectedValue: ''});
            getComboboxFromElement(holder).setValue('fr');
            expect(barText()).toBe('4 subtitles are hidden: Image-based is off and the language is French.');
            post.mockClear();

            showAll().click();

            expect(getComboboxFromElement(holder).getValue()).toBe('');
            expect(post).not.toHaveBeenCalled();
        });

        it('remembers a toggle pressed after it', () => {
            mountModal();
            showAll().click();
            toggle('external').click();

            expect(post.mock.calls.map((call) => Object.fromEntries(call[1].body.entries()))).toEqual([{_csrf: 'test-csrf', field: 'external', value: '0'}]);
        });

        it('keeps the filters of the window when the tree is drawn again, and forgets them in the next window', () => {
            mountModal();
            showAll().click();
            searchFor('low water');

            // A refresh draws the filter bar and the tree again, in the saved state.
            const fresh = document.createElement('div');
            fresh.innerHTML = modalHtml();
            document.querySelector('.sm-tools').replaceWith(fresh.querySelector('.sm-tools'));
            const tree = fresh.querySelector('[data-subtitle-tree]');
            document.querySelector('[data-subtitle-tree]').replaceWith(tree);
            tree.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));

            expect(pressed()).toEqual(['true', 'true', 'true']);
            expect(document.querySelector('.sm-tools .search-field-input').value).toBe('low water');
            expect(block(1).hidden).toBe(true);

            document.body.innerHTML = '';
            mountModal();
            expect(pressed()).toEqual(['true', 'true', 'false']);
        });
    });

    describe('a dimmed chip', () => {
        it('shows its row, turns on what hides it alone, and does not check it', () => {
            mountModal();
            block(1).querySelector('.sm-chev').click();
            toggle('external').click();
            post.mockClear();
            expect(chip('1-c').dataset.tooltip).toBe('Hidden by the filters. Click to show it.');

            chip('1-c').click();

            expect(pressed()).toEqual(['false', 'true', 'true']);
            expect(row('1-c').hidden).toBe(false);
            expect(block(1).classList.contains('is-open')).toBe(true);
            expect(row('1-c').classList.contains('is-focused')).toBe(true);
            expect(document.activeElement).toBe(row('1-c'));
            expect(scrolled).toHaveBeenCalledWith(row('1-c'));
            expect(selectedSources()).toEqual([]);
            expect(post).not.toHaveBeenCalled();
            expect(window.htmx.ajax).toHaveBeenLastCalledWith('GET', expect.stringContaining('embedded%3A1%3Auid%3A555'), expect.anything());
            expect(chip('1-c').title).toBe('');
        });

        it('clears the language and the search when they hide it', () => {
            mountModal({language: 'en'});
            searchFor('pilot');
            chip('2-a').click();

            expect(document.querySelector('[data-subtitle-tree]').dataset.language).toBe('');
            expect(document.querySelector('.sm-tools .search-field-input').value).toBe('');
            expect(row('2-a').hidden).toBe(false);
            expect(pressed()).toEqual(['true', 'true', 'false']);
        });

        it('shows its row from the +N menu, whose entry is no checkbox while it is dimmed', () => {
            mountModal();
            const more = /** @type {HTMLElement} */ (document.querySelector('.sm-lc--more'));
            const entry = /** @type {HTMLElement} */ (document.querySelector('.sm-menu [data-source="2-b"]'));
            toggle('embedded').click();
            expect(entry.classList.contains('is-filtered')).toBe(true);
            expect(entry.getAttribute('role')).toBe('menuitem');
            expect(entry.hasAttribute('aria-checked')).toBe(false);

            more.click();
            entry.click();

            expect(more.parentElement.querySelector('.sm-menu').hidden).toBe(true);
            expect(row('2-b').hidden).toBe(false);
            expect(block(2).classList.contains('is-open')).toBe(true);
            expect(selectedSources()).toEqual([]);
            expect(entry.getAttribute('role')).toBe('menuitemcheckbox');
            expect(entry.getAttribute('aria-checked')).toBe('false');
        });
    });

    describe('a hidden check mark', () => {
        const statusLine = () => document.querySelector('[data-subtitle-status]').textContent;

        it('is kept and left out of the selection, its count and its checkboxes', () => {
            mountModal();
            chip('1-a').click();
            chip('1-b').click();
            const fileBox = block(1).querySelector('.sm-row-video .sm-check');
            expect(fileBox.checked).toBe(true);

            searchFor('.en.srt');

            expect(selectedSources()).toEqual([KEYS.external]);
            expect(statusLine()).toBe('1 subtitle selected in 1 file. 1 selected subtitle is hidden and left out.');
            expect(document.querySelector('[data-subtitle-sum]').textContent).toBe('1 subtitle in 1 file, 1 hidden and left out');
            expect(fileBox.checked).toBe(true);
            expect(fileBox.indeterminate).toBe(false);
            expect(chip('1-b').classList.contains('is-on')).toBe(true);
            expect(chip('1-b').classList.contains('is-filtered')).toBe(true);

            searchFor('');
            expect(selectedSources()).toEqual([KEYS.external, KEYS.embedded]);
            expect(statusLine()).toBe('2 subtitles selected in 1 file');
        });

        it('disables a file checkbox that covers no shown subtitle, and the actions', () => {
            mountModal();
            chip('1-a').click();
            toggle('external').click();
            toggle('embedded').click();

            expect(block(1).querySelector('.sm-row-video .sm-check').disabled).toBe(true);
            expect(statusLine()).toBe('Nothing selected. 1 selected subtitle is hidden and left out.');
            expect(document.querySelector('[data-subtitle-action="clean"]').disabled).toBe(true);
            const clear = /** @type {HTMLButtonElement} */ (document.querySelector('[data-action="subtitles.clear"]'));
            expect(clear.disabled).toBe(false);

            clear.click();
            showAll().click();
            expect(selectedSources()).toEqual([]);
        });

        it('never reaches step 2', async () => {
            mountModal();
            chip('1-a').click();
            chip('1-b').click();
            toggle('external').click();
            post.mockClear();
            post.mockImplementation(() => Promise.resolve(new Response('', {status: 500})));

            document.querySelector('[data-subtitle-action="name"]').click();
            await vi.waitFor(() => expect(post).toHaveBeenCalled());

            const body = JSON.parse(post.mock.calls[0][1].body);
            expect(body.sources.map((source) => source.key)).toEqual([KEYS.embedded]);
        });
    });

    describe('opening on subtitle files', () => {
        it('checks, focuses and scrolls to the file, and shows what a saved filter would hide', () => {
            const modal = modalHtml({opened: '1-a'}).replace('aria-pressed="true" data-kind="external"', 'aria-pressed="false" data-kind="external"');
            const anchor = document.createElement('div');
            anchor.id = 'ctx-dialog-anchor';
            anchor.innerHTML = modal;
            document.body.appendChild(anchor);
            anchor.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));

            expect(selectedSources()).toEqual([KEYS.external]);
            expect(row('1-a').classList.contains('is-focused')).toBe(true);
            expect(document.activeElement).toBe(row('1-a'));
            expect(scrolled).toHaveBeenCalledWith(row('1-a'));
            expect(pressed()).toEqual(['true', 'true', 'false']);
            expect(row('1-b').hidden).toBe(false);
            expect(post).not.toHaveBeenCalled();
        });

        it('checks every opened file, opens their file rows, and focuses the first', () => {
            mountModal({opened: '1-b 2-a'});

            expect(selectedSources()).toEqual([KEYS.embedded, KEYS.french]);
            expect(block(2).classList.contains('is-open')).toBe(true);
            expect(row('1-b').classList.contains('is-focused')).toBe(true);
        });

        it('previews the opened file the server names first, where the walk of a Review starts, whatever the tree order', () => {
            mountModal({opened: '2-a 1-b'});

            expect(selectedSources()).toEqual([KEYS.embedded, KEYS.french]);
            expect(row('2-a').classList.contains('is-focused')).toBe(true);
            expect(row('1-b').classList.contains('is-focused')).toBe(false);
        });

        it('moves the preview to the next subtitle of a walk and leaves what is selected as it was', () => {
            mountModal({opened: '1-b 2-a'});

            showSource('1-a');

            expect(selectedSources()).toEqual([KEYS.embedded, KEYS.french]);
            expect(row('1-a').classList.contains('is-focused')).toBe(true);
            expect(row('1-b').classList.contains('is-focused')).toBe(false);
        });

        it('checks nothing for a video or a folder', () => {
            mountModal();

            expect(selectedSources()).toEqual([]);
            expect(scrolled).not.toHaveBeenCalled();
        });

        it('scrolls to an opened file that no video claims', () => {
            const anchor = document.createElement('div');
            anchor.innerHTML = modalHtml().replace('<p data-subtitle-filter-empty', '<div class="sm-unmatched-row is-opened"></div><p data-subtitle-filter-empty');
            document.body.appendChild(anchor);
            anchor.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));

            expect(scrolled).toHaveBeenCalledWith(document.querySelector('.sm-unmatched-row'));
            expect(selectedSources()).toEqual([]);
        });

        it('previews a shown subtitle first', () => {
            const anchor = document.createElement('div');
            anchor.innerHTML = modalHtml().replace('aria-pressed="true" data-kind="external"', 'aria-pressed="false" data-kind="external"');
            document.body.appendChild(anchor);
            anchor.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));

            expect(row('1-b').classList.contains('is-focused')).toBe(true);
        });
    });

    describe('the Tab key', () => {
        const reachable = () => Array.from(document.querySelectorAll('[role="treeitem"][tabindex="0"]'));

        it('still reaches a shown row when a filter hides the one it reached', () => {
            mountModal();
            chip('1-c').click();
            expect(reachable()).toEqual([row('1-c')]);

            toggle('image_based').click();

            expect(reachable()).toEqual([block(1).querySelector('.sm-row-video')]);
        });

        it('reaches the same row after its block was drawn again, and gives it the focus back', () => {
            mountModal();
            chip('1-c').click();
            const old = block(1);
            const fresh = /** @type {HTMLElement} */ (old.cloneNode(true));
            fresh.querySelectorAll('[tabindex="0"]').forEach((node) => node.setAttribute('tabindex', '-1'));

            old.dispatchEvent(new CustomEvent('htmx:beforeSwap', {bubbles: true}));
            old.replaceWith(fresh);
            fresh.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));

            expect(reachable()).toEqual([row('1-c')]);
            expect(document.activeElement).toBe(row('1-c'));
        });
    });
});
