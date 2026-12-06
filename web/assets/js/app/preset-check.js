/**
 * A builder's Import: a preset's file, or its link on the preset website, opened in the review. A file is
 * checked on this server, and a link asks the website for that one preset. Nothing is saved before the
 * review's Save, after which the builder shows the saved preset.
 */

import {calloutHtml} from "app/callout";
import {builderImportTooLarge} from "app/builder-io";
import {setBuilderView} from "app/builder-modes";
import {columnBuilderHasUnsavedEdit, discardShownColumnDraft, openColumnBuilder, resolveEditableColumnPresetId} from "app/column-builder";
import {fbLoadPresetIntoBuilder, filterBuilderHasUnsavedEdit, openFilterBuilder} from "app/filter-builder";
import {requestJson} from "app/json-request";
import {setInlineStatus} from "app/inline-status";
import {ONLINE_PRESET_HOST} from "app/online-preset-link";
import {openCollectionReview} from "app/preset-collection";
import {openPresetReview, openUpdateReview} from "app/preset-review";
import {appState} from "app/state";
import {askForSent, handOverSentTagSet} from "app/tag-set-arrival";
import {openStyleBuilder, resolveEditableStylePresetId, sbLoadPresetIntoBuilder, styleBuilderHasUnsavedEdit} from "app/style-builder";
import {toast} from "app/toast";
import {failedAgainText} from "app/tried-again";

/**
 * @typedef {"column"|"filter"|"style"} Builder
 * @typedef {import("app/preset-review").Review} Review
 */

/** Whether a pasted text was meant as a link to the website, which a file never starts with. @param {string} text */
export function looksLikePresetLink(text) {
    return text.trim().toLowerCase().startsWith(`https://${ONLINE_PRESET_HOST}/`);
}

/** Whether a pasted link is a collection's, whose page is `/c/<id>`. @param {string} text */
export function looksLikeCollectionLink(text) {
    return text.trim().toLowerCase().startsWith(`https://${ONLINE_PRESET_HOST}/c/`);
}

/** Whether a pasted text is Copy All's file of a collection. @param {string} text */
export function looksLikeCollectionFile(text) {
    try {
        const file = JSON.parse(text);
        return file !== null && typeof file === "object" && !Array.isArray(file) && Array.isArray(file.presets) && typeof file.collection === "object";
    } catch {
        return false;
    }
}

/**
 * The part of a pasted preset file the review shows. Null is one that was refused, whose reason the
 * import view shows, and one whose import view was left meanwhile.
 *
 * @param {Builder} type
 * @param {string} file the file's text
 * @param {HTMLElement|null} status the import view's status line
 * @returns {Promise<Review|null>}
 */
export async function checkImportedPreset(type, file, status) {
    setInlineStatus(status, "Checking the preset…");
    const result = await requestJson("/ui/media/presets/check", {
        form: new URLSearchParams({type, file}),
        headers: {"HX-Request": "true"},
    });
    if (!importViewIsOpen(type)) {
        return null;
    }
    const data = result.data?.data;
    if (!result.ok || !data) {
        setInlineStatus(status, result.message || "The preset could not be checked.", {tone: "error"});
        return null;
    }
    setInlineStatus(status, "");
    return {
        kind: type,
        name: String(data.name ?? ""),
        config: data.config,
        notes: Array.isArray(data.notes) ? data.notes.map(String) : [],
        made_with: String(data.made_with ?? ""),
        maker: String(data.maker ?? ""),
        source: data.source ?? null,
        fingerprint: String(data.fingerprint ?? ""),
        refused: "",
        words: data.words ?? null,
    };
}

/** @param {Builder} type */
function importViewIsOpen(type) {
    const modal = document.getElementById(type + "-builder-modal");
    return Boolean(modal) && !modal?.hidden && modal?.getAttribute("data-view") === "import";
}

/**
 * Review…: opens the preset file or the linked preset of a builder's import view in the review.
 *
 * @param {Builder} type
 * @returns {Promise<void>}
 */
