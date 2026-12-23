/**
 * The shots of the "Media Table" manual, in site/content/manual/media-table/.
 *
 * The pages also show column-builder, detail-tracks and stats-overview, which home.spec.mjs
 * takes, and filter-builder and detail-sources, which first-hour.spec.mjs takes. The home page
 * shows table-flat, table-folder, table-tree and table-posters as its row of views. None of the shots here
 * shows an address, so none redacts anything.
 */

import {
    clickRow,
    dialog,
    fileRowId,
    gridRows,
    libraryId,
    open,
    openMediaTable,
    pageDownTo,
    placeRow,
    presetNamed,
    settle,
    shot,
    until,
    waitForGrid,
} from "./shot.mjs";

/** The Media Table's frame: the path bar, the table and its footer. */
const TABLE_FRAME = ".media-table-frame";

// The four views of the Anime library, one shot each, framed alike for a row of four. The
// view and the sort come from the address, which the table does not remember, so the other
// shots still open on the flat list sorted by file name.

/** Pet Shop of Horrors, whose one season of four files is the library's shortest. */
const SHORT_TITLE = "/media/Anime/Pet Shop of Horrors (1999)";

// Flat view, newest file first. Each title's last episode holds its newest date, so neighboring
// rows come from different titles, which no folder view shows.
shot("table-flat", {viewport: {width: 1440, height: 760}}, async (page) => {
    await openAnime(page, "flat", "file.file_mtime", "desc");
    await settle(page);

    return page.locator(TABLE_FRAME);
});

// Folder view where three folders meet: the last files of Dragon Quest, the whole short season
// of Pet Shop of Horrors under its folder row, and the folder row of Smile Precure! over its
// first files.
shot("table-folder", {viewport: {width: 1440, height: 760}}, async (page) => {
    await openAnime(page, "folder");
    await placeRow(page, `${SHORT_TITLE}/Season 01`, 2);
    await settle(page);

    return page.locator(TABLE_FRAME);
});

// Tree view, with the library open on its title folders and Pet Shop of Horrors open on its short
// season, so closed title folders show above and below its files. The table fits its columns
// as it opens, when the tree shows folders alone, so Fit All Columns to Content in the table's
// options menu fits them to the season's files.
shot("table-tree", {viewport: {width: 1440, height: 760}}, async (page) => {
    await openAnime(page, "tree");
    const root = (await gridRows(page)).find((row) => row.kind === "folder" && row.attrs.library_root);
    if (root === undefined) {
        throw new Error("The Anime library's tree shows no library root.");
    }
    await expandFolder(page, String(root.id));
    await expandFolder(page, SHORT_TITLE);
    await expandFolder(page, `${SHORT_TITLE}/Season 01`);
    await placeRow(page, SHORT_TITLE, 3);
    await page.locator("#table-options-btn").click();
    await page.locator("#table-options-fit-all").click();
    // The last expand click leaves the pointer over a row, which would show it hovered.
    await page.mouse.move(0, 0);
    await settle(page);

    return page.locator(TABLE_FRAME);
});

// Posters view, a card for each title of the library with its poster, sorted by title.
shot("table-posters", {viewport: {width: 1440, height: 760}}, async (page) => {
    await openAnime(page, "posters", "title", "asc");
    await page.locator(".title-tile").first().waitFor();
    await settle(page);

    return page.locator(TABLE_FRAME);
});

/**
 * Opens the Media Table on the showcase's Anime library in `view`, sorted by `sort`.
 *
 * @param {import("@playwright/test").Page} page
 * @param {"flat" | "folder" | "tree" | "posters"} view
 * @param {string} [sort]
 * @param {"asc" | "desc"} [dir]
 */
async function openAnime(page, view, sort = "filename", dir = "asc") {
    const anime = await libraryId(page, "Anime");
    await open(page, `/media?view=${view}&sort=${sort}&dir=${dir}&library_ids=${anime}`);
    await waitForGrid(page);
}

/**
 * Opens a Tree view folder, as its chevron does, unless the title folder auto-expand depth
 * already opened it, and waits until its rows show.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} path The folder's path, which is its row's id.
 */
async function expandFolder(page, path) {
    await until(page, async (key) => {
        const {getMediaGrid} = await import("app/media-grid");
        const {treeFor} = await import("app/grid-tree");
        const tree = treeFor(getMediaGrid());
        if (tree === null || !tree.model.folders.has(key)) {
            return false;
        }
        if (!tree.model.isOpen(key) && !tree.fetching.has(key)) {
            tree.toggle(key);
        }

        return tree.model.isOpen(key) && tree.model.loaded(key);
    }, path, `the folder ${path} to open`);
}

