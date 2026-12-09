/**
 * Tests for folder-picker.js. CreateFolderPicker, getFolderPicker,
 * getFolderPickerFromElement, initFolderPickersAuto.
 *
 * Mirrors: web/assets/js/app/folder-picker.js
 */

import {afterEach, describe, expect, it, vi} from 'vitest';
import {
    createFolderPicker,
    getFolderPicker,
    getFolderPickerFromElement,
    initFolderPickersAuto,
    loadFolderPicker,
} from 'app/folder-picker';

/**
 * The header row folder-picker-rows.php starts a list with, whose box checks every row shown in
 * a picker of several folders.
 */
function headHtml(name = 'Folder') {
    return `
            <div class="folder-picker__head" data-fp-head>
                <button type="button" class="folder-picker__row-select" data-fp-select-all aria-pressed="false"><i class="fa-solid fa-check"></i></button>
                <span class="folder-picker__head-cells"><span class="folder-picker__head-name">${name}</span></span>
            </div>`;
}

/**
 * Builds the markup the PHP partials render for one level: a breadcrumb plus
 * a header row and a set of folder rows (mirrors folder-picker-rows.php's structure).
 */
function levelHtml(children, parentPath = '/media/Movies') {
    const rows = children
        .map(
            (c) => `
            <div class="folder-picker__row" data-fp-folder
                 data-path="${c.path}" data-name="${c.name}">
                <button type="button" class="folder-picker__row-select" data-fp-checkbox
                        aria-label="Add ${c.name} to selection"><i class="fa-solid fa-check"></i></button>
                <button type="button" class="folder-picker__row-open" data-fp-enter>
                    <i class="fa-solid fa-folder folder-picker__row-icon" aria-hidden="true"></i>
                    <span class="folder-picker__row-name">${c.name}</span>
                    <span class="folder-picker__row-enter" aria-hidden="true"><i class="fa-solid fa-chevron-right"></i></span>
                </button>
            </div>`
        )
        .join('');

    return `
        <div class="folder-picker__breadcrumb" data-fp-breadcrumb>
            <button type="button" data-fp-up data-path="/media"><i class="fa-solid fa-turn-up"></i></button>
            <span class="folder-picker__crumb is-current">Movies</span>
        </div>
        <div class="folder-picker__rows" data-fp-rows data-parent-path="${parentPath}">
            ${children.length > 0 ? headHtml() : ''}
            ${rows}
        </div>`;
}

function buildContainer({
                            multi = false,
                            target = '',
                            pickerId = '',
                            children = null,
                            scope = 'libraries',
                            selectCurrent = false
                        } = {}) {
    const container = document.createElement('div');
    container.setAttribute('data-folder-picker', '');
    container.dataset.multi = multi ? '1' : '0';
    container.dataset.name = '';
    container.dataset.target = target;
    container.dataset.pickerId = pickerId;
    container.dataset.scope = scope;
    container.dataset.selectCurrent = selectCurrent ? '1' : '0';

    const defaultChildren = [
        {name: 'Alpha', path: '/media/Movies/Alpha'},
        {name: 'Beta', path: '/media/Movies/Beta'},
    ];

    container.innerHTML = `
        <div class="folder-picker__level" data-fp-level>
            ${levelHtml(children || defaultChildren)}
        </div>
        <div class="folder-picker__footer" data-fp-footer>
            <span class="folder-picker__selection-summary">
                <span class="folder-picker__selected-count" data-fp-count></span>
                <button type="button" data-fp-clear hidden>Clear</button>
            </span>
            <button type="button" class="btn btn--sm btn--primary" data-fp-select-current hidden>Choose This Folder</button>
        </div>`;

    document.body.appendChild(container);
    return container;
}

