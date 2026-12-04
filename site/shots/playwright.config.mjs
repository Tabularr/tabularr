import {defineConfig, devices} from "@playwright/test";

// The website's screenshots, taken from the showcase app. The `showcase` project writes
// site/public/shots/ and runs only against the app SITE_SHOTS_URL names, once that app proves
// it is the showcase (showcase.mjs). The `gate` project proves the privacy gate on a page of
// its own and needs no app.
//
//   npm run shots:gate
//   SITE_SHOTS_URL=http://<showcase>:7676 SITE_SHOTS_TOKEN=<token> npm run shots
//
// The browser is the visual suite's: the same @playwright/test from the root lockfile, and the
// installed Chrome unless VISUAL_BROWSER_CHANNEL names another.

export default defineConfig({
    testDir: ".",
    outputDir: "../../test-results/site-shots",
    // One app and one shot at a time, so a shot never sees another shot's dialog.
    fullyParallel: false,
    workers: 1,
    retries: 0,
    timeout: 60_000,
    reporter: [["list"]],
    use: {
        ...devices["Desktop Chrome"],
        channel: process.env.VISUAL_BROWSER_CHANNEL || "chrome",
        baseURL: process.env.SITE_SHOTS_URL || undefined,
        storageState: process.env.SITE_SHOTS_STATE || undefined,
        viewport: {width: 1600, height: 900},
        deviceScaleFactor: 1.5,
        colorScheme: "dark",
        locale: "en-US",
        timezoneId: "UTC",
        reducedMotion: "reduce",
        serviceWorkers: "block",
        navigationTimeout: 20_000,
        actionTimeout: 15_000,
    },
    projects: [
        {name: "gate", testMatch: /gate\.spec\.mjs$/},
        {name: "showcase", testMatch: /\.spec\.mjs$/, testIgnore: /gate\.spec\.mjs$/},
    ],
});
