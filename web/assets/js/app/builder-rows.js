/**
 * The row list the preset builders share. A row's controls are built when the row is near the
 * screen, so a preset of hundreds of rows opens as fast as a short one, and an edit can redraw
 * one row.
 *
 * A row away from the screen is an empty element of the row's height. Drag and drop, the row
 * numbers and the order of the rows read it as any other row. Without `IntersectionObserver`
 * every row is drawn at once.
 */

/** The height an undrawn row takes until it has been drawn once. */
const ROW_HEIGHT = 40;

/** How far past the visible rows the list draws, in pixels. A Tab press always lands on a drawn row. */
const DRAW_MARGIN = 800;

/** The scroll box a builder's rows sit in. */
const SCROLLER = ".shared-builder-body, .shared-builder-templates-preview-rows, .modal-body";

/**
 * @typedef {{
 *   id: (item: *, index: number) => string,
 *   html: (item: *, index: number, list: RowList) => string,
 *   mount?: (row: HTMLElement, item: *, list: RowList) => void,
 *   release?: (row: HTMLElement) => void,
 *   renumber?: (row: HTMLElement, index: number, list: RowList) => void,
 *   afterHtml?: (item: *, index: number, list: RowList) => string,
 *   rowClass: string,
 *   idAttribute?: string,
 * }} BuilderRowsHost
 *
 * @typedef {{container: HTMLElement, items: Array<*>, heights: Map<string, number>, observer: IntersectionObserver|null}} RowList
 */

/**
 * Creates the row lists of one builder. The host draws a row as HTML with one root element that
 * carries `rowClass` and the id attribute, then mounts its controls.
 *
 * @param {BuilderRowsHost} host
 */
