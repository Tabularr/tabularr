/**
 * Tests for htmx-confirm.js. The single global htmx:confirm interceptor that
 * routes every hx-confirm through the styled dialog (native confirm() is kept
 * only for beforeunload page-leave guards).
 *
 * Mirrors: web/assets/js/app/htmx-confirm.js
 */

import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';

vi.mock('app/confirm', () => {
    return {
        confirmDialog: vi.fn(() => Promise.resolve(true)),
    };
});

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('app/json-request', () => ({requestJson}));

/** @type {typeof import('app/htmx-confirm')} */
let mod;
/** @type {typeof import('app/confirm')} */
let confirmMock;
/** @type {Array<[string, EventListenerOrEventListenerObject]>} */
let bodyListenersAdded = [];

/**
 * Build a cancelable htmx:confirm event carrying an htmx-shaped detail.
 * @param {object} detail
 * @returns {Event}
 */
function makeConfirmEvent(detail) {
    const evt = new Event('htmx:confirm', { bubbles: true, cancelable: true });
    /** @type {any} */ (evt).detail = detail;
    return evt;
}

beforeEach(async () => {
    vi.clearAllMocks();

    // initHtmxConfirm() attaches a delegated listener to document.body, which
    // isn't recreated per test. Capture and remove it in afterEach.
    bodyListenersAdded = [];
    vi.spyOn(document.body, 'addEventListener').mockImplementation(function (type, listener, options) {
        bodyListenersAdded.push([type, listener]);
        return EventTarget.prototype.addEventListener.call(document.body, type, listener, options);
    });

    confirmMock = await import('app/confirm');
    mod = await import('app/htmx-confirm');
    mod.initHtmxConfirm();
});

afterEach(() => {
    // Several cases here answer the dialog and then tear the element down without ever
    // completing a request, so the module's parking bay legitimately still holds them.
    // In the app it empties on htmx:afterRequest (or the 60 s backstop); here it has to
    // be cleared between tests, or one test's leftovers show up in the next one's DOM.
    document.getElementById('confirm-detached-elt-holder')?.remove();
    bodyListenersAdded.forEach(([type, listener]) => document.body.removeEventListener(type, listener));
    vi.restoreAllMocks();
    vi.resetModules();
});

