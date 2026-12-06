import {expect, test} from "./fixtures.js";
import {applyStableStyle, expectContained, openCtxDialog, preparePage, checkGridFile, waitForHtmxQuiet} from "./visual-helpers.js";
import {expectShortDialog, expectUsablePane} from "./short-window-helpers.js";

const MEDIA_URL = "/media?sort=filename&dir=asc";

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
    await page.route(`**${MEDIA_URL}`, async (route) => {
        const response = await route.fetch();
        await route.fulfill({response, body: await response.body()});
    });
});

test("bulk rename keeps its mode pane usable at the height floor", async ({page}) => {
    await preparePage(page, MEDIA_URL, "light");
    await openCtxDialog(page, "/partials/ctx-dialog/bulk-rename?file_ids[]=9003&file_ids[]=9004");
    await page.locator("#ctx-dialog-anchor").evaluate((anchor) => {
        anchor.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
    });
    for (const mode of ["current_name", "name_list", "template", "edit"]) {
        await page.locator(`#br-mode-switch [data-mode="${mode}"]`).click();
        await expectUsablePane(page.locator(".br-mode-panels"));
        await expectShortDialog(page, page.locator(".br-modal"));
    }
});

test("task monitor keeps its file list usable at the height floor", async ({page}) => {
    await preparePage(page, "/tasks", "light");
    await page.evaluate(async () => {
        await window.htmx.ajax("GET", "/partials/task-monitor/9100", {target: "#task-log-modal-anchor", swap: "innerHTML"});
    });
    await expect(page.locator("#tm-rows .tmr-row")).toHaveCount(3);
    await expectUsablePane(page.locator("#tm-rows"));
    await expectShortDialog(page, page.locator(".task-monitor-content"));
});

/**
 * Turns task pruning on or off on this worker's server. With it on, fixture run 9100 ended long
 * past the no-op retention and reads as cleared. Each worker owns its server and runs one test
 * at a time, so no other snapshot sees the setting.
 */
async function savePruning(page, csrf, enabled) {
    const response = await page.request.post("/settings/save", {
        form: {key: "tasks.prune.enabled", value: enabled ? "1" : "0", _csrf: csrf},
        headers: {"HX-Request": "true", "X-CSRF-Token": csrf},
    });
    expect(response.ok()).toBe(true);
}

test.describe("an old run's cleared file list", () => {
    let pruningCsrf = null;

    test.afterEach(async ({page}) => {
        if (pruningCsrf !== null) {
            await savePruning(page, pruningCsrf, false);
            pruningCsrf = null;
        }
    });

    test("task monitor keeps an old run's file list usable at the height floor", async ({page}) => {
        await preparePage(page, "/tasks", "light");
        pruningCsrf = await page.locator('meta[name="csrf-token"]').getAttribute("content");
        await savePruning(page, pruningCsrf, true);
        await page.evaluate(async () => {
            await window.htmx.ajax("GET", "/partials/task-monitor/9100", {target: "#task-log-modal-anchor", swap: "innerHTML"});
        });
        await expect(page.locator("#tm-rows > #task-monitor-noops-cleared")).toBeVisible();
        await expect(page.locator("#tm-rows .tmr-row")).toHaveCount(3);
        await expectUsablePane(page.locator("#tm-rows"));
        const note = await page.locator("#tm-rows").evaluate((rows) => {
            rows.scrollTop = 0;
            const bounds = rows.getBoundingClientRect();
            const box = rows.querySelector("#task-monitor-noops-cleared").getBoundingClientRect();
            return {top: box.top - bounds.top, bottom: bounds.bottom - box.bottom};
        });
        expect(note.top).toBeGreaterThanOrEqual(0);
        expect(note.bottom).toBeGreaterThanOrEqual(0);
        await expectShortDialog(page, page.locator(".task-monitor-content"));
    });
});

test("subtitle panes keep readable space at the height floor", async ({page}) => {
    await preparePage(page, MEDIA_URL, "light");
    await openCtxDialog(page, "/partials/subtitles?file_ids[]=9001&file_ids[]=9002");
    await page.locator("#ctx-dialog-anchor").evaluate((anchor) => {
        anchor.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
    });
    await page.locator(".sm-row-track").first().click();
    await expect(page.locator(".sp-cues-scroll")).toBeVisible();
    await waitForHtmxQuiet(page);
    await expectUsablePane(page.locator(".sm-tree"));
    await expectUsablePane(page.locator(".sp-cues-scroll"));
    await expectShortDialog(page, page.locator(".sm-modal"));
    for (const scrollTop of [0, Number.MAX_SAFE_INTEGER]) {
        const bar = await page.locator(".sm-tree-pane").evaluate((pane, top) => {
            pane.scrollTop = top;
            const bounds = pane.getBoundingClientRect();
            const box = pane.querySelector(".sm-select-bar").getBoundingClientRect();
            return {top: box.top - bounds.top, bottom: bounds.bottom - box.bottom};
        }, scrollTop);
        expect(bar.top).toBeGreaterThanOrEqual(0);
        expect(bar.bottom).toBeGreaterThanOrEqual(-1);
    }
});

