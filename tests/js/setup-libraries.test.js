/**
 * The Libraries step: a checked row takes the wash, a row's folder box posts only while it is
 * checked, the first run's commit names the checked count, and the landed list reports a change.
 *
 * Mirrors: web/assets/js/app/setup-libraries.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

const postForm = vi.fn();
const toastSuccess = vi.fn();

vi.mock('app/csrf', () => ({postForm: (...args) => postForm(...args)}));
vi.mock('app/toast', () => ({toast: {success: (...args) => toastSuccess(...args), error: vi.fn()}}));

import {installActionDelegation} from 'app/actions';
import {commitLabel, forgetFolderChecks} from 'app/setup-libraries';

installActionDelegation();

/** A list of two suggested rows, the second unchecked with a folder box. */
function render() {
    document.body.innerHTML = `
        <form id="form">
            <div class="setup-libs" data-on-mount="setup.libraries-ready">
                <div class="choice-card setup-lib" data-setup-library id="tv">
                    <input type="checkbox" name="library[]" value="{}" checked data-action-change="setup.library-check">
                    <div class="choice-card__body"></div>
                </div>
                <div class="choice-card setup-lib" data-setup-library id="music">
                    <input type="checkbox" name="library[]" value="{}" data-action-change="setup.library-check">
                    <div class="choice-card__body"><input type="text" name="map[1-0]" data-setup-map></div>
                </div>
            </div>
        </form>
        <button type="button" id="commit" data-action="setup.commit">Next</button>`;
}

/** The list settles as htmx settles a swap, which runs its mount action. */
function land() {
    document.querySelector('.setup-libs').dispatchEvent(new Event('htmx:afterSettle', {bubbles: true}));
}

describe('the Libraries step', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('names the checked count on the commit', () => {
        expect([commitLabel(0), commitLabel(1), commitLabel(4)]).toEqual(['Next', 'Add 1 Library', 'Add 4 Libraries']);
    });

    it('sets the folder boxes and the commit once the list lands, and reports a change to the form', () => {
        render();
        let changes = 0;
        document.getElementById('form').addEventListener('change', () => changes++);

        land();

        expect(document.querySelector('[data-setup-map]').disabled).toBe(true);
        expect(document.getElementById('commit').textContent).toBe('Add 1 Library');
        expect(changes).toBe(1);
    });

    it('lets a checked row post its folder box and counts it on the commit', () => {
        render();
        land();
        const box = document.querySelector('#music input[type="checkbox"]');

        box.checked = true;
        box.dispatchEvent(new Event('change', {bubbles: true}));

        expect(document.querySelector('[data-setup-map]').disabled).toBe(false);
        expect(document.getElementById('commit').textContent).toBe('Add 2 Libraries');
        expect(document.querySelector('.is-checked')).toBeNull();
    });
});

