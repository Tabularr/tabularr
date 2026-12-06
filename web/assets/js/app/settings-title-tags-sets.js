/**
 * The Tag Sets view of the Title Tags page: the preset browser of tag sets, the review before anything
 * is saved, Import from File, and Export Tag Set.
 *
 * `app/preset-browser` draws the sets, Tabularr's own and people's, as the builders' Templates view does.
 * The server reads and checks every set before any of it is shown, and again when it is added, so what
 * comes back was checked, and every text in it is still set as text here.
 */
import {escapeHtml, nameHtml} from "app/core";
import {importTooLarge, mostBytesOf, textBytes} from "app/import-limit";
import {calloutHtml} from "app/callout";
import {copyText} from "app/clipboard";
import {countText, formatCount} from "app/count-formatter";
import {emptyLineHtml} from "app/empty-state";
import {iconHtml} from "app/icons";
import {setInlineStatus} from "app/inline-status";
import {requestJson} from "app/json-request";
import {
    buildTagPicker,
    closeDialog,
    loadDialogOptions,
    openDialog,
    pickerOn,
    setDialogMessage,
} from "app/settings-title-tags-dialogs";
import {tagChipHtml} from "app/tag-chip";
import {ONLINE_PRESET_HOST} from "app/online-preset-link";
import {drawBrowser, openPresetFile} from "app/preset-browser";
import {setTagsTableHtml} from "app/preset-browser-details";
import {fetchPresetTemplates, setTagSetImport} from "app/templates";

/**
 * @typedef {{id: string, name: string, category: string, description: string, keywords: string[]}} SetEntry
 * @typedef {{key: string, name: string, color: string, icon: string, here: boolean}} PlannedGroup
 * @typedef {{key: string, label: string, description: string, color: string, icon: string, group: string, media_panel: boolean, taken: {label: string, color: string, icon: string, archived: boolean}|null, rename: string}} PlannedTag
 * @typedef {{name: string, saved_as: string, description: string, tags: string[], when: string, mode: string}} PlannedRule
 * @typedef {{name: string, groups: PlannedGroup[], tags: PlannedTag[], rules: PlannedRule[], taken: number}} Plan
 * @typedef {{source: string, entry: Partial<SetEntry>, json: string, refused: string, made_with: string, maker: string, plan: Plan|null}} SetPreview
 * @typedef {{status: "loading"|"ready"|"failed", data: SetPreview|null, message: string, passing: boolean}} PreviewState
 * @typedef {"file"|"online"|"sent"} SetOrigin
 */

/** What the review says of where a set read as a file came from. */
const ORIGINS = Object.freeze({
    file: "A file you loaded or pasted.",
    online: `It comes from ${ONLINE_PRESET_HOST}.`,
    sent: `You sent it from ${ONLINE_PRESET_HOST}.`,
});

/** @returns {{asking: boolean}} */
function freshState() {
    return {asking: false};
}

let state = freshState();

/** Forgets what the page read, for a test. */
export function resetTagSets() {
    state = freshState();
}

/** @param {string} id @returns {HTMLElement|null} */
function el(id) {
    return document.getElementById(id);
}

/** @param {string} id @param {string} text */
function setText(id, text) {
    const element = el(id);
    if (element) {
        element.textContent = text;
    }
}

/**
 * Starts the view once its pane is on the page: the included sets read, and the browser drawn.
 * @returns {boolean} whether the pane is the Tag Sets view
 */
export function initTagSetsPane() {
    const root = el("ttag-sets");
    if (!root || root.dataset.ready === "1") {
        return root !== null;
    }
    root.dataset.ready = "1";
    setTagSetImport(importSet);
    drawBrowser("tag_set");
    void fetchPresetTemplates("tag_set").then(() => drawBrowser("tag_set"));

    return true;
}

/**
 * Import… on a set opens its review, which names what it adds and asks about each name taken here.
 * A person's set is read from the text the browser was given, and one of Tabularr's own by its id.
 * @param {"included"|"online"} origin
 * @param {string} id
 * @returns {Promise<void>}
 */
