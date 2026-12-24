/**
 * Task terminal events as OS notifications.
 *
 * Mirrors: web/assets/js/app/desktop-notify.js
 *
 * The rule worth testing is the NEGATIVE one: nothing may be announced while the user is
 * looking at the app. The page already reports every terminal event, so a toast on top of
 * that is the same sentence twice. One of them outside the window they are reading.
 */

import {beforeEach, describe, expect, it, vi} from 'vitest';

import {
    installDesktopNotifications,
    notificationFor,
    RUN_SENTENCE_SHOWN,
    resetDesktopNotifyForTests,
    setNotificationPlatform,
    shouldAnnounce,
} from 'app/desktop-notify';

/** A stand-in for `window.__TAURI__`, recording what was asked of the host. */
function fakeShell() {
    const calls = [];

    return {
        calls,
        core: {
            invoke: (command, args) => {
                calls.push({command, args});

                return Promise.resolve(null);
            },
        },
    };
}

/** jsdom reports the document focused by default; both states are needed here. */
function pretendFocus({focused, hidden = false}) {
    document.hasFocus = () => focused;
    Object.defineProperty(document, 'visibilityState', {
        configurable: true,
        get: () => (hidden ? 'hidden' : 'visible'),
    });
}

function finished(overrides = {}) {
    return {
        task_job_id: 42,
        task_key: '70f261a3',
        task_label: 'Import Files',
        status: 'completed',
        message: 'Imported 12 files.',
        ...overrides,
    };
}

/** Fire the event the way mercure.js does. A JSON STRING, not an object. */
function emit(payload) {
    window.dispatchEvent(new CustomEvent('task-progress-event', {
        detail: typeof payload === 'string' ? payload : JSON.stringify(payload),
    }));
}

beforeEach(() => {
    resetDesktopNotifyForTests();
    vi.clearAllMocks();
    pretendFocus({focused: false});
});

