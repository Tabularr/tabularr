/**
 * `shot()`, which every scenario file uses to declare the screenshots it takes.
 *
 * Each shot is one test. The worker first proves that `SITE_SHOTS_URL` is the showcase, and
 * every test of a worker that cannot prove it fails before a page opens.
 */

import {expect, test as base} from "@playwright/test";
import {capture} from "./capture.mjs";
import {assertShowcase} from "./showcase.mjs";

export {expect};

const test = base.extend({
    showcase: [async ({}, use) => {
        await use(await assertShowcase(process.env));
    }, {scope: "worker", auto: true}],
});

/**
 * @typedef {import("./capture.mjs").Target} Target
 * @typedef {{redact?: Record<string, string>, viewport?: {width: number, height: number}, after?: Restore}} ShotOptions
 * @typedef {(page: import("@playwright/test").Page) => Promise<Target>} Arrange
 * @typedef {(page: import("@playwright/test").Page) => Promise<void>} Restore
 */

/**
 * Declares the shot `name`: `arrange` opens and sets up the page and returns what to capture.
 *
 * `SiteShotsTest` reads the name from this call, so it is always a string literal. An `after`
 * step puts back a setting `arrange` changed, so the shots after it see the showcase as built.
 *
 * @param {string} name The file name, as a page writes it in `shot:name`.
 * @param {ShotOptions} options
 * @param {Arrange} arrange
 */
export function shot(name, options, arrange) {
    test(name, async ({page}) => {
        if (options.viewport) {
            await page.setViewportSize(options.viewport);
        }
        const target = await arrange(page);
        try {
            await capture(page, name, target, {redact: options.redact});
        } finally {
            await options.after?.(page);
        }
    });
}

/**
 * Opens an app page and waits until it has finished loading its parts.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} url
 */
export async function open(page, url) {
    await page.goto(url, {waitUntil: "domcontentloaded"});
    if (new URL(page.url()).pathname.startsWith("/login")) {
        throw new Error("The showcase asks for a sign-in. Save a signed-in state and name it in SITE_SHOTS_STATE.");
    }
    await settle(page);
}

/**
 * Opens the Media Table, sorted by file name, and waits until its grid holds its first rows.
 *
 * `query` adds to the address, such as `library_ids=3&view=folder` or `q=Cowboy Bebop`.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} [query]
 */
export async function openMediaTable(page, query = "") {
    await open(page, "/media?sort=filename&dir=asc" + (query === "" ? "" : "&" + query));
    await waitForGrid(page);
}

/**
 * Waits until the table's canvas grid holds its first row and `window.mediaUi` is wired.
 *
 * @param {import("@playwright/test").Page} page
 */
export async function waitForGrid(page) {
    await until(page, async () => {
        if (typeof window.mediaUi?.openDetailForFile !== "function") {
            return false;
        }
        const {getMediaGrid} = await import("app/media-grid");
        const grid = getMediaGrid();

        return grid !== null && grid.rowAt(0) !== null;
    }, null, "the Media Table's first row");
}

/**
 * Runs `predicate` in the page every 100 ms until it answers true. The predicate can be async,
 * which `page.waitForFunction()` does not wait for: it takes the promise itself as true.
 *
 * @template T
 * @param {import("@playwright/test").Page} page
 * @param {(arg: T) => boolean | Promise<boolean>} predicate
 * @param {T} arg
 * @param {string} what What the wait is for, named in the error when it times out.
 * @param {number} [timeout]
 */
export async function until(page, predicate, arg, what, timeout = 15_000) {
    const deadline = Date.now() + timeout;
    while (!await page.evaluate(predicate, arg)) {
        if (Date.now() > deadline) {
            throw new Error(`Waited ${timeout} ms for ${what}.`);
        }
        await page.waitForTimeout(100);
    }
}

/**
 * @typedef {{id: number | string, kind: string, attrs: Record<string, any>, cells: string[]}} GridRow
 */

/**
 * The rows the table's grid holds now, in the order it shows them. The grid draws its rows on
 * a canvas, so a scenario finds a row here rather than in the DOM. A paged grid holds the
 * blocks it has loaded, and a tree holds every row it shows.
 *
 * @param {import("@playwright/test").Page} page
 * @returns {Promise<GridRow[]>}
 */
export async function gridRows(page) {
    return page.evaluate(async () => {
        const {getMediaGrid} = await import("app/media-grid");
        const grid = getMediaGrid();
        const rows = [];
        for (let index = 0; grid !== null && index < grid.rowCount; index++) {
            const row = grid.rowAt(index);
            if (row !== null) {
                rows.push({id: row.id, kind: row.kind, attrs: row.attrs, cells: row.cells});
            }
        }

        return rows;
    });
}

