/**
 * The bridge between this page and TabularrShell.exe.
 *
 * It owns everything the desktop shell can do that a browser tab cannot: opening files in the
 * person's own player, revealing them in the file manager, and answering the shell when it
 * asks whether the app may quit, including the question it asks while a task runs. Dragging files out to other programs lives in
 * desktop-drag.js, which this module installs.
 *
 * It does nothing in a browser. `window.__TAURI__` exists inside the shell alone, so main.js
 * hands `installDesktopShell()` that handle or null and every export below returns early
 * without it. The server renders the same HTML for both: the three OS-open rows are built
 * while `canOpenOnThisMachine()` is true, meaning the shell or a loopback browser tab, and a
 * row only the shell can honor, such as Import Files or the player-first swap, is built while
 * `isDesktopShell()` is true. Nothing is hidden afterwards by CSS.
 *
 * The handle is a parameter rather than a global read. main.js is the only module that
 * touches `window.*`, and passing the handle in makes every branch here testable with a
 * fake, the browser branch included.
 */

import {extractErrorMessage} from "app/core";
// The busy question on quit is the app's own confirm dialog.
import {confirmAsk} from "app/confirm";
import {csrfToken, postForm} from "app/csrf";
// A shell event is addressed to one window, and listening for one is its own concern.
import {currentWindowLabel, listenToThisWindow} from "app/desktop-events";
import {forClientOs, setServerPathsAreLocal} from "app/client-paths";
// Dragging rows out to other programs, the outbound half of the drag.
import {installDragOut, resetDesktopDragForTests, setDragPlatform} from "app/desktop-drag";
// The inbound half of the drag. desktop-drag.js hands paths out to the OS and
// drop-import.js takes them in.
import {installDropImport} from "app/drop-import";
// Task terminal events as OS notifications, but only while the app is not in front.
import {installDesktopNotifications, setNotificationPlatform} from "app/desktop-notify";
// Ctrl+C, Ctrl+X and Ctrl+V carrying real files. The clipboard is a third way into and out
// of the library, so it has its own module in file-clipboard.js.
import {installFileClipboard} from "app/file-clipboard";
// Back and Forward, which the window has no browser controls for.
import {installDesktopHistory} from "app/desktop-history";
// The window buttons, dragging by the top bar and the window's theme.
import {installDesktopWindow} from "app/desktop-window";
import {registerShortcut} from "app/shortcuts";
import {toast} from "app/toast";

/** @type {any} The shell's API object, or null in a browser. */
let shell = null;

/** @type {string} The OS `shell_info` reported, or `""` until it answers. */
let shellPlatform = "";

/** @type {Promise<void>} Settles once the shell has said which OS it runs on. */
let hostKnown = Promise.resolve();

/** The endpoint the shell's close path asks about. Authenticated, CSRF-protected. */
const QUIT_URL = "/ui/system/power/quit";

/**
 * Wires the page to its host.
 *
 * @param {any} tauri `window.__TAURI__`, or null/undefined in a browser tab.
 * @param {Document} [doc]
 * @returns {boolean} Whether a shell was there to wire to.
 */
export function installDesktopShell(tauri, doc = document) {
    if (!tauri || !tauri.core || typeof tauri.core.invoke !== "function") {
        shell = null;
        // The drag listeners outlive the handle they were installed for, and this turns them
        // off too.
        installDragOut(tauri, doc);

        return false;
    }

    shell = tauri;
    hostKnown = learnHostPlatform();
    doc.documentElement.classList.add("is-desktop-shell");

    installDragOut(tauri, doc);
    installDropImport(tauri, doc);
    installDesktopNotifications(tauri, doc);
    installFileClipboard(tauri, doc);
    installQuitBridge();
    installNewWindow();
    installDesktopHistory(tauri, doc);
    installDesktopWindow(tauri, doc);
    listenToThisWindow(tauri, "user-apps-changed", (event) => {
        const apps = normalizeUserApps(event?.payload);
        userAppSubscribers.forEach((handler) => handler(apps));
    });

    return true;
}

