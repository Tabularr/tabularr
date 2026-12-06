import {expect, test} from "./fixtures.js";
import {applyStableStyle, expectOneTextColumn, openCtxDialog, preparePage, themeOf, waitForMediaUi} from "./visual-helpers.js";

/**
 * Every dialog a person can open, in each state it has, held to one text column and
 * photographed. A confirm is drawn with the options its caller passes, so each state is one
 * call. The other dialogs open the way the app opens them: a ctx dialog through its partial, a
 * settings dialog through its button.
 *
 * `expectOneTextColumn` fails a dialog whose blocks of text leave its body's column in left
 * edge, width, or alignment, and the screenshot catches what a measure cannot: spacing, color, and wrapping.
 */

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
    // The robot is picked at random from its pool, so each photograph draws the same one.
    await page.addInitScript(() => {
        let seed = 3;
        Math.random = () => {
            seed = (seed * 16807) % 2147483647;
            return (seed - 1) / 2147483646;
        };
    });
});

const FILES = Array.from({length: 24}, (_, i) => `Aster Station - S01E${String(i + 1).padStart(2, "0")} - A Much Longer Episode Title That Wraps In The List.mkv`);
const DELETE_LIBRARY = {
    title: "Delete Library", variant: "warning", okLabel: "Delete", okVariant: "warning",
    message: "This removes the library and all its paths. The files on disk stay.",
    detail: "Titles, file history, and tags stay unless their scanned data is deleted too, and the files join them again when the path is added back and scanned.",
    listLabel: "What goes away:", list: ["The library's paths and settings", "The files from the Media Table"],
    checkbox: {
        label: "Also permanently delete all scanned data for this library",
        escalate: {
            detail: [{text: "This cannot be undone.", variant: "danger"}], listLabel: "What will also be deleted:",
            list: ["Titles", "File history", "Tags on its titles"], okLabel: "Delete & Purge", okVariant: "danger",
            acknowledge: {label: "I understand this permanently deletes all scanned data for this library and cannot be undone.", required: true},
        },
    },
};
const DELETE_CONNECTION = {title: "Delete Connection", variant: "danger", okLabel: "Delete", message: 'Delete the connection "Living Room Plex"?', detail: "Its libraries, path mappings, and what it reported go with it."};

/** Each confirm state, as the options its caller passes and what is done once it is open. */
const CONFIRMS = [
    ["warning", {title: "Restart", variant: "warning", okLabel: "Restart", message: "Tabularr stops and starts again. Open pages reconnect when it is back.", detail: "Running tasks stop and start again when Tabularr is back."}],
    ["warning-untitled", {variant: "warning", message: "Stop the scan?"}],
    ["warning-list", DELETE_LIBRARY],
    ["warning-escalated", DELETE_LIBRARY, async (dialog) => dialog.locator(".confirm-dialog__checkbox input").first().check()],
    ["danger-list", {title: "Delete Runs", variant: "danger", okLabel: "Delete", message: "This deletes 1,284 runs from the task history. No file is touched.", detail: "Runs still queued or running, and runs with staged files waiting or rejected files that can return, are kept. This cannot be undone.", listLabel: "What is deleted:", list: ["The runs and their logs", "Their file lists", "Their reports"]}],
    ["danger-long-list", {title: "Delete Files for Good", variant: "danger", okLabel: "Delete", message: "This permanently deletes 24 files from the trash. They cannot be restored.", listLabel: "Files:", list: FILES}],
    ["danger-toggles", {title: "Purge Orphaned Files", variant: "danger", okLabel: "Purge Orphaned Files", message: "This permanently removes the scanned data of files whose path belongs to no library.", toggles: [{name: "plex", label: "Tell Plex", checked: true, help: "Plex refreshes the folders the files were in."}, {name: "sonarr", label: "Tell Sonarr", disabled: true, reason: "No Sonarr connection is set up."}]}],
    ["danger-waiting", {...DELETE_CONNECTION, task: "wait"}, async (dialog) => dialog.locator(".confirm-dialog__ok").click()],
    ["danger-error", {...DELETE_CONNECTION, task: "error"}, async (dialog) => dialog.locator(".confirm-dialog__ok").click()],
    ["plain-warning", {title: "Discard changes?", variant: "warning", okLabel: "Discard", message: "Closing discards your unsaved column preset changes.", illustration: false}],
    ["plain-danger", {title: "Delete Runs", variant: "danger", okLabel: "Delete", message: "This deletes 1,284 runs from the task history. No file is touched.", detail: "Runs still queued or running are kept. This cannot be undone.", listLabel: "What is deleted:", list: ["The runs and their logs", "Their file lists"], illustration: false}],
    ["primary-alternative", {title: "Did the files move?", variant: "primary", okLabel: "Re-point Files", message: "The library holds 5,167 files under the old location. Re-point them when the files moved with it, so their history and tags stay with them.", altOk: {label: "Keep As They Are"}}],
    ["primary-input", {title: "Rename Preset", okLabel: "Rename", message: "The preset keeps its options, and every schedule and trigger that uses it follows the new name.", input: {label: "Name", value: "Nightly subtitle clean"}}],
    ["info", {title: "Review All", variant: "info", okLabel: "Mark Reviewed", message: "312 runs are marked reviewed."}],
];

