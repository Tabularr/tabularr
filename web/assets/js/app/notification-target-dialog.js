/**
 * The target dialog of the Notifications page: the kind picker for a new target, then its
 * fields, its events with their conditions and its path rules, and Save and Send Test. Save
 * closes the dialog, and Send Test saves and stays on it. A chevron opens an event's settings.
 *
 * A stored address or header list opens blank with its hint, and Show asks
 * `/ui/settings/notifications/{id}/reveal` for one value, as a connection's key does. Each
 * event's conditions are built from the defaults the page renders and the target's stored
 * conditions. A chat or push target also checks the facts each event's message lists and
 * writes the template its sentence comes from, in a Message fold that opens by itself when the
 * stored choices differ from the defaults, and a name button writes `{name}` at the cursor.
 * A Script target picks its file from the scripts folder's files the page lists,
 * and sets its time limit. Send Test saves first, so it sends what the dialog shows, and the
 * result arrives through `showTestResult()` when the hub reports the delivery.
 */

import {registerActions} from "app/actions";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";
import {createComboBox, getCombobox} from "app/combobox";
import {optionNameHtml} from "app/core";
import {createKindPicker} from "app/kind-picker";
import {confirmDialog} from "app/confirm";
import {gateCommit, refreshCommit} from "app/dialog-commit";
import {requestJson} from "app/json-request";
import {setInlineStatus} from "app/inline-status";
import {iconClasses} from "app/icons";
import {isMercureLive} from "app/mercure-stream";
import {addPathMappingRow, readPathMappingRows} from "app/settings-api-tokens";

const MODAL_ID = "notification-target-modal";
const BASE = "/ui/settings/notifications";

/** The fields that hold a stored secret, which open blank and empty again after a save. */
const SECRET_FIELDS = ["nt-url", "nt-headers", "nt-token"];

/**
 * @typedef {object} NotificationTargetFields
 * @property {number} id
 * @property {string} name
 * @property {string} kind
 * @property {boolean} enabled
 * @property {Array<{remote: string, local: string}>} pathMappings
 * @property {Record<string, Record<string, unknown>>} events
 * @property {Record<string, {template?: string, hiddenFacts?: string[]}>} [messages] a chat or push target's choices by event
 * @property {{url: boolean, headers: boolean, token: boolean}} stored
 * @property {string} [script] the file a Script target runs
 * @property {number} [timeLimit] a Script target's time limit in seconds
 * @property {string} [tag] the tag an Apprise target sends, or ""
 * @property {string} [postAs] the name a Discord target posts under, or ""
 */

const SCRIPT_PICKER_ID = "nt-script";

/** What the open Script list says while the scripts folder holds no script. */
export const EMPTY_SCRIPT_LIST_MESSAGE = "There is no script in the scripts folder yet. The line under this list says where to put one.";
const DEFAULT_TIME_LIMIT = 60;

/** The kinds that take message choices. */
const CHAT_KINDS = ["discord", "ntfy", "apprise"];

/** The template every event sends until a target writes another. */
const DEFAULT_TEMPLATE = "{message}";

const dialog = {
    id: 0,
    kind: "",
    stored: {url: false, headers: false, token: false},
    headersCleared: false,
    tokenCleared: false,
    saving: false,
    /** The event id of the test whose result the dialog waits for, or "". */
    testEventId: "",
    /** Bumped on every open and close, so a reveal still in flight belongs to nothing. */
    generation: 0,
    baseline: "",
    markHtml: "",
    /** The stored values Show put into the secret fields, which are not edits. */
    revealed: /** @type {Record<string, string>} */ ({}),
};

/** @type {import("app/kind-picker").KindPicker|null} */
let kindPicker = null;

/** @type {() => void} */
let onSaved = () => {};

registerActions({
    "notifications.close-target": () => void requestClose(),
    "notifications.save-target": () => void saveAndClose(),
    "notifications.test-target": () => void testTarget(),
    "notifications.picker-back": () => void kindPicker?.back(),
    "notifications.reveal": (element) => void toggleReveal(/** @type {HTMLButtonElement} */ (element)),
    "notifications.clear-headers": () => clearHeaders(),
    "notifications.clear-token": () => clearToken(),
    "notifications.regenerate-signing": () => void regenerateSigning(),
    "notifications.add-path-rule": () => addPathMappingRow("nt-path-mappings"),
    "notifications.insert-name": (element) => insertName(/** @type {HTMLElement} */ (element)),
});

