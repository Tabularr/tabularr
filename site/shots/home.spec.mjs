/**
 * The shots of the home page, which `templates/home.php` shows.
 *
 * detail-sources, filter-builder and monitor-dry belong to first-hour.spec.mjs. The showcase's
 * Media Table opens on All Libraries as a flat list, with the Languages column preset and the
 * Premium Audio Marks style. A shot that needs another library or view names it in the address,
 * which the table does not remember.
 */

import {
    allowLibraryAgents,
    providerSwitch,
    clickRow,
    contextMenu,
    dialog,
    fileRowId,
    isVideo,
    libraryId,
    open,
    openDetail,
    openMediaTable,
    pageDownTo,
    plexProviderOff,
    presetNamed,
    settle,
    shot,
    showAdvancedSettings,
    until,
    videoNamed,
    waitForGrid,
} from "./shot.mjs";

/**
 * Opens the Media Table and its library band's Explore Library drawer.
 *
 * @param {import("@playwright/test").Page} page
 */
async function openExplore(page) {
    await openMediaTable(page);
    await page.getByRole("button", {name: /Explore Library/}).click();
    await settle(page);

    return page.locator("#library-stats-panel");
}

/**
 * The first id a preset control holds, or null when it holds none.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} selector The control's hidden input, such as `#column-preset-id`.
 */
async function presetOf(page, selector) {
    const value = await page.locator(selector).inputValue();

    return value.split(",")[0] || null;
}

// The whole app at the design width, on the showcase's Anime library grouped by folder, with the
// Tabularr Default style pack, so each file's size has its bar and each language its flag. The
// library band draws its backdrop at random from the library's titles, so the page opens again until
// the backdrop is A Certain Scientific Railgun, whose banner shows a face at the band's left, behind the
// library's name, where the band crops the top of a banner. The band's shelf names the title's id.
const HERO_BACKDROP = "A Certain Scientific Railgun";

shot("hero", {}, async (page) => {
    const anime = await libraryId(page, "Anime");
    await openMediaTable(page);
    const styles = await presetNamed(page, "style", "Tabularr Default");
    const url = `/media?sort=filename&dir=asc&view=folder&library_ids=${anime}&style_preset_ids=${styles}`;
    for (let attempt = 0; ; attempt++) {
        await open(page, url);
        await waitForGrid(page);
        const backdrop = page.locator(".library-stats-backdrop").first();
        await backdrop.waitFor();
        const id = await page.locator(`.library-stats-shelf__item[data-title-name="${HERO_BACKDROP}"]`).first().getAttribute("data-title-id");
        if (id === null) {
            throw new Error(`The Anime band names no title ${HERO_BACKDROP}.`);
        }
        if ((await backdrop.getAttribute("style") ?? "").includes(`/media/${id}/`)) {
            break;
        }
        if (attempt === 80) {
            throw new Error(`The Anime band drew no backdrop of ${HERO_BACKDROP} in 80 openings.`);
        }
    }
    await settle(page);

    return null;
});

// The Column Preset Builder holding the table's selected column preset.
shot("column-builder", {}, async (page) => {
    await openMediaTable(page);
    const preset = await presetOf(page, "#column-preset-id");
    await page.evaluate((id) => window.mediaUi.openColumnBuilder(id), preset);
    await settle(page);

    return page.locator("#column-builder-modal .modal-content");
});

// The right side of the Style Preset Builder holding Tabularr Default, a style preset every install has: each
// style's When, its Style, and the preview of how a cell looks, from the column headings to the builder's buttons.
// The left side holds the columns, which filter-builder shows with its column picker open. The picture starts at
// the Value heading, which makes it about 820 pixels wide, as wide as the part of column-builder and filter-builder
// that the home page's zoom frame shows, so the home page shows it whole, without the zoom, at the scale of the two
// pictures beside it.
shot("style-builder", {}, async (page) => {
    await openMediaTable(page);
    const preset = await presetNamed(page, "style", "Tabularr Default");
    await page.evaluate((id) => window.mediaUi.openStyleBuilder(String(id)), preset);
    await settle(page);
    const modal = page.locator("#style-builder-modal .modal-content");
    await page.mouse.move(0, 0);
    await settle(page);
    const box = await modal.boundingBox();
    const value = await modal.locator(".sbh-value").first().boundingBox();
    if (box === null || value === null) {
        throw new Error("The Style Preset Builder or its Value heading is not on screen.");
    }
    const left = value.x - 11;
    const top = value.y - 16;

    return {clip: {x: left, y: top, width: box.x + box.width - left, height: box.y + box.height - top}};
});

