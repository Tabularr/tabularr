/**
 * Tests for top-search.js. Suggestion dropdown visibility, keyboard
 * highlight cycling, and dismissal.
 *
 * Mirrors: web/assets/js/app/top-search.js
 */

import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest';

// jsdom does not implement scrollIntoView; highlightItem() calls it on the
// highlighted row, so without this stub every highlight throws.
beforeAll(() => {
    Element.prototype.scrollIntoView = vi.fn();
});

// top-search only calls into these for Enter-commit flows; mock them so the
// deep detail-panel/filters chains stay out of this DOM-focused suite.
vi.mock('app/detail-panel', () => ({ selectSuggestionTitle: vi.fn() }));
// Both filters doubles keep the one behavior top-search depends on: taking a
// staged commit off the board. A spy that only records would leave the flag set
// and let the next assertion see a commit nobody asked for.
vi.mock('app/filters', async () => {
    const { appState } = await import('app/state');
    return {
        cancelFilterAutoApply: vi.fn(() => { appState._topSearchCommitPending = false; }),
        // A jump with Keep Search off empties the box, which the typed search has to survive.
        beginJump: vi.fn(() => {
            appState._topSearchCommitPending = false;
            const box = document.getElementById('top-search');
            if (box) {
                box.value = '';
            }
        }),
        queueFilterAutoApply: vi.fn(() => { appState._topSearchCommitPending = false; }),
        submitFilters: vi.fn(),
    };
});
vi.mock('app/temp-filter', () => ({ applySearchHintFilter: vi.fn() }));
vi.mock('app/toast', () => ({ toast: { error: vi.fn() } }));
vi.mock('app/csrf', () => ({
    postForm: vi.fn(() => Promise.resolve({ ok: true })),
}));
// The tab state a suggestions request carries, which a case sets for itself.
vi.mock('app/control-registry', async (importOriginal) => ({
    ...(await importOriginal()),
    collectTabState: vi.fn(() => ({})),
}));
// The real lookup stays, so a case can hand back a footer double for one call.
vi.mock('app/combobox', async (importOriginal) => {
    const original = await importOriginal();
    return { ...original, getComboboxFromElement: vi.fn(original.getComboboxFromElement) };
});

import { selectSuggestionTitle } from 'app/detail-panel';
import { beginJump, cancelFilterAutoApply, queueFilterAutoApply, submitFilters } from 'app/filters';
import { postForm } from 'app/csrf';
import { appState } from 'app/state';
import { applySearchHintFilter } from 'app/temp-filter';
import { toast } from 'app/toast';
import { installActionDelegation } from 'app/actions';
import { getComboboxFromElement } from 'app/combobox';
import { hasOpenLayer, resetEscapeLayersForTests } from 'app/escape-layers';
import { collectTabState } from 'app/control-registry';
import { runPageInit } from 'app/page-init';
import {
    fittingTopSearchPlaceholder,
    hideTopSearchSuggestions,
    initTopSearchDismissal,
    initTopSearchPlaceholder,
    SHORT_TOP_SEARCH_PLACEHOLDER,
    showTopSearchSuggestionsIfReady,
    TOP_SEARCH_PLACEHOLDER_MARGIN,
} from 'app/top-search';

/** Let the deferred "has focus settled outside the search area?" check run. */
const settleFocus = () => new Promise((resolve) => setTimeout(resolve, 0));

/** @param {number} count */
function buildTopSearchDom(count = 2) {
    // The type filter is a combobox: a focusable input plus the hidden field that
    // carries the value. Both halves matter here. Production lays that input over
    // the icon at opacity 0 as the click target, so clicking the filter TAKES FOCUS,
    // which is why it used to read as "left the search box" and ran the keyword search.
    document.body.innerHTML = `
        <div class="top-search-shell">
            <input id="top-search" type="text">
            <div id="top-search-type-filter">
                <input id="top-search-type-combo-input" type="text">
                <input name="types" type="hidden" value="movie,series,episode,artist,album,track,person,file">
            </div>
            <div id="top-search-suggestions"></div>
        </div>`;
    const suggestions = document.getElementById('top-search-suggestions');
    for (let i = 0; i < count; i++) {
        const item = document.createElement('div');
        item.className = 'search-suggestion-item';
        item.textContent = 'item-' + i;
        suggestions.appendChild(item);
    }
    return {
        input: /** @type {HTMLInputElement} */ (document.getElementById('top-search')),
        suggestions,
    };
}

/** @returns {number} index of the highlighted item, or -1 */
function highlightedIndex() {
    const items = Array.from(document.querySelectorAll('.search-suggestion-item'));
    return items.findIndex((item) => item.classList.contains('is-highlighted'));
}

describe('hideTopSearchSuggestions()', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('empties and hides the dropdown', () => {
        const { suggestions } = buildTopSearchDom(3);
        suggestions.classList.remove('is-hidden');

        hideTopSearchSuggestions();

        expect(suggestions.innerHTML).toBe('');
        expect(suggestions.classList.contains('is-hidden')).toBe(true);
    });

    it('does not throw when the dropdown is absent', () => {
        expect(() => hideTopSearchSuggestions()).not.toThrow();
    });
});

describe('showTopSearchSuggestionsIfReady()', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('shows the suggestions for a typed path, so the Scan This Path the server offered can be chosen', () => {
        const { input, suggestions } = buildTopSearchDom(0);
        suggestions.innerHTML = '<button class="search-suggestion-item search-suggestion-scan-path" type="button" role="option"'
            + ' data-action="scan-this-path" data-path="/media/movies/New Film (2026)">Scan: /media/movies/New Film (2026)</button>';
        suggestions.classList.add('is-hidden');
        input.value = '/media/movies/New Film (2026)';
        input.focus();

        showTopSearchSuggestionsIfReady();

        expect(suggestions.classList.contains('is-hidden')).toBe(false);
        expect(input.getAttribute('aria-expanded')).toBe('true');
    });

    it('reveals the dropdown when the input is focused and content exists', () => {
        const { input, suggestions } = buildTopSearchDom(2);
        suggestions.classList.add('is-hidden');
        input.value = 'big movie';
        input.focus();

        showTopSearchSuggestionsIfReady();

        expect(suggestions.classList.contains('is-hidden')).toBe(false);
    });

    it('stays hidden when the dropdown has no content', () => {
        const { input, suggestions } = buildTopSearchDom(0);
        suggestions.classList.add('is-hidden');
        input.value = 'big movie';
        input.focus();

        showTopSearchSuggestionsIfReady();

        expect(suggestions.classList.contains('is-hidden')).toBe(true);
    });
});

