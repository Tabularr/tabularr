/**
 * The Export Settings and Import Settings dialogs on the Backups settings page.
 *
 * The import form is plain HTMX, which posts the textarea and swaps a status banner. This
 * module refreshes the export preview and its left-out list as the parts change, reads a
 * picked file, and describes what a loaded file holds before it is applied.
 *
 * The download goes to the endpoint with `download=1`, so the preview and the saved file are
 * the same bytes the server produced.
 */

import {requestJson} from "app/json-request";
import {extractErrorMessage} from "app/core";
import {countText} from "app/count-formatter";
import {joinedList} from "app/list-words";
import {closeModal, openModal, setModalMessageEl, wireModalBackdropClose} from "app/settings-editor-core";
import {copyText} from "app/clipboard";
import {isOwnHtmxRequest} from "app/htmx-origin";
import {postForm} from "app/csrf";
import {setCalloutText} from "app/callout";

/** The endpoint that previews, downloads and encrypts a settings file. */
const EXPORT_ENDPOINT = "/ui/settings/export";

/** The endpoint that opens an encrypted file and answers how much of each part it carries. */
const CONTENTS_ENDPOINT = "/ui/settings/import/contents";

/** The fewest characters a file password may have, as SettingsBundleCipher::PASSWORD_MIN_LENGTH. */
const PASSWORD_MIN_LENGTH = 12;

/** Nouns for the import inventory, keyed by the file's own group keys. */
const GROUP_NOUNS = {
    settings: ["setting", "settings"],
    task_presets: ["task preset", "task presets"],
    schedules: ["schedule", "schedules"],
    triggers: ["trigger", "triggers"],
    notifications: ["notification target", "notification targets"],
    ui_presets: ["saved preset", "saved presets"],
};

let listenersBound = false;

/**
 * The text of the encrypted file the password opened and what it carries, or null while no
 * encrypted file is open. Editing the file or the password closes it again.
 * @type {{json: string, groups: Record<string, string>}|null}
 */
let openedSealed = null;

/** Monotonic token for Open File, so only the newest answer opens the picker. */
let openSeq = 0;

/**
 * Monotonic token for the export preview: each refresh claims the next number, and a
 * response only touches the dialog if it is still the newest claim. Checking three boxes
 * quickly fires three fetches, and without this the slowest response, rather than the latest
 * scope, is the one left on screen.
 */
let previewSeq = 0;

/** @returns {HTMLElement|null} */
function exportModal() {
    return document.getElementById("settings-bundle-export-modal");
}

/**
 * The `app_settings` keys a file older than format 11 carries its favorites and recent paths
 * under, as App\Backup\SettingsBundle\SettingsBundleService::PATH_KEYS.
 */
const PATH_KEYS = ["path_nav_favorites", "path_nav_recent_paths"];

/** The first format with a `paths` group, SettingsBundleService::PATHS_VERSION. */
const PATHS_VERSION = 11;

/** @returns {HTMLElement|null} */
function importModal() {
    return document.getElementById("settings-bundle-import-modal");
}

/** @param {HTMLElement|null} modal @param {string} message @param {string} [state=""] */
function setMessage(modal, message, state) {
    setModalMessageEl(modal?.querySelector("[data-bundle-message]") || null, message, state || "");
}

/**
 * The groups currently checked in the export dialog.
 * @returns {string[]}
 */
export function selectedGroups() {
    const modal = exportModal();
    if (!modal) {
        return [];
    }
    return Array.from(modal.querySelectorAll("input[name='groups[]']:checked"))
        .map((input) => /** @type {HTMLInputElement} */ (input).value);
}

/**
 * The sealed groups checked in the export dialog. Any one makes the file an encrypted one.
 * @returns {string[]}
 */
export function selectedSealedGroups() {
    const modal = exportModal();
    if (!modal) {
        return [];
    }
    return Array.from(modal.querySelectorAll("input[name='sealed[]']:checked"))
        .map((input) => /** @type {HTMLInputElement} */ (input).value);
}

