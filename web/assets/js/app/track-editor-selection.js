/**
 * The Edit Tracks selection model: what each facet offers, which tracks a query matches, and
 * the selection itself.
 *
 * Every function is pure. The caller describes each row from the DOM and passes the list in.
 */

/**
 * One track row as the caller reads it from the dialog.
 *
 * `place` counts the kept tracks of one type in one file from 1, and is null for a removed
 * track. `numberTracks()` fills it in. Flags hold the row's current state.
 *
 * @typedef {"on"|"off"|"unknown"} FlagState
 * @typedef {{fileId: string, rowId: string, type: string, place: number|null, language: string,
 *     codec: string, channels: string, title: string, flags: Record<string, FlagState>,
 *     removed: boolean}} TrackRow
 */

/**
 * The chosen values of each facet, plus Title contains.
 *
 * Language and Codec hold lowercase keys, Track holds numbers. An empty facet constrains
 * nothing.
 *
 * @typedef {{type: Set<string>, language: Set<string>, track: Set<number>, properties: Set<string>,
 *     codec: Set<string>, channels: Set<string>, titleContains: string}} Query
 * @typedef {"type"|"language"|"track"|"properties"|"codec"|"channels"} Facet
 */

/**
 * The selected row ids and the query that describes them.
 *
 * `query` is null when no query describes the ids. `byHand` is true when the user changed
 * the ids themselves, by a checkbox or a Ctrl+click, and is never true beside a query.
 *
 * @typedef {{ids: Set<string>, query: Query|null, byHand: boolean}} Selection
 */

/** @typedef {{key: string, label: string, query: Query, count: number}} LikeThisEntry */

/** @type {ReadonlyArray<{value: string, label: string}>} */
const TYPES = Object.freeze([
    {value: "video", label: "Video"},
    {value: "audio", label: "Audio"},
    {value: "text", label: "Subtitles"},
]);

/**
 * The Properties facet in the strip's order. `other` entries sit in the Other menu.
 *
 * @type {ReadonlyArray<{value: string, label: string, other: boolean}>}
 */
const PROPERTIES = Object.freeze([
    {value: "forced", label: "Forced", other: false},
    {value: "default", label: "Default", other: false},
    {value: "hearing_impaired", label: "SDH", other: false},
    {value: "commentary", label: "Commentary", other: true},
    {value: "visual_impaired", label: "Audio Description", other: true},
    {value: "original", label: "Original Language", other: true},
    {value: "disabled", label: "Disabled", other: true},
]);

/** The row flags in the order the rows and the Flags popover show them. */
const FLAG_ORDER = Object.freeze([
    "enabled", "forced", "default", "hearing_impaired", "commentary", "visual_impaired", "original",
]);

/** A title containing this text marks a commentary track, as `TrackRoleDetector::COMMENTARY_TEXT` does. */
const COMMENTARY_TEXT = "commentary";

/**
 * A title word that marks an SDH track, from `TrackRoleDetector::SDH_WORDS`. A word matches
 * when no letter touches it on either side, as `TrackRoleDetector::isSdh()` reads it.
 */
const SDH_TITLE = /(?<!\p{L})(?:SDH|CC|HoH)(?!\p{L})/iu;

/** @type {Record<string, {noun: string, track: string}>} */
const TYPE_WORDS = {
    video: {noun: "video", track: "video track"},
    audio: {noun: "audio", track: "audio track"},
    text: {noun: "subtitles", track: "subtitle track"},
};

/** @returns {Query} */
function emptyQuery() {
    return {
        type: new Set(),
        language: new Set(),
        track: new Set(),
        properties: new Set(),
        codec: new Set(),
        channels: new Set(),
        titleContains: "",
    };
}

/** @param {Query} query @returns {Query} */
function cloneQuery(query) {
    return {
        type: new Set(query.type),
        language: new Set(query.language),
        track: new Set(query.track),
        properties: new Set(query.properties),
        codec: new Set(query.codec),
        channels: new Set(query.channels),
        titleContains: query.titleContains,
    };
}

/** @param {Query} query @returns {boolean} */
function isEmptyQuery(query) {
    return query.type.size === 0
        && query.language.size === 0
        && query.track.size === 0
        && query.properties.size === 0
        && query.codec.size === 0
        && query.channels.size === 0
        && query.titleContains.trim() === "";
}

