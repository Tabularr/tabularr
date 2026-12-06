import {expect, test} from "./fixtures.js";
import {applyStableStyle, preparePage, themeOf, waitForMediaUi} from "./visual-helpers.js";

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

test("health alert navigation clears the pinned settings header", async ({page}, testInfo) => {
    await preparePage(page, "/media", themeOf(testInfo));
    await expect(page.locator("#topbar-health")).toBeVisible();
    await page.locator("#topbar-health").click();
    await expect(page).toHaveURL(/\/settings\/status#health$/);
    await expect(page.locator("#health h2")).toBeVisible();
    await expect.poll(async () => page.locator(".settings-page").evaluate((element) => {
        const measured = Number.parseFloat(getComputedStyle(element).getPropertyValue("--settings-header-clearance"));
        const actual = element.querySelector(".settings-action-bar").getBoundingClientRect().height;
        return measured - actual;
    })).toBeGreaterThanOrEqual(0);
    await page.evaluate((theme) => document.documentElement.setAttribute("data-theme", theme), themeOf(testInfo));
    await expect.poll(async () => page.evaluate(() => {
        const header = document.querySelector(".settings-action-bar").getBoundingClientRect();
        const health = document.querySelector("#health .settings-section-head").getBoundingClientRect();
        return health.top - header.bottom;
    })).toBeGreaterThanOrEqual(0);
    await page.screenshot({path: testInfo.outputPath("health-anchor.png")});
});

test("column builder pin, highlight, and sort controls use the row gap", async ({page}, testInfo) => {
    await preparePage(page, "/media", themeOf(testInfo));
    await waitForMediaUi(page, "openColumnBuilder");
    await page.evaluate(() => window.mediaUi.openColumnBuilder("9001"));
    const row = page.locator("#column-builder-rows .column-builder-row").first();
    await expect(row).toBeVisible();
    // Polled, because the builder re-renders its rows after the first one is visible. A single
    // read can land on the row being replaced, whose gap is empty and whose boxes are all zero.
    const measureGaps = () => row.evaluate((element) => {
        const pin = element.querySelector('[data-action="toggle-pin"]').getBoundingClientRect();
        const highlight = element.querySelector('[data-action="toggle-highlight"]').getBoundingClientRect();
        const sort = element.querySelector('[data-action="cycle-sort"]').getBoundingClientRect();
        const name = element.querySelector('[data-role="label"]').getBoundingClientRect();
        const expected = Number.parseFloat(getComputedStyle(element).columnGap);
        return {
            pinHighlight: Math.abs(highlight.left - pin.right - expected),
            highlightSort: Math.abs(sort.left - highlight.right - expected),
            namePin: Math.abs(pin.left - name.right - expected),
        };
    });
    await expect.poll(measureGaps, {timeout: 5_000}).toEqual({
        pinHighlight: expect.closeTo(0, 1),
        highlightSort: expect.closeTo(0, 1),
        namePin: expect.closeTo(0, 1),
    });
    await page.screenshot({path: testInfo.outputPath("column-controls.png")});
});
