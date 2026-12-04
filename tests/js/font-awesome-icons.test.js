/**
 * Tests the generated Font Awesome catalog and its curated user-facing sets.
 *
 * Mirrors: web/assets/js/app/font-awesome-icons.js
 */

import {describe, expect, it} from "vitest";
import {FONT_AWESOME_SOLID_CATALOG} from "app/font-awesome-solid-catalog";
import {
    FONT_AWESOME_QUICK_ICONS,
    FONT_AWESOME_RECOMMENDED,
    isFontAwesomeSolidIcon,
    searchFontAwesomeIcons,
} from "app/font-awesome-icons";

describe("Font Awesome solid catalog", () => {
    it("matches the bundled catalog size and includes aliases", () => {
        expect(FONT_AWESOME_SOLID_CATALOG).toHaveLength(1389);
        const acceptedNames = FONT_AWESOME_SOLID_CATALOG.flatMap((entry) => [entry.name, ...entry.aliases]);
        expect(acceptedNames).toHaveLength(1950);
        expect(new Set(acceptedNames).size).toBe(acceptedNames.length);
        expect(isFontAwesomeSolidIcon("fa-magnifying-glass")).toBe(true);
        expect(isFontAwesomeSolidIcon("fa-search")).toBe(true);
    });

    it("rejects malformed, branded, and missing icon names", () => {
        expect(isFontAwesomeSolidIcon("fab-github")).toBe(false);
        expect(isFontAwesomeSolidIcon("fa-github")).toBe(false);
        expect(isFontAwesomeSolidIcon("fa-Folder")).toBe(false);
        expect(isFontAwesomeSolidIcon("fa-folder--open")).toBe(false);
        expect(isFontAwesomeSolidIcon("solar-folder-bold")).toBe(false);
    });

    it("ranks canonical prefix matches ahead of alias and substring matches", () => {
        const matches = searchFontAwesomeIcons("folder", 20);
        expect(matches[0].name.startsWith("fa-folder")).toBe(true);
        expect(matches.some((match) => match.name.includes("folder-open") || match.aliases.includes("fa-folder-open"))).toBe(true);
        expect(searchFontAwesomeIcons("magnifying glass", 5)[0].name).toBe("fa-magnifying-glass");
        expect(searchFontAwesomeIcons("search", 5)[0].name).toBe("fa-magnifying-glass");
    });

    it("never exposes deprecated aliases as empty-search choices", () => {
        const names = searchFontAwesomeIcons("", 2_000).map((match) => match.name);
        expect(names).not.toContain("fa-zap");
        expect(names).not.toContain("fa-search");
        expect(names).not.toContain("fa-sign-out");
    });

    it("retains the longest valid bundled class", () => {
        const names = FONT_AWESOME_SOLID_CATALOG.flatMap((entry) => [entry.name, ...entry.aliases]);
        const longest = names.reduce((current, name) => name.length > current.length ? name : current, "");
        expect(longest).toBe("fa-hands-american-sign-language-interpreting");
        expect(longest.length).toBe(44);
    });
});

describe("curated Font Awesome choices", () => {
    it("provides 96 categorized Recommended icons that all render locally", () => {
        expect(FONT_AWESOME_RECOMMENDED).toHaveLength(96);
        expect(new Set(FONT_AWESOME_RECOMMENDED.map((choice) => choice.name)).size).toBe(96);
        for (const choice of FONT_AWESOME_RECOMMENDED) {
            expect(isFontAwesomeSolidIcon(choice.name), choice.name).toBe(true);
            expect(choice.label).not.toBe("");
            expect(choice.keywords).not.toBe("");
            expect(choice.category).not.toBe("");
        }
    });

    it("keeps all 18 immediate choices inside Recommended", () => {
        expect(FONT_AWESOME_QUICK_ICONS).toHaveLength(18);
        const recommended = new Set(FONT_AWESOME_RECOMMENDED.map((choice) => choice.name));
        for (const choice of FONT_AWESOME_QUICK_ICONS) {
            expect(recommended.has(choice.name), choice.name).toBe(true);
        }
    });
});