/** @returns {HTMLElement|null} */
function modal() {
    return document.getElementById(MODAL_ID);
}

/** @returns {HTMLElement|null} */
function form() {
    return document.getElementById("notification-target-form");
}

/**
 * @param {string} id
 * @returns {HTMLInputElement|HTMLTextAreaElement|null}
 */
function field(id) {
    const element = document.getElementById(id);
    return element instanceof HTMLInputElement || element instanceof HTMLTextAreaElement ? element : null;
}

/** @param {string} message @param {"" | "error" | "success" | "warning"} [tone] */
function setStatus(message, tone = "") {
    setInlineStatus(document.getElementById("nt-status"), message, {tone});
}

/**
 * The JSON a data attribute of the form holds, or `fallback`.
 * @param {string} name
 * @param {any} fallback
 * @returns {any}
 */
function formData(name, fallback) {
    try {
        return JSON.parse(form()?.getAttribute(name) || "") ?? fallback;
    } catch {
        return fallback;
    }
}

/**
 * Writes the title, the line under it and the mark beside it.
 * @param {string} title
 * @param {string} subtitle
 * @param {HTMLElement|null} tile the chosen type's tile, whose logo the mark copies
 */
function showHeader(title, subtitle, tile) {
    const heading = document.getElementById("notification-target-title");
    if (heading) {
        heading.textContent = title;
    }
    const line = document.getElementById("notification-target-subtitle");
    if (line) {
        line.textContent = subtitle;
        line.hidden = subtitle === "";
    }
    const mark = document.getElementById("notification-target-mark");
    const logo = tile?.querySelector(".kind-picker-logo") || null;
    if (mark && logo) {
        const copy = /** @type {HTMLElement} */ (logo.cloneNode(true));
        copy.classList.add("kind-picker-logo--head");
        mark.replaceChildren(copy);
    } else if (mark) {
        mark.innerHTML = dialog.markHtml;
    }
}

/** Shows the picker or the form, with the footer buttons each one has. @param {boolean} picking */
function showForm(picking) {
    const root = form();
    if (root) {
        root.hidden = picking;
    }
    ["nt-save", "nt-test"].forEach((id) => {
        const button = document.getElementById(id);
        if (button) {
            button.hidden = picking;
        }
    });
}

/** Shows only the rows whose kind list names the dialog's kind. */
function showKindRows() {
    form()?.querySelectorAll("[data-target-kind]").forEach((element) => {
        const kinds = String(/** @type {HTMLElement} */ (element).dataset.targetKind || "").split(" ");
        /** @type {HTMLElement} */ (element).hidden = !kinds.includes(dialog.kind);
    });
    const signingRow = document.getElementById("nt-signing-row");
    const signingNote = document.getElementById("nt-signing-note");
    if (signingRow && dialog.kind === "webhook") {
        signingRow.hidden = dialog.id < 1;
    }
    if (signingNote && dialog.kind === "webhook") {
        signingNote.hidden = dialog.id > 0;
    }
    document.querySelectorAll("#nt-events .notification-event").forEach((row) => showEventBlock(/** @type {HTMLElement} */ (row)));
}

/**
 * Shows an event's chevron while its block holds something the kind shows, a condition or the
 * message choices of a chat or push target, and the block while the chevron is open.
 * @param {HTMLElement} row
 */
function showEventBlock(row) {
    const block = /** @type {HTMLElement|null} */ (row.querySelector("[data-conditions]"));
    if (!block) {
        return;
    }
    const holdsSettings = Array.from(block.children).some((child) => !(/** @type {HTMLElement} */ (child)).hidden);
    const expand = row.querySelector("[data-event-expand]");
    if (expand instanceof HTMLElement) {
        expand.hidden = !holdsSettings;
    }
    block.hidden = !holdsSettings || !isExpanded(row);
}

/** @param {HTMLElement} row */
function isExpanded(row) {
    return row.querySelector("[data-event-expand]")?.getAttribute("aria-expanded") === "true";
}

/**
 * Opens or closes an event's settings.
 * @param {HTMLElement} row
 * @param {boolean} open
 */
function setExpanded(row, open) {
    row.querySelector("[data-event-expand]")?.setAttribute("aria-expanded", open ? "true" : "false");
    showEventBlock(row);
}

