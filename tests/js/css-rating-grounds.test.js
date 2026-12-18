import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The detail panel draws each rating's logo on a 28 px square of its brand's ground. The Rotten
 * Tomatoes marks are a red tomato and a red popcorn bucket, which a ground of their own red hue
 * swallows, so both grounds are a neutral dark gray, of the lightness the brand's red ground had
 * and no chroma, as Trakt's ground is.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");

/** @returns {Record<string, string>} each custom property of the tokens' `:root`, by its name */
function tokens() {
    /** @type {Record<string, string>} */
    const found = {};
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/tokens.css"), "utf8")).walkRules(":root", (rule) => {
        rule.walkDecls(/^--/, (decl) => {
            found[decl.prop] = decl.value;
        });
    });
    return found;
}

describe("the Rotten Tomatoes rating grounds", () => {
    it.each(["--rottentomatoes-bg", "--rottentomatoes-audience-bg"])("%s is a neutral dark gray", (name) => {
        expect(tokens()[name]).toBe("oklch(22.4% 0 0deg)");
    });
});
