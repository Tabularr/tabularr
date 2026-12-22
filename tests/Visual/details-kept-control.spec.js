import path from "node:path";
import {DatabaseSync} from "node:sqlite";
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

/**
 * Setup offers Details to Keep only for a provider that has a connection, and the fixture has
 * none, because this build carries no TMDB key. The test writes a TMDB connection that is turned
 * off, which reaches no service, into the database of its own worker, and takes the row out
 * afterward, so the tests that run after it on this worker see the fixture as it was. Settings →
 * Connections would add and delete it too, but a delete there starts a task that clears the
 * connection's data, and that task would then show on every picture of the Tasks page.
 */
async function withTmdbConnection(visualFixtureDir, body) {
    const database = new DatabaseSync(path.join(visualFixtureDir, "tabularr.db"), {timeout: 5_000});
    const remove = () => database.prepare("DELETE FROM connections WHERE config_key = ?").run("tmdb-visual");
    try {
        remove();
        database.prepare("INSERT INTO connections (config_key, name, type, enabled, api_key) VALUES (?, ?, ?, 0, ?)")
            .run("tmdb-visual", "TMDB", "themoviedb", "0000000000000000000000000000d00d");
        await body();
    } finally {
        remove();
        database.close();
    }
}

for (const [width, height] of [[1920, 1080], [1366, 768]]) {
    test(`Setup's Details to Keep control stays in place while What Detailed Adds opens at ${width}`, async ({page, visualFixtureDir}, testInfo) => {
        await withTmdbConnection(visualFixtureDir, async () => {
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