/**
 * A language's facet key: the code in lowercase, with "und" read as no language.
 *
 * @param {string} language
 * @returns {string}
 */
function languageKey(language) {
    const key = String(language || "").trim().toLowerCase();
    return key === "und" ? "" : key;
}

/** @param {string} codec @returns {string} */
function codecKey(codec) {
    return String(codec || "").trim().toLowerCase();
}

/**
 * The key a facet value is stored under in a query.
 *
 * @param {Facet} facet
 * @param {string|number} value
 * @returns {string|number}
 */
function facetKey(facet, value) {
    if (facet === "track") {
        return Number(value);
    }
    if (facet === "language") {
        return languageKey(String(value));
    }
    if (facet === "codec") {
        return codecKey(String(value));
    }
    return String(value).trim();
}

/**
 * Whether a value is chosen in a query's facet.
 *
 * @param {Query} query
 * @param {Facet} facet
 * @param {string|number} value
 * @returns {boolean}
 */
function isChosen(query, facet, value) {
    return /** @type {Set<string|number>} */ (query[facet]).has(facetKey(facet, value));
}

/**
 * Numbers each kept track within its type and file, in the order given.
 *
 * A removed track keeps no number, so the Track chips and the A2 labels always agree.
 *
 * @template {Omit<TrackRow, "place">} T
 * @param {T[]} rows rows in display order
 * @returns {Array<T & {place: number|null}>}
 */
function numberTracks(rows) {
    /** @type {Map<string, number>} */
    const counters = new Map();
    return rows.map((row) => {
        if (row.removed) {
            return {...row, place: null};
        }
        const key = row.fileId + "\u0000" + row.type;
        const place = (counters.get(key) || 0) + 1;
        counters.set(key, place);
        return {...row, place};
    });
}

/**
 * Whether a row has one Properties value.
 *
 * Commentary also matches "commentary" in the title, as `TrackRoleDetector::isCommentary()`
 * does, and SDH matches an SDH word in the title, as `TrackRoleDetector::isSdh()` does.
 * Disabled is the Enabled flag known to be off.
 *
 * @param {TrackRow} row
 * @param {string} property
 * @returns {boolean}
 */
function hasProperty(row, property) {
    if (property === "disabled") {
        return row.flags.enabled === "off";
    }
    if (property === "commentary" && String(row.title || "").toLowerCase().includes(COMMENTARY_TEXT)) {
        return true;
    }
    if (property === "hearing_impaired" && SDH_TITLE.test(String(row.title || ""))) {
        return true;
    }
    return row.flags[property] === "on";
}

/**
 * Whether a row matches a query.
 *
 * Chosen values widen within a facet and narrow across facets. A removed track has no place,
 * so it never matches a Track value, and it matches every other facet as a kept track does.
 *
 * @param {TrackRow} row
 * @param {Query} query
 * @returns {boolean}
 */
function matches(row, query) {
    if (query.type.size > 0 && !query.type.has(row.type)) {
        return false;
    }
    if (query.language.size > 0 && !query.language.has(languageKey(row.language))) {
        return false;
    }
    if (query.track.size > 0 && (row.place === null || !query.track.has(row.place))) {
        return false;
    }
    if (query.properties.size > 0 && ![...query.properties].some((property) => hasProperty(row, property))) {
        return false;
    }
    if (query.codec.size > 0 && !query.codec.has(codecKey(row.codec))) {
        return false;
    }
    if (query.channels.size > 0 && !query.channels.has(String(row.channels || "").trim())) {
        return false;
    }
    const needle = query.titleContains.trim().toLowerCase();
    return needle === "" || String(row.title || "").toLowerCase().includes(needle);
}

/**
 * The row ids a query matches.
 *
 * @param {TrackRow[]} rows
 * @param {Query} query
 * @returns {Set<string>}
 */
function matchIds(rows, query) {
    return new Set(rows.filter((row) => matches(row, query)).map((row) => row.rowId));
}

/**
 * The values each facet offers, in the order the strip shows them.
 *
 * Type lists the types present. Language, Track, Codec and Channels offer only the values of
 * the chosen types, or of every type when none is chosen. Language runs by how many tracks
 * use it, with no language last, and holds lowercase keys.
 *
 * @param {TrackRow[]} rows
 * @param {Query} [query]
 * @returns {{type: Array<{value: string, label: string}>, language: string[], track: number[],
 *     properties: ReadonlyArray<{value: string, label: string, other: boolean}>,
 *     codec: Array<{type: string, label: string, values: string[]}>, channels: string[]}}
 */
