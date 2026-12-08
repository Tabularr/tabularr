/**
 * The shots of "Your first hour" and the ones it showed before it followed Setup:
 * setup-add-library, Setup's own Add Library dialog in "Choose your libraries", add-path, in "Add a library", detail-sources and filter-builder on the home page and in the
 * manual, monitor-dry in "Dry runs", and monitor-split on the home page. Each shot has one scenario.
 */

import {dialog, open, openDetail, openMediaTable, openRun, presetNamed, settle, shot} from "./shot.mjs";

// The Add Library Path dialog, opened from a library on Settings, Libraries, before a path is
// typed, in a window tall enough for the whole dialog.
shot("add-path", {viewport: {width: 1600, height: 1200}}, async (page) => {
    await open(page, "/settings/libraries");
    await page.getByRole("button", {name: /^Add Path/}).first().click();
    await settle(page);

    return dialog(page);
});

// Setup's own Add Library dialog, opened from the Choose Your Libraries step before anything is
// typed, which asks for the library's name, its kind of media, its default view, and its folder.
// The folder's description gives a Linux and a Windows example path, which the privacy gate
// refuses as paths outside /media, so the picture shows a path under /media in its place.
shot("setup-add-library", {
    viewport: {width: 1600, height: 1200},
    redact: {
        "#setup-library-form .modal-form-row:has(#setup-library-folder) .modal-form-desc": "The full path of the folder on this computer, such as /media/Movies.",
    },
}, async (page) => {
    await open(page, "/setup/libraries");
    await page.getByRole("button", {name: "Add Library", exact: true}).click();
    await page.locator("#setup-library-modal .modal-content").waitFor();
    await settle(page);

    return page.locator("#setup-library-modal .modal-content");
});

// The media panel's Sources tab for the first episode of Star Trek: The Next Generation, which
// every connected service knows.
shot("detail-sources", {}, async (page) => {
    const panel = await openDetail(page);
    await panel.locator("#media-detail-tab-sources").click();
    await settle(page);

    return panel;
});

// The Filter Preset Builder holding the showcase's filter preset of Japanese first audio and
// English second, with the column picker of its last row open under the two rows above it, which
// groups the columns by their source. The window is tall enough for the picker to open downward,
// and the shot holds the dialog and the picker.
shot("filter-builder", {viewport: {width: 1600, height: 1300}}, async (page) => {
    await openMediaTable(page);
    const preset = await presetNamed(page, "filter", "Japanese + English");
    await page.evaluate((id) => window.mediaUi.openFilterBuilder(String(id)), preset);
    await settle(page);
    const modal = page.locator("#filter-builder-modal .modal-content");
    const trigger = modal.locator(".columns-picker-trigger").last();
    await trigger.click();
    const picker = page.locator(".columns-picker.popover:visible");
    await picker.waitFor();
    await page.mouse.move(0, 0);
    await settle(page);
    const [box, opened, row] = [await modal.boundingBox(), await picker.boundingBox(), await trigger.boundingBox()];
    if (box === null || opened === null || row === null || opened.y < row.y) {
        throw new Error("The column picker of the last filter row did not open below it.");
    }
    const bottom = Math.max(box.y + box.height, opened.y + opened.height) + 16;

    return {clip: {x: box.x, y: box.y, width: box.width, height: bottom - box.y}};
});

/**
 * Opens the task monitor of the newest finished dry run of the task `name` on its Would Change
 * list, so each line names what the run would change. The run is found through the API with the
 * browser's session.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} name The task's name, such as "Remove Subtitles in Other Languages".
 */
async function openDryRun(page, name) {
    await open(page, "/tasks");
    const answer = await page.request.get("/api/v1/jobs?status=completed&limit=100");
    const jobs = (await answer.json()).data ?? [];
    const job = jobs.find((candidate) => candidate.dryRun && candidate.taskName === name);
    if (job === undefined) {
        throw new Error(`The showcase holds no finished dry run of ${name}.`);
    }
    await page.evaluate((id) => window.htmx.ajax("GET", "/partials/task-monitor/" + id, {
        target: "#task-log-modal-anchor",
        swap: "innerHTML",
    }), job.id);
    await settle(page);
    const monitor = page.locator("#task-log-modal-anchor .modal-content");
    await monitor.getByRole("tab", {name: /^Would change/i}).click();
    await settle(page);

    return monitor;
}

// The dry run of Remove Subtitles in Other Languages that the showcase holds over Batman: The Brave and
// the Bold, whose lines name the subtitle tracks the run would remove.
shot("monitor-dry", {}, async (page) => openDryRun(page, "Remove Subtitles in Other Languages"));

// The task monitor of the Split Multi-Episode Files run the showcase holds over four files of two
// episodes of SpongeBob SquarePants, with Details and Full paths on, so each line shows the file's
// path, the two parts it was split into with where each starts, and that they wait in Staged Files.
shot("monitor-split", {}, async (page) => {
    const monitor = await openRun(page, "Split Multi-Episode Files");
    await monitor.getByText("Full paths", {exact: true}).click();
    await monitor.locator('[data-view-toggle="full-paths"]:checked').waitFor({state: "attached"});
    await settle(page);

    return monitor;
});
