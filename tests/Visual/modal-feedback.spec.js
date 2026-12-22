import {expect, test} from "./fixtures.js";
import {applyStableStyle, openCtxDialog, preparePage, themeOf, waitForHtmxQuiet, waitForMediaUi} from "./visual-helpers.js";

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

/**
 * Answers the media page's remembered-state post, which a saved preset triggers by applying
 * itself. Remembered, it would open every later media page on this worker with that preset.
 */
async function keepRememberedStateUnchanged(page) {
    await page.route("**/ui/media/remembered-state", (route) => route.fulfill({json: {ok: true}}));
}

/** Measures the footer and its action buttons before and after feedback. */
async function footerLayout(footer) {
    return footer.evaluate((element) => {
        const rect = element.getBoundingClientRect();
        return {
            top: rect.top,
            height: rect.height,
            buttons: Array.from(element.querySelectorAll("button")).filter((button) => button.getClientRects().length)
                .map((button) => {
                    const box = button.getBoundingClientRect();
                    return {text: button.textContent.trim(), left: box.left, top: box.top, width: box.width, height: box.height};
                }),
        };
    });
}

/**
 * The footer's layout once the dialog has stopped moving. A dialog that just opened can still take
 * its fonts and its fields' heights, which recenters it and moves its footer by a few pixels, so a
 * layout read at once would differ from the next one with no feedback shown.
 */
async function settledFooterLayout(footer) {
    await footer.page().evaluate(() => document.fonts.ready);
    let last = "";
    await expect(async () => {
        const seen = JSON.stringify(await footerLayout(footer));
        const still = seen === last;
        last = seen;
        expect(still).toBe(true);
    }).toPass({intervals: [100], timeout: 7_500});
    return JSON.parse(last);
}

/** A connection test's timeout, padded so it wraps beside the buttons of a narrow dialog. */
const LONG_MESSAGE = "Plex unreachable: Connection timed out after 10013 milliseconds while the server at "
    + "media-server.example.com answered nothing on port 32400";

/**
 * Writes a long message into a footer's status and checks that it wraps beside the buttons.
 * The buttons keep their columns and their rows, and the ones after the message share its row
 * to its right. The footer may grow taller, which recenters the buttons on the message.
 */
async function expectLongFeedbackWraps(footer, status) {
    const columns = async () => (await footerLayout(footer)).buttons.map(({text, left, width}) => ({text, left, width}));
    const rows = async () => new Set((await footerLayout(footer)).buttons.map(({top}) => Math.round(top))).size;
    const before = await columns();
    const rowsBefore = await rows();
    await status.evaluate(async (element, message) => {
        const {setModalMessageEl} = await import("app/settings-editor-core");
        setModalMessageEl(element, message, "error");
    }, LONG_MESSAGE);
    expect(await columns()).toEqual(before);
    expect(await rows()).toBe(rowsBefore);
    // The buttons after the message share its row and start to its right.
    const following = await footer.evaluate((element, message) => {
        const text = Array.from(element.querySelectorAll(".inline-status__text")).find((node) => node.textContent === message);
        const line = text.getBoundingClientRect();
        return Array.from(element.querySelectorAll("button, a.btn"))
            .filter((button) => button.getClientRects().length && !button.closest(".segmented-control")
                && (text.compareDocumentPosition(button) & Node.DOCUMENT_POSITION_FOLLOWING))
            .map((button) => {
                const box = button.getBoundingClientRect();
                return {text: button.textContent.trim(), sharesRow: box.top < line.bottom && box.bottom > line.top, rightOfMessage: box.left >= line.right};
            });
    }, LONG_MESSAGE);
    expect(following.length).toBeGreaterThan(0);
    expect(following).toEqual(following.map(({text}) => ({text, sharesRow: true, rightOfMessage: true})));
}

/**
 * Checks that feedback starts at the left of its row, its icon first: one gap after the leading
 * items, such as Back, or at the start of the group that holds it. It stays level with the
 * buttons after it.
 */