function facetOptions(rows, query = emptyQuery()) {
    const present = new Set(rows.map((row) => row.type));
    const scoped = query.type.size === 0 ? rows : rows.filter((row) => query.type.has(row.type));
    return {
        type: TYPES.filter((type) => present.has(type.value)),
        language: languageOptions(scoped),
        track: trackOptions(scoped),
        properties: PROPERTIES,
        codec: codecOptions(scoped),
        channels: channelOptions(scoped),
    };
}

/** @param {TrackRow[]} rows @returns {string[]} */
function languageOptions(rows) {
    /** @type {Map<string, number>} */
    const counts = new Map();
    rows.forEach((row) => {
        const key = languageKey(row.language);
        counts.set(key, (counts.get(key) || 0) + 1);
    });
    return [...counts.entries()]
        .sort(([leftKey, leftCount], [rightKey, rightCount]) => {
            if ((leftKey === "") !== (rightKey === "")) {
                return leftKey === "" ? 1 : -1;
            }
            return rightCount - leftCount || leftKey.localeCompare(rightKey);
        })
        .map(([key]) => key);
}

/** @param {TrackRow[]} rows @returns {number[]} */
function trackOptions(rows) {
    const highest = rows.reduce((max, row) => (row.place !== null && row.place > max ? row.place : max), 0);
    return Array.from({length: highest}, (_, index) => index + 1);
}

/** @param {TrackRow[]} rows @returns {Array<{type: string, label: string, values: string[]}>} */
function codecOptions(rows) {
    return TYPES.map((type) => {
        /** @type {Map<string, string>} */
        const values = new Map();
        rows.forEach((row) => {
            const codec = String(row.codec || "").trim();
            if (row.type === type.value && codec !== "" && !values.has(codecKey(codec))) {
                values.set(codecKey(codec), codec);
            }
        });
        const sorted = [...values.values()].sort((left, right) => left.localeCompare(right, undefined, {sensitivity: "base"}));
        return {type: type.value, label: type.label, values: sorted};
    }).filter((group) => group.values.length > 0);
}

/** @param {TrackRow[]} rows @returns {string[]} */
function channelOptions(rows) {
    const values = new Set();
    rows.forEach((row) => {
        const channels = String(row.channels || "").trim();
        if (row.type === "audio" && channels !== "") {
            values.add(channels);
        }
    });
    return /** @type {string[]} */ ([...values])
        .sort((left, right) => parseFloat(left) - parseFloat(right) || left.localeCompare(right));
}

/**
 * Turns one facet value on or off in a copy of a query.
 *
 * A Type change drops the Language, Track, Codec and Channels values the new types no longer
 * offer, so no chip that left the strip keeps narrowing the selection.
 *
 * @param {Query} query
 * @param {Facet} facet
 * @param {string|number} value
 * @param {TrackRow[]} rows
 * @returns {Query}
 */
function toggleChip(query, facet, value, rows) {
    const next = cloneQuery(query);
    const values = /** @type {Set<string|number>} */ (next[facet]);
    const key = facetKey(facet, value);
    if (values.has(key)) {
        values.delete(key);
    } else {
        values.add(key);
    }
    if (facet === "type") {
        const offered = facetOptions(rows, next);
        keepOffered(next.language, new Set(offered.language));
        keepOffered(next.track, new Set(offered.track));
        keepOffered(next.codec, new Set(offered.codec.flatMap((group) => group.values.map(codecKey))));
        keepOffered(next.channels, new Set(offered.channels));
    }
    return next;
}

/**
 * @template T
 * @param {Set<T>} chosen
 * @param {Set<T>} offered
 */
function keepOffered(chosen, offered) {
    [...chosen].forEach((value) => {
        if (!offered.has(value)) {
            chosen.delete(value);
        }
    });
}

/**
 * A copy of a query with Title contains set.
 *
 * @param {Query} query
 * @param {string} text
 * @returns {Query}
 */
function withTitleContains(query, text) {
    const next = cloneQuery(query);
    next.titleContains = String(text || "");
    return next;
}

