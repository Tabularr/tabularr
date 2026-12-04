/**
 * Namespaced, leveled debug logging for the browser-side JS, matching
 * App\Core\Utils\Logger's debug, verbose, info, warning and error levels.
 *
 * Each module takes its own named channel, so logging is toggled per feature area rather
 * than for everything at once. An override is stored in localStorage, so a channel stays
 * enabled across a reload with no UI toggle.
 *
 * A module builds its logger with `createLogger(channel, description)` and calls
 * `log.debug(message, data)`, which mirrors `$this->logger->debug($msg)` in PHP.
 *
 * main.js exposes the controls as `mediaUi.debug`, because this module never touches
 * `window`. `enable(channel)` shows debug and above, `enable(channel, "verbose")` shows
 * verbose and above, `disable(channel)` returns the channel to the quiet default, `list()`
 * reports every known channel with its level, and `reset()` clears every override.
 */

/* eslint-disable no-console -- this module is the browser-side debug logger, and console output is its purpose. */

const STORAGE_KEY = "jsDebugChannels";

/** Mirrors App\Core\Utils\Logger's level order, where a lower number is more verbose. */
/** @type {Record<string, number>} */
const LEVELS = {debug: 1, verbose: 2, info: 3, warning: 4, error: 5, silent: 6};

/** The level a channel sits at until it is enabled, which keeps normal use quiet. */
const DEFAULT_LEVEL = "warning";

/** @type {Map<string, string>} channel name -> description, populated by createLogger(). */
const registry = new Map();

/**
 * Cache of the localStorage overrides, so a debug call in a hot loop such as per-row-batch
 * timing is a plain object lookup rather than a localStorage.getItem and a JSON.parse.
 *
 * Storage is read once per page load, and enable, disable and reset write this cache
 * directly, so it never goes stale within the tab.
 * @type {Record<string, string> | null}
 */
let overridesCache = null;

/** @returns {Record<string, string>} */
function loadOverrides() {
    if (overridesCache) {
        return overridesCache;
    }
    try {
        const raw = localStorage.getItem(STORAGE_KEY);
        overridesCache = raw ? JSON.parse(raw) : {};
    } catch {
        overridesCache = {};
    }
    return overridesCache ?? {};
}

/** @param {Record<string, string>} overrides */
function saveOverrides(overrides) {
    overridesCache = overrides;
    try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(overrides));
    } catch {
        // localStorage is unavailable or full. The overrides still work for this tab
        // through the cache, and do not survive a reload.
    }
}

/** @param {string} channel @returns {number} */
function effectiveLevel(channel) {
    const name = loadOverrides()[channel] || DEFAULT_LEVEL;
    return LEVELS[name] ?? LEVELS[DEFAULT_LEVEL];
}

/** @param {string} level @returns {"log"|"info"|"warn"|"error"} */
function consoleMethodFor(level) {
    if (level === "error") {
        return "error";
    }
    if (level === "warning") {
        return "warn";
    }
    if (level === "info") {
        return "info";
    }
    return "log"; // debug, verbose — no console.debug/verbose distinction worth making here.
}

/**
 * @param {string} channel a short, stable name, shown as a `[channel]` prefix and used as
 *   the toggle key from the console, as in mediaUi.debug.enable(channel)
 * @param {string} [description] one line shown by mediaUi.debug.list(), saying what this
 *   channel covers
 * @returns {{debug: (...args: unknown[]) => void, verbose: (...args: unknown[]) => void,
 *            info: (...args: unknown[]) => void, warning: (...args: unknown[]) => void,
 *            error: (...args: unknown[]) => void}}
 */
export function createLogger(channel, description = "") {
    if (!registry.has(channel)) {
        registry.set(channel, description);
    }

    /** @param {string} level */
    const at = (level) => (/** @type {unknown[]} */ ...args) => {
        if (LEVELS[level] < effectiveLevel(channel)) {
            return;
        }
        console[consoleMethodFor(level)](`[${channel}]`, ...args);
    };

    return {
        debug: at("debug"),
        verbose: at("verbose"),
        info: at("info"),
        warning: at("warning"),
        error: at("error"),
    };
}

/** @param {string} channel @param {string} [level] */
export function enableDebugChannel(channel, level = "debug") {
    if (!(level in LEVELS)) {
        console.warn(`[debug] Unknown level "${level}" — use one of: ${Object.keys(LEVELS).join(", ")}`);
        return;
    }
    const overrides = {...loadOverrides(), [channel]: level};
    saveOverrides(overrides);
    console.info(`[debug] "${channel}" set to "${level}" (persists across reloads — mediaUi.debug.disable("${channel}") to undo).`);
}

/** The level a channel's override names, or "" when it sits at the default. @param {string} channel @returns {string} */
export function debugChannelOverride(channel) {
    return loadOverrides()[channel] || "";
}

/** @param {string} channel */
export function disableDebugChannel(channel) {
    const overrides = {...loadOverrides()};
    delete overrides[channel];
    saveOverrides(overrides);
    console.info(`[debug] "${channel}" reset to the default ("${DEFAULT_LEVEL}").`);
}

export function resetDebugChannels() {
    saveOverrides({});
    console.info("[debug] All channel overrides cleared.");
}

/** @returns {{channel: string, level: string, overridden: boolean, description: string}[]} */
export function listDebugChannels() {
    const overrides = loadOverrides();
    const rows = Array.from(registry.entries())
        .map(([channel, description]) => ({
            channel,
            level: overrides[channel] || DEFAULT_LEVEL,
            overridden: Boolean(overrides[channel]),
            description,
        }))
        .sort((left, right) => left.channel.localeCompare(right.channel));
    if (console.table) {
        console.table(rows);
    } else {
        rows.forEach((row) => console.log(row));
    }
    return rows;
}
