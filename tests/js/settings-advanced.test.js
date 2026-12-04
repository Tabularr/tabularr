import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {initAdvancedSettingsToggle} from "app/settings-advanced";

vi.mock("app/toast", () => ({
    toast: {info: vi.fn(), success: vi.fn(), error: vi.fn(), warning: vi.fn()},
}));
const {toast} = await import("app/toast");

/**
 * The settings pages' "Show advanced" switch.
 *
 * Two properties carry the feature and neither is visible from the PHP side:
 *
 * - The switch flips ONE attribute. Advanced rows stay in the DOM and in the page form
 * whatever it says, because a control that posts only what it drew is how a save
 * silently deletes a hidden key's stored value. A future `remove()` here would look
 * tidier and would reintroduce that bug, so the payload is asserted, not assumed.
 * - The request is exactly four fields plus the token. The switch sits inside the page
 * form, and the reason it is a module rather than three htmx attributes is that htmx
 * would post that whole form along with it. A different payload per page.
 */
describe("Show advanced switch", () => {
    /** The markup `partials/settings/_advanced.php` renders, plus a row to hide. */
    function renderPage({checked = false} = {}) {
        document.body.innerHTML = `
            <div class="settings-page"${checked ? "" : " data-hide-advanced"}>
                <form id="settings-general-form">
                    <label class="switch settings-advanced-toggle">
                        <span class="switch-label">Show advanced</span>
                        <input type="checkbox" id="show-advanced-toggle"${checked ? " checked" : ""}
                               aria-label="Show advanced settings">
                        <span class="switch-track"><span class="switch-thumb"></span></span>
                    </label>
                    <div class="settings-row"><input name="general.theme" value="dark"></div>
                    <div class="settings-row" data-advanced><input name="logging.retention_days" value="30"></div>
                </form>
            </div>`;

        return {
            page: document.querySelector(".settings-page"),
            toggle: /** @type {HTMLInputElement} */ (document.getElementById("show-advanced-toggle")),
        };
    }

    /** Everything the page would post, exactly as the form sees it. */
    function payload() {
        return [...new FormData(document.getElementById("settings-general-form")).entries()];
    }

    beforeEach(() => {
        globalThis.fetch = vi.fn().mockResolvedValue({ok: true});
    });

    afterEach(() => {
        document.body.innerHTML = "";
        vi.clearAllMocks();
        vi.restoreAllMocks();
    });

    it("does nothing on a page that renders no switch", () => {
        document.body.innerHTML = `<div class="settings-page"><form id="settings-general-form"></form></div>`;

        expect(() => initAdvancedSettingsToggle()).not.toThrow();
        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it("shows the advanced rows and remembers the choice", async () => {
        const {page, toggle} = renderPage();
        initAdvancedSettingsToggle();

        toggle.click();
        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalled());

        expect(page.hasAttribute("data-hide-advanced")).toBe(false);

        const [url, init] = globalThis.fetch.mock.calls[0];
        expect(url).toBe("/settings/save");
        expect(init.method).toBe("POST");
        expect([...init.body.entries()]).toEqual([
            ["key", "ui.show_advanced_settings"],
            ["value", "1"],
            ["value_type", "bool"],
            ["category", "ui"],
            ["_csrf", "test-csrf"],
        ]);
    });

    it("hides them again, and posts the off state rather than deleting the key", async () => {
        const {page, toggle} = renderPage({checked: true});
        initAdvancedSettingsToggle();

        toggle.click();
        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalled());

        expect(page.hasAttribute("data-hide-advanced")).toBe(true);
        expect(Object.fromEntries(globalThis.fetch.mock.calls[0][1].body.entries()).value).toBe("0");
    });

    it("leaves the page form posting every advanced field, hidden or not", async () => {
        const {toggle} = renderPage();
        initAdvancedSettingsToggle();

        expect(payload()).toEqual([["general.theme", "dark"], ["logging.retention_days", "30"]]);

        toggle.click();
        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalled());
        toggle.click();
        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(2));

        // Hiding is a CSS concern. Nothing the switch does may narrow what a save carries.
        expect(payload()).toEqual([["general.theme", "dark"], ["logging.retention_days", "30"]]);
    });

    it("puts the switch back when the save is rejected", async () => {
        globalThis.fetch = vi.fn().mockResolvedValue({ok: false, status: 500});
        const {page, toggle} = renderPage();
        initAdvancedSettingsToggle();

        toggle.click();
        await vi.waitFor(() => expect(toast.error).toHaveBeenCalled());

        // A flipped switch the next page load will not honor is worse than no flip.
        expect(toggle.checked).toBe(false);
        expect(page.hasAttribute("data-hide-advanced")).toBe(true);
    });

    it("puts the switch back when the request never lands", async () => {
        globalThis.fetch = vi.fn().mockRejectedValue(new Error("offline"));
        const {page, toggle} = renderPage();
        initAdvancedSettingsToggle();

        toggle.click();
        await vi.waitFor(() => expect(toast.error).toHaveBeenCalled());

        expect(toggle.checked).toBe(false);
        expect(page.hasAttribute("data-hide-advanced")).toBe(true);
    });
});