describe('createFolderPicker()', () => {
    let container;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
        container = null;
        delete globalThis.fetch;
    });

    it('returns an API object with the documented methods', () => {
        container = buildContainer();
        const picker = createFolderPicker({container});

        expect(typeof picker.getSelected).toBe('function');
        expect(typeof picker.setSelected).toBe('function');
        expect(typeof picker.clear).toBe('function');
        expect(typeof picker.refresh).toBe('function');
        expect(typeof picker.navigateTo).toBe('function');
        expect(typeof picker.destroy).toBe('function');
        expect(typeof picker.subscribe).toBe('function');
        expect(typeof picker.getElement).toBe('function');
        expect(picker.getElement()).toBe(container);
    });

    it('registers by registryId and is findable via getFolderPicker/getFolderPickerFromElement', () => {
        container = buildContainer({pickerId: 'my-picker'});
        const picker = createFolderPicker({container});

        expect(getFolderPicker('my-picker')).toBe(picker);

        const row = container.querySelector('[data-fp-folder]');
        expect(getFolderPickerFromElement(row)).toBe(picker);
    });

    it('single-select: choosing the open folder writes it to the target input', () => {
        const target = document.createElement('input');
        target.id = 'dest-input';
        document.body.appendChild(target);

        container = buildContainer({multi: false, target: 'dest-input', selectCurrent: true});
        const picker = createFolderPicker({container});

        const button = container.querySelector('[data-fp-select-current]');
        button.click();

        expect(picker.getSelected()).toEqual(['/media/Movies']);
        expect(target.value).toBe('/media/Movies');
        expect(button.textContent).toBe('Choose This Folder');
        expect(container.querySelector('[data-fp-count]').textContent).toBe('');

        target.remove();
    });

    it('multi-select: clicking checkboxes toggles membership and updates the footer count', () => {
        container = buildContainer({multi: true});
        const picker = createFolderPicker({container});

        const alpha = container.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-checkbox]');
        const beta = container.querySelector('[data-fp-folder][data-path="/media/Movies/Beta"] [data-fp-checkbox]');
        const countEl = container.querySelector('[data-fp-count]');

        alpha.click();
        beta.click();
        expect(picker.getSelected().sort()).toEqual(['/media/Movies/Alpha', '/media/Movies/Beta']);
        expect(countEl.textContent).toBe('2 folders selected');

        // Toggling alpha off again leaves only beta selected.
        alpha.click();
        expect(picker.getSelected()).toEqual(['/media/Movies/Beta']);
        expect(countEl.textContent).toBe('1 folder selected');
    });

    it('checks every folder shown from the header row, then clears them, and has no button for it under the list', () => {
        container = buildContainer({multi: true});
        const picker = createFolderPicker({container});
        const head = container.querySelector('[data-fp-head]');
        const box = head.querySelector('[data-fp-select-all]');

        expect(container.querySelector('[data-fp-footer] [data-fp-select-all]')).toBeNull();
        expect(head.parentElement.firstElementChild).toBe(head);
        expect(box.getAttribute('aria-pressed')).toBe('false');

        box.click();
        expect(picker.getSelected().sort()).toEqual(['/media/Movies/Alpha', '/media/Movies/Beta']);
        expect(head.classList.contains('is-selected')).toBe(true);
        expect(box.getAttribute('aria-pressed')).toBe('true');
        expect(box.getAttribute('aria-label')).toBe('Clear every folder in this list');

        box.click();
        expect(picker.getSelected()).toEqual([]);
        expect(head.classList.contains('is-selected')).toBe(false);
        expect(box.getAttribute('aria-label')).toBe('Select every folder in this list');
    });

    it('draws the header box partly checked while some rows shown are checked, and a click on it checks the rest', () => {
        container = buildContainer({multi: true});
        const picker = createFolderPicker({container});
        const head = container.querySelector('[data-fp-head]');
        const box = head.querySelector('[data-fp-select-all]');

        container.querySelector('[data-path="/media/Movies/Alpha"] [data-fp-checkbox]').click();
        expect(head.classList.contains('is-partial')).toBe(true);
        expect(head.classList.contains('is-selected')).toBe(false);
        expect(box.getAttribute('aria-pressed')).toBe('mixed');

        // A check outside the folder open now leaves the box as the rows shown are.
        picker.setSelected(['/media/Shows/Gamma']);
        expect(head.classList.contains('is-partial')).toBe(false);
        expect(box.getAttribute('aria-pressed')).toBe('false');

        picker.setSelected(['/media/Movies/Alpha']);
        box.click();
        expect(picker.getSelected().sort()).toEqual(['/media/Movies/Alpha', '/media/Movies/Beta']);
        expect(head.classList.contains('is-partial')).toBe(false);
        expect(head.classList.contains('is-selected')).toBe(true);
    });

    it('shows Clear beside the selected count and clears selections without leaving the level', () => {
        container = buildContainer({multi: true});
        const picker = createFolderPicker({container});
        const clear = container.querySelector('[data-fp-clear]');
        const alpha = container.querySelector('[data-path="/media/Movies/Alpha"] [data-fp-checkbox]');

        expect(clear.hidden).toBe(true);
        alpha.click();
        expect(clear.hidden).toBe(false);

        clear.click();

        expect(picker.getSelected()).toEqual([]);
        expect(clear.hidden).toBe(true);
        expect(container.querySelector('[data-fp-rows]').dataset.parentPath).toBe('/media/Movies');
    });

    it('selects the folder currently being viewed when that option is enabled', () => {
        const target = document.createElement('input');
        target.id = 'current-target';
        document.body.appendChild(target);
        container = buildContainer({target: 'current-target', selectCurrent: true});

        const picker = createFolderPicker({container});
        const button = container.querySelector('[data-fp-select-current]');
        expect(button.hidden).toBe(false);

        button.click();

        expect(picker.getSelected()).toEqual(['/media/Movies']);
        expect(target.value).toBe('/media/Movies');
        target.remove();
    });

    it('multi-select hides the current-folder action when checkbox rows are available', () => {
        container = buildContainer({multi: true, selectCurrent: true});
        const picker = createFolderPicker({container});
        const button = container.querySelector('[data-fp-select-current]');

        expect(button.hidden).toBe(true);
        button.click();
        expect(picker.getSelected()).toEqual([]);
    });

    it('keeps the roots list available when navigating in multi-select mode', async () => {
        container = buildContainer({multi: true});
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            text: () => Promise.resolve(levelHtml([{name: 'Movies', path: '/media/Movies'}], '')),
        }));

        const picker = createFolderPicker({container});
        picker.navigateTo('');

        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(1));
        expect(globalThis.fetch.mock.calls[0][0]).toContain('multi=1');
        await vi.waitFor(() => expect(container.querySelector('[data-fp-folder][data-path="/media/Movies"]')).not.toBeNull());
        container.querySelector('[data-fp-folder][data-path="/media/Movies"] [data-fp-checkbox]').click();
        expect(picker.getSelected()).toEqual(['/media/Movies']);
    });

    it('clicking the row body drills in via fetch and swaps the level HTML', async () => {
        container = buildContainer();
        const nextLevelHtml = levelHtml(
            [{name: 'Nested', path: '/media/Movies/Alpha/Nested'}],
            '/media/Movies/Alpha'
        );
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            status: 200,
            text: () => Promise.resolve(nextLevelHtml)
        }));

        createFolderPicker({container});

        const rowBody = container.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-enter]');
        rowBody.click();

        // Allow the async loadLevel() to resolve.
        await new Promise((resolve) => setTimeout(resolve, 0));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        const calledUrl = globalThis.fetch.mock.calls[0][0];
        expect(calledUrl).toContain('/partials/folder-picker/children');
        expect(calledUrl).toContain(encodeURIComponent('/media/Movies/Alpha'));

        const rows = container.querySelector('[data-fp-rows]');
        expect(rows.dataset.parentPath).toBe('/media/Movies/Alpha');
        expect(container.querySelector('[data-path="/media/Movies/Alpha/Nested"]')).not.toBeNull();
    });

    it('uses Up to load the parent level', async () => {
        container = buildContainer();
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            status: 200,
            text: () => Promise.resolve(levelHtml([], '/media')),
        }));
        createFolderPicker({container});

        container.querySelector('[data-fp-up]').click();
        await new Promise((resolve) => setTimeout(resolve, 0));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        expect(globalThis.fetch.mock.calls[0][0]).toContain(encodeURIComponent('/media'));
        expect(container.querySelector('[data-fp-rows]').dataset.parentPath).toBe('/media');
    });

    it('carries the server-owned scope through each navigation request', async () => {
        container = buildContainer({scope: 'server'});
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: true,
            status: 200,
            text: () => Promise.resolve(levelHtml([], '/srv')),
        }));

        const picker = createFolderPicker({container});
        picker.navigateTo('/srv');
        await new Promise((resolve) => setTimeout(resolve, 0));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(globalThis.fetch.mock.calls[0][0]).toContain('scope=server');
    });

    it('getSelected/setSelected/clear round-trip', () => {
        container = buildContainer({multi: true});
        const picker = createFolderPicker({container});

        picker.setSelected(['/media/Movies/Alpha', '/media/Movies/Beta']);
        expect(picker.getSelected().sort()).toEqual(['/media/Movies/Alpha', '/media/Movies/Beta']);

        picker.clear();
        expect(picker.getSelected()).toEqual([]);
    });

    it('subscribe() notifies listeners on selection change and returns an unsubscribe function', () => {
        container = buildContainer({multi: true});
        const picker = createFolderPicker({container});

        const calls = [];
        const unsubscribe = picker.subscribe((paths) => calls.push(paths));

        const checkbox = container.querySelector('[data-fp-folder][data-path="/media/Movies/Alpha"] [data-fp-checkbox]');
        checkbox.click();
        expect(calls).toEqual([['/media/Movies/Alpha']]);

        unsubscribe();
        const other = container.querySelector('[data-fp-folder][data-path="/media/Movies/Beta"] [data-fp-checkbox]');
        other.click();
        expect(calls.length).toBe(1);
    });

    it('destroy() removes the instance from the registry', () => {
        container = buildContainer({pickerId: 'destroy-me'});
        const picker = createFolderPicker({container});

        expect(getFolderPicker('destroy-me')).toBe(picker);
        picker.destroy();
        expect(getFolderPicker('destroy-me')).toBeNull();
    });
});

