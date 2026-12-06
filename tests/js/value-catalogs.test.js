/**
 * Mirrors: web/assets/js/app/value-catalogs.js
 */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {
    catalogEntryFor,
    clearValueCatalogCache,
    forgetValueCatalog,
    libraryGroups,
    loadedValueCatalog,
    matchRank,
    memberGroups,
    onValueCatalogLoaded,
    prefetchValueCatalogs,
    shownCode,
    suggestionGroups,
} from "app/value-catalogs";

const LANGUAGES = {
    entries: [
        {value: "en", label: "English", aliases: ["eng"]},
        {value: "de", label: "German", aliases: ["ger", "deu", "Deutsch"]},
        {value: "es", label: "Spanish", aliases: ["spa"]},
        {value: "fr", label: "French", aliases: ["fre", "fra"]},
        {value: "ja", label: "Japanese", aliases: ["jpn"]},
    ],
    library: ["ja", "en", "yue"],
};

const values = (groups) => groups.map((group) => [group.heading, group.items.map((item) => item.value)]);

/** @param {Record<string, *>} catalogs */
function answer(catalogs) {
    return vi.fn(async () => ({ok: true, json: async () => ({catalogs})}));
}

beforeEach(() => {
    clearValueCatalogCache();
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe("prefetchValueCatalogs", () => {
    it("fetches several catalogs in one request and keeps them for the page", async () => {
        const fetchMock = answer({"subtitle-language": LANGUAGES, connection: {entries: [{value: "3", label: "Sonarr"}], library: null}});
        vi.stubGlobal("fetch", fetchMock);

        await prefetchValueCatalogs(["subtitle-language", "connection"]);
        await prefetchValueCatalogs(["connection"]);

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0][0]).toBe("/ui/value-catalogs?ids=subtitle-language,connection");
        expect(loadedValueCatalog("subtitle-language")?.library).toEqual(["ja", "en", "yue"]);
        expect(loadedValueCatalog("connection")).toEqual({entries: [{value: "3", label: "Sonarr", aliases: []}], library: null, groups: []});
    });

    it("forgets a catalog that failed, so the next call fetches it again", async () => {
        vi.spyOn(console, "warn").mockImplementation(() => {});
        const fetchMock = vi.fn()
            .mockResolvedValueOnce({ok: false, status: 500, json: async () => ({})})
            .mockResolvedValueOnce({ok: true, json: async () => ({catalogs: {language: LANGUAGES}})});
        vi.stubGlobal("fetch", fetchMock);

        await prefetchValueCatalogs(["language"]);
        expect(loadedValueCatalog("language")).toBeNull();

        await prefetchValueCatalogs(["language"]);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(loadedValueCatalog("language")?.entries).toHaveLength(5);
    });

    it("tells a listener each time its catalog lands, and stops once told to", async () => {
        vi.stubGlobal("fetch", answer({language: LANGUAGES, connection: {entries: [], library: null}}));
        const listener = vi.fn();
        const stop = onValueCatalogLoaded("language", listener);

        await prefetchValueCatalogs(["connection"]);
        expect(listener).not.toHaveBeenCalled();
        await prefetchValueCatalogs(["language"]);
        expect(listener).toHaveBeenCalledTimes(1);
        expect(listener.mock.calls[0][0].library).toEqual(["ja", "en", "yue"]);

        forgetValueCatalog("language");
        await prefetchValueCatalogs(["language"]);
        expect(listener).toHaveBeenCalledTimes(2);

        stop();
        forgetValueCatalog("language");
        await prefetchValueCatalogs(["language"]);
        expect(listener).toHaveBeenCalledTimes(2);
    });

    it("keeps hideValues for a catalog whose values are ids", async () => {
        vi.stubGlobal("fetch", answer({connection: {entries: [{value: "3", label: "Sonarr"}], library: null, hideValues: true}, language: LANGUAGES}));
        await prefetchValueCatalogs(["connection", "language"]);

        expect(loadedValueCatalog("connection")?.hideValues).toBe(true);
        expect(loadedValueCatalog("language")).not.toHaveProperty("hideValues");
    });

    it("drops a catalog the answer leaves out", async () => {
        vi.stubGlobal("fetch", answer({}));
        await prefetchValueCatalogs(["missing"]);
        expect(loadedValueCatalog("missing")).toBeNull();
    });
});

