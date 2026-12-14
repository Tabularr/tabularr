/**
 * The pieces every visual spec shares: the determinism shim, page preparation, and the
 * layout assertions that make a snapshot worth more than its pixels.
 *
 * Extracted from css-architecture.spec.js when the suite grew past one file. A copied
 * STABLE_STYLE is the same failure as the hardcoded selectors it replaced. One copy gets
 * a new rule, the other keeps photographing the thing that rule was added to hide.
 */

import {expect} from "@playwright/test";

export const STABLE_STYLE = `
    *, *::before, *::after {
        animation-duration: 0s !important;
        animation-delay: 0s !important;
        transition-duration: 0s !important;
        caret-color: transparent !important;
    }
    #mem-widget,
    [data-visual-nondeterministic],
    #table-render-time {
        visibility: hidden !important;
    }
    /* Hiding #mem-widget hides its INK, not its BOX — visibility:hidden still takes up
       space, and #mem-summary is a formatted byte size with no width of its own. So the
       topbar's right-hand cluster was as wide as that string was long, and the character
       count of a live memory reading silently set the layout of every page in the suite.
       Measured: the app crossing 100 MB turned "98.42 MB" into "108.79 MB" and moved
       Dashboard and Settings 7px to the left on all 19 settings pages. Every baseline had
       been quietly photographing the memory of whichever run took it.
       11ch because the longest reading the formatter can produce is 11 characters —
       number_format() caps a unit at 1024, so "1,024.00 MB" is the widest, and it measures
       69.3px against a 6.91px "0" advance. 10ch would be 0.2px short of it.
       A bar whose fit step shows the widget as its icon alone keeps the figure off the screen
       itself, so the box is pinned only where the figure shows, and the step's own rule stands. */
    .topbar:not([data-fit-steps~="memory-icon"]) #mem-summary {
        display: inline-block !important;
        width: 11ch !important;
        overflow: hidden !important;
        white-space: nowrap !important;
    }
    [data-visual-nondeterministic="text"] {
        visibility: visible !important;
        display: inline-block !important;
        vertical-align: bottom !important;
        width: 14ch !important;
        max-width: 100% !important;
        overflow: hidden !important;
        white-space: nowrap !important;
        color: transparent !important;
    }
    [data-visual-nondeterministic="value"] {
        visibility: visible !important;
        color: transparent !important;
    }
`;

/*
 * Of the four selectors this list carried, only #mem-widget still matched anything:
 * .request-timing and .td-relative-time had both been renamed out of the app, so the thing
 * they existed to hide was being photographed. The live id for the render timer is
 * #table-render-time ("Data rendered in 27 ms", written by global-events.js), and it differs
 * on every run. The desktop-light baseline had 22 ms baked into it.
 *
 * [data-visual-nondeterministic] is the opt-in hook for marking a new unstable element, and is
 * the attribute to reach for rather than adding another class here that can rot the same way.
 * It has three forms, because "unstable" covers three different problems:
 *
 * data-visual-nondeterministic. The CONTENT varies, the BOX does not. The element is
 * hidden outright. Right for a widget, a badge, a
 * repeat count, a table cell in a fixed-width column:
 * nothing around it can move. Check that second half
 * rather than assuming it. #mem-widget was hidden
 * under this form for months while its box went on
 * resizing with the memory reading inside it, which is
 * why #mem-summary now carries a width of its own.
 * data-visual-nondeterministic="text". The LENGTH varies too. An absolute path, a commit
 * hash, a byte size. Hiding those is not enough: a
 * longer path wraps onto another line and pushes every
 * visible thing below it down. So the element is pinned
 * to one clipped box of constant width and painted in
 * transparent ink, which costs the same however long
 * the string is. Inline, so it still sits inside the
 * sentence or the row it belongs to.
 * data-visual-nondeterministic="value". A form control whose VALUE varies but whose box the
 * app's own CSS already fixes. Only the ink goes
 * transparent: hiding the control would take its
 * border and background out of the picture too, and
 * the control is the thing under test.
 *
 * The last two are what keep the baselines checkout-independent. Settings → Status, Database,
 * Logs, Backups and Media Table all render the data root as visible text, and the fixture data
 * root lives under the checkout. So without them, a baseline taken in a worktree could only ever
 * match in that worktree. What is merely machine-dependent, such as the PHP version, is
 * deliberately left visible: that changes when someone upgrades the machine, which is a rare
 * and deliberate act, and those rows are worth having in the picture. The media tools are not
 * among them, because the fixture points every tool path at a file that does not exist, so
 * every machine photographs them as not available and the health check starts none of them.
 *
 * Relative timestamps are handled at the source instead. Prepare-fixture.php pins
 * general.date_format to 'iso', because the registry default is 'relative' and the fixture's
 * dates are fixed in the past, so "7 months ago" would become "8 months ago" on its own.
 */

