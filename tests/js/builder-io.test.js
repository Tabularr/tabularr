/**
 * Tests for builder-io.js. File download / file load for the preset builders'
 * export and import views.
 *
 * Mirrors: web/assets/js/app/builder-io.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

const clipboard = vi.hoisted(() => ({copyText: vi.fn()}));
vi.mock('app/clipboard', () => clipboard);
const toasts = vi.hoisted(() => ({toast: {error: vi.fn()}}));
vi.mock('app/toast', () => toasts);

import {
    builderExportFilename,
    chooseBuilderImportFile,
    copyBuilderExport,
    downloadBuilderExport,
    loadBuilderExport,
    resetBuilderImportFile,
} from 'app/builder-io';

/** Builds the markup every builder's export and import views share, for one builder. */
function mountBuilder(builder) {
    document.body.innerHTML = `
        <input type="text" id="${builder}-builder-name" value="">
        <textarea id="${builder}-builder-export-textarea"></textarea>
        <button type="button" id="${builder}-builder-export-copy"></button>
        <button type="button" id="${builder}-builder-export-download"></button>
        <input type="file" id="${builder}-builder-import-file" data-most-bytes="2097152" hidden>
        <span id="${builder}-builder-import-file-name"></span>
        <textarea id="${builder}-builder-import-textarea"></textarea>
        <div id="${builder}-builder-import-status"></div>
    `;
}

describe('builderExportFilename()', () => {
    beforeEach(() => {
        mountBuilder('style');
    });

    it('names the file after the preset type and name carried in the payload', () => {
        const json = JSON.stringify({preset_type: 'style', name: 'Language Flags', config: {}});
        expect(builderExportFilename('style', json)).toBe('style-preset-language-flags.json');
    });

    it('trusts the payload preset_type over the builder it was opened from', () => {
        const json = JSON.stringify({preset_type: 'column', name: 'Wide'});
        expect(builderExportFilename('style', json)).toBe('column-preset-wide.json');
    });

    it('slugs punctuation, spacing and case into single hyphens', () => {
        const json = JSON.stringify({preset_type: 'filter', name: '  4K / HEVC — “Best” Picks!  '});
        expect(builderExportFilename('filter', json)).toBe('filter-preset-4k-hevc-best-picks.json');
    });

    it('strips accents rather than eating the letters that carry them', () => {
        const json = JSON.stringify({preset_type: 'filter', name: 'Épisodes Français'});
        expect(builderExportFilename('filter', json)).toBe('filter-preset-episodes-francais.json');
    });

    it('falls back to the builder name field when the payload has no name', () => {
        document.getElementById('style-builder-name').value = 'My Styles';
        expect(builderExportFilename('style', JSON.stringify({preset_type: 'style'})))
            .toBe('style-preset-my-styles.json');
    });

    it('falls back to the builder name field when the text is not JSON at all', () => {
        document.getElementById('style-builder-name').value = 'Draft';
        expect(builderExportFilename('style', 'Loading…')).toBe('style-preset-draft.json');
    });

    it('drops the name segment entirely when nothing names the preset', () => {
        expect(builderExportFilename('column', JSON.stringify({preset_type: 'column', name: '   '})))
            .toBe('column-preset.json');
    });

    it('never ends the slug on a trailing hyphen after truncation', () => {
        const name = 'a'.repeat(59) + ' tail';
        const json = JSON.stringify({preset_type: 'style', name});
        const filename = builderExportFilename('style', json);
        expect(filename.endsWith('-.json')).toBe(false);
        expect(filename.startsWith('style-preset-aaa')).toBe(true);
    });
});

