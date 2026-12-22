/**
 * The list of settings pages the visual suite must photograph, read from the app instead of
 * restated here.
 *
 * This mirrors what Tests\Unit\Web\Security\RouteAuthCoverageTest does for the routing table,
 * and for the same reason: the settings section has needed five separate layout-repair passes,
 * and a hand-copied page list would quietly stop covering whichever page was added last. The
 * page that nobody remembered to add is exactly the page that breaks.
 *
 * Two independent authorities are read, and {@see settingsPageCoverage} makes the specs fail
 * when they disagree:
 *
 * 1. The sidebar in src/Web/Views/layout.php, rendered by PHP. What a user can actually reach.
 * 2. The view files in src/Web/Views/pages/settings/. What exists to be reached.
 *
 * Parsing at module load (rather than inside a test) is what lets each page be its own
 * `test()` with its own baseline: Playwright collects tests before it opens a browser, so a
 * list discovered at run time could only ever be one test looping over screenshots.
 *
 * `/settings/path-mappings` is a route but no page. It is
 * `Response::redirect('/settings/connections')`, so neither authority lists it, and neither
 * should this.
 */

import {spawnSync} from "node:child_process";
import fs from "node:fs";
import path from "node:path";

/**
 * Walk up from the working directory until the app's own layout turns up.
 *
 * Not `import.meta.url`, which is the obvious way to do this and does not work: Playwright
 * loads spec files and everything they import through its CommonJS transform (this package has
 * no `"type": "module"`), and `import.meta` is a syntax error there. Not `__dirname` either,
 * for the mirror-image reason. That only exists under the transform. Walking up works under
 * both, and it also does the right thing from a subdirectory.
 */
function findRepoRoot() {
    let directory = process.cwd();
    for (let hops = 0; hops < 12; hops++) {
        if (fs.existsSync(path.join(directory, "src", "Web", "Views", "layout.php"))) {
            return directory;
        }
        const parent = path.dirname(directory);
        if (parent === directory) {
            break;
        }
        directory = parent;
    }

    throw new Error(
        `Could not find the repository root above ${process.cwd()} — no src/Web/Views/layout.php. `
        + "The settings-page walk renders the sidebar out of that file and cannot run without it.",
    );
}

const rootDir = findRepoRoot();
const settingsViewDir = path.join(rootDir, "src", "Web", "Views", "pages", "settings");

/**
 * The `<nav class="settings-nav">` block as the browser receives it.
 *
 * Rendered by render-settings-nav.php rather than read as source text, because each link's
 * URL and label are PHP expressions over SettingsDestination. A parser of the source would
 * restate the enum and break again at the next refactor of the markup.
 */
function renderedSettingsNav() {
    const php = process.env.VISUAL_PHP || "php";
    const rendered = spawnSync(php, [path.join(rootDir, "tests", "Visual", "render-settings-nav.php")], {
        cwd: rootDir,
        encoding: "utf8",
    });
    if (rendered.error || rendered.status !== 0) {
        throw new Error(
            `Could not render the settings sidebar with ${php}: `
            + `${rendered.error?.message ?? rendered.stderr.trim()}`,
        );
    }

    return rendered.stdout;
}

