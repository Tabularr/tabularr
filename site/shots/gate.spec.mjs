/**
 * The privacy gate's own test, on pages this file serves, with no app behind them.
 *
 * Every address, host name and path below is made up: the addresses come from the ranges
 * RFC 5737 and RFC 3849 reserve for documentation.
 */

import fs from "node:fs";
import http from "node:http";
import path from "node:path";
import {expect, test} from "@playwright/test";
import {capture} from "./capture.mjs";
import {assertShowcase, SHOWCASE_MARKER, showcaseProblem} from "./showcase.mjs";

const ORIGIN = "http://gate.localhost";

/**
 * Serves `body` as a page and opens it.
 *
 * @param {import("@playwright/test").Page} page
 * @param {string} body
 */
async function serve(page, body) {
    await page.route(ORIGIN + "/**", (route) => route.fulfill({
        contentType: "text/html",
        body: `<!doctype html><html data-theme="dark"><head><style>
            html[data-theme="dark"] body { background: #111; color: #eee; }
            html[data-theme="light"] body { background: #fff; color: #111; }
        </style></head><body>${body}</body></html>`,
    }));
    await page.goto(ORIGIN + "/");
}

/** @param {import("@playwright/test").TestInfo} testInfo */
function outDir(testInfo) {
    return testInfo.outputPath("shots");
}

test("an address, a host name and a personal path each fail the shot, and nothing is written", async ({page}, testInfo) => {
    await serve(page, `
        <p>Connected to 192.0.2.10 and 2001:db8::7.</p>
        <p>Sonarr answers at http://media-box.lan:8989.</p>
        <p>Saved to /home/viewer/Videos/show.mkv</p>
        <p><span>Folder</span><span>/home/other/Movies</span></p>`);

    const run = capture(page, "gate-fails", null, {outDir: outDir(testInfo)});

    await expect(run).rejects.toThrow(/in the dark theme/);
    await run.catch((error) => {
        expect(error.message).toContain('an IPv4 address: "192.0.2.10"');
        expect(error.message).toContain('an IPv6 address: "2001:db8::7"');
        expect(error.message).toContain('a host name: "media-box.lan"');
        expect(error.message).toContain('a personal path: "/home/viewer/Videos/show.mkv"');
        expect(error.message).toContain('a personal path: "Folder/home/other/Movies"');
    });
    expect(fs.existsSync(outDir(testInfo))).toBe(false);
});

test("an input's value, a title and a placeholder are read as well as the text", async ({page}, testInfo) => {
    await serve(page, `
        <input value="198.51.100.4">
        <span title="\\\\files\\share\\shows">Shows</span>
        <input placeholder="C:\\Users\\viewer\\Videos">
        <textarea>/srv/library</textarea>`);

    const message = await capture(page, "gate-fields", null, {outDir: outDir(testInfo)}).then(() => "", (error) => error.message);

    expect(message).toContain('an IPv4 address: "198.51.100.4"');
    expect(message).toContain('a network share path: "\\\\files\\"');
    expect(message).toContain('a drive letter path: "C:\\"');
    expect(message).toContain('a path outside /media: "/srv/library"');
});

test("a page showing only the showcase's paths, reserved names, and Tabularr's own websites passes in both themes", async ({page}, testInfo) => {
    await serve(page, `
        <p><span class="seg">/media</span><span class="seg">/Series</span><span class="seg">/Aster Station (2024) {tvdb-1}</span><span class="seg">/Season 01</span></p>
        <p>http://sonarr.example:8989 and http://localhost:7676/settings</p>
        <p>Share a Preset on presets.tabularr.com</p>
        <p>Aster Station - S01E01 - 00:12:30 - x265 3.5 - BT.709 - 1.34 Mb/s - and/or - 0.1.0.8553-beta</p>
        <input value="/media/Movies">`);

    const files = await capture(page, "gate-passes", null, {outDir: outDir(testInfo)});

    expect(files.map((file) => path.relative(outDir(testInfo), file).replaceAll("\\", "/"))).toEqual(["dark/gate-passes.jpg", "light/gate-passes.jpg"]);
    for (const file of files) {
        expect([...fs.readFileSync(file).subarray(0, 3)]).toEqual([0xff, 0xd8, 0xff]);
    }
});

