/**
 * The detail band's Metadata line and the Links pane, as media-detail-panel.css draws them.
 *
 * The line is secondary text on the band, so it takes the header's muted text color, a touch
 * fainter than the title, the facts, and the IDs, and still reads at 4.5 to 1 over the band's
 * artwork in every theme. It is measured as the selection band's status line is: on the band's
 * slate at 85% over a white and over a black picture, with 15% of the teal glow of its top edge
 * laid over it, the slate and the glow being the ones each theme's header overlay names.
 *
 * The line stays beside the tabs in two lines at most, which the tab row's height holds, and
 * otherwise the band hides it and the sheet shows it under the tabs as one line. No narrow
 * layout gives it a row of its own over the tabs, so the band keeps its layout at every width.
 *
 * In Links the Connections column takes the room that Sites and Lookups do not need, and a cut
 * ID is not selected whole by a click, because its copy button copies the whole ID.
 *
 * Mirrors: web/assets/css/app/media-detail-panel.css
 */

import fs from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";
import {color, loadThemes, MINIMUM, ratio, srgb, substitute} from "../../tools/css-tone-contrast.mjs";

const ROOT = path.resolve(import.meta.dirname, "..", "..");
const SHEET = postcss.parse(fs.readFileSync(path.join(ROOT, "web/assets/css/app/media-detail-panel.css"), "utf8"));
const loaded = loadThemes(ROOT);

/**
 * The declarations of every rule whose selector is `selector`, outside or inside a media query
 * as `media` says, the last one winning.
 *
 * @param {string} selector
 * @param {string} [media] the media query's params, or '' for rules outside every query
 * @returns {Record<string, string>}
 */
function declared(selector, media = "") {
    /** @type {Record<string, string>} */
    const found = {};
    SHEET.walkRules((rule) => {
        const parent = rule.parent;
        const inMedia = parent?.type === "atrule" && /** @type {import("postcss").AtRule} */ (parent).name === "media" ? /** @type {import("postcss").AtRule} */ (parent).params : "";
        if (rule.selector === selector && inMedia === media) {
            rule.walkDecls((declaration) => {
                found[declaration.prop] = declaration.value;
            });
        }
    });
    return found;
}

describe("the Metadata line on the band", () => {
    it("takes the header's muted text color", () => {
        expect(declared(".media-detail__metadata-line").color).toBe("var(--header-text-muted)");
    });

    for (const [name, theme] of Object.entries(loaded.themes)) {
        const overlay = theme["--header-overlay"];
        const slate = /linear-gradient\(90deg, color-mix\(in oklab, (var\(--[\w-]+\)) 92%/u.exec(overlay)?.[1];
        const glow = /radial-gradient\([^,]*, color-mix\(in oklab, (var\(--[\w-]+\))/u.exec(overlay)?.[1];
        if (slate === undefined || glow === undefined) {
            throw new Error(`The header overlay of ${name} names no slate or glow: ${overlay}`);
        }
        for (const [picture, under] of [["a white picture", "oklch(1 0 0)"], ["a black picture", "oklch(0 0 0)"]]) {
            it(`reads at ${MINIMUM} to 1 or better over ${picture} in ${name}`, () => {
                const ground = `color-mix(in oklab, color-mix(in oklab, ${slate} 85%, ${under}) 85%, ${glow})`;
                const muted = theme["--header-text-muted"];
                expect(muted, "--header-text-muted").toContain("transparent");
                // The muted color is the header's text mixed with transparency, so over the ground
                // it is the text mixed with the ground.
                const ink = srgb(color(substitute(muted.replace("transparent", ground), theme)));

                expect(ratio(ink, srgb(color(substitute(ground, theme))))).toBeGreaterThanOrEqual(MINIMUM);
            });
        }
    }

    it("takes two lines at most in the tab row's height beside the tabs", () => {
        const line = declared(".media-detail__metadata-line");

        expect(line["line-height"]).toBe("14px");
        expect(line.position).toBe("absolute");
        expect(declared(".media-detail__metadata").position).toBe("relative");
    });

    it("hides from the band and shows under the tabs in the sheet when the band has no room", () => {
        expect(declared(".media-detail__sheet-sources").display).toBe("none");
        expect(declared(".media-detail[data-metadata-place=\"sheet\"] .media-detail__metadata").visibility).toBe("hidden");
        const below = declared(".media-detail[data-metadata-place=\"sheet\"] .media-detail__sheet-sources");
        expect(below.display).toBe("block");
        expect(below["white-space"]).toBe("nowrap");
        expect(below.color).toBe("var(--text-muted)");
    });

    it("takes no row of its own over the tabs in the narrow layout", () => {
        SHEET.walkAtRules("media", (query) => {
            query.walkRules((rule) => {
                if (rule.selector.includes(".media-detail__metadata")) {
                    rule.walkDecls((declaration) => {
                        expect(["grid-row", "grid-column", "position"], `${rule.selector} in ${query.params}`).not.toContain(declaration.prop);
                    });
                }
            });
        });
    });
});

describe("the Links pane", () => {
    it("gives the Connections column the room that Sites and Lookups do not need", () => {
        const list = declared(".media-detail__link-lists > .media-detail__link-list");
        const connections = declared(".media-detail__link-lists > .media-detail__link-list--connections");
        const lookups = declared(".media-detail__link-lists > .media-detail__link-list--lookups");

        expect(declared(".media-detail__link-lists").display).toBe("flex");
        expect(list.flex, "Sites never narrows below its rows").toBe("1 0 auto");
        expect(list["min-width"], "no list narrows below its own rows, so none runs over another").toBe("min-content");
        expect(Number(lookups["flex-shrink"])).toBeGreaterThan(Number(connections["flex-shrink"]));
        expect(Number.parseInt(connections["max-width"], 10)).toBeGreaterThan(Number.parseInt(list["max-width"], 10));
    });

    it("keeps a cut ID from being selected whole, since its copy button copies the whole ID", () => {
        expect(declared(".media-detail__id-number--cut")["user-select"]).toBe("text");
    });
});
