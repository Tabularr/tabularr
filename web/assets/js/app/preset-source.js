/**
 * Where the preset in a builder came from: the line that says it, and what a save or an export sends of it.
 *
 * A preset from Online has the website's word for it. A file's is only what the file says, so its line
 * reads differently. A license can ask for both the author and whether the preset was changed.
 *
 * A saved preset from the website links to its rating there, and says when its author published a newer
 * version. The daily list says which version is the latest, so that asks the website nothing of its own.
 */
import {appState} from "app/state";
import {badgeHtml} from "app/badge";
import {iconHtml} from "app/icons";
import {requestJson} from "app/json-request";
import {ONLINE_PRESET_HOST, onlinePresetLink} from "app/online-preset-link";

/** The author the website gives Tabularr's own presets, which a person's preset never has, because theirs ends in "on GitHub". */
const OWN_AUTHOR = "Tabularr";

/**
 * @typedef {"column"|"filter"|"style"} Builder
 * @typedef {{id: string, author: string, license: string, number: number, changed: boolean, origin?: string}} PresetSource
 * @typedef {{source?: PresetSource|null, config?: *, templateId?: string}} DraftSource where a draft came from: a file, with what was read of it, or a template
 */

/** @type {Record<string, DraftSource|null>} */
const drafts = {column: null, filter: null, style: null};

/**
 * The latest version of each preset the daily list holds, by builder, asked for once a page. Null is not
 * asked yet, and "asking" is on its way.
 * @type {Record<string, Record<string, {number: number, updated: string, note: string}>|"asking"|null>}
 */
const versions = {column: null, filter: null, style: null};

/** Forgets the versions a page read, for a test and after the list is read again. */
export function forgetPresetVersions() {
    versions.column = null;
    versions.filter = null;
    versions.style = null;
}

/** @param {Builder} builder */
async function askVersions(builder) {
    versions[builder] = "asking";
    const result = await requestJson("/ui/media/presets/online/newer", {form: {type: builder}, headers: {"HX-Request": "true"}});
    const listed = result.data?.data?.versions;
    versions[builder] = result.ok && listed && typeof listed === "object" ? listed : {};
    syncPresetSource(builder);
}

/**
 * How long ago a version came out, from the day the website gives.
 * @param {string} day YYYY-MM-DD
 * @param {number} [now]
 * @returns {string}
 */
export function versionAge(day, now = Date.now()) {
    const at = Date.parse(day + "T00:00:00Z");
    if (Number.isNaN(at)) {
        return "";
    }
    const days = Math.max(0, Math.floor((now - at) / 86_400_000));
    return days === 0 ? "today" : days === 1 ? "yesterday" : `${days} days ago`;
}

/**
 * The newer version of a saved preset that the list holds, or null.
 * @param {Builder} builder
 * @param {PresetSource} source
 * @returns {{number: number, updated: string, note: string}|null}
 */
export function newerVersion(builder, source) {
    const listed = versions[builder];
    const latest = listed && listed !== "asking" ? listed[source.id] : undefined;
    return latest && Number(latest.number) > Number(source.number) ? latest : null;
}

/** A file's own words, so that a sentence among them does not read as the app's. @param {string} text */
function quoted(text) {
    return `“${text.replace(/[“”]/g, "\"")}”`;
}

/** The id of the preset a builder edits, or "" for a draft. @param {Builder} builder */
function editedId(builder) {
    const field = document.getElementById(builder + "-builder-preset-id");

    return field instanceof HTMLInputElement ? field.value.trim() : "";
}

/** The preset a builder edits, or undefined for a draft. @param {Builder} builder @returns {*} */
function editedPreset(builder) {
    const id = editedId(builder);

    return id === "" ? undefined : appState[builder + "Presets"]?.find((/** @type {*} */ preset) => String(preset?.id || "") === id);
}

/**
 * Holds where the draft in a builder came from, until it is saved or given up.
 * @param {Builder} builder
 * @param {DraftSource|null} draft
 */
