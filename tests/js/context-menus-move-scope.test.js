import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/grid-row-element', () => import('./support/grid-row-copies-fixture.js'));

import {buildMoveResultPath, dropFolderFromSelection, updatePathOperationDialog} from 'app/context-menus';

describe('path operation mode preview', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <form data-path-operation-dialog>
                <section data-path-operation-mode>
                    <input type="hidden" name="operation_mode" value="folders">
                    <button type="button" data-operation-mode="files"
                            data-source-label="12 files from 1 folder"
                            data-source-display="12 files from 1 folder"
                            data-destination="/media/Series/ANIME/Akane-banashi (2026)"
                            data-result-count="12">Files</button>
                    <button type="button" data-operation-mode="folders"
                            data-source-label="Season 01"
                            data-source-display="/media/Series/ANIME/Akane-banashi (2026)/Season 01"
                            data-destination="/media/Series/ANIME/Akane-banashi (2026)"
                            data-result-suffix="Season 01"
                            data-result-count="1">Folders</button>
                    <button type="button" data-operation-mode="titles"
                            data-source-label="Akane-banashi (2026)"
                            data-source-display="/media/Series/ANIME/Akane-banashi (2026)"
                            data-destination="/media/Series/ANIME"
                            data-result-suffix="Akane-banashi (2026)"
                            data-result-count="1">Titles</button>
                    <span data-path-operation-source-name></span>
                    <code data-path-operation-source></code>
                    <code data-path-operation-result></code>
                </section>
                <div data-path-operation-affected="files" hidden>Loose files</div>
                <div data-path-operation-affected="folders">Season files</div>
                <div data-path-operation-affected="titles" hidden>Title files</div>
                <input name="destination_path"
                       value="/media/Series/ANIME/Akane-banashi (2026)">
                <p data-dest-shown><code></code></p>
                <button data-path-operation-submit disabled>Move</button>
                <div class="inline-status inline-status--error"><span class="inline-status__text">Cannot continue: collision.</span></div>
                <div data-media-manager-move-helper
                     data-title-helper="Update title path"
                     data-folder-helper="Rescan only"><label data-tooltip=""></label></div>
            </form>
        `;
    });

    it('previews the exact selected season by default', () => {
        const dialog = document.querySelector('[data-path-operation-dialog]');

        updatePathOperationDialog(dialog);

        expect(document.querySelector('[data-path-operation-source]').textContent)
            .toBe('/media/Series/ANIME/Akane-banashi (2026)/Season 01');
        expect(document.querySelector('[data-path-operation-result]').textContent)
            .toBe('/media/Series/ANIME/Akane-banashi (2026)/Season 01');
        expect(document.querySelector('[data-path-operation-source-name]').textContent).toBe('Season 01');
        expect(document.querySelector('[data-media-manager-move-helper] label').dataset.tooltip).toBe('Rescan only');
        expect(document.querySelector('[data-path-operation-affected="folders"]').hidden).toBe(false);
        expect(document.querySelector('[data-path-operation-affected="titles"]').hidden).toBe(true);
    });

    it('switches the source, destination parent, result, and Servarr explanation together', () => {
        const dialog = document.querySelector('[data-path-operation-dialog]');
        const mode = document.querySelector('input[name="operation_mode"]');
        mode.value = 'titles';

        updatePathOperationDialog(dialog, true);

        expect(document.querySelector('input[name="destination_path"]').value).toBe('/media/Series/ANIME');
        expect(document.querySelector('[data-path-operation-source]').textContent)
            .toBe('/media/Series/ANIME/Akane-banashi (2026)');
        expect(document.querySelector('[data-path-operation-result]').textContent)
            .toBe('/media/Series/ANIME/Akane-banashi (2026)');
        expect(document.querySelector('[data-path-operation-source-name]').textContent)
            .toBe('Akane-banashi (2026)');
        expect(document.querySelector('[data-media-manager-move-helper] label').dataset.tooltip).toBe('Update title path');
        expect(document.querySelector('[data-path-operation-affected="folders"]').hidden).toBe(true);
        expect(document.querySelector('[data-path-operation-affected="titles"]').hidden).toBe(false);
    });

    it('updates the result without replacing a manually chosen destination', () => {
        const dialog = document.querySelector('[data-path-operation-dialog]');
        const destination = document.querySelector('input[name="destination_path"]');
        destination.value = '/media/Series/ANIME-DUB';

        updatePathOperationDialog(dialog);

        expect(destination.value).toBe('/media/Series/ANIME-DUB');
        expect(document.querySelector('[data-path-operation-result]').textContent)
            .toBe('/media/Series/ANIME-DUB/Season 01');
    });

    it('shows the typed destination under the field with each folder name isolated', () => {
        const dialog = document.querySelector('[data-path-operation-dialog]');
        const override = String.fromCodePoint(0x202E);
        document.querySelector('input[name="destination_path"]').value = `/media/${override}Series`;

        updatePathOperationDialog(dialog);

        expect(document.querySelector('[data-dest-shown] code').innerHTML)
            .toBe(`/<bdi>media</bdi>/<bdi>${override}Series</bdi>`);
    });

    it('clears a stale collision warning after the user changes the destination', () => {
        const dialog = document.querySelector('[data-path-operation-dialog]');

        updatePathOperationDialog(dialog, false, true);

        expect(document.querySelector('.inline-status').textContent).toBe('');
        expect(document.querySelector('.inline-status').classList.contains('inline-status--error')).toBe(false);
        expect(document.querySelector('[data-path-operation-submit]').disabled).toBe(false);
    });

    it('keeps the button off while the chosen mode covers no file, and turns it on for one that does', () => {
        const dialog = document.querySelector('[data-path-operation-dialog]');
        const folders = document.querySelector('[data-operation-mode="folders"]');
        const submit = document.querySelector('[data-path-operation-submit]');
        folders.disabled = true;

        updatePathOperationDialog(dialog, false, true);
        expect(submit.disabled).toBe(true);

        document.querySelector('input[name="operation_mode"]').value = 'titles';
        updatePathOperationDialog(dialog, true, true);
        expect(submit.disabled).toBe(false);
    });
});

describe('path operation fitted name', () => {
    const SOURCE = '/media/Series/Show/Show - S01E01 - A Long Title [1080p].mkv';
    const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

    /** Answers the fitted-name route with `answer(destination)`. */
    function fitServer(answer) {
        global.fetch = vi.fn((url, init) => {
            const body = new URLSearchParams(init.body);
            const requested = body.get('destination_path').trim() + '/' + SOURCE.split('/').at(-1);
            const data = {requested, path: requested, refusal: '', ...answer(body.get('destination_path'), requested)};
            return Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data})});
        });
    }

    beforeEach(() => {
        document.body.innerHTML = `
            <form data-path-operation-dialog>
                <section data-path-operation-mode>
                    <input type="hidden" name="operation_mode" value="files">
                    <button type="button" data-operation-mode="files"
                            data-source-label="1 file"
                            data-source-display="${SOURCE}"
                            data-destination="/media/Series/Show"
                            data-result-suffix="${SOURCE.split('/').at(-1)}"
                            data-result-count="1">Files</button>
                    <code data-path-operation-source></code>
                    <code data-path-operation-result></code>
                </section>
                <div class="inline-status inline-status--sm" data-path-operation-fit-note role="status"></div>
                <input name="destination_path" value="/media/Archive">
            </form>
        `;
    });

    afterEach(() => {
        delete global.fetch;
    });

    it('shows the shortened name the run writes once the destination settles', async () => {
        fitServer((destination, requested) => ({path: requested.replace('A Long Title', 'A Lo...')}));
        const dialog = document.querySelector('[data-path-operation-dialog]');

        updatePathOperationDialog(dialog);
        expect(document.querySelector('[data-path-operation-result]').textContent)
            .toBe('/media/Archive/Show - S01E01 - A Long Title [1080p].mkv');
        await wait(300);

        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(global.fetch.mock.calls[0][0]).toBe('/partials/ctx-dialog/path-operation/fitted-name');
        expect(new URLSearchParams(global.fetch.mock.calls[0][1].body).get('source_path')).toBe(SOURCE);
        expect(document.querySelector('[data-path-operation-result]').textContent)
            .toBe('/media/Archive/Show - S01E01 - A Lo... [1080p].mkv');
        expect(document.querySelector('[data-path-operation-fit-note]').textContent)
            .toBe('Shortened by Long Name Handling.');
    });

    it('shows a refusal and keeps the name asked for', async () => {
        fitServer(() => ({refusal: 'The name needs 300 bytes. See Settings → File Naming → Long Name Handling.'}));
        const dialog = document.querySelector('[data-path-operation-dialog]');

        updatePathOperationDialog(dialog);
        await wait(300);

        expect(document.querySelector('[data-path-operation-result]').textContent)
            .toBe('/media/Archive/Show - S01E01 - A Long Title [1080p].mkv');
        const note = document.querySelector('[data-path-operation-fit-note]');
        expect(note.textContent).toContain('The name needs 300 bytes.');
        expect(note.classList.contains('inline-status--warning')).toBe(true);
    });

    it('asks once for the last destination typed and drops an answer it no longer needs', async () => {
        fitServer((destination, requested) => ({path: requested.replace('A Long Title', 'A Lo...')}));
        const dialog = document.querySelector('[data-path-operation-dialog]');
        const destination = document.querySelector('input[name="destination_path"]');

        updatePathOperationDialog(dialog);
        destination.value = '/media/Archive/Sub';
        updatePathOperationDialog(dialog);
        await wait(300);

        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(new URLSearchParams(global.fetch.mock.calls[0][1].body).get('destination_path')).toBe('/media/Archive/Sub');

        // A destination changed while the request is out leaves the line on the new path.
        global.fetch.mockClear();
        destination.value = '/media/Other';
        updatePathOperationDialog(dialog);
        await wait(260);
        destination.value = '/media/Third';
        updatePathOperationDialog(dialog);
        await wait(0);
        expect(document.querySelector('[data-path-operation-result]').textContent)
            .toBe('/media/Third/Show - S01E01 - A Long Title [1080p].mkv');
        expect(document.querySelector('[data-path-operation-fit-note]').textContent).toBe('');
    });

    it('asks nothing for a selection that shows no file name', async () => {
        fitServer(() => ({}));
        const dialog = document.querySelector('[data-path-operation-dialog]');
        document.querySelector('[data-operation-mode="files"]').dataset.resultSuffix = '';

        updatePathOperationDialog(dialog);
        await wait(300);

        expect(global.fetch).not.toHaveBeenCalled();
    });
});

describe('buildMoveResultPath', () => {
    it('preserves an unambiguous Windows destination separator', () => {
        expect(buildMoveResultPath('D:\\Series\\Anime', '/media/Show/Season 01'))
            .toBe('D:\\Series\\Anime\\Season 01');
    });
});

describe('title-scope move selection cleanup', () => {
    it('drops the season folders and files beneath the promoted title path from the selection', () => {
        window.appState.selectedFolderPaths = new Set([
            '/media/Series/ANIME/Akane-banashi (2026)/Season 01',
            '/media/Series/ANIME/Another title',
        ]);
        window.appState.selectedRowIds = new Set([11, 12]);
        window.appState.selectedFileIdToPath = new Map([
            [11, '/media/Series/ANIME/Akane-banashi (2026)/Season 01/episode.mkv'],
            [12, '/media/Series/ANIME/Another title/episode.mkv'],
        ]);

        dropFolderFromSelection('/media/Series/ANIME/Akane-banashi (2026)');

        expect([...window.appState.selectedFolderPaths]).toEqual(['/media/Series/ANIME/Another title']);
        expect([...window.appState.selectedRowIds]).toEqual([12]);
    });
});

