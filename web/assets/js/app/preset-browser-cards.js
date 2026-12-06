/**
 * The markup of the preset browser's results: a card in the Expanded or Compact view, a row of the
 * List view, the stars, and the category rail. A card's sample is the preset itself, drawn by the
 * server as the table draws it, and every text a person wrote is escaped.
 */
import {badgeHtml} from "app/badge";
import {escapeHtml, isolate, nameHtml} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {iconHtml} from "app/icons";
import {ratingStars, shownAverage} from "app/preset-browser-list";
import {tagChipHtml} from "app/tag-chip";
import {valueTitleHtml} from "app/value-title";

/**
 * @typedef {"column"|"filter"|"style"|"tag_set"} PresetKind
 * @typedef {{label: string, color: string, icon: string, description: string}} SetChip
 * @typedef {"expanded"|"compact"|"list"} BrowserView
 * @typedef {{sample_html: string, columns: string[], condition: string, styles: number}} Mark
 * @typedef {{field: string, operator: string, values: string[], join: string}} Rule
 * @typedef {{size: number, columns: string[], marks: Mark[], marked: number, rules: Rule[], headers: string[], tags?: SetChip[], summary?: string}} Card
 * @typedef {{count: number, average: number|null, order: number|null}} Standing
 * @typedef {{id: string, name: string, category: string, description: string, keywords: string[], card: Card|null,
 *     author?: string, standing?: Standing, saves?: number, updated?: string, updated_ago?: string, recent?: boolean, refused?: string, gone?: boolean}} BrowsedPreset
 * @typedef {{kind: PresetKind, online: boolean, selectedId: string|null, checkedIds: string[], multiple: boolean, busy?: boolean}} CardOptions
 */

/** What each kind's size counts. */
const SIZE_NOUNS = Object.freeze({column: ["column", "columns"], filter: ["rule", "rules"], style: ["style", "styles"], tag_set: ["tag", "tags"]});

/** How much of a preset each view's sample holds. */
const SAMPLE_ROOM = Object.freeze({expanded: {marks: 6, rules: 6, headers: 40, tags: 8}, compact: {marks: 3, rules: 2, headers: 6, tags: 4}});

/** @param {PresetKind} kind @param {number} size */
export function sizeText(kind, size) {
    const [one, many] = SIZE_NOUNS[kind];
    return countText(size, one, many);
}

/**
 * The stars of a standing, its average, and how many rated it. Fewer than five ratings show their
 * count alone.
 * @param {Standing|undefined} standing
 * @param {{large?: boolean}} [options]
 * @returns {string}
 */
export function starsHtml(standing, {large = false} = {}) {
    const count = standing?.count ?? 0;
    if (count === 0) {
        return '<span class="preset-browser-few">No ratings yet</span>';
    }
    const average = shownAverage(standing);
    if (average === null) {
        return `<span class="preset-browser-few">${escapeHtml(countText(count, "rating", "ratings"))}</span>`;
    }
    const {full, half, empty} = ratingStars(average);
    const stars = iconHtml("rating").repeat(full) + iconHtml("rating-half").repeat(half) + iconHtml("rating-empty").repeat(empty);
    const label = `Rated ${average.toFixed(1)} of 5 by ${countText(count, "person", "people")}`;
    return `<span class="preset-browser-stars${large ? " preset-browser-stars--large" : ""}" role="img" aria-label="${escapeHtml(label)}">${stars}`
        + `<b>${escapeHtml(average.toFixed(1))}</b><em>(${escapeHtml(formatCount(count))})</em></span>`;
}

/**
 * The rules of a filter in the builder's words, each after the join to the one before it.
 * @param {Rule[]} rules
 * @param {number} most
 * @returns {string}
 */
export function rulesHtml(rules, most) {
    const shown = rules.slice(0, most).map((rule) => {
        const join = rule.join === "" ? "" : `<span class="preset-browser-join">${escapeHtml(rule.join)}</span>`;
        const values = rule.values.length === 0 ? "" : ` <span class="preset-browser-value">${escapeHtml(rule.values.join(", "))}</span>`;
        return `<li>${join}<span class="preset-browser-field">${escapeHtml(rule.field)}</span> <span class="preset-browser-operator">${escapeHtml(rule.operator)}</span>${values}</li>`;
    }).join("");
    const more = rules.length - most;
    return `<ol class="preset-browser-rules">${shown}${more > 0 ? `<li class="preset-browser-more">and ${escapeHtml(formatCount(more))} more</li>` : ""}</ol>`;
}

