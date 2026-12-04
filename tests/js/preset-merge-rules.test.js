/**
 * What a merge of presets holds, which presets its order matters for, and what Add to Preset adds.
 *
 * Mirrors: web/assets/js/app/preset-merge-rules.js, web/assets/js/app/template-add.js
 */

import {readFileSync} from "node:fs";
import {describe, expect, it} from "vitest";
import {mergedColumns, mergedPresets, mergedStyles, reorderedPairs, shownAfterMerge, styleOverlaps} from "app/preset-merge-rules";
import {withTemplatesAdded} from "app/template-add";

const SIZE = {source: "file", field: "file_size"};
const RATING = {source: "title", field: "rating_imdb"};
const LANGUAGE = {source: "audio", field: "language"};

const style = (id, columns, more = {}) => ({id, enabled: true, columns, operator: "is_not_null", values: [], when: [], decoration: {icon: id}, ...more});
const stylePreset = (id, styles) => ({id, name: "Style " + id, styles});
const columnPreset = (id, columns) => ({id, name: "Columns " + id, columns});
const hasTracks = (source) => source === "audio";

describe("a merge of styles", () => {
    it("holds every style of every preset, in order, with all it carried", () => {
        const off = style("b", [RATING], {enabled: false, track: 2, when: [{source: "audio"}], later: {kept: true}});
        const {rows, parts} = mergedStyles([stylePreset("1", [style("a", [SIZE])]), stylePreset("2", [off, style("c", [SIZE])])]);

        expect(rows.map((row) => row.id)).toEqual(["a", "b", "c"]);
        expect(rows[1]).toEqual(off);
        expect(parts.map(({start, added}) => [start, added])).toEqual([[0, 1], [1, 2]]);
    });

    it("gives a style whose id is taken a new one and leaves the originals alone", () => {
        const presets = [stylePreset("1", [style("a", [SIZE])]), stylePreset("2", [style("a", [RATING]), style("a_2", [SIZE])]), stylePreset("3", [style("a", [SIZE])])];
        const before = structuredClone(presets);

        expect(mergedStyles(presets).rows.map((row) => row.id)).toEqual(["a", "a_2", "a_2_2", "a_3"]);
        mergedStyles(presets).rows[0].columns.push(RATING);
        expect(presets).toEqual(before);
    });
});

describe("a merge of shipped templates", () => {
    // MergedStylePresetTest joins the same templates and compares what the evaluator draws.
    it("is every template's styles one after another, with no change but a repeated id", () => {
        const names = ["language-flags", "rating-stars", "original-language-audio", "language-flags"];
        const styles = names.map((name) => JSON.parse(readFileSync(`web/assets/templates/style/${name}.json`, "utf8")).config.styles);
        const {rows} = mergedStyles(styles.map((list, index) => stylePreset(String(index), list)));

        const withoutId = (list) => list.map((style) => ({...style, id: ""}));
        expect(withoutId(rows)).toEqual(withoutId(styles.flat()));
        expect(new Set(rows.map((row) => row.id)).size).toBe(rows.length);
    });
});

