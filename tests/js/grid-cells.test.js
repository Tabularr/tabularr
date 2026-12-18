import {readFileSync} from "node:fs";
import {describe, expect, it} from "vitest";
import {decodeEntities, iconColorCss, iconSelectedToken, iconStateCss, layoutCell, parseCell, pathStep, plainTextRuns, textState, textStateCss} from "../../web/assets/js/app/grid-cells.js";
import {iconSelectedToken as measuredIconToken, STORED_THEME_COLORS} from "../../tools/css-tone-contrast.mjs";
import {COLOR_SWATCHES, COLOR_THEME_TOKENS} from "../../web/assets/js/app/color-picker.js";

/**
 * The client half of the media grid's cell contract. The fixture is every cell kind as the
 * server writes it (MediaGridCellContractTest), and each must compile to the runs it means.
 */
const cells = /** @type {Record<string, string>} */ (JSON.parse(
    readFileSync("tests/Fixtures/MediaGrid/cells.json", "utf8"),
));

/** @param {string} id */
const runs = (id) => parseCell(cells[id]);

/** The texts of a cell, in order. */
const texts = (/** @type {string} */ id) => runs(id).filter((run) => run.k === "text").map((run) => run.s);

/**
 * Fixed metrics: every character is 7 px, an icon 14 px, a box with a border or a fill pads
 * 8 px a side, and a flex box spaces its items 4 px apart.
 *
 * @param {Partial<Record<string, any>>} [overrides]
 */
