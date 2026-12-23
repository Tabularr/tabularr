/**
 * Your Apps on Settings → Desktop: the programs on this computer that a Default Apps rule's
 * "One of Your Apps" choice opens files with.
 *
 * The list lives in the desktop app's own settings file, one per computer, and the Server
 * never sees a program. This module reads it over the Tauri bridge and changes it there: Add
 * App picks a program in the file dialog and asks for its name, Change Program picks a new
 * program for the same name, so every rule that names it keeps working, and Remove forgets the
 * name. Each takes effect at once. The shell then tells every window, which redraws this list
 * and the Default Apps card's app pickers through `onUserAppsChanged`.
 *
 * A browser tab leaves the server-rendered frame alone: a line saying apps are named in the
 * desktop app, and a disabled Add App.
 */

import {registerActions} from "app/actions";
import {pathBaseName} from "app/client-paths";
import {confirmAsk} from "app/confirm";
import {escapeHtml, isolate, nameHtml} from "app/core";
import {rulesNamingApp} from "app/default-apps";
import {addUserApp, isDesktopShell, listUserAppPrograms, onUserAppsChanged, pickUserAppProgram, removeUserApp} from "app/desktop-shell";
import {emptyLineHtml} from "app/empty-state";
import {iconClasses} from "app/icons";
import {inlineStatusHtml, setInlineStatus} from "app/inline-status";
import {valueTitleHtml} from "app/value-title";

/** @returns {HTMLElement | null} */
function card() {
    const element = document.querySelector("[data-your-apps]");
    return element instanceof HTMLElement ? element : null;
}

/**
 * Writes the status line in the section's header.
 *
 * @param {string} message
 * @param {"" | "success" | "error"} [tone]
 */
function say(message, tone = "") {
    const line = document.querySelector("[data-your-apps-status]");
    if (line instanceof HTMLElement) {
        setInlineStatus(line, message, {tone, fade: tone === "success"});
    }
}

/**
 * Draws the list. Each row names the app, shows its program, and says plainly when that program
 * is no longer on this computer.
 *
 * @param {import("app/desktop-shell").UserApp[]} apps
 */
function render(apps) {
    const root = card();
    if (!root) {
        return;
    }
    const list = root.querySelector("[data-your-apps-list]");
    const empty = root.querySelector("[data-your-apps-empty]");
    const add = document.getElementById("your-apps-add");
    if (add instanceof HTMLButtonElement) {
        add.disabled = false;
    }
    if (empty instanceof HTMLElement) {
        const line = empty.querySelector("span") ?? empty;
        line.textContent = "No apps are named on this computer yet. Add one to open files with it from a Default Apps rule.";
        empty.hidden = apps.length > 0;
    }
    if (!(list instanceof HTMLElement)) {
        return;
    }
    list.innerHTML = apps.map((app) => {
        const name = escapeHtml(app.name);
        const missing = app.missing
            ? inlineStatusHtml("This program is no longer on this computer. Change Program to choose it again.", {tone: "warning", small: true})
            : "";
        return `<div class="default-apps-app" role="listitem" data-your-app="${name}">`
            + `<div class="default-apps-app-text"><strong>${nameHtml(app.name)}</strong>`
            + `<span class="settings-row-desc default-apps-app-program"${valueTitleHtml(app.program)}>${escapeHtml(app.program)}</span>${missing}</div>`
            + "<div class=\"default-apps-app-actions\">"
            + `<button type="button" class="btn btn--sm" data-action="your-apps.change" aria-label="Change the program ${name} runs">Change Program…</button>`
            + `<button type="button" class="btn btn--sm btn--icon btn--danger" data-action="your-apps.remove" aria-label="Remove ${name}" data-tooltip="Remove ${name} from this computer.">`
            + `<i class="${iconClasses("delete-item")}" aria-hidden="true"></i></button>`
            + "</div></div>";
    }).join("");
}

/** Reads the list from the shell and draws it. */
function refresh() {
    void listUserAppPrograms().then(render).catch(renderUnread);
}

/**
 * Says in the list's place that the shell could not read this computer's apps, with Try Again.
 *
 * @param {unknown} error
 */
