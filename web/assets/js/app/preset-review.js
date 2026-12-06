/**
 * The review before a preset is saved, in the column, filter, and style builders. A file, a pasted link,
 * the website's Send to My Tabularr, and Online all open it, and nothing is saved before its Save. The
 * review of a saved preset's newer version is drawn here too, and nothing updates before its Update.
 *
 * What a preset says was written by a stranger, so every text of it is set as text.
 */
import {calloutHtml} from "app/callout";
import {confirmDialog} from "app/confirm";
import {escapeHtml, extractErrorMessage, isolate, optionNameHtml} from "app/core";
import {postForm} from "app/column-builder";
import {iconHtml} from "app/icons";
import {versionAge} from "app/preset-source";
import {copiedDescriptionFields} from "app/preset-description";
import {setInlineStatus} from "app/inline-status";
import {loadingStateHtml} from "app/empty-state";
import {requestJson} from "app/json-request";
import {ONLINE_PRESET_HOST, onlinePresetUrl} from "app/online-preset-link";
import {syncPresetList} from "app/preset-list-sync";
import {uniquePresetDraftName} from "app/source-options";
import {appState} from "app/state";
import {markBuilderButtonBusy, setBuilderView} from "app/builder-modes";
import {templateSaveFields} from "app/template-import";
import {sbNormalizeStyle, sbRenderStyleDecorationPreview} from "app/style-builder";

/**
 * @typedef {"column"|"filter"|"style"} Builder
 * @typedef {{id: string, author: string, license: string, number: number, changed: boolean, description?: string, category?: string, words?: string, origin?: string}} ReviewSource
 * @typedef {{id?: string, name: string, description?: string, number?: number}} ReviewEntry
 * @typedef {{kind?: string, named?: boolean, entry?: ReviewEntry|null, name?: string, source: ReviewSource|null, seal?: string, fingerprint?: string, refused: string, made_with: string, maker?: string, config: *, notes: string[], words: {lead: string, lines: Array<{text: string, join: string}>}|null}} Review
 * @typedef {"file"|"link"|"sent"|"online"} ReviewFrom where a preset in review came from
 * @typedef {{onBack: () => void, onSaved?: (id: string, name: string, replaced: boolean) => void, holdsUnsavedEdit?: () => boolean}} ReviewWays what Back
 *   and a save lead to, with whether the save replaced a saved preset, and whether the builder holds an edit that is not saved
 * @typedef {{change: "added"|"changed"|"removed", text: string, before: string, after: string}} ReviewChange
 * @typedef {Review & {preset_id?: string, preset_name?: string, from_number?: number, mine_changed?: boolean, note?: string, updated?: string, changes?: ReviewChange[]}} UpdateReview
 * @typedef {{phase: "waiting"|"ready"|"problem", mode?: "import"|"update", review: UpdateReview|null, from: ReviewFrom, ways: ReviewWays, message: string, retry: (() => void)|null, isSaving: boolean}} ReviewState
 */

/** The plural each builder's presets go by. */
const PRESETS = {column: "column presets", filter: "filters", style: "styles"};

/** The singular, for a preset of the builder. */
const ONE = {column: "column preset", filter: "filter", style: "style"};

/** What each builder's question about unsaved changes calls its preset, as Close and the preset picker do. */
const UNSAVED = {column: "column", filter: "filter", style: "style"};

/** @type {Record<Builder, ReviewState|null>} */
const states = {column: null, filter: null, style: null};

/** Forgets every review, for a test. */
export function resetPresetReviews() {
    states.column = null;
    states.filter = null;
    states.style = null;
}

/**
 * Opens the review of a preset that was read, in its builder.
 *
 * @param {Builder} type
 * @param {Review} review
 * @param {ReviewFrom} from
 * @param {ReviewWays} ways
 */
export function openPresetReview(type, review, from, ways) {
    states[type] = {phase: "ready", review, from, ways, message: "", retry: null, isSaving: false};
    setBuilderView(type, "review");
    drawReview(type);
}

/**
 * Opens the review while the preset is asked for.
 *
 * @param {Builder} type
 * @param {string} message
 * @param {ReviewFrom} from
 * @param {ReviewWays} ways
 */
export function waitForPresetReview(type, message, from, ways) {
    states[type] = {phase: "waiting", review: null, from, ways, message, retry: null, isSaving: false};
    setBuilderView(type, "review");
    drawReview(type);
}

/**
 * Says in the review why the preset could not be read, with another try where one can help.
 *
 * @param {Builder} type
 * @param {string} message
 * @param {(() => void)|null} retry
 */
