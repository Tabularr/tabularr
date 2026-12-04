/**
 * Tests for tag-set-arrival.js. A tag set Send to My Tabularr sent opens the Title Tags page's own review,
 * from the answer the media table left, or by asking again when there is none.
 *
 * Mirrors: web/assets/js/app/tag-set-arrival.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {confirmDialog} from "app/confirm";
import {reviewSentTagSetOnArrival} from "app/tag-set-arrival";
import {toast} from "app/toast";

vi.mock("app/confirm", () => ({confirmAsk: vi.fn(), confirmDialog: vi.fn()}));

const SET = '{"version":1,"preset_type":"tag_set","name":"Home Theater Formats"}';
const PLAN = {name: "Home Theater Formats", groups: [], tags: [], rules: [], taken: 0};

let asked;
let answers;

/** Whether this server says to ask the person before the website, as it does while Online Presets is off. */
let askFirst;

beforeEach(() => {
    document.body.innerHTML = '<div id="ttag-set-review-modal" class="modal-backdrop" hidden><div id="ttag-set-review"></div><input id="ttag-set-review-json"></div>';
    asked = [];
    answers = {
        "online/link": {ok: true, data: {kind: "tag_set", named: true, file: SET}},
        "tags/sets/preview": {ok: true, data: {source: "file", entry: {name: ""}, json: SET, refused: "", made_with: "", maker: "", plan: PLAN}},
    };
    vi.stubGlobal("fetch", vi.fn(async (url, init = {}) => {
        const form = init.body instanceof URLSearchParams || init.body instanceof FormData ? Object.fromEntries(init.body) : {};
        asked.push({url: String(url), form});
        const body = form.arrival === "1" ? {ok: true, data: {ask_first: askFirst}} : answers[Object.keys(answers).find((end) => String(url).includes(end))];
        return {ok: body.ok, status: body.ok ? 200 : 502, headers: {get: () => "application/json"}, json: async () => body, text: async () => JSON.stringify(body)};
    }));
    sessionStorage.clear();
    askFirst = false;
    vi.mocked(confirmDialog).mockReset();
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    document.body.replaceChildren();
});

describe("a tag set the website sent", () => {
    it("opens the Title Tags review with the answer the media table left, and asks the website nothing", async () => {
        sessionStorage.setItem("tabularr.sent-tag-set", JSON.stringify({id: "a1b2c3d4", file: SET}));
        await reviewSentTagSetOnArrival("a1b2c3d4");

        expect(asked.map((request) => request.url)).toEqual(["/ui/tags/sets/preview"]);
        expect(asked[0].form).toMatchObject({source: "file", set_json: SET});
        expect(document.getElementById("ttag-set-review-json").value).toBe(SET);
        expect(document.getElementById("ttag-set-review-modal").hidden).toBe(false);
        expect(sessionStorage.getItem("tabularr.sent-tag-set")).toBeNull();
        expect(document.getElementById("ttag-set-review").textContent).toContain("You sent it from presets.tabularr.com.");
    });

    it("asks for the set again when the answer was another set's, and imports nothing", async () => {
        sessionStorage.setItem("tabularr.sent-tag-set", JSON.stringify({id: "ffffffff", file: "{}"}));
        await reviewSentTagSetOnArrival("a1b2c3d4");

        expect(asked.map((request) => request.url)).toEqual(["/ui/media/presets/online/link", "/ui/media/presets/online/link", "/ui/tags/sets/preview"]);
        expect(asked.slice(0, 2).map((request) => [request.form.link, request.form.arrival])).toEqual([["https://presets.tabularr.com/p/a1b2c3d4", "1"], ["https://presets.tabularr.com/p/a1b2c3d4", undefined]]);
        expect(confirmDialog).not.toHaveBeenCalled();
        expect(asked.some((request) => request.url.includes("sets/import"))).toBe(false);
    });

    it("asks the person before the website with Online Presets off, when the address came with no answer", async () => {
        askFirst = true;
        vi.mocked(confirmDialog).mockResolvedValue(false);
        await reviewSentTagSetOnArrival("a1b2c3d4");

        expect(asked.map((request) => request.form.arrival)).toEqual(["1"]);
        expect(vi.mocked(confirmDialog).mock.calls[0][0]).toMatchObject({title: "Ask presets.tabularr.com for This Tag Set?", okLabel: "Ask the Website", initialFocus: "cancel"});
        expect(document.getElementById("ttag-set-review-modal").hidden).toBe(true);

        vi.mocked(confirmDialog).mockResolvedValue(true);
        await reviewSentTagSetOnArrival("a1b2c3d4");
        expect(asked.map((request) => request.url).slice(1)).toEqual(["/ui/media/presets/online/link", "/ui/media/presets/online/link", "/ui/tags/sets/preview"]);
        expect(document.getElementById("ttag-set-review-modal").hidden).toBe(false);
    });

    it("says why a set cannot be imported", async () => {
        answers["tags/sets/preview"] = {ok: true, data: {...answers["tags/sets/preview"].data, refused: "A tag set never carries a connection.", plan: null}};
        const error = vi.spyOn(toast, "error").mockImplementation(() => {});
        await reviewSentTagSetOnArrival("a1b2c3d4");

        expect(error).toHaveBeenCalledWith("A tag set never carries a connection. It cannot be imported.");
        expect(document.getElementById("ttag-set-review-modal").hidden).toBe(true);
    });

    it("asks nothing for an address that holds no set's id", async () => {
        for (const sent of ["", "A1B2C3D4", "../x"]) {
            await reviewSentTagSetOnArrival(sent);
        }
        expect(asked).toEqual([]);
    });
});
