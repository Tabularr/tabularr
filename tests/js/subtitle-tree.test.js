/**
 * The Edit Subtitles tree: check marks kept together across chip, menu entry and row, the file
 * checkbox, filters that dim chips rather than remove them, the two checkbox menus and
 * Escape, the remembered filters, and keyboard use of the tree. What the filters say they hide,
 * the check marks they hide, and opening on subtitle files are in subtitle-filters.test.js.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {applyFilters, focusedPreviewKey, resetTree, selectedSources} from 'app/subtitle-tree';
import 'app/subtitle-manager';
import {KEYS, mountModal} from './support/subtitle-manager-fixture.js';

/** @param {string} id */
const row = (id) => /** @type {HTMLElement} */ (document.querySelector(`.sm-row-track[data-source="${id}"]`));
/** @param {string} id */
const chip = (id) => /** @type {HTMLElement} */ (document.querySelector(`.sm-chips .sm-lc[data-source="${id}"]`));

/** @param {HTMLInputElement} box */
function checkBox(box) {
    box.checked = !box.checked;
    box.dispatchEvent(new Event('change', {bubbles: true}));
}

/** @param {string} key */
function press(key) {
    const target = /** @type {HTMLElement} */ (document.activeElement);
    target.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true}));
}

/** @param {string} text */
function searchFor(text) {
    const search = /** @type {HTMLInputElement} */ (document.querySelector('.sm-tools .search-field-input'));
    search.value = text;
    search.dispatchEvent(new Event('input', {bubbles: true}));
}