/**
 * Why the two password fields cannot seal a file, or "" when they can.
 *
 * The length counts characters as the server does, so an emoji is one character and not the
 * two UTF-16 units `length` counts.
 *
 * @param {string} password
 * @param {string} confirm
 * @returns {string}
 */
export function passwordProblem(password, confirm) {
    if (Array.from(password).length < PASSWORD_MIN_LENGTH) {
        return "The password needs at least " + PASSWORD_MIN_LENGTH + " characters.";
    }
    if (password !== confirm) {
        return "The two passwords differ.";
    }
    return "";
}

/**
 * Shows under Left Out of This File only the groups no checked encrypted part carries, so the
 * list describes the file the checked boxes make. A group without `data-carried-by` always shows.
 *
 * @param {HTMLElement|null} modal
 * @param {string[]} sealed the checked encrypted parts
 */
export function applyLeftOut(modal, sealed) {
    modal?.querySelectorAll(".bundle-left-out__group").forEach((element) => {
        const group = /** @type {HTMLElement} */ (element);
        const carriedBy = group.dataset.carriedBy || "";
        group.hidden = carriedBy !== "" && sealed.includes(carriedBy);
    });
}

/**
 * Shows the warning and the password fields, hides the preview and Copy, and narrows the
 * left-out list while an encrypted part is checked. An encrypted file is never previewed,
 * because its plaintext holds every credential.
 */
function applySealedMode() {
    const modal = exportModal();
    if (!modal) {
        return;
    }
    const sealedGroups = selectedSealedGroups();
    const sealed = sealedGroups.length > 0;
    modal.querySelectorAll("[data-bundle-password], [data-bundle-sealed-only]").forEach((field) => {
        /** @type {HTMLElement} */ (field).hidden = !sealed;
    });
    const preview = /** @type {HTMLElement|null} */ (modal.querySelector("[data-bundle-preview]"));
    if (preview) {
        preview.hidden = sealed;
    }
    const copy = /** @type {HTMLButtonElement|null} */ (document.getElementById("settings-bundle-export-copy"));
    if (copy) {
        copy.hidden = sealed;
    }
    const label = modal.querySelector("[data-bundle-download-label]");
    if (label) {
        label.textContent = sealed ? "Download Encrypted File" : "Download File";
    }
    applyLeftOut(modal, sealedGroups);
    setMessage(modal, sealed ? "The download is encrypted with the password above." : "", "pending");
    if (!sealed) {
        void refreshExportPreview();
    }
}

/**
 * Posts the scope and password and saves the encrypted file the server answers with.
 * @returns {Promise<void>}
 */
export async function downloadSealed() {
    const modal = exportModal();
    const password = /** @type {HTMLInputElement|null} */ (document.getElementById("settings-bundle-export-password"));
    const confirm = /** @type {HTMLInputElement|null} */ (document.getElementById("settings-bundle-export-password-confirm"));
    const problem = passwordProblem(password?.value || "", confirm?.value || "");
    if (problem !== "") {
        setMessage(modal, problem, "error");
        return;
    }
    const fields = new FormData();
    selectedGroups().forEach((group) => fields.append("groups[]", group));
    selectedSealedGroups().forEach((group) => fields.append("sealed[]", group));
    fields.append("password", password?.value || "");
    fields.append("password_confirm", confirm?.value || "");
    const current = /** @type {HTMLInputElement|null} */ (document.getElementById("settings-bundle-export-current-password"));
    if (current) {
        fields.append("current_password", current.value);
    }

    setMessage(modal, "Encrypting…", "pending");
    const response = await postForm(EXPORT_ENDPOINT, fields, {Accept: "application/json"});
    if (!response.ok) {
        setMessage(modal, extractError(await response.text()), "error");
        return;
    }
    const disposition = response.headers.get("Content-Disposition") || "";
    const name = /filename="([^"]+)"/.exec(disposition)?.[1] || "tabularr-settings-encrypted.json";
    const url = URL.createObjectURL(await response.blob());
    const link = document.createElement("a");
    link.href = url;
    link.download = name;
    // Firefox only honors a programmatic click on a link that is in the document.
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 0);
    setMessage(modal, "Downloaded " + name + ". Keep it private and delete it after the move.", "success");
}

