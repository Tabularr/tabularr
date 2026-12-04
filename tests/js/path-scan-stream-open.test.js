/**
 * A scan of one folder can finish before the page's live-updates stream opens, and a stream
 * that opens replays nothing, so its pushes reached nobody and the table said "Scanning…" for
 * good. The table is read once when the stream opens while a path scan is pending.
 *
 * The real detail panel and filters run, and only the stream and the fetch are stand-ins. A
 * table read is seen by the reason `submitFilters()` records for the fetch it starts.
 */
import {beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {Array<() => void>} */
const openHandlers = [];

vi.mock("app/mercure-stream", async (importOriginal) => ({
    ...(/** @type {object} */ (await importOriginal())),
    onMercureOpen: vi.fn((/** @type {() => void} */ handler) => {
        openHandlers.push(handler);
        return () => {
        };
    }),
}));
vi.mock("app/presets", async (importOriginal) => ({
    ...(/** @type {object} */ (await importOriginal())),
    fetchTable: vi.fn(),
}));

/** @type {any} */ let state;

beforeAll(async () => {
    state = await import("app/state");
    await import("app/detail-panel");
});

beforeEach(() => {
    state.appState._nextTableFetchReason = "";
});

/** Opens the stream for every module that listens for it. */
function openStream() {
    for (const handler of openHandlers) {
        handler();
    }
}

describe("a path scan when the live-updates stream opens", () => {
    it("reads the table once when a path scan is pending", () => {
        state.appState._pendingScanPath = "/srv/media/Movies/Northern Lantern (2024)";

        openStream();

        expect(state.appState._nextTableFetchReason).toBe("submitFilters");
        state.appState._pendingScanPath = null;
    });

    it("reads nothing when no path scan is pending", () => {
        state.appState._pendingScanPath = null;

        openStream();

        expect(state.appState._nextTableFetchReason).toBe("");
    });
});