export function createBuilderRows(host) {
    const idAttribute = host.idAttribute || "data-rule-id";
    const rowSelector = "." + host.rowClass.split(" ")[0];
    /** @type {WeakMap<HTMLElement, RowList>} */
    const lists = new WeakMap();
    /** @type {WeakSet<Element>} the row elements whose controls are built */
    const drawn = new WeakSet();

    /** @param {HTMLElement} container @returns {HTMLElement[]} */
    const rowsOf = (container) => /** @type {HTMLElement[]} */ ([...container.querySelectorAll(rowSelector)]);

    /** @param {HTMLElement} container @param {string} id @returns {HTMLElement|null} */
    const rowOf = (container, id) => rowsOf(container).find((row) => row.getAttribute(idAttribute) === id) || null;

    /** @param {RowList} list @param {number} index @returns {HTMLElement} */
    const placeholder = (list, index) => {
        const id = host.id(list.items[index], index);
        const row = document.createElement("div");
        row.className = host.rowClass + " shared-builder-row--placeholder";
        row.setAttribute(idAttribute, id);
        row.style.height = (list.heights.get(id) || ROW_HEIGHT) + "px";
        return row;
    };

    /** @param {RowList} list @param {number} index @returns {HTMLElement} the row with its controls */
    const build = (list, index) => {
        const holder = document.createElement("template");
        holder.innerHTML = host.html(list.items[index], index, list).trim();
        const row = /** @type {HTMLElement} */ (holder.content.firstElementChild);
        drawn.add(row);
        return row;
    };

    /** @param {RowList} list @param {HTMLElement} row the placeholder or row it replaces @param {number} index */
    const draw = (list, row, index) => {
        const fresh = build(list, index);
        list.observer?.unobserve(row);
        if (drawn.has(row)) {
            host.release?.(row);
        }
        row.replaceWith(fresh);
        host.mount?.(fresh, list.items[index], list);
        return fresh;
    };

    /** @param {RowList} list @param {Element} row */
    const indexOf = (list, row) => {
        const id = row.getAttribute(idAttribute);
        return list.items.findIndex((item, index) => host.id(item, index) === id);
    };

    /** @param {HTMLElement} container @returns {IntersectionObserver|null} */
    const observe = (container) => {
        if (typeof IntersectionObserver !== "function") {
            return null;
        }
        const observer = new IntersectionObserver((entries) => {
            const list = lists.get(container);
            if (!list || list.observer !== observer) {
                return;
            }
            entries.forEach((entry) => {
                const index = entry.isIntersecting && !drawn.has(entry.target) ? indexOf(list, entry.target) : -1;
                if (index >= 0) {
                    draw(list, /** @type {HTMLElement} */ (entry.target), index);
                }
            });
        }, {root: container.closest(SCROLLER), rootMargin: DRAW_MARGIN + "px 0px"});
        return observer;
    };

    /** @param {HTMLElement} container @returns {Map<string, number>} the heights of the drawn rows by id */
    const heightsOf = (container) => {
        const heights = new Map(lists.get(container)?.heights || []);
        rowsOf(container).filter((row) => drawn.has(row)).forEach((row) => {
            if (row.offsetHeight > 0) {
                heights.set(String(row.getAttribute(idAttribute)), row.offsetHeight);
            }
        });
        return heights;
    };

    /**
     * The range of rows to draw at once, so the rows on screen are never empty.
     *
     * @param {RowList} list
     * @returns {[number, number]}
     */
    const visibleRange = (list) => {
        if (list.observer === null) {
            return [0, list.items.length];
        }
        const scroller = /** @type {HTMLElement|null} */ (list.container.closest(SCROLLER));
        const top = scroller ? Math.max(0, scroller.getBoundingClientRect().top - list.container.getBoundingClientRect().top) : 0;
        const bottom = top + (scroller?.clientHeight || window.innerHeight);
        let from = list.items.length;
        let to = 0;
        let offset = 0;
        list.items.forEach((item, index) => {
            const height = list.heights.get(host.id(item, index)) || ROW_HEIGHT;
            if (offset + height >= top && offset <= bottom) {
                from = Math.min(from, index);
                to = index + 1;
            }
            offset += height;
        });
        return from < to ? [from, to] : [0, Math.min(list.items.length, 20)];
    };

    /**
     * Draws the whole list. Focus stays on the control that has it, and the scroll position
     * stays.
     *
     * @param {HTMLElement} container
     * @param {Array<*>} items
     */
    const render = (container, items) => {
        const heights = heightsOf(container);
        const restoreFocus = focusKeeper(container, idAttribute, rowSelector);
        const scroller = /** @type {HTMLElement|null} */ (container.closest(SCROLLER));
        const scrollTop = scroller?.scrollTop || 0;
        release(container);

        /** @type {RowList} */
        const list = {container, items: [...items], heights, observer: observe(container)};
        lists.set(container, list);
        const [from, to] = visibleRange(list);
        const fragment = document.createDocumentFragment();
        const mounts = [];
        list.items.forEach((item, index) => {
            const row = index >= from && index < to ? build(list, index) : placeholder(list, index);
            fragment.appendChild(row);
            if (drawn.has(row)) {
                mounts.push([row, item]);
            }
            const after = host.afterHtml?.(item, index, list) || "";
            if (after !== "") {
                const holder = document.createElement("template");
                holder.innerHTML = after;
                fragment.appendChild(holder.content);
            }
        });
        container.replaceChildren(...fragment.childNodes);
        mounts.forEach(([row, item]) => host.mount?.(row, item, list));
        rowsOf(container).filter((row) => !drawn.has(row)).forEach((row) => list.observer?.observe(row));
        if (scroller && scroller.scrollTop !== scrollTop) {
            scroller.scrollTop = scrollTop;
        }
        restoreFocus();
    };

    /**
     * Brings the list in step after rows were added, removed, or moved. A row that stays keeps
     * its element and its controls.
     *
     * @param {HTMLElement} container
     * @param {Array<*>} items
     */
    const sync = (container, items) => {
        const list = lists.get(container);
        if (!list) {
            render(container, items);
            return;
        }
        list.items = [...items];
        // What `afterHtml` drew between the rows is drawn again once they stand in order.
        [...container.children].filter((child) => !child.matches(rowSelector)).forEach((child) => child.remove());
        const existing = new Map(rowsOf(container).map((row) => [row.getAttribute(idAttribute), row]));
        const ids = list.items.map((item, index) => host.id(item, index));
        existing.forEach((row, id) => {
            if (!ids.includes(String(id))) {
                list.observer?.unobserve(row);
                if (drawn.has(row)) {
                    host.release?.(row);
                }
                row.remove();
            }
        });
        /** @type {Element|null} */
        let previous = null;
        ids.forEach((id, index) => {
            let row = existing.get(id);
            const place = previous === null ? container.firstElementChild : previous.nextElementSibling;
            if (!row) {
                row = build(list, index);
                container.insertBefore(row, place);
                host.mount?.(row, list.items[index], list);
            } else if (row !== place) {
                container.insertBefore(row, place);
            }
            if (drawn.has(row)) {
                host.renumber?.(row, index, list);
            }
            previous = row;
        });
        if (host.afterHtml) {
            rowsOf(container).forEach((row, index) => row.insertAdjacentHTML("afterend", host.afterHtml?.(list.items[index], index, list) || ""));
        }
    };

    /**
     * Draws one row again, keeping focus on the control that has it. `item` replaces the row's
     * item, for a host whose edit makes a new one.
     *
     * @param {HTMLElement} container
     * @param {string} id
     * @param {*} [item]
     */
    const redraw = (container, id, item = undefined) => {
        const list = lists.get(container);
        const row = rowOf(container, id);
        const index = list && row ? indexOf(list, row) : -1;
        if (!list || !row || index < 0) {
            return;
        }
        if (item !== undefined) {
            list.items[index] = item;
        }
        if (!drawn.has(row)) {
            return;
        }
        const restoreFocus = focusKeeper(container, idAttribute, rowSelector);
        draw(list, row, index);
        restoreFocus();
    };

    /**
     * Draws the drawn rows a predicate picks again, keeping the focus. `items` replaces the
     * list's items, in the same order.
     *
     * @param {HTMLElement} container
     * @param {Array<*>} items
     * @param {(item: *, index: number) => boolean} picks
     */
    const redrawWhere = (container, items, picks) => {
        const list = lists.get(container);
        if (!list) {
            return;
        }
        list.items = [...items];
        const restoreFocus = focusKeeper(container, idAttribute, rowSelector);
        rowsOf(container).forEach((row, index) => {
            if (drawn.has(row) && picks(list.items[index], index)) {
                draw(list, row, index);
            }
        });
        restoreFocus();
    };

    /** @param {HTMLElement} container releases every drawn row's controls */
    const release = (container) => {
        lists.get(container)?.observer?.disconnect();
        rowsOf(container).filter((row) => drawn.has(row)).forEach((row) => host.release?.(row));
        lists.delete(container);
    };

    return {render, sync, redraw, redrawWhere, release, rowOf};
}