/** @returns {Selection} */
function emptySelection() {
    return {ids: new Set(), query: null, byHand: false};
}

/**
 * Replaces the selection with the tracks a query matches. An empty query selects nothing.
 *
 * @param {TrackRow[]} rows
 * @param {Query} query
 * @returns {Selection}
 */
function pick(rows, query) {
    if (isEmptyQuery(query)) {
        return emptySelection();
    }
    return {ids: matchIds(rows, query), query: cloneQuery(query), byHand: false};
}

/**
 * Adds the tracks a query matches, as a Ctrl+click does.
 *
 * Added to an empty selection, the query describes the result and stays. Added to anything
 * else, no query describes the union, so the selection reads as changed by hand.
 *
 * @param {Selection} selection
 * @param {TrackRow[]} rows
 * @param {Query} query
 * @returns {Selection}
 */
function add(selection, rows, query) {
    if (selection.ids.size === 0) {
        return pick(rows, query);
    }
    const ids = new Set(selection.ids);
    matchIds(rows, query).forEach((id) => ids.add(id));
    if (ids.size === selection.ids.size) {
        return selection;
    }
    return {ids, query: null, byHand: true};
}

/**
 * Applies a chip click to the selection.
 *
 * A plain click toggles the chip in the current query and selects what it matches. After a
 * change by hand there is no query, so the click starts a new one. A Ctrl+click adds the
 * tracks of that chip alone.
 *
 * @param {Selection} selection
 * @param {TrackRow[]} rows
 * @param {Facet} facet
 * @param {string|number} value
 * @param {{add?: boolean}} [options]
 * @returns {Selection}
 */
function clickChip(selection, rows, facet, value, options = {}) {
    if (options.add) {
        return add(selection, rows, toggleChip(emptyQuery(), facet, value, rows));
    }
    return pick(rows, toggleChip(selection.query ?? emptyQuery(), facet, value, rows));
}

/**
 * Checks or unchecks one track by hand, which turns the query off.
 *
 * @param {Selection} selection
 * @param {string} rowId
 * @returns {Selection}
 */
function toggleByHand(selection, rowId) {
    return checkMany(selection, [rowId], !selection.ids.has(rowId));
}

/**
 * Sets several tracks to checked or unchecked by hand, as a Shift range or a file's box does.
 *
 * @param {Selection} selection
 * @param {string[]} rowIds
 * @param {boolean} checked
 * @returns {Selection}
 */
function checkMany(selection, rowIds, checked) {
    const ids = new Set(selection.ids);
    rowIds.forEach((id) => (checked ? ids.add(id) : ids.delete(id)));
    if (ids.size === selection.ids.size && [...ids].every((id) => selection.ids.has(id))) {
        return selection;
    }
    return {ids, query: null, byHand: ids.size > 0};
}

/**
 * Keeps only the ids still among the rows, and drops the query once it no longer describes them.
 *
 * Call it after the rows change: a file hidden by the search, or an edit that changed a value
 * the query matched on. The selection itself never grows here.
 *
 * @param {Selection} selection
 * @param {TrackRow[]} rows
 * @returns {Selection}
 */
function refresh(selection, rows) {
    const present = new Set(rows.map((row) => row.rowId));
    const ids = new Set([...selection.ids].filter((id) => present.has(id)));
    let query = selection.query;
    if (query !== null) {
        const matched = matchIds(rows, query);
        if (matched.size !== ids.size || ![...matched].every((id) => ids.has(id))) {
            query = null;
        }
    }
    if (ids.size === selection.ids.size && query === selection.query) {
        return selection;
    }
    return {ids, query, byHand: selection.byHand && ids.size > 0};
}

/**
 * An English ordinal: 1st, 2nd, 3rd, 4th, 11th, 21st.
 *
 * @param {number} number
 * @returns {string}
 */
function ordinal(number) {
    const tens = number % 100;
    if (tens >= 11 && tens <= 13) {
        return number + "th";
    }
    const suffix = {1: "st", 2: "nd", 3: "rd"}[number % 10] || "th";
    return number + suffix;
}

/**
 * The Select Similar Tracks entries for a row, with how many tracks each selects.
 *
 * Each entry carries the query that selects it, so picking an entry shows its chips. The
 * entries are the same type and language, the same place in its type, the same codec and
 * channels, and every track of that type. A removed track has no place entry.
 *
 * @param {TrackRow} row
 * @param {TrackRow[]} rows
 * @param {(key: string) => string} [languageName] the display name of a language key
 * @returns {LikeThisEntry[]}
 */
