/**
 * The sending half of a browser upload: the checksum and the chunk loop.
 *
 * Mirrors: web/assets/js/app/file-upload.js
 *
 * The server keeps a chunk only when its CRC-32 matches, so the browser's checksum has to be
 * the value PHP's `crc32b` computes. The loop has to follow the server's answer about where a
 * file continues, or a lost reply turns into a duplicated or missing run of bytes.
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/toast', () => ({
    toast: {error: vi.fn(), success: vi.fn(), info: vi.fn(), warning: vi.fn()},
}));

import {installActionDelegation} from 'app/actions';
import {toast} from 'app/toast';
import {conflictNote, crc32Hex, onFilesDropped, runUpload} from 'app/file-upload';

const encoder = new TextEncoder();

beforeAll(() => installActionDelegation());

/**
 * @param {string} content
 * @param {string} [name]
 */
function makeFile(content, name = 'a.srt') {
    return new File([content], name);
}

/**
 * @param {File[]} files
 */
function makeState(files) {
    return {
        jobId: 7,
        files,
        totalBytes: files.reduce((sum, file) => sum + file.size, 0),
        sentBytes: 0,
        fileIndex: 0,
        canceled: false,
        controller: null,
        row: null,
        startedAt: Date.now(),
    };
}

/**
 * A response the way the chunk endpoint answers.
 *
 * @param {number} status
 * @param {object} body
 */
function reply(status, body) {
    return new Response(JSON.stringify(body), {status, headers: {'Content-Type': 'application/json'}});
}

/** The PUTs the loop sent, as `{url, offset, checksum, body}`. */
async function sentChunks(fetchMock) {
    const chunks = [];
    for (const [url, init] of fetchMock.mock.calls) {
        if (init.method !== 'PUT') {
            continue;
        }
        chunks.push({
            url,
            offset: Number(new URL(url, 'http://localhost').searchParams.get('offset')),
            checksum: init.headers['X-Upload-Checksum'],
            body: new TextDecoder().decode(init.body),
        });
    }
    return chunks;
}

describe('crc32Hex', () => {
    it('gives the standard CRC-32 that PHP hash("crc32b") gives', () => {
        expect(crc32Hex(encoder.encode('123456789'))).toBe('cbf43926');
        expect(crc32Hex(encoder.encode('The quick brown fox jumps over the lazy dog'))).toBe('414fa339');
    });

    it('gives eight zero digits for no bytes', () => {
        expect(crc32Hex(new Uint8Array(0))).toBe('00000000');
    });
});

describe('upload sizes', () => {
    it.each([[512, '512 B'], [1536, '1.50 KB'], [5 * 1024 ** 3, '5.00 GB']])(
        'shows %s bytes in the file row and total', async (bytes, expected) => {
            vi.stubGlobal('fetch', vi.fn(async () => reply(200, {ok: true, data: {conflicts: []}})));
            try {
                const dialog = makeDialog();
                const file = makeFile('x');
                Object.defineProperty(file, 'size', {value: bytes});
                onFilesDropped(dialog, {files: [file], items: []});
                expect(dialog.querySelector('.upload-file-size').textContent).toBe(expected);
                await vi.waitFor(() => expect(dialog.querySelector('[data-upload-status]').textContent)
                    .toBe(`1 file, ${expected}.`));
            } finally {
                vi.unstubAllGlobals();
            }
        },
    );
});

