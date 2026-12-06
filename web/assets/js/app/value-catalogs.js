/**
 * The value catalogs a token field suggests from, fetched from `/ui/value-catalogs` and kept
 * for the page, and the groups its menu shows for a query.
 *
 * A catalog is a supplied list of entries plus the values the library holds, or `null` when
 * it has no library source. A menu lists both groups by name. An entry with members, such as
 * `@video`, stands for several values and is kept apart in `groups`, because it is neither in
 * the library nor out of it. A catalog with `hideValues` holds values a person never reads, so
 * only names show. A catalog of {@link ROW_ID_CATALOGS} holds row ids, so what a person types in
 * its field is always a name. An entry that is not `offered` names a stored value and is in no
 * menu, and `gone` names a stored value the catalog does not hold. docs/STYLE_GUIDELINES.md "Value catalogs" has the endpoint.
 */

import {requestJson} from "app/json-request";

/**
 * @typedef {{value: string, label: string, aliases?: string[], members?: string[], detail?: string, badge?: string}} CatalogEntry
 * @typedef {{entries: CatalogEntry[], library: string[] | null, groups?: CatalogEntry[], hidden?: CatalogEntry[], hideValues?: boolean, gone?: string}} Catalog
 * @typedef {{value: string, label: string, code: string, tooltip?: string, badge?: string}} MenuItem
 * @typedef {{heading: string, items: MenuItem[]}} MenuGroup
 * @typedef {{value: string, label?: string, detail?: string}} LibraryItem
 * @typedef {{items: LibraryItem[], heading?: string}} LibraryResult
 */

/** The catalogs whose values are row ids, as ValueCatalog::holdsRowIds() names them. */
export const ROW_ID_CATALOGS = Object.freeze(["connection", "library"]);

/** @type {Map<string, Promise<Catalog | null>>} */
const requests = new Map();

/** @type {Map<string, Catalog>} */
const loaded = new Map();

/** @type {Map<string, Set<(catalog: Catalog) => void>>} */
const listeners = new Map();

/**
 * Starts fetching the catalogs a page is about to show, in one request. A catalog is fetched
 * once per page, and a failed one is fetched again on the next call.
 * @param {string[]} ids
 * @returns {Promise<void>}
 */
export function prefetchValueCatalogs(ids) {
    const missing = [...new Set(ids.filter((id) => typeof id === "string" && id !== "" && !requests.has(id)))];
    if (missing.length > 0) {
        const url = "/ui/value-catalogs?ids=" + missing.map(encodeURIComponent).join(",");
        const request = requestJson(url, {headers: {Accept: "application/json"}})
            .then((response) => {
                if (!response.ok) {
                    throw new Error(response.message);
                }
                return response.data;
            })
            .then((body) => body === null ? null : (body && typeof body.catalogs === "object" && body.catalogs) || {})
            .catch((error) => {
                console.warn("[valueCatalogs] Value catalogs failed to load:", missing.join(","), error);
                return null;
            });
        for (const id of missing) {
            requests.set(id, request.then((all) => {
                const catalog = all ? normalizeCatalog(all[id]) : null;
                if (catalog) {
                    loaded.set(id, catalog);
                    [...(listeners.get(id) || [])].forEach((listener) => listener(catalog));
                } else {
                    requests.delete(id);
                }
                return catalog;
            }));
        }
    }
    const pending = ids.map((id) => requests.get(id)).filter((request) => request !== undefined);
    return Promise.all(pending).then(() => undefined);
}

/**
 * The catalog with this id once it has loaded, or null.
 * @param {string} id
 * @returns {Catalog | null}
 */
export function loadedValueCatalog(id) {
    return loaded.get(id) || null;
}

/**
 * Calls the listener each time this catalog lands, including after it is forgotten and
 * fetched again, so a field built before anything asked for it can name its tokens. Returns
 * the function that stops the calls.
 * @param {string} id
 * @param {(catalog: Catalog) => void} listener
 * @returns {() => void}
 */
export function onValueCatalogLoaded(id, listener) {
    const waiting = listeners.get(id) || new Set();
    listeners.set(id, waiting);
    waiting.add(listener);
    return () => {
        waiting.delete(listener);
    };
}