describe('the Edit Subtitles tree', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let post;

    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        post = vi.fn(() => Promise.resolve(new Response('{"ok":true}')));
        vi.stubGlobal('fetch', post);
        window.htmx = {ajax: vi.fn(() => Promise.resolve())};
    });

    afterEach(() => {
        resetTree();
        vi.unstubAllGlobals();
        delete window.htmx;
        document.body.innerHTML = '';
    });

    it('keeps a chip, its row and its checkbox checked together', () => {
        mountModal();

        chip('1-b').click();

        expect(row('1-b').getAttribute('aria-checked')).toBe('true');
        expect(row('1-b').querySelector('.sm-check').checked).toBe(true);
        expect(chip('1-b').classList.contains('is-on')).toBe(true);
        expect(selectedSources()).toEqual([KEYS.embedded]);

        checkBox(row('1-b').querySelector('.sm-check'));

        expect(chip('1-b').classList.contains('is-on')).toBe(false);
        expect(selectedSources()).toEqual([]);
    });

    it('draws the file checkbox as checked, mixed or clear', () => {
        mountModal({imageShown: true});
        const box = document.querySelector('[data-video-id="1"] .sm-row-video .sm-check');

        chip('1-a').click();
        expect(box.indeterminate).toBe(true);
        expect(document.querySelector('[data-video-id="1"] .sm-row-video').getAttribute('aria-checked')).toBe('mixed');

        checkBox(box);
        expect(selectedSources()).toEqual([KEYS.external, KEYS.embedded, KEYS.image]);
        expect(box.checked).toBe(true);

        checkBox(box);
        expect(selectedSources()).toEqual([]);
    });

    it('checks only the subtitles the filters show from the file checkbox', () => {
        mountModal();

        checkBox(document.querySelector('[data-video-id="1"] .sm-row-video .sm-check'));

        expect(selectedSources()).toEqual([KEYS.external, KEYS.embedded]);
    });

    it('selects all shown subtitles and reflects a mixed selection', () => {
        mountModal();
        const all = /** @type {HTMLInputElement} */ (document.querySelector('.sm-tree-head .sm-check'));

        expect(all.checked).toBe(false);
        checkBox(all);
        expect(selectedSources()).toEqual([KEYS.external, KEYS.embedded, KEYS.french, KEYS.german]);
        expect(all.checked).toBe(true);

        document.querySelector('[data-kind="embedded"]').click();
        expect(all.checked).toBe(true);
        checkBox(all);
        expect(selectedSources()).toEqual([]);
        expect(all.indeterminate).toBe(false);

        document.querySelector('[data-kind="embedded"]').click();
        expect(selectedSources()).toEqual([KEYS.embedded, KEYS.french, KEYS.german]);
        expect(all.indeterminate).toBe(true);
    });

    it('hides the rows a filter leaves out and dims their chips without removing them', () => {
        mountModal();
        expect(row('1-c').hidden).toBe(true);
        expect(chip('1-c').classList.contains('is-filtered')).toBe(true);

        document.querySelector('[data-kind="embedded"]').click();

        expect(row('1-b').hidden).toBe(true);
        expect(chip('1-b').classList.contains('is-filtered')).toBe(true);
        expect(chip('1-b').isConnected).toBe(true);
        expect(row('1-a').hidden).toBe(false);
        expect(post).toHaveBeenCalledWith('/ui/subtitles/view', expect.objectContaining({method: 'POST'}));
        expect(Object.fromEntries(post.mock.calls[0][1].body.entries())).toEqual({_csrf: 'test-csrf', field: 'embedded', value: '0'});
    });

    it('filters by language and by the text of a file row', () => {
        mountModal();
        const language = /** @type {HTMLInputElement} */ (document.querySelector('input[name="language"]'));
        language.value = 'fr';
        language.dispatchEvent(new Event('change', {bubbles: true}));

        expect(row('1-a').hidden).toBe(true);
        expect(row('2-a').hidden).toBe(false);
        expect(row('2-b').hidden).toBe(true);

        const search = /** @type {HTMLInputElement} */ (document.querySelector('.sm-tools .search-field-input'));
        search.value = 'low water';
        search.dispatchEvent(new Event('input', {bubbles: true}));

        expect(document.querySelector('[data-video-id="1"]').hidden).toBe(true);
        expect(document.querySelector('[data-video-id="2"]').hidden).toBe(false);

        search.value = 'nothing like this';
        search.dispatchEvent(new Event('input', {bubbles: true}));
        expect(document.querySelector('[data-subtitle-filter-empty]').hidden).toBe(false);
    });

    it.each([
        ['track title', '  cOmMeNtArY  ', '<span class="sm-nm">Director Commentary</span>'],
        ['external filename tooltip', 'full-subtitle.en.srt', '<span class="sm-nm"><span title="full-subtitle.en.srt">.en.srt</span></span>'],
        ['language name', 'English', '<span data-col="language">English</span>'],
        ['format', 'ASS', '<span data-col="format">ASS</span>'],
        ['default flag', 'default', '<span data-col="flags"><span class="sm-flag is-on" title="Default"></span></span>'],
        ['forced flag', 'forced', '<span data-col="flags"><span class="sm-flag is-on" title="Forced"></span></span>'],
        ['hearing impaired flag', 'hearing impaired', '<span data-col="flags"><span class="sm-flag is-on" title="Hearing impaired, set by the track\'s flag"></span></span>'],
        ['cue count', '1,234', '<span data-col="cues">1,234</span>'],
        ['status', 'reads as', '<span data-col="status"><span title="Its text reads as German.">Reads as de</span></span>'],
        ['status tooltip', 'German', '<span data-col="status"><span title="Its text reads as German.">Reads as de</span></span>'],
    ])('filters by %s and keeps the matching subtitle under its video', (_field, text, markup) => {
        mountModal();
        row('1-b').insertAdjacentHTML('beforeend', markup);

        searchFor(text);

        expect(row('1-b').hidden).toBe(false);
        expect(row('1-a').hidden).toBe(true);
        expect(chip('1-b').classList.contains('is-filtered')).toBe(false);
        expect(chip('1-a').classList.contains('is-filtered')).toBe(true);
        expect(document.querySelector('[data-video-id="1"]').hidden).toBe(false);
        expect(document.querySelector('[data-video-id="2"]').hidden).toBe(true);
        checkBox(document.querySelector('.sm-tree-head .sm-check'));
        expect(selectedSources()).toEqual([KEYS.embedded]);
    });

    it('keeps episode title and filename matches subject to the subtitle filters', () => {
        mountModal();
        searchFor('Pilot');
        expect(row('1-a').hidden).toBe(false);
        expect(row('1-b').hidden).toBe(false);
        expect(row('1-c').hidden).toBe(true);
        expect(document.querySelector('[data-video-id="2"]').hidden).toBe(true);

        searchFor('Show - S01E02');
        expect(document.querySelector('[data-video-id="1"]').hidden).toBe(true);
        expect(document.querySelector('[data-video-id="2"]').hidden).toBe(false);
        expect(row('2-a').hidden).toBe(false);
        expect(row('2-b').hidden).toBe(false);
    });

    it('combines track text with origin, image and language filters and restores rows when cleared', () => {
        mountModal();
        row('1-a').querySelector('.sm-nm').textContent = 'Commentary';
        row('1-b').querySelector('.sm-nm').textContent = 'Commentary';
        row('1-c').querySelector('.sm-nm').textContent = 'Commentary';
        searchFor('commentary');
        document.querySelector('[data-kind="external"]').click();
        expect(row('1-a').hidden).toBe(true);
        expect(row('1-b').hidden).toBe(false);
        expect(row('1-c').hidden).toBe(true);

        const language = document.querySelector('input[name="language"]');
        language.value = 'fr';
        language.dispatchEvent(new Event('change', {bubbles: true}));
        expect(row('1-b').hidden).toBe(true);
        expect(document.querySelector('[data-video-id="1"]').hidden).toBe(false);
        expect(document.querySelector('[data-video-id="2"]').hidden).toBe(true);
        searchFor('');
        expect(row('2-a').hidden).toBe(false);
        expect(row('1-b').hidden).toBe(true);
        expect(document.querySelector('[data-video-id="2"]').hidden).toBe(false);
    });

    it('filters untagged subtitles with No Language and remembers the choice', () => {
        mountModal();
        row('1-b').dataset.language = '??';
        const language = document.querySelector('input[name="language"]');
        language.value = '??';
        language.dispatchEvent(new Event('change', {bubbles: true}));

        expect(row('1-b').hidden).toBe(false);
        expect(row('1-a').hidden).toBe(true);
        expect(row('2-a').hidden).toBe(true);
        expect(Object.fromEntries(post.mock.calls.at(-1)[1].body.entries())).toEqual({_csrf: 'test-csrf', field: 'language', value: '??'});
        checkBox(document.querySelector('.sm-tree-head .sm-check'));
        expect(selectedSources()).toEqual([KEYS.embedded]);
    });

    it('reapplies a text search when new detail cells arrive', () => {
        mountModal();
        searchFor('Unreadable');
        expect(document.querySelector('[data-video-id="1"]').hidden).toBe(true);
        row('1-b').insertAdjacentHTML('beforeend', '<span data-col="status">Unreadable</span>');
        applyFilters();
        expect(row('1-b').hidden).toBe(false);
        expect(document.querySelector('[data-video-id="1"]').hidden).toBe(false);
    });

    it('opens the +N menu, checks from it and closes on Escape without closing the modal', () => {
        mountModal();
        const escapeReachedDocument = vi.fn();
        document.addEventListener('keydown', escapeReachedDocument);
        const more = document.querySelector('.sm-lc--more');

        more.click();
        const menu = more.parentElement.querySelector('.sm-menu');
        expect(menu.hidden).toBe(false);
        expect(more.getAttribute('aria-expanded')).toBe('true');

        menu.querySelector('[data-source="2-b"]').click();
        expect(menu.querySelector('[data-source="2-b"]').getAttribute('aria-checked')).toBe('true');
        expect(more.classList.contains('has-on')).toBe(true);
        expect(selectedSources()).toEqual([KEYS.german]);

        press('Escape');
        expect(menu.hidden).toBe(true);
        expect(document.activeElement).toBe(more);
        expect(escapeReachedDocument).not.toHaveBeenCalled();
        document.removeEventListener('keydown', escapeReachedDocument);
    });

    it('hides a column and remembers the columns shown', () => {
        mountModal();
        document.querySelector('[data-action="subtitles.open-columns"]').click();

        document.querySelector('[data-column="flags"]').click();

        expect(document.querySelector('[data-subtitle-tree]').classList.contains('sm-hide-flags')).toBe(true);
        expect(Object.fromEntries(post.mock.calls.at(-1)[1].body.entries())).toEqual({_csrf: 'test-csrf', field: 'columns', value: 'language'});
    });

    it('opens a file row, and reads its text only once it is on screen', () => {
        const observed = [];
        vi.stubGlobal('IntersectionObserver', class {
            constructor(callback) {
                this.callback = callback;
            }

            observe(target) {
                observed.push(target);
                this.callback([{target, isIntersecting: true}]);
            }

            unobserve() {}

            disconnect() {}
        });
        mountModal();

        document.querySelector('[data-video-id="2"] .sm-chev').click();

        const block = document.querySelector('[data-video-id="2"]');
        expect(block.classList.contains('is-open')).toBe(true);
        expect(block.querySelector('.sm-tracks').hidden).toBe(false);
        expect(observed).toEqual([], 'A file with nothing to read is never fetched.');

        block.dataset.details = 'unread';
        document.querySelector('[data-video-id="2"] .sm-chev').click();
        document.querySelector('[data-video-id="2"] .sm-chev').click();

        expect(window.htmx.ajax).toHaveBeenCalledWith('GET', '/partials/subtitles/video?video_id=2&open=1', {source: block, target: block, swap: 'outerHTML'});
    });

    it('moves through the tree with the keyboard, opens a file and checks with Space', () => {
        mountModal();
        const first = document.querySelector('[role="treeitem"][tabindex="0"]');
        first.focus();

        press('ArrowDown');
        expect(document.activeElement).toBe(row('1-a'));
        press(' ');
        expect(selectedSources()).toEqual([KEYS.external]);

        press('End');
        expect(document.activeElement.querySelector('.sm-ep').textContent).toBe('S01E02');
        press('ArrowRight');
        expect(document.activeElement.getAttribute('aria-expanded')).toBe('true');
        press('ArrowRight');
        expect(document.activeElement).toBe(row('2-a'));
        press('ArrowLeft');
        expect(document.activeElement.querySelector('.sm-ep').textContent).toBe('S01E02');
        press('ArrowLeft');
        expect(document.activeElement.getAttribute('aria-expanded')).toBe('false');
        press(' ');
        expect(selectedSources()).toEqual([KEYS.external, KEYS.french, KEYS.german]);
    });

    it('focuses the first text subtitle of an open file and asks for its preview', () => {
        mountModal();

        expect(row('1-a').classList.contains('is-focused')).toBe(true);
        expect(window.htmx.ajax).toHaveBeenCalledWith(
            'GET',
            '/partials/subtitles/preview?source=' + encodeURIComponent(KEYS.external).replace(/%20/g, '+'),
            expect.objectContaining({swap: 'innerHTML'}),
        );

        row('1-b').click();
        expect(row('1-b').classList.contains('is-focused')).toBe(true);
        expect(row('1-a').classList.contains('is-focused')).toBe(false);
    });

    it('lets the checkbox label select a track without opening its preview', () => {
        mountModal();
        const previewCalls = window.htmx.ajax.mock.calls.length;

        row('1-b').querySelector('.checkbox-hit-area').click();

        expect(selectedSources()).toEqual([KEYS.embedded]);
        expect(row('1-a').classList.contains('is-focused')).toBe(true);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(previewCalls);
    });

    it('toggles action selection with Ctrl-click without changing the preview', () => {
        mountModal();
        const previewCalls = window.htmx.ajax.mock.calls.length;

        row('1-b').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true}));
        expect(selectedSources()).toEqual([KEYS.embedded]);
        expect(row('1-b').getAttribute('aria-checked')).toBe('true');
        expect(row('1-a').classList.contains('is-focused')).toBe(true);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(previewCalls);

        row('1-b').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true}));
        expect(selectedSources()).toEqual([]);
    });

    it('uses Meta-click for selection on platforms with a Command key', () => {
        mountModal();

        row('1-b').dispatchEvent(new MouseEvent('click', {bubbles: true, metaKey: true}));

        expect(selectedSources()).toEqual([KEYS.embedded]);
    });

    it('leaves a Ctrl-click on a Mac to the menu, as macOS sends it as a right-click, and checks with Cmd', () => {
        document.documentElement.dataset.commandKey = 'Cmd';
        try {
            mountModal();
            row('1-b').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true}));
            expect(selectedSources()).toEqual([]);
            expect(row('1-a').classList.contains('is-focused')).toBe(true);

            row('1-b').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, metaKey: true}));
            expect(selectedSources()).toEqual([KEYS.embedded]);
        } finally {
            delete document.documentElement.dataset.commandKey;
        }
    });

    it('names the key of the focused subtitle for the preview, and moves the focus to the first subtitle shown when its row is gone', () => {
        const modal = mountModal();
        expect(focusedPreviewKey()).toBe(KEYS.external);

        row('1-b').click();
        expect(focusedPreviewKey()).toBe(KEYS.embedded);

        const focused = vi.fn();
        modal.addEventListener('subtitles:focus', focused);
        row('1-b').remove();
        expect(focusedPreviewKey()).toBe('');
        expect(focused).toHaveBeenCalledTimes(1);
        expect(/** @type {CustomEvent<{key: string}>} */ (focused.mock.calls[0][0]).detail.key).toBe(KEYS.external);
        expect(focusedPreviewKey()).toBe(KEYS.external);
    });
});
