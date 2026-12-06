/**
 * Tests for preset-check.js. A builder's Import: a pasted file or link opens the review, and nothing is
 * saved before its Save. Send to My Tabularr's address opens the same review.
 *
 * Mirrors: web/assets/js/app/preset-check.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {importColumnPreset} from "app/column-builder";
import {importFilterPreset} from "app/filter-builder";
import {importStylePreset} from "app/style-builder";
import {confirmDialog} from "app/confirm";
import {openSavedPreset, resetImportView, retryImport, reviewSentCollection, reviewSentPresetOnArrival, seeWhatChanged, syncImportView} from "app/preset-check";
import {backFromPresetReview, resetPresetReviews, savePresetReview, updatePresetReview} from "app/preset-review";
import {appState} from "app/state";

vi.mock("app/confirm", () => ({confirmAsk: vi.fn(), confirmDialog: vi.fn()}));

const EVIL = '"><img src=x onerror=alert(1)>';

const CONFIGS = {
    column: [{key: "file.filename", enabled: true}],
    filter: {rules: [{source: "file", field: "filename", operator: "eq", values: ["x"]}], additional_files: ""},
    style: {styles: [{columns: [{source: "file", field: "filename"}], operator: "is_not_null", values: [], when: [], decoration: {textColor: "style-red"}}]},
};

const IMPORTS = {column: importColumnPreset, filter: importFilterPreset, style: importStylePreset};

/** What the server answers, by the end of the address, and what was asked of it. */
let answers;
let asked;

const settle = async () => {
    for (let i = 0; i < 5; i++) {
        await Promise.resolve();
        await new Promise((done) => setTimeout(done));
    }
};

/** @param {string} type */
function builder(type) {
    document.body.innerHTML = `<div id="${type}-builder-modal" data-view="import" data-builder="${type}">
        <input id="${type}-builder-preset-id" value="3"><input id="${type}-builder-name" value="Loaded before">
        <div id="${type}-builder-rows"></div>
        <textarea id="${type}-builder-import-textarea"></textarea>
        <input type="file" id="${type}-builder-import-file" data-most-bytes="2097152" hidden>
        <div id="${type}-builder-import-problem" hidden></div>
        <div id="${type}-builder-import-about" hidden><div data-link-kind="preset"></div><div data-link-kind="collection" hidden></div></div>
        <div id="${type}-builder-import-status"></div>
        <button id="${type}-builder-import-review"></button>
        <div id="${type}-builder-review"></div>
        <span id="${type}-builder-review-status"></span>
        <div id="${type}-builder-review-actions"></div>
        <div id="${type}-builder-preset-combo"></div>
    </div>`;
}

/** @param {string} type @param {string} text */
function paste(type, text) {
    document.getElementById(type + "-builder-import-textarea").value = text;
    syncImportView(type);
}

const view = (type) => document.getElementById(type + "-builder-modal").getAttribute("data-view");
const reviewSaid = (type) => document.getElementById(type + "-builder-review").textContent.replace(/ /g, " ");
const nameField = (type) => document.getElementById(type + "-builder-review-name");

/** @param {string} type @param {object} [extra] */
function checked(type, extra = {}) {
    return {
        status: 200,
        body: {ok: true, data: {kind: type, name: "Pasted", config: CONFIGS[type], notes: [], made_with: "", maker: "", fingerprint: "a-print",
            source: {id: "a1b2c3d4", author: "marlowe-example", license: "CC BY 4.0", number: 2, changed: false, description: "It finds.", category: "Video", words: "", origin: "file"},
            words: {lead: "It does this:", lines: [{text: "One line", join: ""}]}, ...extra}},
    };
}

/** @param {string} type @param {object} [extra] */
function linked(type, extra = {}) {
    return {
        status: 200,
        body: {ok: true, data: {kind: type, named: true, entry: {id: "a1b2c3d4", name: "Old Codecs in 4K", number: 2}, config: CONFIGS[type], notes: [], made_with: "", maker: "",
            source: {id: "a1b2c3d4", author: "okapi-example", license: "CC BY 4.0", number: 2, changed: false, description: "", category: "", words: ""},
            seal: "a-seal", fingerprint: "a-print", refused: "", words: {lead: "It does this:", lines: [{text: "One line", join: ""}]}, ...extra}},
    };
}

