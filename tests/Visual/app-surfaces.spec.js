import {expect, test} from "./fixtures.js";
import {
    applyStableStyle,
    expectCenteredVertically,
    expectContained,
    expectNoPageOverflow,
    gridFileId,
    openCtxDialog,
    preparePage,
    themeOf,
    checkGridFile,
    waitForMediaUi,
} from "./visual-helpers.js";

/**
 * The surfaces outside settings that carry their own layout: the login page, the media detail
 * panel, the task monitor, and the four builder-style modals.
 *
 * Every one of them is populated from the fixture rather than photographed empty. An
 * empty-state screenshot of a builder is a picture of one heading and a disabled button, and
 * would keep passing while the rows underneath it broke. prepare-fixture.php and
 * VisualFixtureSeed.php say which rows each of these needs.
 */

const MEDIA_URL = "/media?sort=filename&dir=asc";

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

/**
 * htmx is vendored (`web/assets/htmx/htmx.min.js`) and the layout declares a subresource-
 * integrity hash of its bytes. The failure that hash can cause is silent in every way that
 * matters: a browser given a mismatched integrity refuses the script outright, `window.htmx`
 * is never defined, and every hx-* attribute in the application simply does nothing. No
 * console error the server sees, no failed request, no changed pixel on a page that has not
 * swapped anything yet. HtmxVendoringTest holds the hash to the file; this holds the file to a
 * browser that ran it.
 */
test("htmx loads from this server", async ({page}, testInfo) => {
    await preparePage(page, "/settings/general", themeOf(testInfo));

    const version = await page.evaluate(() => globalThis.htmx?.version ?? null);

    expect(
        version,
        "window.htmx is undefined — the vendored script did not run, and no hx-* attribute on any page works.",
    ).toMatch(/^2\./);
});

/**
 * Back, Forward and Reload show only in the desktop window, and a reload keeps the folder.
 *
 * The buttons are in every page's markup and CSS shows them under `is-desktop-shell`, which
 * jsdom cannot check. The stand-in for `window.__TAURI__` is the one the shell injects.
 */
test("desktop window history buttons", async ({page}, testInfo) => {
    test.skip(testInfo.project.name !== "desktop-light", "One structural check, not four.");
    const folder = "/media/media/media/Series/ANIME/Aster Station";
    const url = "/media?path=" + encodeURIComponent(folder);
    const buttons = page.locator(".topbar-history-btn");

    await preparePage(page, url, themeOf(testInfo));
    await expect(buttons).toHaveCount(3);
    for (const button of await buttons.all()) {
        await expect(button).toBeHidden();
    }

    await page.addInitScript(() => {
        window.__TAURI__ = {
            core: {invoke: async () => null},
            event: {listen: async () => () => {}},
        };
    });
    await preparePage(page, url, themeOf(testInfo));
    for (const name of ["Back", "Forward", "Reload"]) {
        await expect(page.getByRole("button", {name, exact: true})).toBeVisible();
    }

    // The app's listener on `window` was added first, so this one sees its verdict. Chromium
    // reloads on F5 by itself, and the prevented default is what says the app took the key.
    await page.evaluate(() => {
        window.beforeReload = true;
        window.addEventListener("keydown", (event) => {
            sessionStorage.setItem("f5Prevented", String(event.defaultPrevented));
        });
    });
    await page.keyboard.press("F5");
    await page.waitForFunction(() => window.beforeReload === undefined);
    await page.locator("body").waitFor();
    expect(await page.evaluate(() => sessionStorage.getItem("f5Prevented"))).toBe("true");
    expect(new URL(page.url()).searchParams.get("path")).toBe(folder);
    await expect(page.locator("#filter-path")).toHaveValue(folder);
});

test("login page", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);

    // The login page exists at all only because the fixture selects a `forms` authentication
    // method. GET /login redirects to `/` while the policy is disabled. It is paired with
    // "disabled for local addresses", so the rest of the suite still reaches every page without
    // a session: see the config block in prepare-fixture.php.
    await preparePage(page, "/login", theme);

    // layout-auth.php, not layout.php, and that is a security property rather than a cosmetic
    // one. No sidebar, no Mercure subscribe URL, no module import map for someone who has not
    // authenticated. Asserted here so a login page that started rendering through the app
    // layout would fail on more than its pixels.
    await expect(page.locator(".sidebar")).toHaveCount(0);
    await expect(page.locator("#mem-widget")).toHaveCount(0);
    await expect(page.locator("input[name=\"username\"]")).toBeVisible();
    await expect(page.locator("input[name=\"password\"]")).toBeVisible();
    await expectNoPageOverflow(page);

    await expect(page).toHaveScreenshot("login.png", {fullPage: false});
});