// The Media Table on the showcase's TV Shows library with the Sources column preset. Each of its
// columns is named after the app it comes from: Sonarr's status, monitoring, quality profile and
// network, and Plex's content rating, audience rating and the IMDb rating Plex passes on.
shot("sources-table", {}, async (page) => {
    await openMediaTable(page);
    const sources = await presetNamed(page, "column", "Sources");
    const tv = await libraryId(page, "TV Shows");
    await openMediaTable(page, `library_ids=${tv}&column_preset_id=${sources}`);

    return null;
});

/**
 * Shows or hides the Media Table's media panel with its toolbar button, which the app remembers.
 *
 * @param {import("@playwright/test").Page} page
 * @param {boolean} visible
 */
async function setMediaPanel(page, visible) {
    if (!new URL(page.url()).pathname.startsWith("/media")) {
        await openMediaTable(page);
    }
    const shown = await page.locator("#media-panel-shell").evaluate((shell) => !shell.hasAttribute("hidden"));
    if (shown !== visible) {
        await page.locator("#detail-shell-toggle-btn").click();
        await settle(page);
    }
}

// The Media Table on the showcase's Movies library with the Media Tracks column preset, at its
// first rows and scrolled sideways so the audio columns sit right beside the pinned file name.
// Each movie has its own layout of tracks: AAC, Opus, DTS, FLAC, AC-3, and E-AC-3 audio, two or
// three audio tracks in English, Japanese, French, Spanish, Hindi, or Tamil, and two to four
// subtitle tracks, so the cells show the audio formats, channels, languages, and default and
// forced flags, and the subtitle titles, formats, and languages, one value for each track. The
// showcase's amendment gives the movies of the first rows a dub and subtitle tracks in French,
// Spanish, German, Chinese, and Hindi, because the live library keeps one audio track and only
// English subtitles in most of them, so every row holds about as many tracks as the next. The media panel is hidden, because the Movies
// library's Recently Added strip shows titles that no shot may show, and shown again afterwards.
// Each column from the audio format to the subtitle language is fitted to its header and the
// rows in the frame, except the subtitle titles, which are cut to make room, and the pinned
// Filename column takes the room left, so every other one of these columns shows whole and the
// subtitle Default and Forced columns lie past the frame's right edge. It starts below the top
// bar, at the table's toolbar, whose Columns menu names the preset.
shot("track-columns", {after: (page) => setMediaPanel(page, true)}, async (page) => {
    await openMediaTable(page);
    const tracks = await presetNamed(page, "column", "Media Tracks");
    const movies = await libraryId(page, "Movies");
    await openMediaTable(page, `library_ids=${movies}&column_preset_id=${tracks}`);
    await setMediaPanel(page, false);
    try {
        return await trackColumnsFrame(page);
    } catch (error) {
        // The shot's own after step runs only once the picture is taken.
        await setMediaPanel(page, true);
        throw error;
    }
});

/**
 * Fits and scrolls the track-columns shot's table, and returns the clip below the top bar.
 *
 * @param {import("@playwright/test").Page} page
 */