beforeEach(() => {
    resetPresetReviews();
    vi.mocked(confirmDialog).mockReset();
    window.htmx = {ajax: () => Promise.resolve(), process: () => {}};
    appState.csrfToken = "";
    appState.columnPresets = [{id: "1", name: "Default columns", columns: []}];
    appState.filterPresets = [{id: "2", name: "Default filter", rules: []}];
    appState.stylePresets = [{id: "3", name: "Default styles", styles: []}];
    appState.activeStylePresetIds = [];
    appState._fieldPopulationFetching = new Set();
    asked = [];
    answers = {};
    vi.stubGlobal("fetch", vi.fn(async (url, init = {}) => {
        const form = init.body instanceof URLSearchParams || init.body instanceof FormData ? Object.fromEntries(init.body) : Object.fromEntries(new URLSearchParams(String(init.body || "")));
        asked.push({url: String(url), form});
        const key = Object.keys(answers).find((end) => String(url).includes(end));
        const answer = typeof answers[key] === "function" ? answers[key](form) : answers[key];
        if (!answer) {
            throw new Error("Nothing answers " + url);
        }
        return {ok: answer.status < 400, status: answer.status, headers: {get: () => "application/json"}, json: async () => answer.body, text: async () => JSON.stringify(answer.body)};
    }));
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.replaceChildren();
    delete window.htmx;
});