async function expectFeedbackAtTheLeft(footer) {
    const placement = await footer.evaluate((element) => {
        const message = element.querySelector(".inline-status__text").getBoundingClientRect();
        const status = element.querySelector(".inline-status__text").closest(".inline-status");
        const first = Array.from(element.querySelectorAll("button:not([hidden])"))
            .find((button) => status.compareDocumentPosition(button) & Node.DOCUMENT_POSITION_FOLLOWING)
            .getBoundingClientRect();
        const leading = Array.from(element.children)
            .filter((child) => child.getClientRects().length && child !== status && !child.contains(status)
                && (child.compareDocumentPosition(status) & Node.DOCUMENT_POSITION_FOLLOWING))
            .map((child) => child.getBoundingClientRect())
            .filter((box) => box.top < message.bottom && box.bottom > message.top);
        const style = getComputedStyle(element);
        const start = leading.length
            ? Math.max(...leading.map((box) => box.right)) + parseFloat(style.columnGap)
            : element.getBoundingClientRect().left + parseFloat(style.paddingLeft) + parseFloat(style.borderLeftWidth);
        return {
            offset: status.getBoundingClientRect().left - start,
            verticalDifference: Math.abs((message.top + message.bottom) / 2 - (first.top + first.bottom) / 2),
        };
    });
    expect(Math.abs(placement.offset)).toBeLessThan(1);
    expect(placement.verticalDifference).toBeLessThan(2);
}

for (const [type, preset] of [["column", "9001"], ["filter", "9004"], ["style", "9006"]]) {
    test(`${type} save feedback stays beside Close without moving controls`, async ({page}, testInfo) => {
        await keepRememberedStateUnchanged(page);
        await preparePage(page, "/media?sort=filename&dir=asc", themeOf(testInfo));
        const method = `open${type[0].toUpperCase()}${type.slice(1)}Builder`;
        await waitForMediaUi(page, method);
        await page.evaluate(({name, id}) => window.mediaUi[name](id), {name: method, id: preset});
        const modal = page.locator(`#${type}-builder-modal`);
        const footer = modal.locator(".modal-footer.shared-builder-default-only");
        await expect(footer).toBeVisible();
        const save = footer.getByRole("button", {name: "Save", exact: true});
        await expect(save).toBeDisabled();
        // Save waits for an edit. The edit is the builder's own dirty flag, so the save that
        // follows writes the preset as it already is and the worker's fixture stays unchanged.
        await modal.evaluate((element, kind) => {
            window.appState[`${kind}BuilderDirty`] = true;
            element.dispatchEvent(new Event("input", {bubbles: true}));
        }, type);
        await expect(save).toBeEnabled();
        const before = await settledFooterLayout(footer);
        await save.click();
        await expect(modal.locator(`#${type}-builder-status`)).toHaveText("Preset saved.");
        await expect(save).toBeDisabled();
        await expect(save).not.toHaveAttribute("aria-busy", "true");
        expect(await footerLayout(footer)).toEqual(before);
        await expectFeedbackAtTheLeft(footer);
        await page.screenshot({path: testInfo.outputPath(`${type}-saved.png`)});
        await expectLongFeedbackWraps(footer, modal.locator(`#${type}-builder-status`));
        await page.screenshot({path: testInfo.outputPath(`${type}-long.png`)});
    });
}