/** The theme this project photographs, as set in playwright.config.mjs metadata. */
export function themeOf(testInfo) {
    return String(testInfo.project.metadata.theme || "light");
}

/**
 * Attaches the determinism shim as a `<style>` the page's own policy accepts.
 *
 * `page.addStyleTag()` cannot be used. It appends a `<style>` carrying no nonce, and
 * `style-src-elem` grants `'self'` and this request's nonce and nothing else, so the browser
 * refuses the element and Playwright reports the refusal as a failed action. Every test here
 * calls this, so the suite failed on its own harness rather than on anything it photographs:
 * 140 of 156 failed with one message.
 *
 * The nonce is read off the layout's `#app-cascade` element through the `nonce` IDL property,
 * which is the only way to it, because a browser empties the content attribute after parsing
 * and `getAttribute("nonce")` returns "". It is the same read `app/player-runtime` makes for
 * the same reason.
 *
 * A page with no `#app-cascade` gets an element with no nonce, which is what `addStyleTag`
 * produced and is no worse.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} css
 */
export async function addNoncedStyle(page, css) {
    await page.evaluate((content) => {
        const cascade = document.getElementById("app-cascade");
        const style = document.createElement("style");
        style.dataset.visualSuite = "stable-style";
        if (cascade instanceof HTMLStyleElement && cascade.nonce) {
            style.nonce = cascade.nonce;
        }
        style.textContent = content;
        document.head.appendChild(style);
        // The top bar fits itself when it or the root's class list changes, and a new style
        // element is neither, so the bar kept the fit it measured with the live memory reading
        // before the shim fixed that widget's width, and a 960 pixel window showed Settings with
        // its name on one run and as an icon on the next. A class put on the root and taken off
        // again makes the bar fit itself once more against the shim's widths.
        document.documentElement.classList.add("visual-suite-refit");
        document.documentElement.classList.remove("visual-suite-refit");
    }, css);
}

/**
 * Install the shim before anything is painted.
 *
 * Called from each spec's own beforeEach rather than a shared fixture so a spec that needs a
 * different color scheme (the auto-theme check) can still emulate one afterwards.
 */
export async function applyStableStyle(page, testInfo) {
    const theme = themeOf(testInfo);
    await page.emulateMedia({colorScheme: theme === "dark" ? "dark" : "light", reducedMotion: "reduce"});
    await installHtmxSettleTracking(page);
    await addNoncedStyle(page, STABLE_STYLE).catch(() => {});
}

/**
 * Count HTMX requests from before the first byte, so {@see waitForHtmxQuiet} has something
 * truthful to wait on.
 *
 * Installed as an init script because that is the only way to be listening before the page's
 * own `hx-trigger="load"` fires. HTMX dispatches its events on the element and they bubble, so
 * one pair of listeners on the document sees every request on the page, including the ones a
 * swapped-in fragment starts for itself, which is the case a per-element wait misses.
 */
async function installHtmxSettleTracking(page) {
    await page.addInitScript(() => {
        const state = {inflight: 0, lastEventAt: Date.now()};
        window.__visualHtmx = state;
        document.addEventListener("htmx:beforeRequest", () => {
            state.inflight += 1;
            state.lastEventAt = Date.now();
        });
        document.addEventListener("htmx:afterRequest", () => {
            state.inflight = Math.max(0, state.inflight - 1);
            state.lastEventAt = Date.now();
        });
    });
}

