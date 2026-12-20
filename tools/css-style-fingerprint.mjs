// Computed-style fingerprint of the app's surfaces, for proving a CSS refactor changes no pixel.
// It starts the server of the visual suite's fixture, opens each surface in the light and
// dark themes, and records getComputedStyle for every element and its ::before and ::after.
// Elements are keyed by their DOM path of tag names and sibling indexes, never by class, so a
// pure rename produces an identical fingerprint.
//
// Every surface is read at 1440px, and the surfaces marked `narrow` also at 960px and 720px,
// the Compact and Narrow tiers of STYLE_GUIDELINES.md section 12. At each width the tool then
// forces the user action states through CDP. Each rule that names `:hover`, `:active`,
// `:focus`, `:focus-visible` or `:focus-within` picks its first rendered subject as a target,
// and the tool records every element near that target whose style the forced state changes.
// A target is keyed by its DOM path and the state, as `<path>|hover`.
//
//   node tools/css-style-fingerprint.mjs capture <out.json> [--surface=a,b] [--theme=light] [--width=1440,960]
//       [--targets-from=<before.json>]
//   node tools/css-style-fingerprint.mjs diff <before.json> <after.json> [--class=switch,switch-track]
//   node tools/css-style-fingerprint.mjs overflow [--quick] [--surface=a,b] [--theme=light] [--width=1440,720] [--json=<out.json>]
//   node tools/css-style-fingerprint.mjs list
//
// `overflow` opens the same surfaces at 1440, 1199, 960 and 720px and reports every element whose
// box reaches past its container, the invariant STYLE_GUIDELINES.md section 12 states for every
// supported width. It exits 0 when nothing overflows and 1 when something does. `--quick` reads
// a short list of surfaces in the light theme, which is what `npm run lint:css` runs.
//
// `diff` exits 0 when the fingerprints match, 1 on a difference and 2 when they are not
// comparable. With --class, a changed element that carries one of the named classes, or a
// class that starts with one of them followed by `-` or `__`, is expected, and only the other
// changes fail. Under a state, the forced target carrying such a class also makes the change
// expected. `--targets-from` forces the targets another capture recorded rather than the ones
// this tree's rules pick, which a phase that adds or removes state rules needs.

import {spawn, spawnSync} from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import {fileURLToPath} from "node:url";
import {chromium} from "@playwright/test";
import {rootDir, visualDatabase, visualFixtureDir, visualPort} from "../tests/Visual/fixture-paths.mjs";
import {compareFingerprints, findOverflows, FORMAT_VERSION, startedServer, stateTargetsOf, STATES} from "./css-style-fingerprint-core.mjs";

// The visual suite's helpers are ES modules in a package without "type": "module". Node reads
// them after a warning that says nothing about this tool, so that one warning is dropped.
process.removeAllListeners("warning");
process.on("warning", (warning) => {
    if (warning.code !== "MODULE_TYPELESS_PACKAGE_JSON") {
        process.stderr.write(`${warning.stack ?? warning}\n`);
    }
});
const {SETTINGS_PAGE_OPTIONS, settingsPagesFromSidebar} = await import("../tests/Visual/settings-pages.js");
const {
    addNoncedStyle,
    openCtxDialog,
    preparePage,
    STABLE_STYLE,
    waitForHtmxQuiet,
    waitForMediaUi,
} = await import("../tests/Visual/visual-helpers.js");

const BASE_URL = `http://127.0.0.1:${visualPort}`;
const MEDIA_URL = "/media?sort=filename&dir=asc";
const VIEWPORT = {width: 1440, height: 900};
const NARROW_WIDTHS = [960, 720];
const THEMES = ["light", "dark"];
const OPEN_ATTEMPTS = 3;

// A rule's state is forced on its first rendered subject only, which exercises every state
// rule the surface renders at a bounded cost.
const TARGETS_PER_RULE = 1;

// A state read covers the parent's whole subtree only under a parent with at most this many
// children, which bounds the read under a table body or a long list.
const SMALL_PARENT = 12;

// Subtrees whose text changes on every run: the live memory reading and the render timer.
const SKIPPED_SUBTREES = "#mem-summary, #table-render-time, [data-visual-nondeterministic]";

// The overflow probe reads every surface at the Full, Compact and Narrow tier edges and at the
// floor, which STYLE_GUIDELINES.md section 12 names as the widths nothing may overflow at.
const OVERFLOW_WIDTHS = [1440, 1199, 960, 720];

// A box may reach this far past its container before the probe reports it, which absorbs the
// subpixel rounding of fractional widths.
const OVERFLOW_TOLERANCE = 1;

// Subtrees the overflow probe skips, with the reason for each.
const OVERFLOW_IGNORED = [
    SKIPPED_SUBTREES,
    // The visual suite's own markers.
    "[data-visual-suite]",
    // A folder row's label paints over the empty cells after it in the media table.
    ".folder-cell-inner",
].join(", ");

// The surfaces `overflow --quick` reads, in the light theme only, which `npm run lint:css`
// runs in a few minutes. They hold the page shell, a settings page with a directory field,
// the dense dialogs and the pane layouts that overflowed before.
const OVERFLOW_QUICK_SURFACES = [
    "media-table", "task-monitor", "task-bulk-bar", "edit-tracks", "edit-subtitles", "edit-subtitles-step-clean",
    "edit-subtitles-step-edit", "edit-subtitles-step-edit-hidden",
    "column-builder", "settings-general", "settings-tags", "settings-backups",
];

// Containers that cut their content off by design, with the reason for each.
const OVERFLOW_CLIPS_ON_PURPOSE = [
    // Edit tracks' codec facts are one line of badges, and a track too narrow for them
    // clips the last ones rather than overlapping their text.
    ".et-spec",
    // The canvas grid's mirror holds the rows on screen as text for screen readers, in a
    // clipped box of one pixel.
    ".media-grid-mirror",
].join(", ");

