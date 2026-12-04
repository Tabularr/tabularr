/**
 * The question a save of Settings, Scanning asks when it takes indexed files out of the library,
 * the hold on List Existing Subtitles while the settings it reads are not saved, and the line
 * under it, which a save clears.
 *
 * The Bulk Delete Guard does not judge an exclusion, so a save that changes one is held until
 * the server has counted the files the next scan retires, and is sent on a yes or on none.
 *
 * List Existing Subtitles waits for a library, or All Libraries, to be chosen in its menu, which
 * starts on none. It reads Languages to List, List Subtitles with No Language, and List
 * Embedded Subtitles as they were last saved, while its description says the settings above it
 * choose the subtitles. So while one of them shows a value that is not saved, the listing is
 * held and the line under the description says to save first, because a person who adds a
 * language and lists at once would otherwise be told that the language was left out.
 */

import {confirmAsk} from "app/confirm";
import {inlineStatusHtml} from "app/inline-status";
import {requestJson} from "app/json-request";
import {snapshotFormJson} from "app/settings-defaults";

/** The fields that decide which files enter the library. */
const INDEX_RULE_FIELDS = ["library.index.only_extensions", "library.exclude.ignore_extensions", "library.exclude.ignore_patterns"];

/** The settings List Existing Subtitles reads. */
const NEW_SUBTITLE_FIELDS = ["new_subtitles.languages", "new_subtitles.list_no_language", "new_subtitles.list_embedded"];

/** The path List Existing Subtitles posts to. */
const LIST_EXISTING_PATH = "/ui/settings/scanning/new-subtitles/list-existing";

/** What the line under Existing Subtitles says while a setting the listing reads is not saved. */
const SAVE_BEFORE_LISTING = "Save the settings above first, because List Existing Subtitles reads the settings as they were last saved.";

/**
 * Whether a setting List Existing Subtitles reads shows a value that is not saved.
 *
 * @param {HTMLFormElement} form
 * @returns {boolean}
 */
function listingSettingsAreUnsaved(form) {
    const now = snapshotFormJson(form);
    /** @type {Record<string, string>} */
    const saved = /** @type {any} */ (form)._savedBaseline || {};

    return NEW_SUBTITLE_FIELDS.some((name) => name in now && (now[name] ?? "") !== (saved[name] ?? ""));
}

/** What is asked when the count could not be read. */
const UNCOUNTED = {
    message: "How many indexed files this takes out of the library could not be counted.",
    variant: "warning",
    okLabel: "Save Anyway",
};

/**
 * The index rules the save would store, or null when they are as they were saved.
 *
 * @param {HTMLFormElement} form
 * @returns {Record<string, string>|null}
 */
function changedIndexRules(form) {
    const now = snapshotFormJson(form);
    /** @type {Record<string, string>} */
    const saved = /** @type {any} */ (form)._savedBaseline || {};

    return INDEX_RULE_FIELDS.some((name) => (now[name] ?? "") !== (saved[name] ?? ""))
        ? Object.fromEntries(INDEX_RULE_FIELDS.map((name) => [name, now[name] ?? ""]))
        : null;
}

/**
 * Counts the files a save takes out of the library, and asks when it takes any.
 *
 * @param {string} url the count's path
 * @param {Record<string, string>} fields what the save would store
 * @param {string} title the question's title when the count could not be read
 * @returns {Promise<boolean>} whether to save
 */
export async function askWhatASaveRetires(url, fields, title) {
    const response = await requestJson(url, {form: fields});
    const data = /** @type {any} */ (response.data)?.data;
    if (response.ok && data?.confirm === null) {
        return true;
    }

    return (await confirmAsk(response.ok && data?.confirm ? data.confirm : {...UNCOUNTED, title})).confirmed;
}

/** Wires the question into the page's save. */
export function initScanningSettings() {
    const form = document.getElementById("settings-scanning-form");
    if (!(form instanceof HTMLFormElement)) {
        return;
    }
    // The line under Existing Subtitles answers a listing made with the settings as they were,
    // so a save that may change them clears it.
    form.addEventListener("htmx:afterRequest", (event) => {
        const detail = /** @type {{successful?: boolean, requestConfig?: {path?: string}}} */ (/** @type {CustomEvent} */ (event).detail);
        const status = document.getElementById("new-subtitles-existing-status");
        if (status && detail?.successful === true && detail.requestConfig?.path === form.getAttribute("hx-post")) {
            status.innerHTML = "";
        }
    });
    // List Existing Subtitles waits for a choice in its library menu, which starts on none.
    form.addEventListener("change", (event) => {
        const menu = document.getElementById("new-subtitles-library");
        const button = document.getElementById("new-subtitles-list-existing");
        if (menu && button instanceof HTMLButtonElement && event.target instanceof Node && menu.contains(event.target)) {
            const choice = /** @type {HTMLInputElement|null} */ (menu.querySelector("input[name=library_id]"));
            button.disabled = (choice?.value ?? "") === "";
        }
    });
    // One question at a time, because Enter can press Save again while the files are counted.
    let asking = false;
    form.addEventListener("htmx:confirm", (event) => {
        const detail = /** @type {{path?: string, issueRequest?: (skipConfirmation?: boolean) => void}} */ (/** @type {CustomEvent} */ (event).detail);
        const issueRequest = detail?.issueRequest;
        if (detail?.path === LIST_EXISTING_PATH) {
            const status = document.getElementById("new-subtitles-existing-status");
            if (listingSettingsAreUnsaved(form) && status) {
                event.preventDefault();
                status.innerHTML = inlineStatusHtml(SAVE_BEFORE_LISTING, {tone: "warning"});
            }
            return;
        }
        // The Extension Groups table inside the form sends requests of its own.
        const rules = detail?.path === form.getAttribute("hx-post") ? changedIndexRules(form) : null;
        if (rules === null || typeof issueRequest !== "function") {
            return;
        }
        event.preventDefault();
        if (asking) {
            return;
        }
        asking = true;
        void askWhatASaveRetires("/ui/settings/scanning/exclusion-preview", rules, "Save Indexing Scope").finally(() => {
            asking = false;
        }).then((save) => {
            if (save) {
                issueRequest(true);
            }
        });
    });
}
