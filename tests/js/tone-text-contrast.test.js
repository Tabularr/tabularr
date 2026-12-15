import fs from "node:fs";
import path from "node:path";
import {describe, expect, it} from "vitest";
import {BRIGHT_SOLID_MINIMUM, BRIGHT_SOLIDS, color, gamut, GAMUT_ACCEPTED, ICON_MINIMUM, inGamut, loadThemes, measure, measureSite, measureTags, MINIMUM, ratio, rowGrounds, srgb, STORED_THEME_COLORS, styleColors, substitute, tagPaint, TEXT_STATES, TONES} from "../../tools/css-tone-contrast.mjs";
import {colorFillCssValue, fillCssValue} from "app/color-picker";
import {TEXT_STATES as DRAWN_STATES, textState} from "app/grid-cells";

// tools/css-tone-contrast.mjs measures every tone's readable text in every theme. These tests
// pin its color math and run it on this tree.

const ROOT = path.resolve(import.meta.dirname, "..", "..");
const loaded = loadThemes(ROOT);

describe("readable tone text", () => {
    it("keeps every tone's icon apart from its text, so a change to one never reaches the other", () => {
        for (const [name, theme] of Object.entries(loaded.themes)) {
            for (const [token, value] of Object.entries(theme)) {
                if (/^--[a-z0-9-]+-icon$/.test(token)) {
                    expect(String(value), `${token} in ${name}`).not.toMatch(/--[a-z0-9-]+-text\b/);
                }
            }
        }
    });

    for (const {label, value, floor} of [...measure(loaded), ...measureSite(ROOT)]) {
        it(`${label} reads at ${floor} to 1 or better`, () => {
            expect(value, label).toBeGreaterThanOrEqual(floor);
        });
    }

    it("reads a badge fill for every tone", () => {
        expect(Object.keys(loaded.fills).sort()).toEqual([...TONES].sort());
    });

    it("fails a tone whose text is too pale", () => {
        const theme = {...loaded.themes.light, "--warning-text": "var(--warning)"};
        const text = srgb(color(substitute("var(--warning-text)", theme)));

        expect(ratio(text, srgb(color(substitute("var(--bg-elevated)", theme))))).toBeLessThan(MINIMUM);
    });

    it("reads relative colors, mixes and percentages as the browser does", () => {
        expect(color("oklch(from oklch(0.6 0.1 185) 0.48 c h)")).toEqual({l: 0.48, c: 0.1, h: 185, alpha: 1});
        expect(color("oklch(from oklch(50% 0.1 20) calc(l + -1 * 0.05) calc(c * 1.05) h)")).toMatchObject({l: 0.45, h: 20});
        expect(color("color-mix(in oklch, oklch(0.5 0.1 90) 12%, transparent)")).toEqual({l: 0.5, c: 0.1, h: 90, alpha: 0.12});
        expect(srgb(color("color-mix(in srgb, oklch(1 0 0) 80%, oklch(0 0 0) 20%)")).map((channel) => channel.toFixed(3))).toEqual(["0.800", "0.800", "0.800"]);
        // The canvas draws the light theme's hovered and selected rows as these, one step of a channel apart at most.
        const apart = (token, drawn) => srgb(color(substitute(`var(${token})`, loaded.themes.light))).map((channel, index) => Math.abs(channel * 255 - drawn[index]));
        expect(Math.max(...apart("--table-bg-hover", [237, 247, 246]))).toBeLessThan(1);
        expect(Math.max(...apart("--table-bg-selected", [209, 235, 232]))).toBeLessThan(1);
        expect(Math.max(...apart("--table-bg-selected-hover", [196, 228, 225]))).toBeLessThan(1);
        expect(srgb(color("oklch(0.56 0.16 80)")).map((channel) => Math.round(channel * 255))).toEqual([164, 101, 0]);
        expect(ratio([1, 1, 1], [0, 0, 0])).toBeCloseTo(21, 5);
    });

    it("measures a tone's icon at 3 to 1 on a card, the page and the tone's wash once a theme defines it", () => {
        const theme = {
            ...loaded.themes.light,
            "--warning-icon": "oklch(0.78 0.16 62)",
            "--warning-bg": "color-mix(in oklch, oklch(0.78 0.16 62) 10%, transparent)",
        };
        const icon = measure({themes: {light: theme}, fills: loaded.fills}).filter((result) => result.label.startsWith("--warning-icon "));

        expect(icon.map((result) => result.label)).toEqual([
            "--warning-icon on card in light",
            "--warning-icon on page in light",
            "--warning-icon on --warning-bg in light",
        ]);
        expect(icon.every((result) => result.floor === ICON_MINIMUM)).toBe(true);
        expect(icon[0].value).toBeLessThan(ICON_MINIMUM);
    });

    it("measures the text of a tone with no badge on a card, the page and the tone's wash", () => {
        const theme = {
            ...loaded.themes.light,
            "--running-text": "var(--running)",
            "--running-bg": "color-mix(in oklch, var(--running) 10%, transparent)",
        };
        const text = measure({themes: {light: theme}, fills: loaded.fills}).filter((result) => result.label.startsWith("--running-text ") && !result.label.includes(" over "));

        expect(text.map((result) => result.label)).toEqual([
            "--running-text on card in light",
            "--running-text on page in light",
            "--running-text on --running-bg in light",
        ]);
        expect(text.every((result) => result.floor === MINIMUM)).toBe(true);
        expect(text[1].value).toBeLessThan(MINIMUM);
    });

    it("measures neutral text on every level and never muted text", () => {
        const labels = measure({themes: {dark: loaded.themes.dark}, fills: loaded.fills}).map((result) => result.label).filter((label) => label.startsWith("--text") && !label.includes("-icon-selected "));

        expect(loaded.themes.dark["--text-muted"]).toBeDefined();
        expect(labels).toEqual([
            "--text-emphasis on page in dark",
            "--text-emphasis on surface in dark",
            "--text-emphasis on card in dark",
            "--text on page in dark",
            "--text on surface in dark",
            "--text on card in dark",
        ]);
    });

    it("measures every filled control's label on its fill at rest and under the pointer", () => {
        const labels = measure({themes: {light: loaded.themes.light}, fills: loaded.fills})
            .filter((result) => result.label.startsWith("--ctl-") && !result.label.startsWith("--ctl-focus-"))
            .map((result) => result.label);

        expect(labels).toEqual([
            "--ctl-primary-text on --ctl-primary-bg in light",
            "--ctl-primary-text-hover on --ctl-primary-bg-hover in light",
            "--ctl-primary-danger-text on --ctl-primary-danger-bg in light",
            "--ctl-primary-danger-text-hover on --ctl-primary-danger-bg-hover in light",
            "--ctl-primary-warning-text on --ctl-primary-warning-bg in light",
            "--ctl-primary-warning-text-hover on --ctl-primary-warning-bg-hover in light",
            "--ctl-active-text on --ctl-active-bg in light",
            "--ctl-active-text-hover on --ctl-active-bg-hover in light",
        ]);
    });

    it("holds a chosen item's label and a placeholder at the floor of text, in every theme and on the website", () => {
        for (const [name, theme] of Object.entries(loaded.themes)) {
            const held = measure({themes: {[name]: theme}, fills: loaded.fills}).filter((result) => /^(?:--ctl-active-|placeholder)/.test(result.label));

            expect(held.map((result) => result.label)).toEqual([
                `--ctl-active-text on --ctl-active-bg in ${name}`,
                `--ctl-active-text-hover on --ctl-active-bg-hover in ${name}`,
                `placeholder on page in ${name}`,
                `placeholder on surface in ${name}`,
                `placeholder on card in ${name}`,
            ]);
            expect(held.every((result) => result.floor === MINIMUM)).toBe(true);
        }
        expect(measureSite(ROOT).map((result) => result.label)).toEqual([
            "primary button on the dark website", "primary button under the pointer on the dark website", "chosen chip on the dark website", "placeholder on the dark website",
            "primary button on the light website", "primary button under the pointer on the light website", "chosen chip on the light website", "placeholder on the light website",
        ]);
    });

    it("holds a status's text on its wash over every level and a row's states in every theme", () => {
        const held = (name) => measure({themes: {[name]: loaded.themes[name]}, fills: loaded.fills}).filter((result) => / over (?:page|surface|card)/.test(result.label));

        expect(held("light")).toHaveLength(4 * 3 * 4);
        expect(held("light").map((result) => result.label)).toContain("--running-text on --running-bg over card selected under the pointer in light");
        for (const name of ["dark", "auto, dark system"]) {
            expect(held(name).map((result) => result.label)).toEqual(["running", "queued", "neutral", "canceled", "success", "warning", "danger"].flatMap((tone) => (
                ["page", "surface", "card"].flatMap((level) => ["", " under the pointer", " selected", " selected under the pointer"].map((state) => (
                    `--${tone}-text on --${tone}-bg over ${level}${state} in ${name}`
                )))
            )));
            const bare = {...loaded.themes[name], "--badge-row-ground": "initial"};
            const below = measure({themes: {[name]: bare}, fills: loaded.fills}).filter((result) => result.value < result.floor).map((result) => result.label);
            for (const tone of ["running", "queued", "canceled"]) {
                expect(below).toContain(`--${tone}-text on --${tone}-bg over card under the pointer in ${name}`);
                expect(below).toContain(`--${tone}-text on --${tone}-bg over card selected under the pointer in ${name}`);
            }
        }
        const theme = {...loaded.themes.light, "--running-text": "oklch(from var(--running) 0.53 c h)"};
        const failing = measure({themes: {light: theme}, fills: loaded.fills}).filter((result) => result.value < result.floor).map((result) => result.label);
        expect(failing).toContain("--running-text on --running-bg over page in light");
        expect(failing).toContain("--running-text on --running-bg over card selected in light");
    });

    it("draws a toned badge of a tinted run row on the ground this measures, which a light row and a row at rest leave open", () => {
        const css = (file) => fs.readFileSync(path.join(ROOT, "web/assets/css/app", file), "utf8");

        expect(/\n\.badge--tone \{([^}]*)\}/.exec(css("badge.css"))[1]).toContain("background: var(--badge-tone-fill, var(--badge-tone-bg, var(--bg-elevated)));");
        expect(/\n\.td-row:is\(:hover, \.is-selected\) \{([^}]*)\}/.exec(css("task-dashboard.css"))[1])
            .toContain("--badge-tone-fill: linear-gradient(var(--badge-tone-bg), var(--badge-tone-bg)), var(--badge-row-ground);");
        expect(loaded.themes.light["--badge-row-ground"]).toBe("initial");
        for (const name of ["dark", "auto, dark system"]) {
            expect(loaded.themes[name]["--badge-row-ground"], name).toBe("var(--bg-elevated)");
        }
    });

    it("fails a filled control in the fill it had", () => {
        const failing = (name, changes) => measure({themes: {[name]: {...loaded.themes[name], ...changes}}, fills: loaded.fills}).filter((result) => result.value < result.floor).map((result) => result.label);

        expect(failing("light", {"--ctl-primary-bg": "var(--accent)"})).toContain("--ctl-primary-text on --ctl-primary-bg in light");
        expect(failing("light", {"--ctl-primary-warning-bg": "var(--warning)"})).toContain("--ctl-primary-warning-text on --ctl-primary-warning-bg in light");
        expect(failing("dark", {"--ctl-primary-warning-bg": "var(--warning)"})).toContain("--ctl-primary-warning-text on --ctl-primary-warning-bg in dark");
    });

    it("draws a button, at rest and under the pointer, in the fills this measures", () => {
        const css = fs.readFileSync(path.join(ROOT, "web/assets/css/app/buttons.css"), "utf8");

        for (const intent of ["primary", "primary-warning", "primary-danger"]) {
            const body = new RegExp(`\\n\\.btn--${intent} \\{([^}]*)\\}`).exec(css)[1];
            for (const part of ["bg", "text", "bg-hover", "text-hover"]) {
                expect(body, intent).toContain(`--ctl-${part}: var(--ctl-${intent}-${part});`);
            }
        }
        // A focused or a pressed button keeps the fill it has, so no other pair exists.
        expect(css).not.toMatch(/\.btn[^{]*:active[^{]*\{[^}]*background/);
        expect(/\n\.btn:focus-visible \{([^}]*)\}/.exec(css)[1]).not.toMatch(/background|(?<!-)color:/);
    });

    it("fails a chosen chip in the brand teal, and a placeholder in the amber it had", () => {
        const theme = {...loaded.themes.light, "--ctl-active-bg": "var(--accent)", "--warning-text": "oklch(0.545 0.122 62)"};
        const failing = measure({themes: {light: theme}, fills: loaded.fills}).filter((result) => result.value < result.floor).map((result) => result.label);

        expect(failing).toContain("--ctl-active-text on --ctl-active-bg in light");
        expect(failing).toContain("placeholder on page in light");
        expect(failing).toContain("placeholder on surface in light");
    });

    it("draws the chosen chip and the placeholder in the tokens this measures", () => {
        const css = (file) => fs.readFileSync(path.join(ROOT, "web/assets/css/app", file), "utf8");

        expect(css("chip.css")).toMatch(/input:checked \+ \.chip \{\n\s+border-color: var\(--ctl-active-border\);\n\s+background: var\(--ctl-active-bg\);\n\s+color: var\(--ctl-active-text\);/);
        expect(css("help-page.css")).toMatch(/\.help-code-placeholder \{[^}]*background: var\(--warning-bg\);\n\s+color: var\(--warning-text\);/);
    });

    it("measures a pressed wash chip's label on the selected wash over every level, at rest and under the pointer", () => {
        for (const [name, theme] of Object.entries(loaded.themes)) {
            const held = measure({themes: {[name]: theme}, fills: loaded.fills}).filter((result) => result.label.startsWith("pressed wash chip "));

            expect(held.map((result) => result.label)).toEqual(["page", "surface", "card"].flatMap((level) => [
                `pressed wash chip on ${level} in ${name}`,
                `pressed wash chip under the pointer on ${level} in ${name}`,
            ]));
            expect(held.every((result) => result.floor === MINIMUM)).toBe(true);
        }
    });

    it("draws a pressed wash chip in the selected wash this measures, as a selected row is", () => {
        const css = fs.readFileSync(path.join(ROOT, "web/assets/css/app/chip.css"), "utf8");

        expect(css).toMatch(/\.chip\.chip--wash:is\(\.is-active, \[aria-pressed="true"\]\),\ninput:checked \+ \.chip\.chip--wash \{\n\s+background: var\(--bg-selected\);\n\s+color: var\(--ctl-pressed-text\);\n\}/);
        // A label marked is-active, as a status filter pressed by an alert's link is, is never
        // :enabled, so the rule has to ask for :not(:disabled) to reach it.
        expect(css).toMatch(/\.chip--wash:is\(\.is-active, \[aria-pressed="true"\]\):not\(:disabled\):hover,\ninput:checked:not\(:disabled\) \+ \.chip--wash:hover \{\n\s+background: var\(--bg-selected-hover\);\n\}/);
        expect(css).not.toContain("--ctl-pressed-bg");
    });

    it("measures a pressed toggle button's label on the selected wash over every level, at rest and under the pointer", () => {
        for (const [name, theme] of Object.entries(loaded.themes)) {
            const held = measure({themes: {[name]: theme}, fills: loaded.fills}).filter((result) => result.label.startsWith("pressed toggle button "));

            expect(held.map((result) => result.label)).toEqual(["page", "surface", "card"].flatMap((level) => [
                `pressed toggle button on ${level} in ${name}`,
                `pressed toggle button under the pointer on ${level} in ${name}`,
            ]));
            expect(held.every((result) => result.floor === MINIMUM)).toBe(true);
        }
    });

    it("draws a toggle button that is on in the selected wash this measures, and leaves the pressed wash to the secondary button", () => {
        const css = fs.readFileSync(path.join(ROOT, "web/assets/css/app/buttons.css"), "utf8");
        const body = /\n\.btn--active,\n\.btn\[aria-pressed="true"\]:not\(\[aria-busy="true"\]\) \{([^}]*)\}/.exec(css)?.[1] ?? "";

        expect(body).toContain("--ctl-bg: var(--bg-selected);");
        expect(body).toContain("--ctl-bg-hover: var(--bg-selected-hover);");
        // Its edge and its text stay the pressed ones.
        expect(body).toContain("--ctl-text: var(--ctl-pressed-text);");
        expect(body).toContain("--ctl-border: var(--ctl-pressed-border);");
        expect(body).toContain("--ctl-border-hover: var(--ctl-pressed-border-hover);");
        expect(body).not.toContain("--ctl-pressed-bg");
        const tokens = fs.readFileSync(path.join(ROOT, "web/assets/css/app/tokens.css"), "utf8");
        expect(tokens).toContain("--ctl-secondary-bg: var(--ctl-pressed-bg);");
    });

    it("measures every toned focus outline on every level", () => {
        const outlines = measure({themes: {dark: loaded.themes.dark}, fills: loaded.fills}).filter((result) => result.label.startsWith("--ctl-focus-border-"));

        expect(outlines.map((result) => result.label)).toEqual(["warning", "danger", "neutral"].flatMap((tone) => (
            ["page", "surface", "card"].map((level) => `--ctl-focus-border-${tone} on ${level} in dark`)
        )));
        expect(outlines.every((result) => result.floor === ICON_MINIMUM)).toBe(true);
    });

    it("fails a focus outline too close to its level", () => {
        const theme = {...loaded.themes.light, "--ctl-focus-border-warning": "var(--warning)"};
        const page = measure({themes: {light: theme}, fills: loaded.fills}).find((result) => result.label === "--ctl-focus-border-warning on page in light");

        expect(page.value).toBeLessThan(ICON_MINIMUM);
    });

    it("fails white text on a fill too light to hold it", () => {
        const theme = {...loaded.themes.dark, "--ctl-primary-bg": "var(--accent)"};
        const primary = measure({themes: {dark: theme}, fills: loaded.fills}).find((result) => result.label === "--ctl-primary-text on --ctl-primary-bg in dark");

        expect(primary.floor).toBe(MINIMUM);
        expect(primary.value).toBeLessThan(MINIMUM);
    });

    for (const {label, inside} of gamut(loaded)) {
        it(`${label} lies inside sRGB or is an accepted exception`, () => {
            expect(inside || GAMUT_ACCEPTED.includes(label), label).toBe(true);
        });
    }

    it("keeps no accepted gamut exception that has come back inside sRGB", () => {
        const inside = gamut(loaded).filter((result) => result.inside).map((result) => result.label);

        expect(GAMUT_ACCEPTED.filter((label) => inside.includes(label))).toEqual([]);
    });

    it("finds a derived shade that leaves sRGB", () => {
        const theme = {...loaded.themes.light, "--warning-hover": "oklch(from var(--warning) calc(l + var(--emphasis-l-sign) * 0.05) calc(c * 1.05) h)"};

        expect(inGamut(color(substitute("var(--warning-hover)", theme)))).toBe(false);
        expect(inGamut(color(substitute("var(--warning-hover)", loaded.themes.light)))).toBe(true);
        expect(inGamut(color("oklch(1 0 0)"))).toBe(true);
    });
});

