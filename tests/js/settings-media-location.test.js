/**
 * Tests for settings-media-location.js: the Change Location dialog and the path
 * dialog's question about moved files.
 *
 * Mirrors: web/assets/js/app/settings-media-location.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

const requestJson = vi.fn();
const confirmAsk = vi.fn();

vi.mock('app/json-request', () => ({requestJson: (...args) => requestJson(...args)}));
vi.mock('app/confirm', () => ({confirmAsk: (...args) => confirmAsk(...args)}));
vi.mock('app/toast', () => ({toast: {info: vi.fn(), error: vi.fn(), success: vi.fn(), warning: vi.fn()}}));
vi.mock('app/settings-editor-core', () => ({
    openModal: vi.fn((modal) => {
        modal.hidden = false;
    }),
    closeModal: vi.fn((modal) => {
        modal.hidden = true;
    }),
    wireModalBackdropClose: vi.fn(),
    setModalMessageEl: vi.fn((el, message) => {
        if (el) {
            el.textContent = message;
        }
    }),
}));

const DIALOG = `
    <div id="media-location-modal" hidden>
        <h2 id="media-location-modal-title">Change Location for All Libraries</h2>
        <ol class="step-progress">
            <li class="step-progress-step is-active" data-step="1"><span>1</span> Locations</li>
            <li class="step-progress-step" data-step="2"><span>2</span> Review</li>
        </ol>
        <div id="media-location-step-locations">
            <form id="media-location-form">
                <input type="hidden" id="media-location-library" name="library_id" value="0">
                <input id="media-location-old" name="old_prefix" value="/srv/library/media" data-suggested="/srv/library/media">
                <input id="media-location-new" name="new_prefix">
            </form>
        </div>
        <div id="media-location-preview"></div>
        <button id="back-media-location-btn" type="button" hidden>Back</button>
        <span id="media-location-message"></span>
        <button id="close-media-location-modal" type="button"></button>
        <button id="cancel-media-location-modal" type="button"></button>
        <button id="next-media-location-btn" type="submit" form="media-location-form">Next</button>
        <button id="run-media-location-btn" type="button" hidden>Update Paths</button>
    </div>
    <form id="path-form">
        <input id="path-orig" value="">
        <input id="path-input" value="">
        <input id="path-location-choice" value="">
    </form>
`;

const READY = '<div class="media-location-preview"><div hidden data-media-location-ready data-old-prefix="/srv/library/media" data-new-prefix="Z:"></div></div>';

/** @type {typeof import('app/settings-media-location')} */
let mod;
/** @type {ReturnType<typeof vi.fn>} */
let submit;
/** @type {ReturnType<typeof vi.fn>} */
let beforeRepoint;
/** @type {ReturnType<typeof vi.fn>} */
let onMoved;

function el(id) {
    return /** @type {any} */ (document.getElementById(id));
}

/** The step the strip marks active. */
function activeStep() {
    return document.querySelector('.step-progress-step.is-active')?.getAttribute('data-step');
}

/** Whether the dialog shows Locations: the fields and Next, with no Back or Update Paths. */
function onLocations() {
    return activeStep() === '1' && !el('media-location-step-locations').hidden && !el('next-media-location-btn').hidden
        && el('back-media-location-btn').hidden && el('run-media-location-btn').hidden;
}

/** Whether the dialog shows Review: Back and Update Paths, with the fields and Next hidden. */
function onReview() {
    return activeStep() === '2' && el('media-location-step-locations').hidden && el('next-media-location-btn').hidden
        && !el('back-media-location-btn').hidden && !el('run-media-location-btn').hidden && !el('run-media-location-btn').disabled;
}

/** Fires the afterRequest HTMX sends on the form once a preview is swapped in. */
function previewArrives(html, successful = true) {
    el('media-location-preview').innerHTML = html;
    el('media-location-form').dispatchEvent(new CustomEvent('htmx:afterRequest', {
        bubbles: true,
        detail: {elt: el('media-location-form'), successful},
    }));
}

/** Fires the htmx:confirm a path save sends, and returns the issueRequest spy. */
function savePath(orig, path) {
    el('path-orig').value = orig;
    el('path-input').value = path;
    const issueRequest = vi.fn();
    const event = new CustomEvent('htmx:confirm', {bubbles: true, cancelable: true, detail: {elt: el('path-form'), issueRequest}});
    el('path-form').dispatchEvent(event);
    return {issueRequest, prevented: event.defaultPrevented};
}