/**
 * The query string for the current scope. The groups travel comma-joined, which reads better
 * in a URL
 * than a repeated `groups[]`, and the endpoint accepts both.
 * @returns {string}
 */
export function exportQuery() {
    const groups = selectedGroups();
    return groups.length > 0 ? "?groups=" + encodeURIComponent(groups.join(",")) : "";
}

/**
 * Fetches the file for the current scope and shows it, so the reader sees what the download
 * hands over.
 * @returns {Promise<void>}
 */
export async function refreshExportPreview() {
    const output = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("settings-bundle-export-json"));
    if (!output) {
        return;
    }
    // Claimed before the empty-scope return too: unchecking the last box must also
    // invalidate any response still in flight, or it would refill the cleared preview.
    const seq = ++previewSeq;
    if (selectedGroups().length === 0) {
        output.value = "";
        setMessage(exportModal(), "Choose at least one part to export.", "error");
        return;
    }

    setMessage(exportModal(), "Building the file…");
    const response = await requestJson(EXPORT_ENDPOINT + exportQuery(), {headers: {Accept: "application/json"}});
    if (seq !== previewSeq) {
        return; // A newer scope superseded this response while it was in flight.
    }
    if (!response.ok) {
        output.value = "";
        setMessage(exportModal(), response.message, "error");
        return;
    }
    // Re-indent: the endpoint answers compact JSON, and the dialog exists to be read.
    output.value = JSON.stringify(response.data, null, 2);
    setMessage(exportModal(), "");
}

/**
 * Pull a readable message out of an error body that may or may not be JSON.
 * @param {string} text
 * @param {string} [fallback="The export failed."]
 * @returns {string}
 */
export function extractError(text, fallback = "The export failed.") {
    try {
        const payload = JSON.parse(text);
        return extractErrorMessage(payload, fallback);
    } catch {
        // It is not JSON, so it falls through to the generic message rather than showing raw
        // HTML.
    }
    return fallback;
}

/**
 * Which groups a file carries, and a count of each. It feeds the inventory line and the
 * scope picker, and mirrors `SettingsBundleService::payloadCarries()`, so the picker offers
 * exactly the groups the server applies.
 *
 * An encrypted file cannot be read before its password is known, so it reports `sealed` and
 * no groups. Open File asks the server for its counts, which describeCounts() words alike.
 *
 * @param {string} json
 * @returns {{ok: boolean, error: string, sealed: boolean, groups: Record<string, string>}} `groups`
 *          maps each present group key to its own description ("6 saved presets", "title tags").
 */
export function inspectBundle(json) {
    if (json.trim() === "") {
        return {ok: false, error: "", sealed: false, groups: {}};
    }
    let payload;
    try {
        payload = JSON.parse(json);
    } catch {
        return {ok: false, error: "This is not valid JSON yet.", sealed: false, groups: {}};
    }
    if (!payload || typeof payload !== "object") {
        return {ok: false, error: "This is not a settings file.", sealed: false, groups: {}};
    }
    // The server reads a file saved from the API inside its `data` envelope, so the dialog does too.
    if ((payload.version === undefined || payload.version === null) && payload.data && typeof payload.data === "object") {
        payload = payload.data;
    }
    if (payload.encryption && typeof payload.encryption === "object" && "ciphertext" in payload) {
        return {ok: true, error: "", sealed: true, groups: {}};
    }
    return {ok: true, error: "", sealed: false, groups: describeCounts(countBundle(payload))};
}

/**
 * How much of each group a plain file carries, in the shape
 * `SettingsBundleService::sealedContents()` answers for an encrypted one. A group the file
 * does not carry is absent.
 *
 * @param {any} payload
 * @returns {Record<string, any>}
 */