/**
 * A style's marks: each sample as the table draws it, beside the columns it marks.
 * @param {Mark[]} marks
 * @param {number} most
 * @returns {string}
 */
export function marksHtml(marks, most) {
    return '<table class="preset-browser-marks"><tbody>' + marks.slice(0, most).map((mark) => {
        const columns = mark.columns.length > 2 ? `${mark.columns.slice(0, 2).join(", ")}, and ${formatCount(mark.columns.length - 2)} more` : mark.columns.join(", ");
        // The server draws a sample with the table's own presenter, which escapes each value.
        return `<tr><td class="preset-browser-mark-sample">${mark.sample_html}</td><td class="preset-browser-mark-columns"${valueTitleHtml(columns)}>${escapeHtml(columns)}</td></tr>`;
    }).join("") + "</tbody></table>";
}

/**
 * What a card shows of the preset itself, at the room its view gives.
 * @param {PresetKind} kind
 * @param {Card|null} card
 * @param {"expanded"|"compact"} view
 * @returns {string}
 */
export function sampleHtml(kind, card, view) {
    const room = SAMPLE_ROOM[view];
    if (!card) {
        return '<p class="preset-browser-sample-none">Open it to see the preset.</p>';
    }
    if (kind === "style") {
        const rest = card.size - Math.min(card.marked, marksShown(card.marks, room.marks));
        const more = rest > 0 ? `<p class="preset-browser-sample-more">${escapeHtml(countText(rest, "more style", "more styles"))}. Open it to see all ${escapeHtml(formatCount(card.size))}.</p>` : "";
        return marksHtml(card.marks, room.marks) + (view === "expanded" ? more : "");
    }
    if (kind === "filter") {
        return card.rules.length === 0 ? '<p class="preset-browser-sample-none">Shows every file.</p>' : rulesHtml(card.rules, room.rules);
    }
    if (kind === "tag_set") {
        return setChipsHtml(card.tags || [], room.tags) + `<p class="preset-browser-sample-more">${escapeHtml(card.summary || "")}</p>`;
    }
    const headers = card.headers.slice(0, room.headers).map((header) => `<span>${escapeHtml(header)}</span>`).join("");
    const more = card.headers.length - room.headers;
    return `<div class="preset-browser-headers">${headers}${more > 0 ? `<span class="preset-browser-headers-more">${escapeHtml(formatCount(more))} more</span>` : ""}</div>`;
}

/**
 * A tag set's tags as the Title Tags page draws their chips.
 * @param {SetChip[]} tags
 * @param {number} most
 * @returns {string}
 */
export function setChipsHtml(tags, most) {
    const more = tags.length - most;
    return '<div class="preset-browser-chips">' + tags.slice(0, most).map((tag) => tagChipHtml({label: tag.label, color: tag.color, icon: tag.icon, tooltip: tag.description}))
        .join("") + (more > 0 ? `<span class="preset-browser-headers-more">${escapeHtml(formatCount(more))} more</span>` : "") + "</div>";
}

/** How many styles the first marks hold. @param {Mark[]} marks @param {number} most */
function marksShown(marks, most) {
    return marks.slice(0, most).reduce((sum, mark) => sum + mark.styles, 0);
}

/** @param {BrowsedPreset} preset @param {CardOptions} options */
function openButtonHtml(preset, options) {
    const checks = isChecking(options);
    const action = checks ? 'data-action="builder.check-template"' : 'data-action="builder.open-template"';
    const label = checks ? `Choose ${isolate(preset.name)}` : `Open ${isolate(preset.name)}`;
    const pressed = checks ? ` aria-pressed="${options.checkedIds.includes(preset.id) ? "true" : "false"}"` : "";
    return `<button class="preset-browser-open" type="button" ${action} data-template-id="${escapeHtml(preset.id)}" aria-label="${escapeHtml(label)}"${pressed}${options.busy ? " disabled" : ""}></button>`;
}

/** Whether a click checks a preset of Included instead of opening it. @param {CardOptions} options */
function isChecking(options) {
    return options.multiple && options.online === false;
}

/** @param {BrowsedPreset} preset */
function updatedBadgeHtml(preset) {
    return preset.recent && preset.updated_ago ? badgeHtml(`Updated ${preset.updated_ago}`, {tone: "accent", small: true}) : "";
}

