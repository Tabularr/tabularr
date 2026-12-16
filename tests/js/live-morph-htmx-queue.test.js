/**
 * What the shipped htmx sends after a live region was patched: reading a region's inside after its
 * own swap keeps the requests `hx-sync` queued behind it, and no button keeps the request of the
 * button it took the place of.
 *
 * Mirrors: web/assets/js/app/live-morph.js
 */

import {afterAll, beforeAll, describe, expect, it} from "vitest";
import {patchLiveRegion, processInside} from "app/live-morph";
import {installRealHtmx, sent, unanswered} from "./support/real-htmx.js";

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

describe("processInside", () => {
    beforeAll(() => installRealHtmx());

    afterAll(() => {
        delete window.htmx;
        document.body.innerHTML = "";
    });

    it("reads a region's new inside during its swap and keeps the request queued behind it", async () => {
        document.body.innerHTML = `<div id="region" class="list" hx-get="/list" hx-trigger="refresh" hx-swap="innerHTML"
            hx-sync="this:queue all"><p>old</p></div>`;
        const region = /** @type {HTMLElement} */ (document.getElementById("region"));
        window.htmx.process(document.body);
        // A swap's scripts read the region as the page's afterSwap listeners do.
        region.addEventListener("htmx:afterSwap", () => processInside(region));

        window.htmx.trigger(region, "refresh");
        window.htmx.ajax("POST", "/change", {source: region, target: region, swap: "innerHTML"});
        await settle();
        unanswered("GET").forEach((request) => request.answer('<p hx-get="/more" hx-trigger="click">first</p>'));
        await settle();

        expect(sent.map((request) => `${request.method} ${request.url}`)).toEqual(["GET /list", "POST /change"]);
        unanswered("POST").forEach((request) => request.answer("<p>second</p>"));
        await settle();
        expect(region.textContent).toBe("second");
    });

    it("has HTMX read the attributes the new inside brought", async () => {
        document.body.innerHTML = '<div id="region"></div>';
        const region = /** @type {HTMLElement} */ (document.getElementById("region"));
        region.innerHTML = '<button id="more" hx-get="/more">More</button>';

        processInside(region);
        /** @type {HTMLElement} */ (document.getElementById("more")).click();
        await settle();

        expect(sent.at(-1)?.url).toBe("/more");
    });

    it("never leaves the request of a button on the button that takes its place", async () => {
        document.body.innerHTML = '<div id="footer" data-live-morph><div><button type="button" hx-post="/run-for-real" hx-swap="none">Run for Real</button></div></div>';
        const footer = /** @type {HTMLElement} */ (document.getElementById("footer"));
        window.htmx.process(document.body);
        const before = sent.length;

        patchLiveRegion(footer, '<div><button type="button" data-action="edit-options">Edit Options</button><button type="button" hx-post="/run-for-real" hx-swap="none">Run for Real</button></div>');
        const [edit, real] = Array.from(footer.querySelectorAll("button"));
        edit.click();
        await settle();
        expect(sent.slice(before)).toEqual([]);

        real.click();
        await settle();
        expect(sent.slice(before).map((request) => `${request.method} ${request.url}`)).toEqual(["POST /run-for-real"]);
    });

    it("never leaves the request of a button with an id on the button of the same id that has none", async () => {
        document.body.innerHTML = '<div id="footer" data-live-morph><div><button id="next" type="button" hx-post="/stop" hx-swap="none">Stop</button><p>tail</p></div></div>';
        const footer = /** @type {HTMLElement} */ (document.getElementById("footer"));
        window.htmx.process(document.body);
        const before = sent.length;

        patchLiveRegion(footer, '<div><button id="next" type="button" data-action="open">Open</button><p>tail</p></div>');
        expect(footer.innerHTML).toBe('<div><button id="next" type="button" data-action="open">Open</button><p>tail</p></div>');
        /** @type {HTMLElement} */ (document.getElementById("next")).click();
        await settle();
        expect(sent.slice(before)).toEqual([]);
    });
});
