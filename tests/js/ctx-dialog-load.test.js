/**
 * How context-menus.js loads a dialog: a selection goes in the body of a post to the dialog's
 * `/open` address, and every answer that is not a success says so in a toast.
 *
 * Mirrors: web/assets/js/app/context-menus.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/grid-row-element', () => import('./support/grid-row-copies-fixture.js'));

const {setActionsStatus, toast} = vi.hoisted(() => ({setActionsStatus: vi.fn(), toast: {error: vi.fn(), info: vi.fn(), success: vi.fn(), warning: vi.fn()}}));

vi.mock('app/toast', async (importOriginal) => ({
    ...(await importOriginal()),
    toast,
}));
vi.mock('app/task-picker', async (importOriginal) => ({
    ...(await importOriginal()),
    setActionsStatus,
}));

import {ctxDialogFailure, loadCtxDialog, openEditTracksDialog} from 'app/context-menus';

/**
 * An htmx.ajax that answers like the server with this status and body: HTMX fires
 * htmx:afterRequest on the element the request was sent from, then settles the promise.
 */
function answering(status, responseText = '') {
    return vi.fn((_method, _url, options) => {
        options.source.dispatchEvent(new CustomEvent('htmx:afterRequest', {
            bubbles: true,
            detail: {elt: options.source, xhr: {status, responseText}, successful: status >= 200 && status < 300},
        }));
        return Promise.resolve();
    });
}

describe('loadCtxDialog', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="ctx-dialog-anchor"></div>';
    });

    afterEach(() => {
        delete window.htmx;
        vi.clearAllMocks();
    });

    it('posts a selection of every row of a large library as the body, to the dialog\'s open address', async () => {
        window.htmx = {ajax: answering(200, '<div class="modal-backdrop"></div>')};
        const ids = Array.from({length: 700_000}, (_, index) => index + 1);

        openEditTracksDialog(ids);
        await Promise.resolve();

        const [method, url, options] = window.htmx.ajax.mock.calls[0];
        expect(method).toBe('POST');
        expect(url).toBe('/partials/ctx-dialog/edit-tracks/open');
        expect(options.values['file_ids[]']).toHaveLength(700_000);
        expect(options.source.getAttribute('hx-ext')).toBe('json-body');
        expect(options).toMatchObject({target: '#ctx-dialog-anchor', swap: 'innerHTML'});
        expect(toast.error).not.toHaveBeenCalled();
    });

    it('keeps a dialog with no selection on its own address', async () => {
        window.htmx = {ajax: answering(200)};

        loadCtxDialog('/partials/ctx-dialog/rename?kind=file&file_id=7');
        await Promise.resolve();

        expect(window.htmx.ajax).toHaveBeenCalledWith('GET', '/partials/ctx-dialog/rename?kind=file&file_id=7', expect.objectContaining({target: '#ctx-dialog-anchor'}));
    });

    it.each([
        [431, '', 'The dialog did not open, because the server answered with error 431. The Events page may say why.'],
        [500, '<html>Fatal</html>', 'The dialog did not open, because the server answered with error 500. The Events page may say why.'],
        [413, JSON.stringify({ok: false, error: 'The request is larger than Tabularr accepts.'}), 'The request is larger than Tabularr accepts.'],
    ])('says in a toast that the dialog did not open when the server answers %s', async (status, body, sentence) => {
        window.htmx = {ajax: answering(status, body)};

        loadCtxDialog('/partials/ctx-dialog/release-info', new URLSearchParams('file_ids%5B%5D=1'));
        await vi.waitFor(() => expect(toast.error).toHaveBeenCalledTimes(1));

        expect(toast.error).toHaveBeenCalledWith(sentence);
        await vi.waitFor(() => expect(document.querySelectorAll('body > div[hx-ext]')).toHaveLength(0));
    });

    it('says once that the server did not answer when the request never reached it', async () => {
        window.htmx = {ajax: vi.fn((_method, _url, options) => {
            options.source.dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail: {elt: options.source, xhr: {status: 0}}}));
            return Promise.reject(new Error('network'));
        })};

        loadCtxDialog('/partials/subtitles', new URLSearchParams('file_ids%5B%5D=1'));
        await vi.waitFor(() => expect(toast.error).toHaveBeenCalled());
        await Promise.resolve();

        expect(toast.error.mock.calls).toEqual([['The dialog did not open, because the server did not answer.']]);
    });

    it('says so after the loading dialog of a slow answer closes, because a toast sits in the topmost dialog and would close with it', async () => {
        vi.useFakeTimers();
        let answer = () => {};
        window.htmx = {ajax: vi.fn((_method, _url, options) => new Promise((resolve) => {
            answer = () => {
                options.source.dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail: {elt: options.source, xhr: {status: 500, responseText: ''}}}));
                resolve();
            };
        }))};
        const loaderAtToast = [];
        toast.error.mockImplementation(() => loaderAtToast.push(document.querySelector('.ctx-dialog-loader') !== null));

        loadCtxDialog('/partials/ctx-dialog/release-info', new URLSearchParams('file_ids%5B%5D=1'));
        await vi.advanceTimersByTimeAsync(1000);
        expect(document.querySelector('.ctx-dialog-loader')).not.toBeNull();
        answer();
        await vi.advanceTimersByTimeAsync(0);
        vi.useRealTimers();

        expect(loaderAtToast).toEqual([false]);
        toast.error.mockReset();
    });

    it('reads only its own answer, so another request\'s failure says nothing', async () => {
        const other = document.createElement('div');
        document.body.append(other);
        window.htmx = {ajax: vi.fn(() => {
            other.dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail: {elt: other, xhr: {status: 500}}}));
            return Promise.resolve();
        })};

        loadCtxDialog('/partials/ctx-dialog/move', new URLSearchParams('file_ids%5B%5D=1'));
        await Promise.resolve();
        await Promise.resolve();

        expect(toast.error).not.toHaveBeenCalled();
    });
});

describe('ctxDialogFailure', () => {
    it('says nothing for a success or for a 401, which is on its way to sign in', () => {
        expect(ctxDialogFailure({status: 200, responseText: ''})).toBe('');
        expect(ctxDialogFailure({status: 204, responseText: ''})).toBe('');
        expect(ctxDialogFailure({status: 401, responseText: ''})).toBe('');
    });
});
