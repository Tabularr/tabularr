/**
 * Core utilities shared across the app: the shared constants, HTML escaping, the preset and
 * error helpers, the debug logging bridge, the address a player plays a file from, and the
 * unauthenticated-response guard.
 */

import {appState} from "app/state";
import {getPageId} from "app/page-init";

// --- Shared constants ---

export const SHOW_ALL_FILTER_PRESET_ID = "__none__";
export const ALL_LIBRARIES_ID = "__all__";
export const SIMPLE_COLUMN_PRESET_ID = "__none__";

/**
 * Whether a column preset is a built-in one, which is not saved and cannot be edited.
 *
 * @param {string} id
 * @returns {boolean}
 */
export function isBuiltInColumnPreset(id) {
    return id === SIMPLE_COLUMN_PRESET_ID;
}
export const UNSAVED_COLUMN_PRESET_ID = "__unsaved__";
export const DETAIL_REQUEST_TIMEOUT_MS = 15000;
// Hard ceiling on the height the media grid's spacer asks the browser to lay out. Gecko
// stores a layout coordinate in nscoord, whose maximum of 2^30 - 1 app units at 60 app units
// per CSS px is 17,895,697 px. Past it Firefox cannot represent the scroll range: the thumb is
// the wrong size and a mid-library position is unreachable. Chromium caps at about
// 33,554,428 px.
//
// 15,000,000 sits under both with room for the header. It applies in every browser rather than
// behind a check on the user agent, so the compressed geometry of app/grid-geometry gets
// coverage everywhere. At 36 px per row the uncompressed geometry covers up to 416,666 rows,
// and compression engages above that. This constant is JS only. There is no PHP twin and
// MirroredConstantsTest does not read it.
export const VIRTUAL_SCROLL_MAX_CONTENT_PX = 15000000;
// The app's display name. AppVersion::NAME is the authority, and MirroredConstantsTest
// holds this copy to it.
export const APP_NAME = "Tabularr";

// --- HTML escaping ---

/** @param {*} value */
export function escapeHtml(value) {
    return plainText(String(value))
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#39;");
}

/**
 * A name that a text carries, such as the name of a library, title, folder, file, tag, or
 * connection, between a first strong isolate and a pop directional isolate. A name in a
 * right-to-left script, or one that holds a direction override, then keeps its own direction and
 * leaves the words around it in theirs. It is for a text that is set as text, such as a toast, a
 * confirmation, or a `textContent`, and HTML takes `nameHtml()`, which copies without the marks.
 *
 * @param {*} value
 * @returns {string}
 */
export function isolate(value) {
    const text = String(value);
    const {stray, open} = isolateBalance(text);

    return "\u{2068}" + "\u{2068}".repeat(stray) + text + "\u{2069}".repeat(open) + "\u{2069}";
}

/**
 * How many isolates a text opens with U+2066, U+2067, or U+2068 and leaves open, and how many
 * U+2069 in it close none. A text with either would take the close of the isolate around it, or
 * close it early, so an override in it would turn the rest of the line around.
 *
 * @param {string} text
 * @returns {{stray: number, open: number}}
 */
function isolateBalance(text) {
    let open = 0;
    let stray = 0;
    for (const character of text) {
        if (character === "\u{2066}" || character === "\u{2067}" || character === "\u{2068}") {
            open++;
        } else if (character === "\u{2069}") {
            if (open > 0) {
                open--;
            } else {
                stray++;
            }
        }
    }
    return {stray, open};
}

/**
 * Escaped text inside an isolating `<bdi>` element that closes each isolate the text leaves open
 * and meets each stray U+2069, in generated content that base.css draws from `data-bidi-close`
 * and `data-bidi-open` and a person never copies, as `ViewEscape::isolated()` does in PHP.
 *
 * @param {*} value
 * @returns {string}
 */
function isolatedHtml(value) {
    const text = String(value ?? "");
    const {stray, open} = isolateBalance(text);
    const marks = (stray > 0 ? ` data-bidi-open="${"\u{2068}".repeat(stray)}"` : "")
        + (open > 0 ? ` data-bidi-close="${"\u{2069}".repeat(open)}"` : "");

    return `<bdi${marks}>${escapeHtml(text)}</bdi>`;
}