describe('global hx-confirm interceptor', () => {
    it('passes through requests with no hx-confirm (empty question) untouched', () => {
        const evt = makeConfirmEvent({ question: undefined, elt: document.createElement('button'), issueRequest: vi.fn() });
        document.body.dispatchEvent(evt);

        expect(evt.defaultPrevented).toBe(false);
        expect(confirmMock.confirmDialog).not.toHaveBeenCalled();
    });

    it('intercepts hx-confirm, shows the styled dialog, and issues the request on confirm', async () => {
        const btn = document.createElement('button');
        let issuedWith = null;
        const evt = makeConfirmEvent({
            question: 'Delete this thing?',
            elt: btn,
            issueRequest: (skip) => { issuedWith = skip; },
        });
        document.body.dispatchEvent(evt);

        expect(evt.defaultPrevented).toBe(true);
        expect(confirmMock.confirmDialog).toHaveBeenCalledTimes(1);
        expect(confirmMock.confirmDialog.mock.calls[0][0].message).toBe('Delete this thing?');

        // Let the confirmDialog() promise (mocked → true) settle.
        await Promise.resolve();
        await Promise.resolve();
        expect(issuedWith).toBe(true);
    });

    it('reads data-confirm-* attributes to enrich the dialog', () => {
        const btn = document.createElement('button');
        btn.setAttribute('data-confirm-title', 'Delete schedule');
        btn.setAttribute('data-confirm-variant', 'danger');
        btn.setAttribute('data-confirm-ok', 'Delete');
        btn.setAttribute('data-confirm-cancel', 'Keep');
        btn.setAttribute('data-confirm-detail', 'This cannot be undone.');

        document.body.dispatchEvent(makeConfirmEvent({ question: 'Delete schedule?', elt: btn, issueRequest: vi.fn() }));

        const args = confirmMock.confirmDialog.mock.calls[0][0];
        expect(args.title).toBe('Delete schedule');
        expect(args.variant).toBe('danger');
        expect(args.okLabel).toBe('Delete');
        expect(args.cancelLabel).toBe('Keep');
        expect(args.detail).toBe('This cannot be undone.');
        expect([args.checkbox, args.initialFocus]).toEqual([null, 'ok']);
    });

    it('takes a box to check and opens on Cancel where the element asks for it', () => {
        const btn = document.createElement('button');
        btn.setAttribute('data-confirm-check', 'Remove them with their 6 files');
        btn.setAttribute('data-confirm-focus', 'cancel');

        document.body.dispatchEvent(makeConfirmEvent({ question: 'Remove?', elt: btn, issueRequest: vi.fn() }));

        const args = confirmMock.confirmDialog.mock.calls[0][0];
        expect(args.checkbox).toEqual({label: 'Remove them with their 6 files', required: true});
        expect(args.initialFocus).toBe('cancel');
    });

    it('falls back to primary/OK/Cancel when no data-confirm-* attributes are present', () => {
        const btn = document.createElement('button');
        document.body.dispatchEvent(makeConfirmEvent({ question: 'Proceed?', elt: btn, issueRequest: vi.fn() }));

        const args = confirmMock.confirmDialog.mock.calls[0][0];
        expect(args.variant).toBe('primary');
        expect(args.okLabel).toBe('OK');
        expect(args.cancelLabel).toBe('Cancel');
    });

    it('ignores an unknown data-confirm-variant and uses primary', () => {
        const btn = document.createElement('button');
        btn.setAttribute('data-confirm-variant', 'chartreuse');
        document.body.dispatchEvent(makeConfirmEvent({ question: 'Proceed?', elt: btn, issueRequest: vi.fn() }));

        expect(confirmMock.confirmDialog.mock.calls[0][0].variant).toBe('primary');
    });

    it('cancels a background swap that would delete the element the answer comes from', async () => {
        // The bug this exists for: HTMX drops a request whose triggering element has
        // left the document. Silently, in the first lines of issueAjaxRequest. A panel
        // that re-renders itself on a timer (the memory widget polls every 5 s) deletes
        // its own buttons while the dialog waits, so the first click did nothing at all.
        const region = document.createElement('div');
        const btn = document.createElement('button');
        region.appendChild(btn);
        document.body.appendChild(region);

        let answer;
        confirmMock.confirmDialog.mockReturnValueOnce(new Promise((resolve) => { answer = resolve; }));
        document.body.dispatchEvent(makeConfirmEvent({ question: 'Release?', elt: btn, issueRequest: vi.fn() }));

        const swap = new Event('htmx:beforeSwap', { bubbles: true });
        /** @type {any} */ (swap).detail = { target: region, shouldSwap: true };
        region.dispatchEvent(swap);

        expect(/** @type {any} */ (swap).detail.shouldSwap).toBe(false);

        answer(true);
        region.remove();
    });

    it('leaves swaps elsewhere on the page alone while the dialog is open', async () => {
        const btn = document.createElement('button');
        const elsewhere = document.createElement('div');
        document.body.append(btn, elsewhere);

        let answer;
        confirmMock.confirmDialog.mockReturnValueOnce(new Promise((resolve) => { answer = resolve; }));
        document.body.dispatchEvent(makeConfirmEvent({ question: 'Release?', elt: btn, issueRequest: vi.fn() }));

        const swap = new Event('htmx:beforeSwap', { bubbles: true });
        /** @type {any} */ (swap).detail = { target: elsewhere, shouldSwap: true };
        elsewhere.dispatchEvent(swap);

        expect(/** @type {any} */ (swap).detail.shouldSwap).toBe(true);

        answer(true);
        btn.remove();
        elsewhere.remove();
    });

    it('lifts the shield once answered, so the request\'s own response can swap', async () => {
        const region = document.createElement('div');
        const btn = document.createElement('button');
        region.appendChild(btn);
        document.body.appendChild(region);

        document.body.dispatchEvent(makeConfirmEvent({ question: 'Release?', elt: btn, issueRequest: vi.fn() }));
        await Promise.resolve();
        await Promise.resolve();

        const swap = new Event('htmx:beforeSwap', { bubbles: true });
        /** @type {any} */ (swap).detail = { target: region, shouldSwap: true };
        region.dispatchEvent(swap);

        // A shield still up here would eat exactly the update the user asked for.
        expect(/** @type {any} */ (swap).detail.shouldSwap).toBe(true);
        region.remove();
    });

    it('keeps the shield up until the request ends for an element that holds it, so a refresh cannot detach it while the answer is on its way', async () => {
        // Run for Real on a dry run that still works stops the dry run inside its own request,
        // and the stop refreshes the footer the button sits in. A detached button never hears
        // its answer, so its monitor never opened and htmx painted the answer into the footer.
        const region = document.createElement('div');
        const btn = document.createElement('button');
        btn.setAttribute('hx-swap', 'none');
        btn.setAttribute('data-confirm-hold', '');
        region.appendChild(btn);
        document.body.appendChild(region);
        const issueRequest = vi.fn();

        document.body.dispatchEvent(makeConfirmEvent({ question: 'Run for real?', elt: btn, issueRequest }));
        await Promise.resolve();
        await Promise.resolve();
        expect(issueRequest).toHaveBeenCalledWith(true);

        const during = new Event('htmx:beforeSwap', { bubbles: true });
        /** @type {any} */ (during).detail = { target: region, shouldSwap: true };
        region.dispatchEvent(during);
        expect(/** @type {any} */ (during).detail.shouldSwap).toBe(false);

        btn.dispatchEvent(new Event('htmx:afterRequest', { bubbles: true }));
        const after = new Event('htmx:beforeSwap', { bubbles: true });
        /** @type {any} */ (after).detail = { target: region, shouldSwap: true };
        region.dispatchEvent(after);
        expect(/** @type {any} */ (after).detail.shouldSwap).toBe(true);
        region.remove();
    });

    it('cancels an out-of-band swap that would delete the element while it holds the shield', async () => {
        // The task monitor's file list re-sends the footer out of band with every pull, and
        // htmx announces such a swap as htmx:oobBeforeSwap rather than htmx:beforeSwap.
        const region = document.createElement('div');
        const btn = document.createElement('button');
        btn.setAttribute('data-confirm-hold', '');
        region.appendChild(btn);
        document.body.appendChild(region);

        document.body.dispatchEvent(makeConfirmEvent({ question: 'Run for real?', elt: btn, issueRequest: vi.fn() }));
        await Promise.resolve();
        await Promise.resolve();

        const oob = new Event('htmx:oobBeforeSwap', { bubbles: true });
        /** @type {any} */ (oob).detail = { target: region, shouldSwap: true };
        region.dispatchEvent(oob);
        expect(/** @type {any} */ (oob).detail.shouldSwap).toBe(false);

        btn.dispatchEvent(new Event('htmx:afterRequest', { bubbles: true }));
        const later = new Event('htmx:oobBeforeSwap', { bubbles: true });
        /** @type {any} */ (later).detail = { target: region, shouldSwap: true };
        region.dispatchEvent(later);
        expect(/** @type {any} */ (later).detail.shouldSwap).toBe(true);
        region.remove();
    });

    it('lifts the shield once a dismissed question of an element that holds it closes', async () => {
        const region = document.createElement('div');
        const btn = document.createElement('button');
        btn.setAttribute('data-confirm-hold', '');
        region.appendChild(btn);
        document.body.appendChild(region);
        confirmMock.confirmDialog.mockReturnValueOnce(Promise.resolve(false));

        document.body.dispatchEvent(makeConfirmEvent({ question: 'Run for real?', elt: btn, issueRequest: vi.fn() }));
        await Promise.resolve();
        await Promise.resolve();

        const swap = new Event('htmx:beforeSwap', { bubbles: true });
        /** @type {any} */ (swap).detail = { target: region, shouldSwap: true };
        region.dispatchEvent(swap);
        expect(/** @type {any} */ (swap).detail.shouldSwap).toBe(true);
        region.remove();
    });

    it('puts a detached element back in the document before issuing the request', async () => {
        // The half the swap shield cannot cover: a plain .remove(). Closing the task
        // monitor while its Restore confirmation is on screen detaches the very button
        // the answer is sent from, and HTMX then drops the request with no request, no
        // event and no console line. The user's "Restore" simply did nothing.
        const modal = document.createElement('div');
        const btn = document.createElement('button');
        modal.appendChild(btn);
        document.body.appendChild(modal);

        let answer;
        confirmMock.confirmDialog.mockReturnValueOnce(new Promise((resolve) => { answer = resolve; }));

        let inDocumentAtIssueTime = null;
        document.body.dispatchEvent(makeConfirmEvent({
            question: 'Restore?',
            elt: btn,
            issueRequest: () => { inDocumentAtIssueTime = document.body.contains(btn); },
        }));

        modal.remove();                       // the user closes the modal
        expect(document.body.contains(btn)).toBe(false);   // precondition

        answer(true);
        await Promise.resolve();
        await Promise.resolve();

        expect(inDocumentAtIssueTime).toBe(true);
    });

    it('removes the re-attached element again once its request completes', async () => {
        const modal = document.createElement('div');
        const btn = document.createElement('button');
        modal.appendChild(btn);
        document.body.appendChild(modal);

        document.body.dispatchEvent(makeConfirmEvent({ question: 'Restore?', elt: btn, issueRequest: vi.fn() }));
        modal.remove();

        await Promise.resolve();
        await Promise.resolve();
        expect(document.body.contains(btn)).toBe(true);    // parked, awaiting the request

        btn.dispatchEvent(new Event('htmx:afterRequest', { bubbles: true }));

        expect(document.body.contains(btn)).toBe(false);
        expect(document.getElementById('confirm-detached-elt-holder')).toBeNull();
    });

    it('leaves an element that is still in the document where it is', async () => {
        const region = document.createElement('div');
        const btn = document.createElement('button');
        region.appendChild(btn);
        document.body.appendChild(region);

        document.body.dispatchEvent(makeConfirmEvent({ question: 'Restore?', elt: btn, issueRequest: vi.fn() }));
        await Promise.resolve();
        await Promise.resolve();

        expect(btn.parentElement).toBe(region);
        expect(document.getElementById('confirm-detached-elt-holder')).toBeNull();
        region.remove();
    });

    it('does not issue the request when the dialog is dismissed', async () => {
        confirmMock.confirmDialog.mockResolvedValueOnce(false);
        const issueRequest = vi.fn();
        document.body.dispatchEvent(makeConfirmEvent({ question: 'Delete?', elt: document.createElement('button'), issueRequest }));

        await Promise.resolve();
        await Promise.resolve();
        expect(issueRequest).not.toHaveBeenCalled();
    });

    it('hands the dialog the list an element declares, and none for a broken one', async () => {
        const declared = document.createElement('button');
        declared.dataset.confirmList = JSON.stringify(['One', 'Two']);
        const broken = document.createElement('button');
        broken.dataset.confirmList = 'not json';
        document.body.append(declared, broken);

        declared.dispatchEvent(makeConfirmEvent({question: 'Remove?', elt: declared, issueRequest: vi.fn()}));
        broken.dispatchEvent(makeConfirmEvent({question: 'Remove?', elt: broken, issueRequest: vi.fn()}));

        expect(confirmMock.confirmDialog.mock.calls[0][0].list).toEqual(['One', 'Two']);
        expect(confirmMock.confirmDialog.mock.calls[1][0].list).toEqual([]);
        declared.remove();
        broken.remove();
    });
});

