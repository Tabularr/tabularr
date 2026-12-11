/**
 * Tests for settings-editor-core.js. Slugify, normalizeConnectionFromServer,
 * setModalMessageEl, openModal, closeModal,
 * settleModalFormRequest, wireModalBackdropClose, showFolderState.
 *
 * Mirrors: web/assets/js/app/settings-editor-core.js
 */

import { describe, it, expect, vi } from 'vitest';
import {
    slugify,
    normalizeConnectionFromServer,
    setModalMessageEl,
    openModal,
    closeModal,
    settleModalFormRequest,
    wireModalBackdropClose,
    showFolderState,
} from 'app/settings-editor-core';

// slugify

describe('slugify()', () => {
    it('lowercases input', () => {
        expect(slugify('Hello World')).toBe('hello-world');
    });

    it('replaces spaces and special chars with hyphens', () => {
        expect(slugify('foo bar')).toBe('foo-bar');
        expect(slugify('foo!@#bar')).toBe('foo-bar');
    });

    it('preserves dots, underscores, and hyphens', () => {
        expect(slugify('my_file.name-v2')).toBe('my_file.name-v2');
    });

    it('strips leading and trailing hyphens', () => {
        expect(slugify('--hello--')).toBe('hello');
    });

    it('trims whitespace', () => {
        expect(slugify('  hello world  ')).toBe('hello-world');
    });

    it('returns empty string for empty input', () => {
        expect(slugify('')).toBe('');
    });

    it('handles null gracefully', () => {
        expect(slugify(null)).toBe('');
    });

    it('handles numbers', () => {
        expect(slugify('Test 123')).toBe('test-123');
        expect(slugify(42)).toBe('42');
    });

    it('collapses consecutive special chars into single hyphen', () => {
        expect(slugify('a!!!b')).toBe('a-b');
        expect(slugify('a   b')).toBe('a-b');
    });
});

// normalizeConnectionFromServer

describe('normalizeConnectionFromServer()', () => {
    it('normalizes a minimal connection object', () => {
        const result = normalizeConnectionFromServer({ id: 1, name: 'My Sonarr' });
        expect(result.id).toBe('1');
        expect(result.name).toBe('My Sonarr');
        expect(result.type).toBe('sonarr');
    });

    it('omits port for sonarr', () => {
        const result = normalizeConnectionFromServer({ type: 'sonarr' });
        expect(result).not.toHaveProperty('port');
    });

    it('omits port for radarr', () => {
        const result = normalizeConnectionFromServer({ type: 'radarr' });
        expect(result).not.toHaveProperty('port');
    });

    it('omits port for tdarr', () => {
        const result = normalizeConnectionFromServer({ type: 'tdarr' });
        expect(result).not.toHaveProperty('port');
    });

    it('omits an explicit port', () => {
        const result = normalizeConnectionFromServer({ type: 'sonarr', port: 9999 });
        expect(result).not.toHaveProperty('port');
    });

    it('defaults type to sonarr when missing', () => {
        const result = normalizeConnectionFromServer({});
        expect(result.type).toBe('sonarr');
    });

    it('coerces id and name to strings', () => {
        const result = normalizeConnectionFromServer({ id: 42, name: 123 });
        expect(result.id).toBe('42');
        expect(result.name).toBe('123');
    });

    it('falls back name to id when name is missing', () => {
        const result = normalizeConnectionFromServer({ id: 7 });
        expect(result.name).toBe('7');
    });

    it('coerces enabled to boolean', () => {
        expect(normalizeConnectionFromServer({ enabled: 1 }).enabled).toBe(true);
        expect(normalizeConnectionFromServer({ enabled: 0 }).enabled).toBe(false);
        expect(normalizeConnectionFromServer({}).enabled).toBe(false);
    });

    it('coerces ssl to boolean', () => {
        expect(normalizeConnectionFromServer({ ssl: 'true' }).ssl).toBe(true);
        expect(normalizeConnectionFromServer({}).ssl).toBe(false);
    });

    it('returns empty string defaults for address, base_url, web_url', () => {
        const result = normalizeConnectionFromServer({});
        expect(result.address).toBe('');
        expect(result.base_url).toBe('');
        expect(result.web_url).toBe('');
    });

    it('carries no api_key even when the server object holds one', () => {
        expect(normalizeConnectionFromServer({api_key: 'stored-key'})).not.toHaveProperty('api_key');
    });

    it('preserves expected_media_type when set', () => {
        const result = normalizeConnectionFromServer({ expected_media_type: 'movie' });
        expect(result.expected_media_type).toBe('movie');
    });

    it('defaults expected_media_type to null', () => {
        const result = normalizeConnectionFromServer({});
        expect(result.expected_media_type).toBeNull();
    });

    it('carries media_server only when the server sent true', () => {
        expect(normalizeConnectionFromServer({ media_server: true }).media_server).toBe(true);
        expect(normalizeConnectionFromServer({ media_server: false }).media_server).toBe(false);
        expect(normalizeConnectionFromServer({ type: 'plex' }).media_server).toBe(false);
    });

    it('handles null input gracefully', () => {
        const result = normalizeConnectionFromServer(null);
        expect(result.id).toBe('');
        expect(result.name).toBe('');
        expect(result.type).toBe('sonarr');
    });
});