/**
 * Resolves once the document has gone `quietMs` without a DOM mutation.
 *
 * A surface that fills in asynchronously re-renders after it first appears, and an
 * interaction or a capture made before then reads a state the next run may not.
 */
async function waitForStableDom(page, quietMs = 600) {
    await waitForHtmxQuiet(page);
    await page.evaluate((quiet) => new Promise((resolve) => {
        let last = Date.now();
        const observer = new MutationObserver(() => {
            last = Date.now();
        });
        observer.observe(document.documentElement, {subtree: true, childList: true, attributes: true, characterData: true});
        const deadline = Date.now() + 15_000;
        const check = () => {
            if (Date.now() - last >= quiet || Date.now() > deadline) {
                observer.disconnect();
                resolve();
                return;
            }
            setTimeout(check, 50);
        };
        check();
    }), quietMs);
}

/**
 * Brings the page to a state two runs share: the pointer parked, every digit shown as 0 so a
 * live count or reading keeps its width, the DOM quiet, and every animation and transition at
 * its end. A transition started by the theme switch is still running when the determinism
 * shim arrives, because a changed duration does not affect a transition in flight.
 */
async function settle(page) {
    const viewport = page.viewportSize();
    await page.mouse.move(viewport.width - 1, viewport.height - 1);
    await waitForStableDom(page);
    await page.evaluate(() => {
        const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
        for (let node = walker.nextNode(); node !== null; node = walker.nextNode()) {
            const parent = node.parentElement?.localName;
            if (parent !== "script" && parent !== "style" && /\d/u.test(node.nodeValue)) {
                node.nodeValue = node.nodeValue.replace(/\d/gu, "0");
            }
        }
        for (const animation of document.getAnimations()) {
            try {
                animation.finish();
            } catch {
                animation.cancel();
            }
        }
    });
}

async function openMedia(page, theme) {
    await preparePage(page, MEDIA_URL, theme);
    await waitForStableDom(page);
}

async function openBuilder(page, theme, method, argument) {
    await openMedia(page, theme);
    await waitForMediaUi(page, method);
    await page.evaluate(([name, value]) => window.mediaUi[name](value), [method, argument]);
    await waitForStableDom(page);
}

async function openEditSubtitles(page, theme, files = [9001, 9002]) {
    await openMedia(page, theme);
    const query = files.map((id) => `file_ids[]=${id}`).join("&");
    await page.evaluate((asked) => window.htmx.ajax("GET", `/partials/subtitles?${asked}`, {target: "#ctx-dialog-anchor", swap: "innerHTML"}), query);
    await page.locator("#ctx-dialog-anchor [data-action-change=\"subtitles.check-track\"]").first().waitFor({state: "attached"});
    await waitForStableDom(page);
}

/** The Edit step with the rows of the subtitle file beside the fixture's own video, at one size of the video. */
async function openCueEditor(page, theme, videoSize) {
    await openSubtitleStep(page, theme, "edit", [CUES_FILE_ID]);
    await page.locator("#ctx-dialog-anchor [data-edit-row]").first().waitFor();
    await page.locator(`#ctx-dialog-anchor [data-size="${videoSize}"]`).click();
    await waitForStableDom(page);
}

/** Edit Subtitles with the first subtitle checked and the step of `action` drawn. */
async function openSubtitleStep(page, theme, action, files) {
    await openEditSubtitles(page, theme, files);
    await page.evaluate(() => document.querySelector("#ctx-dialog-anchor [data-action-change=\"subtitles.check-track\"]").click());
    const button = page.locator(`#ctx-dialog-anchor .sm-action[data-subtitle-action="${action}"]:not([disabled])`);
    await button.waitFor({state: "attached"});
    await button.evaluate((element) => element.click());
    await page.locator("#ctx-dialog-anchor [data-step-slot=\"body\"] > *").first().waitFor({state: "attached"});
}

async function openTitleTagEditor(page, theme) {
    await openMedia(page, theme);
    await page.evaluate(() => window.htmx.ajax("GET", "/partials/title/9002/tags?edit=1", {target: "#title-tag-dialog-mount", swap: "innerHTML"}));
    await page.locator(".title-tag-dialog-backdrop").waitFor();
    await waitForStableDom(page);
}

// The settings pages whose own stylesheet has a rule below 1200px, plus General for the shell.
const NARROW_SETTINGS_PAGES = ["general", "connections", "tags", "security", "status", "events", "logs"];

