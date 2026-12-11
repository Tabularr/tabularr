import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/toast', () => ({toast: {success: vi.fn(), error: vi.fn(), info: vi.fn()}}));
vi.mock('app/restore-job', async (importOriginal) => ({
    ...await importOriginal(),
    followRestoreJob: vi.fn((jobId, done) => done({success: true, message: 'File restored.'})),
}));

/** The answer of a restore that queued job 7. */
const QUEUED = JSON.stringify({ok: true, data: {job_id: 7, status: 'starting'}, error: null});
vi.mock('app/core', async (importOriginal) => ({...await importOriginal(), liveUpdateLog: vi.fn()}));

import {installActionDelegation} from 'app/actions';
import {liveUpdateLog} from 'app/core';
import {followRestoreJob} from 'app/restore-job';
import {closeHistoryModal, historyHandleRestore, openHistoryModal} from 'app/history-modal';
import {toast} from 'app/toast';

let listeners;

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('fetch', vi.fn());
    window.htmx = {ajax: vi.fn()};
    document.body.innerHTML = `
        <div id="history-modal" hidden aria-hidden="true">
            <h2 id="history-modal-title"></h2>
            <p id="history-modal-subtitle"></p>
            <div id="history-modal-body"></div>
            <button data-action="history.close">Close</button>
            <button data-action="history.toggle-rows" data-reveal-class="show-hidden" aria-pressed="false">Show rows</button>
            <button data-hx-after-request="history.restored" data-file-id="42">Restore</button>
        </div>`;
    listeners = [];
    vi.spyOn(document, 'addEventListener').mockImplementation((type, listener, options) => {
        listeners.push([type, listener, options]);
        EventTarget.prototype.addEventListener.call(document, type, listener, options);
    });
    installActionDelegation();
});

