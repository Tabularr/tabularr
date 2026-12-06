import {defineConfig, devices} from "@playwright/test";
// Imported for its side effects as much as its values: it points this process's temp at a
// per-run directory under the system temp, and Playwright loads this config in every worker, which is
// where the browser (and therefore its profile directory) is actually created.
import {
    visualBaseUrlFor,
    visualDatabaseFor,
    visualFixtureDirFor,
    visualPort,
    visualSlots,
    visualWorkerCount,
} from "./tests/Visual/fixture-paths.mjs";

/**
 * How long the dispatcher waits for a worker that will not exit before force-killing it.
 *
 * Playwright's default is five MINUTES, and it is reached far more often than that number
 * suggests: any test that times out tears down the worker-scoped `browser` fixture, which
 * Playwright itself declares `{scope: "worker", timeout: 0}` — uncapped. In the run this was
 * measured on, the trace steps `Fixture "browser"` and `Worker Cleanup` were 744s each, and
 * two of them turned a 152-test run into 30.9 minutes with no browser doing anything.
 *
 * Set through the environment because that is the only way in: it is read by the runner
 * process, not by anything the config object reaches. `??=` so a caller can still raise it.
 */
process.env.PWTEST_CHILD_PROCESS_TIMEOUT ??= "30000";

// The three width gates of STYLE_GUIDELINES §12: the design width, the Narrow boundary
// and the 720px floor. Both themes are photographed at the design width and at the
// floor. The boundary is where the settings pages change shape, which is why it runs the
// settings spec alone, in one theme.
const themeProjects = [
    {name: "desktop-light", viewport: {width: 1440, height: 900}, theme: "light"},
    {name: "desktop-dark", viewport: {width: 1440, height: 900}, theme: "dark"},
    {name: "compact-light", viewport: {width: 960, height: 900}, theme: "light", testMatch: /settings-pages\.spec\.js$/},
    {name: "narrow-light", viewport: {width: 720, height: 900}, theme: "light"},
    {name: "narrow-dark", viewport: {width: 720, height: 900}, theme: "dark"},
    {name: "short-window-light", viewport: {width: 1280, height: 580}, theme: "light", testMatch: /short-window\.spec\.js$/},
];

export default defineConfig({
    testDir: "./tests/Visual",
    outputDir: "./test-results/visual",
    snapshotPathTemplate: "{testDir}/snapshots/{projectName}/{arg}{ext}",
    // One worker per fixture server, and tests rather than files are what workers share out.
    // Every test opens a fresh context against its own worker's server and data root, so no
    // test depends on another having run first. See visualWorkerCount in fixture-paths.mjs.
    fullyParallel: true,
    workers: visualWorkerCount,
    globalSetup: "./tests/Visual/global-setup.mjs",
    globalTeardown: "./tests/Visual/global-teardown.mjs",
    // One retry, for a navigation that genuinely did not settle. It used to buy something
    // else: about one navigation in twenty against the PHP built-in server never completed,
    // page.goto never resolving although the document had reached networkidle and readyState
    // was still "loading". That was htmx, loaded from unpkg.com as a render-blocking head
    // script — a blocking head script pins readyState at "loading" until it resolves, and one
    // slow CDN response on a single-threaded server was enough. htmx is vendored now
    // (web/assets/htmx/), so the retry no longer covers a known defect, and with the caps
    // below a stall that does happen costs seconds instead of tens of minutes.
    retries: 1,
    timeout: 30_000,
    // No run may exceed this, whatever it is waiting for. The hang this suite is capable of
    // is a stack of individually-reasonable waits, none of them modeled as an error, so the
    // only honest way to make it loud is to put a ceiling over the whole thing.
    globalTimeout: 20 * 60_000,
    expect: {
        timeout: 7_500,
        toHaveScreenshot: {
            animations: "disabled",
            caret: "hide",
            maxDiffPixelRatio: 0.002,
            threshold: 0.2,
        },
    },
    reporter: [["list"], ["html", {outputFolder: "playwright-report", open: "never"}]],
    use: {
        ...devices["Desktop Chrome"],
        // No `baseURL` here. tests/Visual/fixtures.js sets it per worker from this list, so a
        // spec that imports `test` from "@playwright/test" directly fails on its first goto
        // instead of quietly sharing slot 0's server.
        visualServerUrls: visualSlots.map(visualBaseUrlFor),
        // Each slot's data root under the system temp, for a spec that edits its own config.json.
        visualFixtureDirs: visualSlots.map(visualFixtureDirFor),
        channel: process.env.VISUAL_BROWSER_CHANNEL || "chrome",
        colorScheme: "light",
        locale: "en-US",
        timezoneId: "UTC",
        reducedMotion: "reduce",
        serviceWorkers: "block",
        screenshot: "only-on-failure",
        trace: "retain-on-failure",
        // Well under the 30s test timeout, so a navigation or a click that will not settle
        // fails as itself — "waiting for navigation" naming the URL — instead of expiring the
        // whole test and taking the worker's uncapped teardown with it. Nothing on this
        // fixture legitimately takes 15s: the slowest page in the suite serves in ~400ms.
        navigationTimeout: 15_000,
        actionTimeout: 15_000,
    },
    projects: themeProjects.map(({name, viewport, theme, testMatch}) => ({
        name,
        use: {viewport},
        metadata: {theme},
        ...(testMatch ? {testMatch} : {testIgnore: /short-window\.spec\.js$/}),
    })),
    // One server per worker slot. See tests/Visual/fixture-server.mjs, which keeps PHP's
    // per-request access log off the reporter while letting a failed bind, a boot fatal and any
    // 4xx/5xx through. The full stream is on disk in server.log of each slot's data root.
    webServer: visualSlots.map((slot) => ({
        name: `fixture ${slot}`,
        command: "node tests/Visual/fixture-server.mjs",
        url: `${visualBaseUrlFor(slot)}/settings/general`,
        timeout: 120_000,
        reuseExistingServer: false,
        stdout: "ignore",
        stderr: "pipe",
        env: {
            ...process.env,
            // Must match the TABULARR_DATA_DIR that fixture-server.mjs seeds before it starts PHP. The
            // app data root is TABULARR_DATA_DIR or <app>/data and nothing else (docs/DATA_DIRECTORY.md),
            // so without this the server reads a template config.json out of <checkout>/data,
            // finds no libraries, and syncs that emptiness over the seeded fixture rows.
            TABULARR_DATA_DIR: visualFixtureDirFor(slot),
            TABULARR_DB_PATH: visualDatabaseFor(slot),
            VISUAL_PORT: String(visualPort),
            VISUAL_SLOT: String(slot),
            // The fixture server must not spawn a background runner. WebKernel launches one on
            // every execution model, detached and non-inheriting, and it inherits
            // TABULARR_DB_PATH — so it outlives the Windows process-tree kill still
            // holding the fixture database, and the next run cannot delete the file to reseed
            // it. See App\Core\Background\BackgroundSupervisor::DISABLED_ENV.
            APP_DISABLE_BACKGROUND_RUNNER: "1",
            // Nor send a request outside the machine. Setup's step that looks for services asks
            // every usual port of the machine that runs the suite, and that machine's own Sonarr,
            // Plex, or Jellyfin would answer the fixture's pages.
            APP_DISABLE_OUTBOUND_REQUESTS: "1",
        },
    })),
});