/** Every surface the fingerprint opens, in a fixed order. Each returns once the surface is on screen. */
function surfaces() {
    const list = [
        {name: "login", open: (page, theme) => preparePage(page, "/login", theme)},
        {name: "media-table", narrow: true, open: openMedia},
        ...["favorites", "recent-paths", "tags", "task-results"].map((list) => ({
            name: `path-nav-${list}`,
            open: async (page, theme) => {
                await openMedia(page, theme);
                await page.locator(`#path-nav-${list}-btn`).click();
                await page.locator(`#path-nav-${list}-panel .jump-list-header`).waitFor();
                await waitForStableDom(page);
            },
        })),
        {
            name: "media-detail-panel",
            narrow: true,
            open: async (page, theme) => {
                await openMedia(page, theme);
                await waitForMediaUi(page, "openDetailForFile");
                // The grid draws its rows, so the first file comes from the block the server wrote.
                await page.evaluate(() => {
                    const block = JSON.parse(document.querySelector("script.media-grid-block")?.textContent || "{}");
                    const file = (block.rows || []).find((row) => row.kind === "file");
                    window.mediaUi.openDetailForFile(Number(file?.id));
                });
                await page.locator("#media-detail-panel").getByText("Aster Station").first().waitFor();
            },
        },
        {
            name: "library-stats-breakdown",
            open: async (page, theme) => {
                await openMedia(page, theme);
                await openCtxDialog(page, "/partials/library-stats/breakdown?dimension=video.codecs");
            },
        },
        {
            name: "memory-panel",
            open: async (page, theme) => {
                await openMedia(page, theme);
                await page.evaluate(() => document.getElementById("mem-toggle").click());
                await page.locator("#mem-panel .mem-total").waitFor({state: "attached"});
                // A bar's inline width is the live reading, so every bar is drawn at one fixed share.
                await page.evaluate(() => {
                    for (const element of document.querySelectorAll("#mem-panel [style*=\"width\"]")) {
                        element.style.width = "50%";
                    }
                });
            },
        },
        {
            name: "task-picker",
            narrow: true,
            open: async (page, theme) => {
                await preparePage(page, "/tasks", theme);
                await waitForMediaUi(page, "openTaskPicker");
                await page.evaluate(() => window.mediaUi.openTaskPicker());
                await page.locator("#task-picker-folders").waitFor();
            },
        },
        {
            name: "task-monitor",
            open: async (page, theme) => {
                await preparePage(page, "/tasks", theme);
                await page.evaluate(() => window.htmx.ajax("GET", "/partials/task-monitor/9100", {target: "#task-log-modal-anchor", swap: "innerHTML"}));
                await page.locator("#task-log-modal-anchor .task-monitor-row").first().waitFor();
            },
        },
        {
            // The Tasks bulk bar at its widest, with the three status overrides an unfinished
            // run shows. The fixture holds no unfinished run, so the overrides are shown by hand.
            name: "task-bulk-bar",
            narrow: true,
            open: async (page, theme) => {
                await preparePage(page, "/tasks", theme);
                await page.locator("#td-bulk-bar").waitFor({state: "attached"});
                await page.evaluate(() => {
                    const bar = document.getElementById("td-bulk-bar");
                    bar.hidden = false;
                    document.getElementById("td-bulk-count-num").textContent = "1,000";
                    for (const button of bar.querySelectorAll("[data-action='dashboard.bulk-status']")) {
                        button.hidden = false;
                    }
                });
            },
        },
        {name: "staged-files", narrow: true, open: (page, theme) => preparePage(page, "/staged", theme)},
        {
            name: "bulk-rename",
            open: async (page, theme) => {
                await openMedia(page, theme);
                await openCtxDialog(page, "/partials/ctx-dialog/bulk-rename?file_ids[]=9003&file_ids[]=9004");
                await page.locator("#ctx-dialog-anchor").evaluate((anchor) => anchor.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true})));
                await page.locator("#bulk-rename-list .br-row").first().waitFor();
            },
        },
        {
            name: "edit-tracks",
            open: async (page, theme) => {
                await openMedia(page, theme);
                await openCtxDialog(page, "/partials/ctx-dialog/edit-tracks?file_ids[]=9001&file_ids[]=9002");
                await page.locator("#edit-tracks-root .et-track").first().waitFor();
            },
        },
        {name: "edit-subtitles", open: openEditSubtitles},
        {name: "edit-subtitles-step-name", open: (page, theme) => openSubtitleStep(page, theme, "name")},
        {name: "edit-subtitles-step-clean", open: (page, theme) => openSubtitleStep(page, theme, "clean")},
        {name: "edit-subtitles-step-edit", open: (page, theme) => openCueEditor(page, theme, "small")},
        {name: "edit-subtitles-step-edit-hidden", open: (page, theme) => openCueEditor(page, theme, "hidden")},
        {name: "filter-builder", open: (page, theme) => openBuilder(page, theme, "openFilterBuilder", "9004")},
        {name: "column-builder", open: (page, theme) => openBuilder(page, theme, "openColumnBuilder", "9001")},
        {name: "style-builder", open: (page, theme) => openBuilder(page, theme, "openStyleBuilder", "9006")},
        {name: "track-preset-builder", open: (page, theme) => openBuilder(page, theme, "openTrackPresetBuilder", 9001)},
        {
            name: "style-builder-icon-picker",
            open: async (page, theme) => {
                await openBuilder(page, theme, "openStyleBuilder", "9006");
                await page.locator(".style-builder-icon-trigger").first().click();
                await page.locator(".icon-picker-panel:not([hidden])").waitFor();
            },
        },
        {
            name: "favorite-path-icon-picker",
            open: async (page, theme) => {
                await openMedia(page, theme);
                await page.locator("#path-nav-favorites-btn").click();
                await page.locator("[data-path-list-action=\"add\"]").first().click();
                await page.locator("[data-path-list-icon-more]").click();
                await page.locator(".icon-picker-panel:not([hidden])").waitFor();
            },
        },
        {
            name: "title-tag-editor",
            open: openTitleTagEditor,
        },
        {
            name: "title-tag-icon-picker",
            open: async (page, theme) => {
                await openTitleTagEditor(page, theme);
                await page.locator(".title-tag-dialog-backdrop [data-ttag-new-tag]").click();
                await page.locator("#ttag-icon-more").click();
                await page.locator(".icon-picker-panel:not([hidden])").waitFor();
            },
        },
        {
            name: "settings-tags-new-tag",
            open: async (page, theme) => {
                await preparePage(page, "/settings/tags", theme);
                await page.locator(".ttag-tool-spacer + .btn--primary").first().click();
                await page.locator("#ctx-dialog-anchor .modal-backdrop").first().waitFor();
            },
        },
        {
            // The fixture seeds no connection row, so the sync dialog renders its error state.
            name: "tag-sync-dialog-error",
            open: async (page, theme) => {
                await preparePage(page, "/settings/tags", theme);
                await openCtxDialog(page, "/partials/tags/sync/1");
            },
        },
    ];

    for (const settingsPage of settingsPagesFromSidebar()) {
        const options = SETTINGS_PAGE_OPTIONS[settingsPage.slug] ?? {};
        list.push({
            name: `settings-${settingsPage.slug}`,
            narrow: NARROW_SETTINGS_PAGES.includes(settingsPage.slug),
            open: async (page, theme) => {
                await preparePage(page, settingsPage.route + (options.query ?? ""), theme);
                for (const {selector, notText} of options.swapped ?? []) {
                    await page.waitForFunction(
                        ([target, text]) => !(document.querySelector(target)?.textContent ?? "").includes(text),
                        [selector, notText],
                        {polling: 50, timeout: 20_000},
                    );
                }
            },
        });
    }

    return list;
}

