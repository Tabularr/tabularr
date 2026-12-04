import {readFileSync, readdirSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A `::before` or `::after` layer that takes a z-index stays inside the element that draws it.
 *
 * A z-index orders an element among the others of the nearest stacking context, and an element
 * that is only `position: relative` makes none. A layer of such an element, such as the segmented
 * control's border, then competes with the whole page, so `z-index: 1` paints it over a sticky bar
 * whose z-index is auto. Setup's foot is one, and a segmented control that scrolled under it drew
 * its empty border over Skip and Save and Continue. So the element that draws the layer makes a
 * stacking context of its own, with `isolation: isolate` or a z-index, in a rule of the same
 * selector, and the layer's z-index then orders it among that element's own parts alone.
 */
const cssDir = path.resolve("web/assets/css/app");

/**
 * The layers whose element may not make a stacking context, each with the reason.
 *
 * @type {Record<string, string>}
 */
const ALLOWED = {
    ".media-panel-view--details.is-loading::after": "The media panel's details view makes no stacking context, so the enlarged "
        + "poster inside it draws over the table, which EnlargedHeaderPicturesStackAgainstThePageTest holds, and "
        + "its loading veil lasts only while a load runs.",
};

/** A pseudo-element layer at the end of a selector, and the element selector before it. */
const LAYER = /^(.+?)::?(before|after)$/;

/**
 * Whether these declarations make the element a stacking context of its own.
 *
 * @param {Record<string, string>} declared
 */
function isolates(declared) {
    const zIndex = declared["z-index"];

    return declared.isolation === "isolate"
        || (zIndex !== undefined && zIndex !== "auto")
        || /\b(paint|strict|content)\b/.test(declared.contain ?? "");
}

describe("pseudo-element layers with a z-index", () => {
    it("are drawn by an element that makes its own stacking context", () => {
        /** @type {Map<string, Record<string, string>>} */
        const bySelector = new Map();
        /** @type {{sheet: string, selector: string, host: string}[]} */
        const layers = [];
        for (const sheet of readdirSync(cssDir).filter((file) => file.endsWith(".css"))) {
            postcss.parse(readFileSync(path.join(cssDir, sheet), "utf8")).walkRules((rule) => {
                /** @type {Record<string, string>} */
                const declared = {};
                rule.each((node) => {
                    if (node.type === "decl") {
                        declared[node.prop] = node.value;
                    }
                });
                for (const selector of rule.selectors) {
                    bySelector.set(selector, {...bySelector.get(selector), ...declared});
                    const layer = selector.match(LAYER);
                    const zIndex = declared["z-index"];
                    if (layer && zIndex !== undefined && zIndex !== "auto" && !/^(-|0$)/.test(zIndex)) {
                        layers.push({sheet, selector, host: layer[1]});
                    }
                }
            });
        }

        const loose = layers
            .filter((layer) => !(layer.selector in ALLOWED) && !isolates(bySelector.get(layer.host) ?? {}))
            .map((layer) => `${layer.sheet}: ${layer.selector} needs ${layer.host} { isolation: isolate }`);

        expect(layers.length).toBeGreaterThan(0);
        expect(loose).toEqual([]);
    });
});