export async function reviewImportedPreset(type) {
    const textarea = document.getElementById(type + "-builder-import-textarea");
    const status = document.getElementById(type + "-builder-import-status");
    const text = textarea instanceof HTMLTextAreaElement ? textarea.value : "";
    showImportProblem(type, "", null);
    if (text.trim() === "") {
        setInlineStatus(status, "Paste a preset or its link, or load a file first.", {tone: "error"});
        return;
    }
    const refused = builderImportTooLarge(type, text);
    if (refused !== "") {
        setInlineStatus(status, refused, {tone: "error"});
        return;
    }
    if (looksLikeCollectionLink(text) || looksLikeCollectionFile(text)) {
        await reviewCollection(type, text);
        return;
    }
    if (looksLikePresetLink(text)) {
        await reviewLinkedPreset(type, text);
        return;
    }
    const checked = await checkImportedPreset(type, text, status);
    if (checked) {
        openPresetReview(type, checked, "file", importWays(type));
    }
}

/**
 * Asks the website for the preset a pasted link names, with Online Presets on or off, and opens the review.
 *
 * @param {Builder} type
 * @param {string} link
 * @returns {Promise<void>}
 */
async function reviewLinkedPreset(type, link) {
    const status = document.getElementById(type + "-builder-import-status");
    const button = document.getElementById(type + "-builder-import-review");
    setInlineStatus(status, `Asking ${ONLINE_PRESET_HOST}…`);
    if (button instanceof HTMLButtonElement) {
        button.disabled = true;
    }
    const result = await requestJson("/ui/media/presets/online/link", {form: {type, link: link.trim()}, headers: {"HX-Request": "true"}});
    if (button instanceof HTMLButtonElement) {
        button.disabled = false;
    }
    if (!importViewIsOpen(type)) {
        return;
    }
    setInlineStatus(status, "");
    const data = result.data?.data;
    if (result.ok && data) {
        openPresetReview(type, data, "link", importWays(type));
        return;
    }
    if (result.data?.problem) {
        const unreached = ["unreached", "slow", "unavailable", "busy", "too_many"].includes(String(result.data.problem));
        const message = unreached
            ? `${ONLINE_PRESET_HOST} could not be reached, so the link could not be read. Paste the preset’s file instead, or try again later. Included presets work without the website.`
            : String(result.message || `${ONLINE_PRESET_HOST} could not be asked.`);
        showImportProblem(type, message, result.data.passing === false ? null : () => reviewLinkedPreset(type, link));
        return;
    }
    setInlineStatus(status, result.message || "The link could not be read.", {tone: "error"});
}

/**
 * Opens the review of a collection a pasted link names, or of Copy All's file, over the builder.
 *
 * @param {Builder} type
 * @param {string} text
 * @returns {Promise<void>}
 */
async function reviewCollection(type, text) {
    const status = document.getElementById(type + "-builder-import-status");
    const isLink = looksLikeCollectionLink(text);
    setInlineStatus(status, isLink ? `Asking ${ONLINE_PRESET_HOST}…` : "Checking the presets…");
    const result = isLink
        ? await requestJson("/ui/media/presets/online/collection", {form: {link: text.trim()}, headers: {"HX-Request": "true"}})
        : await requestJson("/ui/media/presets/collection-check", {form: {file: text}, headers: {"HX-Request": "true"}});
    if (!importViewIsOpen(type)) {
        return;
    }
    setInlineStatus(status, "");
    const data = result.data?.data;
    if (result.ok && data) {
        openCollectionReview(data, isLink ? "link" : "file");
        return;
    }
    if (isLink && result.data?.problem) {
        showImportProblem(type, String(result.message || `${ONLINE_PRESET_HOST} could not be asked.`), result.data.passing === false ? null : () => reviewCollection(type, text));
        return;
    }
    setInlineStatus(status, result.message || "The collection could not be read.", {tone: "error"});
}

/** What Back and Save lead to from a review that Import opened. @param {Builder} type */
function importWays(type) {
    return {
        onBack: () => setBuilderView(type, "import"),
        onSaved: (/** @type {string} */ id, /** @type {string} */ name) => openSavedPreset(type, id, name),
    };
}

/** Another try at the link after it could not be read. @type {Record<string, (() => Promise<void>)|null>} */
const retries = {column: null, filter: null, style: null};

