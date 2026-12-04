/**
 * Tests for the Edit tracks selection model.
 *
 * Mirrors: web/assets/js/app/track-editor-selection.js
 *
 * The model is pure, so every case builds plain row descriptions. Two fixtures carry the
 * plan's hard cases: a file with an English 5.1 and an English stereo track, and a file with
 * 20 tracks.
 */

import {describe, expect, it} from "vitest";
import {
    FLAG_ORDER,
    PROPERTIES,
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
} from "app/track-editor-selection";

/**
 * A row description with every flag unknown unless given.
 *
 * @param {Record<string, *>} fields
 */
function row(fields) {
    return {
        fileId: "f1",
        rowId: "r",
        type: "audio",
        language: "",
        codec: "",
        channels: "",
        title: "",
        removed: false,
        ...fields,
        flags: {
            forced: "unknown",
            default: "unknown",
            hearing_impaired: "unknown",
            commentary: "unknown",
            visual_impaired: "unknown",
            original: "unknown",
            enabled: "unknown",
            ...(fields.flags || {}),
        },
    };
}

/** Two episodes, each with an English 5.1, an English stereo and a Japanese track. */
function twoEnglishTracks() {
    const file = (fileId) => [
        row({fileId, rowId: fileId + "-v1", type: "video", codec: "HEVC"}),
        row({fileId, rowId: fileId + "-a1", language: "en", codec: "E-AC-3", channels: "5.1", title: "English 5.1",
            flags: {default: "on"}}),
        row({fileId, rowId: fileId + "-a2", language: "en", codec: "AAC", channels: "2.0", title: "English Stereo"}),
        row({fileId, rowId: fileId + "-a3", language: "ja", codec: "AAC", channels: "2.0", title: "Japanese"}),
        row({fileId, rowId: fileId + "-s1", type: "text", language: "en", codec: "ASS", title: "English Full"}),
        row({fileId, rowId: fileId + "-s2", type: "text", language: "en", codec: "ASS", title: "Signs",
            flags: {forced: "on"}}),
    ];
    return numberTracks([...file("e1"), ...file("e2")]);
}

/** One file with a video track, 3 audio tracks and 16 subtitle tracks: 20 tracks. */
function twentyTracks({removed = []} = {}) {
    const languages = ["en", "es", "fr", "de", "it", "pt", "nl", "sv", "da", "fi", "pl", "cs", "el", "he", "hi", "ko"];
    const rows = [
        row({rowId: "v1", type: "video", codec: "HEVC"}),
        row({rowId: "a1", language: "ja", codec: "FLAC", channels: "2.0"}),
        row({rowId: "a2", language: "en", codec: "E-AC-3", channels: "5.1"}),
        row({rowId: "a3", language: "en", codec: "AAC", channels: "2.0", title: "Director's Commentary"}),
        ...languages.map((language, index) => row({
            rowId: "s" + (index + 1), type: "text", language, codec: "SRT",
        })),
    ];
    return numberTracks(rows.map((entry) => ({...entry, removed: removed.includes(entry.rowId)})));
}

/** @param {Set<string>} ids */
const sorted = (ids) => [...ids].sort();

/** @param {Record<string, *>} chosen */
function query(chosen) {
    const built = emptyQuery();
    Object.entries(chosen).forEach(([facet, values]) => {
        if (facet === "titleContains") {
            built.titleContains = values;
        } else {
            values.forEach((value) => built[facet].add(value));
        }
    });
    return built;
}

describe("numberTracks", () => {
    it("counts the kept tracks of each type in each file from 1", () => {
        const rows = twoEnglishTracks();
        expect(rows.map((entry) => entry.place)).toEqual([1, 1, 2, 3, 1, 2, 1, 1, 2, 3, 1, 2]);
    });

    it("gives a removed track no number and moves the ones after it up", () => {
        const rows = twentyTracks({removed: ["a1", "s2"]});
        const place = (id) => rows.find((entry) => entry.rowId === id).place;
        expect(place("a1")).toBeNull();
        expect(place("a2")).toBe(1);
        expect(place("a3")).toBe(2);
        expect(place("s1")).toBe(1);
        expect(place("s2")).toBeNull();
        expect(place("s3")).toBe(2);
        expect(place("s16")).toBe(15);
    });
});

