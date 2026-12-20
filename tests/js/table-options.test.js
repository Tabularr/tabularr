/** Tests the media table options controls and popover lifecycle. */

import {beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {postForm, postFormBeacon} from 'app/csrf';
import {fetchTable} from 'app/presets';
import {clearSelection, getUnifiedSelection, selectMatchingFiles, setSelectMode} from 'app/row-selection';
import {appState} from 'app/state';
import {toast} from 'app/toast';
import {fitAllColumnsToContent} from 'app/table-layout';
import {openTableOptionsAt} from 'app/table-options';
import {expandAllInTree} from 'app/grid-tree';
import {collapseAllFolders, expandAllFolders} from 'app/grid-folders';

vi.mock('app/csrf', () => ({postForm: vi.fn(), postFormBeacon: vi.fn()}));
vi.mock('app/presets', () => ({fetchTable: vi.fn()}));
vi.mock('app/row-selection', () => ({
    clearSelection: vi.fn(),
    getUnifiedSelection: vi.fn(() => []),
    selectMatchingFiles: vi.fn(() => Promise.resolve()),
    setSelectMode: vi.fn((enabled) => { appState.selectMode = enabled; }),
}));
vi.mock('app/toast', () => ({toast: {error: vi.fn()}}));
vi.mock('app/table-layout', () => ({fitAllColumnsToContent: vi.fn()}));
const collapseAll = vi.fn();
vi.mock('app/media-grid', () => ({getMediaGrid: vi.fn(() => ({id: 'grid'}))}));
vi.mock('app/grid-tree', () => ({expandAllInTree: vi.fn(() => Promise.resolve()), treeFor: vi.fn(() => ({collapseAll}))}));
vi.mock('app/grid-folders', () => ({collapseAllFolders: vi.fn(() => Promise.resolve(true)), expandAllFolders: vi.fn(() => true)}));

const markup = `
    <select id="view-mode"><option value="flat" selected>Flat</option><option value="tree">Tree</option><option value="folder">Folder</option></select>
    <section id="media-table-wrapper" data-auto-expand-columns="1" data-select-mode="0" data-folder-row-style="dim">
        <table><thead><tr><th id="sized-header" data-column-key="file.file_size">Size</th><th id="header"><input type="checkbox" id="select-all-cb"><button id="table-options-btn" data-action="table-options.toggle"
            aria-expanded="false">Options</button></th></tr></thead><tbody><tr><td id="body-cell">File</td></tr></tbody></table>
    </section>
    <div id="table-options-menu" hidden>
        <label><input id="table-options-select-mode" type="checkbox" data-action-change="table-options.toggle-select-mode">Quick Select Mode</label>
        <button id="table-options-select-all" data-action="table-options.select-all">Select All</button>
        <button id="table-options-select-matching" data-action="table-options.select-matching" hidden>Select Matching Files</button>
        <button id="table-options-clear-selection" data-action="table-options.clear-selection">Clear Selection</button>
        <div data-table-options-group="tree" hidden>
            <button id="table-options-expand-all" data-action="table-options.expand-all">Expand All</button>
            <button id="table-options-collapse-all" data-action="table-options.collapse-all">Collapse All</button>
        </div>
        <div data-table-options-group="folder" hidden>
            <button id="table-options-expand-folders" data-action="table-options.expand-folders">Expand All</button>
            <button id="table-options-collapse-folders" data-action="table-options.collapse-folders">Collapse All</button>
        </div>
        <button id="table-options-fit-all" data-action="table-options.fit-all">Fit All Columns to Content</button>
        <div class="menu-row ctx-submenu-parent" id="table-options-display-row">
            <button type="button" id="table-options-display" aria-haspopup="true" aria-expanded="false"
                data-action="table-options.open-display">Display</button>
            <div id="table-options-display-menu" class="menu ctx-submenu" hidden>
                <label><input id="style-normal" type="radio" name="folder-row-style" value="normal" data-default="0"
                    data-action-change="table-options.row-style"><span>Normal</span></label>
                <label><input id="style-dim" type="radio" name="folder-row-style" value="dim" data-default="1" checked
                    data-action-change="table-options.row-style"><span>Dim</span></label>
                <label><input id="style-accent" type="radio" name="folder-row-style" value="accent" data-default="0"
                    data-action-change="table-options.row-style"><span>Accent</span></label>
                <label data-table-options-tree hidden><input id="guide-lines" type="checkbox" data-action-change="table-options.save-flag"
                    data-setting-key="ui.tree_guide_lines" data-default="0" data-wrapper-attribute="data-tree-guide-lines"
                    data-refresh-table="0"><span>Tree Guide Lines</span></label>
                <label><input id="auto-expand" type="checkbox" checked data-action-change="table-options.save-flag"
                    data-setting-key="ui.table_auto_expand_columns" data-default="0" data-wrapper-attribute="data-auto-expand-columns"
                    data-refresh-table="1"><span>Auto-Expand Columns</span></label>
                <label><input id="thin-scrollbars" type="checkbox" checked data-action-change="table-options.save-flag"
                    data-setting-key="ui.table_thin_scrollbars" data-default="1" data-wrapper-attribute="data-table-thin-scrollbars"
                    data-refresh-table="0"><span>Slim Table Scrollbars</span></label>
            </div>
        </div>
        <button id="decrease" data-action="table-options.step-depth" data-step="-1">−</button>
        <output id="table-options-depth-value" data-min="0" data-max="5" data-default="2">1</output>
        <button id="increase" data-action="table-options.step-depth" data-step="1">+</button>
        <button id="rows-lower" data-action="table-options.step-rows" data-step="-1">−</button>
        <output id="table-options-rows-value" data-steps="5000,10000,25000,50000" data-value="5000" data-default="5000">5,000</output>
        <button id="rows-raise" data-action="table-options.step-rows" data-step="1">+</button>
        <button id="table-options-reset" data-action="table-options.reset">Reset</button>
    </div>`;

const el = (id) => document.getElementById(id);
const flush = async () => { await Promise.resolve(); await Promise.resolve(); };
/** Waits until every promise the last event started has settled. */
const settle = () => new Promise((resolve) => { setTimeout(resolve, 0); });

beforeAll(() => {
    document.body.dataset.page = 'media-table';
    installActionDelegation();
});

beforeEach(() => {
    if (el('table-options-menu') && !el('table-options-menu').hidden) {
        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    }
    document.body.innerHTML = markup;
    appState.selectMode = false;
    vi.clearAllMocks();
    vi.mocked(postForm).mockResolvedValue({ok: true});
    vi.mocked(getUnifiedSelection).mockReturnValue([]);
});

describe('setting controls', () => {
    it('posts a flag and updates its wrapper attribute', async () => {
        el('thin-scrollbars').checked = false;
        el('thin-scrollbars').dispatchEvent(new Event('change', {bubbles: true}));
        expect(el('media-table-wrapper').getAttribute('data-table-thin-scrollbars')).toBe('0');
        await flush();
        expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.table_thin_scrollbars', value: '0'});
        expect(fetchTable).not.toHaveBeenCalled();
    });

    it('restores the checkbox and wrapper attribute after a failed save', async () => {
        vi.mocked(postForm).mockResolvedValue({ok: false});
        el('auto-expand').checked = false;
        el('auto-expand').dispatchEvent(new Event('change', {bubbles: true}));
        await flush();
        expect(el('auto-expand').checked).toBe(true);
        expect(el('media-table-wrapper').getAttribute('data-auto-expand-columns')).toBe('1');
        expect(toast.error).toHaveBeenCalledWith('Could not save Auto-Expand Columns.');
    });

    it('refreshes the table only after the saved flag succeeds', async () => {
        let resolve;
        vi.mocked(postForm).mockReturnValue(new Promise((done) => { resolve = done; }));
        el('auto-expand').checked = false;
        el('auto-expand').dispatchEvent(new Event('change', {bubbles: true}));
        expect(fetchTable).not.toHaveBeenCalled();
        resolve({ok: true});
        await flush();
        expect(fetchTable).toHaveBeenCalledTimes(1);
        expect(appState._nextTableFetchReason).toBe('refresh');
    });

    it('clamps depth at both bounds without posting an unchanged value', async () => {
        el('table-options-depth-value').textContent = '0';
        el('decrease').click();
        expect(postForm).not.toHaveBeenCalled();
        el('table-options-depth-value').textContent = '5';
        el('increase').click();
        expect(postForm).not.toHaveBeenCalled();
        el('decrease').click();
        await flush();
        expect(el('table-options-depth-value').textContent).toBe('4');
        expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.tree_title_pre_expand_depth', value: 4});
    });
});

describe('folder row style', () => {
    it('writes the chosen style onto the wrapper and saves it', async () => {
        el('style-accent').checked = true;
        el('style-accent').dispatchEvent(new Event('change', {bubbles: true}));
        expect(el('media-table-wrapper').dataset.folderRowStyle).toBe('accent');
        await flush();
        expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.folder_row_style', value: 'accent'});
        expect(fetchTable).not.toHaveBeenCalled();
    });

    it('puts the wrapper and the choice back after a failed save', async () => {
        vi.mocked(postForm).mockResolvedValue({ok: false});
        el('style-accent').checked = true;
        el('style-accent').dispatchEvent(new Event('change', {bubbles: true}));
        await settle();
        expect(el('media-table-wrapper').dataset.folderRowStyle).toBe('dim');
        expect(el('style-dim').checked).toBe(true);
        expect(toast.error).toHaveBeenCalledWith('Could not save Folder Row Style.');
    });

    it('keeps the last of two quick choices when the first save fails after the second is sent', async () => {
        const answers = [];
        vi.mocked(postForm).mockImplementation(() => new Promise((done) => { answers.push(done); }));
        const choose = (id) => {
            el(id).checked = true;
            el(id).dispatchEvent(new Event('change', {bubbles: true}));
        };
        choose('style-accent');
        choose('style-normal');
        await settle();
        answers[1]?.({ok: true});
        await settle();
        answers[0]({ok: false});
        await settle();
        answers[1]?.({ok: true});
        await settle();

        expect(el('media-table-wrapper').dataset.folderRowStyle).toBe('normal');
        expect(el('style-normal').checked).toBe(true);
        expect(vi.mocked(postForm).mock.lastCall).toEqual(['/settings/save', {key: 'ui.folder_row_style', value: 'normal'}]);
        expect(toast.error).not.toHaveBeenCalled();
    });

    it('sends one save at a time, so the server stores the last choice', async () => {
        const answers = [];
        vi.mocked(postForm).mockImplementation(() => new Promise((done) => { answers.push(done); }));
        for (const id of ['style-accent', 'style-normal', 'style-dim', 'style-accent']) {
            el(id).checked = true;
            el(id).dispatchEvent(new Event('change', {bubbles: true}));
        }
        await settle();
        expect(postForm).toHaveBeenCalledTimes(1);

        answers[0]({ok: true});
        await settle();
        expect(postForm).toHaveBeenCalledTimes(1);
        expect(el('media-table-wrapper').dataset.folderRowStyle).toBe('accent');
        expect(el('style-accent').checked).toBe(true);
    });

    it('goes back to the stored style when the last choice fails', async () => {
        const answers = [];
        vi.mocked(postForm).mockImplementation(() => new Promise((done) => { answers.push(done); }));
        el('style-accent').checked = true;
        el('style-accent').dispatchEvent(new Event('change', {bubbles: true}));
        el('style-normal').checked = true;
        el('style-normal').dispatchEvent(new Event('change', {bubbles: true}));
        await settle();
        answers[0]({ok: true});
        await settle();
        answers[1]({ok: false});
        await settle();

        expect(vi.mocked(postForm).mock.calls.map((call) => call[1].value)).toEqual(['accent', 'normal']);
        expect(el('media-table-wrapper').dataset.folderRowStyle).toBe('accent');
        expect(el('style-accent').checked).toBe(true);
        expect(toast.error).toHaveBeenCalledExactlyOnceWith('Could not save Folder Row Style.');
    });

    it('sends a later choice while an earlier save has not answered for a while', async () => {
        vi.useFakeTimers();
        try {
            const answers = [];
            vi.mocked(postForm).mockImplementation(() => new Promise((done) => { answers.push(done); }));
            for (const id of ['style-accent', 'style-normal']) {
                el(id).checked = true;
                el(id).dispatchEvent(new Event('change', {bubbles: true}));
            }
            await vi.advanceTimersByTimeAsync(10_000);
            expect(vi.mocked(postForm).mock.calls.map((call) => call[1].value)).toEqual(['accent', 'normal']);

            answers[1]({ok: true});
            await vi.advanceTimersByTimeAsync(0);
            expect(el('media-table-wrapper').dataset.folderRowStyle).toBe('normal');
            expect(toast.error).not.toHaveBeenCalled();

            // The earlier save lands last, so the last choice is sent again after it.
            answers[0]({ok: true});
            await vi.advanceTimersByTimeAsync(0);
            expect(vi.mocked(postForm).mock.calls.map((call) => call[1].value)).toEqual(['accent', 'normal', 'normal']);
            answers[2]({ok: true});
            await vi.advanceTimersByTimeAsync(0);
            expect(el('media-table-wrapper').dataset.folderRowStyle).toBe('normal');
            expect(el('style-normal').checked).toBe(true);
            expect(toast.error).not.toHaveBeenCalled();
        } finally {
            vi.useRealTimers();
        }
    });

    it('sends the last choice as the page goes away while an earlier save is out', async () => {
        const answers = [];
        vi.mocked(postForm).mockImplementation(() => new Promise((done) => { answers.push(done); }));
        for (const id of ['style-accent', 'style-normal']) {
            el(id).checked = true;
            el(id).dispatchEvent(new Event('change', {bubbles: true}));
        }
        await settle();
        dispatchEvent(new Event('pagehide'));

        expect(postFormBeacon).toHaveBeenCalledExactlyOnceWith('/settings/save', {key: 'ui.folder_row_style', value: 'normal'});
        answers[0]({ok: true});
        await settle();
        answers[1]?.({ok: true});
        await settle();
    });

    it('sends nothing more as the page goes away once the saves are done', () => {
        dispatchEvent(new Event('pagehide'));

        expect(postFormBeacon).not.toHaveBeenCalled();
    });

    it('is reset to its default with the other options', async () => {
        el('style-accent').checked = true;
        el('media-table-wrapper').dataset.folderRowStyle = 'accent';
        el('auto-expand').checked = false;
        el('table-options-depth-value').textContent = '2';
        el('table-options-btn').click();
        expect(el('table-options-reset').disabled).toBe(false);

        el('table-options-reset').click();
        await new Promise((resolve) => { setTimeout(resolve, 0); });

        expect(postForm).toHaveBeenCalledExactlyOnceWith('/settings/save', {key: 'ui.folder_row_style', value: 'dim'});
        expect(el('style-dim').checked).toBe(true);
        expect(el('media-table-wrapper').dataset.folderRowStyle).toBe('dim');
        expect(el('table-options-reset').disabled).toBe(true);
    });
});

describe('display submenu', () => {
    const key = (target, name) => target.dispatchEvent(new KeyboardEvent('keydown', {key: name, bubbles: true, cancelable: true}));

    it('opens from the keyboard at its first control and goes back with Left Arrow', () => {
        el('table-options-btn').click();
        el('table-options-display').focus();
        key(el('table-options-display'), 'ArrowRight');
        expect(el('table-options-display-menu').hidden).toBe(false);
        expect(el('table-options-display').getAttribute('aria-expanded')).toBe('true');
        expect(document.activeElement).toBe(el('style-dim'));

        // Left Arrow on a radio picks another style, as a radio group does, and keeps the list open.
        key(el('style-dim'), 'ArrowLeft');
        expect(el('table-options-display-menu').hidden).toBe(false);

        el('auto-expand').focus();
        key(el('auto-expand'), 'ArrowLeft');
        expect(el('table-options-display-menu').hidden).toBe(true);
        expect(el('table-options-display').getAttribute('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(el('table-options-display'));
    });

    it('opens on a click of its row', () => {
        el('table-options-btn').click();
        el('table-options-display').click();
        expect(el('table-options-display-menu').hidden).toBe(false);
    });

    it('closes with the whole menu on Escape and opens closed the next time', () => {
        el('table-options-btn').click();
        el('table-options-display').click();
        key(document.activeElement, 'Escape');
        expect(el('table-options-menu').hidden).toBe(true);
        expect(document.activeElement).toBe(el('table-options-btn'));

        el('table-options-btn').click();
        expect(el('table-options-display-menu').hidden).toBe(true);
    });

    it('closes when the focus leaves it', () => {
        el('table-options-btn').click();
        el('table-options-display').click();
        el('table-options-fit-all').focus();
        expect(el('table-options-display-menu').hidden).toBe(true);
    });

    it('shows the rows for Tree view alone only in Tree view', () => {
        el('table-options-btn').click();
        expect(el('guide-lines').closest('label').hidden).toBe(true);
        el('table-options-btn').click();
        el('view-mode').value = 'tree';
        el('table-options-btn').click();
        expect(el('guide-lines').closest('label').hidden).toBe(false);
    });
});

describe('Expand All Row Limit', () => {
    it('steps through the offered limits, saves each, and stops at the lowest and the highest', async () => {
        el('table-options-btn').click();
        expect(el('rows-lower').disabled).toBe(true);
        expect(el('rows-raise').disabled).toBe(false);

        for (const [shown, saved] of [['10,000', 10000], ['25,000', 25000], ['50,000', 50000]]) {
            el('rows-raise').click();
            await settle();
            expect(el('table-options-rows-value').textContent).toBe(shown);
            expect(postForm).toHaveBeenLastCalledWith('/settings/save', {key: 'ui.tree_expand_all_rows', value: saved});
        }
        expect(el('rows-raise').disabled).toBe(true);
        expect(el('table-options-reset').disabled).toBe(false);
        el('rows-raise').click();
        await settle();
        expect(postForm).toHaveBeenCalledTimes(3);
        expect(fetchTable).not.toHaveBeenCalled();
    });

    it('puts the limit back and says so when the save fails', async () => {
        vi.mocked(postForm).mockResolvedValue({ok: false});
        el('table-options-btn').click();
        el('rows-raise').click();
        await settle();

        expect(el('table-options-rows-value').textContent).toBe('5,000');
        expect(el('table-options-rows-value').dataset.value).toBe('5000');
        expect(toast.error).toHaveBeenCalledWith('Could not save Expand All Row Limit.');
    });

    it('goes back to 5,000 rows with Reset', async () => {
        el('table-options-rows-value').dataset.value = '25000';
        el('table-options-rows-value').textContent = '25,000';
        el('table-options-reset').click();
        await settle();

        expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.tree_expand_all_rows', value: 5000});
        expect(el('table-options-rows-value').textContent).toBe('5,000');
    });
});

describe('reset', () => {
    const settle = () => new Promise((resolve) => { setTimeout(resolve, 0); });

    it('saves only the options that differ from their defaults and loads the table once', async () => {
        el('table-options-btn').click();
        expect(el('table-options-reset').disabled).toBe(false);

        el('table-options-reset').click();
        await settle();

        expect(postForm).toHaveBeenCalledTimes(2);
        expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.table_auto_expand_columns', value: '0'});
        expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.tree_title_pre_expand_depth', value: 2});
        expect(el('auto-expand').checked).toBe(false);
        expect(el('media-table-wrapper').getAttribute('data-auto-expand-columns')).toBe('0');
        expect(el('table-options-depth-value').textContent).toBe('2');
        expect(fetchTable).toHaveBeenCalledTimes(1);
        expect(el('table-options-reset').disabled).toBe(true);
    });

    it('turns Auto-Expand Columns back on, its default, when it was stored off', async () => {
        el('auto-expand').dataset.default = '1';
        el('auto-expand').checked = false;
        el('media-table-wrapper').setAttribute('data-auto-expand-columns', '0');

        el('table-options-reset').click();
        await settle();

        expect(postForm).toHaveBeenCalledWith('/settings/save', {key: 'ui.table_auto_expand_columns', value: '1'});
        expect(el('auto-expand').checked).toBe(true);
        expect(el('media-table-wrapper').getAttribute('data-auto-expand-columns')).toBe('1');
        expect(fetchTable).toHaveBeenCalledTimes(1);
    });

    it('puts back an option whose save failed and says so', async () => {
        vi.mocked(postForm).mockResolvedValue({ok: false});
        el('table-options-reset').click();
        await settle();

        expect(el('auto-expand').checked).toBe(true);
        expect(el('table-options-depth-value').textContent).toBe('1');
        expect(fetchTable).not.toHaveBeenCalled();
        expect(toast.error).toHaveBeenCalledWith('Could not reset every table option.');
        expect(el('table-options-reset').disabled).toBe(false);
    });
});

describe('popover lifecycle', () => {
    it('shows the tree group only in tree view', () => {
        el('table-options-btn').click();
        expect(document.querySelector('[data-table-options-group="tree"]').hidden).toBe(true);
        el('table-options-btn').click();
        el('view-mode').value = 'tree';
        el('table-options-btn').click();
        expect(document.querySelector('[data-table-options-group="tree"]').hidden).toBe(false);
    });

    it('consumes Escape before a bubble listener and returns focus to the caret', () => {
        appState.selectMode = true;
        const competing = vi.fn();
        document.addEventListener('keydown', competing);
        el('table-options-btn').click();
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        expect(el('table-options-menu').hidden).toBe(true);
        expect(document.activeElement).toBe(el('table-options-btn'));
        expect(appState.selectMode).toBe(true);
        expect(competing).not.toHaveBeenCalled();
        document.removeEventListener('keydown', competing);
    });

    it('opens at a point for a header menu', () => {
        openTableOptionsAt(40, 60);
        expect(el('table-options-menu').hidden).toBe(false);
        expect(el('table-options-menu').style.top).toBe('60px');
    });

    it('returns focus to the caret after a reopen at a point', () => {
        el('table-options-btn').click();
        expect(document.activeElement).toBe(el('table-options-select-mode'));
        openTableOptionsAt(40, 60);
        expect(el('table-options-menu').hidden).toBe(false);
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        expect(el('table-options-menu').hidden).toBe(true);
        expect(document.activeElement).toBe(el('table-options-btn'));
    });

    it('keeps the pointer menu open when its own contents scroll', () => {
        openTableOptionsAt(40, 60);
        el('table-options-menu').dispatchEvent(new Event('scroll'));
        expect(el('table-options-menu').hidden).toBe(false);
        window.dispatchEvent(new Event('scroll'));
        expect(el('table-options-menu').hidden).toBe(true);
    });

    it('selects all through the master checkbox and then disables itself', () => {
        const clicks = vi.fn();
        el('select-all-cb').addEventListener('click', () => clicks(el('select-all-cb').checked));
        el('table-options-select-all').click();
        expect(clicks).toHaveBeenCalledExactlyOnceWith(true);
        expect(el('table-options-select-all').disabled).toBe(true);
    });

    it('selects all from a partial selection whatever the master box held', () => {
        const clicks = vi.fn();
        el('select-all-cb').addEventListener('click', () => clicks(el('select-all-cb').checked));
        el('select-all-cb').checked = true;
        el('select-all-cb').indeterminate = true;
        el('table-options-select-all').click();
        expect(clicks).toHaveBeenCalledExactlyOnceWith(true);
        expect(el('select-all-cb').indeterminate).toBe(false);
    });

    it('disables Select All once every row is selected and leaves the master alone', () => {
        el('select-all-cb').checked = true;
        el('table-options-btn').click();
        expect(el('table-options-select-all').disabled).toBe(true);

        const clicks = vi.fn();
        el('select-all-cb').addEventListener('click', clicks);
        el('table-options-select-all').disabled = false;
        el('table-options-select-all').click();
        expect(clicks).not.toHaveBeenCalled();
        expect(el('select-all-cb').checked).toBe(true);
    });

    /** It differs from Select All only while the table shows files around the matches. */
    it('offers Select Matching Files only while an Also Show mode shows files around the matches', () => {
        el('table-options-btn').click();
        expect(el('table-options-select-matching').hidden).toBe(true);
        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));

        const table = el('media-table-wrapper').querySelector('table');
        table.insertAdjacentHTML('beforebegin', '<div class="virtual-table-shell" data-filter-narrows="1" data-additional-files="title"></div>');
        el('media-table-wrapper').querySelector('.virtual-table-shell').appendChild(table);
        el('table-options-btn').click();
        expect(el('table-options-select-matching').hidden).toBe(false);
    });

    it('selects the matching files from its item', async () => {
        el('table-options-select-matching').hidden = false;
        el('table-options-select-matching').click();
        await flush();
        expect(selectMatchingFiles).toHaveBeenCalledTimes(1);
    });

    it('clears selection and resyncs the disabled state', () => {
        vi.mocked(getUnifiedSelection).mockReturnValue([{type: 'file', id: 1}]);
        el('table-options-btn').click();
        expect(el('table-options-clear-selection').disabled).toBe(false);
        vi.mocked(getUnifiedSelection).mockReturnValue([]);
        el('table-options-clear-selection').click();
        expect(clearSelection).toHaveBeenCalledTimes(1);
        expect(el('table-options-clear-selection').disabled).toBe(true);
        expect(setSelectMode).not.toHaveBeenCalled();
    });
});

describe('tree view actions', () => {
    it('expands the whole tree from Expand All and closes the menu', () => {
        el('table-options-btn').click();
        el('table-options-expand-all').click();
        expect(expandAllInTree).toHaveBeenCalledExactlyOnceWith({id: 'grid'}, null);
        expect(el('table-options-menu').hidden).toBe(true);
    });

    it('collapses the tree from Collapse All and closes the menu', () => {
        el('table-options-btn').click();
        el('table-options-collapse-all').click();
        expect(collapseAll).toHaveBeenCalledTimes(1);
        expect(el('table-options-menu').hidden).toBe(true);
    });
});

describe('folder view actions', () => {
    it('shows the Folder View group only in Folder view', () => {
        el('table-options-btn').click();
        expect(el('table-options-expand-folders').parentElement.hidden).toBe(true);
        el('table-options-btn').click();

        el('view-mode').value = 'folder';
        el('table-options-btn').click();
        expect(el('table-options-expand-folders').parentElement.hidden).toBe(false);
        expect(el('table-options-expand-all').parentElement.hidden).toBe(true);
    });

    it('expands and collapses every folder from its items and closes the menu', () => {
        el('view-mode').value = 'folder';
        el('table-options-btn').click();
        el('table-options-collapse-folders').click();
        expect(collapseAllFolders).toHaveBeenCalledExactlyOnceWith({id: 'grid'});
        expect(el('table-options-menu').hidden).toBe(true);

        el('table-options-btn').click();
        el('table-options-expand-folders').click();
        expect(expandAllFolders).toHaveBeenCalledExactlyOnceWith({id: 'grid'});
        expect(el('table-options-menu').hidden).toBe(true);
    });
});

describe('column widths', () => {
    it('fits every column from its item and closes the menu', () => {
        el('table-options-btn').click();
        el('table-options-fit-all').click();
        expect(fitAllColumnsToContent).toHaveBeenCalledTimes(1);
        expect(el('table-options-menu').hidden).toBe(true);
    });
});