// setModalMessageEl

describe('setModalMessageEl()', () => {
    it('writes a success line with its icon', () => {
        const el = document.createElement('div');
        setModalMessageEl(el, 'Saved.', 'success');
        expect(el.textContent).toBe('Saved.');
        expect(el.className).toBe('inline-status inline-status--success');
        expect(el.querySelector('.inline-status__icon')).not.toBeNull();
    });

    it('treats an empty state as an error', () => {
        const el = document.createElement('div');
        setModalMessageEl(el, 'hello', '');
        expect(el.className).toBe('inline-status inline-status--error');
    });

    it('writes a pending line in the neutral tone', () => {
        const el = document.createElement('div');
        setModalMessageEl(el, 'Testing connection…', 'pending');
        expect(el.className).toBe('inline-status');
        expect(el.querySelector('.inline-status__icon')).toBeNull();
    });

    it('an empty message empties the line and drops its tone', () => {
        const el = document.createElement('div');
        setModalMessageEl(el, 'old error', 'error');
        setModalMessageEl(el, '', '');
        expect(el.innerHTML).toBe('');
        expect(el.className).toBe('inline-status');
    });

    it('tolerates a null element', () => {
        expect(() => setModalMessageEl(null, 'msg', 'error')).not.toThrow();
    });
});

// modal visibility

describe('openModal()', () => {
    it('reopens a modal after a legacy close left inline display none behind', () => {
        const modal = document.createElement('div');
        modal.hidden = true;
        modal.style.display = 'none';

        openModal(modal);

        expect(modal.hidden).toBe(false);
        expect(modal.style.display).toBe('');
    });
});

describe('closeModal()', () => {
    it('sets the shared hidden state and removes conflicting inline display state', () => {
        const modal = document.createElement('div');
        modal.style.display = 'flex';

        closeModal(modal);

        expect(modal.hidden).toBe(true);
        expect(modal.style.display).toBe('');
    });
});

// settleModalFormRequest

