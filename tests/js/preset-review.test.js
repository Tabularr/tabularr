/**
 * Tests for preset-review.js. The review before a preset is saved: what it draws, the states while a
 * preset is asked for, and what a save sends of where the preset came from.
 *
 * Mirrors: web/assets/js/app/preset-review.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {backFromPresetReview, linesHtml, openPresetReview, openUpdateReview, presetReviewIsOpen, resetPresetReviews, retryPresetReview, savePresetReview, showPresetReviewProblem, sourceFields, updatePresetReview, waitForPresetReview} from "app/preset-review";
import {appState} from "app/state";
import {confirmDialog} from "app/confirm";

vi.mock("app/confirm", () => ({confirmAsk: vi.fn(), confirmDialog: vi.fn()}));

const SOURCE = {id: "a1b2c3d4", author: "okapi-example", license: "CC BY 4.0", number: 3, changed: false};

/** @param {object} [extra] */
const review = (extra = {}) => ({
    kind: "style", entry: {id: "a1b2c3d4", name: "Cinema HDR", description: "Marks HDR formats."}, source: SOURCE, seal: "a-seal", fingerprint: "a-print", refused: "", made_with: "", maker: "", notes: [],
    config: {styles: [
        {columns: [{source: "video", field: "hdr_format"}], operator: "contains", values: ["Dolby Vision"], when: [], decoration: {fillColor: "style-purple", textColor: "style-white"}},
        {enabled: false, columns: [{source: "video", field: "hdr_format"}], operator: "contains", values: ["off"], when: [], decoration: {}},
        {columns: [{source: "video", field: "hdr_format"}], operator: "contains", values: ["HLG"], when: [], decoration: {textColor: "style-cyan"}},
    ]},
    words: {lead: "Adds 2 styles. The first that matches a value marks it:", lines: [{text: "Video · HDR Format contains “Dolby Vision”: purple pill", join: ""}, {text: "Video · HDR Format contains “HLG”: cyan text", join: ""}]},
    ...extra,
});

const region = () => document.getElementById("style-builder-review");
const save = () => document.getElementById("style-builder-review-save");
const said = () => region().textContent.replace(/ /g, " ");

beforeEach(() => {
    resetPresetReviews();
    vi.mocked(confirmDialog).mockReset();
    appState.stylePresets = [];
    document.body.innerHTML = `<div id="style-builder-modal" data-view="default" data-builder="style">
        <div id="style-builder-review"></div><span id="style-builder-review-status"></span><div id="style-builder-review-actions"></div></div>`;
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.replaceChildren();
});