export function holdDraftSource(builder, draft) {
    drafts[builder] = draft;
    syncPresetSource(builder);
}

/** Forgets where a draft came from. @param {Builder} builder */
export function dropDraftSource(builder) {
    drafts[builder] = null;
}

/** @param {Builder} builder @returns {Record<string, string>} */
function draftFields(builder) {
    const draft = drafts[builder];
    if (draft?.source) {
        return {source_json: JSON.stringify(draft.source), source_config: JSON.stringify(draft.config ?? null)};
    }
    return draft?.templateId ? {template_id: draft.templateId} : {};
}

/**
 * What a save sends of where its preset came from. The server knows it of a saved preset that is edited.
 *
 * @param {Builder} builder
 * @param {boolean} [isCopy] whether the save makes a new preset of the open one
 * @returns {Record<string, string>}
 */
export function presetSourceFields(builder, isCopy = false) {
    const id = editedId(builder);
    if (id === "") {
        return draftFields(builder);
    }
    return isCopy ? {source_of: id} : {};
}

/** What an export of the builder's content sends of where it came from. @param {Builder} builder @returns {Record<string, string>} */
export function exportSourceFields(builder) {
    const id = editedId(builder);

    return id === "" ? draftFields(builder) : {preset_id: id};
}

/**
 * Shows the line for the preset or the draft in a builder, or nothing.
 * @param {Builder} builder
 * @returns {void}
 */
export function syncPresetSource(builder) {
    const line = document.getElementById(builder + "-builder-source");
    if (!line) {
        return;
    }
    const source = /** @type {PresetSource|undefined} */ (editedId(builder) === "" ? drafts[builder]?.source ?? undefined : editedPreset(builder)?.source);
    const isShown = source !== undefined && source !== null && source.origin !== "included";
    line.hidden = !isShown;
    line.replaceChildren();
    if (!isShown) {
        return;
    }
    const isOnline = source.origin === "online";
    line.innerHTML = iconHtml(isOnline ? "website" : "import");
    const text = document.createElement("span");
    const link = /^[0-9a-f]{8}$/.test(String(source.id)) ? String(source.id) : "";
    const name = String(editedPreset(builder)?.name ?? "");
    if (isOnline) {
        text.append(source.changed ? "Changed from a preset of " : "From ", onlinePresetLink(link, ONLINE_PRESET_HOST, name),
            ", " + [`by ${source.author}`, `version ${source.number}`, source.license].filter((part) => part !== "").join(", "));
    } else {
        text.append(`The file says it is by ${[source.author, source.license].filter((part) => part !== "").map(quoted).join(", ")}.`, source.changed ? " It was changed." : "");
        if (link !== "") {
            text.append(" ", onlinePresetLink(link, `Look for it on ${ONLINE_PRESET_HOST}`, name));
        }
    }
    line.append(text);
    if (link === "" || editedId(builder) === "") {
        return;
    }
    // I Use This in Tabularr, on the preset's page, opens the stars of a preset saved here. The website rates only
    // the presets people made, so one of Tabularr's own, which the website gives as by Tabularr, has no Rate It.
    if (source.author !== OWN_AUTHOR) {
        const rate = onlinePresetLink(link, "Rate It", name);
        rate.href += "?from=tabularr";
        line.append(" ", rate);
    }
    if (versions[builder] === null) {
        void askVersions(builder);
        return;
    }
    const newer = newerVersion(builder, source);
    if (newer) {
        const age = versionAge(newer.updated);
        const holder = document.createElement("span");
        holder.className = "preset-newer";
        holder.innerHTML = badgeHtml(`Version ${newer.number} is out` + (age === "" ? "" : `, ${age}`), {tone: "accent-highlight", small: true})
            + '<button class="btn btn--link btn--sm" type="button" data-action="builder.see-what-changed">See What Changed</button>';
        line.append(holder);
    }
}
