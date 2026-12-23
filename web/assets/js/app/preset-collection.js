/**
 * The review of a collection of the preset website: every preset of it in one dialog, grouped by kind, with
 * what is saved of each here, and Save All. A collection's link, Send All to My Tabularr, and Copy All's file
 * open it, and nothing is saved before Save All. A tag set of the collection is listed with what it holds, and
 * Save All leaves it out, because a tag set is added on the Title Tags page.
 *
 * What a collection says was written by strangers, so every text of it is set as text.
 */
import {registerActions} from "app/actions";
import {calloutHtml} from "app/callout";
import {postForm} from "app/column-builder";
import {escapeHtml, extractErrorMessage, isolate, nameHtml} from "app/core";
import {countText} from "app/count-formatter";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {setInlineStatus} from "app/inline-status";
import {requestJson} from "app/json-request";
import {modalCloseHtml, modalHelpHtml, modalTitleHtml} from "app/modal-chrome";
import {ONLINE_PRESET_HOST} from "app/online-preset-link";
import {syncPresetList} from "app/preset-list-sync";
import {sourceFields} from "app/preset-review";
import {uniquePresetDraftName} from "app/source-options";
import {appState} from "app/state";
import {templateSaveFields} from "app/template-import";
import {toast} from "app/toast";
import {copiedDescriptionFields} from "app/preset-description";

/**
 * @typedef {"column"|"filter"|"style"} Builder
 * @typedef {{state: "new"|"same"|"older"|"older-changed", preset_id: string, preset_name: string, number: number}} SavedState
 * @typedef {import("app/preset-review").Review & {kind: string, saved: SavedState, name?: string, summary?: string}} Member
 * @typedef {{id: string, name: string, author: string, description: string, number: number, updated: string}} CollectionHead
 * @typedef {{collection: CollectionHead, members: Member[]}} CollectionReview
 */

/** The kinds Save All saves, in the order the dialog lists them, with their headings. */
const KINDS = [["style", "Styles"], ["filter", "Filters"], ["column", "Column presets"]];

/** The kind of a tag set, which the dialog lists after the presets and Save All leaves out. */
const TAG_SET = "tag_set";

/** @type {{close: () => void, saveAll: () => Promise<void>}|null} */
let open = null;

/** Cancel, and the close button. */
export function closeCollectionReview() {
    open?.close();
}

/** Save All. @returns {Promise<void>} */
export function saveCollectionReview() {
    return open?.saveAll() ?? Promise.resolve();
}

registerActions({
    "preset-collection.close": closeCollectionReview,
    "preset-collection.save": () => void saveCollectionReview(),
});

/**
 * What Save All does with one preset: nothing, a new preset, or an update of the saved one.
 * @param {Member} member
 * @returns {"skip"|"new"|"update"}
 */
export function memberAction(member) {
    if (member.refused !== "" || !["column", "filter", "style"].includes(member.kind) || member.saved.state === "same") {
        return "skip";
    }
    // Only this server's seal lets a save replace the website's word for a saved preset.
    return member.saved.state === "older" && member.seal ? "update" : "new";
}

/**
 * What the dialog says of one preset's place here.
 * @param {Member} member
 * @returns {string}
 */
function memberSays(member) {
    const saved = member.saved;
    if (member.refused !== "") {
        return "Not saved: " + member.refused;
    }
    if (member.kind === TAG_SET) {
        return "Save All leaves it out, because a tag set is added on the Title Tags page, in its Tag Sets view.";
    }
    switch (saved.state) {
        case "same":
            return `Already saved as “${isolate(saved.preset_name)}”.`;
        case "older":
            return memberAction(member) === "update"
                ? `Updates your “${isolate(saved.preset_name)}” from version ${saved.number} to version ${member.source?.number ?? ""}.`
                : `Newer than your “${isolate(saved.preset_name)}”, so it is saved beside it.`;
        case "older-changed":
            return `Newer than your “${isolate(saved.preset_name)}”, which you changed, so it is saved beside it.`;
        default:
            return "New. Saved as one of your presets.";
    }
}

/**
 * Opens the review of a collection.
 *
 * @param {CollectionReview} review
 * @param {"link"|"sent"|"file"} from
 */