for (const standalone of [true, false]) {
    test(`track preset feedback stays beside actions ${standalone ? "standalone" : "inside Edit tracks"}`, async ({page}, testInfo) => {
        // The Media page, Edit Tracks, and the builder each load their modules one at a time from
        // the worker's single-threaded server, which takes 22 to 27 of the 30 seconds a test has
        // on an idle machine, so any other work beside the suite ran this test out of time while
        // it waited for "Preset saved.", the last step before its time ran out.
        test.slow();
        await keepRememberedStateUnchanged(page);
        await preparePage(page, "/media?sort=filename&dir=asc", themeOf(testInfo));
        await waitForMediaUi(page, "openTrackPresetBuilder");
        if (!standalone) {
            await openCtxDialog(page, "/partials/ctx-dialog/edit-tracks?file_ids[]=9001");
        }
        await page.evaluate(() => window.mediaUi.openTrackPresetBuilder(9001));
        const root = page.locator("#track-preset-builder");
        const footer = root.locator('.modal-footer[data-tpb-view="default"]');
        await expect(footer).toBeVisible();
        const save = footer.getByRole("button", {name: "Save", exact: true});
        await expect(save).toBeDisabled();
        // Save waits for a field to differ from the saved preset. The renamed preset is
        // answered here rather than by the server, so the worker's fixture keeps its name.
        await page.route("**/partials/ctx-dialog/edit-tracks/presets/*", async (route) => {
            if (route.request().method() !== "POST") {
                await route.fallback();
                return;
            }
            const id = Number(new URL(route.request().url()).pathname.split("/").pop());
            await route.fulfill({json: {ok: true, data: {preset_id: id}}});
        });
        const name = root.locator("#track-preset-name");
        await name.fill(`${await name.inputValue()} edited`);
        await expect(save).toBeEnabled();
        const before = await settledFooterLayout(footer);
        await save.click();
        await expect(root.locator("#track-preset-builder-status")).toHaveText("Preset saved.");
        await expect(save).toBeDisabled();
        await expect(save).not.toHaveAttribute("aria-busy", "true");
        expect(await footerLayout(footer)).toEqual(before);
        await expectFeedbackAtTheLeft(footer);
        await page.screenshot({path: testInfo.outputPath("tracks-saved.png")});
        await expectLongFeedbackWraps(footer, root.locator("#track-preset-builder-status"));
        await page.screenshot({path: testInfo.outputPath("tracks-long.png")});
    });
}

test("a connection test's timeout wraps beside Edit Connection's buttons", async ({page}, testInfo) => {
    await preparePage(page, "/settings/connections", themeOf(testInfo));
    await waitForHtmxQuiet(page);
    await page.locator('.connection-row-name[data-conn-type="plex"]').first().click();
    await expect(page.locator("#connection-modal-title")).toHaveText("Edit Connection");
    const footer = page.locator("#connection-modal .modal-footer");
    await expect(footer.getByRole("button", {name: "Test Connection"})).toBeVisible();
    await expectLongFeedbackWraps(footer, page.locator("#connection-modal-message"));
    await page.screenshot({path: testInfo.outputPath("edit-connection-timeout.png")});
});

for (const section of ["connections", "libraries", "schedules", "tags", "backups", "security", "notifications", "triggers", "task-presets"]) {
    test(`${section} modal feedback shares the action row`, async ({page}, testInfo) => {
        await preparePage(page, `/settings/${section}`, themeOf(testInfo));
        await waitForHtmxQuiet(page);
        // A split footer holds its status in the actions group beside the buttons.
        const statuses = page.locator(".modal-footer > .inline-status, .modal-footer__actions > .inline-status");
        expect(await statuses.count()).toBeGreaterThan(0);
        let checked = 0;
        for (const status of await statuses.all()) {
            await status.evaluate(async (element) => {
                const {openModal} = await import("app/settings-editor-core");
                openModal(element.closest(".modal-backdrop"));
            });
            if (await status.evaluate((element) => element.parentElement.getClientRects().length > 0)) {
                const footer = status.locator("..");
                const before = await settledFooterLayout(footer);
                await status.evaluate(async (element) => {
                    const {setModalMessageEl} = await import("app/settings-editor-core");
                    setModalMessageEl(element, "Changes saved.", "success");
                });
                expect(await footerLayout(footer)).toEqual(before);
                await expectFeedbackAtTheLeft(footer);
                checked++;
                await page.screenshot({path: testInfo.outputPath(`${section}-feedback-${checked}.png`)});
                await expectLongFeedbackWraps(footer, status);
                await page.screenshot({path: testInfo.outputPath(`${section}-long-${checked}.png`)});
            }
            await status.evaluate(async (element) => {
                const {closeModal, setModalMessageEl} = await import("app/settings-editor-core");
                setModalMessageEl(element, "", "");
                closeModal(element.closest(".modal-backdrop"));
            });
        }
        expect(checked).toBeGreaterThan(0);
    });
}