export function showPresetReviewProblem(type, message, retry) {
    const state = states[type];
    if (!state) {
        return;
    }
    states[type] = {...state, phase: "problem", review: null, message, retry};
    drawReview(type);
}

/** Whether a builder shows a review. @param {Builder} type */
export function presetReviewIsOpen(type) {
    return states[type] !== null && document.getElementById(type + "-builder-modal")?.getAttribute("data-view") === "review";
}

/** Back: to where the review was opened from. @param {Builder} type */
export function backFromPresetReview(type) {
    const state = states[type];
    if (!state || state.isSaving) {
        return;
    }
    states[type] = null;
    state.ways.onBack();
}

/** Asks for the preset again after it could not be read. @param {Builder} type */
export function retryPresetReview(type) {
    states[type]?.retry?.();
}

/**
 * Save: saves the preset as one of the person's own, by the name in the review.
 *
 * @param {Builder} type
 * @returns {Promise<string>} the saved preset's id, or "" while nothing was saved
 */
export async function savePresetReview(type) {
    const state = states[type];
    if (state?.mode === "update") {
        const name = String(state.review?.entry?.name || state.review?.preset_name || "");
        return saveReviewed(type, {presetId: "", name: uniquePresetDraftName(name, appState[type + "Presets"] ?? []), button: "save-new"});
    }
    const field = document.getElementById(type + "-builder-review-name");
    const name = field instanceof HTMLInputElement ? field.value.trim() : "";
    if (state && name === "") {
        setInlineStatus(document.getElementById(type + "-builder-review-status"), "Give the preset a name.", {tone: "error"});
        field?.focus();
        return "";
    }
    return saveReviewed(type, {presetId: "", name, button: "save"});
}

/**
 * Update: the saved preset takes the newer version whole, with the website's word for it. Its name stays.
 * It asks first when the builder holds an edit that is not saved, because the update replaces that edit.
 *
 * @param {Builder} type
 * @returns {Promise<string>} the preset's id, or "" while nothing was saved
 */
export async function updatePresetReview(type) {
    const state = states[type];
    const review = state?.review;
    if (state?.mode !== "update" || !review?.preset_id || state.isSaving) {
        return "";
    }
    // The builder would keep an edit that is not saved, and saving it later would replace the update.
    if (state.ways.holdsUnsavedEdit?.() && !await confirmDialog({
        title: "Discard changes?",
        message: `Updating discards your unsaved ${UNSAVED[type]} preset changes, and the preset becomes version ${Number(review.source?.number ?? 0)}.`,
        detail: "To keep your changes, choose Cancel, go back to the builder, and save them first.",
        variant: "warning",
        okLabel: "Discard and Update",
    })) {
        return "";
    }
    if (states[type] !== state) {
        return "";
    }
    return saveReviewed(type, {presetId: String(review.preset_id), name: String(review.preset_name ?? ""), button: "update"});
}

/**
 * @param {Builder} type
 * @param {{presetId: string, name: string, button: string}} how
 * @returns {Promise<string>}
 */
async function saveReviewed(type, how) {
    const state = states[type];
    const review = state?.review;
    if (!state || !review || review.refused !== "" || state.isSaving || how.name === "") {
        return "";
    }
    const status = document.getElementById(type + "-builder-review-status");
    state.isSaving = true;
    drawActions(type);
    const restore = markBuilderButtonBusy(document.getElementById(`${type}-builder-review-${how.button}`));
    setInlineStatus(status, "");
    let failure = "";
    let savedId = "";
    const update = how.presetId === "" ? {} : {source_update: "1"};
    try {
        // An update keeps the description of the preset it updates, and a new preset takes the one it came with.
        const description = how.presetId === "" ? copiedDescriptionFields(review) : {};
        const result = await postForm("/ui/media/" + type + "-presets/save", {name: how.name, preset_id: how.presetId, ...templateSaveFields(type, review.config), ...sourceFields(review), ...description, ...update});
        if (result.ok && Array.isArray(result.data?.presets) && result.data?.saved_preset_id) {
            savedId = String(result.data.saved_preset_id);
            syncPresetList(type, result.data.presets);
        } else {
            failure = extractErrorMessage(result, "The preset could not be saved.");
        }
    } catch {
        failure = "The save was interrupted. Check your presets before you try again.";
    } finally {
        state.isSaving = false;
        restore();
    }
    if (failure !== "") {
        drawActions(type);
        setInlineStatus(status, failure, {tone: "error"});
        return "";
    }
    if (review.seal && review.source?.id) {
        tellSaved(review.source.id, review.named === true);
    }
    states[type] = null;
    (state.ways.onSaved ?? state.ways.onBack)(savedId, how.name, how.presetId !== "");
    return savedId;
}

