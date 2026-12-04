/**
 * Takes one screenshot in both themes, after the redaction and the privacy gate.
 *
 * The gate reads what the captured region shows: its visible text, the values of its inputs,
 * its `title` and `placeholder` attributes, and the text of the Media Table's rows, which the
 * table draws on a canvas. A finding fails the shot before any file is written, in either
 * theme, and so does a canvas the gate cannot read. The gate reads the region again after the
 * screenshot, and a region that changed in between fails the shot, because the gate did not
 * read what the image shows.
 */

import fs from "node:fs";
import path from "node:path";
import {fileURLToPath} from "node:url";
import {privacyFindings} from "./privacy.mjs";

/** Where the site serves its screenshots from, one folder per theme. */
export const SHOT_DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../public/shots");

export const THEMES = ["dark", "light"];

const SHOT_NAME = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;

/**
 * @typedef {{x: number, y: number, width: number, height: number}} Clip
 * @typedef {import("@playwright/test").Locator | {clip: Clip} | null | undefined} Target
 * @typedef {{redact?: Record<string, string>, outDir?: string}} CaptureOptions
 */

/**
 * Captures `target` in both themes as `<outDir>/<theme>/<name>.jpg`.
 *
 * `target` is an element, a region of the page as `{clip}`, or nothing for the viewport.
 * `redact` maps a Playwright selector to the text its elements show instead, such as
 * `{".connection-address": "http://sonarr.example:8989"}`. A selector that matches nothing
 * fails the shot, so a redaction cannot go stale unseen.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} name
 * @param {Target} target
 * @param {CaptureOptions} [options]
 * @returns {Promise<string[]>} The files written.
 */
export async function capture(page, name, target, options = {}) {
    if (!SHOT_NAME.test(name)) {
        throw new Error(`"${name}" is not a shot name. A name is lowercase words joined by hyphens.`);
    }
    const outDir = options.outDir ?? SHOT_DIR;

    await redact(page, options.redact ?? {});

    /** @type {{theme: string, file: string, image: Buffer}[]} */
    const taken = [];
    for (const theme of THEMES) {
        await applyTheme(page, theme);
        const region = await regionOf(page, target);
        await waitForPictures(page, region, name);
        const texts = await regionText(page, region);
        const findings = privacyFindings(texts);
        if (findings.length > 0) {
            throw new Error(`The shot "${name}" shows what the website may never show, in the ${theme} theme:\n  `
                + findings.join("\n  "));
        }
        const image = await screenshot(page, target);
        const after = await regionText(page, region);
        if (JSON.stringify(after) !== JSON.stringify(texts)) {
            throw new Error(`The shot "${name}" changed while it was taken, in the ${theme} theme, so the gate `
                + "did not read what it shows. Wait until the page is still before the capture.");
        }
        taken.push({theme, file: path.join(outDir, theme, name + ".jpg"), image});
    }

    for (const {file, image} of taken) {
        fs.mkdirSync(path.dirname(file), {recursive: true});
        fs.writeFileSync(file, image);
    }

    return taken.map(({file}) => file);
}

/**
 * @param {import("@playwright/test").Page} page
 * @param {Record<string, string>} redactions
 */
async function redact(page, redactions) {
    for (const [selector, text] of Object.entries(redactions)) {
        const count = await page.locator(selector).evaluateAll((elements, replacement) => {
            for (const element of elements) {
                if (element instanceof HTMLInputElement || element instanceof HTMLTextAreaElement) {
                    element.value = replacement;
                } else {
                    element.textContent = replacement;
                }
                if (element.hasAttribute("title")) {
                    element.setAttribute("title", replacement);
                }
                if (element.hasAttribute("placeholder")) {
                    element.setAttribute("placeholder", replacement);
                }
            }

            return elements.length;
        }, text);
        if (count === 0) {
            throw new Error(`The redaction "${selector}" matches nothing on the page.`);
        }
    }
}

/**
 * Shows the page in one theme, as the app's own switch does, without saving the choice.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} theme
 */
async function applyTheme(page, theme) {
    await page.emulateMedia({colorScheme: theme === "dark" ? "dark" : "light"});
    await page.evaluate(async (selected) => {
        document.documentElement.setAttribute("data-theme", selected);
        if (document.fonts?.ready) {
            await document.fonts.ready;
        }
    }, theme);
}

