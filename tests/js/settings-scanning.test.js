/**
 * Tests for settings-scanning.js: the question a save asks when it takes indexed files out of
 * the library.
 *
 * Mirrors: web/assets/js/app/settings-scanning.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {confirmAsk} from 'app/confirm';
import {requestJson} from 'app/json-request';
import {refreshSavedBaseline, snapshotFormJson} from 'app/settings-defaults';
import {initScanningSettings} from 'app/settings-scanning';

vi.mock('app/confirm', () => ({confirmAsk: vi.fn(), confirmDialog: vi.fn()}));
vi.mock('app/json-request', () => ({requestJson: vi.fn()}));

const CONFIRM = {title: 'Save Indexing Scope', message: 'The next scan takes 3 of 4 indexed files out of the library.'};

/** @returns {HTMLFormElement} */
function form() {
    return /** @type {HTMLFormElement} */ (document.getElementById('settings-scanning-form'));
}

/**
 * Presses Save as HTMX does, and answers what the press did.
 *
 * @param {string} [path]
 */
async function save(path = '/settings/scanning/save') {
    const issueRequest = vi.fn();
    const event = new CustomEvent('htmx:confirm', {bubbles: true, cancelable: true, detail: {path, issueRequest}});
    form().dispatchEvent(event);
    await new Promise((resolve) => setTimeout(resolve, 0));

    return {held: event.defaultPrevented, sent: issueRequest.mock.calls.length > 0};
}

beforeEach(() => {
    document.body.innerHTML = `
        <form id="settings-scanning-form" hx-post="/settings/scanning/save">
            <input name="library.index.only_extensions" value="">
            <input name="library.exclude.ignore_extensions" value="nfo">
            <textarea name="library.exclude.ignore_patterns"></textarea>
            <input name="watcher.settle_seconds" value="5">
            <span id="settings-save-status"></span>
        </form>`;
    confirmAsk.mockReset();
    requestJson.mockReset();
    refreshSavedBaseline(form());
    initScanningSettings();
});

afterEach(() => {
    document.body.innerHTML = '';
});

describe('a save of the Scanning page', () => {
    it('counts nothing while the index rules are as they were saved', async () => {
        form().elements.namedItem('watcher.settle_seconds').value = '9';

        expect(await save()).toEqual({held: false, sent: false});
        expect(requestJson).not.toHaveBeenCalled();
    });

    it('asks with the count of the files a new exclusion retires, and saves on a yes alone', async () => {
        form().elements.namedItem('library.exclude.ignore_extensions').value = 'nfo, mkv';
        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: {excluded: 3, total: 4, confirm: CONFIRM}}});

        confirmAsk.mockResolvedValueOnce({confirmed: false});
        expect(await save()).toEqual({held: true, sent: false});
        expect(confirmAsk).toHaveBeenCalledWith(CONFIRM);
        expect(requestJson).toHaveBeenCalledWith('/ui/settings/scanning/exclusion-preview', {form: {
            'library.index.only_extensions': '',
            'library.exclude.ignore_extensions': 'nfo, mkv',
            'library.exclude.ignore_patterns': '',
        }});

        confirmAsk.mockResolvedValueOnce({confirmed: true});
        expect(await save()).toEqual({held: true, sent: true});
    });

    it('saves with no question when no file leaves', async () => {
        form().elements.namedItem('library.exclude.ignore_patterns').value = '*/Sample/*';
        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: {excluded: 0, total: 4, confirm: null}}});

        expect(await save()).toEqual({held: true, sent: true});
        expect(confirmAsk).not.toHaveBeenCalled();
    });

    it('asks once for a Save pressed twice', async () => {
        form().elements.namedItem('library.exclude.ignore_extensions').value = 'mkv';
        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: {excluded: 3, total: 4, confirm: CONFIRM}}});
        let answer = null;
        confirmAsk.mockImplementation(() => new Promise((resolve) => { answer = resolve; }));

        await save();
        expect(await save()).toEqual({held: true, sent: false});
        expect(confirmAsk).toHaveBeenCalledTimes(1);
        answer({confirmed: false});
    });

    it('asks when the files cannot be counted', async () => {
        form().elements.namedItem('library.index.only_extensions').value = 'mkv';
        requestJson.mockResolvedValue({ok: false, data: null});
        confirmAsk.mockResolvedValue({confirmed: false});

        expect(await save()).toEqual({held: true, sent: false});
        expect(confirmAsk.mock.calls[0][0]).toMatchObject({title: 'Save Indexing Scope', okLabel: 'Save Anyway'});
        expect(confirmAsk.mock.calls[0][0].message).toContain('could not be counted');
    });

    it('counts from what was last saved', async () => {
        form().elements.namedItem('library.index.only_extensions').value = 'mkv';
        refreshSavedBaseline(form());

        expect(await save()).toEqual({held: false, sent: false});
    });

    it('leaves the requests of the Extension Groups table alone', async () => {
        form().elements.namedItem('library.index.only_extensions').value = 'mkv';

        expect(await save('/ui/settings/extension-groups')).toEqual({held: false, sent: false});
    });
});

