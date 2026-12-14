/**
 * The Libraries step of the guided setup.
 *
 * Each suggested library is a choice card whose checkbox posts its plan, and the card itself shows
 * whether it is checked. The box that chooses a missing folder posts only while its row is checked. On a
 * first run the commit names how many libraries it adds. The list arrives after the page is
 * drawn, so once it lands the form reports a change and the setup page counts the checked rows
 * as unsaved.
 *
 * Add Library opens the step's own dialog, which holds one library's name, media type, Default
 * View, and one or more folders, each with its own box, picker, file count, and Remove. A folder
 * written into its box shows at once that Tabularr is counting its files, and the count, or what
 * is wrong with the folder, replaces that line when the check answers. The dialog then adds the
 * library to Added by You as a checked card whose plan has the shape a suggestion posts, and the
 * step's commit or Save creates it with the suggestions, so until then the person can edit,
 * uncheck, or remove it. Edit opens the same dialog filled in, and its save puts the card back in
 * its place.
 *
 * Adding never waits on a count. A folder whose check has answered is taken as it answered, so a
 * folder that is no folder, that Tabularr cannot open, or that overlaps a library keeps the dialog
 * open with its reason. A folder whose check has not answered yet, such as one on a network drive
 * that is waking up, goes on the card with its counting line, and the answer lands on the card;
 * an answer that refuses the folder unchecks the card and says why on its line.
 *
 * Every card and the dialog show the library's Default View. Choosing a media type in the dialog
 * chooses that type's view, and a view the person chooses on a card is written into the plan its
 * checkbox posts, so the step adds the view each card shows.
 */

import {registerActions} from "app/actions";
import {getComboboxFromElement} from "app/combobox";
import {countText} from "app/count-formatter";
import {postForm} from "app/csrf";
import {shellApi} from "app/desktop-shell";
import {escapeHtml} from "app/core";
import {iconHtml} from "app/icons";
import {openModal, closeModal} from "app/settings-editor-core";
import {initSettingsDirectoryPickers} from "app/settings-directory-picker";
import {setInlineStatus} from "app/inline-status";
import {spinnerHtml} from "app/spinner";

/** How long typing in a folder box rests before Tabularr checks the folder. */
const TYPING_REST_MS = 500;

/** The words of a folder's line while Tabularr counts its files, as the list of suggestions says them. */
const COUNTING = "Counting files";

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
    return "Add " + countText(count, "Library", "Libraries");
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
 * The folders the dialog holds, in their order, without the boxes left empty.
 *
 * @param {ParentNode} form
 * @returns {string[]}
 */
function dialogFolders(form) {
    return Array.from(form.querySelectorAll("[data-setup-folder] input[name='path']"))
        .map((input) => (input instanceof HTMLInputElement ? input.value.trim() : ""))
        .filter((folder) => folder !== "");
}

/**
 * The library the dialog holds, as the plan the step's save takes, or the sentence that says
 * what is missing.
 *
 * @param {HTMLFormElement} form
 * @returns {{plan: {name: string, default_view: string, paths: Array<object>}} | {missing: string}}
 */
export function dialogPlan(form) {
    const fields = new FormData(form);
    const name = String(fields.get("name") ?? "").trim();
    const folders = dialogFolders(form);
    if (name === "") {
        return {missing: "Enter a name for the library."};
    }
    if (folders.length === 0) {
        return {missing: "Enter the full path of the folder that holds the library."};
    }
    const mediaType = String(fields.get("media_type") ?? "");
    return {plan: {name, default_view: String(fields.get("default_view") ?? ""), paths: folders.map((folder) => ({
        key: "new", folder: "", local: folder, media_type: mediaType, manager: "", servers: [], mapping: "",
    }))}};
}

/**
 * Chooses, in the dialog's Default View, the view of the media type the dialog holds, from the
 * views by type the control's container carries.
 *
 * @param {HTMLFormElement} form
 */
export function chooseViewOfKind(form) {
    const container = form.querySelector("[data-setup-library-views]");
    if (!(container instanceof HTMLElement)) {
        return;
    }
    /** @type {Record<string, string>} */
    let views = {};
    try {
        views = JSON.parse(container.dataset.viewsByKind ?? "{}");
    } catch {
        views = {};
    }
    chooseView(form, views[String(new FormData(form).get("media_type") ?? "")] ?? "");
}

/**
 * Chooses `view` in the dialog's Default View.
 *
 * @param {ParentNode} form
 * @param {string} view
 */