function renderUnread(error) {
    const root = card();
    const list = root?.querySelector("[data-your-apps-list]");
    const empty = root?.querySelector("[data-your-apps-empty]");
    if (!(list instanceof HTMLElement)) {
        return;
    }
    if (empty instanceof HTMLElement) {
        empty.hidden = true;
    }
    list.innerHTML = emptyLineHtml(`This computer's apps could not be read. ${messageOf(error)}`, {icon: "status-error", error: true});
    const retry = document.createElement("button");
    retry.type = "button";
    retry.className = "btn btn--sm";
    retry.dataset.action = "your-apps.retry";
    retry.textContent = "Try Again";
    list.firstElementChild?.setAttribute("role", "alert");
    list.firstElementChild?.append(retry);
}

/**
 * A name to offer for a program: its file name without the extension, with a capital first
 * letter when the file name has none.
 *
 * @param {string} program
 * @returns {string}
 */
export function suggestedAppName(program) {
    const file = pathBaseName(program);
    const stem = file.replace(/\.(exe|app|appimage|sh)$/i, "");
    return stem === stem.toLowerCase() ? stem.charAt(0).toUpperCase() + stem.slice(1) : stem;
}

/** @param {Element} element @returns {string} */
function appNameOf(element) {
    const row = element.closest("[data-your-app]");
    return row instanceof HTMLElement ? row.dataset.yourApp ?? "" : "";
}

/**
 * @param {unknown} error
 * @returns {string}
 */
function messageOf(error) {
    return String(/** @type {any} */ (error)?.message ?? error);
}

/** Add App: pick the program first, then name it in a dialog that stays open on a refusal. */
async function addApp() {
    const program = await pickUserAppProgram().catch((error) => {
        say(messageOf(error), "error");
        return null;
    });
    if (program === null) {
        return;
    }
    const existing = (await listUserAppPrograms()).map((app) => app.name);
    const result = await confirmAsk({
        title: "Add App",
        message: "A Default Apps rule names this program by its name, on this computer.",
        detail: program,
        input: {label: "App Name", value: suggestedAppName(program)},
        okLabel: "Add",
        task: {
            submit: async (_requestId, state) => {
                const name = state.inputValue.trim();
                if (name === "") {
                    return {ok: false, error: "An app needs a name."};
                }
                if (existing.includes(name)) {
                    return {ok: false, error: `An app named ${isolate(name)} is already on this computer. Use its Change Program instead.`};
                }
                try {
                    await addUserApp(name, program);
                } catch (error) {
                    return {ok: false, error: messageOf(error)};
                }
                return {ok: true};
            },
        },
    });
    if (result.confirmed) {
        say(`Added ${result.inputValue.trim()}.`, "success");
        refresh();
    }
}

/**
 * Change Program: the same name runs a new program, so every rule that names it keeps it.
 *
 * @param {string} name
 */
async function changeProgram(name) {
    try {
        const program = await pickUserAppProgram();
        if (program === null) {
            return;
        }
        await addUserApp(name, program);
        say(`${name} now opens files with ${program}.`, "success");
        refresh();
    } catch (error) {
        say(messageOf(error), "error");
    }
}

/**
 * Remove: asks first only when a rule names the app, because then files change what they open
 * with.
 *
 * @param {string} name
 */
async function removeApp(name) {
    const rules = rulesNamingApp(name);
    if (rules > 0) {
        const result = await confirmAsk({
            title: "Remove App",
            message: `${rules === 1 ? "1 rule opens" : `${rules} rules open`} files with ${isolate(name)}. On this computer those files open with the browser choice instead, until an app named ${isolate(name)} is added again.`,
            okLabel: "Remove",
            okVariant: "danger",
            variant: "danger",
        });
        if (!result.confirmed) {
            return;
        }
    }
    try {
        await removeUserApp(name);
        say(`Removed ${isolate(name)}.`, "success");
        refresh();
    } catch (error) {
        say(messageOf(error), "error");
    }
}

/**
 * Fills Your Apps when it is the page on screen and the page runs in the desktop app. It runs
 * after `installDesktopShell()`, as `installDesktopSettings()` does, because a mount action on
 * the first load would run before the shell is known.
 *
 * @returns {boolean} whether there was a card to fill
 */
export function installYourApps() {
    if (!card() || !isDesktopShell()) {
        return false;
    }
    refresh();

    return true;
}

// Only the shell tells this, and a page with no card ignores it.
onUserAppsChanged(render);

registerActions({
    "your-apps.add": () => {
        void addApp();
    },
    "your-apps.retry": () => refresh(),
    "your-apps.change": (element) => {
        const name = appNameOf(element);
        if (name !== "") {
            void changeProgram(name);
        }
    },
    "your-apps.remove": (element) => {
        const name = appNameOf(element);
        if (name !== "") {
            void removeApp(name);
        }
    },
});