/**
 * Whether an event holds a required condition left empty, so it cannot work until the field
 * is filled. Checking it opens such an event's settings.
 * @param {HTMLElement} row
 */
export function needsField(row) {
    const conditions = readConditions(row);
    return Array.from(row.querySelectorAll("[data-condition-required]")).some((control) => {
        const value = conditions[String(/** @type {HTMLElement} */ (control).dataset.condition || "")];
        return value === "" || value === false || (Array.isArray(value) && value.length === 0);
    });
}

/** Shows the stored-value hints and puts every secret field back to hidden. */
function showStoredHints() {
    const urlHint = document.getElementById("nt-url-hint");
    if (urlHint) {
        urlHint.hidden = !dialog.stored.url;
    }
    const headersHint = document.getElementById("nt-headers-hint");
    const headersText = document.getElementById("nt-headers-hint-text");
    if (headersHint && headersText) {
        headersHint.hidden = !dialog.stored.headers;
        headersText.textContent = dialog.headersCleared
            ? "The stored headers are removed when you save."
            : "Headers are stored. Leave this blank to keep them.";
        const clear = headersHint.querySelector("button");
        if (clear) {
            clear.hidden = dialog.headersCleared;
        }
    }
    const tokenHint = document.getElementById("nt-token-hint");
    const tokenText = document.getElementById("nt-token-hint-text");
    if (tokenHint && tokenText) {
        tokenHint.hidden = !dialog.stored.token;
        tokenText.textContent = dialog.tokenCleared
            ? "The stored token is removed when you save."
            : "A token is stored. Leave this blank to keep it.";
        const clear = tokenHint.querySelector("button");
        if (clear) {
            clear.hidden = dialog.tokenCleared;
        }
    }
    form()?.querySelectorAll("[data-action='notifications.reveal']").forEach((button) => {
        setRevealed(/** @type {HTMLButtonElement} */ (button), false);
    });
}

/**
 * What an open condition list says when it has no choices. Only the libraries can be missing,
 * because the other lists name Tabularr's own tasks, starters, changes, and severities.
 * @type {Record<string, string>}
 */
export const EMPTY_CONDITION_MESSAGES = {
    libraries: `You have no libraries yet, so this matches every library. Add one on the ${optionNameHtml("Libraries")} page.`,
};

/**
 * Builds one condition's dropdown, or sets its value when it exists.
 * @param {HTMLElement} container
 * @param {unknown} value
 */
function fillCondition(container, value) {
    const choices = formData("data-condition-choices", {});
    const source = String(container.dataset.conditionSource || "");
    const multi = container.dataset.conditionControl === "multi";
    /** @type {Array<{value: string, label: string, system?: boolean}>} */
    let options = Array.isArray(choices[source]) ? choices[source] : [];
    if (source === "tasks" && container.dataset.conditionItemTasks === "1") {
        options = options.filter((option) => !option.system);
    }
    const selected = multi
        ? (Array.isArray(value) ? value.map(String) : [])
        : String(value ?? options[0]?.value ?? "");
    const existing = getCombobox(container.id);
    if (existing) {
        existing.setValue(selected, true);
        return;
    }
    createComboBox({
        container,
        options: options.map((option) => ({value: String(option.value), label: String(option.label)})),
        selectedValue: selected,
        placeholder: String(container.dataset.conditionPlaceholder || ""),
        multiSelect: multi,
        searchable: multi && options.length > 8,
        emptyMessageHtml: EMPTY_CONDITION_MESSAGES[source] ?? "",
        registryId: container.id,
    });
}

/**
 * Checks the target's events and fills each one's conditions and message choices, from the
 * stored values or the defaults.
 * @param {Record<string, Record<string, unknown>>} events
 * @param {Record<string, {template?: string, hiddenFacts?: string[]}>} messages
 */
