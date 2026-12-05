import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The library band's one 44px line under the Slim band height, as library-stats-panel.css lays
 * it out: the library's name, then the shelf with the recent count and Explore Library.
 *
 * A library's name is a person's own and of any length. Both parts of the line shrank in
 * proportion to their width, so a long name squeezed the shelf below its content and pushed
 * Explore Library past the band's right edge. The name gives way, ending in its ellipsis, and the
 * shelf keeps its content's width, growing into whatever room is spare.
 *
 * Mirrors: web/assets/css/app/library-stats-panel.css
 */
const sheet = "web/assets/css/app/library-stats-panel.css";

/**
 * The declarations of the top-level rules whose selector is exactly `selector`, later ones last.
 *
 * @param {string} selector
 * @returns {Record<string, string>}
 */
function declarationsOf(selector) {
    /** @type {Record<string, string>} */
    const found = {};
    postcss.parse(readFileSync(sheet, "utf8")).walkRules((rule) => {
        if (rule.parent?.type === "root" && rule.selectors.includes(selector)) {
            rule.walkDecls((decl) => {
                found[decl.prop] = decl.value;
            });
        }
    });
    return found;
}

describe("the Slim library band", () => {
    it("never shrinks the shelf that holds Explore Library", () => {
        const shelf = declarationsOf('.media-panel-shell[data-band="slim"] .library-stats-shelf');

        expect(shelf.flex, "the shelf grows into spare room and never gives up its content's width").toBe("1 0 auto");
    });

    it("lets the library's name give way, down to nothing, before anything else", () => {
        const head = declarationsOf('.media-panel-shell[data-band="slim"] .library-stats-head');
        const name = declarationsOf('.media-panel-shell[data-band="slim"] .library-stats-name');

        expect(head.flex).toBe("0 1 auto");
        expect(name["min-width"]).toBe("0");
    });
});
