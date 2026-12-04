/**
 * The system menu's recovery rule, and the two registrations that make the module run
 * at all.
 *
 * Mirrors: web/assets/js/app/system-menu.js
 */

import {describe, expect, it} from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

import {installDesktopShell} from 'app/desktop-shell';
import {
    answeredByTheApp,
    initSystemMenu,
    RECOVERY_TIMEOUT_MS,
    recoveryDecision,
    SHUTDOWN_DOWN_POLLS,
    SHUTDOWN_TIMEOUT_MS,
    shutdownDecision,
} from 'app/system-menu';

const repoRoot = path.resolve(__dirname, '../..');

describe('recoveryDecision', () => {
    /**
     * The rule the whole overlay exists for. The server answers "intent recorded", not
     * "I have stopped". The supervisor only notices the intent file on its next poll.
     * So there is always a window where /api/health still answers from the process that
     * is about to die. Reloading then puts the user back on the dying server.
     */
    it('does not reload on a success before the app has been seen down', () => {
        expect(recoveryDecision({sawDown: false, elapsedMs: 0}, true)).toBe('wait');
        expect(recoveryDecision({sawDown: false, elapsedMs: 3000}, true)).toBe('wait');
    });

    it('keeps waiting while the app is down', () => {
        expect(recoveryDecision({sawDown: true, elapsedMs: 5000}, false)).toBe('wait');
    });

    it('reloads on the first success after the app was seen down', () => {
        expect(recoveryDecision({sawDown: true, elapsedMs: 5000}, true)).toBe('reload');
    });

    /**
     * A restart that never completes must stop pretending. The timeout only applies
     * while still waiting. A recovery detected on the very same poll wins, because the
     * app demonstrably came back.
     */
    it('gives up after the timeout when the app has not come back', () => {
        expect(recoveryDecision({sawDown: true, elapsedMs: RECOVERY_TIMEOUT_MS}, false)).toBe('timeout');
        expect(recoveryDecision({sawDown: false, elapsedMs: RECOVERY_TIMEOUT_MS}, true)).toBe('timeout');
    });

    it('prefers a completed recovery over the timeout', () => {
        expect(recoveryDecision({sawDown: true, elapsedMs: RECOVERY_TIMEOUT_MS + 60000}, true)).toBe('reload');
    });
});

/**
 * The launch id, and the race it exists to close.
 *
 * `sawDown` is a SAMPLE taken once a second, so it cannot observe a restart that
 * finishes faster than the gap between two polls. When none lands inside the window the
 * flag never sets and the overlay waits out its whole two-minute timeout over an app that
 * came back immediately. Measured on a Windows VM: it reproduced on one attempt and not
 * the next, which is what a race looks like from the outside.
 *
 * The id is not a sample. The supervisor mints one per launch and exports it at fork, so
 * a different id is proof of a different run of the server no matter what the polls
 * happened to catch.
 */
describe('recoveryDecision — launch id', () => {
    it('reloads on a changed launch id even though the app was never seen down', () => {
        expect(recoveryDecision(
            {sawDown: false, elapsedMs: 1000, launchId: 'aaaa'}, true, 'bbbb',
        )).toBe('reload');
    });

    it('keeps waiting while the same launch is still answering', () => {
        expect(recoveryDecision(
            {sawDown: false, elapsedMs: 1000, launchId: 'aaaa'}, true, 'aaaa',
        )).toBe('wait');
    });

    /**
     * Absence is not change, on either side. An unsupervised server (`php -S`) reports ""
     * on every poll and the page carries "" too; treating that as a difference would
     * reload instantly, on the still-running old process, which is the exact thing the
     * down-then-up rule was written to prevent.
     */
    it('does not treat a missing id as a changed one', () => {
        expect(recoveryDecision(
            {sawDown: false, elapsedMs: 1000, launchId: ''}, true, '',
        )).toBe('wait');
        expect(recoveryDecision(
            {sawDown: false, elapsedMs: 1000, launchId: ''}, true, 'bbbb',
        )).toBe('wait');
        expect(recoveryDecision(
            {sawDown: false, elapsedMs: 1000, launchId: 'aaaa'}, true, '',
        )).toBe('wait');
    });

    it('still falls back to down-then-up when no id is available', () => {
        expect(recoveryDecision(
            {sawDown: true, elapsedMs: 5000, launchId: ''}, true, '',
        )).toBe('reload');
    });

    /** A poll that did not answer proves nothing, whatever id came with it. */
    it('ignores an id reported by a failed poll', () => {
        expect(recoveryDecision(
            {sawDown: false, elapsedMs: 1000, launchId: 'aaaa'}, false, 'bbbb',
        )).toBe('wait');
    });

    it('prefers a changed id over the timeout', () => {
        expect(recoveryDecision(
            {sawDown: false, elapsedMs: RECOVERY_TIMEOUT_MS + 60000, launchId: 'aaaa'}, true, 'bbbb',
        )).toBe('reload');
    });
});