export async function importSet(origin, id) {
    const status = el("tag_set-builder-templates-status");
    if (state.asking) {
        return;
    }
    const form = origin === "online" ? {source: "file", set_json: openPresetFile("tag_set")} : {source: "included", id};
    if (origin === "online" && form.set_json === "") {
        setInlineStatus(status, "The tag set is still being read.", {tone: "error"});
        return;
    }
    state.asking = true;
    setInlineStatus(status, "");
    const result = await requestJson("/ui/tags/sets/preview", {form, headers: {"HX-Request": "true"}});
    state.asking = false;
    const data = /** @type {SetPreview|null} */ (result.data?.data ?? null);
    if (!result.ok || data === null) {
        setInlineStatus(status, result.message || "The tag set could not be read.", {tone: "error"});
        return;
    }
    if (data.refused !== "" || data.plan === null) {
        setInlineStatus(status, (data.refused || "The tag set could not be read.") + " It cannot be imported.", {tone: "error"});
        return;
    }
    openReview(data, origin === "online" ? "online" : "file");
}


/**
 * One tag of a set as a chip, with what the review needs to say of it.
 * @param {PlannedTag} tag
 * @returns {string}
 */
function chipHtml(tag) {
    return tagChipHtml({label: tag.label, color: tag.color, icon: tag.icon, tooltip: tag.description || ""});
}

/**
 * What a set adds: its tags by group, and its rules with the tags they give.
 * @param {Plan} plan
 * @returns {string}
 */
export function contentsHtml(plan) {
    /** @type {Map<string, PlannedTag[]>} */
    const byGroup = new Map();
    for (const tag of plan.tags) {
        const group = tag.group || "No group";
        byGroup.set(group, [...(byGroup.get(group) || []), tag]);
    }
    const tagsHtml = [...byGroup].map(([group, tags]) => `<div class="ttag-sets-group"><span class="ttag-sets-group-name">${escapeHtml(group)}</span>`
        + `<div class="ttag-sets-chips">${tags.map((tag) => chipHtml(tag)
            + (tag.taken ? '<span class="ttag-sets-mark">Here already</span>' : "")
            + (tag.media_panel ? "" : '<span class="ttag-sets-mark">Hidden in Media Panel</span>')).join("")}</div></div>`).join("");
    const labels = new Map(plan.tags.map((tag) => [tag.key, tag]));
    const rulesHtml = plan.rules.map((rule) => `<li class="ttag-sets-rule"><div class="ttag-sets-rule-head"><strong>${nameHtml(rule.name)}</strong>`
        + `<span class="ttag-sets-chips">${rule.tags.map((key) => labels.has(key) ? chipHtml(/** @type {PlannedTag} */ (labels.get(key))) : "").join("")}</span></div>`
        + (rule.description ? `<p>${escapeHtml(rule.description)}</p>` : "")
        + `<p class="ttag-sets-when">${escapeHtml(rule.when)}</p><p class="ttag-sets-mode">${escapeHtml(rule.mode)}</p></li>`).join("");

    return `<section class="ttag-sets-section"><h4>${escapeHtml(countText(plan.tags.length, "Tag", "Tags"))}</h4>${tagsHtml}</section>`
        + (plan.rules.length === 0 ? "" : `<section class="ttag-sets-section"><h4>${escapeHtml(countText(plan.rules.length, "Rule", "Rules"))}, Each Off</h4><ol class="ttag-sets-rules">${rulesHtml}</ol></section>`);
}

// The review.

/**
 * Opens the review of a set, which asks for Use Yours or Rename for each name taken here.
 * @param {SetPreview} preview
 * @param {SetOrigin} [from] where a set read as a file came from
 */
export function openReview(preview, from = "file") {
    if (!preview.plan) {
        return;
    }
    const json = el("ttag-set-review-json");
    if (json instanceof HTMLInputElement) {
        json.value = preview.json;
    }
    const body = el("ttag-set-review");
    if (body) {
        body.innerHTML = reviewHtml(preview, from);
    }
    writeChoices();
    openDialog("ttag-set-review-modal");
}

