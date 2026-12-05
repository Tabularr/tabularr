import {expect, test} from "./fixtures.js";

/**
 * Every page of Setup has its title at one place, at the widths the settings pages are checked at.
 */
const PAGES = ["/setup/welcome", "/setup/connections", "/setup/libraries", "/setup/security", "/setup/safety", "/setup/automation", "/setup/features", "/setup/first-scan", "/setup"];

for (const [width, height] of [[720, 580], [950, 800], [1440, 900]]) {
    test(`setup titles stand in one place at ${width}`, async ({page}) => {
        // Nine pages in one test take the time of three, because each page boots Tabularr again
        // under the fixture's `php -S`, which a machine busy with other work makes slower.
        test.slow();
        await page.setViewportSize({width, height});
        const places = [];
        for (const path of PAGES) {
            await page.goto(path);
            const box = await page.locator(".setup-page h2").first().boundingBox();
            places.push({path, x: box?.x, y: box?.y});
            expect(await page.evaluate(() => document.documentElement.scrollWidth), path).toBe(width);
        }

        expect(places).toEqual(PAGES.map((path) => ({path, x: places[0].x, y: places[0].y})));
    });
}