/**
 * A name the page shows, in a sentence or alone, escaped as HTML inside an isolating `<bdi>`
 * element, as `App\Web\Presenters\ViewEscape::name()` writes it in PHP. The page copies the name
 * as it is.
 *
 * @param {*} value
 * @returns {string}
 */
export function nameHtml(value) {
    return isolatedHtml(value);
}

/**
 * The parts of one line, such as a size, a date, and a count, escaped as HTML with each part in
 * its own `<span>`, for an element that carries the `parts` class, which sets the parts apart by
 * one gap rather than by a dot, as `App\Web\Presenters\LineParts::html()` writes it in PHP. A
 * space stands between two parts, which the flex line lays out as nothing and a screen reader
 * reads, and a part that is empty is left out, so no gap stands alone.
 *
 * @param {Array<*>} parts
 * @returns {string}
 */
export function partsHtml(parts) {
    return parts.map((part) => String(part ?? "")).filter((part) => part.trim() !== "").map((part) => `<span>${escapeHtml(part)}</span>`).join(" ");
}

/**
 * The parts of one line as `partsHtml()` writes them, for parts that are already HTML, such as a
 * name written by `nameHtml()` or a chip written by `badgeHtml()`, as
 * `App\Web\Presenters\LineParts::htmlOf()` writes them in PHP.
 *
 * @param {Array<string>} htmlParts
 * @returns {string}
 */
export function partsHtmlOf(htmlParts) {
    return htmlParts.filter((part) => String(part ?? "").trim() !== "").map((part) => `<span>${part}</span>`).join(" ");
}

/**
 * The name of a field with the group it belongs to, such as "Video Width" or "Audio Track 2
 * Language", as `App\Web\Presenters\FieldName::of()` writes it in PHP. The words of the parts
 * follow one another with a space, and a word that ends one part and starts the next is said
 * once, so File and File Size read "File Size".
 *
 * @param {...*} parts
 * @returns {string}
 */
export function groupedFieldName(...parts) {
    let name = "";
    for (const value of parts) {
        const part = String(value ?? "").trim();
        if (part === "") {
            continue;
        }
        const last = name.split(" ").pop() || "";
        const [first, ...rest] = part.split(" ");
        name = name === "" ? part
            : last.toLowerCase() === first.toLowerCase() ? [name, ...rest].join(" ")
            : `${name} ${part}`;
    }
    return name;
}

/**
 * Fills an element with a `parts` line that holds the parts of one line, each in its own
 * `<span>`, as `partsHtml()` writes them, for an element a script fills with `textContent`. The
 * line is an element of its own inside the element, so the element keeps its own look.
 *
 * @param {HTMLElement} element
 * @param {Array<*>} parts
 * @param {{cut?: boolean}} [options] `cut` keeps the line on one line, cut with an ellipsis
 */
export function setParts(element, parts, {cut = false} = {}) {
    const line = document.createElement("span");
    line.className = cut ? "parts parts--cut" : "parts";
    const nodes = [];
    for (const part of parts.map((value) => String(value ?? "")).filter((value) => value.trim() !== "")) {
        const span = document.createElement("span");
        span.textContent = part;
        nodes.push(...(nodes.length > 0 ? [" ", span] : [span]));
    }
    line.replaceChildren(...nodes);
    element.replaceChildren(...(nodes.length > 0 ? [line] : []));
}

/**
 * A file or folder path shown as the disk has it, escaped as HTML with each name between two
 * separators inside an isolating `<bdi>` element, as `App\Web\Presenters\ViewEscape::shownPath()`
 * writes it in PHP. A direction override in one folder's name then turns only that name around,
 * and the page copies the path exactly as it is on disk.
 *
 * @param {*} path
 * @returns {string}
 */
export function pathHtml(path) {
    return pathParts(path).map((part) => (part === "/" || part === "\\" ? part : isolatedHtml(part))).join("");
}