/** The classes of an item's state. @param {BrowsedPreset} preset @param {CardOptions} options */
function stateClasses(preset, options) {
    return [preset.id === options.selectedId ? "is-selected" : "", options.multiple && options.checkedIds.includes(preset.id) ? "is-checked" : "",
        preset.refused ? "is-refused" : ""].filter(Boolean).join(" ");
}

/** @param {BrowsedPreset} preset @param {CardOptions} options */
function checkHtml(preset, options) {
    if (isChecking(options) === false) {
        return "";
    }
    return `<span class="preset-browser-check" aria-hidden="true">${options.checkedIds.includes(preset.id) ? iconHtml("selected-check") : ""}</span>`;
}

/**
 * An Expanded card: mostly the preset, with its name, size, standing, and description under it.
 * @param {BrowsedPreset} preset
 * @param {CardOptions} options
 * @returns {string}
 */
export function expandedCardHtml(preset, options) {
    const size = preset.card ? `<span class="preset-browser-size">${escapeHtml(sizeText(options.kind, preset.card.size))}</span>` : "";
    const meta = options.online
        ? `${starsHtml(preset.standing)}<span>${escapeHtml(countText(preset.saves ?? 0, "save", "saves"))}</span>`
            + (preset.author ? `<span class="preset-browser-by">by ${escapeHtml(preset.author)}</span>` : "") + updatedBadgeHtml(preset)
        : `<span>${escapeHtml(preset.category)}</span><span>Tabularr</span>`;
    return `<article class="preset-browser-item preset-browser-item--expanded ${escapeHtml(stateClasses(preset, options))}" data-template-id="${escapeHtml(preset.id)}">`
        + `<div class="preset-browser-sample">${sampleHtml(options.kind, preset.card, "expanded")}</div>`
        + `<div class="preset-browser-item-body"><div class="preset-browser-item-head"><h3>${nameHtml(preset.name)}</h3>${size}</div>`
        + `<div class="preset-browser-item-meta">${meta}</div><p class="preset-browser-item-description">${escapeHtml(preset.description)}</p></div>`
        + checkHtml(preset, options) + openButtonHtml(preset, options) + "</article>";
}

/**
 * A Compact card: a smaller sample, with the name, size, and standing under it.
 * @param {BrowsedPreset} preset
 * @param {CardOptions} options
 * @returns {string}
 */
export function compactCardHtml(preset, options) {
    const size = preset.card ? `<span class="preset-browser-size">${escapeHtml(sizeText(options.kind, preset.card.size))}</span>` : "";
    const meta = options.online
        ? `${starsHtml(preset.standing)}<span>${escapeHtml(countText(preset.saves ?? 0, "save", "saves"))}</span>`
        : `<span>${escapeHtml(preset.category)}</span>`;
    return `<article class="preset-browser-item preset-browser-item--compact ${escapeHtml(stateClasses(preset, options))}" data-template-id="${escapeHtml(preset.id)}">`
        + `<div class="preset-browser-sample">${sampleHtml(options.kind, preset.card, "compact")}</div>`
        + `<div class="preset-browser-item-body"><div class="preset-browser-item-head"><h3${valueTitleHtml(preset.name)}>${nameHtml(preset.name)}</h3>${size}</div>`
        + `<div class="preset-browser-item-meta">${meta}</div></div>`
        + checkHtml(preset, options) + openButtonHtml(preset, options) + "</article>";
}

/**
 * The first of a preset in one line, for the List view.
 * @param {PresetKind} kind
 * @param {Card|null} card
 * @returns {string}
 */
function firstHtml(kind, card) {
    if (!card) {
        return "";
    }
    if (kind === "filter") {
        return card.rules.length === 0 ? "" : rulesHtml(card.rules, 1).replace(/<li class="preset-browser-more">.*?<\/li>/, "");
    }
    if (kind === "style") {
        return card.marks.slice(0, 3).map((mark) => `<span class="preset-browser-row-sample">${mark.sample_html}</span>`).join("");
    }
    if (kind === "tag_set") {
        return setChipsHtml(card.tags || [], 3);
    }
    return escapeHtml(card.headers.join(", "));
}

/**
 * The List view's columns, each with the sort its header chooses, and whether it holds numbers, whose
 * header lines up on the right with its values.
 *
 * @param {PresetKind} kind
 * @param {boolean} online
 * @returns {Array<{key: string, label: string, sort: string, number?: boolean}>}
 */
