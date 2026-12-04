/**
 * The development-mode report of a native title a page draws outside a clipped value.
 *
 * A title built at run time from a server message, a provider's text, or anything else no
 * source scan can read reaches the page without passing the lint rule or the PHP guard. With
 * `development_mode` on, app/tooltip finds each one as it appears, logs a console error, and
 * sends a report the server records as a warning, which the Events page lists. The checks read
 * where a title sits and never what it says.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

const requestJson = vi.fn(async () => ({ok: true, data: null, message: "", status: 204}));
vi.mock("app/json-request", () => ({requestJson}));

const {watchNativeTitles, NATIVE_TITLE_REPORT_URL} = await import("app/tooltip");

/** Lets a MutationObserver deliver what it saw. */
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

describe("the native title report", () => {
    /** @type {(() => void) | null} */
    let stop = null;
    /** @type {import("vitest").MockInstance} */
    let consoleError;

    beforeEach(() => {
        requestJson.mockClear();
        consoleError = vi.spyOn(console, "error").mockImplementation(() => {});
        document.body.dataset.developmentMode = "1";
    });

    afterEach(() => {
        stop?.();
        stop = null;
        consoleError.mockRestore();
        delete document.body.dataset.developmentMode;
        document.body.innerHTML = "";
    });

    it("reports a title already on the page, with the page and the element's opening tag", () => {
        document.body.innerHTML = '<button type="button" class="btn" title="Opens the connection">Open</button>';
        stop = watchNativeTitles();

        expect(consoleError).toHaveBeenCalledTimes(1);
        expect(requestJson).toHaveBeenCalledWith(NATIVE_TITLE_REPORT_URL, {json: {
            page: window.location.pathname,
            element: '<button type="button" class="btn" title="Opens the connection">',
        }});
    });

    it("reports a title a script sets later, by attribute or by a new element", async () => {
        document.body.innerHTML = '<span id="status">Ready</span>';
        stop = watchNativeTitles();
        /** @type {HTMLElement} */ (document.getElementById("status")).setAttribute("title", "The server said no");
        document.body.insertAdjacentHTML("beforeend", '<div><b title="Inside a new element">x</b></div>');
        await settle();

        expect(requestJson).toHaveBeenCalledTimes(2);
    });

    it("passes a clipped value marked by app/value-title, and an SVG title element", async () => {
        document.body.innerHTML = '<span title="A long file name.mkv" data-title-value>A long…</span>'
            + "<svg><title>Close</title></svg>";
        stop = watchNativeTitles();
        await settle();

        expect(requestJson).not.toHaveBeenCalled();
        expect(consoleError).not.toHaveBeenCalled();
    });

    it("reports one element once, however often its title changes", async () => {
        document.body.innerHTML = '<span id="s" title="one">x</span>';
        stop = watchNativeTitles();
        /** @type {HTMLElement} */ (document.getElementById("s")).setAttribute("title", "two");
        await settle();

        expect(requestJson).toHaveBeenCalledTimes(1);
    });

    it("does nothing without development mode", async () => {
        delete document.body.dataset.developmentMode;
        document.body.innerHTML = '<span title="Help">x</span>';
        stop = watchNativeTitles();
        document.body.insertAdjacentHTML("beforeend", '<b title="More help">y</b>');
        await settle();

        expect(requestJson).not.toHaveBeenCalled();
        expect(consoleError).not.toHaveBeenCalled();
    });
});