describe('a question with a preview', () => {
    const ADDED = {message: 'Without the group, the rules under Indexing Scope take 2 of 5 indexed files out of the library at the next scan.', detail: 'Titles stay.', list: ['Release facts'], listLabel: 'What goes away:', variant: 'danger', okLabel: 'Save', title: ''};

    /** @returns {HTMLButtonElement} */
    function button() {
        const btn = document.createElement('button');
        btn.setAttribute('data-confirm-title', 'Delete Group');
        btn.setAttribute('data-confirm-variant', 'warning');
        btn.setAttribute('data-confirm-ok', 'Delete');
        btn.setAttribute('data-confirm-preview', '/ui/preview');
        btn.setAttribute('data-confirm-preview-fields', '{"name":"mine"}');
        btn.setAttribute('data-confirm-preview-failed', 'The files could not be counted.');
        document.body.appendChild(btn);

        return btn;
    }

    /** @param {HTMLButtonElement} btn */
    function press(btn) {
        const issueRequest = vi.fn();
        const evt = makeConfirmEvent({question: 'The group is removed.', elt: btn, issueRequest});
        document.body.dispatchEvent(evt);

        return {evt, issueRequest};
    }

    const settled = () => new Promise((resolve) => setTimeout(resolve, 0));

    afterEach(() => {
        requestJson.mockReset();
        document.body.innerHTML = '';
    });

    it('asks once, with the count after the question and the element\'s own title and button', async () => {
        requestJson.mockResolvedValue({ok: true, data: {data: {confirm: ADDED}}});

        const {evt, issueRequest} = press(button());
        expect(evt.defaultPrevented).toBe(true);
        await settled();

        expect(requestJson).toHaveBeenCalledWith('/ui/preview', {form: {name: 'mine'}});
        expect(confirmMock.confirmDialog).toHaveBeenCalledTimes(1);
        expect(confirmMock.confirmDialog.mock.calls[0][0]).toMatchObject({
            title: 'Delete Group',
            message: 'The group is removed. ' + ADDED.message,
            detail: 'Titles stay.',
            list: ['Release facts'],
            listLabel: 'What goes away:',
            variant: 'danger',
            okLabel: 'Delete',
        });
        expect(issueRequest).toHaveBeenCalledWith(true);
    });

    it('keeps the graver of the element\'s variant and the preview\'s', async () => {
        requestJson.mockResolvedValue({ok: true, data: {data: {confirm: {...ADDED, variant: 'warning'}}}});
        const btn = button();
        btn.setAttribute('data-confirm-variant', 'danger');

        press(btn);
        await settled();

        expect(confirmMock.confirmDialog.mock.calls[0][0].variant).toBe('danger');
    });

    it('asks its plain question when nothing is added to it', async () => {
        requestJson.mockResolvedValue({ok: true, data: {data: {confirm: null}}});

        press(button());
        await settled();

        expect(confirmMock.confirmDialog.mock.calls[0][0]).toMatchObject({message: 'The group is removed.', variant: 'warning', list: [], detail: ''});
    });

    it('says what could not be read, and still asks', async () => {
        requestJson.mockResolvedValue({ok: false, data: null});
        confirmMock.confirmDialog.mockResolvedValueOnce(false);

        const {issueRequest} = press(button());
        await settled();

        expect(confirmMock.confirmDialog.mock.calls[0][0]).toMatchObject({message: 'The group is removed. The files could not be counted.', variant: 'warning'});
        expect(issueRequest).not.toHaveBeenCalled();
    });

    it('reads and asks once for an element pressed twice', async () => {
        requestJson.mockResolvedValue({ok: true, data: {data: {confirm: ADDED}}});
        const btn = button();

        press(btn);
        const second = press(btn);
        await settled();

        expect(second.evt.defaultPrevented).toBe(true);
        expect(second.issueRequest).not.toHaveBeenCalled();
        expect(requestJson).toHaveBeenCalledTimes(1);
        expect(confirmMock.confirmDialog).toHaveBeenCalledTimes(1);

        press(btn);
        await settled();
        expect(confirmMock.confirmDialog).toHaveBeenCalledTimes(2);
    });
});
