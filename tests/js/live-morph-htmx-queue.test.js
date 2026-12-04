/**
 * Reading a region's inside after its own swap keeps the requests `hx-sync` queued behind it,
 * with the shipped htmx.
 *
 * Mirrors: web/assets/js/app/live-morph.js
 */

import {afterAll, beforeAll, describe, expect, it} from "vitest";
import {processInside} from "app/live-morph";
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
});
