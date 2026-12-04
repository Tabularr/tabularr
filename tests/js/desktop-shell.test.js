/**
 * The page half of the desktop shell bridge.
 *
 * Mirrors: web/assets/js/app/desktop-shell.js
 *
 * The BROWSER branch is tested as carefully as the shell branch. Every one of these
 * functions ships to a browser tab too, where the shell handle is absent, and "inert in a
 * browser" is the guarantee that lets the same server render the same HTML for both.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

// desktop-shell.js installs desktop-drag.js, whose imports these stand in for, as in
// desktop-drag.test.js.
vi.mock('app/toast', () => ({
    toast: {error: vi.fn(), success: vi.fn(), warning: vi.fn(), info: vi.fn()},
}));

vi.mock('app/filters', () => ({refreshMediaTable: vi.fn()}));

import {
    installDesktopShell,
    isDesktopShell,
    notifyHostOfRestart,
    notifyHostOfShutdown,
    SERVER_RESTARTING_EVENT,
    openPath,
    requestQuit,
    resetDesktopShellForTests,
} from 'app/desktop-shell';
import {installShippedShortcuts} from './support/keyboard-shortcuts-fixture.js';

/** A stand-in for `window.__TAURI__`, recording what the page asked the shell to do. */
function fakeShell(platform = 'windows') {
    const calls = [];
    const listeners = new Map();

    return {
        calls,
        listeners,
        core: {
            invoke: (command, args) => {
                if (command !== 'shell_info') {
                    calls.push({command, args});
                }

                if (command === 'shell_info') {
                    if (platform === null) {
                        return Promise.reject(new Error('no answer'));
                    }

                    return Promise.resolve({desktop: true, platform, version: '0.1.0'});
                }

                return Promise.resolve(null);
            },
        },
        event: {
            listen: (name, handler) => {
                listeners.set(name, handler);

                return Promise.resolve(() => {});
            },
        },
    };
}

beforeEach(() => {
    installShippedShortcuts();
    resetDesktopShellForTests();
    vi.clearAllMocks();
    document.documentElement.className = '';
    document.body.innerHTML = '';
    document.head.innerHTML = '';
});

describe('installDesktopShell', () => {
    it('marks the document so desktop-only UI can be shown', () => {
        expect(installDesktopShell(fakeShell())).toBe(true);
        expect(document.documentElement.classList.contains('is-desktop-shell')).toBe(true);
        expect(isDesktopShell()).toBe(true);
    });

    /**
     * A browser tab must take this branch on its own, without being told the install mode.
     * The server renders one page for both hosts.
     */
    it('does nothing at all in a browser tab', () => {
        expect(installDesktopShell(undefined)).toBe(false);
        expect(installDesktopShell(null)).toBe(false);
        expect(document.documentElement.classList.contains('is-desktop-shell')).toBe(false);
        expect(isDesktopShell()).toBe(false);
    });

    /**
     * Something that merely EXISTS on window is not a shell. `window.__TAURI__` without a
     * usable invoke would otherwise light up every desktop affordance and then fail on use.
     */
    it('refuses a handle that cannot invoke', () => {
        expect(installDesktopShell({})).toBe(false);
        expect(installDesktopShell({core: {}})).toBe(false);
        expect(installDesktopShell({core: {invoke: 'nope'}})).toBe(false);
    });
});

describe('openPath and friends', () => {
    it('passes the path to the shell command', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);

        await openPath('C:\\media\\film.mkv');

        expect(shell.calls).toEqual([
            {command: 'open_path', args: {path: 'C:\\media\\film.mkv'}},
        ]);
    });

    it('rejects rather than throwing synchronously in a browser', async () => {
        installDesktopShell(null);

        await expect(openPath('C:\\media\\film.mkv')).rejects.toThrow(/desktop shell/i);
    });
});

/**
 * Every path this module emits is consumed by the user's own OS, never by the server. So it
 * has to leave in client form. Both halves were found on real data: the
 * live library stores server paths (`/srv/library/media/…`, a NAS the desktop mounts at `Z:`),
 * and a locally-configured Windows library stores `F:/Youtube/…` with the app's own forward
 * slashes, which the shell will not reliably accept.
 */
