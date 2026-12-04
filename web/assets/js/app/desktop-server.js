/**
 * What the desktop window shows when its Server goes away.
 *
 * The shell watches the Server's port and tells each window what it saw, and this module turns
 * that into the power overlay app/system-menu draws. A Server that stops answering on its own,
 * a crash or a stop from outside the app, gets the not-running state with Start and Close.
 * The tray's Stop Server gets the same state after a stopping one, and its Restart Server gets
 * the menu's own restart overlay, which reloads into the new Server. So does a Restart asked
 * for in another window, which that window announces through app/desktop-shell.
 *
 * A stop, a restart or a Server gone detaches the page from the live-update stream, so the
 * window does not hold the Server's shutdown to its grace period, and the page asks nothing of
 * whatever holds the port until the shell says the Server is back. The reload attaches again.
 *
 * Every overlay here reloads on the shell's `shell://server-back` alone, which follows the
 * shell's own check of who holds the port, and never on a health answer the page fetched.
 *
 * It does nothing in a browser, where `window.__TAURI__` is absent. main.js hands the handle in,
 * for the reason app/desktop-shell gives.
 */

import {currentWindowLabel, listenToThisWindow} from "app/desktop-events";
import {SERVER_RESTARTING_EVENT} from "app/desktop-shell";
import {detachMercureStream} from "app/mercure-stream";
import {
    isPowerOverlayShowing,
    recoverThroughTheShell,
    reportServerStart,
    serverIsBack,
    showRestartOverlay,
    showServerDownOverlay,
} from "app/system-menu";

/** The shell's events, named in desktop/src/main.rs. */
export const SERVER_EVENTS = {
    gone: "shell://server-gone",
    back: "shell://server-back",
    stopped: "shell://server-stopped",
    restarting: SERVER_RESTARTING_EVENT,
    starting: "shell://starting",
    failed: "shell://failed",
    relaunched: "shell://server-relaunched",
};

/**
 * Says whether a page should reload because a different launch of the Server now answers.
 *
 * The Linux shell sends the new launch's id when the Server restarts under the window, which a
 * package upgrade does with no gap long enough to see. A page the old launch served would keep
 * the old version's scripts. An unsupervised Server has no id, and nothing reloads for it.
 *
 * @param {unknown} launch the id the shell saw.
 * @param {string} served the id this page was served by, from `data-launch-id`.
 * @returns {boolean}
 */
export function servedByAnotherLaunch(launch, served) {
    return typeof launch === "string" && launch !== "" && served !== "" && launch !== served;
}

/**
 * Listens for the shell's reports about the Server.
 *
 * @param {any} tauri `window.__TAURI__`, or null/undefined in a browser tab.
 * @returns {boolean} Whether a shell was there to listen to.
 */
export function installDesktopServer(tauri) {
    if (!tauri || !tauri.core || typeof tauri.core.invoke !== "function") {
        return false;
    }
    recoverThroughTheShell();

    /** @type {import("app/system-menu").ServerControls} */
    const controls = {
        start: function () {
            // A refused invoke means the shell never started anything, and the overlay says
            // so in the words a failed start uses.
            Promise.resolve(tauri.core.invoke("start_server")).catch(function (error) {
                reportServerStart("failed", String(error));
            });
        },
        close: function () {
            Promise.resolve(tauri.core.invoke("close_this_window")).catch(function () {});
        },
    };

    // A Server that went quiet while an overlay is already up is the overlay's own story, the
    // menu's restart or shutdown or the tray's stop, so the watcher's report adds nothing.
    listenToThisWindow(tauri, SERVER_EVENTS.gone, function () {
        detachMercureStream();
        if (!isPowerOverlayShowing()) {
            showServerDownOverlay(controls, false);
        }
    });
    listenToThisWindow(tauri, SERVER_EVENTS.stopped, function () {
        detachMercureStream();
        showServerDownOverlay(controls, true);
    });
    // The tray's Restart Server, or a sibling window's own Restart. The page that asked for a
    // restart already shows the overlay, so its own copy of the broadcast changes nothing.
    listenToThisWindow(tauri, SERVER_EVENTS.restarting, function (event) {
        detachMercureStream();
        const from = event?.payload?.from;
        if (typeof from === "string" && from !== "" && from === currentWindowLabel(tauri)) {
            return;
        }
        detachMercureStream();
        showRestartOverlay();
    });
    listenToThisWindow(tauri, SERVER_EVENTS.back, function () {
        serverIsBack();
    });
    // An overlay already up reloads on its own once the Server is back.
    listenToThisWindow(tauri, SERVER_EVENTS.relaunched, function (event) {
        const served = document.body?.dataset.launchId || "";
        if (!isPowerOverlayShowing() && servedByAnotherLaunch(event?.payload, served)) {
            window.location.reload();
        }
    });
    listenToThisWindow(tauri, SERVER_EVENTS.starting, function (event) {
        reportServerStart("starting", String(event?.payload ?? ""));
    });
    listenToThisWindow(tauri, SERVER_EVENTS.failed, function (event) {
        reportServerStart("failed", String(event?.payload ?? ""));
    });

    return true;
}