/**
 * The review of a set, a confirmation of what Add Tag Set does: the counts of what arrives, the choice
 * for each name a tag here has already, each tag on a row as the set's Its Tags tab draws it, with
 * its group and the rule that gives it, and where the set comes from. Every text the set holds is set
 * as text, because a set read from a file was written by a stranger.
 *
 * @param {SetPreview} preview
 * @param {SetOrigin} [from] where a set read as a file came from
 * @returns {string}
 */
export function reviewHtml(preview, from = "file") {
    const plan = /** @type {Plan} */ (preview.plan);
    const taken = plan.tags.filter((tag) => tag.taken !== null);
    const origin = preview.source === "included" ? "It comes with Tabularr." : ORIGINS[from];
    const where = [origin, preview.made_with, "Once added, its tags and rules are your own, and nothing updates them."].filter((part) => part !== "").join(" ");

    return countsHtml(plan, taken.length)
        + "<p class=\"ttag-set-review-lead\">Nothing is saved yet. Each rule tags nothing until you turn it on, and a tag reaches Sonarr, Radarr, or Lidarr only once you link it to one.</p>"
        + (taken.length === 0 ? "" : `<section class="ttag-sets-section"><h4>${escapeHtml(countText(taken.length, "Name", "Names"))} Already Here</h4>${taken.map(takenHtml).join("")}</section>`)
        + `<section class="ttag-sets-section ttag-set-review-tags"><h4>Its Tags</h4>${tagRowsHtml(plan)}</section>`
        + `<p class="preset-review-aside">${iconHtml("status-info")}<span>${escapeHtml(where)}</span></p>`;
}

/**
 * The counts of what the set brings, as stat tiles: its new tags, its new groups, its rules, which
 * each arrive turned off, and the names a tag here has already, which ask for a choice below.
 *
 * @param {Plan} plan
 * @param {number} taken
 * @returns {string}
 */
function countsHtml(plan, taken) {
    const tile = (/** @type {string} */ label, /** @type {number} */ count, warning = false) => `<div class="stat-tile${warning ? " stat-tile--warning" : ""}">`
        + `<dt class="stat-tile__label">${escapeHtml(label)}</dt><dd class="stat-tile__value">${escapeHtml(formatCount(count))}</dd></div>`;

    return "<dl class=\"ttag-set-review-counts\">"
        + tile("New Tags", plan.tags.length - taken)
        + tile("New Groups", plan.groups.filter((group) => !group.here).length)
        + tile("Rules, Each Off", plan.rules.length)
        + (taken === 0 ? "" : tile("Names Already Here", taken, true))
        + "</dl>";
}

/**
 * The choice for a name a tag here has already: Use Yours, first, or Rename.
 *
 * @param {PlannedTag} tag
 * @returns {string}
 */
function takenHtml(tag) {
    const here = /** @type {{label: string, color: string, icon: string, archived: boolean}} */ (tag.taken);
    const name = "ttag-set-choice-" + tag.key;
    return `<fieldset class="ttag-set-taken" data-ttag-set-choice="${escapeHtml(tag.key)}"><legend>${chipHtml(tag)}<span>is the name of a tag here${here.archived ? ", which is archived" : ""}.</span></legend>`
        + `<div class="ttag-set-taken-choice"><label><input type="radio" name="${escapeHtml(name)}" value="yours" checked> <b>Use Yours</b></label>`
        + `<span class="ttag-set-taken-note">${tagChipHtml({label: here.label, color: here.color, icon: here.icon})} keeps its own looks, and the set’s rules give it.</span></div>`
        + `<div class="ttag-set-taken-choice"><label><input type="radio" name="${escapeHtml(name)}" value="rename"> <b>Rename</b></label>`
        + `<input class="control control--sm" type="text" maxlength="80" autocomplete="off" aria-label="New name for ${escapeHtml(tag.label)}" value="${escapeHtml(tag.rename)}" data-ttag-set-rename></div></fieldset>`;
}

/**
 * Each tag of the set on a row, as the Its Tags tab of the set draws it: its chip, its group, marked
 * New when the set brings the group, and each rule that gives it, with the name a rule is saved
 * under when a rule here has its name.
 *
 * @param {Plan} plan
 * @returns {string}
 */
