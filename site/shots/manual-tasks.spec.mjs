/**
 * The shots of the "Tasks" manual pages, in site/content/manual/tasks/.
 *
 * Run Task shows task-picker, Staged Files shows staged and File History shows file-history,
 * which home.spec.mjs takes. None of the shots here shows an address, so none redacts.
 */

import {clickRow, dialog, fileRowId, open, openMediaTable, openRun, settle, shot} from "./shot.mjs";

// Run Task set up for Remove Audio in Other Languages on the first file. Every install holds that
// task, so the showcase needs nothing of its own for this shot. Nothing is launched.
shot("run-task-options", {}, async (page) => {
    await openMediaTable(page);
    await clickRow(page, await fileRowId(page));
    await page.evaluate(() => window.mediaUi.openTaskPicker());
    // Remove Audio in Other Languages's tile, by its task key, rather than the tile's pin button.
    await page.locator('#task-picker-tiles [data-action="task-picker.select-task"][data-task-key="3bb18fdb"]').click();
    await page.locator("#task-picker-configure").waitFor();
    await settle(page);

    return dialog(page);
});

// The task monitor of the newest finished live run of Shorten Long Paths for Windows, which renamed 13
// episodes of Rick and Morty.
shot("monitor-run", {}, async (page) => openRun(page, "Shorten Long Paths for Windows"));

// The task monitor of the newest finished run of Check Browser Stream Skips, which read a few
// episodes of 86: Eighty Six and changed nothing, on its Skips list, so each line names the time
// and length of every skip Plex Web would make in Chrome.
shot("monitor-check", {}, async (page) => {
    const monitor = await openRun(page, "Check Browser Stream Skips");
    await monitor.getByRole("tab", {name: /^Skips/}).click();
    await settle(page);

    return monitor;
});

// The Changes panel of the first file waiting on Staged Files, the Convert to MKV run that
// staged shows, cut to that row.
shot("staged-changes", {viewport: {width: 1440, height: 760}}, async (page) => {
    await open(page, "/staged");
    const row = page.locator("[data-staged-row]").first();
    await row.locator('button[aria-label="Changes"]').click();
    await page.waitForFunction(() => !document.querySelector("[data-staged-row].is-open")?.textContent?.includes("Comparing with the original"), null, {polling: 100});
    await settle(page);

    return row;
});