/**
 * /api/health answers 503 while the app waits for a person at its gate. The overlay must
 * still reload into the page that says why, and must not take a proxy's 503 for the app.
 */
describe('answeredByTheApp', () => {
    it('takes any success', () => {
        expect(answeredByTheApp(200, null)).toBe(true);
    });

    it('takes a 503 that names the app', () => {
        expect(answeredByTheApp(503, {ok: false, service: 'tabularr', status: 'failed'})).toBe(true);
    });

    it('refuses a 503 from anything else', () => {
        expect(answeredByTheApp(503, null)).toBe(false);
        expect(answeredByTheApp(503, {service: 'another-app'})).toBe(false);
        expect(answeredByTheApp(502, {service: 'tabularr'})).toBe(false);
    });
});

/**
 * A module reaches the browser only if it is BOTH in layout.php's $mods list (which
 * builds the import map) and imported by main.js. Miss either and nothing errors.
 * The feature is simply inert, which is the documented failure mode for JS in this app.
 *
 * Asserted as a floor on the real files rather than on a copy of the list, so a future
 * rename or an accidental deletion fails here instead of in a browser.
 */
describe('system-menu registration', () => {
    it('is listed in layout.php $mods so the import map resolves it', () => {
        const layout = fs.readFileSync(path.join(repoRoot, 'src/Web/Views/layout.php'), 'utf8');
        const modsLine = layout.match(/\$mods\s*=\s*\[[\s\S]*?\];/);

        expect(modsLine, '$mods array not found in layout.php').not.toBeNull();
        expect(modsLine[0]).toContain("'system-menu'");
    });

    it('is imported and invoked by main.js', () => {
        const main = fs.readFileSync(path.join(repoRoot, 'web/assets/js/app/main.js'), 'utf8');

        expect(main).toMatch(/import\s*\{[^}]*initSystemMenu[^}]*\}\s*from\s*["']app\/system-menu["']/);
        expect(main).toMatch(/initSystemMenu\s*\(\s*\)/);
    });

    it('has a module file for the import map entry to point at', () => {
        expect(fs.existsSync(path.join(repoRoot, 'web/assets/js/app/system-menu.js'))).toBe(true);
    });

    /**
     * The stylesheet has the same all-or-nothing failure mode as the JS: layout.php
     * only emits sheets named in $cssLayers, and an unlisted one is never fetched. The
     * menu would still render. As unstyled buttons stacked in the topbar.
     */
    it('has a stylesheet listed in layout.php $cssLayers', () => {
        const layout = fs.readFileSync(path.join(repoRoot, 'src/Web/Views/layout.php'), 'utf8');
        const layers = layout.match(/\$cssLayers\s*=\s*\[[\s\S]*?\n {4}\];/);

        expect(layers, '$cssLayers array not found in layout.php').not.toBeNull();
        expect(layers[0]).toContain("'system-menu'");
        expect(fs.existsSync(path.join(repoRoot, 'web/assets/css/app/system-menu.css'))).toBe(true);
    });
});

/**
 * Red is only for what does not come back. Shut Down stops Tabularr until it is started again
 * and loses nothing, so its row is orange, as its confirmation is.
 */
describe('Shut Down tone', () => {
    it('is an orange row with an orange confirmation', () => {
        const layout = fs.readFileSync(path.join(repoRoot, 'src/Web/Views/layout.php'), 'utf8');
        const button = layout.match(/<button\b[^>]*data-power-action="shutdown"[\s\S]*?<\/button>/);

        expect(button, 'the Shut Down button was not found in layout.php').not.toBeNull();
        expect(button[0]).toContain('menu-item--warning');
        expect(button[0]).not.toContain('menu-item--danger');
        expect(button[0]).toContain('data-confirm-variant="warning"');
    });
});

/**
 * The toggle carries aria-haspopup="menu" and the panel role="menu". That pair is a
 * promise of arrow-key behavior, not decoration. These run against the real module in
 * jsdom with the same ids/classes layout.php renders.
 */