test("media detail panel", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, MEDIA_URL, theme);
    await waitForMediaUi(page, "openDetailForFile");

    // Driven through the same entry point the row click uses, rather than by clicking the row:
    // a click also moves selection and focus, and the panel is what is being photographed.
    const fileId = await gridFileId(page);
    await page.evaluate((id) => window.mediaUi.openDetailForFile(id), fileId);

    const panel = page.locator("#media-detail-panel");
    await expect(panel).toBeVisible();
    await expect(panel).not.toHaveClass(/is-loading/);
    // The fixture's first row by filename. Asserting the title proves the panel filled from the
    // seeded rows rather than rendering its own empty shell.
    await expect(panel).toContainText("Aster Station");
    await expectNoPageOverflow(page);
    // The tabs take the band's bottom edge with no padding under them. From 960 pixels they sit
    // beside the poster, which centers on the whole band. Below 960 they run under the poster,
    // which starts at the band's top padding.
    if (testInfo.project.use.viewport.width >= 960) {
        await expectCenteredVertically(panel.locator(".media-detail__poster"), panel.locator(".media-detail__band"));
    } else {
        const {above, padding, gap} = await panel.evaluate((element) => {
            const bandElement = element.querySelector(".media-detail__band");
            const band = bandElement.getBoundingClientRect();
            const poster = element.querySelector(".media-detail__poster").getBoundingClientRect();
            const tabs = element.querySelector(".media-detail__tabs").getBoundingClientRect();
            return {above: poster.top - band.top, padding: parseFloat(getComputedStyle(bandElement).paddingTop), gap: tabs.top - poster.bottom};
        });
        expect(above).toBeCloseTo(padding, 0);
        expect(gap).toBeGreaterThanOrEqual(0);
    }

    await expect(page).toHaveScreenshot("media-detail-panel.png", {fullPage: false});
});

test("library band", async ({page}, testInfo) => {
    await preparePage(page, MEDIA_URL, themeOf(testInfo));

    // The fixture added nothing in the last 30 days, so the shelf is given a strip with one empty
    // poster as the panel renders it, which is what makes it taller than the band's padding leaves.
    await page.evaluate(() => {
        const strip = document.createElement("div");
        strip.className = "library-stats-shelf__strip";
        strip.innerHTML = "<div class=\"library-stats-shelf__row\"><button type=\"button\" class=\"library-stats-shelf__item\"><span class=\"media-panel-poster media-panel-poster--empty\"></span></button></div>";
        document.querySelector(".library-stats-shelf")?.append(strip);
        // A band with a strip lays out as one, which the panel marks by leaving this class off.
        document.querySelector(".library-stats-rest")?.classList.remove("library-stats-rest--without-strip");
    });

    const header = page.locator(".library-stats-header");
    await expect(page.locator(".library-stats-shelf__item")).toBeVisible();
    // The shelf spills into both paddings alike, and the name and figures center beside it.
    await expectCenteredVertically(page.locator(".library-stats-head"), header);
    await expectCenteredVertically(page.locator(".library-stats-shelf"), header);
});

test("media selection band", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, MEDIA_URL, theme);
    await waitForMediaUi(page, "openDetailForFile");

    // Two checked rows show the band in place of a detail.
    await checkGridFile(page, 0);
    await checkGridFile(page, 1);

    const band = page.locator("#media-actions-panel");
    await expect(band).toBeVisible();
    await expect(page.locator("#actions-selection-count")).toHaveText("2 files selected");
    // The size arrives with the summary.
    await expect(page.locator("#selection-size")).not.toBeEmpty();
    await expectNoPageOverflow(page);

    await expect(page).toHaveScreenshot("media-selection-band.png", {fullPage: false});
});