function chooseView(form, view) {
    form.querySelectorAll('[data-setup-library-views] input[name="default_view"]').forEach((input) => {
        if (input instanceof HTMLInputElement) {
            input.checked = input.value === view;
        }
    });
}

/**
 * Writes the view a card's Default View shows into the plan its checkbox posts.
 *
 * @param {HTMLElement} card
 */
export function keepCardView(card) {
    const checkbox = card.querySelector('input[name="library[]"]');
    const chosen = card.querySelector("input[data-setup-view]:checked");
    if (!(checkbox instanceof HTMLInputElement) || !(chosen instanceof HTMLInputElement)) {
        return;
    }
    try {
        const plan = JSON.parse(checkbox.value);
        plan.default_view = chosen.value;
        checkbox.value = JSON.stringify(plan);
    } catch {
        // A plan that does not read as JSON is the server's to refuse.
    }
}

/**
 * What the step's folder check answered for a folder: its line, and its refusal or "".
 *
 * @typedef {{html: string, refusal: string}} FolderAnswer
 */

/**
 * The check of each folder asked about on this page, kept while it waits and after it answers,
 * so Add Library and Edit take a folder's answer rather than count its files again. A check that
 * Tabularr did not answer is dropped, so the next one asks again.
 *
 * @type {Map<string, {answer: FolderAnswer | null, asked: Promise<FolderAnswer | null>}>}
 */
const folderChecks = new Map();

/** Forgets every folder's check, for a test that starts again. */
export function forgetFolderChecks() {
    folderChecks.clear();
}

/**
 * Asks the step's folder check about `folder`, as the list asks about a suggestion's folder, or
 * gives the check already asked.
 *
 * @param {string} folder
 * @returns {{answer: FolderAnswer | null, asked: Promise<FolderAnswer | null>}}
 */
function checkFolder(folder) {
    const known = folderChecks.get(folder);
    if (known) {
        return known;
    }
    const fields = new FormData();
    fields.append("path", folder);
    fields.append("new", "1");
    /** @type {{answer: FolderAnswer | null, asked: Promise<FolderAnswer | null>}} */
    const check = {answer: null, asked: Promise.resolve(null)};
    check.asked = (async () => {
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
    })().then((answer) => {
        check.answer = answer;
        if (answer === null) {
            folderChecks.delete(folder);
        }
        return answer;
    });
    folderChecks.set(folder, check);
    return check;
}

/** The line of a folder whose files Tabularr is counting. */
function countingHtml() {
    return `<span class="setup-path__icon">${spinnerHtml()}</span><span class="setup-path__meta">${escapeHtml(COUNTING)}</span>`;
}

/** The line of a folder whose check Tabularr did not answer. */
function unansweredHtml() {
    return `<span class="setup-path__icon is-missing">${iconHtml("status-warning")}</span>`
        + '<span class="setup-path__meta">Tabularr did not answer. Choose the folder again to check it.</span>';
}

/**
 * Shows the check of `folder` in `line`: its answer when the check has answered, or the counting
 * line until it does, and then the answer, while `line` still stands for that folder. `landed`
 * runs with an answer that arrives later.
 *
 * @param {HTMLElement} line
 * @param {string} folder
 * @param {(answer: FolderAnswer | null) => void} [landed]
 */
function showCheck(line, folder, landed) {
    line.dataset.folder = folder;
    const check = checkFolder(folder);
    if (check.answer !== null) {
        line.innerHTML = check.answer.html;
        return;
    }
    line.innerHTML = countingHtml();
    void check.asked.then((answer) => {
        if (line.dataset.folder !== folder) {
            return;
        }
        line.innerHTML = answer === null ? unansweredHtml() : answer.html;
        landed?.(answer);
    });
}

/** Timers of the folder boxes whose typing has not rested yet. */
const typingTimers = new WeakMap();

/**
 * A folder box changed: its line shows at once that Tabularr counts the folder's files, and the
 * check starts when typing rests, or at once for a folder the picker wrote or the person left.
 *
 * @param {HTMLInputElement} input
 * @param {boolean} rested whether the value is final, as a change event says
 */
function folderTyped(input, rested) {
    const row = input.closest("[data-setup-folder]");
    const line = row?.querySelector("[data-setup-folder-check]");
    if (!(line instanceof HTMLElement)) {
        return;
    }
    clearTimeout(typingTimers.get(input));
    const folder = input.value.trim();
    if (folder === "") {
        delete line.dataset.folder;
        line.innerHTML = "";
        return;
    }
    if (rested) {
        showCheck(line, folder);
        return;
    }
    const known = folderChecks.get(folder)?.answer ?? null;
    line.dataset.folder = folder;
    line.innerHTML = known === null ? countingHtml() : known.html;
    if (known === null) {
        typingTimers.set(input, setTimeout(() => {
            if (input.value.trim() === folder) {
                showCheck(line, folder);
            }
        }, TYPING_REST_MS));
    }
}