/**
 * Runs in the page and installs `window.__fingerprint`, whose methods read the page. The rest
 * read keeps each element's style id, so a state read records only the styles the state changed.
 */
function installPageAgent({skippedSubtrees, states, smallParent}) {
    const statePattern = new RegExp(`:(?:${states.join("|")})(?![\\w(-])`, "u");
    let properties = [];
    let restIds = new WeakMap();
    let restSignatures = new Map();
    let targets = [];

    const keyOf = (element) => {
        const parts = [];
        for (let node = element; node !== null && node.nodeType === 1; node = node.parentElement) {
            const parent = node.parentElement;
            const index = parent === null ? 0 : Array.prototype.indexOf.call(parent.children, node);
            parts.unshift(`${node.localName}:${index}`);
        }

        return parts.join(">");
    };

    const elementAt = (key) => {
        let node = null;
        for (const part of key.split(">")) {
            const separator = part.lastIndexOf(":");
            const candidate = node === null ? document.documentElement : node.children[Number(part.slice(separator + 1))];
            if (candidate === undefined || candidate.localName !== part.slice(0, separator)) {
                return null;
            }
            node = candidate;
        }

        return node;
    };

    const isSkipped = (element) => element.closest(`${skippedSubtrees}, head, [data-visual-suite]`) !== null;
    const hasContent = (style) => !["none", "normal"].includes(style.getPropertyValue("content"));

    const newTable = () => {
        const signatures = new Map();
        const styles = [];
        const elements = {};
        const record = (key, values, signature) => {
            let id = signatures.get(signature);
            if (id === undefined) {
                id = styles.length;
                styles.push(values);
                signatures.set(signature, id);
            }
            elements[key] = id;

            return id;
        };

        return {signatures, styles, elements, record};
    };

    const finishAnimations = () => {
        for (const animation of document.getAnimations()) {
            try {
                animation.finish();
            } catch {
                animation.cancel();
            }
        }
    };

    const read = (style) => {
        const values = properties.map((property) => style.getPropertyValue(property));

        return {values, signature: values.join("\u0000")};
    };

    const collectStateSelectors = (rules, found) => {
        for (const rule of rules) {
            const media = rule.media?.mediaText;
            if (media !== undefined && media !== "" && !window.matchMedia(media).matches) {
                continue;
            }
            if (rule instanceof CSSStyleRule && statePattern.test(rule.selectorText)) {
                found.add(rule.selectorText);
            }
            const nested = rule instanceof CSSImportRule ? rule.styleSheet?.cssRules : rule.cssRules;
            if (nested) {
                collectStateSelectors(nested, found);
            }
        }

        return found;
    };

    window.__fingerprint = {
        readRest() {
            const first = getComputedStyle(document.documentElement);
            properties = Array.from({length: first.length}, (_, index) => first[index]);
            restIds = new WeakMap();
            const table = newTable();
            const classes = {};
            const skipped = new Set(document.querySelectorAll(skippedSubtrees));
            const walk = (element) => {
                if (skipped.has(element) || element.localName === "head" || element.dataset?.visualSuite !== undefined) {
                    return;
                }
                const key = keyOf(element);
                const self = read(getComputedStyle(element));
                const ids = {self: table.record(key, self.values, self.signature)};
                if (element.classList.length > 0) {
                    classes[key] = element.className.baseVal ?? element.className;
                }
                for (const pseudo of ["::before", "::after"]) {
                    const style = getComputedStyle(element, pseudo);
                    if (hasContent(style)) {
                        const pseudoRead = read(style);
                        ids[pseudo] = table.record(`${key}${pseudo}`, pseudoRead.values, pseudoRead.signature);
                    }
                }
                restIds.set(element, ids);
                for (const child of element.children) {
                    walk(child);
                }
            };
            walk(document.documentElement);
            restSignatures = table.signatures;

            return JSON.stringify({properties, styles: table.styles, elements: table.elements, classes});
        },

        stateSelectors() {
            const found = new Set();
            for (const sheet of document.styleSheets) {
                try {
                    collectStateSelectors(sheet.cssRules, found);
                } catch {
                    // A cross-origin sheet has no readable rules.
                }
            }

            return [...found];
        },

        pickTargets(derived, perRule) {
            const picked = new Set();
            for (const {anchor, relative, state} of derived) {
                let candidates;
                try {
                    const anchors = [...document.querySelectorAll(anchor)];
                    candidates = relative === null ? anchors : anchors.flatMap((element) => [...element.querySelectorAll(`:scope ${relative}`)]);
                } catch {
                    continue;
                }
                let taken = 0;
                for (const element of candidates) {
                    if (taken === perRule) {
                        break;
                    }
                    if (!isSkipped(element) && element.getClientRects().length > 0) {
                        picked.add(`${keyOf(element)}|${state}`);
                        taken += 1;
                    }
                }
            }

            return [...picked].sort();
        },

        useTargets(keys) {
            targets = keys.map((key) => elementAt(key.slice(0, key.lastIndexOf("|"))));

            return targets.map((element) => element !== null);
        },

        target(index) {
            return targets[index];
        },

        // The scope is the target's ancestors and its parent's subtree, which holds what a
        // descendant, sibling or `:has()` combinator reaches. Under a parent with many
        // children, only the siblings themselves are read, not their subtrees.
        readState(index) {
            // A page the zero-duration shim does not reach, such as the login page, starts a
            // transition when the state is forced, and its end state is the one to compare.
            finishAnimations();
            const target = targets[index];
            const parent = target.parentElement;
            const scope = new Set();
            for (let node = parent; node !== null; node = node.parentElement) {
                scope.add(node);
            }
            if (parent !== null && parent.children.length <= smallParent) {
                parent.querySelectorAll("*").forEach((element) => scope.add(element));
            } else {
                scope.add(target);
                target.querySelectorAll("*").forEach((element) => scope.add(element));
                for (const sibling of parent?.children ?? []) {
                    scope.add(sibling);
                }
            }

            const table = newTable();
            const changed = (signature, restId) => restId === undefined || restSignatures.get(signature) !== restId;
            for (const element of scope) {
                if (isSkipped(element)) {
                    continue;
                }
                const key = keyOf(element);
                const ids = restIds.get(element) ?? {};
                const self = read(getComputedStyle(element));
                if (changed(self.signature, ids.self)) {
                    table.record(key, self.values, self.signature);
                }
                for (const pseudo of ["::before", "::after"]) {
                    const style = getComputedStyle(element, pseudo);
                    if (!hasContent(style) && ids[pseudo] === undefined) {
                        continue;
                    }
                    const pseudoRead = read(style);
                    if (changed(pseudoRead.signature, ids[pseudo])) {
                        table.record(`${key}${pseudo}`, pseudoRead.values, pseudoRead.signature);
                    }
                }
            }

            return JSON.stringify({properties, styles: table.styles, elements: table.elements});
        },
    };
}

