import fs from "node:fs";
import path from "node:path";
import {describe, expect, it} from "vitest";
import {color, loadThemes, MINIMUM, ratio, srgb, substitute} from "../../tools/css-tone-contrast.mjs";

// The caption under a library's name in the master list of the Libraries settings page, such as
// "60 paths · 1,075,484 files · 245.04 TB", keeps the muted text on a row that is not selected,
// and on the selected row takes a color that reads on the selected wash in every theme.

const ROOT = path.resolve(import.meta.dirname, "..", "..");
const loaded = loadThemes(ROOT);
const css = fs.readFileSync(path.join(ROOT, "web/assets/css/app/settings-shell.css"), "utf8");

/** The color of the rule that styles the caption of the selected item, or null when none does. */
function selectedCaptionColor() {
    for (const match of css.matchAll(/([^{}]+)\{([^{}]*)\}/gu)) {
        const selector = match[1].replace(/\/\*[\s\S]*?\*\//gu, "");
        if (selector.includes("settings-master-item-caption") && /is-active|aria-selected="true"/u.test(selector)) {
            return /(?:^|;)\s*color:\s*([^;]+);/u.exec(match[2])?.[1].trim() ?? null;
        }
    }
    return null;
}

/** The wash of a token laid over the card the list sits in, as sRGB channels. */
function onCard(theme, token) {
    const card = srgb(color(substitute("var(--bg-elevated)", theme)));
    const wash = color(substitute(`var(${token})`, theme));
    const alpha = wash.alpha ?? 1;
    return srgb(wash).map((channel, index) => channel * alpha + card[index] * (1 - alpha));
}

describe("the master list caption", () => {
    const selected = selectedCaptionColor();

    it("has a color of its own on the selected item", () => {
        expect(selected).not.toBeNull();
        expect(selected).toMatch(/^var\(--text[a-z-]*\)$/u);
    });

    for (const [name, theme] of Object.entries(loaded.themes)) {
        it(`reads at ${MINIMUM} to 1 or better on the selected wash in ${name}`, () => {
            const text = srgb(color(substitute(selected ?? "var(--text-muted)", theme)));
            expect(ratio(text, onCard(theme, "--bg-selected"))).toBeGreaterThanOrEqual(MINIMUM);
        });
    }
});
