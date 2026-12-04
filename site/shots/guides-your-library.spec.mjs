/**
 * The shots of the "Your library" guides, in site/content/guides/your-library/.
 *
 * "Add a library" shows add-path, which first-hour.spec.mjs takes for "Your first hour". The showcase's
 * libraries live under /media, and Settings, Libraries shows no connection address, so neither
 * shot redacts anything.
 */

import {dialog, open, openRun, pageDownTo, settle, shot} from "./shot.mjs";

// Settings, Libraries on All Libraries: the counts over every library, and each library's paths
// with the media manager and media server they name.
shot("libraries", {viewport: {width: 1440, height: 1200}}, async (page) => {
    await open(page, "/settings/libraries");

    return pageDownTo(page, page.locator("tr").filter({hasText: "/media/TV Shows"}).first());
});

// The metadata choices of the TV Shows library's path, which Edit Metadata opens from its path
// dialog, with Read NFO Files checked, in a window tall enough for the whole dialog. Nothing is saved.
shot("path-nfo", {viewport: {width: 1600, height: 1200}}, async (page) => {
    await open(page, "/settings/libraries");
    const row = page.locator("tr").filter({hasText: "/media/TV Shows"}).first();
    await row.getByRole("textbox", {name: /^Actions for /}).click();
    await page.locator("[role=option]:visible").filter({hasText: /^\s*Edit/}).first().click();
    await dialog(page).getByRole("button", {name: "Edit Metadata"}).click();
    const modal = dialog(page);
    await modal.locator("#path-read-nfo:checked").waitFor();
    await settle(page);
    await page.evaluate(() => /** @type {HTMLElement | null} */ (document.activeElement)?.blur());

    return modal;
});

// The task monitor of Get Latest from NFO Files over TV Shows. The showcase guest holds invented
// NFO files for four series, and its setup ran the task on them once.
shot("monitor-nfo", {}, async (page) => openRun(page, "Get Latest from NFO Files"));

// The first library's panel on Settings, Libraries, down to its paths: its counts, and the
// media manager and media servers its path names. The Danger zone card below is
// left out.
shot("library-detail", {}, async (page) => {
    await open(page, "/settings/libraries");
    await page.locator(".settings-master-item").nth(1).click();
    const panel = page.locator("article.library-detail:visible");
    const card = page.locator(".library-paths");
    // Centered rather than at the top, where the app's top bar would cover it.
    await card.evaluate((element) => element.scrollIntoView({block: "center"}));
    const top = await panel.boundingBox();
    const paths = await card.boundingBox();
    if (top === null || paths === null) {
        throw new Error("The library panel or its paths are not on the page.");
    }

    const margin = 12;

    return {clip: {x: top.x - margin, y: top.y - margin, width: top.width + 2 * margin, height: paths.y + paths.height - top.y + 2 * margin}};
});

// The menu beside Scan Libraries, open, with the button above it.
shot("scan-menu", {}, async (page) => {
    await open(page, "/settings/libraries");
    await page.locator("#scan-libraries-menu-input").click();
    const menu = page.locator("#scan-libraries-menu").getByRole("listbox");
    await menu.waitFor();
    await settle(page);

    const button = await page.locator(".library-detail-all-only .settings-detail-actions").boundingBox();
    const list = await menu.boundingBox();
    if (button === null || list === null) {
        throw new Error("The scan menu or its button is not on the page.");
    }
    const margin = 12;
    const x = Math.min(button.x, list.x) - margin;
    const y = button.y - margin;
    const right = Math.min(Math.max(button.x + button.width, list.x + list.width) + margin, page.viewportSize()?.width ?? Infinity);

    return {clip: {x, y, width: right - x, height: list.y + list.height + margin - y}};
});
