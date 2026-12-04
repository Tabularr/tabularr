/**
 * Source contract: app/combobox owns closing a combobox menu.
 *
 * This bug has been rediscovered repeatedly. Three settings pages each grew
 * their own "close every open dropdown on htmx:beforeSwap" handler. HTMX
 * lifecycle events bubble, so those handlers fired for EVERY live region on the
 * page, and the sidebar task-activity widget re-fetches itself every few
 * seconds for the whole length of a library scan. The result: on /settings/tags
 * during a scan, a dropdown inside an open modal was shut every couple of
 * seconds, and because the handlers set `menu.hidden = true` behind the
 * instance's back, the instance still believed it was open and needed two
 * clicks to come back.
 *
 * The fix is a single guard in app/combobox scoped to the swap target. A page
 * that reaches across the document to hide combobox menus re-breaks it, so that
 * shape fails here rather than in production during the next scan.
 *
 * The behavior itself is covered by combobox.test.js → "htmx swap guard".
 */

import {describe, expect, it} from "vitest";
import {readFileSync, readdirSync} from "node:fs";
import {extname, join, relative} from "node:path";

const ROOT = process.cwd();
const JS_ROOT = "web/assets/js/app";

/** The one module allowed to close a combobox it does not own. */
const OWNER = join(JS_ROOT, "combobox.js");

/** A page-wide sweep for combobox menus/state. The shape that keeps regressing. */
const DOCUMENT_WIDE_CLOSE = /document\s*\.\s*querySelectorAll\(\s*["'][^"']*\.combobox(?:-menu|\[aria-expanded)/;

/**
 * Collect JavaScript sources below a directory.
 *
 * @param {string} directory
 * @returns {string[]}
 */
function sourceFiles(directory) {
    return readdirSync(directory, {withFileTypes: true}).flatMap(function (entry) {
        const path = join(directory, entry.name);
        if (entry.isDirectory()) {
            return sourceFiles(path);
        }
        return extname(entry.name) === ".js" ? [path] : [];
    });
}

describe("combobox close ownership", () => {
    it("has sources to check", () => {
        // A gate that scans nothing reports clean.
        expect(sourceFiles(join(ROOT, JS_ROOT)).length).toBeGreaterThan(50);
    });

    it("lets no page hide combobox menus document-wide", () => {
        const offenders = sourceFiles(join(ROOT, JS_ROOT))
            .map((path) => relative(ROOT, path).split("\\").join("/"))
            .filter((path) => path !== OWNER.split("\\").join("/"))
            .filter((path) => DOCUMENT_WIDE_CLOSE.test(readFileSync(join(ROOT, path), "utf8")));

        expect(offenders).toEqual([]);
    });

    it("scopes the swap guard to the element being swapped", () => {
        const source = readFileSync(join(ROOT, OWNER), "utf8");

        expect(source).toMatch(/htmx:beforeSwap/);
        // The guard must consult the swap target, not sweep the document.
        expect(source).toMatch(/target\.contains\(/);
        expect(DOCUMENT_WIDE_CLOSE.test(source)).toBe(false);
    });
});