/** Adds a read's styles to the fingerprint's shared table and maps its element keys to them. */
function mergeRead(fingerprint, styleIds, read) {
    if (fingerprint.properties.length === 0) {
        fingerprint.properties = read.properties;
    }
    const remap = read.styles.map((values) => {
        const byName = new Map(read.properties.map((property, index) => [property, values[index]]));
        const ordered = fingerprint.properties.map((property) => byName.get(property) ?? "");
        const signature = ordered.join("\u0000");
        let id = styleIds.get(signature);
        if (id === undefined) {
            id = fingerprint.styles.length;
            fingerprint.styles.push(ordered);
            styleIds.set(signature, id);
        }

        return id;
    });

    return Object.fromEntries(Object.entries(read.elements).map(([element, id]) => [element, remap[id]]));
}

/** Forces each target's state through CDP and returns what each state changed, by target. */
async function readStates(page, cdp, targetKeys) {
    const resolved = await page.evaluate((keys) => window.__fingerprint.useTargets(keys), targetKeys);
    // An enabled CSS domain makes every computed style read several times slower, so it is on
    // only while states are forced.
    await cdp.send("DOM.enable");
    await cdp.send("CSS.enable");
    await cdp.send("DOM.getDocument", {depth: 0});
    const reads = {};
    try {
        for (const [index, key] of targetKeys.entries()) {
            if (!resolved[index]) {
                continue;
            }
            const {result} = await cdp.send("Runtime.evaluate", {expression: `window.__fingerprint.target(${index})`});
            const {nodeId} = await cdp.send("DOM.requestNode", {objectId: result.objectId});
            await cdp.send("CSS.forcePseudoState", {nodeId, forcedPseudoClasses: [key.slice(key.lastIndexOf("|") + 1)]});
            try {
                reads[key] = JSON.parse(await page.evaluate((position) => window.__fingerprint.readState(position), index));
            } finally {
                await cdp.send("CSS.forcePseudoState", {nodeId, forcedPseudoClasses: []});
            }
        }
    } finally {
        await cdp.send("CSS.disable");
        await cdp.send("DOM.disable");
    }

    return reads;
}

function waitForServer(timeoutMs) {
    const deadline = Date.now() + timeoutMs;

    return new Promise((resolve, reject) => {
        const attempt = async () => {
            try {
                const response = await fetch(`${BASE_URL}/settings/general`);
                if (response.ok) {
                    resolve();
                    return;
                }
            } catch {
                // Not listening yet.
            }
            if (Date.now() > deadline) {
                reject(new Error(`The fixture server did not answer ${BASE_URL} within ${timeoutMs / 1000} s.`));
                return;
            }
            setTimeout(attempt, 250);
        };
        attempt();
    });
}

async function startFixtureServer() {
    // A server already on the port may serve another tree, and its answers would pass for this one's.
    const occupied = await fetch(`${BASE_URL}/`).then(() => true, () => false);
    if (occupied) {
        throw new Error(`Port ${visualPort} already answers. Stop that server, or set VISUAL_PORT to a free port.`);
    }
    // One server here, so prepare only slot 0 rather than one slot per suite worker.
    const prepared = spawnSync(process.execPath, [path.join(rootDir, "tests", "Visual", "prepare.mjs")], {
        cwd: rootDir,
        stdio: "inherit",
        env: {...process.env, VISUAL_WORKERS: "1"},
    });
    if (prepared.status !== 0) {
        throw new Error("Preparing the visual fixture failed.");
    }

    // The fixture server seeds its database as it starts, so the path lists wait for its answer.
    return startedServer({
        start: () => spawn(process.execPath, [path.join(rootDir, "tests", "Visual", "fixture-server.mjs")], {
            cwd: rootDir,
            stdio: ["ignore", "ignore", "inherit"],
            env: {
                ...process.env,
                TABULARR_DATA_DIR: visualFixtureDir,
                TABULARR_DB_PATH: visualDatabase,
                VISUAL_PORT: String(visualPort),
                APP_DISABLE_BACKGROUND_RUNNER: "1",
            },
        }),
        answers: () => waitForServer(120_000),
        then: seedSurfaces,
        stop: stopProcessTree,
    });
}

