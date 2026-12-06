/**
 * The Desktop settings page, holding the knobs that live on this machine rather than on the
 * server.
 *
 * It is the one settings page whose Save does not post to the Server. These values describe
 * this computer, so Save sends the complete state to the shell over the Tauri bridge. Edits
 * stay in the controls until then, matching the manual-save behavior of the other settings
 * pages. The header of src/Web/Views/pages/settings/desktop.php says why that is their home.
 *
 * What comes back is what is rendered, rather than what was requested. `start_at_logon` is
 * the existence of a Startup shortcut, so the answer to whether it worked is to read it
 * again. A page that echoed the click would show a check mark for a shortcut that failed to
 * write, such as one with no rights to the folder or a checkout with no launcher built.
 * `set_shell_settings` returns the state it reread.
 */

import {APP_NAME, escapeHtml, partsHtmlOf} from "app/core";
import {badgeHtml} from "app/badge";
import {setCallout} from "app/callout";
import {listenToThisWindow} from "app/desktop-events";
import {confirmDefaultsReset} from "app/settings-defaults";
import {setInlineStatus} from "app/inline-status";
import {toast} from "app/toast";

/** The class the page places the callout over this computer's sections by. */
const MACHINE_NOTE_CLASS = "desktop-settings-note";

/** How long the saved note stays up, which is long enough to read and no longer. */
const STATUS_MS = 2500;

/** The choices a Reset Defaults preview puts in the controls. */
const DEFAULTS = {keepInTray: true, stillRunningNotice: true, startAtLogon: true, titleBar: "app"};

/**
 * Wires the page, when this page is on screen and there is a shell to talk to.
 *
 * @param {any} tauri `window.__TAURI__`, or null/undefined in a browser tab.
 * @param {Document} [doc]
 * @returns {boolean} Whether the controls were wired.
 */