export function countBundle(payload) {
    // A version 1 file spells its task presets `presets` or `schedules`, and a file older than
    // format 11 keeps its favorites and recent paths in `settings`. The server resolves both,
    // and the counts here agree with it.
    const version = Number(payload.version || 1);
    /** @type {Record<string, any>} */
    const counts = {};
    const paths = pathLists(payload, version);
    if (paths.some((list) => list.length > 0)) {
        counts.paths = paths.reduce((sum, list) => sum + list.length, 0);
    }

    Object.keys(GROUP_NOUNS).forEach((key) => {
        let rows = payload[key];
        if (key === "settings" && Array.isArray(rows) && version < PATHS_VERSION) {
            rows = rows.filter((row) => !PATH_KEYS.includes(row?.key));
        }
        if (key === "task_presets" && !Array.isArray(rows) && version < 2) {
            rows = payload.presets || payload.schedules;
        }
        if (key === "schedules" && version < 2) {
            // In a v1 file this key holds task presets, not schedules.
            return;
        }
        if (Array.isArray(rows) && rows.length > 0) {
            counts[key] = rows.length;
        }
    });

    if (payload.tags && typeof payload.tags === "object") {
        counts.tags = true;
    }
    if (payload.config && typeof payload.config === "object" && Object.keys(payload.config).length > 0) {
        counts.config = {
            libraries: Array.isArray(payload.config.libraries) ? payload.config.libraries.length : 0,
            connections: Array.isArray(payload.config.connections) ? payload.config.connections.length : 0,
        };
    }
    return counts;
}

/**
 * Words each group's count, such as "4 task presets", for the inventory line and the count
 * beside each part in the picker.
 *
 * @param {Record<string, any>} counts what countBundle() or the server's sealedContents() gives
 * @returns {Record<string, string>}
 */
export function describeCounts(counts) {
    /** @type {Record<string, string>} */
    const groups = {};
    if (typeof counts.paths === "number") {
        groups.paths = countText(counts.paths, "folder", "folders");
    }
    Object.keys(GROUP_NOUNS).forEach((key) => {
        if (typeof counts[key] === "number") {
            const [singular, plural] = GROUP_NOUNS[key];
            groups[key] = countText(counts[key], singular, plural);
        }
    });
    if (counts.tags) {
        groups.tags = "title tags";
    }
    // The config group is an object of sections. Its line names what it holds, and "Tabularr
    // preferences" when it holds only those.
    if (counts.config && typeof counts.config === "object") {
        groups.config = joinParts([
            countPart(counts.config.libraries, "library", "libraries"),
            countPart(counts.config.connections, "connection", "connections"),
        ], "Tabularr preferences");
    }
    if (counts.secrets && typeof counts.secrets === "object") {
        groups.secrets = joinParts([
            countPart(counts.secrets.connections, "connection key", "connection keys"),
            countPart(counts.secrets.notifications, "notification target", "notification targets"),
            Number(counts.secrets.account) > 0 ? "the sign-in account" : "",
            countPart(counts.secrets.api_tokens, "API token", "API tokens"),
            countPart(counts.secrets.triggers, "trigger token", "trigger tokens"),
        ], "secrets");
    }
    if (typeof counts.machine === "number") {
        groups.machine = countText(counts.machine, "machine setting", "machine settings");
    }
    return groups;
}

/** @param {any} count @param {string} singular @param {string} plural @returns {string} */
function countPart(count, singular, plural) {
    const value = Number(count) || 0;
    return value > 0 ? countText(value, singular, plural) : "";
}

/** @param {string[]} parts @param {string} none @returns {string} */
function joinParts(parts, none) {
    const present = parts.filter((part) => part !== "");
    return present.length > 0 ? present.join(", ") : none;
}

/**
 * The favorites and recent paths a file carries, as two lists. A file older than format 11
 * holds them as JSON in two `settings` rows.
 *
 * @param {any} payload
 * @param {number} version
 * @returns {any[][]}
 */