/**
 * A file or folder path in a text that is set as text, such as a tooltip or a toast, with each
 * name between two separators inside its own pair of isolating marks, as `pathHtml()` isolates
 * each name in HTML.
 *
 * @param {*} path
 * @returns {string}
 */
export function isolatePath(path) {
    return pathParts(path).map((part) => (part === "/" || part === "\\" ? part : isolate(part))).join("");
}

/**
 * The names and separators of a path, in order.
 *
 * @param {*} path
 * @returns {string[]}
 */
function pathParts(path) {
    return String(path ?? "").split(/([/\\])/).filter((part) => part !== "");
}

/**
 * The name of a control, an option, a page, a task, or a dialog inside a text, set in semibold,
 * because it is a name and not emphasis, as `App\Web\Presenters\OptionName::html()` writes it in
 * PHP. Every script writes the mark through this helper, and `UiNamesAreMarkedTest` holds the
 * texts a script builds as HTML to marking each name of its list.
 *
 * @param {string} name
 * @returns {string} markup
 */
export function optionNameHtml(name) {
    return `<span class="option-name">${escapeHtml(name)}</span>`;
}

/** Opens a name a plain text carries in its mark, as `App\Core\Utils\NameMark::OPEN` writes it. */
const NAME_MARK_OPEN = "\u2061";

/** Closes a name a plain text carries in its mark, as `App\Core\Utils\NameMark::CLOSE` writes it. */
const NAME_MARK_CLOSE = "\u2062";

/**
 * The words of a text the server sent, without the marks of the names it carries, for a reader of
 * plain text such as a toast, a tooltip, or an attribute. `escapeHtml()` reads a text this way too.
 *
 * @param {string} text
 * @returns {string}
 */
export function plainText(text) {
    return text.includes(NAME_MARK_OPEN) || text.includes(NAME_MARK_CLOSE)
        ? text.replaceAll(NAME_MARK_OPEN, "").replaceAll(NAME_MARK_CLOSE, "")
        : text;
}

/**
 * An option's name in its mark, for a sentence a script builds that {@link markedHtml} draws, as
 * `App\Core\Utils\NameMark::of()` marks one in PHP.
 *
 * @param {string} name
 * @returns {string}
 */
export function markedName(name) {
    return NAME_MARK_OPEN + name + NAME_MARK_CLOSE;
}

/**
 * A text the server sent, such as a task's reason for a file, escaped, with each name it carries in
 * its mark drawn as `optionNameHtml()` draws one, as `App\Web\Presenters\OptionName::marked()`
 * draws it in PHP. The words between the marks are drawn by `between`, which escapes them unless a
 * caller sets more in them, as an option's description sets the names of the other options.
 *
 * @param {string} text
 * @param {(words: string) => string} [between]
 * @returns {string} markup
 */
export function markedHtml(text, between = escapeHtml) {
    return String(text).split(NAME_MARK_OPEN).map((piece, index) => {
        const close = piece.indexOf(NAME_MARK_CLOSE);
        if (index === 0 || close < 0) {
            return between(piece);
        }
        return optionNameHtml(piece.slice(0, close)) + between(piece.slice(close + 1));
    }).join("");
}

/**
 * The name of an episode order inside a sentence, at a medium weight so it does not blend into the
 * words around it, as `App\Web\Presenters\OrderNamedText::namedHtml()` writes it in PHP.
 *
 * @param {string} name
 * @returns {string} markup
 */
export function orderNameHtml(name) {
    return `<span class="order-name">${escapeHtml(name)}</span>`;
}

// --- Navigation paths ---

/** The longest step, in characters, whose words stay on one line, as `SettingsPath::HELD_LENGTH` in PHP. */
const HELD_LENGTH = 24;

/** The arrow after the first step, which no line ends before or after. */
const FIRST_ARROW = "\u00A0→\u00A0";

/** The arrow before each later step, where a line may end before the arrow but not after it. */
const LATER_ARROW = " →\u00A0";

