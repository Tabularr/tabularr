import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/icon-picker', () => ({initIconPicker: vi.fn(() => vi.fn())}));
vi.mock('app/toast', () => ({toast: {error: vi.fn()}}));

let lists;
let escapes;
let picker;
let notifications;
let listeners;
let sequence;

beforeEach(async () => {
    vi.resetModules();
    vi.clearAllMocks();
    sequence = 0;
    listeners = [];
    for (const target of [document, window]) {
        const addListener = target.addEventListener.bind(target);
        vi.spyOn(target, 'addEventListener').mockImplementation((type, fn, options) => {
            listeners.push([target, type, fn, options]);
            addListener(type, fn, options);
        });
    }
    document.body.innerHTML = '';
    window.htmx = {ajax: vi.fn()};
    lists = await import('app/path-lists');
    escapes = await import('app/escape-layers');
    picker = await import('app/icon-picker');
    notifications = await import('app/toast');
    lists.initPathLists();
});

afterEach(() => {
    escapes.resetEscapeLayersForTests();
    listeners.forEach(([target, type, fn, options]) => target.removeEventListener(type, fn, options));
    vi.restoreAllMocks();
    delete window.htmx;
});

function surface(mode = 'navigate', seeds = ['/media/Movies']) {
    const id = 'source-' + ++sequence;
    const root = document.createElement('section');
    root.innerHTML = `<input id="${id}"><button data-path-list-trigger="favorites" data-path-list-source="#${id}"><i></i></button><div data-favorites-panel></div><div data-recent-panel></div>`;
    root.querySelector('[data-path-list-trigger]').dataset.favoritePaths = JSON.stringify(seeds);
    document.body.append(root);
    const input = root.querySelector('input');
    const favorites = root.querySelector('[data-favorites-panel]');
    const recent = root.querySelector('[data-recent-panel]');
    const host = {
        mode, currentPath: () => input.value, choose: vi.fn(), onFormToggle: vi.fn(),
        showList: vi.fn(() => favorites),
    };
    lists.registerPathListHost(root, host);
    return {root, input, favorites, recent, host};
}

function swap(panel, html) {
    panel.innerHTML = html;
    panel.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true, detail: {target: panel}}));
}

it.each(['GET', 'POST'])('settles a canceled %s request without notifying', async method => {
    const {favorites} = surface('pick');
    let reject;
    window.htmx.ajax.mockReturnValue(new Promise((_resolve, fail) => { reject = fail; }));
    if (method === 'GET') {
        lists.loadPathList(favorites, 'favorites');
    } else {
        swap(favorites, listHtml());
        action(favorites, 'delete', 'data-id="entry"');
    }
    lists.releasePathListPanel(favorites);
    reject();
    await Promise.resolve();
    await Promise.resolve();
    expect(notifications.toast.error).not.toHaveBeenCalled();
});

it('reports a failed request while preserving the panel contents', async () => {
    const {favorites} = surface('pick');
    swap(favorites, listHtml());
    window.htmx.ajax.mockRejectedValue(new Error('offline'));
    lists.loadPathList(favorites, 'favorites');
    await vi.waitFor(() => expect(notifications.toast.error).toHaveBeenCalledWith('The path list request failed. Try again.'));
    expect(favorites.querySelector('[data-path-list]')).not.toBeNull();
});

function listHtml(list = 'favorites', paths = ['/media/Movies'], mode = 'navigate') {
    const tag = mode === 'navigate' ? 'a' : 'button';
    return `<div data-jump-list data-path-list="${list}" data-path-list-favorites='${JSON.stringify(paths)}'>`
        + paths.map(path => `<div data-jump-list-search-text="${path}" data-path="${path}"><${tag} data-jump-list-link data-path-list-choose ${tag === 'a' ? 'href="#"' : 'type="button"'}><span>${path}</span></${tag}></div>`).join('') + '</div>';
}

function formHtml(path = '/media/New', id = '') {
    return `<div data-path-list="favorites" data-path-list-favorites='["/media/Movies"]'><div data-path-list-form>`
        + [['path', path], ['label', 'Label'], ['group', 'Group'], ['icon', 'fa-folder'], ['edit-id', id]]
            .map(([field, value]) => `<input data-path-list-field="${field}" value="${value}">`).join('')
        + '<div data-path-list-icon-grid></div><button data-path-list-icon-more></button>'
        + '<button data-path-list-action="save">Save</button><button data-path-list-action="cancel">Cancel</button></div></div>';
}