/**
 * Wait until nothing is being swapped in any more.
 *
 * Six settings pages paint a placeholder and fetch their real contents on `hx-trigger="load"`.
 * "Loading backups…", "Checking installed tools…", three of them on Title Tags alone. Waiting on
 * `.htmx-request` alone is not enough to catch that: the class does not exist until HTMX starts
 * the request, so the count is legitimately zero for a moment while the page is still a set of
 * placeholders, and a screenshot taken in that window is a photograph of the loading state that
 * would keep passing until the day it did not.
 *
 * So this waits for a quiet PERIOD rather than for an instant: no HTMX request started or
 * finished for `quietMs`, and none in flight. The quiet period is also what covers a fragment
 * that arrives and immediately fetches something of its own.
 *
 * Degrades to the plain in-flight check if the tracker was never installed, so a spec that
 * navigates without {@see applyStableStyle} still gets the useful half.
 *
 * `polling` is an interval and must stay one. waitForFunction() defaults to `raf`, and this
 * predicate cannot be satisfied by a single callback. It has to be re-evaluated across the
 * whole quiet window. A headless Chrome with nothing to composite stops scheduling animation
 * frames, so the rAF form hangs until the test times out, which costs far more than the test:
 * Playwright tears the worker down and then waits five minutes for it to exit, so one starved
 * wait turns into a run that looks like it froze.
 */
export async function waitForHtmxQuiet(page, quietMs = 300) {
    await page.waitForFunction((quiet) => {
        if (document.querySelector(".htmx-request") !== null) {
            return false;
        }
        const state = window.__visualHtmx;
        if (state === undefined) {
            return true;
        }

        return state.inflight <= 0 && Date.now() - state.lastEventAt >= quiet;
    }, quietMs, {polling: 50, timeout: 20_000});
}

/**
 * The rows of the media grid's first block, as the server wrote them into the page. The grid
 * draws its rows on a canvas, so a spec finds a row here rather than in the DOM.
 *
 * @param {import("@playwright/test").Page} page
 * @returns {Promise<Array<{id: number | string, kind: string, attrs: Record<string, any>, cells: string[]}>>}
 */
export async function gridBlockRows(page) {
    return page.evaluate(() => JSON.parse(document.querySelector("script.media-grid-block")?.textContent || "{}").rows || []);
}

/**
 * The id of the grid's first file row whose cells hold `text`, or of its first file row.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} [text]
 * @returns {Promise<number>}
 */
export async function gridFileId(page, text = "") {
    const rows = (await gridBlockRows(page)).filter((row) => row.kind === "file");
    const row = rows.find((candidate) => text === "" || candidate.cells.join(" ").includes(text));
    expect(row, `The grid's first block holds a file row${text === "" ? "" : " with " + text}.`).toBeTruthy();
    return Number(row?.id);
}

/**
 * Checks the grid's nth file row of its first block with a Ctrl click, which adds a row to the
 * selection whether or not the table draws its checkboxes. A folder view's folder rows are not
 * counted.
 *
 * @param {import("@playwright/test").Page} page
 * @param {number} nth
 */
export async function checkGridFile(page, nth) {
    const index = (await gridBlockRows(page))
        .map((row, at) => (row.kind === "file" ? at : -1))
        .filter((at) => at >= 0)[nth];
    expect(index, `The grid's first block holds file row ${nth}.`).toBeGreaterThanOrEqual(0);
    const rowHeight = await page.locator(".media-grid-shell").evaluate((shell) => Number(shell.dataset.rowHeight) || 36);
    await page.locator(".media-grid-canvas").click({
        position: {x: 200, y: rowHeight * Number(index) + rowHeight / 2},
        modifiers: ["ControlOrMeta"],
    });
}

/**
 * Wait until `window.mediaUi.<method>` exists, which is main.js finishing its module wiring.
 *
 * A one-line helper only because of the polling: every wait in this suite uses an interval and
 * none may use waitForFunction()'s `raf` default. See {@see waitForHtmxQuiet} for what a
 * starved animation frame costs a run.
 */
export async function waitForMediaUi(page, method) {
    await page.waitForFunction(
        (name) => typeof window.mediaUi?.[name] === "function",
        method,
        {polling: 50, timeout: 20_000},
    );
}

/**
 * Name what the page was still waiting for when a navigation timed out.
 *
 * Off unless `VISUAL_TRACE_PENDING` is set, because it costs a CDP session per page. Turn it on
 * when a `page.goto` starts timing out and the question is WHICH request never came back:
 *
 * VISUAL_TRACE_PENDING=1 npm run test:visual
 *
 * The answer it gave is `nothing outstanding`, on every occurrence. The document itself arrives
 * short, so the parser never reaches the end of it and `domcontentloaded` never fires with an
 * idle network. `/media` is 1,833,571 B for a four-row fixture, which is fourteen 128 KB writes,
 * and it is the only page in the suite past one. The truncation loses 102,400 bytes and survives
 * both identity framing and a buffering proxy, so it is neither the chunking nor `php -S`.
 * See docs/TESTING.md "The visual suite".
 *
 * @returns {Promise<Map<string, {url: string, startedAt: number}>|null>}
 */