describe("facetOptions", () => {
    it("lists the present types in Video, Audio, Subtitles order", () => {
        const rows = numberTracks([row({rowId: "s", type: "text"}), row({rowId: "a"}), row({rowId: "v", type: "video"})]);
        expect(facetOptions(rows).type).toEqual([
            {value: "video", label: "Video"},
            {value: "audio", label: "Audio"},
            {value: "text", label: "Subtitles"},
        ]);
        expect(facetOptions(numberTracks([row({rowId: "a"})])).type.map((type) => type.value)).toEqual(["audio"]);
    });

    it("orders languages by how many tracks use them, with no language last", () => {
        const options = facetOptions(twoEnglishTracks());
        expect(options.language).toEqual(["en", "ja", ""]);
    });

    it("reads und as no language and ignores the case of a code", () => {
        const rows = numberTracks([
            row({rowId: "a", language: "und"}),
            row({rowId: "b", language: "EN"}),
            row({rowId: "c", language: "en"}),
        ]);
        expect(facetOptions(rows).language).toEqual(["en", ""]);
        expect(languageKey(" UND ")).toBe("");
    });

    it("offers only the values of the chosen types", () => {
        const rows = twoEnglishTracks();
        const audio = facetOptions(rows, query({type: ["audio"]}));
        expect(audio.language).toEqual(["en", "ja"]);
        expect(audio.track).toEqual([1, 2, 3]);
        expect(audio.codec).toEqual([{type: "audio", label: "Audio", values: ["AAC", "E-AC-3"]}]);
        expect(audio.channels).toEqual(["2.0", "5.1"]);

        const video = facetOptions(rows, query({type: ["video"]}));
        expect(video.language).toEqual([""]);
        expect(video.track).toEqual([1]);
        expect(video.channels).toEqual([]);
    });

    it("lists every codec grouped by type when no type is chosen", () => {
        expect(facetOptions(twoEnglishTracks()).codec).toEqual([
            {type: "video", label: "Video", values: ["HEVC"]},
            {type: "audio", label: "Audio", values: ["AAC", "E-AC-3"]},
            {type: "text", label: "Subtitles", values: ["ASS"]},
        ]);
    });

    it("offers Track numbers up to 20 and drops a removed track's number", () => {
        expect(facetOptions(twentyTracks()).track).toHaveLength(16);
        expect(facetOptions(twentyTracks(), query({type: ["text"]})).track).toEqual(
            Array.from({length: 16}, (_, index) => index + 1),
        );
        expect(facetOptions(twentyTracks({removed: ["s16"]}), query({type: ["text"]})).track).toHaveLength(15);
    });

    it("keeps Flags in Forced, Default, then the Other menu", () => {
        expect(facetOptions([]).properties).toBe(PROPERTIES);
        expect(PROPERTIES.map((entry) => entry.label)).toEqual([
            "Forced", "Default", "SDH", "Commentary", "Audio Description", "Original Language", "Disabled",
        ]);
        expect(PROPERTIES.filter((entry) => !entry.other).map((entry) => entry.value)).toEqual(["forced", "default", "hearing_impaired"]);
    });

    it("sorts channels by their number", () => {
        const rows = numberTracks([
            row({rowId: "a", channels: "7.1"}),
            row({rowId: "b", channels: "2.0"}),
            row({rowId: "c", channels: "5.1"}),
            row({rowId: "d", channels: "10ch"}),
        ]);
        expect(facetOptions(rows).channels).toEqual(["2.0", "5.1", "7.1", "10ch"]);
    });
});

