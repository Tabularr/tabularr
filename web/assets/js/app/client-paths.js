/**
 * Translates paths for display and client access, and normalizes server-form comparisons.
 * Translation reads the body's mount and filesystem settings on each call.
 * Requests and comparisons use server form. Translated paths serve display and OS operations.
 */

/**
 * Returns canonical server form for comparisons, matching PathNormalizer::normalize().
 * @param {string} value
 * @returns {string}
 */
export function normalizeServerPath(value) {
    return toForwardSlashes(String(value || "").trim()).replace(/\/+$/, "");
}

/**
 * Turns the backslashes that separate names into forward slashes, as PathNormalizer::toUnix()
 * does. Where the server runs on Windows every backslash separates names, and so it does on any
 * server in a path in the Windows form, rooted at a drive letter or a backslash-spelled share. Any
 * other path keeps its backslashes, because a Linux or macOS name may hold one.
 *
 * @param {string} path
 * @returns {string}
 */
function toForwardSlashes(path) {
    const text = String(path ?? "");
    return serverRunsOnWindows() || isWindowsForm(text) ? text.replace(/\\/g, "/") : text;
}

/**
 * The names a path holds, in order, split at the separators toForwardSlashes() reads, as
 * PathNormalizer::segments() splits them.
 *
 * @param {string} path
 * @returns {string[]}
 */
function pathSegments(path) {
    return toForwardSlashes(path).split("/").filter((part) => part !== "");
}

/**
 * The last name of a path, its file or folder name, or "" for a path that names none, such as "/".
 *
 * @param {string} path
 * @returns {string}
 */
function pathBaseName(path) {
    return pathSegments(path).pop() ?? "";
}

/**
 * The client-mount map published by the layout, from config.json's
 * `path_mappings.client_mounts`.
 *
 * @returns {Record<string, string>} client root to server path
 */
function clientMounts() {
    const raw = document.body?.dataset.clientMounts || "";
    if (raw === "") {
        return {};
    }
    try {
        const parsed = JSON.parse(raw);
        return (parsed && typeof parsed === "object") ? parsed : {};
    } catch {
        return {};
    }
}

/** @returns {boolean} */
function hasClientMounts() {
    return Object.keys(clientMounts()).length > 0;
}

/**
 * Whether the server runs on Windows, which the page publishes as the body's `data-server-windows`.
 * @returns {boolean}
 */
function serverRunsOnWindows() {
    return document.body?.dataset.serverWindows === "1";
}

/** @returns {"windows"|"posix"} */
function clientFilesystem() {
    return document.body?.dataset.clientFilesystem === "posix" ? "posix" : "windows";
}

/**
 * Rewrites a server path to the form the client sees it in, mirroring
 * MountMap::mapServerToClient(). An unmapped path is returned unchanged.
 *
 * Only a leading, segment-aligned mount root translates, and the longest matching root
 * wins. `/mnt/media2` under a mount of `z:` onto `/mnt/media` stays as it is rather than
 * becoming `z:2`, and a mount root in the middle of a path never rewrites. Keep this in
 * step with the PHP side. Both are pinned against
 * `tests/Fixtures/path-display-vectors.json`.
 *
 * @param {string} path
 * @returns {string}
 */
