import {describe, it, expect, vi, beforeEach, afterEach} from "vitest";
import {
    askConnectionsToRescan,
    CHANGE_LOCATION_EVENT,
    initScanLibrariesMenu,
    isScanTaskKey,
    isLibraryScanActive,
    installScanFallbackPoll,
    quickScanOptions,
    readScanPresetState,
    reportScanLaunch,
    scanActionConfirm,
    SCAN_FALLBACK_INTERVAL_MS,
    syncScanLibrariesMenuState,
} from "app/media-table-scan";
import {resetMercureStreamForTests, startMercureStream} from "app/mercure-stream";
import {installFakeSharedWorker, lastPort} from "./support/fake-mercure-worker.js";
import {toast} from "app/toast";
import {getCombobox} from "app/combobox";
import {appState} from "app/state";
import {installTaskKeys, TASK_KEYS} from "./support/task-keys-fixture.js";

/** A media server type no module ships, as layout.php would render it beside today's three. */
const FAKE_SERVER = {type: "fakeserver", label: "FakeServer", icon: null, incrementalWalk: false};

/**
 * Runs `test` with the fake server added to the browser's media server list.
 *
 * @param {() => unknown} test
 */
async function withFakeServer(test) {
    const todaysServers = window.mediaUiBootstrap.mediaServers;
    window.mediaUiBootstrap.mediaServers = [...todaysServers, FAKE_SERVER];
    try {
        await test();
    } finally {
        window.mediaUiBootstrap.mediaServers = todaysServers;
    }
}

/** The page's own subscribe URL, as a controller renders it. */
const PAGE_URL = "http://hub.test/.well-known/mercure?match=%2Ftasks";

/**
 * The hub stops answering.
 *
 * The socket lives in app/mercure-worker, which reports its state to every tab, so an outage
 * reaches this module as the report rather than as an EventSource error. The worker reports
 * open only from the socket's own onopen, so a hub that accepts the connection and then says
 * nothing reads as down here too.
 */
const pushDown = () => lastPort().reportLive(false);

/** The hub answers again. */
const pushBack = () => lastPort().reportLive(true);

/**
 * The scan's own reads, without the tab's checks that it reaches the server, which fetch the
 * worker's script while its SharedWorker is not live.
 *
 * @returns {number}
 */
const scanReads = () => global.fetch.mock.calls.filter((call) => !String(call[0]).includes("mercure-worker")).length;

/**
 * The scan button is Mercure-driven (mercure.js dispatches `scan-state-changed`).
 * These tests lock the one sanctioned exception. The slow fallback poll that
 * runs ONLY while the Mercure connection is not delivering, and the helpers it
 * relies on.
 */