function fillEvents(events, messages) {
    const defaults = formData("data-event-defaults", {});
    document.querySelectorAll("#nt-events .notification-event").forEach((element) => {
        const row = /** @type {HTMLElement} */ (element);
        const kind = String(row.dataset.event || "");
        const subscribed = Object.prototype.hasOwnProperty.call(events, kind);
        const conditions = {...(defaults[kind] || {}), ...(subscribed ? events[kind] : {})};
        const toggle = row.querySelector("[data-event-toggle]");
        if (toggle instanceof HTMLInputElement) {
            toggle.checked = subscribed;
        }
        row.querySelectorAll("[data-condition]").forEach((control) => {
            const name = String(/** @type {HTMLElement} */ (control).dataset.condition || "");
            if (control instanceof HTMLInputElement) {
                control.checked = conditions[name] === true;
            } else {
                fillCondition(/** @type {HTMLElement} */ (control), conditions[name]);
            }
        });
        const message = messages[kind] || {};
        const hidden = Array.isArray(message.hiddenFacts) ? message.hiddenFacts.map(String) : [];
        row.querySelectorAll("[data-message-fact]").forEach((box) => {
            if (box instanceof HTMLInputElement) {
                box.checked = !hidden.includes(String(box.dataset.messageFact || ""));
            }
        });
        const template = row.querySelector("[data-message-template]");
        if (template instanceof HTMLTextAreaElement) {
            template.value = typeof message.template === "string" && message.template !== "" ? message.template : DEFAULT_TEMPLATE;
        }
        markMessageFold(row, true);
        // Stored settings that differ from the defaults open, so they are never hidden.
        const fold = row.querySelector("[data-message]");
        const custom = subscribed && (JSON.stringify(readConditions(row)) !== JSON.stringify(readConditions(row, defaults[kind] || {}))
            || (fold instanceof HTMLDetailsElement && fold.open));
        setExpanded(row, custom || (subscribed && needsField(row)));
    });
}

/**
 * Marks an event's Message fold Changed while its choices differ from the defaults, and on
 * open opens it then, so stored choices are never hidden.
 * @param {HTMLElement} row
 * @param {boolean} [opening] whether the dialog is opening on stored choices
 */
function markMessageFold(row, opening = false) {
    const fold = row.querySelector("[data-message]");
    if (!(fold instanceof HTMLDetailsElement)) {
        return;
    }
    const template = row.querySelector("[data-message-template]");
    const changed = (template instanceof HTMLTextAreaElement && ![DEFAULT_TEMPLATE, ""].includes(template.value.trim()))
        || Array.from(row.querySelectorAll("[data-message-fact]")).some((box) => box instanceof HTMLInputElement && !box.checked);
    if (opening) {
        fold.open = changed;
    }
    const meta = /** @type {HTMLElement|null} */ (fold.querySelector("[data-message-meta]"));
    if (meta) {
        meta.hidden = !changed;
    }
}

/**
 * The message choices of the checked events, for a chat or push target, in the shape the
 * save takes. Every other kind sends none.
 * @returns {Record<string, {template: string, hiddenFacts: string[]}>}
 */
export function readMessages() {
    /** @type {Record<string, {template: string, hiddenFacts: string[]}>} */
    const messages = {};
    if (!CHAT_KINDS.includes(dialog.kind)) {
        return messages;
    }
    document.querySelectorAll("#nt-events .notification-event").forEach((element) => {
        const row = /** @type {HTMLElement} */ (element);
        const toggle = row.querySelector("[data-event-toggle]");
        const template = row.querySelector("[data-message-template]");
        if (!(toggle instanceof HTMLInputElement) || !toggle.checked || !(template instanceof HTMLTextAreaElement)) {
            return;
        }
        /** @type {string[]} */
        const hiddenFacts = [];
        row.querySelectorAll("[data-message-fact]").forEach((box) => {
            if (box instanceof HTMLInputElement && !box.checked) {
                hiddenFacts.push(String(box.dataset.messageFact || ""));
            }
        });
        messages[String(row.dataset.event || "")] = {template: template.value.trim(), hiddenFacts};
    });
    return messages;
}

/**
 * Writes a button's `{name}` into its event's template at the cursor, replacing a selection.
 * @param {HTMLElement} button
 */
function insertName(button) {
    const template = button.closest(".notification-event")?.querySelector("[data-message-template]");
    if (!(template instanceof HTMLTextAreaElement)) {
        return;
    }
    const text = "{" + String(button.dataset.name || "") + "}";
    const start = template.selectionStart ?? template.value.length;
    const end = template.selectionEnd ?? start;
    template.setRangeText(text, start, end, "end");
    template.focus();
    template.dispatchEvent(new Event("input", {bubbles: true}));
}

/**
 * Marks the Message fold of the event an edit landed in.
 * @param {Event} event
 */
function markEditedFold(event) {
    const target = event.target;
    const row = target instanceof Element && target.closest("[data-message]") ? target.closest(".notification-event") : null;
    if (row instanceof HTMLElement) {
        markMessageFold(row);
    }
}