test("task monitor", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, "/tasks", theme);

    // Job 9100 is seeded COMPLETED with three job_files rows, one per outcome group, so the
    // progress bar, the status chips and all three row states are in one picture. A queued or
    // running job could not be used: any task worker draining the queue would claim it and
    // rewrite the rows mid-run.
    await page.evaluate(async () => {
        await window.htmx.ajax("GET", "/partials/task-monitor/9100", {
            target: "#task-log-modal-anchor",
            swap: "innerHTML",
        });
    });

    const modal = page.locator("#task-log-modal-anchor .modal-backdrop");
    await expect(modal).toBeVisible();
    await expect(page.locator("#task-log-modal-anchor")).toContainText("Aster Station - S01E01.mkv");
    // task-monitor-row.php calls itself the single source of truth for this <tr>, so one class
    // is the right thing to name here. An "or one of these two" selector is how a rename gets
    // to keep passing against whichever half still matches.
    await expect(page.locator("#task-log-modal-anchor .task-monitor-row")).toHaveCount(3);
    await expectNoPageOverflow(page);
    // The failure folder is the fixture's absolute path, which names the checkout and the worker
    // slot. It is pinned to one clipped box the way every other path in the suite is.
    await page.locator("#task-log-modal-anchor .tm-failure-folder").evaluateAll((folders) => {
        folders.forEach((folder) => folder.setAttribute("data-visual-nondeterministic", "text"));
    });

    await expect(page).toHaveScreenshot("task-monitor.png", {fullPage: false});

    await modal.locator(".modal-footer").getByRole("button", {name: "View Log"}).click();
    await expect(page.locator("#task-monitor-stack-anchor #task-log-modal-body")).toBeVisible();
});

test("bulk rename modal", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, MEDIA_URL, theme);
    // 9003/9004, not the two mediainfo-rich files: the dialog drops any file that is not on
    // disk, and only these two are. See VisualFixtureSeed::RENAME_FIXTURE_FILES.
    await openCtxDialog(page, "/partials/ctx-dialog/bulk-rename?file_ids[]=9003&file_ids[]=9004");
    await page.locator("#ctx-dialog-anchor").evaluate((anchor) => {
        anchor.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
    });

    const dialog = page.locator("#ctx-dialog-anchor .br-modal");
    await expect(page.locator("#bulk-rename-form")).toBeVisible();
    // Both files, with the before/after preview the module computes client-side. The list is
    // the layout that matters here, and an empty one is what "No valid files to rename" looks
    // like.
    await expect(page.locator("#bulk-rename-list .br-row")).toHaveCount(2);
    await expect(page.locator("#bulk-rename-form")).toContainText("Aster Station - S01E03.mkv");
    await expectContained(dialog, page);
    await expectNoPageOverflow(page);

    await expect(page).toHaveScreenshot("bulk-rename.png", {fullPage: false});

    const filter = page.locator("#br-file-filter");
    await filter.fill("S01E03");
    await expect(page.locator("#bulk-rename-list .br-row:visible")).toHaveCount(1);
    const filteredIds = await page.locator("#bulk-rename-form").evaluate((form) =>
        new FormData(form).getAll("file_ids[]"));
    expect(filteredIds).toEqual(["9003"]);
    await filter.fill("");

    await page.locator("#br-preset-saveas").click();
    const saveAs = page.locator("#br-preset-saveas-row");
    await expect(saveAs).toBeVisible();
    await expect(saveAs).toHaveCSS("position", "absolute");
    const nameBox = await saveAs.locator("#br-preset-name").boundingBox();
    expect(nameBox?.width).toBeGreaterThan(200);
    await expectContained(saveAs, page);
    await expect(page).toHaveScreenshot("bulk-rename-save-as.png", {fullPage: false});
});