async function trackPendingRequests(page) {
    if (!process.env.VISUAL_TRACE_PENDING) {
        return null;
    }

    let cdp;
    try {
        cdp = await page.context().newCDPSession(page);
        await cdp.send("Network.enable");
    } catch {
        // Chromium only, and a diagnostic must never be the reason a run fails.
        return null;
    }

    const inflight = new Map();
    cdp.on("Network.requestWillBeSent", ({requestId, request}) => {
        inflight.set(requestId, {url: request.url, startedAt: Date.now()});
    });
    for (const settled of ["Network.loadingFinished", "Network.loadingFailed"]) {
        cdp.on(settled, ({requestId}) => inflight.delete(requestId));
    }

    return inflight;
}

/** @param {Map<string, {url: string, startedAt: number}>} inflight */
function reportPendingRequests(inflight, target) {
    const outstanding = [...inflight.values()]
        .map((request) => ({...request, ageMs: Date.now() - request.startedAt}))
        .sort((left, right) => right.ageMs - left.ageMs);

    if (outstanding.length === 0) {
        process.stdout.write(`PENDING ${target}: nothing outstanding — the stall was not a request.\n`);
        return;
    }

    process.stdout.write(`PENDING ${target}: ${outstanding.length} request(s) still in flight\n`);
    for (const request of outstanding.slice(0, 20)) {
        process.stdout.write(`  ${String(request.ageMs).padStart(6)}ms  ${request.url}\n`);
    }
}

export async function preparePage(page, path, theme) {
    const inflight = await trackPendingRequests(page);
    try {
        await page.goto(path, {waitUntil: "domcontentloaded"});
    } catch (error) {
        if (inflight !== null) {
            reportPendingRequests(inflight, path);
        }
        throw error;
    }
    await page.locator("body").waitFor();
    await page.evaluate((selectedTheme) => {
        document.documentElement.setAttribute("data-theme", selectedTheme);
    }, theme);
    await addNoncedStyle(page, STABLE_STYLE);
    await waitForHtmxQuiet(page);
    await page.evaluate(async () => {
        if (document.fonts?.ready) {
            await document.fonts.ready;
        }
    });
}

export async function expectNoPageOverflow(page) {
    const overflow = await page.evaluate(() => ({
        clientWidth: document.documentElement.clientWidth,
        scrollWidth: document.documentElement.scrollWidth,
    }));
    expect(overflow.scrollWidth, `page scrollWidth ${overflow.scrollWidth}px`).toBeLessThanOrEqual(overflow.clientWidth + 1);
}

export async function expectContained(locator, page) {
    const box = await locator.boundingBox();
    expect(box).not.toBeNull();
    const viewport = page.viewportSize();
    expect(viewport).not.toBeNull();
    expect(box.x).toBeGreaterThanOrEqual(-1);
    expect(box.y).toBeGreaterThanOrEqual(-1);
    expect(box.x + box.width).toBeLessThanOrEqual(viewport.width + 1);
    expect(box.y + box.height).toBeLessThanOrEqual(viewport.height + 1);
}

/**
 * The inner box sits as far from the outer box's top edge as from its bottom one, to the
 * half pixel a centered odd height rounds to.
 *
 * @param {import("@playwright/test").Locator} inner
 * @param {import("@playwright/test").Locator} outer
 */
export async function expectCenteredVertically(inner, outer) {
    const innerBox = await inner.boundingBox();
    const outerBox = await outer.boundingBox();
    expect(innerBox).not.toBeNull();
    expect(outerBox).not.toBeNull();
    const above = innerBox.y - outerBox.y;
    const below = outerBox.y + outerBox.height - (innerBox.y + innerBox.height);
    expect(Math.abs(above - below), `${above}px above and ${below}px below`).toBeLessThanOrEqual(1);
}

/**
 * The settings action bar, page title, Show Advanced, Reset, Save, stays put while the
 * settings body scrolls under it.
 *
 * Separate from {@link expectStickyTopbar} because it pins a different element against a
 * different scroller: the topbar is `position: fixed` over the window, while the action bar
 * is `position: sticky` inside `.app-layout`, which is the element that actually scrolls on a
 * settings page (`body` is `overflow: hidden`). A page whose body is shorter than the
 * viewport cannot scroll at all, and then this asserts only that the bar did not move, which
 * is still the right answer for that page.
 *
 * @param {import("@playwright/test").Page} page
 */