describe("Matches", () => {
    const rows = twoEnglishTracks();
    const ids = (chosen) => sorted(new Set(rows.filter((entry) => matches(entry, query(chosen))).map((entry) => entry.rowId)));

    it("widens within a facet and narrows across facets", () => {
        expect(ids({type: ["audio", "video"]})).toHaveLength(8);
        expect(ids({type: ["audio"], language: ["ja"]})).toEqual(["e1-a3", "e2-a3"]);
        expect(ids({language: ["en", "ja"], type: ["audio"]})).toHaveLength(6);
    });

    it("tells the two English tracks apart by Track, codec and channels", () => {
        expect(ids({language: ["en"], type: ["audio"]})).toEqual(["e1-a1", "e1-a2", "e2-a1", "e2-a2"]);
        expect(ids({language: ["en"], type: ["audio"], track: [2]})).toEqual(["e1-a2", "e2-a2"]);
        expect(ids({language: ["en"], channels: ["5.1"]})).toEqual(["e1-a1", "e2-a1"]);
        expect(ids({language: ["en"], codec: ["aac"]})).toEqual(["e1-a2", "e2-a2"]);
    });

    it("matches a Track number within each type", () => {
        expect(ids({track: [2]})).toEqual(["e1-a2", "e1-s2", "e2-a2", "e2-s2"]);
    });

    it("matches Flags by the current flag state", () => {
        expect(ids({properties: ["forced"]})).toEqual(["e1-s2", "e2-s2"]);
        expect(ids({properties: ["forced", "default"]})).toEqual(["e1-a1", "e1-s2", "e2-a1", "e2-s2"]);
    });

    it("matches Commentary by the flag or by the word in the title", () => {
        const flagged = row({rowId: "flag", flags: {commentary: "on"}});
        const titled = row({rowId: "title", title: "Director's COMMENTARY"});
        const plain = row({rowId: "plain", title: "Stereo"});
        const commentary = query({properties: ["commentary"]});
        expect(matches({...flagged, place: 1}, commentary)).toBe(true);
        expect(matches({...titled, place: 1}, commentary)).toBe(true);
        expect(matches({...plain, place: 1}, commentary)).toBe(false);
    });

    it("matches SDH by the flag or by an SDH word in the title", () => {
        const sdh = query({properties: ["hearing_impaired"]});
        const matching = (fields) => matches({...row(fields), place: 1}, sdh);
        expect(matching({flags: {hearing_impaired: "on"}})).toBe(true);
        expect(matching({title: "Dubtitle | SDH"})).toBe(true);
        expect(matching({title: "English [CC]"})).toBe(true);
        expect(matching({title: "CC_DSNP"})).toBe(true);
        expect(matching({title: "Deutsch (HoH)"})).toBe(true);
        expect(matching({title: "SDH2"})).toBe(true);
        expect(matching({title: "Occasional"})).toBe(false);
        expect(matching({title: "McCaleb"})).toBe(false);
        expect(matching({title: "Dubtitle"})).toBe(false);
        expect(matching({title: "Dubtitle", flags: {hearing_impaired: "off"}})).toBe(false);
    });

    it("matches Disabled only when Enabled is known to be off", () => {
        const disabled = query({properties: ["disabled"]});
        expect(matches({...row({flags: {enabled: "off"}}), place: 1}, disabled)).toBe(true);
        expect(matches({...row({flags: {enabled: "unknown"}}), place: 1}, disabled)).toBe(false);
        expect(matches({...row({flags: {enabled: "on"}}), place: 1}, disabled)).toBe(false);
    });

    it("matches Title contains without regard to case", () => {
        expect(ids({titleContains: " stereo "})).toEqual(["e1-a2", "e2-a2"]);
        expect(ids({titleContains: "   "})).toHaveLength(12);
    });

    it("keeps a removed track out of every Track number and in every other facet", () => {
        const removed = twentyTracks({removed: ["a1"]}).find((entry) => entry.rowId === "a1");
        expect(matches(removed, query({type: ["audio"]}))).toBe(true);
        expect(matches(removed, query({language: ["ja"]}))).toBe(true);
        expect(matches(removed, query({track: [1]}))).toBe(false);
    });

    it("matches every track with an empty query", () => {
        expect(isEmptyQuery(emptyQuery())).toBe(true);
        expect(ids({})).toHaveLength(12);
    });
});

