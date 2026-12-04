/**
 * Edit Tracks. Coalescing for the modal's reactive syncs.
 *
 * Mirrors: web/assets/js/app/track-editor-batch.js
 *
 * The editor drives its rows through their real controls, so a bulk apply,
 * an undo or a reset dispatches one event per row, and each of those reaches a
 * delegated listener that rescans the whole modal. Mutating N rows therefore
 * costs O(N) full rescans. A folder selection of 250 files froze the page for
 * seconds. This module is the fix, so the tests count runs, not values.
 */

import {beforeEach, describe, expect, it, vi} from "vitest";

/** @type {any} */ let batch;

beforeEach(async () => {
    // `depth` and the deferred map live in module scope; a leaked batch would
    // silently swallow the next test's synchronous syncs.
    vi.resetModules();
    batch = await import("app/track-editor-batch");
});

describe("outside a batch", () => {
    it("runs a sync straight away, so a lone hand-edit stays synchronous", () => {
        const runs = [];

        batch.syncOrDefer("rescan", () => runs.push("rescan"));

        expect(runs).toEqual(["rescan"]);
        expect(batch.isBatching()).toBe(false);
    });

    it("runs every request, even repeats under the same key", () => {
        let runs = 0;

        batch.syncOrDefer("rescan", () => { runs++; });
        batch.syncOrDefer("rescan", () => { runs++; });

        expect(runs).toBe(2);
    });
});

describe("inside a batch", () => {
    it("holds a sync back until the batch finishes", () => {
        const order = [];

        batch.batchEditorMutation(() => {
            batch.syncOrDefer("rescan", () => order.push("rescan"));
            order.push("mutated");
        });

        expect(order).toEqual(["mutated", "rescan"]);
    });

    /** The whole point: N row mutations cost one rescan, not N. */
    it("collapses every request under one key into a single run", () => {
        let runs = 0;

        batch.batchEditorMutation(() => {
            for (let index = 0; index < 250; index++) {
                batch.syncOrDefer("rescan", () => { runs++; });
            }
        });

        expect(runs).toBe(1);
    });

    /**
     * Collapsing keeps the LAST request, not the first: each one closes over
     * the state as it stood when it was made, and only the final state is worth
     * rendering.
     */
    it("keeps the last request under a key, not the first", () => {
        const seen = [];

        batch.batchEditorMutation(() => {
            batch.syncOrDefer("rescan", () => seen.push("first"));
            batch.syncOrDefer("rescan", () => seen.push("last"));
        });

        expect(seen).toEqual(["last"]);
    });

    it("keeps distinct syncs distinct, running each once", () => {
        const seen = [];

        batch.batchEditorMutation(() => {
            batch.syncOrDefer("match", () => seen.push("match"));
            batch.syncOrDefer("count", () => seen.push("count"));
            batch.syncOrDefer("match", () => seen.push("match"));
        });

        expect(seen).toEqual(["match", "count"]);
    });

    it("hands back what the mutation returned", () => {
        expect(batch.batchEditorMutation(() => 42)).toBe(42);
    });

    /**
     * The title-format recompute uses this to tell a genuine hand-edit apart
     * from a batched restore, so it only resets a row's format to Manual on the
     * former.
     */
    it("reports that a programmatic mutation is in flight only while one is", () => {
        expect(batch.isBatching()).toBe(false);

        batch.batchEditorMutation(() => {
            expect(batch.isBatching()).toBe(true);
        });

        expect(batch.isBatching()).toBe(false);
    });
});

describe("nested batches", () => {
    it("defers until the outermost batch finishes, not the inner one", () => {
        const order = [];

        batch.batchEditorMutation(() => {
            batch.batchEditorMutation(() => {
                batch.syncOrDefer("rescan", () => order.push("rescan"));
            });
            order.push("still inside");
        });

        expect(order).toEqual(["still inside", "rescan"]);
    });

    it("collapses requests made at different depths under one key", () => {
        let runs = 0;

        batch.batchEditorMutation(() => {
            batch.syncOrDefer("rescan", () => { runs++; });
            batch.batchEditorMutation(() => batch.syncOrDefer("rescan", () => { runs++; }));
        });

        expect(runs).toBe(1);
    });

    it("still reports batching from inside a nested batch", () => {
        batch.batchEditorMutation(() => {
            batch.batchEditorMutation(() => {
                expect(batch.isBatching()).toBe(true);
            });
            expect(batch.isBatching()).toBe(true);
        });
    });
});

describe("when a mutation throws", () => {
    /**
     * A leaked depth would swallow every later sync silently. The modal would
     * simply stop reacting. So the counter has to unwind on the way out.
     */
    it("still unwinds, so the editor does not go permanently deaf", () => {
        expect(() => batch.batchEditorMutation(() => {
            throw new Error("row vanished");
        })).toThrow("row vanished");

        expect(batch.isBatching()).toBe(false);

        const runs = [];
        batch.syncOrDefer("rescan", () => runs.push("rescan"));
        expect(runs).toEqual(["rescan"]);
    });

    it("still runs the syncs that were already requested", () => {
        const runs = [];

        expect(() => batch.batchEditorMutation(() => {
            batch.syncOrDefer("rescan", () => runs.push("rescan"));
            throw new Error("row vanished");
        })).toThrow();

        expect(runs).toEqual(["rescan"]);
    });
});

describe("across batches", () => {
    /** A key's deferred entry belongs to its own batch, never to the next one. */
    it("does not carry a spent request into the next batch", () => {
        let runs = 0;

        batch.batchEditorMutation(() => batch.syncOrDefer("rescan", () => { runs++; }));
        expect(runs).toBe(1);

        batch.batchEditorMutation(() => {
            // Nothing requested this time.
        });

        expect(runs).toBe(1);
    });
});