async function trackColumnsFrame(page) {
    const problem = await page.evaluate(async ({first, last, capped}) => {
        const {getMediaGrid} = await import("app/media-grid");
        const layout = await import("app/table-layout");
        const grid = getMediaGrid();
        const keys = grid.columns.map((column) => column.key);
        const from = keys.indexOf(first);
        const to = keys.indexOf(last);
        if (from < 0 || to < from) {
            return `The Media Tracks column preset holds no columns from ${first} to ${last}.`;
        }
        const rows = [];
        for (let index = 0; index < Math.ceil(grid.shell.clientHeight / grid.rowHeight); index++) {
            const row = grid.rowAt(index);
            if (row) {
                rows.push(row);
            }
        }
        // Each track column is as wide as its header and the cells in the frame, as fitting a
        // column to its content makes it, so every value shows whole.
        let room = grid.shell.clientWidth;
        /** @type {Record<string, number>} */
        const widths = {};
        for (const key of keys.slice(from, to + 1)) {
            const header = grid.table.querySelector(`thead th[data-column-key="${key}"]`);
            const style = getComputedStyle(header);
            const insets = ["paddingLeft", "paddingRight", "borderLeftWidth", "borderRightWidth"]
                .reduce((sum, side) => sum + (parseFloat(style[side]) || 0), 0);
            const label = Math.ceil(header.querySelector(".media-table-header-label").scrollWidth + insets + 2);
            const width = Math.min(capped[key] ?? Number.POSITIVE_INFINITY, Math.max(label, grid.fitWidth(key, rows)));
            layout.setTemporaryColumnWidth(key, `${width}px`);
            widths[key] = width;
            room -= width;
        }
        let pinnedBeside = 0;
        for (const column of grid.columns.filter((column) => column.key !== "file.filename" && column.stickyLeft !== null && column.stickyLeft !== undefined)) {
            pinnedBeside += column.width;
        }
        room -= pinnedBeside;
        layout.applyPinnedColumnOffsets();
        layout.redrawCanvasColumns();
        await new Promise((resolve) => requestAnimationFrame(resolve));
        // The pinned Filename column takes the room the track columns leave, less what keeps a
        // header label of the columns scrolled under it off the table's left edge, where a
        // screenshot at 1.5 times the size shows a half pixel of it. The places are measured
        // from the first column that is not pinned, which do not move when the Filename
        // column's width changes. The width the Filename column gives up goes to the first
        // capped column, so the table still ends at the frame's right edge and can scroll as
        // far as the frame needs.
        const headers = [...grid.table.querySelectorAll("thead th[data-column-key]")];
        const unpinned = headers.find((header) => header.dataset.pinned !== "1" && header.dataset.columnKey !== "file.filename");
        const origin = unpinned.getBoundingClientRect().left;
        const firstHeader = headers.find((header) => header.dataset.columnKey === first);
        const startAt = firstHeader.getBoundingClientRect().left - origin;
        const labels = headers.slice(headers.indexOf(unpinned), headers.indexOf(firstHeader))
            .map((header) => header.querySelector(".media-table-header-label").getBoundingClientRect())
            .map((rect) => [rect.left - origin - 3, rect.right - origin + 3]);
        let width = Math.floor(room);
        while (width >= 200 && labels.some(([left, right]) => {
            const edge = startAt - pinnedBeside - width;
            return edge >= left && edge <= right;
        })) {
            width--;
        }
        if (width < 200) {
            return `The track columns leave the Filename column ${Math.floor(room)} px.`;
        }
        layout.setTemporaryColumnWidth("file.filename", `${width}px`);
        const [widened] = Object.keys(capped);
        layout.setTemporaryColumnWidth(widened, `${widths[widened] + Math.floor(room) - width}px`);
        layout.applyPinnedColumnOffsets();
        layout.redrawCanvasColumns();
        await new Promise((resolve) => requestAnimationFrame(resolve));
        const start = grid.columns.find((column) => column.key === first);
        const pinned = Math.max(0, ...grid.columns.filter((column) => column.stickyLeft !== null && column.stickyLeft !== undefined)
            .map((column) => column.stickyLeft + column.width));
        grid.shell.scrollLeft = start.x - pinned;
        grid.shell.dispatchEvent(new Event("scroll"));

        return null;
    }, {first: "audio.format", last: "text.language_normalized", capped: {"text.title": 110}});
    if (problem !== null) {
        throw new Error(problem);
    }
    await page.mouse.move(0, 0);
    await settle(page);
    const main = await page.locator("main").boundingBox();
    const viewport = page.viewportSize();
    if (main === null || viewport === null) {
        throw new Error("The Media Table is not on screen.");
    }

    return {clip: {x: 0, y: main.y, width: viewport.width, height: viewport.height - main.y}};
}

// The detail panel's Tracks tab.
shot("detail-tracks", {}, async (page) => {
    const panel = await openDetail(page);
    await panel.locator("#media-detail-tab-tracks").click();
    await settle(page);

    return panel;
});

// The Explore Library drawer on its Overview.
shot("stats-overview", {}, async (page) => openExplore(page));

// The Explore Library drawer on its History chart.
shot("stats-history", {}, async (page) => {
    const panel = await openExplore(page);
    await panel.getByText(/^History$/).first().click();
    await settle(page);

    return panel;
});

/** The tasks the showcase ran, which the picker lists as Recently Used, newest first. */
const RECENT_TASKS = ["c89a360c", "4c0462e8", "180674e4", "5cf91dee"];

