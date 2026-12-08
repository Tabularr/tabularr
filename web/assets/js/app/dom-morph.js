/**
 * Patches live markup to match freshly rendered markup, touching only what differs.
 *
 * A node the new markup leaves unchanged stays the same node, so a reader's text selection,
 * an element's scroll position and an opened `<details>` survive the update. Elements pair
 * by id where they carry one and by position and tag otherwise. A `<details>` keeps the open
 * state the reader gave it, and so does a menu button's `aria-expanded`, because the server never
 * knows either.
 *
 * A script builds the inside of some elements, such as a combobox, so their rendered markup
 * holds only the configuration. Those match `opaque`: one whose attributes besides its class
 * are unchanged keeps its inside, and one whose attributes changed is replaced whole.
 */

/** @typedef {{opaque?: string}} MorphOptions */

/**
 * Makes `current` match `next` in place. Both are elements with the same tag.
 *
 * @param {Element} current The live element.
 * @param {Element} next The rendered element, which this may take nodes from.
 * @param {MorphOptions} [options]
 */
export function morphElement(current, next, options = {}) {
    if (current.isEqualNode(next)) {
        return;
    }
    if (options.opaque && current.matches(options.opaque)) {
        if (!sameAttributesBesidesClass(current, next)) {
            current.replaceWith(next);
        }
        return;
    }
    syncAttributes(current, next);
    morphChildren(current, next, options);
}

/**
 * Makes the children of `current` match the children of `next` in place.
 *
 * @param {Element | DocumentFragment} current
 * @param {Element | DocumentFragment} next The rendered parent, which this empties.
 * @param {MorphOptions} [options]
 */
export function morphChildren(current, next, options = {}) {
    /** @type {Map<string, Element>} */
    const byId = new Map();
    for (const child of Array.from(current.children)) {
        if (child.id !== "") {
            byId.set(child.id, child);
        }
    }
    const incomingIds = new Set(Array.from(next.children).map((child) => child.id).filter((id) => id !== ""));
    /** @type {ChildNode | null} */
    let cursor = current.firstChild;
    for (const incoming of Array.from(next.childNodes)) {
        const match = matchFor(incoming, cursor, byId);
        // When only text and keyed elements the new markup no longer holds lie between the cursor
        // and the match, they leave rather than the match moving back to the cursor, because a
        // move takes the element out of the page for a moment, which takes the focus off it in
        // a browser.
        if (match !== null && match !== cursor && onlyLeavingBefore(cursor, match, incomingIds)) {
            while (cursor !== null && cursor !== match) {
                const stale = cursor;
                cursor = cursor.nextSibling;
                stale.remove();
            }
        }
        if (match === null) {
            current.insertBefore(incoming, cursor);
            continue;
        }
        if (match === cursor) {
            cursor = cursor.nextSibling;
        } else {
            current.insertBefore(match, cursor);
        }
        if (match instanceof Element && incoming instanceof Element) {
            morphElement(match, incoming, options);
        } else if (match.nodeValue !== incoming.nodeValue) {
            match.nodeValue = incoming.nodeValue;
        }
    }
    while (cursor !== null) {
        const stale = cursor;
        cursor = cursor.nextSibling;
        stale.remove();
    }
}

/**
 * The live node that answers `incoming`, or null when it is new.
 *
 * @param {ChildNode} incoming
 * @param {ChildNode | null} cursor The next live node not yet paired.
 * @param {Map<string, Element>} byId The live element children by id.
 * @returns {ChildNode | null}
 */
function matchFor(incoming, cursor, byId) {
    if (incoming instanceof Element && incoming.id !== "") {
        const keyed = byId.get(incoming.id) ?? null;
        byId.delete(incoming.id);
        return keyed !== null && keyed.tagName === incoming.tagName ? keyed : null;
    }
    if (cursor === null || cursor.nodeType !== incoming.nodeType) {
        return null;
    }
    if (cursor instanceof Element) {
        return cursor.id === "" && incoming instanceof Element && cursor.tagName === incoming.tagName ? cursor : null;
    }
    return cursor;
}

/**
 * Whether `match` follows `cursor` with nothing between them but text and keyed elements the new
 * markup no longer holds.
 *
 * @param {ChildNode | null} cursor
 * @param {ChildNode} match
 * @param {Set<string>} incomingIds
 */
function onlyLeavingBefore(cursor, match, incomingIds) {
    for (let node = cursor; node !== null; node = node.nextSibling) {
        if (node === match) {
            return true;
        }
        if (node instanceof Element && (node.id === "" || incomingIds.has(node.id))) {
            return false;
        }
    }
    return false;
}

/** @param {Element} current @param {Element} next */
function sameAttributesBesidesClass(current, next) {
    const names = (/** @type {Element} */ element) => Array.from(element.attributes).map((attribute) => attribute.name).filter((name) => name !== "class");
    const own = names(current);
    return own.length === names(next).length && own.every((name) => current.getAttribute(name) === next.getAttribute(name));
}

/**
 * Whether the attribute holds a state the reader gave the element, which the server never knows:
 * the open state of a `<details>`, and whether a menu button's menu is open.
 *
 * @param {Element} element
 * @param {string} name
 */
function readerState(element, name) {
    return (name === "open" && element.tagName === "DETAILS")
        || (name === "aria-expanded" && element.hasAttribute("aria-haspopup"));
}

/** @param {Element} current @param {Element} next */
function syncAttributes(current, next) {
    for (const {name} of Array.from(current.attributes)) {
        if (!next.hasAttribute(name) && !readerState(current, name)) {
            current.removeAttribute(name);
        }
    }
    for (const {name, value} of Array.from(next.attributes)) {
        if (current.getAttribute(name) !== value && !readerState(current, name)) {
            current.setAttribute(name, value);
        }
    }
}
