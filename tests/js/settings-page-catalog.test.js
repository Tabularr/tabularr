import {beforeAll, describe, expect, it, vi} from "vitest";
import {initSettingsForms} from "app/settings-form";
import {initAdvancedSettingsToggle} from "app/settings-advanced";
import {initAutomaticSettingFields} from "app/settings-automatic";
import {initSettingsRail} from "app/settings-rail";
import {initSettingsSearch} from "app/settings-search";
import {registerSettingsPageInitializers} from "app/settings-page-catalog";

const {registerPageInit} = vi.hoisted(() => ({registerPageInit: vi.fn()}));

vi.mock("app/page-init", async (importOriginal) => ({
    ...await importOriginal(),
    registerPageInit,
}));

/** A page supplied by the server joins the shared initializers without a JavaScript list edit. */
describe("settings catalog registrations", () => {
    const suppliedPages = ["general", "developer", "new-settings-page"];

    beforeAll(() => {
        registerSettingsPageInitializers(suppliedPages);
    });

    it.each(suppliedPages)("registers the shared controls on %s", (pageId) => {
        for (const init of [initSettingsRail, initSettingsSearch, initAdvancedSettingsToggle, initAutomaticSettingFields]) {
            expect(registerPageInit).toHaveBeenCalledWith(pageId, init);
            expect(registerPageInit.mock.calls.filter(([page, fn]) => page === pageId && fn === init)).toHaveLength(1);
        }
    });

    it("registers the not-found search explicitly", () => {
        expect(registerPageInit).toHaveBeenCalledWith("none", initSettingsSearch);
        for (const init of [initSettingsRail, initAdvancedSettingsToggle, initAutomaticSettingFields, initSettingsForms]) {
            expect(registerPageInit).not.toHaveBeenCalledWith("none", init);
        }
    });

    it("keeps file-icons explicit outside the catalog", () => {
        expect(registerPageInit).toHaveBeenCalledWith("file-icons", initSettingsForms);
        for (const init of [initSettingsRail, initSettingsSearch, initAdvancedSettingsToggle, initAutomaticSettingFields]) {
            expect(registerPageInit).not.toHaveBeenCalledWith("file-icons", init);
        }
    });

    it("keeps document-level form listeners on their explicit pages", () => {
        expect(registerPageInit).toHaveBeenCalledWith("general", initSettingsForms);
        expect(registerPageInit).not.toHaveBeenCalledWith("new-settings-page", initSettingsForms);
    });
});