describe('runUpload', () => {
    /** @type {import('vitest').Mock} */
    let fetchMock;

    beforeEach(() => {
        fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);
        // The retry pause and the row removal run at once, so the loop is tested without waiting.
        vi.spyOn(window, 'setTimeout').mockImplementation((callback) => {
            callback();
            return 0;
        });
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
        vi.clearAllMocks();
    });

    it('sends each chunk at the offset where the last one ended, with its checksum', async () => {
        fetchMock
            .mockResolvedValueOnce(reply(200, {ok: true, data: {received: 4, complete: false}}))
            .mockResolvedValueOnce(reply(200, {ok: true, data: {received: 8, complete: false}}))
            .mockResolvedValueOnce(reply(200, {ok: true, data: {received: 10, complete: true}}));

        await runUpload(makeState([makeFile('abcdefghij')]), 4);

        const chunks = await sentChunks(fetchMock);
        expect(chunks.map((c) => [c.offset, c.body])).toEqual([[0, 'abcd'], [4, 'efgh'], [8, 'ij']]);
        expect(chunks[0].url).toBe('/ui/upload/7/0?offset=0');
        expect(chunks[0].checksum).toBe(crc32Hex(encoder.encode('abcd')));
        expect(toast.success).toHaveBeenCalledOnce();
    });

    it('sends every file in order, each under its own index', async () => {
        fetchMock
            .mockResolvedValueOnce(reply(200, {ok: true, data: {received: 2, complete: true}}))
            .mockResolvedValueOnce(reply(200, {ok: true, data: {received: 3, complete: true}}));

        await runUpload(makeState([makeFile('ab', 'a.srt'), makeFile('cde', 'b.srt')]), 4);

        const chunks = await sentChunks(fetchMock);
        expect(chunks.map((c) => c.url)).toEqual(['/ui/upload/7/0?offset=0', '/ui/upload/7/1?offset=0']);
    });

    it('shows standard sizes for sent bytes, total bytes and transfer speed', async () => {
        const now = Date.now();
        vi.spyOn(Date, 'now').mockReturnValue(now);
        const state = makeState([makeFile('x'.repeat(3072))]);
        state.startedAt = now - 1000;
        state.row = document.createElement('div');
        state.row.innerHTML = '<div data-upload-detail></div>';
        let progress = '';
        fetchMock.mockResolvedValueOnce(reply(200, {ok: true, data: {received: 1536, complete: false}}));
        fetchMock.mockImplementationOnce(async () => {
            progress = state.row.querySelector('[data-upload-detail]').textContent;
            return reply(200, {ok: true, data: {received: 3072, complete: true}});
        });

        await runUpload(state, 1536);

        expect(progress).toBe('50% · 1.50 KB of 3.00 KB · 1.50 KB/s');
    });

    it('sends a damaged chunk again', async () => {
        fetchMock
            .mockResolvedValueOnce(reply(422, {ok: false, error: 'The chunk arrived damaged.', data: {received: 0}}))
            .mockResolvedValueOnce(reply(200, {ok: true, data: {received: 4, complete: true}}));

        await runUpload(makeState([makeFile('abcd')]), 4);

        const chunks = await sentChunks(fetchMock);
        expect(chunks.map((c) => c.offset)).toEqual([0, 0]);
        expect(toast.success).toHaveBeenCalledOnce();
    });

    it('continues from the byte the server names when its answer was lost', async () => {
        fetchMock
            .mockResolvedValueOnce(reply(200, {ok: true, data: {received: 4, complete: false}}))
            .mockResolvedValueOnce(reply(409, {ok: false, data: {received: 8, complete: false}}))
            .mockResolvedValueOnce(reply(200, {ok: true, data: {received: 10, complete: true}}));

        await runUpload(makeState([makeFile('abcdefghij')]), 4);

        const chunks = await sentChunks(fetchMock);
        expect(chunks.map((c) => [c.offset, c.body])).toEqual([[0, 'abcd'], [4, 'efgh'], [8, 'ij']]);
    });

    it('retries a dropped connection', async () => {
        fetchMock
            .mockRejectedValueOnce(new TypeError('Failed to fetch'))
            .mockResolvedValueOnce(reply(200, {ok: true, data: {received: 4, complete: true}}));

        await runUpload(makeState([makeFile('abcd')]), 4);

        expect((await sentChunks(fetchMock)).length).toBe(2);
        expect(toast.success).toHaveBeenCalledOnce();
    });

    it('stops when the upload was canceled elsewhere, without canceling it again', async () => {
        fetchMock.mockResolvedValueOnce(reply(410, {ok: false, error: 'This upload was canceled or has ended.'}));

        await runUpload(makeState([makeFile('abcdefgh')]), 4);

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(toast.error).toHaveBeenCalledWith('This upload was canceled or has ended.', expect.anything());
    });

    it('cancels the upload on the server when a chunk is refused outright', async () => {
        fetchMock
            .mockResolvedValueOnce(reply(400, {ok: false, error: 'The chunk runs past the end.'}))
            .mockResolvedValueOnce(reply(200, {ok: true}));

        await runUpload(makeState([makeFile('abcd')]), 4);

        const [url, init] = fetchMock.mock.calls[1];
        expect(url).toBe('/ui/upload/7/cancel');
        expect(init.method).toBe('POST');
        expect(toast.error).toHaveBeenCalledWith('The chunk runs past the end.', expect.anything());
    });

    it('gives up and cancels after a chunk keeps arriving damaged', async () => {
        fetchMock.mockImplementation((url, init) => Promise.resolve(init.method === 'PUT'
            ? reply(422, {ok: false, error: 'The chunk arrived damaged.', data: {received: 0}})
            : reply(200, {ok: true})));

        await runUpload(makeState([makeFile('abcd')]), 4);

        const puts = (await sentChunks(fetchMock)).length;
        expect(puts).toBe(6);
        expect(fetchMock.mock.calls.at(-1)[0]).toBe('/ui/upload/7/cancel');
        expect(toast.error).toHaveBeenCalledOnce();
    });

    it('sends nothing for an empty file, which the server completed when it was staged', async () => {
        await runUpload(makeState([makeFile('')]), 4);

        expect(fetchMock).not.toHaveBeenCalled();
        expect(toast.success).toHaveBeenCalledOnce();
    });
});