/**
 * One step with no-break spaces between its words, unless it is longer than `HELD_LENGTH`
 * characters, so a name too long for a line still wraps inside itself.
 *
 * @param {string} step
 * @returns {string}
 */
function heldStep(step) {
    return step.length > HELD_LENGTH ? step : step.replaceAll(" ", "\u00A0");
}

/**
 * A navigation path such as another app's "Settings → UI", held on one line as
 * `App\Core\Utils\SettingsPath::of()` holds it: no line ends at an arrow, and a later step may
 * start a new line only before its own arrow.
 *
 * @param {string} first
 * @param {string} second
 * @param {...string} steps
 * @returns {string}
 */
export function navigationPath(first, second, ...steps) {
    return heldStep(first) + FIRST_ARROW + heldStep(second) + steps.map((step) => LATER_ARROW + heldStep(step)).join("");
}

/**
 * The name of one of Tabularr's Settings pages in a sentence, such as "Settings → Libraries",
 * written as the server's `SettingsPath` writes it, so a narrow message never ends a line at
 * "Settings →".
 *
 * @param {string} page The page's name, as the sidebar shows it.
 * @param {...string} steps A section or another step inside the page.
 * @returns {string}
 */
export function settingsPath(page, ...steps) {
    return navigationPath("Settings", page, ...steps);
}

/**
 * A Settings page's path with the page's name linked, as `AppLink::html()` draws it.
 *
 * @param {string} page The page's name, as the sidebar shows it.
 * @param {string} href The page's address.
 * @returns {string}
 */
export function settingsLinkHtml(page, href) {
    return '<span class="text-emphasis">Settings' + FIRST_ARROW + '<a class="reference-link" href="' + escapeHtml(href)
        + '" aria-label="' + escapeHtml(settingsPath(page)) + '">' + escapeHtml(heldStep(page)) + "</a></span>";
}

/**
 * Says whether a raw input value looks like a filesystem path rather than a search term,
 * meaning a Unix absolute path or a Windows drive letter.
 *
 * A path belongs in the path-nav input, so top search uses this to suppress a suggestion for
 * path-shaped text.
 * @param {string} value
 * @returns {boolean}
 */
export function isPathInput(value) {
    const val = String(value || "").trim();
    if (val.startsWith("/")) {
        return true;
    }
    if (/^[a-zA-Z]:/.test(val)) {
        return true;
    }
    return false;
}

/**
 * Reads a CSS custom property from :root and returns its value as a 6-digit hex string with
 * no leading "#".
 *
 * `fallback` is returned when the variable is unset or cannot be parsed.
 *
 * @param {string} varName  e.g. "--text"
 * @param {string} fallback  hex without "#", e.g. "8c9c9c"
 * @returns {string}
 */
export function resolveCssHex(varName, fallback) {
    const raw = getComputedStyle(document.documentElement).getPropertyValue(varName).trim();
    const m = raw.match(/^rgb\((\d+),\s*(\d+),\s*(\d+)\)$/);
    if (m) {
        return [m[1], m[2], m[3]].map(function (n) {
            return parseInt(n, 10).toString(16).padStart(2, "0");
        }).join("");
    }
    return fallback;
}

// --- Preset label helpers ---

/** @param {string} label */
export function formatSystemPresetLabel(label) {
    return label;
}

/**
 * Returns the preset id a toolbar settings gate names as the default, or "" when the gate
 * names no preset, which covers "Last Used", the built-in sentinel and an unset gate.
 *
 * This is the one authority for which preset is the default. The default is a Settings,
 * Media Table choice held in `ui.default_column_preset` and `ui.default_filter_preset`.
 * `PresetSelectionSettings::chosenPresetId()` reads it the same way for the API.
 *
 * @param {string} gateKey
 * @returns {string}
 */
export function getDefaultPresetId(gateKey) {
    const gates = window.mediaUiBootstrap?.controlGates || {};
    const value = gates[gateKey] || "";
    if (value === "last_used" || value === "__none__" || value === "" || value === "__all__") {
        return "";
    }
    return value;
}

