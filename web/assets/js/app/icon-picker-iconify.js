/**
 * The Iconify-backed provider for the style icon picker.
 *
 * It is the one part of icon selection that needs the network. The Font Awesome and Unicode
 * choices are local.
 */
import {csrfHeaders} from "app/csrf";
import {iconSearchSynonyms} from "app/font-awesome-icons";

/**
 * A search that finds fewer icons than this also searches the typed word's synonyms.
 *
 * The catalog has no way to ask for several words at once, so each synonym is one more
 * search, and a word that already fills most of the grid needs none.
 */
export const ICONIFY_FEW_ICONS = 48;

/** How many of a word's synonyms a search asks the catalog for, closest first. */
export const ICONIFY_SYNONYM_SEARCHES = 4;

export const ICONIFY_PREFIX_MAP = Object.freeze({
    "fa-solid-": "fa-solid",
    "simple-icons-": "simple-icons",
    "solar-": "solar",
    "tabler-": "tabler",
    "phosphor-": "phosphor",
    "mdi-": "mdi",
    "fa-": "fa-solid",
    "md-": "mdi",
    "si-": "simple-icons",
    "so-": "solar",
    "ti-": "tabler",
    "ph-": "phosphor",
});

export const ICONIFY_PREFIX_LABELS = Object.freeze({
    "fa-solid-": "Font Awesome Icons",
    "simple-icons-": "Simple Icons",
    "solar-": "Solar Icons",
    "tabler-": "Tabler Icons",
    "phosphor-": "Phosphor Icons",
    "mdi-": "Material Design Icons",
    "fa-": "Font Awesome Icons",
    "md-": "Material Design Icons",
    "si-": "Simple Icons",
    "so-": "Solar Icons",
    "ti-": "Tabler Icons",
    "ph-": "Phosphor Icons",
});

export const ICONIFY_PREFIXES = Object.freeze(Object.keys(ICONIFY_PREFIX_MAP));

/**
 * Translates one Iconify result back to its first application prefix, the long form such as
 * `fa-solid-`.
 *
 * @param {string} prefix
 * @param {string} name
 * @returns {string}
 */
export function iconifySpec(prefix, name) {
    const applicationPrefix = ICONIFY_PREFIXES.find((candidate) => ICONIFY_PREFIX_MAP[candidate] === prefix) || "";
    return applicationPrefix + name;
}

/**
 * @param {string} prefix
 * @param {string} name
 * @returns {string}
 */
export function iconifySvgUrl(prefix, name) {
    return "/ui/icons/iconify/"
        + encodeURIComponent(prefix) + "/"
        + encodeURIComponent(name);
}

/**
 * Checks whether one preview response lacks a successful SVG body.
 * @param {string} url
 * @param {AbortSignal} signal
 * @returns {Promise<boolean>}
 */
export async function iconifyPreviewIsUnavailable(url, signal) {
    try {
        const response = await fetch(url, {signal});
        return !response.ok || !/<svg[\s>]/i.test(await response.text());
    } catch (error) {
        return error?.name !== "AbortError";
    }
}

/**
 * Searches the supported Iconify collections through this app's icon proxy.
 *
 * The proxy asks the catalog for App\Config\SettingsRegistry::ICON_PROXY_SEARCH_LIMIT
 * results. `limit` decides only whether the answer is reported as truncated, so the two
 * are the same number.
 *
 * @param {string} query
 * @param {AbortSignal} signal
 * @param {number} [limit]
 * @returns {Promise<{
 *     icons: Array<{prefix: string, name: string}>,
 *     hasMore: boolean,
 *     prefixOnly: string,
 *     unreachable: boolean,
 * }>}
 */