/**
 * Forgets one fetched catalog, so the next field that needs it fetches it again. A page calls
 * it when the data behind a catalog changes, as an edited extension group does.
 * @param {string} id
 */
export function forgetValueCatalog(id) {
    requests.delete(id);
    loaded.delete(id);
}

/** Forgets every fetched catalog and every listener. Tests call it between cases. */
export function clearValueCatalogCache() {
    requests.clear();
    loaded.clear();
    listeners.clear();
}

/** @param {*} raw @returns {Catalog | null} */
function normalizeCatalog(raw) {
    if (!raw || !Array.isArray(raw.entries)) {
        return null;
    }
    const all = raw.entries
        .filter((entry) => entry && typeof entry.value === "string" && entry.value !== "")
        .map((entry) => {
            const members = Array.isArray(entry.members) ? entry.members.map(String) : [];
            return {
                value: entry.value,
                label: typeof entry.label === "string" && entry.label !== "" ? entry.label : entry.value,
                aliases: Array.isArray(entry.aliases) ? entry.aliases.map(String) : [],
                ...(members.length > 0 ? {members, detail: typeof entry.detail === "string" ? entry.detail : ""} : {}),
            };
        });
    const unoffered = new Set(raw.entries.filter((entry) => entry?.offered === false).map((entry) => entry.value));
    const entries = all.filter((entry) => !entry.members && !unoffered.has(entry.value));
    const groups = all.filter((entry) => entry.members);
    const hidden = all.filter((entry) => unoffered.has(entry.value));
    const library = Array.isArray(raw.library) ? raw.library.map(String).filter((value) => value !== "") : null;
    return {
        entries, library, groups,
        ...(hidden.length > 0 ? {hidden} : {}),
        ...(raw.hideValues === true ? {hideValues: true} : {}),
        ...(typeof raw.gone === "string" && raw.gone !== "" ? {gone: raw.gone} : {}),
    };
}

/**
 * The entry or group entry whose value equals this one, compared case-insensitively, or null.
 * @param {Catalog | null} catalog
 * @param {string} value
 * @returns {CatalogEntry | null}
 */
export function catalogEntryFor(catalog, value) {
    const needle = value.toLowerCase();
    const same = (entry) => entry.value.toLowerCase() === needle;
    return catalog?.entries.find(same) || catalog?.groups?.find(same) || catalog?.hidden?.find(same) || null;
}

/**
 * The value whose name is this text: the one with exactly that name, or the one whose name
 * differs in letter case alone. A name that two have stands for neither.
 * @param {Array<{value: string|number, label: string}>} items
 * @param {string} name
 * @returns {string | null}
 */
export function valueNamed(items, name) {
    const text = name.trim();
    const close = items.filter((item) => item.label.trim().toLowerCase() === text.toLowerCase());
    const exact = close.filter((item) => item.label.trim() === text);
    const named = exact.length > 0 ? exact : close;
    return named.length === 1 ? String(named[0].value) : null;
}

/**
 * What a page shows for a row id before its catalog loads, because an id can be the name of
 * another row.
 */
export const UNNAMED = "…";

/**
 * What a page shows for a row id of one catalog, also for one whose row was removed.
 * @param {string} catalogId
 * @param {string} value
 * @returns {string}
 */
export function rowIdName(catalogId, value) {
    const catalog = loadedValueCatalog(catalogId);
    return catalogEntryFor(catalog, value)?.label || catalog?.gone || UNNAMED;
}

/**
 * The catalog's group entries for a query under a `Groups` heading, or none. A group shows
 * whatever the checkbox says, and its row names its members on hover. Typing `@` therefore
 * narrows the menu to groups, because no other entry holds one.
 *
 * @param {Catalog | null} catalog
 * @param {string[]} chosen
 * @param {string} query
 * @returns {MenuGroup[]}
 */
