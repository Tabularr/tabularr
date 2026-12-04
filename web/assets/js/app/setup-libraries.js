/**
 * The Libraries step of the guided setup.
 *
 * Each suggested library is a choice card whose checkbox posts its plan, and the card itself shows
 * whether it is checked. The box that chooses a missing folder posts only while its row is checked. On a
 * first run the commit names how many libraries it adds. The list arrives after the page is
 * drawn, so once it lands the form reports a change and the setup page counts the checked rows
 * as unsaved.
 *
 * Add Library opens the step's own dialog, which checks one library's folder as the list checks
 * a suggestion's, then adds the library to Added by You as a checked card whose plan has the
 * shape a suggestion posts. The step's commit or Save creates it with the suggestions, so until
 * then the person can uncheck it or remove it like a suggestion. A folder that is no folder, that
 * Tabularr cannot open, or that overlaps a library keeps the dialog open with its reason.
 */

import {registerActions} from "app/actions";
import {postForm} from "app/csrf";
import {openModal, closeModal} from "app/settings-editor-core";
import {setInlineStatus} from "app/inline-status";

/**
 * The words the first run's commit shows for `count` checked libraries.
 *
 * @param {number} count
 * @returns {string}
 */
export function commitLabel(count) {
    if (count === 0) {
        return "Next";
    }
    return count === 1 ? "Add 1 Library" : "Add " + String(count) + " Libraries";
}

/**
 * Lets one row's folder boxes post only while its checkbox is checked.
 *
 * @param {HTMLElement} row
 */
function syncRow(row) {
    const checkbox = row.querySelector('input[name="library[]"]');
    const checked = checkbox instanceof HTMLInputElement && checkbox.checked;
    row.querySelectorAll("[data-setup-map]").forEach((input) => {
        if (input instanceof HTMLInputElement) {
            input.disabled = !checked;
        }
    });
}

/**
 * Names the checked count on the first run's commit.
 *
 * @param {ParentNode} root
 */
function syncCommit(root) {
    const commit = document.querySelector('[data-action="setup.commit"]');
    if (!(commit instanceof HTMLButtonElement)) {
        return;
    }
    const checked = root.querySelectorAll('input[name="library[]"]:checked').length;
    commit.textContent = commitLabel(checked);
}

/** @returns {HTMLElement | null} The Add Library dialog. */
function libraryDialog() {
    return document.getElementById("setup-library-modal");
}

/**
 * The library the dialog holds, as the plan the step's save takes, or the sentence that says
 * what is missing.
 *
 * @param {HTMLFormElement} form
 * @returns {{plan: {name: string, paths: Array<object>}} | {missing: string}}
 */
export function dialogPlan(form) {
    const fields = new FormData(form);
    const name = String(fields.get("name") ?? "").trim();
    const folder = String(fields.get("path") ?? "").trim();
    if (name === "") {
        return {missing: "Enter a name for the library."};
    }
    if (folder === "") {
        return {missing: "Enter the full path of the folder that holds the library."};
    }
    return {plan: {name, paths: [{
        key: "new", folder: "", local: folder, media_type: String(fields.get("media_type") ?? ""), manager: "", servers: [], mapping: "",
    }]}};
}

/**
 * Asks the step's folder check about `folder`, as the list asks about a suggestion's folder.
 *
 * @param {string} folder
 * @returns {Promise<{html: string, refusal: string} | null>} The check's line and its refusal, or null when Tabularr did not answer.
 */
async function checkFolder(folder) {
    const fields = new FormData();
    fields.append("path", folder);
    fields.append("new", "1");
    try {
        const response = await postForm("/setup/libraries/folder", fields);
        if (!response.ok) {
            return null;
        }
        const html = await response.text();
        const line = document.createElement("span");
        line.innerHTML = html;
        const refused = line.querySelector(".setup-path__meta.is-refused");
        return {html, refusal: refused?.textContent?.trim() ?? ""};
    } catch {
        return null;
    }
}

/**
 * The card of a library the dialog adds, built from the step's template, or null without one.
 *
 * @param {{name: string, paths: Array<{local: string, media_type: string}>}} plan
 * @param {string} checkHtml The folder's check line.
 * @returns {HTMLElement | null}
 */
