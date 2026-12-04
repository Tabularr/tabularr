/**
 * What the preset browser shows of a list: the presets a search, a category, a rating, and a sort
 * keep, in their order, and the counts of the category rail. It asks for nothing.
 */

/**
 * @typedef {{count: number, average: number|null, order: number|null}} Standing
 * @typedef {{id: string, name: string, category: string, description: string, keywords: string[], author?: string,
 *     card: {columns: string[]}, standing?: Standing, saves?: number, published?: string, updated?: string, refused?: string}} BrowsedPreset
 * @typedef {{query?: string, category?: string, rating?: number, sort?: string, onlyWorking?: boolean}} Narrowing
 */

const INCLUDED_SORTS = [["name", "Name"], ["category", "Category"]];
const ONLINE_SORTS = [["best", "Best Rated"], ["saved", "Most Saved"], ["newest", "Newest"], ["updated", "Recently Updated"], ...INCLUDED_SORTS];

/** The ratings a person can ask for at least, with Any first. */
export const RATING_OPTIONS = Object.freeze([{value: "0", label: "Any"}, {value: "4", label: "4 Stars and Up"}, {value: "3", label: "3 Stars and Up"}]);

/**
 * The orders a list offers. Tabularr's own have no standing, so they sort by name or category alone.
 * @param {"included"|"online"} origin
 * @returns {{value: string, label: string}[]}
 */
export function sortOptions(origin) {
    return (origin === "online" ? ONLINE_SORTS : INCLUDED_SORTS).map(([value, label]) => ({value, label}));
}

/** A rating with fewer ratings than this shows no average, as the website does. */
const FEWEST_FOR_AVERAGE = 5;

/**
 * The average a standing shows, to one decimal as its stars write it, or null with too few ratings to show one,
 * which a rating filter leaves out. The filter compares this rounded average, so a preset whose stars say 4.0 is
 * kept by 4 Stars and Up.
 * @param {Standing|undefined} standing
 * @returns {number|null}
 */
export function shownAverage(standing) {
    const average = standing?.average;
    return typeof average === "number" && Number.isFinite(average) && (standing?.count ?? 0) >= FEWEST_FOR_AVERAGE ? Math.round(average * 10) / 10 : null;
}

/** The category a preset is listed under, which is Other for one with none. @param {{category?: string}} preset */
export function categoryOf(preset) {
    return preset.category || "Other";
}

/** @param {BrowsedPreset} preset */
function searchText(preset) {
    return [preset.name, preset.description, ...(preset.keywords || []), preset.author || "", ...(preset.card?.columns || [])].join(" ").toLocaleLowerCase();
}

/** @param {string} a @param {string} b */
function byText(a, b) {
    return String(a || "").localeCompare(String(b || ""), undefined, {numeric: true, sensitivity: "base"});
}

/** @param {number|null|undefined} a @param {number|null|undefined} b */
function byNumberDown(a, b) {
    return (b ?? -Infinity) - (a ?? -Infinity);
}

/** @type {Record<string, (a: BrowsedPreset, b: BrowsedPreset) => number>} */
const ORDERS = {
    best: (a, b) => byNumberDown(a.standing?.order, b.standing?.order) || byNumberDown(a.standing?.count, b.standing?.count),
    saved: (a, b) => byNumberDown(a.saves, b.saves),
    newest: (a, b) => byText(b.published || "", a.published || ""),
    updated: (a, b) => byText(b.updated || "", a.updated || ""),
    category: (a, b) => byText(categoryOf(a), categoryOf(b)),
    name: () => 0,
};

/**
 * The presets that meet every narrowing, in the sort's order, with the name deciding a tie.
 * @template {BrowsedPreset} T
 * @param {T[]} presets
 * @param {Narrowing} narrowing
 * @returns {T[]}
 */
export function browsePresets(presets, {query = "", category = "", rating = 0, sort = "name", onlyWorking = false} = {}) {
    const words = query.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean);
    const order = ORDERS[sort] || ORDERS.name;
    return presets
        .filter((preset) => category === "" || categoryOf(preset) === category)
        .filter((preset) => rating <= 0 || (shownAverage(preset.standing) ?? 0) >= rating)
        .filter((preset) => !onlyWorking || !preset.refused)
        .filter((preset) => {
            const text = words.length === 0 ? "" : searchText(preset);
            return words.every((word) => text.includes(word));
        })
        .sort((a, b) => order(a, b) || byText(a.name, b.name));
}

/**
 * Each category with how many of the presets it holds, by name.
 * @param {BrowsedPreset[]} presets
 * @returns {Array<[string, number]>}
 */
export function categoryCounts(presets) {
    /** @type {Map<string, number>} */
    const counts = new Map();
    for (const preset of presets) {
        const category = categoryOf(preset);
        counts.set(category, (counts.get(category) || 0) + 1);
    }
    return [...counts.entries()].sort((a, b) => byText(a[0], b[0]));
}

/**
 * The stars an average draws, to the nearest half star.
 * @param {number} average
 * @returns {{full: number, half: number, empty: number}}
 */
export function ratingStars(average) {
    const halves = Math.max(0, Math.min(10, Math.round(average * 2)));
    const full = Math.floor(halves / 2);
    const half = halves % 2;
    return {full, half, empty: 5 - full - half};
}