test("every modal size keeps its chrome inside the height floor", async ({page}) => {
    await preparePage(page, "/settings/security", "light");
    await page.locator("#api-token-create-open").click();
    await expectShortDialog(page, page.locator("#api-token-create-modal .modal-size--lg"));
    await page.locator("#api-token-create-close").click();
    await preparePage(page, "/settings/triggers", "light");
    await page.locator("#webhook-setup-open").click();
    await expectShortDialog(page, page.locator("#webhook-setup-modal .modal-size--md"));

    await preparePage(page, MEDIA_URL, "light");
    await page.evaluate(() => window.mediaUi.openTaskPicker());
    await expectShortDialog(page, page.locator("#task-picker-modal .modal-size--lg"));
    // Save as Preset, over a task's options, is the small size.
    await page.locator(".task-picker-tile[data-task-key='180b9ff0']").click();
    await page.locator("#task-picker-configure [data-action='task-options.new-preset']").click();
    const savePreset = page.locator("[data-new-preset-dialog] .modal-size--sm");
    await expectShortDialog(page, savePreset);
    await savePreset.locator(".modal-close").click();
    await expect(savePreset).toHaveCount(0);
    await page.evaluate(() => window.mediaUi.closeTaskPicker());
    await page.evaluate(() => window.mediaUi.openFilterBuilder("9004"));
    await expectShortDialog(page, page.locator("#filter-builder-modal .modal-size--builder"));
    await page.evaluate(() => window.mediaUi.closeFilterBuilder());
    await openCtxDialog(page, "/partials/ctx-dialog/edit-tracks?file_ids[]=9001&file_ids[]=9002");
    await expectShortDialog(page, page.locator(".modal-size--wide"));
    await openCtxDialog(page, "/partials/ctx-dialog/bulk-rename?file_ids[]=9003&file_ids[]=9004");
    await expectShortDialog(page, page.locator(".modal-size--elastic"));

    await preparePage(page, "/tasks", "light");
    await page.evaluate(async () => {
        await window.htmx.ajax("GET", "/partials/task-log/9100", {target: "#task-log-modal-anchor", swap: "innerHTML"});
    });
    const log = page.locator(".task-log-modal-content");
    await expect(log).toHaveClass(/modal-size--standard/);
    await expect(log).toHaveClass(/modal-size--tall/);
    await expectShortDialog(page, log);
});

test("task filter menu stays visible over the scrolling form", async ({page}) => {
    await preparePage(page, MEDIA_URL, "light");
    await checkGridFile(page, 0);
    await page.evaluate(() => window.mediaUi.openTaskPicker());
    await page.locator(".task-picker-tile[data-task-key='180b9ff0']").click();
    await page.locator("[role='tab'][data-option-tab='run']").click();
    await page.locator("[data-add-filter-menu] summary").click();
    const menu = page.locator(".task-picker-add-filter-menu");
    await expect(menu).toBeVisible();
    await expectContained(menu, page);
    const last = menu.locator("[data-add-filter]:visible").last();
    await last.scrollIntoViewIfNeeded();
    const reachable = await last.evaluate((element) => {
        const box = element.getBoundingClientRect();
        return element.contains(document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2));
    });
    expect(reachable).toBe(true);
    await expectShortDialog(page, page.locator(".task-picker-dialog"));
    await page.keyboard.press("Escape");
    await expect(menu).not.toBeVisible();
    await expect(page.locator("#task-picker-modal")).toBeVisible();
});

test("directory chooser stays visible when its anchor moves below a short window", async ({page}) => {
    await page.setViewportSize({width: 1920, height: 950});
    // The Temp Folder setting, with its chooser, is on the Tasks page.
    await preparePage(page, "/settings/tasks", "light");
    await page.locator("[data-directory-picker]:visible").first().click();
    const chooser = page.locator("[data-settings-directory-dialog]:visible");
    await expect(chooser.locator("[data-folder-picker]")).toBeVisible();
    await page.setViewportSize({width: 1280, height: 580});
    await expectShortDialog(page, chooser);
    await chooser.locator(".modal-close").click();
    await expect(chooser).not.toBeVisible();
});

test("subtitle menus follow their controls into a short window", async ({page}) => {
    await page.setViewportSize({width: 1920, height: 950});
    await preparePage(page, MEDIA_URL, "light");
    await openCtxDialog(page, "/partials/subtitles?file_ids[]=9001&file_ids[]=9002");
    await page.locator("#ctx-dialog-anchor").evaluate((anchor) => {
        anchor.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
    });
    await page.locator('[data-action-change="subtitles.check-all"]').evaluate((element) => element.click());
    await page.locator("[data-subtitle-more]").click();
    const menu = page.locator(".sm-menu:visible");
    await expect(menu).toBeVisible();
    await page.setViewportSize({width: 1280, height: 580});
    await expectContained(menu, page);
    await page.keyboard.press("Escape");
    await expect(menu).not.toBeVisible();
    await expect(page.locator(".sm-modal")).toBeVisible();
});
