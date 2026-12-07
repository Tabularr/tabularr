/**
 * The connections each library path names, read from what the server put on the page.
 *
 * The Media Table's path bar carries every library path's media server types, and `servarr`
 * for a path with a media manager, on `data-library-path-sources`, from
 * `LibraryRepository::listPathSources()`. A connection is asked only about the paths that name
 * it, so a menu offers an action for a folder only when the path holding that folder names a
 * connection for it. This module is the one reader of that attribute.
 */

import {availableProviderServices, mediaServerTypes} from "app/service-icons";
import {toForwardSlashes} from "app/client-paths";

/**
 * Each library path's sources, or none when the page carries no path bar.
 * @returns {Record<string, unknown>}
 */
function pathSources() {
    const bar = document.getElementById("path-nav-bar");
    try {
        const parsed = JSON.parse(bar?.dataset.libraryPathSources || "{}");
        return parsed !== null && typeof parsed === "object" && !Array.isArray(parsed) ? parsed : {};
    } catch {
        return {};
    }
}

/**
 * The sources the library paths holding a folder name. A folder outside every library path
 * gets none, because the server refuses a path-scoped action there.
 * @param {string} path
 * @returns {Set<string>}
 */
function namedSources(path) {
    const p = toForwardSlashes(String(path || "")).replace(/\/+$/, "");
    /** @type {Set<string>} */
    const sources = new Set();
    if (p === "") {
        return sources;
    }
    for (const [lib, libSources] of Object.entries(pathSources())) {
        const l = toForwardSlashes(lib).replace(/\/+$/, "");
        if (l !== "" && (p === l || p.startsWith(l + "/")) && Array.isArray(libSources)) {
            libSources.forEach((source) => sources.add(String(source).toLowerCase()));
        }
    }
    return sources;
}

/**
 * Whether a usable media server holds the folder, which Deep Scan & Update reads again.
 * @param {string} path
 * @param {unknown} availableProviders the list the server sent
 * @returns {boolean}
 */
export function mediaServerCovers(path, availableProviders) {
    const named = namedSources(path);
    const usable = availableProviderServices(availableProviders);

    return mediaServerTypes().some((server) => named.has(String(server.type)) && usable.has(String(server.type)));
}

/**
 * Whether a usable media manager or media server covers the folder, so it can be asked to
 * rescan it.
 * @param {string} path
 * @param {unknown} availableProviders the list the server sent
 * @returns {boolean}
 */
export function connectionCovers(path, availableProviders) {
    return (namedSources(path).has("servarr") && availableProviderServices(availableProviders).has("servarr"))
        || mediaServerCovers(path, availableProviders);
}