describe("suggestionGroups", () => {
    it("lists the library's values by name, then the rest of the list by name", () => {
        expect(values(suggestionGroups(LANGUAGES, [], "", true))).toEqual([
            ["In the Library", ["en", "ja", "yue"]],
            ["Not in the Library", ["fr", "de", "es"]],
        ]);
    });

    it("shows only the library's values, with no heading, while the checkbox is clear", () => {
        expect(values(suggestionGroups(LANGUAGES, [], "", false))).toEqual([["", ["en", "ja", "yue"]]]);
    });

    it("shows one list by name with no heading when the catalog has no library source", () => {
        const catalog = {entries: LANGUAGES.entries, library: null};
        expect(values(suggestionGroups(catalog, [], "", false))).toEqual([["", ["en", "fr", "de", "ja", "es"]]]);
    });

    it("names a catalog value with its code and shows a library value outside the list as it is", () => {
        const [library] = suggestionGroups(LANGUAGES, [], "", true);
        expect(library.items).toEqual([
            {value: "en", label: "English", code: "en"},
            {value: "ja", label: "Japanese", code: "ja"},
            {value: "yue", label: "yue", code: ""},
        ]);
    });

    it("leaves out values already chosen, compared case-insensitively", () => {
        expect(values(suggestionGroups(LANGUAGES, ["EN", "Fr"], "", true))).toEqual([
            ["In the Library", ["ja", "yue"]],
            ["Not in the Library", ["de", "es"]],
        ]);
    });

    it("finds an entry by its value, its name or an alias", () => {
        expect(values(suggestionGroups(LANGUAGES, [], "deutsch", true))).toEqual([["Not in the Library", ["de"]]]);
        expect(values(suggestionGroups(LANGUAGES, [], "jpn", true))).toEqual([["In the Library", ["ja"]]]);
    });

    it("puts a strong match of the query first in its group", () => {
        expect(values(suggestionGroups(LANGUAGES, [], "fr", true))).toEqual([["Not in the Library", ["fr"]]]);
        expect(values(suggestionGroups(LANGUAGES, [], "e", true))).toEqual([
            ["In the Library", ["en", "ja", "yue"]],
            ["Not in the Library", ["fr", "de", "es"]],
        ]);
    });

    it("puts an exact value or alias before a name that starts with the query", () => {
        const catalog = {entries: [{value: "sv", label: "Swedish", aliases: ["swe"]}, {value: "sw", label: "Swahili", aliases: ["swa"]}], library: null};
        expect(values(suggestionGroups(catalog, [], "sw", true))).toEqual([["", ["sw", "sv"]]]);
        expect(values(suggestionGroups(catalog, [], "swe", true))).toEqual([["", ["sv"]]]);
    });

    it("lists every row of both groups, so a large library leaves the second group in view", () => {
        const entries = Array.from({length: 130}, (_, index) => ({value: `v${String(index).padStart(3, "0")}`, label: `Value ${String(index).padStart(3, "0")}`}));
        const groups = suggestionGroups({entries, library: entries.slice(0, 85).map((entry) => entry.value)}, [], "", true);
        expect(groups.map((group) => [group.heading, group.items.length])).toEqual([["In the Library", 85], ["Not in the Library", 45]]);
    });

    it("shows no code for a catalog that hides its values", () => {
        const catalog = {entries: [{value: "3", label: "Sonarr Main", aliases: []}], library: null, hideValues: true};
        expect(suggestionGroups(catalog, [], "", true)[0].items).toEqual([{value: "3", label: "Sonarr Main", code: ""}]);
    });
});