// The style palette's pills, whose Automatic text is measured with the tones above.
describe("style pill colors", () => {
    const names = styleColors(loaded.themes.light);
    const measured = (theme, name) => measure({themes: {[name]: theme}, fills: loaded.fills});
    const hue = (theme, name) => color(substitute(`var(--style-${name})`, theme)).h;

    it("measures every solid and soft fill of the palette in every theme", () => {
        expect(names).toHaveLength(20);
        for (const [themeName, theme] of Object.entries(loaded.themes)) {
            const labels = measured(theme, themeName).map((result) => result.label);
            for (const name of names) {
                expect(labels).toContain(`--style-${name}-content on --style-${name}-solid in ${themeName}`);
                expect(labels).toContain(`soft pill text on --style-${name}-fill in ${themeName}`);
                expect(labels).toContain(`--style-${name}-text on a row in ${themeName}`);
                expect(labels).toContain(`--style-${name}-text-hover on a hovered row in ${themeName}`);
                expect(labels).toContain(`--style-${name}-text-selected on a selected row in ${themeName}`);
                expect(labels).toContain(`--style-${name}-text-selected-hover on a hovered selected row in ${themeName}`);
            }
        }
    });

    it("measures every color a style can name as an icon on a selected row, at rest and under the pointer", () => {
        for (const [themeName, theme] of Object.entries(loaded.themes)) {
            const labels = measured(theme, themeName).map((result) => result.label).filter((label) => label.includes("-icon-selected on a "));
            expect(labels).toHaveLength((20 + STORED_THEME_COLORS.length) * 2);
            expect(labels).toContain(`--style-amber-icon-selected on a hovered selected row in ${themeName}`);
            expect(labels).toContain(`--warning-icon-selected on a selected row in ${themeName}`);
        }
    });

    it("fails an icon shade too pale for the selected wash, and one that leaves sRGB", () => {
        const theme = {...loaded.themes.light, "--style-amber-icon-selected": "var(--style-amber)", "--style-teal-icon-selected": "oklch(0.578 0.2 186)"};
        const failing = measured(theme, "light").filter((result) => result.value < result.floor).map((result) => result.label);

        expect(failing).toContain("--style-amber-icon-selected on a selected row in light");
        expect(gamut({themes: {light: theme}}).filter((result) => !result.inside).map((result) => result.label)).toEqual(["--style-teal-icon-selected in light"]);
    });

    it("holds text on a tinted column in every state of every theme", () => {
        for (const [name, theme] of Object.entries(loaded.themes)) {
            const tinted = measured(theme, name).filter((result) => / column in /.test(result.label)).map((result) => result.label);

            expect(tinted).toHaveLength(20 * 12);
            expect(tinted).toContain(`--style-red-text-highlight-hover on a hovered row in a highlighted column in ${name}`);
            expect(tinted).toContain(`--style-red-text-selected on a hovered row in a result column in ${name}`);
        }
    });

    it("measures the shade the canvas draws in each state", () => {
        expect(TEXT_STATES).toEqual(DRAWN_STATES);
        const grounds = rowGrounds((value) => color(substitute(value, loaded.themes.light)));
        const tints = [{}, {highlight: true}, {results: true}, {highlight: true, results: true}];
        const states = [[false, false], [false, true], [true, false], [true, true]].flatMap(([selected, hovered]) => tints.map((tint) => textState(selected, hovered, tint)));

        expect(grounds.map((ground) => ground.state)).toEqual(states);
    });

    it("accepts no text color on a row but the dark themes' black", () => {
        const lowered = (theme, name) => measured(theme, name)
            .filter((result) => /-text(?:-[a-z-]+)? on a /.test(result.label) && !result.label.includes("-icon-selected ") && result.floor !== MINIMUM)
            .map((result) => result.label.replace(/ in (?:dark|auto, dark system)$/, ""));
        const black = ["-text on a row", "-text-hover on a hovered row", "-text-selected on a selected row", "-text-selected-hover on a hovered selected row"];

        expect(lowered(loaded.themes.light, "light")).toEqual([]);
        for (const name of ["dark", "auto, dark system"]) {
            const labels = lowered(loaded.themes[name], name);
            expect(labels.filter((label) => !/ column$/.test(label))).toEqual(black.map((label) => "--style-black" + label));
            expect(labels.every((label) => label.startsWith("--style-black-text"))).toBe(true);
            // A highlighted column's black is held as a row's is, at 3 to 1.
            const floors = measured(loaded.themes[name], name).filter((result) => /^--style-black-text-highlight/.test(result.label)).map((result) => result.floor);
            expect(new Set(floors)).toEqual(new Set([ICON_MINIMUM]));
        }
    });

    it("draws white text on every solid pill of the light theme", () => {
        for (const name of names) {
            expect(loaded.themes.light[`--style-${name}-content`], name).toBe("var(--white)");
        }
    });

    it("lowers the floor for the bright solids of the light theme alone", () => {
        const floors = (theme, name) => measured(theme, name)
            .filter((result) => /^--style-[a-z]+-content on /.test(result.label) && result.floor !== MINIMUM)
            .map((result) => [/^--style-([a-z]+)/.exec(result.label)[1], result.floor]);

        expect(Object.fromEntries(floors(loaded.themes.light, "light")))
            .toEqual(Object.fromEntries(BRIGHT_SOLIDS.map((name) => [name, BRIGHT_SOLID_MINIMUM])));
        expect(floors(loaded.themes.dark, "dark")).toEqual([]);
    });

    it("fails a solid fill too light for its text, a soft fill too deep, and white too faint on a row", () => {
        const theme = {
            ...loaded.themes.light,
            "--style-red-solid": "oklch(0.7 0.18 21)",
            "--style-soft-fill-l": "0.5",
            "--style-white": "oklch(0.83 0 0)",
            "--style-amber-text": "var(--style-amber)",
            "--style-blue-text-hover": "var(--style-blue-text)",
            "--style-pink-text-selected": "var(--style-pink-text-hover)",
            "--style-lime-text-selected-hover": "var(--style-lime-text-hover)",
        };
        const failing = measured(theme, "light").filter((result) => result.value < result.floor).map((result) => result.label);

        expect(failing).toContain("--style-red-content on --style-red-solid in light");
        expect(failing).toContain("soft pill text on a fill of hue 0 and chroma 0 in light");
        expect(failing).toContain("--style-white on a row in light");
        expect(failing).toContain("--style-amber-text on a row in light");
        expect(failing).toContain("--style-blue-text-hover on a hovered row in light");
        expect(failing).toContain("--style-pink-text-selected on a selected row in light");
        expect(failing).toContain("--style-lime-text-selected-hover on a hovered selected row in light");
    });

    it("finds a light text color that leaves sRGB, and leaves a dark one that is the palette's own", () => {
        const outside = (theme, name) => gamut({themes: {[name]: theme}}).filter((result) => !result.inside).map((result) => result.label);

        expect(outside({...loaded.themes.light, "--style-teal-text": "oklch(0.514 0.14 185)"}, "light")).toEqual(["--style-teal-text in light"]);
        expect(outside({...loaded.themes.light, "--style-teal-text-selected": "oklch(0.514 0.14 185)"}, "light")).toEqual(["--style-teal-text-selected in light"]);
        expect(outside(loaded.themes.dark, "dark")).toEqual([]);
        expect(outside({...loaded.themes.dark, "--style-red-text-highlight": "oklch(0.8 0.18 22.4)"}, "dark")).toEqual(["--style-red-text-highlight in dark"]);
        for (const name of names) {
            expect(loaded.themes.dark[`--style-${name}-text`], name).toBe(`var(--style-${name})`);
            for (const state of ["-hover", "-selected", "-selected-hover"]) {
                expect(loaded.themes.dark[`--style-${name}-text${state}`], name).toBe(`var(--style-${name}-text)`);
            }
            // In light a highlighted column is one state on, as the canvas drew it before it had shades of its own.
            expect(["", "-hover", "-selected", "-selected-hover"].map((state) => loaded.themes.light[`--style-${name}-text-highlight${state}`]))
                .toEqual(["-hover", "-selected", "-selected-hover", "-selected-hover"].map((state) => `var(--style-${name}-text${state})`));
        }
    });

    it("keeps the dark theme's text colors apart from each other in a highlighted column", () => {
        const point = ({l, c, h}) => [l, c * Math.cos(h * Math.PI / 180), c * Math.sin(h * Math.PI / 180)];
        for (const state of TEXT_STATES.slice(4)) {
            const text = (name) => color(substitute(`var(--style-${name}-text${state})`, loaded.themes.dark));
            for (const [index, name] of names.entries()) {
                for (const other of names.slice(index + 1)) {
                    expect(Math.hypot(...point(text(name)).map((value, axis) => value - point(text(other))[axis])), `${name} and ${other}${state}`).toBeGreaterThan(0.0395);
                }
            }
        }
    });

    it("keeps the light theme's text colors apart from each other, and teal at the brand's hue", () => {
        const point = ({l, c, h}) => [l, c * Math.cos(h * Math.PI / 180), c * Math.sin(h * Math.PI / 180)];
        for (const state of TEXT_STATES) {
            const text = (name) => color(substitute(`var(--style-${name}-text${state})`, loaded.themes.light));
            // A state's shades are deep, where the colors lie closer together.
            const apart = state === "" ? 0.048 : 0.04;
            for (const [index, name] of names.entries()) {
                for (const other of names.slice(index + 1)) {
                    expect(Math.hypot(...point(text(name)).map((value, axis) => value - point(text(other))[axis])), `${name} and ${other}${state}`).toBeGreaterThan(apart);
                }
            }
            expect(text("teal").h).toBe(185);
            expect(text("teal").h - text("green").h).toBeGreaterThan(30);
        }
    });

    it("reads along every scale a template colors a number with", () => {
        const folder = path.join(ROOT, "web/assets/templates/style");
        let scales = 0;
        for (const file of fs.readdirSync(folder)) {
            for (const {decoration: {display}} of JSON.parse(fs.readFileSync(path.join(folder, file), "utf8")).config.styles) {
                if (display?.as !== "value" || display.on === "pill" || !display.scale) {
                    continue;
                }
                scales++;
                for (const [themeName, theme] of Object.entries(loaded.themes)) {
                    const grounds = rowGrounds((value) => color(substitute(value, theme)));
                    for (const {name: where, state, ground} of grounds) {
                        const stop = (name) => `var(--${name}-text${TEXT_STATES[state]})`;
                        display.scale.slice(1).forEach((upper, index) => {
                            for (let share = 0; share <= 100; share += 2) {
                                const mix = `color-mix(in oklch, ${stop(upper)} ${share}%, ${stop(display.scale[index])})`;
                                expect(ratio(srgb(color(substitute(mix, theme))), ground), `${file} ${mix} on a ${where} in ${themeName}`).toBeGreaterThanOrEqual(MINIMUM);
                            }
                        });
                    }
                }
            }
        }
        expect(scales).toBeGreaterThan(3);
    });

    it("keeps purple apart from violet, and each from its other neighbor, in every theme", () => {
        for (const [themeName, theme] of Object.entries(loaded.themes)) {
            const [indigo, purple, violet, pink] = ["indigo", "purple", "violet", "pink"].map((name) => hue(theme, name));
            expect(purple - indigo, themeName).toBeGreaterThan(15);
            expect(violet - purple, themeName).toBeGreaterThan(30);
            expect(pink - violet, themeName).toBeGreaterThan(15);
        }
    });

    it("gives the auto theme's dark half the dark theme's palette", () => {
        const palette = (theme) => Object.entries(theme).filter(([name]) => /^--(style|title-tag)-/.test(name)).sort();

        expect(palette(loaded.themes["auto, dark system"])).toEqual(palette(loaded.themes.dark));
    });
});

