/**
 * Coalescing for the Edit Tracks modal's reactive syncs.
 *
 * The editor drives its rows through their real controls, so a mutation driven from code,
 * such as a bulk apply, an undo or a reset, dispatches an input or change event per row. Each
 * of those reaches delegated listeners that rescan the whole modal, matching every track,
 * rebuilding the selector buttons and recounting the changed files. Mutating N rows therefore
 * costs N full rescans, and a folder selection of up to 250 files freezes the page for
 * seconds.
 *
 * `batchEditorMutation` marks the span of one logical operation. A listener routes its rescan
 * through `syncOrDefer`, which runs it at once outside a batch, so a lone hand edit stays
 * synchronous, and otherwise collapses every request under the same key into one run when the
 * outermost batch finishes.
 */

let depth = 0;

/** @type {Map<string, () => void>} */
const deferred = new Map();

/**
 * Runs `fn` as one editor mutation. A reactive sync requested while it runs is held back and
 * run once, after the outermost batch completes.
 *
 * @template T
 * @param {() => T} fn
 * @returns {T}
 */
function batchEditorMutation(fn) {
    depth++;
    try {
        return fn();
    } finally {
        depth--;
        if (depth === 0 && deferred.size > 0) {
            const pending = [...deferred.values()];
            deferred.clear();
            pending.forEach((task) => task());
        }
    }
}

/**
 * Runs `fn` now, or once at the end of the current batch. Repeated requests under one key
 * inside a batch collapse to the last one.
 *
 * @param {string} key
 * @param {() => void} fn
 */
function syncOrDefer(key, fn) {
    if (depth === 0) {
        fn();
        return;
    }
    deferred.set(key, fn);
}

/**
 * Whether an editor mutation driven from code, which is a bulk apply, an undo or a reset, is
 * in flight.
 *
 * The title-format recompute reads it to tell a hand edit from a batched restore or bulk
 * write, so it resets a row's format to Manual on the first alone.
 * @returns {boolean}
 */
function isBatching() {
    return depth > 0;
}

export {batchEditorMutation, syncOrDefer, isBatching};
