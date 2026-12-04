import {expect, test} from "./fixtures.js";
import {applyStableStyle, expectContained, preparePage, themeOf, waitForMediaUi} from "./visual-helpers.js";

const MEDIA_URL = "/media?sort=filename&dir=asc";
const BUILDERS = [
    {type: "column", open: "openColumnBuilder", preset: "9001"},
    {type: "filter", open: "openFilterBuilder", preset: "9004"},
    {type: "style", open: "openStyleBuilder", preset: "9006"},
];

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

for (const {type, open, preset} of BUILDERS) {
    test(`${type} imports leave Templates on success and keep retry feedback beside the action`, async ({page}, testInfo) => {
        await preparePage(page, MEDIA_URL, themeOf(testInfo));
        await waitForMediaUi(page, open);
        await page.evaluate(({method, id}) => window.mediaUi[method](id), {method: open, id: preset});
        await page.evaluate((builder) => window.mediaUi.enterTemplatesView(builder), type);
        const modal = page.locator(`#${type}-builder-modal`);
        const importButton = modal.locator(`#${type}-builder-templates-import`);
        const status = modal.locator(`#${type}-builder-templates-status`);
        const saveUrl = `/ui/media/${type}-presets/save`;
        const responses = [];
        page.on("response", (response) => {
            if (response.url().endsWith(saveUrl) && response.ok()) {
                responses.push(response.json());
            }
        });
        try {
            await expect(importButton).toHaveText("Import Template");
            await expect(importButton).toBeEnabled();
            await expect(modal.locator(`#${type}-builder-templates-count`)).toBeHidden();
            await importButton.click();
            await expect(modal).toHaveAttribute("data-view", "default");
            await expect(page.locator(".toast__msg")).toHaveText("1 preset imported.");
            await expectContained(page.locator(".toast--anchored"), page);
            await page.screenshot({path: testInfo.outputPath(`${type}-single-import-complete.png`)});
            await page.locator(".toast__close").click();

            await page.evaluate((builder) => window.mediaUi.enterTemplatesView(builder), type);
            await modal.locator(`label[for="${type}-builder-templates-selection-mode"]`).click();
            const choices = modal.locator(".shared-builder-templates-choice .checkbox-hit-area");
            await choices.nth(0).click();
            await choices.nth(1).click();
            await expect(modal.locator(`#${type}-builder-templates-count`)).toHaveText("2 selected");
            await expect(modal.locator(`#${type}-builder-templates-customize`)).toBeHidden();
            await page.route(`**${saveUrl}`, (route) => route.fulfill({status: 400,
                contentType: "application/json", body: JSON.stringify({ok: false, error: "The preset could not be saved. Try again."})}));
            await importButton.click();
            await expect(status).toContainText("could not be saved");
            await expect(modal).toHaveAttribute("data-view", "templates");
            await expect(modal.locator(".shared-builder-templates-choice input:checked")).toHaveCount(2);
            const buttonBox = await importButton.boundingBox();
            const statusBox = await status.boundingBox();
            expect(statusBox.y).toBeGreaterThanOrEqual(buttonBox.y + buttonBox.height);
            expect(statusBox.y - buttonBox.y - buttonBox.height).toBeLessThanOrEqual(8);
            expect(statusBox.x + statusBox.width).toBeCloseTo(buttonBox.x + buttonBox.width, 0);
            await expectContained(modal.locator(".modal-content"), page);
            await page.screenshot({path: testInfo.outputPath(`${type}-bulk-import-error.png`)});

            await page.unroute(`**${saveUrl}`);
            await importButton.click();
            await expect(modal).toHaveAttribute("data-view", "default");
            await expect(page.locator(".toast__msg")).toHaveText("2 presets imported.");
            await expectContained(page.locator(".toast--anchored"), page);
            await page.screenshot({path: testInfo.outputPath(`${type}-bulk-import-complete.png`)});
        } finally {
            const saved = await Promise.all(responses);
            const csrf = await page.locator('meta[name="csrf-token"]').getAttribute("content");
            for (const result of saved) {
                const response = await page.request.post(`/ui/media/${type}-presets/delete`, {
                    form: {preset_id: String(result.data.saved_preset_id), _csrf: csrf},
                    headers: {"HX-Request": "true", "X-CSRF-Token": csrf},
                });
                expect(response.ok()).toBe(true);
            }
        }
    });

    test(`${type} template lists scroll and previews stay visible`, async ({page}, testInfo) => {
        await preparePage(page, MEDIA_URL, themeOf(testInfo));
        // The template dialog must not add overflow to the page header's existing width.
        const initialPageWidth = await page.evaluate(() => document.documentElement.scrollWidth);
        await waitForMediaUi(page, open);
        await page.evaluate(({method, id}) => window.mediaUi[method](id), {method: open, id: preset});
        await page.evaluate((builder) => window.mediaUi.enterTemplatesView(builder), type);

        const modal = page.locator(`#${type}-builder-modal`);
        const list = modal.locator(".shared-builder-templates-list-inner");
        const preview = modal.locator(".shared-builder-templates-preview-inner");
        await expect(modal).toHaveAttribute("data-view", "templates");
        await expect(list.locator(".shared-builder-templates-item").first()).toBeVisible();
        await expect(preview.locator(".combobox").first()).toBeVisible();
        expect((await list.locator(".shared-builder-templates-item").first().boundingBox())?.height || 0)
            .toBeGreaterThanOrEqual(24);
        await expect(list.locator("input[type=checkbox]")).toHaveCount(0);
        const categoriesRow = modal.locator(".shared-builder-templates-category-control").nth(0);
        const selectionRow = modal.locator(".shared-builder-templates-category-control").nth(1);
        const categoriesBox = await categoriesRow.boundingBox();
        const selectionBox = await selectionRow.boundingBox();
        expect(selectionBox.y).toBeGreaterThanOrEqual(categoriesBox.y + categoriesBox.height);
        expect(selectionBox.x).toBeCloseTo(categoriesBox.x, 0);
        expect(selectionBox.width).toBeCloseTo(categoriesBox.width, 0);
        await modal.locator(`label[for="${type}-builder-templates-selection-mode"]`).click();
        await expect(modal.getByRole("switch", {name: "Select Multiple", exact: true})).toBeChecked();
        const alignment = await list.evaluate((element) => {
            const category = element.querySelector(".shared-builder-templates-category");
            const row = element.querySelector(".shared-builder-templates-choice");
            const box = row.querySelector("input").getBoundingClientRect();
            const bounds = row.getBoundingClientRect();
            return {
                categoryLeft: category.getBoundingClientRect().left + parseFloat(getComputedStyle(category).paddingLeft),
                checkboxLeft: box.left,
                inset: box.left - bounds.left,
                background: getComputedStyle(row).backgroundColor,
            };
        });
        expect(alignment.checkboxLeft).toBeCloseTo(alignment.categoryLeft, 0);
        expect(alignment.inset).toBeGreaterThan(0);
        expect(alignment.background).not.toBe("rgba(0, 0, 0, 0)");
        await expectContained(modal.locator(".modal-content"), page);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(initialPageWidth);

        const metrics = await list.evaluate((element) => {
            element.scrollTop = element.scrollHeight;
            return {
                top: element.scrollTop,
                height: element.clientHeight,
                scrollHeight: element.scrollHeight,
                overflow: getComputedStyle(element).overflowY,
            };
        });
        expect(metrics.overflow).toBe("auto");
        if (type === "filter") {
            await expect(preview.locator(".condition-col-headers"))
                .toContainText("Comparison Value");
            await expect(preview.locator(".condition-col-headers"))
                .toContainText("And/Or");
            expect(metrics.scrollHeight).toBeGreaterThan(metrics.height);
            expect(metrics.top).toBeGreaterThan(0);
            await list.locator(".shared-builder-templates-item").last().click();
            expect(await list.evaluate((element) => element.scrollTop)).toBeGreaterThan(0);
        }

        const veil = await preview.evaluate((element) => getComputedStyle(element, "::after").backgroundColor);
        expect(veil).toBe("rgba(0, 0, 0, 0)");

        if (type === "style") {
            await modal.getByRole("searchbox", {name: "Search templates"}).click();
            await modal.getByRole("searchbox", {name: "Search templates"}).fill("Certification Colors");
            const scroller = modal.locator(".shared-builder-templates-preview-rows");
            await expect(preview.locator(".style-builder-row")).toHaveCount(35);
            await scroller.hover();
            await page.mouse.wheel(0, 500);
            await expect.poll(() => scroller.evaluate((element) => element.scrollTop)).toBeGreaterThan(0);
        }

        await page.evaluate((builder) => window.mediaUi.leaveTemplatesView(builder), type);
        await modal.locator(".modal-close").click();
    });
}

