import {expect, test} from "./fixtures.js";
import {applyStableStyle, preparePage, themeOf} from "./visual-helpers.js";

/**
 * The Media Table's Auto columns at four window widths, in the Files, Folder, and Posters views,
 * with the Track Inventory and Movie Browser presets that VisualFixtureSeed stores as 9007 and
 * 9008.
 *
 * An Auto column draws at its base scaled by the window's width alone, which column-room.js
 * owns. Beside the picture, each width checks that no Auto column draws narrower than that, so
 * a fit that squeezes the Filename to make room for the fixed columns fails here even where its
 * pixels stay under the threshold.
 */

const FOLDER = "/media/media/media/Series/ANIME/Aster Station";
const PRESETS = [["track-inventory", "9007"], ["movie-browser", "9008"]];
const VIEWS = [
    ["files", {view: "flat"}],
    ["folder", {view: "folder", path: FOLDER}],
    ["posters", {view: "posters"}],
];
const WIDTHS = [[1808, 1000], [1440, 900], [1024, 768], [720, 900]];

/**
 * The narrowest an Auto column of this base may draw in a window this wide: the part above
 * 150 px gives up to three quarters, in a straight line from 1600 px down to 720 px.
 *
 * @param {number} base
 * @param {number} windowWidth
 */
function scaledBase(base, windowWidth) {
    const scale = Math.min(1, Math.max(0, (1600 - windowWidth) / 880));
    return base - Math.max(0, base - 150) * 0.75 * scale;
}

test.beforeEach(async ({page}, testInfo) => {
    test.skip(!testInfo.project.name.startsWith("desktop-"), "The widths are set here, so two themes are enough.");
    await applyStableStyle(page, testInfo);
    // Opening a preset by its link posts it as the remembered one, which would open every later
    // media page on this worker with it.
    await page.route("**/ui/media/remembered-state", (route) => route.fulfill({json: {ok: true}}));
});

for (const [viewName, query] of VIEWS) {
    for (const [presetName, presetId] of PRESETS) {
        for (const [width, height] of WIDTHS) {
            test(`Auto column widths, ${viewName} view, ${presetName}, ${width} px`, async ({page}, testInfo) => {
                const url = "/media?" + new URLSearchParams({...query, column_preset_id: presetId}).toString();
                await page.setViewportSize({width, height});
                await preparePage(page, url, themeOf(testInfo));
                await expect(page.getByText("Aster Station", {exact: false}).first()).toBeVisible();

                const columns = await page.evaluate(() => Array.from(
                    document.querySelectorAll("#media-table-wrapper col[data-width-mode=\"auto\"]"),
                    (col) => ({
                        key: col.getAttribute("data-column-key"),
                        drawn: parseFloat(col.style.width) || 0,
                        base: parseFloat(col.dataset.adaptiveBaseWidth || "0") || 0,
                    }),
                ));
                for (const {key, drawn, base} of columns) {
                    expect(drawn, `${key}, base ${base}`).toBeGreaterThanOrEqual(scaledBase(base, width) - 0.01);
                }
                if (viewName !== "posters") {
                    expect(columns.map(({key}) => key)).toContain("file.filename");
                }

                await expect(page.locator("#media-table-wrapper")).toHaveScreenshot(`media-table-widths-${viewName}-${presetName}-${width}.png`);
            });
        }
    }
}
