/**
 * The markup of one preset's details in the preset browser: the preset in the main area, with what
 * it holds as its builder draws it, the preset drawn on the person's own library, and its file, and
 * the facts about it beside. A big preset is searched here, and nothing it does asks for anything.
 */
import {badgeHtml} from "app/badge";
import {escapeHtml, nameHtml, optionNameHtml, partsHtmlOf} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {emptyLineHtml} from "app/empty-state";
import {iconHtml} from "app/icons";
import {ONLINE_PRESET_HOST} from "app/online-preset-link";
import {setChipsHtml, sizeText, starsHtml} from "app/preset-browser-cards";
import {shownAverage} from "app/preset-browser-list";

/**
 * @typedef {import("app/preset-browser-cards").PresetKind} PresetKind
 * @typedef {import("app/preset-browser-cards").Mark} Mark
 * @typedef {import("app/preset-browser-cards").Rule} Rule
 * @typedef {import("app/preset-browser-cards").BrowsedPreset} BrowsedPreset
 * @typedef {{label: string, color: string, icon: string, description: string, group: string, groupNew?: boolean, rules: Array<{name: string, when: string, mode?: string, note?: string}>}} SetTag
 * @typedef {{size: number, columns: string[], marks: Mark[], rules: Rule[], also: string, headers: string[], lines: string[], file: string, tags?: SetTag[]}} Details
 * @typedef {"does"|"looks"|"file"} DetailsTab
 * @typedef {{kind: PresetKind, online: boolean, tab: DetailsTab, query: string, position: number, total: number, page: string, yoursHtml: string, problem?: string}} DetailsOptions
 */

/** Each tab's name for each kind: what the preset holds, the preset drawn on the person's library, and its file. */
const TABS = Object.freeze({
    tag_set: {does: "Tags", looks: "Preview", file: "JSON"},
    style: {does: "Styles", looks: "Preview", file: "JSON"},
    filter: {does: "Rules", looks: "Preview", file: "JSON"},
    column: {does: "Columns", looks: "Preview", file: "JSON"},
});

/** What one and several rows of each builder are called, for the search that finds none. */
const ROW_NAMES = Object.freeze({column: "column", filter: "rule", style: "style"});

/** What a builder's rows are called in the read-only copy, for a screen reader. */
const ROWS_LABELS = Object.freeze({column: "The preset's columns, read-only", filter: "The preset's rules, read-only", style: "The preset's styles, read-only"});

/** What the nav's way back names. */
const ALL_NAMES = Object.freeze({column: "All column presets", filter: "All filters", style: "All styles", tag_set: "All tag sets"});

/** The kind's name in the side panel's first line. */
const KIND_NAMES = Object.freeze({column: "Column preset", filter: "Filter preset", style: "Style preset", tag_set: "Tag set"});

/**
 * The words of a search, which a row keeps only when it holds every one.
 * @param {string} query
 * @returns {string[]}
 */
export function searchWords(query) {
    return query.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean);
}

/**
 * A tag set's tags as its Its Tags tab draws them: each chip on a row with its group and the rules
 * that give it. The Import Tag Set dialog draws the same table, so a group the set brings is marked
 * New, and a rule's note says the name it is saved under. Every text is set as text.
 *
 * @param {SetTag[]} tags
 * @returns {string}
 */
export function setTagsTableHtml(tags) {
    const rows = tags.map((tag) => {
        const group = tag.group === "" ? '<span class="preset-browser-few">No group</span>'
            : '<span class="parts parts--inline">' + partsHtmlOf([escapeHtml(tag.group), tag.groupNew ? badgeHtml("New", {tone: "accent", small: true}) : ""]) + "</span>";
        const rules = tag.rules.length === 0 ? '<span class="preset-browser-few">No rule gives it.</span>'
            : tag.rules.map((rule) => `<p><b>${nameHtml(rule.name)}</b> ${escapeHtml(rule.when)}</p>` + (rule.note ? `<p>${escapeHtml(rule.note)}</p>` : "")).join("");
        return `<tr><td class="preset-browser-mark-sample">${setChipsHtml([tag], 1)}</td>`
            + `<td class="preset-browser-mark-columns">${group}</td><td class="preset-browser-set-rules">${rules}</td></tr>`;
    }).join("");
    return `<div class="preset-browser-detail-frame"><table class="preset-browser-marks preset-browser-marks--details preset-browser-marks--set"><tbody>${rows}</tbody></table></div>`;
}