function pathLists(payload, version) {
    if (version >= PATHS_VERSION) {
        const section = payload.paths && typeof payload.paths === "object" ? payload.paths : {};
        return [section.favorites, section.recent].map((list) => (Array.isArray(list) ? list : []));
    }
    const rows = Array.isArray(payload.settings) ? payload.settings : [];
    return PATH_KEYS.map((key) => {
        const row = rows.find((candidate) => candidate?.key === key);
        try {
            const list = row ? JSON.parse(String(row.value)) : [];
            return Array.isArray(list) ? list : [];
        } catch {
            return [];
        }
    });
}

/**
 * A one-line account of what a loaded file carries, shown before it is applied.
 *
 * @param {string} json
 * @returns {string}
 */
export function describeBundle(json) {
    const inspected = inspectBundle(json);
    if (!inspected.ok) {
        return inspected.error;
    }
    if (inspected.sealed) {
        return "This file is encrypted. Enter its password and choose Open File to see what it carries.";
    }
    return describeGroups(inspected.groups);
}

/**
 * The inventory line for a set of described groups.
 * @param {Record<string, string>} groups
 * @returns {string}
 */
function describeGroups(groups) {
    const parts = Object.values(groups);
    return parts.length === 0 ? "This file carries nothing to import." : "Contains " + parts.join(", ") + ".";
}

/**
 * What to enter after importing a shareable file, from the parts it carries that are checked,
 * or "" when none of them needs anything.
 *
 * @param {string[]} checked the checked groups the file carries
 * @returns {string}
 */
export function afterImportNote(checked) {
    const steps = [];
    if (checked.includes("config")) {
        steps.push("enter the API key of each new connection and switch it on");
    }
    if (checked.includes("notifications")) {
        steps.push("enter the address of each new notification target and switch it on");
    }
    if (checked.includes("triggers")) {
        steps.push("choose a token for each new trigger and switch it on");
    }
    if (steps.length === 0) {
        return "";
    }
    return "This file carries no secrets. After importing, " + joinedList(steps) + ".";
}

/**
 * What the checked encrypted parts replace on this installation, or "" when none is checked.
 * An unchecked part leaves this installation's own values as they are.
 *
 * @param {string[]} checked the checked groups the file carries
 * @returns {string}
 */
export function sealedImportNote(checked) {
    const sentences = [];
    if (checked.includes("secrets")) {
        sentences.push("Secrets replaces this installation's sign-in account, so you sign in with the old installation's account and password. "
            + "Every signed-in browser signs in again. "
            + "It also replaces the API key of each connection, the secrets of each notification target, and the token of each trigger both installations have, and switches each on or off as it was there.");
    }
    if (checked.includes("machine")) {
        sentences.push("This Machine's Settings replaces this installation's folders, tool paths, server settings, and sign-in and network rules. "
            + "A folder or tool this installation lacks keeps its own value.");
    }
    return sentences.join(" ");
}

/**
 * Narrows the import scope picker to the groups the file carries, and disables Import when
 * nothing is left checked.
 *
 * A group the file does not carry is unchecked and disabled, so it does not post, and stays
 * visible labeled as absent. Check marks on present groups survive a re-read on each keystroke.
 * Only a group crossing from unavailable to available is checked again, which is a different
 * file being loaded. The encrypted parts show only for an encrypted file.
 *
 * @param {Record<string, string>} present
 * @param {boolean} [sealed=false] whether the loaded file is an encrypted one
 * @param {boolean} [readable=false] whether the text is a plain file this dialog read. One that
 *          carries nothing disables Import, because a post that names no part applies every part.
 */
