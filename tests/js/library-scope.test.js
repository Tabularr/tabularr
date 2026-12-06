/**
 * Tests for the warning icon between the filter preset menu and the Libraries menu, which shows
 * only when the filter preset can match no file in the libraries chosen.
 *
 * Mirrors: web/assets/js/app/library-scope.js
 */

import {afterEach, beforeEach, describe, expect, it} from 'vitest';
import {presetScopeConflict, scopeConflictText} from 'app/library-scope';
import {updateLibraryScopeWarning} from 'app/presets';
import {appState} from 'app/state';

const LIBRARIES = [
    {id: 1, name: 'Anime', root_paths: ['/media/Anime'], folders: [{id: 11, path: '/media/Anime'}]},
    {id: 2, name: 'Documentaries', root_paths: ['/media/DOCUMENTARY-LQ', '/media/DOCUMENTARY-HQ'], folders: [{id: 21, path: '/media/DOCUMENTARY-LQ'}, {id: 22, path: '/media/DOCUMENTARY-HQ'}]},
    {id: 3, name: 'Movies', root_paths: ['D:\\Movies'], folders: [{id: 31, path: 'D:\\Movies'}]},
];

/** @param {Partial<{source: string, field: string, operator: string, values: string[], connector: string, enabled: boolean}>} rule */
const rule = (rule) => ({source: 'file', connector: 'and', enabled: true, values: [], ...rule});

/**
 * Shows the preset with the libraries chosen, and gives the icon as it reads.
 * @param {Array<*>} rules
 * @param {string} chosen
 */
function iconFor(rules, chosen) {
    appState.filterPresets = [{id: 'p1', name: 'Preset', rules}];
    appState.currentFilterPresetId = 'p1';
    appState.filterLookupData = {libraries: LIBRARIES};
    /** @type {HTMLInputElement} */ (document.getElementById('filter-library-ids')).value = chosen;
    updateLibraryScopeWarning();
    const icon = /** @type {HTMLElement} */ (document.getElementById('filter-preset-library-warning'));
    return {shown: !icon.hidden, tooltip: icon.dataset.tooltip || '', label: icon.getAttribute('aria-label') || ''};
}