function likeThis(row, rows, languageName = (key) => key) {
    const words = TYPE_WORDS[row.type] || {noun: row.type, track: row.type + " track"};
    const typeLabel = TYPES.find((type) => type.value === row.type)?.label || row.type;
    const ofType = toggleChip(emptyQuery(), "type", row.type, rows);
    /** @type {Array<{key: string, label: string, query: Query}>} */
    const entries = [];

    const language = languageKey(row.language);
    const byLanguage = cloneQuery(ofType);
    byLanguage.language.add(language);
    entries.push({
        key: "language",
        label: language === "" ? typeLabel + " with no language" : languageName(language) + " " + words.noun,
        query: byLanguage,
    });

    if (row.place !== null) {
        const byPlace = cloneQuery(ofType);
        byPlace.track.add(row.place);
        entries.push({key: "place", label: ordinal(row.place) + " " + words.track, query: byPlace});
    }

    const codec = String(row.codec || "").trim();
    if (codec !== "") {
        const channels = row.type === "audio" ? String(row.channels || "").trim() : "";
        const byCodec = cloneQuery(ofType);
        byCodec.codec.add(codecKey(codec));
        if (channels !== "") {
            byCodec.channels.add(channels);
        }
        entries.push({
            key: "codec",
            label: codec + (channels !== "" ? " " + channels : "") + " " + words.noun,
            query: byCodec,
        });
    }

    entries.push({key: "type", label: "All " + words.noun, query: ofType});
    return entries.map((entry) => ({...entry, count: matchIds(rows, entry.query).size}));
}

/**
 * One field's value across the selected tracks, or Mixed when they differ.
 *
 * @param {string[]} values
 * @returns {{value: string, mixed: boolean}}
 */
function fieldValue(values) {
    const distinct = new Set(values);
    return distinct.size > 1 ? {value: "", mixed: true} : {value: values[0] ?? "", mixed: false};
}

/**
 * What the action bar and its popovers show for a selection.
 *
 * Language is a lowercase key, as the facets hold it. Each flag counts the selected tracks in
 * each state. `allRemoved` is what turns Remove into Restore.
 *
 * @param {Selection} selection
 * @param {TrackRow[]} rows
 * @returns {{count: number, files: number, perFile: Map<string, number>, types: string[],
 *     language: {value: string, mixed: boolean}, title: {value: string, mixed: boolean},
 *     flags: Record<string, {on: number, off: number, unknown: number}>, removed: number,
 *     allRemoved: boolean}}
 */
function summary(selection, rows) {
    const chosen = rows.filter((row) => selection.ids.has(row.rowId));
    /** @type {Map<string, number>} */
    const perFile = new Map();
    chosen.forEach((row) => perFile.set(row.fileId, (perFile.get(row.fileId) || 0) + 1));
    /** @type {Record<string, {on: number, off: number, unknown: number}>} */
    const flags = {};
    FLAG_ORDER.forEach((flag) => {
        const counts = {on: 0, off: 0, unknown: 0};
        chosen.forEach((row) => {
            const state = row.flags[flag];
            counts[state === "on" || state === "off" ? state : "unknown"]++;
        });
        flags[flag] = counts;
    });
    const types = new Set(chosen.map((row) => row.type));
    const removed = chosen.filter((row) => row.removed).length;
    return {
        count: chosen.length,
        files: perFile.size,
        perFile,
        types: TYPES.map((type) => type.value).filter((type) => types.has(type)),
        language: fieldValue(chosen.map((row) => languageKey(row.language))),
        title: fieldValue(chosen.map((row) => String(row.title || ""))),
        flags,
        removed,
        allRemoved: chosen.length > 0 && removed === chosen.length,
    };
}

export {
    FLAG_ORDER,
    PROPERTIES,
    TYPES,
    add,
    clickChip,
    emptyQuery,
    emptySelection,
    facetOptions,
    isChosen,
    isEmptyQuery,
    languageKey,
    likeThis,
    matches,
    numberTracks,
    ordinal,
    pick,
    refresh,
    summary,
    toggleByHand,
    checkMany,
    toggleChip,
    withTitleContains,
};