describe('initTopSearchDismissal() keyboard and dismissal wiring', () => {
    /** @type {HTMLInputElement} */
    let input;
    /** @type {HTMLElement} */
    let suggestions;

    /** @param {string} key */
    function pressOnInput(key) {
        input.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
    }

    // Mirror production: initTopSearchDismissal() runs exactly ONCE per page
    // load (global-events initApp), against a shell that lives in the layout
    // and is never swapped. Re-initializing against a rebuilt DOM would leave
    // earlier document-level listeners pointing at detached shells. A
    // scenario the app never produces. So bind once and reset state per test.
    beforeAll(() => {
        ({ input, suggestions } = buildTopSearchDom(3));
        initTopSearchDismissal();
    });

    beforeEach(() => {
        // The module mocks are shared across tests; a stale call from an earlier one
        // would let a "was it called with X?" assertion pass on someone else's click.
        vi.clearAllMocks();
        // Reset per-test state without replacing the bound elements.
        suggestions.innerHTML = '';
        for (let i = 0; i < 3; i++) {
            const item = document.createElement('div');
            item.className = 'search-suggestion-item';
            item.textContent = 'item-' + i;
            suggestions.appendChild(item);
        }
        // Make the list visible with the first row pre-highlighted, matching
        // what the htmx:afterSettle handler does when suggestions arrive.
        suggestions.classList.remove('is-hidden');
        suggestions.dispatchEvent(new Event('htmx:afterSettle'));
        // Remove any leftover outside-click helper elements.
        document.querySelectorAll('[data-test-outside]').forEach((el) => el.remove());
    });

    it('initially highlights the first suggestion after settle', () => {
        expect(highlightedIndex()).toBe(0);
    });

    it('ArrowDown moves the highlight and wraps past the end', () => {
        pressOnInput('ArrowDown');
        expect(highlightedIndex()).toBe(1);
        pressOnInput('ArrowDown');
        expect(highlightedIndex()).toBe(2);
        pressOnInput('ArrowDown');
        expect(highlightedIndex()).toBe(0); // wraps
    });

    it('ArrowUp from the first item wraps to the last', () => {
        pressOnInput('ArrowUp');
        expect(highlightedIndex()).toBe(2);
    });

    it('tells a screen reader which row is highlighted and whether the list is open', () => {
        const items = () => Array.from(suggestions.querySelectorAll('.search-suggestion-item'));
        input.focus();
        showTopSearchSuggestionsIfReady();
        expect(input.getAttribute('aria-expanded')).toBe('true');
        expect(input.getAttribute('aria-activedescendant')).toBe(items()[0].id);
        expect(items().map((item) => item.getAttribute('aria-selected'))).toEqual(['true', 'false', 'false']);
        pressOnInput('ArrowDown');
        expect(input.getAttribute('aria-activedescendant')).toBe(items()[1].id);
        expect(new Set(items().map((item) => item.id)).size).toBe(3);
        hideTopSearchSuggestions();
        expect(input.getAttribute('aria-expanded')).toBe('false');
        expect(input.hasAttribute('aria-activedescendant')).toBe(false);
    });

    it('Escape hides the suggestions and goes no further', () => {
        // The list arrives while the box has focus, which is what shows it and puts it on
        // the Escape stack.
        input.focus();
        suggestions.dispatchEvent(new Event('htmx:afterSettle'));
        let pageHeard = 0;
        const page = () => {
            pageHeard += 1;
        };
        document.addEventListener('keydown', page, true);
        document.addEventListener('keydown', page);

        pressOnInput('Escape');
        document.removeEventListener('keydown', page, true);
        document.removeEventListener('keydown', page);
        input.blur();

        expect(suggestions.classList.contains('is-hidden')).toBe(true);
        expect(pageHeard).toBe(0);
    });

    it('a click outside the shell hides the suggestions', () => {
        // The list arrives while the box has focus, which is what shows it under the menu
        // controller that hides it.
        input.focus();
        suggestions.dispatchEvent(new Event('htmx:afterSettle'));
        const outside = document.createElement('div');
        outside.setAttribute('data-test-outside', '1');
        document.body.appendChild(outside);

        outside.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        outside.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(suggestions.classList.contains('is-hidden')).toBe(true);
    });

    it('a click inside the shell keeps the suggestions open', () => {
        input.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        input.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(suggestions.classList.contains('is-hidden')).toBe(false);
    });

    it('refreshes suggestions when the type filter changes', () => {
        input.value = 'dark';
        const trigger = vi.fn();
        const previousHtmx = window.htmx;
        window.htmx = {trigger};

        try {
            const types = /** @type {HTMLInputElement} */ (document.querySelector('[name="types"]'));
            types.value = 'movie,person';
            types.dispatchEvent(new Event('change', {bubbles: true}));
        } finally {
            window.htmx = previousHtmx;
        }

        expect(trigger).toHaveBeenCalledWith(input, 'input');
        expect(postForm).toHaveBeenCalledWith('/ui/media/search-types', { types: 'movie,person' });
    });

    it('persists the type filter even when the search box is empty', () => {
        input.value = '';
        const types = /** @type {HTMLInputElement} */ (document.querySelector('[name="types"]'));
        types.value = 'movie';
        types.dispatchEvent(new Event('change', { bubbles: true }));

        expect(postForm).toHaveBeenCalledWith('/ui/media/search-types', { types: 'movie' });
    });

    it('reveals loaded artwork and removes failed artwork without removing its fallback', () => {
        suggestions.innerHTML = `
            <span class="suggestion-poster-frame">
                <span class="suggestion-poster-fallback"></span>
                <img data-search-poster class="is-pending">
            </span>
            <span class="suggestion-poster-frame">
                <span class="suggestion-poster-fallback"></span>
                <img data-search-poster class="is-pending">
            </span>`;
        const images = suggestions.querySelectorAll('[data-search-poster]');

        images[0].dispatchEvent(new Event('load'));
        images[1].dispatchEvent(new Event('error'));

        expect(images[0].classList.contains('is-pending')).toBe(false);
        expect(images[1].isConnected).toBe(false);
        expect(suggestions.querySelectorAll('.suggestion-poster-fallback')).toHaveLength(2);
    });

    it('asks again for artwork the server was too busy to send, and removes it only after the last try', () => {
        suggestions.innerHTML = `
            <span class="suggestion-poster-frame">
                <span class="suggestion-poster-fallback"></span>
                <img data-search-poster class="is-pending" src="/media/4/artwork?type=poster" alt="">
            </span>`;
        const image = /** @type {HTMLImageElement} */ (suggestions.querySelector('[data-search-poster]'));

        vi.useFakeTimers();
        try {
            image.dispatchEvent(new Event('error'));
            expect(image.isConnected).toBe(true);
            expect(image.classList.contains('is-pending')).toBe(true);
            vi.runOnlyPendingTimers();
            expect(image.getAttribute('src')).toBe('/media/4/artwork?type=poster&retry=1');
            image.dispatchEvent(new Event('error'));
            vi.runOnlyPendingTimers();
            image.dispatchEvent(new Event('error'));
        } finally {
            vi.useRealTimers();
        }

        expect(image.isConnected).toBe(false);
        expect(suggestions.querySelectorAll('.suggestion-poster-fallback')).toHaveLength(1);
    });

    /** @param {string} action @param {Object} attrs */
    function addSuggestion(action, attrs) {
        suggestions.innerHTML = '';
        const item = document.createElement('a');
        item.className = 'search-suggestion-item';
        item.href = '#result';
        item.setAttribute('data-action', action);
        Object.entries(attrs).forEach(([name, value]) => item.setAttribute(name, value));
        suggestions.appendChild(item);
        return item;
    }

    const PERSON_RULES = [{
        source: 'people',
        field: 'person',
        operator: 'eq',
        values: ['Christopher Nolan'],
    }];

    it('leaves a modified click on a filter result to its link', () => {
        const item = addSuggestion('select-suggestion-filter', {
            'data-filter-rules': JSON.stringify(PERSON_RULES),
        });
        appState._topSearchCommitPending = true;
        const click = new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true});

        item.dispatchEvent(click);

        expect(click.defaultPrevented).toBe(false);
        expect(applySearchHintFilter).not.toHaveBeenCalled();
        expect(cancelFilterAutoApply).toHaveBeenCalled();
        expect(appState._topSearchCommitPending).toBe(false);
    });

    it('does not commit the typed search when a result is middle-clicked', () => {
        const item = addSuggestion('select-suggestion-filter', {
            'data-filter-rules': JSON.stringify(PERSON_RULES),
        });
        appState._topSearchCommitPending = true;

        item.dispatchEvent(new MouseEvent('auxclick', {bubbles: true, cancelable: true, button: 1}));

        expect(cancelFilterAutoApply).toHaveBeenCalled();
        expect(appState._topSearchCommitPending).toBe(false);
        expect(applySearchHintFilter).not.toHaveBeenCalled();
    });

    it('applies a person result in place on the Media Table, without reloading', () => {
        // In-page is not just a speed choice: it is the only version that can CHANGE
        // what is on screen. A reload drops the folder and search text merely because
        // they are ephemeral controls, so the same click on the Media Table used to
        // leave them standing. The new filter then ANDed with the current folder and
        // showed 0 files.
        const item = addSuggestion('select-suggestion-filter', {
            'data-filter-rules': JSON.stringify(PERSON_RULES),
        });

        const assign = vi.fn();
        const realLocation = window.location;
        Object.defineProperty(window, 'location', {
            configurable: true,
            writable: true,
            value: {assign, href: 'http://localhost/media'},
        });

        try {
            const click = new MouseEvent('click', {bubbles: true, cancelable: true});
            item.dispatchEvent(click);
            expect(click.defaultPrevented).toBe(true);
        } finally {
            Object.defineProperty(window, 'location', {
                configurable: true,
                writable: true,
                value: realLocation,
            });
        }

        expect(assign).not.toHaveBeenCalled();
        expect(applySearchHintFilter).toHaveBeenCalledWith(PERSON_RULES, {allLibraries: true});
    });

    it('opens a person result cross-page as an indexed temporary filter', () => {
        const item = addSuggestion('select-suggestion-filter', {
            'data-filter-rules': JSON.stringify(PERSON_RULES),
        });

        const assign = vi.fn();
        const realLocation = window.location;
        Object.defineProperty(window, 'location', {
            configurable: true,
            writable: true,
            value: {assign, href: 'http://localhost/settings'},
        });
        // setup.js declares the Media Table page; this is the cross-page half.
        document.body.setAttribute('data-page', 'settings');

        try {
            item.click();
        } finally {
            document.body.setAttribute('data-page', 'media-table');
            Object.defineProperty(window, 'location', {
                configurable: true,
                writable: true,
                value: realLocation,
            });
        }

        const params = new URLSearchParams(String(assign.mock.calls[0][0]).split('?')[1]);
        expect(JSON.parse(params.get('temp_filters'))).toEqual(PERSON_RULES);
        expect(params.has('filter_preset_id')).toBe(false);
        expect(params.get('library_ids')).toBe('__all__');
    });

    it('opens an episode result selected inside its title', () => {
        // The server renders an entry hit with its title's folder in data-title-path and
        // its own file in data-file-id and data-file-path. The title opens and the file
        // is selected, so the user sees every file of the title with the episode picked.
        // The file path goes over verbatim, because it is what finds the row.
        addSuggestion('select-suggestion-title', {
            'data-title-id': '7',
            'data-title-path': '/series/Show (2001)',
            'data-title-name': 'Show',
            'data-file-id': '900',
            'data-file-path': '/series/Show (2001)/Season 01/S01E02.mkv',
            'data-title': 'Pilot',
        });
        suggestions.classList.remove('is-hidden');
        suggestions.dispatchEvent(new Event('htmx:afterSettle'));

        pressOnInput('Enter');

        expect(selectSuggestionTitle).toHaveBeenCalledWith(
            7,
            '/series/Show (2001)',
            'Show',
            {fileId: 900, filePath: '/series/Show (2001)/Season 01/S01E02.mkv'},
        );
    });

    it('follows the link of a title whose folder a page cannot hold', () => {
        addSuggestion('select-suggestion-title', {
            'data-title-id': '7',
            'data-title-path': '',
            'data-title-name': 'Show',
            'data-file-id': '900',
            'href': '/media/title/7/show?select_file=900',
        });
        suggestions.classList.remove('is-hidden');
        suggestions.dispatchEvent(new Event('htmx:afterSettle'));
        const assign = vi.fn();
        const realLocation = window.location;
        Object.defineProperty(window, 'location', {configurable: true, writable: true, value: {assign, href: 'http://localhost/media'}});
        try {
            pressOnInput('Enter');
        } finally {
            Object.defineProperty(window, 'location', {configurable: true, writable: true, value: realLocation});
        }

        expect(assign).toHaveBeenCalledWith('/media/title/7/show?select_file=900');
        expect(selectSuggestionTitle).not.toHaveBeenCalled();
    });

    it('Enter on a highlighted title opens the title page from another page', () => {
        // Regression guard: pressing Enter used to build its own URL, apart from the
        // click's. The keyboard path must produce the same URL as the click: the title
        // page, and No Preset when opening a title drops it, which it does by default. The
        // server gives way on a remembered library that does not hold the title.
        suggestions.innerHTML = '';
        const item = document.createElement('button');
        item.className = 'search-suggestion-item';
        item.setAttribute('data-action', 'select-suggestion-title');
        item.setAttribute('data-title-id', '42');
        item.setAttribute('data-title-path', '/movies/Batman (1989)');
        item.setAttribute('data-title-name', 'Batman');
        item.setAttribute('data-title', 'Batman');
        suggestions.appendChild(item);
        suggestions.classList.remove('is-hidden');
        suggestions.dispatchEvent(new Event('htmx:afterSettle'));

        // jsdom refuses real navigation. Record the assign() instead.
        const assign = vi.fn();
        const realLocation = window.location;
        Object.defineProperty(window, 'location', {
            configurable: true,
            writable: true,
            value: { assign, href: 'http://localhost/settings' },
        });
        // setup.js declares the Media Table page; the bug is the cross-page
        // one, so stand on a settings page for this test.
        document.body.setAttribute('data-page', 'settings');

        try {
            pressOnInput('Enter');
        } finally {
            document.body.setAttribute('data-page', 'media-table');
            Object.defineProperty(window, 'location', {
                configurable: true,
                writable: true,
                value: realLocation,
            });
        }

        expect(assign).toHaveBeenCalledTimes(1);
        const url = String(assign.mock.calls[0][0]);
        const params = new URLSearchParams(url.split('?')[1]);
        expect(url.startsWith('/media/title/42/batman?')).toBe(true);
        expect(params.has('path')).toBe(false);
        expect(params.get('filter_preset_id')).toBe('__none__');
        expect(params.has('library_ids')).toBe(false);
    });

    describe('committing the typed query to the table', () => {
        /** @type {HTMLInputElement} */
        let typeCombo;
        /** @type {HTMLInputElement} */
        let outside;

        beforeEach(() => {
            typeCombo = /** @type {HTMLInputElement} */ (document.getElementById('top-search-type-combo-input'));
            outside = document.createElement('input');
            outside.setAttribute('data-test-outside', '1');
            document.body.appendChild(outside);
            appState._topSearchCommitPending = false;
            input.value = 'dark';
            input.focus();
        });

        it('does not search when the user reaches for the type filter', async () => {
            // The reported bug: the filter icon takes focus to open its menu, the input
            // fires `change` on the way out, and the user got a keyword search they had
            // not asked for. Mid-sentence, from a click that meant "show me fewer kinds".
            typeCombo.focus();
            input.dispatchEvent(new Event('change', { bubbles: true }));
            await settleFocus();

            expect(queueFilterAutoApply).not.toHaveBeenCalled();
            expect(submitFilters).not.toHaveBeenCalled();
            expect(appState._topSearchCommitPending).toBe(true);
        });

        it('runs the staged search once focus finally leaves the search area', async () => {
            // The other half: staging must not swallow the search. `change` fires once
            // per edit, so the commit has to survive the detour and go when the user
            // leaves for the page. From the filter control, not from the input.
            typeCombo.focus();
            input.dispatchEvent(new Event('change', { bubbles: true }));
            await settleFocus();

            outside.focus();
            await settleFocus();

            expect(queueFilterAutoApply).toHaveBeenCalledTimes(1);
        });

        it('searches when the box is left for the page directly', async () => {
            outside.focus();
            input.dispatchEvent(new Event('change', { bubbles: true }));
            await settleFocus();

            expect(queueFilterAutoApply).toHaveBeenCalledTimes(1);
        });

        it('Enter searches once, dropping the commit its own blur staged', async () => {
            appState._topSearchCommitPending = true;
            suggestions.classList.add('is-hidden'); // nothing highlighted → plain text search

            pressOnInput('Enter');
            await settleFocus();

            expect(cancelFilterAutoApply).toHaveBeenCalled();
            expect(submitFilters).toHaveBeenCalledTimes(1);
            expect(queueFilterAutoApply).not.toHaveBeenCalled();
        });

        it('picking a suggestion drops the staged search instead of overwriting the pick', async () => {
            appState._topSearchCommitPending = true;
            const item = addSuggestion('select-suggestion-filter', {
                'data-filter-rules': JSON.stringify(PERSON_RULES),
            });

            item.click();
            outside.focus();
            await settleFocus();

            expect(applySearchHintFilter).toHaveBeenCalledWith(PERSON_RULES, {allLibraries: true});
            expect(queueFilterAutoApply).not.toHaveBeenCalled();
        });
    });

    describe('Search Only Current Library and Folder', () => {
        const shell = () => /** @type {HTMLElement} */ (document.querySelector('.top-search-shell'));

        /**
         * Runs `act` on a settings page and returns the URL it navigated to.
         *
         * @param {() => void} act
         * @returns {URLSearchParams}
         */
        function crossPageParams(act) {
            const assign = vi.fn();
            const realLocation = window.location;
            Object.defineProperty(window, 'location', {
                configurable: true,
                writable: true,
                value: {assign, href: 'http://localhost/settings'},
            });
            document.body.setAttribute('data-page', 'settings');
            try {
                act();
            } finally {
                document.body.setAttribute('data-page', 'media-table');
                Object.defineProperty(window, 'location', {
                    configurable: true,
                    writable: true,
                    value: realLocation,
                });
            }
            expect(assign).toHaveBeenCalledTimes(1);
            return new URLSearchParams(String(assign.mock.calls[0][0]).split('?')[1] || '');
        }

        beforeEach(() => {
            delete shell().dataset.searchAllLibraries;
            delete shell().dataset.jumpKeepsFilterPreset;
            suggestions.classList.add('is-hidden');
            input.value = 'dark';
            input.focus();
        });

        afterEach(() => {
            delete shell().dataset.searchAllLibraries;
            delete shell().dataset.jumpKeepsFilterPreset;
        });

        it('jumps to every library before Enter searches, keeping the typed query', () => {
            pressOnInput('Enter');

            expect(beginJump).toHaveBeenCalledWith('all_libraries');
            expect(input.value).toBe('dark');
            expect(submitFilters).toHaveBeenCalledTimes(1);
            expect(vi.mocked(beginJump).mock.invocationCallOrder[0])
                .toBeLessThan(vi.mocked(submitFilters).mock.invocationCallOrder[0]);
        });

        it('jumps on a repeat of the same text, because every search jumps', () => {
            pressOnInput('Enter');
            input.focus();
            pressOnInput('Enter');

            expect(beginJump).toHaveBeenCalledTimes(2);
        });

        it('never jumps for an empty box, which only removes the search', () => {
            input.value = '   ';
            pressOnInput('Enter');

            expect(beginJump).not.toHaveBeenCalled();
            expect(submitFilters).toHaveBeenCalledTimes(1);
        });

        it('searches inside the current places with the setting off', () => {
            shell().dataset.searchAllLibraries = '0';
            pressOnInput('Enter');

            expect(beginJump).not.toHaveBeenCalled();
            expect(submitFilters).toHaveBeenCalledTimes(1);
        });

        it('jumps when an edited box is left, the commit Enter did not make', async () => {
            const outside = document.createElement('input');
            document.body.appendChild(outside);
            try {
                outside.focus();
                input.dispatchEvent(new Event('change', {bubbles: true}));
                await settleFocus();
            } finally {
                outside.remove();
            }

            expect(beginJump).toHaveBeenCalledWith('all_libraries');
            expect(input.value).toBe('dark');
            expect(queueFilterAutoApply).toHaveBeenCalledTimes(1);
        });

        it('keeps the places for a person pick with the setting off', () => {
            shell().dataset.searchAllLibraries = '0';
            const item = addSuggestion('select-suggestion-filter', {
                'data-filter-rules': JSON.stringify(PERSON_RULES),
            });
            item.click();

            expect(applySearchHintFilter).toHaveBeenCalledWith(PERSON_RULES, {allLibraries: false});
        });

        it('names every library in the URL of a search from another page, and keeps the preset', () => {
            const params = crossPageParams(() => pressOnInput('Enter'));

            expect(params.get('q')).toBe('dark');
            expect(params.has('filter_preset_id')).toBe(false);
            expect(params.get('library_ids')).toBe('__all__');
        });

        it('names No Preset from another page when the jump drops it', () => {
            shell().dataset.jumpKeepsFilterPreset = '0';
            const params = crossPageParams(() => pressOnInput('Enter'));

            expect(params.get('filter_preset_id')).toBe('__none__');
            expect(params.get('library_ids')).toBe('__all__');
        });

        it('follows the Opening a Title switch for a title from another page, not the folder one', () => {
            shell().dataset.jumpKeepsFilterPreset = '0';
            shell().dataset.titleKeepsFilterPreset = '1';
            addSuggestion('select-suggestion-title', {
                'data-title-id': '42',
                'data-title-path': '/movies/Batman (1989)',
                'data-title-name': 'Batman',
                'data-title': 'Batman',
            });
            suggestions.classList.remove('is-hidden');
            suggestions.dispatchEvent(new Event('htmx:afterSettle'));
            try {
                const params = crossPageParams(() => pressOnInput('Enter'));

                expect(params.has('path')).toBe(false);
                expect(params.has('filter_preset_id')).toBe(false);
                expect(params.has('library_ids')).toBe(false);
            } finally {
                delete shell().dataset.titleKeepsFilterPreset;
            }
        });

        it('names the query alone from another page with the setting off', () => {
            shell().dataset.searchAllLibraries = '0';
            const params = crossPageParams(() => pressOnInput('Enter'));

            expect(params.get('q')).toBe('dark');
            expect(params.has('filter_preset_id')).toBe(false);
            expect(params.has('library_ids')).toBe(false);
        });

        it('opens a person pick from another page without the jump when off', () => {
            shell().dataset.searchAllLibraries = '0';
            const item = addSuggestion('select-suggestion-filter', {
                'data-filter-rules': JSON.stringify(PERSON_RULES),
            });
            const params = crossPageParams(() => item.click());

            expect(JSON.parse(params.get('temp_filters'))).toEqual(PERSON_RULES);
            expect(params.has('filter_preset_id')).toBe(false);
            expect(params.has('library_ids')).toBe(false);
        });

        describe('the menu toggle', () => {
            /** @type {HTMLInputElement} */
            let box;

            beforeAll(() => {
                installActionDelegation();
            });

            beforeEach(() => {
                // Search Only Current Library and Folder, which is unchecked while every library is searched.
                box = document.createElement('input');
                box.type = 'checkbox';
                box.checked = false;
                box.setAttribute('data-action-change', 'top-search.toggle-all-libraries');
                shell().appendChild(box);
            });

            afterEach(() => {
                box.remove();
            });

            it('saves the state the box was flipped to and applies it at once', async () => {
                box.click();
                await settleFocus();

                expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.top_search_all_libraries', value: '0'});
                expect(shell().dataset.searchAllLibraries).toBe('0');
            });

            it('fetches the open suggestions again, so their links follow the new setting', async () => {
                const trigger = vi.fn();
                const previousHtmx = window.htmx;
                window.htmx = {trigger};
                appState._lastTopSearchRequestValue = 'dark';
                try {
                    box.click();
                    await settleFocus();
                } finally {
                    window.htmx = previousHtmx;
                }

                expect(appState._lastTopSearchRequestValue).toBeNull();
                expect(trigger).toHaveBeenCalledWith(input, 'input');
            });

            it('puts the setting back when the save fails', async () => {
                vi.mocked(postForm).mockResolvedValueOnce(/** @type {Response} */ ({ok: false}));
                box.click();
                await settleFocus();

                expect(shell().dataset.searchAllLibraries).toBe('1');
                expect(toast.error).toHaveBeenCalledWith('Could not save Search Only Current Library and Folder.');
            });
        });
    });

    it('a drag that starts inside the shell but releases outside keeps the suggestions open', () => {
        const outside = document.createElement('div');
        outside.setAttribute('data-test-outside', '1');
        document.body.appendChild(outside);

        // The press is inside, as a text-selection drag, and the click lands outside.
        input.dispatchEvent(new MouseEvent('pointerdown', { bubbles: true }));
        outside.dispatchEvent(new MouseEvent('click', { bubbles: true, detail: 1 }));

        expect(suggestions.classList.contains('is-hidden')).toBe(false);
    });
});

