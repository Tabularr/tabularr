import {expect, test} from "./fixtures.js";
import {
    SETTINGS_PAGE_OPTIONS,
    settingsPageCoverage,
    settingsPagesFromSidebar,
} from "./settings-pages.js";
import {
    applyStableStyle,
    expectNoPageOverflow,
    expectStickyActionBar,
    expectStickyTopbar,
    imagesLoaded,
    preparePage,
    themeOf,
    waitForHtmxQuiet,
} from "./visual-helpers.js";

/**
 * One snapshot per settings page, over the list the app itself declares.
 *
 * The settings section is where this repo's layout regressions land. Five separate
 * "repair the settings layouts" passes and counting, and the pages that broke were the ones
 * no test had ever looked at. So the list is not written here: settings-pages.js reads the
 * sidebar out of layout.php, the same way RouteAuthCoverageTest reads the routing table out of
 * WebKernel. Add a settings page and it gets a test on the next run; that test has no baseline
 * yet, so the suite goes red until someone photographs it deliberately.
 */

const pages = settingsPagesFromSidebar();

test.beforeEach(async ({page}, testInfo) => {
    await applyStableStyle(page, testInfo);
});

/**
 * Let the page finish arriving: HTMX swaps triggered by `load`, then a paint.
 *
 * `networkidle` is not usable here. Layout.php opens a Mercure EventSource on every page, and
 * a stream that never closes is a network that is never idle. {@see waitForHtmxQuiet} is the
 * substitute, and it is what covers the pages with no entry in SETTINGS_PAGE_OPTIONS: six
 * settings pages fetch their contents on `hx-trigger="load"`, and only two of them are named
 * below. The named ones are named because a positive assertion about their CONTENT is worth
 * having; the rest are covered generically, which is the half that keeps working when a
 * placeholder's wording changes.
 */
async function waitForPageToSettle(page, options) {
    for (const swap of options.swapped ?? []) {
        await expect(page.locator(swap.selector)).not.toContainText(swap.notText, {timeout: 15_000});
    }
    await waitForHtmxQuiet(page);
    await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
}

