/**
 * The topbar system menu: open/close behavior, and the overlay that covers the page
 * while the app restarts.
 *
 * Both halves live here because they are one feature. The overlay exists because the menu's
 * two power items take the server away from under the page that clicked them. The desktop
 * window raises the same overlay when its Server goes away by any other road, through
 * app/desktop-server, and only there does it carry Start and Close buttons.
 *
 * The server's answer to a power request records the intent rather than reporting that the
 * app has gone. Only the network reports that, so after a restart the overlay polls
 * `/api/health` and waits for a down-then-up transition. Reloading on the first success
 * reloads into the old process, which is still running: the supervisor polls for the intent
 * file, so there is always a window between the 200 arriving here and the server stopping.
 *
 * In the desktop window the page never reloads on a health answer. Any program that took the
 * port can give one, and a page it then serves holds the shell's commands. The shell asks who
 * holds the port and says when the Server is back, and only that reloads the page.
 */

import {parsePayload} from "app/json-payload";
import {APP_NAME, extractErrorMessage} from "app/core";
import {iconClasses} from "app/icons";
import {spinnerHtml} from "app/spinner";
import {bindMenuButton} from "app/menu-button";
import {
    notifyHostOfRestart as notifyDesktopHostOfRestart,
    notifyHostOfShutdown as notifyDesktopHostOfShutdown,
} from "app/desktop-shell";
import {toast} from "app/toast";
import {registerShortcut} from "app/shortcuts";
import {registerActions} from "app/actions";

registerActions({
    "system.restart": restartThroughMenu,
});

/** How often the overlay probes /api/health while waiting for the app to come back. */
export const RECOVERY_POLL_INTERVAL_MS = 1000;

/** How long to wait for a restart before offering a manual reload instead. */
export const RECOVERY_TIMEOUT_MS = 120000;

/**
 * How long to wait for a shutdown to actually take the server away before saying so
 * plainly instead of going on claiming it is happening.
 *
 * It is generous, because a shutdown is not instant. The supervisor polls the intent file
 * and the app then drains whatever it was serving. Two minutes is the budget a restart gets,
 * for the reason it gets it: this is the same wait without the coming-back-up half.
 */
export const SHUTDOWN_TIMEOUT_MS = 120000;

/**
 * How many polls in a row have to fail before the overlay states the app is down.
 *
 * It is two rather than one. That the app has shut down is a claim about the world, and one
 * failed fetch is also what a dropped wireless frame looks like, so one would announce a
 * shutdown that has not happened, on a server still draining. Two failures in a row cost one
 * extra second and no single lost packet can produce them.
 */
export const SHUTDOWN_DOWN_POLLS = 2;

/**
 * What the overlay does after one health poll. It is pure, so the rule is testable without
 * timers, a DOM or a server.
 *
 * Two independent proofs say the app restarted, and neither covers the other. A changed
 * launch id is the authority wherever it is available: the supervisor mints one per launch
 * and exports it at fork, so a different id means a different run of the server, which
 * App\Core\Lifecycle\LaunchId owns. Seeing the app down and then up is the other, and it is
 * the only one available where nothing is supervising, because a bare `php -S` exports no id.
 *
 * The id is what makes this correct rather than likely. `sawDown` samples once a second and
 * cannot observe a restart that finishes faster than that, and where no poll lands inside the
 * gap it stays false, so the overlay waits out its whole two-minute timeout over an app that
 * has come back. It reproduces on one attempt and not the next, which is a race rather than a
 * broken check.
 *
 * A missing id is not a changed id, so both sides have to be non-empty to count. An
 * unsupervised server reports "" every time, and that reads as no information rather than as
 * a restart on the first poll.
 *
 * @param {{sawDown: boolean, elapsedMs: number, launchId?: string}} state
 * @param {boolean} pollSucceeded whether /api/health answered
 * @param {string} [polledLaunchId] the id that poll reported, or "" or absent when unknown
 * @returns {"wait" | "reload" | "timeout"}
 */