describe("libraryGroups", () => {
    const codes = (groups) => groups.map((group) => [group.heading, group.items.map((item) => `${item.label}|${item.code}`)]);

    it("names the host's values from the catalog and keeps their stored spelling", () => {
        const groups = libraryGroups(LANGUAGES, {items: [{value: "EN"}, {value: "en-PH"}]}, [], "", false);
        expect(codes(groups)).toEqual([["", ["English|EN", "en-PH|"]]]);
        expect(groups[0].items.map((item) => item.value)).toEqual(["EN", "en-PH"]);
    });

    it("adds the rest of the catalog under a heading, spelled by catalogValue", () => {
        const groups = libraryGroups(LANGUAGES, {items: [{value: "EN"}]}, [], "", true,
            (value) => (value === "es" ? null : value.toUpperCase()));
        expect(values(groups)).toEqual([
            ["In the Library", ["EN"]],
            ["Not in the Library", ["FR", "DE", "JA"]],
        ]);
    });

    it("shows a library with no catalog as one list under the heading the host gives", () => {
        const groups = libraryGroups(null, {items: [{value: "1GB"}, {value: "3", label: "Movies"}], heading: "Templates"}, [], "", true);
        expect(codes(groups)).toEqual([["Templates", ["1GB|", "Movies|"]]]);
    });

    // The Library Folder field: every folder by its path, with its library's name beside it.
    it("lists each library folder by its path with its library's name beside it, in the host's order", () => {
        const library = {items: [
            {value: "4", label: "/media/movies", detail: "Movies"},
            {value: "5", label: "/media/movies-hq", detail: "Movies"},
            {value: "9", label: "/media/kids", detail: "Kids Shows"},
        ]};
        expect(codes(libraryGroups(null, library, [], "", false, undefined, true))).toEqual([
            ["", ["/media/movies|Movies", "/media/movies-hq|Movies", "/media/kids|Kids Shows"]],
        ]);
    });

    it("finds a library folder by its path or by its library's name, never by its id", () => {
        const library = {items: [
            {value: "4", label: "/media/movies", detail: "Movies"},
            {value: "9", label: "/media/kids", detail: "Kids Shows"},
        ]};
        expect(values(libraryGroups(null, library, [], "kids sh", false, undefined, true))).toEqual([["", ["9"]]]);
        expect(values(libraryGroups(null, library, [], "/media/mov", false, undefined, true))).toEqual([["", ["4"]]]);
        expect(values(libraryGroups(null, library, [], "4", false, undefined, true))).toEqual([]);
        expect(values(libraryGroups(null, library, ["4"], "", false, undefined, true))).toEqual([["", ["9"]]]);
    });

    it("leaves out chosen values and finds the rest by name, alias or value", () => {
        const library = {items: [{value: "EN"}, {value: "DE"}]};
        expect(values(libraryGroups(LANGUAGES, library, ["en"], "", false))).toEqual([["", ["DE"]]]);
        expect(values(libraryGroups(LANGUAGES, library, [], "deutsch", false))).toEqual([["", ["DE"]]]);
        expect(values(libraryGroups(LANGUAGES, library, [], "ger", true))).toEqual([["In the Library", ["DE"]]]);
    });

    it("puts a strong match first and lists every row", () => {
        const many = {items: Array.from({length: 80}, (_, index) => ({value: `v${index}`}))};
        expect(libraryGroups(null, many, [], "", false)[0].items).toHaveLength(80);
        expect(values(libraryGroups(null, {items: [{value: "xab"}, {value: "ab"}]}, [], "ab", false))).toEqual([["", ["ab", "xab"]]]);
    });

    it("orders the host's values by name, a region after its base", () => {
        const library = {items: [{value: "JA"}, {value: "en-PH"}, {value: "DE"}, {value: "EN"}, {value: "ar-001"}]};
        expect(values(libraryGroups(LANGUAGES, library, [], "", false))).toEqual([["", ["ar-001", "EN", "en-PH", "DE", "JA"]]]);
        expect(values(libraryGroups(null, {items: [{value: "b"}, {value: "a", label: "Zed"}]}, [], "", false))).toEqual([["", ["b", "a"]]]);
    });
});