/**
 * Asks the shell which OS it runs on, and marks server paths local off Windows.
 *
 * The Linux window shares the server's machine, so `client_mounts`, which describe another
 * computer, do not apply to it. A shell that does not answer keeps the translation.
 *
 * @returns {Promise<void>}
 */
function learnHostPlatform() {
    setServerPathsAreLocal(false);

    let asked;
    try {
        asked = invoke("shell_info");
    } catch {
        return Promise.resolve();
    }

    return Promise.resolve(asked).then((info) => {
        const platform = info?.platform;
        shellPlatform = typeof platform === "string" ? platform : "";
        setServerPathsAreLocal(typeof platform === "string" && platform !== "windows");
        setNotificationPlatform(platform);
        setDragPlatform(platform);
    }).catch(() => {});
}

/**
 * Registers New Window, which Ctrl+N runs by default, to open another window onto the same app.
 *
 * Two windows side by side are what make dragging a file from one folder to another
 * possible. Each window is a plain client of the same server, which is the relationship two
 * browser tabs have, so there is nothing to synchronize between them.
 *
 * Taking the key prevents the webview's own Ctrl+N, which would otherwise open a second
 * chromeless window at the page's URL. It runs while the caret is in a field and over a
 * dialog, because Ctrl+N types nothing.
 */
function installNewWindow() {
    registerShortcut("window.new", "desktop-shell", {
        whileEditing: true,
        overSurfaces: true,
        run: () => {
            // A handler that took the key with no shell to call would take a standard
            // shortcut away from the browser.
            if (!shell) {
                return false;
            }
            invoke("new_window").catch((error) => {
                toast.error("A new window could not be opened. " + String(error));
            });

            return true;
        },
    });
}

/**
 * The shell's API as {@link installDesktopShell} received it, or null in a browser tab, for a
 * script that wires a control the page adds later, such as a further folder box with its picker.
 *
 * @returns {any}
 */
export function shellApi() {
    return shell;
}

/** @returns {boolean} */
export function isDesktopShell() {
    return shell !== null;
}

/**
 * The OS the shell reports from `shell_info`, such as `macos`, or `""` before it answers and in
 * a browser tab.
 *
 * @returns {string}
 */
export function getShellPlatform() {
    return shell === null ? "" : shellPlatform;
}

/**
 * Resets the module between tests. The app does not call it.
 */
export function resetDesktopShellForTests() {
    shell = null;
    shellPlatform = "";
    hostKnown = Promise.resolve();
    setServerPathsAreLocal(false);
    resetDesktopDragForTests();
    openBusyQuestion = null;
}

/**
 * @param {string} command
 * @param {object} [args]
 * @returns {Promise<any>}
 */
function invoke(command, args) {
    if (!shell) {
        return Promise.reject(new Error("Not running in the desktop shell."));
    }

    return shell.core.invoke(command, args);
}

// Opening files with the user's own programs.

/**
 * Opens a file with whatever the OS opens it with, such as the person's player or editor.
 *
 * This is the gesture the desktop shell exists for, with no web player and no codec limits.
 *
 * @param {string} path
 * @returns {Promise<void>}
 */
export function openPath(path) {
    return hostKnown.then(() => invoke("open_path", {path: forClientOs(path)}));
}

/**
 * Shows the OS chooser. The person picks the program and the app never does.
 *
 * @param {string} path
 * @returns {Promise<void>}
 */
export function openWith(path) {
    return hostKnown.then(() => invoke("open_with", {path: forClientOs(path)}));
}

/**
 * Reveals a file in the desktop's file manager, with the file selected.
 *
 * @param {string} path
 * @returns {Promise<void>}
 */
export function revealPath(path) {
    return hostKnown.then(() => invoke("reveal_in_file_manager", {path: forClientOs(path)}));
}

/**
 * Opens a page of another site in the person's web browser, as a link to it does in the window.
 * A sign-in on another site needs this, because the page's address comes from the server after
 * the click, and the macOS and Linux webviews open no window that a page asks for then.
 *
 * @param {string} url
 * @returns {Promise<void>}
 */
export function openInBrowser(url) {
    return hostKnown.then(() => invoke("open_in_browser", {url}));
}

// The user's own apps: a per-machine name-to-program list a Default Apps rule can name.