beforeEach(async () => {
    vi.resetModules();
    requestJson.mockReset();
    confirmAsk.mockReset();
    // A fresh body per test, so no listener an earlier test's module put on it survives.
    document.body.replaceWith(document.createElement('body'));
    document.body.innerHTML = DIALOG;
    submit = vi.fn();
    /** @type {any} */ (HTMLFormElement.prototype).requestSubmit = submit;
    mod = await import('app/settings-media-location');
    beforeRepoint = vi.fn();
    onMoved = vi.fn();
    mod.initMediaLocationDialog({beforeRepoint, onMoved});
});

afterEach(() => {
    document.body.innerHTML = '';
    vi.restoreAllMocks();
});

describe('Change Location dialog', () => {
    it('opens on Locations at the suggested location with nothing to run', () => {
        el('media-location-old').value = 'edited';
        mod.openMediaLocationDialog();

        expect(el('media-location-modal').hidden).toBe(false);
        expect(el('media-location-old').value).toBe('/srv/library/media');
        expect(el('media-location-new').value).toBe('');
        expect(onLocations()).toBe(true);
        expect(submit).not.toHaveBeenCalled();
    });

    it('stays on Locations with the refusal, and opens Review for a move that can run', () => {
        mod.openMediaLocationDialog();

        previewArrives('<div role="alert"><p>The paths cannot be updated</p></div>');
        expect(onLocations()).toBe(true);
        expect(el('media-location-preview').textContent).toContain('The paths cannot be updated');

        previewArrives(READY);
        expect(onReview()).toBe(true);
        expect(document.activeElement).toBe(el('run-media-location-btn'));
    });

    it('stays on Locations when the preview cannot be read', () => {
        mod.openMediaLocationDialog();

        previewArrives(READY, false);

        expect(onLocations()).toBe(true);
        expect(el('media-location-message').textContent).toBe('The preview could not be read.');
    });

    it('withdraws a refusal when either location is edited', () => {
        mod.openMediaLocationDialog();
        previewArrives('<div role="alert"><p>The paths cannot be updated</p></div>');

        el('media-location-new').dispatchEvent(new Event('input', {bubbles: true}));

        expect(el('media-location-preview').innerHTML).toBe('');
        expect(onLocations()).toBe(true);
    });

    it('goes back to Locations with the fields kept, by Back or by the strip', () => {
        mod.openMediaLocationDialog();
        el('media-location-new').value = 'Z:';
        previewArrives(READY);
        const locationsStep = document.querySelector('.step-progress-step[data-step="1"]');
        expect(locationsStep?.getAttribute('role')).toBe('button');

        el('back-media-location-btn').click();

        expect(onLocations()).toBe(true);
        expect(el('media-location-preview').innerHTML).toBe('');
        expect(el('media-location-new').value).toBe('Z:');
        expect(document.activeElement).toBe(el('media-location-new'));
        expect(locationsStep?.hasAttribute('role')).toBe(false);

        previewArrives(READY);
        locationsStep?.dispatchEvent(new MouseEvent('click', {bubbles: true}));
        expect(onLocations()).toBe(true);
    });

    it('checks at once when the path dialog opens it with both paths', () => {
        document.body.dispatchEvent(new CustomEvent('media-location-open', {detail: {old_prefix: '/media/TV', new_prefix: 'Z:/TV'}}));

        expect(el('media-location-old').value).toBe('/media/TV');
        expect(el('media-location-new').value).toBe('Z:/TV');
        expect(submit).toHaveBeenCalledTimes(1);
    });

    it('opens on Locations again after closing on Review', () => {
        mod.openMediaLocationDialog();
        previewArrives(READY);
        expect(onReview()).toBe(true);

        mod.openMediaLocationDialog();

        expect(onLocations()).toBe(true);
        expect(el('media-location-preview').innerHTML).toBe('');
    });

    it('queues the previewed move and draws the libraries again in place when its job completes', async () => {
        const reload = vi.fn();
        vi.spyOn(window, 'location', 'get').mockReturnValue(/** @type {any} */ ({reload}));
        requestJson.mockResolvedValue({ok: true, data: {ok: true, job_id: 42}, message: ''});
        mod.openMediaLocationDialog();
        previewArrives(READY);

        el('run-media-location-btn').click();
        await vi.waitFor(() => expect(el('media-location-modal').hidden).toBe(true));

        expect(requestJson).toHaveBeenCalledWith('/settings/libraries/media-location/move', {form: {old_prefix: '/srv/library/media', new_prefix: 'Z:', library_id: '0'}});
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: JSON.stringify({task_job_id: 7, status: 'completed'})}));
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: JSON.stringify({task_job_id: 42, status: 'running'})}));
        expect(reload).not.toHaveBeenCalled();
        expect(onMoved).not.toHaveBeenCalled();
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: JSON.stringify({task_job_id: 42, status: 'completed'})}));
        expect(onMoved).toHaveBeenCalledTimes(1);
        expect(reload).not.toHaveBeenCalled();
    });

    it('scopes the move to one library and names it in the title', async () => {
        requestJson.mockResolvedValue({ok: true, data: {ok: true, job_id: 43}, message: ''});
        mod.openMediaLocationDialog('/srv/library/media/Movies', undefined, {libraryId: '7', name: 'Movies'});

        expect(el('media-location-modal-title').textContent).toBe('Change Location: \u2068Movies\u2069');
        expect(el('media-location-library').value).toBe('7');
        expect(el('media-location-old').value).toBe('/srv/library/media/Movies');
        previewArrives('<div hidden data-media-location-ready data-old-prefix="/srv/library/media/Movies" data-new-prefix="Z:/Movies" data-library-id="7"></div>');
        el('run-media-location-btn').click();
        await vi.waitFor(() => expect(requestJson).toHaveBeenCalledWith('/settings/libraries/media-location/move', {form: {old_prefix: '/srv/library/media/Movies', new_prefix: 'Z:/Movies', library_id: '7'}}));

        mod.openMediaLocationDialog();
        expect(el('media-location-modal-title').textContent).toBe('Change Location for All Libraries');
        expect(el('media-location-library').value).toBe('0');
    });

    it('keeps the dialog open with the reason when the move cannot be queued', async () => {
        requestJson.mockResolvedValue({ok: false, data: null, message: 'The task is disabled.'});
        mod.openMediaLocationDialog();
        previewArrives(READY);

        el('run-media-location-btn').click();
        await vi.waitFor(() => expect(el('media-location-message').textContent).toBe('The task is disabled.'));

        expect(el('media-location-modal').hidden).toBe(false);
        expect(el('run-media-location-btn').disabled).toBe(false);
    });
});

