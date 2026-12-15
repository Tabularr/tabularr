import {expect, test} from "./fixtures.js";
import {applyStableStyle, expectNoPageOverflow, gridFileId, preparePage, themeOf, waitForHtmxQuiet, waitForMediaUi} from "./visual-helpers.js";

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

/**
 * Below 960 pixels the views, with New Group among them, sit in a menu behind a button, which
 * this opens when they are not shown. A wider window shows them beside the pane.
 * @param {import("@playwright/test").Page} page
 */
async function showViews(page) {
    const button = page.locator("[data-ttag-views]");
    if (!await button.isVisible() || await page.locator("#ttag-nav").isVisible()) {
        return;
    }
    // A button left marked open by a swap closes on its first click.
    if (await button.getAttribute("aria-expanded") === "true") {
        await button.click();
    }
    await button.click();
    await expect(page.locator("#ttag-nav")).toBeVisible();
}

test("tag editor offers group inheritance only after assigning a group", async ({page}, testInfo) => {
    await preparePage(page, "/settings/tags?view=all", themeOf(testInfo));
    await showViews(page);
    await page.getByRole("button", {name: "New Group", exact: true}).click();
    const groupDialog = page.locator(".ttag-group-editor");
    // A retry runs against the same fixture database, which still holds the group an earlier
    // attempt created, so each attempt names its own.
    const groupName = `Appearance ${testInfo.project.name} ${testInfo.retry}`;
    await groupDialog.locator('input[name="name"]').fill(groupName);
    await groupDialog.getByRole("button", {name: "Create Group"}).click();
    await expect(groupDialog).toBeHidden();
    // Creating a group opens its pane, whose New tag starts in that group. All tags is the
    // view whose New tag starts with no group, which is what this test needs.
    await waitForHtmxQuiet(page);
    await showViews(page);
    await page.locator('.ttag-nav-item[data-view="all"]').click();
    await expect(page.locator('#ttag-pane[data-view="all"]')).toBeVisible();
    await waitForHtmxQuiet(page);
    await page.locator('#ttag-pane button[hx-get="/partials/tags/editor"]').click();
    const dialog = page.locator(".ttag-editor");
    await expect(dialog).toBeVisible();
    const color = dialog.locator('input[name="follow_group_color"]');
    const icon = dialog.locator('input[name="follow_group_icon"]');
    const groupCombo = dialog.locator('.ttag-editor-combo[data-action-change="ttag-editor.group"]');
    await expect(color).toBeHidden();
    await expect(icon).toBeDisabled();
    await groupCombo.locator(".combobox").click();
    await groupCombo.locator('.combobox-option:not([data-value="0"])').first().click();
    await expect(color).toBeVisible();
    await expect(icon).toBeEnabled();
    await color.check();
    await icon.check();
    await groupCombo.locator(".combobox").click();
    await groupCombo.locator('.combobox-option[data-value="0"]').click();
    await expect(color).not.toBeChecked();
    await expect(icon).not.toBeChecked();
    await expect(color).toBeHidden();
    await expect(icon).toBeDisabled();
    await expectNoPageOverflow(page);
    await dialog.getByRole("button", {name: "Cancel", exact: true}).click();
    // HTMX wires a swapped-in pane's buttons in a settle task 20 ms after inserting it, so
    // Edit Group is clickable only once the group's pane is in and the swap has gone quiet.
    const groupNav = page.locator(".ttag-nav-item").filter({hasText: groupName});
    const groupView = await groupNav.getAttribute("data-view");
    await showViews(page);
    await groupNav.click();
    await expect(page.locator(`#ttag-pane[data-view="${groupView}"]`)).toBeVisible();
    await waitForHtmxQuiet(page);
    await page.getByRole("button", {name: "Edit Group", exact: true}).click();
    await groupDialog.getByRole("button", {name: "Delete Group", exact: true}).click();
    // Deleting a group asks first, with a button of the same name.
    await page.locator(".confirm-dialog").getByRole("button", {name: "Delete Group", exact: true}).click();
    await expect(groupDialog).toBeHidden();
});

test("title tag editor lists every tag under This library, with its last change", async ({page}, testInfo) => {
    await preparePage(page, "/media?sort=filename&dir=asc", themeOf(testInfo));
    await waitForMediaUi(page, "openDetailForFile");
    const fileId = await gridFileId(page, "Beacon Harbor");
    await page.evaluate((id) => window.mediaUi.openDetailForFile(id), fileId);
    await expect(page.locator("#media-detail-panel")).toContainText("Beacon Harbor");
    await page.evaluate(() => window.htmx.ajax("GET", "/partials/title/9002/tags?edit=1", {
        target: "#title-tag-dialog-mount", swap: "innerHTML",
    }));
    const dialog = page.locator(".title-tag-dialog-backdrop");
    await expect(dialog).toBeVisible();
    // A tag is one state with its last change, so one a rule added is listed and removed as any other is.
    const library = dialog.locator(".title-tag-editor-source");
    await expect(library).toHaveCount(1);
    await expect(library.locator(".title-tag-editor-source-title")).toHaveText("This library");
    await expect(library.locator(".title-tag-editor-source-count")).toHaveText("1");
    const tag = library.locator(".token-field-token");
    await expect(tag).toContainText("Needs Subtitles");
    await expect(tag).toHaveAttribute("data-tooltip", /^Added by the Auto Tagging rule “.+”, /);
    await expect(tag.locator(".token-field-remove")).toBeVisible();
    await expect(dialog.locator(".title-tag-editor-add .token-field-text"))
        .toHaveAttribute("placeholder", "Search tags to add…");
    await expect(dialog.locator(".title-tag-editor-add [data-ttag-new-tag]")).toBeVisible();
    await expectNoPageOverflow(page);
});

