import {readFileSync} from "node:fs";
import {describe, expect, it} from "vitest";
import {BAR_FORMS, SHAPE_COLORS, displayEntry, displaySampleHtml, followColumns, normalizeDisplay, numberOf, paintShade, rangeProblem, scaleColor} from "app/style-display";
import {parseCell} from "app/grid-cells";

/** Mirrors: web/assets/js/app/style-display.js */

const catalog = [
    {group: "file", label: "File", fields: [{field: "file_size", label: "File Size", number: {unit: "bytes", range: null}}, {field: "filename", label: "Filename"}]},
    {group: "title", label: "Title", fields: [
        {field: "rating_imdb", label: "IMDb", number: {unit: "decimal", range: ["0", "10"]}},
        {field: "rating_tmdb", label: "TMDB", number: {unit: "decimal", range: ["0", "10"]}},
        {field: "rating_rt", label: "RT", number: {unit: "integer", range: ["0", "100"]}},
    ]},
];
const columns = (...keys) => keys.map((key) => ({source: key.split(".")[0], field: key.split(".")[1]}));

describe("a style's display", () => {
    it("is nothing for the plain value and for a style of an earlier version", () => {
        for (const raw of [undefined, null, "bar", {}, {as: "pie"}, {as: "value", from: "0"}, {as: "value", scale: ["style-red"]}]) {
            expect(normalizeDisplay(raw)).toBeNull();
        }
        expect(displayEntry({icon: "fa-star"})).toEqual({});
    });

    it("keeps each shape's own keys, as the server stores them", () => {
        expect(normalizeDisplay({as: "bar", from: " 0 ", to: "62 GB"})).toEqual({as: "bar", form: "beside", number: true, from: "0", to: "62 GB", color: "style-teal"});
        expect(normalizeDisplay({as: "stars", form: "behind", from: 0, to: 10})).toEqual({as: "stars", number: false, from: "0", to: "10", color: "accent2-icon"});
        expect(normalizeDisplay({as: "meter", number: true, color: "x", scale: ["style-red", "red;}", "no-color", "#fff", "navy", "gray"]})).toEqual({as: "meter", number: true, from: "", to: "", scale: ["style-red", "#fff", "navy"]});
        expect(normalizeDisplay({as: "value", number: false, scale: ["red", "blue"], on: "pill"})).toEqual({as: "value", from: "", to: "", scale: ["red", "blue"], on: "pill"});
        expect(normalizeDisplay({as: "bar", color: "x);--y:url(/z"})?.color).toBe("style-teal");
        expect(normalizeDisplay({as: "value", scale: ["a", "b"]})).toBeNull();
    });

    it("keeps each form of a bar the server knows, and reads any other as Before Number", () => {
        const php = readFileSync("src/MediaTable/Presets/BarForm.php", "utf8");
        expect(BAR_FORMS.map((form) => form.value)).toEqual(["beside", "behind", "tint", "under", "under-wide", "above"]);
        for (const form of BAR_FORMS) {
            expect(php, form.value).toContain("'" + form.value + "'");
            expect(normalizeDisplay({as: "bar", form: form.value})?.form).toBe(form.value);
            expect(form.description, form.value).toMatch(/^[A-Z].*\.$/);
        }
        expect(normalizeDisplay({as: "bar", form: "sideways"})?.form).toBe("beside");
    });

    it("starts a shape in the server's default color", () => {
        const php = readFileSync("src/MediaTable/Presets/StyleShape.php", "utf8");
        for (const [shape, color] of Object.entries(SHAPE_COLORS)) {
            expect(php, shape).toContain("'" + color + "'");
        }
    });

    it("knows the unit and the range its columns share", () => {
        expect(numberOf(catalog, columns("title.rating_imdb", "title.rating_tmdb"))).toEqual({unit: "decimal", range: ["0", "10"]});
        expect(numberOf(catalog, columns("title.rating_imdb", "title.rating_rt"))).toEqual({unit: "", range: null});
        expect(numberOf(catalog, columns("file.file_size"))).toEqual({unit: "bytes", range: null});
        expect(numberOf(catalog, columns("file.file_size", "file.filename"))).toBeNull();
        expect(numberOf(catalog, [])).toBeNull();
    });

    it("follows its columns", () => {
        const style = (display, ...keys) => ({columns: columns(...keys), decoration: {display}});
        const filled = style({as: "stars", from: "0", to: "10"}, "title.rating_rt");
        followColumns(filled, catalog, columns("title.rating_imdb"));
        expect(filled.decoration.display).toMatchObject({from: "0", to: "100"});

        const typed = style({as: "stars", from: "4", to: "9"}, "title.rating_tmdb");
        followColumns(typed, catalog, columns("title.rating_imdb"));
        expect(typed.decoration.display).toMatchObject({from: "4", to: "9"});

        const otherUnit = style({as: "bar", from: "1GB", to: "40GB"}, "title.rating_imdb");
        followColumns(otherUnit, catalog, columns("file.file_size"));
        expect(otherUnit.decoration.display).toMatchObject({from: "0", to: "10"});

        const unknown = style({as: "bar", from: "0", to: "10"}, "file.file_size");
        followColumns(unknown, catalog, columns("title.rating_imdb"));
        expect(unknown.decoration.display).toMatchObject({from: "", to: ""});

        const text = style({as: "bar", from: "0", to: "10"}, "file.filename");
        followColumns(text, catalog, columns("title.rating_imdb"));
        expect(text.decoration).toEqual({});
    });

    it("says which ends a column cannot read", () => {
        const problem = (from, to, unit, range = null) => rangeProblem({as: "bar", from, to}, {unit, range});
        expect(problem("", "", "bytes")).toEqual({from: true, to: true, message: "Enter From and To, or press Suggest."});
        expect(problem("", "", "").message).toBe("Enter From and To.");
        expect(problem("", "", "decimal", ["0", "10"])).toEqual({from: false, to: false, message: ""});
        expect(problem("10", "", "decimal", ["0", "10"]).message).toBe("From and To are the same.");
        expect(problem("0", "big", "bytes")).toMatchObject({from: false, to: true});
        expect(problem("0", "1GB", "decimal")).toMatchObject({to: true});
        for (const [unit, ends] of Object.entries({
            bytes: ["0", "20GB", "20 GB", "1,000", "3.2mb", "2TiB", "-3000000"], bitrate: ["10Mbps", "640Kbps", "1m", "96000"],
            seconds: ["1h30m", "90m", "2m21s", "-3", "0.021"], decimal: ["8.4", "-50", "100%", "100 %"], integer: ["90000"], fps: ["23.9"],
        })) {
            ends.forEach((end) => expect(problem(end, "77", unit), unit + " " + end).toMatchObject({from: false, message: ""}));
        }
    });

    it("mixes a scale as the server does", () => {
        const scale = ["style-red", "style-amber", "style-green"];
        expect([0, 25, 50, 84, 100].map((percent) => scaleColor({scale}, percent))).toEqual([
            "var(--style-red)",
            "color-mix(in oklch, var(--style-amber) 50%, var(--style-red))",
            "var(--style-amber)",
            "color-mix(in oklch, var(--style-green) 68%, var(--style-amber))",
            "var(--style-green)",
        ]);
        expect(scaleColor({as: "value", scale}, 25)).toBe("color-mix(in oklch, var(--style-amber-text) 50%, var(--style-red-text))");
        expect(scaleColor({scale: ["#ffffff", "style-red"]}, 50)).toBe("color-mix(in oklab, var(--style-red) 50%, #ffffff)");
        expect([{as: "value", scale}, {as: "value", scale, on: "pill"}, {as: "meter", scale}, null].map(paintShade)).toEqual(["text", "soft", "", ""]);
        expect(scaleColor({scale, on: "pill"}, 25)).toBe("color-mix(in oklch, var(--style-amber-fill) 50%, var(--style-red-fill))");
    });

    it("draws a sample in the server's markup", () => {
        const shapes = [
            [{as: "bar"}, "bar", false], [{as: "bar", form: "behind"}, "behind", false], [{as: "bar", form: "tint"}, "tint", false],
            [{as: "bar", form: "under"}, "under", false], [{as: "bar", form: "under-wide"}, "under-wide", false], [{as: "bar", form: "above"}, "above", false],
            [{as: "stars"}, "stars", true],
            [{as: "meter", number: true}, "meter", false], [{as: "value", scale: ["red", "blue"]}, "text", false], [{as: "value", scale: ["red", "blue"], on: "pill"}, "pill", false],
        ];
        for (const [display, kind, hidden] of shapes) {
            const run = parseCell(displaySampleHtml(normalizeDisplay(display), "Value"))[0];
            expect(run.shape).toMatchObject({kind, hidden});
            expect(run.shape.color).not.toBe("");
        }
    });
});