describe('installDesktopNotifications', () => {
    it('does nothing at all in a browser tab', () => {
        expect(installDesktopNotifications(null)).toBe(false);
        expect(installDesktopNotifications({})).toBe(false);
        expect(installDesktopNotifications({core: {}})).toBe(false);
    });

    /**
     * The command, not `window.__TAURI__.notification.sendNotification`. That shim falls
     * back to the WEB Notification API, which in a webview means a permission prompt at best
     * and silence at worst; the plugin command goes to notify-rust and out as a real toast.
     */
    it('raises the notification through the plugin command', () => {
        const shell = fakeShell();
        installDesktopNotifications(shell);

        emit(finished());

        expect(shell.calls).toHaveLength(1);
        expect(shell.calls[0].command).toBe('plugin:notification|notify');
        expect(shell.calls[0].args.options).toEqual({
            title: 'Import Files finished',
            body: 'Imported 12 files.',
        });
    });

    /** Install Update ends once Setup runs, and the update is not finished then. */
    it('gives the title of a run whose work goes on without it', () => {
        const shell = fakeShell();
        installDesktopNotifications(shell);

        emit(finished({task_label: 'Install Update', message: 'Tabularr 9.9 is being installed.', notice_title: 'Tabularr is updating'}));

        expect(shell.calls[0].args.options).toEqual({title: 'Tabularr is updating', body: 'Tabularr 9.9 is being installed.'});
    });

    /** The whole point of the feature's restraint. */
    it('says nothing while the user is looking at the app', () => {
        const shell = fakeShell();
        installDesktopNotifications(shell);
        pretendFocus({focused: true});

        emit(finished());

        expect(shell.calls).toHaveLength(0);
    });

    /**
     * A window fully visible behind the editor someone is typing in is `visible`; only focus
     * tells the two apart, so focus is what decides.
     */
    it('announces to an unfocused window even when it is visible', () => {
        const shell = fakeShell();
        installDesktopNotifications(shell);
        pretendFocus({focused: false, hidden: false});

        emit(finished());

        expect(shell.calls).toHaveLength(1);
    });

    it('says nothing about a task that is still running', () => {
        const shell = fakeShell();
        installDesktopNotifications(shell);

        emit(finished({status: 'running', percent: 40}));

        expect(shell.calls).toHaveLength(0);
    });

    /**
     * A run nobody started, such as a scheduled Check for Updates that found nothing new, is
     * marked so by the worker and raises no notification, because the Events page and the
     * badges report it.
     */
    it('says nothing about a run the worker marks as raising no notification', () => {
        const shell = fakeShell();
        installDesktopNotifications(shell);

        emit(finished({task_label: 'Check for Updates', message: '0.1.0 is the newest release.', desktop_notice: false}));
        emit(finished({task_job_id: 44, status: 'failed', desktop_notice: false}));

        expect(shell.calls).toHaveLength(0);
    });

    it('announces a run the worker marks as raising a notification', () => {
        const shell = fakeShell();
        installDesktopNotifications(shell);

        emit(finished({task_label: 'Check for Updates', message: 'Update available: 0.2.0.', desktop_notice: true}));

        expect(shell.calls).toHaveLength(1);
        expect(shell.calls[0].args.options.title).toBe('Check for Updates finished');
    });

    /**
     * A terminal event can arrive twice. A reconnecting Mercure subscriber replays the
     * topic's last message. Two identical toasts for one finished job reads as a bug.
     */
    it('announces one finished job once', () => {
        const shell = fakeShell();
        installDesktopNotifications(shell);

        emit(finished());
        emit(finished());

        expect(shell.calls).toHaveLength(1);
    });

    /**
     * The reaper publishes the final update of a run whose worker is gone, and the background
     * runner publishes it again when it was watching that run, so one failure is announced once.
     */
    it('announces a run the reaper ended once, though the runner repeats its final update', () => {
        const shell = fakeShell();
        installDesktopNotifications(shell);
        const reaped = {status: 'failed', message: 'The task stopped unexpectedly. Its worker process is no longer running.'};

        emit(finished(reaped));
        emit(finished({...reaped, percent: 10}));

        expect(shell.calls).toHaveLength(1);
    });

    it('still announces a different job', () => {
        const shell = fakeShell();
        installDesktopNotifications(shell);

        emit(finished());
        emit(finished({task_job_id: 43}));

        expect(shell.calls).toHaveLength(2);
    });

    it('survives a payload that is not JSON at all', () => {
        const shell = fakeShell();
        installDesktopNotifications(shell);

        emit('not json {');

        expect(shell.calls).toHaveLength(0);
    });

    /** A host that throws must not take the other progress listeners down with it. */
    it('does not let a throwing host escape into the event handler', () => {
        const shell = fakeShell();
        shell.core.invoke = () => {
            throw new Error('no host');
        };
        installDesktopNotifications(shell);

        expect(() => emit(finished())).not.toThrow();
    });
});

/**
 * The Linux window hands each finish to the shell. Every window's page hears every finished
 * task, and only the shell knows whether another window has focus or announced it already.
 */
describe('the Linux window', () => {
    /** A shell that answers `notify_task`, and records what was asked. */
    function linuxShell(answer) {
        const calls = [];

        return {
            calls,
            core: {
                invoke: (command, args) => {
                    calls.push({command, args});

                    return command === 'notify_task' ? answer(args) : Promise.resolve(null);
                },
            },
        };
    }

    const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

    it('hands the job, its title and its body to the shell, and nothing to the plugin', async () => {
        const shell = linuxShell(() => Promise.resolve(true));
        installDesktopNotifications(shell);
        setNotificationPlatform('linux');

        emit(finished());
        await settle();

        expect(shell.calls).toEqual([{
            command: 'notify_task',
            args: {key: '42:completed', title: 'Import Files finished', body: 'Imported 12 files.'},
        }]);
    });

    /** Another window has focus, or raised it already. The shell answers false and that is all. */
    it('raises nothing more when the shell keeps the claim', async () => {
        const shell = linuxShell(() => Promise.resolve(false));
        installDesktopNotifications(shell);
        setNotificationPlatform('linux');

        emit(finished());
        await settle();

        expect(shell.calls.map((call) => call.command)).toEqual(['notify_task']);
    });

    /** The old binary keeps running after an upgrade replaced the page, and has no command. */
    it('falls back to the plugin with the app icon when the shell does not know the command', async () => {
        const shell = linuxShell(() => Promise.reject(new Error('unknown command')));
        installDesktopNotifications(shell);
        setNotificationPlatform('linux');

        emit(finished());
        await settle();

        expect(shell.calls.map((call) => call.command)).toEqual(['notify_task', 'plugin:notification|notify']);
        expect(shell.calls[1].args.options.icon).toBe('com.tabularr.tabularr');
    });

    /** The macOS window claims each notification across its windows, as the Linux one does. */
    it('hands the macOS notification to the shell as well', async () => {
        const shell = linuxShell(() => Promise.resolve(true));
        installDesktopNotifications(shell);
        setNotificationPlatform('macos');

        emit(finished());
        await settle();

        expect(shell.calls.map((call) => call.command)).toEqual(['notify_task']);
    });

    /** Windows keeps raising straight away, with no claim and no icon name. */
    it('leaves the Windows window as it was', () => {
        const shell = fakeShell();
        installDesktopNotifications(shell);
        setNotificationPlatform('windows');

        emit(finished());

        expect(shell.calls.map((call) => call.command)).toEqual(['plugin:notification|notify']);
        expect(shell.calls[0].args.options.icon).toBeUndefined();
    });
});