/** The fixture's video that is a real file, which a subtitle file can stand beside, as `VisualFixtureSeed` names it. */
const CUES_FILE_ID = 9003;
const LIBRARY_FOLDER = "media/Series/ANIME";
const CUES_FILE = `${LIBRARY_FOLDER}/Aster Station/Season 01/Aster Station - S01E03.en.srt`;

/**
 * Writes what the surfaces read and the fixture leaves out: a subtitle file to edit, in a folder of the
 * library so it may be read, and the favorite and recent folders, so their lists have rows.
 */
function seedSurfaces() {
    seedDatabase();
    // The third cue overlaps the fourth, so the step shows its warning and a row's sign.
    const time = (seconds) => new Date(seconds * 1000).toISOString().slice(11, 23).replace(".", ",");
    const cues = Array.from({length: 40}, (_, index) => {
        const start = index * 3 + 1;
        return `${index + 1}\n${time(start)} --> ${time(index === 2 ? start + 3.5 : start + 2)}\nThe station answers call ${index + 1}.\nNobody speaks.\n`;
    });
    fs.writeFileSync(path.join(visualFixtureDir, CUES_FILE), cues.join("\n"));
}

function seedDatabase() {
    const seeded = spawnSync("php", ["-r", `
        $db = new SQLite3($argv[1], SQLITE3_OPEN_READWRITE);
        $db->enableExceptions(true);
        $db->busyTimeout(10000);
        $stmt = $db->prepare('INSERT INTO app_settings (setting_key, setting_value, created_at, updated_at) VALUES (:key, :value, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP) ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value');
        foreach ([
            'path_nav_favorites' => [['id' => '1', 'path' => '/media/Movies', 'label' => 'Movies', 'icon' => 'fa-film', 'group' => 'Library'], ['id' => '2', 'path' => '/media/TV', 'label' => 'TV', 'icon' => 'fa-tv', 'group' => '']],
            'path_nav_recent_paths' => [['path' => '/media/Movies', 'at' => 1], ['path' => '/media/TV', 'at' => 1]],
        ] as $key => $value) {
            $stmt->bindValue(':key', $key, SQLITE3_TEXT);
            $stmt->bindValue(':value', json_encode($value), SQLITE3_TEXT);
            $stmt->execute();
            $stmt->reset();
        }
        $folder = $db->prepare("INSERT INTO library_paths (library_id, path, media_type, title_depth, position) VALUES (900, :path, 'series', 1, 1)");
        $folder->bindValue(':path', $argv[2], SQLITE3_TEXT);
        $folder->execute();
    `, visualDatabase, path.join(visualFixtureDir, LIBRARY_FOLDER).replaceAll("\\", "/")], {cwd: rootDir, stdio: "inherit"});
    if (seeded.status !== 0) {
        throw new Error("Seeding the rows the surfaces read failed.");
    }
}

function stopProcessTree(child) {
    if (child.exitCode !== null) {
        return;
    }
    if (process.platform === "win32") {
        spawnSync("taskkill", ["/pid", String(child.pid), "/T", "/F"], {stdio: "ignore"});
    } else {
        child.kill();
    }
}

/** Reads one surface at one width: the rest styles, then each state target's changes. */
async function readSurface(page, cdp, fingerprint, styleIds, recordedTargets) {
    await settle(page);
    const rest = JSON.parse(await page.evaluate(() => window.__fingerprint.readRest()));
    let targets = recordedTargets;
    if (targets === null) {
        const selectors = await page.evaluate(() => window.__fingerprint.stateSelectors());
        const derived = selectors.flatMap((selector) => stateTargetsOf(selector));
        targets = await page.evaluate(([list, perRule]) => window.__fingerprint.pickTargets(list, perRule), [derived, TARGETS_PER_RULE]);
    }
    const reads = await readStates(page, cdp, targets);
    const states = {};
    for (const [target, read] of Object.entries(reads)) {
        const changed = mergeRead(fingerprint, styleIds, read);
        if (Object.keys(changed).length > 0) {
            states[target] = changed;
        }
    }

    return {elements: mergeRead(fingerprint, styleIds, rest), classes: rest.classes, targets, states};
}

async function openSurface(context, surface, theme) {
    let page = await context.newPage();
    // A navigation to /media occasionally never settles on `php -S`, so a surface gets three
    // attempts, each on a fresh page.
    for (let attempt = 1; ; attempt += 1) {
        try {
            await surface.open(page, theme);
            return page;
        } catch (error) {
            await page.close();
            if (attempt === OPEN_ATTEMPTS) {
                throw error;
            }
            page = await context.newPage();
        }
    }
}

function widthsOf(surface, widths) {
    if (widths !== null) {
        return widths;
    }

    return surface.narrow === true ? [VIEWPORT.width, ...NARROW_WIDTHS] : [VIEWPORT.width];
}

