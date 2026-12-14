import {expect, test} from "./fixtures.js";
import {applyStableStyle, imagesLoaded, preparePage, themeOf, waitForHtmxQuiet} from "./visual-helpers.js";

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

/**
 * Add Trigger asks the kind of source, then the source, then opens the wizard's tabs on
 * step 1. A custom source shows its icon where a logo would be.
 */
test("the trigger wizard asks the source on the kind picker before its tabs", async ({page}, testInfo) => {
    await preparePage(page, "/settings/triggers", themeOf(testInfo));
    await waitForHtmxQuiet(page);
    const dialog = page.locator("#webhook-setup-modal .modal-content");
    // The pointer stays where it clicked, so it moves off before each photograph.
    const pointerAway = () => page.mouse.move(0, 0);

    await page.locator("#webhook-setup-open").click();
    await expect(page.locator("#wizard-kind-picker .kind-card").first()).toBeFocused();
    await pointerAway();
    await imagesLoaded(dialog);
    await expect(dialog).toHaveScreenshot("trigger-dialog-kinds.png");

    await page.locator('#wizard-kind-picker .kind-card[data-kind="custom"]').click();
    await expect(page.locator("#webhook-setup-title")).toHaveText("Add Custom Trigger");
    await pointerAway();
    await imagesLoaded(dialog);
    await expect(dialog).toHaveScreenshot("trigger-dialog-custom.png");

    await page.locator("#wizard-back").click();
    await page.locator('#wizard-kind-picker .kind-card[data-kind="mediamanager"]').click();
    await page.locator('#wizard-kind-picker .service-tile[data-service="sonarr"]').click();
    await expect(page.locator("#wizard-task-input")).toBeFocused();
    await pointerAway();
    await imagesLoaded(dialog);
    await expect(dialog).toHaveScreenshot("trigger-dialog-step-1.png");
});
