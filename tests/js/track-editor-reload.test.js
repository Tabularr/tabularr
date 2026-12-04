/**
 * Tests for track-editor-reload.js, which brings Edit Tracks back after a reload.
 *
 * Mirrors: web/assets/js/app/track-editor-reload.js
 * Leaving the page keeps the open dialog, a reload opens it on the same files with its edits,
 * its selection, its presets and its builder, and nothing else brings it back.
 */
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {openEditTracksDialog} from 'app/context-menus';
import {toast} from 'app/toast';
import 'app/track-editor';
import {initializeEditTracksBaseline} from 'app/track-editor-history';
import {heldEditTracks, installEditTracksReload, keepEditTracks, restoreEditTracks} from 'app/track-editor-reload';
import {refreshTrackSelection, selectedTrackRows} from 'app/track-editor-selected';
import {snapshotManualState} from 'app/track-editor-state';
import {heldTrackPresetBuilder, reopenTrackPresetBuilder} from 'app/track-preset-builder';
import {fileView, mountDialog, trackView} from './support/edit-tracks-dialog.js';

vi.mock('app/context-menus', async (original) => ({...await original(), openEditTracksDialog: vi.fn()}));
vi.mock('app/toast', async (original) => ({...await original(), toast: {success: vi.fn(), warning: vi.fn(), error: vi.fn(), info: vi.fn()}}));
vi.mock('app/track-preset-builder', async (original) => ({...await original(), heldTrackPresetBuilder: vi.fn(() => null), reopenTrackPresetBuilder: vi.fn(async () => {})}));

const KEY = 'edit_tracks.reload';

/** @type {string} */
let navigationType = 'reload';

function mount(uids = ['1', '2']) {
    document.body.innerHTML = '';
    mountDialog([fileView({id: 11, path: '/a.mkv', filename: 'a.mkv', tracks: uids.map((uid) => trackView({id: uid, uid, title: 'Title ' + uid}))})], {
        outside: `
            <input type="search" id="et-file-search"><input type="checkbox" id="et-supported-only">
            <div class="modal-footer"><input type="checkbox" id="edit-tracks-check-file-use" checked><button id="edit-tracks-save"></button></div>
            <div id="et-builder-view" hidden></div>`,
    });
    initializeEditTracksBaseline(document.getElementById('edit-tracks-root'));
    refreshTrackSelection();
}

const titleOf = (uid) => document.querySelector(`.et-track[data-track-uid="${uid}"] [data-field="title"]`);

/** Edits track 2 by hand, as a person does, and checks track 1. */
function editAndCheck() {
    const title = titleOf('2');
    title.value = 'Commentary';
    title.dispatchEvent(new Event('input', {bubbles: true}));
    document.querySelector('.et-track[data-track-uid="1"] [data-select]').click();
    document.getElementById('edit-tracks-check-file-use').checked = false;
}

beforeEach(() => {
    navigationType = 'reload';
    vi.stubGlobal('performance', {now: () => Date.now(), getEntriesByType: () => [{type: navigationType}]});
    sessionStorage.clear();
    mount();
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.clearAllMocks();
    document.body.innerHTML = '';
});

describe('Edit Tracks after a reload', () => {
    it('keeps nothing of a dialog that holds nothing to lose', () => {
        expect(heldEditTracks()).toBeNull();
        keepEditTracks();
        expect(sessionStorage.getItem(KEY)).toBeNull();
    });

    it('puts back the edits, the selection and the check marks, and says so', async () => {
        editAndCheck();
        keepEditTracks();
        const held = JSON.parse(sessionStorage.getItem(KEY));
        expect(held.fileIds).toEqual(['11']);

        mount();
        expect(titleOf('2').value).toBe('Title 2');
        await restoreEditTracks(held);

        expect(titleOf('2').value).toBe('Commentary');
        expect(document.querySelector('.et-track[data-track-uid="2"]').classList.contains('is-modified')).toBe(true);
        expect(selectedTrackRows().map((track) => track.uid)).toEqual(['1']);
        expect(document.getElementById('edit-tracks-check-file-use').checked).toBe(false);
        expect(toast.success).toHaveBeenCalledOnce();
    });

    it('puts a hand edit back as one, so a preset applied later leaves it alone', async () => {
        editAndCheck();
        const before = [...snapshotManualState().overrides];
        const held = JSON.parse(JSON.stringify(heldEditTracks()));
        mount();
        await restoreEditTracks(held);

        expect(before).toHaveLength(1);
        expect([...snapshotManualState().overrides]).toEqual(before);
    });

    it('drops the edits to a file whose tracks changed meanwhile, and says so', async () => {
        editAndCheck();
        const held = JSON.parse(JSON.stringify(heldEditTracks()));
        mount(['1', '9']);
        await restoreEditTracks(held);

        expect(titleOf('9').value).toBe('Title 9');
        expect(document.querySelector('.et-track.is-modified')).toBeNull();
        expect(toast.warning.mock.calls[0][0]).toContain('1 file changed meanwhile');
        expect(toast.success).not.toHaveBeenCalled();
    });

    it('opens the builder again after the tracks are back', async () => {
        const builder = {presetId: 5, name: 'Edited', fields: [], draftKey: '', dirty: true, shown: true, section: 'audio', scroll: 0};
        heldTrackPresetBuilder.mockReturnValueOnce(builder);
        const held = JSON.parse(JSON.stringify(heldEditTracks()));
        mount();
        await restoreEditTracks(held);

        expect(reopenTrackPresetBuilder).toHaveBeenCalledWith(builder);
    });

    it('opens the dialog on a reload of the same page, and keeps it until it is back', async () => {
        editAndCheck();
        keepEditTracks();
        document.body.innerHTML = '';
        installEditTracksReload();

        expect(openEditTracksDialog).toHaveBeenCalledWith(['11']);
        // A second reload before the dialog came keeps the first one's edits.
        dispatchEvent(new Event('pagehide'));
        expect(sessionStorage.getItem(KEY)).not.toBeNull();

        mount();
        document.dispatchEvent(new CustomEvent('htmx:afterSettle'));
        await vi.waitFor(() => expect(sessionStorage.getItem(KEY)).toBeNull());
        expect(titleOf('2').value).toBe('Commentary');
    });

    it.each([
        ['another way to the page', 'navigate', location.pathname],
        ['another page', 'reload', '/elsewhere'],
    ])('stays closed and forgets on %s', (name, type, path) => {
        editAndCheck();
        sessionStorage.setItem(KEY, JSON.stringify({...heldEditTracks(), path}));
        navigationType = type;
        installEditTracksReload();

        expect(openEditTracksDialog).not.toHaveBeenCalled();
        expect(sessionStorage.getItem(KEY)).toBeNull();
    });

    it('stays closed when what was kept is unreadable', () => {
        sessionStorage.setItem(KEY, '{');
        installEditTracksReload();
        expect(openEditTracksDialog).not.toHaveBeenCalled();
    });

    it('forgets the dialog once it has closed', () => {
        editAndCheck();
        keepEditTracks();
        document.body.innerHTML = '';
        keepEditTracks();
        expect(sessionStorage.getItem(KEY)).toBeNull();
    });
});