/**
 * The captured region in viewport coordinates, after Playwright scrolls an element into view.
 *
 * @param {import("@playwright/test").Page} page
 * @param {Target} target
 * @returns {Promise<Clip>}
 */
async function regionOf(page, target) {
    if (target && "clip" in target) {
        return target.clip;
    }
    if (target) {
        await target.scrollIntoViewIfNeeded();
        const box = await target.boundingBox();
        if (box === null) {
            throw new Error("The shot's element is not visible.");
        }

        return box;
    }
    const viewport = page.viewportSize() ?? {width: 0, height: 0};

    return {x: 0, y: 0, ...viewport};
}

/** How long a shot waits for the pictures in its region before it fails. */
const PICTURE_WAIT_MS = 20_000;

/**
 * Waits until every picture the region shows has loaded, which means each `<img>` and each CSS
 * background picture, such as a title header's backdrop, so a shot never shows the empty frame
 * where a poster, a banner, or a backdrop goes.
 *
 * Tabularr asks for a title's artwork after it has drawn the page, and a picture can arrive a
 * few seconds later, so a shot taken as soon as the page is still can miss it. A picture that
 * failed to load counts as loaded, because Tabularr then draws its own placeholder, and the
 * shot fails by name only when a picture is still loading after PICTURE_WAIT_MS.
 *
 * @param {import("@playwright/test").Page} page
 * @param {Clip} region
 * @param {string} name
 */
async function waitForPictures(page, region, name) {
    const deadline = Date.now() + PICTURE_WAIT_MS;
    for (;;) {
        const loading = await page.evaluate(picturesLoading, region);
        if (loading.length === 0) {
            return;
        }
        if (Date.now() > deadline) {
            throw new Error(`The shot "${name}" still waits for ${loading.length} picture(s) after `
                + `${PICTURE_WAIT_MS / 1000} seconds, the first of them ${loading[0]}.`);
        }
        await page.waitForTimeout(200);
    }
}

/**
 * Runs in the page: the address of each picture in the region that has not finished loading.
 *
 * An `<img>` with an address is loading while it is not `complete`. A CSS background picture is loaded once a
 * new Image of the same address is complete, because the browser shares one copy of a picture
 * between the two, so the check starts each address once and reads it again on the next call.
 *
 * @param {Clip} region
 * @returns {Promise<string[]>}
 */
function picturesLoading(region) {
    const inRegion = (rect) => rect.width > 0 && rect.height > 0
        && rect.right > region.x && rect.left < region.x + region.width
        && rect.bottom > region.y && rect.top < region.y + region.height;
    const probes = /** @type {Map<string, HTMLImageElement>} */ (window.__shotPictureProbes ??= new Map());

    /** @type {string[]} */
    const loading = [];
    for (const element of document.querySelectorAll("*")) {
        if (!inRegion(element.getBoundingClientRect()) || !element.checkVisibility({visibilityProperty: true})) {
            continue;
        }
        if (element instanceof HTMLImageElement) {
            // currentSrc stays empty until the first bytes arrive, so a picture still on its way
            // is known by its src.
            const address = element.currentSrc || element.src;
            if (address !== "" && !element.complete) {
                loading.push(address);
            }
            continue;
        }
        for (const match of getComputedStyle(element).backgroundImage.matchAll(/url\("?([^")]+)"?\)/g)) {
            const address = match[1];
            if (address.startsWith("data:")) {
                continue;
            }
            let probe = probes.get(address);
            if (probe === undefined) {
                probe = new Image();
                probe.src = address;
                probes.set(address, probe);
            }
            if (!probe.complete) {
                loading.push(address);
            }
        }
    }

    return loading;
}

/**
 * @param {import("@playwright/test").Page} page
 * @param {Target} target
 */
async function screenshot(page, target) {
    const options = {type: /** @type {const} */ ("jpeg"), quality: 82, animations: /** @type {const} */ ("disabled"), caret: /** @type {const} */ ("hide")};
    if (target && "clip" in target) {
        return page.screenshot({...options, clip: target.clip});
    }
    if (target) {
        return target.screenshot(options);
    }

    return page.screenshot(options);
}

/**
 * The text a region shows: the page's own, then the Media Table's rows.
 *
 * @param {import("@playwright/test").Page} page
 * @param {Clip} region
 * @returns {Promise<string[]>}
 */
async function regionText(page, region) {
    return [...await page.evaluate(collectRegionText, region), ...await page.evaluate(collectGridText, region)];
}