describe('a Media Table settings save', () => {
    const SAVE_PATH = '/settings/media-table/save';
    const setFooterToggle = vi.fn();
    /** @type {HTMLFormElement} */
    let form;
    /** @type {HTMLElement} */
    let shell;

    /** @param {{path?: string, successful?: boolean}} [options] */
    function save({path = SAVE_PATH, successful = true} = {}) {
        form.dispatchEvent(new CustomEvent('htmx:afterRequest', {
            bubbles: true,
            detail: {successful, requestConfig: {path}, target: document.getElementById('settings-save-status')},
        }));
    }

    beforeEach(() => {
        document.body.dataset.page = 'media-table-settings';
        document.body.innerHTML = `
            <div class="top-search-shell" data-search-all-libraries="1" data-jump-keeps-filter-preset="1">
                <input id="top-search" type="text" value="dark">
                <div id="top-search-type-filter"></div>
            </div>
            <form id="settings-media-table-form" hx-post="${SAVE_PATH}">
                <input type="hidden" name="ui.top_search_all_libraries" value="0">
                <input type="hidden" name="ui.jump_keeps_filter_preset" value="0">
            </form>
            <div id="settings-save-status"></div>`;
        form = /** @type {HTMLFormElement} */ (document.getElementById('settings-media-table-form'));
        shell = /** @type {HTMLElement} */ (document.querySelector('.top-search-shell'));
        vi.clearAllMocks();
        vi.mocked(getComboboxFromElement).mockReturnValue(/** @type {*} */ ({setFooterToggle}));
        runPageInit();
    });

    afterEach(() => {
        delete document.body.dataset.page;
        vi.mocked(getComboboxFromElement).mockReset();
    });

    it('writes the saved values onto the shell and the footer toggle', () => {
        save();

        expect(shell.dataset.searchAllLibraries).toBe('0');
        expect(shell.dataset.jumpKeepsFilterPreset).toBe('0');
        expect(setFooterToggle).toHaveBeenCalledWith(true);
    });

    it('fetches the open suggestions again, because their links carry both values', () => {
        const trigger = vi.fn();
        const previousHtmx = window.htmx;
        window.htmx = {trigger};
        try {
            save();
        } finally {
            window.htmx = previousHtmx;
        }

        expect(trigger).toHaveBeenCalledWith(document.getElementById('top-search'), 'input');
    });

    it('leaves the shell alone after a failed save', () => {
        save({successful: false});

        expect(shell.dataset.searchAllLibraries).toBe('1');
        expect(shell.dataset.jumpKeepsFilterPreset).toBe('1');
        expect(setFooterToggle).not.toHaveBeenCalled();
    });

    it('leaves the shell alone after a request that is not the form save', () => {
        save({path: '/settings/media-table/path-translation'});

        expect(shell.dataset.searchAllLibraries).toBe('1');
        expect(setFooterToggle).not.toHaveBeenCalled();
    });
});