export async function expectStickyActionBar(page) {
    const bar = page.locator(".settings-action-bar").first();
    if (await bar.count() === 0) {
        return;
    }
    await expect(bar).toBeVisible();

    const before = await bar.boundingBox();
    const scrolled = await page.evaluate(() => {
        const scroller = document.querySelector(".app-layout");
        if (!scroller) {
            return 0;
        }
        scroller.scrollTop = Math.min(400, scroller.scrollHeight);
        return scroller.scrollTop;
    });
    const after = await bar.boundingBox();
    expect(before).not.toBeNull();
    expect(after).not.toBeNull();
    expect(
        Math.abs(after.y - before.y),
        `the settings action bar moved ${Math.abs(after.y - before.y)}px after scrolling ${scrolled}px`,
    ).toBeLessThanOrEqual(1);

    await page.evaluate(() => {
        const scroller = document.querySelector(".app-layout");
        if (scroller) {
            scroller.scrollTop = 0;
        }
    });
}

export async function expectStickyTopbar(page) {
    const topbar = page.locator(".topbar");
    await expect(topbar).toBeVisible();
    const before = await topbar.boundingBox();
    await page.evaluate(() => window.scrollTo(0, Math.min(400, document.documentElement.scrollHeight)));
    const after = await topbar.boundingBox();
    expect(before).not.toBeNull();
    expect(after).not.toBeNull();
    expect(Math.abs(after.y - before.y)).toBeLessThanOrEqual(1);
    await page.evaluate(() => window.scrollTo(0, 0));
}

/**
 * Loads a server-rendered `/partials/...` fragment into the ctx-dialog anchor through HTMX, with
 * the target and swap the context menus use, so the dialog's JavaScript sees the swap and the
 * settle it sees in the app. Edit Tracks draws its files on the settle, so a fragment put in by
 * hand opened it with no files.
 *
 * Driving the request directly rather than clicking through a context menu keeps the snapshot
 * about the dialog: a menu path would photograph whatever the menu did to the page behind it
 * as well, and would break every time the menu's wording moved.
 */
export async function openCtxDialog(page, url) {
    await page.evaluate(async (partialUrl) => {
        let status = 0;
        const onAnswer = (event) => {
            status = event.detail?.xhr?.status ?? 0;
        };
        document.addEventListener("htmx:afterRequest", onAnswer, {once: true});
        await window.htmx.ajax("GET", partialUrl, {target: "#ctx-dialog-anchor", swap: "innerHTML"});
        document.removeEventListener("htmx:afterRequest", onAnswer);
        if (status < 200 || status >= 300) {
            throw new Error(`Dialog fixture ${partialUrl} failed with HTTP ${status}`);
        }
    }, url);
}

/**
 * The blocks of text in a dialog's column, measured: its paragraphs, headings, lists, wells,
 * callouts, and a confirm's options, with their left edge, width, and alignment.
 *
 * A block counts when it is part of the body's flow. One inside a box of its own, with a
 * border or a background, belongs to that box. One in a row or a grid of two columns or more
 * or in CSS columns belongs to that layout, such as a two-pane tool or a key list. A guide callout fits its
 * text, which the callout component decides. A heading inside a row sits beside a control.
 *
 * @param {import("@playwright/test").Locator} dialog the `.modal-content`
 * @returns {Promise<Array<{block: string, left: number, width: number, align: string}>>}
 */
export async function dialogTextBlocks(dialog) {
    return dialog.evaluate((root) => {
        const body = root.querySelector(":scope .confirm-dialog__body, :scope .modal-body") || root;
        const TEXT = "p, h2, h3, h4, ul, ol, .callout, .confirm-dialog__well, .confirm-dialog__escalation, .confirm-dialog__field";
        const outside = (el) => {
            for (let node = el.parentElement; node && node !== body; node = node.parentElement) {
                const style = getComputedStyle(node);
                const boxed = style.borderTopStyle !== "none" && parseFloat(style.borderTopWidth) > 0
                    || style.backgroundColor !== "rgba(0, 0, 0, 0)" && style.backgroundColor !== "transparent";
                const columns = style.columnCount !== "auto" || style.columnWidth !== "auto"
                    || style.display.includes("grid") && style.gridTemplateColumns.trim().split(/\s+/).length > 1
                    || style.display.includes("flex") && !style.flexDirection.startsWith("column")
                        && [...node.children].filter((child) => child.getClientRects().length > 0).length > 1;
                if (boxed || columns || node.matches("table, label, button, li, .modal-form-row, .modal-form-grid")) {
                    return true;
                }
            }
            return false;
        };
        return [...body.querySelectorAll(TEXT)]
            .filter((el) => el.getClientRects().length > 0 && el.textContent.trim() !== "")
            .filter((el) => !el.matches(".callout--guide") && !outside(el))
            .filter((el, _, all) => !all.some((other) => other !== el && other.contains(el)))
            .map((el) => {
                const box = el.getBoundingClientRect();
                return {
                    block: el.tagName.toLowerCase() + [...el.classList].map((name) => "." + name).join(""),
                    left: Math.round(box.left),
                    width: Math.round(box.width),
                    align: getComputedStyle(el).textAlign,
                };
            });
    });
}

