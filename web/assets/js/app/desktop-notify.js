/**
 * Turns the task-progress stream the page already receives into an OS notification, for the
 * times the app is not the window in front.
 *
 * No notification is raised while the app has focus. The task monitor, the sidebar and a
 * toast already report every terminal event, so a system notification on top of them says
 * the same thing twice. This covers what the page cannot: a window behind something else,
 * or minimized, when a long conversion finishes.
 *
 * It does nothing in a browser. A tab has the Web Notification API and this does not use it,
 * because that means a permission prompt on a page that never asked for one.
 * {@link installDesktopNotifications} takes the shell handle and does nothing without it.
 */

import {APP_NAME, plainText} from "app/core";
import {parsePayload} from "app/json-payload";

/** @type {any} The shell API, or null. */
let host = null;

/**
 * The plugin command, invoked directly rather than through `window.__TAURI__.notification`.
 *
 * The plugin's shim registers that global only where `withGlobalTauri` injected it, and its
 * `sendNotification` falls back to `new window.Notification(...)`, which is the web API and
 * in a webview means a permission prompt at best and nothing at worst. The command takes the
 * Rust path through `notify-rust` and comes out as a Windows toast.
 *
 * `notification:allow-notify` is the only notification permission the capability grants, so
 * the page cannot cancel a notification or list the pending ones.
 */
const NOTIFY_COMMAND = "plugin:notification|notify";

/**
 * The statuses worth interrupting someone for.
 *
 * `canceled` is absent, because a cancel is something the person just did and announcing it
 * repeats them. It is still a terminal status everywhere else in the app.
 */
const NOTIFIED_STATUSES = ["completed", "completed_with_errors", "failed"];

/**
 * The most characters of a run's sentence a notification shows, the bound `RunSentence::SHOWN`
 * keeps on the Task Dashboard row and in a chat notification. A closing note names at most three
 * things, so only a tool's output or a long path passes it, and Run Info shows the whole sentence.
 */
export const RUN_SENTENCE_SHOWN = 600;

/**
 * The jobs already announced, so a redelivered terminal event does not announce twice.
 *
 * A terminal progress event arrives more than once in normal operation: a reconnecting
 * Mercure subscriber replays the topic's last message, and the task engine emits a closing
 * status alongside the outcome. Two identical toasts for one finished job read as a fault.
 *
 * @type {Set<string>}
 */
const announced = new Set();

/** Above this the set is cleared. A long-lived window must not accumulate job ids forever. */
const ANNOUNCED_CAP = 500;

/**
 * Whether the shell is the Linux or macOS window, which app/desktop-shell learns from
 * `shell_info`.
 *
 * Each window's page hears every finished task, so the Linux and macOS pages hand the
 * notification to the shell's `notify_task`, which raises it once per job and only while no
 * window has focus. The shell names the app and its desktop entry, or its bundle on a Mac, which
 * the plugin's command cannot.
 */
let linuxHost = false;

/** The Linux shell's command, which claims the notification across every window and raises it. */
const LINUX_COMMAND = "notify_task";

/** The icon name the Linux package installs, for an older shell's plugin fallback. */
const LINUX_ICON = "com.tabularr.tabularr";

/**
 * Wires the task stream to the OS.
 *
 * @param {any} tauri `window.__TAURI__`, or null in a browser tab.
 * @param {Document} [doc]
 * @returns {boolean} Whether there was a shell to notify through.
 */
export function installDesktopNotifications(tauri, doc = document) {
    // mercure.js dispatches the event on the window, and the document is the handle this
    // module is given, so `defaultView` reaches one from the other without a global read.
    const win = doc.defaultView;
    if (typeof tauri?.core?.invoke !== "function" || !win) {
        host = null;

        return false;
    }

    host = tauri;

    win.addEventListener("task-progress-event", (event) => {
        // Mercure delivers a JSON string, and another emitter on this event dispatches an object.
        const payload = parsePayload(/** @type {CustomEvent} */ (event).detail, {objectOnly: true});
        if (payload === null || !shouldAnnounce(payload, doc)) {
            return;
        }

        const notification = notificationFor(payload);
        if (notification === null) {
            return;
        }

        remember(payload);

        if (linuxHost) {
            void raiseOnLinux(notification, keyFor(payload));

            return;
        }

        raise(notification);
    });

    return true;
}

/**
 * Says which OS the shell runs on. app/desktop-shell calls it once `shell_info` answers.
 *
 * @param {unknown} platform
 */
export function setNotificationPlatform(platform) {
    linuxHost = platform === "linux" || platform === "macos";
}

/**
 * Hands the notification to the shell.
 *
 * @param {Record<string, string>} notification
 */