describe('shouldAnnounce', () => {
    it('covers the three terminal statuses worth interrupting for', () => {
        pretendFocus({focused: false});

        for (const status of ['completed', 'completed_with_errors', 'failed']) {
            resetDesktopNotifyForTests();
            expect(shouldAnnounce(finished({status})), status).toBe(true);
        }
    });

    /**
     * A cancel is something the user just did. Telling them about it is an echo, and it is
     * still a terminal status everywhere else in the app, so this exclusion has to be
     * deliberate and stay deliberate.
     */
    it('says nothing about a job the user canceled', () => {
        pretendFocus({focused: false});

        expect(shouldAnnounce(finished({status: 'canceled'}))).toBe(false);
    });
});

describe('notificationFor', () => {
    it('names the task by the label the event carries', () => {
        expect(notificationFor(finished({task_key: 'bb3ab062', task_label: 'Library Scan'})).title)
            .toBe('Library Scan finished');
    });

    it('distinguishes the three endings', () => {
        expect(notificationFor(finished({status: 'failed'})).title).toBe('Import Files failed');
        expect(notificationFor(finished({status: 'completed_with_errors'})).title)
            .toBe('Import Files finished with errors');
        expect(notificationFor(finished()).title).toBe('Import Files finished');
    });

    /**
     * The task's own closing sentence is the body when it wrote one: it says what happened,
     * which a status word cannot.
     */
    it('writes a name the closing sentence marks as its words alone', () => {
        expect(notificationFor(finished({message: '1 file waits in \u2061Staged Files\u2062.'})).body).toBe('1 file waits in Staged Files.');
    });

    it('prefers the task closing sentence to a generic line', () => {
        expect(notificationFor(finished()).body).toBe('Imported 12 files.');
        expect(notificationFor(finished({message: '   '})).body).toBe('Tabularr');
    });

    /**
     * A run's sentence past 600 characters, which only a tool's output or a long path makes, is
     * cut at a word with an ellipsis, as the Task Dashboard row and a chat notification cut it,
     * because Run Info shows the whole sentence.
     */
    it('cuts a long closing sentence at the bound the dashboard keeps', () => {
        const long = 'The title folder "A Title of an Ordinary Length (2019)" keeps its name. '.repeat(100).trim();
        const body = notificationFor(finished({message: long})).body;
        expect(body.length).toBeLessThanOrEqual(RUN_SENTENCE_SHOWN + 1);
        expect(body.endsWith('…')).toBe(true);
        expect(long.startsWith(body.slice(0, -1))).toBe(true);
    });

    /**
     * The bound counts characters as `RunSentence::SHOWN` does in PHP, so a character past U+FFFF,
     * such as an emoji in a file name, counts once and is never cut in half, which would leave a
     * lone surrogate that the desktop app cannot carry to the system's notification.
     */
    it('cuts a long sentence without spaces between whole characters', () => {
        const long = 'x'.repeat(RUN_SENTENCE_SHOWN - 1) + '\u{1F600}'.repeat(10);
        const body = notificationFor(finished({message: long})).body;
        expect(body.isWellFormed()).toBe(true);
        expect(body).toBe('x'.repeat(RUN_SENTENCE_SHOWN - 1) + '\u{1F600}…');
    });

    it('shows nothing for an event that names no task', () => {
        expect(notificationFor(finished({task_label: ''}))).toBeNull();
    });
});