/** @typedef {{name: string, program: string, missing: boolean}} UserApp */

/** @type {Set<(apps: UserApp[]) => void>} */
const userAppSubscribers = new Set();

/**
 * @param {unknown} apps the shell's `list_user_apps` answer or `user-apps-changed` payload
 * @returns {UserApp[]}
 */
function normalizeUserApps(apps) {
    return Array.isArray(apps)
        ? apps.map((app) => ({
            name: String(app?.name ?? ""),
            program: String(app?.program ?? ""),
            missing: app?.missing === true,
        })).filter((app) => app.name !== "")
        : [];
}

/**
 * Every app this machine knows, with its program and whether that program is still here,
 * for Settings → Desktop → Your Apps. The program is shown on this computer and sent nowhere.
 *
 * @returns {Promise<UserApp[]>} empty outside the shell
 */
export function listUserAppPrograms() {
    if (!shell) {
        return Promise.resolve([]);
    }

    return invoke("list_user_apps").then(normalizeUserApps);
}

/**
 * The names of every app this machine knows, for the Default Apps rule editor and the
 * "Open in" submenu.
 *
 * @returns {Promise<string[]>} empty outside the shell
 */
export function listUserApps() {
    return listUserAppPrograms().then((apps) => apps.map((app) => app.name));
}

/**
 * Runs a handler with the new list whenever an app is added, changed or removed, in this
 * window or another. The shell tells every window, so a media table open in one window
 * offers an app named in another.
 *
 * @param {(apps: UserApp[]) => void} handler
 * @returns {() => void} stops the handler
 */
export function onUserAppsChanged(handler) {
    userAppSubscribers.add(handler);

    return () => {
        userAppSubscribers.delete(handler);
    };
}

/**
 * Opens the file dialog to choose a program, for naming a new user app.
 *
 * @returns {Promise<string | null>} the chosen program's path, or null when the person canceled
 */
export function pickUserAppProgram() {
    return hostKnown.then(() => invoke("pick_user_app_program")).then((path) => (typeof path === "string" ? path : null));
}

/**
 * Remembers a name and the program it runs, replacing that name's program if it already
 * named one.
 *
 * @param {string} name
 * @param {string} program
 * @returns {Promise<void>}
 */
export function addUserApp(name, program) {
    return hostKnown.then(() => invoke("add_user_app", {name, program}));
}

/**
 * Forgets a named app. Idempotent: removing a name this machine does not have changes
 * nothing.
 *
 * @param {string} name
 * @returns {Promise<void>}
 */
export function removeUserApp(name) {
    return hostKnown.then(() => invoke("remove_user_app", {name}));
}

/**
 * Runs a named app's program on one file, the Default Apps rule gesture a user-app choice
 * carries out.
 *
 * @param {string} name
 * @param {string} path
 * @returns {Promise<void>}
 */
export function launchUserApp(name, path) {
    return hostKnown.then(() => invoke("launch_user_app", {name, path: forClientOs(path)}));
}

// Telling the host the app is shutting itself down.

/**
 * Tells the host that the app's own shut down succeeded, so the window goes with it.
 *
 * The bridge is the only host test, and a `window.chrome.webview` branch does not belong
 * here. Inside Tauri on Windows the webview is WebView2, so `window.chrome.webview` exists
 * and `postMessage` on it is how Tauri's own IPC travels. A raw string posted into that
 * channel is swallowed as a malformed IPC message, the shell never learns the app stopped,
 * and it sits over a dead server.
 *
 * @returns {boolean} true when a host window was there to be told
 */
export function notifyHostOfShutdown() {
    if (!shell) {
        return false;
    }

    try {
        // The call is not awaited, because the shell is about to close this window and a
        // rejection has nowhere to be reported.
        invoke("shutdown_notice").catch(() => {});
    } catch {
        // Both failure forms are caught, and the synchronous one is the one that escapes
        // otherwise. `.catch` handles a rejected promise, while a host that throws on the
        // call itself passes it and reaches the caller, which is painting the shutdown
        // overlay. A host that will not take the message is no reason to break the last
        // thing on screen.
        return false;
    }

    return true;
}