test("title tag chips paint Simple and Colorful in the theme", async ({page}, testInfo) => {
    await preparePage(page, "/settings/tags?view=all", themeOf(testInfo));
    const chip = page.locator('#ttag-pane .title-tag-chip[style*="--title-tag-fill"]').first();
    await expect(chip).toBeVisible();
    const paint = () => chip.evaluate((element) => {
        const style = getComputedStyle(element);
        const lead = element.querySelector(".title-tag-chip-dot, i");
        return {
            background: style.backgroundColor,
            border: style.borderTopWidth,
            radius: style.borderTopLeftRadius,
            label: style.color,
            leadColor: lead ? getComputedStyle(lead).color : "",
            leadShown: lead ? getComputedStyle(lead).display !== "none" : false,
        };
    });

    await expect(page.locator("html")).toHaveAttribute("data-tag-style", "simple");
    const simple = await paint();
    expect(simple.border).toBe("0px");
    expect(simple.radius).toBe("6px");
    expect(simple.leadShown).toBe(true);

    await page.evaluate(() => {
        document.documentElement.dataset.tagStyle = "colorful";
    });
    const colorful = await paint();
    expect(colorful.background).not.toBe(simple.background);
    expect(colorful.label).toBe(simple.label);
    expect(colorful.border).toBe("0px");
    if (colorful.leadColor !== "") {
        expect(colorful.leadColor).not.toBe(simple.leadColor);
    }
    await expectNoPageOverflow(page);
});

test("bulk tag appearance keeps color and icon choices independent", async ({page}, testInfo) => {
    await preparePage(page, "/settings/tags?view=all", themeOf(testInfo));
    const row = page.locator("#ttag-pane table[data-ttag-selectable='1'] tbody tr[data-tag-id]").first();
    await expect(row).toBeVisible();
    await row.locator(".checkbox-hit-area").click();
    await expect(row.locator("input[data-ttag-select]")).toBeChecked();
    await page.locator("[data-ttag-appearance]").click();

    const dialog = page.locator(".ttag-appearance-dialog");
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('[data-ttag-bulk-appearance-picker="color"]')).toBeHidden();
    await expect(dialog.locator('[data-ttag-bulk-appearance-picker="icon"]')).toBeHidden();
    await dialog.locator("#ttag-appearance-color-action .combobox").click();
    await dialog.locator('#ttag-appearance-color-action .combobox-option[data-value="set"]').click();
    await expect(dialog.locator('[data-ttag-bulk-appearance-picker="color"]')).toBeVisible();
    const colorPicker = dialog.locator('[data-ttag-bulk-appearance-picker="color"]');
    const swatches = colorPicker.locator(".ttag-swatch-grid").first().locator(".ttag-swatch");
    const firstSwatch = await swatches.first().boundingBox();
    const customColor = await colorPicker.locator(".ttag-custom-color").boundingBox();
    expect(firstSwatch.width).toBeGreaterThanOrEqual(18);
    // The swatches wrap into rows that span the column, so the widest row, not the last swatch,
    // shows the grid has its room, and Custom Color keeps its gap under the lowest row.
    const boxes = await swatches.evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().toJSON()));
    const left = Math.min(...boxes.map((box) => box.left));
    const right = Math.max(...boxes.map((box) => box.right));
    const bottom = Math.max(...boxes.map((box) => box.bottom));
    expect(right - left).toBeGreaterThanOrEqual(250);
    expect(customColor.y - bottom).toBeGreaterThanOrEqual(8);
    await expect(dialog.locator('[data-ttag-bulk-appearance-picker="icon"]')).toBeHidden();
    await dialog.locator("#ttag-appearance-icon-action .combobox").click();
    await dialog.locator('#ttag-appearance-icon-action .combobox-option[data-value="set"]').click();
    await expect(dialog.locator('[data-ttag-bulk-appearance-picker="icon"]')).toBeVisible();
    await expectNoPageOverflow(page);
    await dialog.locator(".modal-close").click();
    await row.locator(".ttag-tag-open").click();
    await expect(page.locator(".ttag-editor")).toBeVisible();
});

test("unlinked connection tags view loads without connections", async ({page}, testInfo) => {
    await preparePage(page, "/settings/tags?view=unlinked", themeOf(testInfo));
    await expect(page.locator('#ttag-pane[data-view="unlinked"]')).toBeVisible();
    await expect(page.locator("#ttag-pane-title")).toHaveText("Unlinked");
    await expect(page.locator("#ttag-pane")).toContainText("No connection tags are unlinked.");
    await expectNoPageOverflow(page);
});

test("tag rows drag from the tag and the local icon catalog is complete", async ({page}, testInfo) => {
    await preparePage(page, "/settings/tags?view=all", themeOf(testInfo));
    const row = page.locator("#ttag-pane table tbody tr[data-tag-id]").first();
    await expect(row).toBeVisible();
    await expect(row).not.toHaveAttribute("draggable", "true");
    await expect(row.locator(".ttag-tag-open")).toHaveAttribute("draggable", "true");
    const sizes = await page.locator("#ttag-page-size").getAttribute("data-combo");
    expect(JSON.parse(sizes).options.map((option) => option.value)).toEqual(["10", "25", "50", "100", "250", "500"]);

    await row.locator(".ttag-tag-open").click();
    const dialog = page.locator(".ttag-editor");
    await expect(dialog).toBeVisible();
    await dialog.locator("[data-ttag-editor-icon-more]").click();
    const picker = page.locator(".icon-picker-panel");
    await expect(picker).toBeVisible();
    await picker.locator('[data-icon-picker-tab="all"]').click();
    await expect(picker.locator(".icon-search-item")).toHaveCount(1389);
    await expectNoPageOverflow(page);
});