// The table under the showcase's Letterboxed filter preset, with Also Show set to Files in the
// Same Folder. Two of 1883's first ten episodes are full frame, so they show dimmed beside the
// eight it matches. The preset comes from the address, so the table keeps none.
shot("also-show", {viewport: {width: 1440, height: 760}}, async (page) => {
    await openMediaTable(page);
    const preset = await presetNamed(page, "filter", "Letterboxed");
    await openMediaTable(page, `filter_preset_id=${preset}&additional_files=folder`);
    // The files a filter leaves out arrive after the ones it matches, so the check waits for them.
    const deadline = Date.now() + 10_000;
    while (!(await gridRows(page)).some((row) => row.attrs.filter_match === false)) {
        if (Date.now() > deadline) {
            throw new Error("The Letterboxed preset's first rows hold no file it leaves out.");
        }
        await page.waitForTimeout(250);
    }
    await settle(page);

    return page.locator(TABLE_FRAME);
});

// The first rows of the Anime library with the showcase's style presets on, cut to the table's
// frame, so the styled values read at their own size. Its files carry English and Japanese
// audio and subtitles, so the language styles mark two flags in a cell.
shot("styled-cells", {viewport: {width: 1600, height: 560}}, async (page) => {
    const anime = await libraryId(page, "Anime");
    await openMediaTable(page, `library_ids=${anime}`);
    if (["", "__none__"].includes(await page.locator("#media-filters #style-preset-ids").inputValue())) {
        throw new Error("The showcase's Media Table has no style preset on.");
    }
    if (!(await gridRows(page)).some((row) => row.cells.some((cell) => cell.includes("style-deco")))) {
        throw new Error("The Anime library's first rows hold no styled value.");
    }
    await settle(page);

    return page.locator(TABLE_FRAME);
});

// The selection band for the table's first two files, open on its Files pane.
shot("selection-band", {}, async (page) => {
    await openMediaTable(page);
    const first = await fileRowId(page);
    const second = await fileRowId(page, (row) => Number(row.id) !== first);
    await clickRow(page, first);
    await settle(page);
    await clickRow(page, second, {modifiers: ["Control"]});
    const band = page.locator("#media-actions-panel");
    await band.waitFor();
    await band.locator("#media-selection-tab-files").click();
    await settle(page);

    return page.locator("#media-panel-shell");
});

// The Movies library with the Release column preset: the quality, source, resolution, and edition
// of each file, and its Proper and Repack marks, styled by two of the app's own style templates. A
// few of the details are invented in the showcase.
shot("release-columns", {viewport: {width: 1800, height: 800}}, async (page) => {
    await openMediaTable(page);
    const column = await presetNamed(page, "column", "Release");
    const styles = [await presetNamed(page, "style", "Release Source Colors"), await presetNamed(page, "style", "Release Flag Marks")];
    const movies = await libraryId(page, "Movies");
    await openMediaTable(page, `library_ids=${movies}&column_preset_id=${column}&style_preset_ids=${styles.join(",")}`);
    await settle(page);

    return page.locator(TABLE_FRAME);
});

/** The showcase's style preset of bars behind the sizes and meters for the ratings. */
const BARS = "Size Bars and Rating Meters";

// The Style Preset Builder on that preset.
shot("style-bars", {}, async (page) => {
    await openMediaTable(page);
    const preset = await presetNamed(page, "style", BARS);
    await page.evaluate((id) => window.mediaUi.openStyleBuilder(id), preset);
    const builder = page.locator("#style-builder-modal .modal-content");
    await builder.locator(`input[value="${BARS}"]`).first().waitFor({state: "attached"});
    await settle(page);

    return builder;
});

// The Movies library with the bars and the meters on My Preset's sizes and ratings.
shot("styled-bars", {viewport: {width: 1920, height: 800}}, async (page) => {
    await openMediaTable(page);
    const column = await presetNamed(page, "column", "My Preset");
    const style = await presetNamed(page, "style", BARS);
    const movies = await libraryId(page, "Movies");
    await openMediaTable(page, `library_ids=${movies}&column_preset_id=${column}&style_preset_ids=${style}`);
    await settle(page);

    return page.locator(TABLE_FRAME);
});