/**
 * Opens a confirm with `options`. A `task` of "wait" never answers, and one of "error" answers
 * with a refusal, so the two states a task-backed confirm has can be photographed.
 */
async function openConfirm(page, options) {
    await page.evaluate((opts) => {
        document.querySelectorAll(".confirm-backdrop").forEach((backdrop) => backdrop.remove());
        const kind = opts.task;
        const ask = {...opts};
        if (kind) {
            ask.task = {submit: () => new Promise((resolve) => {
                if (kind === "error") {
                    resolve({ok: false, error: "The connection did not answer within 30 seconds, so nothing was deleted."});
                }
            })};
        }
        void window.mediaUi.confirmAsk(ask);
    }, options);
    const dialog = page.locator(".confirm-dialog").last();
    await expect(dialog).toBeVisible();

    return dialog;
}

/** Waits for the robot, whose box is sized before it loads, and for the logos a dialog draws. */
async function imagesLoaded(dialog) {
    await dialog.evaluate((root) => new Promise((resolve) => {
        const started = Date.now();
        const check = () => {
            const images = [...root.querySelectorAll("img")].filter((img) => img.getClientRects().length > 0);
            if (images.every((img) => img.complete) || Date.now() - started > 5000) {
                // A logo is a span whose CSS draws it, so its picture loads as the style's.
                const styled = [...root.querySelectorAll("*")].flatMap((element) => {
                    const style = getComputedStyle(element);
                    return [style.backgroundImage, style.maskImage, style.webkitMaskImage]
                        .flatMap((value) => [...String(value).matchAll(/url\("?([^")]+)"?\)/g)].map((match) => match[1]));
                });
                const pictures = [...new Set(styled)].map((url) => Object.assign(new Image(), {src: url}));
                void Promise.all([...images, ...pictures].map((img) => img.decode().catch(() => null))).then(resolve);
                return;
            }
            setTimeout(check, 50);
        };
        setTimeout(check, 150);
    }));
}

for (const half of [0, 1]) {
    test(`every confirm state is one column, part ${half + 1}`, async ({page}, testInfo) => {
        test.slow();
        await preparePage(page, "/settings/general", themeOf(testInfo));
        await waitForMediaUi(page, "confirmAsk");
        for (const [name, options, then] of CONFIRMS.filter((_, index) => index % 2 === half)) {
            const dialog = await openConfirm(page, options);
            if (then) {
                await then(dialog);
            }
            await imagesLoaded(dialog);
            await page.mouse.move(0, 0);
            await expectOneTextColumn(dialog);
            await expect(dialog).toHaveScreenshot(`confirm-${name}.png`);
        }
    });
}

/** The question a Files to Skip change asks, with the count the server reads. */
test("Save Indexing Scope warns with the count of files the rule takes", async ({page}, testInfo) => {
    await preparePage(page, "/settings/scanning", themeOf(testInfo));
    await page.locator('[name="library.exclude.ignore_patterns"]').evaluate((field) => {
        field.value = "*/Season 01/*";
        field.dispatchEvent(new Event("input", {bubbles: true}));
    });
    await page.getByRole("button", {name: "Save", exact: true}).click();
    const dialog = page.locator(".confirm-dialog");
    await expect(dialog.locator("#confirm-title")).toHaveText("Save Indexing Scope");
    await expect(dialog).toHaveClass(/confirm-dialog--warning/);
    await expect(dialog).not.toContainText("Guard");
    await imagesLoaded(dialog);
    await page.mouse.move(0, 0);
    await expectOneTextColumn(dialog);
    await expect(dialog).toHaveScreenshot("confirm-save-indexing-scope.png");
});

const MEDIA = "/media?sort=filename&dir=asc";
const ctx = (url) => async (page) => openCtxDialog(page, url);
const press = (selector) => async (page) => page.locator(selector).first().click();
const named = (name) => async (page) => page.getByRole("button", {name, exact: true}).first().click();

/** The dialogs that are not confirms, by the page they open on. */
const DIALOGS = {
    [MEDIA]: [
        ["move", ctx("/partials/ctx-dialog/move?file_ids[]=9001")],
        ["copy", ctx("/partials/ctx-dialog/copy?file_ids[]=9001&file_ids[]=9002")],
        ["rename", ctx("/partials/ctx-dialog/rename?kind=file&file_id=9001")],
        ["trash", ctx("/partials/ctx-dialog/trash?files[]=9001&files[]=9002")],
        ["release-info", ctx("/partials/ctx-dialog/release-info?file_ids[]=9001&file_ids[]=9002")],
        ["metadata-choices", ctx("/partials/ctx-dialog/metadata-choices?title_ids=9001")],
    ],
    "/settings/libraries": [
        ["add-library", press("#add-library-btn")],
        ["media-location", async (page) => page.evaluate(() => document.body.dispatchEvent(new CustomEvent("change-media-location")))],
    ],
    "/settings/notifications": [["add-target", named("Add Target")]],
    "/settings/security": [["new-api-token", press("#api-token-create-open")]],
    "/settings/task-presets": [["import-preset", named("Import Preset")]],
    "/settings/backups": [
        ["export-settings", press("#settings-bundle-export-btn"), {ready: (dialog) => expect(dialog).not.toContainText("Building the file")}],
        ["import-settings", press("#settings-bundle-import-btn")],
        // The note names the fixture's own folder, which differs in each checkout, and the
        // date and the file names are today's. A longer folder wraps the note to another line,
        // which a mask does not hide, so the note names one folder in every checkout.
        ["export-library-list", press("#library-list-export-btn"), {
            mask: '.callout, input[type="date"], [data-library-list-name]',
            ready: (dialog) => dialog.locator(".callout").evaluate((callout) => {
                const walker = document.createTreeWalker(callout, NodeFilter.SHOW_TEXT);
                for (let node = walker.nextNode(); node !== null; node = walker.nextNode()) {
                    node.textContent = node.textContent.replace(/go to .+?\.(?=\sThe)/, "go to C:\\Tabularr\\library-lists.");
                }
            }),
        }],
        // The fixture's Plex is turned off, so the page draws Save Watch History unavailable. The
        // dialog still says so when Plex is turned off after the page opened, which is the state
        // this draws: the button gets back the action a page drawn while Plex was on has.
        ["save-watch-history", async (page) => {
            const button = page.locator('[data-setting-key="backups.save_watch_history"]');
            await expect(button).toHaveAttribute("aria-disabled", "true");
            await button.evaluate((element) => element.setAttribute("data-action", "watch-history.open-save"));
            // Playwright waits for an aria-disabled button to be enabled, so the click goes to the element.
            await button.evaluate((element) => element.click());
        }, {ready: (dialog) => expect(dialog.locator("#watch-history-save-title")).toBeVisible()}],
    ],
    "/settings/tags": [["new-tag", named("New Tag")]],
};

for (const [path, dialogs] of Object.entries(DIALOGS)) {
    test(`the dialogs on ${path} are one column`, async ({page}, testInfo) => {
        test.slow();
        // A ctx dialog swaps into its anchor, so the media page loads once for all of them.
        const once = path === MEDIA;
        if (once) {
            await preparePage(page, path, themeOf(testInfo));
        }
        for (const [name, open, {ready, mask} = {}] of dialogs) {
            if (once) {
                await page.evaluate(() => document.getElementById("ctx-dialog-anchor")?.replaceChildren());
            } else {
                await preparePage(page, path, themeOf(testInfo));
            }
            await waitForMediaUi(page, "confirmAsk");
            await open(page);
            const dialog = page.locator(".modal-backdrop:not([hidden]) .modal-content").last();
            await expect(dialog).toBeVisible();
            if (ready) {
                await ready(dialog);
            }
            await imagesLoaded(dialog);
            await page.mouse.move(0, 0);
            await expectOneTextColumn(dialog);
            await expect(dialog).toHaveScreenshot(`dialog-${name}.png`, mask ? {mask: [dialog.locator(mask)]} : {});
        }
    });
}