describe('system menu keyboard navigation', () => {
    /** @param {string[]} labels One .system-menu-item button per label; none = the unsupervised note. */
    function buildMenu(labels) {
        const rows = labels.length > 0
            ? labels.map((label) =>
                `<button type="button" class="system-menu-item" role="menuitem">${label}</button>`).join('')
            : '<div class="system-menu-unavailable" role="none">needs a supervised launch</div>';

        document.body.innerHTML =
            '<div class="system-menu" id="system-menu">'
            + '<button type="button" class="system-menu-toggle" id="system-menu-toggle"'
            + ' aria-haspopup="menu" aria-expanded="false" aria-controls="system-menu-panel">toggle</button>'
            + `<div class="system-menu-panel" id="system-menu-panel" role="menu" hidden>${rows}</div>`
            + '</div>';

        initSystemMenu();

        return {
            toggle: document.getElementById('system-menu-toggle'),
            panel: document.getElementById('system-menu-panel'),
            items: Array.from(document.querySelectorAll('.system-menu-item')),
        };
    }

    /** @param {Element} target */
    function press(target, key) {
        target.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true}));
    }

    it('ArrowDown on the closed toggle opens the panel and focuses the first item', () => {
        const {toggle, panel, items} = buildMenu(['Sign out', 'Restart app', 'Shut down']);

        press(toggle, 'ArrowDown');

        expect(panel.hidden).toBe(false);
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        expect(document.activeElement).toBe(items[0]);
    });

    it('ArrowUp on the closed toggle opens the panel and focuses the last item', () => {
        const {toggle, items} = buildMenu(['Sign out', 'Restart app', 'Shut down']);

        press(toggle, 'ArrowUp');

        expect(document.activeElement).toBe(items[2]);
    });

    it('arrows move focus through the items and wrap at both ends', () => {
        const {toggle, panel, items} = buildMenu(['Sign out', 'Restart app', 'Shut down']);
        press(toggle, 'ArrowDown');

        press(panel, 'ArrowDown');
        expect(document.activeElement).toBe(items[1]);

        press(panel, 'ArrowDown');
        press(panel, 'ArrowDown');
        expect(document.activeElement, 'wraps from the last item to the first').toBe(items[0]);

        press(panel, 'ArrowUp');
        expect(document.activeElement, 'wraps from the first item to the last').toBe(items[2]);
    });

    it('Home and End jump to the first and last item', () => {
        const {toggle, panel, items} = buildMenu(['Sign out', 'Restart app', 'Shut down']);
        press(toggle, 'ArrowDown');

        press(panel, 'End');
        expect(document.activeElement).toBe(items[2]);

        press(panel, 'Home');
        expect(document.activeElement).toBe(items[0]);
    });

    it('Escape closes the panel and returns focus to the toggle', () => {
        const {toggle, panel} = buildMenu(['Sign out', 'Restart app']);
        press(toggle, 'ArrowDown');

        press(document, 'Escape');

        expect(panel.hidden).toBe(true);
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(toggle);
    });

    /**
     * The page-wide Escape fallthrough (global-events.js, registered on
     * DOMContentLoaded. I.e. after this module's import-time listener) treats any
     * Escape that reaches it as "no surface is open": it closes the detail panel and
     * blurs the focused element. It cannot guard against the menu itself, because by
     * the time it runs the menu is already closed. So the menu must consume the press.
     */
    it('consumes the Escape that closed the menu so later listeners never see it', () => {
        const {toggle} = buildMenu(['Sign out', 'Restart app']);
        let leaked = false;
        const spy = (e) => { if (e.key === 'Escape') { leaked = true; } };
        document.addEventListener('keydown', spy);
        try {
            press(toggle, 'ArrowDown');
            press(document, 'Escape');
            expect(leaked, 'Escape on an open menu must not reach the page fallthrough').toBe(false);

            press(document, 'Escape');
            expect(leaked, 'Escape on a CLOSED menu is not the menu\'s to consume').toBe(true);
        } finally {
            document.removeEventListener('keydown', spy);
        }
    });

    /**
     * The unsupervised, auth-off variant renders a note and no items at all. The arrow
     * handlers must be inert there, not throw on an empty list.
     */
    it('does nothing on a panel with no items', () => {
        const {toggle, panel} = buildMenu([]);
        toggle.focus();

        press(toggle, 'ArrowDown');
        press(panel, 'ArrowDown');
        press(panel, 'End');

        expect(panel.hidden, 'the panel still opens — only the focus moves are inert').toBe(false);
        expect(document.activeElement).toBe(toggle);
    });
});