describe.each(['column', 'filter', 'style'])('loadBuilderExport() of the %s builder', (builder) => {
    const part = (name) => document.getElementById(`${builder}-builder-export-${name}`);
    /** A request the test answers. */
    function request() {
        let answer;
        const promise = new Promise((resolve, reject) => {
            answer = {resolve, reject};
        });
        return {...answer, run: () => promise};
    }

    beforeEach(() => {
        clipboard.copyText.mockReset();
        toasts.toast.error.mockReset();
        vi.stubGlobal('URL', {createObjectURL: vi.fn(() => 'blob:x'), revokeObjectURL: vi.fn()});
        mountBuilder(builder);
    });

    afterEach(() => vi.unstubAllGlobals());

    it('keeps Copy and Download off until the file is there', async () => {
        const answer = request();
        const loaded = loadBuilderExport(builder, answer.run);

        expect([part('copy').disabled, part('download').disabled]).toEqual([true, true]);
        // A shortcut or a script reaches the action without the button.
        await copyBuilderExport(builder);
        downloadBuilderExport(builder);
        expect(clipboard.copyText).not.toHaveBeenCalled();
        expect(URL.createObjectURL).not.toHaveBeenCalled();

        answer.resolve({ok: true, data: {name: 'Movies'}});
        await loaded;
        expect([part('copy').disabled, part('download').disabled]).toEqual([false, false]);
        await copyBuilderExport(builder);
        expect(JSON.parse(clipboard.copyText.mock.calls[0][0])).toEqual({name: 'Movies'});
    });

    it.each([['refused', (answer) => answer.resolve({ok: false, error: 'No.'}), 'No.'], ['lost', (answer) => answer.reject(new Error('gone')), 'Failed to export preset.']])('keeps them off when the request is %s', async (_, end, message) => {
        const answer = request();
        const loaded = loadBuilderExport(builder, answer.run);
        end(answer);
        await loaded;

        expect(part('textarea').value).toBe('');
        expect([part('copy').disabled, part('download').disabled]).toEqual([true, true]);
        expect(toasts.toast.error).toHaveBeenCalledWith(message);
    });

    it('drops the answer of an export a later one replaced', async () => {
        const first = request();
        const second = request();
        const loads = [loadBuilderExport(builder, first.run), loadBuilderExport(builder, second.run)];
        first.resolve({ok: true, data: {name: 'First'}});
        await loads[0];
        expect(part('textarea').value).toBe('Loading…');
        expect(part('copy').disabled).toBe(true);

        second.resolve({ok: true, data: {name: 'Second'}});
        await loads[1];
        expect(JSON.parse(part('textarea').value)).toEqual({name: 'Second'});
    });

    it('stays off when Copied ends while another file loads', async () => {
        vi.useFakeTimers();
        clipboard.copyText.mockResolvedValue(true);
        part('textarea').value = '{}';
        await copyBuilderExport(builder);
        const answer = request();
        const loaded = loadBuilderExport(builder, answer.run);
        vi.advanceTimersByTime(2000);

        expect(part('copy').disabled).toBe(true);
        vi.useRealTimers();
        answer.resolve({ok: true, data: {}});
        await loaded;
    });
});

describe('copyBuilderExport()', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        clipboard.copyText.mockReset();
        mountBuilder('filter');
        document.getElementById('filter-builder-export-textarea').value = '{"preset_type":"filter"}';
        document.getElementById('filter-builder-export-copy').textContent = 'Copy to clipboard';
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('reads Copied once the JSON is on the clipboard, then reads as before', async () => {
        clipboard.copyText.mockResolvedValue(true);
        const button = document.getElementById('filter-builder-export-copy');

        await copyBuilderExport('filter');

        expect(clipboard.copyText).toHaveBeenCalledWith('{"preset_type":"filter"}');
        expect(button.textContent).toBe('Copied');
        expect(button.disabled).toBe(true);
        vi.advanceTimersByTime(2000);
        expect(button.textContent).toBe('Copy to clipboard');
        expect(button.disabled).toBe(false);
    });

    it('leaves the button alone when the copy fails', async () => {
        clipboard.copyText.mockResolvedValue(false);
        const button = document.getElementById('filter-builder-export-copy');

        await copyBuilderExport('filter');

        expect(button.textContent).toBe('Copy to clipboard');
        expect(button.disabled).toBe(false);
    });

    it('copies nothing before the export view has JSON', async () => {
        document.getElementById('filter-builder-export-textarea').value = '';

        await copyBuilderExport('filter');

        expect(clipboard.copyText).not.toHaveBeenCalled();
    });
});

