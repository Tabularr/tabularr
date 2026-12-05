/**
 * Tests for the kind picker's pages: kinds, then a kind's services, then the dialog's form,
 * and the rows and search of a picker drawn for a long list.
 */

import {beforeEach, describe, expect, it, vi} from 'vitest';
import {createKindPicker} from 'app/kind-picker';

/** Two kinds of several services and one of a single service, as the partial renders them. */
function render() {
    document.body.innerHTML = `
        <div id="picker" data-kind-picker hidden>
            <div data-kind-picker-page="">
                <button type="button" class="kind-card" data-kind="managers">Managers</button>
                <button type="button" class="kind-card" data-kind="servers">Servers</button>
                <button type="button" class="kind-card" data-kind="subtitles">Subtitles</button>
            </div>
            <div data-kind-picker-page="managers" data-kind-title="Add Media Manager" data-kind-label="Media manager" hidden>
                <button type="button" class="service-tile" data-service="sonarr" data-service-label="Sonarr">Sonarr</button>
                <button type="button" class="service-tile" data-service="radarr" data-service-label="Radarr">Radarr</button>
            </div>
            <div data-kind-picker-page="servers" data-kind-title="Add Media Server" data-kind-label="Media server" hidden>
                <button type="button" class="service-tile" data-service="plex" data-service-label="Plex">Plex</button>
                <button type="button" class="service-tile" data-service="emby" data-service-label="Emby">Emby</button>
            </div>
            <div data-kind-picker-page="subtitles" data-kind-title="Add Subtitles" data-kind-label="Subtitles" hidden>
                <button type="button" class="service-tile" data-service="bazarr" data-service-label="Bazarr">Bazarr</button>
            </div>
        </div>`;
    return /** @type {HTMLElement} */ (document.getElementById('picker'));
}

/** @param {string} key */
const page = (key) => /** @type {HTMLElement} */ (document.querySelector(`[data-kind-picker-page="${key}"]`));
/** @param {string} selector */
const click = (selector) => /** @type {HTMLElement} */ (document.querySelector(selector)).click();

let root;
let onChoose;
let onPage;
let picker;

beforeEach(() => {
    root = render();
    onChoose = vi.fn();
    onPage = vi.fn();
    picker = createKindPicker(root, {onChoose, onPage});
    picker.open();
});

describe('the pages', () => {
    it('opens on the kinds alone and focuses the first card', () => {
        expect(root.hidden).toBe(false);
        expect(['', 'managers', 'servers', 'subtitles'].map(key => page(key).hidden)).toEqual([false, true, true, true]);
        expect(document.activeElement).toBe(document.querySelector('.kind-card'));
        expect(onPage).toHaveBeenLastCalledWith({page: 'kinds', title: '', kind: '', kindLabel: '', count: 0});
    });

    it('turns a card into its services with the kind\'s title, focusing the first tile', () => {
        click('.kind-card[data-kind="servers"]');

        expect(['', 'managers', 'servers'].map(key => page(key).hidden)).toEqual([true, true, false]);
        expect(document.activeElement).toBe(document.querySelector('[data-service="plex"]'));
        expect(onPage).toHaveBeenLastCalledWith({page: 'services', title: 'Add Media Server', kind: 'servers', kindLabel: 'Media server', count: 2});
    });

    it('hands a tile\'s service to the dialog and hides itself', () => {
        click('.kind-card[data-kind="managers"]');
        click('[data-service="radarr"]');

        expect(root.hidden).toBe(true);
        expect(onPage).toHaveBeenLastCalledWith({page: 'done', title: '', kind: '', kindLabel: '', count: 0});
        expect(onChoose).toHaveBeenCalledTimes(1);
        const choice = onChoose.mock.calls[0][0];
        expect([choice.service, choice.label, choice.kind, choice.kindLabel]).toEqual(['radarr', 'Radarr', 'managers', 'Media manager']);
        expect(choice.tile).toBe(document.querySelector('[data-service="radarr"]'));
    });

    it('reopens on the kinds with nothing chosen', () => {
        click('.kind-card[data-kind="managers"]');
        click('[data-service="sonarr"]');
        picker.open();

        expect(root.hidden).toBe(false);
        expect(page('').hidden).toBe(false);
        expect(page('managers').hidden).toBe(true);
    });
});

