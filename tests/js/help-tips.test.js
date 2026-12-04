/**
 * Tests for the X that hides a tip for good.
 *
 * Mirrors: web/assets/js/app/help-tips.js
 */
import {beforeEach, describe, expect, it, vi} from "vitest";
import {calloutHtml} from "app/callout";
import {hideTip} from "app/help-tips";

const TIP = {id: "edit-tracks.selector", key: "help.edit-tracks.selector"};

beforeEach(() => {
    document.body.innerHTML = '<div role="dialog"><p>Above.</p>'
        + calloutHtml("Check a row.", {tone: "guide", icon: "guide", tip: TIP, attributes: {id: "first"}})
        + "<p>Below.</p></div>"
        + calloutHtml("Check a row.", {tone: "guide", icon: "guide", tip: TIP, attributes: {id: "second"}});
});

/** @param {number} status */
const answering = (status) => vi.fn(async () => new Response("", {status}));

describe("hideTip()", () => {
    it("posts the tip's stored key and removes every copy of the tip", async () => {
        const fetchImpl = answering(200);

        const kept = await hideTip(/** @type {HTMLElement} */ (document.querySelector("#first .callout-hide")), fetchImpl);

        expect(kept).toBe(true);
        expect(fetchImpl).toHaveBeenCalledTimes(1);
        const [url, init] = fetchImpl.mock.calls[0];
        expect(url).toBe("/notices/dismiss");
        expect(init.method).toBe("POST");
        expect(/** @type {FormData} */ (init.body).get("key")).toBe("help.edit-tracks.selector");
        expect(document.querySelector("[data-help-tip]")).toBeNull();
    });

    it("moves the focus to the dialog that held the tip", async () => {
        const button = /** @type {HTMLElement} */ (document.querySelector("#first .callout-hide"));
        button.focus();

        await hideTip(button, answering(200));

        expect(document.activeElement).toBe(document.querySelector('[role="dialog"]'));
    });

    it("puts each copy back where it was when the server refuses the dismissal", async () => {
        const kept = await hideTip(/** @type {HTMLElement} */ (document.querySelector("#first .callout-hide")), answering(400));

        expect(kept).toBe(false);
        expect(document.querySelector("#first")?.previousElementSibling?.textContent).toBe("Above.");
        expect(document.querySelector("#first")?.nextElementSibling?.textContent).toBe("Below.");
        expect(document.querySelector("#second")?.parentElement).toBe(document.body);
    });

    it("puts the tip back when the request never answers", async () => {
        const kept = await hideTip(/** @type {HTMLElement} */ (document.querySelector("#second .callout-hide")), vi.fn(async () => {
            throw new TypeError("offline");
        }));

        expect(kept).toBe(false);
        expect(document.querySelectorAll("[data-help-tip]")).toHaveLength(2);
    });
});
