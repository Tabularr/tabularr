import {expect, test} from "./fixtures.js";
import {applyStableStyle, preparePage, themeOf, waitForHtmxQuiet} from "./visual-helpers.js";

/**
 * A field joined with its buttons in a settings row, such as the Tabularr Metadata Provider's Address
 * with its Show address and Copy address buttons, keeps the field and every button inside the row's
 * value column.
 *
 * Every field in a settings row has a floor of 220px, which a joined field gives up so that its
 * buttons fit beside it. When the field kept the floor, the Address's two buttons were pushed past
 * the column and the Copy address button hung over the edge of the card. The Address row shows only
 * while Show Advanced and the Tabularr Metadata Provider are on, so the test turns both on and puts them back after,
 * because the settings page snapshots of the same worker read those settings too.
 */

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

/** Whether this test turned each switch on, so the cleanup turns off only what it turned on. */
const turnedOn = {advanced: false, answer: false};

/**
 * Saves Show Advanced, the one switch for every settings page.
 *
 * @param {import("@playwright/test").Page} page
 * @param {boolean} shown
 */
async function saveShowAdvanced(page, shown) {
    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute("content");
    const response = await page.request.post("/settings/save", {
        form: {key: "ui.show_advanced_settings", value: shown ? "1" : "0", value_type: "bool", category: "ui", _csrf: csrf ?? ""},
        headers: {"HX-Request": "true", "X-CSRF-Token": csrf ?? ""},
    });
    expect(response.ok()).toBe(true);
}

/**
 * Flips the Tabularr Metadata Provider as a person does, and waits until the section has redrawn.
 *
 * @param {import("@playwright/test").Page} page
 * @param {boolean} on
 */
async function flipProvider(page, on) {
    await page.locator('label:has(input[aria-label="Tabularr Metadata Provider"])').click();
    if (on) {
        // Turning it on asks first, in a dialog that names what Plex needs.
        const confirm = page.getByRole("dialog", {name: /Turn On Tabularr Metadata Provider/});
        await confirm.getByRole("button", {name: "Turn On", exact: true}).click();
    }
    await page.locator("#plex-provider-base").waitFor({state: on ? "visible" : "detached"});
    await waitForHtmxQuiet(page);
}

test.afterEach(async ({page}) => {
    if (turnedOn.answer) {
        await flipProvider(page, false);
        turnedOn.answer = false;
    }
    if (turnedOn.advanced) {
        await saveShowAdvanced(page, false);
        turnedOn.advanced = false;
    }
});

test("a joined field and its buttons stay inside the settings row", async ({page}, testInfo) => {
    await preparePage(page, "/settings/metadata", themeOf(testInfo));
    if (!await page.locator("#show-advanced-toggle").isChecked()) {
        await saveShowAdvanced(page, true);
        turnedOn.advanced = true;
        await preparePage(page, "/settings/metadata", themeOf(testInfo));
    }
    if (await page.locator("#plex-provider-base").count() === 0) {
        await flipProvider(page, true);
        turnedOn.answer = true;
    }
    await expect(page.locator("#plex-provider-address")).toBeVisible();

    const outside = await page.evaluate(() => {
        const found = [];
        for (const join of document.querySelectorAll(".settings-page .settings-row .control-join")) {
            const value = join.closest(".settings-row-value")?.getBoundingClientRect();
            if (!value || join.getClientRects().length === 0) {
                continue;
            }
            for (const part of join.children) {
                const box = part.getBoundingClientRect();
                if (box.width > 0 && (box.left < value.left - 0.5 || box.right > value.right + 0.5)) {
                    const row = join.closest(".settings-row")?.getAttribute("data-setting-key") ?? "";
                    found.push(`${row}: ${part.getAttribute("aria-label") ?? part.className} ends ${Math.round(box.right - value.right)}px past the column`);
                }
            }
        }

        return found;
    });

    expect(outside).toEqual([]);
});

/**
 * In a window 960 pixels wide a settings row's text column is 186 pixels wide, which is less than a
 * long task name takes on one line. On Media Tools the row of the speech model's program names Set
 * Languages of Undetermined Audio Tracks, and the name was drawn over the control beside it.
 */
test("a long name in a settings row's text stays in its column at 960 pixels", async ({page}, testInfo) => {
    test.skip(testInfo.project.name !== "desktop-light", "One width check, not four.");
    await page.setViewportSize({width: 960, height: 900});
    await preparePage(page, "/settings/tools", "light");
    const outside = await page.evaluate(() => {
        document.querySelectorAll("[data-hide-advanced]").forEach((element) => element.removeAttribute("data-hide-advanced"));
        const names = [...document.querySelectorAll(".settings-row-key > .settings-row-desc .option-name")];
        const past = names.filter((name) => name.getBoundingClientRect().right > name.closest(".settings-row-key").getBoundingClientRect().right + 1);

        return {read: names.length, past: past.map((name) => name.textContent)};
    });
    expect(outside.read).toBeGreaterThan(0);
    expect(outside.past).toEqual([]);
});