/**
 * The dialog's folder rows: the first, which carries the Folder label, and any added after it.
 * Remove shows on each row while there are two or more, and each further box is named by its
 * number for a screen reader.
 *
 * @param {ParentNode} form
 */
function syncFolderRows(form) {
    const rows = Array.from(form.querySelectorAll("[data-setup-folder]"));
    rows.forEach((row, index) => {
        const remove = row.querySelector('[data-action="setup.remove-library-folder"]');
        if (remove instanceof HTMLElement) {
            remove.hidden = rows.length < 2;
        }
        const input = row.querySelector("input[name='path']");
        if (index > 0 && input instanceof HTMLInputElement) {
            input.setAttribute("aria-label", "Folder " + String(index + 1));
        }
    });
}

/**
 * Adds a folder row to the dialog, holding `folder`, and wires its picker.
 *
 * @param {HTMLFormElement} form
 * @param {string} folder
 * @returns {HTMLElement | null} the row
 */
function addFolderRow(form, folder) {
    const template = document.getElementById("setup-library-folder-template");
    const list = form.querySelector("[data-setup-folders]");
    if (!(template instanceof HTMLTemplateElement) || !(list instanceof HTMLElement)) {
        return null;
    }
    const row = template.content.firstElementChild?.cloneNode(true);
    if (!(row instanceof HTMLElement)) {
        return null;
    }
    list.append(row);
    initSettingsDirectoryPickers(shellApi(), document);
    const input = row.querySelector("input[name='path']");
    if (input instanceof HTMLInputElement && folder !== "") {
        input.value = folder;
        folderTyped(input, true);
    }
    syncFolderRows(form);
    return row;
}

/**
 * Puts the dialog's folders back to `folders`, one row each and at least one row, with each
 * folder's check as it stands.
 *
 * @param {HTMLFormElement} form
 * @param {string[]} folders
 */
function setDialogFolders(form, folders) {
    const rows = Array.from(form.querySelectorAll("[data-setup-folder]"));
    rows.slice(1).forEach((row) => row.remove());
    const first = rows[0]?.querySelector("input[name='path']");
    if (first instanceof HTMLInputElement) {
        first.value = folders[0] ?? "";
        folderTyped(first, true);
    }
    folders.slice(1).forEach((folder) => addFolderRow(form, folder));
    syncFolderRows(form);
}

/**
 * The card of a library the dialog adds, built from the step's template, or null without one.
 * Each folder has its line, which shows the folder's check, and an answer that arrives after the
 * card and refuses the folder unchecks the card.
 *
 * @param {{name: string, default_view?: string, paths: Array<{local: string, media_type: string}>}} plan
 * @returns {HTMLElement | null}
 */
export function addedCard(plan) {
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
    const kind = kinds[plan.paths[0]?.media_type ?? ""] ?? {label: "", icon: ""};
    const id = "setup-added-" + String(document.querySelectorAll("[data-setup-added-library]").length + 1) + "-" + String(Date.now());
    const checkbox = card.querySelector('input[name="library[]"]');
    if (checkbox instanceof HTMLInputElement) {
        checkbox.id = id;
        checkbox.value = JSON.stringify(plan);
    }
    card.querySelector("label.setup-lib__head")?.setAttribute("for", id);
    // The Default View's ids and name follow the card's, and its choice follows the plan's.
    card.querySelector(".setup-lib__view-label")?.setAttribute("id", id + "-view-label");
    card.querySelector(".setup-lib__view [role=radiogroup]")?.setAttribute("aria-labelledby", id + "-view-label");
    card.querySelectorAll("input[data-setup-view]").forEach((input) => {
        if (input instanceof HTMLInputElement) {
            input.id = id + "-view-" + input.value;
            input.name = id + "-view";
            input.checked = input.value === plan.default_view;
            input.nextElementSibling?.setAttribute("for", input.id);
        }
    });
    const fill = (selector, text) => {
        const element = card.querySelector(selector);
        if (element) {
            element.textContent = text;
        }
    };
    fill("[data-setup-added-name]", plan.name);
    fill("[data-setup-added-kind]", kind.label);
    const icon = card.querySelector("[data-setup-added-icon]");
    if (icon) {
        icon.innerHTML = kind.icon;
    }
    const folders = card.querySelector("[data-setup-added-folders]");
    const prototype = folders?.firstElementChild;
    if (folders instanceof HTMLElement && prototype instanceof HTMLElement) {
        prototype.remove();
        for (const path of plan.paths) {
            const line = /** @type {HTMLElement} */ (prototype.cloneNode(true));
            const value = line.querySelector("[data-setup-added-folder]");
            if (value) {
                value.textContent = path.local;
            }
            folders.append(line);
            const check = line.querySelector("[data-setup-added-check]");
            if (check instanceof HTMLElement) {
                showCheck(check, path.local, (answer) => {
                    if (answer !== null && answer.refusal !== "") {
                        refuseCard(card);
                    }
                });
            }
        }
    }
    card.querySelector('[data-action="setup.edit-added-library"]')?.setAttribute("aria-label", "Edit " + plan.name);
    card.querySelector('[data-action="setup.remove-added-library"]')?.setAttribute("aria-label", "Remove " + plan.name);
    return card;
}