function action(panel, name, attributes = '') {
    panel.querySelector('[data-path-list]').insertAdjacentHTML('beforeend', `<button data-path-list-action="${name}" ${attributes}><span>Action</span></button>`);
    panel.querySelector(`[data-path-list-action="${name}"] span`).click();
}

function lastRequest() {
    return window.htmx.ajax.mock.calls.at(-1);
}

describe.each(['navigate', 'pick'])('%s host', mode => {
    it('loads in the closest host mode through nested markup', () => {
        const outer = surface('navigate');
        const inner = surface(mode);
        outer.root.append(inner.root);
        lists.loadPathList(inner.favorites, 'favorites', {form: 'edit', id: 'a & b'});
        expect(lastRequest()).toEqual(['GET', `/partials/path-lists/favorites?mode=${mode}&form=edit&id=a+%26+b`, {source: inner.favorites, target: inner.favorites, swap: 'innerHTML'}]);
    });

    it.each(['favorites', 'recent'])('chooses a %s row through its host', list => {
        const {favorites, host} = surface(mode);
        swap(favorites, listHtml(list, ['/media/Movies'], mode));
        favorites.querySelector('[data-path-list-choose] span').click();
        expect(host.choose).toHaveBeenCalledWith('/media/Movies', list);
    });

    it('loads Add and Edit in the action panel', () => {
        const {input, favorites} = surface(mode);
        input.value = '/media/TV';
        swap(favorites, listHtml());
        action(favorites, 'add');
        expect(lastRequest()[1]).toBe(`/partials/path-lists/favorites?mode=${mode}&form=add&path=%2Fmedia%2FTV`);
        action(favorites, 'edit', 'data-id="entry"');
        expect(lastRequest()[1]).toBe(`/partials/path-lists/favorites?mode=${mode}&form=edit&id=entry`);
    });

    it('posts Delete and Clear with CSRF and the host mode', () => {
        const {favorites, recent} = surface(mode);
        const stateToken = window.appState.csrfToken;
        const bootstrapToken = window.mediaUiBootstrap.csrfToken;
        window.appState.csrfToken = '';
        window.mediaUiBootstrap.csrfToken = '';
        document.head.insertAdjacentHTML('beforeend', '<meta name="csrf-token" content="list-token">');
        try {
            swap(favorites, listHtml());
            action(favorites, 'delete', 'data-id="entry"');
            expect(lastRequest()).toEqual(['POST', '/partials/path-lists/favorites/delete', {
                source: favorites, target: favorites, swap: 'innerHTML', values: {id: 'entry', mode, _csrf: 'list-token'},
            }]);
            swap(recent, listHtml('recent'));
            action(recent, 'clear');
            expect(lastRequest()).toEqual(['POST', '/partials/path-lists/recent/clear', {
                source: recent, target: recent, swap: 'innerHTML', values: {mode, _csrf: 'list-token'},
            }]);
        } finally {
            window.appState.csrfToken = stateToken;
            window.mediaUiBootstrap.csrfToken = bootstrapToken;
            document.querySelector('meta[name="csrf-token"]').remove();
        }
    });

    it.each(['', 'entry'])('saves all fields with edit id "%s"', async id => {
        const {favorites} = surface(mode);
        swap(favorites, formHtml('/media/New', id));
        const save = favorites.querySelector('[data-path-list-action="save"]');
        const group = favorites.querySelector('[data-path-list-field="group"]');
        group.value = 'Renamed';
        group.dispatchEvent(new Event('input', {bubbles: true}));
        await vi.waitFor(() => expect(save.disabled).toBe(false));
        save.click();
        const [method, url, options] = lastRequest();
        expect([method, url, options.target]).toEqual(['POST', '/partials/path-lists/favorites/save', favorites]);
        expect(options.values).toMatchObject({path: '/media/New', label: 'Label', group: 'Renamed', icon: 'fa-folder', mode});
        expect(options.values.id).toBe(id || undefined);
    });

    it('saves on Enter in a form field and keeps Enter from reaching an enclosing form', () => {
        const {favorites} = surface(mode);
        swap(favorites, formHtml('/media/New'));
        const label = favorites.querySelector('[data-path-list-field="label"]');
        const event = new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true});
        label.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
        expect(lastRequest()[1]).toBe('/partials/path-lists/favorites/save');
    });

    it('opens the edit form from a saved Recent row in one request', () => {
        const {recent, favorites, host} = surface(mode);
        swap(recent, listHtml('recent'));
        window.htmx.ajax.mockClear();
        action(recent, 'edit-favorite', 'data-id="entry"');
        expect(host.showList).toHaveBeenCalledWith('favorites');
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(lastRequest()[1]).toBe(`/partials/path-lists/favorites?mode=${mode}&form=edit&id=entry`);
        expect(lastRequest()[2].target).toBe(favorites);
    });

    it('opens Favorites from a Recent star in one request', () => {
        const {recent, favorites, host} = surface(mode);
        swap(recent, listHtml('recent'));
        window.htmx.ajax.mockClear();
        action(recent, 'favorite', 'data-path="/media/TV"');
        expect(host.showList).toHaveBeenCalledWith('favorites');
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(lastRequest()).toEqual(['GET', `/partials/path-lists/favorites?mode=${mode}&form=add&path=%2Fmedia%2FTV`, {source: favorites, target: favorites, swap: 'innerHTML'}]);
    });
});

