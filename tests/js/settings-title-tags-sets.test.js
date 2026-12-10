/**
 * The Tag Sets view of the Title Tags page: its list, what a set adds, the review's choices, and the
 * texts a stranger wrote, which are drawn as text.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {loadOnce} from "./support/load-once.js";
import {presetBrowserHtml} from "./support/preset-browser-dom.js";

/** @type {any} */ let sets;

const PANE = `
<div id="ttag-sets" data-ttag-sets>${presetBrowserHtml("tag_set")}</div>
<div id="ttag-set-review-modal" class="modal-backdrop" hidden>
  <form id="ttag-set-review-form" data-ttag-modal-form>
    <input type="hidden" id="ttag-set-review-json"><input type="hidden" id="ttag-set-review-choices" value="{}">
    <div id="ttag-set-review"></div>
    <div class="inline-status" data-ttag-message></div>
  </form>
</div>`;

const HOSTILE = "<img src=x onerror=alert(1)>";

/** @returns {any} */
function plan(taken = false) {
    return {
        name: "Disc Rips", taken: taken ? 1 : 0,
        groups: [{key: "video", name: "Video", color: "", icon: "", here: false}],
        tags: [
            {key: "remux", label: "Remux", description: "", color: "style-teal", icon: "fa-compact-disc", group: "Video", media_panel: true, taken: taken ? {label: "remux", color: "", icon: "", archived: false} : null, rename: taken ? "Remux 2" : ""},
            {key: "x", label: HOSTILE, description: HOSTILE, color: "", icon: "", group: "", media_panel: false, taken: null, rename: ""},
        ],
        rules: [{name: HOSTILE, saved_as: HOSTILE, description: "", tags: ["remux", "x"], when: "File · Filename contains “remux”", mode: "When a file matches."}],
    };
}

/** A fetch that answers each route the view asks. @param {Record<string, any>} answers */
function stubFetch(answers) {
    global.fetch = vi.fn((url) => {
        const path = String(url).split("?")[0];
        const body = answers[path] ?? {ok: false, error: "nothing here"};
        return Promise.resolve({ok: body.ok !== false, status: body.status ?? (body.ok === false ? 422 : 200), headers: new Headers({"Content-Type": "application/json"}), json: () => Promise.resolve(body), text: () => Promise.resolve(JSON.stringify(body))});
    });
}

// The first test would load these modules cold inside its time limit. See support/load-once.
await loadOnce(() => import("app/settings-title-tags-sets"));

beforeEach(async () => {
    vi.resetModules();
    document.body.innerHTML = PANE;
    sets = await import("app/settings-title-tags-sets");
    sets.resetTagSets();
});

afterEach(() => {
    vi.restoreAllMocks();
});

/** Tabularr's own sets, as the browser's list answers them. */
function included() {
    return {ok: true, data: [{id: "starter-rules", name: "Starter Rules", category: "Packs", description: "Twelve rules.", keywords: ["anime"], page: "",
        card: {size: 2, columns: ["Remux", "Video"], marks: [], marked: 0, rules: [], headers: [], summary: "2 tags in Video, 1 rule, which arrive turned off",
            tags: [{label: "Remux", color: "style-teal", icon: "fa-compact-disc", description: ""}, {label: HOSTILE, color: "", icon: "", description: HOSTILE}]}}]};
}

/** The details of a set, as the browser asks for them. */
function details() {
    return {ok: true, data: {preview: null, details: {size: 2, columns: [], marks: [], rules: [], also: "", headers: [], lines: [], file: "{}",
        tags: [{label: "Remux", color: "style-teal", icon: "fa-compact-disc", description: "", group: "Video", rules: [{name: "Remux", when: "File · Filename contains “remux”", mode: ""}]}]}}};
}

const el = (/** @type {string} */ part) => document.getElementById("tag_set-builder-templates-" + part);