export function recoveryDecision(state, pollSucceeded, polledLaunchId) {
    if (pollSucceeded) {
        const baseline = state.launchId || "";
        const observed = polledLaunchId || "";
        if (baseline !== "" && observed !== "" && baseline !== observed) {
            return "reload";
        }
        if (state.sawDown) {
            return "reload";
        }
    }

    return state.elapsedMs >= RECOVERY_TIMEOUT_MS ? "timeout" : "wait";
}

/**
 * What the overlay does after one health poll while the app is shutting down.
 *
 * It mirrors {@link recoveryDecision} and is pure for the reason that one is. A restart waits
 * for down and then up, where a shutdown owes the first half alone, so the proof it has
 * finished is that the server has stopped answering.
 *
 * The server's 200 to the power request records the intent rather than reporting that the app
 * has gone. The supervisor polls for that intent file and the app drains whatever it was
 * serving first. Without this poll the overlay states that the app is shutting down and then
 * says nothing again, whether the shutdown took a second or never happened.
 *
 * @param {{elapsedMs: number, failedPolls: number}} state
 * @param {boolean} pollSucceeded whether /api/health answered
 * @returns {"wait" | "down" | "timeout"}
 */
export function shutdownDecision(state, pollSucceeded) {
    if (!pollSucceeded && state.failedPolls >= SHUTDOWN_DOWN_POLLS) {
        return "down";
    }

    // A server still answering after the whole budget is the case worth interrupting for.
    // The request succeeded, so something downstream of it did not happen.
    return state.elapsedMs >= SHUTDOWN_TIMEOUT_MS ? "timeout" : "wait";
}

/** Paths the two menu items post to, mapped to what the overlay should say. */
const POWER_PATHS = {
    "/ui/system/power/restart": "restart",
    "/ui/system/power/shutdown": "shutdown",
};

/**
 * Tells App mode's window that the app is shutting itself down.
 *
 * It is sent from here, at the moment the shutdown request succeeds. Once the server has
 * drained there is nothing left to ask and nothing left to answer, and the window then sits
 * over a dead app showing an overlay. A restart is not reported, because the window stays
 * open for one and the page reloads itself when the launch id changes.
 *
 * Which host it is, and how to reach it, belongs to app/desktop-shell.js rather than to this
 * module. Inside Tauri the webview is also WebView2, so a `window.chrome.webview` test says
 * yes to a host that is not listening for the message.
 *
 * @returns {boolean} true when a host window was there to be told
 */
function notifyHostOfShutdown() {
    return notifyDesktopHostOfShutdown();
}

/**
 * Builds the full-screen overlay element on the first call and returns it.
 *
 * @returns {HTMLElement}
 */
function ensureOverlay() {
    let overlay = document.getElementById("power-overlay");
    if (overlay) {
        return overlay;
    }

    overlay = document.createElement("div");
    overlay.id = "power-overlay";
    overlay.className = "power-overlay";
    overlay.setAttribute("role", "status");
    overlay.setAttribute("aria-live", "polite");
    overlay.innerHTML =
        "<div class=\"power-overlay-bar\"></div>"
        + "<div class=\"power-overlay-box\">"
        + spinnerHtml({large: true, extra: "power-overlay-mark"})
        + "<i class=\"power-overlay-icon\" aria-hidden=\"true\"></i>"
        + "<p class=\"power-overlay-title\"></p>"
        + "<p class=\"power-overlay-detail\"></p>"
        + "<div class=\"power-overlay-actions\" hidden></div>"
        + "</div>";
    document.body.appendChild(overlay);
    showWindowButtons(overlay);

    // A reload over a Server that is not there lands on the webview's own error page, which
    // has no overlay, no Start and no way back, so the reload key is spent while the overlay
    // is up. Registered last, this handler runs before the window's own reload. The page
    // reloads itself once the Server answers.
    registerShortcut("page.reload", "system-menu", {
        whileEditing: true,
        overSurfaces: true,
        run: () => isPowerOverlayShowing(),
    });

    return overlay;
}

/**
 * Puts the window's own Minimize, Maximize, and Close over the overlay.
 *
 * In the desktop app the page draws the title bar, and the overlay covers it. A window can be
 * moved and closed whatever its Server does, so the overlay carries a title bar of its own, whose
 * buttons app/desktop-window answers. A page with no such buttons has none to copy, and a browser
 * hides the copies as it hides the originals.
 *
 * @param {HTMLElement} overlay
 */
