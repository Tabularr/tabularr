/**
 * The privacy gate's rules: what a screenshot of the showcase may never show.
 *
 * A shot may show `localhost`, a name under `example` or `example.com`, which no real machine
 * can hold, TMDB's public address, which every install's TMDB connection shows, Tabularr's own
 * websites under `tabularr.com`, which the app links to, and a path under `/media`. Every address, every other host name and every other path fails the shot, so a library
 * copied from a real machine cannot reach the website by accident.
 */

/** The host of TMDB's API, as Settings, Connections shows it. */
const TMDB_HOST = "api.themoviedb.org";

/** Tabularr's own domain, whose websites, such as presets.tabularr.com, the app links to. */
const TABULARR_DOMAIN = "tabularr.com";

/** Top-level names that mark a dotted word as a host name rather than a file name. */
const HOST_SUFFIXES = new Set([
    "com", "net", "org", "io", "dev", "app", "me", "tv", "co", "cc", "xyz", "info", "biz", "cloud",
    "online", "site", "uk", "de", "nl", "fr", "eu", "ca", "au",
    "local", "lan", "home", "internal", "intranet", "corp", "localdomain", "arpa",
]);

const IPV4 = /(?<![\d.])(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})(?!\.?\d)/g;
const IPV6_FULL = /(?<![\w:.])(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}(?![\w:])/gi;
const IPV6_SHORT = /(?<![\w:.])(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4})*)?::(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4})*)?(?![\w:])/gi;
const URL_HOST = /\b[a-z][a-z0-9+.-]*:\/\/(\[[^\]\s]*\]|[^\s/:?#[\]]+)/gi;
const HOST_PORT = /(?<![\w.:-])([a-z][a-z0-9-]*):(\d{2,5})(?![\w:])/gi;
const DOTTED_NAME = /(?<![\w.-])((?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+([a-z]{2,63}))(?![\w-]|\.[a-z0-9])/gi;
const DRIVE_PATH = /(?<![\w])[a-z]:[\\/]/gi;
const UNC_PATH = /(?<![\w\\])\\\\[^\\\s]+\\/g;
const HOME_TILDE = /(?<![\w])~[\w.-]*\//g;
// A path starts a word, so a folder name holding a slash, such as "{tvdb-1}/Season 01" inside
// a longer path, is not read as a path of its own.
const POSIX_PATH = /(?<=^|[\s("'[=,;:])\/([\w.-]+)(?:\/[^\s"'<>]*)?/g;
const PERSONAL_ROOTS = new Set(["home", "root", "Users"]);
// A path joined to the word before it, as a label beside a path reads once a block's inline text
// joins, such as "Folder/home/viewer". It is found by a root folder that a machine keeps files under.
const JOINED_ROOT = /(?<=[\p{L}\p{N}_)\]}])\/(home|root|Users|mnt|srv|opt|var|tmp|Volumes)(?=[\/\s"'<>]|$)/gu;
const FILE_URL = /\bfile:\/\/[^\s"'<>]*/gi;

/**
 * True for a host name a shot may show.
 *
 * @param {string} host
 */
export function isAllowedHost(host) {
    const name = host.toLowerCase().replace(/\.$/, "");
    return name === "localhost" || name === TMDB_HOST
        || ["example", "example.com", TABULARR_DOMAIN].some((reserved) => name === reserved || name.endsWith("." + reserved));
}

/**
 * Every private thing in one piece of text, each with the rule it broke.
 *
 * @param {string} text
 * @returns {{rule: string, match: string}[]}
 */
export function findPrivateText(text) {
    /** @type {{rule: string, match: string}[]} */
    const found = [];
    const add = (rule, match) => found.push({rule, match});

    for (const m of text.matchAll(IPV4)) {
        if (m.slice(1, 5).every((octet) => Number(octet) <= 255)) {
            add("an IPv4 address", m[0]);
        }
    }
    for (const m of text.matchAll(IPV6_FULL)) {
        add("an IPv6 address", m[0]);
    }
    for (const m of text.matchAll(IPV6_SHORT)) {
        if (m[0] !== "::") {
            add("an IPv6 address", m[0]);
        }
    }
    for (const m of text.matchAll(URL_HOST)) {
        if (!isAllowedHost(m[1])) {
            add("a host name", m[1]);
        }
    }
    for (const m of text.matchAll(HOST_PORT)) {
        if (!isAllowedHost(m[1])) {
            add("a host name", m[0]);
        }
    }
    for (const m of text.matchAll(DOTTED_NAME)) {
        if (HOST_SUFFIXES.has(m[2].toLowerCase()) && !isAllowedHost(m[1])) {
            add("a host name", m[1]);
        }
    }
    for (const m of text.matchAll(DRIVE_PATH)) {
        add("a drive letter path", m[0]);
    }
    for (const m of text.matchAll(UNC_PATH)) {
        add("a network share path", m[0]);
    }
    for (const m of text.matchAll(HOME_TILDE)) {
        add("a personal path", m[0]);
    }
    for (const m of text.matchAll(JOINED_ROOT)) {
        // A folder inside a /media path may hold spaces, so the path runs back to its /media
        // unless a line, a tab or a separator such as ", " or ": " comes between.
        const media = text.lastIndexOf("/media/", m.index);
        const insideMedia = media !== -1 && !/[\n\t]|[,;:|] /.test(text.slice(media, m.index));
        const start = Math.max(text.lastIndexOf(" ", m.index), text.lastIndexOf("\n", m.index)) + 1;
        if (!insideMedia) {
            add(PERSONAL_ROOTS.has(m[1]) ? "a personal path" : "a path outside /media", text.slice(start).split(/[\s"'<>]/)[0]);
        }
    }
    for (const m of text.matchAll(FILE_URL)) {
        if (!m[0].toLowerCase().startsWith("file:///media/")) {
            add("a file address", m[0]);
        }
    }
    for (const m of text.matchAll(POSIX_PATH)) {
        if (PERSONAL_ROOTS.has(m[1])) {
            add("a personal path", m[0]);
        } else if (m[1] !== "media") {
            add("a path outside /media", m[0]);
        }
    }

    return found;
}

/**
 * The gate's verdict over every piece of text a shot shows, as one line per finding.
 *
 * @param {string[]} texts
 * @returns {string[]}
 */
export function privacyFindings(texts) {
    const lines = [];
    for (const text of texts) {
        for (const {rule, match} of findPrivateText(text)) {
            const line = `${rule}: "${match}"`;
            if (!lines.includes(line)) {
                lines.push(line);
            }
        }
    }

    return lines;
}
