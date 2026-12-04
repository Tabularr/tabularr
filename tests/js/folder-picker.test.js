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
 * Builds the markup the PHP partials render for one level: a breadcrumb plus
 * a set of folder rows (mirrors folder-picker-rows.php's structure).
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
            <button type="button" class="btn btn--sm btn--ghost" data-fp-select-all hidden>Select All</button>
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

    it('selects every visible folder, then deselects them, from the footer button', () => {
        container = buildContainer({multi: true});
        const picker = createFolderPicker({container});
        const button = container.querySelector('[data-fp-select-all]');

        expect(button.hidden).toBe(false);
        expect(button.textContent).toBe('Select All');

        button.click();
        expect(picker.getSelected().sort()).toEqual(['/media/Movies/Alpha', '/media/Movies/Beta']);
        expect(button.textContent).toBe('Deselect All');

        button.click();
        expect(picker.getSelected()).toEqual([]);
        expect(button.textContent).toBe('Select All');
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

    it('hides the select-all button in single-select mode', () => {
        container = buildContainer({multi: false});
        createFolderPicker({container});
        expect(container.querySelector('[data-fp-select-all]').hidden).toBe(true);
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
