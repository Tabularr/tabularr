import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {initDeveloperSettings} from "app/settings-developer";

describe("Developer settings inventory", () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <input id="developer-settings-search" type="search">
            <details data-settings-group open>
                <div data-settings-search="ui theme app_settings light">Theme</div>
            </details>
            <details data-settings-group open>
                <div data-settings-search="internal config_sync hash">Sync marker</div>
            </details>
            <div id="developer-settings-empty" hidden>No matches</div>`;
    });

    afterEach(() => {
        document.body.innerHTML = "";
    });

    it("filters rows and hides groups without matches", () => {
        initDeveloperSettings();
        const input = /** @type {HTMLInputElement} */ (document.getElementById("developer-settings-search"));
        const groups = document.querySelectorAll("[data-settings-group]");

        input.value = "config_sync";
        input.dispatchEvent(new Event("input"));

        expect(groups[0].hasAttribute("hidden")).toBe(true);
        expect(groups[1].hasAttribute("hidden")).toBe(false);
        expect(document.getElementById("developer-settings-empty")?.hasAttribute("hidden")).toBe(true);
    });

    it("shows the empty result and binds only once", () => {
        initDeveloperSettings();
        initDeveloperSettings();
        const input = /** @type {HTMLInputElement} */ (document.getElementById("developer-settings-search"));

        input.value = "missing";
        input.dispatchEvent(new Event("input"));

        expect(document.getElementById("developer-settings-empty")?.hasAttribute("hidden")).toBe(false);
    });
});