describe.each(["column", "filter", "style"])("Import in the %s builder", (type) => {
    beforeEach(() => builder(type));

    it("asks for a preset before it asks the server", async () => {
        paste(type, "  ");
        await IMPORTS[type]();

        expect(asked).toEqual([]);
        expect(document.getElementById(type + "-builder-import-status").textContent).toContain("Paste a preset or its link, or load a file first.");
    });

    it("refuses a pasted text past the limit before it asks the server", async () => {
        answers["presets/check"] = checked(type);
        const file = JSON.stringify({preset_type: type, name: "Pasted", config: CONFIGS[type]});
        paste(type, file + " ".repeat(3 * 1024 * 1024 - file.length));
        await IMPORTS[type]();

        expect(asked).toEqual([]);
        expect(document.getElementById(type + "-builder-import-status").textContent).toBe("The text in the box is 3.00 MB, and a preset file takes at most 2.00 MB.");
        expect(view(type)).toBe("import");
    });

    it("refuses a pasted collection past the limit before it asks the server", async () => {
        answers["collection-check"] = {status: 422, body: {ok: false, error: "Refused."}};
        const file = JSON.stringify({version: 1, collection: {name: "Big"}, presets: []});
        paste(type, file + " ".repeat(3 * 1024 * 1024 - file.length));
        await IMPORTS[type]();

        expect(asked).toEqual([]);
        expect(document.getElementById(type + "-builder-import-status").textContent).toBe("The text in the box is 3.00 MB, and a preset file takes at most 2.00 MB.");
    });

    it("checks a pasted file on the server and stays in Import when it is refused", async () => {
        answers["presets/check"] = {status: 422, body: {ok: false, error: "Rule 1: “file.nope” is not a field this version knows."}};
        const file = JSON.stringify({preset_type: type, name: "Pasted", config: CONFIGS[type]});
        paste(type, file);
        await IMPORTS[type]();

        expect(asked.map((request) => [request.url, request.form.type, request.form.file])).toEqual([["/ui/media/presets/check", type, file]]);
        expect(document.getElementById(type + "-builder-import-status").textContent).toContain("is not a field this version knows");
        expect(view(type)).toBe("import");
        expect(document.getElementById(type + "-builder-name").value).toBe("Loaded before");
    });

    it("opens a pasted file in the review, and saves nothing before Save", async () => {
        answers["presets/check"] = checked(type);
        paste(type, JSON.stringify({preset_type: type, name: "Pasted", config: CONFIGS[type]}));
        await IMPORTS[type]();

        expect(view(type)).toBe("review");
        expect(nameField(type).value).toBe("Pasted");
        expect(reviewSaid(type)).toContain("The file says it is by “marlowe-example”, under “CC BY 4.0”. Nothing checked it.");
        expect(reviewSaid(type)).toContain("Nothing. The file was read on this server, and saving it asks no website.");
        expect(asked.some((request) => request.url.includes("-presets/save"))).toBe(false);
        expect(document.getElementById(type + "-builder-preset-id").value).toBe("3");

        backFromPresetReview(type);
        expect(view(type)).toBe("import");
    });

    it("saves a file's preset as a new one, with the source and the config it was read as", async () => {
        answers["presets/check"] = checked(type);
        answers["-presets/save"] = {status: 200, body: {ok: true, data: {saved_preset_id: "10", presets: [{id: "10", name: "Pasted"}]}}};
        paste(type, JSON.stringify({preset_type: type, name: "Pasted", config: CONFIGS[type]}));
        await IMPORTS[type]();
        await savePresetReview(type);
        await settle();

        const saved = asked.find((request) => request.url.endsWith(`/${type}-presets/save`));
        expect(saved.form).toMatchObject({name: "Pasted", preset_id: ""});
        expect(JSON.parse(saved.form.source_json)).toMatchObject({id: "a1b2c3d4", author: "marlowe-example", description: "It finds.", category: "Video"});
        expect(JSON.parse(saved.form.source_config)).toEqual(CONFIGS[type]);
        expect(saved.form.source_seal).toBeUndefined();
        expect(asked.some((request) => request.url.includes("online/saved"))).toBe(false);
        expect(view(type)).toBe("default");
    });

    it("says what a file's preset leaves out, and what made it, as text", async () => {
        answers["presets/check"] = checked(type, {notes: ["Part 2 was left out.", "<b>Part 3</b> was left out."], made_with: "The preset was made with a later version, Tabularr <b>9</b>."});
        paste(type, "{}");
        await IMPORTS[type]();

        expect(reviewSaid(type)).toContain("2 parts of this preset are left out by this version. The preset was made with a later version, Tabularr <b>9</b>. Part 2 was left out. <b>Part 3</b> was left out.");
        expect(document.querySelector(`#${type}-builder-review b`)).toBeNull();
    });

    it("names a preset whose name another of yours has, and says so", async () => {
        appState[type + "Presets"] = [{id: "1", name: "Pasted"}];
        answers["presets/check"] = checked(type);
        paste(type, "{}");
        await IMPORTS[type]();

        expect(nameField(type).value).toBe("Pasted (1)");
        expect(reviewSaid(type)).toContain("named “Pasted”, so this one is saved as “\u2068Pasted (1)\u2069”");
    });

    it("drops the answer of an import whose view was left", async () => {
        answers["presets/check"] = checked(type);
        paste(type, "{}");
        const pending = IMPORTS[type]();
        document.getElementById(type + "-builder-modal").setAttribute("data-view", "default");
        await pending;

        expect(view(type)).toBe("default");
        expect(document.getElementById(type + "-builder-review").innerHTML).toBe("");
    });

    it("says what a pasted link does before it is reviewed", () => {
        paste(type, "https://presets.tabularr.com/p/a1b2c3d4/old-codecs-in-4k");
        expect(document.getElementById(type + "-builder-import-about").hidden).toBe(false);
        paste(type, '{"name": "https://presets.tabularr.com/p/a1b2c3d4"}');
        expect(document.getElementById(type + "-builder-import-about").hidden).toBe(true);
        resetImportView(type);
        expect(document.getElementById(type + "-builder-import-textarea").value).toBe("");
    });

    it("names the notes beside a link for what the link takes, a preset or a collection", () => {
        const about = document.getElementById(type + "-builder-import-about");
        const shown = () => [...about.querySelectorAll("[data-link-kind]")].filter((note) => !note.hidden).map((note) => note.dataset.linkKind);
        paste(type, "https://presets.tabularr.com/p/a1b2c3d4/old-codecs-in-4k");
        expect(shown()).toEqual(["preset"]);
        paste(type, "https://presets.tabularr.com/c/c0111ec2/upgrade-hunting");
        expect(about.hidden).toBe(false);
        expect(shown()).toEqual(["collection"]);
        paste(type, "https://presets.tabularr.com/p/a1b2c3d4/old-codecs-in-4k");
        expect(shown()).toEqual(["preset"]);
    });

    it("asks the website for a pasted link's preset and saves it with this server's seal", async () => {
        answers["online/link"] = linked(type);
        answers["-presets/save"] = {status: 200, body: {ok: true, data: {saved_preset_id: "10", presets: [{id: "10", name: "Old Codecs in 4K"}]}}};
        answers["online/saved"] = {status: 200, body: {ok: true, data: {told: true}}};
        paste(type, " https://presets.tabularr.com/p/a1b2c3d4/old-codecs-in-4k ");
        await IMPORTS[type]();

        expect(asked[0]).toMatchObject({url: "/ui/media/presets/online/link", form: {type, link: "https://presets.tabularr.com/p/a1b2c3d4/old-codecs-in-4k"}});
        expect(view(type)).toBe("review");
        expect(reviewSaid(type)).toContain("Old Codecs in 4K, version 2, by okapi-example, under CC BY 4.0, from presets.tabularr.com.");
        expect(reviewSaid(type)).toContain("Save tells presets.tabularr.com once that this preset was saved");

        await savePresetReview(type);
        await settle();
        const saved = asked.find((request) => request.url.endsWith(`/${type}-presets/save`));
        expect(saved.form).toMatchObject({source_seal: "a-seal", source_fingerprint: "a-print"});
        expect(asked.find((request) => request.url.includes("online/saved")).form).toMatchObject({id: "a1b2c3d4", named: "1"});
    });

    it("says when the website cannot be reached, and tries again", async () => {
        answers["online/link"] = {status: 502, body: {ok: false, error: "presets.tabularr.com could not be reached.", problem: "unreached", passing: true}};
        paste(type, "https://presets.tabularr.com/p/a1b2c3d4");
        await IMPORTS[type]();

        const problem = document.getElementById(type + "-builder-import-problem");
        expect(problem.hidden).toBe(false);
        expect(problem.textContent.replace(/ /g, " ")).toContain("could not be reached, so the link could not be read. Paste the preset’s file instead");
        expect(problem.querySelector("button").textContent.trim()).toBe("Try Again");
        expect(view(type)).toBe("import");

        answers["online/link"] = linked(type);
        retryImport(type);
        await settle();
        expect(view(type)).toBe("review");
    });

    it("says when a Try Again of the link fails again, with the time it tried", async () => {
        vi.useFakeTimers({toFake: ["Date"]});
        try {
            vi.setSystemTime(new Date(2026, 10, 28, 12, 35, 10));
            answers["online/link"] = {status: 502, body: {ok: false, error: "presets.tabularr.com could not be reached.", problem: "unreached", passing: true}};
            paste(type, "https://presets.tabularr.com/p/a1b2c3d4");
            await IMPORTS[type]();
            const problem = document.getElementById(type + "-builder-import-problem");
            expect(problem.textContent).not.toContain("Tried again");

            await retryImport(type);
            expect(problem.hidden).toBe(false);
            expect(problem.textContent.replace(/ /g, " ")).toContain("could not be reached, so the link could not be read.");
            expect(problem.textContent.replace(/ /g, " ")).toContain("Tried again at 12:35, and it failed again.");

            await IMPORTS[type]();
            expect(problem.textContent).not.toContain("Tried again");
        } finally {
            vi.useRealTimers();
        }
    });

    it("offers no other try for a preset that is gone", async () => {
        answers["online/link"] = {status: 502, body: {ok: false, error: "This preset is no longer on presets.tabularr.com.", problem: "gone", passing: false}};
        paste(type, "https://presets.tabularr.com/p/a1b2c3d4");
        await IMPORTS[type]();

        const problem = document.getElementById(type + "-builder-import-problem");
        expect(problem.textContent.replace(/ /g, " ")).toContain("This preset is no longer on presets.tabularr.com.");
        expect(problem.querySelector("button")).toBeNull();
    });

    it("opens a collection's link, and Copy All's file, in one review over the builder", async () => {
        const collection = {collection: {id: "c0ffee12", name: "A 4K HDR library", author: "okapi-example", description: "", number: 1, updated: ""}, members: []};
        answers["online/collection"] = {status: 200, body: {ok: true, data: collection}};
        answers["presets/collection-check"] = {status: 200, body: {ok: true, data: collection}};
        paste(type, "https://presets.tabularr.com/c/c0ffee12/a-4k-hdr-library");
        await IMPORTS[type]();
        paste(type, JSON.stringify({collection: {name: "A 4K HDR library"}, presets: []}));
        await IMPORTS[type]();

        expect(asked.map((request) => request.url)).toEqual(["/ui/media/presets/online/collection", "/ui/media/presets/collection-check"]);
        expect(asked[0].form.link).toBe("https://presets.tabularr.com/c/c0ffee12/a-4k-hdr-library");
        expect(document.querySelectorAll(".modal-backdrop")).toHaveLength(1);
        expect(view(type)).toBe("import");
        document.querySelector(".modal-backdrop").remove();
    });

    it("writes nothing a stranger wrote as markup", async () => {
        answers["online/link"] = linked(type, {entry: {id: "a1b2c3d4", name: EVIL}, source: {id: "a1b2c3d4", author: EVIL, license: EVIL, number: 2, changed: false}, notes: [EVIL], made_with: EVIL, words: {lead: EVIL, lines: [{text: EVIL, join: EVIL}]}});
        paste(type, "https://presets.tabularr.com/p/a1b2c3d4");
        await IMPORTS[type]();

        expect(document.querySelectorAll("img, [onerror]")).toHaveLength(0);
        expect(nameField(type).value).toBe(EVIL);
        expect(reviewSaid(type)).toContain(EVIL);
    });
});