/**
 * The event every window hears when the Server is restarting, from the tray or from a page.
 *
 * desktop/src/main.rs emits it for the tray's Restart Server, and app/desktop-server listens.
 */
export const SERVER_RESTARTING_EVENT = "shell://server-restarting";

/**
 * Tells the app's other windows that this page asked the Server to restart.
 *
 * This page shows the restart overlay itself. The shell's watcher sees only that the port
 * closed, which in another window reads as a Server that stopped, with Start and Close over a
 * restart that is already under way. The broadcast carries this window's label, so the
 * window that sent it ignores its own copy, and the launch that served this page, which the
 * shell's watcher waits to see replaced.
 *
 * @returns {boolean} true when there was a shell to tell
 */
export function notifyHostOfRestart() {
    if (!shell || typeof shell.event?.emit !== "function") {
        return false;
    }

    try {
        const launch = document.body?.dataset.launchId || "";
        Promise.resolve(shell.event.emit(SERVER_RESTARTING_EVENT, {from: currentWindowLabel(shell), launch})).catch(() => {});
    } catch {
        // A host that will not take the message is no reason to break the overlay this page
        // is painting, as with notifyHostOfShutdown.
        return false;
    }

    return true;
}

// Answering the shell's close request.

/**
 * The verdict shapes `quit.rs` deserializes.
 *
 * Renaming one of these strings on this side makes the shell treat every close as
 * unreachable, so AppStartSurfaceDeploymentTest gates both sides.
 */
const VERDICT_QUITTING = "quitting";
const VERDICT_BUSY = "busy";
const VERDICT_UNREACHABLE = "unreachable";

/**
 * Asks the app to stop, from inside the page so the request carries its session.
 *
 * It runs here because the endpoint is behind AuthGuard and CSRF and the signed-in session
 * lives in a cookie the webview holds, so a request made from the shell process would have
 * to reproduce both while a `fetch` in the page already has them. That is also why no cookie
 * and no token crosses into Rust.
 *
 * It always resolves to a verdict, its own failure included, because the shell waits on this
 * and a thrown error would leave it timing out for a reason it could have been told at once.
 *
 * @param {boolean} force skips the running-task check, which is the second pass behind Quit
 *   anyway
 * @param {typeof fetch} [fetchImpl]
 * @returns {Promise<{verdict: string, tasks?: string, detail?: string}>}
 */
export async function requestQuit(force, fetchImpl = fetch) {
    const token = csrfToken();
    if (!token) {
        return {verdict: VERDICT_UNREACHABLE, detail: "The window is signed out."};
    }

    let response;
    try {
        response = await postForm(QUIT_URL, new URLSearchParams(force ? {force: "1"} : {}), {}, fetchImpl);
    } catch (error) {
        return {verdict: VERDICT_UNREACHABLE, detail: String(error).slice(0, 200)};
    }

    let payload = null;
    try {
        payload = await response.json();
    } catch {
        // A response with no JSON body is still a status worth reading.
    }

    if (response.ok) {
        return {verdict: VERDICT_QUITTING};
    }

    // `busy` is also the fail-closed answer. A 409 with an empty task list means the app
    // could not find out what was running, which reads as something might be rather than as
    // nothing is.
    if (payload && payload.busy) {
        return {verdict: VERDICT_BUSY, tasks: String(payload.tasks || "")};
    }

    const detail = extractErrorMessage(payload, `HTTP ${response.status}`);

    return {verdict: VERDICT_UNREACHABLE, detail};
}

// Asking what to do about a running task.

/** The shell asks the busy question with `{id, tasks}`, and every reply carries the id. */
const QUIT_BUSY_EVENT = "shell://quit-busy";

/** The shell asked the question with its native dialog instead, so the page's comes down. */
const QUIT_BUSY_CLOSED_EVENT = "shell://quit-busy-closed";

/**
 * The reply names `quit.rs` deserializes into `BusyReply`.
 *
 * `shown` comes first and at once, because the shell falls back to its native dialog when it
 * hears nothing. The choice follows whenever the person makes it.
 */