/**
 * A dialog's text is one column: every block in its body's flow starts at the body's left
 * edge, takes its full width, and aligns left. docs/STYLE_GUIDELINES.md "Modals" states it.
 *
 * @param {import("@playwright/test").Locator} dialog the `.modal-content`
 */
export async function expectOneTextColumn(dialog) {
    const blocks = await dialogTextBlocks(dialog);
    const column = await dialogTextColumn(dialog);
    const off = blocks.filter((block) => Math.abs(block.left - column.left) > 1 || Math.abs(block.width - column.width) > 1
        || !["left", "start"].includes(block.align));
    expect(off, `Every block starts at the body's text column, ${column.left}px, takes its ${column.width}px, and aligns left.`
        + ` Measured: ${JSON.stringify(blocks)}`).toEqual([]);
}

/**
 * The column a dialog's body holds its text in: the body's box inside its border and padding,
 * less a scrollbar. The blocks are held to it rather than to one another, so a dialog whose
 * only paragraph is narrowed or inset fails as a dialog of many does.
 *
 * @param {import("@playwright/test").Locator} dialog the `.modal-content`
 * @returns {Promise<{left: number, width: number}>}
 */
export async function dialogTextColumn(dialog) {
    return dialog.evaluate((root) => {
        const body = root.querySelector(":scope .confirm-dialog__body, :scope .modal-body") || root;
        const style = getComputedStyle(body);
        const box = body.getBoundingClientRect();
        // A dialog still easing in is scaled, which the bounding box shows and clientWidth does not.
        const scale = body.offsetWidth > 0 ? box.width / body.offsetWidth : 1;
        const paddingLeft = parseFloat(style.paddingLeft) || 0;
        const inner = body.clientWidth - paddingLeft - (parseFloat(style.paddingRight) || 0);
        return {
            left: Math.round(box.left + ((parseFloat(style.borderLeftWidth) || 0) + paddingLeft) * scale),
            width: Math.round(inner * scale),
        };
    });
}

/**
 * Waits for the pictures inside `root`, a locator: each visible image, such as a dialog's robot,
 * whose box is sized before it loads, and each picture a style draws, such as a service's logo,
 * which is a span whose CSS draws it. A picture still loading when the screenshot is taken leaves
 * its box empty on one run and drawn on the next.
 */
export async function imagesLoaded(root) {
    await root.evaluate((root) => new Promise((resolve) => {
        const started = Date.now();
        const check = () => {
            const images = [...root.querySelectorAll("img")].filter((img) => img.getClientRects().length > 0);
            if (images.every((img) => img.complete) || Date.now() - started > 5000) {
                // A logo is a span whose CSS draws it, the light picture on its ::before and the
                // dark one on its ::after, so each picture loads as a style's.
                const styled = [...root.querySelectorAll("*")].flatMap((element) => [null, "::before", "::after"].flatMap((pseudo) => {
                    const style = getComputedStyle(element, pseudo);
                    return [style.backgroundImage, style.maskImage, style.webkitMaskImage]
                        .flatMap((value) => [...String(value).matchAll(/url\("?([^")]+)"?\)/g)].map((match) => match[1]));
                }));
                const pictures = [...new Set(styled)].map((url) => Object.assign(new Image(), {src: url}));
                // A decoded picture is painted at the next frame, so the wait ends two frames on.
                const painted = () => requestAnimationFrame(() => requestAnimationFrame(() => resolve()));
                void Promise.all([...images, ...pictures].map((img) => img.decode().catch(() => null))).then(painted);
                return;
            }
            setTimeout(check, 50);
        };
        setTimeout(check, 150);
    }));
}