describe('a kind with one service', () => {
    it('skips its page and chooses the service', () => {
        click('.kind-card[data-kind="subtitles"]');

        expect(root.hidden).toBe(true);
        expect(onChoose.mock.calls[0][0].service).toBe('bazarr');
        expect(onPage).not.toHaveBeenCalledWith(expect.objectContaining({page: 'services'}));
    });

    it('goes Back to the kinds and focuses its card', () => {
        click('.kind-card[data-kind="subtitles"]');

        expect(picker.back()).toBe(true);
        expect(page('').hidden).toBe(false);
        expect(page('subtitles').hidden).toBe(true);
        expect(document.activeElement).toBe(document.querySelector('.kind-card[data-kind="subtitles"]'));
    });
});

describe('Back', () => {
    it('returns from the form to the chosen tile', () => {
        click('.kind-card[data-kind="servers"]');
        click('[data-service="emby"]');

        expect(picker.back()).toBe(true);
        expect(root.hidden).toBe(false);
        expect(page('servers').hidden).toBe(false);
        expect(document.activeElement).toBe(document.querySelector('[data-service="emby"]'));
        expect(onPage).toHaveBeenLastCalledWith({page: 'services', title: 'Add Media Server', kind: 'servers', kindLabel: 'Media server', count: 2});
    });

    it('returns from the services to the chosen card', () => {
        click('.kind-card[data-kind="servers"]');

        expect(picker.back()).toBe(true);
        expect(page('').hidden).toBe(false);
        expect(document.activeElement).toBe(document.querySelector('.kind-card[data-kind="servers"]'));
        expect(onPage).toHaveBeenLastCalledWith({page: 'kinds', title: '', kind: '', kindLabel: '', count: 0});
    });

    it('has nothing to undo on the kinds or once closed', () => {
        expect(picker.back()).toBe(false);
        picker.close();
        expect(root.hidden).toBe(true);
        expect(picker.back()).toBe(false);
    });
});

describe('choiceFor()', () => {
    it('describes a service\'s tile without choosing it', () => {
        picker.close();
        const choice = picker.choiceFor('plex');

        expect([choice?.label, choice?.kindLabel]).toEqual(['Plex', 'Media server']);
        expect(onChoose).not.toHaveBeenCalled();
        expect(root.hidden).toBe(true);
    });

    it('answers null for a service the picker does not hold', () => {
        expect(picker.choiceFor('nothing')).toBeNull();
    });
});

describe('select()', () => {
    it('chooses a service as a click on its tile would, and Back returns to its kind', () => {
        expect(picker.select('emby')).toBe(true);

        expect(onChoose).toHaveBeenCalledWith(expect.objectContaining({service: 'emby', kindLabel: 'Media server'}));
        expect(root.hidden).toBe(true);
        picker.back();
        expect(page('servers').hidden).toBe(false);
        expect(document.activeElement).toBe(document.querySelector('[data-service="emby"]'));
    });

    it('chooses nothing for a service the picker does not hold', () => {
        expect(picker.select('nothing')).toBe(false);
        expect(onChoose).not.toHaveBeenCalled();
    });
});

/** Two task types drawn as rows, with the search's copy of every row, as the partial renders them. */
function renderRows() {
    const row = (key, label, kind = '') => `<button type="button" class="service-row" data-service="${key}" data-service-label="${label}"
        data-service-icon="fa-solid fa-bolt"${kind ? ` data-kind="${kind}" data-search="${label.toLowerCase()} ${kind}" hidden` : ''}>${label}</button>`;
    document.body.innerHTML = `
        <div id="picker" data-kind-picker hidden>
            <div data-kind-picker-page="">
                <input type="search" data-kind-picker-search>
                <div class="kind-picker__cards">
                    <button type="button" class="kind-card" data-kind="manage">Manage</button>
                    <button type="button" class="kind-card" data-kind="rename">Rename</button>
                </div>
                <div data-kind-picker-results data-noun-one="task" data-noun-many="tasks" hidden>
                    <p data-kind-picker-found></p>
                    ${row('rename-files', 'Rename Files', 'manage')}${row('move-files', 'Move Files', 'manage')}
                    ${row('from-template', 'Rename from Template', 'rename')}${row('shorten', 'Shorten Long Paths for Windows', 'rename')}
                </div>
            </div>
            <div data-kind-picker-page="manage" data-kind-title="Add Schedule" data-kind-label="Manage" hidden>
                ${row('rename-files', 'Rename Files')}${row('move-files', 'Move Files')}
            </div>
            <div data-kind-picker-page="rename" data-kind-title="Add Schedule" data-kind-label="Rename" hidden>
                ${row('from-template', 'Rename from Template')}${row('shorten', 'Shorten Long Paths for Windows')}
            </div>
        </div>`;
    return /** @type {HTMLElement} */ (document.getElementById('picker'));
}

