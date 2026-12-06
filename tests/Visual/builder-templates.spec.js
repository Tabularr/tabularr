import {expect, test} from "./fixtures.js";
import {applyStableStyle, expectContained, preparePage, themeOf, waitForMediaUi} from "./visual-helpers.js";

const MEDIA_URL = "/media?sort=filename&dir=asc";
const BUILDERS = [
    {type: "column", open: "openColumnBuilder", preset: "9001", plural: "column presets"},
    {type: "filter", open: "openFilterBuilder", preset: "9004", plural: "filters"},
    {type: "style", open: "openStyleBuilder", preset: "9006", plural: "styles"},
];

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

/**
 * Opens a builder on its preset and enters Templates, the browser of the presets that come with
 * Tabularr, which opens on Included with a card for each preset.
 * @param {import("@playwright/test").Page} page
 * @param {{type: string, open: string, preset: string}} builder
 */
async function openTemplates(page, {type, open, preset}) {
    await waitForMediaUi(page, open);
    await page.evaluate(({method, id}) => window.mediaUi[method](id), {method: open, id: preset});
    await page.evaluate((kind) => window.mediaUi.enterTemplatesView(kind), type);
    const modal = page.locator(`#${type}-builder-modal`);
    await expect(modal).toHaveAttribute("data-view", "templates");
    await expect(modal.locator(".preset-browser-open").first()).toBeVisible();
    return modal;
}

for (const builder of BUILDERS) {
    const {type} = builder;
    test(`${type} imports leave Templates on success and keep retry feedback beside the action`, async ({page}, testInfo) => {
        await preparePage(page, MEDIA_URL, themeOf(testInfo));
        const modal = await openTemplates(page, builder);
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
            // Opening a card shows the preset's details, where Import Template saves it.
            await modal.locator(".preset-browser-open").first().click();
            await expect(importButton).toHaveText("Import Template");
            await expect(importButton).toBeEnabled();
            await expect(modal.locator(`#${type}-builder-templates-count`)).toBeHidden();
            await importButton.click();
            await expect(modal).toHaveAttribute("data-view", "default");
            await expect(page.locator(".toast__msg")).toHaveText("1 preset imported.");
            await expectContained(page.locator(".toast--anchored"), page);
            await page.screenshot({path: testInfo.outputPath(`${type}-single-import-complete.png`)});
            await page.locator(".toast__close").click();

            // Select Multiple turns a card's click into a check, and Import Selected saves the checked ones.
            await page.evaluate((kind) => window.mediaUi.enterTemplatesView(kind), type);
            await modal.getByText("Select Multiple", {exact: true}).click();
            const choices = modal.locator(".preset-browser-open");
            await choices.nth(0).click();
            await choices.nth(1).click();
            await expect(modal.locator(`#${type}-builder-templates-count`)).toHaveText("2 selected");
            await expect(modal.locator(`#${type}-builder-templates-customize`)).toBeHidden();
            await expect(importButton).toHaveText("Import Selected");
            await page.route(`**${saveUrl}`, (route) => route.fulfill({status: 400,
                contentType: "application/json", body: JSON.stringify({ok: false, error: "The preset could not be saved. Try again."})}));
            await importButton.click();
            await expect(status).toContainText("could not be saved");
            await expect(modal).toHaveAttribute("data-view", "templates");
            await expect(modal.locator('.preset-browser-open[aria-pressed="true"]')).toHaveCount(2);
            await expectContained(status, page);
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
        // The template browser must not add overflow to the page header's existing width.
        const initialPageWidth = await page.evaluate(() => document.documentElement.scrollWidth);
        const modal = await openTemplates(page, builder);
        const items = modal.locator(".preset-browser-items");
        const cards = modal.locator(".preset-browser-item");
        expect((await cards.first().boundingBox())?.height || 0).toBeGreaterThanOrEqual(24);
        await expectContained(modal.locator(".modal-content"), page);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(initialPageWidth);

        const metrics = await items.evaluate((element) => {
            element.scrollTop = element.scrollHeight;
            return {top: element.scrollTop, height: element.clientHeight, scrollHeight: element.scrollHeight, overflow: getComputedStyle(element).overflowY};
        });
        expect(metrics.overflow).toBe("auto");
        if (metrics.scrollHeight > metrics.height) {
            expect(metrics.top).toBeGreaterThan(0);
        }

        // The last card opens its preset's details, whose rows the builder draws beside the preset's own facts.
        await modal.locator(".preset-browser-open").last().click();
        const rows = modal.locator(`#${type}-builder-templates-detail-rows`);
        await expect(rows).toBeVisible();
        await expect(modal.locator(".preset-browser-side h2")).not.toBeEmpty();
        await expect(modal.locator(".preset-browser-side-description")).not.toBeEmpty();
        const veil = await rows.evaluate((element) => getComputedStyle(element, "::after").backgroundColor);
        expect(veil).toBe("rgba(0, 0, 0, 0)");
        await expectContained(modal.locator(".modal-content"), page);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(initialPageWidth);

        await page.evaluate((kind) => window.mediaUi.leaveTemplatesView(kind), type);
        await modal.locator(".modal-close").click();
    });
}