// The Run Task picker on All, led by Recently Used. The browser keeps that list, so the shot
// writes the showcase's runs into it, and its Pinned count is the showcase's six pins.
shot("task-picker", {}, async (page) => {
    await openMediaTable(page);
    await page.evaluate((keys) => localStorage.setItem("media_ui_recent_tasks", JSON.stringify(keys)), RECENT_TASKS);
    await page.evaluate(() => window.mediaUi.openTaskPicker());
    await settle(page);

    return page.locator("#task-picker-modal .modal-content");
});

// The right-click menu of a file with Run Task open on the showcase's pinned tasks, cut to the
// menu and the rows around it.
shot("ctx-runtask", {}, async (page) => {
    await openMediaTable(page);
    await contextMenu(page, await fileRowId(page, isVideo), "run-task");
    await settle(page);
    const boxes = await page.locator(".ctx-menu:visible, .ctx-submenu:visible").evaluateAll((menus) =>
        menus.map((menu) => menu.getBoundingClientRect().toJSON()));
    const left = Math.min(...boxes.map((box) => box.left)) - 340;
    const top = Math.min(...boxes.map((box) => box.top)) - 40;
    const bottom = Math.max(...boxes.map((box) => box.bottom)) + 40;

    return {clip: {x: Math.max(0, left), y: Math.max(0, top), width: 1000, height: Math.max(540, bottom - Math.max(0, top))}};
});

// Staged Files with the outputs of the showcase's finished runs waiting on it, by five tasks: Convert to
// MKV, Remove Subtitles in Other Languages, Remove Audio in Other Languages, Convert ASS Subtitles to SRT Tracks,
// and Split Multi-Episode Files, whose run split four double episodes.
shot("staged", {viewport: {width: 1440, height: 760}}, async (page) => {
    await open(page, "/staged");

    return null;
});

/**
 * Opens the Media Table on the search `query` and selects the two video files whose names hold
 * `first` and `second`.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} query
 * @param {string} first
 * @param {string} second
 * @returns {Promise<number>} The first selected file's id.
 */
async function selectTwoVideos(page, query, first, second) {
    await openMediaTable(page, "q=" + encodeURIComponent(query));
    const firstId = await fileRowId(page, videoNamed(first));
    const secondId = await fileRowId(page, videoNamed(second));
    await clickRow(page, firstId);
    await settle(page);
    await clickRow(page, secondId, {modifiers: ["Control"]});
    await settle(page);

    return firstId;
}

// Edit Tracks for the first two episodes of Cowboy Bebop, which carry English and Japanese
// audio, so the dialog shows one change made across two files.
shot("edit-tracks", {viewport: {width: 1600, height: 1100}}, async (page) => {
    const file = await selectTwoVideos(page, "Cowboy Bebop (1998) - S01E0", "S01E01", "S01E02");
    await (await contextMenu(page, file, "edit-tracks")).click();
    // The tracks arrive by a fetch after the dialog opens, and the issue totals are announced
    // half a second after them, neither of which settle() sees.
    await dialog(page).locator("[data-track-id]").first().waitFor();
    await page.waitForFunction(() => document.querySelector("[data-issue-region-announcement]")?.textContent?.trim(), null, {polling: 100});
    // No focused field or hovered button shows in the shot.
    await page.evaluate(() => /** @type {HTMLElement | null} */ (document.activeElement)?.blur());
    await page.mouse.move(0, 0);
    await settle(page);

    return dialog(page);
});

// Edit Subtitles for the first two episodes of Batman: The Brave and the Bold, each with its
// embedded English, Spanish, and Portuguese subtitles and two external ones beside it, an English
// subtitle for the deaf and hard of hearing and a French one, which guest_files.sh in the private
// showcase folder writes beside each. It also makes a short video of the first episode's still, so
// the preview's player shows the video the subtitle belongs to.
shot("subtitles", {viewport: {width: 1600, height: 1000}}, async (page) => {
    const file = await selectTwoVideos(page, "Batman - The Brave and the Bold (2008) - S01E0", "S01E01", "S01E02");
    await (await contextMenu(page, file, "edit-subtitles")).click();
    await settle(page);
    const modal = dialog(page);
    await modal.locator(".sm-row-track").filter({hasText: ".fr.srt"}).last().waitFor();
    await page.mouse.move(0, 0);
    await settle(page);

    return modal;
});