describe("toggleChip", () => {
    const rows = twoEnglishTracks();

    it("turns a value on and off in a copy", () => {
        const base = emptyQuery();
        const on = toggleChip(base, "language", "JA", rows);
        expect(isChosen(on, "language", "ja")).toBe(true);
        expect(base.language.size).toBe(0);
        expect(isChosen(toggleChip(on, "language", "ja", rows), "language", "ja")).toBe(false);
    });

    it("stores Track values as numbers and codecs in lowercase", () => {
        const chosen = toggleChip(toggleChip(emptyQuery(), "track", "2", rows), "codec", "E-AC-3", rows);
        expect([...chosen.track]).toEqual([2]);
        expect([...chosen.codec]).toEqual(["e-ac-3"]);
        expect(isChosen(chosen, "codec", "E-AC-3")).toBe(true);
    });

    it("drops the values a type change no longer offers", () => {
        let chosen = toggleChip(emptyQuery(), "type", "audio", rows);
        chosen = toggleChip(chosen, "language", "ja", rows);
        chosen = toggleChip(chosen, "track", 3, rows);
        chosen = toggleChip(chosen, "channels", "2.0", rows);
        chosen = toggleChip(chosen, "codec", "AAC", rows);

        const subtitles = toggleChip(toggleChip(chosen, "type", "audio", rows), "type", "text", rows);
        expect([...subtitles.type]).toEqual(["text"]);
        expect([...subtitles.language]).toEqual([]);
        expect([...subtitles.track]).toEqual([]);
        expect([...subtitles.channels]).toEqual([]);
        expect([...subtitles.codec]).toEqual([]);

        const widened = toggleChip(chosen, "type", "text", rows);
        expect([...widened.language]).toEqual(["ja"]);
        expect([...widened.track]).toEqual([3]);
    });

    it("sets Title contains in a copy", () => {
        const base = emptyQuery();
        expect(withTitleContains(base, "Signs").titleContains).toBe("Signs");
        expect(base.titleContains).toBe("");
    });
});

describe("the selection", () => {
    const rows = twoEnglishTracks();

    it("replaces the selection with a pick", () => {
        const first = pick(rows, query({type: ["video"]}));
        expect(sorted(first.ids)).toEqual(["e1-v1", "e2-v1"]);
        const second = pick(rows, query({language: ["ja"]}));
        expect(sorted(second.ids)).toEqual(["e1-a3", "e2-a3"]);
        expect(second.byHand).toBe(false);
        expect(isChosen(second.query, "language", "ja")).toBe(true);
    });

    it("selects nothing with an empty query", () => {
        expect(pick(rows, emptyQuery())).toEqual(emptySelection());
    });

    it("narrows the current query with a plain chip click", () => {
        let selection = clickChip(emptySelection(), rows, "type", "audio");
        expect(selection.ids.size).toBe(6);
        selection = clickChip(selection, rows, "language", "ja");
        expect(sorted(selection.ids)).toEqual(["e1-a3", "e2-a3"]);
        selection = clickChip(selection, rows, "language", "ja");
        expect(selection.ids.size).toBe(6);
        selection = clickChip(selection, rows, "type", "audio");
        expect(selection).toEqual(emptySelection());
    });

    it("keeps the query when Ctrl adds to an empty selection", () => {
        const selection = clickChip(emptySelection(), rows, "language", "ja", {add: true});
        expect(sorted(selection.ids)).toEqual(["e1-a3", "e2-a3"]);
        expect(selection.byHand).toBe(false);
        expect(isChosen(selection.query, "language", "ja")).toBe(true);
    });

    it("adds a chip's own tracks with Ctrl and reads as changed by hand", () => {
        const audioJapanese = pick(rows, query({type: ["audio"], language: ["ja"]}));
        const added = clickChip(audioJapanese, rows, "type", "video", {add: true});
        expect(sorted(added.ids)).toEqual(["e1-a3", "e1-v1", "e2-a3", "e2-v1"]);
        expect(added.query).toBeNull();
        expect(added.byHand).toBe(true);
    });

    it("leaves the selection alone when Ctrl adds nothing new", () => {
        const audio = pick(rows, query({type: ["audio"]}));
        expect(add(audio, rows, query({language: ["ja"], type: ["audio"]}))).toBe(audio);
    });

    it("turns the query off when a track is checked by hand", () => {
        const japanese = pick(rows, query({language: ["ja"]}));
        const checked = toggleByHand(japanese, "e1-a2");
        expect(sorted(checked.ids)).toEqual(["e1-a2", "e1-a3", "e2-a3"]);
        expect(checked.query).toBeNull();
        expect(checked.byHand).toBe(true);

        const unchecked = toggleByHand(checked, "e1-a3");
        expect(sorted(unchecked.ids)).toEqual(["e1-a2", "e2-a3"]);
        expect(unchecked.byHand).toBe(true);
    });

    it("is no longer changed by hand once the last check mark is gone", () => {
        const one = toggleByHand(emptySelection(), "e1-a1");
        expect(one.byHand).toBe(true);
        expect(toggleByHand(one, "e1-a1")).toEqual(emptySelection());
    });

    it("starts a new query with a plain chip click after a change by hand", () => {
        const byHand = toggleByHand(pick(rows, query({type: ["audio"]})), "e1-v1");
        const fresh = clickChip(byHand, rows, "language", "ja");
        expect(sorted(fresh.ids)).toEqual(["e1-a3", "e2-a3"]);
        expect(fresh.byHand).toBe(false);
        expect([...fresh.query.type]).toEqual([]);
    });

    it("checks and unchecks a range by hand", () => {
        const ranged = checkMany(emptySelection(), ["e1-a1", "e1-a2", "e1-a3"], true);
        expect(ranged.ids.size).toBe(3);
        expect(ranged.byHand).toBe(true);
        expect(checkMany(ranged, ["e1-a1", "e1-a2"], true)).toBe(ranged);
        expect(sorted(checkMany(ranged, ["e1-a1", "e1-a2"], false).ids)).toEqual(["e1-a3"]);
    });
});