describe("a merge of columns", () => {
    const name = {key: "file.filename", label: "Name", format: "auto", width: "300", pinned: true, wrap: false, enabled: true};
    const size = {key: "file.file_size", label: "Size", format: "gb", width: "80", pinned: false, wrap: false, enabled: true};

    it("keeps each column once, with the first preset's place and settings", () => {
        const {rows, parts} = mergedColumns([
            columnPreset("1", [name, size]),
            columnPreset("2", [{...size, label: "Bytes", width: "200", format: "auto", highlight: true}, {...name, key: "title.title"}, {...name, width: "90"}]),
        ]);

        expect(rows.map((row) => [row.key, row.label, row.width, row.format, row.highlight])).toEqual([
            ["file.filename", "Name", "300", "auto", undefined],
            ["file.file_size", "Size", "80", "gb", undefined],
            ["title.title", "Name", "300", "auto", undefined],
        ]);
        expect(parts.map(({start, added, repeated}) => [start, added, repeated])).toEqual([[0, 2, 0], [2, 1, 2]]);
    });

    it("takes the pins from the first preset only", () => {
        const {rows} = mergedColumns([columnPreset("1", [name, size]), columnPreset("2", [{...size, pinned: true}, {...name, key: "title.title"}])]);

        expect(rows.map((row) => row.pinned)).toEqual([true, false, false]);
    });

    it("shows a column that any preset shows, in the place the first one has it", () => {
        const {rows} = mergedColumns([columnPreset("1", [{...name, enabled: false}, size]), columnPreset("2", [name, {...size, enabled: false}, {...size, key: "x", enabled: false}])]);

        expect(rows.map((row) => [row.key, row.enabled])).toEqual([["file.filename", true], ["file.file_size", true], ["x", false]]);
    });

    it("sorts by the first preset that has a sort, even on a column an earlier one holds", () => {
        const {rows} = mergedColumns([
            columnPreset("1", [name, size]),
            columnPreset("2", [{...name, key: "title.title"}, {...size, sort: "desc"}]),
            columnPreset("3", [{...name, sort: "asc"}]),
        ]);

        expect(rows.map((row) => row.sort)).toEqual([undefined, "desc", undefined]);
    });

    it("passes over the sort of a column that is turned off", () => {
        const {rows} = mergedColumns([columnPreset("1", [{...name, enabled: false, sort: "asc"}]), columnPreset("2", [{...size, sort: "desc"}])]);

        expect(rows.map((row) => row.sort)).toEqual([undefined, "desc"]);
    });

    it("is what mergedPresets answers for columns", () => {
        const presets = [columnPreset("1", [name])];
        expect(mergedPresets("column", presets)).toEqual(mergedColumns(presets));
        expect(mergedPresets("style", [stylePreset("1", [])]).rows).toEqual([]);
    });
});

describe("which presets the order matters for", () => {
    it("names each pair that marks a column of the same name, the earlier preset first", () => {
        const [a, b, c] = [stylePreset("1", [style("a", [SIZE, RATING])]), stylePreset("2", [style("b", [LANGUAGE])]), stylePreset("3", [style("c", [RATING]), style("d", [SIZE, RATING])])];
        const overlaps = styleOverlaps([a, b, c], hasTracks);

        expect(overlaps).toHaveLength(1);
        expect(overlaps[0].first).toBe(a);
        expect(overlaps[0].second).toBe(c);
        expect(overlaps[0].columns).toEqual(expect.arrayContaining([SIZE, RATING]));
        expect(overlaps[0].columns).toHaveLength(2);
    });

    it("leaves out a style that is off and two styles on different numbered tracks", () => {
        const on = (track) => stylePreset(String(track), [style("s", [LANGUAGE], {track})]);

        expect(styleOverlaps([stylePreset("1", [style("a", [SIZE], {enabled: false})]), stylePreset("2", [style("b", [SIZE])])], hasTracks)).toEqual([]);
        expect(styleOverlaps([on(1), on(2)], hasTracks)).toEqual([]);
        expect(styleOverlaps([on(1), on(1)], hasTracks)).toHaveLength(1);
        expect(styleOverlaps([on(1), on("last")], hasTracks)).toHaveLength(1);
        expect(styleOverlaps([on(1), on(undefined)], hasTracks)).toHaveLength(1);
    });

    it("counts a column without tracks that two styles on different tracks share", () => {
        const on = (track) => stylePreset(String(track), [style("s", [LANGUAGE, SIZE], {track})]);

        expect(styleOverlaps([on(1), on(2)], hasTracks).map(({columns}) => columns)).toEqual([[SIZE]]);
    });
});