/** The labels a New Subtitles row shows while Tabularr still reads it, which a shot waits out. */
const NEW_SUBTITLE_PENDING = ["Not read yet", "Timing check waiting", "Timing check running", "Checking against the audio"];

// New Subtitles with the nine English subtitles that guest_files.sh in the private showcase folder writes beside
// Arcane's first season, each found by a scan and checked against its video's speech, as Check New Subtitles
// Against the Audio does for every new subtitle on the showcase. Each video holds the speech of a real episode
// and each subtitle that episode's real timing, which the showcase README's "New Subtitles" says how to make. The
// checks raise Lines 2.4 s late on episode 2, Lines 1.6 s early on episode 4, Reads as French on episode 5, Ends
// 44 s late on episode 7, and Ads found and Text errors on episode 9, among the green checks of the rest. The
// shot waits until every row is read and checked, and refuses a row that still offers Check Against Audio.
shot("new-subtitles", {viewport: {width: 1280, height: 1000}}, async (page) => {
    await open(page, "/new-subtitles");
    const list = page.locator(".ns-list");
    if (await list.locator(".ns-row").filter({hasText: "S01E09"}).count() === 0) {
        throw new Error("New Subtitles lists no subtitle of Arcane. Run guest_files.sh on the guest.");
    }
    await until(page, (pending) => ![...document.querySelectorAll(".ns-row")].some((row) => pending.some((label) => row.textContent.includes(label))),
        NEW_SUBTITLE_PENDING, "every subtitle to be read and compared", 50_000);
    if (await list.locator(".ns-row").filter({hasText: "Check Against Audio"}).count() > 0) {
        throw new Error("A subtitle of Arcane was not checked against its audio. Give each video its speech, as the showcase README's New Subtitles steps say.");
    }
    await page.mouse.move(0, 0);
    await settle(page);

    return list;
});

// Fix in Edit Subtitles on Arcane's episode 9, opened by its Text errors alert on New Subtitles, with the video
// hidden: the six music notes that a wrong encoding broke are repaired, each cue beside its fixed text. The
// alert opens Fix on the text errors alone, so the advertisements stay for their own alert. The subtitle is
// never written.
shot("subtitle-fix", {viewport: {width: 1600, height: 1000}}, async (page) => {
    await open(page, "/new-subtitles");
    const row = page.locator(".ns-row").filter({hasText: "S01E09"}).first();
    if (await row.count() === 0) {
        throw new Error("New Subtitles lists no subtitle of Arcane's episode 9. Run guest_files.sh on the guest.");
    }
    await row.locator(".alert-chip-action", {hasText: "Text errors"}).click();
    const modal = dialog(page);
    await modal.locator('[data-action="subtitles.video-size"][data-size="hidden"]').click();
    await modal.getByText("Rewritten").first().waitFor();
    await page.mouse.move(0, 0);
    await settle(page);

    return modal;
});

// Sync to Audio in Edit Subtitles on the pilot of The Office, opened by its Lines late alert on New Subtitles,
// with the video hidden. The video holds the episode's real English audio and the subtitle the times of a real
// download that runs 22.2 seconds late, under text the showcase writes, so the check is a real one and its
// Before the Sync and After the Sync rows show every line moved earlier to where the Speech row has speech.
// Only the lab guest has that video, which the showcase README's "Sync to Audio" says how to make.
shot("sync-to-audio", {viewport: {width: 1600, height: 1000}}, async (page) => {
    await open(page, "/new-subtitles");
    const row = page.locator(".ns-row").filter({hasText: "Pilot"}).first();
    if (await row.count() === 0) {
        throw new Error("New Subtitles lists no subtitle of The Office's pilot. Make its video on the guest first.");
    }
    await row.locator(".alert-chip-action", {hasText: "late"}).click();
    const modal = dialog(page);
    await modal.getByText("Moves every line").first().waitFor({timeout: 60_000});
    await page.mouse.move(0, 0);
    await settle(page);

    return modal;
});

// Settings, Task Presets, from the first presets down to Edit Tracks' last one.
shot("task-presets", {viewport: {width: 1220, height: 1600}}, async (page) => {
    await open(page, "/settings/task-presets");

    return pageDownTo(page, page.locator("tr").filter({hasText: "Original Language First"}).first());
});