/**
 * The checked events with their conditions, in the shape the save takes.
 * @returns {Record<string, Record<string, unknown>>}
 */
export function readEvents() {
    /** @type {Record<string, Record<string, unknown>>} */
    const events = {};
    document.querySelectorAll("#nt-events .notification-event").forEach((element) => {
        const row = /** @type {HTMLElement} */ (element);
        const toggle = row.querySelector("[data-event-toggle]");
        if (!(toggle instanceof HTMLInputElement) || !toggle.checked) {
            return;
        }
        events[String(row.dataset.event || "")] = readConditions(row);
    });
    return events;
}

/**
 * An event's conditions as its controls hold them, or, given `values`, as those values would
 * read in the same controls, for comparing stored conditions with the defaults.
 * @param {HTMLElement} row
 * @param {Record<string, unknown>} [values]
 * @returns {Record<string, unknown>}
 */
function readConditions(row, values) {
    /** @type {Record<string, unknown>} */
    const conditions = {};
    row.querySelectorAll("[data-condition]").forEach((control) => {
        const name = String(/** @type {HTMLElement} */ (control).dataset.condition || "");
        if (control instanceof HTMLInputElement) {
            conditions[name] = values ? values[name] === true : control.checked;
            return;
        }
        const value = values ? values[name] : getCombobox(/** @type {HTMLElement} */ (control).id)?.getValue();
        if (/** @type {HTMLElement} */ (control).dataset.conditionControl === "multi") {
            const list = Array.isArray(value) ? value.map(String).filter((item) => item !== "") : [];
            conditions[name] = name === "libraries" ? list.map(Number) : list;
        } else {
            conditions[name] = String(value || "");
        }
    });
    return conditions;
}

/**
 * A secret field's value, or "" while it still holds the stored value Show put there.
 * @param {string} id
 * @param {string} name
 */
function editedSecret(id, name) {
    const value = field(id)?.value.trim() || "";
    return value === dialog.revealed[name] ? "" : value;
}

/**
 * Builds the script picker from the folder's files, or sets its value when it exists. A
 * stored file the folder no longer holds stays listed, so the dialog shows what is saved.
 * @param {string} value
 */
function fillScript(value) {
    const container = document.getElementById(SCRIPT_PICKER_ID);
    if (!container) {
        return;
    }
    let names = [];
    try {
        const parsed = JSON.parse(container.dataset.scriptNames || "[]");
        names = Array.isArray(parsed) ? parsed.map(String) : [];
    } catch {
        names = [];
    }
    if (value !== "" && !names.includes(value)) {
        names = [value, ...names];
    }
    const existing = getCombobox(SCRIPT_PICKER_ID);
    if (existing) {
        existing.setOptions(names.map((name) => ({value: name, label: name})), value);
        return;
    }
    createComboBox({
        container,
        options: names.map((name) => ({value: name, label: name})),
        selectedValue: value,
        placeholder: names.length === 0 ? "No Scripts in the Folder" : "Choose a Script",
        searchable: names.length > 8,
        emptyMessageHtml: EMPTY_SCRIPT_LIST_MESSAGE,
        registryId: SCRIPT_PICKER_ID,
    });
}

/** The file the script picker holds, or "". */
function chosenScript() {
    return String(getCombobox(SCRIPT_PICKER_ID)?.getValue() || "");
}

/** The tag an Apprise target sends, or "" for every other kind. */
function appriseTag() {
    return dialog.kind === "apprise" ? field("nt-tag")?.value.trim() || "" : "";
}

/** The name a Discord target posts under, or "" for every other kind. */
function discordPostAs() {
    return dialog.kind === "discord" ? field("nt-post-as")?.value.trim() || "" : "";
}

/** Everything a save would store, as one string to compare. */
function snapshot() {
    return JSON.stringify([
        field("nt-name")?.value.trim() || "",
        dialog.kind === "script" ? chosenScript() : "",
        dialog.kind === "script" ? field("nt-time-limit")?.value.trim() || "" : "",
        appriseTag(),
        discordPostAs(),
        editedSecret("nt-url", "url"),
        editedSecret("nt-headers", "headers"),
        dialog.headersCleared,
        editedSecret("nt-token", "token"),
        dialog.tokenCleared,
        readEvents(),
        readMessages(),
        readPathMappingRows(form() || document.body),
    ]);
}