const REPLY_SHOWN = "shown";
const REPLY_QUIT = "quit";
const REPLY_KEEP = "keep";
const REPLY_CANCEL = "cancel";
const REPLY_UNAVAILABLE = "unavailable";

/** @type {{id: number, controller: AbortController} | null} The busy question on screen. */
let openBusyQuestion = null;

/**
 * The busy question in the app's own dialog.
 *
 * Keep Running is the commit button, so Enter can never interrupt a task. Escape and the
 * backdrop cancel, which keeps the window open. The choices and their outcomes are the native
 * dialog's in `quit.rs`.
 *
 * @param {string} tasks the running work in the app's own wording, such as "Library Scan is"
 * @returns {import("app/confirm").ConfirmOptions}
 */
function busyQuestionOptions(tasks) {
    const what = tasks.trim() === "" ? "Work is" : tasks.trim();

    return {
        title: "Quit Tabularr?",
        message: `${what} still running.`,
        detail: "Quitting now interrupts it. Keep Running closes the window and leaves it running.",
        variant: "warning",
        okLabel: "Keep Running",
        altOk: {label: "Quit Anyway"},
        cancelLabel: "Cancel",
    };
}

/**
 * Sends the shell a reply to busy question `id`.
 *
 * @param {number} id
 * @param {string} reply
 */
function replyToBusyQuestion(id, reply) {
    Promise.resolve()
        .then(() => invoke("quit_busy_reply", {id, reply}))
        .catch(() => {
            // The shell bounds its wait on "shown" and falls back to its own dialog, so a
            // reply that does not arrive costs the person nothing.
        });
}

/**
 * Shows the busy question and reports what the person chose.
 *
 * The same id asked again is a second close of the window, and the question already on screen
 * answers it. A new id replaces an older question, which the shell has stopped waiting on.
 *
 * @param {any} payload
 */
async function askBusyQuestion(payload) {
    const id = payload?.id;
    if (typeof id !== "number") {
        return;
    }

    if (openBusyQuestion?.id === id) {
        replyToBusyQuestion(id, REPLY_SHOWN);

        return;
    }
    openBusyQuestion?.controller.abort();

    const controller = new AbortController();
    let asked;
    try {
        asked = confirmAsk({...busyQuestionOptions(String(payload?.tasks ?? "")), signal: controller.signal});
    } catch {
        replyToBusyQuestion(id, REPLY_UNAVAILABLE);

        return;
    }
    openBusyQuestion = {id, controller};
    replyToBusyQuestion(id, REPLY_SHOWN);

    const result = await asked;
    if (openBusyQuestion?.id === id) {
        openBusyQuestion = null;
    }
    // A withdrawn question was answered by the native dialog.
    if (controller.signal.aborted) {
        return;
    }

    const choices = {alt: REPLY_QUIT, ok: REPLY_KEEP};
    replyToBusyQuestion(id, choices[result.choice] ?? REPLY_CANCEL);
}

/**
 * Takes the busy question down when the shell asked it natively instead.
 *
 * @param {any} payload the question's id
 */
function withdrawBusyQuestion(payload) {
    if (openBusyQuestion && openBusyQuestion.id === payload) {
        openBusyQuestion.controller.abort();
        openBusyQuestion = null;
    }
}

/**
 * Listens for the shell's close request and answers it.
 */
function installQuitBridge() {
    // The listener is addressed to this window. The shell asks the last window whether the
    // app may quit, by label, and a listener with no declared target would have every open
    // window answer that one question, so the shell would receive several verdicts and act
    // on whichever arrived first. desktop-events.js covers it.
    listenToThisWindow(shell, "shell://quit-requested", async (event) => {
        const force = event?.payload === true;
        const answer = await requestQuit(force);
        try {
            await invoke("quit_verdict", {answer});
        } catch {
            // The shell has a timeout for exactly this; there is nothing better to do.
        }
    });

    listenToThisWindow(shell, QUIT_BUSY_EVENT, (event) => {
        void askBusyQuestion(event?.payload);
    });
    listenToThisWindow(shell, QUIT_BUSY_CLOSED_EVENT, (event) => {
        withdrawBusyQuestion(event?.payload);
    });
}
