import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The Result of the Tracks Preset Builder shows a track's whole language tag, such as pt-BR,
 * es-419, or zh-Hant, so its language column holds the widest of them on one line. Each track is
 * a grid of its own, so the column has a fixed width that every row shares. zh-Hant measured
 * 46 px in the column's font in the browser on 2026-12-11, and es-419 41 px.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");

/**
 * The declarations of a rule at the root of track-preset-builder.css.
 *
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declared(selector) {
    /** @type {Record<string, string>} */
    const values = {};
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/track-preset-builder.css"), "utf8")).walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
        }
    });
    return values;
}

describe("the Result's language column", () => {
    it("is wide enough for zh-Hant", () => {
        const language = declared(".tpb-result-track")["grid-template-columns"].split(" ")[1];

        expect(language).toMatch(/^[\d.]+rem$/);
        expect(Number.parseFloat(language) * 16).toBeGreaterThanOrEqual(46);
    });

    it("keeps a tag on one line", () => {
        expect(declared(".tpb-result-language")["white-space"]).toBe("nowrap");
    });
});

/**
 * BUILDER-RESULT-WHOLE-NAME: a track's title, such as English (United States), is the whole title
 * Apply writes, so it wraps to a second line where it does not fit rather than being cut, and the
 * position, the language, and the flags stay on the first line beside its start.
 */
describe("the Result's track title", () => {
    it("wraps to a second line rather than being cut", () => {
        const name = declared(".tpb-result-name");

        expect(name["white-space"] ?? "normal").toBe("normal");
        expect(name["text-overflow"]).toBeUndefined();
        expect(name["overflow-wrap"]).toBe("anywhere");
    });

    it("leaves the language and the flags on its first line", () => {
        const track = declared(".tpb-result-track");

        expect(track["align-items"]).toBe("first baseline");
        expect(track["align-content"]).toBe("center");
    });
});