test("template search, categories and descriptions work in all builders", async ({page}, testInfo) => {
    await preparePage(page, MEDIA_URL, themeOf(testInfo));
    const initialPageWidth = await page.evaluate(() => document.documentElement.scrollWidth);

    for (const builder of BUILDERS) {
        const {type, plural} = builder;
        const modal = await openTemplates(page, builder);
        const search = modal.getByRole("searchbox", {name: `Search ${plural}`});
        const cards = modal.locator(".preset-browser-item");
        const rail = modal.locator(".preset-browser-rail-item");
        const importButton = modal.locator(`#${type}-builder-templates-import`);
        const customizeButton = modal.locator(`#${type}-builder-templates-customize`);
        const selectMultiple = modal.getByText("Select Multiple", {exact: true});

        await expect(search).toBeVisible();
        const all = await cards.count();
        expect(all).toBeGreaterThan(0);
        expect(await rail.count()).toBeGreaterThan(1);
        // A category narrows the cards to its own, and All shows every one again.
        await rail.nth(1).click();
        const narrowed = await cards.count();
        expect(narrowed).toBeGreaterThan(0);
        expect(narrowed).toBeLessThan(all);
        await rail.first().click();
        await expect(cards).toHaveCount(all);

        await search.fill("DV");
        expect(await cards.count()).toBeGreaterThan(0);
        await expect(importButton).toBeHidden();
        await modal.locator(".preset-browser-open").first().click();
        await expect(modal.locator(".preset-browser-side h2")).not.toBeEmpty();
        await expect(modal.locator(".preset-browser-side-description")).not.toBeEmpty();
        await expect(customizeButton).toBeEnabled();
        await expect(importButton).toBeEnabled();
        await expect(importButton).toHaveText("Import Template");
        await modal.locator(`#${type}-builder-templates-back`).click();

        await selectMultiple.click();
        await expect(importButton).toBeDisabled();
        await expect(importButton).toHaveText("Import Selected");
        await expect(customizeButton).toBeHidden();
        await modal.locator(".preset-browser-open").first().click();
        await expect(modal.locator('.preset-browser-open[aria-pressed="true"]')).toHaveCount(1);
        await expect(importButton).toBeEnabled();
        await expectContained(modal.locator(".modal-content"), page);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(initialPageWidth);
        await page.screenshot({path: testInfo.outputPath(`${type}-template-search.png`)});

        await search.fill("zzzz no matching template");
        await expect(cards).toHaveCount(0);
        await expect(modal.getByText(`No ${plural} match.`)).toBeVisible();
        await search.fill("");
        expect(await cards.count()).toBeGreaterThan(0);
        await expect(importButton).toBeEnabled();
        await selectMultiple.click();
        await expect(modal.getByRole("switch", {name: "Select Multiple", exact: true})).not.toBeChecked();
        await expect(modal.locator(".preset-browser-open[aria-pressed]")).toHaveCount(0);
        await expect(importButton).toBeHidden();

        await page.evaluate((kind) => window.mediaUi.leaveTemplatesView(kind), type);
        await modal.locator(".modal-close").click();
    }
});