export function installDesktopSettings(tauri, doc = document) {
    const panel = doc.querySelector("[data-desktop-settings]");
    if (!panel) {
        return false;
    }

    // A browser tab keeps the page as the server rendered it: every control disabled at its
    // default, under the callout that says where these settings are changed.
    if (!tauri || !tauri.core || typeof tauri.core.invoke !== "function") {
        return false;
    }

    const keepInTray = /** @type {HTMLInputElement | null} */ (doc.getElementById("desktop-keep-in-tray"));
    const stillRunningNotice = /** @type {HTMLInputElement | null} */ (doc.getElementById("desktop-still-running-notice"));
    const startAtLogon = /** @type {HTMLInputElement | null} */ (doc.getElementById("desktop-start-at-logon"));
    const titleBarInputs = /** @type {NodeListOf<HTMLInputElement>} */ (doc.querySelectorAll('input[name="desktop-title-bar"]'));
    const machineNote = doc.getElementById("desktop-settings-machine-note");
    const windowNote = doc.getElementById("desktop-window-note");
    const sections = panel.querySelector("[data-desktop-settings-main]");
    const status = doc.getElementById("desktop-settings-status");
    const resetButton = /** @type {HTMLButtonElement | null} */ (doc.getElementById("desktop-settings-reset"));
    const saveButton = /** @type {HTMLButtonElement | null} */ (doc.getElementById("desktop-settings-save"));
    if (!keepInTray || !stillRunningNotice || !startAtLogon || !resetButton || !saveButton) {
        return false;
    }

    /** @typedef {{keepInTray: boolean, stillRunningNotice: boolean, startAtLogon: boolean, titleBar: string}} DesktopValues */
    /** @type {DesktopValues | null} */
    let saved = null;
    let defaults = DEFAULTS;
    let manages = false;
    /** @type {string} */
    let platform = "";

    /** @param {string} message */
    const say = (message) => {
        if (!status) {
            return;
        }
        setInlineStatus(status, message);
        window.setTimeout(() => {
            if (status.textContent === message) {
                setInlineStatus(status, "");
            }
        }, STATUS_MS);
    };

    function current() {
        const titleBar = [...titleBarInputs].find((input) => input.checked);
        return {
            keepInTray: keepInTray.checked,
            stillRunningNotice: stillRunningNotice.checked,
            startAtLogon: startAtLogon.checked,
            titleBar: titleBar?.value === "system" ? "system" : "app",
        };
    }

    /** @param {DesktopValues} left @param {DesktopValues} right */
    function same(left, right) {
        return left.keepInTray === right.keepInTray
            && left.stillRunningNotice === right.stillRunningNotice
            && left.startAtLogon === right.startAtLogon
            && left.titleBar === right.titleBar;
    }

    /** Whether the controls hold edits that Save has not sent, which is what enables Save. */
    function hasUnsavedEdits() {
        return manages && saved !== null && !same(current(), saved);
    }

    function updateActions() {
        saveButton.disabled = !hasUnsavedEdits();
        resetButton.disabled = !manages || same(current(), defaults);
    }

    /** @param {DesktopValues} values */
    function renderValues(values) {
        keepInTray.checked = values.keepInTray;
        stillRunningNotice.checked = values.stillRunningNotice;
        startAtLogon.checked = values.startAtLogon;
        titleBarInputs.forEach((input) => {
            input.checked = input.value === values.titleBar;
        });
    }

    /** @param {any} settings */
    const render = (settings) => {
        renderValues({
            keepInTray: settings.keep_in_tray === true,
            stillRunningNotice: settings.still_running_notice === true,
            startAtLogon: settings.start_at_logon === true,
            titleBar: settings.title_bar === "system" ? "system" : "app",
        });
        // The Window switches have no effect outside the Desktop shape, because the close path
        // checks whether this process owns the server before it reads any preference. The
        // Linux window is the exception: its switches are about its own tray icon, so they
        // apply wherever it has one.
        // A Mac app stays in the Dock when its last window closes, so only the sign-in switch
        // applies in the macOS window.
        const linux = platform === "linux";
        const mac = platform === "macos";
        const switchesApply = linux ? settings.tray === true : settings.shape === "desktop";
        // A Windows service starts with Windows, so its sign-in switch opens the window and the
        // tray icon instead, and it is the one Window switch that applies there.
        const windowsService = platform === "windows" && settings.shape === "service";
        showServiceWords(panel, windowsService);
        // A Mac window always keeps the system's title bar, so the choice shows System and
        // stays disabled there, and what it shows is what is saved.
        titleBarInputs.forEach((input) => {
            if (mac) {
                input.checked = input.value === "system";
            }
        });
        saved = current();
        // A service owns its own startup. Resetting the controls must not create the
        // Desktop shape's Startup shortcut behind the disabled Window section. The Linux window
        // starts in the tray at sign-in by default, as it turns that on at its first open. A
        // Windows service opens no window at sign-in until the user asks for one.
        defaults = {
            ...(switchesApply ? DEFAULTS : {...saved, ...(windowsService ? {startAtLogon: false} : {})}),
            titleBar: mac ? saved.titleBar : DEFAULTS.titleBar,
        };

        // A developer's window started with --port=N manages nothing on this machine. Every
        // control stays disabled, and the page callout says why.
        manages = settings.manages_this_machine === true;
        const windowApplies = manages && switchesApply;
        keepInTray.disabled = !windowApplies || mac;
        stillRunningNotice.disabled = !windowApplies || mac;
        startAtLogon.disabled = !windowApplies && !(manages && windowsService);
        titleBarInputs.forEach((input) => {
            input.disabled = !manages || mac;
        });

        showNote(machineNote, manages ? "" : escapeHtml(DEVELOPER_WINDOW_NOTE), MACHINE_NOTE_CLASS);
        showNote(windowNote, manages ? windowNoteHtml(settings.shape, platform, settings.tray === true) : "");
        sections?.setAttribute("data-loaded", "");
        updateActions();
    };

    const load = async () => {
        try {
            if (platform === "") {
                platform = await askPlatform(tauri);
                if (platform === "linux") {
                    useLinuxWords(panel);
                }
                if (platform === "macos") {
                    useMacWords(panel);
                }
            }
            render(await tauri.core.invoke("get_shell_settings"));
        } catch (error) {
            // The sections show the disabled defaults rather than loading forever.
            sections?.setAttribute("data-loaded", "");
            showUnread(machineNote, error, () => void load());
        }
    };

    const save = async () => {
        // Every control is read every time, because they are written together and sending
        // only the one that changed would tie the others' stored values to which control was
        // touched last.
        try {
            const values = current();
            saveButton.disabled = true;
            resetButton.disabled = true;
            render(await tauri.core.invoke("set_shell_settings", {
                keepInTray: values.keepInTray,
                stillRunningNotice: values.stillRunningNotice,
                startAtLogon: values.startAtLogon,
                titleBar: values.titleBar,
            }));
            say("Saved");
        } catch (error) {
            // Reread rather than leaving the check mark where it was put, so a refused write does
            // not leave the page claiming the new state.
            await load();
            toast.error("That could not be changed. " + String(error));
        }
    };

    keepInTray.addEventListener("change", updateActions);
    stillRunningNotice.addEventListener("change", updateActions);
    startAtLogon.addEventListener("change", updateActions);
    titleBarInputs.forEach((input) => {
        input.addEventListener("change", updateActions);
    });
    const resetToDefaults = async () => {
        if (!await confirmDefaultsReset()) {
            return;
        }
        renderValues(defaults);
        updateActions();
    };
    resetButton.addEventListener("click", () => void resetToDefaults());
    // `void save()` keeps a rejected promise inside save()'s toast path rather than making
    // it an unhandled rejection from an event listener.
    saveButton.addEventListener("click", () => void save());

    listenToThisWindow(tauri, "shell-settings-changed", (event) => {
        if (event?.payload) {
            render(event.payload);
        }
    });

    // The leave warning the other settings pages get from settings-form.js, which looks only
    // at `form.js-settings-form` and so never sees this page. It asks the question that
    // enables Save. A panel no longer in the document belongs to a page already left, and
    // its listener stays quiet.
    (doc.defaultView ?? window).addEventListener("beforeunload", (event) => {
        if (panel.isConnected && hasUnsavedEdits()) {
            event.preventDefault();
            event.returnValue = "";
        }
    });

    void load();

    return true;
}