describe("the Tag Sets view", () => {
    it("draws Tabularr's own sets as cards of their chips, and asks for nothing else", async () => {
        stubFetch({"/ui/media/presets/browse": included()});

        sets.initTagSetsPane();
        await vi.waitFor(() => expect(el("list")?.querySelector(".preset-browser-item")).not.toBeNull());

        const card = /** @type {HTMLElement} */ (el("list")?.querySelector(".preset-browser-item"));
        expect(card.querySelector("h3")?.textContent).toBe("Starter Rules");
        expect(card.textContent).toContain("2 tags in Video, 1 rule, which arrive turned off");
        expect(card.querySelectorAll(".title-tag-chip, .tag-chip, [class*='chip']").length).toBeGreaterThan(0);
        expect(card.querySelector("img")).toBeNull();
        expect(card.textContent).toContain(HOSTILE);
        const asked = /** @type {any} */ (global.fetch).mock.calls.map((/** @type {any[]} */ call) => String(call[0]).split("?")[0]);
        expect(asked).toEqual(["/ui/media/presets/browse"]);
    });

    it("opens a set with each tag and its rule, and Import… opens the review", async () => {
        stubFetch({"/ui/media/presets/browse": included(), "/ui/media/presets/browse/details": details(),
            "/ui/tags/sets/preview": {ok: true, data: {source: "included", entry: {id: "starter-rules"}, json: "{}", refused: "", made_with: "", maker: "", plan: plan()}}});
        sets.initTagSetsPane();
        await vi.waitFor(() => expect(el("list")?.querySelector(".preset-browser-open")).not.toBeNull());

        (await import("app/templates")).openTemplate("tag_set", "starter-rules");
        await vi.waitFor(() => expect(el("details")?.textContent).toContain("File · Filename contains “remux”"));
        expect(el("import")?.hidden).toBe(false);

        await sets.importSet("included", "starter-rules");
        const form = /** @type {any} */ (global.fetch).mock.calls.find((/** @type {any[]} */ call) => String(call[0]) === "/ui/tags/sets/preview")?.[1]?.body;
        expect(Object.fromEntries(new URLSearchParams(form))).toMatchObject({source: "included", id: "starter-rules"});
        expect(document.getElementById("ttag-set-review")?.textContent).toContain("Nothing is saved yet.");
    });

    it("imports a person's set from the text the list gave, as a file", async () => {
        const file = '{"version":1,"preset_type":"tag_set","name":"Anime Shelf"}';
        stubFetch({"/ui/media/presets/browse": included(), "/ui/media/presets/browse/details": {ok: true, data: {preview: null, details: {...details().data.details, file}}},
            "/ui/media/presets/online/list": {ok: true, data: {presets: [{id: "aaaa0001", name: "Anime Shelf", category: "Library", description: "", keywords: [], author: "tessera-example",
                license: "CC BY 4.0", number: 1, url: "", gone: false, card: included().data[0].card, standing: {count: 0, average: null, order: null}, saves: 0, refused: ""}], read_at: 0, kept: true}},
            "/ui/tags/sets/preview": {ok: true, data: {source: "file", entry: {name: ""}, json: file, refused: "", made_with: "", maker: "", plan: plan()}}});
        sets.initTagSetsPane();
        const templates = await import("app/templates");
        templates.setTemplateOrigin("tag_set", "online");
        await vi.waitFor(() => expect(el("list")?.querySelector(".preset-browser-item")).not.toBeNull());
        templates.openTemplate("tag_set", "aaaa0001");
        await vi.waitFor(() => expect(el("details")?.textContent).toContain("Remux"));

        await sets.importSet("online", "aaaa0001");

        const form = /** @type {any} */ (global.fetch).mock.calls.find((/** @type {any[]} */ call) => String(call[0]) === "/ui/tags/sets/preview")?.[1]?.body;
        expect(Object.fromEntries(new URLSearchParams(form))).toMatchObject({source: "file", set_json: file});
        expect(document.getElementById("ttag-set-review")?.textContent).toContain("It comes from presets.tabularr.com.");
        expect(document.getElementById("ttag-set-review")?.textContent).not.toContain("A file you loaded or pasted.");
    });

    it("says where each set came from", () => {
        const preview = {source: "file", entry: {name: ""}, json: "{}", refused: "", made_with: "", maker: "", plan: plan()};

        expect(sets.reviewHtml(preview)).toContain("A file you loaded or pasted.");
        expect(sets.reviewHtml({...preview, source: "included"})).toContain("It comes with Tabularr.");
        expect(sets.reviewHtml(preview, "online")).toContain("It comes from presets.tabularr.com.");
        expect(sets.reviewHtml(preview, "sent")).toContain("You sent it from presets.tabularr.com.");
    });

    it("says why a refused set cannot be imported", async () => {
        stubFetch({"/ui/media/presets/browse": included(), "/ui/tags/sets/preview": {ok: true, data: {source: "included", entry: {}, json: "{}", refused: "Tag 1 holds “links”.", made_with: "", maker: "", plan: null}}});
        sets.initTagSetsPane();

        await sets.importSet("included", "starter-rules");

        expect(el("status")?.textContent?.replace(/\s+/gu, " ")).toContain("Tag 1 holds “links”. It cannot be imported.");
        expect(document.getElementById("ttag-set-review-modal")?.hidden).toBe(true);
    });
});