describe('settleModalFormRequest()', () => {
    /**
     * The path dialog as the page renders it: a form that saves, holding an
     * input that runs its own live existence probe on every keystroke.
     *
     * @returns {{form: HTMLFormElement, probe: HTMLInputElement, modal: HTMLElement, message: HTMLElement}}
     */
    function buildPathDialog() {
        document.body.innerHTML = `
            <div id="path-modal" hidden>
                <form id="path-form">
                    <input id="path-input" type="text">
                </form>
                <div id="path-modal-message" class="inline-status"></div>
            </div>
        `;
        const modal = /** @type {HTMLElement} */ (document.getElementById('path-modal'));
        modal.hidden = false;
        return {
            form: /** @type {HTMLFormElement} */ (document.getElementById('path-form')),
            probe: /** @type {HTMLInputElement} */ (document.getElementById('path-input')),
            modal,
            message: /** @type {HTMLElement} */ (document.getElementById('path-modal-message')),
        };
    }

    /**
     * Dispatch htmx's afterRequest the way htmx does: on the element that issued
     * the request, bubbling, with that element named in detail.elt.
     *
     * @param {Element} elt
     * @param {{successful: boolean, responseText?: string}} outcome
     */
    function fireAfterRequest(elt, outcome) {
        elt.dispatchEvent(new CustomEvent('htmx:afterRequest', {
            bubbles: true,
            detail: {
                elt,
                successful: outcome.successful,
                xhr: {responseText: outcome.responseText ?? ''},
            },
        }));
    }

    it('leaves the dialog open when a nested field reports its own request', () => {
        const {form, probe, modal} = buildPathDialog();
        form.addEventListener('htmx:afterRequest', (event) => {
            settleModalFormRequest(event, 'path-form', 'path-modal', 'path-modal-message');
        });

        // The Path field's existence probe. One per keystroke, each a clean 200.
        // htmx events bubble, so this reaches the form's handler too; treating it
        // as the save closed the dialog while the user was still typing.
        fireAfterRequest(probe, {successful: true});

        expect(modal.hidden).toBe(false);
    });

    it('closes the dialog and clears the message on the form\'s own success', () => {
        const {form, modal, message} = buildPathDialog();
        message.textContent = 'previous error';

        const settled = settleModalFormRequest(
            makeEvent(form, {successful: true}),
            'path-form',
            'path-modal',
            'path-modal-message',
        );

        expect(settled).toBe(true);
        expect(modal.hidden).toBe(true);
        expect(message.innerHTML).toBe('');
    });

    it('reports the success and leaves the dialog open for a second step when asked to', () => {
        const {form, modal, message} = buildPathDialog();
        message.textContent = 'previous error';

        const settled = settleModalFormRequest(
            makeEvent(form, {successful: true}),
            'path-form',
            'path-modal',
            'path-modal-message',
            true,
        );

        expect(settled).toBe(true);
        expect(modal.hidden).toBe(false);
        expect(message.innerHTML).toBe('');
    });

    it("reports the server's error and keeps the dialog open on failure", () => {
        const {form, modal, message} = buildPathDialog();

        const settled = settleModalFormRequest(
            makeEvent(form, {successful: false, responseText: '{"error":"Path already covered"}'}),
            'path-form',
            'path-modal',
            'path-modal-message',
        );

        expect(settled).toBe(false);
        expect(modal.hidden).toBe(false);
        expect(message.textContent).toBe('Path already covered');
        expect(message.className).toBe('inline-status inline-status--error');
    });

    it('recognizes a form that owns a control named "id"', () => {
        // The library, connection and schedule forms all post an `id` field, and a
        // form exposes its named controls as its own properties. So `form.id` is
        // that input, not the string. Matching on the property closes no dialog at
        // all.
        document.body.innerHTML = `
            <div id="library-modal" hidden>
                <form id="library-form">
                    <input name="id" value="movies">
                </form>
                <div id="library-modal-message" class="inline-status"></div>
            </div>
        `;
        const form = /** @type {HTMLFormElement} */ (document.getElementById('library-form'));
        const modal = /** @type {HTMLElement} */ (document.getElementById('library-modal'));
        modal.hidden = false;

        const settled = settleModalFormRequest(
            makeEvent(form, {successful: true}),
            'library-form',
            'library-modal',
            'library-modal-message',
        );

        expect(settled).toBe(true);
        expect(modal.hidden).toBe(true);
    });

    it('still says something when the failure carries no JSON body', () => {
        const {form, message} = buildPathDialog();

        settleModalFormRequest(
            makeEvent(form, {successful: false, responseText: '<html>fatal</html>'}),
            'path-form',
            'path-modal',
            'path-modal-message',
        );

        // Silence here used to make a failed save look like nothing happened.
        expect(message.textContent).toBe('Save failed');
        expect(message.className).toBe('inline-status inline-status--error');
    });

    /**
     * A non-dispatched event object carrying htmx's detail, for the cases that
     * only exercise the handler body.
     *
     * @param {Element} elt
     * @param {{successful: boolean, responseText?: string}} outcome
     * @returns {Event}
     */
    function makeEvent(elt, outcome) {
        return /** @type {Event} */ (/** @type {unknown} */ ({
            target: elt,
            detail: {
                elt,
                successful: outcome.successful,
                xhr: {responseText: outcome.responseText ?? '', status: outcome.status},
            },
        }));
    }

    /**
     * A refusal the line beside a field already says, which the answer names with `field`, is
     * said once: the dialog's own line stays empty, the field takes the focus, and the field is
     * told, so its line checks the value again.
     */
    it('leaves a refusal the field already says to the field', () => {
        const {form, probe, message} = buildPathDialog();
        probe.name = 'path';
        probe.dataset.fieldSaysRefusal = '';
        message.textContent = 'previous error';
        let told = 0;
        probe.addEventListener('field-refused', () => told++);

        const settled = settleModalFormRequest(
            makeEvent(form, {successful: false, status: 400, responseText: JSON.stringify({ok: false, error: 'The folder does not exist.', field: 'path'})}),
            'path-form',
            'path-modal',
            'path-modal-message',
        );

        expect(settled).toBe(false);
        expect(message.textContent).toBe('');
        expect(document.activeElement).toBe(probe);
        expect(told).toBe(1);
    });

    it('says a refusal itself when the field it names is not in the form', () => {
        const {form, message} = buildPathDialog();

        settleModalFormRequest(
            makeEvent(form, {successful: false, status: 400, responseText: JSON.stringify({ok: false, error: 'Library is required.', field: 'library'})}),
            'path-form',
            'path-modal',
            'path-modal-message',
        );

        expect(message.textContent).toContain('Library is required.');
    });

    /** The connection dialog marks Display Name itself and keeps its own line, so a field without the marker leaves the refusal here. */
    it('says a refusal itself when the field it names does not say refusals', () => {
        const {form, probe, message} = buildPathDialog();
        probe.name = 'name';

        settleModalFormRequest(
            makeEvent(form, {successful: false, status: 409, responseText: JSON.stringify({ok: false, error: 'Choose another name.', field: 'name'})}),
            'path-form',
            'path-modal',
            'path-modal-message',
        );

        expect(message.textContent).toContain('Choose another name.');
    });

    it('treats an HTTP 2xx with no successful flag as a save, not a failure flash', () => {
        // HTMX's hx-on handler has been seen without detail.successful even on
        // a 200, which used to paint "Save failed" for a frame and then close.
        const {form, modal, message} = buildPathDialog();

        const settled = settleModalFormRequest(
            makeEvent(form, {successful: undefined, status: 200}),
            'path-form',
            'path-modal',
            'path-modal-message',
        );

        expect(settled).toBe(true);
        expect(modal.hidden).toBe(true);
        expect(message.textContent).toBe('');
    });
});