/**
 * Says that the shell could not read this computer's settings, with Try Again.
 *
 * @param {HTMLElement | null} holder
 * @param {unknown} error
 * @param {() => void} retry
 */
function showUnread(holder, error, retry) {
    if (!holder) {
        return;
    }
    setCallout(holder, `${APP_NAME} could not read this computer's settings, so they cannot be changed yet. ${escapeHtml(String(/** @type {any} */ (error)?.message ?? error))} `, {icon: "status-error", tone: "danger", small: true, markup: true, extra: MACHINE_NOTE_CLASS});
    const button = document.createElement("button");
    button.type = "button";
    button.className = "btn btn--link";
    button.textContent = "Try Again";
    button.addEventListener("click", retry);
    holder.lastElementChild?.append(button);
}

/** Why a window started with --port=N changes nothing here. */
const DEVELOPER_WINDOW_NOTE = "This window was started with --port for a development server, so it manages nothing on this "
    + "computer and these settings cannot be changed here. Your Apps keeps its own list for this window.";

/**
 * Asks the shell which operating system it runs on, so a callout names the right installer.
 *
 * @param {any} tauri
 * @returns {Promise<string>} `windows`, `linux` and so on, or `unknown`.
 */
async function askPlatform(tauri) {
    try {
        const info = await tauri.core.invoke("shell_info");
        return typeof info?.platform === "string" && info.platform !== "" ? info.platform : "unknown";
    } catch {
        return "unknown";
    }
}

/**
 * Fills a callout holder, or empties it so it takes no room.
 *
 * @param {HTMLElement | null} holder
 * @param {string} html The body as markup this module escaped, or `""` for none.
 * @param {string} [extra] The classes the holder keeps beside the callout's own.
 */
function showNote(holder, html, extra = "") {
    if (!holder) {
        return;
    }
    if (html === "") {
        holder.replaceChildren();
        return;
    }
    setCallout(holder, html, {icon: "status-info", small: true, markup: true, extra});
}

/**
 * Puts the Windows service's sign-in label and description in place of the Desktop shape's, or
 * puts the Desktop shape's back when the machine has moved to it.
 *
 * The first swap keeps the Desktop shape's words on the element, so a shape change on a page
 * left open restores them.
 *
 * @param {Element} panel
 * @param {boolean} service
 */
function showServiceWords(panel, service) {
    panel.querySelectorAll("[data-service-label]").forEach((row) => {
        const label = row.querySelector("strong");
        const words = /** @type {HTMLElement} */ (row).dataset.serviceLabel;
        swapWords(label, words, service);
    });
    panel.querySelectorAll("[data-service]").forEach((element) => {
        swapWords(/** @type {HTMLElement} */ (element), /** @type {HTMLElement} */ (element).dataset.service, service);
    });
}

/**
 * @param {HTMLElement | null} element
 * @param {string | undefined} words The Service shape's words.
 * @param {boolean} service
 */
