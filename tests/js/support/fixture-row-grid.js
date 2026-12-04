/**
 * A stand-in canvas grid over the `tr.media-row` rows a test writes into the page.
 *
 * The lane reaches a file's row through the grid: app/row-status reads and writes a row's task
 * state in the grid's row store and the server's facts from the row the grid holds. The suites
 * that drive the task events write their files as rows with `data-*` attributes and assert on
 * those attributes, so this grid holds those rows and keeps each row's task state in its
 * attributes: `lane` in `data-row-status`, `taskJobId` in `data-task-job-id`, `taskLabel` in
 * `data-task-label` and `taskReason` in `data-task-reason`. Any other key is kept beside them.
 * row-status-grid.test.js covers the real row store.
 *
 * Use: vi.mock("app/media-grid", async (importOriginal) => ({...(await importOriginal()),
 *     getMediaGrid: () => fixtureRowGrid()}));
 */

const ATTRIBUTES = Object.freeze({
    lane: "data-row-status", taskJobId: "data-task-job-id", taskLabel: "data-task-label", taskReason: "data-task-reason",
});

/** The other keys of each row's state, by file id. @type {Map<string, Record<string, unknown>>} */
const others = new Map();

/** @returns {HTMLElement[]} */
function rows() {
    return /** @type {HTMLElement[]} */ (Array.from(document.querySelectorAll("tr.media-row[data-row-id]")));
}

/** @param {string} id */
function rowOf(id) {
    return rows().find((row) => row.getAttribute("data-row-id") === id) ?? null;
}

/** @param {HTMLElement} row */
function stateOf(row) {
    /** @type {Record<string, unknown>} */
    const state = {...(others.get(String(row.getAttribute("data-row-id"))) ?? {})};
    for (const [key, name] of Object.entries(ATTRIBUTES)) {
        const value = row.getAttribute(name);
        if (value !== null) {
            state[key] = value;
        }
    }
    return state;
}

/** @param {HTMLElement} row */
function heldRow(row) {
    const flag = (/** @type {string} */ name) => row.getAttribute(name) === "1";
    const match = row.getAttribute("data-filter-match");
    return {
        id: Number(row.getAttribute("data-row-id")),
        kind: "file",
        attrs: {
            file_path: row.getAttribute("data-file-path") ?? "",
            placeholder: row.hasAttribute("data-placeholder"),
            missing: flag("data-deleted"),
            stale: flag("data-stale"),
            filter_match: match === null ? null : match === "1",
            filter_stopped: match === "stopped",
        },
        cells: [],
    };
}

const store = {
    /** @param {number | string} id */
    get(id) {
        const row = rowOf(String(id));
        return row ? stateOf(row) : {...(others.get(String(id)) ?? {})};
    },
    /** @param {number | string} id @param {Record<string, unknown>} patch */
    set(id, patch) {
        const key = String(id);
        const row = rowOf(key);
        const other = others.get(key) ?? {};
        for (const [name, value] of Object.entries(patch)) {
            const attribute = /** @type {Record<string, string>} */ (ATTRIBUTES)[name];
            const gone = value === undefined || value === false;
            if (attribute && row) {
                if (gone) {
                    row.removeAttribute(attribute);
                } else {
                    row.setAttribute(attribute, String(value));
                }
            } else if (gone) {
                delete other[name];
            } else {
                other[name] = value;
            }
        }
        others.set(key, other);
    },
    /** @param {Iterable<number | string>} ids @param {Record<string, unknown>} patch */
    setMany(ids, patch) {
        for (const id of ids) {
            this.set(id, patch);
        }
    },
    *entries() {
        for (const row of rows()) {
            yield [String(row.getAttribute("data-row-id")), stateOf(row)];
        }
    },
};

const grid = {
    store,
    /** @param {number | string} id */
    indexOfId(id) {
        return rows().findIndex((row) => row.getAttribute("data-row-id") === String(id));
    },
    /** @param {number} index */
    rowAt(index) {
        const row = rows()[index];
        return row ? heldRow(row) : null;
    },
    *heldRows() {
        for (const row of rows()) {
            yield heldRow(row);
        }
    },
};

/** The grid over the page's fixture rows, or null while the page has none. */
export function fixtureRowGrid() {
    return rows().length > 0 ? grid : null;
}

/** Forgets the state kept beside the attributes, between tests. */
export function resetFixtureRowGrid() {
    others.clear();
}
