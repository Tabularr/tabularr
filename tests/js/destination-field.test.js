import {afterEach, beforeEach, expect, it, vi} from 'vitest';

vi.mock('app/folder-picker', () => ({loadFolderPicker: vi.fn()}));
vi.mock('app/icon-picker', () => ({initIconPicker: vi.fn(() => vi.fn())}));

let fields;
let lists;
let folders;
let icons;
let escapes;
let listeners;

beforeEach(async () => {
    vi.resetModules();
    vi.clearAllMocks();
    listeners = [];
    for (const target of [document, document.body, window]) {
        const add = target.addEventListener.bind(target);
        vi.spyOn(target, 'addEventListener').mockImplementation((type, fn, options) => {
            listeners.push([target, type, fn, options]);
            add(type, fn, options);
        });
    }
    document.body.innerHTML = '<div id="ctx-dialog-anchor"></div>';
    window.htmx = {ajax: vi.fn(), trigger: vi.fn()};
    lists = await import('app/path-lists');
    fields = await import('app/destination-field');
    folders = await import('app/folder-picker');
    icons = await import('app/icon-picker');
    escapes = await import('app/escape-layers');
    folders.loadFolderPicker.mockResolvedValue({destroy: vi.fn()});
    lists.initPathLists();
    fields.initDestinationFields();
});

afterEach(() => {
    fields.destroyDestinationFields(document.documentElement);
    escapes.resetEscapeLayersForTests();
    listeners.forEach(([target, type, fn, options]) => target.removeEventListener(type, fn, options));
    vi.restoreAllMocks();
    delete window.htmx;
});

function render(action = 'move') {
    const anchor = document.getElementById('ctx-dialog-anchor');
    anchor.innerHTML = `<div class="modal-backdrop"><div class="modal-content" data-path-operation-dialog>
        <input id="ctx-path-${action}-dest" name="destination_path" value="/media/Movies">
        <div class="ctx-dialog-dest-tools" data-dest-input="ctx-path-${action}-dest" data-dest-status="status">
            <button data-ctx-browse-trigger aria-expanded="false">Browse</button>
            <button data-path-list-trigger="favorites" data-path-list-source="#ctx-path-${action}-dest"
                data-favorite-paths='["/media/Movies"]' aria-expanded="false"><i></i>Favorites</button>
            <button data-path-list-trigger="recent" aria-expanded="false">Recent</button>
            <div data-destination-list-panel hidden></div>
        </div><div data-ctx-browse-region hidden></div><div id="status" class="inline-status"></div>
    </div></div>`;
    anchor.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true, detail: {target: anchor}}));
    return {
        anchor, root: anchor.querySelector('.ctx-dialog-dest-tools'), input: anchor.querySelector('input'),
        panel: anchor.querySelector('[data-destination-list-panel]'), browse: anchor.querySelector('[data-ctx-browse-region]'),
        favorites: anchor.querySelector('[data-path-list-trigger="favorites"]'),
        recent: anchor.querySelector('[data-path-list-trigger="recent"]'),
    };
}

function swap(panel, html) {
    panel.innerHTML = html;
    panel.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true, detail: {target: panel}}));
}

function rows(list = 'favorites') {
    return `<div data-jump-list data-path-list="${list}" data-path-list-favorites='["/media/Movies"]'>`
        + ['/media/Movies', '/media/TV'].map(path => `<div data-path="${path}" data-jump-list-search-text="${path}">
            <button data-path-list-choose data-jump-list-link>${path}</button></div>`).join('') + '</div>';
}

function form(panel) {
    swap(panel, `<div data-path-list="favorites" data-path-list-favorites='["/media/Movies"]'>
        <div data-path-list-form><input data-path-list-field="path"><input data-path-list-field="icon">
        <div data-path-list-icon-grid></div><button data-path-list-icon-more></button></div></div>`);
}