function showWindowButtons(overlay) {
    const controls = document.querySelector("[data-window-controls]");
    if (controls) {
        overlay.querySelector(".power-overlay-bar")?.appendChild(controls.cloneNode(true));
    }
}

/**
 * One button under the overlay's text.
 *
 * @typedef {{label: string, primary?: boolean, run: () => void}} OverlayAction
 */

/**
 * Replaces the buttons under the overlay's text. An empty list hides the row.
 *
 * @param {HTMLElement} overlay
 * @param {OverlayAction[]} actions
 */
function setOverlayActions(overlay, actions) {
    const row = /** @type {HTMLElement | null} */ (overlay.querySelector(".power-overlay-actions"));
    if (!row) {
        return;
    }

    row.replaceChildren(...actions.map(function (action) {
        const button = document.createElement("button");
        button.type = "button";
        button.className = action.primary ? "btn btn--primary" : "btn btn--ghost";
        button.textContent = action.label;
        button.addEventListener("click", action.run);
        return button;
    }));
    row.hidden = actions.length === 0;

    const first = /** @type {HTMLButtonElement | null} */ (row.querySelector("button"));
    first?.focus();
}

/** The power symbol a settled overlay wears when it has nothing more specific to say. */
const OVERLAY_DEFAULT_ICON = "fa-solid fa-power-off";

/**
 * Paints one state of the overlay: the logo mark over its text while it waits, and an icon
 * once the wait is over.
 *
 * @param {HTMLElement} overlay
 * @param {string} title
 * @param {string} detail
 * @param {boolean} waiting whether the overlay waits, which the logo mark says
 * @param {string} [icon] the full icon class string from `app/icons` of a settled state, or
 *        the power symbol when it is omitted.
 * @param {"" | "done" | "problem"} [tone] the icon's color. It is separate from the glyph,
 *        because the two answer different questions, which are what happened and whether that
 *        was the good outcome, and the warning triangle is one glyph in the catalog either
 *        way.
 */
function paintOverlay(overlay, title, detail, waiting, icon, tone) {
    const titleEl = overlay.querySelector(".power-overlay-title");
    const detailEl = overlay.querySelector(".power-overlay-detail");
    const iconEl = /** @type {HTMLElement | null} */ (overlay.querySelector(".power-overlay-icon"));
    const markEl = /** @type {HTMLElement | null} */ (overlay.querySelector(".power-overlay-mark"));
    if (titleEl) {
        titleEl.textContent = title;
    }
    if (detailEl) {
        detailEl.textContent = detail;
    }
    if (markEl) {
        markEl.hidden = !waiting;
    }
    if (iconEl) {
        // It is rebuilt rather than patched, because the glyph and the tint are one statement
        // about the same moment, and a leftover from the previous one, such as a green power
        // symbol, reads as a state that never existed.
        iconEl.hidden = waiting;
        iconEl.className = "power-overlay-icon " + (icon || OVERLAY_DEFAULT_ICON);
        iconEl.classList.toggle("is-done", tone === "done");
        iconEl.classList.toggle("is-problem", tone === "problem");
    }
    setOverlayActions(overlay, []);
    overlay.classList.add("is-visible");
}

/**
 * The wait the overlay is running now. A later wait retires an earlier one, so a restart
 * raised over a stop does not leave the stop's poll painting over it.
 */
let currentWait = 0;

/**
 * Whether the desktop shell decides when the Server is back. app/desktop-server sets it, and
 * then no health answer reloads the page.
 */
let recoveryByShell = false;

/** Hands the restart overlay's reload to the desktop shell's `shell://server-back`. */
export function recoverThroughTheShell() {
    recoveryByShell = true;
}

/** What /api/health's `service` says, so a 503 carrying it is the app and not a proxy. */
const HEALTH_SERVICE = "tabularr";

/**
 * Whether a health answer came from the app.
 *
 * Any 2xx does. So does a 503 whose body names the app, which is the app waiting for a person
 * at its gate, and the reload then shows the page that says why. A 503 from a reverse proxy
 * whose upstream is still down names nothing.
 *
 * @param {number} status the HTTP status
 * @param {any} payload the parsed body, or null when it did not parse
 * @returns {boolean}
 */