describe('a checked folder covers the folders inside it', () => {
    let container;

    afterEach(() => {
        container?.remove();
        container = null;
    });

    const row = (path) => container.querySelector(`[data-fp-folder][data-path="${path}"]`);
    const box = (path) => row(path).querySelector('[data-fp-checkbox]');

    it('draws a folder partly checked when a folder deeper inside it is checked', () => {
        container = buildContainer({multi: true});
        const picker = createFolderPicker({container});

        picker.setSelected(['/media/Movies/Alpha/Extras/Deleted Scenes']);

        expect(row('/media/Movies/Alpha').classList.contains('is-partial')).toBe(true);
        expect(row('/media/Movies/Alpha').classList.contains('is-selected')).toBe(false);
        expect(box('/media/Movies/Alpha').getAttribute('aria-pressed')).toBe('mixed');
        expect(row('/media/Movies/Beta').classList.contains('is-partial')).toBe(false);
        const head = container.querySelector('[data-fp-head]');
        expect(head.classList.contains('is-partial')).toBe(true);
    });

    it('clears the checks inside a folder when the folder is checked, so the line under the list counts it once', () => {
        container = buildContainer({multi: true});
        const picker = createFolderPicker({container});

        picker.setSelected(['/media/Movies/Alpha/Extras', '/media/Movies/Alpha/Season 01']);
        expect(container.querySelector('[data-fp-count]').textContent).toBe('2 folders selected');

        box('/media/Movies/Alpha').click();

        expect(picker.getSelected()).toEqual(['/media/Movies/Alpha']);
        expect(container.querySelector('[data-fp-count]').textContent).toBe('1 folder selected');
        expect(row('/media/Movies/Alpha').classList.contains('is-partial')).toBe(false);
        expect(row('/media/Movies/Alpha').classList.contains('is-selected')).toBe(true);
    });

    it('hands on each chosen folder once, whatever it was given', () => {
        container = buildContainer({multi: true});
        const picker = createFolderPicker({container});
        const handed = [];
        picker.subscribe((paths) => handed.push(paths));

        picker.setSelected(['/media/Movies/Alpha/Extras', '/media/Movies', '/media/Movies/Beta', '/media/Movies Two']);

        expect(picker.getSelected().sort()).toEqual(['/media/Movies', '/media/Movies Two']);
        expect(handed.at(-1).sort()).toEqual(['/media/Movies', '/media/Movies Two']);
    });

    it('shows the folders inside a checked folder as checked, with boxes that cannot uncheck them alone', () => {
        container = buildContainer({multi: true});
        const picker = createFolderPicker({container});

        picker.setSelected(['/media/Movies']);

        for (const path of ['/media/Movies/Alpha', '/media/Movies/Beta']) {
            expect(row(path).classList.contains('is-selected')).toBe(true);
            expect(box(path).disabled).toBe(true);
            expect(box(path).getAttribute('aria-pressed')).toBe('true');
        }
        expect(container.querySelector('[data-fp-head] [data-fp-select-all]').disabled).toBe(true);
        expect(container.querySelector('[data-fp-head]').classList.contains('is-selected')).toBe(true);

        box('/media/Movies/Alpha').click();
        expect(picker.getSelected()).toEqual(['/media/Movies']);
    });
});