describe("refresh", () => {
    const rows = twoEnglishTracks();

    it("drops the tracks of a hidden file and keeps a query that still describes the rest", () => {
        const audio = pick(rows, query({type: ["audio"]}));
        const visible = rows.filter((entry) => entry.fileId === "e1");
        const refreshed = refresh(audio, visible);
        expect(sorted(refreshed.ids)).toEqual(["e1-a1", "e1-a2", "e1-a3"]);
        expect(refreshed.query).toBe(audio.query);
    });

    it("drops the query once an edit leaves it describing other tracks", () => {
        const japanese = pick(rows, query({language: ["ja"]}));
        const edited = rows.map((entry) => (entry.rowId === "e1-a3" ? {...entry, language: "en"} : entry));
        const refreshed = refresh(japanese, edited);
        expect(sorted(refreshed.ids)).toEqual(["e1-a3", "e2-a3"]);
        expect(refreshed.query).toBeNull();
        expect(refreshed.byHand).toBe(false);
    });

    it("returns the same selection when nothing changed", () => {
        const audio = pick(rows, query({type: ["audio"]}));
        expect(refresh(audio, rows)).toBe(audio);
    });
});

describe("likeThis", () => {
    it("offers language, place, codec and channels, and type, with counts", () => {
        const rows = twoEnglishTracks();
        const stereo = rows.find((entry) => entry.rowId === "e1-a2");
        const entries = likeThis(stereo, rows, (key) => ({en: "English", ja: "Japanese"})[key]);
        expect(entries.map((entry) => [entry.key, entry.label, entry.count])).toEqual([
            ["language", "English audio", 4],
            ["place", "2nd audio track", 2],
            ["codec", "AAC 2.0 audio", 4],
            ["type", "All audio", 6],
        ]);
    });

    it("carries the query that selects each entry", () => {
        const rows = twoEnglishTracks();
        const stereo = rows.find((entry) => entry.rowId === "e1-a2");
        const place = likeThis(stereo, rows).find((entry) => entry.key === "place");
        const selection = pick(rows, place.query);
        expect(sorted(selection.ids)).toEqual(["e1-a2", "e2-a2"]);
        expect(isChosen(selection.query, "type", "audio")).toBe(true);
        expect(isChosen(selection.query, "track", 2)).toBe(true);
    });

    it("agrees with the Track chip in a 20-track file after a removal", () => {
        const rows = twentyTracks({removed: ["s1", "s2"]});
        const subtitle = rows.find((entry) => entry.rowId === "s14");
        const place = likeThis(subtitle, rows).find((entry) => entry.key === "place");
        expect(place.label).toBe("12th subtitle track");
        const chip = clickChip(clickChip(emptySelection(), rows, "type", "text"), rows, "track", 12);
        expect(sorted(pick(rows, place.query).ids)).toEqual(sorted(chip.ids));
        expect(sorted(chip.ids)).toEqual(["s14"]);
    });

    it("leaves out the place entry of a removed track", () => {
        const rows = twentyTracks({removed: ["a1"]});
        const removed = rows.find((entry) => entry.rowId === "a1");
        expect(likeThis(removed, rows).map((entry) => entry.key)).toEqual(["language", "codec", "type"]);
    });

    it("names a track with no language and a codec without channels", () => {
        const rows = twentyTracks();
        const video = rows.find((entry) => entry.rowId === "v1");
        expect(likeThis(video, rows).map((entry) => entry.label)).toEqual([
            "Video with no language", "1st video track", "HEVC video", "All video",
        ]);
        const subtitle = rows.find((entry) => entry.rowId === "s3");
        expect(likeThis(subtitle, rows).map((entry) => entry.label)).toEqual([
            "fr subtitles", "3rd subtitle track", "SRT subtitles", "All subtitles",
        ]);
    });

    it("counts a commentary title in the codec entry like any other track", () => {
        const rows = twentyTracks();
        const commentary = rows.find((entry) => entry.rowId === "a3");
        expect(likeThis(commentary, rows).find((entry) => entry.key === "codec").count).toBe(1);
    });
});