describe("the presets a merge moves past each other", () => {
    const [a, b, c, d] = [["1", SIZE], ["2", RATING], ["3", SIZE], ["4", LANGUAGE]].map(([id, column]) => stylePreset(id, [style("s" + id, [column])]));
    const names = (pairs) => pairs.map(({first, second}) => [first.id, second.id]);

    it("names a pair that changes places and shares a column, the new leader first", () => {
        expect(names(reorderedPairs([a, b, c, d], [c, d, a, b], [a, b], hasTracks))).toEqual([["3", "1"]]);
        expect(names(reorderedPairs([c, b, a], [a, b, c], [a, b], hasTracks))).toEqual([["1", "3"]]);
    });

    it("names none when the order stays, the part was not shown, or no column is shared", () => {
        expect(reorderedPairs([a, b, c], [a, b, c], [a, b], hasTracks)).toEqual([]);
        expect(reorderedPairs([c, b], [c, a, b], [a, b], hasTracks)).toEqual([]);
        expect(reorderedPairs([d, a], [a, d], [a, b], hasTracks)).toEqual([]);
    });
});

describe("what the table shows after a merge", () => {
    it.each([
        [["1", "5", "2"], ["1", "2"], ["9", "5"]],
        [["5", "2"], ["1", "2"], ["5", "9"]],
        [["5"], ["1", "2"], ["5"]],
        [["__all__"], ["1", "2"], ["__all__"]],
        [[], ["1", "2"], []],
    ])("shows %j as %j with the parts %j", (shown, parts, expected) => {
        expect(shownAfterMerge(shown, parts, "9")).toEqual(expected);
    });
});

describe("adding templates to the open preset", () => {
    it("puts styles after the ones held, without ids, and drops an empty first row", () => {
        const held = style("mine", [SIZE]);
        const template = {config: {styles: [style("t", [RATING])]}};

        const blank = style("", [], {decoration: {icon: "", textColor: "", iconOnly: false}});
        expect(withTemplatesAdded("style", [blank], [template]).rows).toHaveLength(1);
        for (const begun of [{...blank, decoration: {icon: "fa-star"}}, {...blank, values: ["x"]}, {...blank, when: [{}]}]) {
            expect(withTemplatesAdded("style", [begun], [template]).rows).toHaveLength(2);
        }
        const {rows, added, skipped} = withTemplatesAdded("style", [held], [template, template]);
        expect(rows[0]).toBe(held);
        expect(rows.slice(1).map((row) => [row.id, row.columns])).toEqual([[undefined, [RATING]], [undefined, [RATING]]]);
        expect([added, skipped]).toEqual([2, 0]);
    });

    it("leaves out a column the preset holds and adds no pin and no sort", () => {
        const held = {key: "a", pinned: true, sort: "asc"};
        const template = {config: [{key: "a", width: "10"}, {key: "b", pinned: true, sort: "desc", width: "20"}]};

        const {rows, added, skipped} = withTemplatesAdded("column", [held], [template]);
        expect(rows).toEqual([held, {key: "b", pinned: false, width: "20"}]);
        expect([added, skipped]).toEqual([1, 1]);
    });

    it("answers the rows as they were when the templates add none", () => {
        const held = [{key: "a"}, {key: ""}];

        expect(withTemplatesAdded("column", held, [{config: [{key: "a"}]}])).toEqual({rows: held, added: 0, skipped: 1});
        expect(withTemplatesAdded("style", held, [{config: {}}]).rows).toBe(held);
    });

    it("makes each filter template a group of its own, joined with OR", () => {
        const rule = (field, connector = "and") => ({id: field, source: "file", field, connector});
        const held = [rule("a"), rule("b"), {source: "", field: "", connector: "and"}];

        const {rows} = withTemplatesAdded("filter", held, [{config: {rules: [rule("c"), rule("d")]}}, {config: {rules: [rule("e")]}}]);
        expect(rows.map((row) => [row.field, row.connector])).toEqual([["a", "and"], ["b", "or"], ["c", "and"], ["d", "or"], ["e", "and"]]);
        expect(held[1].connector).toBe("and");

        // A save drops the condition that names no field, so the one before it ends the group.
        const begun = withTemplatesAdded("filter", [rule("a"), {source: "file", field: "", connector: "and"}], [{config: {rules: [rule("c")]}}]);
        expect(begun.rows.map((row) => row.connector)).toEqual(["or", "or", "and"]);
        expect(withTemplatesAdded("filter", [{source: "", field: ""}], [{config: {rules: [rule("c")]}}]).rows).toHaveLength(1);
    });
});
