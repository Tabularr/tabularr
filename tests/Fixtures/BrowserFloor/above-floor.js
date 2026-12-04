// One use of each kind of feature tools/browser-floor.mjs reads, for tests/js/browser-floor.test.js.
/** @param {HTMLElement} element @param {Set<string>} names */
export function aboveFloor(element, names) {
    document.startViewTransition(() => undefined);
    Iterator.from(names).toArray();
    Promise.try(() => names);

    return /(?i:a)/.test(element.id);
}

/** @param {HTMLElement} element @param {number[]} values */
export function atFloor(element, values) {
    element.showPopover();
    values.at(-1);

    return structuredClone(values.toSorted());
}