/** The step with its list of one unchecked suggestion, Added by You, and the Add Library dialog beside its form. */
function renderWithDialog() {
    document.body.innerHTML = `
        <form id="form" data-setup-form data-suggestions-url="/setup/libraries/suggestions">
            <div class="setup-libs" data-on-mount="setup.libraries-ready">
                <div class="choice-card setup-lib" data-setup-library id="music">
                    <input type="checkbox" name="library[]" value='{"name":"Music"}' data-action-change="setup.library-check">
                    <div class="choice-card__body"></div>
                </div>
            </div>
            <section data-setup-added hidden><div data-setup-added-list></div></section>
            <button type="button" id="add" data-action="setup.add-library">Add Library</button>
        </form>
        <template id="setup-added-library-template" data-kinds='{"series":{"label":"Series","icon":"<i></i>"},"movie":{"label":"Movies","icon":"<i></i>"},"unknown":{"label":"Other","icon":""}}'>
            <div class="choice-card setup-lib" data-setup-library data-setup-added-library>
                <input type="checkbox" name="library[]" checked data-action-change="setup.library-check" data-setup-proposal>
                <label class="setup-lib__head"><span data-setup-added-icon></span><span data-setup-added-name></span><span data-setup-added-kind></span></label>
                <span><button type="button" data-action="setup.edit-added-library">Edit</button><button type="button" data-action="setup.remove-added-library">Remove</button></span>
                <ul data-setup-added-folders><li><span data-setup-added-folder></span><span data-setup-added-check></span></li></ul>
                <div class="setup-lib__view" data-action-change="setup.library-view">
                    <span class="setup-lib__view-label" id="setup-added-view-label">Default View</span>
                    <div role="radiogroup" aria-labelledby="setup-added-view-label">${views('setup-added-view', 'last_used', 'data-setup-view')}</div>
                </div>
            </div>
        </template>
        <div id="setup-library-modal" class="modal-backdrop" hidden>
            <form id="setup-library-form" data-setup-library-form>
                <input type="text" id="setup-library-name" name="name">
                <div data-action-change="setup.library-kind"><input type="hidden" name="media_type" value="series"></div>
                <div data-setup-library-views data-views-by-kind='{"movie":"flat","series":"folder","music":"last_used","unknown":"last_used"}'>${views('setup-library-view', 'folder', '', 'default_view')}</div>
                <div data-setup-folders>
                    <div data-setup-folder>
                        <input type="text" id="setup-library-folder" name="path" data-action-input="setup.library-folder-typed" data-action-change="setup.library-folder-chosen">
                        <button type="button" data-action="setup.remove-library-folder" hidden>Remove This Folder</button>
                        <span id="setup-library-check" data-setup-folder-check></span>
                    </div>
                </div>
                <button type="button" id="add-folder" data-action="setup.add-library-folder">Add Another Folder</button>
            </form>
            <template id="setup-library-folder-template">
                <div data-setup-folder>
                    <input type="text" name="path" data-action-input="setup.library-folder-typed" data-action-change="setup.library-folder-chosen">
                    <button type="button" data-action="setup.remove-library-folder">Remove This Folder</button>
                    <span data-setup-folder-check></span>
                </div>
            </template>
            <div id="setup-library-message"></div>
            <button type="button" id="cancel" data-action="setup.close-library">Cancel</button>
            <h2 id="setup-library-modal-title">Add Library</h2>
            <button type="button" id="save-library" data-action="setup.save-library" data-setup-library-save><i></i> Add Library</button>
        </div>
        <button type="button" id="commit" data-action="setup.commit">Next</button>`;
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

/**
 * A Default View control of three of its choices, as LibraryDefaultViewControl draws it.
 *
 * @param {string} prefix @param {string} checked @param {string} attribute @param {string} [name]
 */
function views(prefix, checked, attribute, name = prefix) {
    return ['last_used', 'flat', 'folder'].map((view) => `<input type="radio" id="${prefix}-${view}" name="${name}" value="${view}"${view === checked ? ' checked' : ''} ${attribute}><label for="${prefix}-${view}">${view}</label>`).join('');
}

/** @param {string} id @param {string} value */
function type(id, value) {
    const input = /** @type {HTMLInputElement} */ (document.getElementById(id));
    input.value = value;
    input.dispatchEvent(new Event('input', {bubbles: true}));
}

/** The folder check's answer, as the server draws it. */
const counted = '<span class="setup-path__icon is-ok"><i></i></span><span class="setup-path__meta">79 files</span>';
const refused = '<span class="setup-path__icon is-refused"><i></i></span><span class="setup-path__meta is-refused">This folder overlaps /srv, which the library Media holds.</span>';

/**
 * Writes a folder into a box as the folder picker does, with an input and then a change.
 *
 * @param {HTMLInputElement} input @param {string} value
 */
function choose(input, value) {
    input.value = value;
    input.dispatchEvent(new Event('input', {bubbles: true}));
    input.dispatchEvent(new Event('change', {bubbles: true}));
}

/** A folder check that answers only when the test says so. */
function pendingCheck() {
    /** @type {(html: string) => void} */
    let answer = () => {};
    postForm.mockImplementationOnce(() => new Promise((resolve) => {
        answer = (html) => resolve({ok: true, text: async () => html});
    }));
    return (html) => answer(html);
}

/** The folder rows of the dialog. */
const folderBoxes = () => /** @type {HTMLInputElement[]} */ (Array.from(document.querySelectorAll('#setup-library-form [data-setup-folder] input[name="path"]')));

/** Opens the dialog, fills it with Films at /srv/films, lets the check answer `answer`, and presses its Add Library. */
async function addFilms(answer) {
    document.getElementById('add').click();
    await fillFilms(answer);
}

/** Fills the open dialog with Films at /srv/films, lets the check answer `answer`, and presses its Add Library. */
async function fillFilms(answer) {
    type('setup-library-name', ' Films ');
    postForm.mockResolvedValue({ok: true, text: async () => answer});
    choose(/** @type {HTMLInputElement} */ (document.getElementById('setup-library-folder')), '/srv/films');
    await flush();
    document.getElementById('save-library').click();
    await flush();
}

describe("the Libraries step's Add Library dialog", () => {
    beforeEach(() => {
        postForm.mockReset();
        toastSuccess.mockReset();
        forgetFolderChecks();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('opens over the step, and Cancel closes it without posting', () => {
        renderWithDialog();

        document.getElementById('add').click();
        expect(document.getElementById('setup-library-modal').hidden).toBe(false);

        document.getElementById('cancel').click();
        expect(document.getElementById('setup-library-modal').hidden).toBe(true);
        expect(postForm).not.toHaveBeenCalled();
    });

    it('asks for the name and the folder before it posts anything', async () => {
        renderWithDialog();
        document.getElementById('add').click();

        document.getElementById('save-library').click();
        await flush();

        expect(postForm).not.toHaveBeenCalled();
        expect(document.getElementById('setup-library-message').textContent).toBe('Enter a name for the library.');

        type('setup-library-name', 'Films');
        document.getElementById('save-library').click();
        await flush();

        expect(postForm).not.toHaveBeenCalled();
        expect(document.getElementById('setup-library-message').textContent).toBe('Enter the full path of the folder that holds the library.');
    });

    it('checks the folder, then adds the library as a checked card that the step creates, without creating it now', async () => {
        renderWithDialog();
        let changes = 0;
        document.getElementById('form').addEventListener('change', () => changes++);

        await addFilms(counted);

        expect(postForm).toHaveBeenCalledTimes(1);
        const [url, fields] = postForm.mock.calls[0];
        expect(url).toBe('/setup/libraries/folder');
        expect([fields.get('path'), fields.get('new')]).toEqual(['/srv/films', '1']);
        expect(document.getElementById('setup-library-modal').hidden).toBe(true);
        expect(document.querySelector('[data-setup-added]').hidden).toBe(false);
        const card = document.querySelector('[data-setup-added-list] [data-setup-added-library]');
        const box = /** @type {HTMLInputElement} */ (card.querySelector('input[name="library[]"]'));
        expect(box.checked).toBe(true);
        expect(JSON.parse(box.value)).toEqual({name: 'Films', default_view: 'folder', paths: [{
            key: 'new', folder: '', local: '/srv/films', media_type: 'series', manager: '', servers: [], mapping: '',
        }]});
        const view = /** @type {HTMLInputElement} */ (card.querySelector('input[data-setup-view]:checked'));
        expect([view.value, view.name, view.nextElementSibling.getAttribute('for')]).toEqual(['folder', box.id + '-view', box.id + '-view-folder']);
        expect(card.querySelector('label').getAttribute('for')).toBe(box.id);
        expect([card.querySelector('[data-setup-added-name]').textContent, card.querySelector('[data-setup-added-kind]').textContent, card.querySelector('[data-setup-added-folder]').textContent])
            .toEqual(['Films', 'Series', '/srv/films']);
        expect(card.querySelector('[data-setup-added-check]').textContent).toBe('79 files');
        expect(document.getElementById('commit').textContent).toBe('Add 1 Library');
        expect(changes).toBe(1);
    });

    it('lets the person uncheck or remove a library the dialog added', async () => {
        renderWithDialog();
        await addFilms(counted);
        const card = document.querySelector('[data-setup-added-library]');
        const box = /** @type {HTMLInputElement} */ (card.querySelector('input[name="library[]"]'));

        box.checked = false;
        box.dispatchEvent(new Event('change', {bubbles: true}));
        expect(document.getElementById('commit').textContent).toBe('Next');

        /** @type {HTMLElement} */ (card.querySelector('[data-action="setup.remove-added-library"]')).click();
        expect(document.querySelector('[data-setup-added-library]')).toBeNull();
        expect(document.querySelector('[data-setup-added]').hidden).toBe(true);
    });

    it('stays open and says why when the folder check refuses the folder', async () => {
        renderWithDialog();

        await addFilms(refused);

        expect(document.getElementById('setup-library-modal').hidden).toBe(false);
        expect(document.getElementById('setup-library-message').textContent).toBe('This folder overlaps /srv, which the library Media holds.');
        expect(document.querySelector('[data-setup-added-library]')).toBeNull();
    });

    it('says that Tabularr counts the files the moment a folder is in its box, and shows the count when it lands', async () => {
        renderWithDialog();
        document.getElementById('add').click();
        const answer = pendingCheck();

        choose(folderBoxes()[0], '/srv/films');

        const line = document.getElementById('setup-library-check');
        expect(line.textContent).toBe('Counting files');
        expect(line.querySelector('.spinner')).not.toBeNull();
        expect(postForm).toHaveBeenCalledTimes(1);

        answer(counted);
        await flush();
        expect(line.textContent).toBe('79 files');
    });

    it('waits for typing to rest before it asks, while the line already says it counts', async () => {
        vi.useFakeTimers();
        try {
            renderWithDialog();
            document.getElementById('add').click();
            pendingCheck();

            type('setup-library-folder', '/srv/fi');
            type('setup-library-folder', '/srv/films');
            expect(document.getElementById('setup-library-check').textContent).toBe('Counting files');
            expect(postForm).not.toHaveBeenCalled();

            vi.advanceTimersByTime(500);
            expect(postForm).toHaveBeenCalledTimes(1);
            expect(postForm.mock.calls[0][1].get('path')).toBe('/srv/films');
        } finally {
            vi.useRealTimers();
        }
    });

    it('adds the library at once while the count runs, and the count lands on the card', async () => {
        renderWithDialog();
        document.getElementById('add').click();
        type('setup-library-name', 'Films');
        const answer = pendingCheck();
        choose(folderBoxes()[0], '/srv/films');

        document.getElementById('save-library').click();

        expect(document.getElementById('setup-library-modal').hidden).toBe(true);
        const card = document.querySelector('[data-setup-added-library]');
        expect(card.querySelector('[data-setup-added-check]').textContent).toBe('Counting files');
        expect(postForm).toHaveBeenCalledTimes(1);

        answer(counted);
        await flush();
        expect(card.querySelector('[data-setup-added-check]').textContent).toBe('79 files');
        expect(/** @type {HTMLInputElement} */ (card.querySelector('input[name="library[]"]')).checked).toBe(true);
    });

    it('unchecks a card whose folder the check refuses after it was added, and says why on its line', async () => {
        renderWithDialog();
        document.getElementById('add').click();
        type('setup-library-name', 'Films');
        const answer = pendingCheck();
        choose(folderBoxes()[0], '/srv/films');
        document.getElementById('save-library').click();
        expect(document.getElementById('commit').textContent).toBe('Add 1 Library');

        answer(refused);
        await flush();

        const card = document.querySelector('[data-setup-added-library]');
        expect(/** @type {HTMLInputElement} */ (card.querySelector('input[name="library[]"]')).checked).toBe(false);
        expect(card.querySelector('[data-setup-added-check]').textContent).toBe('This folder overlaps /srv, which the library Media holds.');
        expect(document.getElementById('commit').textContent).toBe('Next');
    });

    it('adds a library of two folders, each with its own check, and the card lists both', async () => {
        renderWithDialog();
        document.getElementById('add').click();
        type('setup-library-name', 'Films');
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-action="setup.remove-library-folder"]')).hidden).toBe(true);
        postForm.mockResolvedValue({ok: true, text: async () => counted});

        choose(folderBoxes()[0], '/srv/films');
        document.getElementById('add-folder').click();
        expect(folderBoxes()).toHaveLength(2);
        expect(folderBoxes()[1].getAttribute('aria-label')).toBe('Folder 2');
        expect(Array.from(document.querySelectorAll('[data-action="setup.remove-library-folder"]')).map((button) => /** @type {HTMLElement} */ (button).hidden)).toEqual([false, false]);
        choose(folderBoxes()[1], '/mnt/more films');
        await flush();
        document.getElementById('save-library').click();
        await flush();

        expect(postForm.mock.calls.map(([, fields]) => fields.get('path'))).toEqual(['/srv/films', '/mnt/more films']);
        const card = document.querySelector('[data-setup-added-library]');
        expect(JSON.parse(/** @type {HTMLInputElement} */ (card.querySelector('input[name="library[]"]')).value).paths.map((path) => path.local)).toEqual(['/srv/films', '/mnt/more films']);
        expect(Array.from(card.querySelectorAll('[data-setup-added-folders] li')).map((line) => line.textContent)).toEqual(['/srv/films79 files', '/mnt/more films79 files']);
    });

    it('refuses the same folder listed twice', async () => {
        renderWithDialog();
        document.getElementById('add').click();
        type('setup-library-name', 'Films');
        postForm.mockResolvedValue({ok: true, text: async () => counted});
        choose(folderBoxes()[0], '/srv/films');
        document.getElementById('add-folder').click();
        choose(folderBoxes()[1], '/srv/films');
        await flush();

        document.getElementById('save-library').click();

        expect(document.getElementById('setup-library-message').textContent).toBe('The same folder is listed twice. Remove one of them.');
        expect(document.querySelector('[data-setup-added-library]')).toBeNull();
    });

    it('takes a folder out with its Remove, and the first box keeps the Folder label', async () => {
        renderWithDialog();
        document.getElementById('add').click();
        postForm.mockResolvedValue({ok: true, text: async () => counted});
        choose(folderBoxes()[0], '/srv/films');
        document.getElementById('add-folder').click();
        choose(folderBoxes()[1], '/mnt/more');
        await flush();

        /** @type {HTMLElement} */ (document.querySelectorAll('[data-action="setup.remove-library-folder"]')[0]).click();

        expect(folderBoxes().map((box) => box.value)).toEqual(['/mnt/more']);
        expect(folderBoxes()[0].id).toBe('setup-library-folder');
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-action="setup.remove-library-folder"]')).hidden).toBe(true);
        expect(document.getElementById('setup-library-check').textContent).toBe('79 files');
    });

    it('opens Edit filled in, and its save puts the card back in its place without counting again', async () => {
        renderWithDialog();
        await addFilms(counted);
        document.getElementById('add').click();
        type('setup-library-name', 'Shows');
        choose(folderBoxes()[0], '/srv/shows');
        await flush();
        document.getElementById('save-library').click();
        await flush();
        const asked = postForm.mock.calls.length;
        const films = /** @type {HTMLElement} */ (document.querySelector('[data-setup-added-library]'));

        /** @type {HTMLElement} */ (films.querySelector('[data-action="setup.edit-added-library"]')).click();

        expect(document.getElementById('setup-library-modal').hidden).toBe(false);
        expect(document.getElementById('setup-library-modal-title').textContent).toBe('Edit Library');
        expect(document.getElementById('save-library').textContent).toBe(' Save Library');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('setup-library-name')).value).toBe('Films');
        expect(folderBoxes().map((box) => box.value)).toEqual(['/srv/films']);
        expect(document.getElementById('setup-library-check').textContent).toBe('79 files');

        const kind = /** @type {HTMLInputElement} */ (document.querySelector('#setup-library-form [name="media_type"]'));
        kind.value = 'movie';
        kind.dispatchEvent(new Event('change', {bubbles: true}));
        document.getElementById('add-folder').click();
        choose(folderBoxes()[1], '/srv/shows');
        await flush();
        document.getElementById('save-library').click();

        const cards = Array.from(document.querySelectorAll('[data-setup-added-library]'));
        expect(cards.map((card) => card.querySelector('[data-setup-added-name]').textContent)).toEqual(['Films', 'Shows']);
        const plan = JSON.parse(/** @type {HTMLInputElement} */ (cards[0].querySelector('input[name="library[]"]')).value);
        expect([plan.paths.map((path) => [path.local, path.media_type]), plan.default_view]).toEqual([[['/srv/films', 'movie'], ['/srv/shows', 'movie']], 'flat']);
        expect(cards[0].querySelector('[data-setup-added-kind]').textContent).toBe('Movies');
        expect(postForm.mock.calls.length).toBe(asked);
        expect(document.activeElement).toBe(cards[0].querySelector('[data-action="setup.edit-added-library"]'));

        document.getElementById('add').click();
        expect(document.getElementById('setup-library-modal-title').textContent).toBe('Add Library');
        expect(folderBoxes().map((box) => box.value)).toEqual(['']);
    });
});