function tagRowsHtml(plan) {
    const newGroups = new Set(plan.groups.filter((group) => !group.here).map((group) => group.name));
    return setTagsTableHtml(plan.tags.map((tag) => ({
        label: tag.label, color: tag.color, icon: tag.icon, description: tag.description, group: tag.group, groupNew: newGroups.has(tag.group),
        rules: plan.rules.filter((rule) => rule.tags.includes(tag.key)).map((rule) => ({
            name: rule.name, when: rule.when, note: rule.saved_as === rule.name ? "" : `Saved as ${rule.saved_as}, because a rule here has its name.`,
        })),
    })));
}

/** Writes each taken name's choice into the form, as `{key: {choice, label}}`. */
export function writeChoices() {
    /** @type {Record<string, {choice: string, label?: string}>} */
    const choices = {};
    for (const fieldset of document.querySelectorAll("[data-ttag-set-choice]")) {
        if (!(fieldset instanceof HTMLElement)) {
            continue;
        }
        const key = fieldset.dataset.ttagSetChoice || "";
        const picked = fieldset.querySelector('input[type="radio"]:checked');
        const choice = picked instanceof HTMLInputElement ? picked.value : "yours";
        const rename = fieldset.querySelector("[data-ttag-set-rename]");
        choices[key] = choice === "rename" ? {choice, label: rename instanceof HTMLInputElement ? rename.value : ""} : {choice};
    }
    const field = el("ttag-set-review-choices");
    if (field instanceof HTMLInputElement) {
        field.value = JSON.stringify(choices);
    }
}

// Import from File.

export function openFromFile() {
    const area = el("ttag-set-file-json");
    if (area instanceof HTMLTextAreaElement) {
        area.value = "";
    }
    setText("ttag-set-file-name", "");
    openDialog("ttag-set-file-modal");
}

/**
 * Why a set of this many bytes is too large, or "" when it is not. The dialog carries the limit
 * the server reads, `TagSetFile::MOST_BYTES`.
 *
 * @param {number} bytes
 * @param {string} what what is named, such as the file's name
 */
function tooLarge(bytes, what) {
    return importTooLarge(bytes, mostBytesOf(el("ttag-set-file-modal")), what, "a tag set");
}

/** Reads the pasted or loaded set, and opens its review when the server takes it. */
export async function reviewFromFile() {
    const modal = el("ttag-set-file-modal");
    const area = el("ttag-set-file-json");
    const text = area instanceof HTMLTextAreaElement ? area.value.trim() : "";
    if (text === "") {
        setDialogMessage(modal, "Paste a tag set or load one from a file.", "error");
        return;
    }
    const refused = tooLarge(textBytes(text), "The tag set");
    if (refused !== "") {
        setDialogMessage(modal, refused, "error");
        return;
    }
    setDialogMessage(modal, "Reading the tag set…");
    const result = await requestJson("/ui/tags/sets/preview", {form: {source: "file", set_json: text}, headers: {"HX-Request": "true"}});
    const data = result.data?.data;
    if (!result.ok || !data) {
        setDialogMessage(modal, result.message || "The tag set could not be read.", "error");
        return;
    }
    if (data.refused !== "" || !data.plan) {
        setDialogMessage(modal, data.refused + " It cannot be imported.", "error");
        return;
    }
    if (modal) {
        closeDialog(modal);
    }
    openReview(data);
}

/**
 * Loads the picked file into the box. A file past the limit is refused by its size and never read,
 * because a box of tens of megabytes stops the tab.
 *
 * @param {HTMLInputElement} picker
 */
function loadFile(picker) {
    const file = picker.files && picker.files[0];
    if (!file) {
        return;
    }
    const refused = tooLarge(file.size, file.name);
    if (refused !== "") {
        setText("ttag-set-file-name", "");
        setDialogMessage(el("ttag-set-file-modal"), refused, "error");
        picker.value = "";
        return;
    }
    setDialogMessage(el("ttag-set-file-modal"), "");
    file.text().then((text) => {
        const area = el("ttag-set-file-json");
        if (area instanceof HTMLTextAreaElement) {
            area.value = text;
        }
        setText("ttag-set-file-name", "Loaded " + file.name + ".");
    }, () => setText("ttag-set-file-name", "Could not read " + file.name + ".")).finally(() => {
        picker.value = "";
    });
}