describe('paths handed to the OS', () => {
    function withMounts(mounts, filesystem = 'windows') {
        document.body.dataset.clientMounts = JSON.stringify(mounts);
        document.body.dataset.clientFilesystem = filesystem;
    }

    afterEach(() => {
        delete document.body.dataset.clientMounts;
        delete document.body.dataset.clientFilesystem;
    });

    it('translates a server path to the drive the client mounts it on', async () => {
        withMounts({'z:': '/srv/library/media'});
        const shell = fakeShell();
        installDesktopShell(shell);

        await openPath('/srv/library/media/Series/ANIME/ep.mkv');

        expect(shell.calls[0].args.path).toBe('z:\\Series\\ANIME\\ep.mkv');
    });

    /**
     * The Linux window runs on the server's machine. A mount written for a Windows desktop
     * handed it `Z:\Series\…`, which it refused as not an absolute path.
     */
    it('hands a Linux shell the server path even when a Windows mount covers it', async () => {
        withMounts({'Z:': '/srv/library/media'});
        const shell = fakeShell('linux');
        installDesktopShell(shell);

        await openPath('/srv/library/media/Series/Show #1/Test 100%.mkv');

        expect(shell.calls[0].args.path).toBe('/srv/library/media/Series/Show #1/Test 100%.mkv');
    });

    it('keeps the translation when the shell does not say which OS it runs on', async () => {
        withMounts({'z:': '/srv/library/media'});
        const shell = fakeShell(null);
        installDesktopShell(shell);

        await openPath('/srv/library/media/Series/ANIME/ep.mkv');

        expect(shell.calls[0].args.path).toBe('z:\\Series\\ANIME\\ep.mkv');
    });

    /** The packaged desktop app has no mounts: backend and shell share one machine. */
    it('leaves a path alone when nothing is mapped', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);

        await openPath('/home/user/media/ep.mkv');

        expect(shell.calls[0].args.path).toBe('/home/user/media/ep.mkv');
    });

    /**
     * "\" is a legal character in a POSIX filename, so the separator rewrite must never fire
     * on a genuinely POSIX path. It would corrupt the name rather than fix it.
     */
    it('never rewrites separators in a posix path', async () => {
        withMounts({'/mnt/media': '/srv/media'}, 'posix');
        const shell = fakeShell();
        installDesktopShell(shell);

        await openPath('/srv/media/odd\\name.mkv');

        expect(shell.calls[0].args.path).toBe('/mnt/media/odd\\name.mkv');
    });
});

describe('requestQuit', () => {
    /** tests/js/setup.js publishes a session-wide token; this is the one the page will send. */
    const TOKEN = 'test-csrf';

    function withToken() {
        document.head.innerHTML = `<meta name="csrf-token" content="${TOKEN}">`;
    }

    /**
     * Strip ALL THREE sources csrfToken() reads, to reach the no-session branch: appState,
     * the bootstrap object, and the meta tag. Clearing any one of them is not enough - the
     * first version of this test cleared two and still got the harness's token.
     */
    function withoutToken() {
        document.head.innerHTML = '';
        const bootstrap = window.mediaUiBootstrap;
        const stateToken = appState.csrfToken;
        window.mediaUiBootstrap = {...bootstrap, csrfToken: ''};
        appState.csrfToken = '';

        return () => {
            window.mediaUiBootstrap = bootstrap;
            appState.csrfToken = stateToken;
        };
    }

    it('reads a 200 as "the app is stopping"', async () => {
        withToken();
        const fetchImpl = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            json: () => Promise.resolve({ok: true}),
        });

        expect(await requestQuit(false, fetchImpl)).toEqual({verdict: 'quitting'});

        const [url, init] = fetchImpl.mock.calls[0];
        expect(url).toBe('/ui/system/power/quit');
        expect(init.headers['X-CSRF-Token']).toBe(TOKEN);
        expect(init.body.get('force')).toBeNull();
        expect(init.body.get('_csrf')).toBe(TOKEN);
    });

    it('sends force=1 on the second pass', async () => {
        withToken();
        const fetchImpl = vi.fn().mockResolvedValue({
            ok: true, status: 200, json: () => Promise.resolve({}),
        });

        await requestQuit(true, fetchImpl);

        expect(fetchImpl.mock.calls[0][1].body.get('force')).toBe('1');
        expect(fetchImpl.mock.calls[0][1].body.get('_csrf')).toBe(TOKEN);
    });

    it('carries the task names out of a 409 so the dialog can name them', async () => {
        withToken();
        const fetchImpl = vi.fn().mockResolvedValue({
            ok: false,
            status: 409,
            json: () => Promise.resolve({busy: true, tasks: 'Library Scan is'}),
        });

        expect(await requestQuit(false, fetchImpl)).toEqual({
            verdict: 'busy',
            tasks: 'Library Scan is',
        });
    });

    /**
     * Fail-closed. The endpoint answers `busy` with an EMPTY task list when it could not
     * find out what was running, and that must still read as busy - "could not check" is not
     * "nothing is running".
     */
    it('treats a busy answer with no task names as busy anyway', async () => {
        withToken();
        const fetchImpl = vi.fn().mockResolvedValue({
            ok: false,
            status: 409,
            json: () => Promise.resolve({busy: true, tasks: ''}),
        });

        expect(await requestQuit(false, fetchImpl)).toEqual({verdict: 'busy', tasks: ''});
    });

    it('reports an expired session as unreachable rather than as quitting', async () => {
        withToken();
        const fetchImpl = vi.fn().mockResolvedValue({
            ok: false,
            status: 403,
            json: () => Promise.resolve({error: 'Your session expired.'}),
        });

        expect(await requestQuit(false, fetchImpl)).toEqual({
            verdict: 'unreachable',
            detail: 'Your session expired.',
        });
    });

    /** A page with no token cannot post, and the shell has to be told at once. */
    it('answers immediately when the page has no session', async () => {
        const restore = withoutToken();
        const fetchImpl = vi.fn();

        try {
            expect(await requestQuit(false, fetchImpl)).toEqual({
                verdict: 'unreachable',
                detail: 'The window is signed out.',
            });
            expect(fetchImpl).not.toHaveBeenCalled();
        } finally {
            restore();
        }
    });

    /** A thrown fetch must not reach the shell as a rejection: it waits on this. */
    it('turns a network failure into a verdict', async () => {
        withToken();
        const fetchImpl = vi.fn().mockRejectedValue(new Error('offline'));

        const answer = await requestQuit(false, fetchImpl);

        expect(answer.verdict).toBe('unreachable');
        expect(answer.detail).toContain('offline');
    });

    it('survives a response with no JSON body', async () => {
        withToken();
        const fetchImpl = vi.fn().mockResolvedValue({
            ok: false,
            status: 500,
            json: () => Promise.reject(new Error('not json')),
        });

        expect(await requestQuit(false, fetchImpl)).toEqual({
            verdict: 'unreachable',
            detail: 'HTTP 500',
        });
    });
});

