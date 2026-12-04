/**
 * The shots of the "Tasks" guides, in site/content/guides/tasks/.
 *
 * Dry runs shows monitor-dry, which first-hour.spec.mjs takes, and Task presets shows
 * task-presets, which home.spec.mjs takes. The schedule dialog shows no address and no path,
 * so its shot redacts nothing.
 */

import {dialog, open, openMediaTable, pageDownTo, settle, shot} from "./shot.mjs";

// The Templates view of the Tracks Preset Builder on Anime Dual Audio, with its settings in
// words. Every install ships the templates, and nothing is imported.
shot("track-templates", {}, async (page) => {
    await openMediaTable(page);
    await page.evaluate(() => window.mediaUi.openTrackPresetBuilder());
    const builder = dialog(page);
    await builder.locator("[data-track-preset-menu-toggle]").click();
    await builder.locator('[data-track-preset-action="templates"]').click();
    await builder.locator("#tracks-builder-templates-list").getByText("Anime Dual Audio", {exact: true}).first().click();
    await settle(page);
    await page.mouse.move(0, 0);

    return builder;
});

// The Watch History section of Settings, Backups with the showcase's invented weekly saves of
// Plex. The run that wrote the newest one has no detail in its task monitor, so tasks shows it.
shot("watch-history", {viewport: {width: 1440, height: 1000}}, async (page) => {
    await open(page, "/settings/backups");
    const section = page.locator("#watch-history");
    await section.getByRole("button", {name: /^Restore/}).first().waitFor();

    return section;
});

// The Tasks page with the showcase's finished runs, the invented Save Watch History among them.
shot("tasks", {viewport: {width: 1440, height: 1200}}, async (page) => {
    await open(page, "/tasks");
    await page.getByText("Save Watch History").first().waitFor();

    return pageDownTo(page, page.locator(".td-row").filter({hasText: "Remove Subtitles in Other Languages"}).first());
});

// The Add Schedule dialog, filled in for a weekly run of Fix Subtitle Files with its
// built-in Standard Fix preset, and never saved. Every install holds that preset, so the
// showcase needs nothing of its own for this shot.
shot("schedule-dialog", {}, async (page) => {
    await open(page, "/settings/schedules");
    await page.locator("#add-schedule-btn").click();
    const picker = page.locator("#schedule-kind-picker");
    await picker.locator('.kind-card[data-kind="subtitles"]').click();
    // Fix Subtitle Files, the visible row of the kind's list rather than its hidden search copy.
    await picker.getByRole("button", {name: /^Fix Subtitle Files\b/}).click();
    await page.locator("#schedule-form").waitFor();

    await page.locator("#schedule-name").fill("Weekly subtitle fixes");
    await page.locator("#schedule-preset-combo .combobox-toggle").click();
    await page.locator("#schedule-preset-combo .combobox-option").filter({hasText: /^Standard Fix/}).click();
    await page.locator("#schedule-interval-value").fill("7");
    await page.locator("#schedule-anchor-time").fill("03:00");
    // Moves the focus off the fields, so no menu or focus ring shows in the shot.
    await page.locator("#schedule-modal-title").click();
    await settle(page);

    return dialog(page);
});