describe('a suggestions request', () => {
    /** @param {HTMLElement} elt */
    function configRequest(elt) {
        const parameters = {q: 'dark', types: 'movie'};
        document.dispatchEvent(new CustomEvent('htmx:configRequest', {detail: {elt, parameters}}));
        return parameters;
    }

    beforeEach(() => {
        buildTopSearchDom(0);
        vi.mocked(collectTabState).mockReturnValue({tab_path: '/media/tv', tab_library_ids: '3'});
    });

    it('carries the tab state beside the typed query', () => {
        expect(configRequest(document.getElementById('top-search'))).toEqual({
            q: 'dark', types: 'movie', tab_path: '/media/tv', tab_library_ids: '3',
        });
    });

    it('leaves every other request alone', () => {
        expect(configRequest(document.getElementById('top-search-suggestions'))).toEqual({q: 'dark', types: 'movie'});
    });
});

describe('one search at a time', () => {
    /** @type {{input: HTMLInputElement, suggestions: HTMLElement}} */
    let dom;
    /** @type {any} */
    let trigger;

    beforeEach(() => {
        dom = buildTopSearchDom(1);
        trigger = vi.fn();
        window.htmx = /** @type {any} */ ({trigger});
        appState._lastTopSearchRequestValue = 'dark';
        const files = document.createElement('div');
        files.className = 'search-suggestions-files';
        dom.suggestions.appendChild(files);
        initTopSearchDismissal();
    });

    afterEach(() => {
        delete (/** @type {any} */ (window)).htmx;
        appState._lastTopSearchRequestValue = null;
    });

    const files = () => /** @type {HTMLElement} */ (document.querySelector('.search-suggestions-files'));
    const aborts = () => trigger.mock.calls.filter((/** @type {any[]} */ call) => call[1] === 'htmx:abort').map((/** @type {any[]} */ call) => call[0]);

    it('drops the titles and the files that have not answered on a new letter', () => {
        dom.input.classList.add('htmx-request');
        files().classList.add('htmx-request');
        dom.input.dispatchEvent(new Event('input', {bubbles: true}));

        expect(aborts()).toEqual([dom.input, files()]);
        expect(appState._lastTopSearchRequestValue).toBeNull();
    });

    it('drops nothing that has answered, so the same text is not asked twice', () => {
        dom.input.dispatchEvent(new Event('input', {bubbles: true}));

        expect(aborts()).toEqual([]);
        expect(appState._lastTopSearchRequestValue).toBe('dark');
    });

    /** @param {string} className */
    function closeMatches(className = '') {
        const close = document.createElement('div');
        close.className = ('search-suggestions-close ' + className).trim();
        dom.suggestions.appendChild(close);

        return close;
    }

    it('drops the close matches that have not answered on a new letter', () => {
        const close = closeMatches('htmx-request');
        dom.input.dispatchEvent(new Event('input', {bubbles: true}));

        expect(aborts()).toEqual([close]);
        expect(close.isConnected).toBe(true);
    });

    it('takes out the close matches that wait for typing to rest, so they are never asked for', () => {
        const close = closeMatches();
        dom.input.dispatchEvent(new Event('input', {bubbles: true}));

        expect(aborts()).toEqual([]);
        expect(close.isConnected).toBe(false);
        expect(appState._lastTopSearchRequestValue).toBeNull();
    });

    it('keeps the close matches that have answered', () => {
        const close = closeMatches();
        close.innerHTML = '<a class="search-suggestion-item"></a>';
        dom.input.dispatchEvent(new Event('input', {bubbles: true}));

        expect(close.isConnected).toBe(true);
        expect(appState._lastTopSearchRequestValue).toBe('dark');
    });

    it('keeps the highlight where it is when the close matches arrive', () => {
        dom.suggestions.insertAdjacentHTML('afterbegin', '<a class="search-suggestion-item"></a>');
        dom.suggestions.classList.remove('is-hidden');
        dom.suggestions.dispatchEvent(new Event('htmx:afterSettle'));
        dom.input.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));
        const close = closeMatches();
        close.innerHTML = '<a class="search-suggestion-item"></a>';
        /** @type {HTMLElement} */ (close.firstElementChild).dispatchEvent(new Event('htmx:afterSettle', {bubbles: true}));

        expect(highlightedIndex()).toBe(1);
    });

    it('sends the tab state with the close matches too', () => {
        vi.mocked(collectTabState).mockReturnValue({tab_path: '/media/tv'});
        const parameters = {part: 'close'};
        document.dispatchEvent(new CustomEvent('htmx:configRequest', {detail: {elt: closeMatches(), parameters}}));

        expect(parameters).toEqual({part: 'close', tab_path: '/media/tv'});
    });

    it('drops the files when the list closes', () => {
        const pending = files();
        pending.classList.add('htmx-request');
        hideTopSearchSuggestions();

        expect(aborts()).toEqual([pending]);
    });

    it('keeps the highlight where it is when the files arrive', () => {
        dom.suggestions.dispatchEvent(new Event('htmx:afterSettle'));
        dom.suggestions.insertAdjacentHTML('afterbegin', '<a class="search-suggestion-item"></a>');
        dom.suggestions.classList.remove('is-hidden');
        dom.input.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));
        expect(highlightedIndex()).toBe(1);

        files().innerHTML = '<a class="search-suggestion-item"></a>';
        /** @type {HTMLElement} */ (files().firstElementChild).dispatchEvent(new Event('htmx:afterSettle', {bubbles: true}));

        expect(highlightedIndex()).toBe(1);
    });

    it('says that the files did not load, in their own place', () => {
        files().dispatchEvent(new Event('htmx:responseError', {bubbles: true}));

        expect(files().textContent).toBe('Could not search files.');
        expect(dom.suggestions.querySelectorAll('.search-suggestion-item')).toHaveLength(1);
    });

    it('says that the search did not load, in place of the answer to an earlier text', () => {
        dom.input.focus();
        dom.input.dispatchEvent(new Event('htmx:sendError', {bubbles: true}));

        expect(dom.suggestions.textContent.trim()).toBe('Could not search.');
        expect(dom.suggestions.querySelectorAll('.search-suggestion-item')).toHaveLength(0);
        expect(dom.input.hasAttribute('aria-activedescendant')).toBe(false);
    });

    it('sends the tab state with the files too', () => {
        vi.mocked(collectTabState).mockReturnValue({tab_path: '/media/tv'});
        const parameters = {part: 'files'};
        document.dispatchEvent(new CustomEvent('htmx:configRequest', {detail: {elt: files(), parameters}}));

        expect(parameters).toEqual({part: 'files', tab_path: '/media/tv'});
    });
});