test("a redaction replaces an address before the gate reads it, and a stale one fails", async ({page}, testInfo) => {
    await serve(page, `
        <table><tr><td>Sonarr</td><td class="address" title="http://192.0.2.20:8989">http://192.0.2.20:8989</td></tr>
        <tr><td>Plex</td><td class="address" title="http://192.0.2.21:32400">http://192.0.2.21:32400</td></tr></table>`);

    await capture(page, "gate-redacted", null, {
        outDir: outDir(testInfo),
        redact: {
            'tr:has-text("Sonarr") .address': "http://sonarr.example:8989",
            'tr:has-text("Plex") .address': "http://plex.example:32400",
        },
    });
    await expect(page.locator(".address")).toHaveText(["http://sonarr.example:8989", "http://plex.example:32400"]);
    await expect(page.locator(".address").first()).toHaveAttribute("title", "http://sonarr.example:8989");

    await expect(capture(page, "gate-stale", null, {outDir: outDir(testInfo), redact: {".gone": "x"}}))
        .rejects.toThrow('The redaction ".gone" matches nothing on the page.');
});

test("only what the captured element or region shows is read", async ({page}, testInfo) => {
    await serve(page, `
        <div id="dialog" style="width: 300px">Add Library Path <input value="/media/Anime"></div>
        <p style="margin-top: 400px">Elsewhere: 192.0.2.30</p>`);

    await capture(page, "gate-element", page.locator("#dialog"), {outDir: outDir(testInfo)});
    await capture(page, "gate-clip", {clip: {x: 0, y: 0, width: 400, height: 200}}, {outDir: outDir(testInfo)});
    await expect(capture(page, "gate-viewport", null, {outDir: outDir(testInfo)})).rejects.toThrow(/192\.0\.2\.30/);
});

/** The rows the stand-in grid holds unless a test names others. */
const GRID_ROWS = [
    {id: 1, kind: "file", cells: ["<span>Aster Station</span>", "<span>/media</span><span>/Series</span>"]},
    {id: 2, kind: "folder", cells: ['<span class="folder-name">/srv</span><span>/library</span>']},
    {id: 3, kind: "file", cells: ["Beacon Harbor", "<span>192.0.2.40</span>"]},
];

/**
 * A stand-in for the app's `app/media-grid` module: a grid of rows of 36 px, each with a Name
 * cell 300 px wide and a Path cell beside it, drawn on the page's canvas, which holds no text.
 * `states` is the row store by row id. `grid` set to "none" answers no grid, and set to "other"
 * a grid that draws on another canvas than the page's.
 *
 * @param {{rows?: object[], states?: Record<string, object>, grid?: "page" | "none" | "other"}} [options]
 */
function fakeGrid({rows = GRID_ROWS, states = {}, grid = "page"} = {}) {
    if (grid === "none") {
        return "export function getMediaGrid() { return null; }";
    }
    const canvas = grid === "other" ? 'document.createElement("canvas")' : 'document.querySelector(".media-grid-canvas")';

    return `
const rows = ${JSON.stringify(rows)};
const states = ${JSON.stringify(states)};
const columns = ["name", "path"];
export function getMediaGrid() {
    return {
        canvas: ${canvas},
        store: {get: (id) => states[id] ?? {}},
        visibleRange: () => ({first: 0, count: rows.length}),
        columnKeys: () => columns,
        rowAt: (index) => rows[index] ?? null,
        rowRect: (index) => new DOMRect(0, index * 36, 600, 36),
        cellRect: (index, key) => new DOMRect(columns.indexOf(key) * 300, index * 36, 300, 36),
        cellHtml: (row, key) => row.kind === "folder" ? row.cells[0] : row.cells[columns.indexOf(key)],
    };
}`;
}

