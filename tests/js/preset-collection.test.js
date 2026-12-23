/**
 * Tests for preset-collection.js. One review for a whole collection, what Save All does with each preset,
 * and that it stops at the first save that fails.
 *
 * Mirrors: web/assets/js/app/preset-collection.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {closeCollectionReview, memberAction, openCollectionReview, saveCollectionReview} from "app/preset-collection";
import {appState} from "app/state";

const EVIL = '"><img src=x onerror=alert(1)>';

/** @param {string} kind @param {string} name @param {object} [extra] */
const member = (kind, name, extra = {}) => ({
    kind, entry: {id: "a1b2c3d4", name}, source: {id: "a1b2c3d4", author: "okapi-example", license: "CC BY 4.0", number: 3, changed: false},
    seal: "a-seal", fingerprint: "a-print", refused: "", made_with: "", maker: "", notes: [],
    config: kind === "column" ? [{key: "file.filename", enabled: true}] : kind === "filter" ? {rules: [], additional_files: ""} : {styles: []},
    words: {lead: `What ${name} does.`, lines: []}, saved: {state: "new", preset_id: "", preset_name: "", number: 0}, ...extra,
});

const REVIEW = {
    collection: {id: "c0ffee12", name: "A 4K HDR library", author: "okapi-example", description: "What I use.", number: 2, updated: ""},
    members: [
        member("filter", "Old Codecs in 4K"),
        member("style", "Cinema HDR", {saved: {state: "older", preset_id: "8", preset_name: "Cinema HDR", number: 2}}),
        member("style", "Colorblind Safe Codecs", {saved: {state: "same", preset_id: "9", preset_name: "Colorblind", number: 3}}),
        member("column", "Upgrade Hunting", {saved: {state: "older-changed", preset_id: "10", preset_name: "Upgrade Hunting", number: 1}}),
        member("filter", "Moods", {refused: "Rule 1 is on a field this version lacks.", config: [], words: null}),
    ],
};

let asked;
let failOn;

const settle = async () => {
    for (let i = 0; i < 5; i++) {
        await Promise.resolve();
        await new Promise((done) => setTimeout(done));
    }
};

beforeEach(() => {
    appState.csrfToken = "";
    appState.columnPresets = [{id: "10", name: "Upgrade Hunting"}];
    appState.filterPresets = [];
    appState.stylePresets = [{id: "8", name: "Cinema HDR"}];
    asked = [];
    failOn = "";
    vi.stubGlobal("fetch", vi.fn(async (url, init = {}) => {
        const form = init.body instanceof URLSearchParams || init.body instanceof FormData ? Object.fromEntries(init.body) : Object.fromEntries(new URLSearchParams(String(init.body || "")));
        asked.push({url: String(url), form});
        const fails = failOn !== "" && String(url).includes(failOn);
        const body = fails ? {ok: false, error: "The disk is full."} : {ok: true, data: {saved_preset_id: "20", presets: []}};
        return {ok: !fails, status: fails ? 500 : 200, headers: {get: () => "application/json"}, json: async () => body, text: async () => JSON.stringify(body)};
    }));
});

afterEach(() => {
    closeCollectionReview();
    vi.unstubAllGlobals();
    document.body.replaceChildren();
});

const said = () => document.querySelector(".modal-backdrop").textContent.replace(/ /g, " ");
const saves = () => asked.filter((request) => request.url.includes("-presets/save"));

