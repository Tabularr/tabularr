/**
 * Tests for preset-share.js. Share… checks a preset in the app and opens the website's form with the preset
 * after the `#` of its address, which a browser never sends.
 *
 * Mirrors: web/assets/js/app/preset-share.js
 */

import {readFileSync} from "node:fs";
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {continuePresetShare, openPresetShare, openTagSetShare, shareAddress, SHARE_FORM} from "app/preset-share";
import {appState} from "app/state";
import {toast} from "app/toast";

const EVIL = '"><img src=x onerror=alert(1)>';
const FILE = {version: 1, made_with: "0.1.0-beta", preset_type: "filter", name: "Quiet Ratings", config: {rules: [], additional_files: ""}};

/** What the server answers, by the end of the address, and what was asked of it. */
let answers;
let asked;
let opened;

const settle = async () => {
    for (let i = 0; i < 5; i++) {
        await Promise.resolve();
        await new Promise((done) => setTimeout(done));
    }
};

beforeEach(() => {
    appState.csrfToken = "";
    document.body.innerHTML = '<div id="filter-builder-modal" data-builder="filter"><input id="filter-builder-preset-id" value="7"></div>';
    asked = [];
    opened = [];
    answers = {
        "filter-presets/export": {status: 200, body: {ok: true, data: FILE}},
        "presets/share": {status: 200, body: {ok: true, data: {passes: true, said: "Passes the website’s checks: 3 rules, on fields this version has.", categories: ["Audio", "Video"], description: "Finds the quiet ones.", category: "Video", license: "CC-BY-4.0"}}},
    };
    vi.stubGlobal("fetch", vi.fn(async (url, init = {}) => {
        asked.push({url: String(url), form: init.body instanceof URLSearchParams || init.body instanceof FormData ? Object.fromEntries(init.body) : Object.fromEntries(new URLSearchParams(String(init.body || "")))});
        const answer = answers[Object.keys(answers).find((end) => String(url).includes(end))];
        return {ok: answer.status < 400, status: answer.status, headers: {get: () => "application/json"}, json: async () => answer.body, text: async () => JSON.stringify(answer.body)};
    }));
    vi.spyOn(window, "open").mockImplementation((url, target, features) => {
        opened.push({url, target, features});
        return null;
    });
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    document.querySelectorAll(".modal-backdrop").forEach((backdrop) => backdrop.remove());
    document.body.replaceChildren();
});

const dialog = () => document.querySelector(".modal-backdrop");

/** What follows `#share=`, read as the website's form reads it in presets/public/assets/presets.js. */
const shared = (/** @type {string} */ address) => {
    const packed = address.split("#share=")[1].replace(/-/g, "+").replace(/_/g, "/");
    return JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(packed), (c) => c.charCodeAt(0))));
};

/** The website's own script, which fills its Submit form from the address it opens on. */
const WEBSITE_SCRIPT = readFileSync("presets/public/assets/presets.js", "utf8");
const said = () => dialog().textContent.replace(/ /g, " ");