/**
 * See What Changed: the review of the newer version of the saved preset a builder shows.
 *
 * @param {Builder} type
 * @param {ReviewWays} ways
 * @returns {Promise<void>}
 */
export async function openUpdateReview(type, ways) {
    const field = document.getElementById(type + "-builder-preset-id");
    const presetId = field instanceof HTMLInputElement ? field.value.trim() : "";
    if (presetId === "") {
        return;
    }
    waitForPresetReview(type, "Reading the newer version…", "online", ways);
    states[type] = {...(states[type] ?? {}), mode: "update"};
    const result = await requestJson("/ui/media/presets/online/update", {form: {type, preset_id: presetId}, headers: {"HX-Request": "true"}});
    if (!presetReviewIsOpen(type) || states[type]?.mode !== "update") {
        return;
    }
    const data = result.data?.data;
    if (result.ok && data) {
        states[type] = {phase: "ready", mode: "update", review: data, from: "online", ways, message: "", retry: null, isSaving: false};
        drawReview(type);
        return;
    }
    showPresetReviewProblem(type, result.message || "The newer version could not be read.", result.data?.passing === false ? null : () => void openUpdateReview(type, ways));
    states[type] = {...(states[type] ?? {}), mode: "update"};
}

/**
 * What a save sends of where the preset came from. The website's word for it carries this install's seal,
 * and a file's carries the config it was read as, so an edit before the save is said to be one.
 *
 * @param {Review} review
 * @returns {Record<string, string>}
 */
export function sourceFields(review) {
    if (!review.source) {
        return {};
    }
    const source = JSON.stringify(review.source);
    return review.seal
        ? {source_json: source, source_fingerprint: String(review.fingerprint ?? ""), source_seal: review.seal}
        : {source_json: source, source_config: JSON.stringify(review.config ?? null)};
}

/**
 * Has the server tell the website that a preset was saved. Nobody waits for it.
 * @param {string} id
 * @param {boolean} isNamed whether the person named it by its link or sent it
 */
function tellSaved(id, isNamed) {
    const form = isNamed ? {id, named: "1"} : {id};
    void requestJson("/ui/media/presets/online/saved", {form, headers: {"HX-Request": "true"}, keepalive: true});
}

// Drawing.

/** @param {Builder} type */
function drawReview(type) {
    const region = document.getElementById(type + "-builder-review");
    const state = states[type];
    if (!region || !state) {
        return;
    }
    setInlineStatus(document.getElementById(type + "-builder-review-status"), "");
    region.classList.remove("preset-review--even", "preset-review--one");
    if (state.phase === "waiting") {
        region.innerHTML = `<div class="preset-review-loading">${loadingStateHtml(state.message)}</div>`;
    } else if (state.phase === "problem") {
        region.classList.add("preset-review--one");
        region.innerHTML = '<div class="preset-review-col"><div class="preset-review-problem">'
            + calloutHtml(state.message, {tone: "danger", icon: "error-alert"})
            + (state.retry ? '<button class="btn btn--secondary btn--sm" type="button" data-recheck="preset-review" data-action="builder.review-retry"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Try Again</button>' : "")
            + "</div></div>";
    } else if (state.review && state.mode === "update") {
        region.classList.add("preset-review--even");
        region.innerHTML = updateHtml(type, state.review);
    } else if (state.review) {
        region.innerHTML = `<div class="preset-review-col">${nameHtml(type, state.review)}${noticeHtml(type, state.review)}${whatItDoesHtml(type, state.review)}</div>`
            + `<div class="preset-review-col">${whereHtml(type, state.review, state.from)}${sendsHtml(type, state.review, state.from)}</div>`;
    }
    drawActions(type);
}

/** Draws Save, which waits for a preset that can be saved. @param {Builder} type */
function drawActions(type) {
    const holder = document.getElementById(type + "-builder-review-actions");
    const state = states[type];
    if (!holder) {
        return;
    }
    const canSave = state?.phase === "ready" && state.review !== null && state.review.refused === "" && !state.isSaving;
    const off = canSave ? "" : " disabled";
    holder.innerHTML = state?.mode === "update"
        ? `<button class="btn btn--secondary" type="button" id="${type}-builder-review-save-new" data-action="builder.review-save"${off}>Save as a New Preset</button>`
            + `<button class="btn btn--primary" type="button" id="${type}-builder-review-update" data-action="builder.review-update"${off}>${iconHtml("update-preset", "button-icon")}Update</button>`
        : `<button class="btn btn--primary" type="button" id="${type}-builder-review-save" data-action="builder.review-save"${off}>${iconHtml("save", "button-icon")}Save</button>`;
}