/** The dialog's content, which holds the Save gate. */
function commitScope() {
    const root = modal();
    const content = root?.querySelector(".modal-content");
    return content instanceof HTMLElement ? content : root;
}

/** Reads the Save gate again after the baseline moved. */
function refreshSave() {
    const scope = commitScope();
    if (scope) {
        refreshCommit(scope);
    }
}

/**
 * Opens the dialog for a new target on the kind picker, or on the fields of a stored one.
 * @param {NotificationTargetFields} [target]
 */
export function openTargetDialog(target) {
    const root = modal();
    if (!root) {
        return;
    }
    dialog.generation += 1;
    dialog.id = target ? target.id : 0;
    dialog.kind = target ? target.kind : "";
    dialog.stored = target ? {url: false, headers: false, token: false, ...target.stored} : {url: false, headers: false, token: false};
    dialog.headersCleared = false;
    dialog.tokenCleared = false;
    dialog.revealed = {};
    dialog.saving = false;
    dialog.testEventId = "";
    setStatus("");

    const name = field("nt-name");
    if (name) {
        name.value = target ? target.name : "";
    }
    SECRET_FIELDS.forEach((id) => {
        const input = field(id);
        if (input) {
            input.value = "";
        }
    });
    const signing = field("nt-signing");
    if (signing) {
        signing.value = "••••••••••••••••";
    }
    const timeLimit = field("nt-time-limit");
    if (timeLimit) {
        timeLimit.value = String(target?.timeLimit || DEFAULT_TIME_LIMIT);
    }
    const tag = field("nt-tag");
    if (tag) {
        tag.value = target?.tag || "";
    }
    const postAs = field("nt-post-as");
    if (postAs) {
        postAs.value = target?.postAs || "";
    }
    fillScript(target?.script || "");
    document.getElementById("nt-path-mappings")?.replaceChildren();
    (target ? target.pathMappings : []).forEach((rule) => addPathMappingRow("nt-path-mappings", rule.remote, rule.local, false));
    fillEvents(target ? target.events : {}, target?.messages || {});
    showStoredHints();
    openModal(root);
    dialog.baseline = snapshot();
    refreshSave();

    if (!target && kindPicker) {
        showForm(true);
        showHeader("Add Target", "", null);
        kindPicker.open();
        return;
    }
    kindPicker?.close();
    beginForm();
}

/** Shows the fields of the dialog's kind, with the header naming it. */
function beginForm() {
    const choice = kindPicker?.choiceFor(dialog.kind) || null;
    if (dialog.id > 0) {
        showHeader("Edit Target", choice ? choice.label : "", choice ? choice.tile : null);
    } else {
        showHeader(choice ? "Add " + choice.label + " Target" : "Add Target", "", choice ? choice.tile : null);
    }
    const back = document.getElementById("nt-back");
    if (back) {
        back.hidden = dialog.id > 0 || kindPicker === null;
    }
    showKindRows();
    showForm(false);
    field("nt-name")?.focus();
}

/** @param {import("app/kind-picker").KindPickerChoice} choice */
function chooseKind(choice) {
    dialog.kind = choice.service;
    const name = field("nt-name");
    if (name && name.value.trim() === "") {
        name.value = choice.label;
    }
    dialog.baseline = snapshot();
    beginForm();
}

/** @param {import("app/kind-picker").KindPickerPage} page */
function followPicker(page) {
    if (page.page === "done") {
        return;
    }
    showForm(true);
    showHeader(page.page === "services" ? page.title : "Add Target", "", null);
    const back = document.getElementById("nt-back");
    if (back) {
        back.hidden = page.page === "kinds";
    }
}

function closeDialog() {
    dialog.generation += 1;
    dialog.testEventId = "";
    const root = modal();
    if (root) {
        closeModal(root);
    }
}

/** Closes the dialog, first asking when it holds changes no save has stored. */
async function requestClose() {
    if (snapshot() === dialog.baseline) {
        closeDialog();
        return;
    }
    const discard = await confirmDialog({
        title: "Discard Changes",
        message: "This closes the dialog without saving the target's changes.",
        variant: "warning",
        okLabel: "Discard",
    });
    if (discard) {
        closeDialog();
    }
}

/**
 * The body a save posts.
 * @returns {Record<string, unknown>}
 */
