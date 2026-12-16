/**
 * Filename-template rendering for bulk rename Template mode.
 *
 * It owns no DOM. It stays in step with App\Library\Rename\FilenameTemplateEngine.
 * The shared parity fixture tests/Fixtures/filename-template-parity.json runs the same
 * cases through both, so drift turns a gate red.
 *
 * `{file.file_path}` and other blocked `{group.field}` ids skip the file. A file whose
 * template names a number its scope requires, such as a series file's `{season}` or
 * `{episode}`, skips when that number is missing, and so does a file with no air date, or with two
 * or more episodes, whose template tells its episodes apart by the date alone.
 *
 * A render that resolved no token at all is a skip rather than a name. A template of
 * literals alone still renders, because those literals are the name the user asked for.
 */

const TOKEN_PATTERN = /\{\{|\}\}|\{(?<wrap>edition|imdb(?:id)?|tmdb(?:id)?|tvdb(?:id)?)-\{(?<edtoken>[^{}:]+)(?::(?<edfmt>[^}]+))?\}(?<edclose>\})|\{(?<prefix>[- ._\[(]*)(?<token>[A-Za-z0-9]+(?:(?<separator>[- ._]+)[A-Za-z0-9]+)?)(?::(?<fmt>[ ,A-Za-z0-9+-]+(?<![- ])))?(?<suffix>[- ._)\]]*)\}|\{(?<gfield>[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*)\}/giu;

/** The path `{group.field}` ids that skip the file, as `FilenameTemplateTokenTable::BLOCKED_FIELDS` lists them. */
const BLOCKED_FIELDS = ["file.file_path", "file.folder_path", "file.root_dir", "title.title_path"];

/** The JSON document columns that skip the file, as `FilenameTemplateTokenTable::BLOCKED_COLUMN_NAMES` lists them. */
const BLOCKED_COLUMN_NAMES = ["extra", "misc"];

/** The web address columns that skip the file, as `FilenameTemplateTokenTable::BLOCKED_ADDRESS_NAMES` lists them. */
const BLOCKED_ADDRESS_NAMES = [
    "homepage", "official_site", "facebook", "instagram", "twitter", "youtube", "reddit", "tiktok", "trailers", "based_on",
];

const KNOWN_KEYS = new Set([
    "seriestitle", "seriescleantitle", "seriestitleyear", "seriescleantitleyear",
    "seriestitlewithoutyear", "seriescleantitlewithoutyear", "seriestitlethe",
    "seriescleantitlethe", "seriestitletheyear", "seriescleantitletheyear",
    "seriestitlethewithoutyear", "seriescleantitlethewithoutyear", "seriestitlefirstcharacter",
    "seriesyear", "season", "episode", "absolute", "airdate", "episodetitle",
    "episodecleantitle", "originaltitle", "originalfilename", "releasegroup",
    "releasehash", "qualityfull", "qualitytitle", "qualityproper", "qualityreal",
    "mediainfovideo", "mediainfovideocodec", "mediainfovideobitdepth",
    "mediainfoaudio", "mediainfoaudiocodec", "mediainfoaudiochannels",
    "mediainfoaudiolanguages", "mediainfoaudiolanguagesall",
    "mediainfosubtitlelanguages", "mediainfosubtitlelanguagesall",
    "mediainfosimple", "mediainfofull", "mediainfovideodynamicrange",
    "mediainfovideodynamicrangetype", "mediainfo3d", "customformats", "customformat",
    "preferredwords", "imdbid", "tvdbid", "tmdbid", "tvmazeid",
    "movietitle", "moviecleantitle", "movietitlethe", "moviecleantitlethe",
    "movietitlefirstcharacter", "movieoriginaltitle", "moviecleanoriginaltitle",
    "moviecertification", "moviecollection", "moviecollectionthe",
    "moviecleancollectionthe", "releaseyear", "editiontags",
    "artistname", "albumtitle", "medium", "track", "tracktitle",
]);

/** The tokens whose length counts the bytes of the title, because Sonarr shortens an episode title apart from every other text. */
const EPISODE_TITLE_KEYS = new Set(["episodetitle", "episodecleantitle"]);

/** Context keys that print a number, which a `:00` formatter pads rather than truncates. */
const NUMBER_KEYS = new Set(["season", "episode", "absolute", "medium", "track"]);

/** The numbers a template that names them needs for every media kind. */
const NEEDED_NUMBER_KEYS = ["season", "episode"];

/** The tokens that number an episode, as `FilenameTemplateTokenTable::EPISODE_NUMBER_KEYS` lists them. */
const EPISODE_NUMBER_KEYS = ["episode", "absolute"];

/**
 * @param {string} token
 * @returns {string}
 */
function simplifyToken(token) {
    return String(token).replace(/[\s_\W]+/g, "").toLowerCase();
}

/**
 * @param {string} groupField
 * @returns {boolean}
 */
function isBlockedField(groupField) {
    if (BLOCKED_FIELDS.includes(groupField)) {
        return true;
    }
    const dot = groupField.indexOf(".");
    if (dot === -1) {
        return false;
    }
    const group = groupField.slice(0, dot);
    const field = groupField.slice(dot + 1);
    return BLOCKED_COLUMN_NAMES.includes(field) || BLOCKED_ADDRESS_NAMES.includes(field) || group.startsWith("calc_");
}

/**
 * @param {string} groupField
 * @returns {string}
 */
function blockedSkipReason(groupField) {
    if (BLOCKED_FIELDS.includes(groupField)) {
        return "This template includes a file path.";
    }
    const dot = groupField.indexOf(".");
    const field = dot === -1 ? groupField : groupField.slice(dot + 1);
    if (BLOCKED_COLUMN_NAMES.includes(field)) {
        return "This template includes a JSON document.";
    }
    if (BLOCKED_ADDRESS_NAMES.includes(field)) {
        return "This template includes a web address, which a file name cannot hold.";
    }
    return "This template includes a calculated field.";
}

/**
 * @param {Record<string, unknown>} ctx
 * @param {string} key
 * @returns {unknown}
 */
function lookup(ctx, key) {
    if (ctx && Object.prototype.hasOwnProperty.call(ctx, key) && ctx[key] !== undefined) {
        return ctx[key];
    }
    const simple = simplifyToken(key);
    if (simple !== key && ctx && Object.prototype.hasOwnProperty.call(ctx, simple)) {
        return ctx[simple];
    }
    return undefined;
}

/**
 * @param {Record<string, unknown>} ctx
 * @param {string} key
 * @returns {string}
 */
function printValue(ctx, key) {
    const value = lookup(ctx, key);
    if (value === undefined || value === null || value === false) {
        return "";
    }
    if (value === true) {
        return "1";
    }
    return String(value).trim();
}

/**
 * @param {Record<string, unknown>} ctx
 * @param {string} key
 * @returns {number|null}
 */
function intOrNull(ctx, key) {
    const value = lookup(ctx, key);
    if (value === undefined || value === null || value === "") {
        return null;
    }
    if (typeof value === "number" && Number.isFinite(value)) {
        return Math.trunc(value);
    }
    if (typeof value === "string" && value.trim() !== "" && Number.isFinite(Number(value))) {
        return parseInt(value, 10);
    }
    return null;
}

/**
 * @param {string} source
 * @returns {Array<Record<string, string>>}
 */
function parseParts(source) {
    const parts = [];
    const re = new RegExp(TOKEN_PATTERN.source, TOKEN_PATTERN.flags);
    let cursor = 0;
    let match;
    while ((match = re.exec(source)) !== null) {
        if (match.index > cursor) {
            parts.push({kind: "literal", raw: source.slice(cursor, match.index)});
        }
        parts.push(partFromMatch(match));
        cursor = match.index + match[0].length;
    }
    if (cursor < source.length) {
        parts.push({kind: "literal", raw: source.slice(cursor)});
    }
    return parts;
}

/**
 * @param {RegExpExecArray} match
 * @returns {Record<string, string>}
 */
function partFromMatch(match) {
    const raw = match[0];
    const g = match.groups || {};
    if (raw === "{{" || raw === "}}") {
        return {kind: "escape", raw};
    }
    if (g.wrap) {
        return {
            kind: "edition",
            raw,
            token: g.edtoken || "",
            prefix: "",
            suffix: "}",
            separator: "",
            formatter: g.edfmt || "",
            wrap: String(g.wrap).toLowerCase(),
            group: "",
            field: "",
        };
    }
    if (g.gfield) {
        const [group, field] = g.gfield.split(".", 2);
        return {kind: "field", raw, token: g.gfield, prefix: "", suffix: "", separator: "", formatter: "", wrap: "", group, field};
    }
    const token = g.token || "";
    if (/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/.test(token)) {
        const [group, field] = token.split(".", 2);
        // The wrapping form `{-video.height}` reaches this branch through the Sonarr
        // alternative, so the prefix and suffix travel with the field or they are dropped
        // and `{Series.Title}{-video.height}` renders `A.B1080`. The captured separator
        // does not travel: the dot in `video.height` separates the group from the column,
        // it is not an instruction to spell the value with dots.
        return {
            kind: "field",
            raw,
            token,
            prefix: g.prefix || "",
            suffix: g.suffix || "",
            separator: "",
            formatter: "",
            wrap: "",
            group,
            field,
        };
    }
    return {
        kind: "naming",
        raw,
        token,
        prefix: g.prefix || "",
        suffix: g.suffix || "",
        separator: g.separator || "",
        formatter: g.fmt || "",
        wrap: "",
        group: "",
        field: "",
    };
}

/**
 * @param {string} value
 * @returns {string}
 */
function cleanFilename(value) {
    let out = String(value).replace(/\(\s*\)|\[\s*\]/g, "");
    // A dropped middle token leaves ` - - `. The repeat collapse below only folds a run
    // of one character, so the separators have to go first. Both ends need whitespace,
    // which keeps `Blu--ray` a hyphen rather than turning it into ` - `.
    out = out.replace(/\s+-(?:\s*-)+\s+/g, " - ");
    out = out.replace(/([- ._])\1+/g, "$1");
    out = out.replace(/\s+/g, " ").trim();
    out = out.replace(/^[\s\-._]+|[\s\-._]+$/g, "");
    return out;
}

/**
 * @param {string} name
 * @returns {string}
 */
function cleanFileName(name) {
    let out = String(name).replace(/: /g, " - ").replace(/:/g, "-");
    out = out.replace(/[\\/]/g, "+").replace(/[<>]/g, "").replace(/\?/g, "!").replace(/\*/g, "-").replace(/\|/g, "").replace(/"/g, "");
    return out.replace(/^[ .]+/, "").replace(/ +$/g, "");
}

/**
 * The text cut to the length a token names, from its end, or from its start for a negative length,
 * as `FilenameTemplateEngine::truncate()` cuts it: only when it has more characters than the length,
 * and then to as many whole characters as fit in that many bytes with the three dots.
 *
 * @param {string} input
 * @param {number} maxLength
 * @returns {string}
 */
function truncate(input, maxLength) {
    if (input === "" || maxLength === 0 || input.length <= Math.abs(maxLength)) {
        return input;
    }
    const room = Math.max(0, Math.abs(maxLength) - 3);
    if (maxLength > 0) {
        return fitting(Array.from(input), room).join("").replace(/[ .]+$/, "") + "{ellipsis}";
    }
    return "{ellipsis}" + fitting(Array.from(input).reverse(), room).reverse().join("").replace(/^[ .]+/, "");
}

/**
 * @param {string[]} characters
 * @param {number} room
 * @returns {string[]} The first characters that fit in so many UTF-8 bytes.
 */
function fitting(characters, room) {
    let used = 0;
    const end = characters.findIndex((character) => (used += byteLength(character)) > room);
    return end === -1 ? characters : characters.slice(0, end);
}

/**
 * @param {string} text
 * @returns {number} The length of the text in UTF-8 bytes, as Sonarr counts a title.
 */
function byteLength(text) {
    return new TextEncoder().encode(text).length;
}

/**
 * The joined titles of a file of two or more episodes, or the title of one, in at most `maxLength`
 * bytes, as `FilenameTemplateEngine::truncateTitles()` gives them: the first and the last title around an
 * ellipsis, else the first title before one, else as much of the first title as fits.
 *
 * @param {string} joined
 * @param {string} first
 * @param {string} last
 * @param {number} maxLength
 * @returns {string}
 */
function truncateTitles(joined, first, last, maxLength) {
    if (maxLength <= 0 || byteLength(joined) <= maxLength) {
        return joined;
    }
    const room = maxLength - 3;
    const start = first.replace(/[ .]+$/, "");
    if (first !== last && byteLength(first) + byteLength(last) <= room) {
        return start + "{ellipsis}" + last;
    }
    if (first !== last && byteLength(first) <= room) {
        return start + "{ellipsis}";
    }
    return fitting(Array.from(first), Math.max(0, room)).join("").replace(/[ .]+$/, "") + "{ellipsis}";
}

/**
 * A letter in capitals, as Sonarr writes it and `FilenameTemplateEngine::applyTokenCase()` does: the
 * one letter that stands for it, or the letter itself when its capital is two letters, as that of
 * `ß` is, or depends on the language, as that of the Turkish `ı` does.
 *
 * @param {string} letter
 * @returns {string}
 */
function upperLetter(letter) {
    const upper = letter.toUpperCase();
    if (letter === "ı") {
        return letter;
    }
    if ([...upper].length === 1) {
        return upper;
    }
    // A Greek vowel with a small iota below it has one capital letter 8 or 9 places on.
    const code = letter.codePointAt(0) ?? 0;
    return [code + 8, code + 9].map((place) => String.fromCodePoint(place))
        .find((capital) => capital.toLowerCase() === letter) ?? letter;
}

/**
 * A letter in lowercase, as {@link upperLetter} gives its capital. Letter by letter, a sigma at the
 * end of a word is like any other.
 *
 * @param {string} letter
 * @returns {string}
 */
function lowerLetter(letter) {
    const lower = letter.toLowerCase();
    return [...lower].length === 1 ? lower : letter;
}

/**
 * @param {string} token
 * @param {string} text
 * @returns {string}
 */
function applyTokenCase(token, text) {
    const letters = token.replace(/[^A-Za-z]/g, "");
    if (letters === "") {
        return text;
    }
    if (letters.toUpperCase() === letters) {
        return Array.from(text, upperLetter).join("");
    }
    if (letters.toLowerCase() === letters) {
        return Array.from(text, lowerLetter).join("");
    }
    return text;
}

/**
 * @param {string} joined
 * @param {string} filter
 * @returns {string}
 */
function filterCustomFormats(joined, filter) {
    const names = joined === "" ? [] : joined.split(" ");
    if (filter.startsWith("-")) {
        const exclude = filter.slice(1).split(",");
        return names.filter((name) => !exclude.includes(name)).join(" ");
    }
    const include = filter.split(",");
    return names.filter((name) => include.includes(name)).join(" ");
}

/**
 * @param {string} token
 * @param {string} formatter
 * @param {Record<string, unknown>} ctx
 * @returns {string}
 */
function resolveSonarrToken(token, formatter, ctx, rangeLetter = "") {
    const key = simplifyToken(token);
    if (NUMBER_KEYS.has(key)) {
        const number = intOrNull(ctx, key);
        if (number === null) {
            return "";
        }
        let text = formatNumber(number, formatter);
        // A file holding episodes in a row: `01` becomes `01-E03`, and `001` becomes `001-003`.
        let last = null;
        if (key === "episode" && rangeLetter !== "") {
            last = intOrNull(ctx, "lastepisode");
        } else if (key === "absolute") {
            last = intOrNull(ctx, "lastabsolute");
        }
        if (last !== null && last !== number) {
            text += "-" + rangeLetter + formatNumber(last, formatter);
        }
        return text;
    }
    if (key === "customformat") {
        if (formatter === "") {
            return "";
        }
        return printValue(ctx, "customformat:" + formatter);
    }
    if (key === "customformats") {
        const joined = printValue(ctx, "customformats");
        if (formatter === "" || joined === "") {
            return joined;
        }
        return filterCustomFormats(joined, formatter);
    }
    const text = printValue(ctx, key);
    if (formatter !== "" && /^-?\d+$/.test(formatter) && !/^0+$/.test(formatter)) {
        const first = printValue(ctx, key + ":first");
        if (first !== "") {
            return truncateTitles(text, first, printValue(ctx, key + ":last"), Number(formatter));
        }
        return EPISODE_TITLE_KEYS.has(key) ? truncateTitles(text, text, text, Number(formatter)) : truncate(text, Number(formatter));
    }
    return text;
}

/**
 * @param {number} number
 * @param {string} formatter
 * @returns {string}
 */
function formatNumber(number, formatter) {
    if (formatter !== "" && /^0+$/.test(formatter)) {
        const padded = String(number);
        return padded.length >= formatter.length ? padded : formatter.slice(0, formatter.length - padded.length) + padded;
    }
    return String(number);
}

/**
 * The letter right before an `{episode}` token, `E` or `x`, which starts the second number of
 * a range. Empty for any other part, or when the literal before it ends otherwise.
 *
 * @param {Record<string, string>|null} previous
 * @param {Record<string, string>} part
 * @returns {string}
 */
function rangeLetter(previous, part) {
    if (part.kind !== "naming" || part.prefix !== "" || simplifyToken(part.token) !== "episode") {
        return "";
    }
    if (previous === null || previous.kind !== "literal" || !/[EeXx]$/.test(previous.raw)) {
        return "";
    }
    return previous.raw.slice(-1);
}

/**
 * @param {Record<string, string>} part
 * @param {Record<string, unknown>} ctx
 * @param {{tokens: number, resolved: number}} tally Parts that read the context, and
 *   those of them that printed something.
 * @param {string} [letter] The letter before an `{episode}` token, from rangeLetter().
 * @returns {string}
 */
function renderPart(part, ctx, tally, letter = "") {
    if (part.kind === "literal") {
        return part.raw;
    }
    if (part.kind === "escape") {
        return part.raw === "{{" ? "{" : "}";
    }
    if (part.kind === "field") {
        tally.tokens += 1;
        const raw = printValue(ctx, part.group + "." + part.field);
        if (raw === "") {
            return "";
        }
        const text = cleanFileName(raw);
        if (text === "") {
            return "";
        }
        tally.resolved += 1;
        return part.prefix + text + part.suffix;
    }
    if (part.kind === "edition") {
        tally.tokens += 1;
        const text = resolveSonarrToken(part.token, part.formatter, ctx);
        if (text === "") {
            return "";
        }
        tally.resolved += 1;
        return "{" + part.wrap + "-" + text + "}";
    }
    // An unknown `{Token}` stays literal, so it is the user's own text rather than
    // metadata and it never counts as something this file resolved.
    if (!KNOWN_KEYS.has(simplifyToken(part.token))) {
        return part.raw;
    }
    tally.tokens += 1;
    let text = resolveSonarrToken(part.token, part.formatter, ctx, letter);
    if (text === "") {
        return "";
    }
    if (part.separator) {
        text = text.replace(/ /g, part.separator);
    }
    // A number has no letters of its own, and a range's letter keeps the template's case.
    if (!NUMBER_KEYS.has(simplifyToken(part.token))) {
        text = applyTokenCase(part.token, text);
    }
    text = cleanFileName(text);
    if (text === "") {
        return "";
    }
    tally.resolved += 1;
    return part.prefix + text + part.suffix;
}

/**
 * @param {Array<Record<string, string>>} parts
 * @param {Record<string, unknown>} ctx
 * @param {Array<string>} required Context keys whose blank value skips the file.
 * @returns {string|null}
 */
function skipReason(parts, ctx, required) {
    // A film's extra and a disc's own files keep their names. The loader sets the role only
    // for a movie file that is not the feature.
    const role = ctx["file.film_role"];
    if (role === "disc") {
        return "A disc's own files keep their names.";
    }
    if (typeof role === "string" && role !== "") {
        return "An extra keeps its own name.";
    }
    // The loader sets the part count only for a film in more than one part.
    const partCount = ctx["file.film_parts"];
    if (typeof partCount === "number" && partCount > 1) {
        return "Each part of a multi-part film keeps its name.";
    }
    // The loader sets the part count only for an episode in more than one part.
    const episodePartCount = ctx["file.episode_parts"];
    if (typeof episodePartCount === "number" && episodePartCount > 1) {
        return "Each part of an episode in parts keeps its name.";
    }
    const named = new Set();
    let needsEpisode = false;
    let everyEpisodeHasALetter = true;
    for (const [index, part] of parts.entries()) {
        if (part.kind === "field") {
            const id = part.group + "." + part.field;
            if (isBlockedField(id)) {
                return blockedSkipReason(id);
            }
            continue;
        }
        if (part.kind !== "naming" && part.kind !== "edition") {
            continue;
        }
        const key = simplifyToken(part.token);
        named.add(key);
        if (key === "episode") {
            needsEpisode = true;
            everyEpisodeHasALetter = everyEpisodeHasALetter && rangeLetter(index > 0 ? parts[index - 1] : null, part) !== "";
        }
    }
    // One file, two or more episodes. The loader leaves out the last episode when the
    // numbers have a gap, because no range names episodes 1 and 3 alone.
    const multiEpisode = (intOrNull(ctx, "entry.count") || 0) > 1;
    if (needsEpisode && multiEpisode) {
        if (intOrNull(ctx, "lastepisode") === null) {
            return "The file's episodes are not numbered in a row.";
        }
        if (!everyEpisodeHasALetter) {
            return "This template cannot name a range of episodes without an E or x right before {episode}.";
        }
    }
    // An absolute number with no last one would name one episode of the file's two or more.
    if (named.has("absolute") && multiEpisode
        && intOrNull(ctx, "absolute") !== null && intOrNull(ctx, "lastabsolute") === null) {
        return "The file's absolute numbers are not in a row.";
    }
    // A season or episode number a template names is needed whatever the media kind, as
    // FilenameTemplateTokenTable::NEEDED_NUMBER_KEYS says.
    for (const key of new Set([...required, ...NEEDED_NUMBER_KEYS])) {
        if (named.has(key) && intOrNull(ctx, key) === null) {
            return key.charAt(0).toUpperCase() + key.slice(1) + " is missing.";
        }
    }
    if (named.has("airdate") && !EPISODE_NUMBER_KEYS.some((key) => named.has(key) && intOrNull(ctx, key) !== null)) {
        if (printValue(ctx, "airdate") === "") {
            return "Air date is missing.";
        }
        // Sonarr reads such a name as the first episode alone and counts the others as missing.
        if (multiEpisode) {
            return "The file holds more than one episode, and this template would name it by the first air date alone.";
        }
    }
    return null;
}

/**
 * The context keys a token table scope requires, or none for a missing or unknown scope.
 *
 * @param {Record<string, {required?: unknown}>} scopes The token table's builder scopes.
 * @param {string} scope
 * @returns {Array<string>}
 */
function requiredKeysFor(scopes, scope) {
    const entry = scopes && scope ? scopes[scope] : null;
    return entry && Array.isArray(entry.required) ? entry.required.map(String) : [];
}

/**
 * @param {string} template
 * @param {Record<string, unknown>} ctx
 * @param {{required?: Array<string>}} [options] `required` is the file's scope's list
 *   from the token table, the context keys whose blank value skips the file.
 * @returns {{stem: string|null, skipReason: string|null}}
 */
function renderFilenameTemplate(template, ctx, options) {
    const required = options && Array.isArray(options.required) ? options.required : [];
    const parts = parseParts(String(template));
    const skip = skipReason(parts, ctx || {}, required);
    if (skip !== null) {
        return {stem: null, skipReason: skip};
    }
    let out = "";
    const tally = {tokens: 0, resolved: 0};
    let previous = null;
    for (const part of parts) {
        out += renderPart(part, ctx || {}, tally, rangeLetter(previous, part));
        previous = part;
    }
    // Every token came back empty, so the stem is whatever punctuation the template held
    // between them. That is a rename to `.mkv` or to `SE`, not a name.
    if (tally.tokens > 0 && tally.resolved === 0) {
        return {stem: null, skipReason: "No metadata resolved for this file."};
    }
    const stem = cleanFilename(out).replaceAll("{ellipsis}", "...");
    if (stem === "") {
        return {stem: null, skipReason: "The template renders an empty name."};
    }
    return {stem, skipReason: null};
}

export {
    TOKEN_PATTERN,
    BLOCKED_FIELDS,
    BLOCKED_ADDRESS_NAMES,
    BLOCKED_COLUMN_NAMES,
    KNOWN_KEYS,
    NUMBER_KEYS,
    simplifyToken,
    parseParts,
    cleanFilename,
    renderFilenameTemplate,
    requiredKeysFor,
};
