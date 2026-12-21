/**
 * Tests for settings-tools.js. The External tools Install button.
 *
 * The value of this module is entirely in when it re-arms and when it refreshes, so
 * that is what these assert. A download runs for a minute while the POST that starts it
 * returns in milliseconds, which makes "re-arm on the response" and "refresh on the
 * response" the two easy mistakes; both are covered below.
 *
 * Mirrors: web/assets/js/app/settings-tools.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {installTaskKeys, TASK_KEYS} from "./support/task-keys-fixture.js";

/** @type {typeof import('app/settings-tools')} */
let mod;
/** @type {HTMLElement} */
let container;
/** @type {Array<[string, EventListenerOrEventListenerObject]>} */
let bodyListenersAdded = [];

/** The button's POST, as HTMX would announce it. */
function clickInstall(id = 'install-ffmpeg') {
    document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {
        detail: {elt: document.getElementById(id)},
    }));
}

/** The server's status banner arriving, carrying (or not carrying) a job id. */
function swapStatus({jobId = '', state = 'queued'} = {}) {
    const status = document.getElementById('managed-tools-status');
    if (jobId !== '') {
        status.dataset.taskJobId = jobId;
    }
    status.dataset.databaseActionState = state;
    document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', {detail: {target: status}}));
}

/** @param {object} payload */
function taskEvent(payload) {
    mod.handleToolInstallProgressEvent(new CustomEvent('task-progress-event', {
        detail: JSON.stringify(payload),
    }));
}

function buttonsDisabled() {
    return [...document.querySelectorAll('[data-tool-install]')].map((b) => b.disabled);
}

beforeEach(async () => {
    installTaskKeys();
    vi.clearAllMocks();

    bodyListenersAdded = [];
    vi.spyOn(document.body, 'addEventListener').mockImplementation(function (type, listener, options) {
        bodyListenersAdded.push([type, listener]);
        return EventTarget.prototype.addEventListener.call(document.body, type, listener, options);
    });

    container = document.createElement('div');
    container.innerHTML = `
        <div id="managed-tools-status"></div>
        <div id="managed-tools-list">
            <button id="install-ffmpeg" type="button" class="tool-install-btn" data-tool-install="ffmpeg">Install</button>
            <button id="install-mediainfo" type="button" class="tool-install-btn" data-tool-install="mediainfo">Install</button>
            <button id="install-all" type="button" class="tool-install-btn" data-tool-install="">Install everything missing</button>
        </div>
    `;
    document.body.appendChild(container);

    mod = await import('app/settings-tools');
    mod.initToolsCard();
});

afterEach(() => {
    bodyListenersAdded.forEach(([type, listener]) => document.body.removeEventListener(type, listener));
    document.body.removeChild(container);
    container = null;
    vi.restoreAllMocks();
    vi.resetModules();
});

describe('starting an install', () => {
    it('disables every install button, not just the one clicked', () => {
        clickInstall();

        expect(buttonsDisabled()).toEqual([true, true, true]);
    });

    it('shows a busy banner immediately', () => {
        clickInstall();

        const status = document.getElementById('managed-tools-status');
        expect(status.getAttribute('aria-busy')).toBe('true');
        expect(status.textContent).toContain('Starting the download');
    });

    it('ignores clicks on anything that is not an install button', () => {
        document.body.dispatchEvent(new CustomEvent('htmx:beforeRequest', {
            detail: {elt: document.getElementById('managed-tools-status')},
        }));

        expect(buttonsDisabled()).toEqual([false, false, false]);
    });
});

describe('while the install runs', () => {
    it('stays disabled when the POST comes back — the work has only just been queued', () => {
        clickInstall();
        swapStatus({jobId: '7'});

        expect(buttonsDisabled()).toEqual([true, true, true]);
    });

    it("shows the task's own progress wording rather than a fixed message", () => {
        clickInstall();
        swapStatus({jobId: '7'});

        taskEvent({task_job_id: 7, task_key: TASK_KEYS.installExternalTools, status: 'running', message: 'Downloading FFmpeg — 12 MB of 33 MB.'});

        expect(document.getElementById('managed-tools-status').textContent)
            .toContain('Downloading FFmpeg — 12\u00A0MB of 33\u00A0MB.');
    });

    it('ignores progress belonging to a different task', () => {
        clickInstall();
        swapStatus({jobId: '7'});

        taskEvent({task_job_id: 99, task_key: TASK_KEYS.backUpDatabase, status: 'completed'});

        expect(buttonsDisabled()).toEqual([true, true, true]);
    });

    it('ignores a completion for a different job of the same task', () => {
        clickInstall();
        swapStatus({jobId: '7'});

        taskEvent({task_job_id: 8, task_key: TASK_KEYS.installExternalTools, status: 'completed'});

        expect(buttonsDisabled()).toEqual([true, true, true]);
    });
});

