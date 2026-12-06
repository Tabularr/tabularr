/**
 * Decides whether a filter preset can match no file in the libraries the Libraries menu names,
 * which the warning icon between the filter preset menu and the Libraries menu shows.
 *
 * A preset's rules are AND groups joined by OR, so the preset matches nothing in the libraries
 * when every group holds a condition that matches nothing there. Only these conditions are read,
 * because only they can be judged from the rules alone:
 *
 * - a Library condition with "is", whose libraries share none with the chosen ones,
 * - a Library Folder condition with "is", whose folders all belong to other libraries,
 * - a File Path or Folder Path condition with "is" or "starts with", whose values all lie
 *   outside every folder of the chosen libraries.
 *
 * "contains" and every other operator never decide it, because a folder of a chosen library may
 * hold the text anywhere in its files' paths. The empty table's overlay counts the same filters
 * over all libraries for every other case.
 */

import {normalizeServerPath} from "app/client-paths";
import {joinedList} from "app/list-words";

/**
 * @typedef {{id: number|string, name?: string, root_paths?: string[], folders?: Array<{id: number|string, path: string}>}} ScopeLibrary
 * @typedef {{labels: string[], groupCount: number, libraryNames: string[]}} ScopeConflict
 */

/** The path fields the icon reads, by field, with the label a person sees. */
const PATH_FIELDS = Object.freeze({file_path: "File Path", folder_path: "Folder Path"});

/**
 * A path as the icon compares it: forward slashes, no trailing slash, and lower case, because
 * Tabularr matches a file to its library's folder without regard to case.
 * @param {string} value
 * @returns {string}
 */
function comparable(value) {
    return normalizeServerPath(value).toLowerCase();
}

/** @param {*} rule @returns {boolean} */
function isApplied(rule) {
    return Boolean(rule) && typeof rule === "object"
        && (rule.enabled === undefined || Boolean(rule.enabled))
        && !rule.compare_to;
}

/** @param {*} rule @returns {string[]} */
function ruleValues(rule) {
    return Array.isArray(rule?.values)
        ? rule.values.map((/** @type {*} */ value) => String(value).trim()).filter((/** @type {string} */ value) => value !== "")
        : [];
}

/**
 * Whether a path value of a File Path or Folder Path rule can name a file under a folder.
 * @param {string} field file_path or folder_path
 * @param {string} operator eq or starts_with
 * @param {string} value comparable
 * @param {string} folder comparable
 * @returns {boolean}
 */
function pathCanMatchUnder(field, operator, value, folder) {
    const under = value.startsWith(folder + "/");
    if (operator === "starts_with") {
        // A shorter value, such as /media or /med, is the start of every path in the folder.
        return under || value === folder || folder.startsWith(value);
    }
    // A file's own path lies below its folder, and its folder's path may be the folder itself.
    return under || (field === "folder_path" && value === folder);
}

/**
 * The label of the condition in a rule that matches nothing in the chosen libraries, or null.
 * @param {*} rule
 * @param {Set<string>} chosen the chosen library ids
 * @param {ScopeLibrary[]} libraries every library, with its folders
 * @returns {string|null}
 */
function blockingLabel(rule, chosen, libraries) {
    if (!isApplied(rule) || rule.source !== "file") {
        return null;
    }
    const operator = String(rule.operator || "");
    const values = ruleValues(rule);
    if (values.length === 0) {
        return null;
    }
    if (rule.field === "library_id") {
        return operator === "eq" && !values.some((value) => chosen.has(value)) ? "Library" : null;
    }
    if (rule.field === "library_folder") {
        if (operator !== "eq") {
            return null;
        }
        // A folder of a chosen library is the only one whose files the chosen libraries hold.
        const chosenFolders = new Set(libraries
            .filter((library) => chosen.has(String(library.id)))
            .flatMap((library) => (library.folders || []).map((folder) => String(folder.id))));
        return values.some((value) => chosenFolders.has(value)) ? null : "Library Folder";
    }
    const label = /** @type {Record<string, string>} */ (PATH_FIELDS)[String(rule.field)];
    if (!label || (operator !== "eq" && operator !== "starts_with")) {
        return null;
    }
    const folders = libraries
        .filter((library) => chosen.has(String(library.id)))
        .flatMap((library) => library.folders ? library.folders.map((folder) => folder.path) : (library.root_paths || []))
        .map(comparable)
        .filter((folder) => folder !== "");
    // A library without folders holds no file, and a chosen set the page does not know says nothing.
    if (folders.length === 0) {
        return null;
    }
    const canMatch = values.some((value) => folders.some((folder) => pathCanMatchUnder(String(rule.field), operator, comparable(value), folder)));
    return canMatch ? null : label;
}