export function openCollectionReview(review, from) {
    open?.close();
    // Save All marks each preset it saved on the dialog's own copy.
    review = {...review, members: review.members.map((member) => ({...member}))};
    const opener = focusedOpener();
    const backdrop = document.createElement("div");
    backdrop.className = "modal-backdrop";
    backdrop.innerHTML = collectionHtml(review, from);
    document.body.appendChild(backdrop);
    const status = backdrop.querySelector("#preset-collection-status");
    const button = /** @type {HTMLButtonElement} */ (backdrop.querySelector("#preset-collection-save"));
    let saving = false;
    const close = () => {
        if (saving || open?.close !== close) {
            return;
        }
        open = null;
        layer.release();
        backdrop.remove();
        opener?.focus();
    };
    const saveAll = async () => {
        if (saving) {
            return;
        }
        saving = true;
        button.disabled = true;
        const result = await saveMembers(review.members, (done, of) => setInlineStatus(status, `Saving ${done + 1} of ${of}…`));
        saving = false;
        if (result.failure !== "") {
            const body = backdrop.querySelector(".modal-body");
            if (body) {
                body.innerHTML = bodyHtml(review, from);
            }
            button.disabled = review.members.every((member) => memberAction(member) === "skip");
            setInlineStatus(status, `Saved ${result.saved} of ${result.of}. ${result.failure}`, {tone: "error"});
            return;
        }
        close();
        toast.success(countText(result.saved, "preset saved.", "presets saved."));
    };
    open = {close, saveAll};
    const layer = pushLayer({element: backdrop, dismiss: close, returnFocus: opener});
    button.focus();
}

/**
 * Saves each preset Save All takes, in the dialog's order, and stops at the first that fails.
 *
 * @param {Member[]} members
 * @param {(done: number, of: number) => void} progress
 * @returns {Promise<{saved: number, of: number, failure: string}>}
 */
export async function saveMembers(members, progress) {
    const taken = KINDS.flatMap(([kind]) => members.filter((member) => member.kind === kind && memberAction(member) !== "skip"));
    let saved = 0;
    for (const member of taken) {
        progress(saved, taken.length);
        const kind = /** @type {Builder} */ (member.kind);
        const update = memberAction(member) === "update";
        const name = update ? member.saved.preset_name : uniquePresetDraftName(String(member.entry?.name || member.name || "Imported preset"), appState[kind + "Presets"] ?? []);
        let failure = "";
        /** @type {*} */
        let result = null;
        try {
            result = await postForm(`/ui/media/${kind}-presets/save`, {
                name, preset_id: update ? member.saved.preset_id : "", ...templateSaveFields(kind, member.config), ...sourceFields(member),
                ...(update ? {source_update: "1"} : copiedDescriptionFields(member)),
            });
            if (result.ok && Array.isArray(result.data?.presets)) {
                syncPresetList(kind, result.data.presets);
            } else {
                failure = extractErrorMessage(result, `“${isolate(name)}” could not be saved.`);
            }
        } catch {
            failure = "The save was interrupted. Check your presets before you try again.";
        }
        if (failure !== "") {
            return {saved, of: taken.length, failure};
        }
        saved++;
        // Another Save All after a failure skips it.
        member.saved = {state: "same", preset_id: String(result.data.saved_preset_id ?? ""), preset_name: name, number: Number(member.source?.number ?? 1)};
        if (member.seal && member.source?.id) {
            void requestJson("/ui/media/presets/online/saved", {form: {id: member.source.id, named: "1"}, headers: {"HX-Request": "true"}, keepalive: true});
        }
    }
    return {saved, of: taken.length, failure: ""};
}

/**
 * @param {CollectionReview} review
 * @param {"link"|"sent"|"file"} from
 * @returns {string}
 */