// Export Tag Set.

let exportRequest = 0;

/** Said when Share, Copy to Clipboard, or Download File is pressed with nothing written to export. */
export const NOTHING_PICKED = "Pick at least one tag or rule.";

/** @returns {string[]} the ids of the rules checked in Export Tag Set */
function pickedRules() {
    return [...document.querySelectorAll("#ttag-set-export-rules input:checked")].map((input) => /** @type {HTMLInputElement} */ (input).value);
}

/** @returns {string[]} the ids of the tags picked in Export Tag Set */
function pickedTags() {
    return (pickerOn("ttag-set-export-tags")?.getSelected() || []).map(String);
}

/** @returns {string} the query of what Export Tag Set writes */
function exportQuery() {
    const name = el("ttag-set-export-name");

    return "?" + new URLSearchParams({name: name instanceof HTMLInputElement ? name.value : "", tag_ids: pickedTags().join(","), rule_ids: pickedRules().join(",")}).toString();
}

/**
 * Shows a note above the JSON, or hides the place when there is none. Notes say what was left
 * out of the set and why, so they sit beside what is picked rather than beside the buttons.
 *
 * @param {string} html the callout's markup, or "" for no note
 */
function showExportNote(html) {
    const notes = el("ttag-set-export-notes");
    if (notes) {
        notes.innerHTML = html;
        notes.hidden = html === "";
    }
}

/**
 * Turns the three buttons of Export Tag Set on or off.
 * @param {boolean} on
 */
function setExportButtons(on) {
    for (const button of document.querySelectorAll("#ttag-set-export-modal .modal-footer button")) {
        /** @type {HTMLButtonElement} */ (button).disabled = !on;
    }
}

/**
 * Tells the person to pick something when they press a button of Export Tag Set before a set is
 * written, and says nothing when one is.
 *
 * @returns {boolean} whether a set is written to export
 */
export function exportReady() {
    const output = el("ttag-set-export-json");
    if (output instanceof HTMLTextAreaElement && output.value.trim() !== "") {
        return true;
    }
    setDialogMessage(el("ttag-set-export-modal"), NOTHING_PICKED, "error");

    return false;
}

/**
 * Writes the set of what is picked, and shows it with what was left out. With nothing picked it
 * asks nothing and says nothing, because the person has not tried to export yet.
 */
export async function refreshExport() {
    const modal = el("ttag-set-export-modal");
    const output = el("ttag-set-export-json");
    if (!(output instanceof HTMLTextAreaElement)) {
        return;
    }
    const request = ++exportRequest;
    setDialogMessage(modal, "");
    if (pickedRules().length === 0 && pickedTags().length === 0) {
        output.value = "";
        showExportNote("");
        return;
    }
    const result = await requestJson("/ui/tags/sets/export" + exportQuery(), {headers: {Accept: "application/json"}});
    if (request !== exportRequest) {
        return;
    }
    const data = result.data?.data;
    if (!result.ok || !data) {
        output.value = "";
        showExportNote(calloutHtml(escapeHtml(result.message || "The tag set could not be written."), {tone: "warning", small: true, markup: true}));
        return;
    }
    output.value = JSON.stringify(data.file, null, 2);
    const left = Array.isArray(data.notes) ? data.notes : [];
    showExportNote(left.length === 0 ? "" : calloutHtml(left.map((note) => escapeHtml(String(note))).join("<br>"), {tone: "warning", small: true, markup: true}));
}

/**
 * The note of a server with no rule and no tag, which has nothing to put in a set until the
 * person makes a tag or a rule, or brings in Starter Rules.
 */
const NOTHING_TO_EXPORT = "This server has no Auto Tagging rule and no tag to export yet. Close this dialog and press New Tag in the All tags view of this page, or open the Auto Tagging view and press New Rule, or Starter Rules to bring in ready-made rules, and then export them here.";