export function memberGroups(catalog, chosen, query) {
    const q = query.trim().toLowerCase();
    const taken = new Set(chosen.map((value) => value.toLowerCase()));
    const items = (catalog?.groups || [])
        .filter((entry) => !taken.has(entry.value.toLowerCase()) && matchesQuery(entry, q))
        .map((entry) => ({value: entry.value, label: entry.label, code: entry.detail || "", tooltip: (entry.members || []).join(", ")}));
    return items.length > 0 ? [{heading: "Groups", items}] : [];
}

/**
 * The code a menu row or a token shows after the name: the value, unless it equals the name
 * or the catalog hides its values.
 * @param {Catalog | null} catalog
 * @param {string} value
 * @param {string} label
 * @returns {string}
 */
export function shownCode(catalog, value, label) {
    return catalog?.hideValues === true || label === value ? "" : value;
}

/**
 * The entries that match a query and are not chosen, with the entries the query names first:
 * an exact value or alias, then a name that starts with it.
 * @template {CatalogEntry} T
 * @param {T[]} entries
 * @param {Set<string>} taken the chosen values, lowercase
 * @param {string} q          the query, lowercase
 * @param {boolean} namesOnly    whether the values are ids, which a query never names
 * @returns {T[]}
 */
function rankedMatches(entries, taken, q, namesOnly) {
    return entries
        .filter((entry) => !taken.has(entry.value.toLowerCase()) && matchesQuery(entry, q, namesOnly))
        .map((entry, index) => ({entry, index, rank: matchRank(entry, q, namesOnly)}))
        .sort((a, b) => a.rank - b.rank || a.index - b.index)
        .map(({entry}) => entry);
}

/**
 * The menu's groups for a query: the library's values, then the rest of the supplied list,
 * each by name. Chosen values are left out, compared case-insensitively, and the entries the
 * query names come first in their group.
 *
 * @param {Catalog} catalog
 * @param {string[]} chosen
 * @param {string} query
 * @param {boolean} showOutside
 * @param {boolean} [namesOnly] whether the values are ids, which a query never names
 * @returns {MenuGroup[]}
 */
export function suggestionGroups(catalog, chosen, query, showOutside, namesOnly = false) {
    const q = query.trim().toLowerCase();
    const taken = new Set(chosen.map((value) => value.toLowerCase()));
    const byName = (a, b) => a.label.localeCompare(b.label);
    const finish = (entries) => rankedMatches(entries, taken, q, namesOnly)
        .map((entry) => ({value: entry.value, label: entry.label, code: shownCode(catalog, entry.value, entry.label), ...(entry.badge ? {badge: entry.badge} : {})}));

    if (catalog.library === null) {
        return [{heading: "", items: finish([...catalog.entries].sort(byName))}];
    }
    const inLibrary = new Set(catalog.library.map((value) => value.toLowerCase()));
    const library = finish(catalog.library.map((value) => catalogEntryFor(catalog, value) || {value, label: value, aliases: []}).sort(byName));
    if (!showOutside) {
        return [{heading: "", items: library}];
    }
    const outside = finish(catalog.entries.filter((entry) => !inLibrary.has(entry.value.toLowerCase())).sort(byName));
    const groups = [];
    if (library.length > 0) {
        groups.push({heading: "In the Library", items: library});
    }
    if (outside.length > 0) {
        groups.push({heading: "Not in the Library", items: outside});
    }
    return groups;
}

/**
 * Orders a host's library values by the name the catalog gives them. A regional tag the
 * catalog lacks, such as `en-PH`, follows its base language, and a value the catalog cannot
 * name sorts by its own label or value.
 * @template {{value: string, label?: string}} T
 * @param {T[]} items
 * @param {Catalog | null} catalog
 * @returns {T[]}
 */
function byCatalogName(items, catalog) {
    /** @param {T} item @returns {[string, number]} */
    const place = (item) => {
        const own = catalogEntryFor(catalog, item.value);
        if (own) {
            return [own.label, 0];
        }
        const base = catalogEntryFor(catalog, item.value.split(/[-_]/)[0]);
        return base ? [base.label, 1] : [item.label || item.value, 0];
    };
    return items
        .map((item, index) => ({item, index, at: place(item)}))
        .sort((a, b) => a.at[0].localeCompare(b.at[0]) || a.at[1] - b.at[1] || a.index - b.index)
        .map(({item}) => item);
}

