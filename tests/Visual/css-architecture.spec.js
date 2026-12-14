import {expect, test} from "./fixtures.js";
import {settingsPagesFromSidebar} from "./settings-pages.js";
import {
    applyStableStyle,
    expectContained,
    expectNoPageOverflow,
    expectStickyTopbar,
    gridBlockRows,
    openCtxDialog,
    preparePage,
    themeOf,
    checkGridFile,
    waitForMediaUi,
} from "./visual-helpers.js";

/*
 * The determinism shim, the page helpers and the reasoning behind
 * [data-visual-nondeterministic] all live in visual-helpers.js now. See the long comment
 * there before adding a selector anywhere.
 */

/*
 * The Libraries page's heading, taken from the sidebar link that leads to it rather than
 * written out here. It was spelled "Library Settings" in this file, and the page
 * stopped saying that in "Settings: Reorganize settings by task and system domain". So this
 * assertion had been failing ever since, on a suite nobody had cause to run. Reading it off
 * the sidebar means the two can only disagree by the page and its own navigation entry
 * disagreeing, which is a real regression rather than a stale string.
 */
const LIBRARIES_LABEL = settingsPagesFromSidebar().find((page) => page.slug === "libraries").label;

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

test("Media Table layout", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, "/media?sort=filename&dir=asc", theme);
    await expect(page.locator("body")).toHaveAttribute("data-page", "media-table");
    await expect(page.getByText("Aster Station - S01E01.mkv", {exact: true})).toBeVisible();
    await expect(page.getByText("Beacon Harbor - S02E07.mkv", {exact: true})).toBeVisible();
    await expect(page.locator(".path-nav-scan-combo .combobox--icon-menu-nav")).toBeVisible();
    await expectNoPageOverflow(page);
    await expectStickyTopbar(page);
    await expect(page).toHaveScreenshot("media-table.png", {fullPage: false});
});

test("settings layout and visible keyboard focus", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, "/settings/libraries", theme);
    await expect(page.locator("body")).toHaveAttribute("data-page", "libraries");
    await expect(page.locator(".settings-action-bar-title")).toHaveText(LIBRARIES_LABEL);
    const libraryIconMenus = page.locator(".lib-scan-combo .combobox--icon-menu");
    const pathIconMenus = page.locator(".path-actions-combo .combobox--icon-menu-quiet");
    expect(await libraryIconMenus.count()).toBeGreaterThan(0);
    expect(await pathIconMenus.count()).toBeGreaterThan(0);
    await expectNoPageOverflow(page);
    await expectStickyTopbar(page);

    const firstInteractive = page.locator("main button:not([disabled]):visible, main input:not([disabled]):visible, main a:visible").first();
    await firstInteractive.focus();
    await expect(firstInteractive).toBeFocused();
    const focusPaint = await firstInteractive.evaluate((element) => {
        const style = getComputedStyle(element);
        return {
            focusVisible: element.matches(":focus-visible"),
            outline: style.outlineStyle !== "none" && parseFloat(style.outlineWidth) > 0,
            shadow: style.boxShadow !== "none",
        };
    });
    expect(focusPaint.focusVisible).toBe(true);
    expect(focusPaint.outline || focusPaint.shadow).toBe(true);
    await expect(page).toHaveScreenshot("settings-libraries.png", {fullPage: false});
});

test("task picker modal", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, "/tasks", theme);
    await waitForMediaUi(page, "openTaskPicker");
    await page.evaluate(() => window.mediaUi.openTaskPicker());
    const modal = page.locator("#task-picker-modal");
    await expect(modal).toBeVisible();
    // The task comes first, and its folder step second.
    await page.locator(".task-picker-tile[data-task-key='180b9ff0']").click();
    await expect(page.locator("#task-picker-folders")).toBeVisible();
    // The folder panel loads after the step shows. Wait for its content before the screenshot.
    await expect(page.locator("#task-picker-folders-picker [data-folder-picker]")).toBeVisible();
    await expect(page.getByRole("dialog", {name: "Extract Audio"})).toBeVisible();
    await expectContained(page.locator("#task-picker-modal .task-picker-dialog"), page);
    await expectNoPageOverflow(page);
    await expect(page).toHaveScreenshot("task-picker.png", {fullPage: false});
});

test("task picker options", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, "/media?sort=filename&dir=asc", theme);
    await waitForMediaUi(page, "openTaskPicker");
    await checkGridFile(page, 0);
    await page.evaluate(() => window.mediaUi.openTaskPicker());
    await page.locator(".task-picker-tile[data-task-key='180b9ff0']").click();
    const frame = page.locator("#task-picker-configure .task-picker-frame");
    await expect(frame.locator("[data-action='task-options.new-preset']")).toBeVisible();
    await expect(frame.locator("[role='tab']")).toHaveText(["Task Options", "Run Options"]);
    await expect(page.locator("#task-picker-summary")).toContainText("Extract Audio on 1 file.");
    const height = async () => (await frame.boundingBox())?.height;
    const before = await height();
    await frame.locator("[role='tab'][data-option-tab='run']").click();
    expect(await height()).toBe(before);
    await frame.locator("[role='tab'][data-option-tab='task']").click();
    await expectContained(page.locator("#task-picker-modal .task-picker-dialog"), page);
    await expectNoPageOverflow(page);
    await expect(page).toHaveScreenshot("task-picker-options.png", {fullPage: false});
});