export function answeredByTheApp(status, payload) {
    if (status >= 200 && status < 300) {
        return true;
    }

    return status === 503 && payload !== null && typeof payload === "object" && payload.service === HEALTH_SERVICE;
}

/**
 * Probes /api/health once, resolving true when {@link answeredByTheApp} does.
 *
 * The request busts the cache, because the question is whether this moment's server answers,
 * and a cached 200 from before the restart ends the wait at once.
 *
 * @returns {Promise<boolean>}
 */
function pollHealth() {
    return fetch("/api/health?_probe=" + Date.now(), {cache: "no-store"})
        .then(function (response) {
            if (!response.ok && response.status !== 503) {
                return {ok: false, launchId: ""};
            }
            // The body carries the launch id, so it is read. A 200 with an unparseable body
            // is still proof the server is answering, which is the more important of the two
            // signals, and losing that to a JSON error turns a working restart into a
            // two-minute wait.
            return response.json()
                .then(function (payload) {
                    const ok = answeredByTheApp(response.status, payload);
                    return {ok: ok, launchId: ok ? String((payload && payload.launch) || "") : ""};
                })
                .catch(function () {
                    return {ok: response.ok, launchId: ""};
                });
        })
        .catch(function () {
            return {ok: false, launchId: ""};
        });
}

/**
 * Covers the page, waits for the app to come back, then reloads into it.
 *
 * It is exported because the system menu is not the only thing that takes the server away. On
 * a platform where the database file cannot be replaced while it is open, a restore stages
 * the incoming database and restarts the app to apply it, which
 * App\Backup\BackupService::deferToNextBoot does. The overlay and the down-then-up rule
 * are the same, and only what started it differs.
 */
export function showRestartOverlay() {
    serverMode = recoveryByShell ? "restarting" : "";
    const overlay = ensureOverlay();
    paintOverlay(
        overlay,
        "Restarting Tabularr",
        "This page reloads by itself once Tabularr is back.",
        true,
    );
    if (recoveryByShell) {
        waitForTheShell(overlay);
        return;
    }
    waitForRecovery(overlay);
}

/**
 * Waits for the shell to say the Server is back, through {@link serverIsBack}, and says so
 * plainly when it has not after the restart's whole budget.
 *
 * @param {HTMLElement} overlay
 */
function waitForTheShell(overlay) {
    const wait = ++currentWait;

    window.setTimeout(function () {
        if (wait !== currentWait) {
            return;
        }
        paintStillWaiting(overlay);
    }, RECOVERY_TIMEOUT_MS);
}

/**
 * The restart overlay's last word when the app has not come back.
 *
 * @param {HTMLElement} overlay
 */
function paintStillWaiting(overlay) {
    paintOverlay(
        overlay,
        "Still waiting for Tabularr",
        "It has not come back yet. Check the server log, then reload this page.",
        false,
    );
}

/**
 * Covers the page, waits for the server to go, then says that it has gone.
 *
 * Saying so is the load-bearing half. An overlay that paints a shutting-down message the
 * instant the request answers 200 and then says nothing more shows the same motionless screen
 * for a shutdown that finished and for one that failed without a word, and the honest reading
 * of that screen is that the app has hung.
 *
 * @param {boolean} inAppWindow whether a host window was told to close itself. It usually
 *        takes the page with it before this finishes, and the wait still runs, because a host
 *        that ignored the message leaves the reader on this overlay.
 */
export function showShutdownOverlay(inAppWindow) {
    serverMode = "";
    const overlay = ensureOverlay();
    paintOverlay(
        overlay,
        "Shutting down",
        inAppWindow
            ? "Finishing up. This window closes once Tabularr has stopped."
            : "Finishing up. This page reports when Tabularr has stopped.",
        true,
    );
    waitForShutdown(overlay, inAppWindow);
}

/**
 * Polls until the server stops answering, then paints the finished state.
 *
 * @param {HTMLElement} overlay
 * @param {boolean} inAppWindow
 * @param {() => void} [onDown] paints the finished state in place of the shut-down message
 */
