/**
 * Where a control sits in its list, and the nearest neighbor to give the focus to once it has
 * gone.
 *
 * An action can take away the control the person pressed, as a Delete in a row's menu takes
 * the row. The focus then belongs to the opener's nearest neighbor that is still on the page:
 * the next row of its list, else the previous one, else the list's container. A row is the
 * nearest element around the control that carries an id and stands beside other elements with
 * ids, which is how a list the server draws keys its rows. In the neighbor the focus goes to a
 * control like the one that left, such as the same row menu button, else to the row's first
 * control.
 *
 * `app/modal-focus` asks this when a dialog closes after its action took its opener, and
 * `app/live-morph` asks it when a patch takes the control that held the focus, because the
 * refresh that removes a row can land after the dialog has closed.
 */

/** What can take the focus by Tab. */
const TABBABLE = 'a[href], button, input:not([type="hidden"]), select, textarea, summary, [tabindex]';

/**
 * A control's place in its list, kept while the control is on the page.
 *
 * @typedef {object} FocusPlace
 * @property {HTMLElement} element the control
 * @property {string} like its tag, its class, its action, and its name, which a control like it in
 *     another row shares
 * @property {string} row the id of its row
 * @property {string[]} after the ids of the rows after its row, the nearest first
 * @property {string[]} before the ids of the rows before its row, the nearest first
 * @property {string[]} containers the ids of the elements around its row, the nearest first
 */

/**
 * Notes where `element` sits, or null when it sits in no keyed list.
 *
 * @param {Element|null} element
 * @returns {FocusPlace|null}
 */
export function markPlace(element) {
    if (!(element instanceof HTMLElement) || element === document.body) {
        return null;
    }
    const row = rowOf(element);
    if (row === null) {
        return null;
    }
    /** @type {string[]} */
    const containers = [];
    for (let node = row.parentElement; node !== null && containers.length < 6; node = node.parentElement) {
        if (node.id !== "") {
            containers.push(node.id);
        }
    }
    return {
        element,
        like: likeness(element),
        row: row.id,
        after: siblingIds(row, "nextElementSibling"),
        before: siblingIds(row, "previousElementSibling"),
        containers,
    };
}

/**
 * The control to give the focus to now that the one `place` marks has gone: one like it in its
 * own row when the row is still there, else in the nearest following row, else in the nearest
 * preceding row, else the first control of the nearest container still shown. In a row with
 * nothing like it, the row's first control. Null when none is left, or when the control is still
 * there.
 *
 * @param {FocusPlace|null} place
 * @returns {HTMLElement|null}
 */
export function neighborOf(place) {
    if (place === null || place.element.isConnected) {
        return null;
    }
    for (const id of [place.row, ...place.after, ...place.before]) {
        const row = document.getElementById(id);
        if (!(row instanceof HTMLElement) || !shown(row)) {
            continue;
        }
        const stops = tabStops(row);
        const like = stops.find((stop) => likeness(stop) === place.like);
        if (like !== undefined) {
            return like;
        }
        if (stops.length > 0) {
            return stops[0];
        }
    }
    for (const id of place.containers) {
        const container = document.getElementById(id);
        if (!(container instanceof HTMLElement) || !shown(container)) {
            continue;
        }
        const first = tabStops(container)[0];
        if (first !== undefined) {
            return first;
        }
    }
    return null;
}

/**
 * The first control in `root` that can take the focus now, or null. It is the container's
 * place for the focus when the control that held it sat in no keyed list.
 *
 * @param {HTMLElement} root
 * @returns {HTMLElement|null}
 */
export function firstControl(root) {
    return shown(root) ? tabStops(root)[0] ?? null : null;
}

/**
 * What a control shares with the control like it in another row: its tag, its class, the action
 * it runs, and its form name, but not its label or its text, which name the row.
 *
 * @param {Element} element
 * @returns {string}
 */
function likeness(element) {
    return [
        element.tagName,
        element.className,
        element.getAttribute("data-action") ?? "",
        element.getAttribute("data-row-action") ?? "",
        element.getAttribute("name") ?? "",
    ].join("|");
}

/**
 * The nearest element around `element`, itself included, that carries an id and has a sibling
 * with an id, or null. The elements at the top of `<body>`, such as the dialog anchors, are the
 * page's parts and no list, so none of them is a row.
 *
 * @param {HTMLElement} element
 * @returns {HTMLElement|null}
 */
function rowOf(element) {
    for (let node = /** @type {HTMLElement|null} */ (element); node !== null && node !== document.body; node = node.parentElement) {
        const parent = node.parentElement;
        if (parent === document.body) {
            return null;
        }
        if (node.id !== "" && parent !== null && Array.from(parent.children).some((sibling) => sibling !== node && sibling.id !== "")) {
            return node;
        }
    }
    return null;
}

/**
 * The ids of the siblings on one side of `row`, the nearest first.
 *
 * @param {HTMLElement} row
 * @param {"nextElementSibling"|"previousElementSibling"} side
 * @returns {string[]}
 */
function siblingIds(row, side) {
    /** @type {string[]} */
    const ids = [];
    for (let node = row[side]; node !== null; node = node[side]) {
        if (node.id !== "") {
            ids.push(node.id);
        }
    }
    return ids;
}

/**
 * Whether an element is on the page, shown, and not inert.
 *
 * @param {HTMLElement} element
 * @returns {boolean}
 */
function shown(element) {
    return element.isConnected && element.closest("[hidden], [inert]") === null;
}

/**
 * The controls in `root` that can take the focus now, in page order.
 *
 * @param {HTMLElement} root
 * @returns {HTMLElement[]}
 */
function tabStops(root) {
    return Array.from(root.querySelectorAll(TABBABLE))
        .filter((element) => element instanceof HTMLElement && element.tabIndex >= 0 && shown(element) && !element.matches(":disabled")
            && (typeof element.checkVisibility !== "function" || element.checkVisibility()))
        .map((element) => /** @type {HTMLElement} */ (element));
}