describe('notifyHostOfRestart', () => {
    /**
     * The other windows see only the port close, which reads as a stopped Server. The
     * broadcast names the sender, so the window that asked ignores its own copy.
     */
    it('broadcasts the restart with this window label', () => {
        const shell = fakeShell();
        const emitted = [];
        shell.event.emit = (name, payload) => {
            emitted.push({name, payload});
            return Promise.resolve();
        };
        shell.window = {getCurrentWindow: () => ({label: 'win-2'})};
        installDesktopShell(shell);

        document.body.dataset.launchId = 'served-by';
        expect(notifyHostOfRestart()).toBe(true);
        expect(emitted).toEqual([{name: SERVER_RESTARTING_EVENT, payload: {from: 'win-2', launch: 'served-by'}}]);
        delete document.body.dataset.launchId;
    });

    it('reports that nobody was listening in a browser tab', () => {
        installDesktopShell(null);

        expect(notifyHostOfRestart()).toBe(false);
    });

    /** A bridge that refuses the broadcast must not break the overlay the user is looking at. */
    it('does not let a refusing bridge break the overlay', () => {
        const shell = fakeShell();
        shell.event.emit = () => {
            throw new Error('no');
        };
        installDesktopShell(shell);

        expect(() => notifyHostOfRestart()).not.toThrow();
        expect(notifyHostOfRestart()).toBe(false);
    });

    /** desktop/src/main.rs emits the tray's restart under the same name. */
    it('uses the name the shell emits for the tray restart', async () => {
        const fs = await import('node:fs');
        const path = await import('node:path');
        const main = fs.readFileSync(path.resolve(__dirname, '../../desktop/src/main.rs'), 'utf8');

        expect(main).toContain(`"${SERVER_RESTARTING_EVENT}"`);
    });
});

