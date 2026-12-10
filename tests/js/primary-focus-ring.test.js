import fs from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";
import {color, ICON_MINIMUM, loadThemes, ratio, srgb, substitute} from "../../tools/css-tone-contrast.mjs";

// A primary button's fill is the teal of the focus edge, so an edge or a faint shadow in that teal
// is lost on it. Its keyboard focus is an outline that stands clear of the button on the page,
// in the focus color, which WCAG's non-text contrast asks to read at 3 to 1 on what it stands on.

const ROOT = path.resolve(import.meta.dirname, "..", "..");
const read = (file) => postcss.parse(fs.readFileSync(path.join(ROOT, "web/assets/css/app", file), "utf8"));
const loaded = loadThemes(ROOT);

/** The declarations of every :focus-visible rule in `file` whose selector names `matches`. */
function focusDeclarations(file, matches) {
    const found = {};
    read(file).walkRules((rule) => {
        for (const selector of rule.selectors) {
            if (selector.includes(":focus-visible") && matches.test(selector)) {
                rule.walkDecls((declaration) => {
                    found[declaration.prop] = declaration.value;
                });
            }
        }
    });

    return found;
}

describe("the focus ring of a primary button", () => {
    for (const variant of ["btn--primary", "btn--primary-warning", "btn--primary-danger"]) {
        it(`draws .${variant}'s focus as an outline that stands clear of its fill`, () => {
            const focus = focusDeclarations("buttons.css", new RegExp(`\\.${variant}(?![a-z-])`, "u"));

            expect(focus.outline, variant).toMatch(/^2px solid var\(--ctl-focus-border\)$/u);
            expect(focus["outline-offset"], variant).toBe("2px");
        });
    }

    it("draws the scan split's caret focus as the same outline", () => {
        const focus = focusDeclarations("toolbar.css", /\.combobox-input:focus-visible ~ \.combobox-icon/u);

        expect(focus.outline).toBe("2px solid var(--ctl-focus-border)");
        expect(focus["outline-offset"]).toBe("2px");
    });

    for (const [themeName, theme] of Object.entries(loaded.themes)) {
        const resolve = (value) => srgb(color(substitute(value, theme)));
        for (const token of ["--ctl-focus-border", "--ctl-focus-border-warning", "--ctl-focus-border-danger"]) {
            for (const [where, ground] of [["page", "--bg-main"], ["card", "--bg-elevated"]]) {
                it(`reads ${token} at 3 to 1 on the ${where} in ${themeName}`, () => {
                    expect(ratio(resolve(`var(${token})`), resolve(`var(${ground})`))).toBeGreaterThanOrEqual(ICON_MINIMUM);
                });
            }
        }
    }
});