/**
 * Telling App mode's window that the app is quitting.
 *
 * In a browser tab a shutdown leaves the tab showing an overlay, which is right. The tab
 * is all that is left. In App mode the window IS the program, so it has to go too; without
 * this the window sat over a server that had already gone and had to be closed by hand.
 *
 * The message has to be sent at the moment the request succeeds. Once the server has
 * drained there is nothing left to ask and nothing left to answer.
 */
describe('shutdown tells App mode’s window to close', () => {
    /**
     * The host is the Tauri bridge. It used to be `window.chrome.webview`, faked here by
     * planting an object on `window`. That host was the C# shell and both went in 2026-08.
     *
     * @param {((command: string) => void)|undefined} invoked
     * Records the commands the shell receives, or undefined for a browser tab.
     * @param {string} titleBar The window buttons the page has, which only the desktop app shows.
     */
    function buildAndShutDown(invoked, successful = true, titleBar = '') {
        document.body.innerHTML =
            '<div class="system-menu" id="system-menu">'
            + '<button type="button" class="system-menu-toggle" id="system-menu-toggle"'
            + ' aria-haspopup="menu" aria-expanded="false" aria-controls="system-menu-panel">toggle</button>'
            + '<div class="system-menu-panel" id="system-menu-panel" role="menu" hidden></div>'
            + '</div>' + titleBar;
        initSystemMenu();

        installDesktopShell(invoked === undefined ? null : {
            core: {
                invoke: (command) => {
                    if (command !== 'get_open_action' && command !== 'shell_info') {
                        invoked(command);
                    }

                    return Promise.resolve(null);
                },
            },
            event: {listen: () => Promise.resolve(() => {})},
        });

        try {
            document.getElementById('system-menu-panel').dispatchEvent(new CustomEvent('htmx:afterRequest', {
                bubbles: true,
                detail: {
                    successful,
                    pathInfo: {requestPath: '/ui/system/power/shutdown'},
                    xhr: {responseText: '{}'},
                },
            }));
        } finally {
            installDesktopShell(null);
        }

        return document.getElementById('power-overlay');
    }

    it("carries the window's own buttons, which the overlay covers in the page's title bar", () => {
        const controls = '<div data-window-controls><button type="button" data-window-action="close"></button></div>';
        const overlay = buildAndShutDown(() => {}, true, controls);

        expect(document.querySelectorAll('[data-window-action="close"]')).toHaveLength(2);
        expect(overlay.querySelectorAll('.power-overlay-bar [data-window-action="close"]')).toHaveLength(1);
        expect(buildAndShutDown(() => {}).querySelector('[data-window-action]'), 'a page with none').toBeNull();
    });

    it('tells the host exactly once when running inside the window', () => {
        const commands = [];
        const overlay = buildAndShutDown((command) => commands.push(command));

        expect(commands, 'the shell listens for exactly this command').toEqual(['shutdown_notice']);
        expect(overlay.textContent).toContain('This window closes once Tabularr has stopped.');
    });

    /**
     * `window.__TAURI__` exists ONLY inside the shell, so its absence is the whole test for
     * "this is an ordinary browser tab". No install mode is plumbed into the template.
     */
    it('says the server-mode thing in a browser tab, and does not throw', () => {
        const overlay = buildAndShutDown(undefined);

        expect(overlay.textContent).toContain('This page reports when Tabularr has stopped');
        expect(overlay.textContent).not.toContain('This window closes');
    });

    /**
     * Inside Tauri `window.chrome.webview` is present too, because the webview IS WebView2.
     * A browser tab that happens to expose one must not be mistaken for the host. That
     * confusion is why the C# shell's branch had to go rather than stay as a fallback.
     */
    it('is not fooled by a chrome.webview with no bridge behind it', () => {
        const host = /** @type {any} */ (window);
        const had = 'chrome' in host;
        const previous = host.chrome;
        host.chrome = {webview: {postMessage: () => {
            throw new Error('nothing may reach this');
        }}};

        try {
            const overlay = buildAndShutDown(undefined);

            expect(overlay.textContent).toContain('This page reports when Tabularr has stopped');
        } finally {
            if (had) {
                host.chrome = previous;
            } else {
                delete host.chrome;
            }
        }
    });

    /**
     * A host that refuses the message must not break the overlay the user is looking at,
     * and the overlay must then say the thing that is still TRUE. Nobody took the message,
     * so nothing has promised to close this window.
     */
    it('survives a host that throws, and stops claiming the window will close', () => {
        const overlay = buildAndShutDown(() => {
            throw new Error('no');
        });

        expect(overlay.textContent).toContain('This page reports when Tabularr has stopped');
        expect(overlay.textContent).not.toContain('This window closes');
    });

    /**
     * The first paint is a claim about work in PROGRESS, so it has to look like one. It
     * used to be painted still, which is why a finished shutdown and a failed one were
     * the same picture.
     */
    it('shows the logo mark while the server is still going away', () => {
        const overlay = buildAndShutDown(undefined);
        const mark = overlay.querySelector('.power-overlay-mark');
        const icon = overlay.querySelector('.power-overlay-icon');

        expect(mark.classList.contains('spinner--lg')).toBe(true);
        expect(mark.querySelectorAll('.spinner__cell')).toHaveLength(9);
        expect(mark.hidden).toBe(false);
        expect(icon.hidden).toBe(true);
        expect(icon.classList.contains('is-done')).toBe(false);
    });

    /**
     * A restart from this menu tells the app's other windows, which would otherwise see only
     * the port close and offer Start over a restart already under way.
     */
    it('tells the other windows about a restart', () => {
        document.body.innerHTML =
            '<div class="system-menu" id="system-menu">'
            + '<button type="button" class="system-menu-toggle" id="system-menu-toggle"'
            + ' aria-haspopup="menu" aria-expanded="false" aria-controls="system-menu-panel">toggle</button>'
            + '<div class="system-menu-panel" id="system-menu-panel" role="menu" hidden></div>'
            + '</div>';
        initSystemMenu();
        const emitted = [];
        installDesktopShell({
            core: {invoke: () => Promise.resolve(null)},
            event: {
                listen: () => Promise.resolve(() => {}),
                emit: (name, payload) => {
                    emitted.push({name, payload});
                    return Promise.resolve();
                },
            },
            window: {getCurrentWindow: () => ({label: 'main'})},
        });

        try {
            document.getElementById('system-menu-panel').dispatchEvent(new CustomEvent('htmx:afterRequest', {
                bubbles: true,
                detail: {
                    successful: true,
                    pathInfo: {requestPath: '/ui/system/power/restart'},
                    xhr: {responseText: '{}'},
                },
            }));
        } finally {
            installDesktopShell(null);
        }

        expect(emitted).toEqual([{name: 'shell://server-restarting', payload: {from: 'main', launch: ''}}]);
    });

    /** A FAILED shutdown never happened, so nothing may be told to close. */
    it('says nothing to the host when the request failed', () => {
        const commands = [];
        buildAndShutDown((command) => commands.push(command), false);

        expect(commands).toEqual([]);
    });
});