describe('notifyHostOfShutdown', () => {
    /**
     * THE BRIDGE IS THE ONLY HOST TEST, AND `window.chrome.webview` MUST STAY UNUSED.
     *
     * There was a second branch here for the C# shell, which posted a raw string to
     * `window.chrome.webview`. It went with that shell in 2026-08, but inside Tauri on
     * Windows the webview IS WebView2, so that object exists here too and `postMessage` on it
     * is how Tauri's own IPC travels. A raw string sent into it is swallowed as a malformed
     * IPC message: the shell never learns the app stopped and sits over a dead server, which
     * is the exact bug the shutdown notice was added to fix. So these tests plant a working
     * `chrome.webview` on purpose and assert nothing ever reaches it.
     *
     * @param {(message: unknown) => void} postMessage
     * @returns {() => void} undo
     */
    function plantWebView2(postMessage) {
        const host = /** @type {any} */ (window);
        const had = 'chrome' in host;
        const previous = host.chrome;
        host.chrome = {webview: {postMessage}};

        return () => {
            if (had) {
                host.chrome = previous;
            } else {
                delete host.chrome;
            }
        };
    }

    it('tells the shell through the bridge, never through WebView2', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        const posted = [];
        const undo = plantWebView2((m) => posted.push(m));

        try {
            expect(notifyHostOfShutdown()).toBe(true);
        } finally {
            undo();
        }

        expect(shell.calls).toEqual([{command: 'shutdown_notice', args: undefined}]);
        expect(posted, 'the WebView2 channel must not be used inside Tauri').toEqual([]);
    });

    /**
     * A browser tab has no bridge, and planting a WebView2 channel must not make one appear.
     * That is the whole of the removed branch, asserted as a negative.
     */
    it('reports that nobody was listening in a browser tab', () => {
        installDesktopShell(null);
        const posted = [];
        const undo = plantWebView2((m) => posted.push(m));

        try {
            expect(notifyHostOfShutdown()).toBe(false);
        } finally {
            undo();
        }

        expect(posted, 'a browser tab has no host, whatever chrome.webview looks like')
            .toEqual([]);
    });

    /** A bridge that refuses the call must not break the overlay the user is looking at. */
    it('does not let a refusing bridge break the overlay', () => {
        const shell = fakeShell();
        shell.core.invoke = () => Promise.reject(new Error('no'));
        installDesktopShell(shell);

        expect(() => notifyHostOfShutdown()).not.toThrow();
        expect(notifyHostOfShutdown()).toBe(true);
    });
});

describe('Ctrl+N opens another window', () => {
    /** @param {Partial<KeyboardEventInit>} init */
    function pressKey(init) {
        const event = new KeyboardEvent('keydown', {bubbles: true, cancelable: true, ...init});
        document.dispatchEvent(event);

        return event;
    }

    it('asks the shell for a new window and swallows the webview default', () => {
        const shell = fakeShell();
        installDesktopShell(shell);

        const event = pressKey({key: 'n', ctrlKey: true});

        expect(shell.calls.some((call) => call.command === 'new_window')).toBe(true);
        // Without this the webview's OWN Ctrl+N also fires, opening a second chromeless
        // window at the page's URL beside the one the shell just made.
        expect(event.defaultPrevented).toBe(true);
    });

    it('accepts the shifted capital the keyboard actually reports', () => {
        const shell = fakeShell();
        installDesktopShell(shell);

        // With Caps Lock on, `key` is 'N' even without Shift. Matching only 'n' would make
        // the shortcut silently stop working for anyone who left Caps Lock down.
        pressKey({key: 'N', ctrlKey: true});

        expect(shell.calls.some((call) => call.command === 'new_window')).toBe(true);
    });

    it('does not fire on a held key, which would open a window per repeat', () => {
        const shell = fakeShell();
        installDesktopShell(shell);

        pressKey({key: 'n', ctrlKey: true, repeat: true});

        expect(shell.calls.some((call) => call.command === 'new_window')).toBe(false);
    });

    it('leaves other chords alone', () => {
        const shell = fakeShell();
        installDesktopShell(shell);

        pressKey({key: 'n'});
        pressKey({key: 'n', ctrlKey: true, shiftKey: true});
        pressKey({key: 'n', ctrlKey: true, altKey: true});
        pressKey({key: 'm', ctrlKey: true});

        expect(shell.calls.some((call) => call.command === 'new_window')).toBe(false);
    });

    it('does nothing at all in a browser tab', () => {
        installDesktopShell(null);

        // The browser's own Ctrl+N (a new browser window) must still work. Preventing it
        // here would break a standard shortcut to call a command that does not exist.
        expect(pressKey({key: 'n', ctrlKey: true}).defaultPrevented).toBe(false);
    });
});

/**
 * The busy question, drawn by the page.
 *
 * The shell sends `shell://quit-busy` once the app says a task is running. The page draws the
 * question in the app's own modal, says "shown" at once so the shell does not fall back to its
 * native dialog, and then sends the person's choice under the same id.
 */
