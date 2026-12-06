import {expect, test} from "./fixtures.js";
import {applyStableStyle, preparePage, themeOf} from "./visual-helpers.js";

/**
 * The Media Table's Auto columns at four window widths, in the Files, Folder, and Posters views,
 * with the Track Inventory and Movie Browser presets that VisualFixtureSeed stores as 9007 and
 * 9008.
 *
 * An Auto column draws at its base scaled by the window's width alone, which column-room.js
 * owns. Beside the picture, each width checks that no Auto column draws narrower than that, so a
 * fit that squeezes a column to make room for the fixed columns fails here even where its pixels
 * stay under the threshold. The one exception is the leftmost Auto column, usually the Filename,
 * which gives back what the other columns overflow by, down to its heading, so that the table
 * fits the window rather than scroll sideways.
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

                const readColumns = () => page.evaluate(() => {
                    const wrapper = document.querySelector("#media-table-wrapper");
                    const table = wrapper?.querySelector("table");
                    const fits = Boolean(wrapper && table && table.offsetWidth <= wrapper.clientWidth);
                    return Array.from(wrapper?.querySelectorAll("col[data-width-mode=\"auto\"]") ?? [], (col, position) => {
                        const key = col.getAttribute("data-column-key");
                        const label = wrapper.querySelector(`th[data-column-key="${key}"] .media-table-header-label`);
                        return {
                            key,
                            first: position === 0,
                            fits,
                            headingWhole: !label || label.scrollWidth <= label.clientWidth + 1,
                            drawn: parseFloat(col.style.width) || 0,
                            base: parseFloat(col.dataset.adaptiveBaseWidth || "0") || 0,
                        };
                    });
                });
                // The leftmost Auto column gives back what the other columns overflow by, down to the
                // width its heading needs, so the table does not scroll sideways. It may then draw under
                // its scaled base, but only where the table fits and its heading shows whole.
                const squeezed = (columns) => columns
                    .filter(({first, fits, headingWhole, drawn, base}) => drawn < scaledBase(base, width) - 0.01 && !(first && fits && headingWhole))
                    .map(({key, drawn, base}) => `${key} drawn at ${drawn}, base ${base}`);
                // The fit runs after the first paint, and on a busy machine the first reading can come
                // before it, so the check waits until the columns read as fitted or the time runs out.
                await expect.poll(async () => squeezed(await readColumns())).toEqual([]);
                const columns = await readColumns();
                if (viewName !== "posters") {
                    expect(columns.map(({key}) => key)).toContain("file.filename");
                }

                await expect(page.locator("#media-table-wrapper")).toHaveScreenshot(`media-table-widths-${viewName}-${presetName}-${width}.png`);
            });
        }
    }
}