/** The text of a rendered label, with the entities htmlspecialchars() writes decoded. */
function decodeLabel(html) {
    return html
        .replace(/&quot;/g, "\"")
        .replace(/&#0?39;/g, "'")
        .replace(/&lt;/g, "<")
        .replace(/&gt;/g, ">")
        .replace(/&amp;/g, "&")
        .replace(/\s+/g, " ")
        .trim();
}

/**
 * Every settings page in sidebar order, as `{slug, route, label}`.
 *
 * The label is the link text, which is also what the page's heading says. Worth carrying so a
 * spec can assert it arrived at the page it asked for rather than at a redirect.
 */
export function settingsPagesFromSidebar() {
    const nav = renderedSettingsNav();
    const pages = [];
    // The `href` is not the first attribute: every link carries its name as a `title` ahead
    // of it, for the icon rail the sidebar becomes at the Narrow tier.
    const link = /<a\s+[^>]*?href="\/settings\/([a-z0-9-]+)"[\s\S]*?<span>([\s\S]*?)<\/span>/g;

    let match;
    while ((match = link.exec(nav)) !== null) {
        const slug = match[1];
        pages.push({slug, route: `/settings/${slug}`, label: decodeLabel(match[2])});
    }

    if (pages.length === 0) {
        throw new Error("Parsed the settings sidebar and found no links — the markup shape changed.");
    }

    return pages;
}

/** The settings pages that have a view file, by slug. `media-table.php` → `media-table`. */
export function settingsPagesFromViews() {
    return fs.readdirSync(settingsViewDir)
        .filter((name) => name.endsWith(".php"))
        .map((name) => name.slice(0, -4))
        .sort();
}

/**
 * Both authorities plus their disagreement, so a spec can report it as one readable failure.
 *
 * @returns {{sidebar: string[], views: string[], missingFromSidebar: string[], missingFromViews: string[]}}
 */
export function settingsPageCoverage() {
    const sidebar = settingsPagesFromSidebar().map((page) => page.slug).sort();
    const views = settingsPagesFromViews();

    return {
        sidebar,
        views,
        missingFromSidebar: views.filter((slug) => !sidebar.includes(slug)),
        missingFromViews: sidebar.filter((slug) => !views.includes(slug)),
    };
}

/**
 * Per-page extras: a query string, what has to be on screen before the shutter opens, and
 * what is removed before it does.
 *
 * Keyed by slug and entirely optional. A page with no entry is still photographed, which is
 * the property that makes a NEW settings page fail the suite rather than skip it.
 *
 * Waiting for a page to finish arriving is NOT what these are for: six settings pages fetch
 * their contents on `hx-trigger="load"`, and waitForHtmxQuiet() in visual-helpers.js covers all
 * of them without naming any. An entry exists only where something more than that is needed.
 * A query string that makes the page deterministic, a positive assertion that a particular
 * card filled, which says more on failure than "a request was still open", or an element whose
 * presence depends on what the worker ran before.
 */
export const SETTINGS_PAGE_OPTIONS = {
    // The event list is live. Every request the app serves adds to `app.started`, and the
    // suite's own tests log warnings on the worker that serves this page, such as a folder
    // picker with no roots and a Mercure publish with no key. Which of them precede this test
    // depends on the order the worker runs its tests in. Errors are the level the fixture seeds
    // and the suite does not add to.
    events: {query: "?level=error"},

    // Both of these are slow enough to be worth a named check on top of the generic wait: the
    // tool probe shells out to ffmpeg and friends, and the size report stats every database
    // file. Expressed as "this placeholder is gone" because the placeholder text sits in the
    // view right next to the hx-get, where a rename moves both together, and it fails saying
    // which card never filled rather than that some request was still open.
    tools: {swapped: [{selector: "#managed-tools-list", notText: "Checking installed tools"}]},
    // The total beside Empty Trash arrives after the page, and a picture taken before it reads
    // "Counting…" and stands the buttons at other places.
    trash: {swapped: [{selector: "#trash-empty-total", notText: "Counting"}]},
    // The size card's captions appear only while a database has a write-ahead log or free
    // pages, which the writes of the worker's earlier tests decide. They are removed rather
    // than masked, because their presence moves everything below them.
    database: {
        swapped: [{selector: "#database-size-card", notText: "Loading database sizes"}],
        removed: ["#database-size-card .data-table-caption"],
    },
    // The warning names the worker's own tasks folder, which differs by checkout and by worker
    // slot. The path sits on a line of its own, so removing it leaves the warning whole.
    "script-tasks": {removed: [".script-tasks-folder"]},
};