describe("Send to My Tabularr", () => {
    const FILTER_BUILDER = '<div id="filter-builder-modal" data-view="default" data-builder="filter" hidden><div id="filter-builder-review"></div><div id="filter-builder-review-actions"></div></div>';

    /** Answers the page's first question, whether to ask the person, and then as the website's stand-in. */
    const arrival = (askFirst, answer) => (form) => form.arrival === "1" ? {status: 200, body: {ok: true, data: {ask_first: askFirst}}} : answer;

    it("asks for the sent preset at once with Online Presets on, and opens its builder on the review", async () => {
        document.body.innerHTML = FILTER_BUILDER;
        answers["online/link"] = arrival(false, linked("filter"));
        answers["/ui/media/filter-presets/list"] = {status: 200, body: {ok: true, data: {presets: []}}};

        await reviewSentPresetOnArrival("a1b2c3d4");
        await settle();

        expect(asked[0]).toMatchObject({url: "/ui/media/presets/online/link", form: {link: "https://presets.tabularr.com/p/a1b2c3d4", arrival: "1"}});
        expect(asked[1]).toMatchObject({url: "/ui/media/presets/online/link", form: {link: "https://presets.tabularr.com/p/a1b2c3d4"}});
        expect(asked[1].form.type).toBeUndefined();
        expect(asked[1].form.arrival).toBeUndefined();
        expect(confirmDialog).not.toHaveBeenCalled();
        expect(view("filter")).toBe("review");
        expect(asked.some((request) => request.url.includes("-presets/save"))).toBe(false);
    });

    it("asks the person before the website with Online Presets off, and asks nothing when they decline", async () => {
        document.body.innerHTML = FILTER_BUILDER;
        answers["online/link"] = arrival(true, linked("filter"));
        vi.mocked(confirmDialog).mockResolvedValue(false);

        await reviewSentPresetOnArrival("a1b2c3d4");
        await settle();

        expect(asked.map((request) => request.form.arrival)).toEqual(["1"]);
        expect(vi.mocked(confirmDialog).mock.calls[0][0]).toMatchObject({title: "Ask presets.tabularr.com for This Preset?", okLabel: "Ask the Website", initialFocus: "cancel"});
        expect(vi.mocked(confirmDialog).mock.calls[0][0].message).toContain("Online Presets is off");
        expect(view("filter")).toBe("default");
    });

    it("asks the website once the person agrees with Online Presets off", async () => {
        document.body.innerHTML = FILTER_BUILDER;
        answers["online/link"] = arrival(true, linked("filter"));
        answers["/ui/media/filter-presets/list"] = {status: 200, body: {ok: true, data: {presets: []}}};
        vi.mocked(confirmDialog).mockResolvedValue(true);

        await reviewSentPresetOnArrival("a1b2c3d4");
        await settle();

        expect(asked.filter((request) => request.url.endsWith("online/link")).map((request) => request.form.arrival)).toEqual(["1", undefined]);
        expect(view("filter")).toBe("review");
    });

    it("asks the person before the website for a sent collection with Online Presets off", async () => {
        answers["online/collection"] = arrival(true, undefined);
        vi.mocked(confirmDialog).mockResolvedValue(false);

        await reviewSentCollection("c0ffee12");
        await settle();

        expect(asked).toHaveLength(1);
        expect(asked[0]).toMatchObject({url: "/ui/media/presets/online/collection", form: {link: "https://presets.tabularr.com/c/c0ffee12", arrival: "1"}});
        expect(vi.mocked(confirmDialog).mock.calls[0][0].title).toBe("Ask presets.tabularr.com for This Collection?");
    });

    it("asks nothing for an address that holds no preset's id", async () => {
        for (const sent of ["", "A1B2C3D4", "../x", "a1b2c3d4e"]) {
            await reviewSentPresetOnArrival(sent);
        }
        expect(asked).toEqual([]);
    });
});