function raise(notification) {
    try {
        // The call is not awaited. A notification that could not be shown is not worth a
        // toast about the notification, and there is nothing to be done about it.
        host.core.invoke(NOTIFY_COMMAND, {options: notification}).catch(() => {});
    } catch {
        // A host that throws on the call does not take the progress handler with it,
        // because every other listener on this event still has work to do.
    }
}

/**
 * Hands the notification to the Linux shell, which claims it across the windows and raises it.
 *
 * A shell without the command, such as the old binary still running after an upgrade replaced
 * the page, gets the plugin's command on this page's own rule, with the app's icon.
 *
 * @param {Record<string, string>} notification
 * @param {string} key
 * @returns {Promise<void>}
 */
async function raiseOnLinux(notification, key) {
    try {
        await host.core.invoke(LINUX_COMMAND, {key, title: notification.title, body: notification.body});
    } catch {
        raise({...notification, icon: LINUX_ICON});
    }
}

/** Resets the module between tests. The app does not call it. */
export function resetDesktopNotifyForTests() {
    host = null;
    linuxHost = false;
    announced.clear();
}

/**
 * Says whether this event earns an OS notification.
 *
 * It is exported so the rules can be tested without a shell: the status has to be
 * terminal, the worker must not have marked the run as raising no notification, and the app
 * must not be the window in front.
 *
 * @param {Record<string, any>} payload
 * @param {Document} [doc]
 * @returns {boolean}
 */
export function shouldAnnounce(payload, doc = document) {
    if (!NOTIFIED_STATUSES.includes(String(payload.status || ""))) {
        return false;
    }
    // The worker marks a run nobody started that brings no news, such as a scheduled Check for
    // Updates that found the same version, because the Events page and the badges report it.
    // An update without the mark comes from a run a person started.
    if (payload.desktop_notice === false) {
        return false;
    }

    // Both checks run, and `hasFocus` is the one that decides. A window sitting visible
    // behind the editor being typed in is `visible`, and only focus tells the two apart. The
    // visibility check adds the minimized case, where `hasFocus()` is false as well.
    const hidden = doc.visibilityState === "hidden";
    const focused = typeof doc.hasFocus === "function" ? doc.hasFocus() : true;

    if (!hidden && focused) {
        return false;
    }

    return !announced.has(keyFor(payload));
}

/**
 * Returns the notification, or null when the payload names nothing worth showing.
 *
 * @param {Record<string, any>} payload
 * @returns {{title: string, body: string}|null}
 */
export function notificationFor(payload) {
    const status = String(payload.status || "");
    const task = String(payload.task_label || "");
    if (task === "") {
        return null;
    }

    // The task's own closing sentence wins when it wrote one, because it says what happened,
    // such as "Imported 12 files", which a status word cannot. The task outcome contract is
    // in docs/TASK_ENGINE.md. The status line is the fallback.
    // The system draws the body as plain text, so a name the sentence marks is its words alone.
    const message = plainText(String(payload.message || "")).trim();

    return {
        // A run that handed its work to another program, as Install Update hands it to Setup, has not finished it.
        title: String(payload.notice_title || "") || task + " " + verdict(status),
        body: message === "" ? APP_NAME : shownSentence(message),
    };
}

/**
 * The sentence whole, or cut at the last space before {@link RUN_SENTENCE_SHOWN} characters with
 * an ellipsis. It counts characters as PHP's `RunSentence::shown()` does, so a character past
 * U+FFFF counts once and a cut never splits it into a lone surrogate.
 *
 * @param {string} sentence
 * @returns {string}
 */
function shownSentence(sentence) {
    const characters = Array.from(sentence);
    if (characters.length <= RUN_SENTENCE_SHOWN) {
        return sentence;
    }
    let cut = characters.slice(0, RUN_SENTENCE_SHOWN);
    const space = cut.lastIndexOf(" ");
    if (space > RUN_SENTENCE_SHOWN / 2) {
        cut = cut.slice(0, space);
    }

    return cut.join("").replace(/[ ,;]+$/u, "") + "…";
}

/**
 * @param {string} status
 * @returns {string}
 */
function verdict(status) {
    if (status === "failed") {
        return "failed";
    }

    return status === "completed_with_errors" ? "finished with errors" : "finished";
}

/**
 * @param {Record<string, any>} payload
 * @returns {string}
 */
function keyFor(payload) {
    return String(payload.task_job_id || payload.task_key || "") + ":" + String(payload.status || "");
}

/** @param {Record<string, any>} payload */
function remember(payload) {
    if (announced.size >= ANNOUNCED_CAP) {
        announced.clear();
    }
    announced.add(keyFor(payload));
}