describe("what a set adds", () => {
    it("draws every text a stranger wrote as text", () => {
        const html = sets.contentsHtml(plan());
        const holder = document.createElement("div");
        holder.innerHTML = html;

        expect(holder.querySelector("img")).toBeNull();
        expect(holder.textContent).toContain(HOSTILE);
        expect(holder.textContent).toContain("Hidden in Media Panel");
    });

    it("asks Use Yours or Rename for a taken name, Use Yours first, and writes the choice", () => {
        sets.openReview({source: "file", entry: {name: ""}, json: "{\"x\":1}", refused: "", made_with: "", maker: "", plan: plan(true)});

        const review = /** @type {HTMLElement} */ (document.getElementById("ttag-set-review"));
        expect(review.querySelector("img")).toBeNull();
        expect(review.textContent).toContain("is the name of a tag here");
        const choices = [...review.querySelectorAll('[data-ttag-set-choice] input[type="radio"]')].map((input) => /** @type {HTMLInputElement} */ (input).value);
        expect(choices).toEqual(["yours", "rename"]);
        expect(review.querySelector('[data-ttag-set-choice] b')?.textContent).toBe("Use Yours");
        expect((/** @type {HTMLInputElement} */ (document.getElementById("ttag-set-review-json"))).value).toBe("{\"x\":1}");
        expect(JSON.parse((/** @type {HTMLInputElement} */ (document.getElementById("ttag-set-review-choices"))).value)).toEqual({remux: {choice: "yours"}});

        const rename = /** @type {HTMLInputElement} */ (review.querySelector('input[value="rename"]'));
        rename.checked = true;
        sets.writeChoices();

        expect(JSON.parse((/** @type {HTMLInputElement} */ (document.getElementById("ttag-set-review-choices"))).value)).toEqual({remux: {choice: "rename", label: "Remux 2"}});
    });
});

describe("the review of a set before it is added", () => {
    /** A set with a taken name, a new group and one here already, and a rule saved under another name. */
    function busyPlan() {
        const base = plan(true);
        return {...base, taken: 1,
            groups: [{key: "video", name: "Video", color: "", icon: "", here: false}, {key: "audio", name: "Audio", color: "", icon: "", here: true}],
            tags: [...base.tags, {key: "atmos", label: "Atmos", description: "", color: "", icon: "", group: "Audio", media_panel: true, taken: null, rename: ""}],
            rules: [...base.rules, {name: "Atmos", saved_as: "Atmos 2", description: "", tags: ["atmos"], when: "Audio · Format contains “Atmos”", mode: ""}]};
    }

    /** @returns {HTMLElement} */
    function drawn(preview) {
        const holder = document.createElement("div");
        holder.innerHTML = sets.reviewHtml(preview, "file");
        return holder;
    }

    it("counts what arrives at the top: new tags, new groups, rules that arrive off, and names here already", () => {
        const review = drawn({source: "file", entry: {name: ""}, json: "{}", refused: "", made_with: "", maker: "", plan: busyPlan()});
        const counts = [...review.querySelectorAll(".ttag-set-review-counts .stat-tile")].map((tile) => [
            tile.querySelector(".stat-tile__label")?.textContent, tile.querySelector(".stat-tile__value")?.textContent]);

        expect(review.firstElementChild?.classList.contains("ttag-set-review-counts")).toBe(true);
        expect(counts).toEqual([["New Tags", "2"], ["New Groups", "1"], ["Rules, Each Off", "2"], ["Names Already Here", "1"]]);
    });

    it("asks about a name here already before it lists the tags", () => {
        const review = drawn({source: "file", entry: {name: ""}, json: "{}", refused: "", made_with: "", maker: "", plan: busyPlan()});
        const order = [...review.querySelectorAll("[data-ttag-set-choice], .ttag-set-review-tags")].map((node) => node.matches("[data-ttag-set-choice]") ? "choice" : "tags");

        expect(order).toEqual(["choice", "tags"]);
    });

    it("lays each tag out as the detail view does, its chip with its group and the rule that gives it, on one row", () => {
        const review = drawn({source: "file", entry: {name: ""}, json: "{}", refused: "", made_with: "", maker: "", plan: busyPlan()});
        const rows = [...review.querySelectorAll(".ttag-set-review-tags table.preset-browser-marks tr")];

        expect(rows).toHaveLength(3);
        const atmos = /** @type {HTMLElement} */ (rows[2]);
        expect(atmos.querySelector(".preset-browser-mark-sample")?.textContent).toContain("Atmos");
        expect(atmos.querySelector(".preset-browser-mark-columns")?.textContent?.trim()).toBe("Audio");
        expect(atmos.querySelector(".preset-browser-set-rules")?.textContent).toContain("Audio · Format contains “Atmos”");
        expect(atmos.querySelector(".preset-browser-set-rules")?.textContent).toContain("Saved as Atmos 2, because a rule here has its name.");
        const remux = /** @type {HTMLElement} */ (rows[0]);
        expect(remux.querySelector(".preset-browser-mark-columns")?.textContent).toContain("New");
        expect(atmos.querySelector(".preset-browser-mark-columns .badge")).toBeNull();
        expect(review.querySelector("img")).toBeNull();
        expect(review.textContent).toContain(HOSTILE);
    });

    it("says where the set comes from in one short line at the end", () => {
        const review = drawn({source: "included", entry: {name: ""}, json: "{}", refused: "", made_with: "The preset was made with Tabularr 0.1.", maker: "", plan: busyPlan()});
        const last = /** @type {HTMLElement} */ (review.lastElementChild);

        expect(last.classList.contains("preset-review-aside")).toBe(true);
        expect(last.textContent).toContain("It comes with Tabularr.");
        expect(last.textContent).toContain("Once added, its tags and rules are your own, and nothing updates them.");
    });
});

