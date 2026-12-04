/**
 * The shots of the "Reference" manual pages, in site/content/manual/reference/.
 *
 * Filter conditions is tables and shows no shot. token-picker belongs to Filename tokens, under
 * "The token picker". It shows titles and codecs and no address, so it redacts nothing.
 *
 * Bulk Rename lists only files that exist, so the showcase guest holds an empty file for each
 * of the two episodes.
 */

import {clickRow, contextMenu, dialog, fileRowId, open, openMediaTable, settle, shot, videoNamed} from "./shot.mjs";

// The app's own help, at /help.
shot("help", {viewport: {width: 1440, height: 1000}}, async (page) => {
    await open(page, "/help");

    return null;
});

// The help panel beside Settings, Libraries, opened with F1 on the page's own topic.
shot("help-panel", {viewport: {width: 1600, height: 1000}}, async (page) => {
    await open(page, "/settings/libraries");
    await page.keyboard.press("F1");
    await page.locator("#help-panel h1, #help-panel h2").first().waitFor();
    await settle(page);

    return null;
});

// The Bulk Rename dialog in Template mode on the first two episodes of Cowboy Bebop, with the
// token picker open on the Series scope, so each row shows what its token prints for the first
// episode. Nothing is renamed.
shot("token-picker", {viewport: {width: 1600, height: 1100}}, async (page) => {
    await openMediaTable(page, "q=" + encodeURIComponent("Cowboy Bebop (1998) - S01E0"));
    const first = await fileRowId(page, videoNamed("S01E01"));
    const second = await fileRowId(page, videoNamed("S01E02"));
    await clickRow(page, first);
    await settle(page);
    await clickRow(page, second, {modifiers: ["Control"]});
    await settle(page);

    await (await contextMenu(page, first, "bulk-rename")).click();
    const box = dialog(page);
    await box.locator('#br-mode-switch [data-mode="template"]').click();
    await box.locator(".br-builder-toggle").click();
    await box.locator(".br-builder-panel:not([hidden]) .br-builder-row").first().waitFor();
    // No focused field or hovered button shows in the shot.
    await page.evaluate(() => /** @type {HTMLElement | null} */ (document.activeElement)?.blur());
    await page.mouse.move(0, 0);
    await settle(page);

    return box;
});