// Metadata Choices for the table's first title with Plex chosen as its first source, so What
// Changes lists the values that would differ. Nothing is saved.
shot("metadata-choices", {viewport: {width: 1440, height: 1100}}, async (page) => {
    await openMediaTable(page);
    const title = (await gridRows(page))[0].attrs.title_id;
    await page.evaluate(async (id) => (await import("app/metadata-choices")).openMetadataChoices([Number(id)]), title);
    const modal = dialog(page);
    await modal.locator("#metadata-choice-first_source .combobox-toggle").click();
    await page.locator("[role=option]:visible").filter({hasText: /^\s*Plex/}).first().click();
    await settle(page);
    await modal.getByText("Nothing yet.").waitFor({state: "hidden"});
    await page.evaluate(() => /** @type {HTMLElement | null} */ (document.activeElement)?.blur());

    return modal;
});

// The four shots below need TMDB's rows in the showcase, which a build takes from a live copy
// that holds them. A showcase without them has no TMDB connection, and each shot says so.

/**
 * Opens Metadata Matches on one group of Episode Matching, such as `needs` for Episode: No Match,
 * and returns its series.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} group
 */
async function openOrders(page, group) {
    await open(page, `/metadata-matches/episodes?view=orders&group=${group}`);
    const rows = page.locator("[data-match-target]");
    if (await rows.count() === 0) {
        throw new Error("The showcase holds no series for Episode Orders. Build it from a live copy with TMDB's rows.");
    }

    return rows;
}

/**
 * Opens the Episode Matching card of Batman: The Brave and the Bold, which waits under either half of Episode: No
 * Match, Wrong Order or No Perfect Match, whichever its other TMDB orders put it in, and returns it. Either half may
 * hold no series.
 *
 * @param {import("@playwright/test").Page} page
 */
async function batmanCard(page) {
    for (const group of ["switch", "needs"]) {
        await open(page, `/metadata-matches/episodes?view=orders&group=${group}`);
        const card = page.locator("[data-match-target]").filter({hasText: "Batman: The Brave and the Bold"}).first();
        if (await card.count() > 0) {
            return card;
        }
    }
    throw new Error("The showcase holds no Episode Orders card for Batman: The Brave and the Bold.");
}

// Episode Matching: Slam Dunk under Episode: No Match (Wrong Order), an anime whose files carry TheTVDB's four
// seasons and the titles TMDB gives their episodes, which TMDB's Saga Española order has at the same episode
// numbers while TMDB Aired, the order Tabularr numbers it by, holds all 101 episodes in one season, with each
// order's seasons side by side. The card is open on
// Saga Española, whose name was clicked, so its row has the highlight and the panels under the table say
// what that order would do in Tabularr, on each media server, in the files, and on TMDB. Anime is where
// the sources number episodes most differently. The shot holds that one card, because a picture of
// several cards is too tall for a person to zoom in on.
shot("episode-orders", {viewport: {width: 1440, height: 1100}}, async (page) => {
    const rows = await openOrders(page, "switch");
    if (await rows.filter({hasText: "Slam Dunk"}).count() === 0) {
        throw new Error("The showcase holds no Episode Orders card for Slam Dunk.");
    }
    await rows.filter({hasText: "Slam Dunk"}).first().locator(".pm-seasons__pick").filter({hasText: "Saga Española"}).first().click();
    const card = page.locator("[data-match-target]").filter({hasText: "Slam Dunk"}).filter({has: page.locator("[data-card-panels]")}).first();
    await card.waitFor();
    await page.mouse.move(0, 0);
    await settle(page);

    return card;
});

// The side by side list of Batman: The Brave and the Bold, whose files TMDB Aired holds at the same episode
// numbers but for three, which the State column marks, so the picture shows at a glance what Compare Episodes
// finds. The series waits under either half of Episode: No Match, whichever its other TMDB orders put it in.
// The dialog opens on no order, so the shot chooses TMDB Aired in its order box.
shot("compare-episodes", {viewport: {width: 1600, height: 1400}}, async (page) => {
    const series = await batmanCard(page);
    await series.getByRole("button", {name: "Compare Episodes"}).click();
    const modal = dialog(page);
    await modal.locator("#eo-order-pick .combobox-toggle").click();
    await modal.locator("#eo-order-pick .combobox-option").filter({hasText: /^TMDB Aired$/}).click();
    await modal.locator("tbody tr").first().waitFor();
    // The list scrolls to the first file at another number, so the three sit among the files around them.
    const other = modal.locator('tbody tr[data-fit]:not([data-fit="same"])').first();
    if (await other.count() === 0) {
        throw new Error("Compare Episodes holds no file of Batman: The Brave and the Bold at another number.");
    }
    await other.evaluate((row) => row.scrollIntoView({block: "center"}));
    await settle(page);

    return modal;
});