describe("Import from File", () => {
    const FILE_MODAL = `
<div id="ttag-set-file-modal" class="modal-backdrop" data-most-bytes="2097152" hidden>
  <button id="ttag-set-file-choose" type="button"></button><span id="ttag-set-file-name"></span>
  <input type="file" id="ttag-set-file-input">
  <textarea id="ttag-set-file-json"></textarea>
  <div class="inline-status" data-ttag-message></div>
  <button id="ttag-set-file-review" type="button"></button>
</div>`;

    /** Picks a file in the hidden picker. @param {{name: string, size: number, text: () => Promise<string>}} file */
    function pick(file) {
        const input = /** @type {HTMLInputElement} */ (document.getElementById("ttag-set-file-input"));
        Object.defineProperty(input, "files", {configurable: true, value: [file]});
        input.dispatchEvent(new Event("change", {bubbles: true}));
    }

    beforeEach(() => {
        document.body.insertAdjacentHTML("beforeend", FILE_MODAL);
        delete document.body.dataset.ttagSetsBound;
        stubFetch({"/ui/media/presets/browse": included()});
        sets.initTitleTagSets();
    });

    it("refuses a file past the limit by its size and name, and never reads it", () => {
        const text = vi.fn(() => Promise.resolve("{}"));
        const area = /** @type {HTMLTextAreaElement} */ (document.getElementById("ttag-set-file-json"));
        area.value = "kept";

        pick({name: "huge.json", size: 25 * 1024 * 1024, text});

        expect(text).not.toHaveBeenCalled();
        expect(area.value).toBe("kept");
        expect(document.querySelector("#ttag-set-file-modal [data-ttag-message]")?.textContent).toBe("huge.json is 25.00 MB, and a tag set takes at most 2.00 MB.");
        expect(document.getElementById("ttag-set-file-name")?.textContent).toBe("");
    });

    it("loads a file of the limit into the box", async () => {
        pick({name: "set.json", size: 2 * 1024 * 1024, text: () => Promise.resolve("{\"version\": 1}")});

        await vi.waitFor(() => expect(document.getElementById("ttag-set-file-name")?.textContent).toBe("Loaded set.json."));
        expect(/** @type {HTMLTextAreaElement} */ (document.getElementById("ttag-set-file-json")).value).toBe("{\"version\": 1}");
    });

    it("refuses a pasted set past the limit before it asks the server", async () => {
        const area = /** @type {HTMLTextAreaElement} */ (document.getElementById("ttag-set-file-json"));
        area.value = "{" + "é".repeat(1024 * 1024) + "}";
        /** @type {any} */ (global.fetch).mockClear();

        await sets.reviewFromFile();

        expect(global.fetch).not.toHaveBeenCalled();
        expect(document.querySelector("#ttag-set-file-modal [data-ttag-message]")?.textContent).toBe("The tag set is 2.00 MB, and a tag set takes at most 2.00 MB.");
    });
});