describe('initFolderPickersAuto()', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('wires up every un-initialized [data-folder-picker] panel exactly once', () => {
        const a = buildContainer({pickerId: 'auto-a'});
        const b = buildContainer({pickerId: 'auto-b'});

        initFolderPickersAuto();

        expect(a.classList.contains('fp-initialized')).toBe(true);
        expect(b.classList.contains('fp-initialized')).toBe(true);
        expect(getFolderPicker('auto-a')).not.toBeNull();
        expect(getFolderPicker('auto-b')).not.toBeNull();

        // Calling again should not throw or double-wire already-initialized panels.
        expect(() => initFolderPickersAuto()).not.toThrow();
    });
});

// loadLevel hardening (regression)
describe('loadLevel error handling and racing', () => {
    let container;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
        container = null;
        delete globalThis.fetch;
    });

    const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

    it('renders the error state for a non-OK response instead of swapping in the error page HTML', async () => {
        container = buildContainer();
        globalThis.fetch = vi.fn(() => Promise.resolve({
            ok: false,
            status: 500,
            text: () => Promise.resolve('<html><body>Fatal error page</body></html>'),
        }));
        const picker = createFolderPicker({container});

        picker.navigateTo('/media/Movies/Alpha');
        await tick();
        await tick();

        expect(container.querySelector('.empty-state--error')).not.toBeNull();
        expect(container.textContent).not.toContain('Fatal error page');
    });

    // A level that did not load keeps the crumbs and the Up button of the level the person was
    // on above the error, so they go back up without closing the picker, and nothing on it can
    // be chosen as the current folder.
    it('keeps the crumbs above the error when a level does not load', async () => {
        container = buildContainer({selectCurrent: true});
        globalThis.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        const picker = createFolderPicker({container});

        picker.navigateTo('/media/Movies/Alpha');
        await tick();
        await tick();

        const level = container.querySelector('[data-fp-level]');
        expect(level.querySelector('[data-fp-breadcrumb] [data-fp-up]')).not.toBeNull();
        expect(level.querySelector('[data-fp-rows] .empty-state--error')?.textContent).toContain('Failed to load folder contents.');
        expect(level.querySelector('[data-fp-folder]')).toBeNull();
        expect(level.querySelector('[data-fp-rows]').dataset.parentPath).toBe('');
        expect(container.querySelector('[data-fp-select-current]').disabled).toBe(true);
    });

    it('a stale slow response cannot clobber a newer navigation', async () => {
        container = buildContainer();

        // First navigation resolves LAST (slow), second resolves first.
        let resolveFirst;
        const firstBody = levelHtml([{name: 'Old', path: '/media/Movies/Old'}], '/media/Movies/Old');
        const secondBody = levelHtml([{name: 'New', path: '/media/Movies/New'}], '/media/Movies/New');
        let call = 0;
        globalThis.fetch = vi.fn(() => {
            call += 1;
            if (call === 1) {
                return new Promise((resolve) => {
                    resolveFirst = () => resolve({ok: true, status: 200, text: () => Promise.resolve(firstBody)});
                });
            }
            return Promise.resolve({ok: true, status: 200, text: () => Promise.resolve(secondBody)});
        });

        const picker = createFolderPicker({container});
        picker.navigateTo('/media/Movies/Old');   // slow
        picker.navigateTo('/media/Movies/New');   // fast. This is what the user last clicked
        await tick();
        await tick();
        expect(container.querySelector('[data-path="/media/Movies/New"]')).not.toBeNull();

        resolveFirst();                            // stale response finally lands
        await tick();
        await tick();

        // The newer level must still be on screen, and the parent path must be the newer one.
        expect(container.querySelector('[data-path="/media/Movies/New"]')).not.toBeNull();
        expect(container.querySelector('[data-path="/media/Movies/Old"]')).toBeNull();
        expect(container.querySelector('[data-fp-rows]').dataset.parentPath).toBe('/media/Movies/New');
    });
});