describe('a picker drawn with rows', () => {
    /** @type {HTMLInputElement} */
    let search;
    const results = () => /** @type {HTMLElement} */ (document.querySelector('[data-kind-picker-results]'));
    const cards = () => /** @type {HTMLElement} */ (document.querySelector('.kind-picker__cards'));
    const shown = () => Array.from(results().querySelectorAll('.service-row')).filter(row => !row.hidden).map(row => row.dataset.service);
    /** @param {string} text */
    const type = (text) => {
        search.value = text;
        search.dispatchEvent(new Event('input'));
    };

    beforeEach(() => {
        root = renderRows();
        onChoose = vi.fn();
        onPage = vi.fn();
        picker = createKindPicker(root, {onChoose, onPage});
        picker.open();
        search = /** @type {HTMLInputElement} */ (document.querySelector('[data-kind-picker-search]'));
    });

    it('opens on the search with the cards showing', () => {
        expect(document.activeElement).toBe(search);
        expect([cards().hidden, results().hidden]).toEqual([false, true]);
    });

    it('chooses a row on a type\'s page, with the type and its count on the way', () => {
        click('.kind-card[data-kind="rename"]');
        expect(onPage).toHaveBeenLastCalledWith({page: 'services', title: 'Add Schedule', kind: 'rename', kindLabel: 'Rename', count: 2});
        click('[data-kind-picker-page="rename"] [data-service="shorten"]');

        const choice = onChoose.mock.calls[0][0];
        expect([choice.service, choice.label, choice.kind, choice.kindLabel]).toEqual(['shorten', 'Shorten Long Paths for Windows', 'rename', 'Rename']);
    });

    it('swaps the cards for the rows of every type that match, and counts them', () => {
        type('rename');

        expect([cards().hidden, results().hidden]).toEqual([true, false]);
        expect(shown()).toEqual(['rename-files', 'from-template', 'shorten']);
        expect(document.querySelector('[data-kind-picker-found]')?.textContent).toBe('3 tasks');
    });

    it('says so when nothing matches, and brings the cards back when the search is cleared', () => {
        type('  plex ');
        expect(shown()).toEqual([]);
        expect(document.querySelector('[data-kind-picker-found]')?.textContent).toBe('No task matches “plex”.');

        type('');
        expect([cards().hidden, results().hidden]).toEqual([false, true]);
    });

    it('hands a found row to the dialog under its own type', () => {
        type('rename files');
        click('[data-kind-picker-results] [data-service="rename-files"]');

        const choice = onChoose.mock.calls[0][0];
        expect([choice.service, choice.kind, choice.kindLabel]).toEqual(['rename-files', 'manage', 'Manage']);
    });

    it('goes Back to the same results with the found row focused', () => {
        type('rename');
        click('[data-kind-picker-results] [data-service="from-template"]');

        expect(picker.back()).toBe(true);
        expect(page('').hidden).toBe(false);
        expect(search.value).toBe('rename');
        expect(shown()).toEqual(['rename-files', 'from-template', 'shorten']);
        expect(document.activeElement).toBe(document.querySelector('[data-kind-picker-results] [data-service="from-template"]'));
    });

    it('moves from the search to the first row it found on the down arrow', () => {
        type('shorten');
        search.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown'}));

        expect(document.activeElement).toBe(document.querySelector('[data-kind-picker-results] [data-service="shorten"]'));
    });

    it('clears the search when it opens again', () => {
        type('rename');
        picker.open();

        expect(search.value).toBe('');
        expect([cards().hidden, results().hidden]).toEqual([false, true]);
    });

    it('describes a service by the row on its type\'s page, not its search copy', () => {
        const choice = picker.choiceFor('move-files');

        expect(choice?.tile.closest('[data-kind-picker-page]')?.getAttribute('data-kind-picker-page')).toBe('manage');
        expect(choice?.kindLabel).toBe('Manage');
    });
});