export async function openExport() {
    const modal = openDialog("ttag-set-export-modal");
    setExportButtons(true);
    /** @type {any[]} */ let tags = [];
    /** @type {any[]} */ let listed = [];
    try {
        const [options, rules] = await Promise.all([loadDialogOptions(), requestJson("/ui/tags/sets/rules", {headers: {Accept: "application/json"}})]);
        tags = options.tags.filter((/** @type {any} */ tag) => !tag.archived);
        buildTagPicker("ttag-set-export-tags", "export_set_tag_ids[]", options.tags, {selected: [], includeArchived: false, onChange: () => void refreshExport()});
        const host = el("ttag-set-export-rules");
        listed = Array.isArray(rules.data?.data) ? rules.data.data : [];
        if (host) {
            host.innerHTML = listed.length === 0 ? emptyLineHtml("No rule yet.") : listed.map((rule) => `<label class="ttag-set-export-rule"><input type="checkbox" value="${escapeHtml(String(rule.id))}" checked> <span>${nameHtml(String(rule.name))}</span></label>`).join("");
        }
    } catch (error) {
        setDialogMessage(modal, error instanceof Error ? error.message : "Could not load the tags and rules.", "error");
        return;
    }
    if (listed.length === 0 && tags.length === 0) {
        const output = el("ttag-set-export-json");
        if (output instanceof HTMLTextAreaElement) {
            output.value = "";
        }
        setDialogMessage(modal, "");
        showExportNote(calloutHtml(escapeHtml(NOTHING_TO_EXPORT), {tone: "info", small: true, markup: true}));
        setExportButtons(false);
        return;
    }
    await refreshExport();
}

// Wiring.

/** Binds the view, the review, Import from File, and Export Tag Set, once, as delegated handlers. */
export function initTitleTagSets() {
    initTagSetsPane();
    if (document.body.dataset.ttagSetsBound === "1") {
        return;
    }
    document.body.dataset.ttagSetsBound = "1";
    document.body.addEventListener("htmx:afterSettle", () => void initTagSetsPane());
    document.body.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (target?.closest("[data-ttag-set-from-file]")) {
            openFromFile();
        } else if (target?.closest("#ttag-set-file-choose")) {
            el("ttag-set-file-input")?.click();
        } else if (target?.closest("#ttag-set-file-review")) {
            void reviewFromFile();
        } else if (target?.closest("[data-ttag-set-export]")) {
            void openExport();
        } else if (target?.closest("#ttag-set-export-copy")) {
            const output = el("ttag-set-export-json");
            if (exportReady() && output instanceof HTMLTextAreaElement) {
                void copyText(output.value).then((ok) => setDialogMessage(el("ttag-set-export-modal"), ok ? "Copied to the clipboard." : "Could not copy. Select the text and copy it by hand.", ok ? "success" : "error"));
            }
        } else if (target?.closest("#ttag-set-export-download")) {
            if (exportReady()) {
                window.location.href = "/ui/tags/sets/export" + exportQuery() + "&download=1";
            }
        }
    });
    document.body.addEventListener("input", (event) => {
        const target = event.target;
        if (target instanceof HTMLInputElement && target.matches("[data-ttag-set-rename]")) {
            const fieldset = target.closest("[data-ttag-set-choice]");
            const rename = fieldset?.querySelector('input[value="rename"]');
            if (rename instanceof HTMLInputElement) {
                rename.checked = true;
            }
            writeChoices();
        } else if (target instanceof HTMLInputElement && target.id === "ttag-set-export-name") {
            void refreshExport();
        }
    });
    document.body.addEventListener("change", (event) => {
        const target = event.target;
        if (target instanceof HTMLInputElement && target.closest("[data-ttag-set-choice]")) {
            writeChoices();
        } else if (target instanceof HTMLInputElement && target.id === "ttag-set-file-input") {
            loadFile(target);
        } else if (target instanceof HTMLInputElement && target.closest("#ttag-set-export-rules")) {
            void refreshExport();
        }
    });
}