// --- Error handling ---

/** What a request says that got no answer, because Tabularr's server could not be reached. */
export const NOT_REACHED = "Tabularr’s server could not be reached. Check that Tabularr is still running and that this computer can reach it, then try again.";

/** What a request says whose answer was a failure that named no reason, or could not be read. */
export const NO_REASON = "Tabularr’s server answered without saying what went wrong. Try again, and if it fails again, look on the "
    + settingsPath("Events") + " page for the reason.";

/**
 * The reason a failed answer gives, or `fallback` when it gives none. Without a fallback, no
 * answer at all reads as the server not reached, and an answer that names no reason says so.
 *
 * @param {*} payload
 * @param {string} [fallback]
 * @returns {string}
 */
export function extractErrorMessage(payload, fallback) {
    if (!payload) {
        return fallback ?? NOT_REACHED;
    }
    fallback ??= NO_REASON;
    if (typeof payload.error === "string" && payload.error !== "") {
        return payload.error;
    }
    if (payload.error && typeof payload.error === "object" && payload.error.message) {
        return String(payload.error.message);
    }
    if (payload.ok === false && typeof payload.message === "string" && payload.message !== "") {
        return payload.message;
    }
    return fallback;
}

// --- Diagnostics / debug logging ---

/** @param {string} message @param {*} [data] @param {string} [level] */
export function liveUpdateLog(message, data = null, level = "log") {
    if (!appState.liveUpdateDebugEnabled) {
        return;
    }

    const normalizedLevel = String(level || "log").toLowerCase();
    const ts = new Date().toISOString();
    const prefix = "[media-live-debug]";
    // eslint-disable-next-line no-console -- debug logger with dynamic level, console.log fallback
    const logFn = /** @type {(...args: *) => void} */ ((/** @type {Record<string, Function>} */ (/** @type {unknown} */ (console)))[normalizedLevel] || console.log);
    if (data !== null) {
        logFn(prefix + " " + ts + " " + message, data);
    } else {
        logFn(prefix + " " + ts + " " + message);
    }

    if (!Array.isArray(window.mediaUiLiveLogs)) {
        window.mediaUiLiveLogs = [];
    }
    window.mediaUiLiveLogs.push({ts, level: normalizedLevel, message, data});
    if (window.mediaUiLiveLogs.length > 300) {
        window.mediaUiLiveLogs.splice(0, window.mediaUiLiveLogs.length - 300);
    }
}

/** @param {string} message @param {*} [data] @param {string} [level] */
export function headerPanelDebugLog(message, data = null, level = "log") {
    if (!appState.debugHeaderPanelLoads) {
        return;
    }

    const normalizedLevel = String(level || "log").toLowerCase();
    const ts = new Date().toISOString();
    const prefix = "[header-panel-debug]";
    // eslint-disable-next-line no-console -- debug logger with dynamic level, console.log fallback
    const logFn = /** @type {(...args: *) => void} */ ((/** @type {Record<string, Function>} */ (/** @type {unknown} */ (console)))[normalizedLevel] || console.log);
    if (data !== null) {
        logFn(prefix + " " + ts + " " + message, data);
        return;
    }
    logFn(prefix + " " + ts + " " + message);
}

export function initDiagnosticsBridge() {
    window.mediaUiDiagnostics = {
        getSnapshot() {
            return {
                mercureUrl: appState.mercureUrl,
                counters: {...appState._diag},
                tablePerf: {
                    lastRun: (appState._tablePerfHistory.length > 0) ? appState._tablePerfHistory[appState._tablePerfHistory.length - 1] : null,
                    runsTracked: appState._tablePerfHistory.length,
                },
                visibilityState: document.visibilityState,
                hasSidebarWidget: Boolean(document.getElementById("sidebar-scan-activity")),
                hasSidebarSseSource: false,
            };
        },
        getTablePerfRuns() {
            return appState._tablePerfHistory.slice();
        },
    };
}

/**
 * Highlights a newly inserted builder row, removing the flash class when the animation
 * ends.
 * @param {HTMLElement} row
 */