export function savePayload() {
    return {
        kind: dialog.kind,
        name: field("nt-name")?.value.trim() || "",
        url: field("nt-url")?.value.trim() || "",
        headers: field("nt-headers")?.value || "",
        headers_cleared: dialog.headersCleared,
        script: dialog.kind === "script" ? chosenScript() : "",
        time_limit: dialog.kind === "script" ? field("nt-time-limit")?.value.trim() || "" : "",
        tag: appriseTag(),
        post_as: discordPostAs(),
        token: field("nt-token")?.value.trim() || "",
        token_cleared: dialog.tokenCleared,
        events: readEvents(),
        messages: readMessages(),
        path_mappings: readPathMappingRows(form() || document.body),
    };
}

/**
 * Saves the target and turns the dialog into the stored target's, which Send Test stays on.
 * @returns {Promise<boolean>} whether the save was stored
 */
async function saveTarget() {
    if (dialog.saving) {
        return false;
    }
    dialog.saving = true;
    setStatus("Saving…");
    const body = savePayload();
    const url = dialog.id > 0 ? `${BASE}/${encodeURIComponent(String(dialog.id))}` : BASE;
    const response = await requestJson(url, {json: body});
    dialog.saving = false;
    if (!response.ok) {
        setStatus(response.message || "The target could not be saved.", "error");
        return false;
    }
    const wasNew = dialog.id < 1;
    dialog.id = Number(response.data?.data?.id || dialog.id);
    dialog.stored = {
        url: dialog.stored.url || String(body.url) !== "",
        headers: dialog.headersCleared ? String(body.headers).trim() !== "" : dialog.stored.headers || String(body.headers).trim() !== "",
        token: dialog.tokenCleared ? String(body.token) !== "" : dialog.stored.token || String(body.token) !== "",
    };
    dialog.headersCleared = false;
    dialog.tokenCleared = false;
    dialog.revealed = {};
    SECRET_FIELDS.forEach((id) => {
        const input = field(id);
        if (input) {
            input.value = "";
        }
    });
    showStoredHints();
    if (wasNew) {
        beginForm();
    }
    dialog.baseline = snapshot();
    refreshSave();
    setStatus("Saved.", "success");
    onSaved();
    return true;
}

/** Saves the target and closes the dialog, which stays open on a refusal. */
async function saveAndClose() {
    if (await saveTarget()) {
        closeDialog();
    }
}

/**
 * Saves, then sends a test to the stored target and waits for the hub to report it. An answer
 * that arrives after the dialog closed or opened on another target is dropped.
 */
export async function testTarget() {
    if (snapshot() !== dialog.baseline || dialog.id < 1) {
        if (!(await saveTarget())) {
            return;
        }
    }
    setStatus("Sending a test…");
    const generation = dialog.generation;
    const response = await requestJson(`${BASE}/${encodeURIComponent(String(dialog.id))}/test`, {json: {}});
    if (generation !== dialog.generation) {
        return;
    }
    if (!response.ok) {
        setStatus(response.message || "The test could not be sent.", "error");
        return;
    }
    dialog.testEventId = String(response.data?.data?.eventId || "");
    if (!isMercureLive()) {
        setStatus("Test sent. Live updates are off, so Deliveries shows the result.");
    }
}

/**
 * Shows a delivery's result when it answers the test the dialog sent.
 * @param {{event_id?: string, state?: string, status?: number|null, error?: string|null, duration_ms?: number|null}} delivery
 */
export function showTestResult(delivery) {
    if (dialog.testEventId === "" || delivery.event_id !== dialog.testEventId) {
        return;
    }
    const status = delivery.status ? ` with HTTP ${delivery.status}` : "";
    if (delivery.state === "delivered") {
        dialog.testEventId = "";
        setStatus(`Delivered${status} in ${Number(delivery.duration_ms || 0)} ms.`, "success");
    } else if (delivery.state === "failed") {
        dialog.testEventId = "";
        setStatus(String(delivery.error || "The test was not delivered."), "error");
    } else {
        setStatus(`${String(delivery.error || "The test failed")} It is tried again shortly.`, "warning");
    }
}

/**
 * @param {HTMLButtonElement} button
 * @param {boolean} revealed
 */
function setRevealed(button, revealed) {
    const input = field(String(button.dataset.revealInput || ""));
    if (input instanceof HTMLInputElement) {
        input.type = revealed ? "text" : "password";
    }
    button.setAttribute("aria-pressed", revealed ? "true" : "false");
    const icon = button.querySelector("i");
    if (icon) {
        icon.className = iconClasses(revealed ? "hide-hidden" : "reveal-hidden");
    }
}