function env(overrides = {}) {
    return {
        style: (/** @type {string} */ path) => {
            const last = path.split(" > ").pop() || "";
            const boxed = /data-style-border|data-style-fill|title-tag-chip\b|badge/.test(last);
            return {
                font: "14px test",
                color: last.includes("--style-deco-text-color:#112233") ? "#112233" : "black",
                background: last.includes("data-style-fill") ? "yellow" : null,
                borderWidth: last.includes("data-style-border") ? 1 : 0,
                borderColor: "red",
                radius: boxed ? 999 : 0,
                paddingLeft: boxed ? 8 : 0,
                paddingRight: boxed ? 8 : 0,
                marginLeft: 0,
                marginRight: last.includes("style-deco-icon-wrap") ? 4 : 0,
                flex: /style-deco(\.|\{|\[|$)|title-tag-column-chips|folder-expand-btn/.test(last),
                gap: 4,
                emptyWidth: last.includes("title-tag-chip-dot") ? 6 : last.includes("style-deco-icon-mask") ? 14 : 0,
                height: 20,
                hidden: last.includes("folder-icon-closed"),
                absolute: last.includes("folder-chevron"),
                offsetX: last.includes("folder-chevron") ? -15 : 0,
            };
        },
        measure: (/** @type {string} */ font, /** @type {string} */ text) => text.length * 7,
        glyph: (/** @type {string} */ cls) => ({ch: cls.includes("fa-star") ? "★" : "G", font: "900 13px FA", width: 14}),
        imageSize: () => ({w: 16, h: 16}),
        shape: (/** @type {string} */ path, /** @type {any} */ shape) => ({
            w: {bar: 90, stars: 80, meter: 54, behind: 110, tint: 110, under: 110, above: 110}[shape.kind] || 0,
            h: ["under", "under-wide", "above"].includes(shape.kind) ? 3 : 10, gap: 8, radius: 4,
            fill: "fill:" + shape.color, track: "track", border: "frame",
            dy: {under: 9.5, "under-wide": 9.5, above: -12.5}[shape.kind] ?? 0, line: "line:" + shape.color, lineHeight: 2,
        }),
        leadSlot: 0,
        leadGap: 0,
        ...overrides,
    };
}

describe("parseCell", () => {
    it("reads plain and escaped text", () => {
        expect(runs("text.plain")).toEqual([{k: "text", s: "WEBDL-1080p", path: ""}]);
        expect(texts("text.escaped")).toEqual(["Tom & Jerry <Uncut> \"Pilot\""]);
        expect(texts("text.dash")).toEqual(["-"]);
    });

    it("reads a value Tabularr is working out again as a faded element with its tooltip", () => {
        expect(texts("text.waiting")).toEqual(["1:58:04"]);
        expect(runs("text.waiting")[0]).toMatchObject({
            k: "open",
            path: "span.media-row-waiting",
            tip: {tooltip: "Tabularr is working this value out again, and it may change."},
        });
    });

    it("reads a track separator as its own element", () => {
        const multi = runs("text.multi");
        expect(texts("text.multi")).toEqual(["AAC ", "|", " AC3 ", "|", " DTS"]);
        expect(multi.filter((run) => run.k === "open").map((run) => run.path)).toEqual([
            "span.mv-sep", "span.mv-sep",
        ]);
    });

    it("reads a file icon with its color and the filename", () => {
        const filename = runs("filename.icon");
        expect(filename[0]).toMatchObject({k: "icon", cls: "fa-solid fa-file-video", path: "i.fa-solid.fa-file-video{color:#00ae9e}"});
        expect(texts("filename.icon")).toEqual([" ", "Winter Camp (2024).mkv"]);
    });

    it("keeps a search mark as an element", () => {
        expect(runs("filename.search").some((run) => run.k === "open" && run.path?.endsWith("mark.filename-match"))).toBe(true);
        expect(texts("filename.search")).toEqual([" ", "Winter", " Camp (2024).mkv"]);
    });

    it("names a decoration's colors and flags in its path", () => {
        const border = runs("deco.border").find((run) => run.k === "open");
        expect(border?.path).toBe(
            "span.style-deco[data-style-border=\"true\"]{--style-deco-border-color:var(--style-red);--style-deco-text-color:var(--style-red-text)}",
        );
        const fill = runs("deco.fill_dark").find((run) => run.k === "open");
        expect(fill?.path).toContain("[data-style-border=\"true\"][data-style-fill=\"true\"]");
        expect(runs("deco.icon_only").find((run) => run.k === "open")?.path).toContain("[data-style-icon-only=\"true\"]");
    });

    it("reads every icon kind a decoration carries", () => {
        expect(runs("deco.icon_fa").find((run) => run.k === "icon")?.cls).toBe("fa-solid fa-star");
        expect(runs("deco.icon_fa_hex").find((run) => run.k === "icon")?.path).toContain("{color:#00ff00}");
        expect(texts("deco.icon_utf")).toEqual(["★", "HEVC"]);
        expect(runs("deco.icon_selfhst").find((run) => run.k === "img")).toMatchObject({src: "/ui/icons/selfhst/plex", w: 14, h: 14});
        expect(runs("deco.icon_flag").find((run) => run.k === "img")?.src).toBe("/assets/flags/1f1e8-1f1f3.svg");
        expect(runs("deco.icon_iconify").find((run) => run.k === "mask")?.src).toBe("/ui/icons/iconify/mdi/movie");
    });

    it("reads a shape's level and color off its element and leaves them out of its path", () => {
        const shape = (/** @type {string} */ id) => runs(id).find((run) => run.shape);
        expect(shape("shape.bar")).toMatchObject({
            path: "span.style-shape[data-style-shape=\"bar\"]",
            shape: {kind: "bar", level: 84, color: "var(--style-teal)", hidden: false},
        });
        expect(shape("shape.behind")?.path).toBe("span.style-shape[data-style-shape=\"behind\"]{--style-deco-text-color:#112233}");
        expect(shape("shape.stars")).toMatchObject({shape: {kind: "stars", level: 84, hidden: true}, tip: {tooltip: "8.4"}});
        expect(shape("shape.meter")?.shape).toEqual({
            kind: "meter", level: 80, color: "color-mix(in oklch, var(--style-green) 68%, var(--style-amber))", hidden: false,
        });
        // The number is every shape's text, shown or not.
        for (const id of ["bar", "behind", "tint", "under", "under_wide", "above", "stars", "meter", "text", "pill", "icon"]) {
            expect(texts("shape." + id), id).toEqual(["8.4"]);
        }
        expect(shape("shape.icon_only")).toBeUndefined();
        expect(runs("shape.empty")).toEqual([{k: "text", s: "-", path: ""}]);
    });

    it("reads a tag chip as a link and its overflow as text", () => {
        const chips = runs("tags.chips");
        const links = chips.filter((run) => run.k === "open" && run.act?.href);
        expect(links).toHaveLength(4);
        expect(links[0].act?.href).toMatch(/^\/media\?temp_filters=.*anime.*&filter_preset_id=__none__/);
        expect(texts("tags.chips")).toEqual(["Anime", "Kids", "4K", "HDR", "+1"]);
    });

    it("reads a task result's state and its value", () => {
        expect(runs("result.match")[0].path).toContain("[data-result-state=\"match\"]");
        expect(texts("result.match")).toEqual(["Found"]);
        expect(texts("result.value")).toEqual(["AAC ", "|", " Opus"]);
        expect(texts("result.empty")).toEqual(["–"]);
    });

    it("reads a folder cell's clickable crumbs and its badges", () => {
        const folder = runs("folder.label");
        const crumbs = folder.filter((run) => run.k === "open" && run.act?.path);
        expect(crumbs.map((run) => run.act?.path)).toEqual(["/library", "/library/Show (2024)", "/library/Show (2024)/Season 01"]);
        expect(texts("folder.label")).toContain("5 of 1,234 match");
        expect(runs("folder.missing").filter((run) => run.k === "icon").map((run) => run.cls)).toEqual([
            "fa-solid fa-chevron-right folder-chevron", "fa-solid fa-fw fa-folder folder-icon-closed",
            "fa-solid fa-folder-open folder-icon-open", "fa-solid fa-file-circle-question",
        ]);
        expect(texts("folder.missing")).toEqual(["Unknown", "Missing", "2 files"]);
    });

    it("closes elements the markup leaves open and skips unknown void tags", () => {
        expect(parseCell("<b>bold <br>text")).toEqual([
            {k: "open", path: "b", act: null}, {k: "text", s: "bold ", path: "b"}, {k: "text", s: "text", path: "b"}, {k: "close"},
        ]);
    });
});

describe("layoutCell", () => {
    it("places text one run after another", () => {
        const {ops, width} = layoutCell(runs("text.plain"), env());
        expect(ops).toEqual([{t: "text", x: 0, w: 77, s: "WEBDL-1080p", font: "14px test", color: "black"}]);
        expect(width).toBe(77);
    });

    it("draws a bordered decoration as a box around its text", () => {
        const {ops, width} = layoutCell(runs("deco.border"), env());
        expect(ops[0]).toMatchObject({t: "rect", x: 0, w: 1 + 8 + 28 + 8 + 1, h: 20, stroke: "red", lineWidth: 1, fill: null});
        expect(ops[1]).toMatchObject({t: "text", x: 9, s: "HEVC"});
        expect(width).toBe(46);
    });

    it("fills a decoration with a fill color", () => {
        const {ops} = layoutCell(runs("deco.fill"), env());
        expect(ops[0]).toMatchObject({t: "rect", fill: "yellow", stroke: null});
    });

    it("puts a decoration's icon before its text with the flex gap", () => {
        const {ops} = layoutCell(runs("deco.icon_fa"), env());
        expect(ops.map((op) => op.t)).toEqual(["glyph", "text"]);
        expect(ops[0]).toMatchObject({x: 0, s: "★", w: 14});
        // The icon, its wrap's 4 px margin, then the deco's 4 px gap.
        expect(ops[1]).toMatchObject({x: 22, s: "HEVC"});
    });

    it("draws an image and a tinted mask at their sizes", () => {
        expect(layoutCell(runs("deco.icon_flag"), env()).ops[0]).toMatchObject({t: "img", w: 16, h: 16, src: "/assets/flags/1f1e8-1f1f3.svg"});
        expect(layoutCell(runs("deco.icon_iconify"), env()).ops[0]).toMatchObject({t: "mask", w: 14, h: 20, src: "/ui/icons/iconify/mdi/movie"});
    });

    it("gives the filename column's icon its slot and drops the space after it", () => {
        const {ops} = layoutCell(runs("filename.icon"), env({leadSlot: 22, leadGap: 2}));
        expect(ops[0]).toMatchObject({t: "glyph", x: 0});
        expect(ops[1]).toMatchObject({t: "text", x: 24, s: "Winter Camp (2024).mkv"});
    });

    it("records where each tag chip and crumb is, for a click", () => {
        const chips = layoutCell(runs("tags.chips"), env()).ops.filter((op) => op.t === "link");
        expect(chips).toHaveLength(4);
        expect(chips[0].x).toBe(0);
        expect(chips[1].x).toBeGreaterThan(chips[0].x + (chips[0].w || 0) - 1);
        const links = layoutCell(runs("folder.label"), env()).ops.filter((op) => op.t === "link");
        const crumbs = links.filter((op) => op.act?.path);
        expect(crumbs.map((op) => op.act?.path)).toEqual(["/library", "/library/Show (2024)", "/library/Show (2024)/Season 01"]);
    });

    it("gives a crumb's link the element's box, which its hover is painted in", () => {
        const crumbs = layoutCell(runs("folder.label"), env()).ops.filter((op) => op.t === "link" && op.act?.path);
        for (const crumb of crumbs) {
            expect(crumb).toMatchObject({h: 20, radius: 0});
            expect(crumb.w).toBeGreaterThan(0);
        }
    });

    it("lets the folder's chevron and icons toggle it, the chevron from outside the button", () => {
        const links = layoutCell(runs("folder.label"), env()).ops.filter((op) => op.t === "link" && op.act?.toggle);
        expect(links).toHaveLength(2);
        // The chevron sits at its offset left of the cell, and the button starts the cell.
        expect(links[0]).toMatchObject({x: -15, act: {toggle: true}});
        expect(links[1]).toMatchObject({x: 0, act: {toggle: true}});
        expect(links[1].w).toBeGreaterThan(0);
    });

    it("marks the text inside a box, which a struck folder name leaves plain", () => {
        const base = env();
        const filled = env({style: (/** @type {string} */ path) => ({...base.style(path), background: /badge/.test(path.split(" > ").pop() || "") ? "gray" : null})});
        const text = layoutCell(runs("folder.label"), filled).ops.filter((op) => op.t === "text");
        expect(text.filter((op) => op.boxed).map((op) => op.s).join("")).toContain("match");
        expect(text.filter((op) => !op.boxed).map((op) => op.s).join("")).not.toContain("match");
        expect(text.some((op) => !op.boxed)).toBe(true);
    });

    it("lays a tip over each element with hover text, a data-tooltip over a title", () => {
        const badge = layoutCell(runs("folder.label"), env()).ops.filter((op) => op.t === "tip");
        expect(badge).toHaveLength(1);
        expect(badge[0].tip).toEqual({tooltip: "5 of the 1,234 files in this folder match the filter."});
        expect(badge[0].w).toBeGreaterThan(0);
        const deco = layoutCell(runs("deco.icon_only"), env()).ops.filter((op) => op.t === "tip");
        expect(deco).toEqual([expect.objectContaining({x: 0, tip: {tooltip: "HEVC"}})]);
        expect(parseCell("<span title=\"a\" data-tooltip=\"b\">x</span>")[0]).toMatchObject({k: "open", tip: {tooltip: "b"}});
    });

    it("lays a tip over a titled image, and none over an element with no hover text", () => {
        const tips = layoutCell(runs("deco.icon_flag"), env()).ops.filter((op) => op.t === "tip");
        expect(tips).toEqual([{t: "tip", x: 0, w: 16, h: 16, tip: {tooltip: "Chinese"}}]);
        expect(runs("text.multi").some((run) => "tip" in run)).toBe(false);
        expect(layoutCell(parseCell("<span title=\" \">x</span>"), env()).ops.some((op) => op.t === "tip")).toBe(false);
    });

    it("lays no tip over a hidden element", () => {
        const ops = layoutCell(parseCell("<span class=\"folder-icon-closed\" title=\"Closed\">x</span>y"), env()).ops;
        expect(ops.some((op) => op.t === "tip")).toBe(false);
    });

    it("places an absolute chevron at its offset and hides the closed folder icon", () => {
        const {ops} = layoutCell(runs("folder.missing"), env());
        const glyphs = ops.filter((op) => op.t === "glyph");
        expect(glyphs[0]).toMatchObject({x: -15});
        // The chevron takes no room, the closed icon is hidden, and the open icon starts the line.
        expect(glyphs[1]).toMatchObject({x: 0});
        expect(glyphs).toHaveLength(3);
    });
});

describe("helpers", () => {
    it("decodes named and numeric entities", () => {
        expect(decodeEntities("a &amp; b &#39;c&#x27; &nbsp;&unknown;")).toBe("a & b 'c'  &unknown;");
    });

    it("decodes a number that is no character as the replacement character, and never throws", () => {
        expect(decodeEntities("a&#x110000;b&#xD800;c&#99999999999;")).toBe("a�b�c�");
        expect(() => parseCell("<span>&#x110000;</span>")).not.toThrow();
    });

    it("reads a cell as its plain text for the fallback", () => {
        expect(plainTextRuns("<span class=\"x\">Hello <b>big</b>&amp; world</span>")).toEqual([{k: "text", s: "Hello big& world", path: ""}]);
        expect(plainTextRuns("<i class=\"fa-solid fa-film\"></i>")).toEqual([]);
    });

    it("writes a path step with the attributes the CSS reads", () => {
        expect(pathStep("span", {class: "a b", "data-style-fill": "true", title: "x", style: "color:red"}))
            .toBe("span.a.b[data-style-fill=\"true\"]{color:red}");
    });
});

describe("spinning icons", () => {
    it("marks a spinning glyph with its turn and the badge fill it sits on, and gives it no fixed turn", () => {
        const base = env();
        const spinning = env({
            style: (/** @type {string} */ path) => {
                const style = base.style(path);
                const last = path.split(" > ").pop() || "";
                if (last.includes("badge")) {
                    return {...style, background: "steelblue"};
                }
                return last.includes("fa-spin") ? {...style, spinMs: 2000, rotate: 0} : style;
            },
        });
        const html = "<span class=\"badge badge--sm badge--info\"><i class=\"fa-solid fa-spinner fa-spin\" aria-hidden=\"true\"></i> Task 3 of 9</span>";
        const glyphs = layoutCell(parseCell(html), spinning).ops.filter((op) => op.t === "glyph");
        expect(glyphs).toHaveLength(1);
        expect(glyphs[0]).toMatchObject({spinMs: 2000, under: "steelblue"});
        expect(glyphs[0].rotate).toBeUndefined();

        const still = layoutCell(parseCell(html), base).ops.filter((op) => op.t === "glyph");
        expect(still[0].spinMs).toBeUndefined();
    });
});

describe("layoutCell with a shape", () => {
    const layout = (/** @type {string} */ id) => layoutCell(runs(id), env());

    it("places a bar, then its number", () => {
        const {ops, width} = layout("shape.bar");
        expect(ops).toEqual([
            {t: "shape", kind: "bar", x: 0, w: 90, h: 10, radius: 4, level: 84, fill: "fill:var(--style-teal)", track: "track", border: "frame"},
            expect.objectContaining({t: "text", s: "8.4", x: 98, color: "black"}),
        ]);
        expect(width).toBe(98 + 21);
    });

    it("draws stars with no number, and keeps the number as the hover text", () => {
        const {ops, width} = layout("shape.stars");
        expect(ops.filter((op) => op.t === "text")).toEqual([]);
        expect(ops.find((op) => op.t === "tip")).toMatchObject({tip: {tooltip: "8.4"}, x: 0});
        expect(width).toBe(88);
    });

    it("puts a fill under a number and keeps the box its width", () => {
        const {ops, width} = layout("shape.behind");
        expect(ops[0]).toMatchObject({t: "shape", kind: "behind", x: 0, w: 110, h: 20, level: 84});
        expect(ops[1]).toMatchObject({t: "text", s: "8.4", color: "#112233"});
        expect(width).toBe(110);
    });

    it("puts a tint under a number, with its line, and keeps the box its width", () => {
        const {ops, width} = layout("shape.tint");
        expect(ops[0]).toEqual({
            t: "shape", kind: "tint", x: 0, w: 110, h: 20, radius: 4, level: 84, fill: "fill:var(--style-teal)", track: "track", border: "frame",
            line: "line:var(--style-teal)", lineHeight: 2,
        });
        expect(ops[1]).toMatchObject({t: "text", s: "8.4", x: 0});
        expect(width).toBe(110);
    });

    it("draws a thin bar on the number's own box, under it or above it, and takes only the number's room", () => {
        for (const [id, kind, dy] of [["shape.under", "under", 9.5], ["shape.above", "above", -12.5]]) {
            const {ops, width} = layout(id);
            expect(ops, id).toEqual([
                expect.objectContaining({t: "text", s: "8.4", x: 0}),
                {t: "shape", kind, x: 0, w: 110, h: 3, radius: 4, level: 84, fill: "fill:var(--style-teal)", track: "track", border: "frame", dy, fit: 21},
            ]);
            expect(width, id).toBe(21);
        }
    });

    it("leaves the wide bar's width to the cell, and takes only the number's room", () => {
        const {ops, width} = layout("shape.under_wide");
        expect(ops[1]).toEqual({t: "shape", kind: "under-wide", x: 0, w: 0, h: 3, radius: 4, level: 84, fill: "fill:var(--style-teal)", track: "track", border: "frame", dy: 9.5});
        expect(width).toBe(21);
    });

    it("colors a number on a scale, and fills a pill around one whatever its level", () => {
        expect(layout("shape.text").ops).toEqual([
            expect.objectContaining({t: "text", s: "8.4", color: "fill:color-mix(in oklch, #00ff00 84%, var(--style-red-text))"}),
        ]);
        expect(layout("shape.pill").ops[0]).toMatchObject({t: "shape", kind: "pill", x: 0, w: 21, level: 100});
    });

    it("names where a style's text color came from, and nothing for any other text or a pill's number", () => {
        const inks = (/** @type {string} */ id) => layout(id).ops.filter((op) => op.t === "text").map((op) => op.ink);

        expect(inks("shape.text")).toEqual([{color: "color-mix(in oklch, #00ff00 84%, var(--style-red-text))"}]);
        expect(inks("deco.border")).toEqual([{path: runs("deco.border").find((run) => run.k === "text")?.path}]);
        expect(inks("shape.bar")).toEqual([undefined]);
        expect(inks("text.plain")).toEqual([undefined]);
        const pill = parseCell("<span class=\"style-shape\" data-style-shape=\"pill\" style=\"--style-shape-level:84%;--style-shape-color:#00ff00;--style-deco-text-color:var(--style-red-text)\">8.4</span>");
        expect(layoutCell(pill, env()).ops.filter((op) => op.t === "text").map((op) => op.ink)).toEqual([undefined]);
    });

    it("draws an icon before a shape inside one frame", () => {
        const kinds = layout("shape.icon").ops.map((op) => op.t);
        expect(kinds).toEqual(["rect", "glyph", "shape", "text"]);
    });
});

describe("a style's text in a state of its row", () => {
    it("goes a step on under the pointer, two when selected, and one in a result column", () => {
        expect([textState(false, false), textState(false, true), textState(true, false), textState(true, true)]).toEqual([0, 1, 2, 3]);
        const results = {results: true};
        expect([textState(false, false, results), textState(false, true, results), textState(true, false, results), textState(true, true, results)]).toEqual([1, 2, 3, 7]);
    });

    it("has shades of its own in a highlighted column, whose steps are the same", () => {
        const highlight = {highlight: true};
        expect([textState(false, false, highlight), textState(false, true, highlight), textState(true, false, highlight), textState(true, true, highlight)]).toEqual([4, 5, 6, 7]);
        const both = {highlight: true, results: true};
        expect([textState(false, false, both), textState(false, true, both), textState(true, false, both), textState(true, true, both)]).toEqual([5, 6, 7, 7]);
        expect(textStateCss("var(--style-red-text)", 5)).toBe("var(--style-red-text-highlight-hover)");
    });

    it("names the state's token in a color and in a path, and leaves every other token", () => {
        expect(textStateCss("color-mix(in oklch, var(--style-red-text) 5%, var(--style-teal-text))", 2)).toBe("color-mix(in oklch, var(--style-red-text-selected) 5%, var(--style-teal-text-selected))");
        expect(textStateCss("span.a{--style-deco-icon-color:var(--style-red);--style-deco-text-color:var(--style-red-text)}", 1)).toBe("span.a{--style-deco-icon-color:var(--style-red);--style-deco-text-color:var(--style-red-text-hover)}");
        expect(textStateCss("var(--style-red-text)", 0)).toBe("var(--style-red-text)");
        expect(textStateCss("var(--warning-text)", 3)).toBe("var(--warning-text)");
        expect(textStateCss("#112233", 3)).toBe("#112233");
    });
});

describe("a style's icon on a selected row", () => {
    const deco = (style, icon, attrs = "") => parseCell(`<span class="style-deco" style="${style}"${attrs}><span class="style-deco-icon-wrap">${icon}</span><span class="style-deco-text">HEVC</span></span>`);
    const star = "<i class=\"fa-solid fa-star\" aria-hidden=\"true\"></i>";
    const amber = "--style-deco-icon-color:var(--style-amber)";

    it("names the selected shade of a palette color and of a theme color, and the color itself after it", () => {
        expect(iconSelectedToken("style-amber")).toBe("--style-amber-icon-selected");
        expect(iconSelectedToken("warning")).toBe("--warning-icon-selected");
        expect(iconSelectedToken("warning-icon")).toBe("--warning-icon-selected");
        expect(iconSelectedToken("text-muted")).toBe("--text-muted-icon-selected");
        expect(iconStateCss(`span.a{${amber};--style-deco-text-color:var(--style-amber-text)}`, 2))
            .toBe("span.a{--style-deco-icon-color:var(--style-amber-icon-selected, var(--style-amber));--style-deco-text-color:var(--style-amber-text)}");
        expect(iconStateCss("span{--style-deco-icon-color:var(--warning-icon)}", 3)).toBe("span{--style-deco-icon-color:var(--warning-icon-selected, var(--warning-icon))}");
    });

    it("draws the shade in every selected state, and the color itself in every other", () => {
        const path = `span{${amber}}`;
        expect([0, 1, 2, 3, 4, 5, 6, 7].map((state) => iconStateCss(path, state) !== path)).toEqual([false, false, true, true, false, false, true, true]);
        expect(iconStateCss("span{--style-deco-icon-color:#ffcc00}", 2)).toBe("span{--style-deco-icon-color:#ffcc00}");
        expect(iconStateCss("span{--style-deco-icon-color:gold}", 2)).toBe("span{--style-deco-icon-color:gold}");
    });

    it("measures the shade the canvas draws, for every color a style can name", () => {
        expect(STORED_THEME_COLORS).toEqual(COLOR_THEME_TOKENS);
        for (const stored of [...COLOR_SWATCHES, ...COLOR_THEME_TOKENS]) {
            expect(iconSelectedToken(stored), stored).toBe(measuredIconToken(stored));
        }
    });

    it("names where the color of an icon glyph, a dot, and a mask came from", () => {
        const glyph = layoutCell(deco(amber, star), env()).ops.find((op) => op.t === "glyph");
        expect(glyph?.ink?.path).toContain(amber);
        const dot = layoutCell(deco(amber, "<span class=\"utf-icon\">●</span>"), env()).ops.find((op) => op.t === "text" && op.s === "●");
        expect(dot?.ink?.path).toContain(amber);
        const mask = layoutCell(deco(amber, "<span class=\"style-deco-icon-mask\" style=\"mask-image:url(/ui/icons/iconify/mdi/movie)\" aria-hidden=\"true\"></span>"), env()).ops.find((op) => op.t === "mask");
        expect(mask?.ink?.path).toContain(amber);
    });

    it("gives stars and a meter, which are marks too, the shade of each color they mix", () => {
        expect(iconColorCss("color-mix(in oklch, var(--style-green) 68%, var(--style-amber))", 2))
            .toBe("color-mix(in oklch, var(--style-green-icon-selected, var(--style-green)) 68%, var(--style-amber-icon-selected, var(--style-amber)))");
        expect(iconColorCss("var(--accent2-icon)", 3)).toBe("var(--accent2-icon-selected, var(--accent2-icon))");
        expect(iconColorCss("var(--accent2-icon)", 1)).toBe("var(--accent2-icon)");
        expect(iconColorCss("#ffcc00", 2)).toBe("#ffcc00");
        const ink = (/** @type {string} */ id) => layoutCell(runs(id), env()).ops.filter((op) => op.t === "shape").map((op) => op.ink);
        expect(ink("shape.stars")).toEqual([{color: "var(--accent2-icon)"}]);
        expect(ink("shape.meter")).toEqual([{color: "color-mix(in oklch, var(--style-green) 68%, var(--style-amber))"}]);
        expect(ink("shape.bar")).toEqual([undefined]);
        expect(ink("shape.behind")).toEqual([undefined]);
    });

    it("names nothing for an icon on a fill, which it is read against, or in a color that has no shade", () => {
        const filled = layoutCell(deco(`${amber};--style-deco-fill-color:var(--style-red-solid)`, star, " data-style-fill=\"true\""), env()).ops.find((op) => op.t === "glyph");
        expect(filled?.ink).toBeUndefined();
        const hex = layoutCell(deco("--style-deco-icon-color:#ffcc00", star), env()).ops.find((op) => op.t === "glyph");
        expect(hex?.ink).toBeUndefined();
        expect(layoutCell(runs("deco.icon_fa"), env()).ops.find((op) => op.t === "glyph")?.ink).toBeUndefined();
    });
});