/**
 * The id of the first file row the grid holds that passes `match`, such as a video file or a
 * row whose cells name an episode. A placeholder for a file no scan has reached is no file.
 *
 * @param {import("@playwright/test").Page} page
 * @param {(row: GridRow) => boolean} [match]
 * @returns {Promise<number>}
 */
export async function fileRowId(page, match = () => true) {
    const row = (await gridRows(page)).find((candidate) => candidate.kind === "file" && !candidate.attrs.placeholder && match(candidate));
    if (row === undefined) {
        throw new Error("The Media Table holds no file row that matches.");
    }

    return Number(row.id);
}

/** Whether a row is a video file's. @param {GridRow} row */
export const isVideo = (row) => row.attrs.file_category === "video";

/**
 * Whether a row is a video file whose name holds `text`.
 *
 * @param {string} text
 * @returns {(row: GridRow) => boolean}
 */
export const videoNamed = (text) => (row) => isVideo(row) && String(row.attrs.filename).includes(text);

/**
 * Opens the Media Table on the first episode of Star Trek: The Next Generation and the media
 * panel of its file. Every connected service knows the series, and its long name shows how the
 * panel fits one.
 *
 * @param {import("@playwright/test").Page} page
 */
export async function openDetail(page) {
    await openMediaTable(page, "q=" + encodeURIComponent("Star Trek - The Next Generation (1987) - S01E01"));
    await page.evaluate((id) => window.mediaUi.openDetailForFile(id), await fileRowId(page, isVideo));
    await settle(page);

    return page.locator("#media-detail-panel");
}

/**
 * Scrolls the grid until the row `id` is drawn, and returns its index. A row past the blocks
 * the grid holds is found by reading the server's pages in turn, as the scroll would load them.
 *
 * @param {import("@playwright/test").Page} page
 * @param {number | string} id A file's id or a folder's path.
 * @returns {Promise<number>}
 */
export async function showRow(page, id) {
    const index = await page.evaluate(async (key) => {
        const {getMediaGrid} = await import("app/media-grid");
        const grid = getMediaGrid();
        let found = grid.indexOfId(key);
        for (let block = 1; found < 0 && !grid.listMode && block <= Math.ceil(grid.totalRows / grid.pageSize); block++) {
            const rows = (await grid.fetchPage(block)).rows || [];
            const at = rows.findIndex((row) => String(row.id) === key);
            if (at >= 0) {
                found = (block - 1) * grid.pageSize + at;
            }
        }
        if (found >= 0) {
            grid.scrollToIndex(found);
        }

        return found;
    }, String(id));
    if (index < 0) {
        throw new Error(`The Media Table holds no row "${id}".`);
    }
    await waitForDrawnRows(page);

    return index;
}

/**
 * Scrolls the grid so the row `id` sits `above` rows below the column headers.
 *
 * @param {import("@playwright/test").Page} page
 * @param {number | string} id
 * @param {number} above
 */
export async function placeRow(page, id, above) {
    const index = await showRow(page, id);
    await page.evaluate(async (top) => {
        const {getMediaGrid} = await import("app/media-grid");
        const grid = getMediaGrid();
        // Scrolled to the end first, the row then scrolls up into view and takes the top.
        grid.scrollToIndex(grid.rowCount - 1);
        grid.scrollToIndex(top);
    }, Math.max(0, index - above));
    await waitForDrawnRows(page);
}

/**
 * Waits until every row the canvas shows has arrived, so none draws as a blank placeholder.
 *
 * @param {import("@playwright/test").Page} page
 */
async function waitForDrawnRows(page) {
    await until(page, async () => {
        const {getMediaGrid} = await import("app/media-grid");
        const grid = getMediaGrid();
        const {first, count} = grid.visibleRange();
        for (let index = first; index < Math.min(grid.rowCount, first + count); index++) {
            if (grid.rowAt(index) === null) {
                return false;
            }
        }

        return true;
    }, null, "the rows the Media Table shows");
}

/**
 * Where the row `id` is on the page, scrolled into view first.
 *
 * @param {import("@playwright/test").Page} page
 * @param {number | string} id
 * @returns {Promise<{x: number, y: number, width: number, height: number}>}
 */
export async function rowBox(page, id) {
    const index = await showRow(page, id);
    const box = await page.evaluate(async (at) => {
        const {getMediaGrid} = await import("app/media-grid");
        const rect = getMediaGrid().rowRect(at);

        return rect === null ? null : {x: rect.left, y: rect.top, width: rect.width, height: rect.height};
    }, index);
    if (box === null) {
        throw new Error(`The Media Table's row "${id}" is not on screen.`);
    }

    return box;
}

