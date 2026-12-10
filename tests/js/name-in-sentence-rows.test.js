import {readFileSync, readdirSync} from "node:fs";
import path from "node:path";
import {describe, expect, it} from "vitest";

const ROOT = path.resolve(import.meta.dirname, "../..");

/**
 * A menu row and most other rows that lead with an icon are flex rows with a gap, and a flex row
 * makes each run of text and each element a child of its own, so the gap stands between all of
 * them. A row that writes its icon, then words, then a name written by `nameHtml()` puts the gap
 * before and after the name, as "Title in  Sonarr  …" read. Such a row keeps the words and the
 * name in one label, such as `menu-item-label`.
 */
describe("rows that hold a name inside a sentence", () => {
    it("never write an icon, then words, then a name as siblings", () => {
        const dir = path.join(ROOT, "web/assets/js/app");
        const loose = /(\$\{iconHtml\([^)]*\)\}|<\/i>)\s*[^`$<\s][^`$<]*\$\{nameHtml\(/;
        const found = [];
        for (const file of readdirSync(dir).filter((name) => name.endsWith(".js"))) {
            readFileSync(path.join(dir, file), "utf8").split("\n").forEach((line, index) => {
                if (loose.test(line)) {
                    found.push(`${file}:${index + 1}`);
                }
            });
        }
        expect(found).toEqual([]);
    });
});