/** @param {{disabled?: boolean, trashRefusal?: string}} [options] */
function makeDialog({disabled = false, trashRefusal = ''} = {}) {
    document.body.innerHTML = `
        <div data-upload-dialog data-max-files="1000" data-folder-path="/media/Show">
            <input type="file" data-upload-input data-action-change="upload.choose" ${disabled ? 'disabled' : ''}><label class="upload-picker"></label>
            <ul data-upload-list hidden></ul>
            <div data-trash-refusal="${trashRefusal}">
                <input type="checkbox" name="on_conflict" value="replace" data-action-change="upload.policy">
                <label class="is-disabled">
                    <input type="checkbox" name="trash_replaced" value="1" data-action-change="upload.policy" data-option-reason="trash-reason" aria-describedby="trash-reason" disabled>
                </label>
                <small id="trash-reason">Check "Replace Existing Files" first.</small>
                <input type="checkbox" name="on_conflict" value="keep_both" data-action-change="upload.policy">
            </div>
            <div class="inline-status" data-upload-status></div>
            <button data-upload-submit disabled>Upload</button>
        </div>`;
    return /** @type {HTMLElement} */ (document.querySelector('[data-upload-dialog]'));
}

describe('onFilesDropped', () => {
    beforeEach(() => {
        vi.stubGlobal('fetch', vi.fn(async () => reply(200, {ok: true, data: {conflicts: []}})));
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    /**
     * A drop as the browser describes it: one item per dropped entry, and the files.
     *
     * @param {File[]} files
     * @param {boolean[]} [directories]
     */
    function transfer(files, directories = []) {
        return {
            files,
            items: files.map((file, i) => ({kind: 'file', webkitGetAsEntry: () => ({isDirectory: directories[i] === true})})),
        };
    }

    it('lists dropped files and enables Upload, as choosing them would', () => {
        const dialog = makeDialog();

        onFilesDropped(dialog, transfer([makeFile('abc', 'a.srt'), makeFile('defg', 'b.srt')]));

        const rows = Array.from(dialog.querySelectorAll('.upload-file-name')).map((el) => el.textContent);
        expect(rows).toEqual(['a.srt', 'b.srt']);
        expect(dialog.querySelector('[data-upload-list]').hidden).toBe(false);
        expect(dialog.querySelector('[data-upload-submit]').disabled).toBe(false);
        expect(dialog.querySelector('[data-upload-status]').textContent).toBe('2 files, 7 B.');
    });

    it('appends later drops and removes one file without disturbing the others', () => {
        const dialog = makeDialog();
        onFilesDropped(dialog, transfer([makeFile('abc', 'a.srt')]));
        onFilesDropped(dialog, transfer([makeFile('de', 'b.srt'), makeFile('fghi', 'c.srt')]));

        expect(Array.from(dialog.querySelectorAll('.upload-file-name'), (el) => el.textContent))
            .toEqual(['a.srt', 'b.srt', 'c.srt']);
        dialog.querySelectorAll('[data-action="upload.remove"]')[1].click();

        expect(Array.from(dialog.querySelectorAll('.upload-file-name'), (el) => el.textContent))
            .toEqual(['a.srt', 'c.srt']);
        expect(dialog.querySelector('[data-upload-status]').textContent).toBe('2 files, 7 B.');
        expect(dialog.querySelector('[data-upload-submit]').disabled).toBe(false);
        expect(dialog.querySelectorAll('[data-action="upload.remove"]')[1].getAttribute('aria-label'))
            .toBe('Remove \u2068c.srt\u2069');
    });

    it('replaces a repeated name in place instead of queueing an invalid duplicate', () => {
        const dialog = makeDialog();
        onFilesDropped(dialog, transfer([makeFile('abc', 'a.srt'), makeFile('de', 'b.srt')]));
        onFilesDropped(dialog, transfer([makeFile('12345', 'a.srt')]));

        expect(Array.from(dialog.querySelectorAll('.upload-file-name'), (el) => el.textContent))
            .toEqual(['a.srt', 'b.srt']);
        expect(dialog.querySelector('[data-upload-status]').textContent).toBe('2 files, 7 B.');
    });

    it('keeps differently cased names distinct for case-sensitive destinations', () => {
        const dialog = makeDialog();
        onFilesDropped(dialog, transfer([makeFile('abc', 'Show.srt')]));
        onFilesDropped(dialog, transfer([makeFile('de', 'show.srt')]));

        expect(Array.from(dialog.querySelectorAll('.upload-file-name'), (el) => el.textContent))
            .toEqual(['Show.srt', 'show.srt']);
    });

    it('holds a zero-byte drop until it is removed', () => {
        const dialog = makeDialog();
        onFilesDropped(dialog, transfer([makeFile('abc', 'a.srt'), makeFile('', 'from-archive.srt')]));

        expect(dialog.querySelector('[data-upload-status]').textContent).toContain('0 B drop');
        expect(dialog.querySelector('[data-upload-submit]').disabled).toBe(true);
        expect(dialog.querySelectorAll('.upload-file-note')[1].textContent).toContain('no readable bytes');

        dialog.querySelectorAll('[data-action="upload.remove"]')[1].click();

        expect(dialog.querySelector('[data-upload-status]').textContent).toBe('1 file, 3 B.');
        expect(dialog.querySelector('[data-upload-submit]').disabled).toBe(false);
    });

    it('appends picker choices and accepts an intentionally empty picker file', () => {
        const dialog = makeDialog();
        const input = dialog.querySelector('[data-upload-input]');
        Object.defineProperty(input, 'files', {configurable: true, value: [makeFile('abc', 'a.srt')]});
        input.dispatchEvent(new Event('change', {bubbles: true}));
        Object.defineProperty(input, 'files', {configurable: true, value: [makeFile('', 'empty.srt')]});
        input.dispatchEvent(new Event('change', {bubbles: true}));

        expect(Array.from(dialog.querySelectorAll('.upload-file-name'), (el) => el.textContent))
            .toEqual(['a.srt', 'empty.srt']);
        expect(dialog.querySelector('[data-upload-status]').textContent).toBe('2 files, 3 B.');
        expect(dialog.querySelector('[data-upload-submit]').disabled).toBe(false);
    });

    it('ignores a conflict reply after the last file is removed', async () => {
        let answer;
        vi.stubGlobal('fetch', vi.fn(() => new Promise((resolve) => { answer = resolve; })));
        const dialog = makeDialog();
        onFilesDropped(dialog, transfer([makeFile('abc', 'a.srt')]));
        dialog.querySelector('[data-action="upload.remove"]').click();
        answer(reply(200, {ok: true, data: {conflicts: [
            {index: 0, name: 'a.srt', kept_as: 'a (1).srt', is_folder: false},
        ]}}));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(dialog.querySelector('[data-upload-status]').textContent).toBe('');
        expect(dialog.querySelector('[data-upload-submit]').disabled).toBe(true);
    });

    it('refuses a drop that holds a folder and says why', () => {
        const dialog = makeDialog();

        onFilesDropped(dialog, transfer([makeFile('', 'Season 01'), makeFile('x', 'a.srt')], [true, false]));

        expect(dialog.querySelector('[data-upload-status]').textContent).toContain('Folders cannot be uploaded');
        expect(dialog.querySelector('[data-upload-status]').classList.contains('inline-status--error')).toBe(true);
        expect(dialog.querySelector('[data-upload-submit]').disabled).toBe(true);
    });

    it('shortens the drop box once files are listed', () => {
        const dialog = makeDialog();

        onFilesDropped(dialog, transfer([makeFile('abc', 'a.srt')]));

        expect(dialog.querySelector('.upload-picker').classList.contains('has-files')).toBe(true);
    });

    it('ignores a drop on a dialog whose folder cannot receive files', () => {
        const dialog = makeDialog({disabled: true});

        onFilesDropped(dialog, transfer([makeFile('abc', 'a.srt')]));

        expect(dialog.querySelector('[data-upload-submit]').disabled).toBe(true);
        expect(dialog.querySelector('[data-upload-list]').hidden).toBe(true);
    });
});

describe('conflictNote', () => {
    const taken = {keptAs: 'a (1).srt', isFolder: false};

    it('says nothing about a free name', () => {
        expect(conflictNote(undefined, 'stop')).toEqual(['', '']);
    });

    it('marks a taken name, then says what each choice does with it', () => {
        expect(conflictNote(taken, 'stop')).toEqual(['Already in this folder', 'danger']);
        expect(conflictNote(taken, 'replace')).toEqual(['Deletes the existing file', 'warning']);
        expect(conflictNote(taken, 'keep_both')).toEqual(['Uploads as a (1).srt', 'muted']);
    });

    it('says a replaced file goes to the trash when that was chosen', () => {
        expect(conflictNote(taken, 'replace', true)).toEqual(['Moves the existing file to the trash', 'muted']);
    });

    it('never offers to replace a folder', () => {
        expect(conflictNote({keptAs: 'Extras (1)', isFolder: true}, 'replace')).toEqual(['A folder has this name', 'danger']);
    });
});

describe('conflicts in the upload dialog', () => {
    /** @type {import('vitest').Mock} */
    let fetchMock;

    beforeEach(() => {
        fetchMock = vi.fn(async () => reply(200, {
            ok: true,
            data: {conflicts: [{index: 1, name: 'b.srt', kept_as: 'b (1).srt', is_folder: false}]},
        }));
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    /**
     * Drops two files, the second of them taken, and waits for the conflict check.
     *
     * @param {{trashRefusal?: string}} [options]
     */
    async function dropWithConflict(options = {}) {
        const dialog = makeDialog(options);
        onFilesDropped(dialog, {files: [makeFile('abc', 'a.srt'), makeFile('de', 'b.srt')], items: []});
        await vi.waitFor(() => expect(dialog.querySelectorAll('.upload-file-note:not([hidden])')).toHaveLength(1));
        return dialog;
    }

    /**
     * @param {HTMLElement} dialog
     * @param {string} value
     */
    async function checkOption(dialog, value, checked = true) {
        const box = /** @type {HTMLInputElement} */ (dialog.querySelector(`input[value="${value}"]`));
        box.checked = checked;
        box.dispatchEvent(new Event('change', {bubbles: true}));
    }

    /** @param {HTMLElement} dialog */
    function trashBox(dialog) {
        return /** @type {HTMLInputElement} */ (dialog.querySelector('input[name="trash_replaced"]'));
    }

    it('asks which chosen names are already in the folder', async () => {
        await dropWithConflict();

        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/ui/upload/conflicts');
        expect(JSON.parse(init.body)).toEqual({destination_dir: '/media/Show', names: ['a.srt', 'b.srt']});
    });

    it('marks the taken file in the list and holds Upload with one sentence', async () => {
        const dialog = await dropWithConflict();

        const notes = Array.from(dialog.querySelectorAll('.upload-file-note')).map((el) => el.hidden ? '' : el.textContent);
        expect(notes).toEqual(['', 'Already in this folder']);
        const status = dialog.querySelector('[data-upload-status]');
        expect(status.textContent).toBe('One of the files is already in this folder. Choose Replace Existing Files or Keep Both Files to upload it.');
        expect(status.textContent).not.toContain('b.srt');
        expect(dialog.querySelector('[data-upload-submit]').disabled).toBe(true);
    });

    it('checks conflict positions again after a file is removed', async () => {
        fetchMock.mockImplementation(async (_url, init) => {
            const names = JSON.parse(init.body).names;
            const index = names.indexOf('b.srt');
            return reply(200, {ok: true, data: {conflicts: index < 0 ? [] : [
                {index, name: 'b.srt', kept_as: 'b (1).srt', is_folder: false},
            ]}});
        });
        const dialog = await dropWithConflict();
        dialog.querySelector('[data-action="upload.remove"]').click();
        await vi.waitFor(() => expect(dialog.querySelector('.upload-file-note').textContent)
            .toBe('Already in this folder'));

        expect(Array.from(dialog.querySelectorAll('.upload-file-name'), (el) => el.textContent)).toEqual(['b.srt']);
        expect(JSON.parse(fetchMock.mock.calls.at(-1)[1].body).names).toEqual(['b.srt']);
    });

    it('enables Upload once Keep Both is checked, and shows the name the file will take', async () => {
        const dialog = await dropWithConflict();

        await checkOption(dialog, 'keep_both');

        expect(dialog.querySelectorAll('.upload-file-note')[1].textContent).toBe('Uploads as b (1).srt');
        expect(dialog.querySelector('[data-upload-submit]').disabled).toBe(false);
        expect(dialog.querySelector('[data-upload-status]').textContent).toBe('2 files, 5 B.');
    });

    it('clears Keep Both when Replace is checked, because a file is either replaced or kept', async () => {
        const dialog = await dropWithConflict();

        await checkOption(dialog, 'keep_both');
        await checkOption(dialog, 'replace');

        expect(dialog.querySelector('input[value="keep_both"]').checked).toBe(false);
        expect(dialog.querySelectorAll('.upload-file-note')[1].textContent).toBe('Deletes the existing file');
        expect(dialog.querySelector('[data-upload-submit]').disabled).toBe(false);
    });

    it('offers the trash box only while Replace is checked', async () => {
        const dialog = await dropWithConflict();
        expect(trashBox(dialog).disabled).toBe(true);

        await checkOption(dialog, 'replace');

        expect(trashBox(dialog).disabled).toBe(false);
        expect(trashBox(dialog).closest('label').classList.contains('is-disabled')).toBe(false);
        expect(document.getElementById('trash-reason').hidden).toBe(true);
        expect(trashBox(dialog).hasAttribute('aria-describedby')).toBe(false);
    });

    it('says the replaced file goes to the trash once the trash box is checked', async () => {
        const dialog = await dropWithConflict();

        await checkOption(dialog, 'replace');
        await checkOption(dialog, '1');

        expect(dialog.querySelectorAll('.upload-file-note')[1].textContent).toBe('Moves the existing file to the trash');
    });

    it('clears the trash box when Replace is cleared, so a hidden choice is never sent', async () => {
        const dialog = await dropWithConflict();

        await checkOption(dialog, 'replace');
        await checkOption(dialog, '1');
        await checkOption(dialog, 'replace', false);

        expect(trashBox(dialog).checked).toBe(false);
        expect(trashBox(dialog).disabled).toBe(true);
    });

    it('keeps the trash box dead when the trash cannot take files from this folder', async () => {
        const dialog = await dropWithConflict({trashRefusal: 'Trash directory is not configured.'});

        await checkOption(dialog, 'replace');

        expect(trashBox(dialog).disabled).toBe(true);
        expect(trashBox(dialog).closest('label').classList.contains('is-disabled')).toBe(true);
        expect(document.getElementById('trash-reason').hidden).toBe(false);
        expect(trashBox(dialog).getAttribute('aria-describedby')).toBe('trash-reason');
        expect(dialog.querySelectorAll('.upload-file-note')[1].textContent).toBe('Deletes the existing file');
    });
});