describe("the Libraries step's Default View", () => {
    beforeEach(() => {
        postForm.mockReset();
        forgetFolderChecks();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('chooses the view of the media type the dialog holds, which the person can change before adding', async () => {
        renderWithDialog();
        document.getElementById('add').click();
        const kind = /** @type {HTMLInputElement} */ (document.querySelector('#setup-library-form [name="media_type"]'));
        const chosen = () => /** @type {HTMLInputElement} */ (document.querySelector('#setup-library-form [name="default_view"]:checked'))?.value;

        kind.value = 'unknown';
        kind.dispatchEvent(new Event('change', {bubbles: true}));
        expect(chosen()).toBe('last_used');

        kind.value = 'movie';
        kind.dispatchEvent(new Event('change', {bubbles: true}));
        expect(chosen()).toBe('flat');

        /** @type {HTMLInputElement} */ (document.getElementById('setup-library-view-folder')).checked = true;
        await fillFilms(counted);

        const box = /** @type {HTMLInputElement} */ (document.querySelector('[data-setup-added-library] input[name="library[]"]'));
        expect(JSON.parse(box.value).default_view).toBe('folder');
    });

    it("writes the view a person chooses on a card into the plan the card's checkbox posts", async () => {
        renderWithDialog();
        await addFilms(counted);
        const card = document.querySelector('[data-setup-added-library]');
        const flat = /** @type {HTMLInputElement} */ (card.querySelector('input[data-setup-view][value="flat"]'));

        flat.checked = true;
        flat.dispatchEvent(new Event('change', {bubbles: true}));

        const box = /** @type {HTMLInputElement} */ (card.querySelector('input[name="library[]"]'));
        expect(JSON.parse(box.value).default_view).toBe('flat');
    });
});