describe('shared favorite cache and selection', () => {
    it('seeds the star before any panel loads and follows source input', () => {
        const {root, input} = surface();
        input.value = '  /media/Movies/  ';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        expect(root.querySelector('i').className).toBe('fa-solid fa-star');
        expect(window.htmx.ajax).not.toHaveBeenCalled();
        input.value = '/media/TV';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        expect(root.querySelector('i').className).toBe('fa-regular fa-star');
        input.value = '';
        lists.syncFavoriteTriggers();
        expect(root.querySelector('i').className).toBe('fa-regular fa-star');
    });

    it('refreshes every trigger from a Favorites swap', () => {
        const first = surface();
        const second = surface('pick');
        first.input.value = second.input.value = '/media/TV';
        swap(first.favorites, listHtml('favorites', ['/media/TV']));
        expect(first.root.querySelector('i').className).toBe('fa-solid fa-star');
        expect(second.root.querySelector('i').className).toBe('fa-solid fa-star');
        swap(second.favorites, listHtml('favorites', []));
        expect(first.root.querySelector('i').className).toBe('fa-regular fa-star');
    });

    it('normalizes separators and trailing slashes without stripping a folder extension or folding case', () => {
        const {input, favorites} = surface('pick', ['T:/Movies.v1']);
        input.value = ' T:\\Movies.v1\\ ';
        swap(favorites, listHtml('favorites', ['T:/Movies.v1', 'T:/Movies.v1', 't:/Movies.v1'], 'pick'));
        expect(favorites.querySelectorAll('.is-selected')).toHaveLength(1);
        expect(favorites.querySelector('.is-selected')).toBe(favorites.querySelector('[data-path]'));
        expect(lists.isFavoritePath(input.value)).toBe(true);
        input.value = 't:/Movies.v1';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        expect(favorites.querySelector('.is-selected')).toBe(favorites.querySelectorAll('[data-path]')[2]);
    });

    it.each(['not json', '{}', '[1, null]'])('ignores malformed paths: %s', raw => {
        const {favorites} = surface();
        swap(favorites, `<div data-path-list="favorites" data-path-list-favorites='${raw}'></div>`);
        expect(lists.isFavoritePath('/media/Movies')).toBe(false);
    });
});

