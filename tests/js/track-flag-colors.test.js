import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";
import {color, ICON_MINIMUM, loadThemes, MINIMUM, ratio, srgb, substitute, TONES} from "../../tools/css-tone-contrast.mjs";

/**
 * A track's Forced flag and its Default flag read apart wherever Tabularr draws the two side by
 * side: Default in the teal of `--accent` and Forced in the gold of `--accent2`, because a track
 * with both flags would otherwise show two badges or two icons in the same teal. In the Flags
 * columns of Edit Subtitles and New Subtitles every flag that is on takes the teal except Forced,
 * and a flag that is off takes a gray fainter than the disabled text.
 */
const ROOT = path.resolve(import.meta.dirname, "..", "..");
const loaded = loadThemes(ROOT);

/**
 * The color each rule of a sheet gives, by selector.
 *
 * @param {string} name
 * @returns {Record<string, string>}
 */
function colors(name) {
    /** @type {Record<string, string>} */
    const found = {};
    postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app", name), "utf8")).walkRules((rule) => {
        rule.walkDecls("color", (decl) => {
            for (const selector of rule.selectors) {
                found[selector] = decl.value;
            }
        });
    });
    return found;
}

describe("the Forced and Default flags", () => {
    it("are a gold badge and a teal badge, and the gold badge has the teal one's anatomy", () => {
        const badges = {};
        postcss.parse(readFileSync(path.join(ROOT, "web/assets/css/app/badge.css"), "utf8")).walkRules((rule) => {
            const values = {};
            rule.walkDecls((decl) => {
                values[decl.prop] = decl.value;
            });
            badges[rule.selector] = values;
        });

        expect(badges[".badge--accent2"]).toEqual({
            "border-color": "var(--accent2-border)",
            background: "linear-gradient(var(--accent2-bg), var(--accent2-bg)), var(--bg-elevated)",
            color: "var(--accent2-text)",
        });
        expect(Object.keys(badges[".badge--accent2"])).toEqual(Object.keys(badges[".badge--accent"]));
        expect(TONES).toContain("accent2");
    });

    it("light in the gold and the teal in Edit Tracks and Edit Subtitles' Label table", () => {
        const flag = colors("track-flag.css");

        expect(flag[".track-flag.is-on"]).toBe("var(--accent-icon)");
        expect(flag[".track-flag--forced.is-on"]).toBe("var(--accent2-icon)");
        expect(flag[".track-flag--forced.is-on i"]).toBe("var(--accent2-icon)");
        expect(flag[".track-flag--forced input:checked ~ i"]).toBe("var(--accent2-icon)");
    });

    it("light in the gold and the teal in Edit Tracks' selector and its Flags menu", () => {
        const bulk = colors("edit-tracks-bulk.css");

        expect(bulk[".et-selector-icon--default"]).toBe("var(--accent-icon)");
        expect(bulk[".et-selector-icon--forced"]).toBe("var(--accent2-icon)");
    });

    it("light in the gold and the teal in the Flags columns of Edit Subtitles and New Subtitles", () => {
        const manager = colors("subtitle-manager.css");

        expect(manager[".sm-flag.is-on"]).toBe("var(--accent-icon)");
        expect(manager[".sm-flag.sm-flag--forced.is-on"]).toBe("var(--accent2-icon)");
        expect(Object.keys(manager).filter((selector) => /sm-flag--(?!forced)/.test(selector))).toEqual([]);
    });

    it("draw a flag that is off in a gray fainter than the disabled text in those columns", () => {
        expect(colors("subtitle-manager.css")[".sm-flag"]).toBe("var(--flag-off-icon)");
        expect(readFileSync(path.join(ROOT, "web/assets/css/app/tokens.css"), "utf8")).toMatch(/--flag-off-icon: color-mix\(in oklab, var\(--text-disabled\) \d+%, transparent\);/);
    });

    it("take the selected row's deeper shades on a selected row of those columns, so they keep 3 to 1 on its wash", () => {
        const manager = colors("subtitle-manager.css");
        const page = colors("new-subtitles.css");

        for (const row of [".sm-row-track.is-focused", ".sm-row-track[aria-checked=\"true\"]"]) {
            expect(manager[`${row} .sm-flag.is-on`], row).toBe("var(--accent-icon-selected)");
            expect(manager[`${row} .sm-flag--forced.is-on`], row).toBe("var(--accent2-icon-selected)");
        }
        expect(page[".ns-row.is-selected .sm-flag.is-on"]).toBe("var(--accent-icon-selected)");
        expect(page[".ns-row.is-selected .sm-flag--forced.is-on"]).toBe("var(--accent2-icon-selected)");
    });

    for (const [themeName, theme] of Object.entries(loaded.themes)) {
        const resolve = (value) => srgb(color(substitute(value, theme)));
        const card = resolve("var(--bg-elevated)");

        it(`read at 3 to 1 on a card and apart from each other in ${themeName}`, () => {
            const gold = resolve("var(--accent2-icon)");
            const teal = resolve("var(--accent-icon)");

            expect(ratio(gold, card)).toBeGreaterThanOrEqual(ICON_MINIMUM);
            expect(ratio(teal, card)).toBeGreaterThanOrEqual(ICON_MINIMUM);
            expect(ratio(resolve("var(--accent2-text)"), card)).toBeGreaterThanOrEqual(MINIMUM);
            expect(gold).not.toEqual(teal);
        });

        it(`read at 3 to 1 on a selected row in ${themeName}`, () => {
            const card = resolve("var(--bg-elevated)");
            const wash = color(substitute("var(--bg-selected)", theme));
            const front = srgb(wash);
            const selected = card.map((channel, index) => front[index] * wash.alpha + channel * (1 - wash.alpha));

            expect(ratio(resolve("var(--accent2-icon-selected)"), selected)).toBeGreaterThanOrEqual(ICON_MINIMUM);
            expect(ratio(resolve("var(--accent-icon-selected)"), selected)).toBeGreaterThanOrEqual(ICON_MINIMUM);
        });
    }
});