/**
 * Shows what a field holds, asking the server for the stored value when the field is blank.
 * @param {HTMLButtonElement} button
 */
async function toggleReveal(button) {
    const input = field(String(button.dataset.revealInput || ""));
    if (!input) {
        return;
    }
    if (button.getAttribute("aria-pressed") === "true") {
        setRevealed(button, false);
        return;
    }
    const name = String(button.dataset.revealField || "");
    const fromServer = dialog.id > 0 && (name === "signingSecret" ? input.value.startsWith("•") : input.value === "");
    if (fromServer) {
        const generation = dialog.generation;
        button.disabled = true;
        const response = await requestJson(`${BASE}/${encodeURIComponent(String(dialog.id))}/reveal`, {json: {field: name}});
        button.disabled = false;
        if (generation !== dialog.generation) {
            return;
        }
        if (!response.ok) {
            setStatus(response.message || "The stored value could not be read.", "error");
            return;
        }
        input.value = String(response.data?.data?.value || "");
        dialog.revealed[name] = input.value.trim();
    }
    setRevealed(button, true);
}

/** Marks the stored headers for removal on the next save. */
function clearHeaders() {
    dialog.headersCleared = true;
    const input = field("nt-headers");
    if (input) {
        input.value = "";
    }
    showStoredHints();
}

/** Marks the stored token for removal on the next save. */
function clearToken() {
    dialog.tokenCleared = true;
    const input = field("nt-token");
    if (input) {
        input.value = "";
    }
    showStoredHints();
}

/** Replaces the signing secret after asking, and shows the new one. */
async function regenerateSigning() {
    if (dialog.id < 1) {
        return;
    }
    const confirmed = await confirmDialog({
        title: "Regenerate Signing Secret",
        message: "Receivers that check signatures refuse every request until they are given the new secret.",
        variant: "warning",
        okLabel: "Regenerate",
    });
    if (!confirmed) {
        return;
    }
    const response = await requestJson(`${BASE}/${encodeURIComponent(String(dialog.id))}/signing-secret`, {json: {}});
    if (!response.ok) {
        setStatus(response.message || "The signing secret could not be replaced.", "error");
        return;
    }
    const input = field("nt-signing");
    const button = /** @type {HTMLButtonElement|null} */ (document.querySelector("[data-reveal-field='signingSecret']"));
    if (input && button) {
        input.value = String(response.data?.data?.value || "");
        setRevealed(button, true);
    }
    setStatus("The signing secret was replaced.", "success");
}

/**
 * Wires the dialog once.
 * @param {{onSaved?: () => void}} [options] `onSaved` runs after every save
 */
export function initTargetDialog(options = {}) {
    const root = modal();
    if (!root) {
        return;
    }
    onSaved = options.onSaved || (() => {});
    dialog.markHtml = document.getElementById("notification-target-mark")?.innerHTML || "";
    const pickerRoot = document.getElementById("notification-kind-picker");
    kindPicker = pickerRoot ? createKindPicker(pickerRoot, {onChoose: chooseKind, onPage: followPicker}) : null;
    wireModalBackdropClose(root, () => void requestClose());
    // A stored target's Save waits for a change. A new target's Save reports a missing field.
    const scope = commitScope();
    if (scope) {
        gateCommit(scope, () => {
            const save = document.getElementById("nt-save");
            return save instanceof HTMLButtonElement ? [save] : [];
        }, () => dialog.id < 1 || snapshot() !== dialog.baseline);
    }
    document.getElementById("nt-events")?.addEventListener("input", markEditedFold);
    document.getElementById("nt-events")?.addEventListener("change", markEditedFold);
    document.getElementById("nt-events")?.addEventListener("change", (event) => {

        const toggle = event.target;
        if (!(toggle instanceof HTMLInputElement) || !toggle.hasAttribute("data-event-toggle")) {
            return;
        }
        const row = toggle.closest(".notification-event");
        if (row instanceof HTMLElement && toggle.checked && needsField(row)) {
            setExpanded(row, true);
        }
    });
    document.getElementById("nt-events")?.addEventListener("click", (event) => {
        const expand = event.target instanceof Element ? event.target.closest("[data-event-expand]") : null;
        const row = expand?.closest(".notification-event");
        if (row instanceof HTMLElement) {
            setExpanded(row, !isExpanded(row));
        }
    });
}
