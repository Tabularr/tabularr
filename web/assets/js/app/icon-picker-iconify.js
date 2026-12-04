/**
 * The Iconify-backed provider for the style icon picker.
 *
 * It is the one part of icon selection that needs the network. The Font Awesome and Unicode
 * choices are local.
 */
import {csrfHeaders} from "app/csrf";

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
    let searchText = query.trim();
    let selectedPrefix = null;
    let applicationPrefix = "";
    for (const prefix of ICONIFY_PREFIXES) {
        if (searchText.startsWith(prefix)) {
            applicationPrefix = prefix;
            selectedPrefix = ICONIFY_PREFIX_MAP[prefix];
            searchText = searchText.slice(prefix.length).trim();
            break;
        }
    }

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
