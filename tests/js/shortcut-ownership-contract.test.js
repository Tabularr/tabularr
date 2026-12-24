/**
 * Source contract: app/shortcuts is the one authority for keyboard shortcuts.
 *
 * The server's catalog, `App\Web\Config\KeyboardShortcut`, and the handlers registered with
 * `registerShortcut()` name the same command ids, so every key on Settings → Keyboard runs
 * something and every handler is reachable from a key. A new page-wide `keydown` listener
 * fails the build, because a shortcut heard there cannot be rebound. The listeners below
 * each answer keys on their own elements and are allowed with their reason.
 *
 * The behavior is covered by shortcuts.test.js.
 */

import {describe, expect, it} from "vitest";
import {readFileSync, readdirSync} from "node:fs";
import {extname, join, relative} from "node:path";

const ROOT = process.cwd();
const JS_ROOT = "web/assets/js/app";
const CATALOG = "src/Web/Config/KeyboardShortcut.php";

/** The page-wide `keydown` listeners that are not shortcuts, by file, with why each is one. */
const PAGE_WIDE_LISTENERS = {
    "escape-layers.js": "The Escape authority.",
    "shortcuts.js": "The shortcut authority.",
    "date-field.js": "Arrow keys and Enter in a date field's own text box and its open calendar or list of times.",
    "default-apps.js": "Alt with an arrow on a Default Apps rank handle.",
    "modal-focus.js": "Tab, which stays inside the topmost dialog.",
    "jump-list.js": "Keys in a jump list's own search box and rows.",
    "path-lists.js": "Enter in a path list's own add field.",
    "settings-title-tags-sync.js": "Enter in the title tag sync forms' own fields.",
    "preset-merge.js": "Alt with an arrow on a Merge Presets order handle.",
    "subtitle-step-cue-list.js": "When a person last pressed a key that scrolls, so the Edit step's cue list stops following the video. It runs no command and stops no key.",
    "subtitle-step-edit.js": "Enter in the Edit step's own find and shift fields, and Ctrl+Z and Ctrl+Y outside a text box while the Edit step is open.",
    "subtitle-step-options.js": "Enter in a step's own preset name field.",
    "subtitle-step-spelling.js": "Enter in the text of a cue in the Spelling step, and Ctrl+Z and Ctrl+Y while that step is open.",
    "subtitle-step-speech.js": "Arrow keys, Home, End, Enter, and Space on a Sync to Audio strip row that has the focus.",
    "subtitle-tree.js": "Keys in the subtitle tree's row menu while it is open.",
    "title-tag-panel.js": "Enter and Space on a title tag chip.",
    "tooltip.js": "Which key moved the focus, and typing, which closes a text field's hover.",
    "track-editor-issues.js": "Enter and Space on an Edit Tracks issue entry.",
    "track-editor-selector.js": "Keys inside the Edit Tracks selector strip.",
    "track-editor.js": "Space on an Edit Tracks track checkbox, to mark a manual edit.",
    "track-preset-rank.js": "Alt with an arrow on a Tracks Preset Builder rank handle.",
};

/** A listener added to the document or the window. */
const PAGE_WIDE_KEYDOWN = /\b(?:document|doc|window|view)\.addEventListener\(\s*["']keydown["']/g;

/** A handler registration and the command id it names. */
const REGISTRATION = /registerShortcut\(\s*["']([^"']+)["']/g;

/**
 * Collects JavaScript sources below a directory.
 *
 * @param {string} directory
 * @returns {string[]}
 */
function sourceFiles(directory) {
    return readdirSync(directory, {withFileTypes: true}).flatMap((entry) => {
        const path = join(directory, entry.name);
        if (entry.isDirectory()) {
            return sourceFiles(path);
        }
        return extname(entry.name) === ".js" ? [path] : [];
    });
}

const sources = sourceFiles(join(ROOT, JS_ROOT)).map((path) => ({
    name: relative(join(ROOT, JS_ROOT), path).replace(/\\/g, "/"),
    source: readFileSync(path, "utf8"),
}));

/** The command ids the catalog declares. */
function catalogIds() {
    const php = readFileSync(join(ROOT, CATALOG), "utf8");
    return Array.from(php.matchAll(/case \w+ = '([^']+)';/g), (match) => match[1]).sort();
}

/** The command ids some module registers a handler for. */
function registeredIds() {
    const ids = new Set();
    sources.forEach(({source}) => {
        for (const match of source.matchAll(REGISTRATION)) {
            ids.add(match[1]);
        }
    });
    return Array.from(ids).sort();
}

describe("shortcut ownership", () => {
    it("reads the catalog", () => {
        expect(catalogIds().length).toBeGreaterThan(0);
    });

    it("registers a handler for every command in the catalog, and for nothing else", () => {
        expect(registeredIds()).toEqual(catalogIds());
    });

    it("adds no page-wide keydown listener outside the allowlist", () => {
        const found = sources
            .filter(({source}) => source.match(PAGE_WIDE_KEYDOWN) !== null)
            .map(({name}) => name)
            .filter((name) => !(name in PAGE_WIDE_LISTENERS));

        expect(found, "Register a shortcut with app/shortcuts, or add the file to the allowlist with its reason.").toEqual([]);
    });

    it("keeps the allowlist to files that still listen", () => {
        const listening = new Set(sources
            .filter(({source}) => source.match(PAGE_WIDE_KEYDOWN) !== null)
            .map(({name}) => name));

        expect(Object.keys(PAGE_WIDE_LISTENERS).filter((name) => !listening.has(name))).toEqual([]);
    });
});