export function flashBuilderRow(row) {
    if (!row) {
        return;
    }
    row.classList.add("shared-builder-row--flash");
    row.addEventListener("animationend", () => {
        row.classList.remove("shared-builder-row--flash");
    }, {once: true});
}

/**
 * @returns {boolean}
 */
export function isMediaTablePage() {
    return getPageId() === "media-table";
}

/**
 * Builds the URL that jumps to a folder from a page other than the Media Table, or into a new
 * tab.
 *
 * docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings" defines the jump. The URL
 * names the path, and No Preset when the jump drops the preset, because
 * applyUiSettingsToState restores each remembered control the request does not carry. The
 * server sets All libraries when the remembered library does not hold the path, so the URL
 * leaves the library out.
 *
 * @param {string} path
 * @param {boolean} keepFilterPreset the answer of `ui.jump_keeps_filter_preset`
 * @returns {string}
 */
export function buildCrossPagePathNavUrl(path, keepFilterPreset) {
    if (!path) {
        return "/media";
    }
    return "/media?" + new URLSearchParams(keepFilterPreset
        ? {path}
        : {path, filter_preset_id: SHOW_ALL_FILTER_PRESET_ID},
    ).toString();
}

/** The longest name segment of a title URL, cut at a word boundary, as App\Core\TitlePage cuts it. */
const TITLE_SLUG_MAX = 60;

/**
 * A title's name as lowercase words joined by hyphens, which an apostrophe does not split.
 * App\Core\TitlePage::slug() writes the same segment on the server.
 *
 * @param {string} name
 * @returns {string}
 */
