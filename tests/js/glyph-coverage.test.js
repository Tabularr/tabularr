import fs from "node:fs";
import path from "node:path";
import {describe, expect, it} from "vitest";

// A character no installed font draws shows as an empty box. Safari on macOS has no font for
// any of Supplemental Arrows-C and for about half of two other symbol blocks, while Windows'
// Segoe UI Symbol draws them, so a glyph chosen on Windows can look right there and broken on a
// Mac. These ranges are the code points with no glyph in any of the 516 fonts of a stock macOS
// 27.2.1, read with CoreText for the four blocks below on 2026-11-11.
const MACOS_MISSING = [
    // Miscellaneous Symbols and Arrows.
    [0x2B4D, 0x2B4F], [0x2B56, 0x2B5F], [0x2B66, 0x2B73], [0x2B76, 0x2B81], [0x2B84, 0x2B8F],
    [0x2B92, 0x2B94], [0x2B97, 0x2BFF],
    // Miscellaneous Symbols and Pictographs, U+1F500 to U+1F5FF.
    [0x1F53E, 0x1F548], [0x1F54F, 0x1F54F], [0x1F568, 0x1F56E], [0x1F571, 0x1F572],
    [0x1F57B, 0x1F586], [0x1F588, 0x1F589], [0x1F58E, 0x1F58F], [0x1F591, 0x1F594],
    [0x1F597, 0x1F5A3], [0x1F5A6, 0x1F5A7], [0x1F5A9, 0x1F5B0], [0x1F5B3, 0x1F5BB],
    [0x1F5BD, 0x1F5C1], [0x1F5C5, 0x1F5D0], [0x1F5D4, 0x1F5DB], [0x1F5DF, 0x1F5E0],
    [0x1F5E2, 0x1F5E2], [0x1F5E4, 0x1F5E7], [0x1F5E9, 0x1F5EE], [0x1F5F0, 0x1F5F2],
    [0x1F5F4, 0x1F5F9],
    // Supplemental Arrows-C, the whole block.
    [0x1F800, 0x1F8FF],
];

const ROOT = path.resolve(import.meta.dirname, "..", "..");
const SOURCES = [
    {dir: "web/assets/css", ext: ".css"},
    {dir: "web/assets/js/app", ext: ".js"},
    {dir: "src/Web", ext: ".php"},
];

/** @param {number} codePoint */
function missingOnMac(codePoint) {
    return MACOS_MISSING.some(([low, high]) => codePoint >= low && codePoint <= high);
}

/** @param {string} dir @param {string} ext @returns {string[]} */
function filesUnder(dir, ext) {
    return fs.readdirSync(path.join(ROOT, dir), {recursive: true, withFileTypes: true})
        .filter((entry) => entry.isFile() && entry.name.endsWith(ext))
        .map((entry) => path.relative(ROOT, path.join(entry.parentPath, entry.name)).replaceAll("\\", "/"));
}

/**
 * Lists the code points a file spells: each character, a CSS escape such as `\1F819`, and a
 * JavaScript escape such as `\u{1F819}`.
 *
 * @param {string} text
 * @returns {number[]}
 */
function codePointsIn(text) {
    const points = [...text].map((character) => character.codePointAt(0) ?? 0);
    for (const match of text.matchAll(/\\(?:u\{([0-9a-fA-F]{4,6})\}|([0-9a-fA-F]{4,6}))/g)) {
        points.push(parseInt(match[1] ?? match[2], 16));
    }
    return points;
}

describe("glyph coverage on macOS", () => {
    it("finds a code point macOS cannot draw in a planted file", () => {
        expect(codePointsIn('content: "\\1F819";').some(missingOnMac)).toBe(true);
        expect(codePointsIn("label = \"\u{1F589}\"").some(missingOnMac)).toBe(true);
        expect(codePointsIn('content: "\\2191"; ✏ ↑').some(missingOnMac)).toBe(false);
    });

    it("finds no such code point in a stylesheet, a script or a view", () => {
        const files = SOURCES.flatMap(({dir, ext}) => filesUnder(dir, ext));
        expect(files.length).toBeGreaterThan(500);
        const found = [];
        for (const file of files) {
            for (const point of new Set(codePointsIn(fs.readFileSync(path.join(ROOT, file), "utf8")))) {
                if (missingOnMac(point)) {
                    found.push(`${file}: U+${point.toString(16).toUpperCase()}`);
                }
            }
        }
        expect(found).toEqual([]);
    });
});