// The Colorful title tag, whose fill is a hint of its color. The owner chose the fills.
describe("Colorful title tag colors", () => {
    const names = styleColors(loaded.themes.light);
    const paint = (themeName, name) => tagPaint(loaded.themes[themeName], loaded.tags, `var(--style-${name})`, `var(--title-tag-${name}-fill)`);
    const rounded = ({l, c, h}) => [Number(l.toFixed(3)), Number(c.toFixed(3)), h];

    it("holds the label and the icon of every palette color and of the HEX colors, on a page and on the header band", () => {
        const results = measureTags(loaded);

        expect(names).toHaveLength(20);
        expect(results).toHaveLength(3 * (20 + 216) * 4);
        expect(results.filter((result) => !(result.value >= result.floor)).map((result) => result.label)).toEqual([]);
        for (const [label, floor] of [["red title tag text on the header band in light", MINIMUM], ["#ffff00 title tag icon in dark", ICON_MINIMUM]]) {
            expect(results.find((result) => result.label === label)?.floor, label).toBe(floor);
        }
    });

    it("draws the fills the owner chose", () => {
        expect(["red", "orange", "blue"].map((name) => rounded(paint("light", name).fill)))
            .toEqual([[0.945, 0.027, 21.16], [0.945, 0.032, 55.97], [0.945, 0.026, 253.88]]);
        expect(["red", "orange", "blue"].map((name) => rounded(paint("light", name).band)))
            .toEqual([[0.925, 0.037, 21.16], [0.925, 0.044, 55.97], [0.925, 0.036, 253.88]]);
        expect(["red", "orange", "blue"].map((name) => rounded(paint("dark", name).fill)))
            .toEqual([[0.345, 0.038, 22.4], [0.345, 0.036, 57.64], [0.345, 0.032, 255.23]]);
    });

    it("draws the icon at one lightness, with a share of its color's own chroma", () => {
        expect(rounded(paint("light", "red").icon)).toEqual([0.56, 0.198, 21.16]);
        expect(rounded(paint("dark", "red").icon)).toEqual([0.8, 0.153, 22.4]);
    });

    it("keeps the header band's tags deeper than the others in light, and the same in dark", () => {
        for (const name of names) {
            const light = paint("light", name);
            expect(light.fill.l - light.band.l, name).toBeCloseTo(0.02, 5);
            for (const dark of ["dark", "auto, dark system"]) {
                expect(paint(dark, name).band, name).toEqual(paint(dark, name).fill);
            }
        }
    });

    it("gives every fill one lightness, but for the three light ones that would look olive or brown", () => {
        const lifted = names.filter((name) => paint("light", name).fill.l !== 0.945);

        expect(lifted.sort()).toEqual(["amber", "lime", "yellow"]);
        expect(lifted.every((name) => paint("light", name).fill.l > 0.945 && paint("light", name).fill.l <= 0.965)).toBe(true);
        expect(new Set(names.map((name) => paint("dark", name).fill.l))).toEqual(new Set([0.345]));
    });

    it("lifts a HEX color near yellow as the palette's yellow is lifted, and no other, in light alone", () => {
        const fill = (themeName, c, h) => tagPaint(loaded.themes[themeName], loaded.tags, `oklch(0.8 ${c} ${h})`, loaded.tags.fill).fill;

        expect(rounded(fill("light", 0.2, 105))).toEqual([0.965, 0.05, 105]);
        for (const name of ["orange", "amber", "lime", "green"]) {
            const own = paint("light", name).fill;
            const derived = fill("light", 0.2, own.h);
            expect(Math.abs(derived.l - own.l), name).toBeLessThan(0.002);
            expect(Math.abs(derived.c - own.c), name).toBeLessThan(0.006);
        }
        for (const h of [0, 21, 55, 155, 254, 285, 355]) {
            expect(rounded(fill("light", 0.2, h))).toEqual([0.945, 0.03, h]);
        }
        expect(rounded(fill("light", 0.01, 105))).toEqual([0.965, 0.01, 105]);
        expect(rounded(fill("dark", 0.2, 105))).toEqual([0.345, 0.038, 105]);
    });

    it("keeps the fills inside sRGB, on the header band too", () => {
        const results = gamut(loaded).filter((result) => result.label.startsWith("--title-tag-"));

        expect(results).toHaveLength(3 * 20 * 2);
        expect(results.filter((result) => !result.inside)).toEqual([]);
    });

    it("fails a fill too deep for its label and an icon too pale for its fill", () => {
        const theme = {...loaded.themes.light, "--title-tag-red-fill": "oklch(0.5 0.1 21)", "--title-tag-icon-l": "0.7", "--title-tag-fill-l": "0.5"};
        const failing = measureTags({themes: {light: theme}, tags: loaded.tags}).filter((result) => result.value < result.floor).map((result) => result.label);

        expect(failing).toContain("red title tag text in light");
        expect(failing).toContain("red title tag text on the header band in light");
        expect(failing).toContain("blue title tag icon in light");
        expect(failing).toContain("#ff0000 title tag text in light");
    });

    it("draws the wand of an automatic tag in the label's color at half strength", () => {
        expect(fs.readFileSync(path.join(ROOT, "web/assets/css/app/tag-chip.css"), "utf8")).toMatch(/\.title-tag-chip > \.title-tag-chip-auto \{\s*color: color-mix\(in srgb, currentcolor 50%, transparent\);/);
    });

    it("shares no fill with a Soft pill", () => {
        for (const name of names) {
            expect(colorFillCssValue(`style-${name}`)).toBe(`var(--title-tag-${name}-fill)`);
            expect(fillCssValue(`style-${name}`, true)).toBe(`var(--style-${name}-fill)`);
        }
        expect(fillCssValue("#ff8800", true)).not.toContain("--title-tag-");
    });
});