/**
 * The menu's groups when the host supplies the library: its items as they are stored, named
 * by the catalog where it holds them, then the catalog's other entries, each by name. Without a catalog the items form one list in the host's order. A heading the
 * host gives replaces "In the Library".
 *
 * @param {Catalog | null} catalog
 * @param {LibraryResult} library
 * @param {string[]} chosen
 * @param {string} query
 * @param {boolean} showOutside
 * @param {(value: string) => string | null} [catalogValue] the value this field stores for an entry, or null to leave it out
 * @param {boolean} [namesOnly] whether the values are ids, which a query never names
 * @returns {MenuGroup[]}
 */
export function libraryGroups(catalog, library, chosen, query, showOutside, catalogValue = (value) => value, namesOnly = false) {
    const q = query.trim().toLowerCase();
    const taken = new Set(chosen.map((value) => value.toLowerCase()));
    const finish = (entries) => rankedMatches(entries, taken, q, namesOnly)
        .map((entry) => ({value: entry.value, label: entry.label, code: entry.code}));

    // A host whose entries each name what holds them, such as a library folder its library, keeps
    // its own order and shows that name beside each entry, where a query finds it too.
    if (catalog === null && library.items.some((item) => item.detail)) {
        const items = finish(library.items.map((item) => ({
            value: item.value,
            label: item.label || item.value,
            aliases: item.detail ? [item.detail] : [],
            code: item.detail || "",
        })));
        return items.length > 0 ? [{heading: library.heading || "", items}] : [];
    }
    const stored = byCatalogName(library.items, catalog).map((item) => {
        const entry = catalogEntryFor(catalog, item.value);
        const label = entry ? entry.label : (item.label || item.value);
        return {value: item.value, label, aliases: entry?.aliases || [], code: entry ? shownCode(catalog, item.value, entry.label) : ""};
    });
    const inLibrary = finish(stored);
    const heading = library.heading || "";
    if (catalog === null || !showOutside) {
        return [{heading, items: inLibrary}];
    }
    const held = new Set(stored.map((item) => item.value.toLowerCase()));
    const outside = finish(catalog.entries
        .map((entry) => ({...entry, value: catalogValue(entry.value)}))
        .filter((entry) => entry.value !== null && !held.has(entry.value.toLowerCase()))
        .map((entry) => ({...entry, code: shownCode(catalog, entry.value, entry.label)}))
        .sort((a, b) => a.label.localeCompare(b.label)));
    const groups = [];
    if (inLibrary.length > 0) {
        groups.push({heading: heading || "In the Library", items: inLibrary});
    }
    if (outside.length > 0) {
        groups.push({heading: "Not in the Library", items: outside});
    }
    return groups;
}

/**
 * Whether an entry holds the query in its value, its label or one of its aliases.
 * @param {CatalogEntry} entry
 * @param {string} q the query, lowercase
 * @param {boolean} [namesOnly] whether the value is an id, which a query never names
 * @returns {boolean}
 */
function matchesQuery(entry, q, namesOnly = false) {
    return q === ""
        || (!namesOnly && entry.value.toLowerCase().includes(q))
        || entry.label.toLowerCase().includes(q)
        || (entry.aliases || []).some((alias) => alias.toLowerCase().includes(q));
}

/**
 * How closely the query names an entry: 0 when its value or an alias equals the query, 1 when
 * its name starts with it, and 2 otherwise and for an empty query. Where the value is an id, 0
 * is its name.
 * @param {CatalogEntry} entry
 * @param {string} q the query, lowercase
 * @param {boolean} [namesOnly] whether the value is an id, which a query never names
 * @returns {number}
 */
export function matchRank(entry, q, namesOnly = false) {
    if (q === "") {
        return 2;
    }
    if (namesOnly) {
        const name = entry.label.toLowerCase();
        return name === q ? 0 : (name.startsWith(q) ? 1 : 2);
    }
    if (entry.value.toLowerCase() === q || (entry.aliases || []).some((alias) => alias.toLowerCase() === q)) {
        return 0;
    }
    return entry.label.toLowerCase().startsWith(q) ? 1 : 2;
}