describe("Share…", () => {
    it("puts the preset and what the person said after the # of the website's form, as the form reads it", () => {
        const address = shareAddress({file: JSON.stringify(FILE), name: "Quiet & Ratings", kind: "filter", description: "It finds. ‮ ✓ 日本", category: "Video", license: "CC0-1.0", words: "quiet, ratings"});

        expect(address.startsWith(SHARE_FORM + "#share=")).toBe(true);
        expect(address).not.toContain("?");
        expect(shared(address)).toEqual({v: 1, file: JSON.stringify(FILE), description: "It finds. ‮ ✓ 日本", category: "Video", license: "CC0-1.0", words: "quiet, ratings"});
    });

    it("fills the website's own form, which runs the website's script on the address", () => {
        const address = shareAddress({file: JSON.stringify(FILE, null, 2), name: "Quiet Ratings", kind: "filter", description: "Finds the quiet ones.", category: "Video", license: "CC-BY-4.0", words: "quiet"});
        document.body.innerHTML = '<p data-share-note hidden></p><textarea id="ps-preset"></textarea><textarea id="ps-description"></textarea><input id="ps-words">'
            + '<select id="ps-category"><option value=""></option><option value="Video">Video</option></select>'
            + '<input type="radio" name="license" value="CC0-1.0"><input type="radio" name="license" value="CC-BY-4.0">';
        history.replaceState(null, "", "/submit#" + address.split("#")[1]);
        sessionStorage.clear();
        new Function(WEBSITE_SCRIPT)();

        expect(JSON.parse(document.getElementById("ps-preset").value)).toEqual(FILE);
        expect([document.getElementById("ps-description").value, document.getElementById("ps-words").value, document.getElementById("ps-category").value]).toEqual(["Finds the quiet ones.", "quiet", "Video"]);
        expect(document.querySelector('input[name="license"]:checked').value).toBe("CC-BY-4.0");
        expect(document.querySelector("[data-share-note]").hidden).toBe(false);
        history.replaceState(null, "", "/");
    });

    it("checks the exported preset in the app and opens the form in a new tab", async () => {
        await openPresetShare("filter");

        expect(asked.map((request) => request.url)).toEqual(["/ui/media/filter-presets/export", "/ui/media/presets/share"]);
        expect(JSON.parse(asked[1].form.file)).toEqual(FILE);
        expect(said()).toContain("Share \u2068Quiet Ratings\u2069");
        expect(said()).toContain("Passes the website’s checks: 3 rules");
        expect(dialog().querySelector("#preset-share-description").value).toBe("Finds the quiet ones.");
        expect(dialog().querySelector('input[name="preset-share-license"]:checked').value).toBe("CC-BY-4.0");

        continuePresetShare();
        await settle();
        expect(opened).toHaveLength(1);
        expect(opened[0].target).toBe("_blank");
        expect(opened[0].features).toContain("noopener");
        const read = shared(opened[0].url);
        expect([read.description, read.category, read.license, JSON.parse(read.file).name]).toEqual(["Finds the quiet ones.", "Video", "CC-BY-4.0", "Quiet Ratings"]);
        expect(dialog()).toBeNull();
        expect(asked).toHaveLength(2);
    });

    it("offers no Continue for a preset the website's checks would refuse", async () => {
        answers["presets/share"].body.data = {...answers["presets/share"].body.data, passes: false, said: "It would not pass the website’s checks."};
        await openPresetShare("filter");

        expect(dialog().querySelector("#preset-share-go").disabled).toBe(true);
        expect(said()).toContain("It would not pass");
    });

    it("asks for a description before it opens anything", async () => {
        answers["presets/share"].body.data = {...answers["presets/share"].body.data, description: ""};
        await openPresetShare("filter");
        continuePresetShare();

        expect(opened).toEqual([]);
        expect(said()).toContain("Say what the preset does.");
    });

    it("carries the search words the preset came with", async () => {
        answers["presets/share"].body.data = {...answers["presets/share"].body.data, words: "quiet, loudness"};
        await openPresetShare("filter");
        continuePresetShare();

        expect(shared(opened[0].url).words).toBe("quiet, loudness");
    });

    /** The website takes as long a description as a preset holds, so Share carries the longest whole. */
    it("carries a description as long as a preset holds", async () => {
        answers["presets/share"].body.data = {...answers["presets/share"].body.data, description: "x".repeat(400)};
        await openPresetShare("filter");
        continuePresetShare();

        expect(opened).toHaveLength(1);
        expect(shared(opened[0].url).description).toHaveLength(400);
    });

    it("opens nothing for a description longer than the website takes", async () => {
        answers["presets/share"].body.data = {...answers["presets/share"].body.data, description: "x".repeat(401)};
        await openPresetShare("filter");
        continuePresetShare();

        expect(opened).toEqual([]);
        expect(said()).toContain("The description is too long.");
    });

    it("opens nothing the website's form would not read, and says what to do instead", async () => {
        // Text that does not compress: each character is three bytes, and base64 makes four of every three.
        answers["filter-presets/export"].body.data = {...FILE, name: "Wide", config: {rules: [], additional_files: "", pad: "日".repeat(22_500)}};
        await openPresetShare("filter");
        continuePresetShare();

        expect(opened).toEqual([]);
        expect(said()).toContain("too large to carry in an address");
    });

    it("asks for a column preset or a filter to be saved first", async () => {
        document.getElementById("filter-builder-preset-id").value = "";
        const warning = vi.spyOn(toast, "warning").mockImplementation(() => {});
        await openPresetShare("filter");

        expect(warning).toHaveBeenCalledWith("Save the preset before you share it.");
        expect(asked).toEqual([]);
    });

    it("shares the tag set Export Tag Set wrote, as its own kind", async () => {
        document.body.insertAdjacentHTML("beforeend", '<input id="ttag-set-export-name" value="Home Theater Formats"><textarea id="ttag-set-export-json">{"preset_type":"tag_set"}</textarea>');
        await openTagSetShare();
        continuePresetShare();

        expect(asked.map((request) => [request.url, request.form.type])).toEqual([["/ui/media/presets/share", "tag_set"]]);
        expect(shared(opened[0].url).file).toBe('{"preset_type":"tag_set"}');
    });

    it("asks for a tag or rule in Export Tag Set itself when Share is pressed before a set is written", async () => {
        document.body.insertAdjacentHTML("beforeend", '<div id="ttag-set-export-modal"><span class="inline-status" data-ttag-message></span><input id="ttag-set-export-name" value="Empty"><textarea id="ttag-set-export-json"></textarea></div>');
        await openTagSetShare();

        expect(document.querySelector("#ttag-set-export-modal [data-ttag-message]")?.textContent).toBe("Pick at least one tag or rule.");
        expect(asked).toEqual([]);
    });

    it("writes nothing a preset says as markup", async () => {
        answers["filter-presets/export"].body.data = {...FILE, name: EVIL};
        answers["presets/share"].body.data = {...answers["presets/share"].body.data, description: EVIL, categories: [EVIL], category: EVIL, said: EVIL};
        await openPresetShare("filter");

        expect(document.querySelectorAll(".modal-backdrop img, .modal-backdrop [onerror]")).toHaveLength(0);
        expect(said()).toContain(EVIL);
    });
});
