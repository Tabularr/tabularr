import {expect, test} from "./fixtures.js";
import {comboboxFitProblems} from "./combobox-fit.js";
import {SETTINGS_PAGE_OPTIONS, settingsPagesFromSidebar} from "./settings-pages.js";
import {applyStableStyle, preparePage, themeOf, waitForHtmxQuiet, waitForMediaUi} from "./visual-helpers.js";

/**
 * Every combo box of the settings pages and of the Tracks Preset Builder keeps its text a clear gap
 * before its arrow, and is as wide as its longest option unless it already fills its column.
 *
 * combobox-fit.js measures each box as a person sees it: the gap from the text to the arrow
 * against the gap the field keeps at its left edge, and the longest option's text against the
 * room the closed box gives it. Set Episode Order and Compare Episodes need a library with episode
 * orders and media servers, which the fixture does not hold, so the same measurement runs on them
 * in a lab with such a library.
 */

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

for (const {slug, route} of settingsPagesFromSidebar()) {
    test(`every combo box fits its options on the settings page ${slug}`, async ({page}, testInfo) => {
        const options = SETTINGS_PAGE_OPTIONS[slug] ?? {};
        await preparePage(page, route + (options.query ?? ""), themeOf(testInfo));
        await waitForHtmxQuiet(page);

        expect(await page.evaluate(comboboxFitProblems, "main")).toEqual([]);
    });
}

test("every combo box fits its options in the Tracks Preset Builder", async ({page}, testInfo) => {
    await preparePage(page, "/media?sort=filename&dir=asc", themeOf(testInfo));
    await waitForMediaUi(page, "openTrackPresetBuilder");
    await page.evaluate(async () => {
        await window.mediaUi.openTrackPresetBuilder(9001);
    });
    await expect(page.locator("#track-preset-builder")).toBeVisible();
    await waitForHtmxQuiet(page);

    expect(await page.evaluate(comboboxFitProblems, "#track-preset-builder")).toEqual([]);
});