describe("the review", () => {
    it("draws each style as the table draws it before its words, and leaves out one that is off", () => {
        openPresetReview("style", review(), "online", {onBack: () => {}});

        const lines = [...region().querySelectorAll(".preset-review-lines > li")];
        expect(lines).toHaveLength(2);
        expect(lines.map((line) => line.querySelector(".preset-review-sample") !== null)).toEqual([true, true]);
        expect(lines[1].textContent).toContain("“HLG”");
        expect(presetReviewIsOpen("style")).toBe(true);
        expect(said()).toContain("Cinema HDR, version 3, by okapi-example, under CC BY 4.0, from presets.tabularr.com.");
        expect(save().disabled).toBe(false);
    });

    it("links to the preset's own page on the website, with its name, so the website has no redirect to make", () => {
        openPresetReview("style", review(), "online", {onBack: () => {}});

        const view = [...region().querySelectorAll("a")].find((link) => link.textContent === "View on presets.tabularr.com");
        expect(view.href).toBe("https://presets.tabularr.com/p/a1b2c3d4/cinema-hdr");
    });

    it("draws a style's own value in its sample, as text", () => {
        const evil = '"><img src=x onerror=alert(1)>';
        const config = {styles: [{columns: [{source: "video", field: "hdr_format"}], operator: "contains", values: [evil], when: [], decoration: {textColor: "style-cyan", iconOnly: false}}]};
        document.body.insertAdjacentHTML("beforeend", `<div id="probe">${linesHtml("style", config, [{text: "One", join: ""}])}</div>`);

        expect(document.querySelectorAll("#probe img, #probe [onerror]")).toHaveLength(0);
        expect(document.querySelector("#probe .preset-review-sample").textContent).toBe(evil);
    });

    it("draws a rule's join at the end of its line", () => {
        expect(linesHtml("filter", {}, [{text: "One", join: "AND"}, {text: "Two", join: ""}])).toContain('<span class="preset-review-end">AND</span>');
        expect(linesHtml("column", [], [])).toBe("");
    });

    it("refuses one this version cannot read, and says why", async () => {
        openPresetReview("style", review({refused: "Style 2 is on a column this version lacks.", config: [], words: null}), "online", {onBack: () => {}});

        expect(said()).toContain("This style cannot be imported. Style 2 is on a column this version lacks.");
        expect(said()).toContain("Nothing of it is shown, because this version cannot read all of it.");
        expect(save().disabled).toBe(true);
        expect(document.getElementById("style-builder-review-name").disabled).toBe(true);
        expect(await savePresetReview("style")).toBe("");
    });

    it("waits while the preset is asked for, then says why it could not be read and tries again", () => {
        const retry = vi.fn();
        waitForPresetReview("style", "Asking presets.tabularr.com…", "sent", {onBack: () => {}});
        expect(said()).toContain("Asking presets.tabularr.com…");
        expect(save().disabled).toBe(true);

        showPresetReviewProblem("style", "presets.tabularr.com could not be reached.", retry);
        expect(said()).toContain("could not be reached.");
        expect(region().querySelector("button").textContent.trim()).toBe("Try Again");
        retryPresetReview("style");
        expect(retry).toHaveBeenCalledTimes(1);
    });

    it("goes back where it was opened from, and forgets the preset", () => {
        const onBack = vi.fn();
        openPresetReview("style", review(), "link", {onBack});
        backFromPresetReview("style");
        backFromPresetReview("style");

        expect(onBack).toHaveBeenCalledTimes(1);
    });
});