describe('panel forms', () => {
    it('keeps save and cancel scoped when two forms are open', () => {
        const first = surface();
        const second = surface('pick');
        swap(first.favorites, formHtml('/media/First'));
        swap(second.favorites, formHtml('/media/Second', 'second-id'));
        first.favorites.querySelector('[data-path-list-action="save"]').click();
        expect(lastRequest()[2].values.path).toBe('/media/First');
        expect(lastRequest()[2].target).toBe(first.favorites);
        second.favorites.querySelector('[data-path-list-action="cancel"]').click();
        expect(lastRequest()[2].target).toBe(second.favorites);
        expect(lastRequest()[1]).toBe('/partials/path-lists/favorites?mode=pick');
        expect(first.favorites.querySelector('[data-path-list-field="path"]').value).toBe('/media/First');
    });

    it('cancels on Escape before the underlying dialog or competing listeners', () => {
        const {root, favorites, host} = surface('pick');
        const dismiss = vi.fn();
        const dialogLayer = escapes.pushLayer({element: root, dismiss});
        const competing = vi.fn();
        document.addEventListener('keydown', competing, true);
        document.addEventListener('keydown', competing);
        swap(favorites, formHtml());
        favorites.querySelector('input').dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        expect(lastRequest()[1]).toBe('/partials/path-lists/favorites?mode=pick');
        expect(dismiss).not.toHaveBeenCalled();
        expect(competing).not.toHaveBeenCalled();
        swap(favorites, listHtml('favorites', [], 'pick'));
        expect(host.onFormToggle).toHaveBeenLastCalledWith(favorites, false);
        root.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
        expect(dismiss).toHaveBeenCalledTimes(1);
        dialogLayer.release();
    });

    it('destroys the previous picker and releases the form layer on each swap', () => {
        const {favorites, host} = surface();
        swap(favorites, formHtml());
        const destroy = picker.initIconPicker.mock.results[0].value;
        expect(host.onFormToggle).toHaveBeenLastCalledWith(favorites, true);
        expect(escapes.hasOpenLayer()).toBe(true);
        swap(favorites, listHtml());
        expect(destroy).toHaveBeenCalledTimes(1);
        expect(escapes.hasOpenLayer()).toBe(false);
    });

    it('holds an edit Save until a field changes and leaves an add Save enabled', async () => {
        const {favorites} = surface();
        swap(favorites, formHtml('/media/New', 'entry'));
        const save = favorites.querySelector('[data-path-list-action="save"]');
        expect(save.disabled).toBe(true);
        const label = favorites.querySelector('[data-path-list-field="label"]');
        label.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
        expect(window.htmx.ajax).not.toHaveBeenCalled();
        label.value = 'Renamed';
        label.dispatchEvent(new Event('input', {bubbles: true}));
        await vi.waitFor(() => expect(save.disabled).toBe(false));
        label.value = 'Label';
        label.dispatchEvent(new Event('input', {bubbles: true}));
        await vi.waitFor(() => expect(save.disabled).toBe(true));

        swap(favorites, formHtml('/media/New'));
        expect(favorites.querySelector('[data-path-list-action="save"]').disabled).toBe(false);
    });

    it('refuses a blank path without sending a save', () => {
        const {favorites} = surface();
        swap(favorites, formHtml('  '));
        favorites.querySelector('[data-path-list-action="save"]').click();
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });
});

it.each(['ctrlKey', 'metaKey', 'shiftKey', 'altKey'])('preserves native anchors with %s', modifier => {
    const {favorites, host} = surface();
    swap(favorites, listHtml());
    const event = new MouseEvent('click', {bubbles: true, cancelable: true, [modifier]: true});
    favorites.querySelector('a').dispatchEvent(event);
    expect(event.defaultPrevented).toBe(false);
    expect(host.choose).not.toHaveBeenCalled();
});

it('sends the host tab state with a panel load and with an action, under the list fields', () => {
    const {favorites, host} = surface('navigate');
    host.tabState = () => ({tab_path: '/media/tv', tab_q: 'dark'});
    lists.loadPathList(favorites, 'favorites', {form: 'add', path: '/media/New'});
    expect(lastRequest()[1]).toBe('/partials/path-lists/favorites?mode=navigate&tab_path=%2Fmedia%2Ftv&tab_q=dark&form=add&path=%2Fmedia%2FNew');

    swap(favorites, listHtml('favorites', ['/media/Movies'], 'navigate'));
    action(favorites, 'delete', 'data-id="entry"');
    expect(lastRequest()[2].values).toMatchObject({tab_path: '/media/tv', tab_q: 'dark', id: 'entry', mode: 'navigate'});
});

it('ignores panels without a registered host and missing HTMX', () => {
    const panel = document.createElement('div');
    document.body.append(panel);
    lists.loadPathList(panel, 'favorites');
    expect(window.htmx.ajax).not.toHaveBeenCalled();
    const {favorites} = surface();
    delete window.htmx;
    expect(() => lists.loadPathList(favorites, 'favorites')).not.toThrow();
});

it('installs delegated behavior only once', () => {
    const count = listeners.length;
    lists.initPathLists();
    expect(listeners).toHaveLength(count);
});