export function addedCard(plan, checkHtml) {
    const template = document.getElementById("setup-added-library-template");
    if (!(template instanceof HTMLTemplateElement)) {
        return null;
    }
    const card = template.content.firstElementChild?.cloneNode(true);
    if (!(card instanceof HTMLElement)) {
        return null;
    }
    /** @type {Record<string, {label: string, icon: string}>} */
    let kinds = {};
    try {
        kinds = JSON.parse(template.dataset.kinds ?? "{}");
    } catch {
        kinds = {};
    }
    const path = plan.paths[0];
    const kind = kinds[path.media_type] ?? {label: "", icon: ""};
    const id = "setup-added-" + String(document.querySelectorAll("[data-setup-added-library]").length + 1) + "-" + String(Date.now());
    const checkbox = card.querySelector('input[name="library[]"]');
    if (checkbox instanceof HTMLInputElement) {
        checkbox.id = id;
        checkbox.value = JSON.stringify(plan);
    }
    card.querySelector("label.setup-lib__head")?.setAttribute("for", id);
    const fill = (selector, text) => {
        const element = card.querySelector(selector);
        if (element) {
            element.textContent = text;
        }
    };
    fill("[data-setup-added-name]", plan.name);
    fill("[data-setup-added-kind]", kind.label);
    fill("[data-setup-added-folder]", path.local);
    const icon = card.querySelector("[data-setup-added-icon]");
    if (icon) {
        icon.innerHTML = kind.icon;
    }
    const check = card.querySelector("[data-setup-added-check]");
    if (check) {
        check.innerHTML = checkHtml;
    }
    card.querySelector('[data-action="setup.remove-added-library"]')?.setAttribute("aria-label", "Remove " + plan.name);
    return card;
}

/**
 * Shows Added by You while it holds a card, names the checked count on the commit, and tells the
 * step's form that its libraries changed, so Setup counts them as unsaved.
 */
function addedChanged() {
    const section = document.querySelector("[data-setup-added]");
    if (section instanceof HTMLElement) {
        section.hidden = section.querySelector("[data-setup-added-library]") === null;
    }
    const form = section?.closest("form") ?? null;
    syncCommit(form ?? document);
    form?.dispatchEvent(new Event("change", {bubbles: true}));
}

/**
 * Checks the dialog's library and adds it to Added by You, then closes the dialog. A refusal
 * stays in the dialog with its reason.
 *
 * @param {HTMLElement} button The dialog's Add Library button.
 */
async function addLibrary(button) {
    const dialog = libraryDialog();
    const form = dialog?.querySelector("form[data-setup-library-form]");
    const message = document.getElementById("setup-library-message");
    const list = document.querySelector("[data-setup-added-list]");
    if (!(dialog instanceof HTMLElement) || !(form instanceof HTMLFormElement) || !(button instanceof HTMLButtonElement) || !(list instanceof HTMLElement)) {
        return;
    }
    const read = dialogPlan(form);
    if ("missing" in read) {
        setInlineStatus(message, read.missing, {tone: "error"});
        return;
    }
    button.disabled = true;
    setInlineStatus(message, "");
    const check = await checkFolder(read.plan.paths[0].local);
    button.disabled = false;
    if (check === null) {
        setInlineStatus(message, "The library was not added, because Tabularr did not answer. Try again.", {tone: "error"});
        return;
    }
    if (check.refusal !== "") {
        setInlineStatus(message, check.refusal, {tone: "error"});
        return;
    }
    const card = addedCard(read.plan, check.html);
    if (card === null) {
        return;
    }
    list.append(card);
    closeModal(dialog);
    form.reset();
    const shown = document.getElementById("setup-library-check");
    if (shown) {
        shown.innerHTML = "";
    }
    addedChanged();
}

registerActions({
    // The list has landed: set every row's folder boxes, name the commit, and let the setup page
    // compare the form with what the settings hold.
    "setup.libraries-ready": (element) => {
        element.querySelectorAll("[data-setup-library]").forEach((row) => {
            if (row instanceof HTMLElement) {
                syncRow(row);
            }
        });
        syncCommit(element.closest("form") ?? element);
        element.closest("form")?.dispatchEvent(new Event("change", {bubbles: true}));
    },
    // A checkbox changed: set its row's folder boxes and name the commit again.
    "setup.library-check": (element) => {
        const row = element.closest("[data-setup-library]");
        if (row instanceof HTMLElement) {
            syncRow(row);
        }
        syncCommit(element.closest("form") ?? document);
    },
    "setup.add-library": () => {
        const dialog = libraryDialog();
        if (dialog instanceof HTMLElement) {
            setInlineStatus(document.getElementById("setup-library-message"), "");
            openModal(dialog);
            document.getElementById("setup-library-name")?.focus();
        }
    },
    "setup.close-library": () => {
        const dialog = libraryDialog();
        if (dialog instanceof HTMLElement) {
            closeModal(dialog);
        }
    },
    "setup.save-library": (element) => {
        void addLibrary(element);
    },
    // A library the dialog added leaves the list before anything creates it.
    "setup.remove-added-library": (element) => {
        element.closest("[data-setup-added-library]")?.remove();
        addedChanged();
    },
});