describe('the search placeholder', () => {
    const full = 'Search files, titles, TVDB, TMDB, IMDb, MusicBrainz…';

    it('keeps the full text while the field has room for all of it and the margin', () => {
        expect(TOP_SEARCH_PLACEHOLDER_MARGIN).toBeGreaterThan(0);
        expect(fittingTopSearchPlaceholder(full, 330, 40, 330 + TOP_SEARCH_PLACEHOLDER_MARGIN)).toBe(full);
        expect(fittingTopSearchPlaceholder(full, 330, 40, 600)).toBe(full);
    });

    it('shows Search once the full text would be cut off or touch the field\'s edge', () => {
        expect(fittingTopSearchPlaceholder(full, 330, 40, 330)).toBe(SHORT_TOP_SEARCH_PLACEHOLDER);
        expect(fittingTopSearchPlaceholder(full, 330, 40, 330 + TOP_SEARCH_PLACEHOLDER_MARGIN - 0.5)).toBe(SHORT_TOP_SEARCH_PLACEHOLDER);
        expect(fittingTopSearchPlaceholder(full, 330, 40, 329.5)).toBe(SHORT_TOP_SEARCH_PLACEHOLDER);
        expect(fittingTopSearchPlaceholder(full, 330, 40, 40)).toBe(SHORT_TOP_SEARCH_PLACEHOLDER);
        expect(SHORT_TOP_SEARCH_PLACEHOLDER).toBe('Search');
    });

    it('shows none once even Search would be cut off', () => {
        expect(fittingTopSearchPlaceholder(full, 330, 40, 39.5)).toBe('');
    });

    describe('shows the full text only once the field is measured', () => {
        /** @type {HTMLInputElement} */
        let input;
        /** @type {Array<() => void>} */
        let observed;
        /** @type {number} */
        let fullWidth;
        /** @type {EventTarget} */
        let fonts;

        beforeEach(() => {
            observed = [];
            fullWidth = 300;
            vi.stubGlobal('ResizeObserver', class {
                /** @param {() => void} callback */
                constructor(callback) {
                    observed.push(callback);
                }
                observe() {}
            });
            vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(
                /** @type {any} */ ({font: '', measureText: (/** @type {string} */ text) => ({width: text === full ? fullWidth : 40})}),
            );
            fonts = new EventTarget();
            Object.defineProperty(document, 'fonts', {configurable: true, value: Object.assign(fonts, {ready: new Promise(() => {})})});
            input = buildTopSearchDom(0).input;
            input.placeholder = SHORT_TOP_SEARCH_PLACEHOLDER;
            input.dataset.fullPlaceholder = full;
            Object.defineProperty(input, 'clientWidth', {configurable: true, value: 320});
        });

        afterEach(() => {
            vi.unstubAllGlobals();
            vi.restoreAllMocks();
            delete (/** @type {any} */ (document)).fonts;
        });

        it('keeps Search until the field has been measured, whatever the page arrived with', () => {
            initTopSearchPlaceholder();
            expect(input.placeholder).toBe(SHORT_TOP_SEARCH_PLACEHOLDER);

            observed.forEach((callback) => callback());
            expect(input.placeholder).toBe(full);
        });

        it('measures again when a font arrives after the first measure, which leaves the field its size', () => {
            initTopSearchPlaceholder();
            observed.forEach((callback) => callback());
            expect(input.placeholder).toBe(full);

            fullWidth = 330;
            fonts.dispatchEvent(new Event('loadingdone'));
            expect(input.placeholder).toBe(SHORT_TOP_SEARCH_PLACEHOLDER);
        });
    });

    describe('stays one text whatever the result types', () => {
        /** @type {HTMLInputElement} */
        let input;

        beforeEach(() => {
            vi.stubGlobal('ResizeObserver', class {
                /** @param {() => void} callback */
                constructor(callback) {
                    callback();
                }
                observe() {}
            });
            vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(
                /** @type {any} */ ({font: '', measureText: () => ({width: 0})}),
            );
            input = buildTopSearchDom(0).input;
            input.placeholder = SHORT_TOP_SEARCH_PLACEHOLDER;
            input.dataset.fullPlaceholder = full;
            Object.defineProperty(input, 'clientWidth', {configurable: true, value: 400});
            initTopSearchPlaceholder();
        });

        afterEach(() => {
            vi.unstubAllGlobals();
            vi.restoreAllMocks();
        });

        /** @param {string} types */
        function choose(types) {
            const field = /** @type {HTMLInputElement} */ (document.querySelector('input[name="types"]'));
            field.value = types;
            field.dispatchEvent(new Event('change', {bubbles: true}));
        }

        it('names files, titles, and the ids whichever types are shown', () => {
            expect(input.placeholder).toBe(full);
            choose('movie,person');
            expect(input.placeholder).toBe(full);
            choose('');
            expect(input.placeholder).toBe(full);
            choose('movie,file');
            expect(input.placeholder).toBe(full);
        });

        it('leaves the text alone on an edit of the query', () => {
            choose('movie,file');
            input.value = 'heat';
            input.dispatchEvent(new Event('change', {bubbles: true}));
            expect(input.placeholder).toBe(full);
        });
    });
});