/**
 * What the preset holds. A tag set's tags are a table, and the rows of a column, filter, or style preset
 * are drawn into the empty holder this leaves, read-only, by the builder that draws them.
 *
 * @param {Details} details
 * @param {DetailsOptions} options
 */
function doesHtml(details, options) {
    if (options.kind === "tag_set") {
        const words = searchWords(options.query);
        const tags = (details.tags || []).filter((tag) => words.every((word) => [tag.label, tag.group, ...tag.rules.map((rule) => rule.name + " " + rule.when)]
            .join(" ").toLocaleLowerCase().includes(word)));
        return `<p class="preset-browser-detail-lead">Each tag with the ${optionNameHtml("Auto Tagging")} rule that gives it. Every rule arrives turned off, and nothing is sent to Sonarr, Radarr, or Lidarr.</p>`
            + setTagsTableHtml(tags);
    }
    const kind = /** @type {"column"|"filter"|"style"} */ (options.kind);
    const lead = kind === "column" ? `Shows ${countText(details.size, "column", "columns")} in this order.`
        : kind === "style" ? "The first style that matches a value draws it."
            : details.rules.length === 0 ? "Shows every file." : details.rules.length === 1 ? "Shows the files that meet this rule." : "Shows the files that meet these rules.";
    const also = details.also === "" ? "" : `<p class="preset-browser-detail-note">Also shows: ${escapeHtml(details.also)}</p>`;
    return `<p class="preset-browser-detail-lead">${escapeHtml(lead)}</p>`
        + '<div class="preset-browser-detail-frame preset-browser-detail-rows">'
        + `<div id="${kind}-builder-templates-detail-rows" class="${kind}-builder-rows shared-builder-templates-preview-inner" inert aria-label="${escapeHtml(ROWS_LABELS[kind])}"></div>`
        + `<p class="preset-browser-detail-none" data-role="no-match" hidden>No ${escapeHtml(ROW_NAMES[kind])} matches.</p></div>${also}`;
}

/** @param {Details} details @param {DetailsOptions} options */
function tabsHtml(details, options) {
    const names = TABS[options.kind];
    const tab = (/** @type {DetailsTab} */ key, /** @type {string} */ count) => `<button class="segmented-control__item${key === options.tab ? " is-active" : ""}" type="button"`
        + ` aria-pressed="${key === options.tab ? "true" : "false"}" data-action="builder.template-details-tab" data-tab="${key}">${escapeHtml(names[key])}`
        + (count === "" ? "" : ` <span class="preset-browser-tab-count">${escapeHtml(count)}</span>`) + "</button>";
    const what = sizeText(options.kind, details.size);
    const fieldHtml = `<div class="search-field search-field--sm search-field--fill">${iconHtml("search", "search-field-icon")}`
        + `<input type="search" class="search-field-input" value="${escapeHtml(options.query)}" placeholder="Search its ${escapeHtml(what)}"`
        + ` aria-label="Search its ${escapeHtml(what)}" data-action-input="builder.template-details-search"></div>`;
    const search = options.tab === "does" && details.size > 1 ? `<div class="preset-browser-detail-search">${fieldHtml}</div>` : "";
    return "<div class=\"preset-browser-detail-head\"><div class=\"segmented-control segmented-control--sm\" role=\"group\" aria-label=\"Part\">"
        + tab("does", formatCount(details.size)) + tab("looks", "") + tab("file", "") + `</div>${search}</div>`;
}

/**
 * The facts beside a preset: whose it is, its standing, and where to read more.
 * @param {BrowsedPreset & {license?: string, number?: number, published_ago?: string, made_with?: string}} preset
 * @param {DetailsOptions} options
 * @returns {string}
 */