describe("ordinal", () => {
    it("writes English ordinals", () => {
        expect([1, 2, 3, 4, 11, 12, 13, 20, 21, 22, 23, 101, 111].map(ordinal)).toEqual([
            "1st", "2nd", "3rd", "4th", "11th", "12th", "13th", "20th", "21st", "22nd", "23rd", "101st", "111th",
        ]);
    });
});

describe("summary", () => {
    const rows = twoEnglishTracks();

    it("counts the tracks and files of the selection", () => {
        const result = summary(pick(rows, query({language: ["ja"]})), rows);
        expect(result.count).toBe(2);
        expect(result.files).toBe(2);
        expect(result.perFile).toEqual(new Map([["e1", 1], ["e2", 1]]));
        expect(result.types).toEqual(["audio"]);
    });

    it("shows one value or Mixed for each field", () => {
        const japanese = summary(pick(rows, query({language: ["ja"]})), rows);
        expect(japanese.language).toEqual({value: "ja", mixed: false});
        expect(japanese.title).toEqual({value: "Japanese", mixed: false});

        const audio = summary(pick(rows, query({type: ["audio"]})), rows);
        expect(audio.language).toEqual({value: "", mixed: true});
        expect(audio.title).toEqual({value: "", mixed: true});
        expect(audio.types).toEqual(["audio"]);
    });

    it("counts each flag's states in the rows' order", () => {
        const result = summary(pick(rows, query({type: ["audio", "text"], language: ["en"]})), rows);
        expect(Object.keys(result.flags)).toEqual([...FLAG_ORDER]);
        expect(result.flags.default).toEqual({on: 2, off: 0, unknown: 6});
        expect(result.flags.forced).toEqual({on: 2, off: 0, unknown: 6});
        expect(result.types).toEqual(["audio", "text"]);
    });

    it("says when every selected track is already removed", () => {
        const removedRows = twentyTracks({removed: ["a1", "a2"]});
        const both = checkMany(emptySelection(), ["a1", "a2"], true);
        expect(summary(both, removedRows)).toMatchObject({removed: 2, allRemoved: true});
        const mixed = toggleByHand(both, "a3");
        expect(summary(mixed, removedRows)).toMatchObject({removed: 2, allRemoved: false});
    });

    it("summarizes an empty selection as nothing", () => {
        const result = summary(emptySelection(), rows);
        expect(result).toMatchObject({count: 0, files: 0, removed: 0, allRemoved: false, types: []});
        expect(result.language).toEqual({value: "", mixed: false});
    });
});