/**
 * Clicks the row `id` on the canvas, past its checkbox and status lane, as a person picks a row.
 *
 * @param {import("@playwright/test").Page} page
 * @param {number | string} id
 * @param {{modifiers?: Array<"Control" | "Shift">}} [options]
 */
export async function clickRow(page, id, options = {}) {
    const box = await rowBox(page, id);
    await page.mouse.move(box.x + 200, box.y + box.height / 2);
    for (const key of options.modifiers ?? []) {
        await page.keyboard.down(key);
    }
    await page.mouse.down();
    await page.mouse.up();
    for (const key of options.modifiers ?? []) {
        await page.keyboard.up(key);
    }
}

/**
 * The id of the library `name`, which the Media Table's address takes in `library_ids`. The API
 * names a library by its key, so the id is read from the table's own list of libraries, and the
 * table is opened first when another page is open.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} name
 * @returns {Promise<string>}
 */
export async function libraryId(page, name) {
    if (!new URL(page.url()).pathname.startsWith("/media")) {
        await openMediaTable(page);
    }
    const id = await page.evaluate(async (wanted) => {
        const {appState} = await import("app/state");
        const library = (appState.filterLookupData?.libraries ?? []).find((/** @type {*} */ item) => item?.name === wanted);

        return library === undefined ? null : String(library.id);
    }, name);
    if (id === null) {
        throw new Error(`The showcase holds no library named "${name}".`);
    }

    return id;
}

/**
 * The id of the column, filter, or style preset `name`, read from its menu without choosing it.
 *
 * Choosing a preset in the menu saves it as the table's last one, which the later shots would
 * open on.
 *
 * @param {import("@playwright/test").Page} page
 * @param {"column" | "filter" | "style"} kind
 * @param {string} name
 */
export async function presetNamed(page, kind, name) {
    await page.locator(`#${kind}-preset-combo-input`).click();
    await page.locator("[role=option]:visible").first().waitFor();
    // An option shows the preset's name on its first line, and a built-in preset's description
    // on the lines below it, so the name is compared with the first line alone.
    const id = await page.locator("[role=option]:visible").evaluateAll((options, wanted) => {
        const option = options.find((element) => element.innerText.split("\n")[0].trim() === wanted);

        return option?.getAttribute("data-value") ?? null;
    }, name);
    await page.keyboard.press("Escape");
    if (id === null) {
        throw new Error(`The showcase holds no ${kind} preset named "${name}".`);
    }

    return id;
}

/**
 * Opens the task monitor of the newest finished run of the task `name`, found through the API
 * with the browser's session.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} name
 */
export async function openRun(page, name) {
    await open(page, "/tasks");
    const answer = await page.request.get("/api/v1/jobs?status=completed&limit=100");
    const job = ((await answer.json()).data ?? []).find((candidate) => !candidate.dryRun && candidate.taskName === name);
    if (job === undefined) {
        throw new Error(`The showcase holds no finished run of ${name}.`);
    }
    await page.evaluate((id) => window.htmx.ajax("GET", "/partials/task-monitor/" + id, {
        target: "#task-log-modal-anchor",
        swap: "innerHTML",
    }), job.id);
    await settle(page);

    return page.locator("#task-log-modal-anchor .modal-content");
}

/**
 * The page from its top to a little below `last`, so a page of rows ends after a whole one. The
 * scenario's window is tall enough to show that row.
 *
 * @param {import("@playwright/test").Page} page
 * @param {import("@playwright/test").Locator} last
 */
export async function pageDownTo(page, last) {
    const box = await last.boundingBox();
    const size = page.viewportSize();
    if (box === null || size === null || box.y + box.height > size.height) {
        throw new Error("The last row of the shot is not on screen.");
    }

    return {clip: {x: 0, y: 0, width: size.width, height: Math.min(size.height, Math.ceil(box.y + box.height) + 24)}};
}

/**
 * The open dialog's box, the last one when dialogs are stacked.
 *
 * @param {import("@playwright/test").Page} page
 */
export function dialog(page) {
    return page.locator(".modal-backdrop:not([hidden]) .modal-content").last();
}

/**
 * Right-clicks the table's row `id` and shows the menu row whose action is `action`, such as
 * `edit-tracks`. The click lands in the middle of the row.
 *
 * The submenu that holds the action is hovered open, so the returned row is visible.
 *
 * @param {import("@playwright/test").Page} page
 * @param {number | string} id The file's id.
 * @param {string} action The menu row's `data-action`.
 */