async function capture(outFile, {surfaceFilter, themes, widths, targetsFrom}) {
    const selected = surfaces().filter((surface) => surfaceFilter === null || surfaceFilter.includes(surface.name));
    const recorded = targetsFrom === null ? {} : JSON.parse(fs.readFileSync(targetsFrom, "utf8")).surfaces;
    const server = await startFixtureServer();
    const fingerprint = {version: FORMAT_VERSION, properties: [], styles: [], surfaces: {}, failed: {}};
    const styleIds = new Map();
    let browser;

    try {
        browser = await chromium.launch({channel: process.env.VISUAL_BROWSER_CHANNEL || "chrome"});

        for (const theme of themes) {
            const context = await browser.newContext({
                baseURL: BASE_URL,
                viewport: VIEWPORT,
                colorScheme: theme === "dark" ? "dark" : "light",
                locale: "en-US",
                timezoneId: "UTC",
                reducedMotion: "reduce",
                serviceWorkers: "block",
            });
            for (const surface of selected) {
                const keys = widthsOf(surface, widths).map((width) => ({width, key: `${theme}/${width}/${surface.name}`}));
                let page = null;
                try {
                    page = await openSurface(context, surface, theme);
                    await addNoncedStyle(page, STABLE_STYLE);
                    await page.evaluate(installPageAgent, {skippedSubtrees: SKIPPED_SUBTREES, states: STATES, smallParent: SMALL_PARENT});
                    const cdp = await context.newCDPSession(page);
                    for (const {width, key} of keys) {
                        const started = Date.now();
                        try {
                            if (page.viewportSize().width !== width) {
                                await page.setViewportSize({width, height: VIEWPORT.height});
                            }
                            const read = await readSurface(page, cdp, fingerprint, styleIds, recorded[key]?.targets ?? null);
                            fingerprint.surfaces[key] = read;
                            const seconds = ((Date.now() - started) / 1000).toFixed(1);
                            process.stdout.write(`captured ${key}: ${Object.keys(read.elements).length} elements, `
                                + `${read.targets.length} state targets, ${Object.keys(read.states).length} with a change, ${seconds} s\n`);
                        } catch (error) {
                            fingerprint.failed[key] = String(error.message ?? error).split("\n")[0];
                            process.stdout.write(`FAILED ${key}: ${fingerprint.failed[key]}\n`);
                        }
                    }
                } catch (error) {
                    for (const {key} of keys) {
                        fingerprint.failed[key] = String(error.message ?? error).split("\n")[0];
                        process.stdout.write(`FAILED ${key}: ${fingerprint.failed[key]}\n`);
                    }
                } finally {
                    await page?.close();
                }
            }
            await context.close();
        }
    } finally {
        await browser?.close();
        stopProcessTree(server);
    }

    fs.mkdirSync(path.dirname(path.resolve(outFile)), {recursive: true});
    fs.writeFileSync(outFile, JSON.stringify(fingerprint));
    const count = Object.keys(fingerprint.surfaces).length;
    process.stdout.write(`Wrote ${count} surfaces and ${fingerprint.styles.length} distinct styles to ${outFile}.\n`);

    return Object.keys(fingerprint.failed).length === 0 ? 0 : 1;
}

/**
 * Writes a screenshot of each surface at each width, as `<theme>-<width>-<surface>.png`, for a
 * before and after comparison page. It reads the tree it runs from, so a before set comes from
 * a checkout of the branch point.
 */
async function shots(outDir, {surfaceFilter, themes, widths}) {
    const selected = surfaces().filter((surface) => surfaceFilter === null || surfaceFilter.includes(surface.name));
    const server = await startFixtureServer();
    let browser;
    let failed = 0;
    fs.mkdirSync(outDir, {recursive: true});

    try {
        browser = await chromium.launch({channel: process.env.VISUAL_BROWSER_CHANNEL || "chrome"});
        for (const theme of themes) {
            const context = await browser.newContext({
                baseURL: BASE_URL,
                viewport: VIEWPORT,
                colorScheme: theme === "dark" ? "dark" : "light",
                locale: "en-US",
                timezoneId: "UTC",
                reducedMotion: "reduce",
                serviceWorkers: "block",
            });
            for (const surface of selected) {
                let page = null;
                try {
                    page = await openSurface(context, surface, theme);
                    await addNoncedStyle(page, STABLE_STYLE);
                    for (const width of widthsOf(surface, widths)) {
                        if (page.viewportSize().width !== width) {
                            await page.setViewportSize({width, height: VIEWPORT.height});
                        }
                        await settle(page);
                        const file = path.join(outDir, `${theme}-${width}-${surface.name}.png`);
                        await page.screenshot({path: file});
                        process.stdout.write(`wrote ${file}\n`);
                    }
                } catch (error) {
                    failed += 1;
                    process.stdout.write(`FAILED ${theme}/${surface.name}: ${String(error.message ?? error).split("\n")[0]}\n`);
                } finally {
                    await page?.close();
                }
            }
            await context.close();
        }
    } finally {
        await browser?.close();
        stopProcessTree(server);
    }

    return failed === 0 ? 0 : 1;
}

