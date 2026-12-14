import {expect, test} from "./fixtures.js";
import {applyStableStyle, imagesLoaded, preparePage, themeOf, waitForHtmxQuiet} from "./visual-helpers.js";

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

/**
 * Add Schedule asks the task type, then the task, then opens its form, and the search
 * finds a task in any type.
 */
test("the schedule dialog asks the task type, then the task, then the form", async ({page}, testInfo) => {
    await preparePage(page, "/settings/schedules", themeOf(testInfo));
    await waitForHtmxQuiet(page);
    const dialog = page.locator("#schedule-modal .modal-content");
    // The pointer stays where it clicked, so it moves off before each photograph.
    const pointerAway = () => page.mouse.move(0, 0);

    await page.locator("#add-schedule-btn").click();
    await expect(page.locator("#schedule-kind-picker [data-kind-picker-search]")).toBeFocused();
    await pointerAway();
    await imagesLoaded(dialog);
    await expect(dialog).toHaveScreenshot("schedule-dialog-types.png");

    await page.locator('#schedule-kind-picker .kind-card[data-kind="convert"]').click();
    await expect(page.locator("#schedule-modal-subtitle")).toHaveText("Convert 2 tasks");
    await pointerAway();
    await imagesLoaded(dialog);
    await expect(dialog).toHaveScreenshot("schedule-dialog-tasks.png");

    await page.locator('#schedule-kind-picker [data-kind-picker-page="convert"] .service-row[data-service-label="Convert to MKV"]').click();
    await expect(page.locator("#schedule-name")).toHaveValue("Convert to MKV");
    // Start Date opens on the day the suite runs, so its text is hidden and its box kept.
    await page.locator("#schedule-start-date").evaluate((input) => input.setAttribute("data-visual-nondeterministic", "value"));
    await pointerAway();
    await imagesLoaded(dialog);
    await expect(dialog).toHaveScreenshot("schedule-dialog-form.png");

    await page.locator("#schedule-back").click();
    await page.locator("#schedule-back").click();
    await page.locator("#schedule-kind-picker [data-kind-picker-search]").fill("rename");
    await expect(page.locator("#schedule-kind-picker [data-kind-picker-found]")).toHaveText(/tasks$/);
    await pointerAway();
    await imagesLoaded(dialog);
    await expect(dialog).toHaveScreenshot("schedule-dialog-search.png");
});

/** New Preset is the same picker alone, and a type's page names its count under the title. */
test("new preset asks the task type, then the task", async ({page}, testInfo) => {
    await preparePage(page, "/settings/task-presets", themeOf(testInfo));
    await waitForHtmxQuiet(page);
    const dialog = page.locator("#task-preset-new-modal .modal-content");

    await page.locator('[data-action="task-presets.new"]').click();
    await page.locator('#task-preset-new-picker .kind-card[data-kind="fix"]').click();
    await expect(page.locator("#task-preset-new-subtitle")).toHaveText("Fix 5 tasks");
    await page.mouse.move(0, 0);
    await imagesLoaded(dialog);
    await expect(dialog).toHaveScreenshot("new-preset-dialog-tasks.png");
});