// File History of the first episode of Rick and Morty that the showcase's Shorten Long Paths for Windows
// run renamed, so the task stands between the file's old name and its new one, both as version 1. The build picks the length that
// shortens about half of the names it can, so which episodes it renames can change from one
// build to the next, and the shot finds one by the "..." a shortened name ends its title with.
shot("file-history", {}, async (page) => {
    await openMediaTable(page, "q=" + encodeURIComponent("Rick and Morty (2013) - S0"));
    const shortened = await fileRowId(page, (row) => isVideo(row) && String(row.attrs.filename).includes("... ["));
    await (await contextMenu(page, shortened, "history")).click();
    await settle(page);

    return page.locator("#history-modal .modal-content");
});

/**
 * Saves Library Access on Settings, General as `label` and reopens the page.
 *
 * The showcase is built with Read and Write. A run works on its own scratch copy of it, so
 * a value saved here never reaches the stable copy.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} label The option's label, "Read Only" or "Read and Write".
 */
async function saveLibraryAccess(page, label) {
    await open(page, "/settings/general");
    const row = page.locator('[data-setting-key="library_read_only"]');
    await row.locator(".segmented-control__item", {hasText: new RegExp("^\\s*" + label + "\\s*$")}).click();
    const save = page.locator("#settings-save-btn");
    if (await save.isEnabled()) {
        await save.click();
        await settle(page);
    }
    await open(page, "/settings/general");
}

// The File Use Checks section of Settings, Tasks, with a switch for each check of Skip Files in Use.
shot("file-use-checks", {}, async (page) => {
    await open(page, "/settings/tasks");

    return page.locator("#file-use-checks");
});

// The Safety section of Settings, General, with Library Access set to Read Only.
shot("library-access", {after: (page) => saveLibraryAccess(page, "Read and Write")}, async (page) => {
    await saveLibraryAccess(page, "Read Only");

    return page.locator("#safety");
});

/**
 * Posts a form to the app with the page's sign-in, and answers its JSON.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} url
 * @param {Record<string, string>} fields
 * @returns {Promise<any>}
 */
async function postForm(page, url, fields) {
    return page.evaluate(async ([address, values]) => {
        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
        const response = await fetch(address, {
            method: "POST",
            body: new URLSearchParams({_csrf: token, ...values}),
            headers: {Accept: "application/json"},
        });

        return response.headers.get("Content-Type")?.includes("json") ? response.json() : null;
    }, [url, fields]);
}

/** The tag the Auto Tagging shot makes, which its `after` deletes again. */
let autoTaggingTagId = 0;

// Settings, Title Tags, Auto Tagging: a new rule that tags 4K titles by their file name, sending
// the tag to Sonarr, Radarr, and Plex, with the preview of the titles it would tag. Four of the showcase's
// titles have 2160p in a file name. The rule is never saved.
shot("auto-tagging", {
    viewport: {width: 1600, height: 1180},
    after: async (page) => {
        if (autoTaggingTagId > 0) {
            await postForm(page, "/ui/tags/delete", {id: String(autoTaggingTagId)});
        }
    },
}, async (page) => {
    await open(page, "/settings/tags?view=rules");
    const saved = await postForm(page, "/ui/tags/save", {label: "4K", color: "style-amber", icon: "fa-tv"});
    autoTaggingTagId = Number(saved?.data?.tag?.id || 0);
    await page.locator("[data-ttag-new-rule]").first().click();
    await settle(page);
    await page.fill("#ttag-rule-name", "4K by File Name");
    await page.click("#ttag-rule-json-toggle");
    await page.fill("#ttag-rule-conditions", JSON.stringify([{
        id: "rule_1", source: "file", field: "filename", operator: "contains", values: ["2160p"], connector: "and", enabled: true,
    }], null, 4));
    await page.click("#ttag-rule-json-toggle");
    const tags = page.locator("#ttag-rule-tags input.token-field-text");
    await tags.fill("4K");
    await tags.press("Enter");
    await page.locator("#ttag-rule-name").click();
    await until(page, () => document.querySelectorAll("#ttag-rule-sends input[name='sends[]']").length > 0, null, "the Send to Apps list");
    for (const box of await page.locator("#ttag-rule-sends input[name='sends[]']:not(:disabled)").all()) {
        await box.check();
    }
    await page.click("#ttag-rule-preview-matches");
    await until(page, () => document.querySelector("#ttag-rule-preview .ttag-preview") !== null, null, "the rule's preview");
    await page.locator("#ttag-rule-preview .ttag-preview-sample summary").click();
    await settle(page);

    return page.locator("#ttag-rule-modal .modal-content");
});

