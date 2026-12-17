import {describe, expect, it} from "vitest";
import {readdirSync, readFileSync} from "node:fs";
import {join} from "node:path";

/**
 * The browser resolves a bare `app/<name>` specifier only through the import map layout.php
 * writes from its `$mods` list, so a module imported that way but left out of the list fails
 * only when the import runs, which for a dynamic import is the first click on what loads it.
 */
describe("the import map of layout.php", () => {
    const layout = readFileSync("src/Web/Views/layout.php", "utf8");
    const list = /\$mods = \[(.*?)\];/s.exec(layout)?.[1] ?? "";
    const mapped = new Set([...list.matchAll(/'([a-z0-9-]+)'/g)].map((match) => match[1]));

    /** @param {string} folder @returns {string[]} */
    const scripts = (folder) => readdirSync(folder, {withFileTypes: true}).flatMap((entry) => {
        const path = join(folder, entry.name);
        if (entry.isDirectory()) {
            return scripts(path);
        }
        return entry.name.endsWith(".js") ? [path] : [];
    });

    it("lists every module a script imports as app/<name>", () => {
        const missing = [];
        for (const path of scripts("web/assets/js")) {
            const source = readFileSync(path, "utf8");
            for (const match of source.matchAll(/(?:from\s+|import\(\s*)["']app\/([a-z0-9-]+)["']/g)) {
                if (!mapped.has(match[1])) {
                    missing.push(`${path}: app/${match[1]}`);
                }
            }
        }
        expect(mapped.size).toBeGreaterThan(100);
        expect(missing).toEqual([]);
    });
});