/**
 * Runs in the page: the text a region shows, one string per block of text.
 *
 * Inline text inside one block joins without a break, as the eye reads it, so a path written
 * as one span per folder is read as one path.
 *
 * @param {Clip} region
 * @returns {string[]}
 */
function collectRegionText(region) {
    const inRegion = (rect) => rect.width > 0 && rect.height > 0
        && rect.right > region.x && rect.left < region.x + region.width
        && rect.bottom > region.y && rect.top < region.y + region.height;
    const blockOf = (element) => {
        for (let node = element; node && node !== document.body; node = node.parentElement) {
            const display = getComputedStyle(node).display;
            if (!display.startsWith("inline") && display !== "contents") {
                return node;
            }
        }

        return document.body;
    };

    /** @type {string[]} */
    const texts = [];
    let block = null;
    let line = "";
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node !== null; node = walker.nextNode()) {
        const parent = node.parentElement;
        if (parent === null || node.data.trim() === "" || !parent.checkVisibility({visibilityProperty: true})) {
            continue;
        }
        const range = document.createRange();
        range.selectNodeContents(node);
        if (![...range.getClientRects()].some(inRegion)) {
            continue;
        }
        const owner = blockOf(parent);
        if (owner !== block) {
            if (line !== "") {
                texts.push(line);
            }
            block = owner;
            line = "";
        }
        line += node.data;
    }
    if (line !== "") {
        texts.push(line);
    }

    const skipped = new Set(["checkbox", "radio", "hidden", "password", "button", "submit", "reset", "range", "color", "file", "image"]);
    for (const element of document.querySelectorAll("input, textarea, select, [title], [placeholder]")) {
        if (!element.checkVisibility({visibilityProperty: true}) || !inRegion(element.getBoundingClientRect())) {
            continue;
        }
        if (element instanceof HTMLTextAreaElement || (element instanceof HTMLInputElement && !skipped.has(element.type))) {
            texts.push(element.value);
        }
        if (element instanceof HTMLSelectElement) {
            texts.push(element.selectedOptions[0]?.text ?? "");
        }
        for (const attribute of ["title", "placeholder"]) {
            const value = element.getAttribute(attribute);
            if (value) {
                texts.push(value);
            }
        }
    }

    return texts;
}

/**
 * Runs in the page: the text of the Media Table's rows a region shows, one string per cell.
 *
 * The table draws its rows on a canvas, which holds no text the DOM walk can read, so the gate
 * reads each drawn cell's HTML from the grid, with the text the canvas draws beside the cells:
 * a folder's badge and a lane's task label. A folder row's one cell spans the row, so it is
 * read once. A canvas the region shows that no grid answers for fails the shot, because the
 * gate cannot read it.
 *
 * @param {Clip} region
 * @returns {Promise<string[]>}
 */
async function collectGridText(region) {
    const inRegion = (rect) => rect !== null && rect.width > 0 && rect.height > 0
        && rect.right > region.x && rect.left < region.x + region.width
        && rect.bottom > region.y && rect.top < region.y + region.height;
    const shown = [...document.querySelectorAll(".media-grid-canvas")]
        .filter((canvas) => canvas.checkVisibility({visibilityProperty: true}) && inRegion(canvas.getBoundingClientRect()));
    if (shown.length === 0) {
        return [];
    }
    const {getMediaGrid} = await import("app/media-grid");
    const grid = getMediaGrid();
    if (grid === null || shown.some((canvas) => canvas !== grid.canvas)) {
        throw new Error("The shot shows a Media Table canvas that no grid draws, so the gate cannot read its rows.");
    }
    const scratch = document.createElement("template");
    const textOf = (html) => {
        scratch.innerHTML = html;

        return (scratch.content.textContent ?? "").trim();
    };

    /** @type {string[]} */
    const texts = [];
    const {first, count} = grid.visibleRange();
    for (let index = first; index < first + count; index++) {
        const row = grid.rowAt(index);
        if (row === null || !inRegion(grid.rowRect(index))) {
            continue;
        }
        const cells = row.kind === "message"
            ? row.cells
            : grid.columnKeys().filter((key) => inRegion(grid.cellRect(index, key))).map((key) => grid.cellHtml(row, key));
        const state = grid.store.get(row.id);
        for (const text of new Set([...cells, state.badge ?? "", state.laneLabel ?? ""].map(textOf))) {
            if (text !== "") {
                texts.push(text);
            }
        }
    }

    return texts;
}