export function sideHtml(preset, options) {
    const facts = options.online
        ? [["By", preset.author || "A former user"], ["Category", preset.category],
            ["Version", [preset.number ? String(preset.number) : "", preset.updated_ago || ""].filter(Boolean).join(", ")],
            ["Shared", preset.published_ago || ""], ["License", preset.license || ""], ["Made with", preset.made_with || ""]]
        : [["By", "Tabularr"], ["Category", preset.category], ["Comes with", "This version"], ["License", "AGPL-3.0-or-later"]];
    const factsHtml = facts.filter(([, value]) => value !== "")
        .map(([term, value]) => `<dt>${escapeHtml(term)}</dt><dd>${escapeHtml(value)}</dd>`).join("");
    const standing = options.online
        ? `<div class="preset-browser-score">${starsHtml(preset.standing, {large: true})}`
            + (shownAverage(preset.standing) === null ? "" : `<span>${escapeHtml(countText(preset.standing.count, "rating", "ratings"))}</span>`)
            + `<span>${escapeHtml(countText(preset.saves ?? 0, "save", "saves"))}</span></div>` : "";
    const author = options.online && preset.author
        ? `<button class="preset-browser-link" type="button" data-action="builder.template-author" data-author="${escapeHtml(preset.author)}">${iconHtml("person-type")}More by ${escapeHtml(preset.author)}</button>` : "";
    const page = options.page === "" ? ""
        : `<a class="preset-browser-link" href="${escapeHtml(options.page)}" target="_blank" rel="noopener noreferrer">${iconHtml("external-links")}View on ${escapeHtml(ONLINE_PRESET_HOST)}</a>`;
    const refused = preset.refused ? `<p class="preset-browser-refused">${escapeHtml(preset.refused)} It cannot be imported.</p>` : "";
    return `<aside class="preset-browser-side"><p class="preset-browser-kicker">${escapeHtml(KIND_NAMES[options.kind] + (options.online ? "" : ", included"))}</p>`
        + `<h2>${nameHtml(preset.name)}</h2><p class="preset-browser-side-description">${escapeHtml(preset.description)}</p>${refused}${standing}`
        + `<dl class="preset-browser-facts">${factsHtml}</dl>`
        + (author + page === "" ? "" : `<div class="preset-browser-links">${author}${page}</div>`) + "</aside>";
}

/**
 * What the chosen tab holds: the preset's rows or tags, the preset drawn on the person's library, or its file.
 * @param {Details} details
 * @param {DetailsOptions} options
 * @returns {string}
 */
export function detailsPartHtml(details, options) {
    if (options.tab === "file") {
        return `<pre class="preset-browser-file" tabindex="0">${escapeHtml(details.file)}</pre>`;
    }
    return options.tab === "looks" ? options.yoursHtml : doesHtml(details, options);
}

/**
 * One preset's details: the way back, the steps through the results, its tabs, and the facts beside.
 * @param {BrowsedPreset} preset
 * @param {Details|null} details null while they are asked for, or once asking failed with `options.problem`
 * @param {DetailsOptions} options
 * @returns {string}
 */
export function detailsHtml(preset, details, options) {
    const nav = '<div class="preset-browser-detail-nav"><button class="btn btn--ghost btn--sm" type="button" data-action="builder.close-template">'
        + `${iconHtml("back", "button-icon")}${escapeHtml(options.online ? ALL_NAMES[options.kind] : ALL_NAMES[options.kind].replace("All ", "All included "))}</button>`
        + `<span class="preset-browser-detail-steps"><span>${escapeHtml(formatCount(options.position))} of ${escapeHtml(formatCount(options.total))}</span>`
        + `<button class="btn btn--ghost btn--sm btn--icon" type="button" data-action="builder.step-template" data-step="-1" aria-label="Previous preset"${options.position <= 1 ? " disabled" : ""}>${iconHtml("scroll-back")}</button>`
        + `<button class="btn btn--ghost btn--sm btn--icon" type="button" data-action="builder.step-template" data-step="1" aria-label="Next preset"${options.position >= options.total ? " disabled" : ""}>${iconHtml("scroll-next")}</button></span></div>`;
    const waiting = options.problem ? emptyLineHtml(options.problem, {error: true}) : '<p class="preset-browser-detail-none">Reading the preset…</p>';
    const body = details === null ? waiting
        : tabsHtml(details, options) + `<div class="preset-browser-detail-part">${detailsPartHtml(details, options)}</div>`;
    return `<div class="preset-browser-detail-main">${nav}<div class="preset-browser-detail-body">${body}</div></div>${sideHtml(preset, options)}`;
}