describe('downloadBuilderExport()', () => {
    let clicked;
    let createObjectURL;
    let revokeObjectURL;

    beforeEach(() => {
        mountBuilder('column');
        clicked = [];
        createObjectURL = vi.fn(() => 'blob:fake');
        revokeObjectURL = vi.fn();
        // jsdom has neither; the download path is entirely built on them.
        URL.createObjectURL = createObjectURL;
        URL.revokeObjectURL = revokeObjectURL;
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () {
            clicked.push({href: this.href, download: this.download, attached: this.isConnected});
        });
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('downloads the textarea contents under a meaningful filename', () => {
        document.getElementById('column-builder-export-textarea').value =
            JSON.stringify({preset_type: 'column', name: 'Wide Layout'});

        downloadBuilderExport('column');

        expect(clicked).toHaveLength(1);
        expect(clicked[0].download).toBe('column-preset-wide-layout.json');
        expect(clicked[0].href).toBe('blob:fake');
    });

    it('has the link in the document when it is clicked, and removes it after', () => {
        document.getElementById('column-builder-export-textarea').value = '{"preset_type":"column"}';

        downloadBuilderExport('column');

        // Firefox ignores a programmatic click on a detached anchor.
        expect(clicked[0].attached).toBe(true);
        expect(document.querySelectorAll('a[download]')).toHaveLength(0);
    });

    it('does nothing when the export view has produced no JSON yet', () => {
        document.getElementById('column-builder-export-textarea').value = '   ';

        downloadBuilderExport('column');

        expect(clicked).toHaveLength(0);
        expect(createObjectURL).not.toHaveBeenCalled();
    });

    it('downloads a tracks preset from the tracks builder under its own type', () => {
        mountBuilder('track');
        document.getElementById('track-builder-export-textarea').value =
            JSON.stringify({version: 1, preset_type: 'tracks', name: 'Anime Dual Audio', config: {version: 2}});

        downloadBuilderExport('track');

        expect(clicked).toHaveLength(1);
        expect(clicked[0].download).toBe('tracks-preset-anime-dual-audio.json');
    });

    it('ignores a builder name that owns no export view', () => {
        expect(() => downloadBuilderExport('library')).not.toThrow();
        expect(clicked).toHaveLength(0);
    });
});

describe('chooseBuilderImportFile()', () => {
    beforeEach(() => {
        mountBuilder('filter');
    });

    it('opens the picker and binds its change handler exactly once', () => {
        const picker = document.getElementById('filter-builder-import-file');
        const click = vi.spyOn(picker, 'click').mockImplementation(() => {
        });
        const addListener = vi.spyOn(picker, 'addEventListener');

        chooseBuilderImportFile('filter');
        chooseBuilderImportFile('filter');

        expect(click).toHaveBeenCalledTimes(2);
        expect(addListener.mock.calls.filter((call) => call[0] === 'change')).toHaveLength(1);
    });

    it('loads the chosen file into the import textarea and names it', async () => {
        const picker = document.getElementById('filter-builder-import-file');
        vi.spyOn(picker, 'click').mockImplementation(() => {
        });
        chooseBuilderImportFile('filter');

        const text = '{"preset_type":"filter","name":"Anime"}';
        Object.defineProperty(picker, 'files', {
            configurable: true,
            value: [{name: 'filter-preset-anime.json', text: () => Promise.resolve(text)}],
        });
        picker.dispatchEvent(new Event('change'));
        await vi.waitFor(() => {
            expect(document.getElementById('filter-builder-import-textarea').value).toBe(text);
        });

        expect(document.getElementById('filter-builder-import-file-name').textContent)
            .toBe('Loaded filter-preset-anime.json.');
        // Cleared so re-picking the same file after an edit still fires `change`.
        expect(picker.value).toBe('');
    });

    it('says so when the file cannot be read, leaving the textarea alone', async () => {
        const picker = document.getElementById('filter-builder-import-file');
        vi.spyOn(picker, 'click').mockImplementation(() => {
        });
        chooseBuilderImportFile('filter');

        Object.defineProperty(picker, 'files', {
            configurable: true,
            value: [{name: 'broken.json', text: () => Promise.reject(new Error('nope'))}],
        });
        picker.dispatchEvent(new Event('change'));
        await vi.waitFor(() => {
            expect(document.getElementById('filter-builder-import-file-name').textContent)
                .toBe('Could not read broken.json.');
        });

        expect(document.getElementById('filter-builder-import-textarea').value).toBe('');
    });

    it.each(['column', 'filter', 'style', 'track'])('refuses a %s preset file past the limit by its name and size and never reads it', (builder) => {
        mountBuilder(builder);
        const picker = document.getElementById(builder + '-builder-import-file');
        vi.spyOn(picker, 'click').mockImplementation(() => {
        });
        chooseBuilderImportFile(builder);
        document.getElementById(builder + '-builder-import-textarea').value = 'kept';
        document.getElementById(builder + '-builder-import-file-name').textContent = 'Loaded old.json.';

        const text = vi.fn(() => Promise.resolve('{}'));
        Object.defineProperty(picker, 'files', {
            configurable: true,
            value: [{name: 'huge.json', size: 25.32 * 1024 * 1024, text}],
        });
        picker.dispatchEvent(new Event('change'));

        expect(text).not.toHaveBeenCalled();
        expect(document.getElementById(builder + '-builder-import-status').textContent)
            .toBe('huge.json is 25.32 MB, and a preset file takes at most 2.00 MB.');
        expect(document.getElementById(builder + '-builder-import-file-name').textContent).toBe('');
        expect(document.getElementById(builder + '-builder-import-textarea').value).toBe('kept');
        expect(picker.value).toBe('');
    });

    it('reads a file at the limit', async () => {
        const picker = document.getElementById('filter-builder-import-file');
        vi.spyOn(picker, 'click').mockImplementation(() => {
        });
        chooseBuilderImportFile('filter');
        Object.defineProperty(picker, 'files', {
            configurable: true,
            value: [{name: 'big.json', size: 2 * 1024 * 1024, text: () => Promise.resolve('{"a":1}')}],
        });
        picker.dispatchEvent(new Event('change'));

        await vi.waitFor(() => expect(document.getElementById('filter-builder-import-textarea').value).toBe('{"a":1}'));
        expect(document.getElementById('filter-builder-import-status').textContent).toBe('');
    });
});

describe('resetBuilderImportFile()', () => {
    it('clears the loaded-file note so it never describes a blank box', () => {
        mountBuilder('style');
        document.getElementById('style-builder-import-file-name').textContent = 'Loaded old.json.';

        resetBuilderImportFile('style');

        expect(document.getElementById('style-builder-import-file-name').textContent).toBe('');
    });

    it('is inert on a page with no builder markup', () => {
        document.body.innerHTML = '';
        expect(() => resetBuilderImportFile('style')).not.toThrow();
    });
});