it.each(['move', 'copy'])('%s mounts lazily, seeds its star and toggles its list buttons', action => {
    const field = render(action);
    expect(window.htmx.ajax).not.toHaveBeenCalled();
    expect(field.favorites.querySelector('i').className).toBe('fa-solid fa-star');
    expect(field.panel.hidden).toBe(true);
    field.favorites.click();
    expect(field.panel.hidden).toBe(false);
    expect(field.favorites.getAttribute('aria-expanded')).toBe('true');
    expect(window.htmx.ajax.mock.calls.at(-1)).toEqual(['GET', '/partials/path-lists/favorites?mode=pick', {
        source: field.panel, target: field.panel, swap: 'innerHTML',
    }]);
    field.favorites.click();
    expect(field.panel.hidden).toBe(true);
    expect(field.favorites.getAttribute('aria-expanded')).toBe('false');
    expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
    field.recent.click();
    expect(field.recent.getAttribute('aria-expanded')).toBe('true');
    expect(field.recent.classList.contains('btn--active')).toBe(true);
    expect(field.favorites.classList.contains('btn--active')).toBe(false);
    field.favorites.click();
    expect(field.recent.getAttribute('aria-expanded')).toBe('false');
});

it.each(['favorites', 'recent'])('choosing from %s fills, dispatches input, collapses and focuses', list => {
    const field = render();
    field[list].click();
    swap(field.panel, rows(list));
    const inputEvent = vi.fn();
    document.body.addEventListener('input', inputEvent);
    field.panel.querySelector('[data-path="/media/TV"] button').click();
    expect(field.input.value).toBe('/media/TV');
    expect(inputEvent).toHaveBeenCalledOnce();
    expect(inputEvent.mock.calls[0][0].bubbles).toBe(true);
    expect(field.panel.hidden).toBe(true);
    expect(document.activeElement).toBe(field.input);
    expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
});

it('updates the filled star and current row while typing canonical-equivalent paths', () => {
    const field = render();
    field.favorites.click();
    swap(field.panel, rows());
    expect(field.panel.querySelector('.is-selected').dataset.path).toBe('/media/Movies');
    field.input.value = ' /media/TV/ ';
    field.input.dispatchEvent(new Event('input', {bubbles: true}));
    expect(field.panel.querySelector('.is-selected').dataset.path).toBe('/media/TV');
    expect(field.favorites.querySelector('i').className).toBe('fa-regular fa-star');
    field.input.value = '/media/Movies/';
    field.input.dispatchEvent(new Event('input', {bubbles: true}));
    expect(field.favorites.querySelector('i').className).toBe('fa-solid fa-star');
    expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
});

it('opens a Recent star form through one Favorites request', () => {
    const field = render();
    field.recent.click();
    swap(field.panel, rows('recent'));
    field.panel.querySelector('[data-path-list]').insertAdjacentHTML('beforeend',
        '<button data-path-list-action="favorite" data-path="/media/TV">Star</button>');
    window.htmx.ajax.mockClear();
    field.panel.querySelector('[data-path-list-action]').click();
    expect(window.htmx.ajax).toHaveBeenCalledOnce();
    expect(window.htmx.ajax.mock.calls[0][1]).toBe('/partials/path-lists/favorites?mode=pick&form=add&path=%2Fmedia%2FTV');
    expect(field.panel.hidden).toBe(false);
    expect(field.favorites.getAttribute('aria-expanded')).toBe('true');
    expect(field.recent.getAttribute('aria-expanded')).toBe('false');
});

it('Browse and lists exclude each other while both list buttons remain visible', async () => {
    const field = render();
    const {ctxDialogBrowse} = await import('app/context-menus');
    field.favorites.click();
    ctxDialogBrowse(field.input.id, 'status');
    expect(field.panel.hidden).toBe(true);
    expect(field.browse.hidden).toBe(false);
    expect(field.root.querySelector('[data-ctx-browse-trigger]').getAttribute('aria-expanded')).toBe('true');
    expect(field.favorites.hidden).toBe(false);
    expect(field.recent.hidden).toBe(false);
    await vi.waitFor(() => expect(folders.loadFolderPicker).toHaveBeenCalledOnce());
    expect(folders.loadFolderPicker.mock.calls[0][0]).toMatchObject({targetInput: field.input, scope: 'libraries', selectCurrent: true});
    field.recent.click();
    expect(field.browse.hidden).toBe(true);
    expect(field.recent.getAttribute('aria-expanded')).toBe('true');
    ctxDialogBrowse(field.input.id, 'status');
    ctxDialogBrowse(field.input.id, 'status');
    expect(field.browse.hidden).toBe(true);
    expect(folders.loadFolderPicker).toHaveBeenCalledOnce();
});

