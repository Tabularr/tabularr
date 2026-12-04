/**
 * Which host opens a file on the machine the user is sitting at.
 *
 * Mirrors: web/assets/js/app/desktop-open.js
 *
 * The three desktop actions have TWO routes now. The shell's direct call to the OS, and a
 * POST for a browser tab that is running on the same machine as the server. Picking the wrong
 * one is silent in both directions: in the shell it would turn a local call into a request,
 * and in a browser it would call a bridge that is not there and reject into a `void`.
 */

import {beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/csrf', () => ({postJson: vi.fn(), csrfToken: () => 'token'}));

import {postJson} from 'app/csrf';
import {installDesktopShell, resetDesktopShellForTests} from 'app/desktop-shell';
import {canOpenOnThisMachine, isLocalClient, openOnThisMachine, revealLabel} from 'app/desktop-open';

/** A shell whose three verbs are recorded rather than performed. */
function fakeShell(platform = 'windows') {
    const invoked = [];

    return {
        invoked,
        core: {
            invoke: (name, args) => {
                if (name !== 'get_open_action' && name !== 'shell_info') {
                    invoked.push({name, args});
                }
                if (name === 'shell_info') {
                    return Promise.resolve({desktop: true, platform, version: '0.1.0'});
                }

                return Promise.resolve(null);
            },
            Channel: class {},
        },
        event: {listen: () => Promise.resolve(() => {})},
    };
}

/** @param {object} payload */
function jsonResponse(payload, status = 200) {
    return Promise.resolve({
        ok: status >= 200 && status < 300,
        status,
        json: () => Promise.resolve(payload),
    });
}

beforeEach(() => {
    resetDesktopShellForTests();
    vi.clearAllMocks();
    document.documentElement.className = '';
    document.body.innerHTML = '';
});

describe('the reveal row name', () => {
    it('is the Finder name in the Mac window', async () => {
        installDesktopShell(fakeShell('macos'));
        await Promise.resolve();
        await Promise.resolve();

        expect(revealLabel()).toBe('Show in Finder');
    });

    it('stays generic in the Windows window and in a browser tab', async () => {
        installDesktopShell(fakeShell('windows'));
        await Promise.resolve();
        await Promise.resolve();
        expect(revealLabel()).toBe('Show in File Manager');

        resetDesktopShellForTests();
        installDesktopShell(null);
        document.documentElement.classList.add('is-local-client');
        expect(revealLabel()).toBe('Show in File Manager');
    });
});

describe('who can open a file on this machine', () => {
    it('nobody, in a browser pointed at a remote server', () => {
        installDesktopShell(null);

        expect(isLocalClient()).toBe(false);
        expect(canOpenOnThisMachine()).toBe(false);
    });

    it('the shell, whatever the page was told about the client', () => {
        installDesktopShell(fakeShell());

        expect(canOpenOnThisMachine()).toBe(true);
    });

    /**
     * The class the server renders for a loopback request. It is what the context menu
     * keys the three items on, so this is the same question the menu asks.
     */
    it('a browser tab on the machine the app runs on', () => {
        installDesktopShell(null);
        document.documentElement.classList.add('is-local-client');

        expect(isLocalClient()).toBe(true);
        expect(canOpenOnThisMachine()).toBe(true);
    });
});

describe('opening', () => {
    /**
     * THE SHELL WINS WHEN THERE IS ONE, even though both routes would work inside it. The
     * shell's is a direct call in the window's own process; the server's has to travel and
     * be authorized.
     */
    it('goes straight to the OS inside the shell, with no request at all', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        document.documentElement.classList.add('is-local-client');

        const done = await openOnThisMachine('desktop-open', 'F:/Media/film.mkv');

        expect(done.ok).toBe(true);
        expect(shell.invoked.map((call) => call.name)).toEqual(['open_path']);
        expect(postJson).not.toHaveBeenCalled();
    });

    it('maps each menu action to the shell verb it means', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);

        await openOnThisMachine('desktop-open-with', 'F:/Media/film.mkv');
        await openOnThisMachine('desktop-reveal', 'F:/Media/film.mkv');

        expect(shell.invoked.map((call) => call.name))
            .toEqual(['open_with', 'reveal_in_file_manager']);
    });

    /**
     * The browser-tab route, and the reason it exists: someone who opens
     * http://localhost:7676 in Firefox on their media box is in the same position the window
     * is, and could not open their own files before this.
     */
    it('posts to the server from a local browser tab', async () => {
        installDesktopShell(null);
        document.documentElement.classList.add('is-local-client');
        postJson.mockReturnValue(jsonResponse({ok: true}));

        const done = await openOnThisMachine('desktop-open', '/media/Films/film.mkv');

        expect(done.ok).toBe(true);
        expect(postJson).toHaveBeenCalledWith(
            '/ui/desktop/open',
            // The endpoint's own vocabulary, not the menu's `desktop-` prefixed one.
            {action: 'open', path: '/media/Films/film.mkv'}, expect.any(Function),
        );
    });

    it('sends the endpoint vocabulary for all three', async () => {
        installDesktopShell(null);
        document.documentElement.classList.add('is-local-client');
        postJson.mockReturnValue(jsonResponse({ok: true}));

        await openOnThisMachine('desktop-open-with', '/media/a.mkv');
        await openOnThisMachine('desktop-reveal', '/media/a.mkv');

        expect(postJson.mock.calls.map(([, body]) => body.action)).toEqual(['open-with', 'reveal']);
    });

    /**
     * A REFUSAL HAS TO CARRY ITS SENTENCE. The endpoint refuses a non-loopback request even
     * when the page offered the item, a tab left open on a laptop that moved networks, and
     * silence there is indistinguishable from the menu item being broken.
     */
    it('reports what the server refused', async () => {
        installDesktopShell(null);
        document.documentElement.classList.add('is-local-client');
        postJson.mockReturnValue(jsonResponse(
            {ok: false, error: 'This only works from a browser on the machine Tabularr runs on.'},
            403,
        ));

        const done = await openOnThisMachine('desktop-open', '/media/a.mkv');

        expect(done).toEqual({
            ok: false,
            error: 'This only works from a browser on the machine Tabularr runs on.',
        });
    });

    it('reports a request that could not be made at all', async () => {
        installDesktopShell(null);
        document.documentElement.classList.add('is-local-client');
        postJson.mockRejectedValue(new Error('offline'));

        const done = await openOnThisMachine('desktop-open', '/media/a.mkv');

        expect(done.ok).toBe(false);
        expect(done.error).toBe('Tabularr’s server could not be reached. Check that Tabularr is still running and that this computer can reach it, then try again.');
    });

    /** Neither host: no request, and a sentence rather than a rejected promise. */
    it('refuses in a browser pointed at a remote server', async () => {
        installDesktopShell(null);

        const done = await openOnThisMachine('desktop-open', '/media/a.mkv');

        expect(done.ok).toBe(false);
        expect(postJson).not.toHaveBeenCalled();
    });

    it('refuses a row with no path before asking anybody', async () => {
        installDesktopShell(fakeShell());

        const done = await openOnThisMachine('desktop-open', '');

        expect(done.ok).toBe(false);
        expect(postJson).not.toHaveBeenCalled();
    });
});