/**
 * Serves a page with the Media Table's canvas, 600 by 108 px at `top`, over the stand-in grid.
 *
 * @param {import("@playwright/test").Page} page
 * @param {Parameters<typeof fakeGrid>[0]} [options]
 * @param {number} [top]
 */
async function serveGrid(page, options = {}, top = 0) {
    await serve(page, `
        <script type="importmap">{"imports": {"app/media-grid": "${ORIGIN}/fake-grid.js"}}</script>
        <canvas class="media-grid-canvas" width="600" height="108"
                style="display: block; position: absolute; left: 0; top: ${top}px; margin: 0"></canvas>`);
    // The last route added answers first, so the module's route goes after the page's.
    await page.route(ORIGIN + "/fake-grid.js", (route) => route.fulfill({contentType: "text/javascript", body: fakeGrid(options)}));
}

test("the Media Table's canvas rows are read where the region shows them", async ({page}, testInfo) => {
    await serveGrid(page);

    const message = await capture(page, "gate-grid", {clip: {x: 0, y: 0, width: 600, height: 108}}, {outDir: outDir(testInfo)})
        .then(() => "", (error) => error.message);
    expect(message).toContain('a path outside /media: "/srv/library"');
    expect(message).toContain('an IPv4 address: "192.0.2.40"');
    expect(message).not.toContain("/media/Series");

    // The first row alone shows only the showcase's path, and the third row's Path cell
    // is outside a region cut to the Name column.
    await capture(page, "gate-grid-row", {clip: {x: 0, y: 0, width: 600, height: 36}}, {outDir: outDir(testInfo)});
    await expect(capture(page, "gate-grid-names", {clip: {x: 0, y: 72, width: 300, height: 36}}, {outDir: outDir(testInfo)}))
        .resolves.toHaveLength(2);
});

test("the text the canvas draws beside a row's cells is read: a folder's badge and a lane's task label", async ({page}, testInfo) => {
    await serveGrid(page, {
        rows: [
            {id: 1, kind: "file", cells: ["Aster Station", "/media/Series"]},
            {id: "/media/Series", kind: "folder", cells: ["/media/Series"]},
        ],
        states: {
            "1": {laneLabel: "Scan of /srv/library"},
            "/media/Series": {badge: '<span class="badge">2 of 198.51.100.7</span>'},
        },
    });

    const message = await capture(page, "gate-grid-drawn", {clip: {x: 0, y: 0, width: 600, height: 72}}, {outDir: outDir(testInfo)})
        .then(() => "", (error) => error.message);
    expect(message).toContain('a path outside /media: "/srv/library"');
    expect(message).toContain('an IPv4 address: "198.51.100.7"');
});

test("a Media Table canvas that no grid answers for fails the shot, and one outside the region does not", async ({page}, testInfo) => {
    for (const grid of /** @type {const} */ (["none", "other"])) {
        await serveGrid(page, {grid});
        await expect(capture(page, `gate-grid-${grid}`, {clip: {x: 0, y: 0, width: 600, height: 108}}, {outDir: outDir(testInfo)}))
            .rejects.toThrow(/no grid draws/);
    }
    expect(fs.existsSync(outDir(testInfo))).toBe(false);

    await serveGrid(page, {grid: "none"}, 400);
    await expect(capture(page, "gate-grid-below", {clip: {x: 0, y: 0, width: 600, height: 108}}, {outDir: outDir(testInfo)}))
        .resolves.toHaveLength(2);
});

test("a region that changes while the shot is taken fails, and nothing is written", async ({page}, testInfo) => {
    await serve(page, `<p id="status">Checked 0 times</p>`);
    await page.evaluate(() => {
        let n = 0;
        setInterval(() => {
            document.getElementById("status").textContent = `Checked ${++n} times`;
        }, 5);
    });

    await expect(capture(page, "gate-moving", null, {outDir: outDir(testInfo)})).rejects.toThrow(/changed while it was taken/);
    expect(fs.existsSync(outDir(testInfo))).toBe(false);
});

