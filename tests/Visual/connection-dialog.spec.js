import {expect, test} from "./fixtures.js";
import {applyStableStyle, preparePage, themeOf, waitForHtmxQuiet} from "./visual-helpers.js";

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

/**
 * Add Connection asks the kind, then the service, then the form, each a page of its own.
 */
test("the connection dialog asks the kind, then the service, then the form", async ({page}, testInfo) => {
    await preparePage(page, "/settings/connections", themeOf(testInfo));
    await waitForHtmxQuiet(page);
    const dialog = page.locator("#connection-modal .modal-content");
    // The pointer stays where it clicked, over the next page's tile, so it moves off before
    // each photograph rather than leave one tile in its hover color.
    const pointerAway = () => page.mouse.move(0, 0);

    await page.locator("#add-connection-btn").click();
    await expect(page.locator(".kind-card").first()).toBeFocused();
    await pointerAway();
    await expect(dialog).toHaveScreenshot("connection-dialog-kinds.png");

    await page.locator('.kind-card[data-kind="mediaserver"]').click();
    await expect(page.locator("#connection-modal-title")).toHaveText("Add Media Server");
    await pointerAway();
    await expect(dialog).toHaveScreenshot("connection-dialog-services.png");

    await page.locator('.service-tile[data-service="plex"]').click();
    await expect(page.locator("#connection-name")).toHaveValue("Plex");
    await pointerAway();
    await expect(dialog).toHaveScreenshot("connection-dialog-form.png");
});
