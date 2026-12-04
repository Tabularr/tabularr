/**
 * What a merge of saved style or column presets holds, and which presets its order matters for.
 *
 * Every function is pure. `app/preset-merge` draws the result and saves it.
 */

/**
 * @typedef {{id: string, name: string, styles?: Array<*>, columns?: Array<*>, is_hidden?: boolean, notes?: string[]}} MergePreset
 * @typedef {{preset: MergePreset, start: number, added: number, repeated: number}} MergePart
 *   the rows one preset gives the result, from `start`, and how many it repeats
 * @typedef {{rows: Array<*>, parts: MergePart[]}} MergeResult
 * @typedef {{first: MergePreset, second: MergePreset, columns: Array<{source: string, field: string}>}} StyleOverlap
 */

/**
 * Every preset's styles in order. A style keeps all it holds, and one whose id an earlier style
 * has takes a new one, because the builder finds a style by its id.
 *
 * @param {MergePreset[]} presets
 * @returns {MergeResult}
 */
export function mergedStyles(presets) {
    const taken = new Set();
    /** @type {Array<*>} */
    const rows = [];
    const parts = presets.map((preset) => {
        const start = rows.length;
        for (const style of preset.styles ?? []) {
            const base = String(style?.id || "style");
            let id = base;
            for (let copy = 2; taken.has(id); copy++) {
                id = base + "_" + copy;
            }
            taken.add(id);
            rows.push({...structuredClone(style), id});
        }
        return {preset, start, added: rows.length - start, repeated: 0};
    });
    return {rows, parts};
}

/**
 * Every preset's columns in order, each column once with all the first preset that holds it
 * gives it. A column any preset shows is shown. The pins come from the first preset, and the
 * sort from the first preset that has one.
 *
 * @param {MergePreset[]} presets
 * @returns {MergeResult}
 */
export function mergedColumns(presets) {
    /** @type {Map<string, *>} */
    const held = new Map();
    /** @type {Array<*>} */
    const rows = [];
    let sorted = false;
    const parts = presets.map((preset, position) => {
        const start = rows.length;
        let repeated = 0;
        for (const column of preset.columns ?? []) {
            const key = String(column?.key || "");
            const shown = column?.enabled !== false;
            let row = held.get(key);
            if (row) {
                repeated++;
                row.enabled = row.enabled || shown;
            } else {
                const {sort: _sort, ...rest} = structuredClone(column);
                row = {...rest, enabled: shown, pinned: position === 0 && Boolean(column.pinned)};
                held.set(key, row);
                rows.push(row);
            }
            if (!sorted && shown && (column.sort === "asc" || column.sort === "desc")) {
                row.sort = column.sort;
                sorted = true;
            }
        }
        return {preset, start, added: rows.length - start, repeated};
    });
    return {rows, parts};
}

/**
 * @param {"column"|"style"} kind
 * @param {MergePreset[]} presets
 * @returns {MergeResult}
 */
export function mergedPresets(kind, presets) {
    return kind === "style" ? mergedStyles(presets) : mergedColumns(presets);
}

/**
 * Whether two styles can mark the same track of a column. Two numbered tracks that differ
 * cannot, and the last track can be any number. A column without tracks reads no track.
 *
 * @param {*} a
 * @param {*} b
 * @returns {boolean}
 */
function tracksMeet(a, b) {
    return typeof a?.track !== "number" || typeof b?.track !== "number" || a.track === b.track;
}

/**
 * The columns two presets can both mark a value of, for each pair of presets that share one. A
 * pair that shares none draws the same in either order, because a value's look comes from the
 * styles of its own column.
 *
 * @param {MergePreset[]} presets
 * @param {(source: string) => boolean} hasTracks whether a source holds several tracks
 * @returns {StyleOverlap[]} in the order of the presets
 */
export function styleOverlaps(presets, hasTracks) {
    /** @type {StyleOverlap[]} */
    const overlaps = [];
    const active = presets.map((preset) => (preset.styles ?? []).filter((style) => style?.enabled !== false));
    presets.forEach((second, j) => presets.slice(0, j).forEach((first, i) => {
        /** @type {Map<string, {source: string, field: string}>} */
        const shared = new Map();
        for (const a of active[i]) {
            const keys = new Set((a.columns ?? []).map((/** @type {*} */ column) => column.source + "." + column.field));
            for (const b of active[j]) {
                for (const {source, field} of b.columns ?? []) {
                    if (keys.has(source + "." + field) && (tracksMeet(a, b) || !hasTracks(source))) {
                        shared.set(source + "." + field, {source, field});
                    }
                }
            }
        }
        if (shared.size > 0) {
            overlaps.push({first, second, columns: [...shared.values()]});
        }
    }));
    return overlaps;
}

/**
 * The pairs of presets a merge makes the table try in the other order. The merged preset stands
 * in one place, so a part can move past a preset that is no part.
 *
 * @param {MergePreset[]} before the presets the table tries now, in order
 * @param {MergePreset[]} after the presets it tries once merged, with the parts in merge order
 *   where the merged preset stands
 * @param {MergePreset[]} parts
 * @param {(source: string) => boolean} hasTracks
 * @returns {StyleOverlap[]} the pairs that share a column, the one tried first after the merge first
 */
export function reorderedPairs(before, after, parts, hasTracks) {
    /** @type {StyleOverlap[]} */
    const pairs = [];
    const others = before.filter((preset) => !parts.includes(preset));
    for (const other of others) {
        for (const part of parts.filter((preset) => before.includes(preset))) {
            const led = before.indexOf(other) < before.indexOf(part);
            const leads = after.indexOf(other) < after.indexOf(part);
            if (led !== leads && after.includes(other) && after.includes(part)) {
                pairs.push(...styleOverlaps(leads ? [other, part] : [part, other], hasTracks));
            }
        }
    }
    return pairs;
}

/**
 * The presets the table shows once a merge takes the place of its parts: the merged preset
 * where the first part was, and no part.
 *
 * @param {string[]} shown
 * @param {string[]} partIds
 * @param {string} mergedId
 * @returns {string[]} the same ids when the table shows none of the parts
 */
export function shownAfterMerge(shown, partIds, mergedId) {
    const place = shown.findIndex((id) => partIds.includes(id));
    return shown.flatMap((id, index) => {
        if (index === place) {
            return [mergedId];
        }
        return partIds.includes(id) ? [] : [id];
    });
}
