/**
 * Add to Preset in the templates view: the rows a builder holds once templates are added to
 * the end of them. Nothing is saved here.
 */

/**
 * @typedef {"column"|"filter"|"style"} TemplateType
 * @typedef {{rows: Array<*>, added: number, skipped: number}} TemplateAddition
 *   the builder's rows with the templates after them, how many rows the templates gave, and how
 *   many of their columns the preset already held
 */

/** @param {TemplateType} type @param {*} template @returns {Array<*>} */
function templateRows(type, template) {
    const config = template?.config;
    const rows = type === "column" ? config : type === "filter" ? config?.rules : config?.styles;
    return Array.isArray(rows) ? rows : [];
}

/** @param {*} value @returns {boolean} */
const isEmptyList = (value) => !Array.isArray(value) || value.length === 0;

/**
 * Whether a row is one a new preset starts with, which nobody has filled in.
 *
 * @param {TemplateType} type
 * @param {*} row
 * @returns {boolean}
 */
function isBlank(type, row) {
    if (type === "style") {
        return [row?.columns, row?.values, row?.when].every(isEmptyList)
            && Object.values(row?.decoration ?? {}).every((part) => part === "" || part === false);
    }
    return String((type === "column" ? row?.key : row?.source) || "") === "";
}

/**
 * Starts a new group after the rows held. A save drops a condition with no field, so the last
 * complete one carries the OR as well.
 *
 * @param {Array<*>} rows
 */
function endGroup(rows) {
    const complete = rows.findLastIndex((rule) => rule?.source && rule?.field);
    for (const index of new Set([complete, rows.length - 1])) {
        if (index >= 0) {
            rows[index] = {...rows[index], connector: "or"};
        }
    }
}

/**
 * Adds templates to the rows a builder holds. The rows held come first, so they win.
 *
 * A style or a filter rule loses its id, because a template added twice repeats its ids. A
 * column the preset already holds is left out, and an added column is not pinned and sorts
 * nothing. Each filter template is a group of its own, joined with OR.
 *
 * @param {TemplateType} type
 * @param {Array<*>} held
 * @param {Array<*>} templates
 * @returns {TemplateAddition} the rows as they were when the templates add none
 */
export function withTemplatesAdded(type, held, templates) {
    const rows = held.filter((row) => !isBlank(type, row));
    let added = 0;
    let skipped = 0;
    for (const template of templates) {
        const incoming = templateRows(type, template);
        if (type === "filter" && incoming.length > 0) {
            endGroup(rows);
        }
        for (const row of incoming) {
            if (type === "column") {
                if (rows.some((column) => column.key === row.key)) {
                    skipped++;
                    continue;
                }
                const {sort: _sort, ...column} = structuredClone(row);
                rows.push({...column, pinned: false});
            } else {
                const {id: _id, ...rest} = structuredClone(row);
                rows.push(rest);
            }
            added++;
        }
    }
    return {rows: added > 0 ? rows : held, added, skipped};
}