describe('the busy question', () => {
    function replies(tauri) {
        return tauri.calls.filter((call) => call.command === 'quit_busy_reply').map((call) => call.args);
    }

    function ask(tauri, id = 4, tasks = 'Library Scan is') {
        tauri.listeners.get('shell://quit-busy')({payload: {id, tasks}});
    }

    function button(selector) {
        return document.querySelector(selector);
    }

    afterEach(() => {
        document.querySelectorAll('.confirm-backdrop').forEach((el) => el.remove());
    });

    it('draws the question in the app modal and says it is shown', async () => {
        const tauri = fakeShell();
        installDesktopShell(tauri);

        ask(tauri);

        expect(document.querySelector('.confirm-dialog')).not.toBeNull();
        expect(document.querySelector('.confirm-dialog__message').textContent).toBe('Library Scan is still running.');
        await vi.waitFor(() => expect(replies(tauri)).toEqual([{id: 4, reply: 'shown'}]));
    });

    it('names the three choices the native dialog offers', () => {
        const tauri = fakeShell();
        installDesktopShell(tauri);

        ask(tauri);

        expect(button('.confirm-dialog__ok').textContent.trim()).toBe('Keep Running');
        expect(button('.confirm-dialog__ok').classList.contains('btn--primary-warning')).toBe(true);
        expect(button('.confirm-dialog__alt').textContent.trim()).toBe('Quit Anyway');
        // Quitting interrupts the work and loses nothing for good, so it is not red.
        expect(button('.confirm-dialog__alt').classList.contains('btn--danger')).toBe(false);
        expect(button('.confirm-dialog__cancel').textContent.trim()).toBe('Cancel');
    });

    it('still warns when the app could not say what is running', () => {
        const tauri = fakeShell();
        installDesktopShell(tauri);

        ask(tauri, 4, '  ');

        expect(document.querySelector('.confirm-dialog__message').textContent).toBe('Work is still running.');
    });

    for (const [selector, reply] of [
        ['.confirm-dialog__alt', 'quit'],
        ['.confirm-dialog__ok', 'keep'],
        ['.confirm-dialog__cancel', 'cancel'],
    ]) {
        it(`sends ${reply} for its button`, async () => {
            const tauri = fakeShell();
            installDesktopShell(tauri);
            ask(tauri);

            button(selector).click();

            await vi.waitFor(() => expect(replies(tauri)).toEqual([
                {id: 4, reply: 'shown'},
                {id: 4, reply},
            ]));
        });
    }

    it('cancels on Escape, which keeps the window open', async () => {
        const tauri = fakeShell();
        installDesktopShell(tauri);
        ask(tauri);

        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));

        await vi.waitFor(() => expect(replies(tauri).at(-1)).toEqual({id: 4, reply: 'cancel'}));
    });

    /** A second close asks again, and the question already up answers it without a second modal. */
    it('answers a repeated ask for the same question without drawing it twice', async () => {
        const tauri = fakeShell();
        installDesktopShell(tauri);

        ask(tauri);
        ask(tauri);

        expect(document.querySelectorAll('.confirm-dialog')).toHaveLength(1);
        await vi.waitFor(() => expect(replies(tauri)).toEqual([
            {id: 4, reply: 'shown'},
            {id: 4, reply: 'shown'},
        ]));
    });

    /** The shell fell back to its own dialog, so the page's question comes down unanswered. */
    it('takes the question down when the shell withdraws it, and sends no choice', async () => {
        const tauri = fakeShell();
        installDesktopShell(tauri);
        ask(tauri);
        await vi.waitFor(() => expect(replies(tauri)).toHaveLength(1));

        tauri.listeners.get('shell://quit-busy-closed')({payload: 4});

        await vi.waitFor(() => expect(document.querySelector('.confirm-backdrop--leaving')).not.toBeNull());
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(replies(tauri)).toEqual([{id: 4, reply: 'shown'}]);
    });

    it('ignores a withdrawal of a question it is not showing', async () => {
        const tauri = fakeShell();
        installDesktopShell(tauri);
        ask(tauri, 5);

        tauri.listeners.get('shell://quit-busy-closed')({payload: 4});
        button('.confirm-dialog__cancel').click();

        await vi.waitFor(() => expect(replies(tauri).at(-1)).toEqual({id: 5, reply: 'cancel'}));
    });

    /** A malformed ask cannot be answered by id, so the shell's bound decides it. */
    it('draws nothing for an ask without an id', () => {
        const tauri = fakeShell();
        installDesktopShell(tauri);

        tauri.listeners.get('shell://quit-busy')({payload: {tasks: 'Library Scan is'}});

        expect(document.querySelector('.confirm-dialog')).toBeNull();
        expect(replies(tauri)).toEqual([]);
    });
});
