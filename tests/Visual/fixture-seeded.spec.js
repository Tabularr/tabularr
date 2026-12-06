import {expect, test} from "./fixtures.js";
import {preparePage, themeOf} from "./visual-helpers.js";

/**
 * Every worker's server serves the seeded fixture, whichever way the run was started. A server
 * whose data root was never seeded makes a new install from the template on its first request,
 * with no library and Library Access read only, and every picture of the run then shows that
 * install instead of the fixture. This test fails on such a run with that reason, rather than
 * leaving a few hundred pictures to differ for no reason they show.
 */
test("the worker's server serves the seeded fixture library", async ({page}, testInfo) => {
    await preparePage(page, "/media?sort=filename&dir=asc", themeOf(testInfo));

    await expect(page.locator("#topbar-lock"), "Library Access reads and writes on the fixture").toBeHidden();
    await expect(page.getByText("No libraries yet.", {exact: true}), "the fixture has its library").toHaveCount(0);
    await expect(page.getByText("Aster Station - S01E01.mkv", {exact: true})).toBeVisible();
});
