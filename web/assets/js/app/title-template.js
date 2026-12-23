// @ts-nocheck
/**
 * The title-template rendering the Edit Tracks modal shares across its per-row format column,
 * its bulk toolbar and its custom-format popover.
 *
 * It owns no DOM. It renders a template string against a resolved token context, cleans the
 * result, combines it with a policy, and builds a token context from a track's record.
 *
 * renderTemplate() stays in step with the PHP renderer,
 * App\Tasks\TrackEdit\TitleFormat\TrackTitleTemplate, byte for byte. The shared parity
 * fixture tests/Fixtures/title-format-parity.json runs the same cases through both, so drift
 * turns a gate red. `{a|b}` is the first non-empty alternative, and `{a}|{b}` is a literal
 * pipe separator.
 */

/**
 * Each flag against its property word, in the fixed merge order, which is Forced, SDH, AD,
 * Commentary and then Original. It mirrors SettingsRegistry::TRACK_TITLE_PROPERTY_WORDS.
 * @type {Array<[string, string]>}
 */
const PROPERTY_WORDS = [
    ["forced", "Forced"],
    ["hearing_impaired", "SDH"],
    ["visual_impaired", "AD"],
    ["commentary", "Commentary"],
    ["original", "Original"],
];

/**
 * One `{token}`, or one `{a|b|c}` chain of alternatives. Whitespace around a `|` is accepted
 * and the chip editor serializes without it. A pipe between two brace pairs, as in `{a}|{b}`,
 * is a literal separator rather than a chain.
 * @type {string}
 */
const TOKEN_PATTERN = "\\{([a-z_]+(?:\\s*\\|\\s*[a-z_]+)*)\\}";

/**
 * The token ids in one `{…}` group, splitting `{a|b}` on the pipe.
 * @param {string} expr
 * @returns {string[]}
 */
function splitTokenExpr(expr) {
    return String(expr).split("|").map((id) => id.trim()).filter((id) => id !== "");
}

/**
 * The canonical `{a|b}` form, which carries no whitespace around a pipe.
 * @param {string} expr
 * @returns {string}
 */
function canonicalTokenExpr(expr) {
    return splitTokenExpr(expr).join("|");
}

/**
 * The first non-empty alternative in an `{a|b}` expression. A missing key and a value that is
 * only whitespace both count as empty.
 * @param {string} expr
 * @param {Record<string, string>} ctx
 * @returns {string}
 */
function firstNonEmpty(expr, ctx) {
    for (const id of splitTokenExpr(expr)) {
        const value = ctx && ctx[id] !== undefined && ctx[id] !== null ? String(ctx[id]) : "";
        if (value.trim() !== "") {
            return value;
        }
    }
    return "";
}

/**
 * Substitutes each `{token}` from a resolved context, rendering a missing key as empty, then
 * cleans the result. `{a|b}` picks the first non-empty alternative. It is idempotent.
 *
 * @param {string} template
 * @param {Record<string, string>} ctx  keyed by token id, without the braces
 * @returns {string}
 */
function renderTemplate(template, ctx) {
    const substituted = String(template).replace(new RegExp(TOKEN_PATTERN, "g"), (_match, expr) => firstNonEmpty(expr, ctx));
    return cleanTitle(substituted);
}

/**
 * Cleans a rendered title. It drops an empty bracket pair, collapses and trims the
 * whitespace, then strips a dangling separator at either end.
 * @param {string} value @returns {string}
 */
function cleanTitle(value) {
    let out = String(value).replace(/[(\[]\s*[)\]]/g, "");
    out = out.replace(/\s+/g, " ").trim();
    out = out.replace(/^[\s\-–|·,]+|[\s\-–|·,]+$/g, "");
    return out;
}

/**
 * How a formatted `text` lands against a row's original title. It lives here so the row
 * format column, the bulk toolbar and the popover all combine identically, and it derives
 * from the original every time, so repeated writes are idempotent.
 *
 * The clear policy blanks the title whatever the original and the text are. It is the one
 * policy that writes an empty string on purpose, for removing titles in bulk, and it ignores
 * the `text` argument, so a bulk clear works with no template staged.
 *
 * @param {string} policy  "leave", "overwrite", "append", "prepend", "keep_if_nonblank" or "clear"
 * @param {string} original
 * @param {string} text
 * @returns {string}
 */
function combineTitle(policy, original, text) {
    switch (policy) {
        case "overwrite":
            return text;
        case "append":
            return original === "" ? text : original + " " + text;
        case "prepend":
            return original === "" ? text : text + " " + original;
        case "keep_if_nonblank":
            return original === "" ? text : original;
        case "clear":
            return "";
        case "leave":
        default:
            return original;
    }
}

/**
 * Explains why a template rendered to nothing, by naming the tokens that resolved empty.
 * `{properties}` is named "flags".
 *
 * @param {string} template
 * @param {Record<string, string>} ctx  the resolved token context
 * @param {Array<{id: string, label: string}>} catalog  each token id against its display label
 * @returns {string}  a readable message, or "" where the template rendered to something, or is empty or literal-only
 */