describe("a collection's review", () => {
    it("says what Save All does with each preset", () => {
        expect(REVIEW.members.map(memberAction)).toEqual(["new", "update", "skip", "new", "skip"]);
        expect(memberAction(member("style", "x", {seal: "", saved: {state: "older", preset_id: "8", preset_name: "x", number: 1}}))).toBe("new");
    });

    it("lists every preset by kind, with what is saved of each here, and asks nothing", () => {
        openCollectionReview(REVIEW, "link");

        expect(said()).toContain("A 4K HDR library");
        expect(said()).toContain("5 presets, by okapi-example, version 2");
    });

    it("names no version for a collection the website gives none", () => {
        openCollectionReview({...REVIEW, collection: {...REVIEW.collection, number: 0}}, "link");

        expect(said()).toContain("5 presets, by okapi-example");
        expect(said()).not.toMatch(/version 0|version 1|okapi-example, version/u);
    });

    it("keeps the kinds and states of what is saved here", () => {
        openCollectionReview(REVIEW, "link");

        expect([...document.querySelectorAll(".modal-backdrop h4")].map((heading) => heading.textContent)).toEqual(["Styles (2)", "Filters (2)", "Column presets (1)"]);
        expect(said()).toContain("Updates your “\u2068Cinema HDR\u2069” from version 2 to version 3.");
        expect(said()).toContain("Already saved as “\u2068Colorblind\u2069”.");
        expect(said()).toContain("Newer than your “\u2068Upgrade Hunting\u2069”, which you changed, so it is saved beside it.");
        expect(said()).toContain("Not saved: Rule 1 is on a field this version lacks.");
        expect(document.getElementById("preset-collection-save").textContent).toBe("Save All");
        expect(asked).toEqual([]);
    });

    it("saves the new ones, updates the one that is older, and leaves the rest", async () => {
        openCollectionReview(REVIEW, "link");
        await saveCollectionReview();
        await settle();

        expect(saves().map((request) => [request.url, request.form.preset_id, request.form.name, request.form.source_update])).toEqual([
            ["/ui/media/style-presets/save", "8", "Cinema HDR", "1"],
            ["/ui/media/filter-presets/save", "", "Old Codecs in 4K", undefined],
            ["/ui/media/column-presets/save", "", "Upgrade Hunting (1)", undefined],
        ]);
        expect(saves().every((request) => request.form.source_seal === "a-seal")).toBe(true);
        expect(asked.filter((request) => request.url.includes("online/saved"))).toHaveLength(3);
        expect(document.querySelector(".modal-backdrop")).toBeNull();
    });

    it("stops at the first save that fails, and says how far it got", async () => {
        failOn = "filter-presets/save";
        openCollectionReview(REVIEW, "link");
        await saveCollectionReview();

        expect(saves()).toHaveLength(2);
        expect(said()).toContain("Saved 1 of 3. The disk is full.");
        expect(document.getElementById("preset-collection-save").disabled).toBe(false);
    });

    it("saves only what is left when Save All is pressed again after a failure", async () => {
        failOn = "filter-presets/save";
        openCollectionReview(REVIEW, "link");
        await saveCollectionReview();
        failOn = "";
        await saveCollectionReview();
        await settle();

        expect(saves().map((request) => [request.url, request.form.preset_id])).toEqual([
            ["/ui/media/style-presets/save", "8"],
            ["/ui/media/filter-presets/save", ""],
            ["/ui/media/filter-presets/save", ""],
            ["/ui/media/column-presets/save", ""],
        ]);
        expect(asked.filter((request) => request.url.includes("online/saved"))).toHaveLength(3);
    });

    it("shows a preset saved before a failure as saved", async () => {
        failOn = "filter-presets/save";
        openCollectionReview(REVIEW, "link");
        await saveCollectionReview();

        expect(said()).toContain("Already saved as “\u2068Cinema HDR\u2069”.");
        expect(said()).not.toContain("Updates your “Cinema HDR”");
    });

    it("says a file's collection asks no website", () => {
        openCollectionReview({...REVIEW, members: REVIEW.members.map((one) => ({...one, seal: ""}))}, "file");
        expect(said()).toContain("Save All saves each one here, and asks no website.");
    });

    it("lists each tag set with where it is added, leaves it out of Save All, and counts it apart", async () => {
        const tagSet = (name, extra = {}) => member("tag_set", name, {source: null, seal: "", config: [], words: null, summary: "2 tags in Video, 2 rules, which arrive turned off", ...extra});
        const review = {...REVIEW, members: [...REVIEW.members, tagSet("Format Marks"), tagSet("Broken", {summary: "", refused: "This tag set's file cannot be read."})]};
        openCollectionReview(review, "link");

        expect(said()).toContain("5 presets and 2 tag sets, by okapi-example, version 2");
        expect([...document.querySelectorAll(".modal-backdrop h4")].map((heading) => heading.textContent)).toEqual(["Styles (2)", "Filters (2)", "Column presets (1)", "Tag sets (2)"]);
        expect(said()).toContain("Format Marks");
        expect(said()).toContain("2 tags in Video, 2 rules, which arrive turned off");
        expect(said()).toContain("Save All leaves it out, because a tag set is added on the Title Tags page, in its Tag Sets view.");
        expect(said()).toContain("Not saved: This tag set's file cannot be read.");
        expect(review.members.slice(5).map(memberAction)).toEqual(["skip", "skip"]);
        await saveCollectionReview();
        await settle();
        expect(saves()).toHaveLength(3);
    });

    it("counts only the presets and tag sets it lists, and leaves no comma when nothing follows the count", () => {
        openCollectionReview({collection: {...REVIEW.collection, author: "", number: 0}, members: [member("filter", "Old Codecs"), {...member("", ""), refused: "This file is not a Media Table preset.", words: null}]}, "file");

        expect(document.querySelector(".modal-header__subtitle").textContent).toBe("1 preset");
        // The line goes below a long name as a whole, so neither breaks beside the other.
        expect(document.querySelector(".modal-header__subtitle").parentElement.classList).toContain("modal-header__main--wrap");
        expect(said()).toContain("1 part of the file is no preset this version reads, and is left out.");
    });

    it("writes nothing a stranger wrote as markup", () => {
        openCollectionReview({collection: {...REVIEW.collection, name: EVIL, author: EVIL, description: EVIL}, members: [member("filter", EVIL, {notes: [EVIL], words: {lead: EVIL, lines: []}})]}, "link");
        expect(document.querySelectorAll(".modal-backdrop img, .modal-backdrop [onerror]")).toHaveLength(0);
        expect(said()).toContain(EVIL);
    });
});