/** A one-pixel PNG, which the picture tests below serve from a host of their own, apart from the pages. */
const PICTURES = "http://pictures.localhost";

/** The picture itself. */
const PIXEL = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=", "base64");

test("a shot waits for a backdrop that arrives after the page is still, as a title header's does", async ({page}, testInfo) => {
    /** @type {number | null} */
    let answered = null;
    await page.route(PICTURES + "/backdrop.png", async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 1500));
        answered = Date.now();
        await route.fulfill({contentType: "image/png", body: PIXEL});
    });
    // Tabularr asks for a title's artwork once the page has loaded, so the backdrop is set after it.
    await serve(page, `<div id="header" style="width: 300px; height: 80px">The Header</div>`);
    await page.evaluate((address) => {
        document.getElementById("header").style.backgroundImage = `url("${address}")`;
    }, PICTURES + "/backdrop.png");

    await capture(page, "gate-backdrop", null, {outDir: outDir(testInfo)});

    expect(answered).not.toBeNull();
    expect(fs.existsSync(path.join(outDir(testInfo), "dark", "gate-backdrop.jpg"))).toBe(true);
});

test("a picture still loading after the wait fails the shot by name, and nothing is written", async ({page}, testInfo) => {
    test.setTimeout(60_000);
    await page.route(PICTURES + "/poster.png", () => new Promise(() => {}));
    await serve(page, `<p>Poster</p>`);
    await page.evaluate((address) => {
        const poster = Object.assign(document.createElement("img"), {src: address, width: 40, height: 60, alt: ""});
        document.body.append(poster);
    }, PICTURES + "/poster.png");

    await expect(capture(page, "gate-poster", null, {outDir: outDir(testInfo)})).rejects.toThrow(/still waits for 1 picture\(s\).*poster\.png/);
    expect(fs.existsSync(outDir(testInfo))).toBe(false);
});

test("the showcase check reads the token's name, and its label from an app before the rename", () => {
    expect(showcaseProblem(200, {data: {caller: {type: "token", name: SHOWCASE_MARKER}}})).toBeNull();
    expect(showcaseProblem(200, {data: {caller: {kind: "token", label: SHOWCASE_MARKER}}})).toBeNull();
    expect(showcaseProblem(200, {data: {caller: {type: "token", name: "Home scripts", label: SHOWCASE_MARKER}}}))
        .toContain(`the token's label is "Home scripts"`);
});

test("the runner goes on only for an app whose status names the showcase's token", async () => {
    const labels = {"good-token": SHOWCASE_MARKER, "other-token": "Home scripts"};
    const server = http.createServer((request, response) => {
        const token = (request.headers.authorization || "").replace(/^Bearer /, "");
        const label = labels[token];
        response.writeHead(label === undefined ? 401 : 200, {"Content-Type": "application/json"});
        response.end(JSON.stringify(label === undefined
            ? {title: "Unauthenticated"}
            : {data: {caller: {type: "token", name: label, scopes: ["system:read"]}}}));
    });
    await new Promise((resolve) => server.listen(0, "127.0.0.1", () => resolve(undefined)));
    const url = `http://127.0.0.1:${server.address().port}`;

    try {
        await expect(assertShowcase({SITE_SHOTS_URL: url + "/", SITE_SHOTS_TOKEN: "good-token"})).resolves.toBe(url);
        await expect(assertShowcase({SITE_SHOTS_URL: url, SITE_SHOTS_TOKEN: "other-token"}))
            .rejects.toThrow(`the token's label is "Home scripts"`);
        await expect(assertShowcase({SITE_SHOTS_URL: url, SITE_SHOTS_TOKEN: "unknown"})).rejects.toThrow(/answered 401/);
        await expect(assertShowcase({SITE_SHOTS_TOKEN: "good-token"})).rejects.toThrow(/SITE_SHOTS_URL is not set/);
        await expect(assertShowcase({SITE_SHOTS_URL: url})).rejects.toThrow(/SITE_SHOTS_TOKEN is not set/);
    } finally {
        server.close();
    }
});