/** When the Try Again under way was pressed, in milliseconds since 1970, or 0 while none is. @type {Record<string, number>} */
const retriedAt = {column: 0, filter: 0, style: 0};

/**
 * Says in the import view why the link could not be read, or hides it with an empty message.
 *
 * @param {Builder} type
 * @param {string} message
 * @param {(() => Promise<void>)|null} retry
 */
function showImportProblem(type, message, retry) {
    const holder = document.getElementById(type + "-builder-import-problem");
    retries[type] = retry;
    if (!holder) {
        return;
    }
    holder.hidden = message === "";
    const about = document.getElementById(type + "-builder-import-about");
    if (about && message !== "") {
        about.hidden = true;
    }
    const again = message !== "" && retriedAt[type] > 0 ? " " + failedAgainText(retriedAt[type]) : "";
    holder.innerHTML = message === "" ? "" : calloutHtml(message + again, {tone: "danger", icon: "error-alert"})
        + (retry ? '<button class="btn btn--secondary btn--sm" type="button" data-recheck="preset-import" data-action="builder.import-retry"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Try Again</button>' : "");
}

/**
 * Try Again in the import view. A problem that comes back while it runs says that it was tried
 * again and when.
 *
 * @param {Builder} type
 * @returns {Promise<void>}
 */
export async function retryImport(type) {
    const retry = retries[type];
    if (!retry) {
        return;
    }
    retriedAt[type] = Date.now();
    try {
        await retry();
    } finally {
        retriedAt[type] = 0;
    }
}

/**
 * Shows what the import view says of a link as the person types or pastes, a preset's or a collection's,
 * and hides an earlier problem.
 *
 * @param {Builder} type
 */
export function syncImportView(type) {
    const textarea = document.getElementById(type + "-builder-import-textarea");
    const about = document.getElementById(type + "-builder-import-about");
    const text = textarea instanceof HTMLTextAreaElement ? textarea.value : "";
    if (about) {
        about.hidden = !looksLikePresetLink(text);
        const kind = looksLikeCollectionLink(text) ? "collection" : "preset";
        for (const note of about.querySelectorAll("[data-link-kind]")) {
            if (note instanceof HTMLElement) {
                note.hidden = note.dataset.linkKind !== kind;
            }
        }
    }
    showImportProblem(type, "", null);
}

/**
 * Empties a builder's import view, as each opening of it does.
 *
 * @param {Builder} type
 */
export function resetImportView(type) {
    const textarea = document.getElementById(type + "-builder-import-textarea");
    if (textarea instanceof HTMLTextAreaElement) {
        textarea.value = "";
    }
    setInlineStatus(document.getElementById(type + "-builder-import-status"), "");
    syncImportView(type);
}

/** What opens a saved preset in each builder, and what drops the edit a builder holds of the preset it shows. */
const OPEN_SAVED = {
    column: {hasUnsavedEdit: columnBuilderHasUnsavedEdit, open: (/** @type {string} */ id) => void openColumnBuilder(id), discard: discardShownColumnDraft},
    filter: {hasUnsavedEdit: filterBuilderHasUnsavedEdit, open: fbLoadPresetIntoBuilder, discard: () => {}},
    style: {hasUnsavedEdit: styleBuilderHasUnsavedEdit, open: sbLoadPresetIntoBuilder, discard: () => {}},
};

/**
 * Shows the builder with the preset a review saved. An edit the builder holds that is not saved stays,
 * and the preset waits in the list, unless the save replaced the preset the builder shows: the person
 * agreed to that before the save, so the builder then shows the preset as it was saved.
 *
 * @param {Builder} type
 * @param {string} id
 * @param {string} name
 * @param {boolean} [replaced] whether the save replaced the preset the builder shows
 */
export function openSavedPreset(type, id, name, replaced = false) {
    setBuilderView(type, "default");
    const builder = OPEN_SAVED[type];
    if (replaced) {
        builder.discard();
    }
    if (replaced || !builder.hasUnsavedEdit()) {
        builder.open(id);
    }
    toast.success(`${name} ${replaced ? "updated" : "saved"}.`, {anchor: document.getElementById(type + "-builder-preset-combo")});
}

