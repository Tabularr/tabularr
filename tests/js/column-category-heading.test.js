import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {columnCategoryHeadingHtml} from "app/builder-columns";
import {closeColumnPicker, openColumnPicker} from "app/column-picker";
import {appState} from "app/state";

/** Mirrors: web/assets/js/app/builder-columns.js, web/assets/css/app/menu.css and web/assets/css/app/columns-picker.css */

const field = (name, label) => ({field: name, label, operators: ["eq", "is_not_null"]});

const groups = [
    {group: "file", label: "File", fields: [field("file_mtime", "File Modified")]},
    {group: "video", label: "Video", multi_track: true, fields: [field("codec_id", "Codec ID"), field("chroma", "Chroma Subsampling")]},
    {group: "audio", label: "Audio", multi_track: true, fields: [field("codec_id", "Codec ID"), field("language", "Language")]},
    {group: "calc_video", label: "Calc: Video", fields: [field("hdr", "HDR")]},
    {group: "calc_audio", label: "Calc: Audio", fields: [field("commentary", "Commentary")]},
];

const cssDir = path.resolve("web/assets/css/app");

/** The declarations of every rule in a sheet whose selector list holds `selector`. */
function declarations(sheet, selector) {
    /** @type {Record<string, string>} */
    const found = {};
    postcss.parse(readFileSync(path.join(cssDir, sheet), "utf8")).walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                found[decl.prop] = decl.value;
            });
        }
    });
    return found;
}

/** The values of a shorthand, split on the spaces outside parentheses. @param {string} value */
function values(value) {
    const parts = [""];
    let depth = 0;
    for (const char of value.trim()) {
        depth += char === "(" ? 1 : (char === ")" ? -1 : 0);
        if (/\s/.test(char) && depth === 0) {
            parts.push("");
        } else {
            parts[parts.length - 1] += char;
        }
    }
    return parts.filter((part) => part !== "");
}

/** The start inset of a rule: its `padding-inline`, or the left value of its `padding`. */
function inlineStart(found) {
    if (found["padding-inline"]) {
        return values(found["padding-inline"])[0];
    }
    const parts = values(String(found.padding || ""));
    return parts[parts.length === 4 ? 3 : (parts.length > 1 ? 1 : 0)];
}

describe("a category's heading in a list of columns", () => {
    it("is one piece of markup, with its name escaped", () => {
        expect(columnCategoryHeadingHtml("Calc: <Audio>"))
            .toBe('<div class="menu-heading menu-heading--category" role="presentation">Calc: &lt;Audio&gt;</div>');
    });

    it("has room above it, a line under it, and starts where its rows start", () => {
        const heading = declarations("menu.css", ".menu-heading--category");
        expect(heading["margin-top"]).toMatch(/^var\(--space-\d+\)$/);
        expect(heading["border-bottom"]).toBe("1px solid var(--border)");
        expect(inlineStart(heading)).toBe("var(--menu-category-inset, var(--space-6))");
        // A menu's rows start at its own inset, so a heading in a menu lines up with no setting.
        expect(inlineStart(declarations("menu.css", ".menu-item"))).toBe("var(--space-6)");
        // The first heading of a list has the list's edge above it, not a gap.
        expect(declarations("menu.css", ".menu-heading--category:first-child")["margin-top"]).toBe("0");
    });

    it("starts where the builders' picker starts its sources and its columns", () => {
        const inset = declarations("columns-picker.css", ".columns-picker")["--menu-category-inset"];
        expect(inset).toBe("var(--space-4)");
        expect(inlineStart(declarations("columns-picker.css", ".columns-picker-source"))).toBe(inset);
        expect(inlineStart(declarations("columns-picker.css", ".columns-picker-choice"))).toBe(inset);
        expect(inlineStart(declarations("columns-picker.css", ".columns-picker-field > label"))).toBe(inset);
    });
});

describe("the builders' picker", () => {
    const picker = () => document.querySelector(".columns-picker");
    const headings = (list) => [...picker().querySelectorAll(`.columns-picker-${list} .menu-heading`)];
    const search = (text) => {
        const input = picker().querySelector(".search-field-input");
        input.value = text;
        input.dispatchEvent(new Event("input", {bubbles: true}));
    };
    /** @param {boolean} multiple @param {Array<{source: string, field: string}>} columns */
    const open = (multiple, columns = []) => openColumnPicker({
        anchor: /** @type {HTMLElement} */ (document.getElementById("anchor")), groups, columns, multiple,
        loadPopulation: false, onChange: vi.fn(), onClose: vi.fn(),
    });

    beforeEach(() => {
        document.body.innerHTML = '<button id="anchor">Column</button>';
        appState.fieldPopulation = {};
    });

    afterEach(() => {
        closeColumnPicker();
        document.body.innerHTML = "";
    });

    it("heads each family of sources and each source of a search with the category heading", () => {
        open(false, [{source: "audio", field: "language"}]);
        expect(headings("sources").map((node) => node.textContent)).toEqual(["Calculated"]);
        search("codec id");
        expect(headings("fields").map((node) => node.textContent)).toEqual(["Video", "Audio"]);
        search("chroma");
        expect(headings("fields").map((node) => node.textContent)).toEqual(["Video"]);
        search("modified");
        expect(headings("fields").map((node) => node.textContent)).toEqual(["File"]);
        for (const node of [...headings("sources"), ...headings("fields")]) {
            expect(node.outerHTML).toBe(columnCategoryHeadingHtml(node.textContent));
        }
    });

    it("heads each source of the Selected list with the category heading", () => {
        open(true, [{source: "video", field: "chroma"}, {source: "calc_audio", field: "commentary"}]);
        const shown = headings("fields");
        expect(shown.map((node) => node.textContent)).toEqual(["Video", "Calc: Audio"]);
        for (const node of [...headings("sources"), ...shown]) {
            expect(node.outerHTML).toBe(columnCategoryHeadingHtml(node.textContent));
        }
    });
});