describe("media-table-scan", () => {
    beforeEach(() => {
        installTaskKeys();
    });

    afterEach(() => {
        vi.restoreAllMocks();
        vi.useRealTimers();
    });

    describe("isLibraryScanActive", () => {
        /**
         * The server's answer to each read: the task list, which holds every run, and the scan
         * state the Scan Libraries button is drawn from.
         *
         * @param {Array<{taskKey: string, status: string}>} jobs
         * @param {boolean} active
         */
        const mockServer = (jobs, active) => {
            global.fetch = vi.fn((url) => Promise.resolve({
                ok: true,
                status: 200,
                json: () => Promise.resolve(String(url).startsWith("/ui/tasks/scan-state") ? {ok: true, active} : {ok: true, data: {jobs}}),
            }));
        };

        it("is true when the server says a scan is in flight", async () => {
            mockServer([{taskKey: TASK_KEYS.libraryScan, status: "running"}], true);
            expect(await isLibraryScanActive()).toBe(true);
            expect(String(global.fetch.mock.calls[0][0])).toBe("/ui/tasks/scan-state");
        });

        it("is false when the scan job has finished", async () => {
            mockServer([{taskKey: TASK_KEYS.libraryScan, status: "completed"}], false);
            expect(await isLibraryScanActive()).toBe(false);
        });

        // A scheduled scan queued for midnight is not supposed to run yet, so the path bar's scan
        // button must not spin all day, and only the server can tell it waits for its start time.
        it("is false while the only queued scan waits for its start time, as the server decides", async () => {
            mockServer([{taskKey: TASK_KEYS.libraryScan, status: "queued"}], false);
            expect(await isLibraryScanActive()).toBe(false);
        });

        it("is false when the answer is not a scan state", async () => {
            global.fetch = vi.fn().mockResolvedValue({ok: true, status: 200, json: () => Promise.resolve({ok: true})});
            expect(await isLibraryScanActive()).toBe(false);
        });

        it("never throws — resolves false on a fetch error", async () => {
            global.fetch = vi.fn().mockRejectedValue(new Error("network down"));
            expect(await isLibraryScanActive()).toBe(false);
        });
    });

    it.each(TASK_KEYS.scanFamily)("tracks %s, a key of the scanFamily role, as a scan", (taskKey) => {
        expect(isScanTaskKey(taskKey)).toBe(true);
    });

    it("tracks no key outside the scanFamily role, and nothing without the map", () => {
        expect(isScanTaskKey(TASK_KEYS.databaseOptimize)).toBe(false);
        expect(isScanTaskKey("")).toBe(false);
        document.getElementById("task-keys")?.remove();
        expect(isScanTaskKey(TASK_KEYS.libraryScan)).toBe(false);
    });

    /**
     * The menus and the owed refreshes callout ask the same question, so it is pinned here once.
     * A server that resumes from a baseline reads everything again, and any other starts at once.
     */
    describe("scanActionConfirm", () => {
        it("names Re-read MediaInfo, says why it is rarely needed, and names its cost on the button", () => {
            expect(scanActionConfirm("force-populate-mediainfo", "this path")).toEqual({
                title: "Re-read MediaInfo",
                message: "This reads every file in this path from scratch and can take a long time.",
                detail: [
                    {text: "This is rarely needed. ", variant: "warning"},
                    {text: "A scan already matches each file by its size, modification time, and edge hash and reads a changed one again, so this data is almost never out of date. Use it after a MediaInfo upgrade."},
                ],
                variant: "warning",
                okLabel: "Read Every File",
                okVariant: "warning",
            });
        });

        it.each([
            ["scan-and-update", "Scan & Update"],
            ["deep-scan-and-update", "Deep Scan & Update"],
            ["force-populate-jellyfin", "Get Latest from Jellyfin"],
            ["force-populate-emby", "Get Latest from Emby"],
        ])("titles %s with its action and covers every library by default", (preset, title) => {
            const confirm = scanActionConfirm(preset);

            expect(confirm?.title).toBe(title);
            expect(confirm?.message).toContain("every library");
            expect(confirm?.okLabel).not.toBe("Continue");
        });

        it("says Deep Scan & Update checks every source again and corrects only what is out of date", () => {
            expect(scanActionConfirm("deep-scan-and-update", "this folder")?.message).toBe(
                "This checks everything Tabularr holds about this folder against every source again, except MediaInfo, "
                + "and corrects only what is out of date. It can take several hours.",
            );
        });

        it.each(["scan", "force-populate-plex", "force-populate-servarr", "force-populate-unknown"])("starts %s at once", (preset) => {
            expect(scanActionConfirm(preset)).toBeNull();
        });
    });

    describe("quickScanOptions", () => {
        const values = (covered) => quickScanOptions(covered).map((option) => [option.value, option.label, option.separator === true]);

        it("offers exactly the two scans and the request to the connections", () => {
            expect(values({connection: true})).toEqual([
                ["scan-and-update", "Scan & Update", false],
                ["deep-scan-and-update", "Deep Scan & Update", true],
                ["ask-connections-to-rescan", "Ask Connections to Rescan", false],
            ]);
        });

        /**
         * Deep Scan & Update rechecks the metadata providers and the NFO files as well as the
         * media servers, so it is offered wherever Scan & Update is.
         */
        it("offers Deep Scan & Update where no connection covers the folders, and leaves out the request", () => {
            expect(values({connection: false})).toEqual([
                ["scan-and-update", "Scan & Update", false],
                ["deep-scan-and-update", "Deep Scan & Update", false],
            ]);
        });

        it("puts the plain Scan first in a folder's menu", () => {
            const folder = quickScanOptions({connection: true}, {plainScan: true})
                .map((option) => [option.value, option.label, option.separator === true]);

            expect(folder).toEqual([
                ["scan", "Scan", false],
                ["scan-and-update", "Scan & Update", false],
                ["deep-scan-and-update", "Deep Scan & Update", true],
                ["ask-connections-to-rescan", "Ask Connections to Rescan", false],
            ]);
        });
    });

    describe("askConnectionsToRescan", () => {
        afterEach(() => vi.restoreAllMocks());

        /** @param {number} status @param {object} payload */
        const answer = (status, payload) => {
            global.fetch = vi.fn().mockResolvedValue({ok: status < 400, status, json: () => Promise.resolve(payload)});
        };

        it("says who is asked", async () => {
            const success = vi.spyOn(toast, "success").mockImplementation(() => undefined);
            answer(200, {ok: true, message: "Asking connections to rescan.", data: {deduplicated: false}});

            expect(await askConnectionsToRescan({path: "/media/tv"})).toBe(true);
            expect(success).toHaveBeenCalledWith("Asking connections to rescan.");
        });

        it("reports a repeat as information and a refusal in the server's words", async () => {
            const info = vi.spyOn(toast, "info").mockImplementation(() => undefined);
            const error = vi.spyOn(toast, "error").mockImplementation(() => undefined);
            answer(200, {ok: true, message: "Already queued.", data: {deduplicated: true}});
            expect(await askConnectionsToRescan({all: "1"})).toBe(true);
            expect(info).toHaveBeenCalledWith("Already queued.");

            answer(422, {ok: false, error: "No connection covers this folder."});
            expect(await askConnectionsToRescan({path: "/elsewhere"})).toBe(false);
            expect(error).toHaveBeenCalledWith("No connection covers this folder.");
        });
    });

    describe("installScanFallbackPoll", () => {
        const activeScan = {ok: true, active: true};
        const noScan = {ok: true, active: false};
        /** @param {object} payload */
        const mockTasks = (payload) => {
            global.fetch = vi.fn().mockResolvedValue({ok: true, status: 200, json: () => Promise.resolve(payload)});
        };

        beforeEach(() => {
            vi.useFakeTimers();
            resetMercureStreamForTests();
            installFakeSharedWorker();
            startMercureStream(PAGE_URL);
            lastPort().reportLive(true);
        });

        afterEach(() => {
            resetMercureStreamForTests();
            vi.unstubAllGlobals();
        });

        it("polls nothing while push is delivering", async () => {
            global.fetch = vi.fn();

            const stop = installScanFallbackPoll(() => {});
            await vi.advanceTimersByTimeAsync(SCAN_FALLBACK_INTERVAL_MS * 3);

            expect(scanReads()).toBe(0);
            stop();
        });

        /**
         * The reason the gate moved inside the tick. It was read once at install time,
         * where a configured hub always reads as live, so a page that installed the poll
         * under a healthy hub had no timer at all when the hub died later.
         */
        it("arms on an outage that starts after the install", async () => {
            mockTasks(activeScan);
            const onState = vi.fn();

            const stop = installScanFallbackPoll(onState);
            await vi.advanceTimersByTimeAsync(SCAN_FALLBACK_INTERVAL_MS * 2);
            expect(scanReads()).toBe(0);

            pushDown();
            await vi.advanceTimersByTimeAsync(SCAN_FALLBACK_INTERVAL_MS);

            expect(scanReads()).toBe(1);
            expect(onState).toHaveBeenLastCalledWith(true);
            stop();
        });

        it("falls silent again once the connection comes back", async () => {
            mockTasks(activeScan);

            const stop = installScanFallbackPoll(vi.fn());
            pushDown();
            await vi.advanceTimersByTimeAsync(SCAN_FALLBACK_INTERVAL_MS);
            expect(scanReads()).toBe(1);

            // The reconnect costs one read of its own, and after it nothing polls again.
            pushBack();
            await vi.advanceTimersByTimeAsync(0);
            expect(scanReads()).toBe(2);

            await vi.advanceTimersByTimeAsync(SCAN_FALLBACK_INTERVAL_MS * 3);

            expect(scanReads()).toBe(2);
            stop();
        });

        it("polls slowly while push is down and self-stops once no scan is active", async () => {
            pushDown();
            mockTasks(noScan);
            const onState = vi.fn();

            installScanFallbackPoll(onState);

            await vi.advanceTimersByTimeAsync(SCAN_FALLBACK_INTERVAL_MS);
            expect(scanReads()).toBe(1);
            expect(onState).toHaveBeenLastCalledWith(false);

            // Inactive scan → the poll must tear itself down (no further ticks).
            await vi.advanceTimersByTimeAsync(SCAN_FALLBACK_INTERVAL_MS * 2);
            expect(scanReads()).toBe(1);
        });

        it("keeps polling while a scan stays active", async () => {
            pushDown();
            mockTasks(activeScan);
            const onState = vi.fn();

            const stop = installScanFallbackPoll(onState);

            await vi.advanceTimersByTimeAsync(SCAN_FALLBACK_INTERVAL_MS * 2);
            expect(scanReads()).toBe(2);
            expect(onState).toHaveBeenLastCalledWith(true);

            stop();
            await vi.advanceTimersByTimeAsync(SCAN_FALLBACK_INTERVAL_MS * 2);
            expect(scanReads()).toBe(2);
        });

        /**
         * A reconnect replays nothing, so the scan-state-changed pushes from the outage
         * are gone and the button holds whatever it showed when the hub went down.
         */
        it("rereads the scan state when the connection reopens", async () => {
            mockTasks(activeScan);
            const onState = vi.fn();

            const stop = installScanFallbackPoll(onState);
            // No tick has run, so the read below is the reconnect's rather than the poll's.
            pushDown();
            pushBack();
            await vi.advanceTimersByTimeAsync(0);

            expect(scanReads()).toBe(1);
            expect(onState).toHaveBeenLastCalledWith(true);
            stop();
        });

        it("stops rereading on reconnect once the caller has torn the fallback down", async () => {
            mockTasks(activeScan);
            const onState = vi.fn();

            installScanFallbackPoll(onState)();
            pushDown();
            pushBack();
            await vi.advanceTimersByTimeAsync(0);

            expect(scanReads()).toBe(0);
            expect(onState).not.toHaveBeenCalled();
        });
    });

    /**
     * The scan controls are never disabled while a scan runs. That is what stopped a
     * second scan action being lined up behind the first. What replaced it is a badge
     * per menu entry, so these pin that the badge is derived from the server's state
     * and that NOTHING here reaches for `setDisabled`.
     */
    describe("readScanPresetState", () => {
        afterEach(() => document.body.replaceChildren());

        it("reads the preset map the server rendered onto the button", () => {
            document.body.innerHTML = '<button id="scan-libraries-btn" '
                + `data-scan-preset-state='{"scan":"running","force-populate-plex":"queued"}'></button>`;

            expect(readScanPresetState()).toEqual({scan: "running", "force-populate-plex": "queued"});
        });

        it.each([
            ["the button is absent", ""],
            ["the attribute is missing", '<button id="scan-libraries-btn"></button>'],
            ["the attribute is not JSON", `<button id="scan-libraries-btn" data-scan-preset-state='{oops'></button>`],
            ["the attribute is a JSON array", `<button id="scan-libraries-btn" data-scan-preset-state='["scan"]'></button>`],
        ])("falls back to no state when %s", (_case, html) => {
            document.body.innerHTML = html;

            expect(readScanPresetState()).toEqual({});
        });
    });

    describe("syncScanLibrariesMenuState", () => {
        const baseOptions = [
            {value: "scan-and-update", label: "Scan & Update"},
            {value: "force-populate-plex", label: "Force Update Plex"},
        ];

        afterEach(() => document.body.replaceChildren());

        it("badges running and queued presets and leaves the rest bare", () => {
            document.body.innerHTML = '<button id="scan-libraries-btn" '
                + `data-scan-preset-state='{"scan-and-update":"running"}'></button>`;
            const menu = {setOptions: vi.fn(), setDisabled: vi.fn()};

            syncScanLibrariesMenuState(menu, baseOptions);

            const [rendered] = menu.setOptions.mock.calls[0];
            expect(rendered[0]).toEqual({value: "scan-and-update", label: "Scan & Update", badge: "Running"});
            expect(rendered[1]).toEqual({value: "force-populate-plex", label: "Force Update Plex"});
            // The whole point of the change: state is shown, never enforced.
            expect(menu.setDisabled).not.toHaveBeenCalled();
        });

        it("drops a badge again once that preset is no longer active", () => {
            document.body.innerHTML = `<button id="scan-libraries-btn" data-scan-preset-state='{}'></button>`;
            const menu = {setOptions: vi.fn()};

            syncScanLibrariesMenuState(menu, [{value: "scan-and-update", label: "Scan & Update", badge: "Queued"}]);

            expect(menu.setOptions.mock.calls[0][0][0]).toEqual({value: "scan-and-update", label: "Scan & Update"});
        });
    });

    describe("reportScanLaunch", () => {
        /** @param {unknown} payload */
        const jsonResponse = (payload) => ({ok: true, status: 200, json: () => Promise.resolve(payload)});

        beforeEach(() => {
            vi.spyOn(toast, "success").mockImplementation(() => undefined);
            vi.spyOn(toast, "info").mockImplementation(() => undefined);
            vi.spyOn(toast, "error").mockImplementation(() => undefined);
        });

        it("reports a collapsed repeat as information, not success", async () => {
            await reportScanLaunch(
                jsonResponse({ok: true, message: "This scan is already queued as job #7, so nothing was added.", data: {deduplicated: true}}),
                "Scan",
            );

            expect(toast.info).toHaveBeenCalledWith("This scan is already queued as job #7, so nothing was added.");
            expect(toast.success).not.toHaveBeenCalled();
        });

        it("reports a real launch as success", async () => {
            await reportScanLaunch(
                jsonResponse({ok: true, message: "Queued a scan of 3 folders behind the running scan.", data: {deduplicated: false}}),
                "Scan",
            );

            expect(toast.success).toHaveBeenCalledWith("Queued a scan of 3 folders behind the running scan.");
        });

        it("surfaces the server's error rather than claiming a launch", async () => {
            await reportScanLaunch(jsonResponse({ok: false, error: "No library paths configured for scan."}), "Scan");

            expect(toast.error).toHaveBeenCalledWith("No library paths configured for scan.");
            expect(toast.success).not.toHaveBeenCalled();
        });

        it("reports a request that never arrived", async () => {
            await reportScanLaunch(null, "Deep Scan & Update");

            expect(toast.error).toHaveBeenCalledWith("Deep Scan & Update could not be started. The request failed.");
        });
    });

    /**
     * The Media Table toolbar has the primary button but NOT the caret menu, so
     * initScanLibrariesMenu() early-returns there, and the launch-feedback toast
     * must be wired BEFORE that return, or a page whose button is never disabled
     * answers a press with nothing at all.
     */
    describe("initScanLibrariesMenu — launch feedback without the caret menu", () => {
        afterEach(() => document.body.replaceChildren());

        it("still toasts the outcome of a primary-button press", async () => {
            vi.spyOn(toast, "info").mockImplementation(() => undefined);
            document.body.innerHTML = '<button id="scan-libraries-btn"></button>';

            initScanLibrariesMenu();

            const button = document.getElementById("scan-libraries-btn");
            document.body.dispatchEvent(new CustomEvent("htmx:afterRequest", {
                detail: {
                    elt: button,
                    xhr: {responseText: '{"ok":true,"message":"This scan is already queued as job #7, so nothing was added.","data":{"deduplicated":true}}'},
                },
            }));
            await Promise.resolve();

            expect(toast.info).toHaveBeenCalledWith("This scan is already queued as job #7, so nothing was added.");
        });

        it("toasts the outcome of any button that names its scan, as the first scan notice's does", async () => {
            vi.spyOn(toast, "error").mockImplementation(() => undefined);
            document.body.innerHTML = '<button data-scan-launch-label="The first scan"></button><button id="other"></button>';

            initScanLibrariesMenu();

            for (const elt of document.querySelectorAll("button")) {
                document.body.dispatchEvent(new CustomEvent("htmx:afterRequest", {detail: {elt, xhr: {responseText: '{"ok":false}'}}}));
            }
            await Promise.resolve();

            expect(toast.error).toHaveBeenCalledTimes(1);
            expect(toast.error).toHaveBeenCalledWith("The first scan could not be started.");
        });
    });

    describe("initScanLibrariesMenu — the caret menu", () => {
        afterEach(() => {
            getCombobox("scan-libraries-menu")?.destroy();
            document.body.replaceChildren();
        });

        // The caret is an icon with no placeholder, so without a name a screen reader
        // announces an unnamed field.
        it("names the icon-only menu after the libraries it scans", () => {
            document.body.innerHTML = '<div id="scan-libraries-menu"></div>';

            initScanLibrariesMenu();

            expect(document.querySelector("#scan-libraries-menu .combobox-input")?.getAttribute("aria-label"))
                .toBe("More actions for all libraries");
        });

        /** @returns {string[]} */
        const values = () => (getCombobox("scan-libraries-menu")?.getOptions() ?? []).map((option) => String(option.value));

        it.each([
            [["servarr", "plex"], ["scan-and-update", "deep-scan-and-update", "ask-connections-to-rescan"]],
            [["servarr"], ["scan-and-update", "deep-scan-and-update", "ask-connections-to-rescan"]],
            [["mediainfo"], ["scan-and-update", "deep-scan-and-update"]],
        ])("offers the quick scans %j can do", (providers, expected) => {
            appState.availableProviders = providers;
            document.body.innerHTML = '<div id="scan-libraries-menu"></div>';

            initScanLibrariesMenu();

            expect(values()).toEqual(expected);
        });

        it("counts a media server the catalog adds", async () => {
            await withFakeServer(() => {
                appState.availableProviders = ["fakeserver"];
                document.body.innerHTML = '<div id="scan-libraries-menu"></div>';

                initScanLibrariesMenu();

                expect(values()).toContain("ask-connections-to-rescan");
            });
        });

        it("offers Change Location where the container asks for it and sends the event", async () => {
            appState.availableProviders = ["servarr"];
            document.body.innerHTML = '<div id="scan-libraries-menu" data-change-location></div>';
            const asked = vi.fn();
            document.body.addEventListener(CHANGE_LOCATION_EVENT, asked, {once: true});

            initScanLibrariesMenu();

            expect(values()).toEqual(["scan-and-update", "deep-scan-and-update", "ask-connections-to-rescan", "change-location"]);
            getCombobox("scan-libraries-menu")?.setValue("change-location");
            await vi.waitFor(() => expect(asked).toHaveBeenCalledTimes(1));
        });

        // A save answers with the whole list, so the container is a new element each time.
        it("builds the menu again for a container a swap drew, and badges the new one", () => {
            appState.availableProviders = [];
            document.body.innerHTML = '<div id="scan-libraries-menu"></div>';
            initScanLibrariesMenu();
            document.body.innerHTML = '<div id="scan-libraries-menu"></div>'
                + `<div id="scan-libraries-btn-wrap"><button id="scan-libraries-btn" data-scan-preset-state='{"scan-and-update":"running"}'></button></div>`;
            initScanLibrariesMenu();
            document.body.dispatchEvent(new CustomEvent("htmx:afterSwap", {detail: {target: document.getElementById("scan-libraries-btn-wrap")}}));

            expect(document.querySelector("#scan-libraries-menu .combobox-input")).not.toBeNull();
            expect(getCombobox("scan-libraries-menu")?.getOptions()[0].badge).toBe("Running");
        });

        it("asks the connections of every library", async () => {
            appState.availableProviders = ["servarr"];
            document.body.innerHTML = '<div id="scan-libraries-menu"></div>';
            global.fetch = vi.fn().mockResolvedValue({ok: true, status: 200, json: () => Promise.resolve({ok: true, message: "Asking connections to rescan.", data: {}})});

            initScanLibrariesMenu();
            getCombobox("scan-libraries-menu")?.setValue("ask-connections-to-rescan");
            await vi.waitFor(() => expect(global.fetch).toHaveBeenCalled());

            const [endpoint, init] = vi.mocked(global.fetch).mock.calls[0];
            expect(endpoint).toBe("/ui/media/ask-connections-to-rescan");
            expect(JSON.parse(init.body)).toEqual({all: "1"});
        });
    });
});