test("bulk rename direct edits", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, MEDIA_URL, theme);
    await openCtxDialog(page, "/partials/ctx-dialog/bulk-rename?file_ids[]=9003&file_ids[]=9004");
    await page.locator("#ctx-dialog-anchor").evaluate((anchor) => {
        anchor.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
    });
    await page.locator('#br-mode-switch [data-mode="edit"]').click();
    await expect(page.locator("#bulk-rename-list .br-row--editable")).toHaveCount(2);

    // One edit counted from each end, then the editor open on the first name with the episode
    // number selected, so the other row shows the selection preview while the list aligns right.
    await page.evaluate(async () => {
        const {writeEditList} = await import("app/bulk-rename");
        const anchor = document.getElementById("ctx-dialog-anchor");
        writeEditList(anchor, {items: [
            {anchor: "start", offset: 0, remove: 0, insert: "2026 "},
            {anchor: "end", offset: 0, remove: 0, insert: " [x265]"},
        ], includeExtension: false});
    });
    await page.locator('#br-edit-anchor [data-anchor="end"]').click();
    await page.evaluate(async () => {
        const {openNameEditor} = await import("app/bulk-rename-editor");
        const form = document.getElementById("bulk-rename-form");
        const row = form.querySelector(".br-row");
        const end = "2026 Aster Station - S01E03".length;
        openNameEditor(form, row, end - 6, end);
    });
    await expect(page.locator("#br-edit-list [role='listitem']")).toHaveCount(2);
    await expect(page.locator(".br-name-input")).toHaveValue("2026 Aster Station - S01E03 [x265]");
    await expect.poll(() => page.evaluate(() => CSS.highlights.get("br-selection-preview")?.size ?? 0)).toBe(1);
    await expect(page.locator("#bulk-rename-list .br-row").nth(1).locator(".br-new-name"))
        .toHaveText("2026 Beacon Harbor - S02E08 [x265].mkv");
    await expectNoPageOverflow(page);

    await expect(page).toHaveScreenshot("bulk-rename-direct-edits.png", {fullPage: false});
});

test("bulk rename List and Template modes", async ({page}, testInfo) => {
    await preparePage(page, MEDIA_URL, themeOf(testInfo));
    await openCtxDialog(page, "/partials/ctx-dialog/bulk-rename?file_ids[]=9003&file_ids[]=9004");
    await page.locator("#ctx-dialog-anchor").evaluate(anchor => {
        anchor.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
    });
    const geometry = () => page.locator(".br-modal, #bulk-rename-list, #br-mode-switch").evaluateAll(elements => elements.map(el => el.getBoundingClientRect().y));
    const initial = await geometry();
    for (const mode of ["name_list", "template", "edit", "current_name"]) {
        await page.locator(`#br-mode-switch [data-mode="${mode}"]`).click();
        expect(await geometry()).toEqual(initial);
        if (mode === "name_list") {
            await page.locator('#br-name-list').fill('A new name.mkv');
            await expect(page.locator('#br-list-warning')).toBeVisible();
            expect(await geometry()).toEqual(initial);
            await expect(page).toHaveScreenshot("bulk-rename-list.png", {fullPage: false});
        } else if (mode === "template") {
            await expect(page).toHaveScreenshot("bulk-rename-template.png", {fullPage: false});
        } else if (mode === "edit") {
            await page.evaluate(async () => {
                const {writeEditList} = await import("app/bulk-rename");
                writeEditList(document.getElementById("ctx-dialog-anchor"), {items: [{anchor: "start", offset: 0, remove: 0, insert: "New "}], includeExtension: false});
            });
            expect(await geometry()).toEqual(initial);
            await page.locator('#br-edit-clear').click();
            expect(await geometry()).toEqual(initial);
        }
    }
    await page.locator('#br-preset-saveas').click();
    expect(await geometry()).toEqual(initial);
    await expectNoPageOverflow(page);
});

test("bulk rename on a short window", async ({page}, testInfo) => {
    await preparePage(page, MEDIA_URL, themeOf(testInfo));
    await page.setViewportSize({width: page.viewportSize()?.width ?? 1280, height: 480});
    await openCtxDialog(page, "/partials/ctx-dialog/bulk-rename?file_ids[]=9003&file_ids[]=9004");
    await page.locator("#ctx-dialog-anchor").evaluate(anchor => {
        anchor.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
    });
    // The list, the mode row, the panel and the options stack without drawing over each other.
    const stack = () => page.locator("#bulk-rename-list, .br-rules-top, .br-mode-panels, .br-subtitle-options")
        .evaluateAll(elements => elements.map(el => {
            const box = el.getBoundingClientRect();
            return {top: box.top, bottom: box.bottom};
        }));
    for (const mode of ["current_name", "name_list", "template", "edit"]) {
        await page.locator(`#br-mode-switch [data-mode="${mode}"]`).click();
        const boxes = await stack();
        for (let i = 1; i < boxes.length; i++) {
            expect(boxes[i].top, mode).toBeGreaterThanOrEqual(boxes[i - 1].bottom);
        }
    }
    await expectNoPageOverflow(page);
});