export function applyImportScope(present, sealed = false, readable = false) {
    const scope = document.getElementById("settings-bundle-import-scope");
    const submit = /** @type {HTMLButtonElement|null} */ (document.getElementById("settings-bundle-import-submit"));
    if (!scope) {
        return;
    }

    const keys = Object.keys(present);
    // With no file parsed, the picker hides and its counts empty.
    const nothingToScope = keys.length === 0;
    scope.hidden = nothingToScope;

    /** @type {string[]} */
    const checkedGroups = [];
    scope.querySelectorAll("input[name='groups[]']").forEach((element) => {
        const input = /** @type {HTMLInputElement} */ (element);
        const available = Object.prototype.hasOwnProperty.call(present, input.value);
        const card = /** @type {HTMLElement|null} */ (input.closest(".choice-card"));
        const count = card?.querySelector("[data-bundle-group-count]");
        card?.classList.toggle("is-unavailable", !available);
        if (card && card.hasAttribute("data-bundle-sealed-part")) {
            card.hidden = !sealed;
        }
        if (!available) {
            input.checked = false;
            input.disabled = true;
            if (count) {
                count.textContent = nothingToScope ? "" : "Not in this file";
            }
            return;
        }
        if (input.disabled) {
            input.disabled = false;
            input.checked = true;
        }
        if (count) {
            count.textContent = present[input.value];
        }
        if (input.checked) {
            checkedGroups.push(input.value);
        }
    });

    const after = document.getElementById("settings-bundle-import-after");
    if (after) {
        const note = nothingToScope || sealed ? "" : afterImportNote(checkedGroups);
        setCalloutText(after.querySelector(":scope > span"), note);
        after.hidden = note === "";
    }
    const sealedNote = document.getElementById("settings-bundle-import-sealed-note");
    if (sealedNote) {
        const note = nothingToScope ? "" : sealedImportNote(checkedGroups);
        setCalloutText(sealedNote.querySelector(":scope > span"), note);
        sealedNote.hidden = note === "";
    }

    if (submit) {
        submit.disabled = (keys.length > 0 || (readable && !sealed)) && checkedGroups.length === 0;
    }
}

/**
 * Whether the loaded file is an encrypted one its password has not opened yet. Import then
 * reads Open File, and choosing it asks the server what the file carries.
 * @returns {boolean}
 */
function sealedAwaitingOpen() {
    const textarea = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("settings-bundle-import-json"));
    const json = textarea?.value || "";
    return inspectBundle(json).sealed && openedSealed?.json !== json;
}

function refreshImportInventory() {
    const textarea = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("settings-bundle-import-json"));
    const note = document.getElementById("settings-bundle-import-inventory");
    if (!textarea || !note) {
        return;
    }
    const inspected = inspectBundle(textarea.value);
    if (openedSealed !== null && openedSealed.json !== textarea.value) {
        openedSealed = null;
    }
    const groups = inspected.sealed ? openedSealed?.groups || {} : inspected.groups;
    const opened = inspected.sealed && openedSealed !== null;
    note.textContent = opened ? describeGroups(groups) : describeBundle(textarea.value);
    applyImportScope(inspected.ok ? groups : {}, inspected.sealed, inspected.ok);
    const passwordField = document.getElementById("settings-bundle-import-password-field");
    const password = /** @type {HTMLInputElement|null} */ (document.getElementById("settings-bundle-import-password"));
    if (passwordField && password) {
        passwordField.hidden = !inspected.sealed;
        password.required = inspected.sealed;
        if (!inspected.sealed) {
            password.value = "";
        }
    }
    const label = document.querySelector("#settings-bundle-import-modal [data-bundle-import-label]");
    if (label) {
        label.textContent = inspected.sealed && !opened ? "Open File" : "Import";
    }
}

/**
 * Sends the encrypted file and its password to the server, and offers the parts it carries
 * once the password opens it. A wrong password or a changed file says so and opens nothing.
 * @returns {Promise<void>}
 */
export async function openSealedFile() {
    const modal = importModal();
    const textarea = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("settings-bundle-import-json"));
    const password = /** @type {HTMLInputElement|null} */ (document.getElementById("settings-bundle-import-password"));
    if (!textarea || !password) {
        return;
    }
    const json = textarea.value;
    const seq = ++openSeq;
    if (password.value === "") {
        setMessage(modal, "Enter the password the file was exported with.", "error");
        return;
    }
    const fields = new FormData();
    fields.append("bundle_json", json);
    fields.append("bundle_password", password.value);
    setMessage(modal, "Opening the file…", "pending");
    const response = await requestJson(CONTENTS_ENDPOINT, {form: fields, headers: {Accept: "application/json"}});
    if (seq !== openSeq || textarea.value !== json) {
        return; // The file or the password changed while this answer was in flight.
    }
    if (!response.ok) {
        openedSealed = null;
        refreshImportInventory();
        setMessage(modal, response.message, "error");
        return;
    }
    openedSealed = {json, groups: describeCounts(response.data?.data?.groups || {})};
    refreshImportInventory();
    setMessage(modal, "");
}