it('a Browse choice closes Browse and releases its change listener', () => {
    const field = render();
    fields.toggleDestinationBrowse(field.input, null);
    field.input.dispatchEvent(new Event('change', {bubbles: true}));
    expect(field.browse.hidden).toBe(true);
    field.recent.click();
    field.input.dispatchEvent(new Event('change', {bubbles: true}));
    expect(field.panel.hidden).toBe(false);
});

it('releases the favorite picker and its layer when a list collapses', () => {
    const field = render();
    field.favorites.click();
    form(field.panel);
    const destroy = icons.initIconPicker.mock.results[0].value;
    field.favorites.click();
    expect(destroy).toHaveBeenCalledOnce();
    expect(window.htmx.trigger).toHaveBeenCalledWith(field.panel, 'htmx:abort');
    expect(field.panel.childElementCount).toBe(0);
});

it('first Escape cancels the form and second Escape dismisses the real dialog host', async () => {
    const {wireCtxDialogHtmxEvents} = await import('app/context-menus');
    wireCtxDialogHtmxEvents();
    const field = render();
    field.favorites.click();
    form(field.panel);
    const competing = vi.fn();
    document.addEventListener('keydown', competing, true);
    document.addEventListener('keydown', competing);
    field.panel.querySelector('input').dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
    expect(window.htmx.ajax.mock.calls.at(-1)[1]).toBe('/partials/path-lists/favorites?mode=pick');
    expect(field.anchor.querySelector('.modal-content')).not.toBeNull();
    expect(field.panel.hidden).toBe(false);
    swap(field.panel, rows());
    field.panel.querySelector('button').focus();
    document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
    expect(field.anchor.childElementCount).toBe(0);
    expect(competing).not.toHaveBeenCalled();
});

it('cleanup destroys a loaded Browse instance and form before removing the dialog', async () => {
    const field = render();
    const destroy = vi.fn();
    folders.loadFolderPicker.mockResolvedValue({destroy});
    fields.toggleDestinationBrowse(field.input, null);
    await vi.waitFor(() => expect(folders.loadFolderPicker).toHaveBeenCalledOnce());
    field.favorites.click();
    form(field.panel);
    field.anchor.dispatchEvent(new CustomEvent('htmx:beforeCleanupElement', {bubbles: true, detail: {elt: field.anchor}}));
    expect(destroy).toHaveBeenCalledOnce();
    expect(icons.initIconPicker.mock.results[0].value).toHaveBeenCalledOnce();
    fields.destroyDestinationFields(field.anchor);
    expect(destroy).toHaveBeenCalledOnce();
});

it('destroys a Browse instance that arrives after its dialog closes', async () => {
    let finish;
    folders.loadFolderPicker.mockReturnValue(new Promise(resolve => { finish = resolve; }));
    const field = render();
    fields.toggleDestinationBrowse(field.input, null);
    fields.destroyDestinationFields(field.anchor);
    const destroy = vi.fn();
    finish({destroy});
    await vi.waitFor(() => expect(destroy).toHaveBeenCalledOnce());
});

it('renders a failed Browse load and allows another attempt', async () => {
    folders.loadFolderPicker.mockRejectedValueOnce(new Error('offline'));
    const field = render();
    fields.toggleDestinationBrowse(field.input, null);
    await vi.waitFor(() => expect(field.browse.textContent).toContain('Failed to load the folder browser.'));
    fields.toggleDestinationBrowse(field.input, null);
    fields.toggleDestinationBrowse(field.input, null);
    expect(folders.loadFolderPicker).toHaveBeenCalledTimes(2);
});

it('initialization is idempotent and incomplete fields are ignored', () => {
    fields.initDestinationFields();
    const field = render();
    field.favorites.click();
    expect(window.htmx.ajax).toHaveBeenCalledOnce();
    document.body.insertAdjacentHTML('beforeend', '<div class="ctx-dialog-dest-tools"><button data-path-list-trigger="recent">Recent</button></div>');
    document.body.lastElementChild.querySelector('button').click();
    expect(window.htmx.ajax).toHaveBeenCalledOnce();
});