/**
 * The shutdown half of the same problem recoveryDecision solves.
 *
 * A restart has to see the app go AND come back; a shutdown only owes the first half. The
 * overlay used to owe neither. It painted "shutting down" off the 200 and then said
 * nothing ever again, so a finished shutdown and a shutdown that never happened produced
 * one identical, motionless screen.
 */
describe('shutdownDecision', () => {
    it('keeps waiting while the server still answers', () => {
        expect(shutdownDecision({elapsedMs: 0, failedPolls: 0}, true)).toBe('wait');
        expect(shutdownDecision({elapsedMs: 4000, failedPolls: 0}, true)).toBe('wait');
    });

    /**
     * One failed poll is also what a single dropped frame looks like. Announcing a
     * shutdown off it would state something about the world that had not happened yet.
     */
    it('does not call it down on a single failed poll', () => {
        expect(shutdownDecision({elapsedMs: 1000, failedPolls: 1}, false)).toBe('wait');
    });

    it('calls it down once the failures reach the threshold', () => {
        expect(shutdownDecision({elapsedMs: 2000, failedPolls: SHUTDOWN_DOWN_POLLS}, false)).toBe('down');
        expect(shutdownDecision({elapsedMs: 2000, failedPolls: SHUTDOWN_DOWN_POLLS + 3}, false)).toBe('down');
    });

    /** A server still answering after the whole budget did not do what it said it would. */
    it('gives up on a server that never stops', () => {
        expect(shutdownDecision({elapsedMs: SHUTDOWN_TIMEOUT_MS, failedPolls: 0}, true)).toBe('timeout');
    });

    /**
     * Down beats the deadline. A shutdown that completes on the very last poll is a
     * SUCCESS, and reporting it as "the app is still running" would be exactly backwards.
     */
    it('prefers down over timeout when both are true', () => {
        expect(shutdownDecision(
            {elapsedMs: SHUTDOWN_TIMEOUT_MS + 10000, failedPolls: SHUTDOWN_DOWN_POLLS},
            false,
        )).toBe('down');
    });
});