// Settings, Metadata, Add to Plex: the Plex libraries of series, the first one checked, ready to
// get the agent with Plex Series first and Tabularr behind it. The home page and the Plex
// metadata provider guide show it. It needs the Tabularr Metadata Provider on and the Plex connection's permission
// Allow Changing Library Agents saved, which its `after` step turns off again, and the
// showcase's Plex has to answer, because the dialog reads its libraries. Nothing is added.
shot("plex-provider-add", {
    // The dialog lies over the Custom Metadata Provider for Plex section, whose addresses the privacy
    // gate reads under it, so they are redacted as the plex-provider-host shot redacts them.
    redact: {
        "#plex-provider-base": "http://tabularr.example:7676",
        "#plex-provider-rows code:text-is('http://192.168.1.10:7676')": "http://tabularr.example:7676",
        "#plex-provider-address": "http://tabularr.example:7676/plex-provider/••••••••",
    },
    after: async (page) => {
        await plexProviderOff(page);
        await allowLibraryAgents(page, false);
    },
}, async (page) => {
    await allowLibraryAgents(page, true);
    await showAdvancedSettings(page, true);
    await providerSwitch(page, true);
    await page.locator('[data-action="plex-provider.open"]').click();
    const modal = dialog(page);
    await modal.locator("#plex-provider-libraries table").waitFor({timeout: 30_000});
    await modal.locator("input[data-plex-provider-library]:not(:disabled)").first().check();
    await page.mouse.move(0, 0);
    await settle(page);

    return modal;
});

/**
 * The smallest box that holds every one of `boxes`, for a shot of a dialog and the menu it opened.
 *
 * @param {{x: number, y: number, width: number, height: number}[]} boxes
 */
function around(boxes) {
    const left = Math.min(...boxes.map((box) => box.x));
    const top = Math.min(...boxes.map((box) => box.y));
    const right = Math.max(...boxes.map((box) => box.x + box.width));
    const bottom = Math.max(...boxes.map((box) => box.y + box.height));

    return {x: left, y: top, width: right - left, height: bottom - top};
}

// The Filter Preset Builder on Japanese + English, the showcase's filter preset of three conditions, with its preset
// menu open on Export, Import, and Share, and the pointer on Share, which shows it hovered as a person pointing at
// it sees it. The menu opens above the dialog, so the shot holds both, and the three condition rows make the dialog
// reach below the menu, so the dialog covers the page behind it and its shadow stays out of the picture.
shot("share-preset-menu", {}, async (page) => {
    await openMediaTable(page);
    const preset = await presetNamed(page, "filter", "Japanese + English");
    await page.evaluate((id) => window.mediaUi.openFilterBuilder(String(id)), preset);
    await settle(page);
    const modal = page.locator("#filter-builder-modal .modal-content");
    await modal.locator('[data-action="builder.toggle-hamburger"]').click();
    const menu = page.locator("#filter-builder-hamburger-menu");
    await menu.waitFor();
    await menu.locator('[data-action="builder.share-preset"]').hover();
    await settle(page);

    return {clip: around([await modal.boundingBox(), await menu.boundingBox()])};
});

// The preset browser of the Style Preset Builder on its Included tab, which the builder's Templates
// button opens, on the Packs category, whose templates each style several kinds of column and
// show the most colors as cards.
shot("template-browser", {viewport: {width: 1600, height: 1000}}, async (page) => {
    await openMediaTable(page);
    const preset = await presetNamed(page, "style", "Tabularr Default");
    await page.evaluate((id) => window.mediaUi.openStyleBuilder(String(id)), preset);
    await settle(page);
    const modal = page.locator("#style-builder-modal .modal-content");
    await modal.locator('[data-action="builder.toggle-hamburger"]').click();
    await page.locator('[data-action="builder.enter-templates"]:visible').first().click();
    await modal.locator(".preset-browser [data-preset-id], .preset-browser article").first().waitFor();
    await modal.locator('[data-action="builder.template-category"][data-category="Packs"]').click();
    await settle(page);
    await page.mouse.move(0, 0);
    await settle(page);

    return modal;
});