function toClientPath(path) {
    let bestPrefix = null;
    let bestRoot = "";
    for (const [prefix, mount] of Object.entries(clientMounts())) {
        const root = String(mount).replace(/\/+$/, "");
        if (root === "" || !(path === root || path.startsWith(root + "/"))) {
            continue;
        }
        if (root.length > bestRoot.length) {
            bestPrefix = prefix;
            bestRoot = root;
        }
    }
    if (bestPrefix === null) {
        return path;
    }
    const translated = bestPrefix + path.slice(bestRoot.length);
    return clientFilesystem() === "windows" ? translated.replace(/\//g, "\\") : translated;
}

/**
 * Returns the presentation form of a path, with one separator style throughout chosen from
 * the path's own root.
 *
 * It mirrors PathNormalizer::forDisplay(), which carries the reasoning. The app builds paths
 * with "/", so a Windows-rooted path reaches a view half converted, as
 * "C:\ProgramData\Tabularr/logs". "\" is a legal character in a POSIX filename, so the
 * rewrite runs one way only, inside a drive-rooted or UNC path. A "//nas/media" path is a
 * share where the server runs on Windows, which stores "\\nas\media" so, and a path of its
 * own anywhere else.
 *
 * The result is for display, and the function is idempotent.
 *
 * @param {string} path
 * @returns {string}
 */
function forDisplay(path) {
    if (typeof path !== "string" || path === "") {
        return "";
    }
    return isShownWindowsForm(path) ? path.replace(/\//g, "\\") : path;
}

/**
 * Returns the separator a path is shown with, decided by the path's own root.
 *
 * It mirrors PathNormalizer::displaySeparator() and serves the places a path is rebuilt from
 * segments, such as a breadcrumb, rather than rewritten whole.
 *
 * @param {string} path
 * @returns {"\\"|"/"}
 */
function displaySeparator(path) {
    return isShownWindowsForm(path) ? "\\" : "/";
}

/**
 * Says whether a path is shown with backslashes, as PathNormalizer::forDisplay() decides: a
 * path in the Windows form, and a "//" share where the server runs on Windows, which the layout
 * publishes as the body's `data-server-windows`.
 *
 * @param {string} path
 * @returns {boolean}
 */
function isShownWindowsForm(path) {
    return isWindowsForm(path) || (path.startsWith("//") && serverRunsOnWindows());
}

/**
 * Says whether a path is rooted the way Windows roots one, with a drive letter or a
 * backslash-spelled UNC share.
 *
 * A "//nas/media" spelling does not match, because it is a legal POSIX path with nothing to
 * rewrite.
 *
 * @param {string} path
 * @returns {boolean}
 */
function isWindowsForm(path) {
    return /^[A-Za-z]:([\\/]|$)/.test(path) || path.startsWith("\\\\");
}

/**
 * Says whether a path is displayed in client form, which Settings, Media Table, "Show
 * paths as" decides. It mirrors PathDisplay::isClientMode().
 *
 * @returns {boolean}
 */
function isClientPathDisplay() {
    return document.body?.dataset.pathDisplay === "client";
}

/**
 * Renders one path the way the person chose to read paths, mirroring
 * PathDisplay::display().
 *
 * Server mode, an unmapped path and a deployment with no mappings all skip the translation,
 * so a caller never has to ask which case it is in. Every branch still goes through
 * `forDisplay()`, so each one lands on the same separator style.
 *
 * @param {string} path
 * @returns {string}
 */
function displayPath(path) {
    if (typeof path !== "string" || path === "") {
        return "";
    }
    return forDisplay(isClientPathDisplay() ? toClientPath(path) : path);
}

/** Whether this client opens a server path as it is, which the Linux window does. */
let serverPathsAreLocal = false;

/**
 * Says whether this client opens a server path as it is, skipping `client_mounts`.
 *
 * The Linux window runs on the server's own machine, so a mount written for another computer
 * would hand it a path that machine does not have. desktop-shell.js sets it from `shell_info`.
 *
 * @param {boolean} local
 */
function setServerPathsAreLocal(local) {
    serverPathsAreLocal = local === true;
}

/**
 * Returns the form of a path the client OS can open, which is the only form a path leaves
 * desktop-shell.js and desktop-drag.js in.
 *
 * The consumer is the client rather than the server. Every path those modules emit is handed
 * to the person's own machine, to ShellExecute, to the OS chooser, to the file manager, or
 * into the drag's CF_HDROP. The DOM carries server form, because `data-file-path` is what the
 * server speaks and the header of this module states that a translated path never goes back
 * into a request or a `data-*` lookup. A deployment whose media lives on a NAS the desktop
 * mounts at a drive letter would otherwise hand Windows a path no shell verb and no drop
 * target can resolve, which looks like a broken drag.
 *
 * `toClientPath()` translates unconditionally and leaves an unmapped path alone, so the
 * packaged desktop app, with the backend and the shell on one machine and no `client_mounts`
 * configured, passes everything through. It is idempotent, because a path already in client
 * form matches no server mount root and comes back as it went in.
 *
 * The separator is part of the form. `toClientPath()` spells a translated path with "\",
 * while an untranslated one keeps what the app built it with, and the app builds with "/",
 * so a locally configured Windows library arrives as `F:/Youtube/…`. `CreateFile` accepts
 * that and the shell does not reliably, CF_HDROP least of all. `forDisplay()` settles both
 * cases on one separator and rewrites only inside a drive-rooted or UNC path, so a POSIX
 * path on Linux, where "\" is a legal filename character, is left as it is.
 *
 * A client that {@link setServerPathsAreLocal} marks local skips the translation.
 *
 * @param {string} path a server-form path
 * @returns {string}
 */
function forClientOs(path) {
    return forDisplay(serverPathsAreLocal ? path : toClientPath(path));
}

/**
 * The name of the system the browser runs on, read from the browser's own platform, or "" when
 * it names none of the three.
 *
 * @param {{platform?: string, userAgentData?: {platform?: string}} | undefined} nav
 * @returns {string}
 */
function browserSystemName(nav) {
    const platform = String(nav?.userAgentData?.platform || nav?.platform || "");
    if (/^Win/i.test(platform)) {
        return "Windows";
    }
    if (/^(Mac|macOS|iPhone|iPad|iPod)/i.test(platform)) {
        return "macOS";
    }
    return /Linux|X11/i.test(platform) && !/Android/i.test(platform) ? "Linux" : "";
}

/**
 * The heading over a Copy submenu's client path rows: Client, the word Client Path
 * Translation uses, and the browser's system after it, as "Client (Windows)". A browser
 * on a system the platform does not name reads "Client" alone.
 *
 * @param {{platform?: string, userAgentData?: {platform?: string}}} [nav]
 * @returns {string}
 */
function clientPathHeading(nav = /** @type {any} */ (globalThis.navigator)) {
    const system = browserSystemName(nav);
    return system === "" ? "Client" : `Client (${system})`;
}

export {
    browserSystemName,
    clientFilesystem,
    clientPathHeading,
    clientMounts,
    displayPath,
    displaySeparator,
    forClientOs,
    forDisplay,
    hasClientMounts,
    isClientPathDisplay,
    pathBaseName,
    pathSegments,
    serverRunsOnWindows,
    setServerPathsAreLocal,
    toClientPath,
    toForwardSlashes,
};