/**
 * The review of a newer version: what changes, the author's note, whether the person changed the preset
 * since, and the whole of the newer version.
 * @param {Builder} type
 * @param {UpdateReview} review
 */
function updateHtml(type, review) {
    const to = Number(review.source?.number ?? 0);
    const name = String(review.preset_name || review.entry?.name || "");
    const age = versionAge(String(review.updated ?? ""));
    const by = [review.source?.author ?? "", age].filter((part) => part !== "").join(", ");
    const lead = by + (review.note ? `: “${review.note}”` : ".");
    const mine = review.mine_changed
        ? `<div>${calloutHtml(`You changed this preset after you saved it. Update replaces your changes. Save as a New Preset keeps yours and adds version ${to} beside it.`, {tone: "warning", icon: "status-warning"})}</div>`
        : "";
    const changes = review.changes ?? [];
    const listed = changes.length === 0
        ? `<p class="preset-review-lead">${escapeHtml("Nothing a builder shows changes. The new version may say something else about itself.")}</p>`
        : `<ol class="preset-review-lines">${changes.map(changeHtml).join("")}</ol>`;
    const whole = review.words
        ? `<div><h4>${escapeHtml(`Version ${to} in Full`)}</h4><p class="preset-review-lead">${escapeHtml(review.words.lead)}</p>${linesHtml(type, review.config, review.words.lines)}</div>`
        : "";

    return '<div class="preset-review-col">'
        + `<div><h4>${escapeHtml(`${name}, version ${review.from_number ?? ""} to version ${to}`)}</h4><p class="preset-review-lead">${escapeHtml(lead)}</p></div>`
        + mine + noticeHtml(type, review)
        + `<div><h4>What Changes</h4>${listed}</div>`
        + `<p class="preset-review-aside">${iconHtml("status-info")}<span>${escapeHtml("The daily list says when a newer version exists, so no request is made to find out. Nothing updates by itself.")}</span></p>`
        + `</div><div class="preset-review-col">${whole}</div>`;
}

/** @param {ReviewChange} change */
function changeHtml(change) {
    const label = {added: "Added", changed: "Changed", removed: "Removed"}[change.change];
    const tone = {added: "preset-review-change--added", changed: "preset-review-change--changed", removed: "preset-review-change--removed"}[change.change];
    const said = change.change === "changed"
        ? `${escapeHtml(change.text)}${change.text === "" ? "" : ": "}<del>${escapeHtml(change.before)}</del> <ins>${escapeHtml(change.after)}</ins>`
        : change.change === "removed" ? `<del>${escapeHtml(change.text)}</del>` : `<ins>${escapeHtml(change.text)}</ins>`;
    return `<li><span class="preset-review-change ${tone}">${label}</span><span>${said}</span></li>`;
}

/**
 * The name the preset is saved by, one the person's other presets do not take.
 * @param {Builder} type
 * @param {Review} review
 */
function nameHtml(type, review) {
    const wanted = String(review.entry?.name || review.name || "Imported " + ONE[type]);
    const name = uniquePresetDraftName(wanted, appState[type + "Presets"] ?? []);
    const help = name === wanted
        ? `Saved as one of your ${PRESETS[type]}. It never changes by itself.`
        : `You have a ${ONE[type]} named “${wanted}”, so this one is saved as “${isolate(name)}”. It never changes by itself.`;
    const id = type + "-builder-review-name";

    return `<div class="preset-review-name"><label for="${id}">Name</label>`
        + `<input id="${id}" class="control" type="text" autocomplete="off" maxlength="100" value="${escapeHtml(name)}"${review.refused === "" ? "" : " disabled"}>`
        + `<span class="preset-review-help">${escapeHtml(help)}</span></div>`;
}

/**
 * Why the preset cannot be imported, or what this version leaves out of it.
 * @param {Builder} type
 * @param {Review} review
 */
function noticeHtml(type, review) {
    if (review.refused !== "") {
        return `<div>${calloutHtml(`This ${ONE[type]} cannot be imported. ${review.refused}`, {tone: "danger", icon: "error-alert"})}</div>`;
    }
    if (review.notes.length === 0) {
        return "";
    }
    const count = review.notes.length;
    const lead = count === 1 ? "1 part of this preset is left out by this version." : `${count} parts of this preset are left out by this version.`;
    return `<div>${calloutHtml([lead, review.made_with, ...review.notes].filter((part) => part !== "").join(" "), {tone: "warning", icon: "status-warning"})}</div>`;
}