function collectionHtml(review, from) {
    const head = review.collection;
    const taking = review.members.filter((member) => memberAction(member) !== "skip").length;
    const subtitle = [countedText(review.members), head.author === "" ? "" : `by ${head.author}`, head.number > 0 ? `version ${head.number}` : ""].filter((part) => part !== "").join(", ");

    return `<div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="preset-collection-title">
        <div class="modal-header"><div class="modal-header__main modal-header__main--wrap">${modalTitleHtml(head.name, {icon: "preset-collection", id: "preset-collection-title"})}
            <p class="modal-header__subtitle">${escapeHtml(subtitle)}</p></div>
            <div class="modal-header__actions">${modalHelpHtml("preset-collection")}${modalCloseHtml({action: "preset-collection.close"})}</div></div>
        <div class="modal-body modal-body--scrollable">${bodyHtml(review, from)}</div>
        <div class="modal-footer">
            <span id="preset-collection-status" role="status"></span>
            <div class="modal-footer__actions">
                <button type="button" class="btn btn--ghost" data-action="preset-collection.close">Cancel</button>
                <button type="button" class="btn btn--primary" id="preset-collection-save" data-action="preset-collection.save"${taking === 0 ? " disabled" : ""}>Save All</button>
            </div>
        </div>
    </div>`;
}

/**
 * How many presets and tag sets the dialog lists. A part of a file that is neither is not counted, because the
 * dialog lists it only as left out.
 *
 * @param {Member[]} members
 * @returns {string}
 */
function countedText(members) {
    const presets = members.filter((member) => KINDS.some(([kind]) => kind === member.kind)).length;
    const tagSets = members.filter((member) => member.kind === TAG_SET).length;
    if (tagSets === 0) {
        return countText(presets, "preset", "presets");
    }
    return presets === 0 ? countText(tagSets, "tag set", "tag sets") : `${countText(presets, "preset", "presets")} and ${countText(tagSets, "tag set", "tag sets")}`;
}

/**
 * The dialog's body: the description, each preset by kind with what is saved of it here, and what Save All sends.
 *
 * @param {CollectionReview} review
 * @param {"link"|"sent"|"file"} from
 * @returns {string}
 */
function bodyHtml(review, from) {
    const head = review.collection;
    const groupsHtml = [...KINDS, [TAG_SET, "Tag sets"]].map(([kind, heading]) => {
        const members = review.members.filter((member) => member.kind === kind);
        return members.length === 0 ? "" : `<div><h4>${escapeHtml(`${heading} (${members.length})`)}</h4><ol class="preset-review-lines">${members.map(memberHtml).join("")}</ol></div>`;
    }).join("");
    const refused = review.members.filter((member) => member.kind === "");
    const refusedHtml = refused.length === 0 ? "" : calloutHtml(`${refused.length === 1 ? "1 part of the file is" : `${refused.length} parts of the file are`} no preset this version reads, and ${refused.length === 1 ? "is" : "are"} left out.`, {tone: "warning", icon: "status-warning", small: true});
    const sends = from === "file"
        ? "Save All saves each one here, and asks no website."
        : `Save All tells ${ONLINE_PRESET_HOST} once of each preset it saves, which counts one save there. Nothing names you or this server.`;

    return (head.description === "" ? "" : `<p class="modal-description">${escapeHtml(head.description)}</p>`)
        + refusedHtml + groupsHtml
        + `<p class="preset-review-aside"><span>${escapeHtml(sends)} Each saved preset is your own, and never changes by itself.</span></p>`;
}

/** @param {Member} member */
function memberHtml(member) {
    const action = memberAction(member);
    const name = String(member.entry?.name || member.name || "");
    const kept = member.kind === TAG_SET ? "Left out" : "Saved";
    const label = {skip: member.refused === "" ? kept : "Refused", new: "New", update: "Update"}[action];
    const notes = member.notes.length === 0 ? "" : `<span class="preset-review-help">${escapeHtml(member.notes.join(" "))}</span>`;
    return `<li${member.refused === "" ? "" : ' class="is-refused"'}><span class="preset-review-member">`
        + `<span class="preset-review-member-name">${nameHtml(name)}</span>`
        + `<span class="preset-review-help">${escapeHtml(member.words?.lead ?? member.summary ?? "")}</span>`
        + `<span>${escapeHtml(memberSays(member))}</span>${notes}</span>`
        + `<span class="preset-review-end">${escapeHtml(label)}</span></li>`;
}