export function listColumns(kind, online) {
    const first = {column: "Columns", filter: "First Rule", style: "First Styles", tag_set: "Tags"}[kind];
    return [
        {key: "name", label: "Name", sort: "name"},
        {key: "first", label: first, sort: ""},
        {key: "category", label: "Category", sort: "category"},
        {key: "size", label: "Size", sort: "", number: true},
        ...(online ? [{key: "rating", label: "Rating", sort: "best"}, {key: "saves", label: "Saves", sort: "saved", number: true}, {key: "by", label: "By", sort: ""}, {key: "updated", label: "Updated", sort: "updated"}] : []),
    ];
}

/**
 * The List view: one row a preset, under headers that sort it.
 * @param {BrowsedPreset[]} presets
 * @param {CardOptions} options
 * @param {string} sort
 * @returns {string}
 */
export function listHtml(presets, options, sort) {
    const columns = listColumns(options.kind, options.online);
    const head = columns.map((column) => {
        const classes = `preset-browser-th--${column.key}${column.number ? " preset-browser-th--number" : ""}`;
        if (column.sort === "") {
            return `<th class="${classes}" data-column="${escapeHtml(column.key)}" scope="col">${escapeHtml(column.label)}</th>`;
        }
        const sorted = column.sort === sort;
        return `<th class="${classes}${sorted ? " is-sorted" : ""}" data-column="${escapeHtml(column.key)}" scope="col"${sorted ? ' aria-sort="descending"' : ""}>`
            + `<button type="button" data-action="builder.template-sort" data-sort="${escapeHtml(column.sort)}">${escapeHtml(column.label)}${sorted ? iconHtml("column-sort-desc") : ""}</button></th>`;
    }).join("");
    return `<table class="preset-browser-list${options.online ? " preset-browser-list--online" : ""}"><thead><tr>${head}</tr></thead><tbody>${listRowsHtml(presets, options)}</tbody></table>`;
}

/**
 * The List view's rows, which a longer list adds to as it scrolls.
 * @param {BrowsedPreset[]} presets
 * @param {CardOptions} options
 * @returns {string}
 */
export function listRowsHtml(presets, options) {
    const columns = listColumns(options.kind, options.online);
    return presets.map((preset) => {
        const cells = {
            name: `<td class="preset-browser-td--name">${checkHtml(preset, options)}${nameHtml(preset.name)}${openButtonHtml(preset, options)}</td>`,
            first: `<td class="preset-browser-td--first">${firstHtml(options.kind, preset.card)}</td>`,
            category: `<td>${escapeHtml(preset.category)}</td>`,
            size: `<td class="preset-browser-td--number">${preset.card ? escapeHtml(sizeText(options.kind, preset.card.size)) : ""}</td>`,
            rating: `<td>${starsHtml(preset.standing)}</td>`,
            saves: `<td class="preset-browser-td--number">${escapeHtml(formatCount(preset.saves ?? 0))}</td>`,
            by: `<td>${escapeHtml(preset.author || "")}</td>`,
            updated: `<td>${escapeHtml(preset.updated_ago || "")}</td>`,
        };
        const rowHtml = columns.map((column) => cells[column.key].replace("<td", `<td data-column="${escapeHtml(column.key)}"`)).join("");
        return `<tr class="preset-browser-row ${escapeHtml(stateClasses(preset, options))}" data-template-id="${escapeHtml(preset.id)}">${rowHtml}</tr>`;
    }).join("");
}

/**
 * The category rail: All, then each category with its count.
 * @param {Array<[string, number]>} counts
 * @param {number} all
 * @param {string} current
 * @param {string} note
 * @returns {string}
 */
export function railHtml(counts, all, current, note) {
    const item = (/** @type {string} */ value, /** @type {string} */ label, /** @type {number} */ count) => "<button class=\"preset-browser-rail-item\" type=\"button\""
        + ` data-action="builder.template-category" data-category="${escapeHtml(value)}"${value === current ? ' aria-current="true"' : ""}>`
        + `<span>${escapeHtml(label)}</span><span class="preset-browser-rail-count">${escapeHtml(formatCount(count))}</span></button>`;
    return `<h4 class="preset-browser-rail-head">Category</h4>${item("", "All", all)}${counts.map(([category, count]) => item(category, category, count)).join("")}`
        + (note === "" ? "" : `<p class="preset-browser-rail-note">${escapeHtml(note)}</p>`);
}