/**
 * What the preset does, line by line, with a style's look drawn before its words.
 * @param {Builder} type
 * @param {Review} review
 */
function whatItDoesHtml(type, review) {
    if (review.refused !== "" || !review.words) {
        return `<div><h4>What It Does</h4><p class="preset-review-lead">${escapeHtml("Nothing of it is shown, because this version cannot read all of it.")}</p></div>`;
    }
    return `<div><h4>What It Does</h4><p class="preset-review-lead">${escapeHtml(review.words.lead)}</p>${linesHtml(type, review.config, review.words.lines)}</div>`;
}

/**
 * The lines of what a preset does. A style's line starts with how the table draws it.
 *
 * @param {Builder} type
 * @param {*} config
 * @param {Array<{text: string, join: string}>} lines
 * @returns {string}
 */
export function linesHtml(type, config, lines) {
    if (lines.length === 0) {
        return "";
    }
    const styles = type === "style" && Array.isArray(config?.styles) ? config.styles.filter((/** @type {*} */ style) => style?.enabled !== false) : [];
    const items = lines.map((line, index) => {
        const style = styles[index];
        const shown = String((Array.isArray(style?.values) ? style.values[0] : "") ?? "").trim();
        const sample = style ? `<span class="preset-review-sample">${sbRenderStyleDecorationPreview(sbNormalizeStyle(style), shown === "" ? "Value" : shown)}</span>` : "";
        const join = line.join === "" ? "" : `<span class="preset-review-end">${escapeHtml(line.join)}</span>`;
        return `<li>${sample}<span>${escapeHtml(line.text)}</span>${join}</li>`;
    });
    return `<ol class="preset-review-lines">${items.join("")}</ol>`;
}

/**
 * Where the preset comes from, as the website or the file says, and that the preset keeps it.
 * @param {Builder} type
 * @param {Review} review
 * @param {ReviewFrom} from
 */
function whereHtml(type, review, from) {
    const source = review.source;
    const name = review.entry?.name || review.name || "";
    let said;
    if (from !== "file" && source) {
        said = [name, `version ${source.number}`, source.author === "" ? "" : `by ${source.author}`, source.license === "" ? "" : `under ${source.license}`, `from ${ONLINE_PRESET_HOST}`].filter((part) => part !== "").join(", ") + ".";
    } else if (source) {
        said = `The file says it is by “${source.author}”` + (source.license === "" ? "" : `, under “${source.license}”`) + ". Nothing checked it.";
    } else {
        said = `The file names no author, as a ${ONE[type]} made in Tabularr and exported does not.`;
    }
    const link = source && /^[0-9a-f]{8}$/.test(String(source.id))
        ? `<p><a class="reference-link" href="${escapeHtml(onlinePresetUrl(String(source.id), name))}" target="_blank" rel="noopener noreferrer">View on ${ONLINE_PRESET_HOST}</a></p>`
        : "";
    const keeps = source ? `<p>The preset keeps this, so ${optionNameHtml("Export")} gives it back, and the builder links to its page.</p>` : "";
    // A preset that lost a part says what made it in the notice above.
    const maker = review.notes.length === 0 && review.made_with !== "" ? `<p>${escapeHtml(review.made_with)}</p>` : "";

    return `<div class="card card--sm preset-review-note"><h5>Where It Comes From</h5><p>${escapeHtml(said)}</p>${maker}${keeps}${link}</div>`;
}

/**
 * What a save sends, which is nothing for a file.
 * @param {Builder} type
 * @param {Review} review
 * @param {ReviewFrom} from
 */
function sendsHtml(type, review, from) {
    let said = "Nothing. The file was read on this server, and saving it asks no website.";
    if (review.refused !== "") {
        said = "Nothing, because a preset this version cannot read is not saved.";
    } else if (from !== "file" && review.seal && review.source?.id) {
        said = `Save tells ${ONLINE_PRESET_HOST} once that this preset was saved, which counts one save there. Nothing names you or this server.`;
    } else if (from !== "file") {
        said = `Nothing. This server could not mark the preset as ${ONLINE_PRESET_HOST}’s, so it is saved as a file’s.`;
    }
    return `<div class="card card--sm preset-review-note"><h5>What Saving Sends</h5><p>${escapeHtml(said)}</p></div>`;
}