for (const {slug, route, label} of pages) {
    test(`settings page: ${slug}`, async ({page}, testInfo) => {
        const theme = themeOf(testInfo);
        const options = SETTINGS_PAGE_OPTIONS[slug] ?? {};

        await preparePage(page, route + (options.query ?? ""), theme);

        // The page answered, rather than redirecting to /settings/general or 404ing the way
        // /settings/developer does when development_mode is off. Asked of the sidebar's own
        // active link so it holds for every page without a per-page expected heading.
        await expect(page.locator(`.settings-nav a[href="${route}"]`)).toHaveClass(/\bactive\b/);
        await expect(page.locator(".settings-action-bar-title, .settings-page h1").first()).toBeVisible();

        await waitForPageToSettle(page, options);
        for (const selector of options.removed ?? []) {
            await page.locator(selector).evaluateAll((elements) => elements.forEach((element) => element.remove()));
        }
        // The Status page's health items name each missing tool by its path, which lies under the
        // worker slot's own data root, so the sentence read slot-9 on one run and slot-11 on the
        // next. Each such path is pinned to one clipped box, as every other path in the suite is.
        await page.evaluate((missingTools) => {
            const pattern = new RegExp(`[^\\s()]*/${missingTools}/[^\\s()]*`, "g");
            const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
            const nodes = [];
            for (let node = walker.nextNode(); node !== null; node = walker.nextNode()) {
                if (node.nodeValue.includes(`/${missingTools}/`)) {
                    nodes.push(node);
                }
            }
            for (const node of nodes) {
                const parts = node.nodeValue.split(pattern);
                const paths = node.nodeValue.match(pattern) ?? [];
                const fragment = document.createDocumentFragment();
                parts.forEach((part, index) => {
                    fragment.append(part);
                    if (index < paths.length) {
                        const span = document.createElement("span");
                        span.setAttribute("data-visual-nondeterministic", "text");
                        span.textContent = paths[index];
                        fragment.append(span);
                    }
                });
                node.replaceWith(fragment);
            }
        }, "no-tools");

        if (slug === "trash") {
            const button = page.locator("#trash-empty");
            const search = page.locator("#trash-filter-q");
            await expect(button).toBeDisabled();
            const buttonBox = await button.boundingBox();
            const searchBox = await search.boundingBox();
            if (buttonBox && searchBox && Math.abs(buttonBox.y - searchBox.y) < 5) {
                expect(buttonBox.x - (searchBox.x + searchBox.width)).toBeGreaterThanOrEqual(16);
            }
        }

        // Both of these are the actual regressions the repair passes kept fixing: a control
        // pushed past the right edge, and a topbar that scrolled away with the content. They
        // run at 720px too, where a settings grid is most likely to break out of its column.
        await expectNoPageOverflow(page);
        await expectStickyTopbar(page);
        // …and the page's own header, which is a separate mechanism: sticky inside
        // `.app-layout` rather than fixed over the window, so a page can keep the topbar and
        // still scroll Save off the screen.
        await expectStickyActionBar(page);

        // A page such as Connections draws each service's logo, which must have loaded.
        await imagesLoaded(page.locator("body"));
        await expect(page, `settings page "${label}" (${route})`)
            .toHaveScreenshot(`settings-page-${slug}.png`, {fullPage: false});
    });

    test(`save feedback keeps controls in place: ${slug}`, async ({page}, testInfo) => {
        await preparePage(page, route, themeOf(testInfo));
        const status = page.locator('.settings-action-bar-actions > .settings-save-status');
        test.skip(await status.count() === 0, 'This page has no save feedback.');

        // The status has a line of its own in the header, under the buttons, so it covers neither
        // the page's description nor the first section below the header. The buttons and the
        // title stay where they are, and the header grows only for a message too long for one line.
        const save = page.locator('#settings-save-btn, #desktop-settings-save');
        test.skip(!(await save.isVisible()), 'This page has no Save button.');
        const button = await save.boundingBox();
        // A page whose Show Advanced, Reset Defaults, and Save take two lines beside its title, as
        // several do at 960 pixels, has no room for a third line under them, so the status stands on
        // Save's line, before Save, cut with an ellipsis where it is longer than the room, and the
        // header neither grows nor moves the title for any message.
        const firstAction = await page.locator('.settings-action-bar-actions > :not(.settings-save-status)').first().boundingBox();
        const besideSave = firstAction !== null && button !== null && button.y > firstAction.y + firstAction.height;
        const text = page.locator('.settings-action-bar .settings-header-text');
        const title = await text.boundingBox();
        const header = page.locator('.settings-action-bar');
        const resting = await header.boundingBox();
        expect(await status.isVisible()).toBe(false);

        for (const message of ['Settings saved.', 'The settings could not be saved. Check the value and try again.']) {
            await status.evaluate((host, line) => {
                host.innerHTML = '<div class="inline-status"><span class="inline-status__text"></span></div>';
                host.querySelector('.inline-status__text').textContent = line;
            }, message);
            expect(await save.boundingBox()).toEqual(button);
            expect(await text.boundingBox()).toEqual(title);
            const feedback = await status.boundingBox();
            const bar = await header.boundingBox();
            if (besideSave) {
                expect(feedback.x + feedback.width, message).toBeLessThanOrEqual(button.x);
                expect(feedback.y + feedback.height / 2, message).toBeCloseTo(button.y + button.height / 2, 0);
                expect(bar, message).toEqual(resting);
            } else {
                expect(feedback.y - (button.y + button.height)).toBeCloseTo(4, 1);
                expect(feedback.x + feedback.width).toBeCloseTo(button.x + button.width, 1);
                if (message === 'Settings saved.') {
                    expect(bar).toEqual(resting);
                }
            }
            expect(feedback.y + feedback.height, message).toBeLessThanOrEqual(bar.y + bar.height);
            expect(feedback.x >= title.x + title.width || feedback.y >= title.y + title.height, message).toBe(true);
            await expectNoPageOverflow(page);
        }
        await status.evaluate((host) => { host.innerHTML = ''; });
        expect(await save.boundingBox()).toEqual(button);
        expect(await header.boundingBox()).toEqual(resting);
        expect(await status.isVisible()).toBe(false);
    });
}

