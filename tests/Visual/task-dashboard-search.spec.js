import {expect, test} from "./fixtures.js";
import {preparePage, themeOf, waitForHtmxQuiet} from "./visual-helpers.js";

for (const region of ["search", "td-history-results", "td-active-results"]) {
    test(`Tasks search keeps newer typing when ${region} settles`, async ({page}, testInfo) => {
        await preparePage(page, "/tasks", themeOf(testInfo));
        const search = page.locator("#td-history-search");
        await expect(search).toBeVisible();
        await waitForHtmxQuiet(page);

        let releaseResponse;
        const responseGate = new Promise((resolve) => { releaseResponse = resolve; });
        let requestStarted;
        const requestGate = new Promise((resolve) => { requestStarted = resolve; });
        await page.route("**/partials/task-dashboard?*", async (route) => {
            const response = await route.fetch();
            requestStarted();
            await responseGate;
            await route.fulfill({response});
        });

        await search.fill("scan");
        if (region !== "search") {
            await page.evaluate((id) => window.htmx.trigger(document.getElementById(id), "refresh"), region);
        }
        await requestGate;
        await search.pressSequentially(" subtitles");
        await search.evaluate((input) => {
            document.addEventListener("htmx:afterSettle", () => {
                document.body.dataset.searchAfterSettle = JSON.stringify({
                    value: input.value,
                    start: input.selectionStart,
                    end: input.selectionEnd,
                    focused: document.activeElement === input,
                    connected: input.isConnected,
                });
            }, {once: true});
        });
        releaseResponse();

        await expect.poll(() => page.locator("body").getAttribute("data-search-after-settle"))
            .toBe(JSON.stringify({value: "scan subtitles", start: 14, end: 14, focused: true, connected: true}));
        await search.pressSequentially("!");
        await expect(search).toHaveValue("scan subtitles!");
        await waitForHtmxQuiet(page);
    });
}