/**
 * Unchecks a card whose folder the check refused after the card was added, so the step's save
 * leaves it out, while its line says why.
 *
 * @param {HTMLElement} card
 */
function refuseCard(card) {
    const checkbox = card.querySelector('input[name="library[]"]');
    if (checkbox instanceof HTMLInputElement && checkbox.checked) {
        checkbox.checked = false;
        addedChanged();
    }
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

/** The card the dialog edits, or null while it adds a library. */
let editing = null;

/**
 * Sets the dialog's title and its save button for adding a library or for editing one.
 *
 * @param {HTMLElement} dialog
 * @param {boolean} edit
 */
function dialogMode(dialog, edit) {
    const title = dialog.querySelector("#setup-library-modal-title");
    if (title) {
        title.textContent = edit ? "Edit Library" : "Add Library";
    }
    const save = dialog.querySelector("[data-setup-library-save]");
    if (save) {
        save.lastChild?.replaceWith(document.createTextNode(edit ? " Save Library" : " Add Library"));
    }
}

/**
 * Opens the dialog empty, to add a library, or filled with the plan of `card`, to edit it.
 *
 * @param {HTMLElement | null} card
 */
function openLibraryDialog(card) {
    const dialog = libraryDialog();
    const form = dialog?.querySelector("form[data-setup-library-form]");
    if (!(dialog instanceof HTMLElement) || !(form instanceof HTMLFormElement)) {
        return;
    }
    editing = card;
    /** @type {{name?: string, default_view?: string, paths?: Array<{local: string, media_type: string}>}} */
    let plan = {};
    const checkbox = card?.querySelector('input[name="library[]"]');
    if (checkbox instanceof HTMLInputElement) {
        try {
            plan = JSON.parse(checkbox.value);
        } catch {
            plan = {};
        }
    }
    dialogMode(dialog, card !== null);
    setInlineStatus(document.getElementById("setup-library-message"), "");
    if (card === null) {
        form.reset();
        const kind = form.querySelector("[name='media_type']");
        if (kind instanceof HTMLInputElement) {
            getComboboxFromElement(form.querySelector("#setup-library-kind"))?.setValue(kind.value, true);
        }
        chooseViewOfKind(form);
        setDialogFolders(form, []);
    } else {
        const name = form.querySelector("#setup-library-name");
        if (name instanceof HTMLInputElement) {
            name.value = plan.name ?? "";
        }
        const kind = plan.paths?.[0]?.media_type ?? "";
        const combo = getComboboxFromElement(form.querySelector("#setup-library-kind"));
        if (combo !== null) {
            combo.setValue(kind, true);
        } else {
            const hidden = form.querySelector("[name='media_type']");
            if (hidden instanceof HTMLInputElement) {
                hidden.value = kind;
            }
        }
        chooseView(form, plan.default_view ?? "");
        setDialogFolders(form, (plan.paths ?? []).map((path) => path.local));
    }
    openModal(dialog);
    document.getElementById("setup-library-name")?.focus();
}

/**
 * Adds the dialog's library to Added by You, or puts the card it edits back with the dialog's
 * library, then closes the dialog. A folder whose check refused it keeps the dialog open with its
 * reason. A folder whose check has not answered goes on the card as it is, so a slow count never
 * holds the person up.
 */
function saveLibrary() {
    const dialog = libraryDialog();
    const form = dialog?.querySelector("form[data-setup-library-form]");
    const message = document.getElementById("setup-library-message");
    const list = document.querySelector("[data-setup-added-list]");
    if (!(dialog instanceof HTMLElement) || !(form instanceof HTMLFormElement) || !(list instanceof HTMLElement)) {
        return;
    }
    const read = dialogPlan(form);
    if ("missing" in read) {
        setInlineStatus(message, read.missing, {tone: "error"});
        return;
    }
    const folders = read.plan.paths.map((path) => path.local);
    if (new Set(folders).size !== folders.length) {
        setInlineStatus(message, "The same folder is listed twice. Remove one of them.", {tone: "error"});
        return;
    }
    for (const folder of folders) {
        const refusal = checkFolder(folder).answer?.refusal ?? "";
        if (refusal !== "") {
            setInlineStatus(message, refusal, {tone: "error"});
            return;
        }
    }
    setInlineStatus(message, "");
    const card = addedCard(read.plan);
    if (card === null) {
        return;
    }
    if (editing !== null && editing.isConnected) {
        const checked = editing.querySelector('input[name="library[]"]');
        editing.replaceWith(card);
        const box = card.querySelector('input[name="library[]"]');
        if (box instanceof HTMLInputElement && checked instanceof HTMLInputElement) {
            box.checked = box.checked && checked.checked;
        }
    } else {
        list.append(card);
    }
    const edited = editing !== null;
    editing = null;
    closeModal(dialog);
    form.reset();
    setDialogFolders(form, []);
    addedChanged();
    // The Edit button that opened the dialog went with the card it replaced, so the focus goes to
    // the new card's Edit button. Closing after an add gives the focus back to Add Library itself.
    if (edited) {
        const edit = card.querySelector('[data-action="setup.edit-added-library"]');
        if (edit instanceof HTMLElement) {
            edit.focus();
        }
    }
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
        openLibraryDialog(null);
    },
    // A card the dialog added opens the dialog again, filled with what the card holds.
    "setup.edit-added-library": (element) => {
        const card = element.closest("[data-setup-added-library]");
        if (card instanceof HTMLElement) {
            openLibraryDialog(card);
        }
    },
    // The dialog's media type changed: its Default View follows it.
    "setup.library-kind": (element) => {
        const form = element.closest("form");
        if (form instanceof HTMLFormElement) {
            chooseViewOfKind(form);
        }
    },
    // A folder box is being typed in: its line says Tabularr counts, and the check waits for typing to rest.
    "setup.library-folder-typed": (element) => {
        if (element instanceof HTMLInputElement) {
            folderTyped(element, false);
        }
    },
    // A folder box holds its folder, from the picker or as the person left it: the check starts now.
    "setup.library-folder-chosen": (element) => {
        if (element instanceof HTMLInputElement) {
            folderTyped(element, true);
        }
    },
    "setup.add-library-folder": (element) => {
        const form = element.closest("form");
        if (form instanceof HTMLFormElement) {
            addFolderRow(form, "")?.querySelector("input[name='path']")?.focus();
        }
    },
    "setup.remove-library-folder": (element) => {
        const form = element.closest("form");
        const row = element.closest("[data-setup-folder]");
        if (!(form instanceof HTMLFormElement) || !(row instanceof HTMLElement)) {
            return;
        }
        const rows = Array.from(form.querySelectorAll("[data-setup-folder]"));
        const index = rows.indexOf(row);
        if (index === 0 && rows.length > 1) {
            // The first row carries the Folder label, so the second row's folder moves up into it.
            const next = rows[1].querySelector("input[name='path']");
            const first = row.querySelector("input[name='path']");
            if (next instanceof HTMLInputElement && first instanceof HTMLInputElement) {
                first.value = next.value;
                folderTyped(first, true);
            }
            rows[1].remove();
        } else {
            row.remove();
        }
        syncFolderRows(form);
        const focus = form.querySelectorAll("[data-setup-folder] input[name='path']")[Math.max(0, index - 1)];
        if (focus instanceof HTMLElement) {
            focus.focus();
        }
    },
    // A card's Default View changed: its plan takes the view, and the step counts it as unsaved.
    "setup.library-view": (element) => {
        const card = element.closest("[data-setup-library]");
        if (card instanceof HTMLElement) {
            keepCardView(card);
        }
    },
    "setup.close-library": () => {
        const dialog = libraryDialog();
        if (dialog instanceof HTMLElement) {
            editing = null;
            closeModal(dialog);
        }
    },
    "setup.save-library": () => {
        saveLibrary();
    },
    // A library the dialog added leaves the list before anything creates it.
    "setup.remove-added-library": (element) => {
        element.closest("[data-setup-added-library]")?.remove();
        addedChanged();
    },
});