test("template search, category toggle and descriptions work in all builders", async ({page}, testInfo) => {
    await preparePage(page, MEDIA_URL, themeOf(testInfo));
    const initialPageWidth = await page.evaluate(() => document.documentElement.scrollWidth);

    for (const {type, open, preset} of BUILDERS) {
        await waitForMediaUi(page, open);
        await page.evaluate(({method, id}) => window.mediaUi[method](id), {method: open, id: preset});
        await page.evaluate((builder) => window.mediaUi.enterTemplatesView(builder), type);
        const modal = page.locator(`#${type}-builder-modal`);
        const search = modal.getByRole("searchbox", {name: "Search templates"});
        const toggle = modal.getByRole("switch", {name: "Categories"});
        const items = modal.locator(".shared-builder-templates-item");
        const headings = modal.locator(".shared-builder-templates-category");
        const name = modal.locator(`#${type}-builder-templates-name`);
        const description = modal.locator(`#${type}-builder-templates-description`);
        const importButton = modal.locator(`#${type}-builder-templates-import`);
        const customizeButton = modal.locator(`#${type}-builder-templates-customize`);

        await expect(search).toBeVisible();
        await expect(toggle).toBeChecked();
        expect(await headings.count()).toBeGreaterThan(0);
        await modal.locator(`label[for="${type}-builder-templates-categories"]`).click();
        await expect(headings).toHaveCount(0);
        const names = await items.allTextContents();
        expect(names).toEqual([...names].sort((a, b) => a.localeCompare(b, undefined, {numeric: true, sensitivity: "base"})));
        await modal.locator(`label[for="${type}-builder-templates-categories"]`).click();

        await search.fill("DV");
        expect(await items.count()).toBeGreaterThan(0);
        await expect(name).not.toHaveText("Select a template");
        await expect(description).not.toBeEmpty();
        await expect(customizeButton).toBeEnabled();
        await expect(importButton).toBeEnabled();
        await expect(importButton).toHaveText("Import Template");
        await expect(modal.locator(`#${type}-builder-templates-count`)).toBeHidden();
        await expect(modal.locator(".shared-builder-templates-choice input")).toHaveCount(0);
        await modal.locator(`label[for="${type}-builder-templates-selection-mode"]`).click();
        await expect(importButton).toBeDisabled();
        await expect(importButton).toHaveText("Import Selected");
        await expect(customizeButton).toBeHidden();
        await modal.locator(".shared-builder-templates-choice .checkbox-hit-area").first().click();
        await expect(modal.locator(".shared-builder-templates-choice input[type=checkbox]").first()).toBeChecked();
        await expect(importButton).toBeEnabled();
        await expectContained(modal.locator(".modal-content"), page);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(initialPageWidth);
        await page.screenshot({path: testInfo.outputPath(`${type}-template-search.png`)});

        await search.fill("zzzz no matching template");
        await expect(items).toHaveCount(0);
        await expect(description).toBeEmpty();
        await expect(customizeButton).toBeDisabled();
        await expect(importButton).toBeEnabled();
        await search.fill("");
        expect(await items.count()).toBeGreaterThan(0);
        await expect(importButton).toBeEnabled();
        const anotherChoice = modal.locator(".shared-builder-templates-choice:has(input:not(:checked)) .checkbox-hit-area").first();
        await anotherChoice.click();
        await expect(customizeButton).toBeDisabled();
        await expect(customizeButton).toBeHidden();
        await modal.locator(`label[for="${type}-builder-templates-selection-mode"]`).click();
        await expect(modal.getByRole("switch", {name: "Select Multiple", exact: true})).not.toBeChecked();
        await expect(modal.locator(".shared-builder-templates-choice input")).toHaveCount(0);
        await expect(customizeButton).toBeVisible();
        await expect(importButton).toHaveText("Import Template");
        await expect(importButton).toBeEnabled();

        await page.evaluate((builder) => window.mediaUi.leaveTemplatesView(builder), type);
        await modal.locator(".modal-close").click();
    }
});