describe('the open field', () => {
    /** @type {HTMLInputElement} */
    let input;
    /** @type {HTMLElement} */
    let suggestions;
    /** @type {HTMLElement} */
    let shell;

    /**
     * @param {HTMLElement} element
     * @param {'offsetWidth'|'clientWidth'} side
     * @param {number} px
     */
    function width(element, side, px) {
        Object.defineProperty(element, side, {configurable: true, value: px});
    }

    /** @param {number} opened px the field takes while it is open, in a shell of 100 */
    function build(opened) {
        ({input, suggestions} = buildTopSearchDom(2));
        shell = /** @type {HTMLElement} */ (document.querySelector('.top-search-shell'));
        const field = document.createElement('div');
        field.className = 'search-field';
        shell.prepend(field);
        field.appendChild(input);
        width(field, 'offsetWidth', opened);
        width(shell, 'clientWidth', 100);
        initTopSearchDismissal();
        input.focus();
    }

    function escape() {
        (document.activeElement ?? document.body).dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
    }

    beforeEach(() => {
        document.body.dataset.page = 'media';
    });

    afterEach(() => {
        input.blur();
        document.body.innerHTML = '';
        delete document.body.dataset.page;
        appState._topSearchCommitPending = false;
        resetEscapeLayersForTests();
    });

    it('Escape gives the room back', () => {
        build(500);
        escape();

        expect(document.activeElement).not.toBe(input);
    });

    it('Escape closes it with its list, keeps the text and runs no search', async () => {
        vi.mocked(queueFilterAutoApply).mockClear();
        build(500);
        input.value = 'frends';
        suggestions.classList.remove('is-hidden');
        showTopSearchSuggestionsIfReady();
        appState._topSearchCommitPending = true;
        escape();
        await settleFocus();

        expect(document.activeElement).not.toBe(input);
        expect(suggestions.classList.contains('is-hidden')).toBe(true);
        expect(input.value).toBe('frends');
        expect(queueFilterAutoApply).not.toHaveBeenCalled();
    });

    it('Escape leaves the focus in a field that covers nothing', () => {
        build(100);
        input.value = 'frends';
        showTopSearchSuggestionsIfReady();
        escape();

        expect(suggestions.classList.contains('is-hidden')).toBe(true);
        expect(document.activeElement).toBe(input);
    });

    it('leaves the Escape stack with the focus', async () => {
        build(500);
        expect(hasOpenLayer()).toBe(true);
        input.blur();
        await settleFocus();

        expect(hasOpenLayer()).toBe(false);
    });

    it('stays open while the focus moves to the type filter', () => {
        build(500);
        document.getElementById('top-search-type-combo-input')?.focus();
        expect(hasOpenLayer()).toBe(true);
        escape();

        expect(shell.contains(document.activeElement)).toBe(false);
    });
});
