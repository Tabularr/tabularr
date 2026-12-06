/**
 * One refresh of an out-of-date library panel reads the panel once, with the shipped htmx.
 *
 * Mirrors: src/Web/Views/partials/media-panel-idle.php, src/Web/Views/partials/library-stats-panel.php
 *
 * The panel's loader and the refresh watcher inside it both read `/partials/library-panel` into
 * the loader on `libraryStatsReady`. The compute request and app/mercure fire that event at the
 * watcher while the panel is out of date, and a DOM event bubbles, so without the watcher keeping
 * it to itself the loader read the panel a second time on every refresh, two requests a minute
 * for as long as the figures stayed out of date.
 */

import {afterAll, beforeAll, describe, expect, it} from "vitest";
import {readFileSync} from "node:fs";
import path from "node:path";
import {installRealHtmx, sent} from "./support/real-htmx.js";

const VIEWS = path.resolve(__dirname, "../../src/Web/Views/partials");
const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

/**
 * @param {string} file
 * @param {string} id
 * @returns {string} the value of `hx-trigger` on the element with the id, with its PHP filled in
 */
function triggerOf(file, id) {
    const source = readFileSync(path.join(VIEWS, file), "utf8");
    const element = source.match(new RegExp(`id="${id}"[\\s\\S]*?hx-trigger="([^"]*)"`));
    expect(element, `${file} gives #${id} an hx-trigger`).not.toBeNull();
    return String(element?.[1]).replace(/<\?=[^?]*\?>/g, "75");
}

describe("the out-of-date library panel", () => {
    beforeAll(() => installRealHtmx());

    afterAll(() => {
        delete window.htmx;
        document.body.innerHTML = "";
    });

    it("reads the panel once for each libraryStatsReady fired at its watcher", async () => {
        const loader = triggerOf("media-panel-idle.php", "library-stats-panel-loader");
        const watcher = triggerOf("library-stats-panel.php", "library-stats-watcher");
        document.body.innerHTML = `<input type="hidden" id="filter-library-ids" name="library_ids" value="">
            <div id="library-stats-panel-loader" hx-get="/partials/library-panel" hx-trigger="${loader.replace("load, ", "")}"
                 hx-swap="innerHTML" hx-include="#filter-library-ids">
                <section><div id="library-stats-watcher" hx-get="/partials/library-panel" hx-trigger="${watcher}"
                     hx-target="#library-stats-panel-loader" hx-swap="innerHTML"></div></section>
            </div>`;
        window.htmx.process(document.body);
        const before = sent.length;

        window.htmx.trigger(/** @type {Element} */ (document.getElementById("library-stats-watcher")), "libraryStatsReady");
        await settle();

        expect(sent.slice(before).map((request) => `${request.method} ${request.url.replace(/\?.*$/, "")}`)).toEqual(["GET /partials/library-panel"]);
    });
});