/**
 * Remembers the control of a row that has the focus, and answers a function that focuses the
 * same control of the row drawn in its place.
 *
 * @param {HTMLElement} container
 * @param {string} idAttribute
 * @param {string} rowSelector
 * @returns {() => void}
 */
function focusKeeper(container, idAttribute, rowSelector) {
    const focused = document.activeElement;
    const row = focused instanceof HTMLElement && container.contains(focused) ? focused.closest(rowSelector) : null;
    if (!(focused instanceof HTMLElement) || !row) {
        return () => {};
    }
    const id = String(row.getAttribute(idAttribute));
    const selector = controlSelector(focused, row);
    if (selector === "") {
        return () => {};
    }
    return () => {
        const fresh = [...container.querySelectorAll(rowSelector)].find((candidate) => candidate.getAttribute(idAttribute) === id);
        const control = fresh?.querySelector(selector);
        if (control instanceof HTMLElement && control !== document.activeElement) {
            control.focus({preventScroll: true});
        }
    };
}

/** @param {HTMLElement} control @param {Element} row @returns {string} a selector that finds the same control in a row, or "" */
function controlSelector(control, row) {
    const own = control.getAttribute("data-action");
    if (own) {
        return `[data-action="${CSS.escape(own)}"]`
            + (control.dataset.colorTarget ? `[data-color-target="${CSS.escape(control.dataset.colorTarget)}"]` : "");
    }
    const role = control.closest("[data-role]");
    if (role && row.contains(role)) {
        const inside = control.className.split(/\s+/).find((name) => name !== "") || "";
        return `[data-role="${CSS.escape(String(role.getAttribute("data-role")))}"]`
            + (role === control || inside === "" ? "" : " ." + CSS.escape(inside));
    }
    return "";
}