describe('List Existing Subtitles', () => {
    const LIST = '/ui/settings/scanning/new-subtitles/list-existing';

    beforeEach(() => {
        form().insertAdjacentHTML('beforeend', `
            <input name="new_subtitles.languages" value="en">
            <input name="new_subtitles.list_no_language" value="1">
            <input name="new_subtitles.list_embedded" value="0">
            <div id="new-subtitles-existing-status"></div>`);
        refreshSavedBaseline(form());
    });

    it('lists while the settings above it are as they were saved', async () => {
        form().elements.namedItem('watcher.settle_seconds').value = '9';

        expect((await save(LIST)).held).toBe(false);
        expect(document.getElementById('new-subtitles-existing-status').textContent).toBe('');
    });

    /**
     * @param {string} path
     * @param {boolean} successful
     */
    function answer(path, successful) {
        form().dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail: {successful, requestConfig: {path}}}));
    }

    it('clears the line under Existing Subtitles when the settings are saved', () => {
        const status = document.getElementById('new-subtitles-existing-status');
        status.textContent = 'Listed 12 subtitles of Anime Shows.';

        answer('/ui/settings/extension-groups', true);
        expect(status.textContent).toBe('Listed 12 subtitles of Anime Shows.');
        answer('/settings/scanning/save', false);
        expect(status.textContent).toBe('Listed 12 subtitles of Anime Shows.');
        answer('/settings/scanning/save', true);
        expect(status.textContent).toBe('');
    });

    /** The library menu is no setting, so choosing a library leaves the page saved, and the button waits for a choice. */
    describe('the library menu', () => {
        beforeEach(() => {
            form().insertAdjacentHTML('beforeend', `
                <div id="new-subtitles-library" data-settings-form-exclude><input type="hidden" name="library_id" value=""></div>
                <button type="button" id="new-subtitles-list-existing" disabled>List Existing Subtitles</button>`);
            refreshSavedBaseline(form());
        });

        it('leaves the page saved when a library is chosen', () => {
            const before = snapshotFormJson(form());
            form().querySelector('[name=library_id]').value = '3';

            expect(snapshotFormJson(form())).toEqual(before);
            expect('library_id' in snapshotFormJson(form())).toBe(false);
        });

        it('turns List Existing Subtitles on once a library or All Libraries is chosen, and off for the empty choice', () => {
            const input = form().querySelector('[name=library_id]');
            const button = document.getElementById('new-subtitles-list-existing');
            const choose = (value) => {
                input.value = value;
                input.dispatchEvent(new Event('change', {bubbles: true}));
            };

            expect(button.disabled).toBe(true);
            choose('all');
            expect(button.disabled).toBe(false);
            choose('');
            expect(button.disabled).toBe(true);
            choose('3');
            expect(button.disabled).toBe(false);
        });
    });

    it('holds the listing while a setting it reads is not saved yet, and says to save first', async () => {
        form().elements.namedItem('new_subtitles.languages').value = 'en,de';

        expect(await save(LIST)).toEqual({held: true, sent: false});
        expect(document.getElementById('new-subtitles-existing-status').textContent)
            .toContain('Save the settings above first, because List Existing Subtitles reads the settings as they were last saved.');
    });
});