export async function contextMenu(page, id, action) {
    const box = await rowBox(page, id);
    await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2, {button: "right"});
    const selector = `[data-action="${action}"]`;
    const menu = page.locator("body > .ctx-menu");
    const item = menu.locator(selector);
    const submenu = menu.locator(":scope > .ctx-submenu-parent").filter({has: page.locator(selector)});
    if (await submenu.count() > 0) {
        await submenu.hover();
    }

    return item;
}

/**
 * Clicks the switch that holds `toggle`, as a person clicks it. The checkbox itself sits out of
 * sight inside its label.
 *
 * @param {import("@playwright/test").Locator} toggle
 */
export async function flip(toggle) {
    const label = toggle.locator("xpath=ancestor::label[1]");
    await label.scrollIntoViewIfNeeded();
    await label.click();
}

/**
 * Opens Settings, Metadata with Show advanced on or off, as its switch in the page header sets it.
 *
 * The switch is one setting for every settings page, so a shot that turns it on turns it off
 * again in its `after` step.
 *
 * @param {import("@playwright/test").Page} page
 * @param {boolean} shown
 */
export async function showAdvancedSettings(page, shown) {
    await open(page, "/settings/metadata");
    const toggle = page.locator("#show-advanced-toggle");
    if (await toggle.isChecked() !== shown) {
        const saved = page.waitForResponse((response) => new URL(response.url()).pathname === "/settings/save");
        await flip(toggle);
        await saved;
        await settle(page);
    }
}

/**
 * Turns the Tabularr Metadata Provider on Settings, Metadata on or off, and waits until the section has redrawn.
 * The page is open with Show advanced on, because the section is an advanced one.
 *
 * @param {import("@playwright/test").Page} page
 * @param {boolean} on
 */
export async function providerSwitch(page, on) {
    const toggle = page.locator('#plex-provider-rows input[type="checkbox"][aria-label="Tabularr Metadata Provider"]');
    if (await toggle.isChecked() !== on) {
        await flip(toggle);
        // Turning it on asks first, in a dialog that says what Plex then reaches.
        if (on) {
            await dialog(page).getByRole("button", {name: "Turn On"}).click();
        }
    }
    const base = page.locator("#plex-provider-base");
    if (on) {
        await base.waitFor();
        // Address for Plex stays empty until someone enters one, and the saved address under it
        // shows once Tabularr has made its secret part.
        await until(page, () => (document.getElementById("plex-provider-address")?.textContent ?? "").trim() !== "", null, "the saved address");
    } else {
        await base.waitFor({state: "detached"});
    }
    await settle(page);
}

/**
 * Puts Settings, Metadata back as the showcase has it: the Tabularr Metadata Provider off, then Show advanced off.
 *
 * @param {import("@playwright/test").Page} page
 */
export async function plexProviderOff(page) {
    await showAdvancedSettings(page, true);
    await providerSwitch(page, false);
    await showAdvancedSettings(page, false);
}

/**
 * Opens the showcase's Plex connection on Settings, Connections, and answers its dialog.
 *
 * @param {import("@playwright/test").Page} page
 */
export async function openPlexConnection(page) {
    await open(page, "/settings/connections");
    const row = page.locator('tr.connection-row[data-connection-id="plex"]');
    if (await row.count() === 0) {
        throw new Error("The showcase holds no Plex connection, and this shot shows one.");
    }
    await row.locator("[data-connection-edit]").click();
    const modal = page.locator("#connection-modal:not([hidden]) .modal-content");
    await modal.waitFor();
    await settle(page);

    return modal;
}

/**
 * Turns the Plex connection's permission Allow Changing Library Agents on or off and saves the
 * connection, which tests Plex first, so the showcase's Plex has to answer.
 *
 * @param {import("@playwright/test").Page} page
 * @param {boolean} allowed
 */
export async function allowLibraryAgents(page, allowed) {
    const modal = await openPlexConnection(page);
    const toggle = modal.locator('[data-connection-change="library_agents"] input[type="checkbox"]');
    if (await toggle.isChecked() === allowed) {
        await page.keyboard.press("Escape");
        await page.locator("#connection-modal").waitFor({state: "hidden"});

        return;
    }
    await flip(toggle);
    await modal.getByRole("button", {name: "Save Connection"}).click();
    await page.locator("#connection-modal").waitFor({state: "hidden", timeout: 30_000});
    await settle(page);
}

/**
 * Waits until no HTMX request has run for half a second.
 *
 * @param {import("@playwright/test").Page} page
 */
export async function settle(page) {
    await page.waitForFunction(() => document.querySelector(".htmx-request") === null, null, {polling: 100});
    await page.waitForTimeout(500);
    await page.waitForFunction(() => document.querySelector(".htmx-request") === null, null, {polling: 100});
}