function swapWords(element, words, service) {
    if (!element || !words) {
        return;
    }
    if (element.dataset.desktopWords === undefined) {
        element.dataset.desktopWords = element.textContent ?? "";
    }
    element.textContent = service ? words : element.dataset.desktopWords;
}

/**
 * Puts each Linux label and description in place of the Windows one.
 *
 * The Linux Server is a system service, so the Window switches are about the window's tray icon
 * there, and the page carries both wordings.
 *
 * @param {Element} panel
 */
function useLinuxWords(panel) {
    panel.querySelectorAll("[data-linux]").forEach((element) => {
        const words = /** @type {HTMLElement} */ (element).dataset.linux;
        if (words) {
            element.textContent = words;
        }
    });
    // A row's label is on the row rather than its `<strong>`, so the label stays plain markup.
    panel.querySelectorAll("[data-linux-label]").forEach((row) => {
        const label = row.querySelector("strong");
        const words = /** @type {HTMLElement} */ (row).dataset.linuxLabel;
        if (label && words) {
            label.textContent = words;
        }
    });

    // The section head comes from the settings shell, which carries one description.
    const description = panel.querySelector("#window .settings-section-text p");
    if (description) {
        description.textContent = LINUX_WINDOW_DESCRIPTION;
    }
}

/**
 * Puts each macOS label and description in place of the Windows one, and shows the badges
 * that only the macOS window carries.
 *
 * @param {Element} panel
 */
function useMacWords(panel) {
    // The two switches and the title bar a Mac disables get a badge that says where they apply.
    ["desktop-keep-in-tray", "desktop-still-running-notice", "desktop-title-bar"].forEach((id) => {
        const label = panel.querySelector(`#${id}`)?.closest(".settings-row")?.querySelector(".settings-row-key strong");
        // Inside the name, as the second part of its line, so it sits inline after it rather than stretching across the column.
        if (label && !label.querySelector("[data-macos-only]")) {
            label.innerHTML = '<span class="parts parts--inline">' + partsHtmlOf([escapeHtml(label.textContent ?? ""), badgeHtml(MAC_ONLY_BADGE, {small: true, attributes: {"data-macos-only": true}})]) + "</span>";
        }
    });
    panel.querySelectorAll("[data-macos]").forEach((element) => {
        const words = /** @type {HTMLElement} */ (element).dataset.macos;
        if (words) {
            element.textContent = words;
        }
    });
    panel.querySelectorAll("[data-macos-label]").forEach((row) => {
        const label = row.querySelector("strong");
        const words = /** @type {HTMLElement} */ (row).dataset.macosLabel;
        if (label && words) {
            label.textContent = words;
        }
    });

    const description = panel.querySelector("#window .settings-section-text p");
    if (description) {
        description.textContent = MAC_WINDOW_DESCRIPTION;
    }
}

/** The badge on the two Window switches and the title bar a Mac disables. */
const MAC_ONLY_BADGE = "Windows and Linux only";

/** The Window section's description in the macOS window. */
const MAC_WINDOW_DESCRIPTION = "What signing in does to the menu bar icon.";

/** The Window section's description in the Linux window, where the Server is a system service. */
const LINUX_WINDOW_DESCRIPTION = "What closing the window and signing in do to the tray icon.";

/**
 * Says why the Window switches do not apply on this install, or `""` where they do.
 *
 * @param {unknown} shape `desktop`, `service` or `none`.
 * @param {string} platform
 * @param {boolean} tray Whether the Linux window shows its tray icon.
 * @returns {string} Markup.
 */
function windowNoteHtml(shape, platform, tray) {
    if (platform === "linux") {
        return tray
            ? ""
            : "These settings do not apply, because this desktop shows no tray icon. KDE Plasma shows one, "
                + "and GNOME shows one with the AppIndicator extension.";
    }
    if (shape === "desktop") {
        return "";
    }
    const server = escapeHtml(APP_NAME) + " Server";
    const windows = platform === "windows";
    const choice = "<span class=\"option-name\">In My Windows Account</span>";

    if (shape === "service") {
        return (windows ? "The first two settings do not apply" : "These settings do not apply")
            + ", because " + server + " runs as a "
            + (windows ? "Windows" : "system") + " service on this computer. It starts with the computer and keeps "
            + "running when the window closes."
            + (windows ? " Running Setup again and choosing " + choice + " makes them apply." : "");
    }

    return "These settings do not apply, because no installed " + server + " was found on this computer."
        + (windows ? " Installing it with Setup and choosing " + choice + " makes them apply." : "");
}