/** What Send to My Tabularr and Send All put after the `#` of the media table's address, with an id. */
const ARRIVAL = /^#(preset|collection)-review=([0-9a-f]{8})$/;

/** What the address held when the page loaded, read before anything else rewrites the address. */
let arrived = ARRIVAL.exec(globalThis.location?.hash ?? "");

/**
 * What Send to My Tabularr or Send All sent, once, with the `#` part dropped from the address.
 * @returns {{what: string, id: string}}
 */
function takeArrival() {
    const sent = arrived === null ? {what: "", id: ""} : {what: arrived[1], id: arrived[2]};
    arrived = null;
    if (sent.id !== "" && ARRIVAL.test(location.hash)) {
        history.replaceState(history.state, "", location.pathname + location.search);
    }
    return sent;
}

/**
 * Opens the review of what Send to My Tabularr or Send All sent, once the media table's page has loaded.
 *
 * @param {{what: string, id: string}} [sent]
 * @returns {Promise<void>}
 */
export async function reviewArrivalOnLoad(sent = takeArrival()) {
    if (sent.what === "collection") {
        await reviewSentCollection(sent.id);
    } else if (sent.what === "preset") {
        await reviewSentPresetOnArrival(sent.id);
    }
}

/**
 * Asks for the collection Send All sent and opens its review.
 *
 * @param {string} id
 * @returns {Promise<void>}
 */
export async function reviewSentCollection(id) {
    if (!/^[0-9a-f]{8}$/.test(id)) {
        return;
    }
    const result = await askForSent("/ui/media/presets/online/collection", `https://${ONLINE_PRESET_HOST}/c/${id}`, "collection");
    if (result === null) {
        return;
    }
    const data = result.data?.data;
    if (!result.ok || !data) {
        toast.error(result.message || `The collection you sent could not be read from ${ONLINE_PRESET_HOST}.`);
        return;
    }
    openCollectionReview(data, "sent");
}

/**
 * See What Changed: the review of the newer version of the saved preset the builder shows. Update and
 * Save as a New Preset both end on the builder with the preset they saved.
 *
 * @param {Builder} type
 * @returns {Promise<void>}
 */
export function seeWhatChanged(type) {
    return openUpdateReview(type, {
        onBack: () => setBuilderView(type, "default"),
        onSaved: (id, name, replaced) => openSavedPreset(type, id, name, replaced),
        holdsUnsavedEdit: OPEN_SAVED[type].hasUnsavedEdit,
    });
}

/** What opens each builder on the preset the table shows. */
const OPEN_BUILDER = {
    column: () => openColumnBuilder(resolveEditableColumnPresetId(String(appState.currentColumnPresetId || "") || null)),
    filter: () => openFilterBuilder(String(appState.currentFilterPresetId || "")),
    style: () => openStyleBuilder(resolveEditableStylePresetId("")),
};

/**
 * Opens the review of the preset Send to My Tabularr sent, once the media table's page has loaded. The
 * address carries its id after a `#`, which is dropped once it is read, so a reload or Back opens nothing.
 * The website is asked for that one preset, after the person agrees while Online Presets is off, and the
 * builder of its kind opens on the review.
 *
 * @param {string} [sent] the preset's id, which the address gives
 * @returns {Promise<void>}
 */
export async function reviewSentPresetOnArrival(sent) {
    if (!/^[0-9a-f]{8}$/.test(sent)) {
        return;
    }
    const result = await askForSent("/ui/media/presets/online/link", `https://${ONLINE_PRESET_HOST}/p/${sent}`, "preset");
    if (result === null) {
        return;
    }
    const data = result.data?.data;
    if (result.ok && data?.kind === "tag_set") {
        handOverSentTagSet(sent, String(data.file ?? ""));
        return;
    }
    const kind = /** @type {Builder|undefined} */ (["column", "filter", "style"].find((type) => type === data?.kind));
    if (!result.ok || !data || !kind) {
        toast.error(result.message || `The preset you sent could not be read from ${ONLINE_PRESET_HOST}.`);
        return;
    }
    await OPEN_BUILDER[kind]();
    openPresetReview(kind, data, "sent", {
        onBack: () => setBuilderView(kind, "default"),
        onSaved: (id, name) => openSavedPreset(kind, id, name),
    });
}
