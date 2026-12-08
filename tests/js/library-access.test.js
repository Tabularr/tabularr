/**
 * Tests for library-access.js, the one reader of what the server published about library
 * access.
 *
 * The decision order is the whole of this module, and it is the half the server cannot
 * enforce for it: the general setting wins over a path's own, because a reader told "this
 * library is read only" while the install is read only would go and change the wrong
 * setting.
 *
 * Mirrors: web/assets/js/app/library-access.js
 */

import {afterEach, describe, expect, it} from 'vitest';
import {
    GLOBAL_READ_ONLY_REASON,
    LIBRARY_ACCESS_URL,
    LIBRARY_NOT_WRITABLE_REASON,
    LIBRARY_READ_ONLY_REASON,
    isGlobalReadOnlyRefusal,
    isLibraryReadOnly,
    libraryAccessMenuRowHtml,
    libraryAccessToastAction,
    readOnlyNoticeHtml,
    isRowNotWritable,
    isRowReadOnly,
    readOnlyReason,
} from 'app/library-access';

/** @param {string} value */
function setInstallAccess(value) {
    if (value === '') {
        delete document.body.dataset.libraryReadOnly;
        return;
    }
    document.body.dataset.libraryReadOnly = value;
}

function rows() {
    document.body.innerHTML = `
        <table><tbody>
            <tr class="media-row" id="writable" data-row-id="1"></tr>
            <tr class="media-row" id="refused" data-row-id="2" data-read-only="1"><td id="cell"></td></tr>
            <tr class="media-row" id="unwritable" data-row-id="3" data-read-only="1" data-not-writable="1"></tr>
        </tbody></table>`;

    return {
        writable: document.getElementById('writable'),
        refused: document.getElementById('refused'),
        unwritable: document.getElementById('unwritable'),
        cell: document.getElementById('cell'),
    };
}

afterEach(() => {
    setInstallAccess('');
    document.body.innerHTML = '';
});

describe('isLibraryReadOnly()', () => {
    it('is false while the layout says read and write', () => {
        setInstallAccess('0');

        expect(isLibraryReadOnly()).toBe(false);
    });

    it('is true while the layout says read only', () => {
        setInstallAccess('1');

        expect(isLibraryReadOnly()).toBe(true);
    });

    /** A partial rendered outside the web runtime carries no attribute, and did before. */
    it('is false with no attribute at all', () => {
        expect(isLibraryReadOnly()).toBe(false);
    });
});

describe('isRowReadOnly()', () => {
    it('reads the row the element is in, not only the row itself', () => {
        const {writable, refused, cell} = rows();

        expect(isRowReadOnly(refused)).toBe(true);
        expect(isRowReadOnly(cell)).toBe(true);
        expect(isRowReadOnly(writable)).toBe(false);
        expect(isRowReadOnly(null)).toBe(false);
    });
});

describe('readOnlyReason()', () => {
    it('is empty while nothing refuses', () => {
        const {writable} = rows();
        setInstallAccess('0');

        expect(readOnlyReason([writable])).toBe('');
    });

    it('names the library when one row is under a read-only one', () => {
        const {writable, refused} = rows();
        setInstallAccess('0');

        expect(readOnlyReason([writable, refused])).toBe(LIBRARY_READ_ONLY_REASON);
    });

    /**
     * The general setting is asked first even when the row also carries the attribute.
     * The two sentences send the reader to two different settings pages, and only one of
     * them is the one that would let the write through.
     */
    it('names the general setting even over a row that is refused too', () => {
        const {refused} = rows();
        setInstallAccess('1');

        expect(readOnlyReason([refused])).toBe(GLOBAL_READ_ONLY_REASON);
    });

    it('takes one element as well as a list', () => {
        const {refused} = rows();
        setInstallAccess('0');

        expect(readOnlyReason(refused)).toBe(LIBRARY_READ_ONLY_REASON);
    });

    /** One refused row refuses the selection, because the action is one action. */
    it('refuses a selection where only one row is refused', () => {
        const {writable, refused} = rows();
        setInstallAccess('0');

        expect(readOnlyReason([writable, writable, refused])).toBe(LIBRARY_READ_ONLY_REASON);
    });

    it('names the failed probe for a library the app could not write', () => {
        const {unwritable} = rows();
        setInstallAccess('0');

        expect(readOnlyReason([unwritable])).toBe(LIBRARY_NOT_WRITABLE_REASON);
    });

    /**
     * A measured refusal outranks a chosen one, for the reason the general setting outranks
     * both: it is the one with something to fix, and "this library is read only" would send
     * the reader after a setting nobody changed.
     */
    it('prefers the failed probe over a read-only row in the same selection', () => {
        const {refused, unwritable} = rows();
        setInstallAccess('0');

        expect(readOnlyReason([refused, unwritable])).toBe(LIBRARY_NOT_WRITABLE_REASON);
    });

    /** The general setting still wins, because it is the one that would let the write through. */
    it('names the general setting even over a failed probe', () => {
        const {unwritable} = rows();
        setInstallAccess('1');

        expect(readOnlyReason([unwritable])).toBe(GLOBAL_READ_ONLY_REASON);
    });
});

describe('isRowNotWritable()', () => {
    it('is true only for a row the server marked as measured-unwritable', () => {
        const {writable, refused, unwritable} = rows();

        expect(isRowNotWritable(unwritable)).toBe(true);
        expect(isRowNotWritable(refused)).toBe(false);
        expect(isRowNotWritable(writable)).toBe(false);
        expect(isRowNotWritable(null)).toBe(false);
    });
});

// A refusal explains the safe default where the user meets it, and links to the switch.
describe('the link to the Library Access switch', () => {
    it('opens the Safety section with the setting picked out', () => {
        expect(LIBRARY_ACCESS_URL).toBe('/settings/general?setting=library_read_only#safety');
        expect(libraryAccessToastAction().label).toBe('Open Library Access');
    });

    it('recognizes the refusal however the server led into it', () => {
        expect(isGlobalReadOnlyRefusal('Rename Files cannot run: Library Access is read only. Change it on Settings\u00A0→\u00A0General.')).toBe(true);
        expect(isGlobalReadOnlyRefusal('library access is read only')).toBe(true);
        expect(isGlobalReadOnlyRefusal(LIBRARY_READ_ONLY_REASON)).toBe(false);
    });

    it('says what is off and links the page path, escaping the consequence', () => {
        const holder = document.createElement('p');
        holder.innerHTML = readOnlyNoticeHtml('tasks <b>that</b> change files are off');

        expect(holder.textContent).toBe('Library Access is read only, so tasks <b>that</b> change files are off. Change it in Settings\u00A0→\u00A0General.');
        expect(holder.querySelector('a.reference-link')?.getAttribute('href')).toBe(LIBRARY_ACCESS_URL);
        expect(holder.querySelector('b')).toBeNull();
    });

    it('ends a menu with the link only while the install is read only', () => {
        setInstallAccess('0');
        expect(libraryAccessMenuRowHtml()).toBe('');

        setInstallAccess('1');
        const menu = document.createElement('div');
        menu.innerHTML = libraryAccessMenuRowHtml();
        const link = menu.querySelector('a.menu-item');

        expect(menu.firstElementChild?.classList.contains('menu-sep')).toBe(true);
        expect(link?.getAttribute('href')).toBe(LIBRARY_ACCESS_URL);
        expect(link?.hasAttribute('data-action')).toBe(false);
        expect(link?.textContent?.trim()).toBe('Open Library Access');
    });
});