describe('Path dialog question', () => {
    it('saves a new path without asking', () => {
        const {issueRequest, prevented} = savePath('', '/media/new');

        expect(prevented).toBe(false);
        expect(issueRequest).not.toHaveBeenCalled();
        expect(requestJson).not.toHaveBeenCalled();
    });

    it('saves at once when the old path holds no indexed file', async () => {
        requestJson.mockResolvedValue({ok: true, data: {ok: true, files: 0}, message: ''});

        const {issueRequest, prevented} = savePath('/media/old', '/media/new');
        await vi.waitFor(() => expect(issueRequest).toHaveBeenCalledWith(true));

        expect(prevented).toBe(true);
        expect(confirmAsk).not.toHaveBeenCalled();
        expect(el('path-location-choice').value).toBe('');
    });

    it.each([
        ['ok', 'move'],
        ['alt', 'keep'],
    ])('sends the answer %s as location_choice %s', async (choice, sent) => {
        requestJson.mockResolvedValue({ok: true, data: {ok: true, files: 1234, old_path: '/media/old', new_path: 'Z:/new'}, message: ''});
        confirmAsk.mockResolvedValue({choice, confirmed: choice === 'ok'});

        const {issueRequest} = savePath('/media/old', 'Z:\\new');
        await vi.waitFor(() => expect(issueRequest).toHaveBeenCalledWith(true));

        expect(requestJson).toHaveBeenCalledWith('/settings/libraries/media-location/files-left-behind', {form: {orig_path: '/media/old', path: 'Z:\\new'}});
        expect(confirmAsk.mock.calls[0][0].message).toContain('1,234 files');
        expect(el('path-location-choice').value).toBe(sent);
        expect(beforeRepoint).toHaveBeenCalledTimes(sent === 'move' ? 1 : 0);
    });

    it('saves nothing when the question is canceled', async () => {
        requestJson.mockResolvedValue({ok: true, data: {ok: true, files: 3}, message: ''});
        confirmAsk.mockResolvedValue({choice: 'cancel', confirmed: false});

        const {issueRequest} = savePath('/media/old', '/media/new');
        await vi.waitFor(() => expect(confirmAsk).toHaveBeenCalled());
        await Promise.resolve();

        expect(issueRequest).not.toHaveBeenCalled();
    });

    it('clears the answer once the save request ends', () => {
        el('path-location-choice').value = 'move';

        el('path-form').dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail: {elt: el('path-form')}}));

        expect(el('path-location-choice').value).toBe('');
    });
});