export function titleSlug(name) {
    const slug = String(name || "").trim().toLowerCase()
        .replace(/['’]/gu, "")
        .replace(/[^\p{L}\p{N}]+/gu, "-")
        .replace(/^-+|-+$/g, "");
    const chars = Array.from(slug);
    if (chars.length <= TITLE_SLUG_MAX) {
        return slug;
    }
    const cut = chars.slice(0, TITLE_SLUG_MAX).join("");
    const boundary = cut.lastIndexOf("-");
    return boundary < 0 ? cut : cut.slice(0, boundary);
}

/**
 * The Media Table opened on one title, `/media/title/{id}/{name}`, with `params` as its query.
 * The route reads the id alone, so the name only makes the link readable.
 *
 * @param {number|string} titleId
 * @param {string} name
 * @param {URLSearchParams|Record<string, string>} [params]
 * @returns {string}
 */
export function titlePageUrl(titleId, name, params = {}) {
    const slug = titleSlug(name);
    const query = new URLSearchParams(params).toString();
    return `/media/title/${encodeURIComponent(String(titleId))}`
        + (slug === "" ? "" : "/" + encodeURIComponent(slug))
        + (query === "" ? "" : "?" + query);
}

/**
 * Builds the URL that opens a title from a page other than the Media Table, or into a new
 * tab. Opening a title is a jump, so the URL names No Preset when the jump drops the preset,
 * and `select_file` names an episode or a track to select inside it.
 *
 * @param {number} titleId
 * @param {string} name
 * @param {boolean} keepFilterPreset the answer of `ui.title_keeps_filter_preset`
 * @param {number} [fileId]
 * @returns {string}
 */
export function buildCrossPageTitleUrl(titleId, name, keepFilterPreset, fileId = 0) {
    /** @type {Record<string, string>} */
    const params = {};
    if (!keepFilterPreset) {
        params.filter_preset_id = SHOW_ALL_FILTER_PRESET_ID;
    }
    if (fileId > 0) {
        params.select_file = String(fileId);
    }
    return titlePageUrl(titleId, name, params);
}

/** The path of a title page, whose second segment after `/media/title/` is the title id. */
const TITLE_PAGE_PATH = /^\/media\/title\/(\d+)(?:\/|$)/;

/**
 * The Media Table controls the current address names. A title page carries its title id in
 * the path rather than the query, so it is read into `title_id` here.
 *
 * @returns {URLSearchParams}
 */
export function locationTableParams() {
    const params = new URLSearchParams(window.location.search || "");
    const match = TITLE_PAGE_PATH.exec(window.location.pathname || "");
    if (match && !params.has("title_id")) {
        params.set("title_id", match[1]);
    }
    return params;
}

/**
 * The address the Media Table shows for its controls. While a title is the place the address
 * names the title rather than its folder, so `title_id` and `path` become the title page.
 *
 * @param {URLSearchParams} params the shareable controls
 * @param {string} titleName the name the address carries for a reader
 * @returns {string}
 */
export function mediaTableUrl(params, titleName) {
    const titleId = params.get("title_id") || "";
    if (titleId === "") {
        const query = params.toString();
        return "/media" + (query === "" ? "" : "?" + query);
    }
    const rest = new URLSearchParams(params);
    rest.delete("title_id");
    rest.delete("path");
    return titlePageUrl(titleId, titleName, rest);
}

/**
 * Redirects to the login page when a response says the session is gone.
 *
 * Without it an expired session turns each hand-rolled `fetch` call site into a generic
 * failure toast that never says to sign in again. It takes any Response and returns true
 * once it has taken over navigation, so a caller stops rather than parsing a body that is
 * not there.
 *
 * @param {Response} response
 * @returns {boolean} true when the caller should stop, because a redirect is under way
 */
export function handleUnauthenticatedResponse(response) {
    if (!response || response.status !== 401) {
        return false;
    }

    const header = typeof response.headers?.get === "function"
        ? response.headers.get("HX-Redirect")
        : null;
    // The JSON body carries login_url as well. The header is cheaper and present on every
    // 401 this app sends, so it wins, and a bare /login is the fallback.
    window.location.assign(header || "/login");

    return true;
}

/**
 * The address a media element plays a file from, with no conversion.
 *
 * `play=1` tells the server that the player asks for the next part by itself, so on Windows it sends
 * the file in parts and holds it open for none of the time between them. `App\Web\Http\PlayedFile`
 * has the reason. A download link of the same file goes without it.
 *
 * @param {string} serveUrl
 * @returns {string}
 */
export function playedUrl(serveUrl) {
    return serveUrl + (serveUrl.includes("?") ? "&" : "?") + "play=1";
}

/**
 * Installs a one-time `window.fetch` wrapper that recovers a stale CSRF token and routes an
 * expired session to the login page, whichever call site triggered it.
 *
 * One choke point covers a new call site by default, which is the deny-by-default reasoning
 * the server-side AuthGuard uses. A check bolted onto each hand-rolled fetch() site would
 * fail open the first time someone adds another.
 *
 * `recover` settles a refused request first, and gets the unwrapped fetch so its retry is not
 * recovered again. The wrapper otherwise forwards the response untouched, so a caller's own
 * error handling still runs when navigation is blocked. It is idempotent, because a second
 * install would redirect twice.
 *
 * @param {(response: Response, input: RequestInfo | URL, init: RequestInit | undefined,
 *   transport: typeof fetch) => Promise<Response>} [recover] the CSRF recovery from
 *   app/csrf-recovery, injected because that module imports this one
 * @param {(args: Parameters<typeof fetch>) => Parameters<typeof fetch>} [mark] what the request
 *   carries besides, which app/page-sent-requests gives: the mark of a request the page sends by
 *   itself, which a retry after the CSRF recovery carries too
 */
export function installFetchGuard(recover = async (response) => response, mark = (args) => args) {
    if (typeof window.fetch !== "function" || window.__fetchGuardInstalled) {
        return;
    }
    window.__fetchGuardInstalled = true;

    const originalFetch = window.fetch.bind(window);
    window.fetch = async (...sent) => {
        const args = mark(sent);
        const response = await recover(await originalFetch(...args), args[0], args[1], originalFetch);
        // Only this app's endpoints answer 401 with HX-Redirect, and a cross-origin 401
        // falls through to the caller unchanged.
        handleUnauthenticatedResponse(response);
        return response;
    };
}