/** Open the export dialog and immediately show what the default scope produces. */
export function openBundleExportModal() {
    const modal = exportModal();
    if (!modal) {
        return;
    }
    // Every visit starts shareable, with no sealed group checked and no password kept.
    modal.querySelectorAll("input[name='sealed[]']").forEach((input) => {
        /** @type {HTMLInputElement} */ (input).checked = false;
    });
    modal.querySelectorAll("input[type='password']").forEach((input) => {
        /** @type {HTMLInputElement} */ (input).value = "";
    });
    setMessage(modal, "");
    openModal(modal);
    applySealedMode();
}

/** Open the import dialog, cleared of whatever a previous visit left behind. */
export function openBundleImportModal() {
    const modal = importModal();
    if (!modal) {
        return;
    }
    const textarea = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("settings-bundle-import-json"));
    if (textarea) {
        textarea.value = "";
    }
    const picker = /** @type {HTMLInputElement|null} */ (document.getElementById("settings-bundle-import-file"));
    if (picker) {
        picker.value = "";
    }
    const name = document.getElementById("settings-bundle-import-file-name");
    if (name) {
        name.textContent = "";
    }
    // Back to "take everything", so a previous visit's narrowing is not silently inherited
    // by a different file. refreshImportInventory() then hides the picker again, because
    // the cleared textarea carries nothing to scope.
    modal.querySelectorAll("#settings-bundle-import-scope input[name='groups[]']").forEach((element) => {
        const input = /** @type {HTMLInputElement} */ (element);
        input.checked = true;
        input.disabled = false;
        input.closest(".choice-card")?.classList.remove("is-unavailable");
    });
    const password = /** @type {HTMLInputElement|null} */ (document.getElementById("settings-bundle-import-password"));
    if (password) {
        password.value = "";
    }
    openedSealed = null;
    refreshImportInventory();
    setMessage(modal, "");
    openModal(modal);
}