describe('finishing', () => {
    it("says that a canceled install was stopped, and not the last line of its download", () => {
        clickInstall();
        swapStatus({jobId: '7'});

        taskEvent({task_job_id: 7, task_key: TASK_KEYS.installExternalTools, status: 'canceled', message: 'Downloading FFmpeg: 12 MB of 33 MB.'});

        expect(document.getElementById('managed-tools-status').textContent.trim()).toBe('The install was stopped.');
        expect(buttonsDisabled()).toEqual([false, false, false]);
    });

    it('re-arms the buttons and refreshes the card on completion', () => {
        let refreshes = 0;
        document.getElementById('managed-tools-list')
            .addEventListener('refresh', () => {
                refreshes++;
            });

        clickInstall();
        swapStatus({jobId: '7'});
        taskEvent({task_job_id: 7, task_key: TASK_KEYS.installExternalTools, status: 'completed', message: 'Tool install completed: installed FFmpeg 9.0.1.'});

        expect(buttonsDisabled()).toEqual([false, false, false]);
        expect(refreshes).toBe(1);
        const status = document.getElementById('managed-tools-status');
        expect(status.className).toContain('callout--success');
        expect(status.textContent).toContain('installed FFmpeg 9.0.1');
    });

    it.each(['failed', 'canceled', 'completed_with_errors'])(
        're-arms on the terminal status %s',
        (status) => {
            clickInstall();
            swapStatus({jobId: '7'});
            taskEvent({task_job_id: 7, task_key: TASK_KEYS.installExternalTools, status});

            expect(buttonsDisabled()).toEqual([false, false, false]);
            expect(document.getElementById('managed-tools-status').className).toContain('callout--danger');
        },
    );

    it('does not refresh the card before the run is terminal', () => {
        let refreshes = 0;
        document.getElementById('managed-tools-list')
            .addEventListener('refresh', () => {
                refreshes++;
            });

        clickInstall();
        swapStatus({jobId: '7'});
        taskEvent({task_job_id: 7, task_key: TASK_KEYS.installExternalTools, status: 'running', message: 'working'});

        expect(refreshes).toBe(0);
    });

    /**
     * A launch the server refused outright (CSRF, unknown package) answers an error
     * banner and no job id. Nothing will ever emit for it, so the buttons have to come
     * back here or they stay dead until the page is reloaded.
     */
    it('re-arms when the launch itself failed and no job was created', () => {
        clickInstall();
        swapStatus({state: 'error'});

        expect(buttonsDisabled()).toEqual([false, false, false]);
    });

    it('re-arms when the request never reached the server', () => {
        clickInstall();
        document.body.dispatchEvent(new CustomEvent('htmx:sendError', {
            detail: {elt: document.getElementById('install-ffmpeg')},
        }));

        expect(buttonsDisabled()).toEqual([false, false, false]);
        expect(document.getElementById('managed-tools-status').textContent).toContain('could not be started');
    });

    /**
     * The refreshed card brings freshly enabled buttons with it. The server has no idea
     * a run is in flight. Without the re-disable on settle, a second install could be
     * launched over a running one.
     */
    it('re-disables buttons that a mid-run card refresh brought back enabled', () => {
        clickInstall();
        swapStatus({jobId: '7'});

        document.getElementById('managed-tools-list').innerHTML =
            '<button type="button" class="tool-install-btn" data-tool-install="ffmpeg">Install</button>';
        document.body.dispatchEvent(new CustomEvent('htmx:afterSettle', {detail: {}}));

        expect(buttonsDisabled()).toEqual([true]);
    });
});

/**
 * The silence watchdog.
 *
 * A terminal Mercure event is not guaranteed to exist. The publisher gates task events on
 * presence, so an install that runs while no tab is subscribed to `/tasks` emits no
 * `task.progress` at all and nothing is buffered to replay afterwards. The card therefore asks
 * the server what the job is doing once it has heard nothing for the silence window, and the
 * job's recorded status is what ends the install.
 */