describe('loadFolderPicker() sizes', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('asks the partial for the fill and flush sizes only when the caller does', async () => {
        const urls = [];
        vi.stubGlobal('fetch', vi.fn(async (url) => {
            urls.push(String(url));
            return {ok: true, text: async () => buildContainer().outerHTML};
        }));
        const host = document.createElement('div');
        document.body.appendChild(host);

        await loadFolderPicker({container: host, fill: true, flush: true});
        await loadFolderPicker({container: host});

        expect(urls[0]).toContain('fill=1');
        expect(urls[0]).toContain('flush=1');
        expect(urls[1]).not.toContain('fill=');
        expect(urls[1]).not.toContain('flush=');
    });
});

describe('the Libraries level of Run Task', () => {
    const LIBRARIES = [
        {id: 7, name: 'Films', paths: ['/a/Movies', '/b/Movies']},
        {id: 8, name: 'Series', paths: ['/c/Shows']},
        {id: 9, name: 'Music', paths: ['/d/Music']},
    ];

    /** The markup of the Libraries level, as folder-picker-rows.php renders it. */
    function librariesLevelHtml(libraries = LIBRARIES) {
        const rows = libraries.map((library) => `
            <div class="folder-picker__row" data-fp-library="${library.id}" data-name="${library.name}"
                 data-paths='${JSON.stringify(library.paths)}'>
                <button type="button" class="folder-picker__row-select" data-fp-checkbox><i class="fa-solid fa-check"></i></button>
                <button type="button" class="folder-picker__row-open" data-fp-enter><span>${library.name}</span></button>
            </div>`).join('');
        return `
            <div class="folder-picker__breadcrumb" data-fp-breadcrumb>
                <button type="button" data-fp-up data-path="" data-level="" data-library="0" disabled></button>
                <span class="folder-picker__crumb is-current">Libraries</span>
            </div>
            <div class="folder-picker__rows" data-fp-rows data-parent-path="" data-level="libraries" data-library="0">${headHtml('Library')}${rows}</div>`;
    }

    /** One library's paths, opened from its arrow, with a crumb back to Libraries. */
    function libraryPathsHtml(library) {
        const rows = library.paths.map((path) => `
            <div class="folder-picker__row" data-fp-folder data-path="${path}" data-name="Movies">
                <button type="button" class="folder-picker__row-select" data-fp-checkbox></button>
                <button type="button" class="folder-picker__row-open" data-fp-enter></button>
            </div>`).join('');
        return `
            <div class="folder-picker__breadcrumb" data-fp-breadcrumb>
                <button type="button" data-fp-up data-path="" data-level="libraries" data-library="0"></button>
                <button type="button" class="folder-picker__crumb" data-fp-crumb data-path="" data-level="libraries" data-library="0">Libraries</button>
                <span class="folder-picker__crumb is-current">${library.name}</span>
            </div>
            <div class="folder-picker__rows" data-fp-rows data-parent-path="" data-level="library" data-library="${library.id}">${rows}</div>`;
    }

    let container;
    const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

    function libraryPicker(levelMarkup = librariesLevelHtml(), libraries = LIBRARIES) {
        container = buildContainer({multi: true});
        container.dataset.libraryLevel = '1';
        container.dataset.libraries = JSON.stringify(libraries);
        container.querySelector('[data-fp-level]').innerHTML = levelMarkup;
        return createFolderPicker({container});
    }

    const libraryRow = (id) => container.querySelector(`[data-fp-library="${id}"]`);
    /** The line under the list as a person reads it, without the marks that isolate each name. */
    const countText = () => container.querySelector('[data-fp-count]').textContent.replace(/[\u2068\u2069]/g, '');

    afterEach(() => {
        container?.remove();
        container = null;
        delete globalThis.fetch;
    });

    it('checks every path of a library, and unchecks them all again', () => {
        const picker = libraryPicker();

        libraryRow(7).querySelector('[data-fp-checkbox]').click();
        expect(picker.getSelected().sort()).toEqual(['/a/Movies', '/b/Movies']);
        expect(libraryRow(7).classList.contains('is-selected')).toBe(true);
        expect(libraryRow(7).querySelector('[data-fp-checkbox]').getAttribute('aria-pressed')).toBe('true');

        libraryRow(7).querySelector('[data-fp-checkbox]').click();
        expect(picker.getSelected()).toEqual([]);
        expect(libraryRow(7).classList.contains('is-selected')).toBe(false);
    });

    it('shows a library whose paths are partly checked, and a check on it checks the rest', () => {
        const picker = libraryPicker();

        picker.setSelected(['/a/Movies']);
        expect(libraryRow(7).classList.contains('is-partial')).toBe(true);
        expect(libraryRow(7).classList.contains('is-selected')).toBe(false);
        expect(libraryRow(7).querySelector('[data-fp-checkbox]').getAttribute('aria-pressed')).toBe('mixed');

        // A folder inside one of its paths also leaves the library partly checked.
        picker.setSelected(['/c/Shows/Show One']);
        expect(libraryRow(8).classList.contains('is-partial')).toBe(true);

        picker.setSelected(['/a/Movies']);
        libraryRow(7).querySelector('[data-fp-checkbox]').click();
        expect(picker.getSelected().sort()).toEqual(['/a/Movies', '/b/Movies']);
        expect(libraryRow(7).classList.contains('is-partial')).toBe(false);
    });

    it('selects every library from the header row on the Libraries level', () => {
        const picker = libraryPicker();
        const box = container.querySelector('[data-fp-head] [data-fp-select-all]');

        box.click();
        expect(picker.getSelected().sort()).toEqual(['/a/Movies', '/b/Movies', '/c/Shows', '/d/Music']);
        expect(box.getAttribute('aria-pressed')).toBe('true');
        expect(box.getAttribute('aria-label')).toBe('Clear every library in this list');
        box.click();
        expect(picker.getSelected()).toEqual([]);

        // A library partly checked leaves the header partly checked too.
        picker.setSelected(['/a/Movies']);
        expect(box.getAttribute('aria-pressed')).toBe('mixed');
    });

    it('opens a library from its arrow, and the check made there shows on the Libraries level', async () => {
        const picker = libraryPicker();
        globalThis.fetch = vi.fn(() => Promise.resolve({ok: true, text: () => Promise.resolve(libraryPathsHtml(LIBRARIES[0]))}));

        libraryRow(7).querySelector('[data-fp-enter]').click();
        await tick();
        await tick();

        const url = new URL(globalThis.fetch.mock.calls[0][0], 'http://x');
        expect(url.searchParams.get('level')).toBe('library');
        expect(url.searchParams.get('library')).toBe('7');
        expect(url.searchParams.get('library_level')).toBe('1');

        container.querySelector('[data-fp-folder][data-path="/b/Movies"] [data-fp-checkbox]').click();
        expect(picker.getSelected()).toEqual(['/b/Movies']);

        globalThis.fetch = vi.fn(() => Promise.resolve({ok: true, text: () => Promise.resolve(librariesLevelHtml())}));
        container.querySelector('[data-fp-crumb]').click();
        await tick();
        await tick();

        const back = new URL(globalThis.fetch.mock.calls[0][0], 'http://x');
        expect(back.searchParams.get('level')).toBe('libraries');
        expect(libraryRow(7).classList.contains('is-partial')).toBe(true);
    });

    /**
     * The switch beside the breadcrumb leads from Libraries to the list of every library's
     * paths and keeps every check, so the first row of each list is its header row.
     */
    it('leads to Library Paths from the switch beside the breadcrumb and keeps every check', async () => {
        const switchHtml = `
            <div class="segmented-control folder-picker__view-switch" role="group">
                <button type="button" class="segmented-control__item is-active" data-fp-crumb data-path="" data-level="libraries" data-library="0" aria-pressed="true">Libraries</button>
                <button type="button" class="segmented-control__item" data-fp-crumb data-path="" data-level="" data-library="0" aria-pressed="false">Library Paths</button>
            </div>`;
        const picker = libraryPicker(librariesLevelHtml().replace('</div>\n            <div class="folder-picker__rows"', switchHtml + '</div>\n            <div class="folder-picker__rows"'));
        expect(container.querySelector('[data-fp-rows]').firstElementChild.matches('[data-fp-head]')).toBe(true);
        picker.setSelected(['/a/Movies']);

        globalThis.fetch = vi.fn(() => Promise.resolve({ok: true, text: () => Promise.resolve(levelHtml([{name: 'Movies', path: '/a/Movies'}], ''))}));
        container.querySelector('.folder-picker__view-switch [data-level=""]').click();
        await tick();
        await tick();

        const url = new URL(globalThis.fetch.mock.calls[0][0], 'http://x');
        expect([url.searchParams.get('path'), url.searchParams.get('level'), url.searchParams.get('library')]).toEqual(['', '', '']);
        expect(picker.getSelected()).toEqual(['/a/Movies']);
        expect(container.querySelector('[data-fp-head] [data-fp-select-all]').getAttribute('aria-pressed')).toBe('true');
    });

    it('opens a folder of a library with that library, so its crumbs lead back through it', async () => {
        libraryPicker(libraryPathsHtml(LIBRARIES[0]));
        globalThis.fetch = vi.fn(() => Promise.resolve({ok: true, text: () => Promise.resolve(levelHtml([], '/a/Movies'))}));

        container.querySelector('[data-fp-folder][data-path="/a/Movies"] [data-fp-enter]').click();
        await tick();

        const url = new URL(globalThis.fetch.mock.calls[0][0], 'http://x');
        expect(url.searchParams.get('path')).toBe('/a/Movies');
        expect(url.searchParams.get('library')).toBe('7');
        expect(url.searchParams.get('level')).toBe('');
    });

    it('says which libraries are checked in the line under the list', () => {
        const picker = libraryPicker();

        picker.setSelected(['/a/Movies', '/b/Movies']);
        expect(countText()).toBe('The Films library is selected.');

        picker.setSelected(['/a/Movies', '/b/Movies', '/c/Shows']);
        expect(countText()).toBe('The Films and Series libraries are selected.');

        picker.setSelected(['/a/Movies', '/b/Movies', '/c/Shows/Show One']);
        expect(countText()).toBe('The Films library and 1 other folder are selected.');

        picker.setSelected(['/a/Movies', '/c/Shows/Show One']);
        expect(countText()).toBe('2 folders are selected.');

        picker.setSelected(['/a/Movies']);
        expect(countText()).toBe('1 folder is selected.');

        picker.setSelected(['/a/Movies', '/b/Movies', '/c/Shows', '/d/Music']);
        expect(countText()).toBe('All 3 libraries are selected.');

        picker.setSelected([]);
        expect(countText()).toBe('');
    });

    it('draws a library path partly checked when a folder inside it is checked', () => {
        libraryPicker(libraryPathsHtml({id: 8, name: 'Series', paths: ['/c/Shows', '/c/Shows Two']}));
        const row = container.querySelector('[data-fp-folder][data-path="/c/Shows"]');
        const other = container.querySelector('[data-fp-folder][data-path="/c/Shows Two"]');

        getFolderPickerFromElement(row).setSelected(['/c/Shows/Show One']);

        expect(row.classList.contains('is-partial')).toBe(true);
        expect(row.classList.contains('is-selected')).toBe(false);
        expect(row.querySelector('[data-fp-checkbox]').getAttribute('aria-pressed')).toBe('mixed');
        expect(other.classList.contains('is-partial')).toBe(false);
    });

    it('counts a checked library once when folders inside it were checked first', () => {
        const picker = libraryPicker();

        picker.setSelected(['/c/Shows/Show One', '/c/Shows/Show Two']);
        libraryRow(8).querySelector('[data-fp-checkbox]').click();
        expect(picker.getSelected()).toEqual(['/c/Shows']);
        expect(countText()).toBe('The Series library is selected.');

        picker.setSelected(['/c/Shows/Show One', '/a/Movies/Film']);
        container.querySelector('[data-fp-head] [data-fp-select-all]').click();
        expect(picker.getSelected().sort()).toEqual(['/a/Movies', '/b/Movies', '/c/Shows', '/d/Music']);
        expect(countText()).toBe('All 3 libraries are selected.');
    });

    it('keeps the text direction of each library name to itself', () => {
        const named = [{id: 7, name: '\u202EFilms', paths: ['/a/Movies']}, {id: 8, name: 'Series', paths: ['/c/Shows']}, {id: 9, name: 'Music', paths: ['/d/Music']}];
        const picker = libraryPicker(librariesLevelHtml(named), named);

        picker.setSelected(['/a/Movies', '/c/Shows']);

        // A right-to-left name that is not isolated turns every word after it around.
        expect(container.querySelector('[data-fp-count]').textContent)
            .toBe('The \u2068\u202EFilms\u2069 and \u2068Series\u2069 libraries are selected.');
    });

    it('names four or more checked libraries by their count', () => {
        const many = [...LIBRARIES, {id: 10, name: 'Kids', paths: ['/e/Kids']}, {id: 11, name: 'Other', paths: ['/f/Other']}];
        const picker = libraryPicker(librariesLevelHtml(many), many);

        picker.setSelected(['/a/Movies', '/b/Movies', '/c/Shows', '/d/Music', '/e/Kids', '/media/Movies/Alpha']);
        expect(countText()).toBe('4 libraries and 1 other folder are selected.');

        picker.setSelected(['/a/Movies', '/b/Movies', '/c/Shows', '/d/Music']);
        expect(countText()).toBe('The Films, Series, and Music libraries are selected.');
    });

    it('asks the server for the Libraries level only when the caller does', async () => {
        const urls = [];
        vi.stubGlobal('fetch', vi.fn(async (url) => {
            urls.push(String(url));
            return {ok: true, text: async () => buildContainer().outerHTML};
        }));
        const host = document.createElement('div');
        document.body.appendChild(host);

        await loadFolderPicker({container: host, multiSelect: true, libraryLevel: true});
        await loadFolderPicker({container: host, multiSelect: true});

        expect(urls[0]).toContain('library_level=1');
        expect(urls[1]).not.toContain('library_level');
        vi.unstubAllGlobals();
        host.remove();
        document.body.innerHTML = '';
    });
});