/** Bind every control once. The dialogs are static markup, so this is idempotent by flag. */
function bindListeners() {
    if (listenersBound) {
        return;
    }
    const exportRoot = exportModal();
    const importRoot = importModal();
    if (!exportRoot || !importRoot) {
        return;
    }
    listenersBound = true;

    document.getElementById("settings-bundle-export-btn")?.addEventListener("click", openBundleExportModal);
    document.getElementById("settings-bundle-import-btn")?.addEventListener("click", openBundleImportModal);

    [exportRoot, importRoot].forEach((modal) => {
        modal.querySelectorAll("[data-bundle-close]").forEach((button) => {
            button.addEventListener("click", () => closeModal(modal));
        });
        wireModalBackdropClose(modal, () => closeModal(modal));
    });

    exportRoot.querySelectorAll("input[name='groups[]']").forEach((input) => {
        input.addEventListener("change", () => {
            if (selectedSealedGroups().length === 0) {
                void refreshExportPreview();
            }
        });
    });
    exportRoot.querySelectorAll("input[name='sealed[]']").forEach((input) => {
        input.addEventListener("change", applySealedMode);
    });

    document.getElementById("settings-bundle-export-copy")?.addEventListener("click", () => {
        const output = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("settings-bundle-export-json"));
        if (!output || output.value === "") {
            return;
        }
        // The shared helper copies on plain-HTTP LAN addresses, where `navigator.clipboard`
        // is missing.
        void copyText(output.value).then((ok) => {
            setMessage(
                exportRoot,
                ok ? "Copied to the clipboard." : "Could not copy. Select the text and copy it by hand.",
                ok ? "success" : "error",
            );
        });
    });

    document.getElementById("settings-bundle-export-download")?.addEventListener("click", () => {
        if (selectedSealedGroups().length > 0) {
            void downloadSealed();
            return;
        }
        if (selectedGroups().length === 0) {
            setMessage(exportRoot, "Choose at least one part to export.", "error");
            return;
        }
        const query = exportQuery();
        window.location.href = EXPORT_ENDPOINT + (query === "" ? "?" : query + "&") + "download=1";
    });

    const picker = /** @type {HTMLInputElement|null} */ (document.getElementById("settings-bundle-import-file"));
    document.getElementById("settings-bundle-import-choose-file")?.addEventListener("click", () => picker?.click());
    picker?.addEventListener("change", () => {
        const file = picker.files && picker.files[0];
        if (!file) {
            return;
        }
        const name = document.getElementById("settings-bundle-import-file-name");
        void file.text().then((text) => {
            const textarea = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("settings-bundle-import-json"));
            if (textarea) {
                textarea.value = text;
            }
            if (name) {
                name.textContent = "Loaded " + file.name + ".";
            }
            refreshImportInventory();
        }, () => {
            if (name) {
                name.textContent = "Could not read " + file.name + ".";
            }
        }).finally(() => {
            // Let the same file be chosen again after an edit on disk.
            picker.value = "";
        });
    });

    document.getElementById("settings-bundle-import-json")?.addEventListener("input", refreshImportInventory);
    // A different password may open a different file, so an edit closes the open one.
    document.getElementById("settings-bundle-import-password")?.addEventListener("input", () => {
        openSeq++;
        openedSealed = null;
        refreshImportInventory();
    });

    // Unchecking the last available group must disable Import immediately, not on the next
    // keystroke in the textarea.
    importRoot.querySelectorAll("#settings-bundle-import-scope input[name='groups[]']").forEach((input) => {
        input.addEventListener("change", refreshImportInventory);
    });

    // A successful import closes the dialog over the status banner it swapped in and opens
    // the report it brought. The origin check keeps a nested hx-* control's response from
    // doing the same, because htmx events bubble.
    const importForm = importRoot.querySelector("#settings-bundle-import-form");
    // An encrypted file is opened before it is imported, so the first submit, by button or
    // by Enter in the password, asks what the file carries instead.
    importForm?.addEventListener("htmx:beforeRequest", (event) => {
        if (isOwnHtmxRequest(importForm, event) && sealedAwaitingOpen()) {
            event.preventDefault();
            void openSealedFile();
        }
    });
    importForm?.addEventListener("htmx:afterRequest", (event) => {
        if (isOwnHtmxRequest(importForm, event) && /** @type {any} */ (event).detail?.successful) {
            closeModal(importRoot);
            openImportReport();
        }
    });
}

/**
 * Shows the report the import just produced. Every way out of it reloads the page, because
 * the import rewrote the settings this page renders. A response with no report, an error
 * banner, leaves the page as it is.
 */
export function openImportReport() {
    // Only the newest report stays, the last in the document.
    const reports = document.querySelectorAll("#import-report-modal");
    for (let index = 0; index < reports.length - 1; index++) {
        reports[index].remove();
    }
    const modal = reports[reports.length - 1];
    if (!(modal instanceof HTMLElement)) {
        return;
    }

    // A changed trigger URL is pasted whole into another app, so it starts with this page's
    // address, which only the browser knows behind a proxy.
    modal.querySelectorAll("[data-hook-path]").forEach((code) => {
        if (code instanceof HTMLElement) {
            code.textContent = window.location.origin + (code.dataset.hookPath || "");
        }
    });

    const leave = () => {
        closeModal(modal);
        window.location.reload();
    };
    modal.querySelectorAll("[data-import-report-close]").forEach((button) => {
        button.addEventListener("click", leave);
    });
    wireModalBackdropClose(modal, leave);
    openModal(modal);
}

export function initSettingsBundle() {
    bindListeners();
}
