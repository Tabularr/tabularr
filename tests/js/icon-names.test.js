import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {initIconNames} from "app/icon-names";

describe("The names of links that show only their icon", () => {
    /** @type {(() => void)[]} */
    let listeners = [];
    const query = {matches: true, addEventListener: (/** @type {string} */ _type, /** @type {() => void} */ listener) => listeners.push(listener)};
    const original = window.matchMedia;

    beforeEach(() => {
        listeners = [];
        query.matches = true;
        window.matchMedia = /** @type {any} */ (() => query);
        document.body.innerHTML = `
            <a id="page" href="/settings/logs" aria-label="Logs" data-icon-name="Logs"><i></i><span>Logs</span></a>
            <a id="step" href="/setup/libraries" data-icon-name="Libraries"><span data-icon-state> 4 libraries </span></a>`;
    });

    afterEach(() => {
        window.matchMedia = original;
        document.body.innerHTML = "";
    });

    /** @param {string} id */
    function link(id) {
        return /** @type {HTMLElement} */ (document.getElementById(id));
    }

    it("gives each link a tooltip and an accessible name while only icons show", () => {
        initIconNames();

        expect([link("page").dataset.tooltip, link("page").getAttribute("aria-label")]).toEqual(["Logs", "Logs"]);
        expect(link("step").dataset.tooltip).toBe("Libraries: 4 libraries");
        expect(link("step").getAttribute("aria-label")).toBe("Libraries: 4 libraries");
    });

    it("leaves the links as the server wrote them once their names show", () => {
        initIconNames();
        query.matches = false;
        listeners.forEach((listener) => listener());

        expect([link("page").dataset.tooltip, link("page").getAttribute("aria-label")]).toEqual([undefined, "Logs"]);
        expect([link("step").dataset.tooltip, link("step").hasAttribute("aria-label")]).toEqual([undefined, false]);
    });
});