function waitForShutdown(overlay, inAppWindow, onDown) {
    const startedAt = Date.now();
    const wait = ++currentWait;
    let failedPolls = 0;

    const tick = function () {
        void pollHealth().then(function (health) {
            if (wait !== currentWait) {
                return;
            }
            failedPolls = health.ok ? 0 : failedPolls + 1;

            const decision = shutdownDecision(
                {elapsedMs: Date.now() - startedAt, failedPolls: failedPolls},
                health.ok,
            );

            if (decision === "down" && onDown) {
                onDown();
                return;
            }

            if (decision === "down") {
                paintOverlay(
                    overlay,
                    "Tabularr has shut down",
                    inAppWindow
                        ? "You can close this window."
                        : "Start it again on the computer it runs on.",
                    false,
                    iconClasses("status-success"),
                    "done",
                );
                return;
            }

            if (decision === "timeout") {
                paintOverlay(
                    overlay,
                    "Tabularr is still running",
                    "It accepted the request but has not stopped. The server log has the reason.",
                    false,
                    iconClasses("status-warning"),
                    "problem",
                );
                return;
            }

            window.setTimeout(tick, RECOVERY_POLL_INTERVAL_MS);
        });
    };

    window.setTimeout(tick, RECOVERY_POLL_INTERVAL_MS);
}

/** Watches for the app going away and coming back, then reloads into it. */
function waitForRecovery(overlay) {
    const startedAt = Date.now();
    const wait = ++currentWait;
    let sawDown = false;

    // The id of the launch that served this page rather than the one answering now. It is
    // taken from the document rather than from a first poll, because the restart may already
    // have happened by the time the overlay is up, and a baseline read then is the new
    // server's id, which matches every later poll and never fires.
    const launchId = (document.body && document.body.dataset.launchId) || "";

    const tick = function () {
        void pollHealth().then(function (health) {
            if (wait !== currentWait) {
                return;
            }
            const ok = health.ok;
            if (!ok) {
                sawDown = true;
            }

            const decision = recoveryDecision(
                {sawDown: sawDown, elapsedMs: Date.now() - startedAt, launchId: launchId},
                ok,
                health.launchId,
            );

            if (decision === "reload") {
                window.location.reload();
                return;
            }

            if (decision === "timeout") {
                paintStillWaiting(overlay);
                return;
            }

            window.setTimeout(tick, RECOVERY_POLL_INTERVAL_MS);
        });
    };

    window.setTimeout(tick, RECOVERY_POLL_INTERVAL_MS);
}

// The desktop window's Server going away by a road other than this menu.

/**
 * What the not-running overlay's buttons ask the shell to do.
 *
 * @typedef {{start: () => void, close: () => void}} ServerControls
 */

/**
 * What the overlay is saying about the Server, which decides what a shell report changes.
 * The empty string is the menu's own restart or shutdown in a browser tab, which no report
 * touches. `restarting` is a restart in the desktop window, which the shell ends.
 *
 * @type {"" | "stopping" | "down" | "starting" | "restarting"}
 */
let serverMode = "";

/** @type {ServerControls | null} */
let serverControls = null;

/**
 * Whether the overlay is on screen, whichever state it is in.
 *
 * @returns {boolean}
 */
export function isPowerOverlayShowing() {
    const overlay = document.getElementById("power-overlay");

    return overlay !== null && overlay.classList.contains("is-visible");
}

/**
 * Covers the page with the not-running state, with Start and Close.
 *
 * `stopping` is the tray's Stop Server, where the Server may still be draining, so the
 * overlay says it is stopping and waits for the port to go quiet first. The shell reports a
 * start through {@link reportServerStart}, and the page reloads once it says the Server is
 * back.
 *
 * @param {ServerControls} controls
 * @param {boolean} stopping
 */
export function showServerDownOverlay(controls, stopping) {
    serverControls = controls;
    const overlay = ensureOverlay();

    if (!stopping) {
        ++currentWait;
        paintServerDown(overlay);
        return;
    }

    serverMode = "stopping";
    paintOverlay(overlay, "Stopping " + APP_NAME + " Server", "Finishing up. This window says when it has stopped.", true);
    waitForShutdown(overlay, true, function () {
        paintServerDown(overlay);
    });
}