// wireModalBackdropClose

describe('wireModalBackdropClose()', () => {
    it('calls onClose when mousedown and mouseup target the modal', () => {
        const modal = document.createElement('div');
        const onClose = vi.fn();

        wireModalBackdropClose(modal, onClose);

        const mousedown = new MouseEvent('mousedown', { bubbles: true });
        const mouseup = new MouseEvent('mouseup', { bubbles: true });

        // Both events on the modal element itself
        Object.defineProperty(mousedown, 'target', { value: modal });
        Object.defineProperty(mouseup, 'target', { value: modal });

        modal.dispatchEvent(mousedown);
        modal.dispatchEvent(mouseup);

        expect(onClose).toHaveBeenCalledTimes(1);
    });

    it('does not call onClose when targets differ', () => {
        const modal = document.createElement('div');
        const child = document.createElement('div');
        modal.appendChild(child);
        const onClose = vi.fn();

        wireModalBackdropClose(modal, onClose);

        const mousedown = new MouseEvent('mousedown', { bubbles: true });
        const mouseup = new MouseEvent('mouseup', { bubbles: true });

        Object.defineProperty(mousedown, 'target', { value: modal });
        Object.defineProperty(mouseup, 'target', { value: child });

        modal.dispatchEvent(mousedown);
        modal.dispatchEvent(mouseup);

        expect(onClose).not.toHaveBeenCalled();
    });

    it('does not call onClose when mousedown is on child', () => {
        const modal = document.createElement('div');
        const child = document.createElement('div');
        modal.appendChild(child);
        const onClose = vi.fn();

        wireModalBackdropClose(modal, onClose);

        const mousedown = new MouseEvent('mousedown', { bubbles: true });
        const mouseup = new MouseEvent('mouseup', { bubbles: true });

        Object.defineProperty(mousedown, 'target', { value: child });
        Object.defineProperty(mouseup, 'target', { value: modal });

        modal.dispatchEvent(mousedown);
        modal.dispatchEvent(mouseup);

        expect(onClose).not.toHaveBeenCalled();
    });
});

// showFolderState

