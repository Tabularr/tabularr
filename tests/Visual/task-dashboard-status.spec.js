import {expect, test} from "./fixtures.js";
import {preparePage, themeOf, waitForHtmxQuiet} from "./visual-helpers.js";

for (const [status, previous] of [["failed", "completed_with_errors"], ["completed_with_errors", "completed"]]) {
    test(`Tasks alert filter narrows to ${status}`, async ({page}, testInfo) => {
        await preparePage(page, "/tasks?status=errors", themeOf(testInfo));
        const chips = page.locator("#td-filter-chips");
        await expect(chips.locator("input")).toHaveCount(6);
        await expect(chips.locator("input[value='errors']")).toHaveCount(0);
        await expect(chips.locator("input:checked")).toHaveCount(0);
        await expect(chips.locator("label.is-active")).toHaveCount(2);
        for (const included of ["failed", "completed_with_errors"]) {
            await expect(chips.locator(`label.is-active[for='td-status-${included}']`)).toHaveCount(1);
        }
        if (status === "failed") {
            await expect(chips).toHaveScreenshot("task-status-errors.png");
        }

        const searchResponse = page.waitForResponse((response) => {
            const url = new URL(response.url());
            return url.pathname === "/partials/task-dashboard" && url.searchParams.get("search") === "scan";
        });
        await page.locator("#td-history-search").fill("scan");
        const searched = await searchResponse;
        expect(new URL(searched.url()).searchParams.get("status")).toBe("errors");
        await waitForHtmxQuiet(page);

        const narrowedResponse = page.waitForResponse((response) => {
            const url = new URL(response.url());
            return url.pathname === "/partials/task-dashboard" && url.searchParams.get("status") === status;
        });
        await chips.locator(`label[for='td-status-${status}']`).click();
        const narrowed = await narrowedResponse;
        expect(new URL(narrowed.url()).searchParams.getAll("status")).toEqual([status]);
        await waitForHtmxQuiet(page);
        await expect(chips.locator("label.is-active")).toHaveCount(0);
        await expect(chips.locator("input:checked")).toHaveValue(status);
        await expect(chips.locator("input:checked")).toBeFocused();
        await expect(page.locator("input[type='hidden'][name='status']")).toHaveCount(0);

        await chips.locator("input:checked").press("ArrowLeft");
        await waitForHtmxQuiet(page);
        await expect(chips.locator("input:checked")).toHaveValue(previous);
        await expect(chips.locator("input:checked")).toBeFocused();

        await chips.locator("label[for='td-status-all']").click();
        await waitForHtmxQuiet(page);
        await expect(chips.locator("input:checked")).toHaveValue("");
    });
}