/**
 * Paints the not-running state and its two buttons.
 *
 * @param {HTMLElement} overlay
 * @param {string} [failure] what the shell said when a start gave up
 */
function paintServerDown(overlay, failure) {
    serverMode = "down";

    if (failure) {
        paintOverlay(overlay, APP_NAME + " Server did not start", failure, false, iconClasses("status-warning"), "problem");
    } else {
        paintOverlay(
            overlay,
            APP_NAME + " Server is not running",
            "Start it here, or close this window. This page comes back once the server answers.",
            false,
        );
    }

    setOverlayActions(overlay, [
        {
            label: "Start",
            primary: true,
            run: function () {
                serverMode = "starting";
                paintOverlay(overlay, "Starting " + APP_NAME + " Server", "This page comes back once it answers.", true);
                serverControls?.start();
            },
        },
        {
            label: "Close",
            run: function () {
                serverControls?.close();
            },
        },
    ]);
}

/**
 * Shows what the shell says about a start the overlay asked for.
 *
 * Progress replaces the detail line. A failure goes back to the not-running state with the
 * reason, so Start can be tried again. A report while the overlay is not starting is the
 * splash's vocabulary reaching a page that did not ask, and changes nothing.
 *
 * @param {"starting" | "failed"} kind
 * @param {string} text
 */
export function reportServerStart(kind, text) {
    if (serverMode !== "starting") {
        return;
    }
    const overlay = ensureOverlay();

    if (kind === "failed") {
        paintServerDown(overlay, text);
        return;
    }

    const detail = overlay.querySelector(".power-overlay-detail");
    if (detail && text !== "") {
        detail.textContent = text;
    }
}

/**
 * Reloads into the Server once the shell says it answers again, when the overlay is saying
 * it is gone or restarting.
 *
 * A shutdown overlay, and a restart in a browser tab, which keeps its launch-id rule, are left
 * alone.
 */
export function serverIsBack() {
    if (serverMode === "") {
        return;
    }
    ++currentWait;
    window.location.reload();
}

/** Forgets the overlay's Server state between tests. */
export function resetPowerOverlayForTests() {
    serverMode = "";
    serverControls = null;
    recoveryByShell = false;
    ++currentWait;
    document.getElementById("power-overlay")?.remove();
}

/**
 * Chooses the menu's own Restart for a button elsewhere on the page, so its confirmation, its
 * request and its overlay are the menu's. A menu with no Restart, which nothing supervises,
 * makes this do nothing.
 */
export function restartThroughMenu() {
    const item = /** @type {HTMLElement | null} */ (document.querySelector("#system-menu-panel [data-power-action=\"restart\"]"));
    item?.click();
}

export function initSystemMenu() {
    const root = document.getElementById("system-menu");
    const toggle = document.getElementById("system-menu-toggle");
    const panel = document.getElementById("system-menu-panel");

    if (!root || !toggle || !panel) {
        return;
    }

    // The button opens the menu, and the arrow keys, Escape, and a chosen row work it as they
    // work the Pages menu.
    bindMenuButton({root, toggle: "#system-menu-toggle", panel, items: ".system-menu-item"});

    // The power endpoints answer with hx-swap="none", so the outcome arrives here. It is read
    // rather than assumed, because a 409 from an unsupervised deployment and a 500 from a
    // failed write both amount to no success, and neither leaves the page pretending to
    // restart.
    panel.addEventListener("htmx:afterRequest", function (event) {
        const detail = /** @type {CustomEvent} */ (event).detail;
        const path = detail?.pathInfo?.requestPath;
        const action = path ? POWER_PATHS[path] : undefined;
        if (!action) {
            return;
        }

        if (!detail.successful) {
            const body = parsePayload(detail.xhr?.responseText);
            // It is not JSON, which is an error page or a proxy. The default message
            // stands.
            const message = extractErrorMessage(body, "The request failed. The server log has the reason.");
            toast.error(message);
            return;
        }

        if (action === "shutdown") {
            showShutdownOverlay(notifyHostOfShutdown());
            return;
        }

        notifyDesktopHostOfRestart();
        showRestartOverlay();
    });
}
