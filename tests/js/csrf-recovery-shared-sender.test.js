/**
 * A request refused for a stale token is the one sent again, when its element has sent or
 * queued another request since, with the shipped htmx.
 *
 * Mirrors: web/assets/js/app/csrf-recovery.js
 */

import {afterAll, beforeAll, describe, expect, it, vi} from "vitest";
import {installHtmxCsrfRecovery} from "app/csrf-recovery";
import {installRealHtmx, sent, unanswered} from "./support/real-htmx.js";

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));
const STALE = JSON.stringify({ok: false, code: "csrf", error: "This request could not be verified."});

describe("a stale token on an element that sends more than one request", () => {
    beforeAll(() => {
        installRealHtmx();
        vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ok: true, data: {token: "fresh"}}), {
            status: 200,
            headers: {"Content-Type": "application/json"},
        })));
        installHtmxCsrfRecovery();
    });

    afterAll(() => {
        vi.unstubAllGlobals();
        delete window.htmx;
        document.body.innerHTML = "";
    });

    it("sends the refused change again, and not the refresh queued behind it", async () => {
        document.body.innerHTML = `<div id="list" hx-get="/list" hx-trigger="refresh" hx-swap="innerHTML"
            hx-sync="this:queue all"><p>old</p></div>`;
        const list = /** @type {HTMLElement} */ (document.getElementById("list"));
        window.htmx.process(document.body);

        window.htmx.ajax("POST", "/toggle", {source: list, target: list, swap: "innerHTML", values: {id: "1"}});
        window.htmx.trigger(list, "refresh");
        await settle();
        unanswered("POST").forEach((request) => request.answer(STALE, 403));
        await settle();
        unanswered("GET").forEach((request) => request.answer("<p>old</p>"));
        await settle();
        unanswered("GET").forEach((request) => request.answer("<p>old</p>"));
        unanswered("POST").forEach((request) => request.answer("<p>new</p>"));
        await settle();

        expect(sent.map((request) => `${request.method} ${request.url}`)).toEqual(["POST /toggle", "GET /list", "POST /toggle"]);
        expect(list.textContent).toBe("new");
    });

    it("sends each of two refused changes again once, the second having waited behind the first", async () => {
        sent.length = 0;
        document.body.innerHTML = '<div id="list" hx-sync="this:queue all"><p>old</p></div>';
        const list = /** @type {HTMLElement} */ (document.getElementById("list"));
        window.htmx.process(document.body);
        const accepted = [];

        window.htmx.ajax("POST", "/toggle", {source: list, target: list, swap: "innerHTML", values: {id: "1"}});
        window.htmx.ajax("POST", "/run-now", {source: list, target: list, swap: "innerHTML", values: {id: "2"}});
        // The server refuses the first try of each and takes the second.
        for (let round = 0; round < 6; round++) {
            await settle();
            unanswered("POST").forEach((request) => {
                const again = sent.filter((earlier) => earlier.url === request.url).length > 1;
                if (again) {
                    accepted.push(request.url);
                }
                request.answer(again ? "<p>new</p>" : STALE, again ? 200 : 403);
            });
        }

        expect(accepted.sort()).toEqual(["/run-now", "/toggle"]);
        expect(sent.map((request) => request.url).sort()).toEqual(["/run-now", "/run-now", "/toggle", "/toggle"]);
    });
});
