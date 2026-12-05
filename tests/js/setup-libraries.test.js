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
import {commitLabel} from 'app/setup-libraries';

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
        <template id="setup-added-library-template" data-kinds='{"series":{"label":"Series","icon":"<i></i>"},"unknown":{"label":"Other","icon":""}}'>
            <div class="choice-card setup-lib" data-setup-library data-setup-added-library>
                <input type="checkbox" name="library[]" checked data-action-change="setup.library-check" data-setup-proposal>
                <label class="setup-lib__head"><span data-setup-added-icon></span><span data-setup-added-name></span><span data-setup-added-kind></span></label>
                <span><button type="button" data-action="setup.remove-added-library">Remove</button></span>
                <ul><li><span data-setup-added-folder></span><span data-setup-added-check></span></li></ul>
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
                <input type="text" id="setup-library-folder" name="path">
            </form>
            <span id="setup-library-check"></span>
            <div id="setup-library-message"></div>
            <button type="button" id="cancel" data-action="setup.close-library">Cancel</button>
            <button type="button" id="save-library" data-action="setup.save-library">Add Library</button>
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

/** Fills the dialog with Films at /srv/films and presses its Add Library, with the check answering `answer`. */
async function addFilms(answer) {
    document.getElementById('add').click();
    type('setup-library-name', ' Films ');
    type('setup-library-folder', '/srv/films');
    postForm.mockResolvedValue({ok: true, text: async () => answer});
    document.getElementById('save-library').click();
    await flush();
}

describe("the Libraries step's Add Library dialog", () => {
    beforeEach(() => {
        postForm.mockReset();
        toastSuccess.mockReset();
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
});

describe("the Libraries step's Default View", () => {
    beforeEach(() => {
        postForm.mockReset();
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
        await addFilms(counted);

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