test("filter builder modal", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, MEDIA_URL, theme);
    await waitForMediaUi(page, "openFilterBuilder");

    // Opened on a seeded preset rather than on a blank draft: the rows are the builder, and a
    // new draft renders exactly one empty one. 9004 is "Dual audio". Two rules, so the
    // multi-row layout and the joiner between rows are both in the picture. The id is a fixture
    // constant (VisualFixtureSeed), not something read back off the page, because reading it
    // off the preset combo would make this test fail for the combo's reasons rather than the
    // builder's.
    await page.evaluate(() => window.mediaUi.openFilterBuilder("9004"));

    const modal = page.locator("#filter-builder-modal");
    await expect(modal).toBeVisible();
    await expect(modal.locator("#filter-builder-rows .condition-row")).toHaveCount(2);
    const firstRow = modal.locator("#filter-builder-rows .condition-row").first();
    const measureTracks = () => firstRow.evaluate((row) => {
        const box = (selector) => row.querySelector(selector)?.getBoundingClientRect();
        return {
            rowHeight: row.getBoundingClientRect().height,
            columnWidth: box(".condition-column")?.width || 0,
            comparisonWidth: box(".condition-comparison-cell")?.width || 0,
        };
    });
    // Polled, because the builder re-renders its rows after the first one is visible. A read
    // that lands on the row being replaced finds its comboboxes not built yet. The checks use
    // the read the poll accepted, since a second read can land on another re-render.
    /** @type {{rowHeight: number, columnWidth: number, comparisonWidth: number}} */
    let trackMetrics = {rowHeight: 0, columnWidth: 0, comparisonWidth: 0};
    await expect.poll(async () => (trackMetrics = await measureTracks()).columnWidth).toBeGreaterThan(0);
    // A row is one line from 960 pixels. Below that its value wraps under its field.
    if (testInfo.project.use.viewport.width >= 960) {
        expect(trackMetrics.rowHeight).toBeLessThanOrEqual(45);
    }
    expect(trackMetrics.comparisonWidth).toBeGreaterThan(trackMetrics.columnWidth);
    await expect(firstRow.locator(".columns-picker-trigger")).toHaveAttribute("data-tooltip", /Audio Language Count$/);
    await expectContained(modal.locator(".modal-content").first(), page);
    await expectNoPageOverflow(page);

    await expect(page).toHaveScreenshot("filter-builder.png", {fullPage: false});
});

test("column builder modal", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, MEDIA_URL, theme);
    await waitForMediaUi(page, "openColumnBuilder");

    // 9001 is the seeded "Codec Audit" column preset. Four columns, so the list has rows to
    // reorder and toggle rather than being the one-row shell a new draft opens with.
    await page.evaluate(() => window.mediaUi.openColumnBuilder("9001"));

    const modal = page.locator("#column-builder-modal");
    await expect(modal).toBeVisible();
    await expect(modal.locator("#column-builder-rows .column-builder-row")).toHaveCount(4);
    await expectContained(modal.locator(".modal-content").first(), page);
    await expectNoPageOverflow(page);

    await expect(page).toHaveScreenshot("column-builder.png", {fullPage: false});
});

test("track preset builder modal", async ({page}, testInfo) => {
    const theme = themeOf(testInfo);
    await preparePage(page, MEDIA_URL, theme);
    await waitForMediaUi(page, "openTrackPresetBuilder");

    // Standalone, not inside the edit-tracks dialog: without #et-builder-view on the page the
    // builder fetches itself with `standalone=1` and mounts into #ctx-dialog-anchor, which is
    // the form of it that has its own modal chrome to photograph.
    await page.evaluate(async () => {
        await window.mediaUi.openTrackPresetBuilder(9001);
    });

    const builder = page.locator("#track-preset-builder-modal");
    await expect(builder).toBeVisible();
    await expectContained(builder, page);
    await expectNoPageOverflow(page);

    await expect(page).toHaveScreenshot("track-preset-builder.png", {fullPage: false});
});