describe('an install whose terminal event never arrives', () => {
    /** Mirrors SILENCE_MS in the module, which does not export it. */
    const SILENCE_MS = 20000;

    /** The shape GET /ui/tasks/{id} answers with. */
    function jobResponse(job) {
        return {ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {job}})};
    }

    function statusText() {
        return document.getElementById('managed-tools-status').textContent;
    }

    function statusClass() {
        return document.getElementById('managed-tools-status').className;
    }

    beforeEach(() => {
        vi.useFakeTimers();
        global.fetch = vi.fn();
    });

    afterEach(() => {
        vi.useRealTimers();
        delete global.fetch;
    });

    it('asks the server once the silence window has passed', async () => {
        clickInstall();
        swapStatus({jobId: '7'});
        global.fetch.mockResolvedValue(jobResponse({status: 'failed', errorMessage: 'FFmpeg download failed.'}));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(global.fetch).toHaveBeenCalledWith('/ui/tasks/7', {cache: 'no-store', method: 'GET', headers: {}, credentials: 'same-origin'});
    });

    it("ends the install on the job's recorded failure", async () => {
        clickInstall();
        swapStatus({jobId: '7'});
        global.fetch.mockResolvedValue(jobResponse({status: 'failed', errorMessage: 'FFmpeg download failed.'}));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(statusText()).toContain('FFmpeg download failed.');
        expect(statusClass()).toContain('callout--danger');
        expect(buttonsDisabled()).toEqual([false, false, false]);
    });

    it("ends the install on the job's recorded success and refreshes the card", async () => {
        let refreshes = 0;
        document.getElementById('managed-tools-list')
            .addEventListener('refresh', () => {
                refreshes++;
            });

        clickInstall();
        swapStatus({jobId: '7'});
        global.fetch.mockResolvedValue(jobResponse({status: 'completed', latestLogLine: 'Installed FFmpeg 9.0.1.'}));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(statusText()).toContain('Installed FFmpeg 9.0.1.');
        expect(statusClass()).toContain('callout--success');
        expect(refreshes).toBe(1);
    });

    it('supplies its own closing words when the job recorded none', async () => {
        clickInstall();
        swapStatus({jobId: '7'});
        global.fetch.mockResolvedValue(jobResponse({status: 'failed'}));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(statusText()).toContain('The install did not finish.');
    });

    it('does not ask before the window has passed', async () => {
        clickInstall();
        swapStatus({jobId: '7'});

        await vi.advanceTimersByTimeAsync(SILENCE_MS - 1);

        expect(global.fetch).not.toHaveBeenCalled();
    });

    /**
     * The install downloads 34 MB. A quiet minute is a slow transfer rather than a lost
     * event, and only a finished job may end the card.
     */
    it('keeps a still-running job running and asks again later', async () => {
        clickInstall();
        swapStatus({jobId: '7'});
        global.fetch.mockResolvedValue(jobResponse({status: 'running', latestLogLine: 'Downloading FFmpeg.'}));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(buttonsDisabled()).toEqual([true, true, true]);
        expect(statusText()).toContain('Starting the download');

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(global.fetch).toHaveBeenCalledTimes(2);
        expect(buttonsDisabled()).toEqual([true, true, true]);
    });

    it('keeps the install alive when the request fails', async () => {
        clickInstall();
        swapStatus({jobId: '7'});
        global.fetch.mockRejectedValue(new Error('offline'));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(buttonsDisabled()).toEqual([true, true, true]);

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(global.fetch).toHaveBeenCalledTimes(2);
    });

    /** The job is gone, so no status will ever come back and waiting for one is the hang. */
    it('ends the install when the job no longer exists', async () => {
        clickInstall();
        swapStatus({jobId: '7'});
        global.fetch.mockResolvedValue({ok: false, status: 404, json: () => Promise.resolve({})});

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(statusText()).toContain('The install did not finish.');
        expect(buttonsDisabled()).toEqual([false, false, false]);

        await vi.advanceTimersByTimeAsync(SILENCE_MS * 2);

        expect(global.fetch).toHaveBeenCalledTimes(1);
    });

    it('keeps the install alive when the server refuses the request', async () => {
        clickInstall();
        swapStatus({jobId: '7'});
        global.fetch.mockResolvedValue({ok: false, status: 500, json: () => Promise.resolve({})});

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(buttonsDisabled()).toEqual([true, true, true]);
    });

    it('waits rather than guessing when no job id ever arrived', async () => {
        clickInstall();

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(global.fetch).not.toHaveBeenCalled();
        expect(buttonsDisabled()).toEqual([true, true, true]);
    });

    /** Every event that belongs to the install restarts the window, so a healthy run never polls. */
    it('never asks while progress events keep arriving', async () => {
        clickInstall();
        swapStatus({jobId: '7'});

        for (let i = 0; i < 4; i++) {
            await vi.advanceTimersByTimeAsync(SILENCE_MS - 1000);
            taskEvent({task_job_id: 7, task_key: TASK_KEYS.installExternalTools, status: 'running', message: 'Downloading FFmpeg.'});
        }

        expect(global.fetch).not.toHaveBeenCalled();
        expect(buttonsDisabled()).toEqual([true, true, true]);
    });

    it('stops asking once an event has finished the install', async () => {
        clickInstall();
        swapStatus({jobId: '7'});
        taskEvent({task_job_id: 7, task_key: TASK_KEYS.installExternalTools, status: 'completed', message: 'Install complete.'});

        await vi.advanceTimersByTimeAsync(SILENCE_MS * 3);

        expect(global.fetch).not.toHaveBeenCalled();
    });

    it('stops asking once the launch was refused outright', async () => {
        clickInstall();
        swapStatus({state: 'error'});

        await vi.advanceTimersByTimeAsync(SILENCE_MS * 3);

        expect(global.fetch).not.toHaveBeenCalled();
        expect(buttonsDisabled()).toEqual([false, false, false]);
    });
});