describe('the library scope warning icon', () => {
    beforeEach(() => {
        document.body.innerHTML = '<input id="filter-library-ids" value="">'
            + '<div id="filter-preset-library-warning" hidden data-tooltip="" aria-label=""></div>';
    });

    afterEach(() => {
        document.body.innerHTML = '';
        appState.filterPresets = [];
        appState.currentFilterPresetId = '';
        appState.filterLookupData = {};
    });

    it('stays hidden for the owner\'s case, Folder Path contains DOCUMENTARY-LQ with Anime chosen, which the empty table explains', () => {
        const icon = iconFor([
            rule({field: 'folder_path', operator: 'contains', values: ['DOCUMENTARY-LQ']}),
            rule({source: 'general', field: 'overall_bit_rate', operator: 'gt', values: ['1']}),
        ], '1');

        expect(icon.shown).toBe(false);
    });

    it('warns for Folder Path starts with a folder of another library, naming the condition and the library', () => {
        const icon = iconFor([rule({field: 'folder_path', operator: 'starts_with', values: ['/media/DOCUMENTARY-LQ']})], '1');

        expect(icon.shown).toBe(true);
        expect(icon.tooltip).toBe('This filter preset matches no file in Anime, because its Folder Path condition names only places outside the folders of Anime.');
        expect(icon.label).toBe(icon.tooltip);
    });

    it('gives no false warning for File Path contains a word of the library\'s folder', () => {
        expect(iconFor([rule({field: 'file_path', operator: 'contains', values: ['Anime']})], '1').shown).toBe(false);
        expect(iconFor([rule({field: 'file_path', operator: 'contains', values: ['Westerns']})], '1').shown).toBe(false);
    });

    it('stays hidden when the preset\'s libraries overlap the ones chosen', () => {
        expect(iconFor([rule({field: 'library_id', operator: 'eq', values: ['1', '2']})], '1').shown).toBe(false);
        expect(iconFor([rule({field: 'library_id', operator: 'eq', values: ['2']})], '1,2').shown).toBe(false);
    });

    it('warns when a Library condition shares no library with the ones chosen', () => {
        const icon = iconFor([rule({field: 'library_id', operator: 'eq', values: ['2', '3']})], '1');

        expect(icon.shown).toBe(true);
        expect(icon.tooltip).toBe('This filter preset matches no file in Anime, because its Library condition names only other libraries.');
    });

    it('reads every path condition, not only the first', () => {
        const icon = iconFor([
            rule({field: 'file_path', operator: 'contains', values: ['x']}),
            rule({field: 'file_path', operator: 'starts_with', values: ['/media/DOCUMENTARY-HQ/']}),
        ], '1');

        expect(icon.shown).toBe(true);
    });

    it('warns for a Library Folder condition whose folders belong to other libraries, and not for one of the chosen library', () => {
        expect(iconFor([rule({field: 'library_folder', operator: 'eq', values: ['21']})], '1').tooltip)
            .toBe('This filter preset matches no file in Anime, because its Library Folder condition names only folders of other libraries.');
        expect(iconFor([rule({field: 'library_folder', operator: 'eq', values: ['21', '11']})], '1').shown).toBe(false);
    });

    it('stays hidden while one OR group can still match, and warns when every group cannot', () => {
        const blocked = rule({field: 'library_id', operator: 'eq', values: ['3'], connector: 'or'});
        const open = rule({field: 'file_extension', operator: 'eq', values: ['mkv']});
        expect(iconFor([blocked, open], '1').shown).toBe(false);

        const icon = iconFor([blocked, rule({field: 'folder_path', operator: 'eq', values: ['/media/DOCUMENTARY-LQ/Planet']})], '1');
        expect(icon.tooltip).toBe('This filter preset matches no file in Anime, because each of its groups has a Library or Folder Path condition that names only other libraries or places outside the folders of Anime.');
    });

    it('stays hidden for all libraries, a disabled rule, and a field comparison', () => {
        const blocked = rule({field: 'library_id', operator: 'eq', values: ['3']});
        expect(iconFor([blocked], '').shown).toBe(false);
        expect(iconFor([blocked], '__all__').shown).toBe(false);
        expect(iconFor([{...blocked, enabled: false}], '1').shown).toBe(false);
        expect(iconFor([{...rule({field: 'file_path', operator: 'eq', values: []}), compare_to: {source: 'file', field: 'filename'}}], '1').shown).toBe(false);
    });
});

describe('presetScopeConflict', () => {
    it('compares paths without case and with either slash, as a file is matched to its library', () => {
        expect(presetScopeConflict([rule({field: 'file_path', operator: 'starts_with', values: ['d:/movies/Alien']})], ['3'], LIBRARIES)).toBeNull();
        expect(presetScopeConflict([rule({field: 'file_path', operator: 'eq', values: ['D:\\Movies\\Alien.mkv']})], ['3'], LIBRARIES)).toBeNull();
    });

    it('takes a shorter start of the folder as a path that can match, and a sibling folder of a similar name as one that cannot', () => {
        expect(presetScopeConflict([rule({field: 'folder_path', operator: 'starts_with', values: ['/med']})], ['1'], LIBRARIES)).toBeNull();
        expect(presetScopeConflict([rule({field: 'folder_path', operator: 'starts_with', values: ['/media/AnimeX']})], ['1'], LIBRARIES)?.labels).toEqual(['Folder Path']);
    });

    it('takes File Path is the folder itself as matching no file, because a file lies below its folder', () => {
        expect(presetScopeConflict([rule({field: 'file_path', operator: 'eq', values: ['/media/Anime']})], ['1'], LIBRARIES)?.labels).toEqual(['File Path']);
        expect(presetScopeConflict([rule({field: 'folder_path', operator: 'eq', values: ['/media/Anime']})], ['1'], LIBRARIES)).toBeNull();
    });

    it('names several libraries with the serial comma', () => {
        const conflict = presetScopeConflict([rule({field: 'library_id', operator: 'eq', values: ['9']})], ['1', '2', '3'], LIBRARIES);

        expect(scopeConflictText(/** @type {*} */ (conflict))).toBe('This filter preset matches no file in Anime, Documentaries, and Movies, because its Library condition names only other libraries.');
    });
});