describe("the builder after a review saved a preset", () => {
    it("keeps an edit that is not saved when another preset was saved, and shows an updated preset as saved", () => {
        builder("filter");
        appState.filterPresets = [{id: "3", name: "Loaded before", rules: []}, {id: "9", name: "Newer", rules: []}];
        appState.filterBuilderDirty = true;

        openSavedPreset("filter", "9", "Newer");
        expect(appState.filterBuilderDirty).toBe(true);

        openSavedPreset("filter", "3", "Loaded before", true);
        expect(appState.filterBuilderDirty).toBe(false);
        expect(view("filter")).toBe("default");
    });

    it("has Update ask first while the builder holds an edit that is not saved", async () => {
        builder("filter");
        document.getElementById("filter-builder-modal").setAttribute("data-view", "default");
        appState.filterPresets = [{id: "3", name: "Loaded before", rules: []}];
        answers["online/update"] = {status: 200, body: {ok: true, data: {...linked("filter").body.data, preset_id: "3", preset_name: "Loaded before", from_number: 1, changes: []}}};
        answers["-presets/save"] = {status: 200, body: {ok: true, data: {saved_preset_id: "3", presets: appState.filterPresets}}};
        answers["online/saved"] = {status: 200, body: {ok: true, data: {told: true}}};
        appState.filterBuilderDirty = true;
        await seeWhatChanged("filter");

        vi.mocked(confirmDialog).mockResolvedValue(false);
        expect(await updatePresetReview("filter")).toBe("");
        expect(asked.some((request) => request.url.includes("-presets/save"))).toBe(false);
        expect(view("filter")).toBe("review");
        expect(appState.filterBuilderDirty).toBe(true);

        vi.mocked(confirmDialog).mockResolvedValue(true);
        expect(await updatePresetReview("filter")).toBe("3");
        expect(appState.filterBuilderDirty).toBe(false);
        expect(view("filter")).toBe("default");
    });
});
