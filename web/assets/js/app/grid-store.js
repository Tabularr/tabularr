/**
 * The media grid's row state: what each row draws besides its cells.
 *
 * A row is keyed by its file id, or by its path for a folder row. Features change a row
 * through set() and setMany(), and the store tells its listener once per change, which is
 * how the grid knows to draw again. Nothing reads row state from the page, because no row
 * is in it.
 *
 * Selection has its own source, the app's selection model, which the selection feature hands
 * the store through setSelection(). The store asks it per drawn row rather than copying it,
 * so a select all over every row writes nothing here.
 */

/** @typedef {"checked" | "indeterminate" | "unchecked"} CheckState */

/**
 * @typedef {object} RowState
 * @property {boolean} [selected]
 * @property {boolean} [focused] the row a pointer gesture or the detail panel points at
 * @property {boolean} [hovered]
 * @property {string} [lane] the task status the lane draws, as a row's `data-row-status`
 *     names it, such as "scanning" or "failed"
 * @property {string} [taskJobId] the run the lane's task state belongs to
 * @property {string} [taskLabel] the name of that run's task
 * @property {string} [taskIcon] the icon of that run's task
 * @property {string} [taskReason] what the run did to the file, or why it left it
 * @property {string} [laneIcon] the icon the lane's chip shows in place of its state's glyph
 * @property {string} [laneLabel] what the lane's label says when it opens
 * @property {number} [laneLabelAt] when the label last opened, on the `performance.now()` clock
 * @property {number} [laneLabelMs] how long the label holds open before it closes
 * @property {number} [flashAt] when a live update last changed the row, which it flashes for
 * @property {string} [badge] markup a folder row's cell ends with, such as a run's total there
 * @property {boolean} [dimmed]
 * @property {boolean} [collapsed] a folder row whose files the grid hides
 * @property {{remove?: boolean, name?: string}} [pending] a change the table makes at once and
 *     the server has not confirmed: a row on its way out, or a new name, which the row's live
 *     update or its task's end settles
 * @property {boolean} [dropTarget] a folder row a drag of files from another program is
 *     over, which a drop would land in
 */

export class GridStore {
    /** @param {() => void} onChange */
    constructor(onChange) {
        /** @type {Map<string, RowState>} */
        this.rows = new Map();
        this.onChange = onChange;
        /** @type {((row: import("app/grid-blocks").GridRow) => CheckState) | null} */
        this.selection = null;
    }

    /**
     * Hands the store the source of every row's check state, or null to read the rows'
     * own `selected` again.
     *
     * @param {((row: import("app/grid-blocks").GridRow) => CheckState) | null} source
     */
    setSelection(source) {
        this.selection = source;
        this.onChange();
    }

    /**
     * A row's check state: from the selection source when one is set, else from its
     * `selected`.
     *
     * @param {import("app/grid-blocks").GridRow} row
     * @returns {CheckState}
     */
    checkState(row) {
        if (this.selection !== null) {
            return this.selection(row);
        }
        return this.get(row.id).selected ? "checked" : "unchecked";
    }

    /** Tells the listener that a source the store reads changed, such as the selection. */
    changed() {
        this.onChange();
    }

    /**
     * @param {number | string} id
     * @returns {RowState}
     */
    get(id) {
        return this.rows.get(String(id)) || EMPTY;
    }

    /**
     * Merges a change into one row. A value of undefined or false removes that key.
     *
     * @param {number | string} id
     * @param {RowState} patch
     */
    set(id, patch) {
        if (this.apply(String(id), patch)) {
            this.onChange();
        }
    }

    /**
     * @param {Iterable<number | string>} ids
     * @param {RowState} patch
     */
    setMany(ids, patch) {
        let changed = false;
        for (const id of ids) {
            changed = this.apply(String(id), patch) || changed;
        }
        if (changed) {
            this.onChange();
        }
    }

    /**
     * Every row with state, as its key and its state.
     *
     * @returns {IterableIterator<[string, RowState]>}
     */
    entries() {
        return this.rows.entries();
    }

    /**
     * Removes a key from every row that has it, such as the hover when the pointer leaves.
     *
     * @param {keyof RowState} key
     */
    clearKey(key) {
        let changed = false;
        for (const [id, state] of this.rows) {
            if (key in state) {
                changed = this.apply(id, {[key]: undefined}) || changed;
            }
        }
        if (changed) {
            this.onChange();
        }
    }

    /**
     * @param {string} id
     * @param {RowState} patch
     * @returns {boolean} whether anything changed
     */
    apply(id, patch) {
        const before = this.rows.get(id) || EMPTY;
        /** @type {Record<string, unknown>} */
        const next = {...before};
        let changed = false;
        for (const [key, value] of Object.entries(patch)) {
            if (value === undefined || value === false) {
                if (key in next) {
                    delete next[key];
                    changed = true;
                }
            } else if (next[key] !== value) {
                next[key] = value;
                changed = true;
            }
        }
        if (!changed) {
            return false;
        }
        if (Object.keys(next).length === 0) {
            this.rows.delete(id);
        } else {
            this.rows.set(id, /** @type {RowState} */ (next));
        }
        return true;
    }
}

/** @type {RowState} */
const EMPTY = Object.freeze({});
