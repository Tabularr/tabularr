import {expect, test} from "./fixtures.js";
import {addNoncedStyle, applyStableStyle, preparePage, themeOf} from "./visual-helpers.js";

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

test("memory process values stay readable after the pointer leaves", async ({page}, testInfo) => {
    test.skip(testInfo.project.use.viewport.width < 960, "The narrow top bar omits the memory widget.");
    // The fixture disables the runner. Its row uses the same cells without the web row's color override.
    await page.route("**/partials/mem-widget-panel", async (route) => {
        const response = await route.fetch();
        const body = (await response.text())
            .replace('class="mem-row-self"', "")
            .replace("Web server", "Background runner");
        await route.fulfill({response, body});
    });
    await preparePage(page, "/settings/general", themeOf(testInfo));
    await addNoncedStyle(page, "#mem-widget { visibility: visible !important; }");
    await page.locator("#mem-toggle").click();
    const panel = page.locator("#mem-panel");
    await expect(panel).toContainText("Background runner");
    await page.evaluate((theme) => document.documentElement.setAttribute("data-theme", theme), themeOf(testInfo));
    const value = panel.locator(".mem-processes tbody tr", {hasText: "Background runner"}).first().locator("td:last-child");
    await expect(value).toContainText(/\d/);
    await page.mouse.move(0, 0);
    const colors = await value.evaluate((cell) => {
        const probe = document.createElement("span");
        probe.style.color = "var(--text-primary)";
        cell.append(probe);
        const primary = getComputedStyle(probe).color;
        probe.remove();
        return {
            value: getComputedStyle(cell).color,
            primary,
            widget: getComputedStyle(document.querySelector("#mem-toggle")).color,
        };
    });
    expect(colors.value).toBe(colors.primary);
    expect(colors.value).not.toBe(colors.widget);
    const screenshot = testInfo.outputPath("memory-outside-hover.png");
    await page.screenshot({path: screenshot});
    await testInfo.attach("memory-outside-hover", {path: screenshot, contentType: "image/png"});
});

test("a sheet summary wraps within its pane", async ({page}, testInfo) => {
    await preparePage(page, "/media?sort=filename&dir=asc", themeOf(testInfo));
    // A long overview exercises the pane's clamp and its wrapping.
    await page.evaluate(() => {
        const detail = document.createElement("section");
        detail.className = "media-detail";
        detail.innerHTML = '<div class="media-detail__sheet"><div class="media-detail__pane">'
            + '<p class="media-detail__summary media-detail__summary--clamped">'
            + "A crew explores distant worlds while trying to find a way home. ".repeat(12)
            + "</p></div></div>";
        document.querySelector("#media-panel-shell").append(detail);
    });
    const summary = page.locator(".media-detail__summary");
    const dimensions = await summary.evaluate((element) => ({
        width: element.clientWidth,
        scrollWidth: element.scrollWidth,
        height: element.clientHeight,
        lineHeight: parseFloat(getComputedStyle(element).lineHeight),
    }));
    expect(dimensions.scrollWidth).toBeLessThanOrEqual(dimensions.width + 1);
    expect(dimensions.height).toBeGreaterThan(dimensions.lineHeight * 2);
    expect(dimensions.height).toBeLessThanOrEqual(dimensions.lineHeight * 4 + 1);
    const screenshot = testInfo.outputPath("wrapped-description.png");
    await page.screenshot({path: screenshot});
    await testInfo.attach("wrapped-description", {path: screenshot, contentType: "image/png"});
});
