import {expect, test} from "./fixtures.js";
import {preparePage, themeOf, waitForHtmxQuiet} from "./visual-helpers.js";

/**
 * The Standard and Detailed control of a metadata provider stays where it is while a person
 * opens and closes What Detailed Adds under its description, on Setup's Connections step and in
 * the connection dialog of the Connections settings page, because the control stands against the
 * name and the description only, never against the list that opens.
 */

/** Where an element stands on the page, to the pixel. */
async function placeOf(locator) {
    const box = await locator.boundingBox();

    return box === null ? null : {x: Math.round(box.x), y: Math.round(box.y)};
}

/** Opens and closes the list behind `summary`, and checks after each that `control` has not moved. */
async function expectStill(control, summary) {
    const before = await placeOf(control);
    expect(before).not.toBeNull();

    await summary.click();
    await expect(summary.locator("xpath=..")).toHaveJSProperty("open", true);
    expect(await placeOf(control), "with What Detailed Adds open").toEqual(before);

    await summary.click();
    await expect(summary.locator("xpath=..")).toHaveJSProperty("open", false);
    expect(await placeOf(control), "with What Detailed Adds closed again").toEqual(before);
}

/** The TMDB connection of these tests, which is turned off, so nothing of it reaches the service. */
const TMDB = {id: "tmdb-visual", name: "TMDB", type: "themoviedb", enabled: "0", api_key: "0000000000000000000000000000d00d"};

/**
 * Posts one save of the Connections settings page, as its dialog does.
 *
 * @param {import("@playwright/test").Page} page
 * @param {"upsert"|"delete"} action
 * @param {Record<string, string>} form
 */
async function saveConnection(page, action, form) {
    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute("content") ?? "";
    const response = await page.request.post(`/settings/connections/${action}`, {
        form: {...form, _csrf: csrf},
        headers: {"HX-Request": "true", "X-CSRF-Token": csrf},
    });
    expect(response.ok(), `${action} answered ${response.status()}: ${await response.text()}`).toBe(true);
}

/**
 * Setup offers Details to Keep only for a provider that has a connection, and the fixture has
 * none, because this build carries no TMDB key. The test adds a TMDB connection to its own
 * worker's database, which holds the connections, and removes it afterward, so the tests that run
 * after it on this worker see the fixture as it was.
 */
async function withTmdbConnection(page, theme, body) {
    await preparePage(page, "/settings/connections", theme);
    await saveConnection(page, "upsert", TMDB);
    try {
        await body();
    } finally {
        await saveConnection(page, "delete", {id: TMDB.id});
    }
}

for (const [width, height] of [[1920, 1080], [1366, 768]]) {
    test(`Setup's Details to Keep control stays in place while What Detailed Adds opens at ${width}`, async ({page}, testInfo) => {
        await withTmdbConnection(page, themeOf(testInfo), async () => {
            await page.setViewportSize({width, height});
            await preparePage(page, "/setup/connections", themeOf(testInfo));
            const row = page.locator(".setup-row--sub").filter({has: page.locator('[name="details_kept[themoviedb]"]')});
            await expect(row, "Setup offers Details to Keep for the TMDB connection").toHaveCount(1);
            await row.scrollIntoViewIfNeeded();

            await expectStill(row.locator(".segmented-control"), row.locator("summary"));
        });
    });

    test(`the connection dialog's Details to Keep control stays in place while What Detailed Adds opens at ${width}`, async ({page}, testInfo) => {
        await page.setViewportSize({width, height});
        await preparePage(page, "/settings/connections", themeOf(testInfo));
        await waitForHtmxQuiet(page);

        await page.locator("#add-connection-btn").click();
        await page.locator('.kind-card[data-kind="metadataprovider"]').click();
        await page.locator('#connection-modal [data-service="themoviedb"]').first().click();
        const row = page.locator("#connection-details-kept-row");
        await expect(row).toBeVisible();

        await expectStill(page.locator("#connection-details-kept"), row.locator('[data-details-help="themoviedb"] summary'));
    });
}