describe('showFolderState()', () => {
    function metaElement() {
        const meta = document.createElement('span');
        meta.className = 'choice-card__meta';
        meta.hidden = true;
        return meta;
    }

    it.each([
        ['holds', 'Found', 'state-dot', true, false],
        ['holds part', 'Partly found', 'state-dot', true, false],
        ['holds none', 'Not found', 'state-dot state-dot--muted', false, false],
        ['unknown', 'Not reachable', 'state-dot state-dot--warning', false, true],
    ])('draws %s as a toned answer behind a state dot', (state, text, dotClass, success, warning) => {
        const meta = metaElement();

        expect(showFolderState(meta, state)).toBe(true);

        expect(meta.hidden).toBe(false);
        expect(meta.dataset.folderState).toBe(state);
        expect(meta.textContent).toBe(text);
        expect(meta.dataset.tooltip).not.toBe('');
        expect(meta.firstElementChild.className).toBe(dotClass);
        expect(meta.firstElementChild.getAttribute('aria-hidden')).toBe('true');
        expect(meta.classList.contains('choice-card__meta--status')).toBe(true);
        expect(meta.classList.contains('choice-card__meta--success')).toBe(success);
        expect(meta.classList.contains('choice-card__meta--warning')).toBe(warning);
    });

    it('gives a positive and a negative answer different words and tones', () => {
        const found = metaElement();
        const notFound = metaElement();
        showFolderState(found, 'holds');
        showFolderState(notFound, 'holds none');

        expect(found.textContent.split(' ')[0]).not.toBe(notFound.textContent.split(' ')[0]);
        expect(found.className).not.toBe(notFound.className);
    });

    it('shows the reason an unreachable server gave as the hover text', () => {
        const meta = metaElement();

        showFolderState(meta, 'unknown', 'Plex could not be reached.');

        expect(meta.dataset.tooltip).toBe('Plex could not be reached.');
    });

    it('empties and hides the element for a state the check does not name, dropping the old tone', () => {
        const meta = metaElement();
        showFolderState(meta, 'unknown', 'Plex could not be reached.');

        expect(showFolderState(meta, '')).toBe(false);

        expect(meta.hidden).toBe(true);
        expect(meta.textContent).toBe('');
        expect(meta.dataset.folderState).toBe('');
        expect(meta.hasAttribute('title')).toBe(false);
        expect(meta.classList.contains('choice-card__meta--warning')).toBe(false);
    });
});

describe('refused schedule saves', () => {
    it.each(['schedules-list', 'backup-schedule-card'])('keeps the dialog and %s unchanged for a JSON refusal', (targetId) => {
        document.body.innerHTML = `
            <div id="${targetId}"><p>Existing schedules</p></div>
            <div id="schedule-modal">
                <form id="schedule-form"><input name="id" value="7"></form>
                <div id="schedule-modal-message"></div>
            </div>
        `;
        const target = document.getElementById(targetId);
        const originalRow = target.firstElementChild;
        const form = document.getElementById('schedule-form');
        const error = 'A schedule runs no more often than every 15 minutes.';
        const event = new CustomEvent('htmx:afterRequest', {detail: {
            elt: form, successful: false,
            xhr: {status: 400, responseText: JSON.stringify({ok: false, error})},
        }});

        const saved = settleModalFormRequest(event, 'schedule-form', 'schedule-modal', 'schedule-modal-message');

        expect(saved).toBe(false);
        expect(document.getElementById('schedule-modal').hidden).toBe(false);
        expect(document.getElementById('schedule-modal-message').textContent).toBe(error);
        expect(document.getElementById('schedule-modal-message').className).toBe('inline-status inline-status--error');
        expect(target.firstElementChild).toBe(originalRow);
        expect(target.innerHTML).toBe('<p>Existing schedules</p>');
        document.body.innerHTML = '';
    });
});

describe('openModal() and Tab', () => {
    it('keeps Tab inside the open modal, and skips a hidden part of it', () => {
        document.body.innerHTML = `
            <button id="outside">Outside</button>
            <div id="modal" role="dialog" aria-modal="true" hidden>
                <input id="first">
                <button id="gone" hidden>Gone</button>
                <div hidden><button id="tucked">Tucked</button></div>
                <button id="last">Save</button>
            </div>`;
        const modal = /** @type {HTMLElement} */ (document.getElementById('modal'));
        openModal(modal);
        openModal(modal);
        const tab = (shiftKey) => {
            const event = new KeyboardEvent('keydown', {key: 'Tab', shiftKey, bubbles: true, cancelable: true});
            document.activeElement.dispatchEvent(event);
            return event.defaultPrevented;
        };

        document.getElementById('last').focus();
        expect(tab(false)).toBe(true);
        expect(document.activeElement.id).toBe('first');

        expect(tab(true)).toBe(true);
        expect(document.activeElement.id).toBe('last');

        document.getElementById('first').focus();
        document.getElementById('last').focus();
        expect(tab(true)).toBe(false);
        closeModal(modal);
    });
});