describe("catalogEntryFor, matchRank and shownCode", () => {
    it("find an entry by its value in any case", () => {
        expect(catalogEntryFor(LANGUAGES, "EN")?.label).toBe("English");
        expect(catalogEntryFor(LANGUAGES, "eng")).toBeNull();
        expect(catalogEntryFor(null, "en")).toBeNull();
    });

    it("rank an equal value or alias first, then a name prefix, then anything else", () => {
        const german = LANGUAGES.entries[1];
        expect(matchRank(german, "de")).toBe(0);
        expect(matchRank(german, "ger")).toBe(0);
        expect(matchRank(german, "germ")).toBe(1);
        expect(matchRank(german, "deut")).toBe(2);
        expect(matchRank(german, "man")).toBe(2);
        expect(matchRank(german, "")).toBe(2);
    });

    it("show the value as the code unless it equals the name or the catalog hides it", () => {
        expect(shownCode(LANGUAGES, "en", "English")).toBe("en");
        expect(shownCode(LANGUAGES, "mkv", "mkv")).toBe("");
        expect(shownCode({...LANGUAGES, hideValues: true}, "en", "English")).toBe("");
        expect(shownCode(null, "en", "English")).toBe("en");
    });
});

const EXTENSIONS = {
    entries: [
        {value: "@video", label: "@video", aliases: [], members: ["mkv", "mp4"], detail: "2 extensions"},
        {value: "@audio", label: "@audio", aliases: [], members: ["mka"], detail: "1 extension"},
        {value: "mkv", label: "mkv", aliases: ["video"]},
        {value: "mp4", label: "mp4", aliases: ["video"]},
        {value: "mka", label: "mka", aliases: ["audio"]},
    ],
    library: ["mkv"],
};

describe("group entries", () => {
    async function loadExtensions() {
        vi.stubGlobal("fetch", answer({extension: EXTENSIONS}));
        await prefetchValueCatalogs(["extension"]);
        return /** @type {import("app/value-catalogs").Catalog} */ (loadedValueCatalog("extension"));
    }

    it("are kept apart from the entries, so neither library group lists them", async () => {
        const catalog = await loadExtensions();

        expect(catalog.entries.map((entry) => entry.value)).toEqual(["mkv", "mp4", "mka"]);
        expect(catalog.groups?.map((entry) => entry.value)).toEqual(["@video", "@audio"]);
        expect(values(suggestionGroups(catalog, [], "", true))).toEqual([["In the Library", ["mkv"]], ["Not in the Library", ["mka", "mp4"]]]);
    });

    it("show under Groups with their detail and their members on hover, whatever the checkbox says", async () => {
        const catalog = await loadExtensions();

        expect(memberGroups(catalog, [], "")).toEqual([{heading: "Groups", items: [
            {value: "@video", label: "@video", code: "2 extensions", tooltip: "mkv, mp4"},
            {value: "@audio", label: "@audio", code: "1 extension", tooltip: "mka"},
        ]}]);
    });

    it("are the only rows an @ matches, and a chosen group is left out", async () => {
        const catalog = await loadExtensions();

        expect(values(memberGroups(catalog, ["@VIDEO"], "@"))).toEqual([["Groups", ["@audio"]]]);
        expect(values(suggestionGroups(catalog, [], "@", true))).toEqual([]);
        expect(memberGroups(catalog, [], "@x")).toEqual([]);
        expect(memberGroups(null, [], "")).toEqual([]);
    });

    it("are found by value, so a chosen group's token is named", async () => {
        const catalog = await loadExtensions();

        expect(catalogEntryFor(catalog, "@Audio")?.members).toEqual(["mka"]);
    });
});

describe("forgetValueCatalog", () => {
    it("drops one catalog, so the next request fetches it again and the others stay", async () => {
        const fetchMock = answer({extension: EXTENSIONS, "subtitle-language": LANGUAGES});
        vi.stubGlobal("fetch", fetchMock);
        await prefetchValueCatalogs(["extension", "subtitle-language"]);

        forgetValueCatalog("extension");

        expect(loadedValueCatalog("extension")).toBeNull();
        expect(loadedValueCatalog("subtitle-language")).not.toBeNull();
        await prefetchValueCatalogs(["extension", "subtitle-language"]);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(fetchMock.mock.calls[1][0]).toBe("/ui/value-catalogs?ids=extension");
    });
});