export async function searchIconify(query, signal, limit = 256) {
    const {applicationPrefix, searchText} = iconifyQueryParts(query);
    const selectedPrefix = applicationPrefix ? ICONIFY_PREFIX_MAP[applicationPrefix] : null;

    if (applicationPrefix && searchText === "") {
        return {icons: [], hasMore: false, prefixOnly: applicationPrefix, unreachable: false};
    }
    if (searchText === "") {
        return {icons: [], hasMore: false, prefixOnly: "", unreachable: false};
    }

    // The proxy decides the collections and the result limit, so neither is sent. A
    // prefix narrows the search to one of them and is the only thing the caller steers.
    let url = "/ui/icons/search?query=" + encodeURIComponent(searchText);
    if (selectedPrefix) {
        url += "&prefix=" + encodeURIComponent(selectedPrefix);
    }

    // The search calls out to a public catalog, so the server takes it only with the token.
    const response = await fetch(url, {signal, headers: csrfHeaders()});
    if (!response.ok) {
        throw new Error("Icon search returned " + response.status);
    }
    // The proxy answers an unreachable catalog with the same empty 200 as a search that
    // matched nothing, so the header is the only thing that tells them apart.
    const unreachable = response.headers.get("X-Icon-Catalog") === "unreachable";
    const data = await response.json();
    const allowed = new Set(Object.values(ICONIFY_PREFIX_MAP));
    const rawIcons = data && Array.isArray(data.icons) ? data.icons : [];
    const icons = [];
    for (const rawIcon of rawIcons) {
        const separator = String(rawIcon).indexOf(":");
        if (separator <= 0) {
            continue;
        }
        const prefix = String(rawIcon).slice(0, separator);
        const name = String(rawIcon).slice(separator + 1);
        if (allowed.has(prefix) && name !== "") {
            icons.push({prefix, name});
        }
    }

    return {icons, hasMore: rawIcons.length >= limit, prefixOnly: "", unreachable};
}

/**
 * Splits a typed search into the collection prefix it starts with, if any, and its words.
 *
 * @param {string} query
 * @returns {{applicationPrefix: string, searchText: string}}
 */
function iconifyQueryParts(query) {
    const trimmed = query.trim();
    for (const prefix of ICONIFY_PREFIXES) {
        if (trimmed.startsWith(prefix)) {
            return {applicationPrefix: prefix, searchText: trimmed.slice(prefix.length).trim()};
        }
    }
    return {applicationPrefix: "", searchText: trimmed};
}

/**
 * Searches the catalog for the typed word, and for its synonyms too when the word finds few
 * icons.
 *
 * A one-word search that finds fewer than {@link ICONIFY_FEW_ICONS} icons asks the catalog
 * again for up to {@link ICONIFY_SYNONYM_SEARCHES} of the synonyms Tabularr keeps for the
 * word, one after another and within the same collection prefix. The word's own icons come
 * first and each synonym's new icons follow, up to `limit` in all. `synonyms` names the
 * synonyms that added an icon, and `word` the typed word without its collection prefix, so
 * the picker can say why those icons are there. The searches stop at a catalog that stopped
 * answering or a synonym search that failed, and keep what was found.
 *
 * @param {string} query
 * @param {AbortSignal} signal
 * @param {number} [limit]
 * @returns {Promise<{
 *     icons: Array<{prefix: string, name: string}>,
 *     hasMore: boolean,
 *     prefixOnly: string,
 *     unreachable: boolean,
 *     synonyms: string[],
 *     word: string,
 * }>}
 */
export async function searchIconifyWithSynonyms(query, signal, limit = 256) {
    const found = await searchIconify(query, signal, limit);
    const {applicationPrefix, searchText} = iconifyQueryParts(query);
    const words = searchText.split(/\s+/).filter(Boolean);
    if (found.prefixOnly || found.unreachable || found.icons.length >= ICONIFY_FEW_ICONS || words.length !== 1) {
        return {...found, synonyms: [], word: ""};
    }

    const icons = found.icons.slice();
    const seen = new Set(icons.map((icon) => icon.prefix + ":" + icon.name));
    const synonyms = [];
    for (const synonym of iconSearchSynonyms(words[0]).slice(0, ICONIFY_SYNONYM_SEARCHES)) {
        if (icons.length >= limit) {
            break;
        }
        let more;
        try {
            more = await searchIconify(applicationPrefix + synonym, signal, limit);
        } catch (error) {
            // A search a newer one replaced ends the whole search, and any other failure ends
            // only the synonyms, so the icons found so far are still shown.
            if (error?.name === "AbortError" || signal?.aborted) {
                throw error;
            }
            break;
        }
        if (more.unreachable) {
            break;
        }
        let added = false;
        for (const icon of more.icons) {
            const key = icon.prefix + ":" + icon.name;
            if (!seen.has(key) && icons.length < limit) {
                seen.add(key);
                icons.push(icon);
                added = true;
            }
        }
        if (added) {
            synonyms.push(synonym);
        }
    }

    return {icons, hasMore: found.hasMore, prefixOnly: "", unreachable: false, synonyms, word: words[0]};
}