// Set Episode Order in Plex on Slam Dunk, opened from Saga Española on its Episode Matching card under Episode: No
// Match (Wrong Order). Plex shows the series in TMDB Aired, its library's order, which has most of its files at
// another episode, and Saga Española has every file at its number, so most files become right and none becomes
// wrong. The dialog opens on the read the build keeps, and its check of that read asks a Plex the showcase does not
// reach, so the line that says the check failed is taken out of the picture, as a Plex that answers never writes it.
// The showcase's Plex connection allows setting episode orders, so Set Order is offered.
shot("set-episode-order", {viewport: {width: 1440, height: 1100}}, async (page) => {
    const rows = await openOrders(page, "switch");
    const card = rows.filter({hasText: "Slam Dunk"}).first();
    if (await card.count() === 0) {
        throw new Error("The showcase holds no Episode Orders card for Slam Dunk under Wrong Order.");
    }
    const pick = card.locator(".pm-seasons__pick--card").filter({hasText: "Saga Española"}).first();
    if (await pick.getAttribute("aria-pressed") !== "true") {
        await pick.click();
        await page.waitForFunction(() => [...document.querySelectorAll('.pm-seasons__pick--card[aria-pressed="true"]')]
            .some((button) => button.textContent.includes("Saga Española")));
    }
    const offer = page.locator("[data-match-target]").filter({hasText: "Slam Dunk"})
        .locator('[data-reach="server"] [data-action="set-episode-order.open-dialog"]:visible').first();
    // A click on an order clears the panels until the card is drawn again, so the button arrives after the highlight.
    await offer.waitFor().catch(() => {
        throw new Error("Saga Española on Slam Dunk's card offers no Set in Plex….");
    });
    await offer.click();
    const modal = dialog(page);
    await modal.locator("tbody tr").first().waitFor({timeout: 30_000});
    const status = modal.locator("[data-set-order-status]");
    await until(page, () => (document.querySelector("[data-set-order-status] .inline-status__text")?.textContent ?? "") !== "", null, "the check of the kept read", 30_000);
    await status.evaluate((line) => {
        line.hidden = true;
    });
    await page.mouse.move(0, 0);
    await settle(page);

    return modal;
});

/**
 * Chooses TMDB, TVDB, or Both for Series Matching on Settings, Metadata, and saves the page.
 *
 * @param {import("@playwright/test").Page} page
 * @param {"TMDB" | "TVDB" | "Both"} choice
 */
async function seriesMatching(page, choice) {
    await open(page, "/settings/metadata");
    const group = page.getByRole("radiogroup", {name: "Series Matching"});
    if (await group.getByRole("radio", {name: choice, exact: true}).isChecked()) {
        return;
    }
    await group.locator("label").filter({hasText: new RegExp(`^${choice}$`)}).click();
    const saved = page.waitForResponse((response) => new URL(response.url()).pathname === "/settings/metadata/save");
    await page.locator('button[type="submit"][form="settings-metadata-form"], #settings-metadata-form button[type="submit"]').first().click();
    await saved;
    await settle(page);
}

// Metadata Matches on Title: No Match, on With Candidates and its Series tab with a folder named only The Office, whose three
// candidates, The Office (2024), The Office (2005), and The Office (2001), share its name, so with no year to tell
// them apart none leads by enough for Tabularr to choose and a person decides. The first candidate's details are
// open, so the shot shows what its score is made of. The showcase build scores the candidates with the app's own
// matcher, as a scan scores them, and the shot finds the title by its own heading, so a later run shows it too.
// The showcase has a TMDB connection and no TVDB one, and Series Matching starts on TVDB, so Title: No Match asks
// about no series on TMDB until the shot sets Series Matching to TMDB, and its after step sets it back.
shot("review-matches", {viewport: {width: 1440, height: 1200}, after: (page) => seriesMatching(page, "TVDB")}, async (page) => {
    await seriesMatching(page, "TMDB");
    await open(page, "/metadata-matches/titles?view=notfound&group=candidates&type=series");
    const row = page.locator("[data-match-target]").filter({has: page.locator(".pm-row-title", {hasText: /^The Office$/})}).first();
    if (await row.count() === 0) {
        throw new Error("The showcase holds no title with candidates under Title: No Match. Build it with The Office waiting there.");
    }
    await row.locator(".pm-candidate").first().locator("[data-action='review-matches.candidate-details']").click();
    await row.locator(".pm-candidate.is-details").first().waitFor();
    await settle(page);

    return pageDownTo(page, row);
});