test("dense edit-tracks modal", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, "/media?sort=filename&dir=asc", theme);
    await openCtxDialog(page, "/partials/ctx-dialog/edit-tracks?file_ids[]=9001&file_ids[]=9002");
    const dialog = page.locator("#ctx-dialog-anchor .et-modal");
    await expect(dialog).toBeVisible();
    await expect(page.locator("#edit-tracks-root .et-file")).toHaveCount(2);
    await expect(page.locator("#edit-tracks-root .et-track")).toHaveCount(10);
    await expectContained(dialog, page);
    await expectNoPageOverflow(page);
    await expect(page).toHaveScreenshot("edit-tracks.png", {fullPage: false});
});

/**
 * At 1440 pixels the wide row gives a track's facts room enough that a 4K HDR video's facts and a
 * 5.1 audio track's show whole, so no fact pill is cut to an ellipsis. Only a narrower dialog cuts
 * them, from the end.
 */
test("a 4K HDR video's facts show whole in Edit Tracks at 1440 pixels", async ({page}, testInfo) => {
    test.skip(testInfo.project.name !== "desktop-light", "One width check, not four.");
    await preparePage(page, "/media?sort=filename&dir=asc", "light");
    await openCtxDialog(page, "/partials/ctx-dialog/edit-tracks?file_ids[]=9001&file_ids[]=9002");
    await expect(page.locator("#edit-tracks-root .et-track")).toHaveCount(10);
    const cut = await page.locator("#edit-tracks-root .et-spec > .badge").evaluateAll((badges) => badges
        .filter((badge) => badge.scrollWidth > badge.clientWidth)
        .map((badge) => `${badge.textContent.trim()} (${badge.clientWidth} of ${badge.scrollWidth} pixels)`));
    expect(cut).toEqual([]);
    const video = page.locator("#edit-tracks-root .et-spec").first();
    await expect(video).toContainText("HDR10");
});

test("viewer modal uses the shared structural contract", async ({page}, testInfo) => {
    test.skip(testInfo.project.name !== "desktop-light", "The shared viewer contract needs one structural check.");
    await preparePage(page, "/media?sort=filename&dir=asc", "light");
    await waitForMediaUi(page, "openCliViewerModal");
    const first = (await gridBlockRows(page)).find((row) => row.kind === "file");
    const file = {id: Number(first?.id), filename: String(first?.attrs.filename || "Fixture file")};
    await page.evaluate(({id, filename}) => {
        window.mediaUi.openCliViewerModal(id, "mediainfo", filename);
    }, file);

    const overlay = page.locator("#cli-viewer-overlay");
    const dialog = overlay.locator(".cli-viewer-dialog");
    await expect(overlay).toHaveClass(/modal-backdrop--viewer/);
    await expect(dialog).toHaveClass(/modal-content--viewer/);
    await expect(overlay.locator(".cli-viewer-title")).toHaveClass(/modal-title--sm/);
    // The format is Tabularr's own combo box, mounted in its slot, in the small size.
    await expect(overlay.locator(".cli-viewer-format-select > .combobox")).toHaveClass(/combobox--sm/);
    await expectContained(dialog, page);
    await expectNoPageOverflow(page);
});

test("auto theme follows the operating-system scheme", async ({page}, testInfo) => {
    test.skip(testInfo.project.name !== "desktop-light", "Auto theme needs one structural check, not four snapshots.");
    await page.emulateMedia({colorScheme: "dark"});
    await preparePage(page, "/settings/general", "auto");
    await expect(page.locator("html")).toHaveAttribute("data-theme", "auto");
    const autoBackground = await page.locator("body").evaluate((element) => getComputedStyle(element).backgroundColor);

    await page.evaluate(() => document.documentElement.setAttribute("data-theme", "dark"));
    const darkBackground = await page.locator("body").evaluate((element) => getComputedStyle(element).backgroundColor);
    expect(autoBackground).toBe(darkBackground);
});

test("the shim's two hardcoded selectors still match something", async ({page}, testInfo) => {
    test.skip(testInfo.project.name !== "desktop-light", "One structural check, not four.");

    /*
     * STABLE_STYLE hides two elements by id rather than by [data-visual-nondeterministic],
     * because both are chrome the app renders on every page and neither is worth an attribute
     * in the view. That is the exact shape of the rot this suite already suffered: .request-timing
     * and .td-relative-time sat in that list for as long as it took someone to rename them out of
     * the app, and nothing said so. The suite simply went back to photographing a live timing
     * figure. So the two survivors are asserted to still match, on a page that renders both.
     *
     * A new hidden element belongs behind the attribute instead, where a rename moves the marker
     * with the markup and this check is not needed. See visual-helpers.js.
     */
    await preparePage(page, "/media?sort=filename&dir=asc", "light");
    await expect(page.locator("#mem-widget")).toHaveCount(1);
    await expect(page.locator("#table-render-time")).toHaveCount(1);
});