/** Opens each surface at each width and reports every element that reaches past its container. */
async function overflow({surfaceFilter, themes, widths, jsonFile}) {
    const selected = surfaces().filter((surface) => surfaceFilter === null || surfaceFilter.includes(surface.name));
    const server = await startFixtureServer();
    const report = {findings: {}, failed: {}};
    let browser;

    try {
        browser = await chromium.launch({channel: process.env.VISUAL_BROWSER_CHANNEL || "chrome"});
        for (const theme of themes) {
            const context = await browser.newContext({
                baseURL: BASE_URL,
                viewport: VIEWPORT,
                colorScheme: theme === "dark" ? "dark" : "light",
                locale: "en-US",
                timezoneId: "UTC",
                reducedMotion: "reduce",
                serviceWorkers: "block",
            });
            for (const surface of selected) {
                let page = null;
                try {
                    page = await openSurface(context, surface, theme);
                    await addNoncedStyle(page, STABLE_STYLE);
                    for (const width of widths ?? OVERFLOW_WIDTHS) {
                        const key = `${theme}/${width}/${surface.name}`;
                        try {
                            await page.setViewportSize({width, height: VIEWPORT.height});
                            await settle(page);
                            const found = await page.evaluate(findOverflows, {ignore: OVERFLOW_IGNORED, clipsOnPurpose: OVERFLOW_CLIPS_ON_PURPOSE, tolerance: OVERFLOW_TOLERANCE});
                            if (found.length > 0) {
                                report.findings[key] = found;
                            }
                            process.stdout.write(`${key}: ${found.length === 0 ? "nothing overflows" : `${found.length} overflowing`}\n`);
                            for (const item of found) {
                                process.stdout.write(`  ${item.element} past ${item.container} in ${item.axis} by ${item.by}px\n      ${item.path}\n`);
                            }
                        } catch (error) {
                            report.failed[key] = String(error.message ?? error).split("\n")[0];
                            process.stdout.write(`FAILED ${key}: ${report.failed[key]}\n`);
                        }
                    }
                } catch (error) {
                    report.failed[`${theme}/${surface.name}`] = String(error.message ?? error).split("\n")[0];
                    process.stdout.write(`FAILED ${theme}/${surface.name}: ${report.failed[`${theme}/${surface.name}`]}\n`);
                } finally {
                    await page?.close();
                }
            }
            await context.close();
        }
    } finally {
        await browser?.close();
        stopProcessTree(server);
    }

    if (jsonFile !== null) {
        fs.mkdirSync(path.dirname(path.resolve(jsonFile)), {recursive: true});
        fs.writeFileSync(jsonFile, JSON.stringify(report, null, 1));
    }
    const count = Object.values(report.findings).reduce((total, list) => total + list.length, 0);
    const failed = Object.keys(report.failed).length;
    process.stdout.write(`${count} overflowing elements on ${Object.keys(report.findings).length} surface widths`
        + `${failed === 0 ? "" : `, ${failed} not read`}.\n`);

    return count === 0 && failed === 0 ? 0 : 1;
}

function diff(beforeFile, afterFile, prefixes) {
    const before = JSON.parse(fs.readFileSync(beforeFile, "utf8"));
    const after = JSON.parse(fs.readFileSync(afterFile, "utf8"));
    const result = compareFingerprints(before, after, prefixes);
    process.stdout.write(result.lines.map((line) => `${line}\n`).join(""));
    process.stdout.write(`${result.surfaces} surfaces and ${result.states} state targets compared: `
        + `${result.unexpected} unexpected and ${result.expected} expected element changes.\n`);
    if (result.incomparable) {
        return 2;
    }

    return result.unexpected === 0 ? 0 : 1;
}

function option(argv, name) {
    const found = argv.find((argument) => argument.startsWith(`--${name}=`));

    return found === undefined ? null : found.slice(name.length + 3).split(",").map((value) => value.trim()).filter(Boolean);
}

async function main(argv) {
    const [command, ...rest] = argv;
    const positional = rest.filter((argument) => !argument.startsWith("--"));

    if (command === "list") {
        const narrow = NARROW_WIDTHS.join(" and ");
        process.stdout.write(surfaces().map((surface) => `${surface.name}${surface.narrow === true ? `, also at ${narrow}` : ""}\n`).join(""));
        return 0;
    }
    if (command === "capture" && positional.length === 1) {
        const widths = option(rest, "width")?.map(Number) ?? null;
        if (widths !== null && widths.some((width) => !Number.isInteger(width) || width < 320)) {
            process.stderr.write("--width takes whole pixel widths, as --width=1440,960,720.\n");
            return 2;
        }
        return capture(positional[0], {
            surfaceFilter: option(rest, "surface"),
            themes: option(rest, "theme") ?? THEMES,
            widths,
            targetsFrom: option(rest, "targets-from")?.[0] ?? null,
        });
    }
    if (command === "overflow" && positional.length === 0) {
        const widths = option(rest, "width")?.map(Number) ?? null;
        if (widths !== null && widths.some((width) => !Number.isInteger(width) || width < 320)) {
            process.stderr.write("--width takes whole pixel widths, as --width=1440,720.\n");
            return 2;
        }
        const quick = rest.includes("--quick");
        return overflow({
            surfaceFilter: option(rest, "surface") ?? (quick ? OVERFLOW_QUICK_SURFACES : null),
            themes: option(rest, "theme") ?? (quick ? ["light"] : THEMES),
            widths,
            jsonFile: option(rest, "json")?.[0] ?? null,
        });
    }
    if (command === "shots" && positional.length === 1) {
        const widths = option(rest, "width")?.map(Number) ?? null;
        return shots(positional[0], {
            surfaceFilter: option(rest, "surface"),
            themes: option(rest, "theme") ?? THEMES,
            widths,
        });
    }
    if (command === "diff" && positional.length === 2) {
        return diff(positional[0], positional[1], option(rest, "class") ?? []);
    }

    process.stderr.write("Usage: node tools/css-style-fingerprint.mjs capture <out.json> [--width=a,b] [--targets-from=<json>]"
        + " | diff <before.json> <after.json> [--class=a,b] | overflow [--surface=a,b] [--json=<out.json>]"
        + " | shots <dir> [--surface=a,b] [--theme=a] [--width=a,b] | list\n");
    return 2;
}

const isCli = process.argv[1] !== undefined
    && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);

if (isCli) {
    process.exitCode = await main(process.argv.slice(2));
}
