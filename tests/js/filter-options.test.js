/** Tests the path bar's Filter options popover and its switches. */

import {beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {parseBootstrap} from 'app/bootstrap';
import {getComboboxFromElement} from 'app/combobox';
import {postForm} from 'app/csrf';
import {runPageInit} from 'app/page-init';
import {pathNavRenderCrumbs} from 'app/path-nav';
import {appState} from 'app/state';
import {toast} from 'app/toast';
import {refetchTopSearchSuggestions} from 'app/top-search';
import 'app/filter-options';

const setFooterToggle = vi.fn();

vi.mock('app/csrf', () => ({postForm: vi.fn(), csrfToken: () => 'test-csrf'}));
vi.mock('app/toast', () => ({toast: {error: vi.fn()}}));
vi.mock('app/path-nav', () => ({pathNavRenderCrumbs: vi.fn()}));
vi.mock('app/top-search', () => ({refetchTopSearchSuggestions: vi.fn()}));
vi.mock('app/combobox', () => ({getComboboxFromElement: vi.fn()}));

const markup = `
    <div class="top-search-shell" data-search-all-libraries="1" data-jump-keeps-filter-preset="1">
        <div id="top-search-type-filter"></div>
    </div>
    <div id="path-nav-input-wrap">
        <input id="path-nav-input" value="/media/tv">
        <div class="path-nav-chip" id="crumb"><button>tv</button></div>
        <div class="path-nav-chip path-nav-chip--filter" id="filter-chip"><span id="filter-chip-label">Preset</span></div>
        <button id="path-nav-clear-all"><span id="clear-all-label">Clear Filters</span></button>
        <button id="filter-options-btn" data-action="filter-options.toggle" aria-expanded="false">Options</button>
    </div>
    <div id="filter-options-menu" hidden>
        <label><input id="keep-preset" type="checkbox" checked data-action-change="filter-options.save-flag"
            data-setting-key="ui.jump_keeps_filter_preset" data-default="1" data-state-field="jumpKeepsFilterPreset"
            data-shell-attribute="data-jump-keeps-filter-preset"><span>Keep Filter Preset</span></label>
        <label><input id="keep-search" type="checkbox" data-action-change="filter-options.save-flag"
            data-setting-key="ui.jump_keeps_search" data-default="1" data-state-field="jumpKeepsSearch"><span>Keep Search</span></label>
        <label><input id="all-libraries" type="checkbox" data-action-change="filter-options.save-flag"
            data-setting-key="ui.top_search_all_libraries" data-default="0" data-inverted="1"
            data-shell-attribute="data-search-all-libraries"><span>Search Only Current Library and Folder</span></label>
        <label><input id="chips" type="checkbox" checked data-action-change="filter-options.save-flag"
            data-setting-key="path_nav.show_filter_chips" data-default="1" data-state-field="showFilterChipsInPathBar"><span>Show Active Filters</span></label>
        <button id="filter-options-reset" data-action="filter-options.reset">Reset</button>
    </div>`;

const el = (id) => document.getElementById(id);
const flush = async () => { await Promise.resolve(); await Promise.resolve(); };

/** @param {string} id @param {boolean} checked */
function flip(id, checked) {
    el(id).checked = checked;
    el(id).dispatchEvent(new Event('change', {bubbles: true}));
}

beforeAll(() => {
    document.body.dataset.page = 'media-table';
    installActionDelegation();
    runPageInit();
});

beforeEach(() => {
    if (el('filter-options-menu') && !el('filter-options-menu').hidden) {
        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    }
    document.body.innerHTML = markup;
    vi.clearAllMocks();
    vi.mocked(postForm).mockResolvedValue({ok: true});
    vi.mocked(getComboboxFromElement).mockReturnValue({setFooterToggle});
    for (const [field, value] of [['jumpKeepsFilterPreset', true], ['jumpKeepsSearch', false], ['showFilterChipsInPathBar', true]]) {
        appState[field] = value;
        window.mediaUiBootstrap[field] = value;
    }
});

describe('switches', () => {
    it('posts the key and updates the state field in both homes', async () => {
        flip('keep-search', true);
        await flush();
        expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.jump_keeps_search', value: '1'});
        expect(appState.jumpKeepsSearch).toBe(true);
        expect(window.mediaUiBootstrap.jumpKeepsSearch).toBe(true);
        // A table swap copies the bootstrap over appState, and the saved value survives it.
        parseBootstrap();
        expect(appState.jumpKeepsSearch).toBe(true);
    });

    it('restores the checkbox and both homes after a failed save, and names the row', async () => {
        vi.mocked(postForm).mockResolvedValue({ok: false});
        flip('keep-search', true);
        await flush();
        expect(el('keep-search').checked).toBe(false);
        expect(appState.jumpKeepsSearch).toBe(false);
        expect(window.mediaUiBootstrap.jumpKeepsSearch).toBe(false);
        expect(toast.error).toHaveBeenCalledWith('Could not save Keep Search.');
    });

    it('writes Keep Filter Preset to the top search shell as well', async () => {
        flip('keep-preset', false);
        await flush();
        expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.jump_keeps_filter_preset', value: '0'});
        expect(appState.jumpKeepsFilterPreset).toBe(false);
        expect(document.querySelector('.top-search-shell').dataset.jumpKeepsFilterPreset).toBe('0');
        expect(refetchTopSearchSuggestions).toHaveBeenCalledTimes(1);
    });

    it('saves Search Only Current Library and Folder the other way round, to the shell and the footer toggle', async () => {
        flip('all-libraries', true);
        await flush();
        expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.top_search_all_libraries', value: '0'});
        expect(document.querySelector('.top-search-shell').dataset.searchAllLibraries).toBe('0');
        expect(getComboboxFromElement).toHaveBeenCalledWith(el('top-search-type-filter'));
        expect(setFooterToggle).toHaveBeenCalledWith(true);
        expect(refetchTopSearchSuggestions).toHaveBeenCalledTimes(1);
    });

    it('puts the shell and the footer toggle back after a failed Search Only Current Library and Folder save', async () => {
        vi.mocked(postForm).mockRejectedValue(new Error('offline'));
        flip('all-libraries', true);
        await flush();
        expect(el('all-libraries').checked).toBe(false);
        expect(document.querySelector('.top-search-shell').dataset.searchAllLibraries).toBe('1');
        expect(setFooterToggle).toHaveBeenLastCalledWith(false);
        expect(refetchTopSearchSuggestions).not.toHaveBeenCalled();
    });

    it('draws the chips again after Show Active Filters saves', async () => {
        flip('chips', false);
        await flush();
        expect(appState.showFilterChipsInPathBar).toBe(false);
        expect(pathNavRenderCrumbs).toHaveBeenCalledWith('/media/tv');
    });
});

describe('reset', () => {
    const settle = () => new Promise((resolve) => { setTimeout(resolve, 0); });

    it('saves only the switches that differ from their defaults and redraws once', async () => {
        el('filter-options-btn').click();
        expect(el('filter-options-reset').disabled).toBe(false);

        el('filter-options-reset').click();
        await settle();

        expect(postForm).toHaveBeenCalledTimes(2);
        expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.jump_keeps_search', value: '1'});
        expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.top_search_all_libraries', value: '0'});
        expect(appState.jumpKeepsSearch).toBe(true);
        expect(document.querySelector('.top-search-shell').getAttribute('data-search-all-libraries')).toBe('0');
        expect(el('all-libraries').checked).toBe(true);
        expect(setFooterToggle).toHaveBeenLastCalledWith(true);
        expect(refetchTopSearchSuggestions).toHaveBeenCalledTimes(1);
        expect(pathNavRenderCrumbs).not.toHaveBeenCalled();
        expect(el('filter-options-reset').disabled).toBe(true);
    });

    it('puts back a switch whose save failed and says so', async () => {
        vi.mocked(postForm).mockResolvedValue({ok: false});
        el('filter-options-reset').click();
        await settle();

        expect(el('keep-search').checked).toBe(false);
        expect(appState.jumpKeepsSearch).toBe(false);
        expect(toast.error).toHaveBeenCalledWith('Could not reset every filter option.');
        expect(el('filter-options-reset').disabled).toBe(false);
    });
});

describe('popover', () => {
    it('shows the values the app holds when it opens', () => {
        appState.jumpKeepsSearch = true;
        document.querySelector('.top-search-shell').dataset.searchAllLibraries = '0';
        el('filter-options-btn').click();
        expect(el('filter-options-menu').hidden).toBe(false);
        expect(el('keep-search').checked).toBe(true);
        expect(el('all-libraries').checked).toBe(true);
        expect(el('filter-options-btn').getAttribute('aria-expanded')).toBe('true');
    });

    it('closes on Escape and returns focus to the button', () => {
        el('filter-options-btn').click();
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        expect(el('filter-options-menu').hidden).toBe(true);
        expect(document.activeElement).toBe(el('filter-options-btn'));
    });

    it('opens at a right click on Clear Filters and on a filter chip', () => {
        for (const id of ['clear-all-label', 'filter-chip-label']) {
            const event = new MouseEvent('contextmenu', {bubbles: true, cancelable: true, clientX: 40, clientY: 60});
            el(id).dispatchEvent(event);
            expect(event.defaultPrevented).toBe(true);
            expect(el('filter-options-menu').hidden).toBe(false);
            document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
            expect(el('filter-options-menu').hidden).toBe(true);
        }
    });

    it('leaves a right click on a breadcrumb to the browser', () => {
        const event = new MouseEvent('contextmenu', {bubbles: true, cancelable: true});
        el('crumb').dispatchEvent(event);
        expect(event.defaultPrevented).toBe(false);
        expect(el('filter-options-menu').hidden).toBe(true);
    });
});
