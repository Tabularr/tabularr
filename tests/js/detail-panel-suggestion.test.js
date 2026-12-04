/**
 * Tests for selectSuggestionTitle(). Clicking a title in the top-search
 * suggestion menu.
 *
 * Mirrors: web/assets/js/app/detail-panel.js
 *
 * A hit opens its title whatever Search Only Current Library and Folder says, as
 * docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings" states.
 * pathNavOpenTitle() runs the jump, clears the typed query the title answers and
 * lets a library that does not hold the title give way. A hit with no title is a
 * jump to its folder through pathNavJumpTo(). path-nav.test.js covers both.
 */

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';

// Mock path-nav so we can observe the call without triggering a real table
// reload (pathNavJumpTo → pathNavGoTo → submitFilters → fetch).
vi.mock('app/path-nav', () => ({
    pathNavJumpTo: vi.fn(),
    pathNavOpenTitle: vi.fn(),
    pathNavRecordRecentPath: vi.fn(),
}));

import { selectSuggestionTitle } from 'app/detail-panel';
import { pathNavJumpTo, pathNavOpenTitle } from 'app/path-nav';

describe('selectSuggestionTitle()', () => {
    /** @type {HTMLElement} */
    let shell;

    beforeEach(() => {
        vi.clearAllMocks();
        shell = document.createElement('div');
        shell.className = 'top-search-shell';
        document.body.appendChild(shell);
        const input = document.createElement('input');
        input.id = 'top-search';
        input.value = 'batman';
        shell.appendChild(input);
    });

    afterEach(() => {
        shell.remove();
    });

    it('opens the title', () => {
        selectSuggestionTitle(42, '/movies/Batman (1989)', 'Batman');

        expect(pathNavOpenTitle).toHaveBeenCalledWith(42, 'Batman', '/movies/Batman (1989)', {});
        expect(pathNavJumpTo).not.toHaveBeenCalled();
    });

    it('opens the title the same way with Search Only Current Library and Folder on', () => {
        shell.dataset.searchAllLibraries = '0';

        selectSuggestionTitle(42, '/movies/Batman (1989)', 'Batman');

        expect(pathNavOpenTitle).toHaveBeenCalledWith(42, 'Batman', '/movies/Batman (1989)', {});
    });

    it('opens an episode selected inside its title', () => {
        const select = {fileId: 900, filePath: '/tv/Show/Season 01/S01E01.mkv'};

        selectSuggestionTitle(7, '/tv/Show', 'Show', select);

        expect(pathNavOpenTitle).toHaveBeenCalledWith(7, 'Show', '/tv/Show', select);
    });

    it('jumps to the folder of a hit with no title, trusted so the nav-bar allow-list cannot swallow it', () => {
        // The allow-list is there to stop a TYPED path wandering out of the configured
        // libraries. A search hit's path comes out of the database, and it can sit
        // outside them: deleting a library path leaves its titles indexed (identity is
        // durable), so search still offers them. Without the exemption the jump hits
        // a bare `return`. The row is clickable and the click does nothing at all,
        // which is how a real title ("Friends (2002)", under a removed library path)
        // looked completely broken.
        selectSuggestionTitle(0, '/removed-library/Friends (2002)/ep.mkv', 'Friends');

        expect(pathNavJumpTo).toHaveBeenCalledWith(
            '/removed-library/Friends (2002)/ep.mkv', 'title', {trusted: true},
        );
    });

    it('does nothing when titlePath is empty', () => {
        selectSuggestionTitle(42, '', 'Batman');

        expect(pathNavJumpTo).not.toHaveBeenCalled();
        expect(pathNavOpenTitle).not.toHaveBeenCalled();
        // Search box is left untouched when we bail early.
        expect(/** @type {HTMLInputElement} */ (document.getElementById('top-search')).value).toBe('batman');
    });
});
