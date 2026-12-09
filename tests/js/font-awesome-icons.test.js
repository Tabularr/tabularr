/**
 * Tests the generated Font Awesome catalog, its curated user-facing sets, and the words every
 * icon picker tab searches by.
 *
 * Mirrors: web/assets/js/app/font-awesome-icons.js
 */

import {describe, expect, it} from "vitest";
import {FONT_AWESOME_SOLID_CATALOG} from "app/font-awesome-solid-catalog";
import {
    FONT_AWESOME_QUICK_ICONS,
    FONT_AWESOME_RECOMMENDED,
    ICON_SEARCH_NO_MATCH,
    ICON_SEARCH_SYNONYMS,
    iconSearchFields,
    iconSearchRank,
    iconSearchSynonyms,
    iconSearchWords,
    isFontAwesomeSolidIcon,
    searchFontAwesomeIcons,
    searchIconsByWords,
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

describe("shared icon synonyms", () => {
    it("keeps each key and synonym one lowercase word, never the key itself", () => {
        for (const [word, synonyms] of Object.entries(ICON_SEARCH_SYNONYMS)) {
            expect(word).toMatch(/^[a-z]+$/);
            expect(synonyms.length, word).toBeGreaterThan(0);
            for (const synonym of synonyms) {
                expect(synonym, word).toMatch(/^[a-z]+$/);
                expect(synonym, word).not.toBe(word);
            }
            expect(new Set(synonyms).size, word).toBe(synonyms.length);
        }
    });

    it("sends the words from the owner's example to the icons that show them", () => {
        expect(ICON_SEARCH_SYNONYMS.block.slice(0, 4)).toEqual(["cube", "square", "ban", "stop"]);
        expect(ICON_SEARCH_SYNONYMS.film.slice(0, 3)).toEqual(["movie", "video", "clapperboard"]);
    });

    it("finds the synonyms of a plural through its singular", () => {
        expect(iconSearchSynonyms("Films")).toBe(ICON_SEARCH_SYNONYMS.film);
        expect(iconSearchSynonyms("boxes")).toEqual([]);
        expect(iconSearchSynonyms("nothing-like-it")).toEqual([]);
    });
});

describe("iconSearchRank()", () => {
    const film = iconSearchFields(["fa-film"], ["cinema", "movie", "film frames"]);
    const photoFilm = iconSearchFields(["fa-photo-film", "fa-photo-video"], ["album", "movie"]);
    const clapperboard = iconSearchFields(["fa-clapperboard"], ["film", "movie", "director"]);
    const ticket = iconSearchFields(["fa-ticket"], ["admission", "movie"]);
    const filmstrip = iconSearchFields(["fa-microfilm"], []);

    it("ranks a name, then a word of a name, then an own word, then a synonym, then a part of a word", () => {
        const ranks = [film, photoFilm, clapperboard, ticket, filmstrip].map((fields) => iconSearchRank("film", fields));
        expect(ranks).toEqual([...ranks].sort((left, right) => left - right));
        expect(new Set(ranks).size).toBe(5);
    });

    it("ranks a whole word ahead of the start of a longer one", () => {
        const personalComputer = iconSearchFields(["personal computer"], ["laptop"]);
        const bust = iconSearchFields(["user"], ["person", "profile"]);
        expect(iconSearchRank("person", bust)).toBeLessThan(iconSearchRank("person", personalComputer));
    });

    it("needs every typed word, and ranks by the weakest", () => {
        expect(iconSearchRank("film movie", film)).toBeGreaterThan(iconSearchRank("film", film));
        expect(iconSearchRank("film banana", film)).toBe(ICON_SEARCH_NO_MATCH);
        expect(iconSearchRank("photo film", photoFilm)).toBe(0);
    });

    it("treats a plural as its word", () => {
        expect(iconSearchRank("films", film)).toBe(iconSearchRank("film", photoFilm));
        expect(iconSearchRank("tickets", ticket)).toBeLessThan(iconSearchRank("film", ticket));
    });

    it("splits words at spaces, hyphens, and punctuation", () => {
        expect(iconSearchWords("Photo-Film, o’clock")).toEqual(["photo", "film", "o", "clock"]);
    });
});

describe("searchIconsByWords()", () => {
    it("returns the matches closest first and keeps the given order within a rank", () => {
        const icons = [
            {id: "ticket", fields: iconSearchFields(["ticket"], ["movie"])},
            {id: "video", fields: iconSearchFields(["video"], ["film"])},
            {id: "camera", fields: iconSearchFields(["camera"], ["film"])},
            {id: "film", fields: iconSearchFields(["film"], [])},
            {id: "house", fields: iconSearchFields(["house"], ["home"])},
        ];
        expect(searchIconsByWords(icons, "film", (icon) => icon.fields).map((icon) => icon.id))
            .toEqual(["film", "video", "camera", "ticket"]);
    });
});