describe("the review of a newer version", () => {
    /** What the server answers, and what was asked of it. */
    let asked;
    let answers;

    beforeEach(() => {
        document.getElementById("style-builder-modal").insertAdjacentHTML("beforeend", '<input id="style-builder-preset-id" value="42">');
        asked = [];
        answers = {
            "online/update": {status: 200, body: {ok: true, data: {...review({source: {...SOURCE, number: 3}}), preset_id: "42", preset_name: "Cinema HDR", from_number: 2, mine_changed: true, note: "Adds HDR Vivid.", updated: "",
                changes: [{change: "added", text: "HDR Vivid: teal pill", before: "", after: ""}, {change: "changed", text: "“2094”", before: "pink pill", after: "rose pill"}, {change: "removed", text: "PQ: orange text", before: "", after: ""}]}}},
            "-presets/save": {status: 200, body: {ok: true, data: {saved_preset_id: "42", presets: [{id: "42", name: "Cinema HDR"}]}}},
            "online/saved": {status: 200, body: {ok: true, data: {told: true}}},
        };
        vi.stubGlobal("fetch", vi.fn(async (url, init = {}) => {
            asked.push({url: String(url), form: init.body instanceof URLSearchParams || init.body instanceof FormData ? Object.fromEntries(init.body) : Object.fromEntries(new URLSearchParams(String(init.body || "")))});
            const answer = answers[Object.keys(answers).find((end) => String(url).includes(end))];
            return {ok: answer.status < 400, status: answer.status, headers: {get: () => "application/json"}, json: async () => answer.body, text: async () => JSON.stringify(answer.body)};
        }));
    });

    it("says what changes, the author's note, and that the person changed the preset", async () => {
        await openUpdateReview("style", {onBack: () => {}});

        expect(asked[0]).toMatchObject({url: "/ui/media/presets/online/update", form: {type: "style", preset_id: "42"}});
        expect(said()).toContain("Cinema HDR, version 2 to version 3");
        expect(said()).toContain("okapi-example: “Adds HDR Vivid.”");
        expect(said()).toContain("You changed this preset after you saved it. Update replaces your changes.");
        expect([...region().querySelectorAll(".preset-review-change")].map((label) => label.textContent)).toEqual(["Added", "Changed", "Removed"]);
        expect(region().querySelector("del").textContent).toBe("pink pill");
        expect(region().querySelector("ins").textContent).toBe("HDR Vivid: teal pill");
        expect([...document.querySelectorAll("#style-builder-review-actions button")].map((button) => button.textContent)).toEqual(["Save as a New Preset", "Update"]);
        expect(asked.some((request) => request.url.includes("-presets/save"))).toBe(false);
    });

    it("updates the saved preset with the newer version and its sealed source", async () => {
        const onSaved = vi.fn();
        await openUpdateReview("style", {onBack: () => {}, onSaved});
        await updatePresetReview("style");

        const saved = asked.find((request) => request.url.endsWith("/style-presets/save"));
        expect(saved.form).toMatchObject({preset_id: "42", name: "Cinema HDR", source_update: "1", source_seal: "a-seal"});
        expect(saved.form.description).toBeUndefined();
        expect(JSON.parse(saved.form.source_json).number).toBe(3);
        expect(onSaved).toHaveBeenCalledWith("42", "Cinema HDR", true);
        expect(confirmDialog).not.toHaveBeenCalled();
    });

    it("asks before Update while the builder holds an edit that is not saved, and updates nothing on Cancel", async () => {
        const onSaved = vi.fn();
        await openUpdateReview("style", {onBack: () => {}, onSaved, holdsUnsavedEdit: () => true});

        vi.mocked(confirmDialog).mockResolvedValue(false);
        expect(await updatePresetReview("style")).toBe("");
        expect(vi.mocked(confirmDialog).mock.calls[0][0]).toMatchObject({title: "Discard changes?", okLabel: "Discard and Update", variant: "warning",
            message: "Updating discards your unsaved style preset changes, and the preset becomes version 3."});
        expect(asked.some((request) => request.url.includes("-presets/save"))).toBe(false);
        expect(presetReviewIsOpen("style")).toBe(true);

        vi.mocked(confirmDialog).mockResolvedValue(true);
        expect(await updatePresetReview("style")).toBe("42");
        expect(onSaved).toHaveBeenCalledWith("42", "Cinema HDR", true);
    });

    it("asks nothing before Save as a New Preset, which leaves the builder's edit where it is", async () => {
        const onSaved = vi.fn();
        await openUpdateReview("style", {onBack: () => {}, onSaved, holdsUnsavedEdit: () => true});
        const savedId = await savePresetReview("style");

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(onSaved).toHaveBeenCalledWith(savedId, "Cinema HDR", false);
    });

    it("keeps the person's preset and adds the newer version beside it", async () => {
        appState.stylePresets = [{id: "42", name: "Cinema HDR"}];
        await openUpdateReview("style", {onBack: () => {}, onSaved: () => {}});
        await savePresetReview("style");

        const saved = asked.find((request) => request.url.endsWith("/style-presets/save"));
        expect(saved.form).toMatchObject({preset_id: "", name: "Cinema HDR (1)"});
        expect(saved.form.source_update).toBeUndefined();
        // The new preset takes the description the newer version came with.
        expect(saved.form.description).toBe("Marks HDR formats.");
    });

    it("says why the newer version could not be read, and tries again", async () => {
        answers["online/update"] = {status: 502, body: {ok: false, error: "presets.tabularr.com could not be reached.", problem: "unreached", passing: true}};
        await openUpdateReview("style", {onBack: () => {}});
        expect(said()).toContain("could not be reached.");
        expect(document.getElementById("style-builder-review-update").disabled).toBe(true);
    });
});

describe("what a save sends of where a preset came from", () => {
    it("sends the website's word with this server's seal", () => {
        expect(sourceFields(review())).toEqual({source_json: JSON.stringify(SOURCE), source_fingerprint: "a-print", source_seal: "a-seal"});
    });

    it("sends a file's word with the config it was read as", () => {
        const config = {rules: []};
        expect(sourceFields(review({seal: "", config}))).toEqual({source_json: JSON.stringify(SOURCE), source_config: JSON.stringify(config)});
    });

    it("sends nothing for a preset that names nobody", () => {
        expect(sourceFields(review({source: null}))).toEqual({});
    });
});