/**
 * The rail's tail space lets the last section scroll up to the header, 24px under it at most,
 * where any other section lands at its scroll margin. So the test follows the last section the
 * rail lists, which a new section below it would otherwise silently swap out.
 */
test("desktop section links reach the sticky header on a short page", async ({page}, testInfo) => {
    await page.addInitScript(() => {
        window.__TAURI__ = {
            core: {invoke: async () => ({
                keep_in_tray: true,
                still_running_notice: true,
                start_at_logon: true,
                manages_this_machine: true,
                shape: 'desktop',
            })},
            event: {listen: async () => () => {}},
        };
    });
    await preparePage(page, '/settings/desktop', themeOf(testInfo));
    const lastLink = page.locator('.settings-rail a[href^="#"]:visible').last();
    const id = (await lastLink.getAttribute('href')).slice(1);
    const name = (await lastLink.innerText()).trim();
    // A goto that changes only the hash stays on the document, so the load's own alignment
    // would never run.
    await page.goto('about:blank');
    await preparePage(page, `/settings/desktop#${id}`, themeOf(testInfo));
    const alignment = () => page.evaluate((sectionId) => {
        const section = document.getElementById(sectionId).getBoundingClientRect();
        const header = document.querySelector('.settings-action-bar').getBoundingClientRect();
        return section.top - header.bottom;
    }, id);
    await expect.poll(alignment).toBeGreaterThan(16);
    await expect.poll(alignment).toBeLessThanOrEqual(25);
    await page.getByRole('link', {name: 'Window', exact: true}).click();
    await page.getByRole('link', {name, exact: true}).click();
    await expect.poll(alignment).toBeGreaterThan(16);
    await expect.poll(alignment).toBeLessThanOrEqual(25);
    await expectNoPageOverflow(page);
});

test("every settings page the app declares is photographed", async ({}, testInfo) => {
    test.skip(testInfo.project.name !== "desktop-light", "One structural check, not four.");

    const coverage = settingsPageCoverage();

    expect(
        coverage.missingFromSidebar,
        "These settings pages have a view file but no sidebar link, so nothing reaches them and "
        + "nothing photographs them. Add the link to the settings-nav block in layout.php, or "
        + "delete the view.",
    ).toEqual([]);

    expect(
        coverage.missingFromViews,
        "These settings pages are linked from the sidebar but have no view file in "
        + "src/Web/Views/pages/settings/. Either the link is dead or the page is rendered from "
        + "somewhere this check cannot see — in which case this check is what needs widening.",
    ).toEqual([]);

    // The parse is worthless if it silently finds nothing. Pinned as a floor rather than an
    // exact count so that adding a page does not fail *here*. It fails on its own missing
    // baseline, which says something far more useful.
    expect(coverage.sidebar.length).toBeGreaterThanOrEqual(18);
});

test("the sidebar the browser renders is the sidebar this suite parsed", async ({page}, testInfo) => {
    test.skip(testInfo.project.name !== "desktop-light", "One structural check, not four.");

    // The parsed list renders the sidebar with development mode on, so it always lists
    // /settings/developer. The server renders that link only while development_mode is on.
    // prepare-fixture.php turns it on so the developer page is photographed with the gate
    // open rather than skipped, and this assertion notices if that ever stops being true.
    await preparePage(page, "/settings/general", "light");

    // Setup leads the nav outside every group. It opens the guided setup, which is no
    // settings page, so the parsed list leaves it out. The groups hold the settings pages, and
    // About stands alone after them.
    const rendered = await page.locator(".settings-nav details a.nav-link, .settings-nav .sidebar-nav-alone a.nav-link").evaluateAll(
        (links) => links.map((link) => link.getAttribute("href")).sort(),
    );
    const lead = await page.locator(".settings-nav > a.nav-link").evaluateAll(
        (links) => links.map((link) => link.getAttribute("href")),
    );

    expect(rendered).toEqual(pages.map((page_) => page_.route).sort());
    // Setup names the page it was opened from, so Exit Setup returns there.
    expect(lead).toEqual(["/setup?from=%2Fsettings%2Fgeneral"]);
});