afterEach(() => {
    closeHistoryModal();
    for (const [type, listener, options] of listeners) {
        EventTarget.prototype.removeEventListener.call(document, type, listener, options);
    }
    document.body.innerHTML = '';
    delete window.htmx;
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('openHistoryModal()', () => {
    it('opens file history with a loading state and a GET request', () => {
        openHistoryModal('file', {fileId: '42'});
        const modal = document.getElementById('history-modal');
        expect(modal.hidden).toBe(false);
        expect(modal.getAttribute('aria-hidden')).toBe('false');
        expect(document.getElementById('history-modal-title').textContent).toBe('File History');
        expect(document.getElementById('history-modal-subtitle').textContent).toBe('Versions and task history');
        expect(document.querySelector('#history-modal-body [role="status"]').textContent).toBe('Loading…');
        expect(window.htmx.ajax.mock.calls).toEqual([
            ['GET', '/partials/history/file/42', {target: '#history-modal-body', swap: 'innerHTML'}],
        ]);
        expect(fetch).not.toHaveBeenCalled();
    });

    it('encodes the folder path and granularity and displays the folder name as text', () => {
        openHistoryModal('folder', {path: '/Media/A & B?', granularity: 'day & hour', name: '<b>Movies</b>'});
        expect(window.htmx.ajax).toHaveBeenCalledExactlyOnceWith(
            'GET', '/partials/history/folder?path=%2FMedia%2FA%20%26%20B%3F&granularity=day%20%26%20hour',
            {target: '#history-modal-body', swap: 'innerHTML'},
        );
        expect(document.getElementById('history-modal-title').textContent).toBe('Folder History');
        expect(document.getElementById('history-modal-subtitle').textContent).toBe('<b>Movies</b>');
        expect(document.querySelector('#history-modal-subtitle b')).toBeNull();
    });

    it('defaults folder history to weekly granularity and the path as subtitle', () => {
        openHistoryModal('folder', {path: '/Media'});
        expect(window.htmx.ajax.mock.calls[0][1]).toBe('/partials/history/folder?path=%2FMedia&granularity=week');
        expect(document.getElementById('history-modal-subtitle').textContent).toBe('/Media');
    });

    it.each([
        ['file', null], ['file', {fileId: 0}], ['file', {fileId: 'invalid'}],
        ['folder', null], ['folder', {path: ''}],
    ])('leaves the modal closed for an empty or invalid %s target', (mode, params) => {
        openHistoryModal(mode, params);
        expect(window.htmx.ajax).not.toHaveBeenCalled();
        expect(document.getElementById('history-modal').hidden).toBe(true);
        expect(document.getElementById('history-modal-body').childElementCount).toBe(0);
    });

    it.each(['history-modal', 'history-modal-body', 'history-modal-title'])('ignores an absent %s', (id) => {
        document.getElementById(id).remove();
        openHistoryModal('file', {fileId: 42});
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it.each([undefined, {}])('shows an error state when HTMX cannot send the request', (htmx) => {
        window.htmx = htmx;
        openHistoryModal('file', {fileId: 42});
        expect(document.getElementById('history-modal').hidden).toBe(false);
        expect(document.querySelector('#history-modal-body .empty-state--error .empty-state__title').textContent)
            .toBe('HTMX is unavailable.');
        expect(document.querySelector('#history-modal-body [role="status"]')).toBeNull();
        expect(fetch).not.toHaveBeenCalled();
    });
});

describe('historyHandleRestore()', () => {
    it('reloads the last timeline once the queued restore completes', () => {
        openHistoryModal('file', {fileId: 42});
        window.htmx.ajax.mockClear();
        historyHandleRestore({detail: {successful: true, xhr: {responseText: QUEUED}}}, 42);
        expect(toast.info).toHaveBeenCalledExactlyOnceWith('Restore queued.');
        expect(followRestoreJob).toHaveBeenCalledWith('7', expect.any(Function));
        expect(toast.success).toHaveBeenCalledExactlyOnceWith('Version restored.', {placement: "stack"});
        expect(toast.error).not.toHaveBeenCalled();
        expect(window.htmx.ajax).toHaveBeenCalledExactlyOnceWith(
            'GET', '/partials/history/file/42', {target: '#history-modal-body', swap: 'innerHTML'},
        );
    });

    it('reloads the most recently opened folder timeline', () => {
        openHistoryModal('file', {fileId: 42});
        openHistoryModal('folder', {path: '/Media', granularity: 'month'});
        window.htmx.ajax.mockClear();
        historyHandleRestore({detail: {successful: true, xhr: {responseText: QUEUED}}}, 42);
        expect(window.htmx.ajax.mock.calls[0][1]).toBe('/partials/history/folder?path=%2FMedia&granularity=month');
    });

    it.each([
        ['{"error":"Disk full."}', 'Disk full.'],
        ['{"error":{"message":"Version missing."}}', 'Version missing.'],
        ['{"data":{}}', 'Restore failed.'], ['<html>Proxy error</html>', 'Restore failed.'],
    ])('reports a failed restore response without reloading: %s', (responseText, message) => {
        openHistoryModal('file', {fileId: 42});
        window.htmx.ajax.mockClear();
        historyHandleRestore({detail: {successful: false, xhr: {responseText}}}, '42');
        expect(toast.error).toHaveBeenCalledExactlyOnceWith(message);
        expect(toast.success).not.toHaveBeenCalled();
        expect(liveUpdateLog).toHaveBeenCalledExactlyOnceWith(`history restore failed for media_file_id=42: ${message}`);
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it('reports a failed job without reloading', () => {
        followRestoreJob.mockImplementationOnce((jobId, done) => done({success: false, message: 'The original file is no longer available.'}));
        openHistoryModal('file', {fileId: 42});
        window.htmx.ajax.mockClear();
        historyHandleRestore({detail: {successful: true, xhr: {responseText: QUEUED}}}, 42);
        expect(toast.error).toHaveBeenCalledExactlyOnceWith('The original file is no longer available.', {placement: "stack"});
        expect(liveUpdateLog).toHaveBeenCalledExactlyOnceWith('history restore job 7 failed for media_file_id=42: The original file is no longer available.');
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it('uses the generic failure message when no response event exists', () => {
        historyHandleRestore(undefined, 42);
        expect(toast.error).toHaveBeenCalledExactlyOnceWith('Restore failed.');
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it('shows success without reloading when the modal has closed', () => {
        openHistoryModal('file', {fileId: 42});
        closeHistoryModal();
        window.htmx.ajax.mockClear();
        historyHandleRestore({detail: {successful: true, xhr: {responseText: QUEUED}}}, 42);
        expect(toast.success).toHaveBeenCalledExactlyOnceWith('Version restored.', {placement: "stack"});
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it('accepts the delegated HTMX restore event and file identifier', () => {
        const button = document.querySelector('[data-hx-after-request]');
        button.dispatchEvent(new CustomEvent('htmx:afterRequest', {
            bubbles: true, detail: {successful: false, xhr: {responseText: '{"error":"Restore denied."}'}},
        }));
        expect(toast.error).toHaveBeenCalledExactlyOnceWith('Restore denied.');
        expect(liveUpdateLog).toHaveBeenCalledExactlyOnceWith('history restore failed for media_file_id=42: Restore denied.');
    });
});

describe('history modal actions', () => {
    it('closes the modal and clears its body and subtitle', () => {
        openHistoryModal('file', {fileId: 42});
        document.querySelector('[data-action="history.close"]').click();
        expect(document.getElementById('history-modal').hidden).toBe(true);
        expect(document.getElementById('history-modal').getAttribute('aria-hidden')).toBe('true');
        expect(document.getElementById('history-modal-body').childElementCount).toBe(0);
        expect(document.getElementById('history-modal-subtitle').textContent).toBe('');
    });

    it('says how many tasks Skipped hides, and follows the switch when the timeline is read again', () => {
        const body = document.getElementById('history-modal-body');
        const timeline = `<button data-action="history.toggle-rows" data-reveal-class="history-show-noimpact" aria-pressed="false">Skipped</button>
            <div data-history-hidden data-on-mount="history.paint-hidden" hidden><span data-hidden-text></span><button data-action="history.show-all">Show All</button></div>
            <ol><li class="history-noimpact"></li><li></li><li class="history-noimpact"></li></ol>`;
        const land = () => {
            body.innerHTML = timeline;
            body.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));
        };
        const line = () => body.querySelector('[data-history-hidden]');
        land();
        expect(line().hidden).toBe(false);
        expect(line().querySelector('[data-hidden-text]').textContent).toBe('2 tasks are hidden: Skipped is off.');

        line().querySelector('[data-action="history.show-all"]').click();
        expect(body.classList.contains('history-show-noimpact')).toBe(true);
        expect(body.querySelector('[data-reveal-class]').getAttribute('aria-pressed')).toBe('true');
        expect(line().hidden).toBe(true);

        land();
        expect(body.querySelector('[data-reveal-class]').getAttribute('aria-pressed')).toBe('true');
        expect(line().hidden).toBe(true);

        body.querySelector('[data-reveal-class]').click();
        expect(line().hidden).toBe(false);
    });

    it('toggles the reveal class and its pressed state on each click', () => {
        const button = document.querySelector('[data-action="history.toggle-rows"]');
        const body = document.getElementById('history-modal-body');
        button.click();
        expect(body.classList.contains('show-hidden')).toBe(true);
        expect(button.getAttribute('aria-pressed')).toBe('true');
        button.click();
        expect(body.classList.contains('show-hidden')).toBe(false);
        expect(button.getAttribute('aria-pressed')).toBe('false');
    });
});

describe("the folder history's tabs", () => {
    it("show one tab's panels and hide the other's", () => {
        installActionDelegation();
        document.getElementById("history-modal-body").innerHTML = `
            <div data-history-panel="chart" id="head"></div>
            <div role="tablist">
                <button role="tab" id="chart-tab" aria-selected="true" data-action="history.show-panel" data-panel="chart"></button>
                <button role="tab" id="events-tab" aria-selected="false" data-action="history.show-panel" data-panel="events"></button>
            </div>
            <div data-history-panel="events" id="events" hidden></div>
            <div data-history-panel="chart" id="chart"></div>`;
        const hidden = () => ["head", "chart", "events"].filter((id) => document.getElementById(id).hidden);

        document.getElementById("events-tab").click();
        expect(hidden()).toEqual(["head", "chart"]);
        expect(document.getElementById("events-tab").getAttribute("aria-selected")).toBe("true");
        expect(document.getElementById("chart-tab").getAttribute("aria-selected")).toBe("false");

        document.getElementById("chart-tab").click();
        expect(hidden()).toEqual(["events"]);
    });
});
