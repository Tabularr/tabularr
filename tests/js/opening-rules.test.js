/**
 * Tests for opening-rules.js: the fetch-once Default Apps rule cache and what an extension
 * resolves to on this host.
 *
 * Mirrors: web/assets/js/app/opening-rules.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/json-request', () => ({requestJson: vi.fn()}));

import {requestJson} from 'app/json-request';
import {installDesktopShell, resetDesktopShellForTests} from 'app/desktop-shell';
import {installOpeningRules, knownUserAppNames, missingAppNote, resetOpeningRulesForTests, resolveOpenAction} from 'app/opening-rules';

/** Every shell event listener the fake shell was handed, by event name. */
let shellListeners = {};

/** A stand-in for `window.__TAURI__`, answering `list_user_apps` with the given names. */
function fakeShell(userAppNames = []) {
    shellListeners = {};
    return {
        core: {
            invoke: (command) => {
                if (command === 'list_user_apps') {
                    return Promise.resolve(userAppNames.map((name) => ({name, program: `C:/Apps/${name}.exe`, missing: false})));
                }
                return Promise.resolve(null);
            },
        },
        event: {
            listen: (event, handler) => {
                shellListeners[event] = handler;
                return Promise.resolve(() => {});
            },
        },
    };
}

/**
 * What `requestJson()` resolves with for `GET /ui/opening-rules`: its own envelope around the
 * controller's `ApiResponder::ok()` body, one row per argument (each `[group, extensions,
 * choice]`), plus an "Everything Else" row at the end naming `everythingElseChoice`.
 *
 * @param {Array<[string, string[], object]>} rows
 * @param {object} everythingElseChoice
 */
function rulesResponse(rows, everythingElseChoice) {
    return {
        ok: true,
        data: {
            ok: true,
            data: {
                rows: [
                    ...rows.map(([group, extensions, choice]) => ({group, extensions, everything_else: false, choice})),
                    {group: 'Everything Else', extensions: [], everything_else: true, choice: everythingElseChoice},
                ],
            },
            error: null,
        },
    };
}

beforeEach(() => {
    resetOpeningRulesForTests();
    resetDesktopShellForTests();
    document.documentElement.className = '';
});

afterEach(() => {
    resetOpeningRulesForTests();
    resetDesktopShellForTests();
    document.documentElement.className = '';
});

describe('resolveOpenAction() before any rule has loaded', () => {
    it('falls back to Preview for any extension', () => {
        expect(resolveOpenAction('mkv')).toEqual({type: 'view', view: 'preview'});
        expect(resolveOpenAction('exe')).toEqual({type: 'view', view: 'preview'});
    });
});

describe('installOpeningRules()', () => {
    it('matches an extension to its own rule over Everything Else, case-insensitively and with or without a leading dot', async () => {
        vi.mocked(requestJson).mockResolvedValue(rulesResponse(
            [['Subtitles', ['srt', 'ass'], {kind: 'subtitle_manager'}]],
            {kind: 'preview'},
        ));

        await installOpeningRules();

        expect(resolveOpenAction('SRT')).toEqual({type: 'view', view: 'subtitle_manager'});
        expect(resolveOpenAction('.srt')).toEqual({type: 'view', view: 'subtitle_manager'});
        expect(resolveOpenAction('mkv')).toEqual({type: 'view', view: 'preview'});
    });

    it('resolves to Preview when the fetch fails', async () => {
        vi.mocked(requestJson).mockResolvedValue({ok: false, data: null});

        await installOpeningRules();

        expect(resolveOpenAction('mkv')).toEqual({type: 'view', view: 'preview'});
    });

    it('resolves to Preview when the fetch rejects', async () => {
        vi.mocked(requestJson).mockRejectedValue(new Error('network error'));

        await installOpeningRules();

        expect(resolveOpenAction('mkv')).toEqual({type: 'view', view: 'preview'});
    });
});

describe('a rule choosing Default App or Ask Each Time', () => {
    beforeEach(() => {
        vi.mocked(requestJson).mockResolvedValue(rulesResponse(
            [
                ['Video', ['mkv'], {kind: 'default_app', browser_fallback: 'preview'}],
                ['Documents', ['pdf'], {kind: 'ask', browser_fallback: 'none'}],
            ],
            {kind: 'preview'},
        ));
    });

    it('resolves to the OS action in the shell', async () => {
        installDesktopShell(fakeShell());
        await installOpeningRules();

        expect(resolveOpenAction('mkv')).toEqual({type: 'default_app'});
        expect(resolveOpenAction('pdf')).toEqual({type: 'ask'});
    });

    it('resolves to the OS action on a loopback browser tab too', async () => {
        document.documentElement.classList.add('is-local-client');
        await installOpeningRules();

        expect(resolveOpenAction('mkv')).toEqual({type: 'default_app'});
        expect(resolveOpenAction('pdf')).toEqual({type: 'ask'});
    });

    it('falls back to its browser fallback off this machine', async () => {
        await installOpeningRules();

        expect(resolveOpenAction('mkv')).toEqual({type: 'view', view: 'preview'});
        expect(resolveOpenAction('pdf')).toEqual({type: 'none'});
    });
});

describe('a rule choosing one of this machine\'s own apps', () => {
    beforeEach(() => {
        vi.mocked(requestJson).mockResolvedValue(rulesResponse(
            [['Video', ['mkv'], {kind: 'user_app', user_app_name: 'VLC', browser_fallback: 'preview'}]],
            {kind: 'preview'},
        ));
    });

    it('resolves to the named app once the shell knows it by that name', async () => {
        installDesktopShell(fakeShell(['VLC', 'MPV']));
        await installOpeningRules();

        expect(resolveOpenAction('mkv')).toEqual({type: 'user_app', name: 'VLC'});
        expect(knownUserAppNames().sort()).toEqual(['MPV', 'VLC']);
    });

    it('falls back when the shell no longer knows an app by that name, and says so', async () => {
        installDesktopShell(fakeShell(['MPV']));
        await installOpeningRules();

        const action = resolveOpenAction('mkv');
        expect(action).toEqual({type: 'view', view: 'preview', missingApp: 'VLC'});
        expect(missingAppNote(action)).toBe(
            'VLC is not on this computer, so this file opened in Preview. Add it on Settings\u00A0→\u00A0Desktop →\u00A0Your\u00A0Apps.',
        );
    });

    it('follows an app added or removed in any window', async () => {
        installDesktopShell(fakeShell(['MPV']));
        await installOpeningRules();

        shellListeners['user-apps-changed']({payload: [{name: 'VLC', program: 'C:/vlc.exe', missing: false}]});
        expect(resolveOpenAction('mkv')).toEqual({type: 'user_app', name: 'VLC'});

        shellListeners['user-apps-changed']({payload: []});
        expect(resolveOpenAction('mkv')).toEqual({type: 'view', view: 'preview', missingApp: 'VLC'});
    });

    it('says nothing when the rule ran its own choice', async () => {
        installDesktopShell(fakeShell(['VLC']));
        await installOpeningRules();

        expect(missingAppNote(resolveOpenAction('mkv'))).toBe('');
    });

    it('falls back on a loopback browser tab, which cannot launch a named program', async () => {
        document.documentElement.classList.add('is-local-client');
        await installOpeningRules();

        expect(resolveOpenAction('mkv')).toEqual({type: 'view', view: 'preview'});
        expect(knownUserAppNames()).toEqual([]);
    });
});
