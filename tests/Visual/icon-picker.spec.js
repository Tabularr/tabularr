import {expect, test} from "./fixtures.js";
import {
    applyStableStyle,
    expectContained,
    expectNoPageOverflow,
    gridFileId,
    preparePage,
    themeOf,
    waitForMediaUi,
} from "./visual-helpers.js";

const MEDIA_URL = "/media?sort=filename&dir=asc";

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

test("style builder icon picker", async ({page}, testInfo) => {
    await preparePage(page, MEDIA_URL, themeOf(testInfo));
    await waitForMediaUi(page, "openStyleBuilder");
    await page.evaluate(() => window.mediaUi.openStyleBuilder("9006"));

    const styleTrigger = page.locator(".style-builder-icon-trigger").first();
    await expect(styleTrigger.locator("[data-icon-picker-preview]")).toHaveCount(1);
    await expect(page.locator('[data-color-target="iconColor"] i').first()).toHaveClass(/fa-fill-drip/);
    await expect(styleTrigger).toHaveAttribute("aria-expanded", "false");
    await styleTrigger.click();
    const picker = page.locator(".icon-picker-panel:not([hidden])");
    await expect(picker).toBeVisible();
    await expect(picker.locator(".icon-search-item")).toHaveCount(96);
    await expectContained(picker, page);
    await expectNoPageOverflow(page);

    await expect(page).toHaveScreenshot("style-builder-icon-picker.png", {fullPage: false});
});

test("title tag icon picker", async ({page}, testInfo) => {
    // The New Tag dialog lives on the media page, opened from a title's tag editor.
    await preparePage(page, MEDIA_URL, themeOf(testInfo));
    await waitForMediaUi(page, "openDetailForFile");
    const fileId = await gridFileId(page, "Beacon Harbor");
    await page.evaluate((id) => window.mediaUi.openDetailForFile(id), fileId);
    await expect(page.locator("#media-detail-panel")).toContainText("Beacon Harbor");
    await page.evaluate(() => window.htmx.ajax("GET", "/partials/title/9002/tags?edit=1", {
        target: "#title-tag-dialog-mount", swap: "innerHTML",
    }));
    await page.locator(".title-tag-dialog-backdrop [data-ttag-new-tag]").click();
    await expect(page.locator("#ttag-tag-modal")).toBeVisible();
    await expect(page.locator("#ttag-icon-quick-picks [data-icon-picker-quick]")).toHaveCount(18);
    await expect(page.locator("#ttag-tag-modal [data-icon-picker-clear]")).toBeHidden();

    await expect(page.locator("#ttag-icon-more")).toHaveAttribute("aria-expanded", "false");
    await page.locator("#ttag-icon-more").click();
    const picker = page.locator(".icon-picker-panel:not([hidden])");
    await expect(picker).toBeVisible();
    await expect(picker.locator(".icon-search-item")).toHaveCount(96);
    await expectContained(picker, page);
    await expectNoPageOverflow(page);

    await expect(page).toHaveScreenshot("title-tag-icon-picker.png", {fullPage: false});
});

test("favorite path icon picker", async ({page}, testInfo) => {
    await preparePage(page, MEDIA_URL, themeOf(testInfo));
    await page.locator("#path-nav-favorites-btn").click();
    await page.locator('[data-path-list-action="add"]').first().click();
    await expect(page.locator("[data-path-list-icon-more]")).toBeVisible();
    await expect(page.locator("[data-path-list-icon-grid] [data-icon-picker-quick]")).toHaveCount(18);

    await expect(page.locator("[data-path-list-icon-more]")).toHaveAttribute("aria-expanded", "false");
    await page.locator("[data-path-list-icon-more]").click();
    const picker = page.locator(".icon-picker-panel:not([hidden])");
    await expect(picker).toBeVisible();
    await expect(picker.locator(".icon-search-item")).toHaveCount(96);
    await expectContained(picker, page);
    await expectNoPageOverflow(page);

    await expect(page).toHaveScreenshot("favorite-path-icon-picker.png", {fullPage: false});
});
