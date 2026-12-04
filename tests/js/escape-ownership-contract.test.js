/**
 * Source contract: app/escape-layers is the only module that reads the Escape key.
 *
 * Before it, 35 modules each listened for Escape on `document`, in one phase or the other,
 * and which surface closed depended on listener phase and registration order. One press
 * closed a popover and the Edit Tracks dialog under it, a hover panel's handler starved the
 * icon picker, and a preview closed the detail panel behind it. A module now puts its
 * surface on the stack with `pushLayer()` and never names the key.
 *
 * So the key's name may appear in the authority's code and nowhere else in
 * `web/assets/js/app`. Comments may mention it. `keyCode` and `which` are refused too,
 * because they are the other way to read the same key.
 *
 * The behavior is covered by escape-layers.test.js and escape-layers-surfaces.test.js.
 */

import {describe, expect, it} from "vitest";
import {readFileSync, readdirSync} from "node:fs";
import {extname, join, relative} from "node:path";

const ROOT = process.cwd();
const JS_ROOT = "web/assets/js/app";
const AUTHORITY = "web/assets/js/app/escape-layers.js";

/** A string literal that is the key's name, whole. */
const KEY_NAME = /^Esc(?:ape)?$/;
/** The legacy key properties. */
const LEGACY_KEY = /\.\s*(?:keyCode|which)\b/;

/**
 * Collect JavaScript sources below a directory.
 *
 * @param {string} directory
 * @returns {string[]}
 */
function sourceFiles(directory) {
    return readdirSync(directory, {withFileTypes: true}).flatMap((entry) => {
        const path = join(directory, entry.name);
        if (entry.isDirectory()) {
            return sourceFiles(path);
        }
        return extname(entry.name) === ".js" ? [path] : [];
    });
}

/**
 * Splits a source into its code, with comments and strings removed, and its string
 * literals, so a comment or a sentence of UI copy may mention the key and a literal that is
 * the key's name still counts.
 *
 * @param {string} source
 * @returns {{code: string, literals: string[]}}
 */
function tokenize(source) {
    let code = "";
    /** @type {string[]} */
    const literals = [];
    let literal = "";
    let index = 0;
    /** @type {string|null} */
    let quote = null;
    while (index < source.length) {
        const char = source[index];
        const next = source[index + 1];
        if (quote !== null) {
            if (char === "\\") {
                literal += next ?? "";
                index += 2;
                continue;
            }
            if (char === quote) {
                literals.push(literal);
                literal = "";
                quote = null;
            } else {
                literal += char;
            }
            index += 1;
            continue;
        }
        if (char === "/" && next === "*") {
            const end = source.indexOf("*/", index + 2);
            index = end === -1 ? source.length : end + 2;
            continue;
        }
        if (char === "/" && next === "/") {
            const end = source.indexOf("\n", index);
            index = end === -1 ? source.length : end;
            continue;
        }
        if (char === "\"" || char === "'" || char === "`") {
            quote = char;
            code += " ";
        } else {
            code += char;
        }
        index += 1;
    }
    return {code, literals};
}

/**
 * Whether a source reads the key itself.
 *
 * @param {string} source
 * @returns {boolean}
 */
function readsTheKey(source) {
    const {code, literals} = tokenize(source);
    return literals.some((literal) => KEY_NAME.test(literal)) || LEGACY_KEY.test(code);
}

describe("Escape ownership", () => {
    it("catches every spelling of a module reading the key", () => {
        const offenders = [
            'document.addEventListener("keydown", (e) => { if (e.key === "Escape") close(); });',
            "if (event.key === 'Escape') { close(); }",
            "if (event.key === `Escape`) { close(); }",
            'if (event.key === "Esc") { close(); }',
            'switch (event.code) { case "Escape": close(); }',
            "if (event.keyCode === 27) { close(); }",
            "if (event.which === 27) { close(); }",
            'const url = "https://example.test"; if (e.key === "Escape") close();',
        ];
        expect(offenders.filter((source) => !readsTheKey(source))).toEqual([]);
    });

    it("leaves comments, names and escaping alone", () => {
        const clean = [
            '// Escape closes the menu alone, and the "Escape" key never reaches the dialog.',
            "/* A press of Escape closes the layer. */ pushLayer({element: menu, dismiss: close});",
            "function dismissOnEscape() { close(); }",
            'const html = escapeHtml(label) + " closes on Esc.";',
            "const label = \"Press 'Escape' to close\";",
        ];
        expect(clean.filter((source) => readsTheKey(source))).toEqual([]);
    });

    it("has sources to check, and the authority is among them", () => {
        // A gate that scans nothing reports clean.
        const paths = sourceFiles(join(ROOT, JS_ROOT)).map((path) => relative(ROOT, path).split("\\").join("/"));
        expect(paths.length).toBeGreaterThan(150);
        expect(paths).toContain(AUTHORITY);
    });

    it("finds the key in the authority, so the matcher reads real source", () => {
        const source = readFileSync(join(ROOT, AUTHORITY), "utf8");

        expect(readsTheKey(source)).toBe(true);
        // One listener, on the window, in the capture phase, ahead of every other listener.
        expect(source).toMatch(/window\.addEventListener\("keydown", onKeydown, true\);/);
        expect(source).toMatch(/stopImmediatePropagation\(\)/);
    });

    it("lets no other module read the key", () => {
        const offenders = sourceFiles(join(ROOT, JS_ROOT))
            .map((path) => relative(ROOT, path).split("\\").join("/"))
            .filter((path) => path !== AUTHORITY)
            .filter((path) => readsTheKey(readFileSync(join(ROOT, path), "utf8")));

        expect(offenders).toEqual([]);
    });
});