function blankTitleReason(template, ctx, catalog) {
    const tpl = String(template || "");
    if (renderTemplate(tpl, ctx).trim() !== "") {
        return "";
    }
    const labelById = new Map((Array.isArray(catalog) ? catalog : []).map((token) => [token.id, token.label]));
    const empties = [];
    const re = new RegExp(TOKEN_PATTERN, "g");
    let match;
    while ((match = re.exec(tpl)) !== null) {
        const ids = splitTokenExpr(match[1]);
        const groupEmpty = ids.every((id) => {
            const value = ctx ? ctx[id] : undefined;
            return value === undefined || value === null || String(value).trim() === "";
        });
        if (!groupEmpty) {
            continue;
        }
        const label = ids.map((id) => (
            id === "properties" ? "flags" : String(labelById.get(id) || id).toLowerCase()
        )).join(" or ");
        if (label !== "" && !empties.includes(label)) {
            empties.push(label);
        }
    }
    if (empties.length === 0) {
        return "";
    }
    return `This track has no ${empties.join(", ")}.`;
}

/**
 * Resolves a raw language code to its display name through the modal's language map.
 *
 * The match ignores case. An undetermined or blank code resolves to "", and the code is
 * matched whole rather than by substring.
 *
 * @param {Record<string, string>} languageNames
 * @param {string} code
 * @returns {string}
 */
function languageName(languageNames, code) {
    const value = String(code || "").trim();
    if (value === "" || value.toLowerCase() === "und") {
        return "";
    }
    if (languageNames) {
        const direct = languageNames[value];
        if (direct !== undefined && direct !== null) {
            return direct;
        }
        const lower = value.toLowerCase();
        for (const key in languageNames) {
            if (key.toLowerCase() === lower) {
                return languageNames[key];
            }
        }
    }
    return value;
}

/**
 * Whether a track's flag counts as on for `{properties}`. A decision wins, and an undecided
 * flag falls back to its source state, where unknown counts as off.
 *
 * @param {{decision: string, source: string}|undefined} flag @returns {boolean}
 */
function flagActive(flag) {
    if (!flag) {
        return false;
    }
    return flag.decision === "on" || (flag.decision === "leave" && flag.source === "on");
}

/**
 * The merged `{properties}` word list, read from a track's flags, in the fixed order.
 *
 * @param {{flags: Record<string, {decision: string, source: string}>}} track @returns {string}
 */
function properties(track) {
    const words = [];
    for (const [field, word] of PROPERTY_WORDS) {
        if (flagActive(track.flags?.[field])) {
            words.push(word);
        }
    }
    return words.join(" ");
}

/**
 * Builds the resolved token context for an Edit Tracks track. It reads the track's language,
 * its flags, which become the properties, its place among its type, its original title, and
 * the facts the server measured.
 *
 * @param {{language: string, originalTitle: string, flags: Record<string, {decision: string, source: string}>,
 *     tokens: Record<string, string>, view: {place: number|null}}} track
 * @param {Record<string, string>} languageNames
 * @returns {Record<string, string>}
 */
function trackTokenContext(track, languageNames) {
    const code = String(track.language || "").trim();
    const data = track.tokens || {};
    return {
        language_code: code,
        language_code_upper: code.toUpperCase(),
        language_name: languageName(languageNames, code),
        properties: properties(track),
        codec: data.codecDisplay || "",
        codec_full: data.codecFull || "",
        channels: data.channels || "",
        channel_mode: data.channelMode || "",
        channel_layout: data.channelLayout || "",
        bitrate: data.bitrate || "",
        sample_rate: data.sampleRate || "",
        bit_depth: data.bitDepth || "",
        resolution: data.resolution || "",
        hdr: data.hdr || "",
        position: track.view?.place === null || track.view?.place === undefined ? "" : String(track.view.place),
        source_title: track.originalTitle || "",
    };
}

/**
 * A stable sample context, so every catalog token has a value. The custom-format popover uses
 * it to preview against example data rather than against the selected track.
 *
 * @returns {Record<string, string>}
 */
function exampleTokenContext() {
    return {
        language_code: "en",
        language_code_upper: "EN",
        language_name: "English",
        properties: "SDH",
        codec: "AC-3",
        codec_full: "Dolby Digital",
        channels: "5.1",
        channel_mode: "Surround",
        channel_layout: "L R C LFE Ls Rs",
        bitrate: "640 kbps",
        sample_rate: "48 kHz",
        bit_depth: "24-bit",
        resolution: "1080p",
        hdr: "Dolby Vision",
        position: "1",
        source_title: "Commentary",
    };
}

export {TOKEN_PATTERN, splitTokenExpr, canonicalTokenExpr, renderTemplate, cleanTitle, combineTitle, blankTitleReason, languageName, trackTokenContext, exampleTokenContext};