/**
 * The rules as their OR groups, where a rule whose `connector` is `or` closes its group.
 * @param {Array<*>} rules
 * @returns {Array<Array<*>>}
 */
function orGroups(rules) {
    /** @type {Array<Array<*>>} */
    const groups = [[]];
    rules.forEach((rule) => {
        if (!isApplied(rule)) {
            return;
        }
        groups[groups.length - 1].push(rule);
        if (rule.connector === "or") {
            groups.push([]);
        }
    });
    return groups.filter((group) => group.length > 0);
}

/**
 * The conditions that leave a preset no file in the chosen libraries, one for each of its groups,
 * or null when it can match a file there or nothing is chosen.
 * @param {Array<*>} rules the preset's rules
 * @param {string[]} chosenIds the library ids the Libraries menu names, empty for all libraries
 * @param {ScopeLibrary[]} libraries every library, with its folders
 * @returns {ScopeConflict|null}
 */
export function presetScopeConflict(rules, chosenIds, libraries) {
    if (!Array.isArray(rules) || chosenIds.length === 0) {
        return null;
    }
    const chosen = new Set(chosenIds.map(String));
    const groups = orGroups(rules);
    if (groups.length === 0) {
        return null;
    }
    /** @type {string[]} */
    const labels = [];
    for (const group of groups) {
        const label = group.map((rule) => blockingLabel(rule, chosen, libraries)).find((found) => found !== null);
        if (!label) {
            return null;
        }
        if (!labels.includes(label)) {
            labels.push(label);
        }
    }
    const names = libraries.filter((library) => chosen.has(String(library.id))).map((library) => String(library.name || ""));
    return {labels, groupCount: groups.length, libraryNames: names.length > 0 ? names : [...chosen].map((id) => "#" + id)};
}

/**
 * What a condition of each kind names when it leaves the chosen libraries no file.
 * @param {string} label
 * @param {string} libraries the chosen libraries, as a sentence names them
 * @returns {string}
 */
function namesOnly(label, libraries) {
    if (label === "Library") {
        return "only other libraries";
    }
    return label === "Library Folder" ? "only folders of other libraries" : `only places outside the folders of ${libraries}`;
}

/**
 * Items as in "A", "A or B", or "A, B, or C".
 * @param {string[]} items
 * @returns {string}
 */
function alternatives(items) {
    return items.length < 2 ? items.join("") : items.slice(0, -1).join(", ") + (items.length > 2 ? "," : "") + " or " + items[items.length - 1];
}

/**
 * The icon's sentence for a conflict, which names the condition and the libraries, such as
 * "This filter preset matches no file in Anime, because its Folder Path condition names only
 * places outside the folders of Anime."
 * @param {ScopeConflict} conflict
 * @returns {string}
 */
export function scopeConflictText(conflict) {
    const libraries = joinedList(conflict.libraryNames);
    const lead = `This filter preset matches no file in ${libraries}, because`;
    if (conflict.labels.length === 1) {
        const label = conflict.labels[0];
        return conflict.groupCount > 1
            ? `${lead} each of its groups has a ${label} condition that names ${namesOnly(label, libraries)}.`
            : `${lead} its ${label} condition names ${namesOnly(label, libraries)}.`;
    }
    return `${lead} each of its groups has a ${alternatives(conflict.labels)} condition that names only other libraries or places outside the folders of ${libraries}.`;
}
