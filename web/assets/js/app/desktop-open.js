/**
 * Opening a file on the computer the person is sitting at, and the two hosts that can do it.
 *
 * It owns the three desktop actions of the row context menu, which are playing in the
 * default player, showing the OS chooser, and revealing in the file manager, and it decides
 * which route each host takes.
 *
 * There are two hosts. `TabularrShell.exe` calls the OS itself through
 * `window.__TAURI__` with no server round trip, because the window and the server are the
 * same machine. A plain browser tab on that machine is in the same position, and there the
 * server is the one that can act, because the server is that machine. Its route is a POST
 * the server answers for a loopback client alone. A Linux server outside a desktop session
 * can show nothing, so its pages leave the class off and its route says why.
 *
 * The shell is tried first where there is one. Inside the shell both routes work and mean
 * the same thing, but the shell's is a direct call to `ShellExecuteW` in the window's own
 * process, with no request and no session, while the server's has to travel and be
 * authorized.
 *
 * The class on `<html>` is an offer rather than a permission. layout.php renders
 * `is-local-client` for a loopback request and the menu builds the three OS rows when the
 * class is present, and `DesktopOpenController` asks the same question again for every
 * request. A page that kept the class after moving, such as a laptop resuming on another
 * network, gets a refusal with a sentence rather than starting a video player in an empty
 * room.
 */

import {requestJson} from "app/json-request";
import {APP_NAME, extractErrorMessage} from "app/core";
import {getShellPlatform, isDesktopShell, openPath, openWith, revealPath} from "app/desktop-shell";

/** The endpoint the browser-tab route posts to. Authenticated, CSRF-protected, loopback-only. */
const OPEN_URL = "/ui/desktop/open";

/**
 * The action names, as `DesktopOpenAction` in PHP spells them.
 *
 * These strings cross into a backed enum, where an unknown one is a 400 that reads as
 * "Unknown action." and which a hand-test in the shell never reaches, because the shell
 * sends none of them. `Tests\Unit\Web\DesktopOpenVocabularyTest` gates both directions.
 * They are not the menu's `data-action` values, such as `desktop-open`, because that prefix
 * says where the item lives in the UI and the endpoint does not need to know.
 */
const SERVER_ACTIONS = {
    "desktop-open": "open",
    "desktop-open-with": "open-with",
    "desktop-reveal": "reveal",
};

/**
 * Says whether this page was served to a browser on the machine the app runs on, by an app
 * that can open a file there.
 *
 * @param {Document} [doc]
 * @returns {boolean}
 */
export function isLocalClient(doc = document) {
    return doc.documentElement.classList.contains("is-local-client");
}

/**
 * Says whether either host can act on these three, which is what the menu offers.
 *
 * @param {Document} [doc]
 * @returns {boolean}
 */
export function canOpenOnThisMachine(doc = document) {
    return isDesktopShell() || isLocalClient(doc);
}

/**
 * The menu's name for the reveal row: Finder's own name in the Mac window, which a Mac user
 * looks for, and the generic name everywhere else.
 *
 * @returns {string}
 */
export function revealLabel() {
    return getShellPlatform() === "macos" ? "Show in Finder" : "Show in File Manager";
}

/**
 * Runs one of the three actions, by whichever route this host has.
 *
 * It always resolves. A rejection would land in a discarded promise at the call site and the
 * menu item would appear to do nothing, while an OS that refuses to open a file is worth a
 * sentence, unlike a drag, which can be retried.
 *
 * @param {string} action one of the menu's `desktop-open`, `desktop-open-with` and
 *                      `desktop-reveal`
 * @param {string} path the path as the server stores it, untranslated, because the shell's
 *                      own `forClientOs()` maps it for the client OS and the server route is
 *                      going back to the machine that spelled it
 * @param {Document} [doc]
 * @returns {Promise<{ok: boolean, error: string}>}
 */
export async function openOnThisMachine(action, path, doc = document) {
    if (path === "") {
        return {ok: false, error: "That row has no file path."};
    }

    if (isDesktopShell()) {
        const run = action === "desktop-open"
            ? openPath
            : (action === "desktop-open-with" ? openWith : revealPath);

        try {
            await run(path);
        } catch (error) {
            return {ok: false, error: String(error?.message ?? error)};
        }

        return {ok: true, error: ""};
    }

    if (!isLocalClient(doc)) {
        return {
            ok: false,
            error: "This only works from the desktop app, or from a browser on the machine "
                + APP_NAME + " runs on.",
        };
    }

    const serverAction = SERVER_ACTIONS[action];
    if (!serverAction) {
        return {ok: false, error: "Unknown action."};
    }

    const response = await requestJson(OPEN_URL, {json: {action: serverAction, path}});

    // A response with no JSON body is still a status worth reporting.
    const payload = response.data;

    if (response.ok && payload?.ok) {
        return {ok: true, error: ""};
    }

    return {
        ok: false,
        error: response.status === 0 ? response.message : extractErrorMessage(payload, "That was refused (HTTP " + response.status + ")."),
    };
}