describe("Export Tag Set", () => {
    const EXPORT = `
<div id="ttag-set-export-modal" class="modal-backdrop" hidden>
  <div class="modal-body">
    <input id="ttag-set-export-name" value="My Tag Set">
    <div id="ttag-set-export-rules"></div>
    <div id="ttag-set-export-tags"></div>
    <div class="inline-status" data-ttag-message></div>
    <div id="ttag-set-export-notes" hidden></div>
    <textarea id="ttag-set-export-json"></textarea>
  </div>
  <div class="modal-footer">
    <button type="button" data-action="preset-share.tag-set">Share…</button>
    <button type="button" id="ttag-set-export-copy">Copy to Clipboard</button>
    <button type="button" id="ttag-set-export-download">Download File</button>
  </div>
</div>`;

    /** @param {any[]} rules @param {any[]} tags @param {any} [exported] */
    async function openWith(rules, tags, exported) {
        document.body.insertAdjacentHTML("beforeend", EXPORT);
        stubFetch({
            "/ui/tags/sets/rules": {ok: true, data: rules},
            "/ui/tags/options": {tags, columns: [], styles: []},
            "/ui/tags/sets/export": exported ?? {ok: true, data: {file: {preset_type: "tag_set"}, notes: []}},
        });
        sets.initTitleTagSets();
        await sets.openExport();
    }

    const message = () => document.querySelector("#ttag-set-export-modal [data-ttag-message]");
    const notes = () => /** @type {HTMLElement} */ (document.getElementById("ttag-set-export-notes"));
    const exportAsked = () => /** @type {any} */ (global.fetch).mock.calls.filter((/** @type {any[]} */ call) => String(call[0]).startsWith("/ui/tags/sets/export"));

    it("opens with nothing picked and says nothing is wrong, because the person has done nothing yet", async () => {
        await openWith([], [{id: 7, label: "Anime", color: "", icon: "", archived: false}]);

        expect(message()?.textContent).toBe("");
        expect(message()?.classList.contains("inline-status--error")).toBe(false);
        expect(notes().hidden).toBe(true);
        expect(exportAsked()).toEqual([]);
    });

    it("names what to pick when Copy to Clipboard or Download File is pressed with nothing picked", async () => {
        await openWith([], [{id: 7, label: "Anime", color: "", icon: "", archived: false}]);
        const before = window.location.href;

        document.getElementById("ttag-set-export-copy")?.click();
        expect(message()?.textContent).toBe("Pick at least one tag or rule.");
        setInlineMessageEmpty();
        document.getElementById("ttag-set-export-download")?.click();

        expect(message()?.textContent).toBe("Pick at least one tag or rule.");
        expect(window.location.href).toBe(before);
    });

    it("says the server has nothing to export yet when it has no rule and no tag, and turns the buttons off", async () => {
        await openWith([], []);

        expect(notes().hidden).toBe(false);
        expect(notes().textContent).toContain("This server has no Auto Tagging rule and no tag to export yet.");
        expect(notes().textContent).toContain("Starter Rules");
        expect(message()?.textContent).toBe("");
        for (const button of document.querySelectorAll("#ttag-set-export-modal .modal-footer button")) {
            expect(/** @type {HTMLButtonElement} */ (button).disabled).toBe(true);
        }
    });

    it("shows why a picked rule was left out above the JSON, as a note rather than an error beside the buttons", async () => {
        await openWith([{id: 3, name: "Tag ended series"}], [], {ok: false, error: "The rule “Tag ended series” was left out. It has an assignment Tabularr does not have."});

        expect(exportAsked()).toHaveLength(1);
        expect(message()?.textContent).toBe("");
        expect(notes().hidden).toBe(false);
        expect(notes().textContent).toContain("was left out");
    });

    it("writes the set of what is picked and clears the note", async () => {
        await openWith([{id: 3, name: "Tag ended series"}], []);

        expect(/** @type {HTMLTextAreaElement} */ (document.getElementById("ttag-set-export-json")).value).toContain("tag_set");
        expect(message()?.textContent).toBe("");
        expect(notes().hidden).toBe(true);
    });

    function setInlineMessageEmpty() {
        const line = message();
        if (line) {
            line.textContent = "";
        }
    }
});
